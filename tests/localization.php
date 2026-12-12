<?php

use classes\system\ClientLocalization;
use classes\system\Constants;
use classes\system\Lang;
use classes\system\LocalizationDiagnostics;

// @ee-align 257 | @ee-flow 11>3>8
if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !is_dir($argv[1])) {
    exit(2);
}
$root = rtrim($argv[1], '/\\') . '/localization-' . bin2hex(random_bytes(6)) . '/';
define('ENV_SITE_PATH', $root);
define('ENV_PATH_LANG', 'inc/langs/');
define('ENV_CUSTOM_PATH', $root . 'custom/');
define('ENV_VERSION_CORE', require __DIR__ . '/../inc/version.php');
define('ENV_DOMEN_NAME', 'example.test');
define('ENV_URL_SITE', 'https://example.test');
define('ENV_SITE_NAME', 'Example');
define('ENV_DEF_LANG', 'EN');
define('ENV_PROTO_LANGUAGE', 'EN');
define('ENV_COMPRESS_HTML', false);
function ee_get_lang_locale(string $code): string { return $code === 'RU' ? 'ru-RU' : 'en-US'; }
function ee_get_interface_lang_codes(): array { return Lang::getLangFilesWithoutExtension(); }
function ee_get_content_lang_codes(): array { return ['EN', 'RU']; }
function checkLocalization(bool $condition, string $reason): void {
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}
foreach (['Lang', 'LocalizationRegistry', 'ClientLocalization', 'LocalizationDiagnostics', 'Constants', 'AccessPolicy'] as $class) {
    require __DIR__ . '/../classes/system/' . $class . '.php';
}
mkdir($root . 'inc/langs', 0775, true);
mkdir($root . 'custom/modules/cards/langs', 0775, true);
mkdir($root . 'custom/modules/unused/langs', 0775, true);
mkdir($root . 'custom/langs/ru', 0775, true);
mkdir($root . 'custom/langs/client', 0775, true);
try {
    copy(__DIR__ . '/../inc/localization.php', $root . 'inc/localization.php');
    foreach (['ru', 'en'] as $code) {
        copy(__DIR__ . '/../inc/langs/' . $code . '.php', $root . 'inc/langs/' . $code . '.php');
    }
    $writeDictionary = static function (string $file, array $values) use ($root): void {
        file_put_contents($root . $file, '<?php return ' . var_export($values, true) . ';');
    };
    $namespaces = ['cards' => 'cards', 'unused' => 'unused'];
    $scale = in_array('--scale', $argv, true);
    if ($scale) {
        for ($i = 1; $i <= 100; $i++) {
            $namespaces['module' . $i] = 'module' . $i;
        }
        for ($i = 1; $i <= 20; $i++) {
            $writeDictionary('inc/langs/test' . $i . '.php', []);
        }
    }
    $writeDictionary('custom/localization.php', [
        'namespaces' => $namespaces,
        'packages' => [
            'cards-public' => ['scope' => 'public'],
            'cards-account' => ['scope' => 'account', 'keys' => ['cards.account']],
            'cards-admin' => ['scope' => 'admin', 'keys' => ['cards.admin']],
            'cards-manager' => ['scope' => 'manager', 'keys' => ['cards.manager']],
            'unused-client' => ['scope' => 'public'],
        ],
    ]);
    $writeDictionary('custom/langs/client/cards-public.php', ['cards.title']);
    file_put_contents($root . 'custom/langs/client/unused-client.php', '<?php throw new RuntimeException("Unused package loaded");');
    $writeDictionary('custom/modules/cards/langs/en.php', [
        'cards.title' => 'Title', 'cards.admin' => '</script><b>Admin</b>',
        'cards.manager' => 'Manager only', 'cards.account' => 'Account only',
    ]);
    $writeDictionary('custom/langs/ru/cards.php', ['cards.title' => 'Переопределение']);
    $writeDictionary('custom/langs/ru.php', ['sys.log_in' => 'Вход']);
    file_put_contents($root . 'custom/modules/unused/langs/ru.php', '<?php throw new RuntimeException("Unused namespace loaded");');
    if ($scale) {
        $large = fopen($root . 'custom/modules/unused/langs/ru.php', 'ab');
        fwrite($large, 'return [' . PHP_EOL);
        for ($i = 1; $i <= 200000; $i++) {
            fwrite($large, "'unused.key$i' => 'Representative text for localization',\n");
        }
        fwrite($large, '];');
        fclose($large);
    }
    memory_reset_peak_usage();
    $baselineMemory = memory_get_usage();

    checkLocalization(Lang::init('RU')['sys.log_in'] === 'Вход', 'Legacy override failed.');
    checkLocalization(Lang::get('cards.title') === 'Переопределение', 'Module override failed.');
    checkLocalization(Lang::getByPrefix('cards.t') === ['cards.title' => 'Переопределение'], 'Indexed lookup failed.');
    checkLocalization(Lang::get('cards.manager') === 'Manager only', 'Fallback failed.');
    checkLocalization(!isset(Lang::getAll()['cards.admin']), 'Lazy dictionaries changed the legacy array.');

    $guest = ClientLocalization::render('RU', ['auth', 'cards-public', 'cards-account', 'cards-admin', 'cards-manager']);
    checkLocalization(str_contains($guest, 'auth.') && str_contains($guest, 'cards-public.'), 'Public packages missing.');
    checkLocalization(!str_contains($guest, 'only') && !str_contains($guest, 'cards.admin'), 'Guest received a restricted package.');
    $manager = ClientLocalization::render('RU', ['cards-account', 'cards-admin', 'cards-manager'], true, Constants::MANAGER);
    checkLocalization(str_contains($manager, 'Manager only') && str_contains($manager, 'Account only')
        && !str_contains($manager, 'cards.admin'), 'Manager scope failed.');
    $admin = ClientLocalization::render('RU', ['cards-admin'], true, Constants::ADMIN);
    checkLocalization(str_contains($admin, 'cards.admin') && !str_contains($admin, '</script><b>'), 'Admin scope or escaping failed.');
    checkLocalization(glob($root . 'uploads/runtime/lang/public/RU/*admin*') === [], 'Restricted asset is public.');
    $public = ClientLocalization::asset('RU', 'cards-public');
    checkLocalization(!str_contains(file_get_contents($public), 'cards.account'), 'Public asset contains unrelated keys.');
    $reference = $root . 'uploads/tmp/lang-v1/RU/cards-public.ref';
    touch($public, 1000000000);
    touch($reference, 1000000000);
    clearstatcache();
    checkLocalization(ClientLocalization::asset('RU', 'cards-public') === $public
        && filemtime($public) === 1000000000 && filemtime($reference) === 1000000000, 'Warm cache rebuilt the asset.');
    unlink($public);
    checkLocalization(ClientLocalization::asset('RU', 'cards-public') === $public && is_file($public), 'Missing asset not rebuilt.');
    $baseSize = strlen(gzencode(file_get_contents(ClientLocalization::asset('RU', 'system'))));
    checkLocalization($baseSize < 51200, 'Base client asset is oversized.');
    if ($scale) {
        $memory = memory_get_peak_usage() - $baselineMemory;
        checkLocalization($memory < 5 * 1024 * 1024, 'Localization exceeded the simulated page memory limit.');
        printf("Simulated page: %d bytes peak memory overhead, %d bytes base dictionary (gzip).\n", $memory, $baseSize);
    }
    $writeDictionary('custom/modules/unused/langs/ru.php', ['unused.flag' => 'RU']);
    $writeDictionary('custom/langs/client/unused-client.php', ['unused.flag']);
    $report = LocalizationDiagnostics::check('RU', false);
    checkLocalization(!in_array('client_key_missing', array_column($report['issues'], 'type'), true), 'Shipped client package contains an untranslated key.');
    echo "Localization checks passed.\n";
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
}
