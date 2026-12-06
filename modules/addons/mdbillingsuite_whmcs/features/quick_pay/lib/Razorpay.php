<?php
/**
 * MD Quick Pay — minimal Razorpay Payment Links client.
 *
 * No SDK, no Composer. Credentials come from the official gateway's own
 * configuration via the supported getGatewayVariables() helper and are never
 * stored, logged or echoed by this module.
 */

namespace MdBillingSuite\QuickPay;

use WHMCS\Database\Capsule;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

/** Holder for the API key pair. Secret is hidden from var_dump/print_r/logs. */
final class Credentials
{
    private string $keyId;
    private string $keySecret;

    public function __construct(string $keyId, string $keySecret)
    {
        $this->keyId = $keyId;
        $this->keySecret = $keySecret;
    }

    public function keyId(): string
    {
        return $this->keyId;
    }

    public function keySecret(): string
    {
        return $this->keySecret;
    }

    /** 'live' | 'test' */
    public function env(): string
    {
        return strpos($this->keyId, 'rzp_test_') === 0 ? 'test' : 'live';
    }

    public function maskedKeyId(): string
    {
        return substr($this->keyId, 0, 9) . '…' . substr($this->keyId, -4);
    }

    public function __debugInfo(): array
    {
        return ['keyId' => $this->maskedKeyId(), 'keySecret' => '***'];
    }

    public function __toString(): string
    {
        return 'Credentials(' . $this->maskedKeyId() . ')';
    }
}

interface GatewayConfig
{
    /** WHMCS gateway system name used for AddInvoicePayment and invoice matching. */
    public function moduleName(): string;

    /** Credentials of the active gateway, or null when unavailable (disabled / not configured). */
    public function credentials(): ?Credentials;

    /** Short human reason when credentials() is null. */
    public function unavailableReason(): string;
}

/** Reads the official Razorpay module's configuration through WHMCS. */
final class WhmcsGatewayConfig implements GatewayConfig
{
    private const MODULE = 'razorpay';
    private ?Credentials $cached = null;
    private string $reason = '';
    private bool $loaded = false;

    public function moduleName(): string
    {
        return self::MODULE;
    }

    public function credentials(): ?Credentials
    {
        if ($this->loaded) {
            return $this->cached;
        }
        $this->loaded = true;
        try {
            // getGatewayVariables() raises a Fatal exception for inactive gateways, so check first.
            $active = Capsule::table('tblpaymentgateways')
                ->where('gateway', self::MODULE)->where('setting', 'type')->exists();
            if (!$active) {
                $this->reason = 'Razorpay gateway is not active';
                return null;
            }
            if (!function_exists('getGatewayVariables')) {
                require_once ROOTDIR . '/includes/gatewayfunctions.php';
            }
            $p = getGatewayVariables(self::MODULE);
            $id = trim((string) ($p['keyId'] ?? ''));
            $secret = trim((string) ($p['keySecret'] ?? ''));
            if (!preg_match('/^rzp_(test|live)_[A-Za-z0-9]+$/', $id) || $secret === '') {
                $this->reason = 'Razorpay API keys are missing or malformed';
                return null;
            }
            $this->cached = new Credentials($id, $secret);
        } catch (\Throwable $e) {
            $this->reason = 'Razorpay gateway configuration could not be read';
            $this->cached = null;
        }
        return $this->cached;
    }

    public function unavailableReason(): string
    {
        $this->credentials();
        return $this->reason;
    }
}

/** Result of one HTTP exchange. error is set when no HTTP response was obtained. */
final class TransportResult
{
    public int $status;
    public ?array $body;
    public ?string $error; // null | 'timeout' | 'connect' | 'ssl' | 'other'

    public function __construct(int $status, ?array $body, ?string $error = null)
    {
        $this->status = $status;
        $this->body = $body;
        $this->error = $error;
    }
}

interface Transport
{
    public function send(string $method, string $url, ?array $json, Credentials $credentials): TransportResult;
}

final class CurlTransport implements Transport
{
    private int $connectTimeout;
    private int $timeout;

    public function __construct(int $connectTimeout = 5, int $timeout = 15)
    {
        $this->connectTimeout = $connectTimeout;
        $this->timeout = $timeout;
    }

    public function send(string $method, string $url, ?array $json, Credentials $credentials): TransportResult
    {
        if (!function_exists('curl_init') || strpos($url, 'https://api.razorpay.com/') !== 0) {
            return new TransportResult(0, null, 'other');
        }
        $ch = curl_init($url);
        $headers = ['Accept: application/json'];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => $credentials->keyId() . ':' . $credentials->keySecret(),
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'MDQuickPay/' . MDBS_VERSION,
        ];
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            $kind = 'other';
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                $kind = 'timeout';
            } elseif (in_array($errno, [CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST], true)) {
                $kind = 'connect';
            } elseif (in_array($errno, [CURLE_SSL_CONNECT_ERROR, 51, 58, 60], true)) {
                $kind = 'ssl';
            }
            return new TransportResult(0, null, $kind);
        }
        $decoded = json_decode((string) $raw, true);
        return new TransportResult($status, is_array($decoded) ? $decoded : null, null);
    }
}

/**
 * Normalised API outcome.
 * kind: ok | duplicate_reference | already_final | auth | not_found | rejected | ambiguous | transient
 *  - ambiguous: a write whose outcome is unknown (timeout / 5xx) — never blindly retried
 *  - transient: a read that failed; safe to retry later
 */
final class ApiResult
{
    public string $kind;
    public int $status;
    public array $data;
    public string $message;

    public function __construct(string $kind, int $status, array $data = [], string $message = '')
    {
        $this->kind = $kind;
        $this->status = $status;
        $this->data = $data;
        $this->message = $message;
    }

    public function ok(): bool
    {
        return $this->kind === 'ok';
    }
}

final class RazorpayClient
{
    private const BASE = 'https://api.razorpay.com/v1';

    private Transport $transport;
    private Credentials $credentials;

    public function __construct(Transport $transport, Credentials $credentials)
    {
        $this->transport = $transport;
        $this->credentials = $credentials;
    }

    /** Pure payload builder (unit-tested). */
    public static function buildCreatePayload(int $amountPaise, string $referenceId, string $description, int $expireBy, int $invoiceId): array
    {
        return [
            'amount' => $amountPaise,
            'currency' => 'INR',
            'accept_partial' => false,
            'reference_id' => $referenceId,
            'description' => $description,
            'expire_by' => $expireBy,
            'notify' => ['sms' => false, 'email' => false],
            'reminder_enable' => false,
            // Deliberately NOT "whmcs_order_id": the official module's order.paid
            // handler keys off that note and must never match our payments.
            'notes' => ['md_qp' => '1', 'md_qp_invoice_id' => (string) $invoiceId],
        ];
    }

    public function createLink(array $payload): ApiResult
    {
        return $this->call('POST', '/payment_links', $payload, true);
    }

    public function fetchLink(string $linkId): ApiResult
    {
        return $this->call('GET', '/payment_links/' . rawurlencode($linkId), null, false);
    }

    public function cancelLink(string $linkId): ApiResult
    {
        return $this->call('POST', '/payment_links/' . rawurlencode($linkId) . '/cancel', null, true);
    }

    public function findLinkByReference(string $referenceId): ApiResult
    {
        return $this->call('GET', '/payment_links?reference_id=' . rawurlencode($referenceId), null, false);
    }

    public function fetchPayment(string $paymentId): ApiResult
    {
        return $this->call('GET', '/payments/' . rawurlencode($paymentId), null, false);
    }

    public function fetchOrderPayments(string $orderId): ApiResult
    {
        return $this->call('GET', '/orders/' . rawurlencode($orderId) . '/payments', null, false);
    }

    private function call(string $method, string $path, ?array $json, bool $isWrite): ApiResult
    {
        $r = $this->transport->send($method, self::BASE . $path, $json, $this->credentials);
        $ambiguousKind = $isWrite ? 'ambiguous' : 'transient';

        if ($r->error !== null) {
            return new ApiResult($ambiguousKind, 0, [], 'network:' . $r->error);
        }
        $desc = '';
        if (isset($r->body['error']['description']) && is_string($r->body['error']['description'])) {
            $desc = substr($r->body['error']['description'], 0, 200);
        }
        if ($r->status >= 200 && $r->status < 300) {
            return $r->body === null
                ? new ApiResult($ambiguousKind, $r->status, [], 'unparseable response')
                : new ApiResult('ok', $r->status, $r->body);
        }
        if ($r->status === 401 || $r->status === 403) {
            return new ApiResult('auth', $r->status, [], 'authentication rejected');
        }
        if ($r->status === 404) {
            return new ApiResult('not_found', 404, [], $desc);
        }
        if ($r->status === 400) {
            if (stripos($desc, 'reference') !== false && stripos($desc, 'already') !== false) {
                return new ApiResult('duplicate_reference', 400, [], $desc);
            }
            if (stripos($desc, 'cancel') !== false || stripos($desc, 'paid') !== false || stripos($desc, 'expired') !== false) {
                return new ApiResult('already_final', 400, [], $desc);
            }
            return new ApiResult('rejected', 400, [], $desc);
        }
        if ($r->status === 429 || $r->status >= 500) {
            return new ApiResult($ambiguousKind, $r->status, [], 'server error ' . $r->status);
        }
        return new ApiResult('rejected', $r->status, [], $desc);
    }
}
