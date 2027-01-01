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

$options = getopt('', ['test-root:', 'with-secret', 'base-url:']);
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

if (isset($options['base-url'])) {
    $base = (string) $options['base-url'];
    expectIdentity((bool) preg_match('~^http://127\.0\.0\.1:[0-9]{1,5}$~D', $base), 'Expected a disposable loopback installation.');
    $route = 'auth/link/' . bin2hex(random_bytes(32));
    $tokens = [];
    for ($browser = 0; $browser < 2; $browser++) {
        $request = curl_init($base . '/' . $route . '?' . http_build_query(['route' => $route]));
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => '',
            CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'EE-Framework-Release-Check/1',
        ]);
        $response = curl_exec($request);
        $headerBytes = (int) curl_getinfo($request, CURLINFO_HEADER_SIZE);
        expectIdentity(is_string($response) && curl_getinfo($request, CURLINFO_RESPONSE_CODE) === 200,
            'Confirmation form did not open.');
        $headers = substr($response, 0, $headerBytes);
        expectIdentity((bool) preg_match('/^Cache-Control: [^\r\n]*\bno-store\b/im', $headers)
            && (bool) preg_match('/^Referrer-Policy: no-referrer\s*$/im', $headers), 'Confirmation response can be cached or disclose its URL.');
        expectIdentity((bool) preg_match('/name="csrf" value="([a-f0-9]{64})"/', substr($response, $headerBytes), $match),
            'Confirmation form is missing a CSRF token.');
        $tokens[] = $match[1];
    }
    expectIdentity($tokens[0] !== $tokens[1], 'Two independent browsers received the same confirmation form.');
}

$google = new GoogleAuthProvider();
expectIdentity($google->isConfigured() === $configured, 'Google readiness disagrees with configured credentials.');
$lang = require $root . '/inc/langs/ru.php';
foreach (['v_login_page' => 1, 'v_registration_page' => 1, 'v_login_form' => 2] as $template => $buttons) {
    ob_start();
    require $root . '/app/index/views/' . $template . '.php';
    $html = ob_get_clean();
    expectIdentity(substr_count($html, 'href="/auth/google/start"') === ($configured ? $buttons : 0),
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
    $auth = new class extends AuthService {
        // ClassMessages opens its own transaction. Do not let a welcome
        // notification commit the synthetic identities owned by this test.
        protected function sendProfileMessage(int $userId): void {}
    };
    $start = $auth->startProviderAuth('google');
    expectIdentity($start['status'] === 'redirect' && session_status() === PHP_SESSION_ACTIVE,
        'Starting configured Google sign-in did not create an active session and redirect.');
    parse_str((string) parse_url($start['redirect_url'], PHP_URL_QUERY), $params);
    $state = $params['state'] ?? '';
    $context = ['provider' => 'google', 'browser_proof' => CsrfService::tokenForUrl('/auth/google/callback')];
    $stateRow = AuthChallengeService::consumeChallenge('oauth_state', $state, $context);
    $verifier = $stateRow['payload_json']['code_verifier'] ?? '';
    expectIdentity(strlen($verifier) === 64 && $params['code_challenge'] === rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')
        && !isset($params['code_verifier']) && $params['code_challenge_method'] === 'S256'
        && AuthChallengeService::getPendingChallengeByToken('oauth_state', $state) === null,
        'The session-bound Google state and PKCE pair were not issued and consumed once.');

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

    $pending = AuthChallengeService::createChallenge(null, 'oauth_completion', $context + ['identity' => $google->normalizeIdentity(['sub' => $subject . '-new'])]);
    $consents = ['privacy_policy_accepted' => 1, 'personal_data_consent_accepted' => 1];
    expectIdentity($auth->completeProviderRegistration('google', $pending['token'], 'invalid-email', $consents)['status'] === 'invalid_email'
        && $auth->completeProviderRegistration('google', $pending['token'], $email, [])['status'] === 'consent_required'
        && AuthChallengeService::getPendingChallengeByToken('oauth_completion', $pending['token']) !== null,
        'Correctable form errors must preserve the identity until completion.');

    $signupIdentity = $google->normalizeIdentity(['sub' => $subject . '-new', 'name' => 'New customer']);
    $signupEmail = $subject . '-new@example.test';
    $signup = AuthChallengeService::createChallenge(null, 'oauth_signup', $context + [
        'identity' => $signupIdentity, 'email' => $signupEmail, 'consents' => $consents,
    ]);
    $new = $auth->confirmProviderSignup($signup['token']);
    expectIdentity($new['status'] === 'success' && $new['user_id'] > 0
        && AuthIdentityService::findIdentity('google', $subject . '-new')['provider_email'] === ''
        && $db->getOne('SELECT email FROM ?n WHERE user_id = ?i', Constants::USERS_TABLE, $new['user_id']) === $signupEmail
        && $auth->confirmProviderSignup($signup['token'])['status'] === 'challenge_invalid',
        'First sign-in with a separately verified email should create one active account.');
    expectIdentity((bool) $db->getOne('SELECT @@session.in_transaction'), 'OAuth fixture lost its rollback boundary.');
} finally {
    $db->query('ROLLBACK');
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}
expectIdentity(!$db->getOne('SELECT 1 FROM ?n WHERE email IN (?a)', Constants::USERS_TABLE, [$email, $signupEmail]),
    'OAuth fixture left accounts after rollback.');
echo "auth-identity configured provider OK\n";
