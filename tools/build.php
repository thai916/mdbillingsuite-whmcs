<?php
/**
 * Reproducible package build for MD Billing Suite.
 *
 *   php tools/build.php                     builds dist/mdbillingsuite_whmcs-<version>-development-preview.zip (+ .sha256)
 *   php tools/build.php --verify            builds twice and fails unless both archives are byte-identical
 *   php tools/build.php --update-manifest   rewrites tools/manifest.txt from the tree (developer action; review the diff)
 *
 * The build REFUSES to produce a package unless the shipped tree matches tools/manifest.txt exactly and every file passes
 * the content checks below (syntax, direct-access guard, no credentials, no test doubles, no test endpoints).
 */

$root = dirname(__DIR__);
$src = $root . '/modules/addons/mdbillingsuite_whmcs';
$dist = $root . '/dist';
$manifestFile = __DIR__ . '/manifest.txt';
const FIXED_MTIME = 1767225600; // 2026-01-01T00:00:00Z: the archive must not depend on build time

function fail(string $m): void
{
    fwrite(STDERR, "BUILD FAILED: $m\n");
    exit(1);
}

// ---- version -------------------------------------------------------------------------------
$boot = (string) file_get_contents($src . '/core/bootstrap.php');
if (!preg_match("/define\('MDBS_VERSION', '([0-9]+\.[0-9]+\.[0-9]+)'\)/", $boot, $m)) {
    fail('MDBS_VERSION not found in core/bootstrap.php');
}
$version = $m[1];
$qpBoot = (string) file_get_contents($src . '/features/quick_pay/lib/bootstrap.php');
if (!preg_match("/define\('MDBS_VERSION', '([0-9.]+)'\)/", $qpBoot, $m2) || $m2[1] !== $version) {
    fail('Quick Pay bootstrap carries a different MDBS_VERSION');
}
$changelog = (string) file_get_contents($src . '/CHANGELOG.md');
if (strpos($changelog, "## [$version]") === false) {
    fail("CHANGELOG.md has no entry for $version");
}
foreach (['README.md', 'CHANGELOG.md'] as $doc) {
    if (stripos((string) file_get_contents("$src/$doc"), 'Development Preview') === false) {
        fail("$doc must carry the Development Preview label");
    }
}

// ---- collect files (whitelist by type) -----------------------------------------------------
$allowedExt = ['php', 'md', 'css'];
$allowedNames = ['LICENSE', '.htaccess'];
$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!$f->isFile()) {
        continue;
    }
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($src) + 1));
    $name = $f->getFilename();
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true) && !in_array($name, $allowedNames, true)) {
        fail("unexpected file type in package tree: $rel");
    }
    $files[] = $rel;
}
sort($files, SORT_STRING);

// ---- explicit manifest ---------------------------------------------------------------------
if (in_array('--update-manifest', $argv, true)) {
    file_put_contents($manifestFile, implode("\n", $files) . "\n");
    echo 'manifest updated: ' . count($files) . " files\n";
    exit(0);
}
$expected = array_values(array_filter(array_map('trim', explode("\n", (string) @file_get_contents($manifestFile)))));
sort($expected, SORT_STRING);
$extra = array_diff($files, $expected);
$missing = array_diff($expected, $files);
if ($extra || $missing) {
    fail("shipped tree differs from tools/manifest.txt\n  unexpected: " . implode(', ', $extra) . "\n  missing: " . implode(', ', $missing));
}

// ---- content checks -----------------------------------------------------------------------
$seamFiles = ['features/quick_pay/lib/Support.php', 'core/Legacy.php'];   // the only places allowed to mention MDBS_TESTING
$errors = [];
foreach ($files as $rel) {
    $path = "$src/$rel";
    $txt = (string) file_get_contents($path);
    if (strpos($txt, "\r") !== false) {
        $errors[] = "$rel: contains CR characters (archive must be LF-only for reproducibility)";
    }
    if (substr($rel, -4) === '.php') {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            $errors[] = "$rel: syntax error: " . implode(' ', $out);
        }
        if (!preg_match('/defined\(.WHMCS.\)|defined\(.MDBS_QP_LIB.\)|require_once __DIR__/', $txt) && basename($rel) !== 'index.php') {
            $errors[] = "$rel: no direct-access guard";
        }
        if (basename($rel) === 'index.php' && strpos($txt, 'Silence is golden') === false && strpos($txt, "defined('WHMCS')") === false) {
            $errors[] = "$rel: unexpected index.php content";
        }
        $isTemplate = strpos($rel, '/templates/') !== false;   // PHP templates legitimately end with HTML
        if (!$isTemplate && preg_match('/\?>\s*\S/', $txt)) {
            $errors[] = "$rel: trailing output after closing tag";
        }
        $code = '';
        foreach (token_get_all($txt) as $tok) {
            if (!is_array($tok) || ($tok[0] !== T_COMMENT && $tok[0] !== T_DOC_COMMENT)) {
                $code .= is_array($tok) ? $tok[1] : $tok;
            }
        }
        if (preg_match('/\b(var_dump|print_r|dd\(|dump\()/', $code)) {
            $errors[] = "$rel: debug output function";
        }
        if (preg_match('/\b(eval\s*\(|base64_decode\s*\(|shell_exec\s*\(|passthru\s*\(|proc_open\s*\(|popen\s*\()/', $code)) {
            $errors[] = "$rel: dangerous function";
        }
        if (strpos($txt, "define('MDBS_TESTING'") !== false || strpos($txt, 'define("MDBS_TESTING"') !== false) {
            $errors[] = "$rel: defines MDBS_TESTING";
        }
        if (strpos($txt, 'MDBS_TESTING') !== false && !in_array($rel, $seamFiles, true)) {
            $errors[] = "$rel: MDBS_TESTING may only appear in " . implode(', ', $seamFiles);
        }
        if (strpos($txt, 'MDBS_LEGACY_DIR') !== false && $rel !== 'core/Legacy.php') {
            $errors[] = "$rel: MDBS_LEGACY_DIR is a test seam of core/Legacy.php only";
        }
    }
    if (preg_match('/rzp_(test|live)_[A-Za-z0-9]{8,}/', $txt)) {
        $errors[] = "$rel: looks like a Razorpay key id";
    }
    if (preg_match('/\b[a-f0-9]{64}\b/i', $txt)) {
        $errors[] = "$rel: 64-hex string (secret/hash?)";
    }
    if (preg_match('/(secret|password|passwd|api[_-]?key)\s*[=:]\s*[\'"][^\'"\s]{12,}[\'"]/i', $txt)) {
        $errors[] = "$rel: hard-coded credential-like assignment";
    }
    if (preg_match('/whsec_|sk_live_|-----BEGIN [A-Z ]*PRIVATE KEY-----/', $txt)) {
        $errors[] = "$rel: private-key / webhook-secret marker";
    }
    if (preg_match('/class\s+(Mock\w+|Fake\w+|Faulty\w+)|MockRazorpay|MockGatewayConfig|FakeTransport|simulate_payment|mock_payment/i', $txt)) {
        $errors[] = "$rel: contains test double / mock-payment code";
    }
    if (preg_match('/D:[\\\\\/]Laragon|C:[\\\\\/]Users|whmcs8\.test|example\.invalid|mdbsui_|MDBS TEST/i', $txt)) {
        $errors[] = "$rel: local path / test-data reference";
    }
    if (substr($rel, -4) === '.php' && strpos($txt, 'whmcs_order_id') !== false && !preg_match('/NOT .whmcs_order_id|never .whmcs_order_id|`whmcs_order_id`|no .whmcs_order_id|whmcs_order_id. note|not .whmcs_order_id|Deliberately NOT|never uses|never set/i', $txt)) {
        $errors[] = "$rel: whmcs_order_id referenced outside a 'must not use' comment";
    }
}
if ($errors) {
    fail("\n  - " . implode("\n  - ", $errors));
}

// ---- build ---------------------------------------------------------------------------------
function build(string $src, array $files, string $target): void
{
    if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0777, true);
    }
    @unlink($target);
    $zip = new ZipArchive();
    if ($zip->open($target, ZipArchive::CREATE) !== true) {
        fail('cannot create ' . $target);
    }
    foreach ($files as $rel) {
        $name = 'modules/addons/mdbillingsuite_whmcs/' . $rel;
        $zip->addFromString($name, (string) file_get_contents("$src/$rel"));
        $zip->setMtimeName($name, FIXED_MTIME);
        $zip->setCompressionName($name, ZipArchive::CM_DEFLATE, 9);
        $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16);
    }
    $zip->setArchiveComment('MD Billing Suite - Development Preview - AGPL-3.0-only');
    if (!$zip->close()) {
        fail('zip close failed');
    }
}

$target = "$dist/mdbillingsuite_whmcs-$version-development-preview.zip";
build($src, $files, $target);
$hash = hash_file('sha256', $target);

if (in_array('--verify', $argv, true)) {
    $second = "$dist/.verify.zip";
    build($src, $files, $second);
    $same = hash_file('sha256', $second) === $hash;
    @unlink($second);
    if (!$same) {
        fail('NOT reproducible: two builds differ');
    }
    echo "reproducible: two independent builds are byte-identical\n";
}
file_put_contents("$target.sha256", $hash . '  ' . basename($target) . "\n");

// ---- post-build inspection of the archive itself -------------------------------------------
$z = new ZipArchive();
$z->open($target);
$names = [];
for ($i = 0; $i < $z->numFiles; $i++) {
    $names[] = $z->getNameIndex($i);
}
$z->close();
foreach ($names as $n) {
    if (strpos($n, 'modules/addons/mdbillingsuite_whmcs/') !== 0 || preg_match('#(^|/)(tests?|fixtures?|mocks?|tools|dist)/#i', $n) || strpos($n, '..') !== false) {
        fail("unexpected entry in archive: $n");
    }
}
echo "version : $version (Development Preview)\n";
echo "archive : $target\n";
echo "sha256  : $hash\n";
echo 'files   : ' . count($names) . ' (' . number_format(filesize($target)) . " bytes)\n";