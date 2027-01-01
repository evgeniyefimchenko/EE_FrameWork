<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent bind registration to the browser and redirect only an established session

use classes\system\ControllerBase;
use classes\system\AccessPolicy;
use classes\system\SysClass;
use classes\system\Session;
use classes\system\AuthService;
use classes\system\AuthProviderRegistry;
use classes\system\CsrfService;
use classes\system\AuthSessionService;
use classes\system\Constants;
use classes\system\EntityPublicUrlService;
use classes\system\LegalConsentService;
use classes\helpers\ClassMail;
use classes\system\Hook;
use custom\legal\LegalDocumentService;

/**
 * Класс контроллера главной страницы сайта
 */
class ControllerIndex Extends ControllerBase {

    /**
     * Загрузка стандартных представлений
     */
    private function getStandardViews() {
        Hook::run('C_beforeGetStandardViews', $this->view);
        $this->view->set('logged_in', $this->logged_in);
        $this->parameters_layout["add_script"] .= '<script src="' . $this->getPathController() . '/js/index.js" type="text/javascript"></script>';
        $this->parameters_layout["add_style"] .= '<link rel="stylesheet" type="text/css" href="' . $this->getPathController() . '/css/index.css"/>';
        Hook::run('C_afterGetStandardViews', $this->view);
    }

    private function setPublicMeta(): void {
        $this->parameters_layout["meta_author"] = ENV_SITE_AUTHOR;
        $this->parameters_layout["meta_reply_to"] = ENV_SITE_EMAIL;
        $this->parameters_layout["meta_copyright"] = ENV_SITE_AUTHOR;
    }

    private function getFrontAuthorizedLandingUrlForUserId(int $userId): string {
        return AccessPolicy::landingPath($userId > 0 ? (int) SysClass::getUserRoleById($userId) : 0);
    }

    private function renderPublicCatalogPayload(array $payload): void {
        $this->getStandardViews();
        $this->setPublicMeta();
        $this->parameters_layout["add_style"] .= '<link rel="stylesheet" type="text/css" href="' . $this->getPathController() . '/css/public_catalog.css"/>';
        $this->view->set('top_panel', $this->view->read('v_top_panel', false));
        $this->view->set('publicCatalog', $payload);
        $viewTemplate = trim((string) ($payload['view_template'] ?? ''));
        if ($viewTemplate === '') {
            $viewTemplate = (($payload['view_type'] ?? '') === 'category') ? 'v_public_category' : 'v_public_page';
        }
        $this->html = $this->view->read($viewTemplate);

        $entityTitle = trim((string) ($payload['title'] ?? ''));
        $metaDescription = trim((string) ($payload['meta_description'] ?? ''));
        $plainText = trim((string) ($payload['plain_text'] ?? ''));

        $this->parameters_layout["title"] = $entityTitle !== '' ? ($entityTitle . ' - ' . ENV_SITE_NAME) : ENV_SITE_NAME;
        $this->parameters_layout["description"] = $metaDescription !== '' ? $metaDescription : ENV_SITE_DESCRIPTION;
        $this->parameters_layout["keywords"] = SysClass::getKeywordsFromText($plainText !== '' ? $plainText : $entityTitle);
        $this->parameters_layout["canonical_href"] = (string) ($payload['canonical_url'] ?? ENV_URL_SITE);
        $this->parameters_layout["alternate_hreflang"] = (array) ($payload['alternate_links'] ?? []);
        $this->parameters_layout["layout_content"] = $this->html;
        $this->showLayout($this->parameters_layout);
    }

    private function resolveSitePagePayload(string $routeOrSlug): ?array {
        $this->loadModel('m_public_catalog');
        $pageId = (int) $this->models['m_public_catalog']->findPublicPageIdByRouteOrSlug(
            $routeOrSlug,
            ['Страницы сайта', 'Site Pages', 'Страницы', 'Pages'],
            ee_get_current_lang_code()
        );
        if ($pageId <= 0) {
            return null;
        }

        return $this->models['m_public_catalog']->getPagePayload($pageId, ee_get_current_lang_code());
    }

    /**
     * Главная страница проекта
     */
    public function index($params = NULL) {
        if ($params) {
            SysClass::handleRedirect();
        }
        $this->access = [Constants::ALL];
        /* view */
        $this->getStandardViews();
        $this->setPublicMeta();
        $this->loadModel('m_public_catalog');
        $this->view->set('homePayload', []);
        $this->view->set('top_panel', $this->view->read('v_top_panel', false));
        $this->html = $this->view->read('v_index');
        /* layouts */
        $this->parameters_layout["title"] = ENV_SITE_NAME . ' - ' . ($this->lang['sys.home'] ?? 'Home');
        $this->parameters_layout["description"] = ENV_SITE_DESCRIPTION;
        $this->parameters_layout["keywords"] = SysClass::getKeywordsFromText($this->html);
        $this->parameters_layout["layout_content"] = $this->html;
        $this->showLayout($this->parameters_layout);
    }

    /**
     * Публичная документация отключена на уровне frontend-контроллера.
     */
    public function docs($params = NULL) {
        unset($params);
        SysClass::handleRedirect(404);
    }

    /**
     * Legacy-route документации тоже закрыт.
     */
    public function get_doc($params = NULL) {
        unset($params);
        SysClass::handleRedirect(404);
    }
    
    /**
     * О нас
     */
    public function about($params = NULL) {
        if ($params) {
            SysClass::handleRedirect();
        }
        if ($payload = $this->resolveSitePagePayload('about')) {
            $this->renderPublicCatalogPayload($payload);
            return;
        }
        /* view */
        $this->getStandardViews();
        $this->setPublicMeta();
        $this->view->set('top_panel', $this->view->read('v_top_panel', false));
        $this->html = $this->view->read('v_about');
        /* layouts */
        $this->parameters_layout["title"] = ENV_SITE_NAME . ' - ' . ($this->lang['sys.about_project'] ?? 'About project');
        $this->parameters_layout["description"] = ENV_SITE_DESCRIPTION;
        $this->parameters_layout["keywords"] = SysClass::getKeywordsFromText($this->html);
        $this->parameters_layout["canonical_href"] = ENV_URL_SITE . '/about';
        $this->parameters_layout["layout_content"] = $this->html;
        $this->showLayout($this->parameters_layout);
    }

    /**
     * Контакты
     */
    public function contact($params = NULL) {
        if ($params) {
            SysClass::handleRedirect();
        }
        if ($payload = $this->resolveSitePagePayload('contact')) {
            $this->renderPublicCatalogPayload($payload);
            return;
        }
        /* view */
        $this->getStandardViews();
        $this->setPublicMeta();
        $this->view->set('top_panel', $this->view->read('v_top_panel', false));
        $this->html = $this->view->read('v_contact');
        /* layouts */
        $this->parameters_layout["title"] = ENV_SITE_NAME . ' - ' . ($this->lang['sys.contacts'] ?? 'Contacts');
        $this->parameters_layout["description"] = ENV_SITE_DESCRIPTION;
        $this->parameters_layout["keywords"] = SysClass::getKeywordsFromText($this->html);
        $this->parameters_layout["canonical_href"] = ENV_URL_SITE . '/contact';
        $this->parameters_layout["layout_content"] = $this->html;
        $this->showLayout($this->parameters_layout);
    }

    /**
     * Публичный вывод страницы или категории по semantic URL.
     */
    public function public_entity($params = null) {
        $params = is_array($params) ? array_values($params) : [];
        $entityType = (string) ($params[0] ?? '');
        $entityId = (int) ($params[1] ?? 0);
        $languageCode = (string) ($params[2] ?? ($_GET['sl'] ?? ''));

        $basePayload = EntityPublicUrlService::getEntityViewPayload($entityType, $entityId, $languageCode);
        if ($basePayload === null) {
            SysClass::handleRedirect(404);
            return;
        }

        $this->applyInterfaceLanguage((string) ($basePayload['language_code'] ?? ee_get_current_lang_code()), false);

        $this->access = [Constants::ALL];
        $this->loadModel('m_public_catalog');

        $entityType = strtolower(trim($entityType));
        $payload = $entityType === 'category'
            ? $this->models['m_public_catalog']->getCategoryPayload($entityId, $languageCode)
            : $this->models['m_public_catalog']->getPagePayload($entityId, $languageCode);
        if ($payload === null) {
            SysClass::handleRedirect(404);
            return;
        }
        $this->renderPublicCatalogPayload($payload);
    }

    /**
     * Покажет форму Авторизации/Регистрации
     * Если передать GET параметр return то после действия с формой
     * произойдет возврат на указанную страницу
     * site.ru/show_login_form?return='help' вернёт на site.ru/help
     */
    public function show_login_form($params = null) {
        header('Cache-Control: no-store');
        if ($params) {
            SysClass::handleRedirect();
        }
        // A project may cache its standalone view. Issue its form tokens outside that HTML.
        if (($_GET['registration_tokens'] ?? null) === '1') {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !SysClass::isAjaxRequestFromSameSite()) {
                http_response_code(403);
                $this->registrationReply('operation_invalid', $this->lang['sys.registration_expired']);
                return;
            }
            $this->registrationReply('ready', extra: $this->registrationTokens());
            return;
        }
        $this->users->getAdminProfile(); // Если профиля администратора нет, он будет создан из bootstrap-конфига проекта
        /* view */
        $this->getStandardViews();
        if ($this->view->get('new_user') || !$this->logged_in) {
            $this->view->set('registrationTokens', $this->registrationTokens());
            $this->html = $this->view->read('v_login_form', false);
        } else {
            /* Уже авторизован */
            SysClass::handleRedirect(302, AccessPolicy::returnPath($_GET['return'] ?? null, (int) ($this->users->data['user_role'] ?? 0)));
        }
        /* layouts */
        $loginRegisterJs = $_SERVER['DOCUMENT_ROOT'] . $this->getPathController() . '/js/login-register.js';
        $loginRegisterJsVersion = rawurlencode((string) ENV_VERSION_CORE) . (is_file($loginRegisterJs) ? '.' . filemtime($loginRegisterJs) : '');
        $loginRegisterCss = $_SERVER['DOCUMENT_ROOT'] . $this->getPathController() . '/css/login-register.css';
        $loginRegisterCssVersion = is_file($loginRegisterCss) ? (string) filemtime($loginRegisterCss) : (string) time();
        $this->parameters_layout['lang_packages'][] = 'auth';
        $this->parameters_layout["add_script"] .= '<script src="' . $this->getPathController() . '/js/login-register.js?v=' . $loginRegisterJsVersion . '" type="text/javascript"></script>';
        $this->parameters_layout["add_script"] .= '<script>$(document).ready(function () { if (new URLSearchParams(location.search).get("register") === "1") { openRegisterModal(); } else { openLoginModal(); } });</script>';
        $this->parameters_layout["add_style"] .= '<link rel="stylesheet" type="text/css" href="' . $this->getPathController() . '/css/login-register.css?v=' . $loginRegisterCssVersion . '"/>';
        $this->parameters_layout["title"] = ENV_SITE_NAME;
        $this->parameters_layout["description"] = ENV_SITE_DESCRIPTION . ' - ' . (string) ($this->lang['sys.login_registration_form'] ?? 'Login / registration form');
        $this->parameters_layout["keywords"] = SysClass::getKeywordsFromText($this->html);
        $this->parameters_layout["layout"] = 'login_form';
        $this->parameters_layout["layout_content"] = $this->html;
        $this->showLayout($this->parameters_layout);
    }

    /**
     * Авторизация пользователя AJAX
     */
    public function login($params = null) {
        if ($params || !SysClass::isAjaxRequestFromSameSite()) {
            die(json_encode(array('error' => 'it`s a lie')));
        }
        if (!SysClass::checkDatabaseConnection()) {
            $json['error'] = $this->lang['sys.no_connection_to_db'];
            die(json_encode($json, JSON_UNESCAPED_UNICODE));
        }
        $json['error'] = '';
        $postData = SysClass::ee_cleanArray($_POST);
        $email = trim($postData['email']);
        $pass = trim($postData['password']);
        if (!SysClass::validEmail($email)) {
            $json['error'] = $this->lang['sys.invalid_mail_format'];
            die(json_encode($json, JSON_UNESCAPED_UNICODE));
        }
        $json['status'] = '';
        $json['message'] = '';
        $json['redirect'] = '';
        $json['error'] = $this->users->confirmUser($email, $pass);
        $status = (string) ($this->users->lastAuthResult['status'] ?? '');
        $authorizedUserId = (int) ($this->users->lastAuthResult['user_id'] ?? 0);
        if ($status !== 'success' && $status !== 'temporarily_locked') {
            $status = 'invalid_credentials';
            $json['error'] = $this->lang['sys.invalid_login_or_password'] ?? 'Неверный логин или пароль.';
        }
        $json['status'] = $status;
        if ($status === 'success') {
            $json['error'] = '';
            $json['message'] = $this->lang['sys.welcome'] . '!';
            $json['redirect'] = AccessPolicy::returnPath($_POST['return'] ?? null, (int) SysClass::getUserRoleById($authorizedUserId));
        }
        die(json_encode($json, JSON_UNESCAPED_UNICODE));
    }

    public function logout($params = null) {
        $this->exit_login($params);
    }

    /**
     * Выход пользователя
     */
    public function exit_login($params = null) {
        AuthSessionService::revokeCurrentSession();
        SysClass::handleRedirect(301, '/');
    }

    private function registrationTokens(): array {
        return [
            'csrf' => CsrfService::tokenForUrl('/register'),
            'operation_csrf' => CsrfService::tokenForUrl('/registration_operation'),
            'resend_csrf' => CsrfService::tokenForUrl('/activation_resend'),
        ];
    }

    private function registrationReply(string $status, string $error = '', string $message = '', string $redirect = '', array $extra = []): void {
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(compact('status', 'error', 'message', 'redirect') + $extra, JSON_UNESCAPED_UNICODE);
    }

    private function acceptRegistrationPost($params, string $path): bool {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            http_response_code(405);
        } elseif (!$params && SysClass::isAjaxRequestFromSameSite() && is_string($_POST['csrf'] ?? null)
            && CsrfService::isValidForUrl($path, $_POST['csrf'])) {
            return true;
        } else {
            http_response_code(403);
        }
        $this->registrationReply('operation_invalid', $this->lang['sys.registration_expired']);
        return false;
    }

    // Regenerating the PHP session ID keeps the nonce and the per-route CSRF tokens.
    private function registrationContext(bool $issue = false): string {
        $nonce = Session::get('registration_context');
        if (is_string($nonce) && preg_match('/\A[a-f0-9]{64}\z/', $nonce)) {
            return $nonce;
        }
        if (!$issue || session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        $nonce = bin2hex(random_bytes(32));
        return Session::set('registration_context', $nonce) ? $nonce : '';
    }

    public function registration_operation($params = null): void {
        if (!$this->acceptRegistrationPost($params, '/registration_operation')) {
            return;
        }
        try {
            $context = $this->registrationContext(true);
            $key = $context === '' ? '' : (new AuthService())->issueRegistrationOperation('local', $context);
        } catch (\Throwable) {
            $key = '';
        }
        if (!preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            $this->registrationReply('operation_invalid', $this->lang['sys.registration_unavailable']);
            return;
        }
        $this->registrationReply('ready', extra: ['operation_key' => $key]);
    }

    private function registrationEmail(): string {
        $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        return SysClass::validEmail($email) && mb_strlen($email) <= 255 && preg_match('/[\s\x00-\x1f\x7f]/u', $email) === 0
            ? $email : '';
    }

    public function activation_resend($params = null): void {
        if (!$this->acceptRegistrationPost($params, '/activation_resend')) {
            return;
        }
        $email = $this->registrationEmail();
        if ($email !== '') {
            try {
                (new AuthService())->requestActivationResend($email);
            } catch (\Throwable) {
                // The public response must reveal neither eligibility nor delivery status.
            }
        }
        $this->registrationReply('activation_requested', message: $this->lang['sys.activation_resend_requested']);
    }

    public function register($params = null): void {
        if (!$this->acceptRegistrationPost($params, '/register')) {
            return;
        }
        $key = $_POST['operation_key'] ?? null;
        $context = $this->registrationContext();
        if (!is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/', $key) || $context === '') {
            $this->registrationReply('operation_invalid', $this->lang['sys.registration_expired']);
            return;
        }
        $email = $this->registrationEmail();
        $pass = is_string($_POST['password'] ?? null) ? SysClass::ee_cleanString($_POST['password']) : '';
        $confirmation = is_string($_POST['password_confirmation'] ?? null) ? SysClass::ee_cleanString($_POST['password_confirmation']) : '';
        if ($email === '') {
            $this->registrationReply('invalid_email', $this->lang['sys.invalid_mail_format']);
            return;
        }
        if ($pass !== $confirmation || mb_strlen($pass) < 5) {
            $this->registrationReply('invalid_password', $this->lang[$pass !== $confirmation ? 'sys.password_mismatch' : 'sys.password_too_short']);
            return;
        }
        $consents = LegalConsentService::getSubmittedFlags([
            'privacy_policy_accepted' => ($_POST['privacy_policy_accepted'] ?? null) === '1',
            'personal_data_consent_accepted' => ($_POST['personal_data_consent_accepted'] ?? null) === '1',
        ]);
        $missing = LegalConsentService::getMissingRequiredKeys($consents);
        if ($missing !== []) {
            $this->registrationReply('consent_required', $this->buildConsentErrorMessage($missing));
            return;
        }
        try {
            $result = (new AuthService())->registerLocalUser($email, $pass, $consents, $key, 'local', $context);
        } catch (\Throwable) {
            $result = ['status' => 'registration_unknown'];
        }
        $status = $result['status'] ?? '';
        $errors = [
            'email_taken' => 'sys.registration_email_taken',
            'invalid_email' => 'sys.invalid_mail_format',
            'invalid_password' => 'sys.password_too_short',
            'consent_required' => 'sys.required_consents_missing',
            'operation_invalid' => 'sys.registration_expired',
            'registration_conflict' => 'sys.registration_conflict',
            'registration_failed' => 'sys.registration_failed',
        ];
        if (isset($errors[$status])) {
            $this->registrationReply($status, $this->lang[$errors[$status]]);
            return;
        }
        if (($result['account'] ?? '') !== 'created') {
            $this->registrationReply('registration_unknown', $this->lang['sys.registration_unknown']);
            return;
        }
        // Never forward the service payload wholesale. A replay conveys no login authority.
        $state = array_intersect_key($result, array_flip(['account', 'activation', 'mail', 'session', 'replayed', 'next']));
        switch ($status) {
            case 'registered_pending_activation':
                $this->registrationReply($status, message: $this->lang['sys.registration_pending'], extra: $state);
                return;
            case 'registered_activation_mail_failed':
                $this->registrationReply($status, $this->lang['sys.registration_mail_failed'], extra: $state);
                return;
            case 'registered_active':
                if (($state['replayed'] ?? null) === false && ($state['session'] ?? '') === 'established'
                    && ($state['next'] ?? '') === 'continue' && (int) ($result['user_id'] ?? 0) > 0) {
                    $redirect = $this->getFrontAuthorizedLandingUrlForUserId((int) $result['user_id']);
                    $this->registrationReply($status, '', $this->lang['sys.welcome'] . '!', $redirect, $state);
                    return;
                }
                $this->registrationReply($status, message: $this->lang['sys.registration_login'], extra: $state);
                return;
            case 'registered_session_failed':
                $this->registrationReply($status, $this->lang['sys.registration_session_failed'], extra: $state);
                return;
            default:
                $this->registrationReply('registration_unknown', $this->lang['sys.registration_unknown']);
        }
    }

    /**
     * Активация пользователя по ссылке из письма
     * Проверяет код активации, активирует пользователя и выполняет автологин при успехе
     * @param array $params Массив параметров, где $params[0] — код активации
     */
    public function activation($params = []): void {
        $token = trim((string) ($params[0] ?? ''));
        if ($token === '') {
            $this->renderAuthMessagePage($this->lang['sys.authorization'], $this->lang['sys.activation_error'], ENV_URL_SITE);
            return;
        }

        $result = (new AuthService())->activateByToken($token);
        if (($result['status'] ?? '') === 'activation_completed') {
            $userId = (int) ($result['user_id'] ?? 0);
            $redirect = '/show_login_form';
            $message = $this->lang['sys.activation_login_required'];
            if ($userId > 0) {
                try {
                    $landing = $this->getFrontAuthorizedLandingUrlForUserId($userId);
                    AuthSessionService::establishSession($userId);
                    $redirect = $landing;
                    $message = $this->lang['sys.successfully_activated'];
                } catch (\Throwable) {
                    // Activation is already committed. Offer a regular sign-in.
                }
                try {
                    $email = $this->users->getUserEmail($userId);
                    if ($email) {
                        ClassMail::sendMail($email, '', 'account_activated');
                    }
                } catch (\Throwable) {
                    // The optional notification cannot undo activation or sign-in.
                }
            }
            $this->renderAuthMessagePage($this->lang['sys.authorization'], $message, ENV_URL_SITE . $redirect);
            return;
        }

        $message = ($result['status'] ?? '') === 'activation_not_modified'
            ? $this->lang['sys.account_is_already_active']
            : $this->lang['sys.activation_error'];
        $this->renderAuthMessagePage($this->lang['sys.authorization'], $message, ENV_URL_SITE . '/show_login_form');
    }

    /**
     * Восстановление пароля AJAX
     */
    public function recovery_password($params = []) {
        $authService = new AuthService();
        if (($params[0] ?? '') === 'confirm') {
            $token = trim((string) ($params[1] ?? ''));
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $postData = SysClass::ee_cleanArray($_POST);
                $password = trim((string) ($postData['password'] ?? ''));
                $passwordConfirmation = trim((string) ($postData['password_confirmation'] ?? ''));
                if ($password !== $passwordConfirmation) {
                    $this->renderAuthPasswordForm(
                        $this->lang['sys.restore_password_process'],
                        $this->lang['sys.set_new_password'],
                        ENV_URL_SITE . '/recovery_password/confirm/' . $token,
                        $token,
                        $this->lang['sys.restore_password'],
                        $this->lang['sys.password_mismatch']
                    );
                    return;
                }
                if (mb_strlen($password) < 5) {
                    $this->renderAuthPasswordForm(
                        $this->lang['sys.restore_password_process'],
                        $this->lang['sys.set_new_password'],
                        ENV_URL_SITE . '/recovery_password/confirm/' . $token,
                        $token,
                        $this->lang['sys.restore_password'],
                        $this->lang['sys.password_too_short']
                    );
                    return;
                }
                $result = $authService->confirmPasswordRecovery($token, $password, true);
                if (($result['status'] ?? '') === 'password_recovery_completed') {
                    $this->renderAuthMessagePage($this->lang['sys.restore_password_process'], $this->lang['sys.password_changed_successfully'],
                        ENV_URL_SITE . $this->getFrontAuthorizedLandingUrlForUserId((int) ($result['user_id'] ?? 0)));
                    return;
                }
                $this->renderAuthPasswordForm(
                    $this->lang['sys.restore_password_process'],
                    $this->lang['sys.set_new_password'],
                    ENV_URL_SITE . '/recovery_password/confirm/' . $token,
                    $token,
                    $this->lang['sys.restore_password'],
                    $this->lang['sys.challenge_invalid']
                );
                return;
            }

            $this->renderAuthPasswordForm(
                $this->lang['sys.restore_password_process'],
                $this->lang['sys.set_new_password'],
                ENV_URL_SITE . '/recovery_password/confirm/' . $token,
                $token,
                $this->lang['sys.restore_password']
            );
            return;
        }

        if (!SysClass::isAjaxRequestFromSameSite()) {
            SysClass::handleRedirect(200, '/show_login_form');
            return;
        }
        $json = ['error' => '', 'message' => '', 'status' => ''];
        $postData = SysClass::ee_cleanArray($_POST);
        $email = trim((string) ($postData['email'] ?? ''));
        if (!SysClass::validEmail($email)) {
            $json['error'] = $this->lang['sys.invalid_mail_format'];
            die(json_encode($json, JSON_UNESCAPED_UNICODE));
        }
        $result = $authService->requestPasswordRecovery($email);
        $json['status'] = (string) ($result['status'] ?? '');
        if ($json['status'] === 'recovery_mail_failed') {
            $json['error'] = $this->lang['sys.email_sending_error'];
        } else {
            $json['message'] = $this->lang['sys.recovery_link_sent'];
        }
        die(json_encode($json, JSON_UNESCAPED_UNICODE));
    }

    public function password_setup($params = []) {
        $authService = new AuthService();
        if (($params[0] ?? '') === 'request') {
            if (!SysClass::isAjaxRequestFromSameSite()) {
                die(json_encode(array('error' => 'it`s a lie')));
            }
            $postData = SysClass::ee_cleanArray($_POST);
            $email = trim((string) ($postData['email'] ?? ''));
            $result = $authService->requestPasswordSetup($email, 'manual_request');
            $json = [
                'error' => ($result['status'] ?? '') === 'password_setup_mail_failed' ? $this->lang['sys.password_setup_mail_failed'] : '',
                'message' => ($result['status'] ?? '') === 'password_setup_mail_failed' ? '' : $this->lang['sys.password_setup_link_sent'],
                'status' => (string) ($result['status'] ?? ''),
            ];
            die(json_encode($json, JSON_UNESCAPED_UNICODE));
        }

        if (($params[0] ?? '') !== 'confirm') {
            SysClass::handleRedirect(200, '/show_login_form');
            return;
        }

        $token = trim((string) ($params[1] ?? ''));
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $postData = SysClass::ee_cleanArray($_POST);
            $password = trim((string) ($postData['password'] ?? ''));
            $passwordConfirmation = trim((string) ($postData['password_confirmation'] ?? ''));
            if ($password !== $passwordConfirmation) {
                $this->renderAuthPasswordForm(
                    $this->lang['sys.password_setup'],
                    $this->lang['sys.password_setup_intro'],
                    ENV_URL_SITE . '/password_setup/confirm/' . $token,
                    $token,
                    $this->lang['sys.save_password'],
                    $this->lang['sys.password_mismatch']
                );
                return;
            }
            if (mb_strlen($password) < 5) {
                $this->renderAuthPasswordForm(
                    $this->lang['sys.password_setup'],
                    $this->lang['sys.password_setup_intro'],
                    ENV_URL_SITE . '/password_setup/confirm/' . $token,
                    $token,
                    $this->lang['sys.save_password'],
                    $this->lang['sys.password_too_short']
                );
                return;
            }
            $result = $authService->confirmPasswordSetup($token, $password, true);
            if (($result['status'] ?? '') === 'password_setup_completed') {
                $this->renderAuthMessagePage($this->lang['sys.password_setup'], $this->lang['sys.password_setup_completed'],
                    ENV_URL_SITE . $this->getFrontAuthorizedLandingUrlForUserId((int) ($result['user_id'] ?? 0)));
                return;
            }
            $this->renderAuthPasswordForm(
                $this->lang['sys.password_setup'],
                $this->lang['sys.password_setup_intro'],
                ENV_URL_SITE . '/password_setup/confirm/' . $token,
                $token,
                $this->lang['sys.save_password'],
                $this->lang['sys.challenge_invalid']
            );
            return;
        }

        $this->renderAuthPasswordForm(
            $this->lang['sys.password_setup'],
            $this->lang['sys.password_setup_intro'],
            ENV_URL_SITE . '/password_setup/confirm/' . $token,
            $token,
            $this->lang['sys.save_password']
        );
    }

    public function auth($params = []) {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $authService = new AuthService();
        $first = strtolower(trim((string) ($params[0] ?? '')));
        if ($first === 'link' || $first === 'signup') {
            $token = trim((string) ($params[1] ?? ''));
            if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
                $this->renderAuthMessagePage($this->lang['sys.authorization'], $this->lang['sys.challenge_invalid']);
                return;
            }
            $action = '/auth/' . $first . '/' . $token;
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                $en = ee_get_current_lang_code() === 'EN';
                $intro = $first === 'signup'
                    ? ($en ? 'Confirm your email to create your account.' : 'Подтвердите адрес почты для создания учётной записи.')
                    : ($en ? 'Confirm linking this external sign-in method to your account.' : 'Подтвердите привязку внешнего способа входа к вашей учётной записи.');
                $this->renderLegalConsentsForm($this->lang['sys.authorization'], $intro,
                    $action, $this->lang['sys.continue'], '', ['link_confirmation' => true]);
                return;
            }
            if (!CsrfService::isValidForUrl($action, is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '')) {
                $this->renderAuthMessagePage($this->lang['sys.authorization'], $this->lang['sys.challenge_invalid']);
                return;
            }
            $result = $first === 'signup' ? $authService->confirmProviderSignup($token) : $authService->confirmAccountLink($token, true);
            if ($first === 'signup') {
                if ($result['status'] === 'success') {
                    SysClass::handleRedirect(303, $this->getFrontAuthorizedLandingUrlForUserId((int) $result['user_id']));
                    return;
                }
                $message = match ($result['status']) {
                    'account_link_email_sent' => $this->lang['sys.account_link_email_sent'],
                    'account_link_mail_failed' => $this->lang['sys.email_sending_error'],
                    default => $this->lang['sys.challenge_invalid'],
                };
                $this->renderAuthMessagePage($this->lang['sys.authorization'], $message, ENV_URL_SITE . '/show_login_form');
                return;
            }
            $message = ($result['status'] ?? '') === 'account_link_completed'
                ? $this->lang['sys.account_link_completed']
                : $this->lang['sys.challenge_invalid'];
            $redirect = ($result['status'] ?? '') === 'account_link_completed'
                ? ENV_URL_SITE . $this->getFrontAuthorizedLandingUrlForUserId((int) $result['user_id'])
                : ENV_URL_SITE . '/show_login_form';
            $this->renderAuthMessagePage($this->lang['sys.authorization'], $message, $redirect);
            return;
        }

        $provider = $first;
        $providerAction = strtolower(trim((string) ($params[1] ?? '')));
        if (!isset(AuthProviderRegistry::NAMES[$provider]) || $providerAction === '') {
            SysClass::handleRedirect(200, '/show_login_form');
            return;
        }

        if ($providerAction === 'start') {
            $result = $authService->startProviderAuth($provider);
            if (($result['status'] ?? '') === 'redirect' && !empty($result['redirect_url'])) {
                header('Location: ' . $result['redirect_url'], true, 302);
                exit();
            }
            $this->renderAuthMessagePage($this->lang['sys.authorization'], $this->lang['sys.provider_not_configured'], ENV_URL_SITE . '/show_login_form');
            return;
        }

        if ($providerAction === 'complete') {
            $completion = Session::get('oauth_completion_' . $provider);
            if (!is_array($completion) || ($completion['expires'] ?? 0) <= time()) {
                $this->renderAuthMessagePage($this->lang['sys.authorization'], $this->lang['sys.challenge_invalid'], ENV_URL_SITE . '/show_login_form');
                return;
            }
            $route = '/auth/' . $provider . '/complete';
            $error = '';
            $post = [];
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $post = $_POST;
                if (!CsrfService::isValidForUrl($route, is_string($post['csrf'] ?? null) ? $post['csrf'] : '')
                    || !hash_equals($completion['ticket'], is_string($post['ticket'] ?? null) ? $post['ticket'] : '')) {
                    $result = ['status' => 'provider_state_invalid'];
                } else {
                    $result = $authService->completeProviderRegistration($provider, $completion['ticket'],
                        is_string($post['email'] ?? null) ? $post['email'] : '', LegalConsentService::getSubmittedFlags($post));
                    $error = match ($result['status']) {
                        'invalid_email' => $this->lang['sys.incorrect_email'] ?? (ee_get_current_lang_code() === 'EN' ? 'Enter a valid email address.' : 'Введите действующий адрес почты.'),
                        'consent_required' => $this->buildConsentErrorMessage(LegalConsentService::getMissingRequiredKeys($post)),
                        default => '',
                    };
                }
            }
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $error !== '') {
                $this->renderLegalConsentsForm($this->lang['sys.sign_up'], $this->lang['sys.provider_consent_intro'], $route, $this->lang['sys.continue'], $error,
                    $completion + LegalConsentService::getSubmittedFlags($post) + ['email' => is_string($post['email'] ?? null) ? $post['email'] : '']);
                return;
            }
            Session::un_set('oauth_completion_' . $provider);
        } elseif ($providerAction === 'callback') {
            $result = $authService->handleProviderCallback($provider, $_GET, LegalConsentService::getProviderConsent($provider));
        } else {
            SysClass::handleRedirect(200, '/show_login_form');
            return;
        }

        $status = (string) ($result['status'] ?? '');
        if ($status === 'provider_completion_required') {
            Session::set('oauth_completion_' . $provider, ['ticket' => $result['ticket'], 'needs_email' => $result['needs_email'], 'expires' => time() + 900]);
            SysClass::handleRedirect(302, '/auth/' . $provider . '/complete');
            return;
        }
        if (in_array($status, ['success', 'provider_email_sent', 'account_link_email_sent'], true)) {
            LegalConsentService::clearProviderConsent($provider);
        }
        if ($status === 'success') {
            SysClass::handleRedirect(302, $this->getFrontAuthorizedLandingUrlForUserId((int) $result['user_id']));
            return;
        }
        if ($status === 'consent_required') {
            SysClass::handleRedirect(302, '/auth_consent/provider/' . rawurlencode($provider));
            return;
        }

        $message = match ($status) {
            'account_link_email_sent' => $this->lang['sys.account_link_email_sent'] . ' ' . (ee_get_current_lang_code() === 'EN' ? 'Open the link in the browser where you started signing in.' : 'Откройте ссылку в браузере, в котором начали вход.'),
            'provider_email_sent' => $this->lang['sys.verify_email'] . ' ' . (ee_get_current_lang_code() === 'EN' ? 'Open the link in the browser where you started signing in.' : 'Откройте ссылку в браузере, в котором начали вход.'),
            'pending_activation', 'registered_pending_activation' => $this->lang['sys.verify_email'],
            'deleted' => $this->lang['sys.account_deleted'],
            'blocked' => $this->lang['sys.account_is_blocked'],
            'provider_profile_incomplete' => $this->lang['sys.provider_profile_incomplete'],
            'provider_state_invalid' => $this->lang['sys.provider_state_invalid'],
            'provider_not_configured' => $this->lang['sys.provider_not_configured'],
            'account_link_mail_failed', 'activation_mail_failed' => $this->lang['sys.email_sending_error'],
            default => $this->lang['sys.provider_auth_failed'],
        };
        $this->renderAuthMessagePage($this->lang['sys.authorization'], $message, ENV_URL_SITE . '/show_login_form');
    }

    public function auth_consent($params = []): void {
        $provider = strtolower(trim((string) ($params[1] ?? '')));
        if (strtolower(trim((string) ($params[0] ?? ''))) !== 'provider' || !AuthProviderRegistry::active($provider)) {
            SysClass::handleRedirect(200, '/show_login_form');
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!$this->requireCsrfRequest(['redirect' => '/show_login_form'])) {
                return;
            }
            $postData = SysClass::ee_cleanArray($_POST);
            $missingConsentKeys = LegalConsentService::getMissingRequiredKeys($postData);
            if ($missingConsentKeys === []) {
                LegalConsentService::storeProviderConsent($provider, $postData);
                SysClass::handleRedirect(302, '/auth/' . rawurlencode($provider) . '/start');
                return;
            }

            $this->renderLegalConsentsForm(
                $this->lang['sys.provider_consent_title'] ?? 'Подтверждение обязательных документов',
                $this->lang['sys.provider_consent_intro'] ?? 'Перед продолжением через внешний провайдер подтвердите обязательные документы платформы.',
                ENV_URL_SITE . '/auth_consent/provider/' . rawurlencode($provider),
                $this->lang['sys.continue'],
                $this->buildConsentErrorMessage($missingConsentKeys),
                [
                    'provider' => $provider,
                    'privacy_policy_accepted' => !empty($postData['privacy_policy_accepted']) ? 1 : 0,
                    'personal_data_consent_accepted' => !empty($postData['personal_data_consent_accepted']) ? 1 : 0,
                ]
            );
            return;
        }

        SysClass::handleRedirect(302, '/auth/' . $provider . '/start');
    }

    public function required_consents($params = []): void {
        unset($params);
        if (empty($this->logged_in)) {
            SysClass::handleRedirect(302, '/show_login_form');
            return;
        }

        $role = (int) ($this->users->data['user_role'] ?? 0);
        $returnPath = AccessPolicy::returnPath($_REQUEST['return'] ?? null, $role);
        if (LegalConsentService::hasRequiredConsents($this->users->data)) {
            SysClass::handleRedirect(302, $returnPath);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $postData = SysClass::ee_cleanArray($_POST);
            $returnPath = AccessPolicy::returnPath($_POST['return'] ?? $returnPath, $role);
            $missingConsentKeys = LegalConsentService::getMissingRequiredKeys($postData);
            if ($missingConsentKeys === []) {
                LegalConsentService::updateUserConsents((int) $this->logged_in, $postData, 'required_consents_gate');
                SysClass::handleRedirect(302, $returnPath);
                return;
            }
            $this->renderLegalConsentsForm(
                $this->lang['sys.required_consents_title'] ?? 'Обязательные документы',
                $this->lang['sys.required_consents_intro'] ?? 'Для продолжения работы примите обязательные документы платформы.',
                ENV_URL_SITE . '/required_consents',
                $this->lang['sys.save_consents'] ?? 'Сохранить согласия',
                $this->buildConsentErrorMessage($missingConsentKeys),
                [
                    'return' => $returnPath,
                    'privacy_policy_accepted' => !empty($postData['privacy_policy_accepted']) ? 1 : 0,
                    'personal_data_consent_accepted' => !empty($postData['personal_data_consent_accepted']) ? 1 : 0,
                ]
            );
            return;
        }

        $this->renderLegalConsentsForm(
            $this->lang['sys.required_consents_title'] ?? 'Обязательные документы',
            $this->lang['sys.required_consents_intro'] ?? 'Для продолжения работы примите обязательные документы платформы.',
            ENV_URL_SITE . '/required_consents',
            $this->lang['sys.save_consents'] ?? 'Сохранить согласия',
            '',
            [
                'return' => $returnPath,
                'privacy_policy_accepted' => !empty($this->users->data['privacy_policy_accepted']) ? 1 : 0,
                'personal_data_consent_accepted' => !empty($this->users->data['personal_data_consent_accepted']) ? 1 : 0,
            ]
        );
    }

    public function privacy_policy($params = null): void {
        if ($params) {
            SysClass::handleRedirect();
        }
        $this->renderLegalDocumentPage('privacy_policy');
    }

    public function consent_personal_data($params = null): void {
        if ($params) {
            SysClass::handleRedirect();
        }
        $this->renderLegalDocumentPage('consent_personal_data');
    }

    /**
     * Преключение языка AJAX
     * И обновление всех параметров пользователя, если есть авторизация
     */
    public function set_options($params = []) {
        $allExistingLanguages = ee_get_interface_lang_codes();
        $requestedLangCode = ee_normalize_lang_code((string) ($params[0] ?? ''));
        if (count($params) > 1 || count($params) == 0 || !SysClass::isAjaxRequestFromSameSite() || $requestedLangCode === '' || !in_array($requestedLangCode, $allExistingLanguages, true)) {
            die(json_encode(array('error' => 'it`s a lie')));
        }
        $postData = SysClass::ee_cleanArray($_POST);
        if ($this->logged_in) {
            $this->access = [classes\system\Constants::ALL_AUTH];
            if (!SysClass::getAccessUser($this->logged_in, $this->access)) {
                die(json_encode(array('error' => 'access denieded')));
            }                          
            Session::set('lang', $requestedLangCode);
            Session::set('lang_manual', 1);
            $postData['localize'] = $requestedLangCode;
            $this->loadModel('m_index');
            $user_data = $this->users->data;
            foreach ($postData as $key => $value) {
                if (array_key_exists($key, $user_data['options'])) {
                    $user_data['options'][$key] = $value;
                }
            }
            $this->users->setUserOptions($this->logged_in, $user_data['options']);
        } else {
            Session::set('lang', $requestedLangCode);
            Session::set('lang_manual', 1);
        }
        die(json_encode(array('error' => 'no')));
    }

    private function renderAuthMessagePage(string $title, string $message, string $redirectUrl = '', int $refreshSeconds = 7): void {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $this->getStandardViews();
        $redirectMeta = $redirectUrl !== '' ? ' <meta http-equiv="refresh" content="' . (int) $refreshSeconds . ';URL=' . htmlspecialchars($redirectUrl, ENT_QUOTES) . '">' : '';
        $this->html = '<div class="container py-5"><div class="row justify-content-center"><div class="col-lg-7">'
                . '<div class="alert alert-info shadow-sm">' . $message . '</div></div></div></div>' . $redirectMeta;
        $this->parameters_layout["layout"] = 'login_form';
        $this->parameters_layout["layout_content"] = $this->html;
        $this->parameters_layout["title"] = $title;
        $this->parameters_layout["description"] = ENV_SITE_DESCRIPTION;
        $this->parameters_layout["add_style"] .= '<link rel="stylesheet" type="text/css" href="' . $this->getPathController() . '/css/login-register.css"/>';
        $this->showLayout($this->parameters_layout);
    }

    private function renderAuthPasswordForm(string $title, string $intro, string $actionUrl, string $token, string $submitLabel, string $error = ''): void {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $this->getStandardViews();
        $this->view->set('auth_form_title', $title);
        $this->view->set('auth_form_intro', $intro);
        $this->view->set('auth_form_action', $actionUrl);
        $this->view->set('auth_form_token', $token);
        $this->view->set('auth_form_submit', $submitLabel);
        $this->view->set('auth_form_error', $error);
        $this->html = $this->view->read('v_auth_password_form', false);
        $this->parameters_layout["layout"] = 'login_form';
        $this->parameters_layout["layout_content"] = $this->html;
        $this->parameters_layout["title"] = $title;
        $this->parameters_layout["description"] = ENV_SITE_DESCRIPTION;
        $this->parameters_layout["add_style"] .= '<link rel="stylesheet" type="text/css" href="' . $this->getPathController() . '/css/login-register.css"/>';
        $this->showLayout($this->parameters_layout);
    }

    private function renderLegalConsentsForm(string $title, string $intro, string $actionUrl, string $submitLabel, string $error = '', array $options = []): void {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $this->getStandardViews();
        $this->view->set('legal_form_title', $title);
        $this->view->set('legal_form_intro', $intro);
        $this->view->set('legal_form_action', $actionUrl);
        $this->view->set('legal_form_submit', $submitLabel);
        $this->view->set('legal_form_error', $error);
        $this->view->set('legal_form_provider', (string) ($options['provider'] ?? ''));
        $this->view->set('legal_form_return', (string) ($options['return'] ?? ''));
        $this->view->set('legal_form_ticket', (string) ($options['ticket'] ?? ''));
        $this->view->set('legal_form_needs_email', !empty($options['needs_email']));
        $this->view->set('legal_form_email', (string) ($options['email'] ?? ''));
        $this->view->set('legal_form_link_confirmation', !empty($options['link_confirmation']));
        $this->view->set('legal_form_privacy_policy_accepted', !empty($options['privacy_policy_accepted']) ? 1 : 0);
        $this->view->set('legal_form_personal_data_consent_accepted', !empty($options['personal_data_consent_accepted']) ? 1 : 0);
        $this->html = $this->view->read('v_legal_consents_form', false);
        $this->parameters_layout["layout"] = 'login_form';
        $this->parameters_layout["layout_content"] = $this->html;
        $this->parameters_layout["title"] = $title;
        $this->parameters_layout["description"] = ENV_SITE_DESCRIPTION;
        $this->parameters_layout["canonical_href"] = $actionUrl;
        $this->parameters_layout["add_style"] .= '<link rel="stylesheet" type="text/css" href="' . $this->getPathController() . '/css/login-register.css"/>';
        $this->showLayout($this->parameters_layout);
    }

    private function renderLegalDocumentPage(string $slug): void {
        $service = new LegalDocumentService();
        $meta = $service->getDocumentMeta($slug);
        $documentHtml = $service->renderDocumentHtml($slug);
        if ($meta === [] || $documentHtml === '') {
            SysClass::handleRedirect(404);
            return;
        }

        $this->getStandardViews();
        $this->view->set('legal_document_title', $meta['title']);
        $this->view->set('legal_document_version', $meta['version']);
        $this->view->set('legal_document_html', $documentHtml);
        $this->html = $this->view->read('v_legal_document');
        $this->parameters_layout["layout"] = 'index';
        $this->parameters_layout["layout_content"] = $this->html;
        $this->parameters_layout["title"] = $meta['title'];
        $this->parameters_layout["description"] = $meta['title'] . ' - ' . ENV_SITE_NAME;
        $this->parameters_layout["canonical_href"] = $meta['canonical'];
        $this->showLayout($this->parameters_layout);
    }

    private function buildConsentErrorMessage(array $missingConsentKeys): string {
        $messages = [];
        if (in_array('privacy_policy_accepted', $missingConsentKeys, true)) {
            $messages[] = $this->lang['sys.privacy_policy_acceptance_required'] ?? 'Необходимо принять Политику в отношении обработки персональных данных.';
        }
        if (in_array('personal_data_consent_accepted', $missingConsentKeys, true)) {
            $messages[] = $this->lang['sys.personal_data_consent_required'] ?? 'Необходимо дать согласие на обработку персональных данных.';
        }
        return implode(' ', $messages);
    }
    
}
