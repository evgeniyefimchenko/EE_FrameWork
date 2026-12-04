<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent normalize verified Google identity claims

namespace classes\system;

class GoogleAuthProvider extends OAuthCodeProvider {

    protected const KEY = 'google';
    protected const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    protected const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    protected const PROFILE_URL = 'https://openidconnect.googleapis.com/v1/userinfo';
    protected const SCOPE = 'openid email profile';

    protected function authorizeOptions(): array {
        return ['prompt' => 'select_account'];
    }

    public function normalizeIdentity(array $profile): array {
        return $this->identity(self::field($profile, 'sub'), self::field($profile, 'email'),
            ($profile['email_verified'] ?? false) === true, self::field($profile, 'name'), self::field($profile, 'picture'));
    }
}
