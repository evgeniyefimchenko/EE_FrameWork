<?php

namespace app\admin;

use classes\system\AuthProviderRegistry;
use classes\system\Constants;
use classes\system\ContentWriteTransaction;
use classes\system\IntegrationSecretStore;
use classes\system\OperationResult;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent configure each sign-in method independently
trait AuthSettingsTrait {

    public function auth_settings(array $params = []): void {
        header('Cache-Control: no-store');
        $action = '/admin/auth_settings';
        if (!$this->requireAccess([Constants::ADMIN], ['return' => 'admin/auth_settings', 'initiator' => __METHOD__])) {
            return;
        }
        $en = ee_get_current_lang_code() === 'EN';
        $title = $en ? 'Sign-in methods' : 'Способы входа';
        $error = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!$this->requireCsrfRequest(['redirect' => $action])) {
                return;
            }
            $provider = is_string($_POST['provider'] ?? null) ? $_POST['provider'] : '';
            $id = is_string($_POST['client_id'] ?? null) ? trim($_POST['client_id']) : '';
            $secret = is_string($_POST['client_secret'] ?? null) ? trim($_POST['client_secret']) : '';
            $enabled = ($_POST['enabled'] ?? '') === '1';
            $result = ContentWriteTransaction::run(static function () use ($provider, $id, $secret, $enabled): OperationResult {
                if (!isset(AuthProviderRegistry::NAMES[$provider]) || strlen($id) > 512 || strlen($secret) > 4096) {
                    return OperationResult::validation('invalid');
                }
                $currentId = AuthProviderRegistry::config($provider, 'client_id');
                if (($id !== '' && $id !== $currentId) || $secret !== '') {
                    AuthProviderRegistry::saveCredentials($provider, $id ?: $currentId, $secret);
                }
                return AuthProviderRegistry::setEnabled($provider, $enabled)
                    ? OperationResult::success() : OperationResult::validation('incomplete');
            });
            if ($result->isSuccess()) {
                SysClass::handleRedirect(303, $action . '?saved=1');
                return;
            }
            $error = $en ? 'Could not save. Check the client ID, secret and credential store.' : 'Сохранить не удалось. Проверьте ID приложения, секрет и доступность хранилища.';
        }
        $rows = [];
        foreach (AuthProviderRegistry::NAMES as $provider => $name) {
            $rows[$provider] = [
                'name' => $en && $provider === 'yandex' ? 'Yandex ID' : $name,
                'id' => AuthProviderRegistry::config($provider, 'client_id'),
                'ready' => AuthProviderRegistry::adapter($provider)->isConfigured(),
                'enabled' => AuthProviderRegistry::enabled($provider),
                'callback' => AuthProviderRegistry::callbackUrl($provider),
            ];
        }
        $this->getStandardViews();
        $this->view->set('auth_rows', $rows);
        $this->view->set('auth_settings_en', $en);
        $this->view->set('auth_secret_store_available', IntegrationSecretStore::isAvailable());
        $this->view->set('auth_settings_error', $error);
        $this->view->set('body_view', $this->view->read('v_auth_settings'));
        $this->html = $this->view->read('v_dashboard');
        $this->parameters_layout['layout_content'] = $this->html;
        $this->parameters_layout['layout'] = 'dashboard';
        $this->parameters_layout['title'] = ENV_SITE_NAME . ' - ' . $title;
        $this->showLayout($this->parameters_layout);
    }
}
