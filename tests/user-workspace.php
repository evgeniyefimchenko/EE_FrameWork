<?php

use classes\plugins\SafeMySQL;
use classes\system\AuthService;
use classes\system\Constants;
use classes\system\LegalConsentService;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep each account in its assigned workspace
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$options = getopt('', ['base-url:']);
$base = (string) ($options['base-url'] ?? '');
if (!preg_match('~^http://127\.0\.0\.1:[0-9]{1,5}$~D', $base)) {
    fwrite(STDERR, "Run this check on a disposable loopback installation with clean URL routing.\n");
    exit(2);
}
define('EE_CLI_RUN', true);
define('PROJECT_ROOT_DIR', dirname(__DIR__));
chdir(PROJECT_ROOT_DIR);
require_once PROJECT_ROOT_DIR . '/inc/bootstrap.php';
ee_bootstrap_runtime();

function expectWorkspace(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function workspaceBrowser(): CurlHandle {
    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => '', CURLOPT_PROXY => '', CURLOPT_USERAGENT => 'EE-Framework-Release-Check/1',
        CURLOPT_TIMEOUT => 15,
    ]);
    return $curl;
}

function workspaceRequest(CurlHandle $browser, string $base, string $path, ?array $post = null, bool $ajax = false): array {
    $headers = ['Referer: ' . $base . '/'];
    if ($ajax) {
        $headers[] = 'X-Requested-With: XMLHttpRequest';
    }
    if ($post !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    curl_setopt_array($browser, [
        CURLOPT_URL => $base . $path, CURLOPT_POSTFIELDS => $post === null ? null : http_build_query($post),
        CURLOPT_CUSTOMREQUEST => $post === null ? 'GET' : 'POST', CURLOPT_HTTPHEADER => $headers,
    ]);
    $response = curl_exec($browser);
    if (str_contains((string) $response, '@ee-')) {
        throw new RuntimeException('Source annotation in workspace response.');
    }
    expectWorkspace(is_string($response), 'Could not reach the disposable user workspace.');
    $size = (int) curl_getinfo($browser, CURLINFO_HEADER_SIZE);
    $rawHeaders = substr($response, 0, $size);
    preg_match('/^Location:\h*([^\r\n]+)/mi', $rawHeaders, $location);
    $url = trim($location[1] ?? '');
    $target = (string) parse_url($url, PHP_URL_PATH);
    if (($query = parse_url($url, PHP_URL_QUERY)) !== null) {
        $target .= '?' . $query;
    }
    return ['status' => (int) curl_getinfo($browser, CURLINFO_RESPONSE_CODE), 'headers' => $rawHeaders,
        'location' => $target, 'body' => substr($response, $size)];
}

$db = SafeMySQL::gi();
$auth = new AuthService();
$prefix = 'workspace-' . bin2hex(random_bytes(6));
$password = bin2hex(random_bytes(18));
$users = [];
$credentials = [];
$login = static function (CurlHandle $browser, int $role, ?string $return = null) use ($base,&$credentials,$password): string {
    $fields = ['email' => $credentials[$role], 'password' => $password];
    if ($return !== null) {
        $fields['return'] = $return;
    }
    $response = workspaceRequest($browser,$base,'/login',$fields,true);
    $data = json_decode($response['body'], true);
    expectWorkspace($response['status'] === 200 && ($data['status'] ?? '') === 'success', 'Fixture account login failed.');
    return (string) ($data['redirect'] ?? '');
};
try {
    $guest = workspaceRequest(workspaceBrowser(),$base,'/user');
    expectWorkspace($guest['location'] === '/show_login_form?return=user', 'Guest did not reach the login form for /user.');
    foreach ([Constants::USER, Constants::MANAGER, Constants::ADMIN] as $role) {
        $name = $prefix . '-' . $role;
        $credentials[$role] = $name . '@example.test';
        $consents = LegalConsentService::buildStoragePayload(['privacy_policy_accepted' => 1, 'personal_data_consent_accepted' => 1]);
        $db->query('INSERT INTO ?n SET ?u', Constants::USERS_TABLE, [
            'name' => $name, 'email' => $credentials[$role], 'active' => 2, 'user_role' => $role, 'pwd' => '', 'comment' => '',
        ] + $consents);
        $users[$role] = (int) $db->insertId();
        $db->query('INSERT INTO ?n SET user_id=?i, options=?s', Constants::USERS_DATA_TABLE, $users[$role], '{}');
        $auth->setPasswordForUser($users[$role], $password);
    }
    foreach (['/admin/payments' => '/user', '/manager' => '/user', '/about' => '/about'] as $return => $expected) {
        expectWorkspace($login(workspaceBrowser(),Constants::USER,$return) === $expected, 'Wrong USER landing for return ' . $return);
    }
    $browser = workspaceBrowser();
    expectWorkspace($login($browser,Constants::USER) === '/user', 'Default USER landing is incorrect.');
    $open = workspaceRequest($browser,$base,'/user');
    expectWorkspace($open['status'] === 200 && preg_match('/^Cache-Control:.*\bno-store\b/im', $open['headers']), 'Private workspace unavailable or cacheable.');
    $html = new DOMDocument();
    $html->loadHTML($open['body'], LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    $xpath = new DOMXPath($html);
    $csrf = '';
    foreach ($xpath->query('//form[@action]') as $form) {
        if (parse_url($form->getAttribute('action'), PHP_URL_PATH) === '/user/profile') {
            $csrf = $xpath->evaluate('string(.//input[@name="csrf"]/@value)', $form);
            expectWorkspace($xpath->evaluate('string(.//input[@name="name"]/@value)', $form) === $prefix . '-' . Constants::USER,
                'The profile form did not show the current account name.');
        }
    }
    expectWorkspace(is_string($csrf) && $csrf !== '' && !str_contains($open['body'], $credentials[Constants::MANAGER]), 'Invalid profile form or unrelated account data.');
    expectWorkspace(workspaceRequest($browser,$base,'/admin')['location'] === '/user', 'The old dashboard bookmark did not resolve to /user.');
    expectWorkspace(workspaceRequest($browser,$base,'/admin/payments',null,true)['status'] === 403, 'An admin action did not deny USER.');
    $profile = static fn(int $id) => $db->getRow('SELECT name,email,user_role FROM ?n WHERE user_id=?i', Constants::USERS_TABLE,$id);
    $own = $profile($users[Constants::USER]);
    $other = $profile($users[Constants::MANAGER]);
    $badToken = workspaceRequest($browser,$base,'/user/profile',['name' => 'Unchanged'],true);
    expectWorkspace($badToken['status'] === 403 && $profile($users[Constants::USER]) === $own, 'Unsigned name change was accepted.');
    $unsupported = workspaceRequest($browser,$base,'/user/profile',['name' => 'Unchanged','csrf' => $csrf,'user_id' => $users[Constants::USER]],true);
    expectWorkspace($unsupported['status'] === 422 && $profile($users[Constants::USER]) === $own, 'Profile accepted an account selector.');
    $own['name'] = $prefix . '-updated';
    $saved = workspaceRequest($browser,$base,'/user/profile',['name' => $own['name'],'csrf' => $csrf]);
    expectWorkspace($saved['status'] === 303 && $saved['location'] === '/user' && $profile($users[Constants::USER]) === $own
        && $profile($users[Constants::MANAGER]) === $other, 'Saving the name changed other account data or returned the wrong landing.');
    foreach ([Constants::MANAGER,Constants::ADMIN] as $role) {
        $staff = workspaceBrowser();
        $login($staff,$role);
        $denied = workspaceRequest($staff,$base,'/user',null,true);
        expectWorkspace($denied['status'] === 403 && !str_contains($denied['body'],$own['name']), 'Staff received USER profile content.');
    }
} finally {
    foreach ($users as $id) {
        $db->query('DELETE FROM ?n WHERE user_id=?i', Constants::USERS_TABLE,$id);
    }
}
echo "User workspace, role landings and own-account editing OK\n";
