<?php
/**
 * Creates / removes TEMPORARY administrator accounts for real-UI tests. Test-only, never packaged.
 *   php admins.php setup <credsFile>   - creates roles + admins, writes credentials ONLY to <credsFile> (deleted by the runner)
 *   php admins.php teardown            - removes every row it created (roles, perms, admins, admin log, addon access value)
 * Existing administrators and roles are never modified. Passwords are random and never printed.
 */
$mode = $argv[1] ?? '';
define('MDBS_UI_TAG', 'MDBS UI TEMP');
chdir('D:/Laragon/www/whmcs8');
ob_start();
require 'D:/Laragon/www/whmcs8/init.php';
ob_end_clean();
use WHMCS\Database\Capsule;

$spec = [
    'full'     => ['perms' => [1, 46, 33, 158, 35, 100, 11, 12, 58], 'addon' => true],
    'limited'  => ['perms' => [1, 46, 33, 158], 'addon' => true],        // addon access, but no "Manage Invoice" / "Configure Addon Modules"
    'noaccess' => ['perms' => [1, 46, 33, 158], 'addon' => false],       // can open Addon Modules menu, role NOT granted this addon
];
function teardown(): void
{
    $roles = Capsule::table('tbladminroles')->where('name', 'like', MDBS_UI_TAG . '%')->pluck('id')->all();
    $admins = Capsule::table('tbladmins')->where('username', 'like', 'mdbsui_%')->pluck('id', 'username')->all();
    Capsule::table('tbladminperms')->whereIn('roleid', $roles ?: [0])->delete();
    Capsule::table('tbladmins')->where('username', 'like', 'mdbsui_%')->delete();
    Capsule::table('tbladminroles')->whereIn('id', $roles ?: [0])->delete();
    Capsule::table('tbladminlog')->where('adminusername', 'like', 'mdbsui_%')->delete();
    Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->where('setting', 'access')->delete();
    echo 'removed roles=', count($roles), ' admins=', count($admins), "\n";
}
if ($mode === 'teardown') {
    teardown();
    exit(0);
}
if ($mode !== 'setup' || empty($argv[2])) {
    exit(64);
}
teardown();
$creds = [];
$ids = [];
foreach ($spec as $key => $s) {
    $rid = Capsule::table('tbladminroles')->insertGetId(['name' => MDBS_UI_TAG . ' ' . $key, 'widgets' => '', 'reports' => '', 'systememails' => 0, 'accountemails' => 0, 'supportemails' => 0]);
    foreach ($s['perms'] as $p) {
        Capsule::table('tbladminperms')->insert(['roleid' => $rid, 'permid' => $p]);
    }
    $user = 'mdbsui_' . $key;
    $pw = bin2hex(random_bytes(10)) . 'Aa1!';
    $now = date('Y-m-d H:i:s');
    Capsule::table('tbladmins')->insert([
        'uuid' => sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff)),
        'roleid' => $rid, 'username' => $user, 'password' => '', 'passwordhash' => password_hash($pw, PASSWORD_BCRYPT),
        'authmodule' => '', 'authdata' => '', 'firstname' => 'MDBS', 'lastname' => 'UITemp', 'email' => $user . '@example.invalid', 'signature' => '', 'notes' => '',
        'template' => 'blend', 'language' => '', 'disabled' => 0, 'loginattempts' => 0, 'supportdepts' => '', 'ticketnotifications' => '', 'homewidgets' => '',
        'password_reset_key' => '', 'password_reset_data' => '', 'hidden_widgets' => '', 'widget_order' => '', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $creds[$key] = ['user' => $user, 'pass' => $pw, 'role' => $rid, 'addon' => $s['addon']];
    $ids[$key] = $rid;
}
file_put_contents($argv[2], json_encode($creds));
echo 'created roles: ', json_encode($ids), "\n";