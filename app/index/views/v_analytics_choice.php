<?php

use classes\system\Lang;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep optional analytics actions separate from form submission
if (!defined('ENV_SITE') || empty($eeAnalyticsChoiceBlock)) {
    return;
}
echo $eeAnalyticsChoiceBlock['script'];
if (!$eeAnalyticsChoiceBlock['controls']) {
    return;
}
$label = static fn(string $key): string => htmlspecialchars(
    (string) Lang::get($key), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'
);
?>
<fieldset data-ee-analytics-controls>
    <legend><?= $label('sys.analytics_choice_title') ?></legend>
    <p><?= $label('sys.analytics_choice_description') ?></p>
    <button type="button" data-ee-analytics-action="grant"><?= $label('sys.analytics_choice_grant') ?></button>
    <button type="button" data-ee-analytics-action="deny"><?= $label('sys.analytics_choice_deny') ?></button>
    <button type="button" data-ee-analytics-action="revoke" hidden><?= $label('sys.analytics_choice_revoke') ?></button>
    <p role="status" aria-live="polite" data-ee-analytics-status
       data-unknown="<?= $label('sys.analytics_choice_unknown') ?>"
       data-granted="<?= $label('sys.analytics_choice_granted') ?>"
       data-denied="<?= $label('sys.analytics_choice_denied') ?>"
       data-revoked="<?= $label('sys.analytics_choice_revoked') ?>"
       data-error="<?= $label('sys.analytics_choice_error') ?>"><?= $label('sys.analytics_choice_unknown') ?></p>
</fieldset>
