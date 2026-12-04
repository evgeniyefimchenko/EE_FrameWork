<?php

use classes\plugins\SafeMySQL;
use classes\system\AuthChallengeService;
use classes\system\AuthIdentityService;
use classes\system\AuthService;
use classes\system\Constants;
use classes\system\CsrfService;
use classes\system\GoogleAuthProvider;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent preserve verified identity data across sign-ins
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', ['test-root:', 'with-secret']);
$root = isset($options['test-root']) && is_string($options['test-root']) ? realpath($options['test-root']) : false;
if (!$root || !is_file($root . '/inc/configuration.php')) {
    fwrite(STDERR, "Usage: php auth-identity.php --test-root=/path/to/installed/test-copy [--with-secret]\n");
    exit(2);
}
$configured = array_key_exists('with-secret', $options);
define('ENV_AUTH_GOOGLE_CLIENT_ID', 'fixture-client');
define('ENV_AUTH_GOOGLE_CLIENT_SECRET', $configured ? 'fixture-secret' : '');
chdir($root);
define('PROJECT_ROOT_DIR', $root);
define('EE_CLI_RUN', true);
require_once $root . '/inc/bootstrap.php';
ee_bootstrap_runtime();

function expectIdentity(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$google = new GoogleAuthProvider();
expectIdentity($google->isConfigured() === $configured, 'Google readiness disagrees with configured credentials.');
$lang = require $root . '/inc/langs/ru.php';
foreach (['v_login_page' => 1, 'v_registration_page' => 1, 'v_login_form' => 2] as $template => $buttons) {
    ob_start();
    require $root . '/app/index/views/' . $template . '.php';
    $html = ob_get_clean();
    expectIdentity(substr_count($html, 'href="/auth_consent/provider/google"') === ($configured ? $buttons : 0),
        "Unexpected Google sign-in link count in $template.");
}
if (!$configured) {
    echo "auth-identity partial configuration OK\n";
    exit;
}

AuthService::ensureInfrastructure();
$db = SafeMySQL::gi();
$db->query('START TRANSACTION');
try {
    $auth = new AuthService();
    $start = $auth->startProviderAuth('google');
    expectIdentity($start['status'] === 'redirect' && session_status() === PHP_SESSION_ACTIVE,
        'Starting configured Google sign-in did not create an active session and redirect.');
    parse_str((string) parse_url($start['redirect_url'], PHP_URL_QUERY), $params);
    $state = $params['state'] ?? '';
    $context = ['provider' => 'google', 'browser_proof' => CsrfService::tokenForUrl('/auth/google/callback')];
    expectIdentity(AuthChallengeService::consumeChallenge('oauth_state', $state, $context) !== null
        && AuthChallengeService::getPendingChallengeByToken('oauth_state', $state) === null,
        'The session-bound Google state was not issued and consumed once.');

    $subject = 'identity-test-' . bin2hex(random_bytes(6));
    $email = $subject . '@example.test';
    $db->query('INSERT INTO ?n SET ?u', Constants::USERS_TABLE, [
        'email' => $email, 'pwd' => '', 'comment' => '', 'user_role' => Constants::USER, 'active' => 2,
    ]);
    $userId = (int) $db->insertId();
    $profile = ['sub' => $subject, 'name' => 'Fixture', 'picture' => 'https://example.test/avatar'];
    $identity = $google->normalizeIdentity($profile + ['email' => $email, 'email_verified' => true]);
    $legacy = $identity + ['raw_profile' => $profile, 'access_token' => 'fixture-only'];
    $link = AuthChallengeService::createChallenge($userId, 'account_linking', [
        'provider' => $google->getProviderKey(), 'identity' => $legacy,
    ]);
    $confirmation = $auth->confirmAccountLink($link['token'], false);
    expectIdentity($confirmation === ['status' => 'account_link_completed', 'user_id' => $userId],
        'The active account could not confirm its provider link.');
    $row = AuthIdentityService::findIdentity('google', $subject);
    expectIdentity((int) ($row['user_id'] ?? 0) === $userId, 'Confirmed identity has an unexpected owner.');
    $id = (int) $row['identity_id'];
    $attributes = json_decode($row['payload_json'], true, flags: JSON_THROW_ON_ERROR);
    expectIdentity($attributes == ['name' => $profile['name'], 'avatar' => $profile['picture']],
        'Stored profile contains unexpected or missing fields.');

    $repeatId = AuthIdentityService::upsertIdentity($userId, 'google', $google->normalizeIdentity($profile));
    $row = AuthIdentityService::findIdentity('google', $subject);
    expectIdentity($repeatId === $id && $row['provider_email'] === $email && (int) $row['provider_email_verified'] === 1,
        'Repeated sign-in without email lost the original identity or its verified email.');
} finally {
    $db->query('ROLLBACK');
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}
echo "auth-identity configured provider OK\n";
