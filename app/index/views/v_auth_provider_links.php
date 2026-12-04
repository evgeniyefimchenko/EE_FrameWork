<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent expose only active external sign-in methods
use classes\system\AuthProviderRegistry;

if (!defined('ENV_SITE')) exit;
foreach (AuthProviderRegistry::NAMES as $provider => $name) {
    if (!AuthProviderRegistry::active($provider)) {
        continue;
    }
    $en = ee_get_current_lang_code() === 'EN';
    $label = $en ? 'Continue with ' . ($provider === 'yandex' ? 'Yandex ID' : $name) : 'Продолжить через ' . $name;
    ?>
    <div class="mt-3">
        <a class="btn btn-outline-dark w-100" href="/auth/<?= $provider ?>/start"><?= htmlspecialchars($label, ENT_QUOTES) ?></a>
    </div>
<?php } ?>
