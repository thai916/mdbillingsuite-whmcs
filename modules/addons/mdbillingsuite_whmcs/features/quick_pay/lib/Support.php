<?php
/**
 * MD Quick Pay — runtime support: service container, locking, rate limiting, logging.
 */

namespace MdBillingSuite\QuickPay;

use WHMCS\Database\Capsule;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

class LockTimeout extends \RuntimeException
{
}

/** An external dependency failed in a way that is safe to retry later. */
class RetryLater extends \RuntimeException
{
}

/**
 * Tiny service locator. The override seam exists solely so the test-suite can
 * inject a fake transport / gateway configuration. It refuses to work unless the
 * constant MDBS_TESTING was defined by PHP code before the module was loaded, which
 * no HTTP request can do, and it is not reachable from any request parameter.
 */
final class Services
{
    private static array $overrides = [];

    public static function override(string $key, $value): void
    {
        if (!defined('MDBS_TESTING') || MDBS_TESTING !== true) {
            throw new \LogicException('Service overrides are only available to the test-suite');
        }
        self::$overrides[$key] = $value;
    }

    public static function resetOverrides(): void
    {
        self::$overrides = [];
    }

    public static function gatewayConfig(): GatewayConfig
    {
        return self::$overrides['gatewayConfig'] ?? (self::$overrides['gatewayConfig'] = new WhmcsGatewayConfig());
    }

    public static function transport(): Transport
    {
        return self::$overrides['transport'] ?? new CurlTransport();
    }

    public static function now(): int
    {
        return isset(self::$overrides['now']) ? (int) self::$overrides['now'] : time();
    }

    /** Razorpay client or null when the official gateway is unavailable. */
    public static function client(): ?RazorpayClient
    {
        $creds = self::gatewayConfig()->credentials();
        return $creds === null ? null : new RazorpayClient(self::transport(), $creds);
    }
}

final class Lock
{
    /**
     * Run $fn while holding a named MySQL advisory lock (per database).
     *
     * @throws LockTimeout
     */
    /** @var array<string,bool> locks already held by this process (re-entrancy guard) */
    private static array $held = [];

    public static function run(string $name, callable $fn, int $waitSeconds = 10)
    {
        $db = Capsule::connection();
        $key = 'mdqp:' . substr(sha1($db->getDatabaseName() . '|' . $name), 0, 32);
        if (isset(self::$held[$key])) {
            return $fn(); // nested call inside the same critical section
        }
        $row = $db->selectOne('SELECT GET_LOCK(?, ?) AS l', [$key, $waitSeconds]);
        if (!$row || (int) $row->l !== 1) {
            throw new LockTimeout('Could not acquire lock ' . $name);
        }
        self::$held[$key] = true;
        try {
            return $fn();
        } finally {
            unset(self::$held[$key]);
            $db->selectOne('SELECT RELEASE_LOCK(?) AS r', [$key]);
        }
    }

    public static function invoice(int $invoiceId, callable $fn, int $waitSeconds = 10)
    {
        return self::run('invoice:' . $invoiceId, $fn, $waitSeconds);
    }
}

final class RateLimiter
{
    /** @return bool true when the caller is still within the limit */
    public static function hit(string $bucketRaw, int $limit, int $windowSeconds): bool
    {
        $bucket = substr(hash('sha256', $bucketRaw), 0, 40);
        $window = intdiv(Services::now(), $windowSeconds) * $windowSeconds;
        Capsule::statement(
            'INSERT INTO mod_md_quickpay_hits (bucket, window_start, cnt) VALUES (?, ?, 1) '
            . 'ON DUPLICATE KEY UPDATE cnt = cnt + 1',
            [$bucket, $window]
        );
        $cnt = (int) Capsule::table('mod_md_quickpay_hits')
            ->where('bucket', $bucket)->where('window_start', $window)->value('cnt');
        return $cnt <= $limit;
    }

    public static function purge(): void
    {
        Capsule::table('mod_md_quickpay_hits')->where('window_start', '<', Services::now() - 86400)->delete();
    }

    /**
     * Visitor address for rate limiting. By default only the socket address (REMOTE_ADDR) is used,
     * because proxy headers are client-controlled. Behind a trusted proxy/CDN an administrator can
     * select the header that proxy sets; the value must be a valid IP or it is ignored.
     */
    public static function clientBucket(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $header = '';
        switch (Settings::ipSource()) {
            case 'cf-connecting-ip':
                $header = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
                break;
            case 'x-forwarded-for':
                // the LAST entry is the one appended by our own proxy; earlier ones are client-supplied
                $parts = array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
                $header = (string) end($parts);
                break;
        }
        if ($header !== '' && filter_var($header, FILTER_VALIDATE_IP) !== false) {
            return $header;
        }
        return $ip;
    }
}

final class Log
{
    /** Administrator-visible entry in WHMCS Activity Log. Never pass secrets or raw tokens. */
    public static function activity(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('MD Quick Pay: ' . substr($message, 0, 400));
        }
    }

    /** Module Log entry (visible when WHMCS Module Debug Log is on). Credentials are never passed in. */
    public static function api(string $action, array $request, $response): void
    {
        if (function_exists('logModuleCall')) {
            logModuleCall('mdbillingsuite_whmcs', $action, $request, $response);
        }
    }
}
