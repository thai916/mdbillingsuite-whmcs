<?php
/**
 * Tiny dependency-free test harness (no Composer, no PHPUnit).
 */

$GLOBALS['__t'] = ['pass' => 0, 'fail' => 0, 'failures' => [], 'group' => ''];

function group(string $name): void
{
    $GLOBALS['__t']['group'] = $name;
    echo "\n== $name\n";
}

function t(string $name, callable $fn): void
{
    try {
        $fn();
        $GLOBALS['__t']['pass']++;
        echo "  ok   $name\n";
    } catch (\Throwable $e) {
        $GLOBALS['__t']['fail']++;
        $GLOBALS['__t']['failures'][] = $GLOBALS['__t']['group'] . ' :: ' . $name . ' :: ' . $e->getMessage();
        echo "  FAIL $name\n       " . $e->getMessage() . "\n";
    }
}

function eq($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new \Exception(($msg !== '' ? $msg . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function ok($cond, string $msg = 'assertion failed'): void
{
    if (!$cond) {
        throw new \Exception($msg);
    }
}

function throws(string $class, callable $fn, string $msg = ''): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($e instanceof $class) {
            return;
        }
        throw new \Exception("expected $class, got " . get_class($e) . ($msg ? " ($msg)" : ''));
    }
    throw new \Exception("expected $class to be thrown" . ($msg ? " ($msg)" : ''));
}

function finish(): void
{
    $t = $GLOBALS['__t'];
    echo "\n----------------------------------------\n";
    echo "passed: {$t['pass']}  failed: {$t['fail']}\n";
    foreach ($t['failures'] as $f) {
        echo " - $f\n";
    }
    exit($t['fail'] > 0 ? 1 : 0);
}
