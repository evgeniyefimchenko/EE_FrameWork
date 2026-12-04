<?php

use classes\system\AccessPolicy;
use classes\system\ControllerBase;
use classes\system\Logger;
use classes\system\PaymentService;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0 | @ee-intent keep manager access narrow and explicit
final class ControllerManager extends ControllerBase {
    public function __construct($view = null) {
        parent::__construct($view);
        if (ENV_CONTROLLER_ACTION !== 'index') {
            SysClass::handleRedirect(404);
            exit;
        }
    }

    public function index($params = []): void {
        if ($params !== []) {
            SysClass::handleRedirect(404);
            return;
        }
        if (!$this->requireCapability('manager.workspace', ['return' => 'manager', 'initiator' => __METHOD__])) {
            return;
        }
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            header('Allow: GET, HEAD', true, 405);
            return;
        }

        header('Cache-Control: no-store');
        $payment = null;
        $status = '';
        $query = is_string($_GET['payment_id'] ?? null) ? trim($_GET['payment_id']) : '';
        $canLookupPayment = AccessPolicy::allowsRole((int) $this->users->data['user_role'], 'payments.lookup');
        if ($canLookupPayment && array_key_exists('payment_id', $_GET)) {
            $id = filter_var($query, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                $status = 'sys.manager_payment_invalid';
            } else {
                try {
                    $record = (new PaymentService())->getPayment($id);
                    if ($record === null) {
                        $status = 'sys.manager_payment_missing';
                    } else {
                        $payment = array_intersect_key($record, array_flip([
                            'payment_id', 'mode', 'provider', 'amount_minor', 'currency', 'status', 'refunded_minor',
                        ]));
                    }
                } catch (\Throwable $error) {
                    Logger::warning('payments', 'Manager payment lookup failed', ['exception' => get_class($error)], ['include_trace' => false]);
                    $status = 'sys.payments_unavailable';
                }
            }
        }

        $user = $this->users->data;
        $this->view->set('manager', [
            'name' => (string) ($user['name'] ?? ''),
            'email' => (string) ($user['email'] ?? ''),
            'notifications' => array_column((array) $this->view->get('notifications'), 'text'),
        ]);
        $this->view->set('payment', $payment);
        $this->view->set('canLookupPayment', $canLookupPayment);
        $this->view->set('paymentQuery', $query);
        $this->view->set('paymentStatus', $status);
        $this->parameters_layout['layout'] = 'manager';
        $this->parameters_layout['title'] = $this->lang['sys.manager_workspace'];
        $this->parameters_layout['layout_content'] = $this->view->read('v_workspace', false);
        $this->showLayout($this->parameters_layout);
    }
}
