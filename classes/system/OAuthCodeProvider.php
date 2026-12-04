<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent exchange short-lived codes with fixed providers

namespace classes\system;

use classes\plugins\HTTPRequester;

abstract class OAuthCodeProvider implements AuthProviderInterface {

    protected const KEY = '';
    protected const AUTHORIZE_URL = '';
    protected const TOKEN_URL = '';
    protected const PROFILE_URL = '';
    protected const SCOPE = '';

    public function getProviderKey(): string {
        return static::KEY;
    }

    public function isConfigured(): bool {
        return $this->config('client_id') !== '' && (static::KEY === 'vk' || $this->config('client_secret') !== '');
    }

    protected function config(string $field): string {
        return AuthProviderRegistry::config(static::KEY, $field);
    }

    public function startAuth(array $context = []): string {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('Sign-in provider is not configured.');
        }
        $params = [
            'client_id' => $this->config('client_id'),
            'redirect_uri' => AuthProviderRegistry::callbackUrl(static::KEY),
            'response_type' => 'code',
            'scope' => static::SCOPE,
            'state' => self::field($context, 'state'),
        ];
        $verifier = self::field($context, 'code_verifier');
        if ($verifier !== '') {
            $params['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            $params['code_challenge_method'] = static::KEY === 'vk' ? 's256' : 'S256';
        } elseif (static::KEY !== 'google') {
            throw new \InvalidArgumentException('PKCE verifier is required.');
        }

        return static::AUTHORIZE_URL . '?' . http_build_query($params + $this->authorizeOptions(), '', '&', PHP_QUERY_RFC3986);
    }

    protected function authorizeOptions(): array {
        return [];
    }

    public function handleCallback(array $params = []): array {
        $code = self::field($params, 'code');
        if ($code === '' || !empty($params['error'])) {
            throw new \InvalidArgumentException('Authorization was not completed.');
        }
        $body = [
            'grant_type' => 'authorization_code',
            'client_id' => $this->config('client_id'),
            'redirect_uri' => AuthProviderRegistry::callbackUrl(static::KEY),
            'code' => $code,
        ];
        $verifier = self::field($params, 'code_verifier');
        if ($verifier !== '') {
            $body['code_verifier'] = $verifier;
        } elseif (static::KEY !== 'google') {
            throw new \InvalidArgumentException('PKCE verifier is required.');
        }
        if (static::KEY !== 'vk') {
            $body['client_secret'] = $this->config('client_secret');
        }
        $tokens = self::post(static::TOKEN_URL, $body + $this->tokenOptions($params));
        $this->checkTokenResponse($tokens, $params);
        $accessToken = self::field($tokens, 'access_token');
        if ($accessToken === '' || preg_match('/[\x00-\x20\x7f]/', $accessToken)) {
            throw new \RuntimeException('Provider returned an invalid token.');
        }
        return $this->normalizeIdentity($this->fetchProfile($accessToken));
    }

    protected function tokenOptions(array $params): array {
        return [];
    }

    protected function checkTokenResponse(array $tokens, array $params): void {
    }

    protected static function post(string $url, array $data): array {
        $response = HTTPRequester::HTTPPost($url, $data, false, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json']);
        return self::decode($response);
    }

    public function fetchProfile(string $accessToken): array {
        if ($accessToken === '' || preg_match('/[\x00-\x20\x7f]/', $accessToken)) {
            throw new \InvalidArgumentException('Invalid provider access token.');
        }
        $scheme = static::KEY === 'yandex' ? 'OAuth' : 'Bearer';
        return self::decode(HTTPRequester::HTTPRequest(static::PROFILE_URL, 'GET', '', [
            'Authorization: ' . $scheme . ' ' . $accessToken,
            'Accept: application/json',
        ]));
    }

    protected static function decode(string $response): array {
        $data = json_decode($response, true);
        if (!is_array($data) || isset($data['error'])) {
            throw new \RuntimeException('Provider request failed.');
        }
        return $data;
    }

    protected static function field(array $data, string $key): string {
        $value = $data[$key] ?? null;
        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    protected function identity(string $subject, string $email, bool $verified, string $name, string $avatar = ''): array {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            $email = '';
        }
        return [
            'provider' => static::KEY,
            'provider_user_id' => $subject,
            'provider_email' => $email,
            'provider_email_verified' => $email !== '' && $verified ? 1 : 0,
            'name' => $name !== '' ? $name : $email,
            'avatar' => $avatar,
        ];
    }
}
