<?php
/**
 * openrouter.php — OpenRouter AI Management Panel
 * Cybokron Exchange Rate & Portfolio Tracking
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/ui.php';
cybokron_init();
applySecurityHeaders();
ensureWebSessionStarted();
Auth::init();

if (!Auth::check() || !Auth::isAdmin()) {
    header('Location: login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? 'openrouter.php'));
    exit;
}

$message = '';
$messageType = '';
$testResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        header('Location: openrouter.php');
        exit;
    }

    if ($_POST['action'] === 'test_connection') {
        $dbKey = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['openrouter_api_key']);
        $apiKey = trim($dbKey['value'] ?? '');
        if ($apiKey !== '') {
            $apiKey = decryptSettingValue($apiKey);
        }
        if ($apiKey === '') {
            $apiKey = defined('OPENROUTER_API_KEY') ? trim((string) OPENROUTER_API_KEY) : '';
        }
        if ($apiKey === '') {
            $testResult = ['success' => false, 'message' => t('openrouter.key_not_set'), 'time' => 0];
        } else {
            $startTime = microtime(true);
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => 'https://openrouter.ai/api/v1/models',
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $apiKey,
                    'Content-Type: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            if (defined('CURLPROTO_HTTPS')) {
                curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            }
            $raw = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            $elapsed = round((microtime(true) - $startTime) * 1000);

            if ($raw !== false && $httpCode >= 200 && $httpCode < 300) {
                $testResult = ['success' => true, 'message' => t('openrouter.test_success'), 'time' => $elapsed];
            } else {
                $errMsg = $curlError ?: ('HTTP ' . $httpCode);
                $testResult = ['success' => false, 'message' => t('openrouter.test_error') . ': ' . $errMsg, 'time' => $elapsed];
            }
        }
    }

    if ($_POST['action'] === 'change_model') {
        $newModel = trim((string) ($_POST['model'] ?? ''));
        if ($newModel !== '' && preg_match('/^[a-zA-Z0-9._\/-]{3,120}$/', $newModel)) {
            Database::upsert('settings', [
                'key' => 'openrouter_model',
                'value' => $newModel,
            ], ['value']);
            $message = t('openrouter.model_updated');
            $messageType = 'success';
        } else {
            $message = t('openrouter.model_invalid');
            $messageType = 'error';
        }
    }
}

// ─── Data Gathering ─────────────────────────────────────────────────────

$dbApiKeyRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['openrouter_api_key']);
$apiKey = trim($dbApiKeyRow['value'] ?? '');
if ($apiKey !== '') {
    $apiKey = decryptSettingValue($apiKey);
}
if ($apiKey === '') {
    $apiKey = defined('OPENROUTER_API_KEY') ? trim((string) OPENROUTER_API_KEY) : '';
}
$apiKeySet = $apiKey !== '';
$apiKeyLast4 = $apiKeySet ? '...' . substr($apiKey, -4) : '';

$configModel = defined('OPENROUTER_MODEL') ? OPENROUTER_MODEL : 'z-ai/glm-5';
$dbModel = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['openrouter_model']);
$activeModel = ($dbModel && !empty($dbModel['value'])) ? $dbModel['value'] : $configModel;

$repairEnabled = defined('OPENROUTER_AI_REPAIR_ENABLED') && OPENROUTER_AI_REPAIR_ENABLED === true;
$cooldownSeconds = defined('OPENROUTER_AI_COOLDOWN_SECONDS') ? (int) OPENROUTER_AI_COOLDOWN_SECONDS : 21600;

// Bank AI stats from settings table
$banks = Database::query('SELECT id, name, slug FROM banks WHERE is_active = 1 ORDER BY name');
$bankStats = [];

// Build all setting keys for a single batch query
$settingKeys = [];
$bankCacheKeys = [];
foreach ($banks as $bank) {
    $cacheKey = substr(hash('sha1', $bank['slug']), 0, 12);
    $bankCacheKeys[] = $cacheKey;
    $settingKeys[] = 'or_ai_t_' . $cacheKey;
    $settingKeys[] = 'or_ai_h_' . $cacheKey;
    $settingKeys[] = 'or_ai_c_' . $cacheKey;
}

// Fetch all AI settings in a single query
$aiSettings = [];
if (!empty($settingKeys)) {
    $placeholders = implode(',', array_fill(0, count($settingKeys), '?'));
    $rows = Database::query("SELECT `key`, value FROM settings WHERE `key` IN ({$placeholders})", $settingKeys);
    foreach ($rows as $row) {
        $aiSettings[$row['key']] = $row['value'];
    }
}

foreach ($banks as $i => $bank) {
    $cacheKey = $bankCacheKeys[$i];
    $ts = (int) ($aiSettings['or_ai_t_' . $cacheKey] ?? 0);
    $cooldownActive = false;
    if ($ts > 0 && $cooldownSeconds > 0) {
        $cooldownActive = (time() - $ts) < $cooldownSeconds;
    }

    $bankStats[] = [
        'name' => $bank['name'],
        'slug' => $bank['slug'],
        'last_ai_ts' => $ts,
        'last_ai_count' => (int) ($aiSettings['or_ai_c_' . $cacheKey] ?? 0),
        'cooldown_active' => $cooldownActive,
        'has_data' => $ts > 0,
    ];
}

// Table change logs (last 30)
$changeLogs = Database::query("
    SELECT
        sl.id,
        sl.status,
        sl.message,
        sl.rates_count,
        sl.duration_ms,
        sl.table_changed,
        sl.created_at,
        b.name AS bank_name
    FROM scrape_logs sl
    JOIN banks b ON b.id = sl.bank_id
    ORDER BY sl.created_at DESC
    LIMIT 30
");

$currentLocale = getAppLocale();
$csrfToken = getCsrfToken();
$version = getAppVersion();

ui_page_start([
    'title' => t('openrouter.title'),
    'description' => t('seo.openrouter_description'),
    'page' => 'openrouter.php',
    'active' => 'openrouter',
    'css' => ['aip'],
]);

$aipMs = static fn(int $ms): string => '<span class="num">' . formatNumberLocalized($ms, 0) . ' ms</span>';
$aipAgo = static function (int $ts): string {
    $minutes = max(1, intdiv(time() - $ts, 60));
    if ($minutes < 60) {
        return t('openrouter.ago_minutes', ['n' => $minutes]);
    }
    $hours = intdiv($minutes, 60);
    if ($hours < 24) {
        return $hours === 1 ? t('openrouter.ago_hour') : t('openrouter.ago_hours', ['n' => $hours]);
    }
    $days = intdiv($hours, 24);

    return $days === 1 ? t('openrouter.ago_day') : t('openrouter.ago_days', ['n' => $days]);
};

// ─── Connection ─────────────────────────────────────────────────────────

$aipKey = $apiKeySet
    ? '<span class="row aip-end">' . ui_badge(t('openrouter.key_set'), 'gain', 'check') . '<span class="code"><span class="sr">' . t('openrouter.key_last_chars') . ': </span>••••' . ui_e(substr($apiKeyLast4, 3)) . '</span></span>'
    : ui_badge(t('openrouter.key_not_set'), 'loss', 'alert');

$aipConnection = ui_kv([
    [t('openrouter.key_status'), $aipKey],
    [t('openrouter.ai_repair'), $repairEnabled ? ui_badge(t('openrouter.enabled'), 'gain', 'check') : ui_badge(t('openrouter.disabled'), 'loss', 'x')],
    // Not gmdate(): it starts again from zero after 24 hours.
    [t('openrouter.cooldown_length'), '<span class="num">' . sprintf('%02d:%02d:%02d', intdiv($cooldownSeconds, 3600), intdiv($cooldownSeconds, 60) % 60, $cooldownSeconds % 60) . '</span>'],
]);
if ($testResult !== null) {
    $aipText = !$apiKeySet && !$testResult['success'] ? t('openrouter.test_no_key') : ui_e($testResult['message']);
    $aipConnection .= ui_note(
        '<b class="aip-wrap">' . $aipText . '</b>' . ($testResult['time'] > 0 ? '<br><span class="s">' . t('openrouter.response_time') . ': ' . $aipMs((int) $testResult['time']) . '</span>' : ''),
        $testResult['success'] ? 'gain' : 'loss'
    );
}
$aipConnection .= '<form method="POST" id="aip-test">' . ui_hidden(['action' => 'test_connection'])
    . ui_btn(t('openrouter.test_connection'), '', 'refresh', ['type' => 'submit'])
    . ui_btn(t('openrouter.testing'), '', 'clock', ['disabled' => true, 'aria-busy' => 'true', 'hidden' => true]) . '</form>';

// ─── Model ──────────────────────────────────────────────────────────────

$aipInvalid = $messageType === 'error';
$aipTyped = $_POST['model'] ?? '';
$aipModel = ($message !== '' && !$aipInvalid ? ui_flash($message, $messageType) : '')
    . ui_kv([
        [t('openrouter.model_active'), '<b class="code aip-wrap">' . ui_e($activeModel) . '</b>'],
        [t('openrouter.model_default'), '<span class="code aip-wrap">' . ui_e($configModel) . '</span>'],
    ])
    . '<form method="POST" class="stack">' . ui_hidden(['action' => 'change_model'])
    . ui_input(t('openrouter.model_new'), [
        'id' => 'or-model',
        'name' => 'model',
        'value' => $aipInvalid && is_string($aipTyped) ? $aipTyped : $activeModel,
        'placeholder' => t('openrouter.model_placeholder'),
        'pattern' => '[a-zA-Z0-9._\/\-]{3,120}',
        'maxlength' => 120,
        'required' => true,
        'autocomplete' => 'off',
        'spellcheck' => 'false',
        'autofocus' => $aipInvalid,
    ], t('openrouter.model_rule'), $aipInvalid ? t('openrouter.model_invalid') . ' ' . t('openrouter.model_rule') : '')
    . '<div>' . ui_btn(t('openrouter.save'), 'pri', null, ['type' => 'submit']) . '</div></form>';

// ─── Repair statistics ──────────────────────────────────────────────────

$aipBanks = [];
foreach ($bankStats as $bs) {
    $aipWait = ui_badge(t('openrouter.cooldown_inactive'));
    if ($bs['cooldown_active']) {
        $aipEnd = $bs['last_ai_ts'] + $cooldownSeconds;
        $aipWait = ui_badge(t('openrouter.cooldown_active'), 'warn', 'clock') . '<span class="sub">' . t('openrouter.cooldown_ends') . ' '
            . (date('Y-m-d', $aipEnd) === date('Y-m-d') ? '<span class="num">' . date('H:i', $aipEnd) . '</span>' : ui_datetime(date('Y-m-d H:i:s', $aipEnd))) . '</span>';
    }
    $aipBanks[] = [
        '<span class="hi aip-wrap">' . ui_e($bs['name']) . '</span>',
        $bs['has_data']
            ? '<span class="aip-cell">' . ui_datetime(date('Y-m-d H:i:s', $bs['last_ai_ts'])) . '<span class="sub">' . $aipAgo($bs['last_ai_ts']) . '</span></span>'
            : t('openrouter.never'),
        ui_num($bs['last_ai_count'], 0),
        '<span class="aip-cell">' . $aipWait . '</span>',
    ];
}
$aipHow = t('openrouter.repair_how');
if ($cooldownSeconds > 0) {
    $aipHow .= ' ' . ($cooldownSeconds % 3600 === 0 && $cooldownSeconds > 3600
        ? t('openrouter.repair_wait_hours', ['n' => intdiv($cooldownSeconds, 3600)])
        : t('openrouter.repair_wait_minutes', ['n' => (int) ceil($cooldownSeconds / 60)]));
}

// ─── Logs ───────────────────────────────────────────────────────────────

$aipFirst = 7;
$aipTotal = count($changeLogs);
$aipLogs = [];
foreach ($changeLogs as $log) {
    $aipStatus = match ($log['status']) {
        'success' => ui_badge(t('observability.status_success'), 'gain', 'check'),
        'warning' => ui_badge(t('observability.status_warning'), 'warn', 'alert'),
        'error' => ui_badge(t('observability.status_error'), 'loss', 'x'),
        default => ui_badge(ui_e($log['status']), 'loss', 'x'),
    };
    $aipText = ui_e($log['message'] ?? '');
    if ($log['table_changed']) {
        $aipText .= '<span class="aip-cell' . ($aipText !== '' ? ' aip-chg' : '') . '">' . ui_badge(t('openrouter.table_changed'), 'info', 'refresh') . '</span>';
    }
    $aipLogs[] = [
        '<span class="aip-cell"><span class="hi aip-wrap">' . ui_e($log['bank_name']) . '</span><span class="sub">' . ui_datetime($log['created_at']) . '</span></span>',
        $aipStatus,
        ui_num((float) $log['rates_count'], 0),
        $log['duration_ms'] !== null ? $aipMs((int) $log['duration_ms']) : '<span class="muted">' . t('openrouter.not_measured') . '</span>',
        $aipText !== '' ? '<span class="aip-cell aip-wrap">' . $aipText . '</span>' : '',
    ];
}
?>
        <?= ui_head(t('openrouter.title'), t('openrouter.subtitle')) ?>
        <div class="cols c2">
            <?= ui_panel(t('openrouter.connection_status'), $aipConnection) ?>
            <?= ui_panel(t('openrouter.model_change'), $aipModel) ?>
        </div>
        <?= ui_panel(
            t('openrouter.ai_repair_stats'),
            $aipBanks
                ? ui_table([[t('openrouter.bank'), ''], [t('openrouter.last_ai_call'), ''], [t('openrouter.rates_extracted'), 'r'], [t('openrouter.cooldown'), '']], $aipBanks, t('openrouter.ai_repair_stats'), ['widths' => [30, 30, 16, 24]])
                : ui_empty('bank', t('openrouter.no_banks'), t('openrouter.no_banks_text')),
            ['pad' => false, 'sub' => $aipHow]
        ) ?>
        <?= ui_panel(
            t('openrouter.table_change_logs'),
            $aipLogs
                ? ui_table(
                    [[t('openrouter.bank_time'), ''], [t('openrouter.status'), ''], [t('openrouter.rates_count'), 'r'], [t('openrouter.duration'), 'r'], [t('openrouter.message'), '']],
                    $aipLogs,
                    t('openrouter.table_change_logs'),
                    ['id' => 'aip-logs', 'widths' => [24, 15, 11, 15, 35], 'row_attrs' => static fn(int $i): array => ['hidden' => $i >= $aipFirst]]
                )
                : ui_empty('clock', t('openrouter.no_logs'), t('openrouter.no_logs_text')),
            [
                'pad' => false,
                'sub' => $aipLogs ? t('openrouter.logs_sub') : '',
                'foot' => $aipTotal > $aipFirst
                    ? '<span class="s muted">' . t('openrouter.logs_shown', ['total' => $aipTotal, 'shown' => $aipFirst]) . '</span>' . ui_btn(t('openrouter.logs_all', ['total' => $aipTotal]), '', null, ['id' => 'aip-more'])
                    : '',
            ]
        ) ?>
<?php
ui_page_end(['v/aip.js']);
