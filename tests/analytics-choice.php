<?php

use classes\system\AnalyticsChoice;
use classes\system\Lang;
use classes\system\View;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep invalid and stale analytics settings out of cached pages
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// A minimal outer template for View::read(), without a temporary site or filesystem cache.
if (isset($testPageContent)) {
    echo $testPageContent;
    return;
}

define('ENV_SITE', true);
define('ENV_SITE_PATH', dirname(__DIR__) . '/');
define('ENV_PATH_LANG', 'inc/langs/');
define('ENV_CUSTOM_PATH', ENV_SITE_PATH . 'tests/analytics-fixture/');
define('ENV_CONTROLLER_FOLDER', 'index');
define('ENV_VERSION_CORE', require ENV_SITE_PATH . 'inc/version.php');
define('ENV_CACHE', !in_array('--no-cache', $argv, true));
define('ENV_CACHE_LIFETIME', 60);
foreach (['Lang', 'LocalizationRegistry', 'view', 'AnalyticsChoice'] as $class) {
    require ENV_SITE_PATH . 'classes/system/' . $class . '.php';
}

final class AnalyticsChoiceTestCache {
    public static array $pages = [];

    public function isCached(string $path): string|false {
        return isset(self::$pages[$path]) ? $path : false;
    }

    public function getCache(string $path): string {
        return self::$pages[$path];
    }

    public function setCache(string $content, string $path): void {
        self::$pages[$path] = $content;
    }
}
class_alias(AnalyticsChoiceTestCache::class, classes\system\CacheManager::class);

$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$config = [
    'enabled' => true, 'counterId' => 12345, 'revision' => 'v1', 'scope' => 'public', 'ttlDays' => 30,
    'routes' => ['/' => '/home', '/news/item-1.html' => '/news/'], 'goals' => ['contact', 'read_more'],
];
$view = new View();
$check(preg_replace('/<!--.*?-->/s', '', AnalyticsChoice::render($view, [], true)) === '', 'Missing configuration rendered content.');
foreach ([
    ['enabled' => false], ['enabled' => 1], ['counterId' => 0], ['counterId' => '123'],
    ['strictNavigation' => 1], ['strictNavigation' => null],
    ['frame' => ['version' => 1, 'path' => '/analytics/frame', 'messageType' => 'example-view']],
    ['counterId' => 9007199254740992], ['scope' => "test\n"], ['revision' => str_repeat('x', 65)],
    ['scope' => '"><script>'], ['ttlDays' => 0], ['ttlDays' => 366], ['ttlDays' => 1.5],
    ['routes' => []], ['routes' => ['/']], ['routes' => ['/' => '/news?user=42']],
    ['routes' => ['/news#private' => '/']], ['routes' => ['/' => '//other']], ['routes' => ['/../' => '/']],
    ['routes' => ['/' => '/a/./b']], ['routes' => ['/' => '/%2e']], ['routes' => ['/' => "/bad\n"]],
    ['goals' => ['key' => 'name']], ['goals' => ['a', 'b?c']], ['goals' => null],
] as $invalid) {
    $html = AnalyticsChoice::render($view, $invalid + $config, true);
    $check(preg_replace('/<!--.*?-->/s', '', $html) === '', 'Accepted invalid ' . array_key_first($invalid));
}

$check(str_contains(AnalyticsChoice::render($view, $config + ['strictNavigation' => true]), 'strictNavigation&quot;:true'),
    'Strict navigation policy was lost.');
$script = AnalyticsChoice::script();
$check($script === '<script defer src="/assets/js/ee-analytics-choice.js?v=' . ENV_VERSION_CORE . '"></script>',
    'The adapter must receive only the local API.');
$html = AnalyticsChoice::render($view, $config + ['secret' => 'server-only', 'url' => 'other']);
$check(!str_contains($html, '<button') && !str_contains($html, 'server-only'), 'Unexpected data or UI.');
$check(preg_match('/data-ee-analytics-config="([^"]+)"/', $html, $match) === 1, 'Missing settings.');
$check(json_decode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR) === $config,
    'Public settings changed.');

foreach (['RU' => 'Яндекс Метрика', 'EN' => 'Yandex Metrica'] as $language => $title) {
    Lang::init($language);
    $controls = AnalyticsChoice::controls(new View());
    $check(str_contains($controls, $title) && str_contains($controls, 'aria-live="polite"')
        && str_contains($controls, 'data-ee-analytics-status') && !preg_match('/<(script|form|style|dialog)\b/i', $controls),
        'Expected an independent localized choice.');
    foreach (['grant', 'deny', 'revoke'] as $action) {
        $check(str_contains($controls, 'type="button" data-ee-analytics-action="' . $action . '"'), 'Missing action.');
    }
    foreach (['unknown', 'granted', 'denied', 'revoked', 'error'] as $state) {
        $check(preg_match('/data-' . $state . '="[^"]+"/', $controls) === 1, 'Missing state ' . $state);
    }
}

$page = static function (array $settings, string $nextPanel): string {
    $view = new View();
    $template = __DIR__ . '/analytics-choice';
    $choice = AnalyticsChoice::render($view, $settings, true);
    $view->set('testPageContent', $nextPanel);
    $panel = $view->read($template, false, '', true);
    $view->set('testPageContent', $choice . $panel, true);
    return $view->read($template, true, '', true);
};
$check(str_contains($page($config, 'panel-one'), '12345'), 'Initial configuration missing.');
if (ENV_CACHE) {
    $check(count(AnalyticsChoiceTestCache::$pages) === 1 && !str_contains(implode(AnalyticsChoiceTestCache::$pages), '12345'),
        'Cache stored the counter.');
}
$check(preg_replace('/<!--.*?-->/s', '', $page([], 'panel-two')) === 'panel-two', 'Disabling analytics broke the next dynamic block.');
unset($config['goals']);
$fresh = $page(['counterId' => 54321] + $config, 'panel-three');
$check(str_contains($fresh, '54321') && !str_contains($fresh, '12345') && str_contains($fresh, 'panel-three')
    && substr_count($fresh, 'data-ee-analytics-config=') === 1, 'Stale or duplicated cached settings.');
echo "analytics-choice OK\n";
