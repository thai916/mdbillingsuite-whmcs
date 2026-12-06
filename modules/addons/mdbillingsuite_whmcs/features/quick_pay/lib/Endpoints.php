<?php
/**
 * MD Quick Pay — guest pay page and webhook receiver logic (called from pay.php / webhook.php).
 */

namespace MdBillingSuite\QuickPay;

use WHMCS\Database\Capsule;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class Page
{
    public static function render(int $status, string $title, string $bodyHtml): void
    {
        Security::sendGuestHeaders($status);
        if ($status === 429 || $status === 503) {
            header('Retry-After: 60');
        }
        $company = Security::e((string) \WHMCS\Config\Setting::getValue('CompanyName'));
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer">'
            . '<title>' . Security::e($title) . '</title><style>'
            . 'body{margin:0;background:#f4f6f8;font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#222}'
            . '.card{max-width:440px;margin:8vh auto;background:#fff;border-radius:8px;padding:28px;box-shadow:0 2px 12px rgba(0,0,0,.08)}'
            . 'h1{font-size:1.25rem;margin:0 0 12px}p{line-height:1.5;margin:8px 0}.amt{font-size:1.8rem;font-weight:700;margin:14px 0}'
            . 'button{background:#3395ff;color:#fff;border:0;border-radius:4px;padding:12px 24px;font-size:1rem;font-weight:600;cursor:pointer;width:100%}'
            . '.muted{color:#666;font-size:.85rem}a{color:#3395ff}'
            . '</style></head><body><div class="card">' . $bodyHtml
            . '<p class="muted" style="margin-top:20px">' . $company . '</p></div></body></html>';
    }

    public static function message(int $status, string $title, string $text, bool $clientAreaLink = false): void
    {
        $body = '<h1>' . Security::e($title) . '</h1><p>' . Security::e($text) . '</p>';
        if ($clientAreaLink) {
            $body .= '<p><a href="' . Security::e(Urls::clientArea()) . '">Go to the client area</a></p>';
        }
        self::render($status, $title, $body);
    }
}

final class PayEndpoint
{
    public static function handle(): void
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
            header('Allow: GET, HEAD, POST');
            Page::message(405, 'Not allowed', 'This request is not supported.');
            return;
        }
        try {
            self::dispatch($method);
        } catch (\Throwable $e) {
            Log::activity('Pay page error: ' . get_class($e));
            Page::message(503, 'Temporarily unavailable', 'We could not process this request right now. Please try again in a few minutes.', true);
        }
    }

    private static function dispatch(string $method): void
    {
        if (!Settings::isInstalled()) {
            Page::message(503, 'Temporarily unavailable', 'Online payment is not available right now.', true);
            return;
        }
        $ip = RateLimiter::clientBucket();
        if (!RateLimiter::hit('req:' . $ip, 300, 600)) {
            Page::message(429, 'Too many requests', 'Please wait a few minutes and try again.');
            return;
        }
        $token = $method === 'POST' ? ($_POST['token'] ?? '') : ($_GET['token'] ?? '');
        $ref = TokenService::resolve($token);
        if ($ref === null) {
            if (!RateLimiter::hit('bad:' . $ip, 20, 600)) {
                Page::message(429, 'Too many requests', 'Please wait a few minutes and try again.');
                return;
            }
            Page::message(404, 'Link not valid', 'This payment link is not valid.');
            return;
        }

        $facts = InvoiceService::facts($ref['invoice_id']);
        if ($facts['found'] && $facts['userId'] !== $ref['client_id']) {
            Page::message(404, 'Link not valid', 'This payment link is not valid.');
            return;
        }
        $code = InvoiceService::eligibility($facts);
        $generic = 'This invoice cannot be paid through this link. Please log in to your client area or contact us.';
        switch ($code) {
            case Eligibility::OK:
                break;
            case Eligibility::PAID:
                Page::message(200, 'Invoice paid', 'This invoice has already been paid. No further payment is required.');
                return;
            case Eligibility::NO_BALANCE:
                Page::message(200, 'Nothing to pay', 'There is no outstanding balance on this invoice.');
                return;
            case Eligibility::NOT_FOUND:
                Page::message(404, 'Link not valid', 'This payment link is not valid.');
                return;
            default:
                Page::message(200, 'Payment not available', $generic, true);
                return;
        }
        if (!self::paymentsAvailable()) {
            Page::message(503, 'Temporarily unavailable', 'Online payment is temporarily unavailable. Please log in to your client area or contact us.', true);
            return;
        }

        $secret = Secrets::get('token_secret');
        if ($secret === null) {
            Page::message(503, 'Temporarily unavailable', 'Online payment is not available right now.', true);
            return;
        }

        if ($method !== 'POST') {
            self::confirmPage($ref, $facts, $secret);
            return;
        }

        // POST: the only operation that may create a Razorpay payment link.
        if (!Security::csrfVerify($secret, $ref['token_hash'], $_POST['csrf'] ?? '')) {
            Page::message(400, 'Page expired', 'This page has expired. Please open the payment link from your email again.');
            return;
        }
        if (!RateLimiter::hit('create:' . $ref['token_hash'], 10, 3600) || !RateLimiter::hit('createip:' . $ip, 30, 3600)) {
            Page::message(429, 'Too many requests', 'Please wait a while before trying again.');
            return;
        }
        $result = LinkService::startPayment($ref['invoice_id'], $ref['client_id']);
        switch ($result['code']) {
            case 'redirect':
                $url = Security::validRazorpayUrl($result['url'] ?? null);
                if ($url === null) {
                    Page::message(503, 'Temporarily unavailable', 'We could not start the payment. Please try again shortly.', true);
                    return;
                }
                Security::sendGuestHeaders(303);
                header('Location: ' . $url, true, 303);
                return;
            case Eligibility::PAID:
                Page::message(200, 'Invoice paid', 'This invoice has already been paid. No further payment is required.');
                return;
            case 'verifying':
                Page::message(200, 'Payment being verified', 'We have received a payment for this invoice and are verifying it. No further action is needed.');
                return;
            case 'busy':
                Page::message(503, 'Please try again', 'Your payment page is being prepared. Please wait a moment and click the payment link again.');
                return;
            case 'disabled':
            case 'unavailable':
                Page::message(503, 'Temporarily unavailable', 'Online payment is temporarily unavailable. Please log in to your client area or contact us.', true);
                return;
            default:
                Page::message(200, 'Payment not available', $generic, true);
        }
    }

    private static function paymentsAvailable(): bool
    {
        if (!Settings::enabled()) {
            return false;
        }
        $creds = Services::gatewayConfig()->credentials();
        return $creds !== null && !($creds->env() === 'test' && !Settings::allowTestKeys());
    }

    private static function confirmPage(array $ref, array $facts, string $secret): void
    {
        $csrf = Security::csrfIssue($secret, $ref['token_hash']);
        $body = '<h1>Pay invoice #' . Security::e($facts['number']) . '</h1>'
            . '<div class="amt">' . Security::e(Money::display($facts['balancePaise'])) . '</div>'
            . '<p>Amount due. You will be taken to Razorpay\'s secure payment page where you can pay by UPI, net banking or card.</p>'
            . '<form method="post" action="' . Security::e(strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?')) . '">'
            . '<input type="hidden" name="token" value="' . Security::e((string) ($_GET['token'] ?? '')) . '">'
            . '<input type="hidden" name="csrf" value="' . Security::e($csrf) . '">'
            . '<button type="submit">Continue to Payment</button></form>'
            . '<p class="muted">We never see your card or bank details.</p>';
        Page::render(200, 'Pay invoice', $body);
    }
}

final class WebhookEndpoint
{
    private const EVENTS = ['payment_link.paid', 'payment_link.partially_paid', 'payment_link.cancelled', 'payment_link.expired'];
    private const MAX_BODY = 1048576;

    private static function respond(int $status, string $result): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
        }
        echo json_encode(['status' => $result]);
    }

    /**
     * @param string|null $rawBody overridable only for in-process tests of the handler body
     */
    public static function handle(?string $rawBody = null): void
    {
        try {
            self::process($rawBody);
        } catch (RetryLater | LockTimeout $e) {
            self::respond(503, 'retry'); // Razorpay will redeliver; cron also recovers
        } catch (\Throwable $e) {
            Log::activity('Webhook error: ' . get_class($e));
            self::respond(500, 'error');
        }
    }

    private static function process(?string $rawBody): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            self::respond(405, 'method_not_allowed');
            return;
        }
        $raw = $rawBody ?? (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($raw) > self::MAX_BODY) {
            self::respond(413, 'too_large');
            return;
        }
        if (!Settings::isInstalled()) {
            self::respond(503, 'inactive');
            return;
        }
        $secret = Secrets::get('webhook_secret');
        if ($secret === null) {
            self::respond(503, 'not_configured');
            return;
        }
        if (!Security::webhookSignatureValid($raw, $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '', $secret)) {
            if (RateLimiter::hit('badsig:' . RateLimiter::clientBucket(), 5, 600)) {
                Log::activity('Webhook rejected: invalid signature');
            }
            self::respond(401, 'invalid_signature');
            return;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            self::respond(400, 'invalid_json');
            return;
        }
        $event = (string) ($data['event'] ?? '');
        $linkId = $data['payload']['payment_link']['entity']['id'] ?? null;
        if (!in_array($event, self::EVENTS, true) || !is_string($linkId) || !preg_match('/^plink_[A-Za-z0-9]{6,40}$/', $linkId)) {
            self::respond(200, 'ignored');
            return;
        }
        $link = Capsule::table('mod_md_quickpay_links')->where('rzp_link_id', $linkId)->first();
        if (!$link) {
            self::respond(200, 'ignored'); // not created by MD Quick Pay
            return;
        }
        $creds = Services::gatewayConfig()->credentials();
        if ($creds === null) {
            self::respond(503, 'gateway_unavailable');
            return;
        }
        if ($creds->env() !== $link->env) {
            Log::activity("Webhook for link {$linkId} ignored: environment differs from the active Razorpay keys.");
            self::respond(200, 'ignored');
            return;
        }
        $hints = [];
        $pid = $data['payload']['payment']['entity']['id'] ?? null;
        if (is_string($pid) && in_array($event, ['payment_link.paid', 'payment_link.partially_paid'], true)) {
            $hints[] = $pid;
        }
        $client = new RazorpayClient(Services::transport(), $creds);
        LinkService::refresh($link, $client, $hints);
        self::respond(200, 'ok');
    }
}
