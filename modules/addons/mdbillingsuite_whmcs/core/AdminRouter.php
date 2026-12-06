<?php
/**
 * MD Billing Suite - unified admin area (Overview, Pause Reminders, Quick Pay, Activity Logs, Settings).
 * Native WHMCS styling only. Every state change is a POST protected by the WHMCS admin token and a
 * server-side permission check; nothing relies on a button being hidden.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\Core;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

final class AdminRouter
{
    const VIEWS = array('overview' => 'Overview', 'pause_reminders' => 'Pause Reminders', 'quick_pay' => 'Quick Pay', 'logs' => 'Activity Logs', 'settings' => 'Settings');

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    private static function alert(string $level, string $text): string
    {
        return '<div class="alert alert-' . self::e($level) . '">' . self::e($text) . '</div>';
    }

    public static function render(array $vars): string
    {
        try {
            if (!Access::addonAccess()) {
                return self::alert('danger', 'Your administrator role does not have access to MD Billing Suite for WHMCS (Setup > Addon Modules > Access Control).');
            }
            if (!Kv::tableExists()) {
                return self::alert('danger', 'MD Billing Suite for WHMCS tables are missing. Deactivate and activate the addon again (data is preserved).');
            }
            $base = isset($vars['modulelink']) ? (string) $vars['modulelink'] : 'addonmodules.php?module=mdbillingsuite_whmcs';
            $view = isset($_GET['feature']) ? (string) $_GET['feature'] : 'overview';
            if (!isset(self::VIEWS[$view])) {
                $view = 'overview';
            }
            $nav = '<ul class="nav nav-tabs" style="margin-bottom:15px">';
            foreach (self::VIEWS as $key => $label) {
                $nav .= '<li' . ($key === $view ? ' class="active"' : '') . '><a href="' . self::e($base . '&feature=' . $key) . '">' . self::e($label) . '</a></li>';
            }
            $nav .= '</ul>';
            switch ($view) {
                case 'pause_reminders':
                    $body = self::pauseReminders($vars, $base);
                    break;
                case 'quick_pay':
                    $body = self::quickPay($vars, $base);
                    break;
                case 'logs':
                    $body = self::logs();
                    break;
                case 'settings':
                    $body = self::settings($base);
                    break;
                default:
                    $body = self::overview($base);
            }
            return $nav . $body . '<p class="text-muted small" style="margin-top:20px">MD Billing Suite for WHMCS v' . self::e(MDBS_VERSION)
                . ' &middot; Development Preview &middot; Yak Brains &middot; AGPL-3.0-only</p>';
        } catch (\Throwable $e) {
            if (function_exists('logActivity')) {
                logActivity('MD Billing Suite: admin page error - ' . substr(get_class($e) . ': ' . $e->getMessage(), 0, 250));
            }
            return self::alert('danger', 'An unexpected error occurred; see the System Activity Log.');
        }
    }

    private static function featureBlockReason(string $feature): ?string
    {
        $c = Legacy::conflict($feature);
        if ($c !== null) {
            return $c;
        }
        if (!Features::load($feature)) {
            return Features::LABELS[$feature] . ' could not be loaded: ' . Features::loadError($feature);
        }
        return null;
    }

    private static function pauseReminders(array $vars, string $base): string
    {
        $reason = self::featureBlockReason('pause_reminders');
        if ($reason !== null) {
            return self::alert('danger', $reason);
        }
        $isPost = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
        $out = '';
        if (Features::state('pause_reminders') !== 'enabled') {
            $out .= self::alert('warning', 'Pause Reminders is "' . Features::state('pause_reminders') . '": no new pauses or hosting protections can be started. Existing ones can still be managed and resumed.');
        }
        if ($isPost) {
            if (!function_exists('check_token')) {
                return $out . self::alert('danger', 'CSRF protection is unavailable; the request was refused.');
            }
            check_token('WHMCS.admin.default'); // aborts the request on an invalid token
            if (!Access::can('Manage Invoice')) {
                return $out . self::alert('danger', 'You do not have permission to change invoices (role permission "Manage Invoice").');
            }
        }
        $token = function_exists('generate_token') ? (string) generate_token('plain') : '';
        $ageDays = isset($vars['age_days']) ? (int) $vars['age_days'] : \MdBillingSuite\PauseReminders\Support::DEFAULT_AGE_DAYS;
        $P = '\\MdBillingSuite\\PauseReminders\\';
        $cont = $P . 'Container';
        $ctl = $P . 'AdminController';
        $controller = new $ctl($cont::reminders(), $cont::hosting(), $cont::store(), $cont::gateway(), $base . '&feature=pause_reminders', Access::adminId(), $token, $ageDays);
        return $out . $controller->dispatch($_GET, $isPost ? $_POST : array(), $isPost);
    }

    private static function quickPay(array $vars, string $base): string
    {
        $reason = self::featureBlockReason('quick_pay');
        if ($reason !== null) {
            return self::alert('danger', $reason);
        }
        $out = '';
        if (Features::state('quick_pay') !== 'enabled') {
            $out .= self::alert('warning', 'Quick Pay is "' . Features::state('quick_pay') . '": no new payment links are issued. Reconciliation of existing links and payments continues.');
        }
        $vars['modulelink'] = $base . '&feature=quick_pay';
        $ui = '\\MdBillingSuite\\QuickPay\\AdminUi';
        return $out . $ui::render($vars);
    }

    private static function logs(): string
    {
        $h = '<h4>Pause Reminders history (latest 100)</h4>';
        if (Capsule::schema()->hasTable('mod_md_pause_reminder_logs')) {
            $rows = Capsule::table('mod_md_pause_reminder_logs')->orderBy('id', 'desc')->limit(100)->get();
            $h .= '<table class="table table-condensed"><thead><tr><th>Time</th><th>Invoice</th><th>Service</th><th>Admin</th><th>Action</th><th>Details</th></tr></thead><tbody>';
            foreach ($rows as $r) {
                $h .= '<tr><td>' . self::e($r->created_at) . '</td><td>' . ($r->invoice_id ? (int) $r->invoice_id : '') . '</td><td>' . ($r->service_id ? (int) $r->service_id : '')
                    . '</td><td>' . ($r->admin_id ? (int) $r->admin_id : '') . '</td><td>' . self::e($r->action) . '</td><td>' . self::e($r->details) . '</td></tr>';
            }
            $h .= '</tbody></table>';
        }
        $h .= '<h4>Billing Suite / Quick Pay / Pause Reminders entries in the WHMCS Activity Log (latest 100)</h4><table class="table table-condensed"><tbody>';
        $q = Capsule::table('tblactivitylog')->where(function ($w) {
            $w->where('description', 'like', 'MD Billing Suite:%')->orWhere('description', 'like', 'MD Quick Pay:%')->orWhere('description', 'like', 'MD Pause Reminders:%');
        })->orderBy('id', 'desc')->limit(100)->get();
        foreach ($q as $r) {
            $h .= '<tr><td style="white-space:nowrap">' . self::e($r->date) . '</td><td>' . self::e($r->description) . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }

    private static function overview(string $base): string
    {
        $qp = Obligations::quickPay();
        $pr = Obligations::pauseReminders();
        $rows = array();
        $warn = array();
        foreach (Features::ALL as $f) {
            $state = Features::state($f);
            $c = Legacy::conflict($f);
            $label = $c !== null ? '<span class="label label-danger">blocked by legacy addon</span>' : '<span class="label label-' . ($state === 'enabled' ? 'success' : 'default') . '">' . self::e($state) . '</span>';
            $rows[] = '<tr><td><strong>' . self::e(Features::LABELS[$f]) . '</strong></td><td>' . $label . '</td></tr>';
            if ($c !== null) {
                $warn[] = $c;
            }
        }
        $stats = array(
            'Paused invoices' => $pr['paused_invoices'],
            'Services with active protection / pending restoration' => $pr['unresolved_services'],
            'Open protection claims' => $pr['open_claims'],
            'Live / uncertain payment links' => $qp['live_links'],
            'Payments mid-processing' => $qp['processing'],
            'Payments requiring reconciliation' => $qp['review'],
        );
        $hb = Kv::get('heartbeat', '');
        if ($hb === '' || strtotime($hb) < time() - 36 * 3600) {
            if ($pr['unresolved_services'] + $pr['open_claims'] > 0 || $qp['live_links'] > 0) {
                $warn[] = 'The WHMCS daily cron has not run for over 36 hours (last: ' . ($hb === '' ? 'never' : $hb) . '). Scheduled expiries, restorations and payment reconciliation depend on it.';
            }
        }
        if (Features::state('quick_pay') === 'enabled' && Features::load('quick_pay') && Legacy::conflict('quick_pay') === null) {
            $cfg = '\\MdBillingSuite\\QuickPay\\Services';
            if ($cfg::gatewayConfig()->credentials() === null) {
                $warn[] = 'Quick Pay is enabled but the official Razorpay gateway is unavailable: no payment URLs will be issued.';
            }
        }
        if ($pr['unresolved_services'] > 0) {
            $warn[] = 'Some hosting services still carry a module-applied override or need a restoration decision (Pause Reminders > Hosting protection).';
        }
        $h = '';
        foreach ($warn as $w) {
            $h .= self::alert('warning', $w);
        }
        $h .= '<table class="table" style="max-width:640px"><tbody>' . implode('', $rows) . '</tbody></table><table class="table" style="max-width:640px"><tbody>';
        foreach ($stats as $k => $v) {
            $h .= '<tr><td>' . self::e($k) . '</td><td>' . ($v > 0 && strpos($k, 'review') === false ? (int) $v : ((int) $v > 0 ? '<span class="label label-danger">' . (int) $v . '</span>' : '0')) . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }

    private static function settings(string $base): string
    {
        $out = '';
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mdbs_action'])) {
            $ok = function_exists('check_token');
            if ($ok) {
                try {
                    $ok = (bool) check_token('WHMCS.admin.default');
                } catch (\Throwable $e) {
                    $ok = false;
                }
            }
            if (!$ok) {
                $out .= self::alert('danger', 'Security token invalid or expired. Reload the page and try again.');
            } elseif (!Access::can('Configure Addon Modules')) {
                $out .= self::alert('danger', 'You do not have permission to change addon settings.');
            } elseif ((string) $_POST['mdbs_action'] === 'set_state') {
                list($good, $msg) = Features::setState((string) ($_POST['feature'] ?? ''), (string) ($_POST['state'] ?? ''), Access::adminId());
                $out .= self::alert($good ? 'success' : 'danger', $msg);
            } else {
                $out .= self::alert('danger', 'Unknown action.');
            }
        }
        $token = function_exists('generate_token') ? (string) generate_token('plain') : '';
        $h = $out . '<p>Both features start <strong>disabled</strong> after a clean installation. "Disabled" and "draining" stop <em>new</em> operations only: payment reconciliation, hosting restoration, '
            . 'scheduled expiries and cron recovery always continue. "Inactive" is only accepted when no obligations remain.</p>'
            . '<table class="table"><thead><tr><th>Feature</th><th>State</th><th>Change</th></tr></thead><tbody>';
        foreach (Features::ALL as $f) {
            $h .= '<tr><td><strong>' . self::e(Features::LABELS[$f]) . '</strong><br><span class="text-muted small">' . self::e(Obligations::blocking($f)) . ' outstanding obligation(s)</span></td><td>' . self::e(Features::state($f)) . '</td><td>'
                . '<form method="post" class="form-inline"><input type="hidden" name="token" value="' . self::e($token) . '"><input type="hidden" name="mdbs_action" value="set_state"><input type="hidden" name="feature" value="' . self::e($f) . '">'
                . '<select name="state" class="form-control input-sm">';
            foreach (Features::STATES as $s) {
                $h .= '<option value="' . self::e($s) . '"' . ($s === Features::state($f) ? ' selected' : '') . '>' . self::e($s) . '</option>';
            }
            $h .= '</select> <button class="btn btn-primary btn-sm" type="submit">Apply</button></form></td></tr>';
        }
        $h .= '</tbody></table><p>Other options (Razorpay link validity, test-key switches, visitor IP source, hosting protection, extra reminder templates) are the standard fields under '
            . '<a href="configaddonmods.php">Setup &gt; Addon Modules</a>.</p>';
        $h .= '<h4>Legacy standalone addons</h4><table class="table table-condensed"><tbody>';
        foreach (Features::ALL as $f) {
            $c = Legacy::conflict($f);
            $h .= '<tr><td>' . self::e(Legacy::module($f)) . '</td><td>' . ($c === null ? '<span class="label label-success">no conflict</span>' : '<span class="label label-danger">ACTIVE</span> ' . self::e($c)) . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }
}
