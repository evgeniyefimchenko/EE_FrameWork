<?php

namespace app\admin;

use classes\system\ContentWriteTransaction;
use classes\system\IntegrationSecretStore;
use classes\system\Logger;
use classes\system\OperationResult;
use classes\system\PaymentService;
use classes\system\Session;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0 | @ee-finance 9112 | @ee-intent keep money operations authorized and traceable
trait PaymentsTrait {
    private const PAYMENT_CREDENTIALS = [
        'yookassa' => ['shop_id', 'secret_key'],
        'tbank' => ['terminal_key', 'password'],
    ];

    public function payments(array $params = []): void {
        if (!$this->requireCapability('payments.journal', ['initiator' => __METHOD__])) {
            return;
        }
        if ($params !== []) {
            SysClass::handleRedirect(404);
            return;
        }
        header('Cache-Control: no-store');
        $service = new PaymentService();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!$this->requireCapability('payments.settings', ['initiator' => __METHOD__])
                || !$this->requireCsrfRequest(['redirect' => '/admin/payments'])) {
                return;
            }
            $this->updatePaymentSettings($service);
            SysClass::handleRedirect(303, '/admin/payments');
            return;
        }

        $filters = [];
        foreach (['id', 'provider', 'status', 'mode'] as $name) {
            $filters[$name] = $this->paymentInput($_GET, $name);
        }
        if (filter_var($filters['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            unset($filters['id']);
        }
        $filters = array_filter($filters, static fn(string $value): bool => $value !== '');
        $page = $this->paymentPositiveInt($_GET, 'page') ?: 1;
        $page = min($page, intdiv(PHP_INT_MAX, 30));
        $providers = $rows = [];
        $hasNext = false;
        $notice = $this->takePaymentNotice();
        try {
            $providers = $service->providers();
            $rows = $service->listPayments(31, ($page - 1) * 30, $filters);
            $hasNext = count($rows) > 30;
            $rows = array_slice($rows, 0, 30);
        } catch (\Throwable $error) {
            $this->logPaymentAdminError($error);
            $notice = ['key' => 'sys.payments_unavailable', 'ok' => false];
        }
        $this->renderPaymentsPage('v_payments', 'sys.payments_title', [
            'providers' => $providers,
            'rows' => $rows,
            'filters' => $filters,
            'page' => $page,
            'hasNext' => $hasNext,
            'notice' => $notice,
            'secretStorageAvailable' => IntegrationSecretStore::isAvailable(),
        ]);
    }

    public function payment(array $params = []): void {
        if (!$this->requireCapability('payments.journal', ['initiator' => __METHOD__])) {
            return;
        }
        $id = $this->paymentPositiveInt($params, 0);
        if ($id === 0 || count($params) !== 1) {
            SysClass::handleRedirect(404);
            return;
        }
        header('Cache-Control: no-store');
        $service = new PaymentService();
        $url = '/admin/payment/' . $id;
        $tokenName = 'ee_payment_refund_' . $id;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $action = $this->paymentInput($_POST, 'action');
            $capability = $action === 'refresh' ? 'payments.reconcile' : 'payments.refund';
            if (!$this->requireCapability($capability, ['initiator' => __METHOD__])
                || !$this->requireCsrfRequest(['redirect' => $url])) {
                return;
            }
            $this->runPaymentAction($service, $id, $tokenName);
            SysClass::handleRedirect(303, $url);
            return;
        }

        try {
            $payment = $service->getPayment($id);
            if ($payment === null) {
                SysClass::handleRedirect(404);
                return;
            }
            $history = $service->history($id);
        } catch (\Throwable $error) {
            $this->logPaymentAdminError($error);
            $this->setPaymentNotice('sys.payments_unavailable', false);
            SysClass::handleRedirect(302, '/admin/payments');
            return;
        }
        $requestKey = (string) Session::get($tokenName);
        if ($requestKey === '') {
            $requestKey = bin2hex(random_bytes(24));
            Session::set($tokenName, $requestKey);
        }
        $this->renderPaymentsPage('v_payment', 'sys.payments_detail', [
            'payment' => $payment, 'history' => $history, 'requestKey' => $requestKey,
            'notice' => $this->takePaymentNotice(),
        ]);
    }

    private function updatePaymentSettings(PaymentService $service): void {
        $provider = $this->paymentInput($_POST, 'provider');
        if (!isset(self::PAYMENT_CREDENTIALS[$provider])) {
            $this->setPaymentNotice('sys.payments_bad_input', false);
            return;
        }
        try {
            if ($this->paymentInput($_POST, 'action') === 'probe') {
                $result = $service->testConnection($provider);
                $ok = ($result['ok'] ?? false) === true;
                $this->setPaymentNotice($ok ? 'sys.payments_probe_ok' : 'sys.payments_probe_failed', $ok);
                return;
            }
            $mode = $this->paymentInput($_POST, 'mode');
            $enabled = $this->paymentInput($_POST, 'enabled') === '1';
            $fields = self::PAYMENT_CREDENTIALS[$provider];
            $identifier = $this->paymentInput($_POST, $fields[0]);
            $secret = $this->paymentInput($_POST, $fields[1]);
            if ($this->paymentInput($_POST, 'action') !== 'save' || !in_array($mode, ['test', 'live'], true)
                || (($identifier === '') !== ($secret === '')) || strlen($identifier) > 200 || strlen($secret) > 500) {
                $this->setPaymentNotice('sys.payments_bad_input', false);
                return;
            }
            $saved = ContentWriteTransaction::run(static function () use ($provider, $mode, $enabled, $identifier, $secret, $fields): OperationResult {
                if ($identifier !== '') {
                    IntegrationSecretStore::write('payments.' . $provider . '.' . $mode, [
                        $fields[0] => $identifier, $fields[1] => $secret,
                    ]);
                }
                SysClass::setOption('payments.' . $provider . '.mode', $mode);
                SysClass::setOption('payments.' . $provider . '.enabled', $enabled ? '1' : '0');
                return OperationResult::success();
            });
            if ($saved->isFailure()) {
                $this->setPaymentNotice('sys.payments_failed', false);
                return;
            }
            Logger::audit('payments', 'Payment provider settings changed', [
                'actor_id' => (int) $this->logged_in, 'provider' => $provider, 'mode' => $mode, 'enabled' => $enabled,
            ], ['include_trace' => false]);
            $this->setPaymentNotice('sys.payments_saved', true);
        } catch (\Throwable $error) {
            $this->logPaymentAdminError($error);
            $this->setPaymentNotice('sys.payments_failed', false);
        }
    }

    private function runPaymentAction(PaymentService $service, int $id, string $tokenName): void {
        $action = $this->paymentInput($_POST, 'action');
        try {
            switch ($action) {
                case 'refresh':
                    $service->refresh($id);
                    break;
                case 'refund':
                    $amount = $this->paymentPositiveInt($_POST, 'amount_minor');
                    $key = $this->paymentInput($_POST, 'request_key');
                    if ($amount <= 0 || $key === '' || !hash_equals((string) Session::get($tokenName), $key)) {
                        $this->setPaymentNotice('sys.payments_bad_input', false);
                        return;
                    }
                    $service->refund($id, $amount, $key);
                    Session::un_set($tokenName);
                    break;
                case 'retry':
                    $refundId = $this->paymentPositiveInt($_POST, 'refund_id');
                    $refunds = $service->history($id)['refunds'];
                    if ($refundId === 0 || !in_array($refundId, array_map('intval', array_column($refunds, 'refund_id')), true)) {
                        $this->setPaymentNotice('sys.payments_bad_input', false);
                        return;
                    }
                    $service->retryRefund($refundId);
                    break;
                default:
                    $this->setPaymentNotice('sys.payments_bad_input', false);
                    return;
            }
            Logger::audit('payments', 'Payment operator action accepted', [
                'actor_id' => (int) $this->logged_in, 'payment_id' => $id, 'action' => $action,
            ], ['include_trace' => false]);
            $this->setPaymentNotice('sys.payments_action_done', true);
        } catch (\Throwable $error) {
            $this->logPaymentAdminError($error);
            $this->setPaymentNotice('sys.payments_failed', false);
        }
    }

    private function renderPaymentsPage(string $view, string $title, array $data): void {
        $this->getStandardViews();
        foreach ($data as $key => $value) {
            $this->view->set($key, $value);
        }
        $this->view->set('body_view', $this->view->read($view));
        $this->parameters_layout['layout_content'] = $this->view->read('v_dashboard');
        $this->parameters_layout['title'] = $this->lang[$title];
        $this->parameters_layout['layout'] = 'dashboard';
        $this->showLayout($this->parameters_layout);
    }

    private function paymentInput(array $input, string|int $key): string {
        return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    }

    private function paymentPositiveInt(array $input, string|int $key): int {
        return (int) filter_var($this->paymentInput($input, $key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }

    private function setPaymentNotice(string $key, bool $ok): void {
        Session::set('ee_payment_notice', ['key' => $key, 'ok' => $ok ? 1 : 0]);
    }

    private function takePaymentNotice(): array {
        $notice = Session::get('ee_payment_notice');
        Session::un_set('ee_payment_notice');
        return is_array($notice) ? $notice : [];
    }

    private function logPaymentAdminError(\Throwable $error): void {
        Logger::warning('payments', 'Payment administration failed', ['exception' => get_class($error)], ['include_trace' => false]);
    }
}
