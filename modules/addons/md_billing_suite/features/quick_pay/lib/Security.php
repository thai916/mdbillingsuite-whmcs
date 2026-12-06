<?php
/**
 * MD Quick Pay — security primitives (pure functions, no WHMCS dependency).
 */

namespace MdBillingSuite\QuickPay;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class Security
{
    public const TOKEN_LENGTH = 43; // base64url(sha256) without padding
    public const CSRF_TTL = 1800;

    public static function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function randomHex(int $bytes): string
    {
        return bin2hex(random_bytes($bytes));
    }

    /** Domain-separated sub-key so one stored secret never serves two purposes. */
    public static function subkey(string $secret, string $label): string
    {
        return hash_hmac('sha256', 'md_quickpay/subkey/v1|' . $label, $secret, true);
    }

    /**
     * Permanent guest token. Bound to the invoice, the *current* invoice owner
     * and the per-invoice seed. Changing any of them invalidates the token.
     */
    public static function deriveToken(string $tokenSecret, int $invoiceId, int $clientId, string $seed): string
    {
        $key = self::subkey($tokenSecret, 'token');
        return self::b64u(hash_hmac('sha256', "token/v1|$invoiceId|$clientId|$seed", $key, true));
    }

    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function isTokenShape($token): bool
    {
        return is_string($token) && (bool) preg_match('/^[A-Za-z0-9_-]{' . self::TOKEN_LENGTH . '}$/', $token);
    }

    /** Stateless CSRF value (email visitors may have no session). */
    public static function csrfIssue(string $tokenSecret, string $tokenHash, ?int $now = null): string
    {
        $expires = ($now ?? time()) + self::CSRF_TTL;
        $key = self::subkey($tokenSecret, 'csrf');
        $mac = self::b64u(hash_hmac('sha256', "csrf/v1|$tokenHash|$expires", $key, true));
        return $expires . '.' . $mac;
    }

    public static function csrfVerify(string $tokenSecret, string $tokenHash, $presented, ?int $now = null): bool
    {
        if (!is_string($presented) || !preg_match('/^(\d{10})\.([A-Za-z0-9_-]{43})$/', $presented, $m)) {
            return false;
        }
        $expires = (int) $m[1];
        if ($expires < ($now ?? time())) {
            return false;
        }
        $key = self::subkey($tokenSecret, 'csrf');
        $expected = self::b64u(hash_hmac('sha256', "csrf/v1|$tokenHash|$expires", $key, true));
        return hash_equals($expected, $m[2]);
    }

    /** Razorpay webhook signature: HMAC-SHA256 over the raw body, constant-time compare. */
    public static function webhookSignatureValid(string $rawBody, $signature, string $secret): bool
    {
        if ($secret === '' || !is_string($signature) || $signature === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $rawBody, $secret);
        return hash_equals($expected, strtolower(trim($signature)));
    }

    /**
     * Only https URLs on Razorpay-owned hosts may be used as a redirect target.
     * Returns the normalised URL or null.
     */
    public static function validRazorpayUrl($url): ?string
    {
        if (!is_string($url) || $url === '' || strlen($url) > 255 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $allowed = $host === 'rzp.io' || $host === 'razorpay.com' || (bool) preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.razorpay\.com$/', $host);
        return $allowed ? $url : null;
    }

    public static function e($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Headers for every guest-facing response. */
    public static function sendGuestHeaders(int $status = 200): void
    {
        if (headers_sent()) {
            return;
        }
        http_response_code($status);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
    }
}
