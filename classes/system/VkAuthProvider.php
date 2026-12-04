<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent bind VK ID login to its device and state

namespace classes\system;

final class VkAuthProvider extends OAuthCodeProvider {

    protected const KEY = 'vk';
    protected const AUTHORIZE_URL = 'https://id.vk.ru/authorize';
    protected const TOKEN_URL = 'https://id.vk.ru/oauth2/auth';
    protected const PROFILE_URL = 'https://id.vk.ru/oauth2/user_info';
    protected const SCOPE = 'email';

    protected function tokenOptions(array $params): array {
        $device = self::field($params, 'device_id');
        $state = self::field($params, 'state');
        if ($device === '' || $state === '') {
            throw new \InvalidArgumentException('VK ID callback is incomplete.');
        }
        return ['device_id' => $device, 'state' => $state];
    }

    protected function checkTokenResponse(array $tokens, array $params): void {
        if (!hash_equals(self::field($params, 'state'), self::field($tokens, 'state'))) {
            throw new \RuntimeException('VK ID state mismatch.');
        }
    }

    public function fetchProfile(string $accessToken): array {
        $response = self::post(self::PROFILE_URL . '?' . http_build_query(['client_id' => $this->config('client_id')]), ['access_token' => $accessToken]);
        if (!is_array($response['user'] ?? null)) {
            throw new \RuntimeException('VK ID profile is missing.');
        }
        return $response['user'];
    }

    public function normalizeIdentity(array $profile): array {
        return $this->identity(self::field($profile, 'user_id'), self::field($profile, 'email'), false,
            trim(self::field($profile, 'first_name') . ' ' . self::field($profile, 'last_name')), self::field($profile, 'avatar'));
    }
}
