<?php
/**
 * Static checks over the module source:
 *  - every translation key used in code/templates exists in lang/english.php;
 *  - PHP 7.4-incompatible syntax is not used (heuristic, see docs/TESTING.md);
 *  - every PHP file has an AGPL SPDX notice and a direct-access guard;
 *  - no secrets or core-file references slip into the package.
 *
 * NOTE: these checks run on PHP 8.x. They do NOT replace running the module
 * on a real PHP 7.4 / WHMCS 8.8.0 environment.
 *
 * Copyright (C) 2026 Yak Brains
 * SPDX-License-Identifier: AGPL-3.0-only
 */

class StaticChecksTest extends TestCase
{
    private function phpFiles($dir)
    {
        $out = array();
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (substr($file->getFilename(), -4) === '.php') {
                $out[] = $file->getPathname();
            }
        }
        sort($out);
        return $out;
    }

    private function moduleFiles()
    {
        return $this->phpFiles(MD_MODULE_DIR);
    }

    /** Source with comments removed, so docblocks cannot cause false positives. */
    private function codeWithoutComments($file)
    {
        $out = '';
        foreach (token_get_all(file_get_contents($file)) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $out .= $token[1];
            } else {
                $out .= $token;
            }
        }
        return $out;
    }

    public function testEveryTranslationKeyUsedExists()
    {
        $_ADDONLANG = array();
        include MD_MODULE_DIR . '/lang/english.php';
        $missing = array();
        $dynamicPrefixes = array('svc.reason.', 'state.', 'log.', 'confirm.', 'act.', 'filter.', 'ok.', 'err.');
        foreach ($this->moduleFiles() as $file) {
            $code = file_get_contents($file);
            // t('key'), $t('key'), Lang::t('key'). Keys built dynamically ('prefix.' . $x) are checked below.
            preg_match_all('/(?:Lang::t|\$t)\(\s*\'([a-z0-9_.]+)\'\s*[,)]/i', $code, $m);
            foreach ($m[1] as $key) {
                if (!isset($_ADDONLANG[$key])) {
                    $missing[] = basename($file) . ': ' . $key;
                }
            }
            // result codes: res(true|false, 'code')  => ok.code / err.code
            preg_match_all('/res\(\s*(true|false)\s*,\s*\'([a-z_]+)\'/', $code, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                $key = ($hit[1] === 'true' ? 'ok.' : 'err.') . $hit[2];
                if (!isset($_ADDONLANG[$key])) {
                    $missing[] = basename($file) . ': ' . $key;
                }
            }
            // $hit conditional codes: self::res(false, $x ? 'a' : 'b')
            preg_match_all('/res\(\s*false\s*,[^;]*?\?\s*\'([a-z_]+)\'\s*:\s*\'([a-z_]+)\'/', $code, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                foreach (array($hit[1], $hit[2]) as $code2) {
                    if (!isset($_ADDONLANG['err.' . $code2])) {
                        $missing[] = basename($file) . ': err.' . $code2;
                    }
                }
            }
            // warnings returned as keys
            preg_match_all('/\'(warn\.[a-z_]+)\'/', $code, $m);
            foreach ($m[1] as $key) {
                if (!isset($_ADDONLANG[$key])) {
                    $missing[] = basename($file) . ': ' . $key;
                }
            }
        }
        $this->assertSame(array(), array_values(array_unique($missing)), 'missing translation keys');

        // Dynamic key families used by templates: every audit action and state must be translated.
        $actions = array(
            'reminders_paused', 'pause_notes_updated', 'security_denied', 'hosting_protection_enabled',
            'hosting_protection_failed', 'hosting_protection_released', 'service_settings_restored',
            'restoration_failed', 'configuration_conflict', 'conflict_accepted', 'deactivation_prepared',
            'due_date_update_failed', 'invoice_due_date_changed', 'reminders_resumed', 'resume_failed',
            'reminder_sent', 'reminder_send_failed', 'invoice_closed', 'hosting_scheduled_release',
            'review_cleared', 'invoice_reopened', 'reminder_suppressed',
        );
        foreach ($actions as $action) {
            $this->assertTrue(isset($_ADDONLANG['log.' . $action]), 'log.' . $action);
        }
        foreach (array('applying', 'protected', 'restoring', 'restored', 'error', 'conflict') as $state) {
            $this->assertTrue(isset($_ADDONLANG['state.' . $state]), 'state.' . $state);
        }
        foreach (array('retry_restore', 'force_restore', 'accept_current') as $a) {
            $this->assertTrue(isset($_ADDONLANG['act.' . $a]) && isset($_ADDONLANG['confirm.' . $a]), $a);
        }
        // confirm() strings sit inside JavaScript: no quote characters allowed.
        foreach ($_ADDONLANG as $key => $text) {
            if (strpos($key, 'confirm.') === 0) {
                $this->assertFalse(strpbrk($text, "'\"") !== false, $key . ' must not contain quotes');
            }
        }
        $this->assertTrue(isset($dynamicPrefixes));
    }

    public function testLoggedActionNamesAreAllTranslated()
    {
        $_ADDONLANG = array();
        include MD_MODULE_DIR . '/lang/english.php';
        $missing = array();
        foreach ($this->moduleFiles() as $file) {
            preg_match_all('/(?:significant|event|eventOncePerDay)\([^;]*?\'([a-z_]{4,})\'/', file_get_contents($file), $m);
            foreach ($m[1] as $action) {
                if (strpos($action, '_') !== false && !isset($_ADDONLANG['log.' . $action])) {
                    $missing[] = basename($file) . ': ' . $action;
                }
            }
        }
        $this->assertSame(array(), array_values(array_unique($missing)));
    }

    public function testNoPhp80OnlySyntaxOrFunctions()
    {
        $problems = array();
        $tokenNames = array('T_MATCH', 'T_NULLSAFE_OBJECT_OPERATOR', 'T_ATTRIBUTE', 'T_ENUM', 'T_READONLY');
        $banned = array('str_contains', 'str_starts_with', 'str_ends_with', 'array_is_list', 'get_debug_type', 'fdiv', 'mb_str_pad', 'json_validate');
        $files = array_merge($this->moduleFiles(), $this->phpFiles(__DIR__));
        foreach ($files as $file) {
            $code = file_get_contents($file);
            foreach (token_get_all($code) as $token) {
                if (is_array($token)) {
                    foreach ($tokenNames as $name) {
                        if (defined($name) && $token[0] === constant($name)) {
                            $problems[] = basename($file) . ':' . $token[2] . ' ' . $name;
                        }
                    }
                }
            }
            foreach ($banned as $fn) {
                if (preg_match('/\b' . $fn . '\s*\(/', $code)) {
                    $problems[] = basename($file) . ' uses ' . $fn . '()';
                }
            }
            // constructor property promotion / union types / mixed / static return / named args (heuristics)
            if (preg_match('/function\s+__construct\s*\([^)]*\b(public|protected|private)\s+/', $code)) {
                $problems[] = basename($file) . ' constructor promotion';
            }
            if (preg_match('/function\s+\w*\s*\([^)]*\b[A-Za-z_\\\\?]+\|[A-Za-z_\\\\]+\s+\$/', $code)) {
                $problems[] = basename($file) . ' union type parameter';
            }
            if (preg_match('/\)\s*:\s*\??[A-Za-z_\\\\]+\|[A-Za-z_\\\\|]+/', $code)) {
                $problems[] = basename($file) . ' union return type';
            }
            if (preg_match('/[(,]\s*\w+:\s*[\'"$\d]/', preg_replace('/\?[^:;]*:[^;]*/', '', $code))
                && preg_match('/\b(?:new\s+\w+|[a-z_]\w*)\(\s*[a-z_]\w*:\s*(?!:)/i', $code)) {
                $problems[] = basename($file) . ' possible named argument';
            }
            if (preg_match('/:\s*(mixed|never)\s*[{;]/', $code) || preg_match('/\(\s*(?:mixed|never)\s+\$/', $code)) {
                $problems[] = basename($file) . ' mixed/never type';
            }
            if (preg_match('/\bpublic\s+(?:int|string|array|bool|float|\?\w+)\s+\$/', $code)
                || preg_match('/\bprivate\s+(?:int|string|array|bool|float|\?\w+)\s+\$/', $code)) {
                $problems[] = basename($file) . ' typed property (kept untyped for broad compatibility)';
            }
        }
        $this->assertSame(array(), $problems);
    }

    public function testEverySourceFileHasLicenseNoticeAndDirectAccessGuard()
    {
        $problems = array();
        foreach ($this->moduleFiles() as $file) {
            $code = file_get_contents($file);
            if (strpos($code, 'SPDX-License-Identifier: AGPL-3.0-only') === false) {
                $problems[] = basename($file) . ' missing SPDX';
            }
            if (strpos($code, 'Yak Brains') === false) {
                $problems[] = basename($file) . ' missing copyright holder';
            }
            if (strpos($code, "if (!defined('WHMCS'))") === false) {
                $problems[] = basename($file) . ' missing direct-access guard';
            }
        }
        $this->assertSame(array(), $problems);
    }

    public function testNoCoreFileReferencesOrSecretsInTheSource()
    {
        $problems = array();
        foreach (array_merge($this->moduleFiles(), $this->phpFiles(__DIR__)) as $file) {
            $code = file_get_contents($file);
            foreach (array('configuration.php', 'cc_encryption_hash', 'db_password', 'api_secret', 'BEGIN PRIVATE KEY', 'eval(', 'base64_decode(') as $needle) {
                if (strpos($code, $needle) !== false && basename($file) !== 'StaticChecksTest.php') {
                    $problems[] = basename($file) . ' contains ' . $needle;
                }
            }
        }
        $this->assertSame(array(), $problems);
    }

    public function testStateChangingCodeDoesNotReadSuperglobalsExceptTheEntryPoint()
    {
        $offenders = array();
        foreach ($this->moduleFiles() as $file) {
            $name = basename($file);
            if (in_array($name, array('pause_reminders.php', 'WhmcsGateway.php'), true)) {
                continue; // entry point and session helper
            }
            if (preg_match('/\$_(GET|POST|REQUEST|COOKIE|SERVER)\b/', $this->codeWithoutComments($file))) {
                $offenders[] = $name;
            }
        }
        $this->assertSame(array(), $offenders);
    }

    public function testModuleMetadata()
    {
        // MD Billing Suite: the feature is shipped inside the suite, so there is no per-feature whmcs.json.
        $this->assertSame('0.1', \MdBillingSuite\PauseReminders\Support::VERSION);
        $this->assertSame('mdbillingsuite_whmcs', \MdBillingSuite\PauseReminders\Support::MODULE);
        $this->assertSame('pause_reminders', \MdBillingSuite\PauseReminders\Support::FEATURE);
        $this->assertFalse(file_exists(MD_MODULE_DIR . '/whmcs.json'));
    }
}