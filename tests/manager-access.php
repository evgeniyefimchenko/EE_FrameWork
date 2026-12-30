<?php

use classes\plugins\SafeMySQL;
use classes\system\AuthService;
use classes\system\Constants;
use classes\system\IntegrationSecretStore;
use classes\system\LegalConsentService;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent test ordinary account roles on the installed routes
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$options = getopt('', ['base-url:']);
$base = (string) ($options['base-url'] ?? '');
if (!preg_match('~^http://127\.0\.0\.1:[0-9]{1,5}$~D', $base)) {
    fwrite(STDERR, "Run this check on a disposable loopback installation.\n");
    exit(2);
}
define('EE_CLI_RUN', true);
define('PROJECT_ROOT_DIR', dirname(__DIR__));
chdir(PROJECT_ROOT_DIR);
require_once PROJECT_ROOT_DIR . '/inc/bootstrap.php';
ee_bootstrap_runtime();

function expectAccess(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$db = SafeMySQL::gi();
$auth = new AuthService();
$prefix = 'release-role-' . bin2hex(random_bytes(6));
$password = bin2hex(random_bytes(16));
$fixtureIds = [];
$secretKey = 'test.' . str_replace('-', '_', $prefix);
$request = static function (CurlHandle $curl, string $route, ?array $post = null) use ($base): array {
    curl_setopt_array($curl, [
        CURLOPT_URL => $base . '/' . $route . '?' . http_build_query(['route' => $route]),
        CURLOPT_POSTFIELDS => $post === null ? null : http_build_query($post),
        CURLOPT_CUSTOMREQUEST => $post === null ? 'GET' : 'POST',
        CURLOPT_HTTPHEADER => [
            'X-Requested-With: XMLHttpRequest', 'Referer: ' . $base . '/',
            'Content-Type: application/x-www-form-urlencoded',
        ],
    ]);
    $body = curl_exec($curl);
    expectAccess(!str_contains((string) $body, '@ee-'), "Source annotation in $route.");
    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), is_string($body) ? $body : ''];
};
try {
    IntegrationSecretStore::write($secretKey, ['value' => $password]);
    $stored = (string) SysClass::getOption('integration.secret.' . $secretKey);
    expectAccess(!str_contains($stored, $password) && IntegrationSecretStore::read($secretKey) === ['value' => $password],
        'The integration credential could not be stored and read in encrypted form.');

    foreach ([Constants::MANAGER, Constants::USER, Constants::ADMIN] as $role) {
        $email = $prefix . '-' . $role . '@example.test';
        $consents = LegalConsentService::buildStoragePayload([
            'privacy_policy_accepted' => 1, 'personal_data_consent_accepted' => 1,
        ]);
        $db->query('INSERT INTO ?n SET ?u', Constants::USERS_TABLE, [
            'name' => $prefix, 'email' => $email, 'active' => 2, 'user_role' => $role, 'pwd' => '', 'comment' => '',
        ] + $consents);
        $id = (int) $db->insertId();
        $fixtureIds[] = $id;
        $db->query('INSERT INTO ?n SET user_id = ?i, options = ?s', Constants::USERS_DATA_TABLE, $id, '{}');
        expectAccess($auth->setPasswordForUser($id, $password) === $password, 'Unable to prepare login fixture.');

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_PROXY => '',
            CURLOPT_USERAGENT => 'EE-Framework-Release-Check/1', CURLOPT_TIMEOUT => 15,
        ]);
        [$status, $response] = $request($curl, 'login', ['email' => $email, 'password' => $password]);
        $login = json_decode($response, true);
        expectAccess($status === 200 && ($login['status'] ?? '') === 'success',
            "Local login failed for fixture role $role (HTTP $status, " . ($login['status'] ?? 'no status') . ').');

        [$status, $response] = $request($curl, 'manager');
        [$moduleStatus, $moduleBody] = $request($curl, 'modules/run/release-probe');
        if ($role === Constants::MANAGER) {
            expectAccess(($login['redirect'] ?? '') === '/manager' && $status === 200 && str_contains($response, $email),
                'The manager did not reach the separate workspace with their own profile.');
            $moduleData = json_decode($moduleBody, true)['data'] ?? [];
            expectAccess($moduleStatus === 200 && $moduleData === ['marker' => 'module-workspace', 'user_id' => $id],
                'The enabled module did not receive the authorized manager.');
            foreach (['admin/payments', 'admin/payment/1', 'admin/auth_settings', 'admin/category_group'] as $route) {
                expectAccess($request($curl, $route)[0] === 403, "The manager should be denied access to $route.");
            }
        } else {
            expectAccess($status === 403, "The manager workspace should deny role $role.");
            expectAccess($moduleStatus === 403, "The module should deny role $role.");
        }
        if ($role === Constants::ADMIN) {
            foreach (["admin/user_edit/id/$id" => 'edit_user.js', 'admin/filters_panel' => 'filters_panel.js'] as $route => $asset) {
                [$status, $html] = $request($curl, $route);
                expectAccess($status === 200 && str_contains($html, $asset . '?v=' . rawurlencode((string) ENV_VERSION_CORE)),
                    "Missing versioned script for $route (HTTP $status).");
            }
            foreach (['admin/payments', 'admin/auth_settings', 'admin/categories'] as $route) {
                expectAccess($request($curl, $route)[0] === 200, "The administrator could not open $route.");
            }
        }
    }
} finally {
    SysClass::deleteOption('integration.secret.' . $secretKey);
    foreach ($fixtureIds as $id) {
        $db->query('DELETE FROM ?n WHERE user_id = ?i', Constants::USERS_TABLE, $id);
    }
}
echo "manager workspace and integration settings access OK\n";
