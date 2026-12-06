<?php
/**
 * STATIC compatibility scan of the whole shipped tree (heuristic, NOT a runtime test).
 * Flags syntax/functions newer than PHP 7.4 (the documented floor). PHP 7.4 itself is not installed here, so this is the
 * only evidence for 7.4 and is reported as "static review", never as "runtime tested".
 *   php tests/suite/static_check.php
 */
$tree = dirname(__DIR__, 2) . '/modules/addons/mdbillingsuite_whmcs';
$tokens = ['T_MATCH', 'T_NULLSAFE_OBJECT_OPERATOR', 'T_ATTRIBUTE', 'T_ENUM', 'T_READONLY'];
$banned = ['str_contains', 'str_starts_with', 'str_ends_with', 'array_is_list', 'get_debug_type', 'get_resource_id', 'fdiv', 'mb_str_pad', 'json_validate', 'array_find'];
$problems = [];
$n = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (substr($f->getFilename(), -4) !== '.php') {
        continue;
    }
    $n++;
    $code = file_get_contents($f->getPathname());
    $rel = substr($f->getPathname(), strlen($tree) + 1);
    foreach (token_get_all($code) as $tok) {
        if (is_array($tok)) {
            foreach ($tokens as $name) {
                if (defined($name) && $tok[0] === constant($name)) {
                    $problems[] = "$rel:{$tok[2]} $name";
                }
            }
        }
    }
    foreach ($banned as $fn) {
        if (preg_match('/(?<![>:\w])' . $fn . '\s*\(/', $code)) {
            $problems[] = "$rel uses $fn()";
        }
    }
    if (preg_match('/function\s+__construct\s*\([^)]*\b(public|protected|private|readonly)\s+/', $code)) {
        $problems[] = "$rel constructor property promotion (8.0)";
    }
    if (preg_match('/function\s+\w*\s*\([^)]*\b[A-Za-z_\\\\?]+\|[A-Za-z_\\\\]+\s+\$/', $code) || preg_match('/\)\s*:\s*\??[A-Za-z_\\\\]+\|[A-Za-z_\\\\|]+/', $code)) {
        $problems[] = "$rel union type (8.0)";
    }
    if (preg_match('/:\s*(mixed|never|static)\s*[{;]/', $code) || preg_match('/\(\s*(?:mixed|never)\s+\$/', $code)) {
        $problems[] = "$rel mixed/never/static type (8.0+)";
    }
    if (preg_match('/\bcatch\s*\(\s*[A-Za-z_\\\\]+\s*\)/', $code) === 0 && preg_match('/\bcatch\s*\{/', $code)) {
        $problems[] = "$rel catch without variable (8.0)";
    }
    if (preg_match('/[(,]\s*\$\w+\s*:\s*[\'"$\d]|\b[a-z_]\w*:\s*[\'"$\d]\s*[,)]/i', preg_replace('/\?[^:;]*:[^;]*/', '', $code)) && preg_match('/\b(?:new\s+\w+|[a-z_]\w*)\(\s*[a-z_]\w*:\s*(?!:)/i', $code)) {
        $problems[] = "$rel possible named argument (8.0)";
    }
}
echo "scanned $n PHP files; problems: " . count($problems) . "\n";
foreach ($problems as $p) {
    echo " - $p\n";
}
exit($problems ? 1 : 0);