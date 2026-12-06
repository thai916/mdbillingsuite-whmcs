<?php
/**
 * MD Pause Reminders - hosting protection overview and safe deactivation.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
use MdBillingSuite\PauseReminders\Support;
?>
<h3><?= $h($t('host.title')) ?> <span class="label label-warning"><?= $h($t('experimental')) ?></span></h3>
<?php if (!$hostingEnabled) : ?>
    <div class="alert alert-info"><?= $h($t('inv.hosting_disabled')) ?></div>
<?php endif; ?>

<div class="panel panel-default">
    <div class="panel-heading"><strong><?= $h($t('host.deactivate_title')) ?></strong></div>
    <div class="panel-body">
        <p><?= $h($t('host.deactivate_text')) ?></p>
        <p class="text-danger"><?= $h($t('host.deactivate_warning')) ?></p>
        <form method="post" action="<?= $h($url('hosting')) ?>" onsubmit="return confirm('<?= $h($t('confirm.prepare_deactivation')) ?>');">
            <input type="hidden" name="token" value="<?= $h($token) ?>" />
            <input type="hidden" name="do" value="prepare_deactivation" />
            <button type="submit" class="btn btn-warning"><?= $h($t('host.prepare')) ?></button>
        </form>
    </div>
</div>

<div class="tablebg">
<table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3">
    <thead><tr>
        <th><?= $h($t('svc.id')) ?></th><th><?= $h($t('svc.domain')) ?></th><th><?= $h($t('host.state')) ?></th>
        <th><?= $h($t('host.original')) ?></th><th><?= $h($t('host.current')) ?></th><th><?= $h($t('host.claims')) ?></th><th><?= $h($t('col.actions')) ?></th>
    </tr></thead>
    <tbody>
    <?php if (empty($items)) : ?>
        <tr><td colspan="7" class="text-center"><?= $h($t('host.empty')) ?></td></tr>
    <?php endif; ?>
    <?php foreach ($items as $item) :
        $state = $item['state'];
        $svc = $item['service'];
        $status = $state['restoration_status'];
        $bad = in_array($status, array('error', 'conflict'), true);
        ?>
        <tr>
            <td><?= (int) $state['service_id'] ?></td>
            <td><?= $svc ? $h($svc['domain']) : $h($t('host.service_missing')) ?></td>
            <td>
                <span class="label label-<?= $bad ? 'danger' : ($status === 'restored' ? 'default' : 'success') ?>"><?= $h($t('state.' . $status)) ?></span>
                <?php if (!empty($state['details'])) : ?><br /><small><?= $h($state['details']) ?></small><?php endif; ?>
            </td>
            <td><?= $state['original_override_status'] ? $h($t('svc.override_on', array('date' => $state['original_override_date'] === '0000-00-00' ? $t('svc.no_expiry') : $state['original_override_date']))) : $h($t('svc.override_off')) ?></td>
            <td><?php if ($svc) :
                $ov = Support::overrideOf($svc);
                echo $ov['status'] ? $h($t('svc.override_on', array('date' => $ov['date'] === '0000-00-00' ? $t('svc.no_expiry') : $ov['date']))) : $h($t('svc.override_off'));
            endif; ?></td>
            <td>
                <?php foreach ($item['claims'] as $claim) : ?>
                    <div><a href="<?= $h($url('invoice', array('invoiceid' => $claim['invoice_id']))) ?>">#<?= (int) $claim['invoice_id'] ?></a>
                        <small>(<?= $h($claim['protection_status']) ?>)</small></div>
                <?php endforeach; ?>
            </td>
            <td>
                <?php if ($bad) : ?>
                    <?php foreach (array('error' => array('retry_restore', 'force_restore'), 'conflict' => array('force_restore', 'accept_current')) as $stateKey => $actions) :
                        if ($status !== $stateKey) { continue; }
                        foreach ($actions as $action) : ?>
                            <form method="post" action="<?= $h($url('hosting')) ?>" style="display:inline"
                                  onsubmit="return confirm('<?= $h($t('confirm.' . $action)) ?>');">
                                <input type="hidden" name="token" value="<?= $h($token) ?>" />
                                <input type="hidden" name="do" value="<?= $h($action) ?>" />
                                <input type="hidden" name="service_id" value="<?= (int) $state['service_id'] ?>" />
                                <button type="submit" class="btn btn-default btn-xs"><?= $h($t('act.' . $action)) ?></button>
                            </form>
                        <?php endforeach;
                    endforeach;
                    if ($status === 'error') : ?>
                        <form method="post" action="<?= $h($url('hosting')) ?>" style="display:inline"
                              onsubmit="return confirm('<?= $h($t('confirm.accept_current')) ?>');">
                            <input type="hidden" name="token" value="<?= $h($token) ?>" />
                            <input type="hidden" name="do" value="accept_current" />
                            <input type="hidden" name="service_id" value="<?= (int) $state['service_id'] ?>" />
                            <button type="submit" class="btn btn-default btn-xs"><?= $h($t('act.accept_current')) ?></button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<div class="panel panel-default" style="margin-top:20px">
    <div class="panel-heading"><strong><?= $h($t('host.recovery_title')) ?></strong></div>
    <div class="panel-body"><?= $h($t('host.recovery_text')) ?></div>
</div>
