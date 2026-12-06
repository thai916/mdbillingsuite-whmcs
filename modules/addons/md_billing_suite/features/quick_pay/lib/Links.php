<?php
/**
 * MD Quick Pay — Razorpay Payment Link lifecycle.
 *
 * Invariant: at most one non-terminal link per invoice (links.active = 1).
 * Terminal statuses: paid, cancelled, expired, failed (active = NULL).
 * Hooks only *queue* work (DB writes); Razorpay API calls happen in guest requests,
 * the webhook, or cron.
 */

namespace MdBillingSuite\QuickPay;

use WHMCS\Database\Capsule;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class LinkService
{
    private const T = 'mod_md_quickpay_links';
    public const NON_TERMINAL = ['creating', 'created', 'uncertain', 'cancel_pending', 'partially_paid'];
    private const BACKOFF = [600, 1800, 7200, 21600, 86400];
    private const MIN_REMAINING_FOR_REUSE = 3600;

    public static function ts(?int $t = null): string
    {
        return date('Y-m-d H:i:s', $t ?? Services::now());
    }

    public static function backoff(int $attempts): int
    {
        return self::BACKOFF[min(max($attempts, 0), count(self::BACKOFF) - 1)];
    }

    public static function siteTag(): string
    {
        $host = (string) parse_url((string) \WHMCS\Config\Setting::getValue('SystemURL'), PHP_URL_HOST);
        return substr(hash('sha256', strtolower($host)), 0, 6);
    }

    public static function reference(int $rowId, string $env): string
    {
        return 'mdqp' . ($env === 'test' ? 't' : 'l') . '_' . self::siteTag() . '_' . $rowId;
    }

    public static function get(int $id): ?object
    {
        return Capsule::table(self::T)->where('id', $id)->first() ?: null;
    }

    public static function liveLink(int $invoiceId): ?object
    {
        return Capsule::table(self::T)->where('invoice_id', $invoiceId)->where('active', 1)->first() ?: null;
    }

    private static function update(int $id, array $fields): ?object
    {
        $fields['updated_at'] = self::ts();
        Capsule::table(self::T)->where('id', $id)->update($fields);
        return self::get($id);
    }

    private static function terminal(int $id, string $status, array $extra = []): ?object
    {
        return self::update($id, array_merge($extra, ['status' => $status, 'active' => null, 'next_check_at' => null]));
    }

    private static function validLinkId($id): bool
    {
        return is_string($id) && (bool) preg_match('/^plink_[A-Za-z0-9]{6,40}$/', $id);
    }

    // ------------------------------------------------------------------ guest payment start

    /**
     * Called from pay.php (POST) for a validated token. Everything happens under the
     * invoice lock so concurrent clicks cannot create two live links.
     *
     * @return array{code:string,url?:string}
     *   codes: redirect | busy | verifying | disabled | unavailable | <Eligibility code>
     */
    public static function startPayment(int $invoiceId, int $tokenClientId): array
    {
        try {
            return Lock::invoice($invoiceId, function () use ($invoiceId, $tokenClientId) {
                return self::startPaymentLocked($invoiceId, $tokenClientId);
            });
        } catch (LockTimeout $e) {
            return ['code' => 'busy'];
        } catch (RetryLater $e) {
            return ['code' => 'busy'];
        }
    }

    private static function startPaymentLocked(int $invoiceId, int $tokenClientId): array
    {
        $facts = InvoiceService::facts($invoiceId);
        $elig = InvoiceService::eligibility($facts);
        if ($elig !== Eligibility::OK) {
            return ['code' => $elig];
        }
        if ($facts['userId'] !== $tokenClientId) {
            return ['code' => Eligibility::NOT_FOUND];
        }
        if (!Settings::enabled()) {
            return ['code' => 'disabled'];
        }
        $creds = Services::gatewayConfig()->credentials();
        if ($creds === null || ($creds->env() === 'test' && !Settings::allowTestKeys())) {
            return ['code' => 'unavailable'];
        }
        $client = new RazorpayClient(Services::transport(), $creds);
        $env = $creds->env();

        $live = self::liveLink($invoiceId);
        if ($live && $live->status === 'creating') {
            // We hold the invoice lock, so nobody is mid-create: a previous request died.
            $live = self::update((int) $live->id, ['status' => 'uncertain']);
        }
        if ($live && $live->status === 'uncertain') {
            $live = self::resolveUncertain($live, $client);
        }
        if ($live && $live->status === 'cancel_pending') {
            $live = self::cancelNow($live, $client);
        }
        if ($live && in_array($live->status, ['created', 'partially_paid'], true)) {
            $live = self::refresh($live, $client); // never redirect to a link we have not just verified
            if ($live->status === 'paid' || $live->status === 'partially_paid') {
                $after = InvoiceService::facts($invoiceId);
                return ['code' => $after['status'] === 'Paid' ? Eligibility::PAID : 'verifying'];
            }
            if ($live->status === 'created') {
                if (self::reusable($live, $facts, $env)) {
                    return ['code' => 'redirect', 'url' => (string) $live->short_url];
                }
                $live = self::queueCancel($live, 'amount_or_env_changed');
                $live = self::cancelNow($live, $client);
            }
        }
        if ($live && in_array($live->status, self::NON_TERMINAL, true)) {
            return ['code' => 'busy']; // old link could not be confirmed cancelled: never create a second payable link
        }

        // The facts may have changed while we were verifying/cancelling.
        $facts = InvoiceService::facts($invoiceId);
        if (InvoiceService::eligibility($facts) !== Eligibility::OK) {
            return ['code' => InvoiceService::eligibility($facts)];
        }
        return self::create($invoiceId, $facts, $env, $client);
    }

    private static function reusable(object $link, array $facts, string $env): bool
    {
        return (int) $link->amount_paise === $facts['balancePaise']
            && $link->currency === 'INR'
            && $link->env === $env
            && $link->rzp_link_id !== null
            && Security::validRazorpayUrl($link->short_url) !== null
            && ((int) $link->expire_by - Services::now()) >= self::MIN_REMAINING_FOR_REUSE
            && $link->cancel_reason === null;
    }

    private static function create(int $invoiceId, array $facts, string $env, RazorpayClient $client): array
    {
        $now = Services::now();
        $amount = $facts['balancePaise'];
        $expireBy = $now + Settings::expiryDays() * 86400;
        try {
            $rowId = (int) Capsule::table(self::T)->insertGetId([
                'invoice_id' => $invoiceId, 'client_id' => $facts['userId'], 'amount_paise' => $amount,
                'currency' => 'INR', 'env' => $env, 'status' => 'creating', 'active' => 1,
                'expire_by' => $expireBy, 'created_at' => self::ts(), 'updated_at' => self::ts(),
                'next_check_at' => self::ts($now + 600),
            ]);
        } catch (\Throwable $e) {
            return ['code' => 'busy']; // unique(invoice_id, active) tripped: another live link exists
        }
        $ref = self::reference($rowId, $env);
        Capsule::table(self::T)->where('id', $rowId)->update(['reference_id' => $ref]);

        $payload = RazorpayClient::buildCreatePayload($amount, $ref, 'Invoice #' . $facts['number'], $expireBy, $invoiceId);
        $res = $client->createLink($payload);
        Log::api('create_link', ['reference_id' => $ref, 'amount' => $amount], ['kind' => $res->kind, 'status' => $res->status]);

        switch ($res->kind) {
            case 'ok':
                $row = self::adopt(self::get($rowId), $res->data);
                return $row && $row->status === 'created'
                    ? ['code' => 'redirect', 'url' => (string) $row->short_url]
                    : ['code' => 'unavailable'];
            case 'duplicate_reference':
            case 'ambiguous':
                // Outcome unknown. Never blindly retry the create: look the reference up.
                $row = self::update($rowId, ['status' => 'uncertain']);
                $row = self::resolveUncertain($row, $client);
                if ($row && $row->status === 'created') {
                    return ['code' => 'redirect', 'url' => (string) $row->short_url];
                }
                return ['code' => 'busy'];
            default: // auth | rejected | not_found | transient
                self::terminal($rowId, 'failed', ['recon_status' => 'none']);
                Log::activity("Payment link creation failed for invoice #$invoiceId ({$res->kind}" . ($res->message !== '' ? ': ' . $res->message : '') . ')');
                return ['code' => 'unavailable'];
        }
    }

    /**
     * Take a Razorpay payment_link entity and bind it to our row after validating that
     * it really is the link we asked for.
     */
    private static function adopt(?object $row, array $d): ?object
    {
        if (!$row) {
            return null;
        }
        $id = $d['id'] ?? null;
        $url = Security::validRazorpayUrl($d['short_url'] ?? null);
        $ok = self::validLinkId($id)
            && $url !== null
            && (int) ($d['amount'] ?? -1) === (int) $row->amount_paise
            && strtoupper((string) ($d['currency'] ?? '')) === 'INR'
            && (string) ($d['reference_id'] ?? '') === (string) $row->reference_id;
        if (!$ok) {
            if (self::validLinkId($id)) {
                // A link exists at Razorpay but does not match: keep the id so it can be cancelled.
                return self::update((int) $row->id, ['rzp_link_id' => $id, 'status' => 'cancel_pending', 'cancel_reason' => 'invalid_response', 'next_check_at' => self::ts()]);
            }
            return self::terminal((int) $row->id, 'failed');
        }
        $fields = [
            'rzp_link_id' => $id,
            'rzp_order_id' => isset($d['order_id']) && is_string($d['order_id']) ? $d['order_id'] : null,
            'short_url' => $url,
            'status' => 'created',
            'expire_by' => isset($d['expire_by']) && (int) $d['expire_by'] > 0 ? (int) $d['expire_by'] : $row->expire_by,
            'next_check_at' => self::ts(Services::now() + 600),
            'check_attempts' => 0,
        ];
        $remote = (string) ($d['status'] ?? 'created');
        $row = self::update((int) $row->id, $fields);
        if ($remote !== 'created') {
            return self::applyRemoteStatus($row, $remote);
        }
        if ($row->cancel_reason !== null) {
            return self::update((int) $row->id, ['status' => 'cancel_pending', 'next_check_at' => self::ts()]);
        }
        return $row;
    }

    // ------------------------------------------------------------------ uncertain creates

    /** Resolve a create whose outcome is unknown by looking the unique reference up at Razorpay. */
    public static function resolveUncertain(object $link, RazorpayClient $client): ?object
    {
        if ($link->reference_id === null || $link->reference_id === '') {
            return self::terminal((int) $link->id, 'failed'); // died before any request could have been sent
        }
        $res = $client->findLinkByReference((string) $link->reference_id);
        if (!$res->ok()) {
            return self::update((int) $link->id, [
                'check_attempts' => (int) $link->check_attempts + 1,
                'next_check_at' => self::ts(Services::now() + self::backoff((int) $link->check_attempts)),
            ]);
        }
        foreach ((array) ($res->data['payment_links'] ?? []) as $cand) {
            if (is_array($cand) && (string) ($cand['reference_id'] ?? '') === (string) $link->reference_id) {
                return self::adopt($link, $cand);
            }
        }
        // Nothing there. Give a slow create ten minutes, then close the row but keep
        // watching for a late-appearing orphan (see Cron).
        if (Services::now() - strtotime((string) $link->created_at) > 600) {
            return self::terminal((int) $link->id, 'failed', ['recon_status' => 'orphan_watch', 'check_attempts' => 0, 'next_check_at' => self::ts(Services::now() + 3600)]);
        }
        return self::update((int) $link->id, ['next_check_at' => self::ts(Services::now() + 120)]);
    }

    /**
     * A closed ("failed") create later turned out to exist at Razorpay. It is not live in
     * our model (active stays NULL) but must be cancelled and its payments tracked.
     */
    public static function adoptOrphan(object $link, array $d): void
    {
        $id = $d['id'] ?? null;
        if (!self::validLinkId($id)) {
            return;
        }
        self::update((int) $link->id, [
            'rzp_link_id' => $id,
            'rzp_order_id' => isset($d['order_id']) && is_string($d['order_id']) ? $d['order_id'] : null,
            'short_url' => Security::validRazorpayUrl($d['short_url'] ?? null),
            'status' => 'cancel_pending', 'cancel_reason' => 'orphan', 'recon_status' => 'orphan_found',
            'next_check_at' => self::ts(),
        ]);
        Log::activity("Late-appearing Razorpay link {$id} adopted for invoice #{$link->invoice_id}; cancelling.");
    }

    // ------------------------------------------------------------------ cancellation

    /** DB-only: mark a live link obsolete. Safe to call from WHMCS hooks. */
    public static function markObsolete(int $invoiceId, string $reason): int
    {
        $n = 0;
        foreach (Capsule::table(self::T)->where('invoice_id', $invoiceId)->where('active', 1)->get() as $link) {
            if (in_array($link->status, ['created', 'partially_paid'], true)) {
                self::queueCancel($link, $reason);
                $n++;
            } elseif (in_array($link->status, ['creating', 'uncertain'], true) && $link->cancel_reason === null) {
                self::update((int) $link->id, ['cancel_reason' => substr($reason, 0, 40)]);
                $n++;
            }
        }
        return $n;
    }

    /**
     * Defence in depth for missed hooks (direct DB edits, unusual admin paths): is a live link
     * still consistent with its invoice? If not it is queued for cancellation.
     */
    public static function reviewObsolescence(object $link): bool
    {
        $facts = InvoiceService::facts((int) $link->invoice_id);
        $obsolete = !$facts['found']
            || !in_array($facts['status'], ['Unpaid', 'Overdue'], true)
            || strtolower($facts['paymentMethod']) !== strtolower(Services::gatewayConfig()->moduleName())
            || $facts['balancePaise'] !== (int) $link->amount_paise
            || $facts['userId'] !== (int) $link->client_id;
        if ($obsolete) {
            self::markObsolete((int) $link->invoice_id, 'invoice_changed');
        }
        return $obsolete;
    }

    public static function queueCancel(object $link, string $reason): ?object
    {
        return self::update((int) $link->id, [
            'status' => 'cancel_pending', 'cancel_reason' => substr($reason, 0, 40), 'next_check_at' => self::ts(),
        ]);
    }

    /** Try to cancel at Razorpay now. Returns the refreshed row (terminal when confirmed). */
    public static function cancelNow(object $link, RazorpayClient $client): ?object
    {
        if ($link->rzp_link_id === null) {
            return $link->status === 'uncertain' ? $link : self::terminal((int) $link->id, 'cancelled');
        }
        $res = $client->cancelLink((string) $link->rzp_link_id);
        Log::api('cancel_link', ['link' => $link->rzp_link_id], ['kind' => $res->kind, 'status' => $res->status]);
        switch ($res->kind) {
            case 'ok':
                return self::terminal((int) $link->id, 'cancelled', ['recon_status' => $link->recon_status]);
            case 'not_found':
                return self::terminal((int) $link->id, 'cancelled');
            case 'already_final':
            case 'rejected':
                // Probably already paid/cancelled/expired: learn the truth (this also reconciles a payment).
                try {
                    return self::refresh($link, $client);
                } catch (RetryLater $e) {
                    break;
                }
        }
        return self::update((int) $link->id, [
            'check_attempts' => (int) $link->check_attempts + 1,
            'next_check_at' => self::ts(Services::now() + self::backoff((int) $link->check_attempts)),
        ]);
    }

    // ------------------------------------------------------------------ refresh / reconcile

    /**
     * Re-read the link from Razorpay, process any captured payments and sync status.
     *
     * @param string[] $hintPaymentIds payment ids named by a (verified) webhook
     * @throws RetryLater when Razorpay cannot be read right now
     */
    public static function refresh(object $link, RazorpayClient $client, array $hintPaymentIds = []): object
    {
        if ($link->rzp_link_id === null) {
            return $link;
        }
        $res = $client->fetchLink((string) $link->rzp_link_id);
        if (!$res->ok()) {
            self::update((int) $link->id, [
                'check_attempts' => (int) $link->check_attempts + 1,
                'next_check_at' => self::ts(Services::now() + self::backoff((int) $link->check_attempts)),
            ]);
            throw new RetryLater('Payment link could not be fetched (' . $res->kind . ')');
        }
        $d = $res->data;
        if (($d['id'] ?? null) !== $link->rzp_link_id
            || (int) ($d['amount'] ?? -1) !== (int) $link->amount_paise
            || strtoupper((string) ($d['currency'] ?? '')) !== 'INR') {
            Log::activity("Razorpay link {$link->rzp_link_id} does not match local record (invoice #{$link->invoice_id}); flagged.");
            return self::update((int) $link->id, ['recon_status' => 'mismatch', 'next_check_at' => null]);
        }
        $orderId = isset($d['order_id']) && is_string($d['order_id']) && $d['order_id'] !== '' ? $d['order_id'] : $link->rzp_order_id;
        if ($orderId !== $link->rzp_order_id) {
            $link = self::update((int) $link->id, ['rzp_order_id' => $orderId]);
        }
        $remote = (string) ($d['status'] ?? '');

        $hints = array_values(array_unique(array_filter($hintPaymentIds, 'is_string')));
        $listed = [];
        foreach ((array) ($d['payments'] ?? []) as $p) {
            if (is_array($p) && isset($p['payment_id']) && is_string($p['payment_id']) && ($p['status'] ?? '') === 'captured') {
                $listed[] = $p['payment_id'];
            }
        }
        // Where Razorpay lists the link's captured payments, a hinted id must be among them.
        $paymentIds = $listed !== [] ? array_values(array_unique(array_merge(array_intersect($hints, $listed), $listed))) : $hints;
        if ($paymentIds === [] && in_array($remote, ['paid', 'partially_paid'], true) && $orderId) {
            $op = $client->fetchOrderPayments($orderId);
            if (!$op->ok()) {
                throw new RetryLater('Order payments could not be fetched');
            }
            foreach ((array) ($op->data['items'] ?? []) as $p) {
                if (is_array($p) && isset($p['id']) && is_string($p['id']) && ($p['status'] ?? '') === 'captured') {
                    $paymentIds[] = $p['id'];
                }
            }
        }
        foreach (array_values(array_unique($paymentIds)) as $pid) {
            PaymentProcessor::process(self::get((int) $link->id), $pid, $client);
        }

        $link = self::get((int) $link->id);
        $link = self::applyRemoteStatus($link, $remote);
        if ($link && in_array($link->status, self::NON_TERMINAL, true)) {
            $link = self::update((int) $link->id, [
                'last_checked_at' => self::ts(),
                'check_attempts' => (int) $link->check_attempts + 1,
                'next_check_at' => self::ts(Services::now() + self::backoff((int) $link->check_attempts)),
            ]);
        }
        return $link;
    }

    /** Map Razorpay's status to ours. A paid link is never downgraded. */
    private static function applyRemoteStatus(?object $link, string $remote): ?object
    {
        if (!$link || $link->status === 'paid') {
            return $link;
        }
        switch ($remote) {
            case 'paid':
                return self::terminal((int) $link->id, 'paid');
            case 'partially_paid':
                return $link->status === 'partially_paid' ? $link : self::update((int) $link->id, ['status' => 'partially_paid']);
            case 'cancelled':
                return in_array($link->status, ['cancelled', 'expired', 'failed'], true) ? $link : self::terminal((int) $link->id, 'cancelled');
            case 'expired':
                return in_array($link->status, ['cancelled', 'expired', 'failed'], true) ? $link : self::terminal((int) $link->id, 'expired');
            default:
                return $link;
        }
    }

    // ------------------------------------------------------------------ admin wind-down

    /** Queue every live link for cancellation (safe shutdown step). */
    public static function queueCancelAll(string $reason = 'wind_down'): int
    {
        $n = 0;
        foreach (Capsule::table(self::T)->where('active', 1)->get() as $link) {
            if (in_array($link->status, ['created', 'partially_paid'], true)) {
                self::queueCancel($link, $reason);
                $n++;
            } elseif (in_array($link->status, ['creating', 'uncertain'], true)) {
                self::update((int) $link->id, ['cancel_reason' => $reason, 'next_check_at' => self::ts()]);
                $n++;
            }
        }
        return $n;
    }
}
