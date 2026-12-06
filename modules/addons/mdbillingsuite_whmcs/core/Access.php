<?php
/**
 * MD Billing Suite - administrator access checks
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace MdBillingSuite\Core;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
final class Access
{
    const MODULE = 'mdbillingsuite_whmcs';

    public static function adminId(): int
    {
        return isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0;
    }

    /** Addon access control (Setup > Addon Modules > Access Control). Fails closed. */
    public static function addonAccess(int $adminId = -1): bool
    {
        $adminId = $adminId < 0 ? self::adminId() : $adminId;
        if ($adminId <= 0) {
            return false;
        }
        try {
            $roleId = (int) \WHMCS\Database\Capsule::table('tbladmins')->where('id', $adminId)->value('roleid');
            $access = (string) \WHMCS\Database\Capsule::table('tbladdonmodules')
                ->where('module', self::MODULE)->where('setting', 'access')->value('value');
            if ($roleId <= 0 || $access === '') {
                return false;
            }
            return in_array((string) $roleId, array_map('trim', explode(',', $access)), true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** WHMCS role permission such as "Configure Addon Modules". Fails closed. */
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
}