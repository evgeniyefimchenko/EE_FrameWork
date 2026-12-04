<?php

use classes\system\ControllerBase;
use classes\system\CsrfService;
use classes\system\Logger;
use classes\system\ProjectModuleRegistry;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent execute only declared and authorized project routes
final class ControllerModules extends ControllerBase {
    public function __construct($view = null) {
        parent::__construct($view);
        if (ENV_CONTROLLER_ACTION !== 'run') {
            SysClass::handleRedirect(404);
            exit;
        }
    }

    public function index($params = []): void {
        http_response_code(404);
    }

    public function run(array $params = []): void {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $name = array_shift($params);
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $registry = ProjectModuleRegistry::forProject()->inspect(true);
        if ($registry['errors'] !== []) {
            http_response_code(503);
            echo '{"error":"invalid_module_configuration"}';
            return;
        }
        $route = is_string($name) && !$params ? ($registry['routes'][$method . ' /modules/run/' . $name] ?? null) : null;
        if (!$route) {
            http_response_code(404);
            echo '{"error":"module_route_not_found"}';
            return;
        }
        if (!$this->requireAccess($route['roles'], ['ajax' => true, 'initiator' => __METHOD__])) {
            return;
        }
        $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
        if ($method !== 'GET' && (!is_string($csrf) || !CsrfService::isValidForUrl('/modules/run/' . $name, $csrf))) {
            http_response_code(403);
            echo '{"error":"csrf_required"}';
            return;
        }
        try {
            $handler = $route['handler'];
            if (!is_callable($handler)) {
                throw new \RuntimeException('Module handler is unavailable.');
            }
            $data = $handler((int) $this->logged_in);
            if (!is_array($data)) {
                throw new \UnexpectedValueException('Module handler must return an array.');
            }
            echo json_encode(['data' => $data], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            Logger::error('project_module', 'Module handler failed', ['module' => $route['module'], 'exception' => get_class($error)], ['include_trace' => false]);
            http_response_code(500);
            echo '{"error":"module_handler_failed"}';
        }
    }
}
