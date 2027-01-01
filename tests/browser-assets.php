<?php

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent publish only the executable bytes of annotated scripts
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$write = $argc === 2 && $argv[1] === '--build';
if (!$write && $argc !== 1) {
    fwrite(STDERR, "Usage: php tests/browser-assets.php [--build]\n");
    exit(2);
}

$root = dirname(__DIR__);
$scripts = [
    'app/index/js/login-register.js' => 1,
    'app/admin/js/edit_user.js' => 2,
    'app/admin/js/filters_panel.js' => 1,
    'assets/js/plugins/ee_show_table.js' => 1,
    'assets/js/ee-analytics-choice.js' => 1,
];
foreach ($scripts as $path => $headerLine) {
    $file = $root . '/' . $path;
    $source = file_get_contents($root . '/inc/browser-src/' . basename($path));
    $lines = explode("\n", $source);
    $header = $lines[$headerLine - 1] ?? '';
    if (!preg_match('~^// @ee-align 257 \| @ee-flow 11>3>8 \| (?:@ee-cycle 5>3>6>8>5>1>0 \| )?@ee-intent \S[^|\r\n]*\r?$~D', $header)) {
        throw new RuntimeException("Missing or invalid source header for $path.");
    }
    // Drop exactly one header line, preserving every other byte, including the final newline.
    unset($lines[$headerLine - 1]);
    $public = implode("\n", $lines);
    if (trim($public) === '' || str_contains($public, '@ee-')) {
        throw new RuntimeException("Empty or annotated browser script: $path.");
    }
    if ($write && (!is_file($file) || file_get_contents($file) !== $public)
        && file_put_contents($file, $public, LOCK_EX) !== strlen($public)) {
        throw new RuntimeException("Cannot build $path.");
    }
    if (!is_file($file) || file_get_contents($file) !== $public) {
        throw new RuntimeException("Stale $path. Run php tests/browser-assets.php --build.");
    }
}
echo "Browser scripts verified: " . count($scripts) . "\n";
