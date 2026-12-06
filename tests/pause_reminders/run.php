<?php
/**
 * Dependency-free test runner.
 *
 * Usage: php tests/run.php [--filter=Substring]
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

require __DIR__ . '/bootstrap.php';

$filter = '';
foreach ($argv as $arg) {
    if (strpos($arg, '--filter=') === 0) {
        $filter = substr($arg, 9);
    }
}

$before = get_declared_classes();
foreach (glob(__DIR__ . '/*Test.php') as $file) {
    require_once $file;
}
$classes = array_diff(get_declared_classes(), $before);

$passed = 0;
$failed = array();
$total = 0;
echo 'PHP ' . PHP_VERSION . "\n\n";

foreach ($classes as $class) {
    if (!is_subclass_of($class, 'TestCase')) {
        continue;
    }
    $methods = array();
    foreach (get_class_methods($class) as $method) {
        if (strpos($method, 'test') === 0 && ($filter === '' || stripos($class . '::' . $method, $filter) !== false)) {
            $methods[] = $method;
        }
    }
    if (empty($methods)) {
        continue;
    }
    echo $class . "\n";
    foreach ($methods as $method) {
        $total++;
        $test = new $class();
        try {
            $test->runSetUp();
            $test->$method();
            $test->runTearDown();
            $passed++;
            echo "  [ok]   $method\n";
        } catch (\Throwable $e) {
            $failed[] = array($class . '::' . $method, $e);
            echo "  [FAIL] $method\n         " . get_class($e) . ': ' . $e->getMessage() . "\n";
            echo '         at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
        }
        \MdBillingSuite\PauseReminders\Support::setNow(null);
    }
}

echo "\n----------------------------------------\n";
echo "Tests: $total, passed: $passed, failed: " . count($failed) . ', assertions: ' . TestCase::$assertions . "\n";
exit(empty($failed) ? 0 : 1);
