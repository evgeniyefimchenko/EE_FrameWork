<?php

use classes\helpers\ClassMessages;
use classes\system\AuthIdentityService;
use classes\system\AuthProviderRegistry;
use classes\system\AuthService;
use classes\system\ControllerBase;
use classes\system\CsrfService;
use classes\system\Logger;
use classes\system\Session;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep profile reads and writes scoped to the signed-in user
final class ControllerUser extends ControllerBase {
    public function __construct($view = null) {
        parent::__construct($view);
        header('Cache-Control: private, no-store');
        if (!in_array(ENV_CONTROLLER_ACTION, ['index', 'profile', 'password'], true) || ENV_CONTROLLER_ARGS !== []) {
            SysClass::handleRedirect(404);
        }
        if (!$this->requireCapability('account.workspace', ['return' => 'user', 'initiator' => __METHOD__])) {
            exit;
        }
        $methods = ENV_CONTROLLER_ACTION === 'index' ? ['GET', 'HEAD'] : ['POST'];
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', $methods, true)) {
            header('Allow: ' . implode(', ', $methods), true, 405);
            exit;
        }
        if (ENV_CONTROLLER_ACTION !== 'index') {
            $token = $_POST['csrf'] ?? null;
            if (!is_string($token) || !CsrfService::isValidForUrl('/user/' . ENV_CONTROLLER_ACTION, $token)) {
                SysClass::handleRedirect(403);
            }
        }
    }

    public function index($params = []): void {
        $this->renderAccount();
    }

    public function profile($params = []): void {
        $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
        if (array_diff(array_keys($_POST), ['name', 'csrf'])) {
            http_response_code(422);
            $this->renderAccount(status: 'sys.account_invalid_request');
            return;
        }
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > 255 || preg_match('/[<>\p{Cc}]/u', $name)) {
            http_response_code(422);
            $this->renderAccount($name, 'sys.account_name_invalid');
            return;
        }
        try {
            // Users::setUserData supports additional self-edit fields. Only the name belongs to this form.
            $saved = $this->users->setUserData((int) $this->logged_in, ['name' => $name]);
        } catch (\Throwable $error) {
            Logger::error('users_info', 'Account name update failed', ['exception' => get_class($error)], ['include_trace' => false]);
            $saved = 0;
        }
        if (!$saved) {
            http_response_code(500);
            $this->renderAccount($name, 'sys.profile_save_failed');
            return;
        }
        $this->redirectWithNotice('sys.profile_saved');
    }

    public function password($params = []): void {
        if (array_diff(array_keys($_POST), ['csrf'])) {
            http_response_code(422);
            $this->renderAccount(status: 'sys.account_invalid_request');
            return;
        }
        try {
            $result = (new AuthService())->requestPasswordRecovery((string) $this->users->data['email']);
            if (($result['status'] ?? '') === 'recovery_requested') {
                $this->redirectWithNotice('sys.recovery_link_sent');
                return;
            }
        } catch (\Throwable $error) {
            Logger::error('auth', 'Account recovery request failed', ['exception' => get_class($error)], ['include_trace' => false]);
        }
        http_response_code(503);
        $this->renderAccount(status: 'sys.email_sending_error');
    }

    private function redirectWithNotice(string $message): void {
        Session::set('account_notice_' . (int) $this->logged_in, $message);
        SysClass::handleRedirect(303, '/user');
    }

    private function renderAccount(?string $submittedName = null, string $status = ''): void {
        $userId = (int) $this->logged_in;
        $noticeKey = 'account_notice_' . $userId;
        $notice = (string) Session::get($noticeKey);
        Session::un_set($noticeKey);
        $providers = [];
        foreach (AuthIdentityService::getIdentitiesForUser($userId) as $identity) {
            $provider = (string) $identity['provider'];
            if (isset(AuthProviderRegistry::NAMES[$provider])) {
                $providers[$provider] = $provider === 'yandex' ? $this->lang['sys.account_yandex'] : AuthProviderRegistry::NAMES[$provider];
            }
        }
        $notifications = array_filter((array) $this->view->get('notifications'), static fn(array $row): bool => ($row['source_type'] ?? '') !== 'message');
        $this->view->set('account', [
            'name' => $submittedName ?? (string) $this->users->data['name'],
            'email' => (string) $this->users->data['email'],
            'providers' => $providers,
            'notifications' => array_column($notifications, 'text'),
            'messages' => array_column(ClassMessages::getMessagesUser($userId, false, 5), 'message_text'),
            'profile_csrf' => $this->csrfTokenForUrl('/user/profile'),
            'password_csrf' => $this->csrfTokenForUrl('/user/password'),
            'error' => $status,
            'notice' => $notice,
        ]);
        $this->parameters_layout['layout'] = 'manager';
        $this->parameters_layout['title'] = $this->lang['sys.account_workspace'];
        $this->parameters_layout['layout_content'] = $this->view->read('v_account', false);
        $this->showLayout($this->parameters_layout);
    }
}
