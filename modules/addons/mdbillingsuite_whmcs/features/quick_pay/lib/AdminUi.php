<?php
/**
 * MD Quick Pay — minimal admin page (native WHMCS styling, no templates modified).
 */

namespace MdBillingSuite\QuickPay;

use WHMCS\Database\Capsule;

if (!defined('MDBS_QP_LIB')) {
    die('This file cannot be accessed directly');
}

final class AdminUi
{
    private const PERM_CONFIG = 'Configure Addon Modules';
    private const PERM_INVOICE = 'Manage Invoice';

    /** action => required permission */
    private const ACTIONS = [
        'reveal_secret' => self::PERM_CONFIG,
        'rotate_secret' => self::PERM_CONFIG,
        'queue_cancel_all' => self::PERM_CONFIG,
        'reconcile' => self::PERM_INVOICE,
        'recheck_link' => self::PERM_INVOICE,
        'retry_payment' => self::PERM_INVOICE,
        'resolve_payment' => self::PERM_INVOICE,
        'revoke_token' => self::PERM_INVOICE,
        'regenerate_token' => self::PERM_INVOICE,
    ];

    public static function adminId(): int
    {
        return (int) ($_SESSION['adminid'] ?? 0);
    }

    public static function can(string $permission): bool
    {
        $id = self::adminId();
        if ($id <= 0) {
            return false;
        }
        try {
            $admin = \WHMCS\User\Admin::find($id);
            return $admin !== null && (bool) $admin->hasPermission($permission);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function csrfField(): string
    {
        return '<input type="hidden" name="token" value="' . Security::e(function_exists('generate_token') ? generate_token('plain') : '') . '">';
    }

    private static function post(string $action, array $fields, string $label, string $class = 'btn-default btn-sm', string $confirm = ''): string
    {
        $h = '<form method="post" style="display:inline"' . ($confirm !== '' ? ' onsubmit="return confirm(' . Security::e(json_encode($confirm)) . ')"' : '') . '>'
            . self::csrfField() . '<input type="hidden" name="mdqp_action" value="' . Security::e($action) . '">';
        foreach ($fields as $k => $v) {
            $h .= '<input type="hidden" name="' . Security::e($k) . '" value="' . Security::e($v) . '">';
        }
        return $h . '<button type="submit" class="btn ' . Security::e($class) . '">' . Security::e($label) . '</button></form> ';
    }

    /** Executes a POST action. Returns [level, message] for display. */
    public static function perform(string $action, array $in): array
    {
        if (!isset(self::ACTIONS[$action])) {
            return ['danger', 'Unknown action.'];
        }
        try {
            // WHMCS aborts with an exception on a bad token; either way nothing is executed.
            $tokenOk = function_exists('check_token') && check_token('WHMCS.admin.default');
        } catch (\Throwable $e) {
            $tokenOk = false;
        }
        if (!$tokenOk) {
            return ['danger', 'Security token invalid or expired. Reload the page and try again.'];
        }
        if (!self::can(self::ACTIONS[$action])) {
            return ['danger', 'You do not have permission to do that.'];
        }
        $admin = self::adminId();
        try {
            switch ($action) {
                case 'reveal_secret':
                    Log::activity("Webhook secret revealed by admin #{$admin}.");
                    return ['info', 'The webhook secret is shown below. Copy it into the MD Quick Pay webhook in the Razorpay dashboard, then reload this page to hide it again.'];
                case 'rotate_secret':
                    Secrets::rotate('webhook_secret');
                    Log::activity("Webhook secret rotated by admin #{$admin}. Update it in the Razorpay dashboard.");
                    return ['warning', 'A new webhook secret was generated. Copy it into the MD Quick Pay webhook in the Razorpay dashboard now; until then incoming webhooks are rejected (cron still recovers payments).'];
                case 'queue_cancel_all':
                    $n = LinkService::queueCancelAll();
                    $stats = Cron::run(50, 40);
                    Log::activity("Wind-down: {$n} live link(s) queued for cancellation by admin #{$admin}.");
                    return ['info', "{$n} live link(s) queued; processed now: " . json_encode($stats) . '. Re-run until the live link count is zero.'];
                case 'reconcile':
                    return ['info', 'Reconciliation run: ' . json_encode(Cron::run(50, 40))];
                case 'recheck_link':
                    return ['info', 'Link status: ' . Cron::recheckLink((int) ($in['id'] ?? 0))];
                case 'retry_payment':
                    return ['info', 'Payment state: ' . PaymentProcessor::reprocess((int) ($in['id'] ?? 0), true)];
                case 'resolve_payment':
                    $ok = PaymentProcessor::markResolved((int) ($in['id'] ?? 0), $admin, (string) ($in['note'] ?? ''));
                    return $ok ? ['success', 'Marked as resolved.'] : ['danger', 'Only payments awaiting review can be resolved.'];
                case 'revoke_token':
                    $ok = TokenService::revoke((int) ($in['invoice'] ?? 0));
                    Log::activity('Payment URL revoked for invoice #' . (int) ($in['invoice'] ?? 0) . " by admin #{$admin}.");
                    return $ok ? ['success', 'Payment URL revoked.'] : ['info', 'Nothing to revoke.'];
                case 'regenerate_token':
                    $invoice = (int) ($in['invoice'] ?? 0);
                    $owner = (int) Capsule::table('tblinvoices')->where('id', $invoice)->value('userid');
                    $t = $owner > 0 ? TokenService::regenerate($invoice, $owner) : null;
                    Log::activity("Payment URL regenerated for invoice #{$invoice} by admin #{$admin}.");
                    return $t !== null ? ['success', 'A new payment URL was issued; the previous one no longer works.'] : ['danger', 'Could not issue a new URL.'];
            }
        } catch (RetryLater | LockTimeout $e) {
            return ['warning', 'Razorpay or the invoice lock was busy. Try again shortly.'];
        } catch (\Throwable $e) {
            Log::activity('Admin action failed: ' . $action . ' (' . get_class($e) . ')');
            return ['danger', 'The action failed. See the activity log.'];
        }
        return ['danger', 'Unhandled action.'];
    }

    public static function render(array $vars): string
    {
        $link = (string) ($vars['modulelink'] ?? 'addonmodules.php?module=mdbillingsuite_whmcs&feature=quick_pay');
        $notice = '';
        $reveal = null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['mdqp_action'])) {
            $action = (string) $_POST['mdqp_action'];
            [$level, $msg] = self::perform($action, $_POST);
            $notice = '<div class="alert alert-' . Security::e($level) . '">' . Security::e($msg) . '</div>';
            if ($action === 'reveal_secret' && $level !== 'danger') {
                $reveal = Secrets::get('webhook_secret');
            }
        }

        $out = $notice . self::statusPanel($reveal);
        $invoice = (int) ($_GET['invoice'] ?? 0);
        if ($invoice > 0) {
            $out .= self::invoicePanel($invoice, $link);
        }
        $out .= self::reviewPanel() . self::linksPanel($invoice);
        return $out;
    }

    private static function statusPanel(?string $revealed): string
    {
        $cfg = Services::gatewayConfig();
        $creds = $cfg->credentials();
        $live = (int) Capsule::table('mod_md_quickpay_links')->whereIn('status', LinkService::NON_TERMINAL)->count();
        $review = (int) Capsule::table('mod_md_quickpay_payments')->whereIn('state', ['needs_review', 'processing'])->count();
        $secret = Secrets::get('webhook_secret');

        $rows = [
            ['New payment links', Settings::enabled() ? '<span class="label label-success">Enabled</span>' : '<span class="label label-default">Disabled</span> (reconciliation still runs)'],
            ['Official Razorpay gateway', $creds
                ? '<span class="label label-success">Available</span> ' . Security::e($creds->maskedKeyId()) . ' — <strong>' . Security::e(strtoupper($creds->env())) . '</strong> mode'
                : '<span class="label label-danger">Unavailable</span> ' . Security::e($cfg->unavailableReason())],
            ['Test keys', Settings::allowTestKeys() ? 'allowed' . (Settings::applyTestPayments() ? ', test payments <strong>are applied to invoices</strong> (sandbox only!)' : ', test payments are only recorded') : 'refused'],
            ['Webhook URL', '<code>' . Security::e(Urls::webhook()) . '</code>' . (Settings::requireHttps() && strpos(Urls::webhook(), 'https://') !== 0 ? ' <span class="label label-warning">not HTTPS</span>' : '')],
            ['Webhook secret', $secret === null ? '<span class="label label-danger">missing</span>'
                : ($revealed !== null ? '<input type="text" readonly class="form-control input-inline" style="width:70%" value="' . Security::e($revealed) . '" onclick="this.select()">'
                    : '<code>' . Security::e(Secrets::mask($secret)) . '</code>')
                . ' ' . self::post('reveal_secret', [], 'Reveal') . self::post('rotate_secret', [], 'Rotate', 'btn-warning btn-sm', 'Rotating invalidates the secret configured in Razorpay until you update it. Continue?')],
            ['Razorpay events to subscribe', '<code>payment_link.paid</code> <code>payment_link.cancelled</code> <code>payment_link.expired</code>'],
            ['Live (non-terminal) links', (string) $live],
            ['Payments needing attention', $review > 0 ? '<span class="label label-danger">' . $review . '</span>' : '0'],
        ];
        $h = '<div class="panel panel-default"><div class="panel-heading"><strong>MD Quick Pay</strong> <span class="label label-warning">v' . Security::e(MDBS_VERSION) . ' Development Preview</span></div>'
            . '<table class="table"><tbody>';
        foreach ($rows as [$k, $v]) {
            $h .= '<tr><td style="width:240px"><strong>' . Security::e($k) . '</strong></td><td>' . $v . '</td></tr>';
        }
        $h .= '</tbody></table><div class="panel-footer">'
            . self::post('reconcile', [], 'Run reconciliation now', 'btn-primary btn-sm')
            . self::post('queue_cancel_all', [], 'Wind down: cancel all live links', 'btn-warning btn-sm', 'Cancel every outstanding Razorpay link? Customers will get a fresh link on their next click.')
            . ' <a class="btn btn-default btn-sm" href="systemactivitylog.php?description=MD+Quick+Pay">Activity log</a></div></div>';
        return $h;
    }

    private static function invoicePanel(int $invoice, string $link): string
    {
        $facts = InvoiceService::facts($invoice);
        $h = '<div class="panel panel-default"><div class="panel-heading">Invoice #' . $invoice . '</div><div class="panel-body">';
        if (!$facts['found']) {
            return $h . 'Invoice not found.</div></div>';
        }
        $code = InvoiceService::eligibility($facts);
        $h .= '<p>Status: <strong>' . Security::e($facts['status']) . '</strong>, outstanding ' . Security::e(Money::display($facts['balancePaise']))
            . ', payment method <code>' . Security::e($facts['paymentMethod']) . '</code>, currency ' . Security::e($facts['currency']) . '. Eligibility: <strong>' . Security::e($code) . '</strong>.</p>';
        $tokenStatus = TokenService::status($invoice);
        if ($code === Eligibility::OK && Settings::enabled()) {
            $token = TokenService::tokenFor($invoice, $facts['userId']);
            $url = $token !== null ? Urls::pay($token) : null;
            $h .= $url !== null
                ? '<p><input type="text" readonly class="form-control" value="' . Security::e($url) . '" onclick="this.select()"></p>'
                : '<p class="text-muted">No URL available (' . ($tokenStatus === 'revoked' ? 'revoked' : 'HTTPS required or secrets missing') . ').</p>';
        }
        $h .= self::post('revoke_token', ['invoice' => (string) $invoice], 'Revoke URL', 'btn-danger btn-sm', 'Revoke the permanent payment URL for this invoice?')
            . self::post('regenerate_token', ['invoice' => (string) $invoice], 'Issue new URL', 'btn-default btn-sm', 'Issue a new URL? The old one stops working.');
        return $h . '</div></div>';
    }

    private static function reviewPanel(): string
    {
        $rows = Capsule::table('mod_md_quickpay_payments')->whereIn('state', ['needs_review', 'processing'])->orderBy('id', 'desc')->limit(50)->get();
        $h = '<div class="panel panel-default"><div class="panel-heading">Payments needing attention</div>';
        if (count($rows) === 0) {
            return $h . '<div class="panel-body text-muted">None.</div></div>';
        }
        $h .= '<table class="table table-striped"><thead><tr><th>Payment</th><th>Invoice</th><th>Amount</th><th>State</th><th>Reason</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $h .= '<tr><td><code>' . Security::e($r->rzp_payment_id) . '</code><br><small>' . Security::e($r->env) . ' · ' . Security::e((string) $r->captured_at) . '</small></td>'
                . '<td><a href="invoices.php?action=edit&amp;id=' . (int) $r->invoice_id . '">#' . (int) $r->invoice_id . '</a></td>'
                . '<td>' . Security::e(Money::display((int) $r->amount_paise)) . '</td><td>' . Security::e($r->state) . '</td>'
                . '<td>' . Security::e((string) $r->review_reason) . '</td><td style="white-space:nowrap">'
                . self::post('retry_payment', ['id' => (string) $r->id], 'Retry')
                . '<form method="post" style="display:inline">' . self::csrfField() . '<input type="hidden" name="mdqp_action" value="resolve_payment">'
                . '<input type="hidden" name="id" value="' . (int) $r->id . '"><input type="text" name="note" placeholder="How was it handled?" class="form-control input-inline" style="width:160px;display:inline-block">'
                . ' <button class="btn btn-success btn-sm" type="submit">Mark resolved</button></form></td></tr>';
        }
        return $h . '</tbody></table></div>';
    }

    private static function linksPanel(int $invoice): string
    {
        $q = Capsule::table('mod_md_quickpay_links')->orderBy('id', 'desc')->limit(50);
        if ($invoice > 0) {
            $q->where('invoice_id', $invoice);
        }
        $rows = $q->get();
        $h = '<div class="panel panel-default"><div class="panel-heading">Recent payment links' . ($invoice > 0 ? ' (invoice #' . $invoice . ')' : '') . '</div>';
        if (count($rows) === 0) {
            return $h . '<div class="panel-body text-muted">No links yet.</div></div>';
        }
        $h .= '<table class="table table-striped"><thead><tr><th>#</th><th>Invoice</th><th>Amount</th><th>Env</th><th>Status</th><th>Recon</th><th>Expires</th><th>Last check</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $h .= '<tr><td>' . (int) $r->id . '</td><td><a href="invoices.php?action=edit&amp;id=' . (int) $r->invoice_id . '">#' . (int) $r->invoice_id . '</a></td>'
                . '<td>' . Security::e(Money::display((int) $r->amount_paise)) . '</td><td>' . Security::e($r->env) . '</td><td>' . Security::e($r->status) . '</td>'
                . '<td>' . Security::e($r->recon_status) . '</td><td>' . ($r->expire_by ? Security::e(date('Y-m-d', (int) $r->expire_by)) : '') . '</td>'
                . '<td>' . Security::e((string) $r->last_checked_at) . '</td><td>'
                . (in_array($r->status, LinkService::NON_TERMINAL, true) || $r->recon_status === 'orphan_watch' ? self::post('recheck_link', ['id' => (string) $r->id], 'Recheck') : '')
                . '</td></tr>';
        }
        return $h . '</tbody></table></div>';
    }
}
