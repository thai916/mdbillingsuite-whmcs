<?php
/** WHMCS RUNTIME: concurrent hosting-protection operations from several real PHP processes. */
require __DIR__ . '/boot.php';

use MdBillingSuite\PauseReminders\Container;
use WHMCS\Database\Capsule;

Fx::purge();
Fx::resetModuleData();
Fx::setHostingProtection(true);
$client = Fx::client();
$php = getenv('MDBS_PHP') ?: PHP_BINARY;
$ini = getenv('MDBS_INI');

/** Run N workers at the same instant. @return array decoded results */
$race = function (string $action, int $sid, array $invoices) use ($php, $ini, $client): array {
    $startAt = microtime(true) + 3.0;
    $procs = [];
    foreach ($invoices as $inv) {
        $cmd = [$php];
        if ($ini) {
            array_push($cmd, '-c', $ini);
        }
        array_push($cmd, __DIR__ . '/p02_worker.php', $action, (string) $sid, (string) $inv, (string) $client, sprintf('%.6F', $startAt));
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $procs[] = [$p, $pipes];
    }
    $out = [];
    foreach ($procs as [$p, $pipes]) {
        $o = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
        $j = json_decode(trim(substr($o, (int) strrpos($o, '{'))), true);
        $out[] = $j ?: ['ok' => false, 'code' => 'worker_failed:' . substr($o, 0, 80)];
    }
    return $out;
};

group('Concurrent protect / release against one real service');
t('4 processes protect one service for 4 different invoices at once: one original captured, every claim consistent', function () use ($client, $race) {
    $sid = Fx::service($client, 40, ['overideautosuspend' => 1, 'overidesuspenduntil' => date('Y-m-d', strtotime('+25 days'))]);
    $invoices = [];
    for ($i = 0; $i < 4; $i++) {
        $invoices[] = Fx::invoice($client, [$sid]);
    }
    $res = $race('protect', $sid, $invoices);
    $okCount = count(array_filter($res, fn($r) => $r['ok']));
    ok($okCount >= 1, 'at least one winner: ' . json_encode($res));
    foreach ($res as $r) {
        ok($r['ok'] || in_array($r['code'], ['busy', 'state_blocked', 'state_changed', 'conflict'], true), 'only safe refusals: ' . json_encode($r));
    }
    $state = Container::store()->getState($sid);
    eq([1, date('Y-m-d', strtotime('+25 days'))], [(int) $state['original_override_status'], $state['original_override_date']], 'the ORIGINAL (not the module-applied value) was captured exactly once');
    eq(1, (int) Fx::svc($sid)['overideautosuspend']);
    $claims = Container::store()->countProtections($sid, ['active']);
    eq($okCount, $claims, 'every successful call has exactly one active claim');
    foreach (Container::store()->listProtections(['service_id' => $sid]) as $row) {
        ok(in_array($row['protection_status'], ['active', 'failed'], true), 'no claim left pending: ' . $row['protection_status']);
    }
    // release everything concurrently again
    $active = array_map(fn($r) => (int) $r['invoice_id'], Container::store()->listProtections(['service_id' => $sid, 'statuses' => ['active']]));
    $res2 = $race('release', $sid, $active);
    Container::hosting()->reconcileStates();
    eq(0, Container::store()->countProtections($sid, ['active', 'pending']));
    eq([1, date('Y-m-d', strtotime('+25 days'))], [(int) Fx::svc($sid)['overideautosuspend'], Fx::svc($sid)['overidesuspenduntil']], 'original restored exactly once, never to the module value: ' . json_encode($res2));
    eq('restored', Container::store()->getState($sid)['restoration_status']);
});
t('concurrent release of the same claim is idempotent (exactly one restoration)', function () use ($client, $race) {
    $sid = Fx::service($client);
    $inv = Fx::invoice($client, [$sid]);
    ok(Container::hosting()->protect($inv, $sid, $client, 1)['ok']);
    $res = $race('release', $sid, [$inv, $inv, $inv]);
    eq(0, (int) Fx::svc($sid)['overideautosuspend']);
    eq('restored', Container::store()->getState($sid)['restoration_status']);
    foreach ($res as $r) {
        ok($r['ok'] || $r['code'] === 'restore_needs_review', json_encode($r));
    }
});

Fx::purge();
Fx::resetModuleData();
finish();