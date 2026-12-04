<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent verify the Yandex application and user

namespace classes\system;

final class YandexAuthProvider extends OAuthCodeProvider {

    protected const KEY = 'yandex';
    protected const AUTHORIZE_URL = 'https://oauth.yandex.ru/authorize';
    protected const TOKEN_URL = 'https://oauth.yandex.ru/token';
    protected const PROFILE_URL = 'https://login.yandex.ru/info?format=json';
    protected const SCOPE = 'login:info';

    protected function authorizeOptions(): array {
        return ['optional_scope' => 'login:email'];
    }

    public function normalizeIdentity(array $profile): array {
        if (!hash_equals($this->config('client_id'), self::field($profile, 'client_id'))) {
            throw new \RuntimeException('Yandex ID application mismatch.');
        }
        return $this->identity(self::field($profile, 'id'), self::field($profile, 'default_email'), false, self::field($profile, 'display_name'));
    }
}
