<?php
/** WHMCS RUNTIME: hosting protection against REAL tblhosting, UpdateClientProduct and WHMCS's native automation (cron). */
require __DIR__ . '/boot.php';

use MdBillingSuite\PauseReminders\Container;
use MdBillingSuite\PauseReminders\HostingProtectionManager as HPM;
use WHMCS\Database\Capsule;

Fx::purge();
Fx::resetModuleData();
Fx::setHostingProtection(true);
$client = Fx::client();
$hosting = Container::hosting();
$reminders = Container::reminders();
$store = Container::store();
const ADMIN = 1; // existing administrator id, only recorded in history (never modified)
$state = fn(int $sid) => $store->getState($sid);

group('UpdateClientProduct against real WHMCS (F-02)');
t('indefinite override: 0000-00-00 is accepted, stored and read back exactly', function () use ($client) {
    $sid = Fx::service($client);
    $r = localAPI('UpdateClientProduct', ['serviceid' => $sid, 'overideautosuspend' => 'on', 'overidesuspenduntil' => '0000-00-00']);
    eq('success', $r['result']);
    eq([1, '0000-00-00'], [(int) Fx::svc($sid)['overideautosuspend'], Fx::svc($sid)['overidesuspenduntil']]);
});
t('a garbled date is silently stored as 0000-00-00 by WHMCS (module must never send unvalidated dates)', function () use ($client) {
    $sid = Fx::service($client, 40, ['overidesuspenduntil' => '2030-01-01', 'overideautosuspend' => 1]);
    $r = localAPI('UpdateClientProduct', ['serviceid' => $sid, 'overideautosuspend' => 'on', 'overidesuspenduntil' => 'garbage']);
    eq('success', $r['result']);
    eq('0000-00-00', Fx::svc($sid)['overidesuspenduntil'], 'WHMCS turned garbage into an INDEFINITE override');
});

group('Protect and restore (real service rows)');
t('protect applies the indefinite override, saves the original, release restores it exactly', function () use ($client, $hosting, $store, $state) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    $r = $hosting->protect($inv, $sid, $client, ADMIN);
    ok($r['ok'], json_encode($r));
    eq([1, '0000-00-00'], [(int) Fx::svc($sid)['overideautosuspend'], Fx::svc($sid)['overidesuspenduntil']]);
    eq('protected', $state($sid)['restoration_status']);
    eq([0, '0000-00-00'], [(int) $state($sid)['original_override_status'], $state($sid)['original_override_date']]);
    $rel = $hosting->release($inv, $sid, ADMIN, 'test');
    ok($rel['ok'], json_encode($rel));
    eq([0, '0000-00-00'], [(int) Fx::svc($sid)['overideautosuspend'], Fx::svc($sid)['overidesuspenduntil']]);
    eq('restored', $state($sid)['restoration_status']);
});
t('an original dated override (admin had set one) is restored to that exact date', function () use ($client, $hosting, $state) {
    $date = date('Y-m-d', strtotime('+20 days'));
    $sid = Fx::service($client, 40, ['overideautosuspend' => 1, 'overidesuspenduntil' => $date]);
    $inv = Fx::invoice($client, [$sid]);
    ok($hosting->protect($inv, $sid, $client, ADMIN)['ok']);
    eq('0000-00-00', Fx::svc($sid)['overidesuspenduntil']);
    ok($hosting->release($inv, $sid, ADMIN, 'test')['ok']);
    eq([1, $date], [(int) Fx::svc($sid)['overideautosuspend'], Fx::svc($sid)['overidesuspenduntil']]);
});
t('a service of another client is refused (IDOR) and nothing is written', function () use ($client, $hosting) {
    $other = Fx::newClient();
    $sid = Fx::service($other);
    $inv = Fx::invoice($client, []);
    $r = $hosting->protect($inv, $sid, $client, ADMIN);
    ok(!$r['ok']);
    eq(0, (int) Fx::svc($sid)['overideautosuspend']);
});
t('a Suspended / Terminated service cannot be protected', function () use ($client, $hosting) {
    $sid = Fx::service($client, 40, ['domainstatus' => 'Suspended']);
    $inv = Fx::invoice($client, [$sid]);
    ok(!$hosting->protect($inv, $sid, $client, ADMIN)['ok']);
});

group('NATIVE WHMCS automation honours (or ignores) the override (real cron, test server module)');
t('control: an unprotected overdue service IS suspended by the real AutoSuspensions task', function () use ($client) {
    $sid = Fx::service($client);
    Fx::invoice($client, [$sid]);
    $log = Fx::nativeCron('AutoSuspensions');
    ok(Fx::suspendAttempted($log, $sid), 'WHMCS tried to suspend it: ' . implode(' | ', array_slice($log, 0, 4)));
    eq('Suspended', Fx::svc($sid)['domainstatus']);
});
t('a protected overdue service is NOT touched; after release the next run suspends it', function () use ($client, $hosting) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    ok($hosting->protect($inv, $sid, $client, ADMIN)['ok']);
    $log = Fx::nativeCron('AutoSuspensions');
    ok(!Fx::suspendAttempted($log, $sid), 'WHMCS must not even try to suspend a protected service');
    eq('Active', Fx::svc($sid)['domainstatus']);
    ok($hosting->release($inv, $sid, ADMIN, 'test')['ok']);
    $log = Fx::nativeCron('AutoSuspensions');
    ok(Fx::suspendAttempted($log, $sid));
    eq('Suspended', Fx::svc($sid)['domainstatus']);
});
t('native TERMINATION also skips a service carrying the override (AutoTermination enabled only for this test)', function () use ($client, $hosting) {
    $old = Capsule::table('tblconfiguration')->whereIn('setting', ['AutoTermination', 'AutoTerminationDays'])->pluck('value', 'setting')->all();
    try {
        \WHMCS\Config\Setting::setValue('AutoTermination', 'on');
        \WHMCS\Config\Setting::setValue('AutoTerminationDays', '1');
        $prot = Fx::service($client, 90, ['domainstatus' => 'Active']);
        $free = Fx::service($client, 90, ['domainstatus' => 'Active']);
        $inv = Fx::invoice($client, [$prot], '100.00', 90);
        ok($hosting->protect($inv, $prot, $client, ADMIN)['ok']);
        Fx::setSvc($prot, ['domainstatus' => 'Suspended']);   // as if suspended before protection started
        Fx::setSvc($free, ['domainstatus' => 'Suspended']);
        $log = Fx::nativeCron('AutoTerminations');
        ok(Fx::terminateAttempted($log, $free), 'control service is terminated');
        ok(!Fx::terminateAttempted($log, $prot), 'protected service must not be terminated');
        eq('Suspended', Fx::svc($prot)['domainstatus']);
    } finally {
        foreach (['AutoTermination', 'AutoTerminationDays'] as $k) {
            \WHMCS\Config\Setting::setValue($k, $old[$k] ?? '');
        }
    }
});
t('a past-dated override no longer protects (WHMCS runs the suspension)', function () use ($client) {
    $sid = Fx::service($client, 40, ['overideautosuspend' => 1, 'overidesuspenduntil' => date('Y-m-d', strtotime('-3 days'))]);
    Fx::invoice($client, [$sid]);
    $log = Fx::nativeCron('AutoSuspensions');
    ok(Fx::suspendAttempted($log, $sid));
});

group('Reference counting with REAL invoice payment hooks');
t('two invoices protect one service: paying one keeps protection, paying the last restores', function () use ($client, $hosting, $state, $reminders) {
    $sid = Fx::service($client);
    $a = Fx::invoice($client, [$sid]);
    $b = Fx::invoice($client, [$sid]);
    foreach ([$a, $b] as $i) {
        $r = $reminders->savePause($i, ADMIN, ['pause' => 1, 'hosting' => 1, 'hosting_form' => 1, 'services' => [$sid], 'reason' => 'test']);
        ok($r['ok'], json_encode($r));
    }
    eq(2, Container::store()->countProtections($sid, ['active', 'pending']));
    $r = localAPI('AddInvoicePayment', ['invoiceid' => $a, 'transid' => 'mdbs-t-' . bin2hex(random_bytes(3)), 'gateway' => 'banktransfer', 'amount' => '100.00']);
    eq('success', $r['result'], json_encode($r));
    eq('Paid', Capsule::table('tblinvoices')->where('id', $a)->value('status'));
    eq(1, Container::store()->countProtections($sid, ['active', 'pending']), 'claim of the paid invoice released through the real InvoicePaid hook');
    eq([1, '0000-00-00'], [(int) Fx::svc($sid)['overideautosuspend'], Fx::svc($sid)['overidesuspenduntil']], 'still protected by invoice B');
    $r = localAPI('AddInvoicePayment', ['invoiceid' => $b, 'transid' => 'mdbs-t-' . bin2hex(random_bytes(3)), 'gateway' => 'banktransfer', 'amount' => '100.00']);
    eq('success', $r['result']);
    eq([0, '0000-00-00'], [(int) Fx::svc($sid)['overideautosuspend'], Fx::svc($sid)['overidesuspenduntil']], 'original restored after the last claim');
    eq('restored', $state($sid)['restoration_status']);
});
t('cancelling an invoice (real UpdateInvoice -> InvoiceCancelled hook) releases its protection', function () use ($client, $hosting, $reminders) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    $r = $reminders->savePause($inv, ADMIN, ['pause' => 1, 'hosting' => 1, 'hosting_form' => 1, 'services' => [$sid], 'reason' => 'test']);
    ok($r['ok'], json_encode($r));
    $r = localAPI('UpdateInvoice', ['invoiceid' => $inv, 'status' => 'Cancelled']);
    eq('success', $r['result'], json_encode($r));
    eq(0, (int) Fx::svc($sid)['overideautosuspend']);
});

group('Administrator changes and failures');
t('a manual change during protection is never silently overwritten (conflict), and can be resolved explicitly', function () use ($client, $hosting, $state) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    ok($hosting->protect($inv, $sid, $client, ADMIN)['ok']);
    localAPI('UpdateClientProduct', ['serviceid' => $sid, 'overideautosuspend' => 'on', 'overidesuspenduntil' => date('Y-m-d', strtotime('+9 days'))]); // admin edit
    $r = $hosting->release($inv, $sid, ADMIN, 'test');
    ok(!$r['ok']);
    eq('conflict', $state($sid)['restoration_status']);
    eq(date('Y-m-d', strtotime('+9 days')), Fx::svc($sid)['overidesuspenduntil'], "the administrator's value is left alone");
    ok($hosting->acceptCurrent($sid, ADMIN)['ok']);
    eq(date('Y-m-d', strtotime('+9 days')), Fx::svc($sid)['overidesuspenduntil']);
});
t('forcing restoration of a conflict writes the saved original back', function () use ($client, $hosting, $state) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    ok($hosting->protect($inv, $sid, $client, ADMIN)['ok']);
    localAPI('UpdateClientProduct', ['serviceid' => $sid, 'overideautosuspend' => 'on', 'overidesuspenduntil' => date('Y-m-d', strtotime('+30 days'))]);
    ok(!$hosting->release($inv, $sid, ADMIN, 'test')['ok']);
    ok($hosting->forceRestore($sid, ADMIN)['ok']);
    eq(0, (int) Fx::svc($sid)['overideautosuspend']);
    eq('restored', $state($sid)['restoration_status']);
});

/** Gateway wrapper with failure injection around the REAL WhmcsGateway. */
class FaultyGateway implements \MdBillingSuite\PauseReminders\GatewayInterface
{
    public $inner;
    public $failWrites = 0;      // next N setServiceOverride calls fail
    public $silentNoop = 0;      // next N setServiceOverride calls report success but change nothing
    public function __construct($inner) { $this->inner = $inner; }
    public function getInvoice(int $i): ?array { return $this->inner->getInvoice($i); }
    public function setInvoiceDueDate(int $i, string $d): array { return $this->inner->setInvoiceDueDate($i, $d); }
    public function readInvoiceDueDate(int $i): ?string { return $this->inner->readInvoiceDueDate($i); }
    public function getService(int $s): ?array { return $this->inner->getService($s); }
    public function setServiceOverride(int $s, bool $e, string $d): array
    {
        if ($this->failWrites > 0) { $this->failWrites--; return ['ok' => false, 'error' => 'injected failure']; }
        if ($this->silentNoop > 0) { $this->silentNoop--; return ['ok' => true, 'error' => '']; }
        return $this->inner->setServiceOverride($s, $e, $d);
    }
    public function sendInvoiceReminder(int $i): array { return $this->inner->sendInvoiceReminder($i); }
    public function getClients(array $c): array { return $this->inner->getClients($c); }
    public function getAdminNames(array $a): array { return $this->inner->getAdminNames($a); }
    public function getAutomationSettings(): array { return $this->inner->getAutomationSettings(); }
    public function logActivity(string $m): void { $this->inner->logActivity($m); }
}
$faulty = new FaultyGateway(Container::gateway());
$fh = new HPM($store, $faulty, Container::audit());

t('a failed apply leaves the real service untouched and the claim failed', function () use ($client, $fh, $faulty, $state) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    $faulty->failWrites = 1;
    $r = $fh->protect($inv, $sid, $client, ADMIN);
    ok(!$r['ok']);
    eq([0, '0000-00-00'], [(int) Fx::svc($sid)['overideautosuspend'], Fx::svc($sid)['overidesuspenduntil']]);
    $row = Container::store()->getProtection($inv, $sid);
    eq('failed', $row['protection_status']);
    eq('restored', $state($sid)['restoration_status']);
});
t('a "successful" API call that changed nothing is detected by reading the service back', function () use ($client, $fh, $faulty) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    $faulty->silentNoop = 1;
    $r = $fh->protect($inv, $sid, $client, ADMIN);
    ok(!$r['ok'], 'must not claim protection that is not there');
    eq(0, (int) Fx::svc($sid)['overideautosuspend']);
});
t('a failed restoration keeps the recovery information, retries succeed, and the daily reconcile also retries', function () use ($client, $hosting, $fh, $faulty, $state) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    ok($fh->protect($inv, $sid, $client, ADMIN)['ok']);
    $faulty->failWrites = 5;
    $r = $fh->release($inv, $sid, ADMIN, 'test');
    ok(!$r['ok']);
    eq('error', $state($sid)['restoration_status']);
    eq(1, (int) Fx::svc($sid)['overideautosuspend'], 'still protected: failure never leaves the service half-restored');
    $faulty->failWrites = 0;
    ok($fh->retryRestore($sid, ADMIN)['ok']);
    eq(0, (int) Fx::svc($sid)['overideautosuspend']);
    eq('restored', $state($sid)['restoration_status']);
});
t('an interrupted restore (stale "restoring") is completed by the daily reconcile', function () use ($client, $hosting, $store, $state) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    ok($hosting->protect($inv, $sid, $client, ADMIN)['ok']);
    $store->casProtection($inv, $sid, ['active'], ['protection_status' => 'released', 'released_at' => date('Y-m-d H:i:s')]);
    $store->casState($sid, ['protected'], ['restoration_status' => 'restoring']);
    Capsule::table('mod_md_pause_service_state')->where('service_id', $sid)->update(['updated_at' => date('Y-m-d H:i:s', time() - 3600)]);
    $hosting->reconcileStates();
    eq(0, (int) Fx::svc($sid)['overideautosuspend']);
    eq('restored', $state($sid)['restoration_status']);
});
t('an interrupted apply (stale "applying") is rolled back by the daily reconcile', function () use ($client, $hosting, $store, $state) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    $store->insertState($sid, ['original_override_status' => 0, 'original_override_date' => '0000-00-00', 'module_applied_override_status' => 1,
        'module_applied_override_date' => '0000-00-00', 'restoration_status' => 'applying']);
    $store->saveProtection($inv, $sid, ['protection_status' => 'pending']);
    localAPI('UpdateClientProduct', ['serviceid' => $sid, 'overideautosuspend' => 'on', 'overidesuspenduntil' => '0000-00-00']); // crashed after the write
    Capsule::table('mod_md_pause_service_state')->where('service_id', $sid)->update(['updated_at' => date('Y-m-d H:i:s', time() - 3600)]);
    Capsule::table('mod_md_pause_reminder_services')->where('service_id', $sid)->update(['updated_at' => date('Y-m-d H:i:s', time() - 3600)]);
    $hosting->reconcileStates();
    eq(0, (int) Fx::svc($sid)['overideautosuspend'], 'orphaned protection removed');
    eq('restored', $state($sid)['restoration_status']);
});
t('a service deleted while protected does not break release', function () use ($client, $hosting) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    ok($hosting->protect($inv, $sid, $client, ADMIN)['ok']);
    Capsule::table('tblhosting')->where('id', $sid)->delete();
    $r = $hosting->release($inv, $sid, ADMIN, 'test');
    ok($r['ok'], json_encode($r));
});

group('Deactivation preparation (real services)');
t('prepareForDeactivation restores every protected service and leaves nothing unresolved', function () use ($client, $hosting, $store) {
    Fx::resetModuleData();
    $s1 = Fx::service($client);
    $s2 = Fx::service($client, 40, ['overideautosuspend' => 1, 'overidesuspenduntil' => date('Y-m-d', strtotime('+15 days'))]);
    $i1 = Fx::invoice($client, [$s1]);
    $i2 = Fx::invoice($client, [$s2]);
    ok($hosting->protect($i1, $s1, $client, ADMIN)['ok']);
    ok($hosting->protect($i2, $s2, $client, ADMIN)['ok']);
    $res = $hosting->prepareForDeactivation(ADMIN);
    eq([], $res['unresolved']);
    eq(0, (int) Fx::svc($s1)['overideautosuspend']);
    eq([1, date('Y-m-d', strtotime('+15 days'))], [(int) Fx::svc($s2)['overideautosuspend'], Fx::svc($s2)['overidesuspenduntil']]);
});

Fx::purge();
Fx::resetModuleData();
finish();