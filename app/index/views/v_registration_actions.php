<?php
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent request activation separately without resubmitting credentials
if (!defined('ENV_SITE')) {
    exit;
}
?>
<div id="registration_actions" class="mt-3"
     data-unavailable="<?= htmlspecialchars($lang['sys.registration_unavailable'], ENT_QUOTES) ?>"
     data-unknown="<?= htmlspecialchars($lang['sys.registration_unknown'], ENT_QUOTES) ?>"
     data-resend-error="<?= htmlspecialchars($lang['sys.activation_resend_error'], ENT_QUOTES) ?>">
    <a id="registration_refresh" href="/show_login_form?register=1" hidden><?= htmlspecialchars($lang['sys.registration_refresh'], ENT_QUOTES) ?></a>
    <details id="activation_resend_panel">
        <summary><?= htmlspecialchars($lang['sys.activation_resend_title'], ENT_QUOTES) ?></summary>
        <form id="activation_resend_form" action="/activation_resend" method="post" class="mt-2">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($registrationTokens['resend_csrf'] ?? '', ENT_QUOTES) ?>">
            <label class="form-label" for="activation_email"><?= htmlspecialchars($lang['sys.email'], ENT_QUOTES) ?></label>
            <input id="activation_email" class="form-control" type="email" name="email" autocomplete="email" required>
            <button type="submit" class="btn btn-outline-primary mt-2" disabled><?= htmlspecialchars($lang['sys.activation_resend_button'], ENT_QUOTES) ?></button>
        </form>
    </details>
</div>
