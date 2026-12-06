<?php
/**
 * MD Quick Pay — settings, encrypted secrets, URLs and database schema.
 */

namespace MdBillingSuite\QuickPay;

use WHMCS\Database\Capsule;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class Settings
{
    public const MODULE = 'mdbillingsuite_whmcs';
    private static ?array $cache = null;

    public static function flush(): void
    {
        self::$cache = null;
    }

    private static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (Capsule::table('tbladdonmodules')->where('module', self::MODULE)->get(['setting', 'value']) as $row) {
                self::$cache[$row->setting] = (string) $row->value;
            }
        }
        return self::$cache;
    }

    /** True while WHMCS considers the addon activated (settings rows exist). */
    public static function isInstalled(): bool
    {
        return self::all() !== [];
    }

    public static function bool(string $name, bool $default): bool
    {
        $all = self::all();
        if (!array_key_exists($name, $all)) {
            return $default;
        }
        return in_array(strtolower($all[$name]), ['on', '1', 'yes', 'true'], true);
    }

    /** New guest payment links may be issued (feature state 'enabled', no legacy conflict). Reconciliation never depends on this. */
    public static function enabled(): bool
    {
        return self::isInstalled() && \MdBillingSuite\Core\Features::newOperationsAllowed('quick_pay');
    }

    /**
     * HTTPS is required unless the (development-only) override is ticked. The setting is
     * inverted on purpose: an unticked/unsaved checkbox must never weaken security.
     */
    public static function requireHttps(): bool
    {
        return !self::bool('allow_insecure_http', false);
    }

    public static function allowTestKeys(): bool
    {
        return self::bool('allow_test_keys', false);
    }

    public static function applyTestPayments(): bool
    {
        return self::bool('apply_test_payments', false);
    }

    /** Where to read the visitor address from for rate limiting. Default is the socket address only. */
    public static function ipSource(): string
    {
        $v = self::all()['ip_source'] ?? 'remote_addr';
        return in_array($v, ['remote_addr', 'cf-connecting-ip', 'x-forwarded-for'], true) ? $v : 'remote_addr';
    }

    public static function expiryDays(): int
    {
        $all = self::all();
        $d = (int) ($all['expiry_days'] ?? 30);
        return max(1, min(60, $d > 0 ? $d : 30));
    }
}

/**
 * Secrets live in the module's own table so they survive deactivation (WHMCS wipes
 * addon settings on deactivate) and are encrypted with WHMCS's encrypt().
 */
final class Secrets
{
    private static array $cache = [];

    public static function get(string $name): ?string
    {
        if (array_key_exists($name, self::$cache)) {
            return self::$cache[$name];
        }
        $stored = Capsule::table('mod_md_quickpay_kv')->where('k', $name)->value('v');
        $plain = null;
        if (is_string($stored) && strpos($stored, 'e1:') === 0 && function_exists('decrypt')) {
            $d = decrypt(substr($stored, 3));
            $plain = (is_string($d) && $d !== '') ? $d : null;
        }
        return self::$cache[$name] = $plain;
    }

    /** Create on first use; never regenerates an existing secret. */
    public static function ensure(string $name): string
    {
        $existing = self::get($name);
        if ($existing !== null) {
            return $existing;
        }
        return self::store($name, false);
    }

    /** Replace the secret (explicit admin action only). */
    public static function rotate(string $name): string
    {
        return self::store($name, true);
    }

    private static function store(string $name, bool $overwrite): string
    {
        if (!function_exists('encrypt') || !function_exists('decrypt')) {
            throw new \RuntimeException('WHMCS encrypt()/decrypt() are unavailable');
        }
        $value = Security::randomHex(32);
        $enc = 'e1:' . encrypt($value);
        if (decrypt(substr($enc, 3)) !== $value) {
            throw new \RuntimeException('Secret storage self-test failed');
        }
        $now = date('Y-m-d H:i:s', Services::now());
        if ($overwrite) {
            $updated = Capsule::table('mod_md_quickpay_kv')->where('k', $name)->update(['v' => $enc, 'updated_at' => $now]);
            if (!$updated) {
                Capsule::table('mod_md_quickpay_kv')->insertOrIgnore(['k' => $name, 'v' => $enc, 'updated_at' => $now]);
            }
        } else {
            // Insert-only: if a concurrent process created it first we return theirs.
            Capsule::table('mod_md_quickpay_kv')->insertOrIgnore(['k' => $name, 'v' => $enc, 'updated_at' => $now]);
        }
        self::$cache = [];
        $stored = self::get($name);
        if ($stored === null) {
            throw new \RuntimeException('Secret could not be stored');
        }
        return $stored;
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    public static function mask(string $secret): string
    {
        return str_repeat('•', 12) . substr($secret, -4);
    }
}

final class Urls
{
    private static function base(): ?string
    {
        $ssl = trim((string) \WHMCS\Config\Setting::getValue('SystemSSLURL'));
        $url = $ssl !== '' ? $ssl : trim((string) \WHMCS\Config\Setting::getValue('SystemURL'));
        $url = rtrim($url, '/');
        $parts = parse_url($url);
        if ($url === '' || !isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }
        if (Settings::requireHttps() && $parts['scheme'] !== 'https') {
            return null;
        }
        return $url;
    }

    public static function pay(string $token): ?string
    {
        $base = self::base();
        return $base === null ? null : $base . '/modules/addons/mdbillingsuite_whmcs/pay.php?token=' . rawurlencode($token);
    }

    /** For display in the admin area (does not enforce HTTPS). */
    public static function webhook(): string
    {
        $ssl = trim((string) \WHMCS\Config\Setting::getValue('SystemSSLURL'));
        $url = $ssl !== '' ? $ssl : trim((string) \WHMCS\Config\Setting::getValue('SystemURL'));
        return rtrim($url, '/') . '/modules/addons/mdbillingsuite_whmcs/webhook.php';
    }

    public static function clientArea(): string
    {
        $ssl = trim((string) \WHMCS\Config\Setting::getValue('SystemSSLURL'));
        $url = $ssl !== '' ? $ssl : trim((string) \WHMCS\Config\Setting::getValue('SystemURL'));
        return rtrim($url, '/') . '/clientarea.php';
    }
}

final class Schema
{
    public const VERSION = 1;

    /** Idempotent. Never drops anything. */
    public static function install(): void
    {
        $s = Capsule::schema();
        $base = static function ($t): void {
            $t->engine = 'InnoDB';
            $t->charset = 'utf8mb4';
            $t->collation = 'utf8mb4_unicode_ci';
        };

        if (!$s->hasTable('mod_md_quickpay_kv')) {
            $s->create('mod_md_quickpay_kv', function ($t) use ($base) {
                $base($t);
                $t->string('k', 64)->primary();
                $t->text('v');
                $t->dateTime('updated_at')->nullable();
            });
        }
        if (!$s->hasTable('mod_md_quickpay_tokens')) {
            $s->create('mod_md_quickpay_tokens', function ($t) use ($base) {
                $base($t);
                $t->increments('id');
                $t->unsignedInteger('invoice_id')->unique();
                $t->unsignedInteger('client_id');
                $t->char('seed', 32);
                $t->char('token_hash', 64)->unique();
                $t->string('status', 10)->default('active');
                $t->dateTime('created_at')->nullable();
                $t->dateTime('revoked_at')->nullable();
            });
        }
        if (!$s->hasTable('mod_md_quickpay_links')) {
            $s->create('mod_md_quickpay_links', function ($t) use ($base) {
                $base($t);
                $t->bigIncrements('id');
                $t->unsignedInteger('invoice_id')->index();
                $t->unsignedInteger('client_id');
                $t->string('rzp_link_id', 40)->nullable()->unique();
                $t->string('rzp_order_id', 40)->nullable();
                $t->string('reference_id', 40)->nullable()->unique();
                $t->string('short_url', 255)->nullable();
                $t->unsignedBigInteger('amount_paise');
                $t->char('currency', 3)->default('INR');
                $t->string('env', 4);
                $t->string('status', 16);
                // 1 while non-terminal, NULL when terminal => at most one live link per invoice
                $t->unsignedTinyInteger('active')->nullable();
                $t->unsignedInteger('expire_by')->nullable();
                $t->string('cancel_reason', 40)->nullable();
                $t->string('recon_status', 20)->default('none');
                $t->dateTime('created_at')->nullable();
                $t->dateTime('updated_at')->nullable();
                $t->dateTime('last_checked_at')->nullable();
                $t->dateTime('next_check_at')->nullable();
                $t->unsignedInteger('check_attempts')->default(0);
                $t->unique(['invoice_id', 'active'], 'uq_one_live_link');
                $t->index(['active', 'next_check_at'], 'ix_due');
            });
        }
        if (!$s->hasTable('mod_md_quickpay_payments')) {
            $s->create('mod_md_quickpay_payments', function ($t) use ($base) {
                $base($t);
                $t->bigIncrements('id');
                $t->string('rzp_payment_id', 40)->unique();
                $t->unsignedBigInteger('link_id')->index();
                $t->unsignedInteger('invoice_id')->index();
                $t->string('rzp_link_id', 40)->nullable();
                $t->unsignedBigInteger('amount_paise');
                $t->unsignedBigInteger('fee_paise')->nullable();
                $t->char('currency', 3);
                $t->string('env', 4);
                $t->dateTime('captured_at')->nullable();
                $t->string('state', 20)->index();
                $t->string('review_reason', 255)->nullable();
                $t->string('whmcs_transid', 64)->nullable();
                $t->unsignedInteger('apply_attempts')->default(0);
                $t->dateTime('apply_started_at')->nullable();
                $t->dateTime('applied_at')->nullable();
                $t->unsignedInteger('resolved_by')->nullable();
                $t->dateTime('resolved_at')->nullable();
                $t->dateTime('created_at')->nullable();
                $t->dateTime('updated_at')->nullable();
            });
        }
        if (!$s->hasTable('mod_md_quickpay_hits')) {
            $s->create('mod_md_quickpay_hits', function ($t) use ($base) {
                $base($t);
                $t->string('bucket', 64);
                $t->unsignedInteger('window_start');
                $t->unsignedInteger('cnt')->default(0);
                $t->primary(['bucket', 'window_start']);
            });
        }

        $now = date('Y-m-d H:i:s');
        $cur = Capsule::table('mod_md_quickpay_kv')->where('k', 'schema_version')->value('v');
        if ($cur === null) {
            Capsule::table('mod_md_quickpay_kv')->insertOrIgnore(['k' => 'schema_version', 'v' => (string) self::VERSION, 'updated_at' => $now]);
        } elseif ((int) $cur < self::VERSION) {
            // Future migrations go here, one `if ($cur < N)` block per version.
            Capsule::table('mod_md_quickpay_kv')->where('k', 'schema_version')->update(['v' => (string) self::VERSION, 'updated_at' => $now]);
        }
    }
}
