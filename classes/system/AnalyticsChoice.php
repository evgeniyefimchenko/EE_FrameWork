<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0 | @ee-intent expose only validated public analytics settings
final class AnalyticsChoice {

    public static function render(View $view, array $config, bool $controls = false): string {
        $settings = self::publicSettings($config);
        if ($settings === null && (!ENV_CACHE || !defined('ENV_CONTROLLER_FOLDER'))) {
            return '';
        }

        // Keep the dynamic slot even when disabled. View numbers subsequent blocks in order.
        return self::block($view, $settings === null ? '' : self::scriptTag($settings), $controls && $settings !== null);
    }

    /** Load the local API without automatic configuration for a project adapter. */
    public static function script(): string {
        return self::scriptTag(null);
    }

    /** Render just the choice inside an existing settings panel. */
    public static function controls(View $view): string {
        return self::block($view, '', true);
    }

    private static function block(View $view, string $script, bool $controls): string {
        $view->set('eeAnalyticsChoiceBlock', ['script' => $script, 'controls' => $controls], true);
        return $view->read(ENV_SITE_PATH . 'app/index/views/v_analytics_choice', false, '', true);
    }

    private static function scriptTag(?array $settings): string {
        $src = '/assets/js/ee-analytics-choice.js?v=' . rawurlencode(ENV_VERSION_CORE);
        $attribute = '';
        if ($settings !== null) {
            $json = json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $attribute = ' data-ee-analytics-config="' . htmlspecialchars($json, ENT_QUOTES, 'UTF-8') . '"';
        }
        return '<script defer src="' . $src . '"' . $attribute . '></script>';
    }

    private static function publicSettings(array $config): ?array {
        // A server frame requires an explicit JS adapter. Never downgrade it to the built-in provider.
        if (($config['enabled'] ?? null) !== true || array_key_exists('frame', $config)) {
            return null;
        }
        $counterId = $config['counterId'] ?? null;
        $revision = $config['revision'] ?? null;
        $scope = $config['scope'] ?? null;
        $ttlDays = $config['ttlDays'] ?? null;
        $routes = $config['routes'] ?? null;
        $goals = array_key_exists('goals', $config) ? $config['goals'] : [];
        if (!is_int($counterId) || $counterId < 1 || $counterId > 9007199254740991
            || !self::validToken($revision) || !self::validToken($scope)
            || !is_int($ttlDays) || $ttlDays < 1 || $ttlDays > 365
            || !is_array($routes) || $routes === []
            || (array_key_exists('strictNavigation', $config) && !is_bool($config['strictNavigation']))
            || !is_array($goals) || !array_is_list($goals)) {
            return null;
        }
        foreach ($routes as $path => $alias) {
            if (!self::validPath($path) || !self::validPath($alias)) {
                return null;
            }
        }
        foreach ($goals as $goal) {
            if (!is_string($goal) || !preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/', $goal)) {
                return null;
            }
        }

        return [
            'enabled' => true,
            'counterId' => $counterId,
            'revision' => $revision,
            'scope' => $scope,
            'ttlDays' => $ttlDays,
            'routes' => $routes,
            'goals' => $goals,
            ...array_intersect_key($config, ['strictNavigation' => true]),
        ];
    }

    private static function validToken(mixed $value): bool {
        return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/', $value) === 1;
    }

    private static function validPath(mixed $path): bool {
        return is_string($path) && preg_match('#\A/[A-Za-z0-9._~/-]*\z#', $path) === 1
            && !str_contains($path, '//') && !preg_match('#/\.{1,2}(?:/|\z)#', $path);
    }
}
