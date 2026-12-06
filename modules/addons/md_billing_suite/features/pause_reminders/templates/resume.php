<?php
/**
 * MD Pause Reminders - resume confirmation page.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
use MdBillingSuite\PauseReminders\Support;

if (!isset($claims)) : ?>
    <div class="alert alert-warning"><?= $h($t($invoice === null ? 'err.invoice_not_found' : 'err.not_paused')) ?></div>
    <a class="btn btn-default" href="<?= $h($url('dashboard')) ?>"><?= $h($t('nav.dashboard')) ?></a>
    <?php return; ?>
<?php endif;

$prefix = $client ? $client['currency_prefix'] : '';
$suffix = $client ? $client['currency_suffix'] : '';
?>
<h3><?= $h($t('resume.title', array('number' => $invoice['number']))) ?></h3>

<form method="post" action="<?= $h($url('resume', array('invoiceid' => $invoiceId))) ?>">
    <input type="hidden" name="token" value="<?= $h($token) ?>" />
    <input type="hidden" name="do" value="resume" />
    <input type="hidden" name="nonce" value="<?= $h($nonce) ?>" />

    <table class="table table-bordered table-condensed md-pr-summary">
        <tr><th><?= $h($t('inv.number')) ?></th><td>#<?= $h($invoice['number']) ?></td></tr>
        <tr><th><?= $h($t('inv.balance')) ?></th><td><strong><?= $h(Support::money($invoice['balance'], $prefix, $suffix)) ?></strong></td></tr>
        <tr><th><?= $h($t('inv.original_due')) ?></th><td><?= $h(substr((string) $invoice['duedate'], 0, 10)) ?></td></tr>
        <tr><th><label for="md-due"><?= $h($t('resume.new_due')) ?></label></th>
            <td>
                <input type="date" id="md-due" name="due_date" value="<?= $h($dueDefault) ?>" min="<?= $h($today) ?>" required class="form-control" style="max-width:200px" />
                <span class="text-muted"><?= $h($t('resume.new_due_hint')) ?></span>
            </td></tr>
        <tr><th><?= $h($t('resume.email')) ?></th>
            <td>
                <label class="checkbox-inline">
                    <input type="checkbox" name="send_email" value="1" <?= $sendEmail ? 'checked' : '' ?> />
                    <?= $h($t('resume.send_now')) ?>
                </label>
            </td></tr>
        <tr><th><?= $h($t('resume.hosting_status')) ?></th>
            <td><?= empty($claims) ? $h($t('resume.no_protection')) : $h($t('resume.protected_count', array('count' => count($claims)))) ?></td></tr>
    </table>

    <?php if (!empty($claims)) : ?>
        <div class="panel panel-default">
            <div class="panel-heading"><strong><?= $h($t('resume.hosting_title')) ?></strong> <span class="label label-warning"><?= $h($t('experimental')) ?></span></div>
            <div class="panel-body">
                <p><?= $h($t('resume.hosting_explain')) ?></p>
                <ul>
                    <?php foreach ($claims as $row) : ?>
                        <li>
                            #<?= (int) $row['service_id'] ?> <?= $h($row['domain']) ?> (<?= $h($row['status']) ?>,
                            <?= $h($t('svc.next_due')) ?>: <?= $h(substr((string) $row['nextduedate'], 0, 10)) ?>)
                            <?php foreach ($row['warnings'] as $w) : ?>
                                <br /><span class="text-danger"><?= $h($t($w)) ?></span>
                            <?php endforeach; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <div class="radio"><label>
                    <input type="radio" name="hosting_mode" value="date" <?= $hostingMode === 'date' ? 'checked' : '' ?> />
                    <?= $h($t('resume.mode_date')) ?>
                    <input type="date" name="hosting_date" value="<?= $h($releaseDefault) ?>" min="<?= $h($today) ?>" class="form-control" style="display:inline-block;max-width:180px" />
                </label><br /><span class="text-muted"><?= $h($t('resume.mode_date_hint')) ?></span></div>
                <div class="radio"><label>
                    <input type="radio" name="hosting_mode" value="paid" <?= $hostingMode === 'paid' ? 'checked' : '' ?> />
                    <?= $h($t('resume.mode_paid')) ?>
                </label></div>
                <div class="radio"><label>
                    <input type="radio" name="hosting_mode" value="immediate" <?= $hostingMode === 'immediate' ? 'checked' : '' ?> />
                    <?= $h($t('resume.mode_immediate')) ?>
                </label></div>
                <div class="alert alert-warning"><?= $h($t('resume.suspension_note')) ?></div>
            </div>
        </div>
    <?php endif; ?>

    <button type="submit" class="btn btn-success"><?= $h($t('resume.confirm')) ?></button>
    <a class="btn btn-default" href="<?= $h($url('invoice', array('invoiceid' => $invoiceId))) ?>"><?= $h($t('act.cancel')) ?></a>
</form>
