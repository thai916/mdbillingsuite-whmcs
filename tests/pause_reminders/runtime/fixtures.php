<?php
/**
 * Test data for Pause Reminders runtime tests. Everything is tagged and removed again:
 *   clients  : e-mail mdbs-test-*@example.invalid
 *   product  : group "MDBS TEST GROUP" / product "MDBS TEST PRODUCT" with the harmless test server module "mdbstest"
 * The test server module (modules/servers/mdbstest) makes NO network connection: suspend/terminate just report success,
 * so WHMCS's real automation can change the real tblhosting.domainstatus without touching any server.
 */

use WHMCS\Database\Capsule;

final class Fx
{
    public const DOMAIN_SUFFIX = '.mdbs-test.example.invalid';
    public static $gid = 0;
    public static $pid = 0;
    public static $clientId = 0;

    public static function serverModuleDir(): string
    {
        return MDBS_WHMCS_ROOT . '/modules/servers/mdbstest';
    }

    public static function installServerModule(): void
    {
        $dir = self::serverModuleDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/mdbstest.php', <<<'PHP'
<?php
// MD Billing Suite TEST-ONLY server module: no network, no side effects beyond WHMCS's own bookkeeping.
if (!defined('WHMCS')) { die('no'); }
function mdbstest_MetaData() { return ['DisplayName' => 'MDBS test (no-op)', 'APIVersion' => '1.1', 'RequiresServer' => false]; }
function mdbstest_ConfigOptions() { return []; }
function mdbstest_CreateAccount($params) { return 'success'; }
function mdbstest_SuspendAccount($params) { return 'success'; }
function mdbstest_UnsuspendAccount($params) { return 'success'; }
function mdbstest_TerminateAccount($params) { return 'success'; }
PHP
        );
    }

    public static function removeServerModule(): void
    {
        $dir = self::serverModuleDir();
        if (is_dir($dir)) {
            @unlink($dir . '/mdbstest.php');
            @rmdir($dir);
        }
    }

    public static function ensureProduct(): int
    {
        if (self::$pid > 0 && Capsule::table('tblproducts')->where('id', self::$pid)->exists()) {
            return self::$pid;
        }
        self::installServerModule();
        $now = date('Y-m-d H:i:s');
        self::$gid = (int) Capsule::table('tblproductgroups')->insertGetId(['name' => 'MDBS TEST GROUP', 'hidden' => 1, 'order' => 99, 'created_at' => $now, 'updated_at' => $now]);
        $r = localAPI('AddProduct', ['gid' => self::$gid, 'name' => 'MDBS TEST PRODUCT', 'type' => 'hostingaccount', 'paytype' => 'recurring', 'hidden' => true,
            'module' => 'mdbstest', 'pricing' => [1 => ['monthly' => '100.00', 'msetupfee' => '0.00']]]);
        if (($r['result'] ?? '') !== 'success') {
            throw new RuntimeException('AddProduct failed: ' . json_encode($r));
        }
        self::$pid = (int) $r['pid'];
        Capsule::table('tblproducts')->where('id', self::$pid)->update(['servertype' => 'mdbstest']);
        return self::$pid;
    }

    public static function newClient(): int
    {
        $r = localAPI('AddClient', ['firstname' => 'MDBS', 'lastname' => 'Test', 'email' => 'mdbs-test-' . bin2hex(random_bytes(4)) . '@example.invalid',
            'address1' => '1 Test Road', 'city' => 'Testville', 'state' => 'Karnataka', 'postcode' => '560001', 'country' => 'IN',
            'phonenumber' => '9999999999', 'password2' => bin2hex(random_bytes(12)) . 'Aa1!', 'noemail' => true]);
        if (($r['result'] ?? '') !== 'success') {
            throw new RuntimeException('AddClient failed: ' . json_encode($r));
        }
        return (int) $r['clientid'];
    }

    public static function client(): int
    {
        if (self::$clientId === 0 || !Capsule::table('tblclients')->where('id', self::$clientId)->exists()) {
            self::$clientId = self::newClient();
        }
        return self::$clientId;
    }

    /** Active service, due $daysOverdue days ago. Native override settings default to "off". */
    public static function service(int $clientId, int $daysOverdue = 40, array $extra = []): int
    {
        $due = date('Y-m-d', strtotime("-$daysOverdue days"));
        return (int) Capsule::table('tblhosting')->insertGetId(array_merge([
            'userid' => $clientId, 'packageid' => self::ensureProduct(), 'regdate' => $due, 'domain' => 'svc' . bin2hex(random_bytes(3)) . self::DOMAIN_SUFFIX,
            'paymentmethod' => 'banktransfer', 'firstpaymentamount' => 100, 'amount' => 100, 'billingcycle' => 'Monthly', 'nextduedate' => $due,
            'nextinvoicedate' => $due, 'domainstatus' => 'Active', 'overideautosuspend' => 0, 'overidesuspenduntil' => '0000-00-00',
        ], $extra));
    }

    /** Unpaid invoice with one Hosting line item per service id. @return int invoice id */
    public static function invoice(int $clientId, array $serviceIds = [], string $amount = '100.00', int $daysOverdue = 40): int
    {
        $due = date('Y-m-d', strtotime("-$daysOverdue days"));
        $r = localAPI('CreateInvoice', ['userid' => $clientId, 'date' => $due, 'duedate' => $due, 'paymentmethod' => 'banktransfer', 'sendinvoice' => false,
            'itemdescription1' => 'MDBS test item', 'itemamount1' => $amount, 'itemtaxed1' => 0]);
        if (($r['result'] ?? '') !== 'success') {
            throw new RuntimeException('CreateInvoice failed: ' . json_encode($r));
        }
        $id = (int) $r['invoiceid'];
        $first = true;
        foreach ($serviceIds as $sid) {
            if ($first) {
                Capsule::table('tblinvoiceitems')->where('invoiceid', $id)->update(['type' => 'Hosting', 'relid' => $sid]);
                $first = false;
            } else {
                Capsule::table('tblinvoiceitems')->insert(['invoiceid' => $id, 'userid' => $clientId, 'type' => 'Hosting', 'relid' => $sid,
                    'description' => 'MDBS extra service', 'amount' => '0.00', 'taxed' => 0, 'duedate' => $due, 'paymentmethod' => 'banktransfer']);
            }
        }
        return $id;
    }

    public static function svc(int $id): array
    {
        return (array) Capsule::table('tblhosting')->where('id', $id)->first(['domainstatus', 'overideautosuspend', 'overidesuspenduntil', 'nextduedate']);
    }

    public static function setSvc(int $id, array $fields): void
    {
        Capsule::table('tblhosting')->where('id', $id)->update($fields);
    }

    /** Run ONE native WHMCS automation task in a child process (real cron code). Returns the Activity Log lines it wrote. */
    public static function nativeCron(string $task): array
    {
        $before = (int) Capsule::table('tblactivitylog')->max('id');
        $php = getenv('MDBS_PHP') ?: PHP_BINARY;
        $ini = getenv('MDBS_INI');
        $cmd = escapeshellarg($php) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(MDBS_WHMCS_ROOT . '/crons/cron.php') . ' do --' . $task . ' 2>&1';
        $cwd = getcwd();
        chdir(MDBS_WHMCS_ROOT);
        shell_exec($cmd);
        chdir($cwd);
        return Capsule::table('tblactivitylog')->where('id', '>', $before)->orderBy('id')->pluck('description')->all();
    }

    public static function suspendAttempted(array $log, int $serviceId): bool
    {
        foreach ($log as $line) {
            if (strpos($line, 'Suspending Service - Service ID: ' . $serviceId) !== false) {
                return true;
            }
        }
        return false;
    }

    public static function terminateAttempted(array $log, int $serviceId): bool
    {
        foreach ($log as $line) {
            if (strpos($line, 'Terminating Service - Service ID: ' . $serviceId) !== false) {
                return true;
            }
        }
        return false;
    }

    public static function resetModuleData(): void
    {
        foreach (['mod_md_pause_reminders', 'mod_md_pause_reminder_services', 'mod_md_pause_service_state', 'mod_md_pause_reminder_logs'] as $t) {
            Capsule::table($t)->delete();
        }
        \MdBillingSuite\Core\Kv::set('state:pause_reminders', 'enabled');
        \MdBillingSuite\PauseReminders\Support::setNewOperationsAllowed(true);
    }

    public static function setHostingProtection(bool $on): void
    {
        $q = Capsule::table('tbladdonmodules')->where('module', 'mdbillingsuite_whmcs')->where('setting', 'enable_hosting_protection');
        if ($q->exists()) {
            $q->update(['value' => $on ? 'on' : '']);
        } else {
            Capsule::table('tbladdonmodules')->insert(['module' => 'mdbillingsuite_whmcs', 'setting' => 'enable_hosting_protection', 'value' => $on ? 'on' : '']);
        }
    }

    public static function purge(): void
    {
        foreach (Capsule::table('tblclients')->where('email', 'like', 'mdbs-test-%@example.invalid')->pluck('id') as $cid) {
            $invoices = Capsule::table('tblinvoices')->where('userid', $cid)->pluck('id');
            Capsule::table('tblinvoiceitems')->whereIn('invoiceid', $invoices)->delete();
            Capsule::table('tblaccounts')->where('userid', $cid)->delete();
            Capsule::table('tblinvoices')->where('userid', $cid)->delete();
            Capsule::table('tblhosting')->where('userid', $cid)->delete();
            localAPI('DeleteClient', ['clientid' => $cid, 'deleteusers' => true]);
        }
        Capsule::table('tblhosting')->where('domain', 'like', '%' . self::DOMAIN_SUFFIX)->delete();
        foreach (Capsule::table('tblproducts')->where('name', 'MDBS TEST PRODUCT')->pluck('id') as $pid) {
            Capsule::table('tblpricing')->where('relid', $pid)->where('type', 'product')->delete();
            Capsule::table('tblproducts')->where('id', $pid)->delete();
        }
        Capsule::table('tblproductgroups')->where('name', 'MDBS TEST GROUP')->delete();
        self::$pid = 0;
        self::$gid = 0;
        self::$clientId = 0;
        self::removeServerModule();
    }
}