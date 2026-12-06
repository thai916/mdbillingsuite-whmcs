<?php
/**
 * MD Pause Reminders - page layout (navigation + flash messages).
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
/** @var callable $h @var callable $t @var callable $url */
$tabs = array(
    'dashboard' => 'nav.dashboard',
    'hosting' => 'nav.hosting',
    'history' => 'nav.history',
);
?>
<link rel="stylesheet" href="<?= $h($cssHref) ?>" />
<div class="md-pr">
    <ul class="nav nav-tabs md-pr-tabs">
        <?php foreach ($tabs as $key => $label) : ?>
            <li class="<?= $current === $key ? 'active' : '' ?>">
                <a href="<?= $h($url($key)) ?>"><?= $h($t($label)) ?></a>
            </li>
        <?php endforeach; ?>
    </ul>

    <div class="alert alert-warning md-pr-preview">
        <strong><?= $h($t('preview.title')) ?></strong> <?= $h($t('preview.text')) ?>
    </div>

    <?php if (!empty($flash['messages'])) : ?>
        <div class="alert alert-<?= $h($flash['type']) ?>">
            <?php foreach ($flash['messages'] as $message) : ?>
                <div><?= $h($message) ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?= $body /* already-escaped HTML produced by our own templates */ ?>

    <p class="md-pr-footer text-muted">
        MD Pause Reminders v<?= $h(\MdBillingSuite\PauseReminders\Support::VERSION) ?> &middot; Yak Brains &middot; AGPL-3.0-only
    </p>
</div>
