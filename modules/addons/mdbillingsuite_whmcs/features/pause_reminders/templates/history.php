<?php
/**
 * MD Pause Reminders - audit history.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
?>
<h3><?= $h($invoiceId > 0 ? $t('hist.title_invoice', array('id' => $invoiceId)) : $t('hist.title_all')) ?></h3>
<?php if ($invoiceId > 0) : ?>
    <p><a href="<?= $h($url('invoice', array('invoiceid' => $invoiceId))) ?>">&laquo; <?= $h($t('hist.back')) ?></a></p>
<?php endif; ?>
<div class="tablebg">
<table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3">
    <thead><tr>
        <th><?= $h($t('hist.date')) ?></th><th><?= $h($t('col.invoice')) ?></th><th><?= $h($t('svc.id')) ?></th>
        <th><?= $h($t('hist.admin')) ?></th><th><?= $h($t('hist.action')) ?></th><th><?= $h($t('hist.details')) ?></th>
    </tr></thead>
    <tbody>
    <?php if (empty($logs)) : ?>
        <tr><td colspan="6" class="text-center"><?= $h($t('hist.empty')) ?></td></tr>
    <?php endif; ?>
    <?php foreach ($logs as $log) : ?>
        <tr>
            <td><?= $h($log['created_at']) ?></td>
            <td><?= $log['invoice_id'] ? '<a href="' . $h($url('invoice', array('invoiceid' => $log['invoice_id']))) . '">#' . (int) $log['invoice_id'] . '</a>' : '&mdash;' ?></td>
            <td><?= $log['service_id'] ? (int) $log['service_id'] : '&mdash;' ?></td>
            <td><?= $log['admin_id'] ? $h($log['admin_username'] !== null ? $log['admin_username'] : '#' . (int) $log['admin_id']) : $h($t('hist.system')) ?></td>
            <td><?= $h($t('log.' . $log['action'])) ?></td>
            <td><?= $h($log['details']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<ul class="pager">
    <?php if ($page > 1) : ?><li class="previous"><a href="<?= $h($url('history', array('invoiceid' => $invoiceId, 'p' => $page - 1))) ?>">&larr; <?= $h($t('hist.newer')) ?></a></li><?php endif; ?>
    <?php if ($hasMore) : ?><li class="next"><a href="<?= $h($url('history', array('invoiceid' => $invoiceId, 'p' => $page + 1))) ?>"><?= $h($t('hist.older')) ?> &rarr;</a></li><?php endif; ?>
</ul>
