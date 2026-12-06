<?php
/**
 * Test doubles. NEVER packaged. Nothing here talks to the network or to a real gateway.
 *
 * MockGatewayConfig  - isolated stand-in for the (absent) official Razorpay module's configuration.
 * MockRazorpay       - stateful in-memory Razorpay API (payment links, payments, orders).
 */

use MdBillingSuite\QuickPay\Credentials;
use MdBillingSuite\QuickPay\GatewayConfig;
use MdBillingSuite\QuickPay\Transport;
use MdBillingSuite\QuickPay\TransportResult;

final class MockGatewayConfig implements GatewayConfig
{
    public bool $active = true;
    public string $env = 'live';
    public string $module = 'razorpay';

    public function moduleName(): string
    {
        return $this->module;
    }

    public function credentials(): ?Credentials
    {
        return $this->active ? new Credentials('rzp_' . $this->env . '_MockKey00000001', 'mock-not-a-real-secret') : null;
    }

    public function unavailableReason(): string
    {
        return $this->active ? '' : 'mock: gateway disabled';
    }
}

final class MockRazorpay implements Transport
{
    public array $links = [];
    public array $payments = [];
    public array $calls = [];
    /** @var array<string,string> e.g. 'POST /payment_links' => 'timeout_after_create' */
    public array $inject = [];
    public int $unreachable = 0; // number of upcoming calls that fail with a timeout
    private int $seq = 0;
    public int $now;

    public function __construct()
    {
        $this->now = time();
    }

    private function id(string $prefix): string
    {
        return $prefix . substr(strtoupper(bin2hex(random_bytes(8))), 0, 14) . (++$this->seq);
    }

    /** @var string[] route name of every call made (create|cancel|fetch_link|find|fetch_payment|order_payments) */
    public array $routes = [];

    public function count(string $needle): int
    {
        return count(array_filter($this->calls, fn($c) => strpos($c, $needle) === 0));
    }

    /** Number of calls made to one named route. */
    public function n(string $route): int
    {
        return count(array_filter($this->routes, fn($r) => $r === $route));
    }

    /** When set, state is shared between PHP processes (concurrency tests). */
    public ?string $stateFile = null;
    public int $latencyMs = 0;

    public function send(string $method, string $url, ?array $json, Credentials $c): TransportResult
    {
        if ($this->latencyMs > 0) {
            usleep($this->latencyMs * 1000);
        }
        if ($this->stateFile === null) {
            return $this->dispatch($method, $url, $json);
        }
        $fp = fopen($this->stateFile, 'c+');
        flock($fp, LOCK_EX);
        try {
            $raw = stream_get_contents($fp);
            if ($raw !== '' && $raw !== false) {
                $s = unserialize($raw, ['allowed_classes' => false]);
                $this->links = $s['links'];
                $this->payments = $s['payments'];
                $this->seq = $s['seq'];
            }
            return $this->dispatch($method, $url, $json);
        } finally {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, serialize(['links' => $this->links, 'payments' => $this->payments, 'seq' => $this->seq]));
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function dispatch(string $method, string $url, ?array $json): TransportResult
    {
        $path = substr($url, strlen('https://api.razorpay.com/v1'));
        $this->calls[] = $method . ' ' . strtok($path, '?');
        $this->routes[] = $this->routeName($method, $path);
        if ($this->unreachable > 0) {
            $this->unreachable--;
            return new TransportResult(0, null, 'timeout');
        }
        $key = $method . ' ' . strtok($path, '?');
        $mode = $this->inject[$key] ?? null;
        $route = $this->routeName($method, $path);
        if (($this->failRoutes[$route] ?? 0) > 0) {
            $this->failRoutes[$route]--;
            return new TransportResult(0, null, 'timeout');
        }
        if (isset($this->statusRoutes[$route])) {
            [$st, $desc] = $this->statusRoutes[$route];
            return $this->err($st, $desc);
        }

        if ($method === 'POST' && $path === '/payment_links') {
            return $this->create((array) $json, $mode);
        }
        if (preg_match('#^/payment_links/(plink_[A-Za-z0-9]+)/cancel$#', $path, $m) && $method === 'POST') {
            return $this->cancel($m[1]);
        }
        if (preg_match('#^/payment_links/(plink_[A-Za-z0-9]+)$#', $path, $m) && $method === 'GET') {
            return isset($this->links[$m[1]]) ? new TransportResult(200, $this->view($m[1])) : $this->err(404, 'The id provided does not exist');
        }
        if (strpos($path, '/payment_links?reference_id=') === 0 && $method === 'GET') {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $out = [];
            foreach ($this->links as $id => $l) {
                if (($l['reference_id'] ?? '') === ($q['reference_id'] ?? null)) {
                    $out[] = $this->view($id);
                }
            }
            return new TransportResult(200, ['payment_links' => $out]);
        }
        if (preg_match('#^/payments/(pay_[A-Za-z0-9]+)$#', $path, $m) && $method === 'GET') {
            return isset($this->payments[$m[1]]) ? new TransportResult(200, $this->payments[$m[1]]) : $this->err(400, 'The id provided does not exist');
        }
        if (preg_match('#^/orders/(order_[A-Za-z0-9]+)/payments$#', $path, $m) && $method === 'GET') {
            $items = array_values(array_filter($this->payments, fn($p) => $p['order_id'] === $m[1]));
            return new TransportResult(200, ['entity' => 'collection', 'count' => count($items), 'items' => $items]);
        }
        return $this->err(404, 'mock: unknown route ' . $key);
    }

    /** @var array<string,int> route => number of upcoming calls that time out (create|cancel|fetch_link|find|fetch_payment|order_payments) */
    public array $failRoutes = [];
    /** @var array<string,array{0:int,1:string}> route => fixed HTTP error for every call */
    public array $statusRoutes = [];

    private function routeName(string $method, string $path): string
    {
        $p = strtok($path, '?');
        if ($method === 'POST' && $p === '/payment_links') {
            return 'create';
        }
        if (preg_match('#/cancel$#', $p)) {
            return 'cancel';
        }
        if ($p === '/payment_links') {
            return 'find';
        }
        if (strpos($p, '/payment_links/') === 0) {
            return 'fetch_link';
        }
        if (strpos($p, '/orders/') === 0) {
            return 'order_payments';
        }
        return 'fetch_payment';
    }

    private function err(int $status, string $desc): TransportResult
    {
        return new TransportResult($status, ['error' => ['code' => 'BAD_REQUEST_ERROR', 'description' => $desc]]);
    }

    private function create(array $p, ?string $mode): TransportResult
    {
        if ($mode === 'timeout_before_create') {
            return new TransportResult(0, null, 'timeout'); // nothing was created
        }
        foreach ($this->links as $l) {
            if (($l['reference_id'] ?? '') === ($p['reference_id'] ?? '')) {
                return $this->err(400, 'Payment link creation with reference ID already attempted');
            }
        }
        $id = $this->id('plink_');
        $this->links[$id] = [
            'id' => $id, 'amount' => $p['amount'], 'amount_paid' => 0, 'currency' => $p['currency'],
            'accept_partial' => (bool) ($p['accept_partial'] ?? false), 'reference_id' => $p['reference_id'],
            'description' => $p['description'] ?? '', 'expire_by' => $p['expire_by'] ?? 0, 'expired_at' => 0, 'cancelled_at' => 0,
            'notes' => $p['notes'] ?? null, 'notify' => $p['notify'] ?? [], 'reminder_enable' => $p['reminder_enable'] ?? false,
            'short_url' => 'https://rzp.io/rzp/' . substr($id, 6, 8), 'status' => 'created', 'order_id' => $this->id('order_'),
            'created_at' => $this->now, 'updated_at' => $this->now, '_request' => $p,
        ];
        if ($mode === 'timeout_after_create') {
            return new TransportResult(0, null, 'timeout'); // created, but the caller never learns
        }
        if ($mode === 'bad_url') {
            $this->links[$id]['short_url'] = 'https://evil.example.com/pay';
        }
        if ($mode === 'wrong_amount') {
            $this->links[$id]['amount'] = $p['amount'] + 100;
        }
        return new TransportResult(200, $this->view($id));
    }

    private function cancel(string $id): TransportResult
    {
        if (!isset($this->links[$id])) {
            return $this->err(404, 'The id provided does not exist');
        }
        $s = $this->links[$id]['status'];
        if ($s !== 'created') {
            return $this->err(400, "Payment link can not be cancelled in {$s} state");
        }
        $this->links[$id]['status'] = 'cancelled';
        $this->links[$id]['cancelled_at'] = $this->now;
        return new TransportResult(200, $this->view($id));
    }

    private function view(string $id): array
    {
        $l = $this->links[$id];
        unset($l['_request']);
        $l['payments'] = [];
        foreach ($this->payments as $p) {
            if ($p['order_id'] === $l['order_id'] && $p['status'] === 'captured') {
                $l['payments'][] = ['payment_id' => $p['id'], 'amount' => $p['amount'], 'status' => 'captured', 'method' => $p['method'], 'plink_id' => $id];
            }
        }
        if ($this->inject['payments_hidden'] ?? false) {
            $l['payments'] = []; // Razorpay's list responses do not always include payments
        }
        return $l;
    }

    // ---- test controls -------------------------------------------------------------------

    public function pay(string $linkId, ?int $amount = null, array $o = []): string
    {
        $l = &$this->links[$linkId];
        $amount = $amount ?? $l['amount'];
        $pid = $this->id('pay_');
        $this->payments[$pid] = array_merge([
            'id' => $pid, 'entity' => 'payment', 'amount' => $amount, 'currency' => 'INR', 'status' => 'captured', 'captured' => true,
            'order_id' => $l['order_id'], 'method' => 'upi', 'fee' => (int) round($amount * 0.02), 'tax' => 0,
            'created_at' => $this->now - 30, 'invoice_id' => null, 'notes' => [],
        ], $o);
        if (($this->payments[$pid]['status'] ?? '') === 'captured') {
            $l['amount_paid'] += $amount;
            $l['status'] = $l['amount_paid'] >= $l['amount'] ? 'paid' : 'partially_paid';
        }
        unset($l);
        $this->persist();
        return $pid;
    }

    public function expire(string $linkId): void
    {
        $this->links[$linkId]['status'] = 'expired';
        $this->links[$linkId]['expired_at'] = $this->now;
        $this->persist();
    }

    /** Write the in-memory state to the shared file (no-op unless a state file is configured). */
    public function persist(): void
    {
        if ($this->stateFile !== null) {
            file_put_contents($this->stateFile, serialize(['links' => $this->links, 'payments' => $this->payments, 'seq' => $this->seq]), LOCK_EX);
        }
    }

    public function reload(): void
    {
        if ($this->stateFile !== null && is_file($this->stateFile)) {
            $s = unserialize((string) file_get_contents($this->stateFile), ['allowed_classes' => false]);
            $this->links = $s['links'];
            $this->payments = $s['payments'];
            $this->seq = $s['seq'];
        }
    }

    public function firstLinkId(): ?string
    {
        return array_key_first($this->links);
    }

    /** Webhook body shaped like Razorpay's documented payment_link.* payloads. */
    public function webhookBody(string $event, string $linkId, ?string $paymentId = null): string
    {
        $payload = ['payment_link' => ['entity' => $this->view($linkId)]];
        if ($paymentId !== null) {
            $payload['payment'] = ['entity' => $this->payments[$paymentId]];
            $payload['order'] = ['entity' => ['id' => substr($this->links[$linkId]['order_id'], 6), 'notes' => []]];
        }
        return json_encode(['entity' => 'event', 'account_id' => 'acc_MOCK', 'event' => $event, 'contains' => array_keys($payload), 'payload' => $payload, 'created_at' => $this->now]);
    }

    public static function sign(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }
}
