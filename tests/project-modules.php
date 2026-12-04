<?php

use classes\system\ProjectModuleRegistry;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent test module declarations and the activation boundary
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = realpath($argv[1] ?? '');
if (!$root || !is_file($root . '/inc/configuration.php')) {
    throw new RuntimeException('Run on a disposable installed copy.');
}
define('EE_CLI_RUN', true);
define('PROJECT_ROOT_DIR', $root);
chdir($root);
require_once $root . '/inc/bootstrap.php';
ee_bootstrap_runtime();

$path = $root . '/custom/modules';
if (is_dir($path)) {
    throw new RuntimeException('The module test requires a clean custom/modules path.');
}
mkdir($path . '/example.release', 0750, true);
mkdir($path . '/example.conflict');
$manifest = [
    'format' => 1,
    'id' => 'example.release',
    'core' => ['min' => '6.0.0', 'before' => '7.0.0'],
    'permissions' => ['example.release.read' => ['manager']],
    'routes' => [[
        'name' => 'release-probe', 'method' => 'GET', 'permission' => 'example.release.read',
        'handler' => 'custom\\FixtureModuleProbe::read',
    ]],
];
$write = static function (string $file, array $data) use ($path): void {
    if (file_put_contents($path . '/' . $file, json_encode($data, JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Cannot write module fixture.');
    }
};
$expect = static function (bool $valid, string $reason): void {
    if (!$valid) {
        throw new RuntimeException($reason);
    }
};
$write('example.release/module.json', $manifest);
$registry = ProjectModuleRegistry::forProject();
$expect($registry->inspect(true)['routes'] === [], 'Inactive module registered a route.');
$write('enabled.json', ['example.release']);
$expect(isset($registry->inspect(true)['routes']['GET /modules/run/release-probe']), 'Enabled route was not registered.');
$duplicate = $manifest;
$duplicate['id'] = 'example.conflict';
$duplicate['permissions'] = ['example.conflict.read' => ['manager']];
$duplicate['routes'][0]['permission'] = 'example.conflict.read';
$write('example.conflict/module.json', $duplicate);
$expect($registry->inspect()['errors'] !== [], 'Duplicate route was accepted by the checker.');
$duplicate['routes'][0]['name'] = 'conflict-probe';
$duplicate['routes'][0]['permission'] = 'example.conflict.unknown';
$write('example.conflict/module.json', $duplicate);
$expect(isset($registry->inspect()['errors']['example.conflict']), 'Unknown permission was accepted.');
$duplicate['routes'][0]['permission'] = 'example.conflict.read';
$duplicate['core']['min'] = '7.0.0';
$duplicate['core']['before'] = '8.0.0';
$write('example.conflict/module.json', $duplicate);
$expect(isset($registry->inspect()['errors']['example.conflict']), 'Incompatible module was accepted.');
$duplicate['core'] = $manifest['core'];
$write('example.conflict/module.json', $duplicate);
$expect($registry->inspect()['errors'] === [], 'Valid isolated module checks did not pass.');
file_put_contents($root . '/custom/src/FixtureModuleProbe.php', <<<'HANDLER'
<?php
namespace custom;
final class FixtureModuleProbe {
    public static function read(int $userId): array {
        return ['marker' => 'module-workspace', 'user_id' => $userId];
    }
}
HANDLER);
echo "project-modules OK\n";
