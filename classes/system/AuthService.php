<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent verify identity before granting account access

namespace classes\system;

use classes\helpers\ClassMail;
use classes\helpers\ClassMessages;
use classes\plugins\SafeMySQL;

class AuthService {

    private const MAX_FAILED_PASSWORD_ATTEMPTS = 5;
    private const FAILED_PASSWORD_LOCK_MINUTES = 15;

    private static bool $infrastructureReady = false;

    public static function ensureInfrastructure(bool $force = false): void {
        if (self::$infrastructureReady && !$force) {
            return;
        }

        if (!self::tableExists(Constants::USERS_TABLE)) {
            self::$infrastructureReady = false;
            return;
        }

        if (!$force) {
            self::$infrastructureReady = self::hasRequiredInfrastructure();
            if (!self::$infrastructureReady) {
                throw new \RuntimeException('Authentication infrastructure is not installed. Run install/upgrade first.');
            }
            self::ensureAuthEmailTemplates();
            LegalConsentService::ensureInfrastructure(false);
            return;
        }

        self::createAuthSessionsTable();
        self::createAuthCredentialsTable();
        self::createAuthIdentitiesTable();
        self::createAuthChallengesTable();
        self::ensureAuthEmailTemplates();
        LegalConsentService::ensureInfrastructure($force);

        self::$infrastructureReady = true;
    }

    public static function resetInfrastructureState(): void {
        self::$infrastructureReady = false;
    }

    public static function decodeJsonPayload(mixed $payload): array {
        if (is_array($payload)) {
            return $payload;
        }
        if (!is_string($payload) || trim($payload) === '') {
            return [];
        }
        $decoded = json_decode($payload, true);
        return is_array($decoded) ? $decoded : [];
    }

    public function loginWithPassword(string $email, string $password, bool $forceLogin = false): array {
        self::ensureInfrastructure();

        $email = trim($email);
        $user = $this->getUserByEmail($email, true);
        if (!$user) {
            return ['status' => 'user_not_found'];
        }
        $restriction = $this->getLoginRestriction($user, $forceLogin);
        if ($restriction !== null) {
            return ['status' => $restriction];
        }

        if ($forceLogin) {
            AuthSessionService::establishSession((int) $user['user_id']);
            return ['status' => 'success', 'user_id' => (int) $user['user_id']];
        }

        $credential = $this->getPasswordCredential((int) $user['user_id']);
        $mustSetPassword = !empty($credential['must_set_password']) || trim((string) ($credential['password_hash'] ?? '')) === '';
        if ($mustSetPassword) {
            if ($this->isMigratedPasswordSetupAccount($user, $credential)) {
                return [
                    'status' => 'password_recovery_required',
                    'user_id' => (int) $user['user_id'],
                    'email' => $email,
                ];
            }
            $challenge = AuthChallengeService::createChallenge(
                (int) $user['user_id'],
                'password_setup',
                ['reason' => 'migration', 'email' => $email]
            );
            $mailSent = $this->sendChallengeEmail((int) $user['user_id'], 'password_setup', $challenge['token']);
            $this->touchPasswordSetupPrompt((int) $user['user_id'], 'migration');
            return [
                'status' => $mailSent ? 'password_setup_required' : 'password_setup_mail_failed',
                'user_id' => (int) $user['user_id'],
                'challenge_token' => $challenge['token'],
            ];
        }

        if ($this->isPasswordCredentialLocked($credential)) {
            return ['status' => 'temporarily_locked'];
        }

        if (!password_verify($password, (string) $credential['password_hash'])) {
            return ['status' => $this->registerFailedPasswordAttempt($credential) ? 'temporarily_locked' : 'invalid_credentials'];
        }

        $this->clearPasswordCredentialFailures($credential);
        AuthSessionService::establishSession((int) $user['user_id']);
        return ['status' => 'success', 'user_id' => (int) $user['user_id']];
    }

    public function getPublicRegistrationStateByEmail(string $email): array {
        self::ensureInfrastructure();

        $email = trim($email);
        if ($email === '') {
            return ['status' => 'invalid_email'];
        }

        $user = $this->getUserByEmail($email, true);
        if (!$user) {
            return ['status' => 'available'];
        }

        $credential = $this->getPasswordCredential((int) ($user['user_id'] ?? 0));
        return $this->getPublicRegistrationStateByUserRow($user, $credential);
    }

    public function completeImportedUserRegistration(string $email, string $password, array $profile = []): array {
        self::ensureInfrastructure();
        unset($password, $profile);

        $email = trim($email);
        if ($email === '') {
            return ['status' => 'invalid_email'];
        }

        $user = $this->getUserByEmail($email, true);
        if (!$user) {
            return ['status' => 'user_not_found'];
        }

        $credential = $this->getPasswordCredential((int) ($user['user_id'] ?? 0));
        $userId = (int) ($user['user_id'] ?? 0);
        if ($userId <= 0) {
            return ['status' => 'user_not_found'];
        }

        if ((int) ($user['deleted'] ?? 0) === 1) {
            return ['status' => 'deleted', 'user_id' => $userId];
        }
        if ((int) ($user['active'] ?? 0) === 3) {
            return ['status' => 'blocked', 'user_id' => $userId];
        }
        if ($this->isMigratedPasswordSetupAccount($user, $credential)) {
            return [
                'status' => 'password_recovery_required',
                'user_id' => $userId,
                'email' => (string) ($user['email'] ?? $email),
            ];
        }

        return ['status' => 'email_taken', 'user_id' => $userId];
    }

    /** Issue once per form. The context is a server-side nonce, never a request parameter. */
    public function issueRegistrationOperation(string $channel, string $context): string {
        if (!self::canOwnRegistrationTransaction()) {
            throw new \LogicException('Registration requires an independent transaction');
        }
        self::ensureInfrastructure();
        return RegistrationOperation::issue($channel, $context);
    }

    private static function canOwnRegistrationTransaction(): bool {
        return (bool) SafeMySQL::gi()->getOne('SELECT @@session.autocommit = 1 AND @@session.in_transaction = 0');
    }

    private static function registrationFailure(string $status): array {
        $unknown = $status === 'registration_unknown';
        return [
            'status' => $status, 'account' => $unknown ? 'unknown' : 'not_created',
            'activation' => 'unknown', 'mail' => $unknown ? 'unknown' : 'not_required',
            'session' => $unknown ? 'unknown' : 'not_started', 'replayed' => false,
            'next' => $unknown ? 'recover' : ($status === 'email_taken' ? 'login' : 'correct_input'),
        ];
    }

    private static function registrationSuccess(bool $pending, string $mail, string $session, bool $replayed): array {
        if ($pending) {
            $status = $mail === 'failed' ? 'registered_activation_mail_failed' : 'registered_pending_activation';
            $next = $mail === 'accepted' ? 'check_email' : 'resend_activation';
        } else {
            $status = $session === 'failed' ? 'registered_session_failed' : 'registered_active';
            $next = $session === 'established' ? 'continue' : 'login';
        }
        return [
            'status' => $status, 'account' => 'created', 'activation' => $pending ? 'required' : 'not_required',
            'mail' => $mail, 'session' => $session, 'replayed' => $replayed, 'next' => $next,
        ];
    }

    public function registerLocalUser(
        string $email, #[\SensitiveParameter] string $password, array $profile = [],
        #[\SensitiveParameter] ?string $operationKey = null, string $channel = 'local',
        #[\SensitiveParameter] string $context = ''
    ): array {
        $email = trim($email);
        if (!SysClass::validEmail($email) || mb_strlen($email) > 255 || preg_match('/[\x00-\x20\x7f]/', $email)) {
            return self::registrationFailure('invalid_email');
        }
        if (mb_strlen($password) < 5 || str_contains($password, "\0")) {
            return self::registrationFailure('invalid_password');
        }
        if (LegalConsentService::getMissingRequiredKeys($profile) !== []) {
            return self::registrationFailure('consent_required');
        }
        // Only the original three-argument server API may omit the operation.
        if ($operationKey === null && ($channel !== 'local' || $context !== '')) {
            return self::registrationFailure('operation_invalid');
        }
        $input = [
            'name' => trim((string) ($profile['name'] ?? $email)),
            'email' => $email,
            'comment' => trim((string) ($profile['comment'] ?? '')),
            'phone' => trim((string) ($profile['phone'] ?? '')),
            'subscribed' => (int) !empty($profile['subscribed']),
            'privacy_policy_accepted' => (int) !empty($profile['privacy_policy_accepted']),
            'personal_data_consent_accepted' => (int) !empty($profile['personal_data_consent_accepted']),
        ];
        try {
            if (!self::canOwnRegistrationTransaction()) {
                return self::registrationFailure('registration_failed');
            }
            self::ensureInfrastructure();
            $operationId = $operationKey === null ? 0 : RegistrationOperation::locate($operationKey);
            $fingerprint = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            $pending = defined('ENV_CONFIRM_EMAIL') && (int) ENV_CONFIRM_EMAIL === 1;
        } catch (\Throwable) {
            return self::registrationFailure('registration_failed');
        }
        try {
            $result = ContentWriteTransaction::run(function () use (
                $operationId, $operationKey, $channel, $context, $input, $password, $fingerprint, $pending
            ): OperationResult {
                $receipt = null;
                if ($operationKey !== null) {
                    $receipt = RegistrationOperation::lock($operationId, $operationKey, $channel, $context);
                    if (!$receipt) {
                        return OperationResult::failure('', 'operation_invalid');
                    }
                    if ($receipt->completed) {
                        return $receipt->matches($fingerprint)
                            ? OperationResult::success(self::registrationSuccess(
                                $receipt->requiresActivation(), $receipt->mail(), 'not_started', true
                            ), '', 'replay')
                            : OperationResult::failure('', 'registration_conflict');
                    }
                }
                $hash = password_hash($password, PASSWORD_DEFAULT);
                try {
                    $userId = $this->createUserRecord($input + [
                        'user_role' => Constants::USER,
                        'active' => $pending ? 1 : 2,
                    ], $hash);
                } catch (\mysqli_sql_exception $error) {
                    // Only the users.email constraint authorizes this public response.
                    if ($error->getCode() === 1062
                        && preg_match('~[\'\x60](?:[^\'\x60]+\.)?uq_users_email[\'\x60]$~D', $error->getMessage())) {
                        return OperationResult::failure('', 'email_taken');
                    }
                    throw $error;
                }
                $this->createOrUpdatePasswordCredential($userId, $hash, false);
                $challenge = $pending ? AuthChallengeService::issueActivation($userId, $input['email']) : null;
                $receipt?->complete($userId, $fingerprint, $pending);
                return OperationResult::success(compact('userId', 'challenge'));
            });
        } catch (\Throwable) {
            // A disconnected COMMIT cannot be reported as a definite rollback.
            return self::registrationFailure('registration_unknown');
        }
        if ($result->isFailure()) {
            return self::registrationFailure(match ($result->getCode()) {
                'email_taken', 'operation_invalid', 'registration_conflict' => $result->getCode(),
                default => 'registration_failed',
            });
        }
        if ($result->getCode() === 'replay') {
            return $result->getData();
        }

        ['userId' => $userId, 'challenge' => $challenge] = $result->getData();
        $mail = 'not_required';
        $session = 'not_started';
        if ($pending) {
            $mail = $this->deliverActivation($userId, $challenge, false, $operationKey !== null) ? 'accepted' : 'failed';
        } else {
            try {
                $this->startRegistrationSession($userId);
                $session = 'established';
            } catch (\Throwable) {
                $session = 'failed';
            }
        }
        try {
            $this->sendProfileMessage($userId);
        } catch (\Throwable) {
            // Optional welcome message cannot change the confirmed account result.
        }
        return self::registrationSuccess($pending, $mail, $session, false) + ['user_id' => $userId];
    }

    protected function startRegistrationSession(int $userId): void {
        AuthSessionService::establishSession($userId);
    }

    private function deliverActivation(int $userId, array $challenge, bool $resend, bool $record): bool {
        try {
            $accepted = $this->sendChallengeEmail($userId, 'activation', $challenge['token']);
        } catch (\Throwable) {
            $accepted = false;
        }
        try {
            if ($resend) {
                AuthChallengeService::finishActivationResend($userId, $challenge['challenge_id'], $accepted);
            }
            if ($record) {
                RegistrationOperation::recordMail($userId, $challenge['challenge_id'], $accepted ? 'accepted' : 'failed');
            }
        } catch (\Throwable) {
            // The account is committed. A failed receipt update never triggers another send.
        }
        return $accepted;
    }

    /** Internal transport result only. HTTP always acknowledges a well-formed request identically. */
    public function requestActivationResend(string $email): bool {
        $email = trim($email);
        try {
            if (!SysClass::validEmail($email) || !self::canOwnRegistrationTransaction()) {
                return false;
            }
            self::ensureInfrastructure();
            $result = ContentWriteTransaction::run(static function () use ($email): OperationResult {
                $db = SafeMySQL::gi();
                $user = $db->getRow('SELECT user_id, email FROM ?n WHERE email = ?s AND active = 1 AND deleted = 0 FOR UPDATE',
                    Constants::USERS_TABLE, $email);
                if (!$user || $db->getOne(
                    'SELECT 1 FROM ?n WHERE user_id = ?i AND purpose = ?s AND created_at > NOW() - INTERVAL 60 SECOND LIMIT 1',
                    Constants::USERS_AUTH_CHALLENGES_TABLE, $user['user_id'], 'activation'
                )) {
                    return OperationResult::failure('', 'unavailable');
                }
                $userId = (int) $user['user_id'];
                $challenge = AuthChallengeService::issueActivation($userId, $user['email']);
                return OperationResult::success(['user_id' => $userId, 'challenge' => $challenge]);
            });
            return $result->isSuccess()
                && $this->deliverActivation($result->getId(), $result->getData()['challenge'], true, true);
        } catch (\Throwable) {
            return false;
        }
    }

    public function requestPasswordRecovery(string $email): array {
        self::ensureInfrastructure();

        $user = $this->getUserByEmail(trim($email), false);
        if (!$user || (int) ($user['active'] ?? 0) !== 2) {
            return ['status' => 'recovery_requested'];
        }

        $challenge = AuthChallengeService::createChallenge(
            (int) $user['user_id'],
            'recovery',
            ['email' => $user['email']]
        );
        $mailSent = $this->sendChallengeEmail((int) $user['user_id'], 'recovery', $challenge['token']);

        return [
            'status' => $mailSent ? 'recovery_requested' : 'recovery_mail_failed',
            'challenge_token' => $challenge['token'],
            'user_id' => (int) $user['user_id'],
        ];
    }

    public function confirmPasswordRecovery(string $token, string $newPassword, bool $autoLogin = true): array {
        self::ensureInfrastructure();

        $challenge = AuthChallengeService::consumeChallenge('recovery', $token);
        if (!$challenge) {
            return ['status' => 'challenge_invalid'];
        }

        $userId = (int) ($challenge['user_id'] ?? 0);
        if ($userId <= 0) {
            return ['status' => 'challenge_invalid'];
        }

        $user = $this->getUserById($userId) ?: [];
        $credential = $this->getPasswordCredential($userId);
        $wasMigratedPasswordSetupAccount = $this->isMigratedPasswordSetupAccount($user, $credential);

        $this->setPasswordForUser($userId, $newPassword);
        $this->markUserRequiresPasswordSetup($userId, false, '');
        if ($autoLogin) {
            AuthSessionService::establishSession($userId);
        }

        return [
            'status' => 'password_recovery_completed',
            'user_id' => $userId,
            'migrated_account_recovered' => $wasMigratedPasswordSetupAccount ? 1 : 0,
        ];
    }

    public function requestPasswordSetup(string $email, string $reason = 'password_setup'): array {
        $user = $this->getUserByEmail(trim($email), false);
        if (!$user) {
            return ['status' => 'password_setup_requested'];
        }

        return $this->requestPasswordSetupForUserId((int) $user['user_id'], $reason);
    }

    public function requestPasswordSetupForUserId(int $userId, string $reason = 'password_setup'): array {
        self::ensureInfrastructure();

        if ($userId <= 0) {
            return ['status' => 'password_setup_requested'];
        }

        $user = $this->getUserById($userId);
        if (!$user || (int) ($user['deleted'] ?? 0) === 1) {
            return ['status' => 'password_setup_requested'];
        }

        $challenge = AuthChallengeService::createChallenge(
            $userId,
            'password_setup',
            ['reason' => $reason, 'email' => $user['email']]
        );
        $mailSent = $this->sendChallengeEmail($userId, 'password_setup', $challenge['token']);
        $this->touchPasswordSetupPrompt($userId, $reason);

        return [
            'status' => $mailSent ? 'password_setup_requested' : 'password_setup_mail_failed',
            'challenge_token' => $challenge['token'],
            'user_id' => $userId,
        ];
    }

    public function confirmPasswordSetup(string $token, string $newPassword, bool $autoLogin = true): array {
        self::ensureInfrastructure();

        $challenge = AuthChallengeService::consumeChallenge('password_setup', $token);
        if (!$challenge) {
            return ['status' => 'challenge_invalid'];
        }

        $userId = (int) ($challenge['user_id'] ?? 0);
        if ($userId <= 0) {
            return ['status' => 'challenge_invalid'];
        }

        $user = $this->getUserById($userId) ?: [];
        $credential = $this->getPasswordCredential($userId);
        $wasMigratedPasswordSetupAccount = $this->isMigratedPasswordSetupAccount($user, $credential);

        $this->setPasswordForUser($userId, $newPassword);
        $this->markUserRequiresPasswordSetup($userId, false, '');
        if ($autoLogin) {
            AuthSessionService::establishSession($userId);
        }

        return [
            'status' => 'password_setup_completed',
            'user_id' => $userId,
            'migrated_account_recovered' => $wasMigratedPasswordSetupAccount ? 1 : 0,
        ];
    }

    public function activateByToken(#[\SensitiveParameter] string $token): array {
        self::ensureInfrastructure();
        $challenge = AuthChallengeService::getPendingChallengeByToken('activation', $token);
        $result = ContentWriteTransaction::run(static function () use ($token, $challenge): OperationResult {
            $userId = (int) ($challenge['user_id'] ?? 0);
            $db = SafeMySQL::gi();
            // Lock in the same order as resend. The token can be rotated while waiting.
            $user = $userId > 0 ? $db->getRow(
                'SELECT email FROM ?n WHERE user_id = ?i AND active = 1 AND deleted = 0 FOR UPDATE',
                Constants::USERS_TABLE, $userId
            ) : null;
            if (!$user || ($challenge['payload_json']['email'] ?? $user['email']) !== $user['email']
                || !AuthChallengeService::consumeChallenge('activation', $token)) {
                return OperationResult::failure('', 'challenge_invalid');
            }
            $db->query('UPDATE ?n SET active = 2 WHERE user_id = ?i AND active = 1 AND deleted = 0',
                Constants::USERS_TABLE, $userId);
            return $db->affectedRows() === 1
                ? OperationResult::success($userId)
                : OperationResult::failure('', 'activation_not_modified');
        });
        return $result->isSuccess()
            ? ['status' => 'activation_completed', 'user_id' => $result->getId()]
            : ['status' => $result->getCode() === 'activation_not_modified' ? 'activation_not_modified' : 'challenge_invalid'];
    }

    public function markUserRequiresPasswordSetup(int $userId, bool $required, string $reason = 'migration'): bool {
        self::ensureInfrastructure();

        $credential = $this->getPasswordCredential($userId);
        $payload = [
            'must_set_password' => $required ? 1 : 0,
            'password_set_at' => $required ? null : date('Y-m-d H:i:s'),
        ];
        if ($credential) {
            SafeMySQL::gi()->query(
                'UPDATE ?n SET ?u WHERE credential_id = ?i',
                Constants::USERS_AUTH_CREDENTIALS_TABLE,
                $payload,
                (int) $credential['credential_id']
            );
        } else {
            $this->createOrUpdatePasswordCredential($userId, null, $required);
        }

        $this->updateUserAuthOptions($userId, [
            'require_password_setup' => $required ? 1 : 0,
            'password_setup_reason' => $required ? $reason : '',
            'last_password_prompt_at' => $required ? ($this->getUserOptions($userId)['auth']['last_password_prompt_at'] ?? null) : null,
        ]);

        return true;
    }

    public function handleEmailChange(int $userId, string $oldEmail, string $newEmail): void {
        self::ensureInfrastructure();

        if ($userId <= 0 || $oldEmail === $newEmail) {
            return;
        }

        AuthChallengeService::invalidateUserChallenges($userId, ['activation', 'recovery', 'password_setup', 'account_linking']);
        SafeMySQL::gi()->query(
            'UPDATE ?n SET provider_email = ?s WHERE user_id = ?i AND provider_email = ?s',
            Constants::USERS_AUTH_IDENTITIES_TABLE,
            $newEmail,
            $userId,
            $oldEmail
        );
    }

    public function handleSoftDelete(int $userId): bool {
        self::ensureInfrastructure();

        if ($userId <= 0) {
            return false;
        }

        SafeMySQL::gi()->query(
            'UPDATE ?n SET deleted = 1 WHERE user_id = ?i',
            Constants::USERS_TABLE,
            $userId
        );
        $deletedUpdated = SafeMySQL::gi()->affectedRows() > 0;
        AuthSessionService::revokeAllForUser($userId);
        AuthChallengeService::invalidateUserChallenges($userId);
        Logger::audit('users_info', 'Пользователь помечен удаленным', ['user_id' => $userId], [
            'initiator' => 'soft_delete_user',
            'details' => 'Пользователь помечен удаленным',
            'include_trace' => false,
        ]);

        return $deletedUpdated;
    }

    public function restoreUser(int $userId, bool $forcePasswordSetup = true, string $reason = 'restored_account'): bool {
        self::ensureInfrastructure();

        if ($userId <= 0) {
            return false;
        }

        SafeMySQL::gi()->query(
            'UPDATE ?n SET deleted = 0, session = NULL WHERE user_id = ?i',
            Constants::USERS_TABLE,
            $userId
        );
        $restoredUpdated = SafeMySQL::gi()->affectedRows() > 0;
        AuthSessionService::revokeAllForUser($userId);
        AuthChallengeService::invalidateUserChallenges($userId);
        if ($forcePasswordSetup) {
            $this->markUserRequiresPasswordSetup($userId, true, $reason);
        }
        Logger::audit('users_info', 'Пользователь восстановлен', [
            'user_id' => $userId,
            'force_password_setup' => $forcePasswordSetup,
        ], [
            'initiator' => 'restore_user',
            'details' => 'Пользователь восстановлен',
            'include_trace' => false,
        ]);

        return $restoredUpdated || $forcePasswordSetup;
    }

    public function getUserSecurityState(int $userId): array {
        self::ensureInfrastructure();

        $credential = $this->getPasswordCredential($userId);
        return [
            'must_set_password' => (int) ($credential['must_set_password'] ?? 0),
            'failed_attempts' => (int) ($credential['failed_attempts'] ?? 0),
            'locked_until' => $credential['locked_until'] ?? null,
            'has_local_password' => trim((string) ($credential['password_hash'] ?? '')) !== '',
            'linked_identities' => $this->getLinkedIdentities($userId),
        ];
    }

    public function getLinkedIdentities(int $userId): array {
        return AuthIdentityService::getIdentitiesForUser($userId);
    }

    public function startProviderAuth(string $provider): array {
        self::ensureInfrastructure();

        $providerService = $this->getProvider($provider);
        if (!$providerService || !$providerService->isConfigured()) {
            return ['status' => 'provider_not_configured'];
        }

        $verifier = bin2hex(random_bytes(32));
        $challenge = AuthChallengeService::createChallenge(
            null,
            'oauth_state',
            $this->providerStateContext($providerService->getProviderKey()) + [
                'code_verifier' => $verifier,
                'transport' => AuthSessionService::getConfiguredTransport(),
            ],
            AuthChallengeService::getDefaultTtl('oauth_state')
        );

        return [
            'status' => 'redirect',
            'redirect_url' => $providerService->startAuth(['state' => $challenge['token'], 'code_verifier' => $verifier]),
        ];
    }

    public function handleProviderCallback(string $provider, array $queryParams, array $registrationContext = []): array {
        self::ensureInfrastructure();

        $providerService = $this->getProvider($provider);
        if (!$providerService || !$providerService->isConfigured()) {
            return ['status' => 'provider_not_configured'];
        }

        $provider = $providerService->getProviderKey();
        $stateToken = is_string($queryParams['state'] ?? null) ? trim($queryParams['state']) : '';
        $oauthState = AuthChallengeService::consumeChallenge('oauth_state', $stateToken, $this->providerStateContext($provider));
        if (!$oauthState) {
            return ['status' => 'provider_state_invalid'];
        }

        try {
            $queryParams['code_verifier'] = (string) ($oauthState['payload_json']['code_verifier'] ?? '');
            $identity = $providerService->handleCallback($queryParams);
        } catch (\Throwable $e) {
            Logger::error('users_error', 'Ошибка провайдера авторизации', [
                'provider' => $provider,
                'error_type' => $e::class,
            ], [
                'initiator' => 'provider_callback',
                'meta' => ['uri' => '/auth/' . $provider . '/callback'],
                'include_trace' => false,
            ]);
            return ['status' => 'provider_error'];
        }

        return $this->finishProviderLogin($provider, $identity, $registrationContext);
    }

    public function completeProviderRegistration(string $provider, string $ticket, string $submittedEmail, array $consents): array {
        if (!$this->getProvider($provider)) {
            return ['status' => 'provider_not_configured'];
        }
        $context = $this->providerStateContext($provider);
        $pending = AuthChallengeService::getPendingChallengeByToken('oauth_completion', $ticket);
        $payload = $pending['payload_json'] ?? [];
        if (($payload['provider'] ?? null) !== $provider
            || !hash_equals($context['browser_proof'], (string) ($payload['browser_proof'] ?? ''))) {
            return ['status' => 'provider_state_invalid'];
        }
        $identity = $payload['identity'];
        $email = trim((string) ($identity['provider_email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            $email = trim($submittedEmail);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            return ['status' => 'invalid_email'];
        }
        if (LegalConsentService::getMissingRequiredKeys($consents) !== []) {
            return ['status' => 'consent_required'];
        }
        if (!AuthChallengeService::consumeChallenge('oauth_completion', $ticket, $context)) {
            return ['status' => 'provider_state_invalid'];
        }
        return $this->finishProviderLogin($provider, $identity, $consents, $email);
    }

    public function confirmProviderSignup(string $token): array {
        $pending = AuthChallengeService::getPendingChallengeByToken('oauth_signup', $token);
        $provider = (string) ($pending['payload_json']['provider'] ?? '');
        if (!$this->getProvider($provider)) {
            return ['status' => 'challenge_invalid'];
        }
        $challenge = AuthChallengeService::consumeChallenge('oauth_signup', $token, $this->providerStateContext($provider));
        if (!$challenge) {
            return ['status' => 'challenge_invalid'];
        }
        $payload = $challenge['payload_json'];
        return $this->finishProviderLogin($provider, $payload['identity'], $payload['consents'], $payload['email'], true);
    }

    private function finishProviderLogin(string $provider, array $identity, array $registrationContext, ?string $contactEmail = null, bool $emailConfirmedBySite = false): array {
        $providerUserId = trim((string) ($identity['provider_user_id'] ?? ''));
        $email = $contactEmail ?? trim((string) ($identity['provider_email'] ?? ''));
        if ($providerUserId === '' || strlen($providerUserId) > 255) {
            return ['status' => 'provider_profile_incomplete'];
        }

        $linkedUser = AuthIdentityService::getUserByIdentity($provider, $providerUserId);
        if ($linkedUser) {
            $restriction = $this->getLoginRestriction($linkedUser);
            if ($restriction !== null) {
                return ['status' => $restriction];
            }
            try {
                AuthIdentityService::upsertIdentity((int) $linkedUser['user_id'], $provider, $identity);
            } catch (\DomainException) {
                return ['status' => 'provider_error'];
            }
            AuthSessionService::establishSession((int) $linkedUser['user_id']);
            return ['status' => 'success', 'user_id' => (int) $linkedUser['user_id']];
        }

        $needsEmail = !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254;
        $existingUser = $needsEmail ? null : $this->getUserByEmail($email, true);
        if ($needsEmail || (!$existingUser && LegalConsentService::getMissingRequiredKeys($registrationContext) !== [])) {
            $challenge = AuthChallengeService::createChallenge(null, 'oauth_completion',
                $this->providerStateContext($provider) + ['identity' => $identity], 900);
            return ['status' => 'provider_completion_required', 'ticket' => $challenge['token'], 'needs_email' => $needsEmail];
        }

        if ($existingUser) {
            $restriction = $this->getLoginRestriction($existingUser);
            if ($restriction !== null) {
                return ['status' => $restriction];
            }
            $challenge = AuthChallengeService::createChallenge(
                (int) $existingUser['user_id'],
                'account_linking',
                [
                    'provider' => $provider,
                    'identity' => $identity,
                    'link_email' => $email,
                    'browser_proof' => $this->providerStateContext($provider)['browser_proof'],
                ]
            );
            $mailSent = $this->sendChallengeEmail((int) $existingUser['user_id'], 'account_linking', $challenge['token'], $provider);
            return ['status' => $mailSent ? 'account_link_email_sent' : 'account_link_mail_failed'];
        }

        $verifiedByProvider = !empty($identity['provider_email_verified']) && $email === ($identity['provider_email'] ?? '');
        if (!$verifiedByProvider && !$emailConfirmedBySite) {
            $challenge = AuthChallengeService::createChallenge(null, 'oauth_signup', $this->providerStateContext($provider) + [
                'identity' => $identity, 'email' => $email, 'consents' => LegalConsentService::getSubmittedFlags($registrationContext),
            ], (int) ENV_TIME_ACTIVATION);
            $url = rtrim((string) ENV_URL_SITE, '/') . '/auth/signup/' . $challenge['token'];
            $sent = ClassMail::sendMail($email, '', 'activation_code', [
                'activation_link' => '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . htmlspecialchars($url) . '</a>',
            ]);
            return ['status' => $sent ? 'provider_email_sent' : 'activation_mail_failed'];
        }

        $registration = ContentWriteTransaction::run(function () use ($provider, $identity, $email, $registrationContext): OperationResult {
            $userId = $this->createUserRecord([
                'name' => trim((string) ($identity['name'] ?? $email)),
                'email' => $email,
                'comment' => '',
                'user_role' => Constants::USER,
                'active' => 2,
                'subscribed' => 0,
                'privacy_policy_accepted' => !empty($registrationContext['privacy_policy_accepted']) ? 1 : 0,
                'personal_data_consent_accepted' => !empty($registrationContext['personal_data_consent_accepted']) ? 1 : 0,
            ]);
            $this->createOrUpdatePasswordCredential($userId, null, false);
            AuthIdentityService::upsertIdentity($userId, $provider, $identity);
            return OperationResult::success($userId);
        });
        if ($registration->isFailure()) {
            return ['status' => 'provider_error'];
        }
        $userId = $registration->getId();
        $this->sendProfileMessage($userId);

        AuthSessionService::establishSession($userId);
        return ['status' => 'success', 'user_id' => $userId];
    }

    public function confirmAccountLink(string $token, bool $autoLogin = true): array {
        self::ensureInfrastructure();

        $link = ContentWriteTransaction::run(function () use ($token): OperationResult {
            // Commit consumption on a rejected link (ID 0). A database exception rolls it back for retry.
            $pending = AuthChallengeService::getPendingChallengeByToken('account_linking', $token);
            $pendingPayload = $pending['payload_json'] ?? [];
            $expected = isset($pendingPayload['browser_proof']) ? $this->providerStateContext((string) $pendingPayload['provider']) : [];
            $challenge = AuthChallengeService::consumeChallenge('account_linking', $token, $expected);
            $userId = (int) ($challenge['user_id'] ?? 0);
            $payload = $challenge['payload_json'] ?? [];
            $provider = (string) ($payload['provider'] ?? '');
            $identity = is_array($payload['identity'] ?? null) ? $payload['identity'] : [];
            if ($userId <= 0 || $provider === '' || trim((string) ($identity['provider_user_id'] ?? '')) === '') {
                return OperationResult::success(0);
            }

            $user = SafeMySQL::gi()->getRow('SELECT email, active, deleted FROM ?n WHERE user_id = ?i FOR UPDATE', Constants::USERS_TABLE, $userId);
            $email = trim((string) ($payload['link_email'] ?? $identity['provider_email'] ?? ''));
            if (!$this->getProvider($provider) || !$user || $this->getLoginRestriction($user) !== null || $email === '' || strcasecmp($email, trim((string) $user['email'])) !== 0) {
                return OperationResult::success(0);
            }
            try {
                AuthIdentityService::upsertIdentity($userId, $provider, $identity);
            } catch (\DomainException) {
                return OperationResult::success(0);
            }
            return OperationResult::success($userId);
        });
        $userId = $link->getId();
        if ($link->isFailure() || $userId <= 0) {
            return ['status' => 'challenge_invalid'];
        }
        if ($autoLogin) {
            AuthSessionService::establishSession($userId);
        }

        return ['status' => 'account_link_completed', 'user_id' => $userId];
    }

    public function setPasswordForUser(int $userId, string $password): string {
        self::ensureInfrastructure();

        $password = trim($password);
        if ($userId <= 0 || $password === '') {
            throw new \InvalidArgumentException('User ID and password are required');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($passwordHash) || $passwordHash === '') {
            throw new \RuntimeException('Failed to hash password');
        }

        $this->createOrUpdatePasswordCredential($userId, $passwordHash, false);
        SafeMySQL::gi()->query(
            'UPDATE ?n SET pwd = ?s, updated_at = NOW() WHERE user_id = ?i',
            Constants::USERS_TABLE,
            $passwordHash,
            $userId
        );

        return $password;
    }

    private function getLoginRestriction(array $user, bool $forceLogin = false): ?string {
        if ((int) ($user['deleted'] ?? 0) === 1) {
            return 'deleted';
        }
        return match ((int) ($user['active'] ?? 0)) {
            1 => $forceLogin ? null : 'pending_activation',
            2 => null,
            default => 'blocked',
        };
    }

    private function providerStateContext(string $provider): array {
        return [
            'provider' => $provider,
            'browser_proof' => CsrfService::tokenForUrl('/auth/' . $provider . '/callback'),
        ];
    }

    private function getUserByEmail(string $email, bool $includeDeleted = false): ?array {
        $email = trim($email);
        if ($email === '') {
            return null;
        }

        $sql = 'SELECT * FROM ?n WHERE email = ?s';
        if (!$includeDeleted) {
            $sql .= ' AND deleted = 0';
        }
        $sql .= ' LIMIT 1';

        $row = SafeMySQL::gi()->getRow($sql, Constants::USERS_TABLE, $email);
        return is_array($row) ? $row : null;
    }

    private function getUserById(int $userId): ?array {
        if ($userId <= 0) {
            return null;
        }

        $row = SafeMySQL::gi()->getRow('SELECT * FROM ?n WHERE user_id = ?i LIMIT 1', Constants::USERS_TABLE, $userId);
        return is_array($row) ? $row : null;
    }

    private function getPasswordCredential(int $userId): array {
        self::ensureInfrastructure();

        $row = SafeMySQL::gi()->getRow(
            'SELECT * FROM ?n WHERE user_id = ?i AND credential_type = ?s LIMIT 1',
            Constants::USERS_AUTH_CREDENTIALS_TABLE,
            $userId,
            'password'
        );
        if (is_array($row)) {
            return $row;
        }

        $user = $this->getUserById($userId);
        if (!$user) {
            return [];
        }

        $options = $this->getUserOptions($userId);
        $mustSetPassword = !empty($options['auth']['require_password_setup']) ? 1 : 0;
        $passwordHash = trim((string) ($user['pwd'] ?? ''));
        $this->createOrUpdatePasswordCredential($userId, $passwordHash !== '' ? $passwordHash : null, (bool) $mustSetPassword);

        $row = SafeMySQL::gi()->getRow(
            'SELECT * FROM ?n WHERE user_id = ?i AND credential_type = ?s LIMIT 1',
            Constants::USERS_AUTH_CREDENTIALS_TABLE,
            $userId,
            'password'
        );

        return is_array($row) ? $row : [];
    }

    private function isPasswordCredentialLocked(array $credential): bool {
        $lockedUntil = trim((string) ($credential['locked_until'] ?? ''));
        if ($lockedUntil === '') {
            return false;
        }

        $lockedTimestamp = strtotime($lockedUntil);
        return $lockedTimestamp !== false && $lockedTimestamp > time();
    }

    private function registerFailedPasswordAttempt(array $credential): bool {
        $credentialId = (int) ($credential['credential_id'] ?? 0);
        if ($credentialId <= 0) {
            return false;
        }

        $attempts = max(0, (int) ($credential['failed_attempts'] ?? 0)) + 1;
        $payload = ['failed_attempts' => $attempts];
        $isLocked = $attempts >= self::MAX_FAILED_PASSWORD_ATTEMPTS;
        if ($isLocked) {
            $payload['locked_until'] = date('Y-m-d H:i:s', time() + (self::FAILED_PASSWORD_LOCK_MINUTES * 60));
        }

        SafeMySQL::gi()->query(
            'UPDATE ?n SET ?u WHERE credential_id = ?i',
            Constants::USERS_AUTH_CREDENTIALS_TABLE,
            $payload,
            $credentialId
        );

        return $isLocked;
    }

    private function clearPasswordCredentialFailures(array $credential): void {
        $credentialId = (int) ($credential['credential_id'] ?? 0);
        if ($credentialId <= 0) {
            return;
        }

        if ((int) ($credential['failed_attempts'] ?? 0) === 0 && trim((string) ($credential['locked_until'] ?? '')) === '') {
            return;
        }

        SafeMySQL::gi()->query(
            'UPDATE ?n SET failed_attempts = 0, locked_until = NULL WHERE credential_id = ?i',
            Constants::USERS_AUTH_CREDENTIALS_TABLE,
            $credentialId
        );
    }

    private function createOrUpdatePasswordCredential(int $userId, ?string $passwordHash, bool $mustSetPassword): void {
        if ($userId <= 0) {
            return;
        }

        $existing = SafeMySQL::gi()->getRow(
            'SELECT credential_id FROM ?n WHERE user_id = ?i AND credential_type = ?s LIMIT 1',
            Constants::USERS_AUTH_CREDENTIALS_TABLE,
            $userId,
            'password'
        );

        $payload = [
            'credential_type' => 'password',
            'password_hash' => $passwordHash,
            'must_set_password' => $mustSetPassword ? 1 : 0,
            'password_set_at' => ($passwordHash !== null && !$mustSetPassword) ? date('Y-m-d H:i:s') : null,
            'failed_attempts' => 0,
            'locked_until' => null,
        ];

        if ($existing) {
            SafeMySQL::gi()->query(
                'UPDATE ?n SET ?u WHERE credential_id = ?i',
                Constants::USERS_AUTH_CREDENTIALS_TABLE,
                $payload,
                (int) $existing['credential_id']
            );
            return;
        }

        $payload['user_id'] = $userId;
        SafeMySQL::gi()->query('INSERT INTO ?n SET ?u', Constants::USERS_AUTH_CREDENTIALS_TABLE, $payload);
    }

    private function createUserRecord(array $userData, ?string $passwordHash = null): int {
        $passwordHash ??= password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT);
        if (!is_string($passwordHash) || $passwordHash === '') {
            throw new \RuntimeException('Failed to prepare placeholder password hash');
        }

        $payload = [
            'name' => trim((string) ($userData['name'] ?? 'no name')) ?: 'no name',
            'email' => trim((string) ($userData['email'] ?? '')),
            'pwd' => $passwordHash,
            'active' => isset($userData['active']) ? (int) $userData['active'] : 1,
            'user_role' => isset($userData['user_role']) ? (int) $userData['user_role'] : Constants::USER,
            'last_ip' => SysClass::getClientIp(),
            'subscribed' => isset($userData['subscribed']) ? (int) (bool) $userData['subscribed'] : 0,
            'phone' => trim((string) ($userData['phone'] ?? '')) ?: null,
            'comment' => trim((string) ($userData['comment'] ?? '')),
        ];
        $payload = array_merge($payload, LegalConsentService::buildStoragePayload($userData, [], 'auth_service_create_user'));

        SafeMySQL::gi()->query('INSERT INTO ?n SET ?u', Constants::USERS_TABLE, $payload);
        $userId = (int) SafeMySQL::gi()->insertId();

        $defaultOptions = self::buildDefaultUserOptions();
        SafeMySQL::gi()->query(
            'INSERT INTO ?n SET user_id = ?i, options = ?s',
            Constants::USERS_DATA_TABLE,
            $userId,
            json_encode($defaultOptions, JSON_UNESCAPED_UNICODE)
        );

        return $userId;
    }

    private function getProvider(string $provider): ?AuthProviderInterface {
        return AuthProviderRegistry::active(strtolower(trim($provider)));
    }

    protected function sendChallengeEmail(int $userId, string $purpose, string $token, ?string $provider = null): bool {
        $user = $this->getUserById($userId);
        if (!$user || ($purpose === 'activation' && ((int) $user['active'] !== 1 || !empty($user['deleted'])))) {
            return false;
        }

        $baseUrl = rtrim((string) ENV_URL_SITE, '/');
        return match ($purpose) {
            'activation' => ClassMail::sendMail(
                $user['email'],
                '',
                'activation_code',
                ['activation_link' => '<a href="' . htmlspecialchars($baseUrl . '/activation/' . $token, ENT_QUOTES) . '">Нажми меня</a>']
            ),
            'recovery' => ClassMail::sendMail(
                $user['email'],
                '',
                'password_recovery_link',
                ['reset_link' => '<a href="' . htmlspecialchars($baseUrl . '/recovery_password/confirm/' . $token, ENT_QUOTES) . '">Нажми меня</a>']
            ),
            'password_setup' => ClassMail::sendMail(
                $user['email'],
                '',
                'password_setup',
                ['setup_link' => '<a href="' . htmlspecialchars($baseUrl . '/password_setup/confirm/' . $token, ENT_QUOTES) . '">Нажми меня</a>']
            ),
            'account_linking' => ClassMail::sendMail(
                $user['email'],
                '',
                'account_linking',
                [
                    'provider_name' => AuthProviderRegistry::NAMES[$provider] ?? ucfirst((string) $provider),
                    'linking_link' => '<a href="' . htmlspecialchars($baseUrl . '/auth/link/' . $token, ENT_QUOTES) . '">Нажми меня</a>',
                ]
            ),
            default => false,
        };
    }

    protected function sendProfileMessage(int $userId): void {
        $systemId = SafeMySQL::gi()->getOne(
            'SELECT user_id FROM ?n WHERE email = ?s LIMIT 1',
            Constants::USERS_TABLE,
            'dont-answer@' . ENV_SITE_NAME
        );
        if ($systemId) {
            ClassMessages::set_message_user(
                $userId,
                (int) $systemId,
                'Заполните свой профиль <a href="' . ENV_URL_SITE . '/user">в личном кабинете</a>',
                'info'
            );
        }
    }

    private function getUserOptions(int $userId): array {
        $rawOptions = SafeMySQL::gi()->getOne('SELECT options FROM ?n WHERE user_id = ?i', Constants::USERS_DATA_TABLE, $userId);
        $options = self::decodeJsonPayload($rawOptions);
        return self::mergeOptionsRecursive(self::buildDefaultUserOptions(), $options);
    }

    private function getPublicRegistrationStateByUserRow(array $user, array $credential = []): array {
        $userId = (int) ($user['user_id'] ?? 0);
        if ($userId <= 0) {
            return ['status' => 'user_not_found'];
        }

        if ((int) ($user['deleted'] ?? 0) === 1) {
            return ['status' => 'deleted', 'user_id' => $userId];
        }

        if ((int) ($user['active'] ?? 0) === 3) {
            return ['status' => 'blocked', 'user_id' => $userId];
        }

        return ['status' => 'email_taken', 'user_id' => $userId];
    }

    private function isMigratedPasswordSetupAccount(array $user, array $credential = []): bool {
        $userId = (int) ($user['user_id'] ?? 0);
        if ($userId <= 0) {
            return false;
        }

        $options = $this->getUserOptions($userId);
        $reason = trim((string) ($options['auth']['password_setup_reason'] ?? ''));
        $mustSetPassword = !empty($credential['must_set_password'])
            || !empty($options['auth']['require_password_setup'])
            || trim((string) ($credential['password_hash'] ?? '')) === '';
        $isImportedWordpressUser = !empty($options['migration']['wordpress']['source_id']) || $reason === 'wp_migration';

        return $isImportedWordpressUser && $mustSetPassword;
    }

    private function touchPasswordSetupPrompt(int $userId, string $reason): void {
        $this->updateUserAuthOptions($userId, [
            'require_password_setup' => 1,
            'password_setup_reason' => $reason,
            'last_password_prompt_at' => date('c'),
        ]);
    }

    private function updateUserAuthOptions(int $userId, array $patch): void {
        if ($userId <= 0) {
            return;
        }

        $options = $this->getUserOptions($userId);
        $options['auth'] = self::mergeOptionsRecursive($options['auth'] ?? [], $patch);
        $encoded = json_encode($options, JSON_UNESCAPED_UNICODE);
        SafeMySQL::gi()->query(
            'UPDATE ?n SET options = ?s, updated_at = NOW() WHERE user_id = ?i',
            Constants::USERS_DATA_TABLE,
            $encoded === false ? json_encode(self::buildDefaultUserOptions(), JSON_UNESCAPED_UNICODE) : $encoded,
            $userId
        );
    }

    private static function buildDefaultUserOptions(): array {
        $base = self::decodeJsonPayload(Users::BASE_OPTIONS_USER);
        $base['auth'] = self::mergeOptionsRecursive(
            [
                'require_password_setup' => 0,
                'password_setup_reason' => '',
                'last_password_prompt_at' => null,
                'ip_restricted' => 0,
            ],
            is_array($base['auth'] ?? null) ? $base['auth'] : []
        );

        return $base;
    }

    private static function mergeOptionsRecursive(array $base, array $patch): array {
        foreach ($patch as $key => $value) {
            if (is_array($value) && is_array($base[$key] ?? null)) {
                $base[$key] = self::mergeOptionsRecursive($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    private static function createAuthSessionsTable(): void {
        $sql = "CREATE TABLE IF NOT EXISTS ?n (
            auth_session_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            transport VARCHAR(32) NOT NULL DEFAULT 'cookie',
            ip VARCHAR(45) DEFAULT NULL,
            user_agent VARCHAR(1000) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            revoked_at DATETIME DEFAULT NULL,
            PRIMARY KEY (auth_session_id),
            UNIQUE KEY uq_user_auth_sessions_token_hash (token_hash),
            KEY idx_user_auth_sessions_user (user_id),
            KEY idx_user_auth_sessions_expiration (expires_at),
            KEY idx_user_auth_sessions_revoked (revoked_at),
            CONSTRAINT fk_user_auth_sessions_user FOREIGN KEY (user_id) REFERENCES ?n(user_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Авторизационные сессии пользователей';";
        SafeMySQL::gi()->query($sql, Constants::USERS_AUTH_SESSIONS_TABLE, Constants::USERS_TABLE);
    }

    private static function createAuthCredentialsTable(): void {
        $sql = "CREATE TABLE IF NOT EXISTS ?n (
            credential_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            credential_type VARCHAR(32) NOT NULL DEFAULT 'password',
            password_hash VARCHAR(255) DEFAULT NULL,
            must_set_password TINYINT(1) NOT NULL DEFAULT 0,
            password_set_at DATETIME DEFAULT NULL,
            failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
            locked_until DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (credential_id),
            UNIQUE KEY uq_user_auth_credentials_user_type (user_id, credential_type),
            KEY idx_user_auth_credentials_lock (locked_until),
            CONSTRAINT fk_user_auth_credentials_user FOREIGN KEY (user_id) REFERENCES ?n(user_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Локальные учетные данные пользователей';";
        SafeMySQL::gi()->query($sql, Constants::USERS_AUTH_CREDENTIALS_TABLE, Constants::USERS_TABLE);
    }

    private static function createAuthIdentitiesTable(): void {
        $sql = "CREATE TABLE IF NOT EXISTS ?n (
            identity_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            provider VARCHAR(64) NOT NULL,
            provider_user_id VARCHAR(255) NOT NULL,
            provider_email VARCHAR(255) DEFAULT NULL,
            provider_email_verified TINYINT(1) NOT NULL DEFAULT 0,
            linked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_login_at DATETIME DEFAULT NULL,
            payload_json JSON DEFAULT NULL,
            PRIMARY KEY (identity_id),
            UNIQUE KEY uq_user_auth_identity_provider_user (provider, provider_user_id),
            KEY idx_user_auth_identity_user (user_id),
            KEY idx_user_auth_identity_email (provider_email),
            CONSTRAINT fk_user_auth_identity_user FOREIGN KEY (user_id) REFERENCES ?n(user_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Внешние identity-провайдеры пользователей';";
        SafeMySQL::gi()->query($sql, Constants::USERS_AUTH_IDENTITIES_TABLE, Constants::USERS_TABLE);
    }

    private static function createAuthChallengesTable(): void {
        $sql = "CREATE TABLE IF NOT EXISTS ?n (
            challenge_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED DEFAULT NULL,
            purpose VARCHAR(64) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            payload_json JSON DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            consumed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (challenge_id),
            UNIQUE KEY uq_user_auth_challenge_token_hash (token_hash),
            KEY idx_user_auth_challenge_user (user_id),
            KEY idx_user_auth_challenge_purpose (purpose),
            KEY idx_user_auth_challenge_expiration (expires_at),
            KEY idx_user_auth_challenge_consumed (consumed_at),
            CONSTRAINT fk_user_auth_challenge_user FOREIGN KEY (user_id) REFERENCES ?n(user_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Одноразовые challenge-токены авторизации';";
        SafeMySQL::gi()->query($sql, Constants::USERS_AUTH_CHALLENGES_TABLE, Constants::USERS_TABLE);
    }

    private static function ensureAuthEmailTemplates(): void {
        if (!self::tableExists(Constants::EMAIL_TEMPLATES_TABLE)) {
            return;
        }

        $templates = [
            'activation_code' => [
                'subject' => 'Ваша ссылка для активации на {{ENV_DOMEN_NAME}}',
                'body' => "{{SNIP_HEADER}}\n<div class='container'>\n    <h1>Ссылка для активации аккаунта</h1>\n    <p>Для завершения регистрации перейдите по ссылке:</p>\n    <p>[activation_link]</p>\n    <p>Если вы не совершали регистрацию, просто проигнорируйте это письмо.</p>\n</div>{{SNIP_FOOTER}}",
                'description' => 'Шаблон письма для активации аккаунта',
            ],
            'password_recovery_link' => [
                'subject' => 'Восстановление доступа на {{ENV_DOMEN_NAME}}',
                'body' => "{{SNIP_HEADER}}\n<div class='container'>\n    <h1>Восстановление доступа</h1>\n    <p>Чтобы задать новый пароль, перейдите по ссылке:</p>\n    <p>[reset_link]</p>\n    <p>Если вы не запрашивали восстановление, просто проигнорируйте письмо.</p>\n</div>{{SNIP_FOOTER}}",
                'description' => 'Шаблон ссылки для восстановления пароля',
            ],
            'password_setup' => [
                'subject' => 'Назначение пароля на {{ENV_DOMEN_NAME}}',
                'body' => "{{SNIP_HEADER}}\n<div class='container'>\n    <h1>Назначение пароля</h1>\n    <p>Чтобы назначить новый пароль для входа, перейдите по ссылке:</p>\n    <p>[setup_link]</p>\n</div>{{SNIP_FOOTER}}",
                'description' => 'Шаблон ссылки для назначения пароля',
            ],
            'account_linking' => [
                'subject' => 'Подтвердите привязку аккаунта {{ENV_DOMEN_NAME}}',
                'body' => "{{SNIP_HEADER}}\n<div class='container'>\n    <h1>Подтверждение привязки аккаунта</h1>\n    <p>Для завершения привязки провайдера [provider_name] перейдите по ссылке:</p>\n    <p>[linking_link]</p>\n</div>{{SNIP_FOOTER}}",
                'description' => 'Шаблон подтверждения привязки внешнего провайдера',
            ],
            'account_activated' => [
                'subject' => 'Ваш аккаунт активирован на {{ENV_DOMEN_NAME}}',
                'body' => "{{SNIP_HEADER}}\n<div class='container'>\n    <h1>Аккаунт успешно активирован</h1>\n    <p>Ваш аккаунт на сайте {{ENV_DOMEN_NAME}} уже активен и готов к работе.</p>\n</div>{{SNIP_FOOTER}}",
                'description' => 'Шаблон уведомления об успешной активации аккаунта',
            ],
        ];

        foreach ($templates as $name => $template) {
            $exists = SafeMySQL::gi()->getOne(
                'SELECT 1 FROM ?n WHERE name = ?s AND language_code = ?s LIMIT 1',
                Constants::EMAIL_TEMPLATES_TABLE,
                $name,
                'RU'
            );
            if ($exists) {
                continue;
            }

            SafeMySQL::gi()->query(
                'INSERT INTO ?n SET name = ?s, subject = ?s, body = ?s, description = ?s, language_code = ?s',
                Constants::EMAIL_TEMPLATES_TABLE,
                $name,
                $template['subject'],
                $template['body'],
                $template['description'],
                'RU'
            );
        }
    }

    private static function tableExists(string $table): bool {
        if ($table === '') {
            return false;
        }

        $result = SafeMySQL::gi()->query('SHOW TABLES LIKE ?s', $table);
        return $result instanceof \mysqli_result && $result->num_rows > 0;
    }

    private static function hasRequiredInfrastructure(): bool {
        foreach ([
            Constants::USERS_AUTH_SESSIONS_TABLE,
            Constants::USERS_AUTH_CREDENTIALS_TABLE,
            Constants::USERS_AUTH_IDENTITIES_TABLE,
            Constants::USERS_AUTH_CHALLENGES_TABLE,
        ] as $table) {
            if (!self::tableExists($table)) {
                return false;
            }
        }

        return true;
    }
}
