<?php

// @ee-align 257 | @ee-flow 11>3>8 | @ee-finance 9112
if (!defined('ENV_SITE')) {
    http_response_code(404);
    exit;
}
$e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$t = static fn(string $key): string => $e($lang[$key] ?? $key);
$names = ['yookassa' => 'ЮKassa', 'tbank' => 'Т-Банк'];
$credentials = ['yookassa' => ['shop_id', 'secret_key'], 'tbank' => ['terminal_key', 'password']];
$csrf = $e(\classes\system\CsrfService::tokenForUrl('/admin/payments'));
$filterOptions = [
    'provider' => $names,
    'status' => array_combine(['creating', 'pending', 'succeeded', 'canceled'], array_map(
        static fn(string $status): string => $lang['sys.payments_state_' . $status], ['creating', 'pending', 'succeeded', 'canceled']
    )),
    'mode' => ['test' => $lang['sys.payments_mode_test'], 'live' => $lang['sys.payments_mode_live']],
];
$pageUrl = static fn(int $number): string => '/admin/payments?' . http_build_query($filters + ['page' => $number]);
?>
<main class="container-fluid py-4">
    <h1 class="h3 mb-3"><?= $t('sys.payments_title') ?></h1>
    <?php if ($notice !== []): ?>
        <p class="alert <?= $notice['ok'] ? 'alert-success' : 'alert-warning' ?>" role="status"><?= $t($notice['key']) ?></p>
    <?php endif; ?>
    <?php if ($providers !== []): ?>
        <details class="card mb-4">
            <summary class="card-header fw-semibold"><?= $t('sys.payments_gateways') ?></summary>
            <div class="card-body">
                <p><?= $t('sys.payments_webhook_hint') ?></p>
                <?php if (!$secretStorageAvailable): ?>
                    <p class="alert alert-warning"><?= $t('sys.payments_storage_unavailable') ?></p>
                <?php endif; ?>
                <div class="row g-3">
                    <?php foreach ($providers as $provider => $config): ?>
                        <?php if (!isset($credentials[$provider])) { continue; } ?>
                        <section class="col-xl-6" aria-labelledby="gateway-<?= $e($provider) ?>">
                            <div class="border rounded-3 p-3 h-100">
                                <h2 class="h5" id="gateway-<?= $e($provider) ?>"><?= $e($names[$provider]) ?></h2>
                                <p class="mb-1">
                                    <span class="badge text-bg-secondary"><?= $t('sys.payments_mode_' . $config['mode']) ?></span>
                                    <span class="badge <?= $config['configured'] ? 'text-bg-success' : 'text-bg-warning' ?>">
                                        <?= $t($config['configured'] ? 'sys.payments_configured' : 'sys.payments_not_configured') ?>
                                    </span>
                                </p>
                                <p class="small text-body-secondary mb-2"><code><?= $e(rtrim(ENV_URL_SITE, '/') . '/payments/notify/' . $provider) ?></code></p>
                                <dl class="small mb-3">
                                    <dt><?= $t('sys.payments_last_verified') ?></dt>
                                    <dd><?= $e($config['last_verified_at'] ?? $lang['sys.payments_waiting']) ?></dd>
                                    <dt><?= $t('sys.payments_last_notification') ?></dt>
                                    <dd><?= $e($config['last_notification_at'] ?? $lang['sys.payments_waiting']) ?></dd>
                                </dl>
                                <form method="post" action="/admin/payments" aria-labelledby="gateway-<?= $e($provider) ?>">
                                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                    <input type="hidden" name="provider" value="<?= $e($provider) ?>">
                                    <label class="form-label" for="mode-<?= $e($provider) ?>"><?= $t('sys.payments_mode') ?></label>
                                    <select class="form-select mb-3" id="mode-<?= $e($provider) ?>" name="mode">
                                        <?php foreach ($filterOptions['mode'] as $mode => $label): ?>
                                            <option value="<?= $e($mode) ?>" <?= $mode === $config['mode'] ? 'selected' : '' ?>><?= $e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if ($secretStorageAvailable): ?>
                                        <p class="form-text" id="credentials-<?= $e($provider) ?>"><?= $t('sys.payments_keep_credentials') ?></p>
                                        <?php foreach ($credentials[$provider] as $index => $field): ?>
                                            <div class="mb-3">
                                                <label class="form-label" for="payment-<?= $e($field) ?>"><?= $e($field) ?></label>
                                                <input class="form-control" id="payment-<?= $e($field) ?>" name="<?= $e($field) ?>"
                                                       type="<?= $index === 0 ? 'text' : 'password' ?>" maxlength="<?= $index === 0 ? 200 : 500 ?>"
                                                       autocomplete="<?= $index === 0 ? 'off' : 'new-password' ?>" spellcheck="false"
                                                       aria-describedby="credentials-<?= $e($provider) ?>">
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    <div class="form-check mb-3">
                                        <input class="form-check-input" id="enabled-<?= $e($provider) ?>" type="checkbox" name="enabled" value="1" <?= $config['enabled'] ? 'checked' : '' ?>>
                                        <label class="form-check-label" for="enabled-<?= $e($provider) ?>"><?= $t('sys.payments_enable') ?></label>
                                    </div>
                                    <button class="btn btn-primary" type="submit" name="action" value="save"><?= $t('sys.save') ?></button>
                                </form>
                                <?php if ($config['configured'] && !empty($config['supports_probe'])): ?>
                                    <form method="post" action="/admin/payments" class="mt-2">
                                        <input type="hidden" name="csrf" value="<?= $csrf ?>">
                                        <input type="hidden" name="provider" value="<?= $e($provider) ?>">
                                        <button class="btn btn-outline-secondary" type="submit" name="action" value="probe"><?= $t('sys.payments_probe') ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </section>
                    <?php endforeach; ?>
                </div>
            </div>
        </details>
    <?php endif; ?>
    <section class="card" aria-labelledby="payment-journal">
        <div class="card-body">
            <h2 class="h5" id="payment-journal"><?= $t('sys.payments_journal') ?></h2>
            <search>
                <form method="get" action="/admin/payments" class="row g-2 align-items-end mb-3">
                    <div class="col-sm">
                        <label class="form-label" for="journal-id"><?= $t('sys.payments_id') ?></label>
                        <input class="form-control" id="journal-id" name="id" inputmode="numeric" pattern="[0-9]+" value="<?= $e($filters['id'] ?? '') ?>">
                    </div>
                    <?php foreach ($filterOptions as $field => $options): ?>
                        <div class="col-sm">
                            <label class="form-label" for="journal-<?= $e($field) ?>"><?= $t('sys.payments_' . $field) ?></label>
                            <select class="form-select" id="journal-<?= $e($field) ?>" name="<?= $e($field) ?>">
                                <option value=""><?= $t('sys.payments_filter_all') ?></option>
                                <?php foreach ($options as $value => $label): ?>
                                    <option value="<?= $e($value) ?>" <?= ($filters[$field] ?? '') === $value ? 'selected' : '' ?>><?= $e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endforeach; ?>
                    <div class="col-auto"><button type="submit" class="btn btn-outline-primary"><?= $t('sys.payments_filter') ?></button></div>
                </form>
            </search>
            <?php if ($rows === []): ?>
                <p class="text-body-secondary mb-0"><?= $t('sys.payments_empty') ?></p>
            <?php else: ?>
                <div class="table-responsive" tabindex="0" role="region" aria-labelledby="payment-journal">
                    <table class="table align-middle mb-0">
                        <thead><tr>
                            <?php foreach (['id', 'provider', 'mode', 'object', 'amount', 'status', 'created'] as $column): ?>
                                <th scope="col"><?= $t('sys.payments_' . $column) ?></th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <th scope="row"><a href="/admin/payment/<?= $e($row['payment_id']) ?>">#<?= $e($row['payment_id']) ?></a></th>
                                    <td><?= $e($names[$row['provider']] ?? $row['provider']) ?></td>
                                    <td><?= $t('sys.payments_mode_' . $row['mode']) ?></td>
                                    <td><?= $e($row['object_type']) ?> / <?= $e($row['object_id']) ?></td>
                                    <td class="text-nowrap"><?= $e($row['amount_minor']) ?> <?= $t('sys.payments_minor_unit') ?></td>
                                    <td><?= $t('sys.payments_state_' . $row['status']) ?></td>
                                    <td class="text-nowrap"><?= $e($row['created_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php if ($page > 1 || $hasNext): ?>
                <nav aria-label="<?= $t('sys.payments_journal') ?>" class="d-flex gap-2 mt-3">
                    <?php if ($page > 1): ?><a class="btn btn-outline-secondary" href="<?= $e($pageUrl($page - 1)) ?>"><?= $t('sys.payments_previous') ?></a><?php endif; ?>
                    <?php if ($hasNext): ?><a class="btn btn-outline-secondary" href="<?= $e($pageUrl($page + 1)) ?>"><?= $t('sys.payments_next') ?></a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </div>
    </section>
</main>
