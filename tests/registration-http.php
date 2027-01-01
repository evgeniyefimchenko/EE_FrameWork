<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent test browser registration and activation with an isolated mail double

// Only the child of the guarded CLI fixture may act as a router.
if (PHP_SAPI === 'cli-server' && getenv('EE_REGISTRATION_PROBE') === '1') {
    define('ENV_CONFIRM_EMAIL', is_file(session_save_path() . '/no-confirm') ? 0 : 1);
    class RegistrationFakeMail {
        public static function sendMail($to, $subject, $template, $fields = []): bool {
            if ($template === 'activation_code'
                && preg_match('~/activation/([a-f0-9]{64})~', $fields['activation_link'] ?? '', $match)) {
                $path = session_save_path() . '/delivery';
                $first = !is_file($path);
                file_put_contents($path, $match[1], FILE_APPEND);
                return !$first;
            }
            if ($template === 'account_activated') {
                touch(session_save_path() . '/confirmed');
                return true;
            }
            throw new LogicException('Unexpected mail template.');
        }
    }
    class_alias(RegistrationFakeMail::class, classes\helpers\ClassMail::class);
    $_GET['route'] ??= trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/') ?: 'index';
    require getcwd() . '/index.php';
    return;
}

if (PHP_SAPI !== 'cli' || !isset($emailFor, $hashes, $root, $age, $readUser)) {
    http_response_code(404);
    exit;
}

$dir = sys_get_temp_dir() . '/ee-registration-' . bin2hex(random_bytes(10));
checkRegistration(mkdir($dir, 0700), 'Isolated session directory unavailable.');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$base = 'http://' . $address;
$discard = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $dir, '-d', 'disable_functions=mail',
    '-S', $address, '-t', $root, __FILE__], [
        0 => ['file', $discard, 'r'], 1 => ['file', $discard, 'w'], 2 => ['file', $discard, 'w'],
    ], $pipes, $root, ['EE_REGISTRATION_PROBE' => '1'] + getenv());

try {
    checkRegistration(is_resource($server), 'Loopback server unavailable.');
    for ($i = 0; $i < 100; $i++) {
        $ready = @stream_socket_client('tcp://' . $address, timeout: 0.1);
        if ($ready) {
            fclose($ready);
            break;
        }
        usleep(50000);
    }
    $browser = curl_init();
    curl_setopt_array($browser, [
        CURLOPT_COOKIEFILE => '', CURLOPT_HEADER => true, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_REFERER => $base . '/show_login_form',
        CURLOPT_USERAGENT => 'EE-Framework-Release-Check/1', CURLOPT_TIMEOUT => 15, CURLOPT_PROXY => '',
    ]);
    $request = static function (string $path, ?array $form = null) use ($browser, $base): array {
        curl_setopt_array($browser, [
            CURLOPT_HTTPHEADER => in_array($path, ['/user', '/logout'], true) || str_starts_with($path, '/activation/')
                ? [] : ['X-Requested-With: XMLHttpRequest'],
            CURLOPT_URL => $base . $path, CURLOPT_POSTFIELDS => $form === null ? null : http_build_query($form),
            CURLOPT_CUSTOMREQUEST => $form === null ? 'GET' : 'POST',
        ]);
        $raw = curl_exec($browser);
        checkRegistration(is_string($raw) && !str_contains($raw, '@ee-'), 'HTTP transport or annotation error.');
        $size = curl_getinfo($browser, CURLINFO_HEADER_SIZE);
        return [curl_getinfo($browser, CURLINFO_RESPONSE_CODE), substr($raw, 0, $size), substr($raw, $size)];
    };
    $json = static function (string $path, ?array $fields = null, int $expected = 200) use ($request): array {
        [$code, $headers, $body] = $request($path, $fields);
        $reply = json_decode($body, true);
        checkRegistration($code === $expected && is_array($reply) && !array_key_exists('user_id', $reply)
            && preg_match('/^Cache-Control: [^\r\n]*no-store/im', $headers)
            && isset($reply['error'], $reply['status'], $reply['message'], $reply['redirect']),
            "Unexpected response at $path ($code).");
        return $reply;
    };
    [$code, $headers, $html] = $request('/show_login_form');
    checkRegistration($code === 200 && str_contains($html, 'id="reg_form"') && str_contains($html, 'name="operation_key"')
        && str_contains($html, 'id="activation_resend_form"') && stripos($headers, 'no-store') !== false,
        'Registration form missing or cacheable.');
    $tokens = $json('/show_login_form?registration_tokens=1');
    foreach (['/register', '/registration_operation', '/activation_resend'] as $path) {
        $json($path, null, 405);
        $json($path, ['csrf' => 'invalid'], 403);
    }
    $key = $json('/registration_operation', ['csrf' => $tokens['operation_csrf']])['operation_key'];
    $hashes[] = hash('sha256', $key);
    $email = $emailFor('http');
    $form = REGISTRATION_PROFILE + [
        'email' => $email, 'password' => REGISTRATION_PASSWORD, 'password_confirmation' => REGISTRATION_PASSWORD,
        'csrf' => $tokens['csrf'], 'operation_key' => $key,
    ];
    checkRegistration($json('/register', ['password_confirmation' => 'wrong'] + $form)['status'] === 'invalid_password'
        && $json('/register', ['privacy_policy_accepted' => 0] + $form)['status'] === 'consent_required'
        && !$readUser($email), 'HTTP validation changed persistent state.');
    $result = $json('/register', $form);
    checkRegistration($result['status'] === 'registered_activation_mail_failed' && $result['account'] === 'created'
        && $result['next'] === 'resend_activation' && !$result['replayed'], 'Failed mail lost account status.');
    checkRegistration($json('/register', $form)['replayed'] && filesize($dir . '/delivery') === 64, 'HTTP replay sent mail.');
    $age((int) $readUser($email)['user_id']);
    $resend = ['csrf' => $tokens['resend_csrf'], 'email' => $email];
    $ack = $json('/activation_resend', $resend);
    checkRegistration($ack['status'] === 'activation_requested' && $json('/activation_resend', $resend) === $ack
        && $json('/activation_resend', ['email' => $emailFor('missing')] + $resend) === $ack, 'Resend disclosed eligibility.');
    $deliveries = file_get_contents($dir . '/delivery');
    checkRegistration(strlen($deliveries) === 128, 'Expected exactly one controlled retry.');
    $request('/activation/' . substr($deliveries, 64));
    checkRegistration(is_file($dir . '/confirmed') && $request('/user')[0] === 200, 'Activation session failed.');
    $logout = static function () use ($request): void {
        $request('/logout');
        checkRegistration(str_contains($request('/user')[1], '/show_login_form?return=user'), 'Logout left access open.');
    };
    $logout();
    checkRegistration(json_decode($request('/login', ['email' => $email, 'password' => REGISTRATION_PASSWORD])[2], true)['status'] === 'success'
        && $request('/user')[0] === 200, 'Login failed after activation.');
    $logout();

    // Exercise the real session transport without the activation step as well.
    touch($dir . '/no-confirm');
    $tokens = $json('/show_login_form?registration_tokens=1');
    $key = $json('/registration_operation', ['csrf' => $tokens['operation_csrf']])['operation_key'];
    $hashes[] = hash('sha256', $key);
    $activeForm = ['email' => $emailFor('http-active'), 'csrf' => $tokens['csrf'], 'operation_key' => $key] + $form;
    $result = $json('/register', $activeForm);
    checkRegistration($result['status'] === 'registered_active' && $result['session'] === 'established'
        && $result['redirect'] === '/user' && $request('/user')[0] === 200, 'Active registration did not sign in.');
    $logout();
    $replay = $json('/register', $activeForm);
    checkRegistration($replay['replayed'] && $replay['session'] === 'not_started' && $replay['redirect'] === ''
        && str_contains($request('/user')[1], '/show_login_form?return=user'), 'Replay granted access after logout.');
    echo "registration HTTP OK\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    checkRegistration(rmdir($dir), 'Test sessions remained.');
}
