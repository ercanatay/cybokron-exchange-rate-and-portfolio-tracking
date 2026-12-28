<?php
/**
 * OpenRouter key and model, and where they are used.
 * Uses from admin.php: $message, $leverageAiModelVal
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['adm2'];

$aiSetting = static fn(string $key): string => trim((string) (Database::queryOne('SELECT value FROM settings WHERE `key` = ?', [$key])['value'] ?? ''));
$aiDbKey = $aiSetting('openrouter_api_key');
$aiKey = $aiDbKey !== '' ? decryptSettingValue($aiDbKey) : '';
$aiSource = $aiKey !== '' ? 'db' : 'none';
if ($aiKey === '' && defined('OPENROUTER_API_KEY') && trim((string) OPENROUTER_API_KEY) !== '') {
    $aiKey = trim((string) OPENROUTER_API_KEY);
    $aiSource = 'config';
}
// Only the last four characters ever reach the page.
$aiMask = $aiKey === '' ? '' : str_repeat('•', 8) . (strlen($aiKey) > 8 ? substr($aiKey, -4) : '');
unset($aiKey, $aiDbKey);

$aiModel = $aiSetting('openrouter_model');
if ($aiModel === '') {
    $aiModel = defined('OPENROUTER_MODEL') ? trim((string) OPENROUTER_MODEL) : 'z-ai/glm-5';
}

/* ─── The controller skips values it cannot accept; say so. A typed key is not sent back. ─── */
$aiPosted = static fn(string $field): string => is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
$aiField = $aiModel;
$aiKeyError = $aiModelError = '';
if ($message !== '' && $aiPosted('action') === 'save_openrouter_settings') {
    $aiTyped = $aiPosted('openrouter_api_key');
    if ($aiTyped !== '' && (strlen($aiTyped) > 500 || !preg_match('/^[a-zA-Z0-9_\-:.]+$/', $aiTyped))) {
        $aiKeyError = t('admin.ai.key_error');
    }
    if ($aiPosted('openrouter_model') !== '' && !preg_match('/^[a-zA-Z0-9._\/-]{3,120}$/', $aiPosted('openrouter_model'))) {
        $aiField = $aiPosted('openrouter_model');
        $aiModelError = t('admin.alerts.model_error');
    }
}

$aiHint = [
    'db' => t('admin.openrouter_key_source_db') . '. ' . t('admin.ai.keep'),
    'config' => t('admin.openrouter_key_source_config') . '. ' . t('admin.ai.override'),
    'none' => t('admin.openrouter_key_not_configured') . '. ' . t('admin.ai.get_key'),
][$aiSource];
$aiKeyControl = static fn(string $id, array $aria): string => '<span class="adm2-secret"><input class="in"' . ui_attrs(['id' => $id] + $aria + ['name' => 'openrouter_api_key', 'type' => 'password', 'placeholder' => $aiMask !== '' ? $aiMask : 'sk-or-v1-...', 'autocomplete' => 'off', 'spellcheck' => 'false']) . '>'
    . ui_ibtn('eye', t('admin.openrouter_toggle_key'), '', ['data-toggle-password' => $id, 'aria-pressed' => 'false']) . '</span>';

echo '<div class="cols c21">'
    . ui_panel(t('admin.ai.connection'), '<form method="POST" class="adm2-form">' . ui_hidden(['action' => 'save_openrouter_settings'])
        . ui_field(t('admin.ai.key'), $aiKeyControl, $aiHint, $aiKeyError, '', 'openrouter_api_key')
        . ui_input(t('admin.openrouter_model_label'), ['id' => 'openrouter_model', 'name' => 'openrouter_model', 'value' => $aiField, 'placeholder' => 'z-ai/glm-5', 'spellcheck' => 'false'], t('admin.openrouter_model_hint'), $aiModelError)
        . ui_btn(t('admin.ai.save'), 'pri', null, ['type' => 'submit']) . '</form>', [
            'sub' => t('admin.ai.stored'),
            'actions' => $aiSource === 'none' ? ui_badge(t('admin.config_not_set'), 'warn', 'alert') : ui_badge(t('admin.config_set'), 'gain', 'check'),
        ])
    . ui_panel(t('admin.ai.where'), ui_kv([
        [t('admin.ai.repair'), '<span class="code">' . ui_e($aiModel) . '</span>'],
        [t('admin.ai.leverage'), '<span class="code">' . ui_e($leverageAiModelVal) . '</span>'],
    ]) . '<p class="s muted">' . t('admin.ai.shared') . '</p><div class="adm2-links"><a href="openrouter.php">' . ui_icon('ai') . t('admin.ai.open') . '</a><a href="admin.php?section=leverage#leverage_ai_model">' . ui_icon('bell') . t('admin.ai.leverage_model') . '</a></div>')
    . '</div>';
