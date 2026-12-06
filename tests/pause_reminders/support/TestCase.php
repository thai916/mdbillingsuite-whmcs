<?php
/**
 * Minimal dependency-free test case.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

class AssertionFailed extends \Exception
{
}

abstract class TestCase
{
    public static $assertions = 0;

    protected function setUp()
    {
    }

    protected function tearDown()
    {
    }

    public function runSetUp()
    {
        $this->setUp();
    }

    public function runTearDown()
    {
        $this->tearDown();
    }

    protected function assertTrue($condition, $message = '')
    {
        self::$assertions++;
        if ($condition !== true) {
            throw new AssertionFailed('Expected true' . ($message ? ": $message" : ''));
        }
    }

    protected function assertFalse($condition, $message = '')
    {
        self::$assertions++;
        if ($condition !== false) {
            throw new AssertionFailed('Expected false' . ($message ? ": $message" : ''));
        }
    }

    protected function assertSame($expected, $actual, $message = '')
    {
        self::$assertions++;
        if ($expected !== $actual) {
            throw new AssertionFailed(
                'Failed asserting that ' . var_export($actual, true) . ' is identical to ' . var_export($expected, true)
                . ($message ? ": $message" : '')
            );
        }
    }

    protected function assertNull($actual, $message = '')
    {
        $this->assertSame(null, $actual, $message);
    }

    protected function assertNotNull($actual, $message = '')
    {
        self::$assertions++;
        if ($actual === null) {
            throw new AssertionFailed('Expected a non-null value' . ($message ? ": $message" : ''));
        }
    }

    protected function assertCount($expected, $array, $message = '')
    {
        $this->assertSame($expected, count($array), $message ?: 'count');
    }

    protected function assertContains($needle, $haystack, $message = '')
    {
        self::$assertions++;
        $found = is_array($haystack) ? in_array($needle, $haystack, true) : strpos((string) $haystack, (string) $needle) !== false;
        if (!$found) {
            $shown = is_array($haystack) ? json_encode($haystack) : substr((string) $haystack, 0, 300);
            throw new AssertionFailed('Failed asserting that "' . $shown . '" contains "' . $needle . '"' . ($message ? ": $message" : ''));
        }
    }

    protected function assertNotContains($needle, $haystack, $message = '')
    {
        self::$assertions++;
        $found = is_array($haystack) ? in_array($needle, $haystack, true) : strpos((string) $haystack, (string) $needle) !== false;
        if ($found) {
            throw new AssertionFailed('Failed asserting that haystack does NOT contain "' . $needle . '"' . ($message ? ": $message" : ''));
        }
    }

    protected function fail($message)
    {
        self::$assertions++;
        throw new AssertionFailed($message);
    }
}
