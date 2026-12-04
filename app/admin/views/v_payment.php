<?php

// @ee-align 257 | @ee-flow 11>3>8 | @ee-finance 9112
if (!defined('ENV_SITE')) {
    http_response_code(404);
    exit;
}
$e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$t = static fn(string $key): string => $e($lang[$key] ?? $key);
$action = '/admin/payment/' . (int) $payment['payment_id'];
$csrf = \classes\system\CsrfService::tokenForUrl($action);
$refunds = $history['refunds'];
$remaining = (int) $payment['amount_minor'] - (int) $payment['refunded_minor'];
$pendingRefund = array_any($refunds, static fn(array $refund): bool => in_array($refund['status'], ['creating', 'pending'], true));
?>
<main class="container-fluid py-4">
    <a class="d-inline-block mb-2" href="/admin/payments"><?= $t('sys.payments_journal') ?></a>
    <h1 class="h3 mb-3"><?= $t('sys.payments_detail') ?> #<?= $e($payment['payment_id']) ?></h1>
    <?php if ($notice !== []): ?>
        <p class="alert <?= $notice['ok'] ? 'alert-success' : 'alert-warning' ?>" role="status"><?= $t($notice['key']) ?></p>
    <?php endif; ?>
    <div class="row g-3">
        <section class="col-xl-5" aria-labelledby="payment-operations">
            <div class="card"><div class="card-body">
                <h2 class="h5" id="payment-operations"><?= $t('sys.payments_operations') ?></h2>
                <dl>
                    <dt><?= $t('sys.payments_object') ?></dt>
                    <dd><?= $e($payment['object_type']) ?> / <?= $e($payment['object_id']) ?></dd>
                    <dt><?= $t('sys.payments_provider') ?></dt>
                    <dd><?= $e($payment['provider']) ?> / <?= $t('sys.payments_mode_' . $payment['mode']) ?></dd>
                    <dt><?= $t('sys.payments_status') ?></dt>
                    <dd><?= $t('sys.payments_state_' . $payment['status']) ?></dd>
                    <dt><?= $t('sys.payments_amount') ?></dt>
                    <dd><?= $e($payment['amount_minor']) ?> <?= $t('sys.payments_minor_unit') ?></dd>
                    <dt><?= $t('sys.payments_refunded') ?></dt>
                    <dd><?= $e($payment['refunded_minor']) ?> <?= $t('sys.payments_minor_unit') ?></dd>
                </dl>
                <form method="post" action="<?= $e($action) ?>">
                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                    <button class="btn btn-outline-primary" type="submit" name="action" value="refresh"><?= $t('sys.payments_refresh') ?></button>
                </form>

                <?php if ($payment['status'] === 'succeeded' && $remaining > 0 && !$pendingRefund): ?>
                    <details class="mt-4 border rounded p-3">
                        <summary><?= $t('sys.payments_refund') ?></summary>
                        <form method="post" action="<?= $e($action) ?>" class="mt-3">
                            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                            <input type="hidden" name="request_key" value="<?= $e($requestKey) ?>">
                            <label class="form-label" for="refund-amount"><?= $t('sys.payments_refund_amount') ?></label>
                            <input class="form-control mb-2" id="refund-amount" type="number" step="1" min="1" max="<?= $e($remaining) ?>" name="amount_minor" required>
                            <button class="btn btn-outline-danger" type="submit" name="action" value="refund"><?= $t('sys.payments_refund_submit') ?></button>
                        </form>
                    </details>
                <?php endif; ?>
            </div></div>
        </section>
        <section class="col-xl-7" aria-labelledby="payment-history">
            <div class="card"><div class="card-body">
                <h2 class="h5" id="payment-history"><?= $t('sys.payments_history') ?></h2>
                <?php if ($refunds !== []): ?>
                    <h3 class="h6"><?= $t('sys.payments_refunds') ?></h3>
                    <ul class="list-group list-group-flush mb-3">
                        <?php foreach ($refunds as $refund): ?>
                            <li class="list-group-item px-0 d-flex flex-wrap gap-2 justify-content-between align-items-center">
                                <span>#<?= $e($refund['refund_id']) ?> · <?= $e($refund['amount_minor']) ?> <?= $t('sys.payments_minor_unit') ?> · <?= $t('sys.payments_state_' . $refund['status']) ?></span>
                                <?php if (in_array($refund['status'], ['creating', 'pending'], true)): ?>
                                    <form method="post" action="<?= $e($action) ?>">
                                        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                                        <input type="hidden" name="refund_id" value="<?= $e($refund['refund_id']) ?>">
                                        <button class="btn btn-sm btn-outline-primary" type="submit" name="action" value="retry"><?= $t('sys.payments_retry') ?></button>
                                    </form>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($history['events'] === []): ?>
                    <p class="text-body-secondary mb-0"><?= $t('sys.payments_empty_history') ?></p>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($history['events'] as $event): ?>
                            <li class="list-group-item px-0 d-flex flex-wrap gap-2 justify-content-between">
                                <code><?= $e($event['event_type']) ?></code><span class="text-body-secondary"><?= $e($event['created_at']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div></div>
        </section>
    </div>
</main>
