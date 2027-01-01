<?php

use classes\plugins\SafeMySQL;
use classes\system\AuthService;
use classes\system\Constants;
use classes\system\Users;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent prove a single committed registration across retries and concurrent workers
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function checkRegistration(bool $ok, string $reason): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

$options = getopt('', ['test-root:', 'worker', 'active']);
$root = isset($options['test-root']) && is_string($options['test-root']) ? realpath($options['test-root']) : false;
checkRegistration($root && is_file($root . '/inc/configuration.php'), 'Expected --test-root=/path/to/disposable/install');
$config = require $root . '/inc/configuration.php';
$database = getenv('EE_DB_A');
$host = $config['ENV_DB_HOST'] ?? '';
checkRegistration(is_string($database) && preg_match('/\Aee_(?:release|test)_[a-z0-9_]+\z/', $database)
    && ($config['ENV_DB_NAME'] ?? '') === $database && preg_match('/\A127\.0\.0\.1(?::([1-9]\d{3,4}))?\z/', $host, $port)
    && (!isset($port[1]) || ((int) $port[1] >= 1024 && (int) $port[1] <= 65535))
    && str_ends_with($config['ENV_CANONICAL_HOST'] ?? '', '.test'), 'Refusing a non-test database or domain.');

// Even a regression that bypasses the protected hooks must never reach a mail transport.
final class RegistrationMailGuard {
    public static int $calls = 0;
    public static function sendMail(mixed ...$args): bool {
        self::$calls++;
        throw new LogicException('Unexpected mail transport.');
    }
}
checkRegistration(class_alias(RegistrationMailGuard::class, classes\helpers\ClassMail::class), 'Mail guard unavailable.');
chdir($root);
define('PROJECT_ROOT_DIR', $root);
define('EE_CLI_RUN', true);
define('ENV_CONFIRM_EMAIL', isset($options['active']) ? 0 : 1);
require $root . '/inc/bootstrap.php';
ee_bootstrap_runtime();
checkRegistration(ENV_DB_NAME === $database && ENV_DB_HOST === $host, 'Unexpected runtime database.');
$db = SafeMySQL::gi();
checkRegistration($db->getOne('SELECT DATABASE()') === $database, 'Wrong database connection.');
AuthService::ensureInfrastructure();

const REGISTRATION_PROFILE = ['privacy_policy_accepted' => 1, 'personal_data_consent_accepted' => 1];
const REGISTRATION_PASSWORD = 'Only-For-This-Test-43!';

final class RegistrationProbe extends AuthService {
    public int $mails = 0;
    public int $profiles = 0;
    public int $sessions = 0;
    public bool $mailAccepted = true;
    public bool $failSession = false;
    public bool $abortBeforeMail = false;
    public bool $insideTransaction = false;
    public string $token = '';

    private function observeTransaction(): void {
        if (SafeMySQL::gi()->getOne('SELECT @@session.in_transaction')) {
            $this->insideTransaction = true;
        }
    }

    protected function sendChallengeEmail(int $userId, string $purpose, string $token, ?string $provider = null): bool {
        $this->observeTransaction();
        if ($this->abortBeforeMail) {
            checkRegistration(!$this->insideTransaction, 'Mail attempted inside the transaction.');
            fwrite(STDOUT, json_encode(['interrupted' => true], JSON_THROW_ON_ERROR));
            exit;
        }
        $this->mails++;
        $this->token = $token;
        return $this->mailAccepted;
    }

    protected function startRegistrationSession(int $userId): void {
        $this->observeTransaction();
        $this->sessions++;
        if ($this->failSession) {
            throw new RuntimeException('Session fixture failure.');
        }
    }

    protected function sendProfileMessage(int $userId): void {
        $this->observeTransaction();
        $this->profiles++;
    }

    public function effects(): array {
        return [$this->mails, $this->profiles, $this->sessions];
    }
}

$auth = new RegistrationProbe();
if (isset($options['worker'])) {
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    $input = fgets(STDIN);
    if ($input === false) {
        exit(2);
    }
    [$email, $key, $context, $auth->failSession, $auth->abortBeforeMail] = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
    $result = $auth->registerLocalUser($email, REGISTRATION_PASSWORD, REGISTRATION_PROFILE, $key, 'local', $context);
    checkRegistration(!$auth->insideTransaction && !RegistrationMailGuard::$calls, 'Worker side effect escaped its boundary.');
    echo json_encode([
        'status' => $result['status'], 'has_id' => array_key_exists('user_id', $result),
        'session' => $result['session'], 'mail' => $result['mail'], 'replayed' => $result['replayed'],
        'mails' => $auth->mails,
        'profiles' => $auth->profiles, 'sessions' => $auth->sessions,
    ], JSON_THROW_ON_ERROR), "\n";
    exit;
}

// Each process opens its own connection before the parent releases the start barrier.
function raceRegistrations(string $root, string|array $email, array $keys, string $context, bool $active = false, bool $fail = false, bool $abort = false): array {
    $command = [PHP_BINARY, '-d', 'session.save_path=' . session_save_path(), __FILE__, '--test-root=' . $root, '--worker'];
    if ($active) {
        $command[] = '--active';
    }
    $workers = [];
    $results = [];
    try {
        foreach ($keys as $key) {
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, $root);
            checkRegistration(is_resource($process), 'Could not start worker.');
            $workers[] = [$process, $pipes[0], $pipes[1]];
        }
        foreach ($workers as [, , $out]) {
            checkRegistration(trim((string) fgets($out)) === 'ready', 'Worker failed to initialize.');
        }
        foreach ($workers as $i => [, $in]) {
            $line = json_encode([is_array($email) ? $email[$i] : $email, $keys[$i], $context, $fail, $abort], JSON_THROW_ON_ERROR) . "\n";
            checkRegistration(fwrite($in, $line) === strlen($line), 'Worker input failed.');
            fclose($in);
        }
        foreach ($workers as $i => [$process, , $out]) {
            $line = stream_get_contents($out);
            fclose($out);
            $status = proc_close($process);
            unset($workers[$i]);
            checkRegistration($status === 0, 'Registration worker failed.');
            $results[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        }
    } finally {
        foreach ($workers as [$process, $in, $out]) {
            if (is_resource($in)) {
                fclose($in);
            }
            fclose($out);
            proc_close($process);
        }
    }
    return $results;
}

function registrationCounts(): array {
    $counts = [];
    foreach ([Constants::USERS_TABLE, Constants::USERS_DATA_TABLE, Constants::USERS_AUTH_CREDENTIALS_TABLE,
        Constants::USERS_AUTH_CHALLENGES_TABLE, Constants::USERS_AUTH_SESSIONS_TABLE, Constants::USERS_MESSAGE_TABLE,
        Constants::USERS_NOTIFICATIONS_TABLE] as $table) {
        $counts[$table] = (int) SafeMySQL::gi()->getOne('SELECT COUNT(*) FROM ?n', $table);
    }
    return $counts;
}

$initial = registrationCounts();
$prefix = 'ee-reg-' . bin2hex(random_bytes(8));
$emails = [];
$hashes = [];
$context = bin2hex(random_bytes(32));
$emailFor = static function (string $suffix) use ($db, $prefix, &$emails): string {
    $email = $prefix . '-' . $suffix . '@example.test';
    checkRegistration(!$db->getOne('SELECT 1 FROM ?n WHERE email=?s', Constants::USERS_TABLE, $email), 'Fixture collision.');
    $emails[] = $email;
    return $email;
};
$issue = static function () use ($auth, $context, &$hashes): string {
    $key = $auth->issueRegistrationOperation('local', $context);
    checkRegistration((bool) preg_match('/\A[a-f0-9]{64}\z/', $key), 'Invalid registration operation key.');
    $hashes[] = hash('sha256', $key);
    return $key;
};
$register = static fn(string $email, string $key, string $password = REGISTRATION_PASSWORD): array =>
    $auth->registerLocalUser($email, $password, REGISTRATION_PROFILE, $key, 'local', $context);
$operation = static fn(string $key): array => $db->getRow(
    "SELECT *,TIMESTAMPDIFF(SECOND,created_at,expires_at) AS ttl FROM ?n WHERE purpose='registration_operation' AND token_hash=?s",
    Constants::USERS_AUTH_CHALLENGES_TABLE, hash('sha256', $key));
$age = static fn(int $id) => $db->query(
    "UPDATE ?n SET created_at=DATE_SUB(NOW(),INTERVAL 61 SECOND) WHERE user_id=?i AND purpose='activation'",
    Constants::USERS_AUTH_CHALLENGES_TABLE, $id);
$readUser = static fn(string $email) => $db->getRow('SELECT * FROM ?n WHERE email=?s', Constants::USERS_TABLE, $email);
$checkUser = static function (string $email, bool $pending) use ($db, $readUser): int {
    $user = $readUser($email);
    $id = (int) ($user['user_id'] ?? 0);
    checkRegistration($id > 0 && (int) $user['active'] === ($pending ? 1 : 2)
        && (int) $user['user_role'] === Constants::USER && (int) $user['subscribed'] === 0
        && (int) $user['privacy_policy_accepted'] === 1 && (int) $user['personal_data_consent_accepted'] === 1
        && $user['privacy_policy_accepted_at'] && $user['personal_data_consent_accepted_at']
        && (int) $user['personal_data_distribution_consent_accepted'] === 0, 'Account or consent mismatch.');
    $credentials = $db->getAll('SELECT password_hash FROM ?n WHERE user_id=?i', Constants::USERS_AUTH_CREDENTIALS_TABLE, $id);
    checkRegistration(count($credentials) === 1 && password_verify(REGISTRATION_PASSWORD, $credentials[0]['password_hash'])
        && $credentials[0]['password_hash'] === $user['pwd']
        && (int) $db->getOne('SELECT COUNT(*) FROM ?n WHERE user_id=?i', Constants::USERS_DATA_TABLE, $id) === 1
        && (int) $db->getOne("SELECT COUNT(*) FROM ?n WHERE user_id=?i AND purpose='activation'",
            Constants::USERS_AUTH_CHALLENGES_TABLE, $id) === (int) $pending, 'Credential, settings or activation mismatch.');
    return $id;
};

try {
    $email = $emailFor('race');
    $key = $issue();
    checkRegistration((int) $operation($key)['ttl'] === 1800, 'Operation TTL must be 30 minutes.');
    $race = raceRegistrations($root, $email, array_fill(0, 10, $key), $context);
    checkRegistration(array_unique(array_column($race, 'status')) === ['registered_pending_activation']
        && array_sum(array_column($race, 'has_id')) === 1 && array_sum(array_column($race, 'mails')) === 1
        && array_sum(array_column($race, 'profiles')) === 1 && array_sum(array_column($race, 'sessions')) === 0,
        'Concurrent retries did not produce exactly one account and one activation email.');
    foreach ($race as $reply) {
        checkRegistration($reply['replayed'] === !$reply['has_id'] && $reply['session'] === 'not_started'
            && in_array($reply['mail'], ['unknown', 'accepted'], true), 'Unsafe or misleading replay result.');
    }
    $checkUser($email, true);
    $before = $readUser($email);
    $replay = $register($email, $key, 'Changed-After-Commit-44!');
    checkRegistration($replay['status'] === 'registered_pending_activation' && !array_key_exists('user_id', $replay)
        && $replay['session'] === 'not_started' && $auth->effects() === [0, 0, 0] && $before === $readUser($email),
        'A retry changed a committed registration.');
    $checkUser($email, true);
    $receipt = $operation($key)['payload_json'];
    foreach ([$key, $context, $email, REGISTRATION_PASSWORD, $before['pwd']] as $private) {
        checkRegistration(!str_contains($receipt, $private), 'Operation stored private input in clear text.');
    }
    checkRegistration($auth->registerLocalUser($email, REGISTRATION_PASSWORD, REGISTRATION_PROFILE + ['name' => 'Changed'],
        $key, 'local', $context)['status'] === 'registration_conflict', 'Reused key accepted a different profile.');
    $other = $emailFor('conflict');
    checkRegistration($register($other, $key)['status'] === 'registration_conflict' && !$readUser($other),
        'Reused key accepted a different email.');

    $email = $emailFor('two-keys');
    $race = raceRegistrations($root, $email, [$issue(), $issue()], $context);
    $statuses = array_column($race, 'status');
    sort($statuses);
    checkRegistration($statuses === ['email_taken', 'registered_pending_activation']
        && array_sum(array_column($race, 'mails')) === 1 && array_sum(array_column($race, 'profiles')) === 1,
        'Two distinct keys did not resolve the unique email constraint.');
    $checkUser($email, true);

    $distinct = [$emailFor('first'), $emailFor('second')];
    $race = raceRegistrations($root, $distinct, [$issue(), $issue()], $context);
    checkRegistration(array_column($race, 'status') === ['registered_pending_activation', 'registered_pending_activation']
        && array_sum(array_column($race, 'mails')) === 2, 'Independent accounts blocked one another.');

    $email = $emailFor('invalid');
    $key = $issue();
    checkRegistration($auth->registerLocalUser($email, REGISTRATION_PASSWORD, REGISTRATION_PROFILE, $key, 'local',
        bin2hex(random_bytes(32)))['status'] === 'operation_invalid', 'Operation crossed browser contexts.');
    checkRegistration($auth->registerLocalUser($email, REGISTRATION_PASSWORD, REGISTRATION_PROFILE, $key, 'other',
        $context)['status'] === 'operation_invalid', 'Operation crossed channels.');
    checkRegistration($register($email, bin2hex(random_bytes(32)))['status'] === 'operation_invalid', 'Unissued key accepted.');
    checkRegistration($register($email, $key, '')['status'] === 'invalid_password', 'Empty password accepted.');
    checkRegistration($auth->registerLocalUser($email, REGISTRATION_PASSWORD, [], $key, 'local', $context)['status']
        === 'consent_required', 'Registration without required consent.');
    $db->query("UPDATE ?n SET expires_at=DATE_SUB(NOW(),INTERVAL 1 SECOND) WHERE purpose='registration_operation' AND token_hash=?s",
        Constants::USERS_AUTH_CHALLENGES_TABLE, hash('sha256', $key));
    checkRegistration($register($email, $key)['status'] === 'operation_invalid' && !$readUser($email), 'Expired key accepted.');

    $key = $issue();
    $db->query('START TRANSACTION');
    try {
        $db->query('SAVEPOINT outer_registration_test');
        $beforeNested = $auth->effects();
        checkRegistration($register($email, $key)['status'] === 'registration_failed'
            && $db->getOne('SELECT @@session.in_transaction') && !$readUser($email), 'Registration touched the caller transaction.');
        $db->query('ROLLBACK TO SAVEPOINT outer_registration_test');
        checkRegistration($beforeNested === $auth->effects(), 'Nested transaction emitted a side effect.');
    } finally {
        $db->query('ROLLBACK');
    }

    // Only this connection can fire a fault. The last case violates a real, unrelated UNIQUE index.
    $faults = [
        'users' => [Constants::USERS_TABLE, 'INSERT'],
        'settings' => [Constants::USERS_DATA_TABLE, 'INSERT'],
        'credential' => [Constants::USERS_AUTH_CREDENTIALS_TABLE, 'INSERT'],
        'activation' => [Constants::USERS_AUTH_CHALLENGES_TABLE, 'INSERT'],
        'operation' => [Constants::USERS_AUTH_CHALLENGES_TABLE, 'UPDATE'],
        'constraint' => [Constants::USERS_TABLE, 'INSERT'],
    ];
    foreach ($faults as $name => [$table, $event]) {
        $email = $emailFor($name);
        $key = $issue();
        $row = $operation($key);
        $counts = registrationCounts();
        $effects = $auth->effects();
        $trigger = 'ee_reg_' . bin2hex(random_bytes(8));
        $action = $name === 'constraint'
            ? $db->parse("INSERT INTO ?n (purpose,token_hash,expires_at) VALUES ('registration_operation',?s,NOW())",
                Constants::USERS_AUTH_CHALLENGES_TABLE, hash('sha256', $key))
            : "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Registration fixture'";
        $db->query("CREATE TRIGGER ?n AFTER $event ON ?n FOR EACH ROW BEGIN
            IF CONNECTION_ID()=?i THEN ?p; END IF; END", $trigger, $table, $db->getOne('SELECT CONNECTION_ID()'), $action);
        try {
            $failed = $register($email, $key);
        } finally {
            $db->query('DROP TRIGGER ?n', $trigger);
        }
        checkRegistration($failed['status'] === 'registration_failed' && $counts === registrationCounts()
            && !$readUser($email) && $row === $operation($key) && $effects === $auth->effects(),
            'Registration did not roll back cleanly at ' . $name);
        checkRegistration($register($email, $key)['status'] === 'registered_pending_activation',
            'Rolled-back key was not reusable at ' . $name);
    }

    // Terminate a separate PHP worker between COMMIT and the initial mail attempt.
    $email = $emailFor('interrupted');
    $key = $issue();
    $worker = raceRegistrations($root, $email, [$key], $context, abort: true);
    $effects = $auth->effects();
    $recovered = $register($email, $key);
    checkRegistration($worker === [['interrupted' => true]] && $recovered['account'] === 'created'
        && $recovered['mail'] === 'unknown' && $recovered['replayed'] && !isset($recovered['user_id'])
        && $recovered['next'] === 'resend_activation' && $effects === $auth->effects(),
        'An interrupted delivery was silently retried or misreported.');
    $checkUser($email, true);

    // Discard the first response after commit. A retry must not start another side effect.
    $email = $emailFor('lost-response');
    $key = $issue();
    $register($email, $key);
    $id = $checkUser($email, true);
    $effects = $auth->effects();
    $token = $auth->token;
    $again = $register($email, $key);
    checkRegistration($again['status'] === 'registered_pending_activation' && !array_key_exists('user_id', $again)
        && $again['session'] === 'not_started' && $effects === $auth->effects(), 'Lost response caused another registration.');
    $auth->requestActivationResend($email);
    checkRegistration($effects === $auth->effects(), 'Resend bypassed cooldown.');
    $age($id);
    $auth->requestActivationResend($email);
    $newToken = $auth->token;
    checkRegistration($auth->mails === $effects[0] + 1 && $newToken !== $token
        && $auth->activateByToken($token)['status'] === 'challenge_invalid'
        && $auth->activateByToken($newToken)['status'] === 'activation_completed'
        && $auth->activateByToken($newToken)['status'] === 'challenge_invalid'
        && (int) $readUser($email)['active'] === 2, 'Activation was not single-use after resend.');
    $age($id);
    $auth->requestActivationResend($email);
    $auth->requestActivationResend($other);
    checkRegistration($auth->mails === $effects[0] + 1, 'Active or unknown account received a resend.');

    foreach (['blocked' => ['active' => 3], 'deleted' => ['deleted' => 1]] as $name => $patch) {
        $email = $emailFor($name);
        $registered = $register($email, $issue());
        $id = (int) $registered['user_id'];
        $token = $auth->token;
        $db->query('UPDATE ?n SET ?u WHERE user_id=?i', Constants::USERS_TABLE, $patch, $id);
        $age($id);
        $effects = $auth->effects();
        $auth->requestActivationResend($email);
        checkRegistration($effects === $auth->effects() && $auth->activateByToken($token)['status'] === 'challenge_invalid'
            && (int) $readUser($email)['active'] !== 2, 'Activation allowed for ' . $name . ' account.');
    }

    $auth->mailAccepted = false;
    $email = $emailFor('mail-failure');
    $key = $issue();
    checkRegistration($register($email, $key)['status'] === 'registered_activation_mail_failed', 'Mail failure was lost.');
    $id = $checkUser($email, true);
    $effects = $auth->effects();
    $again = $register($email, $key);
    checkRegistration($again['replayed'] && $again['mail'] === 'failed' && !array_key_exists('user_id', $again)
        && $again['session'] === 'not_started' && $effects === $auth->effects(), 'Replay after mail failure changed the outcome.');
    $auth->mailAccepted = true;
    $age($id);
    $auth->requestActivationResend($email);
    checkRegistration($auth->mails === $effects[0] + 1 && $register($email, $key)['mail'] === 'accepted',
        'Could not retry delivery after mail failure.');
    $workingToken = $auth->token;
    $age($id);
    $auth->mailAccepted = false;
    checkRegistration(!$auth->requestActivationResend($email)
        && $auth->activateByToken($auth->token)['status'] === 'challenge_invalid'
        && $auth->activateByToken($workingToken)['status'] === 'activation_completed',
        'A failed resend retired the last delivered link or left the failed token active.');
    $auth->mailAccepted = true;

    foreach ([false, true] as $fail) {
        $email = $emailFor($fail ? 'session-failure' : 'active');
        $key = $issue();
        $first = raceRegistrations($root, $email, [$key], $context, true, $fail)[0];
        $again = raceRegistrations($root, $email, [$key], $context, true)[0];
        checkRegistration($first['status'] === ($fail ? 'registered_session_failed' : 'registered_active')
            && $first['session'] === ($fail ? 'failed' : 'established') && !$first['replayed'] && $again['replayed']
            && $first['sessions'] === 1 && $first['mails'] === 0 && $again['status'] === 'registered_active'
            && !$again['has_id'] && $again['session'] === 'not_started' && $again['sessions'] === 0
            && $again['profiles'] === 0 && $again['mails'] === 0, 'Session failure or active replay mismatch.');
        $checkUser($email, false);
    }

    $email = $emailFor('server-api');
    $response = $auth->registerLocalUser($email, REGISTRATION_PASSWORD, REGISTRATION_PROFILE + ['user_role' => Constants::ADMIN]);
    checkRegistration($response['status'] === 'registered_pending_activation' && !$response['replayed'],
        'The existing three-argument server API failed.');
    $checkUser($email, true);

    $email = $emailFor('legacy');
    $legacy = password_hash(REGISTRATION_PASSWORD, PASSWORD_DEFAULT);
    $db->query('INSERT INTO ?n SET ?u', Constants::USERS_TABLE,
        ['name' => 'Fixture', 'email' => $email, 'pwd' => $legacy, 'comment' => '', 'user_role' => Constants::USER, 'active' => 2]);
    $id = (int) $db->insertId();
    checkRegistration($register($email, $issue(), 'Different-Password!')['status'] === 'email_taken'
        && $readUser($email)['pwd'] === $legacy, 'Legacy password was replaced.');
    $auth->getPublicRegistrationStateByEmail($email);
    checkRegistration($db->getOne("SELECT password_hash FROM ?n WHERE user_id=?i AND credential_type='password'",
        Constants::USERS_AUTH_CREDENTIALS_TABLE, $id) === $legacy, 'Legacy password fallback was lost.');

    $operator = new Users(0);
    $email = $emailFor('legacy-no-consents');
    checkRegistration(!$operator->registrationUsers($email, REGISTRATION_PASSWORD)
        && $operator->lastAuthResult['status'] === 'consent_required' && !$readUser($email),
        'Legacy registration invented consent.');
    $operator->data['user_role'] = Constants::ADMIN;
    $email = $emailFor('admin-created');
    $id = $operator->registrationNewUser(['email' => $email, 'pwd' => REGISTRATION_PASSWORD, 'user_role' => Constants::USER]);
    checkRegistration($id > 0 && (int) $readUser($email)['user_id'] === $id
        && password_verify(REGISTRATION_PASSWORD, $readUser($email)['pwd']), 'Administrative creation regressed.');
    checkRegistration(!$auth->insideTransaction && !RegistrationMailGuard::$calls, 'Side effect before commit or real transport.');
    require __DIR__ . '/registration-http.php';
} finally {
    if ($db->getOne('SELECT @@session.in_transaction')) {
        $db->query('ROLLBACK');
    }
    if ($hashes) {
        $db->query("DELETE FROM ?n WHERE purpose='registration_operation' AND token_hash IN (?a)",
            Constants::USERS_AUTH_CHALLENGES_TABLE, $hashes);
    }
    if ($emails) {
        $db->query('DELETE FROM ?n WHERE email IN (?a)', Constants::USERS_TABLE, $emails);
    }
    $remaining = 0;
    foreach (registrationCounts() as $table => $count) {
        $remaining += abs($count - $initial[$table]);
    }
    echo "registration cleanup rows=$remaining\n";
    checkRegistration($remaining === 0, 'Unexpected row count after cleanup.');
}
echo "registration OK\n";
