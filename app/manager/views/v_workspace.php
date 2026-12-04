<?php
// @ee-align 257 | @ee-flow 11>3>8
if (!defined('ENV_SITE')) {
    http_response_code(404);
    exit;
}
$e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<header class="bg-body border-bottom">
    <nav class="container py-3 d-flex align-items-center justify-content-between" aria-label="<?= $e($lang['sys.manager_workspace']) ?>">
        <a class="fw-semibold link-body-emphasis text-decoration-none" href="/manager"><?= $e(ENV_SITE_NAME) ?></a>
        <a class="btn btn-outline-secondary" href="/logout"><?= $e($lang['sys.manager_logout']) ?></a>
    </nav>
</header>
<main class="container py-4 py-lg-5">
    <h1 class="h2 mb-4"><?= $e($lang['sys.manager_workspace']) ?></h1>
    <div class="row g-4">
        <?php if ($canLookupPayment): ?>
        <section class="col-lg-7" aria-labelledby="manager-payments">
            <div class="card h-100"><div class="card-body p-4">
                <h2 class="h5" id="manager-payments"><?= $e($lang['sys.manager_payment_lookup']) ?></h2>
                <search>
                    <form action="/manager" method="get" aria-labelledby="manager-payments">
                        <label class="form-label" for="manager-payment-id"><?= $e($lang['sys.payments_id']) ?></label>
                        <div class="d-flex flex-wrap gap-2">
                            <input class="form-control w-auto" id="manager-payment-id" name="payment_id"
                                   inputmode="numeric" pattern="[0-9]+" maxlength="20" required value="<?= $e($paymentQuery) ?>">
                            <button class="btn btn-primary" type="submit"><?= $e($lang['sys.payments_filter']) ?></button>
                        </div>
                    </form>
                </search>
                <?php if ($paymentStatus !== ''): ?>
                    <p class="alert alert-warning mt-3 mb-0" role="status"><?= $e($lang[$paymentStatus]) ?></p>
                <?php elseif ($payment !== null): ?>
                    <dl class="row mt-4 mb-0">
                        <dt class="col-sm-5"><?= $e($lang['sys.payments_status']) ?></dt>
                        <dd class="col-sm-7"><?= $e($lang['sys.payments_state_' . $payment['status']] ?? $payment['status']) ?></dd>
                        <dt class="col-sm-5"><?= $e($lang['sys.payments_amount']) ?></dt>
                        <dd class="col-sm-7"><?= $e($payment['amount_minor']) ?> <?= $e($lang['sys.payments_minor_unit']) ?></dd>
                        <dt class="col-sm-5"><?= $e($lang['sys.payments_refunded']) ?></dt>
                        <dd class="col-sm-7"><?= $e($payment['refunded_minor']) ?> <?= $e($lang['sys.payments_minor_unit']) ?></dd>
                        <dt class="col-sm-5"><?= $e($lang['sys.payments_mode']) ?></dt>
                        <dd class="col-sm-7"><?= $e($lang['sys.payments_mode_' . $payment['mode']] ?? $payment['mode']) ?></dd>
                    </dl>
                <?php endif; ?>
            </div></div>
        </section>
        <?php endif; ?>
        <section class="col-lg-5" aria-labelledby="manager-profile">
            <div class="card mb-4"><div class="card-body p-4">
                <h2 class="h5" id="manager-profile"><?= $e($lang['sys.manager_profile']) ?></h2>
                <p class="fw-semibold mb-1"><?= $e($manager['name']) ?></p>
                <p class="mb-0 text-body-secondary"><?= $e($manager['email']) ?></p>
            </div></div>
            <div class="card"><div class="card-body p-4">
                <h2 class="h5"><?= $e($lang['sys.manager_notifications']) ?></h2>
                <?php if ($manager['notifications'] === []): ?>
                    <p class="text-body-secondary mb-0"><?= $e($lang['sys.manager_no_notifications']) ?></p>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($manager['notifications'] as $notification): ?>
                            <li class="list-group-item px-0"><?= $e($notification) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div></div>
        </section>
    </div>
</main>
