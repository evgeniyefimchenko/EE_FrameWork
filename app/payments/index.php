<?php

use classes\system\PaymentService;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-finance 9112 | @ee-intent accept only reconciled provider notifications
final class ControllerPayments {
    public function __construct($view = null) {}

    public function index($params = []): void {
        http_response_code(404);
    }

    public function notify($params = []): void {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            http_response_code(405);
            return;
        }
        try {
            $raw = file_get_contents('php://input', false, null, 0, 65537);
            if ($raw === false || strlen($raw) > 65536) {
                http_response_code(413);
                return;
            }
            $body = json_decode($raw, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            if (!is_array($body) || count($params) !== 1) {
                http_response_code(400);
                return;
            }
            (new PaymentService())->notify((string) $params[0], $body);
            echo 'OK';
        } catch (\JsonException | \InvalidArgumentException) {
            http_response_code(400);
        } catch (\Throwable) {
            http_response_code(503);
        }
    }
}
