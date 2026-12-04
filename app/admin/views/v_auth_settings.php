<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent configure sign-in without revealing credentials
use classes\system\CsrfService;

if (!defined('ENV_SITE')) exit;
$text = static fn(string $ru, string $en): string => $auth_settings_en ? $en : $ru;
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$action = '/admin/auth_settings';
?>
<section class="container-fluid py-3">
    <h1 class="h3"><?= $text('Способы входа', 'Sign-in methods') ?></h1>
    <?php if ($auth_settings_error !== '') { ?>
        <p class="alert alert-danger" role="alert"><?= $escape($auth_settings_error) ?></p>
    <?php } elseif (($_GET['saved'] ?? '') === '1') { ?>
        <p class="alert alert-success" role="status"><?= $text('Настройки сохранены.', 'Settings saved.') ?></p>
    <?php } ?>
    <?php if (!$auth_secret_store_available) { ?>
        <p class="alert alert-warning"><?= $text('Для ввода реквизитов включите OpenSSL и задайте ENV_SECRET_KEY от 32 символов. Можно использовать реквизиты из закрытой конфигурации сервера.', 'Enable OpenSSL and set ENV_SECRET_KEY to at least 32 characters to edit credentials here. Server configuration credentials can also be used.') ?></p>
    <?php } ?>
    <?php foreach ($auth_rows as $provider => $row) { ?>
        <form class="card card-body mb-3" method="post" action="<?= $action ?>" aria-labelledby="provider-<?= $provider ?>">
            <h2 class="h5" id="provider-<?= $provider ?>"><?= $escape($row['name']) ?></h2>
            <input type="hidden" name="csrf" value="<?= CsrfService::tokenForUrl($action) ?>">
            <input type="hidden" name="provider" value="<?= $provider ?>">
            <p class="small"><?= $text('Адрес возврата для кабинета провайдера', 'Redirect URI to register with the provider') ?> <code><?= $escape($row['callback']) ?></code></p>
            <label class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="enabled" value="1" <?= $row['enabled'] && $row['ready'] ? 'checked' : '' ?>>
                <?= $text('Разрешить вход', 'Enable sign-in') ?>
            </label>
            <?php if ($auth_secret_store_available) { ?>
                <div class="mb-2">
                    <label class="form-label" for="client-<?= $provider ?>">Client ID</label>
                    <input class="form-control" id="client-<?= $provider ?>" name="client_id" autocomplete="off" maxlength="512" value="<?= $escape($row['id']) ?>">
                </div>
                <?php if ($provider !== 'vk') { ?>
                    <div class="mb-2">
                        <label class="form-label" for="secret-<?= $provider ?>"><?= $text('Новый секрет приложения', 'New client secret') ?></label>
                        <input class="form-control" type="password" id="secret-<?= $provider ?>" name="client_secret" autocomplete="new-password" maxlength="4096" aria-describedby="hint-<?= $provider ?>">
                        <small class="form-text" id="hint-<?= $provider ?>"><?= $text('Оставьте пустым, чтобы сохранить текущий секрет. При смене Client ID введите новый секрет.', 'Leave blank to keep the current secret. Enter a new secret when changing the client ID.') ?></small>
                    </div>
                <?php } ?>
            <?php } ?>
            <div><button class="btn btn-primary" type="submit"><?= $text('Сохранить', 'Save') ?></button></div>
        </form>
    <?php } ?>
</section>
