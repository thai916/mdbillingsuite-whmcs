<?php
/**
 * MD Pause Reminders - per-invoice settings page.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
use MdBillingSuite\PauseReminders\Support;

if ($invoice === null) : ?>
    <div class="alert alert-danger"><?= $h($t('err.invoice_not_found')) ?></div>
    <?php return; ?>
<?php endif;

$prefix = $client ? $client['currency_prefix'] : '';
$suffix = $client ? $client['currency_suffix'] : '';
$status = $record ? $record['status'] : 'none';
$isPaused = $status === 'paused';
$isResumed = $status === 'resumed';
$formUrl = $url('invoice', array('invoiceid' => $invoiceId));
$names = $adminNames;
?>
<h3><?= $h($t('inv.title', array('number' => $invoice['number']))) ?></h3>

<table class="table table-bordered table-condensed md-pr-summary">
    <tr><th><?= $h($t('inv.number')) ?></th><td><a href="invoices.php?action=edit&amp;id=<?= (int) $invoiceId ?>">#<?= $h($invoice['number']) ?></a></td>
        <th><?= $h($t('inv.status')) ?></th><td><?= $h($invoice['status']) ?></td></tr>
    <tr><th><?= $h($t('inv.total')) ?></th><td><?= $h(Support::money($invoice['total'], $prefix, $suffix)) ?></td>
        <th><?= $h($t('inv.paid')) ?></th><td><?= $h(Support::money($invoice['paid'], $prefix, $suffix)) ?></td></tr>
    <tr><th><?= $h($t('inv.balance')) ?></th><td><strong><?= $h(Support::money($invoice['balance'], $prefix, $suffix)) ?></strong></td>
        <th><?= $h($t('inv.due')) ?></th><td><?= $h(substr((string) $invoice['duedate'], 0, 10)) ?></td></tr>
    <tr><th><?= $h($t('inv.reminders')) ?></th>
        <td colspan="3">
            <?php if ($isPaused) : ?><span class="label label-warning"><?= $h($t('status.paused')) ?></span>
            <?php elseif ($isResumed) : ?><span class="label label-info"><?= $h($t('status.resumed')) ?></span>
            <?php elseif ($status === 'completed') : ?><span class="label label-default"><?= $h($t('status.completed')) ?></span>
            <?php else : ?><span class="label label-success"><?= $h($t('status.active')) ?></span><?php endif; ?>
        </td></tr>
    <?php if ($record && $record['paused_at']) : ?>
    <tr><th><?= $h($t('inv.paused_at')) ?></th><td><?= $h($record['paused_at']) ?></td>
        <th><?= $h($t('inv.paused_by')) ?></th><td><?= $h(isset($names[(int) $record['paused_by']]) ? $names[(int) $record['paused_by']] : '#' . (int) $record['paused_by']) ?></td></tr>
    <?php endif; ?>
    <?php if ($isResumed) : ?>
    <tr><th><?= $h($t('inv.resumed_at')) ?></th><td><?= $h($record['resumed_at']) ?></td>
        <th><?= $h($t('inv.original_due')) ?></th><td><?= $h((string) $record['original_due_date']) ?></td></tr>
    <?php endif; ?>
</table>

<?php if ($record && $record['needs_review']) : ?>
    <div class="alert alert-danger">
        <strong><?= $h($t('inv.needs_review')) ?></strong> <?= $h($record['review_note']) ?>
        <form method="post" action="<?= $h($formUrl) ?>" style="display:inline">
            <input type="hidden" name="token" value="<?= $h($token) ?>" />
            <input type="hidden" name="do" value="clear_review" />
            <button type="submit" class="btn btn-default btn-xs"><?= $h($t('act.mark_reviewed')) ?></button>
        </form>
    </div>
<?php endif; ?>

<?php if ($isPaused && $record['reminders_paused'] && (int) Support::daysBetween((string) $record['paused_at'], $today) > $ageDays) : ?>
    <div class="alert alert-info"><?= $h($t('inv.age_notice', array('days' => $ageDays))) ?></div>
<?php endif; ?>

<?php if ($isResumed && $record['email_status'] === 'failed') : ?>
    <div class="alert alert-danger">
        <strong><?= $h($t('inv.email_failed')) ?></strong> <?= $h($record['email_error']) ?>
        <?php if ($nonce) : ?>
            <form method="post" action="<?= $h($formUrl) ?>" style="display:inline">
                <input type="hidden" name="token" value="<?= $h($token) ?>" />
                <input type="hidden" name="do" value="retry_email" />
                <input type="hidden" name="nonce" value="<?= $h($nonce) ?>" />
                <button type="submit" class="btn btn-warning btn-xs"><?= $h($t('act.retry_email')) ?></button>
            </form>
        <?php endif; ?>
    </div>
<?php elseif ($isResumed && $record['email_status'] === 'sending') : ?>
    <div class="alert alert-warning">
        <?= $h($t('inv.email_unknown')) ?>
        <?php if ($nonce) : ?>
            <form method="post" action="<?= $h($formUrl) ?>" style="display:inline"
                  onsubmit="return confirm('<?= $h($t('confirm.resend_email')) ?>');">
                <input type="hidden" name="token" value="<?= $h($token) ?>" />
                <input type="hidden" name="do" value="retry_email" />
                <input type="hidden" name="nonce" value="<?= $h($nonce) ?>" />
                <button type="submit" class="btn btn-warning btn-xs"><?= $h($t('act.retry_email')) ?></button>
            </form>
        <?php endif; ?>
    </div>
<?php elseif ($isResumed && $record['email_status'] === 'sent') : ?>
    <div class="alert alert-success"><?= $h($t('inv.email_sent')) ?></div>
<?php endif; ?>

<div class="alert alert-info">
    <strong><?= $h($t('inv.manual_notice_title')) ?></strong> <?= $h($t('inv.manual_notice')) ?><br />
    <?= $h($t('inv.other_automation_notice')) ?>
</div>

<?php if ($isResumed) : ?>
    <p><?= $h($t('inv.resumed_info', array('date' => (string) $record['resumed_due_date']))) ?></p>
<?php endif; ?>

<?php if ($canPause || $isPaused) : ?>
<form method="post" action="<?= $h($formUrl) ?>" class="md-pr-form">
    <input type="hidden" name="token" value="<?= $h($token) ?>" />
    <input type="hidden" name="do" value="save_settings" />

    <div class="panel panel-default">
        <div class="panel-heading"><strong><?= $h($t('panel.title')) ?></strong></div>
        <div class="panel-body">
            <div class="checkbox">
                <label>
                    <input type="checkbox" name="pause" value="1" <?= $isPaused ? 'checked disabled' : '' ?> />
                    <?= $h($t('inv.pause_checkbox')) ?>
                </label>
                <?php if ($isPaused) : ?><span class="text-muted"> &mdash; <?= $h($t('inv.use_resume')) ?></span><?php endif; ?>
            </div>

            <div class="form-group">
                <label for="md-reason"><?= $h($t('inv.reason')) ?></label>
                <textarea id="md-reason" name="reason" rows="3" maxlength="1000" class="form-control"><?= $h($record ? $record['reason'] : '') ?></textarea>
            </div>

            <hr />
            <h4><?= $h($t('inv.hosting_title')) ?> <span class="label label-warning"><?= $h($t('experimental')) ?></span></h4>

            <?php if (!$hostingEnabled) : ?>
                <p class="text-muted"><?= $h($t('inv.hosting_disabled')) ?></p>
            <?php elseif (empty($services)) : ?>
                <p class="text-muted"><?= $h($t('inv.hosting_none')) ?></p>
            <?php else : ?>
                <input type="hidden" name="hosting_form" value="1" />
                <?php $anyProtected = false; foreach ($services as $row) { if ($row['protected_by_this']) { $anyProtected = true; } } ?>
                <div class="checkbox">
                    <label>
                        <input type="checkbox" name="hosting" value="1" <?= $anyProtected ? 'checked' : '' ?> />
                        <?= $h($t('inv.hosting_checkbox')) ?>
                    </label>
                </div>
                <div class="alert alert-warning">
                    <?= $h($t('inv.hosting_scope_warning')) ?><br />
                    <?= $h($t('inv.hosting_termination_note')) ?>
                </div>
                <table class="table table-bordered table-condensed">
                    <thead><tr>
                        <th></th><th><?= $h($t('svc.product')) ?></th><th><?= $h($t('svc.domain')) ?></th><th><?= $h($t('svc.id')) ?></th>
                        <th><?= $h($t('svc.status')) ?></th><th><?= $h($t('svc.next_due')) ?></th><th><?= $h($t('svc.override')) ?></th><th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($services as $row) : ?>
                        <tr>
                            <td><input type="checkbox" name="services[]" value="<?= (int) $row['service_id'] ?>"
                                <?= $row['protected_by_this'] ? 'checked' : '' ?>
                                <?= (!$row['selectable'] && !$row['protected_by_this']) ? 'disabled' : '' ?> /></td>
                            <td><?= $h($row['product']) ?></td>
                            <td><?= $h($row['domain']) ?></td>
                            <td><?= (int) $row['service_id'] ?></td>
                            <td><?= $h($row['status']) ?></td>
                            <td><?= $h(substr((string) $row['nextduedate'], 0, 10)) ?></td>
                            <td><?= $row['override_status']
                                ? $h($t('svc.override_on', array('date' => $row['override_date'] === '0000-00-00' ? $t('svc.no_expiry') : $row['override_date'])))
                                : $h($t('svc.override_off')) ?></td>
                            <td>
                                <?php if ($row['protected_by_this']) : ?><span class="label label-success"><?= $h($t('svc.protected')) ?></span><?php endif; ?>
                                <?php if (!empty($row['protected_by_others'])) : ?>
                                    <span class="label label-info"><?= $h($t('svc.also_protected', array('invoices' => '#' . implode(', #', $row['protected_by_others'])))) ?></span>
                                <?php endif; ?>
                                <?php if ($row['reason'] !== '') : ?><span class="text-muted"><?= $h($t('svc.reason.' . $row['reason'], array('state' => (string) $row['state']))) ?></span><?php endif; ?>
                                <?php if ($row['override_status']) : ?><br /><small class="text-muted"><?= $h($t('svc.preserved')) ?></small><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <div class="panel-footer">
            <button type="submit" class="btn btn-primary"><?= $h($t('act.save')) ?></button>
            <?php if ($isPaused) : ?>
                <a class="btn btn-success" href="<?= $h($url('resume', array('invoiceid' => $invoiceId))) ?>"><?= $h($t('act.resume')) ?></a>
            <?php endif; ?>
            <a class="btn btn-default" href="<?= $h($url('history', array('invoiceid' => $invoiceId))) ?>"><?= $h($t('act.history')) ?></a>
        </div>
    </div>
</form>
<?php else : ?>
    <div class="alert alert-warning"><?= $h($t('inv.cannot_pause', array('status' => $invoice['status']))) ?></div>
    <a class="btn btn-default" href="<?= $h($url('history', array('invoiceid' => $invoiceId))) ?>"><?= $h($t('act.history')) ?></a>
<?php endif; ?>

<?php
$claimed = array();
foreach ($services as $row) {
    if ($row['protected_by_this']) {
        $claimed[] = $row;
    }
}
if (!empty($claimed) && !$isPaused) : ?>
    <div class="panel panel-default">
        <div class="panel-heading"><strong><?= $h($t('inv.protection_active')) ?></strong></div>
        <div class="panel-body">
            <?php if ($isResumed && $record['hosting_release_mode'] === 'date' && $record['hosting_release_date']) : ?>
                <p><?= $h($t('inv.release_scheduled', array('date' => substr((string) $record['hosting_release_date'], 0, 10)))) ?></p>
            <?php elseif ($isResumed && $record['hosting_release_mode'] === 'paid') : ?>
                <p><?= $h($t('inv.release_on_paid')) ?></p>
            <?php endif; ?>
            <?php foreach ($claimed as $row) : ?>
                <p>
                    #<?= (int) $row['service_id'] ?> <?= $h($row['domain']) ?>
                    <?php foreach ($warnings[$row['service_id']] as $w) : ?>
                        <br /><span class="text-danger"><?= $h($t($w)) ?></span>
                    <?php endforeach; ?>
                </p>
            <?php endforeach; ?>
            <form method="post" action="<?= $h($formUrl) ?>" onsubmit="return confirm('<?= $h($t('confirm.release_hosting')) ?>');">
                <input type="hidden" name="token" value="<?= $h($token) ?>" />
                <input type="hidden" name="do" value="release_hosting" />
                <input type="hidden" name="service_id" value="all" />
                <button type="submit" class="btn btn-warning"><?= $h($t('act.release_hosting')) ?></button>
            </form>
        </div>
    </div>
<?php endif; ?>
