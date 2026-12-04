<?php
// @ee-align 257 | @ee-flow 11>3>8
if (!defined('ENV_SITE')) {
    http_response_code(404);
    exit;
}
$e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$t = static fn(string $key): string => $e($lang[$key] ?? '');
$nameInvalid = $account['error'] === 'sys.account_name_invalid';
$plainText = static fn(string $value): string => trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
?>
<header class="bg-body border-bottom">
    <nav class="container py-3 d-flex align-items-center justify-content-between gap-3" aria-label="<?= $t('sys.account_workspace') ?>">
        <a class="fw-semibold link-body-emphasis text-decoration-none text-break" href="/"><?= $e(ENV_SITE_NAME) ?></a>
        <a class="btn btn-outline-secondary flex-shrink-0" href="/logout"><?= $t('sys.manager_logout') ?></a>
    </nav>
</header>
<main class="container py-4 py-lg-5">
    <h1 class="h2 mb-4"><?= $t('sys.account_workspace') ?></h1>
    <?php if ($account['notice'] !== ''): ?>
        <p class="alert alert-success" role="status"><?= $t($account['notice']) ?></p>
    <?php endif; ?>
    <?php if ($account['error'] !== '' && !$nameInvalid): ?>
        <p class="alert alert-danger" role="alert"><?= $t($account['error']) ?></p>
    <?php endif; ?>
    <div class="row g-4">
        <div class="col-lg-7">
            <section class="card mb-4" aria-labelledby="account-profile">
                <div class="card-body p-4">
                    <h2 class="h5 mb-3" id="account-profile"><?= $t('sys.account_profile') ?></h2>
                    <p class="text-break"><strong><?= $t('sys.account_email') ?></strong> <?= $e($account['email']) ?></p>
                    <form method="post" action="/user/profile" aria-labelledby="account-profile">
                        <input type="hidden" name="csrf" value="<?= $e($account['profile_csrf']) ?>">
                        <div class="mb-3">
                            <label class="form-label" for="account-name"><?= $t('sys.account_name') ?></label>
                            <input class="form-control<?= $nameInvalid ? ' is-invalid' : '' ?>" id="account-name"
                                   name="name" autocomplete="name" maxlength="255" required value="<?= $e($account['name']) ?>"
                                   <?php if ($nameInvalid): ?>aria-invalid="true" aria-describedby="account-name-error" autofocus<?php endif; ?>>
                            <?php if ($nameInvalid): ?>
                                <span class="invalid-feedback" id="account-name-error" role="alert"><?= $t('sys.account_name_invalid') ?></span>
                            <?php endif; ?>
                        </div>
                        <button class="btn btn-primary" type="submit"><?= $t('sys.save') ?></button>
                    </form>
                </div>
            </section>
            <section class="card" aria-labelledby="account-security">
                <div class="card-body p-4">
                    <h2 class="h5 mb-3" id="account-security"><?= $t('sys.account_access') ?></h2>
                    <?php if ($account['providers']): ?>
                        <p><?= $e(implode(', ', $account['providers'])) ?></p>
                    <?php else: ?>
                        <p class="text-body-secondary"><?= $t('sys.account_no_providers') ?></p>
                    <?php endif; ?>
                    <form method="post" action="/user/password" aria-labelledby="account-security">
                        <input type="hidden" name="csrf" value="<?= $e($account['password_csrf']) ?>">
                        <button class="btn btn-outline-primary" type="submit"><?= $t('sys.account_send_password_link') ?></button>
                    </form>
                </div>
            </section>
        </div>
        <div class="col-lg-5">
            <?php foreach ([
                'messages' => ['sys.account_messages', 'sys.account_no_messages'],
                'notifications' => ['sys.manager_notifications', 'sys.manager_no_notifications'],
            ] as $part => [$heading, $empty]): ?>
                <section class="card mb-4" aria-labelledby="account-<?= $e($part) ?>">
                    <div class="card-body p-4">
                        <h2 class="h5" id="account-<?= $e($part) ?>"><?= $t($heading) ?></h2>
                        <?php if ($account[$part] === []): ?>
                            <p class="mb-0 text-body-secondary"><?= $t($empty) ?></p>
                        <?php else: ?>
                            <ul class="list-group list-group-flush">
                                <?php foreach ($account[$part] as $entry): ?>
                                    <li class="list-group-item px-0 text-break"><?= $e($plainText((string) $entry)) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
    </div>
</main>
