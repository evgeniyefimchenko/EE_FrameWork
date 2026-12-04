<?php

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent exercise each external provider without live credentials
namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }
}

namespace classes\system {
    final class SysClass {
        public static array $options = [];
        public static function getOption(string $key): mixed {
            return self::$options[$key] ?? false;
        }
        public static function setOption(string $key, string $value): bool {
            self::$options[$key] = $value;
            return true;
        }
    }
    final class IntegrationSecretStore {
        public static array $records = [];
        public static function read(string $key): array {
            return self::$records[$key] ?? [];
        }
        public static function write(string $key, array $data): void {
            self::$records[$key] = $data;
        }
    }
}

namespace classes\plugins {
    final class HTTPRequester {
        public static array $calls = [];
        public static array $replies = [];
        public static function HTTPPost(string $url, array $params, bool $json, array $headers): string {
            return self::HTTPRequest($url, 'POST', $params, $headers);
        }
        public static function HTTPRequest(string $url, string $method, mixed $params, array $headers): string {
            self::$calls[] = [$url, $method, $params, $headers];
            if (self::$replies === []) {
                throw new \LogicException('Unexpected provider request.');
            }
            return json_encode(array_shift(self::$replies), JSON_THROW_ON_ERROR);
        }
    }
}

namespace {
    use classes\plugins\HTTPRequester;
    use classes\system\AuthProviderRegistry;

    foreach (['AuthProviderInterface', 'AuthProviderRegistry', 'OAuthCodeProvider', 'GoogleAuthProvider', 'VkAuthProvider', 'YandexAuthProvider'] as $class) {
        require dirname(__DIR__) . '/classes/system/' . $class . '.php';
    }

    function checkProvider(bool $ok, string $message): void {
        if (!$ok) {
            throw new \RuntimeException($message);
        }
    }

    define('ENV_URL_SITE', 'https://example.test');
    define('ENV_AUTH_GOOGLE_CLIENT_ID', 'legacy-client');
    define('ENV_AUTH_GOOGLE_CLIENT_SECRET', 'fixture-secret');
    checkProvider(AuthProviderRegistry::active('google') !== null, 'Legacy Google login should be enabled.');
    checkProvider(AuthProviderRegistry::active('vk') === null, 'Unconfigured VK should be hidden.');
    AuthProviderRegistry::setEnabled('google', false);
    checkProvider(AuthProviderRegistry::active('google') === null, 'Explicit Google disable lost to legacy config.');

    $state = str_repeat('a', 64);
    $verifier = str_repeat('v', 64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $profiles = [
        'google' => ['sub' => '42', 'email' => 'login@example.test', 'email_verified' => true],
        'vk' => ['user' => ['user_id' => 42, 'first_name' => 'Ada']],
        'yandex' => ['id' => '42', 'client_id' => 'test-yandex', 'default_email' => 'login@example.test'],
    ];
    $hosts = ['google' => 'accounts.google.com', 'vk' => 'id.vk.ru', 'yandex' => 'oauth.yandex.ru'];
    foreach ($profiles as $key => $profile) {
        AuthProviderRegistry::saveCredentials($key, 'test-' . $key, $key === 'vk' ? '' : 'fixture-secret');
        checkProvider(AuthProviderRegistry::setEnabled($key, true), 'Could not enable configured provider.');
        $adapter = AuthProviderRegistry::active($key);
        $url = $adapter->startAuth(['state' => $state, 'code_verifier' => $verifier]);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        checkProvider(parse_url($url, PHP_URL_HOST) === $hosts[$key] && $params['state'] === $state
            && $params['client_id'] === 'test-' . $key && $params['redirect_uri'] === ENV_URL_SITE . '/auth/' . $key . '/callback'
            && $params['code_challenge'] === $challenge && strtoupper($params['code_challenge_method']) === 'S256'
            && !isset($params['code_verifier']) && !isset($params['access_type']), 'Invalid authorization request for ' . $key);
        HTTPRequester::$calls = [];
        HTTPRequester::$replies = [['state' => $state, 'access_token' => 'fixture-only'], $profile];
        $identity = $adapter->handleCallback(['code' => 'code', 'state' => $state, 'code_verifier' => $verifier, 'device_id' => 'device']);
        [$exchange, $lookup] = HTTPRequester::$calls;
        checkProvider($exchange[1] === 'POST' && $exchange[2]['code_verifier'] === $verifier, 'Invalid code exchange.');
        checkProvider($identity['provider_user_id'] === '42' && $identity['provider'] === $key
            && array_keys($identity) === ['provider', 'provider_user_id', 'provider_email', 'provider_email_verified', 'name', 'avatar'],
            'Invalid normalized identity.');
        if ($key === 'vk') {
            checkProvider($exchange[2]['device_id'] === 'device' && $exchange[2]['state'] === $state
                && !isset($exchange[2]['client_secret']) && $lookup[2]['access_token'] === 'fixture-only'
                && $identity['provider_email'] === '', 'Invalid VK ID flow.');
        } else {
            $scheme = $key === 'yandex' ? 'OAuth' : 'Bearer';
            checkProvider(in_array('Authorization: ' . $scheme . ' fixture-only', $lookup[3], true)
                && $identity['provider_email_verified'] === ($key === 'google' ? 1 : 0), 'Invalid profile verification.');
        }
    }
    $vk = AuthProviderRegistry::active('vk');
    HTTPRequester::$replies = [['access_token' => 'fixture-only', 'state' => 'different']];
    try {
        $vk->handleCallback(['code' => 'code', 'state' => $state, 'device_id' => 'device', 'code_verifier' => $verifier]);
        throw new \LogicException('Accepted VK ID response with mismatched state.');
    } catch (\RuntimeException $error) {
        checkProvider($error->getMessage() === 'VK ID state mismatch.', 'Unexpected VK failure.');
    }
    try {
        $vk->handleCallback(['code' => 'code', 'state' => $state, 'code_verifier' => $verifier]);
        throw new \LogicException('Accepted VK callback without a device.');
    } catch (\InvalidArgumentException $error) {
        checkProvider($error->getMessage() === 'VK ID callback is incomplete.', 'Unexpected VK validation.');
    }
    try {
        AuthProviderRegistry::active('yandex')->normalizeIdentity(['id' => '42', 'client_id' => 'wrong']);
        throw new \LogicException('Accepted profile from an unrelated Yandex application.');
    } catch (\RuntimeException $error) {
        checkProvider($error->getMessage() === 'Yandex ID application mismatch.', 'Unexpected Yandex failure.');
    }
    echo "auth-providers OK\n";
}
