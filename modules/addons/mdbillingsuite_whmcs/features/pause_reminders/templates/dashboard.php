<?php
/**
 * MD Pause Reminders - central dashboard.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
use MdBillingSuite\PauseReminders\Support;

$sortLink = function ($key) use ($url, $filter, $q, $sort, $dir) {
    $newDir = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
    return $url('dashboard', array('filter' => $filter, 'q' => $q, 'sort' => $key, 'dir' => $newDir));
};
$arrow = function ($key) use ($sort, $dir) {
    return $sort === $key ? ($dir === 'asc' ? ' &#9650;' : ' &#9660;') : '';
};
?>
<div class="row md-pr-cards">
    <div class="col-sm-3"><div class="well well-sm text-center">
        <div class="md-pr-big"><?= (int) $summary['paused'] ?></div><?= $h($t('dash.paused_invoices')) ?>
    </div></div>
    <div class="col-sm-3"><div class="well well-sm text-center">
        <div class="md-pr-big"><?= (int) $summary['protected_services'] ?></div><?= $h($t('dash.protected_services')) ?>
    </div></div>
    <div class="col-sm-2"><div class="well well-sm text-center">
        <div class="md-pr-big"><?= (int) $summary['awaiting'] ?></div><?= $h($t('dash.awaiting')) ?>
    </div></div>
    <div class="col-sm-2"><div class="well well-sm text-center <?= $summary['attention'] > 0 ? 'md-pr-attention' : '' ?>">
        <div class="md-pr-big"><?= (int) $summary['attention'] ?></div><?= $h($t('dash.attention')) ?>
    </div></div>
    <div class="col-sm-2"><div class="well well-sm text-center">
        <div class="md-pr-small">
            <?php if (empty($summary['balance_by_currency'])) : ?>
                &mdash;
            <?php else : ?>
                <?php foreach ($summary['balance_by_currency'] as $code => $info) : ?>
                    <div><?= $h(Support::money($info['amount'], $info['prefix'], $info['suffix'])) ?> <small><?= $h($code) ?></small></div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div><?= $h($t('dash.outstanding')) ?>
    </div></div>
</div>

<form method="get" action="addonmodules.php" class="form-inline md-pr-filters">
    <input type="hidden" name="module" value="mdbillingsuite_whmcs" /><input type="hidden" name="feature" value="pause_reminders" />
    <select name="filter" class="form-control">
        <?php foreach ($filters as $f) : ?>
            <option value="<?= $h($f) ?>" <?= $f === $filter ? 'selected' : '' ?>><?= $h($t('filter.' . $f)) ?></option>
        <?php endforeach; ?>
    </select>
    <input type="text" name="q" value="<?= $h($q) ?>" class="form-control" placeholder="<?= $h($t('dash.search')) ?>" />
    <button type="submit" class="btn btn-default"><?= $h($t('dash.apply')) ?></button>
</form>

<div class="tablebg">
<table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3">
    <thead>
    <tr>
        <th><a href="<?= $h($sortLink('invoice_id')) ?>"><?= $h($t('col.invoice')) ?><?= $arrow('invoice_id') ?></a></th>
        <th><a href="<?= $h($sortLink('client_name')) ?>"><?= $h($t('col.client')) ?><?= $arrow('client_name') ?></a></th>
        <th><a href="<?= $h($sortLink('total')) ?>"><?= $h($t('col.total')) ?><?= $arrow('total') ?></a></th>
        <th><?= $h($t('col.paid')) ?></th>
        <th><a href="<?= $h($sortLink('balance')) ?>"><?= $h($t('col.balance')) ?><?= $arrow('balance') ?></a></th>
        <th><?= $h($t('col.currency')) ?></th>
        <th><a href="<?= $h($sortLink('due_date')) ?>"><?= $h($t('col.due')) ?><?= $arrow('due_date') ?></a></th>
        <th><a href="<?= $h($sortLink('paused_at')) ?>"><?= $h($t('col.paused_at')) ?><?= $arrow('paused_at') ?></a></th>
        <th><a href="<?= $h($sortLink('days_paused')) ?>"><?= $h($t('col.days')) ?><?= $arrow('days_paused') ?></a></th>
        <th><a href="<?= $h($sortLink('status')) ?>"><?= $h($t('col.status')) ?><?= $arrow('status') ?></a></th>
        <th><?= $h($t('col.hosting')) ?></th>
        <th><?= $h($t('col.notes')) ?></th>
        <th><?= $h($t('col.actions')) ?></th>
    </tr>
    </thead>
    <tbody>
    <?php if (empty($rows)) : ?>
        <tr><td colspan="13" class="text-center"><?= $h($t('dash.empty')) ?></td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $row) : ?>
        <tr>
            <td>
                <a href="invoices.php?action=edit&amp;id=<?= (int) $row['invoice_id'] ?>">#<?= $h($row['invoice_label']) ?></a>
                <?php if (empty($row['invoice_found'])) : ?><br /><span class="label label-danger"><?= $h($t('dash.invoice_missing')) ?></span><?php endif; ?>
            </td>
            <td><?= $h($row['client_name']) ?></td>
            <td><?= $h(Support::money($row['total'], $row['currency_prefix'], $row['currency_suffix'])) ?></td>
            <td><?= $h(Support::money($row['paid'], $row['currency_prefix'], $row['currency_suffix'])) ?></td>
            <td><strong><?= $h(Support::money($row['balance'], $row['currency_prefix'], $row['currency_suffix'])) ?></strong></td>
            <td><?= $h($row['currency_code']) ?></td>
            <td><?= $h($row['due_date']) ?></td>
            <td><?= $h(substr($row['paused_at'], 0, 10)) ?></td>
            <td>
                <?= (int) $row['days_paused'] ?>
                <?php if ($row['status'] === 'paused' && $row['days_paused'] > $ageDays) : ?>
                    <span class="label label-default" title="<?= $h($t('dash.age_hint', array('days' => $ageDays))) ?>"><?= $h($t('dash.age_label', array('days' => $ageDays))) ?></span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($row['status'] === 'paused') : ?><span class="label label-warning"><?= $h($t('status.paused')) ?></span>
                <?php elseif ($row['status'] === 'resumed') : ?><span class="label label-info"><?= $h($t('status.resumed')) ?></span>
                <?php else : ?><span class="label label-default"><?= $h($t('status.completed')) ?></span><?php endif; ?>
                <?php if ($row['needs_review']) : ?><br /><span class="label label-danger" title="<?= $h($row['review_note']) ?>"><?= $h($t('dash.review')) ?></span><?php endif; ?>
                <?php if ($row['email_status'] === 'failed') : ?><br /><span class="label label-danger" title="<?= $h($row['email_error']) ?>"><?= $h($t('dash.email_failed')) ?></span><?php endif; ?>
            </td>
            <td>
                <?php if ($row['hosting_active'] > 0) : ?>
                    <span class="label label-success"><?= $h($t('dash.hosting_protected', array('count' => (int) $row['hosting_active']))) ?></span>
                    <?php if ($row['hosting_release_mode'] === 'date' && $row['hosting_release_date']) : ?>
                        <br /><small><?= $h($t('dash.release_on', array('date' => substr((string) $row['hosting_release_date'], 0, 10)))) ?></small>
                    <?php endif; ?>
                <?php else : ?>&mdash;<?php endif; ?>
                <?php if ($row['hosting_issue']) : ?><br /><span class="label label-danger"><?= $h($t('dash.hosting_issue')) ?></span><?php endif; ?>
            </td>
            <td><?= $h(Support::truncate($row['reason'], 80)) ?></td>
            <td class="md-pr-actions">
                <a class="btn btn-default btn-xs" href="invoices.php?action=edit&amp;id=<?= (int) $row['invoice_id'] ?>"><?= $h($t('act.view_invoice')) ?></a>
                <a class="btn btn-default btn-xs" href="<?= $h($url('invoice', array('invoiceid' => $row['invoice_id']))) ?>"><?= $h($t('act.edit')) ?></a>
                <?php if ($row['status'] === 'paused') : ?>
                    <a class="btn btn-success btn-xs" href="<?= $h($url('resume', array('invoiceid' => $row['invoice_id']))) ?>"><?= $h($t('act.resume')) ?></a>
                <?php endif; ?>
                <?php if ($row['hosting_active'] > 0) : ?>
                    <form method="post" action="<?= $h($url('dashboard', array('invoiceid' => $row['invoice_id']))) ?>" style="display:inline"
                          onsubmit="return confirm('<?= $h($t('confirm.release_hosting')) ?>');">
                        <input type="hidden" name="token" value="<?= $h($token) ?>" />
                        <input type="hidden" name="do" value="release_hosting" />
                        <input type="hidden" name="service_id" value="all" />
                        <input type="hidden" name="return" value="dashboard" />
                        <button type="submit" class="btn btn-warning btn-xs"><?= $h($t('act.release_hosting')) ?></button>
                    </form>
                <?php endif; ?>
                <a class="btn btn-default btn-xs" href="<?= $h($url('history', array('invoiceid' => $row['invoice_id']))) ?>"><?= $h($t('act.history')) ?></a>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php if ($pagination['pages'] > 1) : ?>
    <ul class="pagination">
        <?php for ($i = 1; $i <= $pagination['pages']; $i++) : ?>
            <li class="<?= $i === $pagination['page'] ? 'active' : '' ?>">
                <a href="<?= $h($url('dashboard', array('filter' => $filter, 'q' => $q, 'sort' => $sort, 'dir' => $dir, 'p' => $i))) ?>"><?= $i ?></a>
            </li>
        <?php endfor; ?>
    </ul>
<?php endif; ?>
<p class="text-muted"><?= $h($t('dash.total_rows', array('count' => (int) $pagination['total']))) ?></p>

<form method="post" action="<?= $h($url('dashboard')) ?>" class="md-pr-reconcile">
    <input type="hidden" name="token" value="<?= $h($token) ?>" />
    <input type="hidden" name="do" value="reconcile" />
    <button type="submit" class="btn btn-default btn-sm"><?= $h($t('dash.reconcile')) ?></button>
    <span class="text-muted"><?= $h($t('dash.reconcile_hint')) ?></span>
</form>
