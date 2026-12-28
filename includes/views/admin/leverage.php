<?php
/**
 * Leverage and alerts: one settings form, plus separate forms that send test messages.
 * Uses from admin.php: $message, $leverage*Val, $sendgrid*, $telegram*, $webhookEnabled, $backtesting*, $weeklyReport*
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['adm2'];
$viewScripts = ['v/adm2.js'];

/* ─── The controller skips values it cannot accept; say which ones and keep them on screen ─── */
$levPosted = static fn(string $field): string => is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
$levSaved = $message !== '' && $levPosted('action') === 'save_leverage_settings';
$levFrom = $sendgridFromEmailVal;
$levRecipients = $leverageNotifyEmailsDisplay;
$levModel = $leverageAiModelVal;
$levKeyError = $levFromError = $levRecipientsError = $levModelError = '';
if ($levSaved) {
    if (strlen($levPosted('sendgrid_api_key')) > 500) {
        $levKeyError = t('admin.ai.key_error');
    }
    if ($levPosted('sendgrid_from_email') !== '' && !filter_var($levPosted('sendgrid_from_email'), FILTER_VALIDATE_EMAIL)) {
        $levFrom = $levPosted('sendgrid_from_email');
        $levFromError = t('admin.alerts.from_error');
    }
    if ($levPosted('leverage_ai_model') !== '' && !preg_match('/^[a-zA-Z0-9._\/-]{3,120}$/', $levPosted('leverage_ai_model'))) {
        $levModel = $levPosted('leverage_ai_model');
        $levModelError = t('admin.alerts.model_error');
    }
    $levAddresses = array_filter(array_map('trim', explode(',', $levPosted('leverage_notify_emails'))), static fn(string $a): bool => $a !== '');
    $levBad = array_filter($levAddresses, static fn(string $a): bool => !filter_var($a, FILTER_VALIDATE_EMAIL));
    if ($levBad !== [] || count($levAddresses) > 10) {
        $levRecipients = $levPosted('leverage_notify_emails');
        $levRecipientsError = $levBad !== [] ? t('admin.alerts.recipient_error', ['email' => reset($levBad)]) : t('admin.alerts.recipient_limit');
    }
}

/** One setting group: what it is and its switch, then its fields. */
$levRow = static fn(string $name, string $text, string $field, string $on, string $fields): string => '<div class="adm2-set"><div class="adm2-name"><h3>' . $name . '</h3><p class="s muted">' . $text . '</p>'
    . '<label class="sw"><input type="checkbox" role="switch"' . ui_attrs(['name' => $field, 'value' => '1', 'checked' => $on === '1', 'aria-label' => html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')]) . '><span class="adm2-word"><span>' . t('admin.alerts.on') . '</span><span>' . t('admin.alerts.off') . '</span></span></label>'
    . '</div><div class="fg g2">' . $fields . '</div></div>';

/** A stored key is never sent back: the box stays empty and its placeholder shows that one exists. */
$levSecret = static fn(string $label, string $name, string $mask, string $example, string $class = '', string $error = ''): string => ui_field($label,
    static fn(string $id, array $aria): string => '<span class="adm2-secret"><input class="in"' . ui_attrs(['id' => $id] + $aria + ['name' => $name, 'type' => 'password', 'placeholder' => $mask !== '' ? $mask : $example, 'autocomplete' => 'off', 'spellcheck' => 'false']) . '>'
        . ui_ibtn('eye', t('admin.openrouter_toggle_key') . ': ' . $label, '', ['data-toggle-password' => $id, 'aria-pressed' => 'false']) . '</span>',
    t($mask !== '' ? 'admin.alerts.saved_key' : 'admin.alerts.no_key'), $error, $class, $name);

$levDays = [];
foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
    $levDays[$day] = t('leverage.day.' . $day);
}
$levPaste = html_entity_decode(t('admin.alerts.paste_key'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

$levGeneral = $levRow(t('admin.alerts.system'), t('admin.alerts.system_desc'), 'leverage_enabled', (string) $leverageEnabledVal,
    ui_input(t('admin.alerts.interval'), ['id' => 'leverage_check_interval_minutes', 'name' => 'leverage_check_interval_minutes', 'type' => 'number', 'value' => $leverageCheckIntervalVal, 'min' => 5, 'step' => 1], t('admin.alerts.interval_hint'))
    . ui_input(t('admin.alerts.wait'), ['id' => 'leverage_cooldown_minutes', 'name' => 'leverage_cooldown_minutes', 'type' => 'number', 'value' => $leverageCooldownVal, 'min' => 15, 'step' => 1], t('admin.alerts.wait_hint')));

$levChannels = $levRow(t('admin.alerts.email'), t('admin.alerts.email_desc'), 'sendgrid_enabled', (string) $sendgridEnabledVal,
    $levSecret(t('admin.alerts.sendgrid_key'), 'sendgrid_api_key', $sendgridApiKeyExists ? $sendgridApiKeyMasked : '', 'SG.xxx...', 'span', $levKeyError)
    . ui_input(t('admin.alerts.from_email'), ['id' => 'sendgrid_from_email', 'name' => 'sendgrid_from_email', 'type' => 'email', 'value' => $levFrom, 'placeholder' => 'noreply@example.com'], '', $levFromError)
    . ui_input(t('admin.alerts.from_name'), ['id' => 'sendgrid_from_name', 'name' => 'sendgrid_from_name', 'value' => $sendgridFromNameVal, 'placeholder' => 'Cybokron Leverage', 'maxlength' => 100])
    . ui_input(t('admin.alerts.recipients'), ['id' => 'leverage_notify_emails', 'name' => 'leverage_notify_emails', 'value' => $levRecipients, 'placeholder' => 'user1@example.com, user2@example.com'], t('admin.alerts.recipients_hint'), $levRecipientsError, 'span'))
    . $levRow('Telegram', t('admin.leverage.telegram_setup_guide'), 'telegram_enabled', (string) $telegramEnabled,
        $levSecret(t('admin.alerts.bot_token'), 'telegram_bot_token', $telegramBotTokenMasked, '123456:ABC-DEF...')
        . ui_input(t('admin.alerts.chat_id'), ['id' => 'telegram_chat_id', 'name' => 'telegram_chat_id', 'value' => $telegramChatId, 'placeholder' => '-1001234567890', 'spellcheck' => 'false'])
        . '<div class="row span">' . ui_btn(t('admin.alerts.telegram_test'), '', 'send', ['type' => 'submit', 'form' => 'adm2-telegram-test']) . '<span class="s muted">' . t('admin.alerts.uses_saved') . '</span></div>')
    . $levRow('Webhook', t('admin.alerts.webhook_desc'), 'webhook_enabled', (string) $webhookEnabled,
        '<div class="span stack" style="gap:4px"><p class="muted">' . t('admin.alerts.webhook_note') . '</p><p class="adm2-links"><a href="leverage.php">' . ui_icon('link') . t('admin.alerts.webhook_link') . '</a></p></div>');

$levReports = $levRow(t('admin.alerts.ai'), t('admin.alerts.ai_desc'), 'leverage_ai_enabled', (string) $leverageAiEnabledVal,
    ui_input(t('admin.alerts.ai_model'), ['id' => 'leverage_ai_model', 'name' => 'leverage_ai_model', 'value' => $levModel, 'placeholder' => 'google/gemini-3.1-pro-preview', 'spellcheck' => 'false'], t('admin.alerts.ai_model_hint'), $levModelError, 'span'))
    . $levRow(t('admin.alerts.weekly'), t('admin.alerts.weekly_desc'), 'weekly_report_enabled', (string) $weeklyReportEnabled,
        ui_select(t('admin.alerts.weekly_day'), $levDays, $weeklyReportDay, ['id' => 'weekly_report_day', 'name' => 'weekly_report_day']))
    . $levRow(t('admin.alerts.backtest'), t('admin.alerts.backtest_desc'), 'backtesting_enabled', (string) $backtestingEnabled,
        ui_select(t('admin.alerts.source'), [
            'rate_history' => t('admin.alerts.source_local'),
            'metals_dev' => t('admin.leverage.backtesting_source_metals_dev'),
            'exchangerate_host' => t('admin.leverage.backtesting_source_exchangerate_host'),
        ], $backtestingDefaultSource, ['id' => 'backtesting_default_source', 'name' => 'backtesting_default_source'], t('admin.alerts.source_hint'), '', 'span')
        . $levSecret(t('admin.alerts.metals_key'), 'backtesting_metals_dev_api_key', $backtestingMetalsDevKeyMasked, $levPaste)
        . $levSecret(t('admin.alerts.host_key'), 'backtesting_exchangerate_host_api_key', $backtestingExchangeRateHostKeyMasked, $levPaste));

$levSending = ['data-sending' => html_entity_decode(t('admin.alerts.sending'), ENT_QUOTES | ENT_HTML5, 'UTF-8')];
$levTest = static fn(string $action, string $label, string $icon): string => ui_post_button(ui_btn($label, '', $icon, ['type' => 'submit']), ['action' => $action], '', $levSending);
?>
<form method="POST" class="stack" style="gap:20px">
    <?= ui_hidden(['action' => 'save_leverage_settings']) ?>
    <?= ui_panel(t('admin.leverage.section_general'), $levGeneral, ['pad' => false]) ?>
    <?= ui_panel(t('admin.alerts.channels'), $levChannels, ['pad' => false, 'sub' => t('admin.alerts.channels_sub')]) ?>
    <?= ui_panel(t('admin.alerts.analysis'), $levReports, ['pad' => false]) ?>
    <div class="adm2-save"><p class="s muted"><?= t('admin.alerts.save_note') ?></p><?= ui_btn(t('admin.alerts.save'), 'pri', null, ['type' => 'submit']) ?></div>
</form>
<form method="POST" id="adm2-telegram-test"<?= ui_attrs($levSending) ?> hidden><?= ui_hidden(['action' => 'test_telegram']) ?></form>
<?= ui_panel(t('admin.alerts.tests'), '<div class="adm2-tests">'
    . $levTest('test_leverage_email', t('admin.alerts.test_email'), 'mail')
    . $levTest('test_leverage_signal_buy', t('admin.alerts.test_buy'), 'send')
    . $levTest('test_leverage_signal_sell', t('admin.alerts.test_sell'), 'send')
    . '</div><p class="s muted">' . t('admin.alerts.tests_note') . '</p>');
