<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0 | @ee-intent validate project integration before activation
final class ProjectModuleRegistry {
    private const ID = '/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+$/D';
    private const ROUTE = '/^[a-z][a-z0-9_-]{0,62}$/D';
    private const METHODS = ['GET', 'POST', 'PATCH', 'PUT', 'DELETE'];

    public function __construct(private readonly string $directory, private readonly string $coreVersion) {}

    public static function forProject(): self {
        return new self(ENV_CUSTOM_PATH . 'modules', (string) ENV_VERSION_CORE);
    }

    public function inspect(bool $enabledOnly = false): array {
        $errors = [];
        $modules = [];
        $routes = [];
        try {
            $enabledFile = $this->directory . '/enabled.json';
            $enabled = is_file($enabledFile) ? $this->json($enabledFile) : [];
            if (!array_is_list($enabled) || array_any($enabled, static fn($id) => !is_string($id) || !preg_match(self::ID, $id))
                || count($enabled) !== count(array_unique($enabled))) {
                throw new \RuntimeException('enabled.json must contain a list of distinct module IDs.');
            }
        } catch (\Throwable $error) {
            return ['modules' => [], 'routes' => [], 'errors' => ['enabled.json' => [$error->getMessage()]]];
        }
        $ids = $enabledOnly ? $enabled : array_unique(array_merge($enabled, array_map(
            static fn(string $file): string => basename(dirname($file)),
            glob($this->directory . '/*/module.json') ?: []
        )));
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            try {
                $module = $this->readModule($id);
                $module['enabled'] = in_array($id, $enabled, true);
                $modules[$id] = $module;
                foreach ($module['routes'] as $name => $route) {
                    if (isset($routes[$name])) {
                        $errors[$id][] = 'Route ' . $name . ' is already declared by ' . $routes[$name]['module'] . '.';
                        continue;
                    }
                    $routes[$name] = $route + ['module' => $id];
                }
            } catch (\Throwable $error) {
                $errors[$id][] = $error->getMessage();
            }
        }
        return ['modules' => $modules, 'routes' => $routes, 'errors' => $errors];
    }

    private function readModule(string $id): array {
        if (!preg_match(self::ID, $id) || strlen($id) > 96) {
            throw new \RuntimeException('Invalid module ID.');
        }
        $root = realpath($this->directory);
        $directory = realpath($this->directory . '/' . $id);
        if ($root === false || $directory === false || dirname($directory) !== $root || basename($directory) !== $id) {
            throw new \RuntimeException('Module directory is missing.');
        }
        $manifestFile = realpath($directory . '/module.json');
        if ($manifestFile === false || dirname($manifestFile) !== $directory) {
            throw new \RuntimeException('module.json is missing.');
        }
        $manifest = $this->json($manifestFile);
        if (($manifest['format'] ?? null) !== 1 || ($manifest['id'] ?? null) !== $id) {
            throw new \RuntimeException('Invalid manifest format or ID.');
        }
        $core = $manifest['core'] ?? [];
        $min = $core['min'] ?? null;
        $before = $core['before'] ?? null;
        if (!is_string($min) || !is_string($before) || !preg_match('/^\d+\.\d+\.\d+$/D', $min)
            || !preg_match('/^\d+\.\d+\.\d+$/D', $before) || version_compare($min, $before, '>=')) {
            throw new \RuntimeException('Declare a valid core.min and exclusive core.before.');
        }
        if (version_compare($this->coreVersion, $min, '<') || version_compare($this->coreVersion, $before, '>=')) {
            throw new \RuntimeException('Module is incompatible with the installed core version.');
        }
        $model = $manifest['model'] ?? null;
        if ($model !== null) {
            $file = is_string($model) && str_ends_with($model, '.json') ? realpath($directory . '/' . $model) : false;
            if ($file === false || !str_starts_with($file, $directory . DIRECTORY_SEPARATOR)) {
                throw new \RuntimeException('Model package must be a JSON file inside the module.');
            }
            $package = $this->json($file);
            if (($package['schema'] ?? null) !== 'ee_content_model' || ($package['version'] ?? null) !== 1) {
                throw new \RuntimeException('Unsupported model package.');
            }
        }

        $permissions = [];
        $allowedRoles = AccessPolicy::roleNames();
        $declarations = $manifest['permissions'] ?? [];
        if (!is_array($declarations)) {
            throw new \RuntimeException('Invalid permissions declaration.');
        }
        foreach ($declarations as $key => $roles) {
            if (!is_string($key) || !str_starts_with($key, $id . '.') || !preg_match(self::ID, $key)
                || !is_array($roles) || !array_is_list($roles) || $roles === []
                || array_any($roles, static fn($role) => !is_string($role) || !isset($allowedRoles[$role]))) {
                throw new \RuntimeException('Invalid module capability or role.');
            }
            $permissions[$key] = array_values(array_unique(array_map(static fn(string $role): int => $allowedRoles[$role], $roles)));
        }
        $routes = [];
        $routeList = $manifest['routes'] ?? [];
        if (!is_array($routeList) || !array_is_list($routeList)) {
            throw new \RuntimeException('Routes must be declared as a list.');
        }
        foreach ($routeList as $route) {
            $name = $route['name'] ?? null;
            $method = $route['method'] ?? null;
            $permission = $route['permission'] ?? null;
            $handler = $route['handler'] ?? null;
            if (!is_string($name) || !preg_match(self::ROUTE, $name) || !in_array($method, self::METHODS, true)
                || !is_string($permission) || !isset($permissions[$permission])
                || !is_string($handler) || !preg_match('~^custom(?:\\\\[a-zA-Z_][a-zA-Z0-9_]*)+::[a-zA-Z_][a-zA-Z0-9_]*$~D', $handler)) {
                throw new \RuntimeException('Invalid route, handler or capability.');
            }
            $key = $method . ' /modules/run/' . $name;
            if (isset($routes[$key])) {
                throw new \RuntimeException('Duplicate route ' . $key . '.');
            }
            $routes[$key] = ['method' => $method, 'handler' => $handler, 'permission' => $permission, 'roles' => $permissions[$permission]];
        }
        return ['core' => $core, 'model' => $model, 'permissions' => $declarations, 'routes' => $routes];
    }

    private function json(string $file): array {
        if (!is_file($file) || !is_readable($file) || filesize($file) > 1048576) {
            throw new \RuntimeException('Module JSON file is missing or exceeds 1 MiB.');
        }
        $document = json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($document)) {
            throw new \RuntimeException('Expected a JSON document.');
        }
        return $document;
    }
}
