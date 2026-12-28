<?php
/**
 * admin.php — Admin Dashboard: Banks, Currencies, Users
 * Cybokron Exchange Rate & Portfolio Tracking
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/ui.php';
cybokron_init();
applySecurityHeaders();
ensureWebSessionStarted();
Auth::init();

if (!Auth::check() || !Auth::isAdmin()) {
    header('Location: login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? 'admin.php'));
    exit;
}

// section => [label, icon]
$adminSections = [
    'general' => [t('admin.nav.general'), 'admin'],
    'home' => [t('admin.nav.home'), 'rates'],
    'banks' => [t('admin.nav.banks'), 'bank'],
    'users' => [t('admin.nav.users'), 'user'],
    'inflation' => [t('admin.nav.inflation'), 'chart'],
    'leverage' => [t('admin.nav.leverage'), 'bell'],
    'ai' => [t('admin.nav.ai'), 'ai'],
    'system' => [t('admin.nav.system'), 'lock'],
];
$section = is_string($_GET['section'] ?? null) && isset($adminSections[$_GET['section']]) ? $_GET['section'] : 'general';

// Handle POST actions
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        header('Location: admin.php?section=' . $section);
        exit;
    }

    if ($_POST['action'] === 'update_rates') {
        $result = executeRateUpdate();
        if ($result['success']) {
            $message = t('admin.rates_updated_success');
            $messageType = 'success';
        } else {
            $message = t('admin.rates_updated_error') . ': ' . $result['message'];
            $messageType = 'error';
        }
    }

    if ($_POST['action'] === 'toggle_bank' && isset($_POST['id'])) {
        $id = (int) $_POST['id'];
        $bank = Database::queryOne('SELECT is_active, name FROM banks WHERE id = ?', [$id]);
        if ($bank) {
            $new = $bank['is_active'] ? 0 : 1;
            Database::update('banks', ['is_active' => $new], 'id = ?', [$id]);
            $message = htmlspecialchars($bank['name']) . ': ' . ($new ? t('admin.active') : t('admin.inactive'));
            $messageType = 'success';
        }
    }
    if ($_POST['action'] === 'toggle_currency' && isset($_POST['id'])) {
        $id = (int) $_POST['id'];
        $cur = Database::queryOne('SELECT is_active, code FROM currencies WHERE id = ?', [$id]);
        if ($cur) {
            $new = $cur['is_active'] ? 0 : 1;
            Database::update('currencies', ['is_active' => $new], 'id = ?', [$id]);
            $message = htmlspecialchars($cur['code']) . ': ' . ($new ? t('admin.active') : t('admin.inactive'));
            $messageType = 'success';
        }
    }

    if ($_POST['action'] === 'toggle_homepage' && isset($_POST['rate_id'])) {
        $rateId = (int) $_POST['rate_id'];
        $rate = Database::queryOne('SELECT show_on_homepage FROM rates WHERE id = ?', [$rateId]);
        if ($rate) {
            $new = $rate['show_on_homepage'] ? 0 : 1;
            Database::update('rates', ['show_on_homepage' => $new], 'id = ?', [$rateId]);
            $message = $new ? t('admin.rate_shown_on_homepage') : t('admin.rate_hidden_from_homepage');
            $messageType = 'success';
        }
    }

    if ($_POST['action'] === 'set_default_bank' && isset($_POST['default_bank'])) {
        $rawBank = trim((string) $_POST['default_bank']);
        $defaultBank = ($rawBank === 'all') ? 'all' : normalizeBankSlug($rawBank);
        if ($defaultBank !== null && ($defaultBank === 'all' || Database::queryOne('SELECT id FROM banks WHERE slug = ? AND is_active = 1', [$defaultBank]))) {
            Database::query(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                ['default_bank', $defaultBank, $defaultBank]
            );
            $message = t('admin.default_bank_updated');
            $messageType = 'success';
        }
    }

    if ($_POST['action'] === 'update_rate_order' && isset($_POST['rate_orders'])) {
        $rateOrders = json_decode($_POST['rate_orders'], true);
        if (is_array($rateOrders)) {
            foreach ($rateOrders as $rateId => $order) {
                Database::update('rates', ['display_order' => (int) $order], 'id = ?', [(int) $rateId]);
            }
            // If AJAX request, respond JSON
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json');
                echo json_encode(['status' => 'ok', 'message' => t('admin.rate_order_updated')]);
                exit;
            }
            $message = t('admin.rate_order_updated');
            $messageType = 'success';
        }
    }

    if ($_POST['action'] === 'set_chart_defaults' && isset($_POST['chart_currency']) && isset($_POST['chart_days'])) {
        $chartCurrency = normalizeCurrencyCode(trim($_POST['chart_currency']));
        $chartDays = max(1, min(3650, (int) $_POST['chart_days']));
        if ($chartCurrency !== null && Database::queryOne('SELECT id FROM currencies WHERE code = ? AND is_active = 1', [$chartCurrency])) {
            Database::query(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                ['chart_default_currency', $chartCurrency, $chartCurrency]
            );
            Database::query(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                ['chart_default_days', (string) $chartDays, (string) $chartDays]
            );
            $message = t('admin.chart_defaults_updated');
            $messageType = 'success';
        }
    }

    if ($_POST['action'] === 'save_widget_config' && isset($_POST['widget_config'])) {
        $widgetConfig = json_decode($_POST['widget_config'], true);
        if (is_array($widgetConfig)) {
            $json = json_encode($widgetConfig, JSON_UNESCAPED_UNICODE);
            Database::query(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                ['widget_config', $json, $json]
            );
            // If AJAX request, respond JSON
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json');
                echo json_encode(['status' => 'ok', 'message' => t('admin.widget_config_updated')]);
                exit;
            }
            $message = t('admin.widget_config_updated');
            $messageType = 'success';
        }
    }

    if ($_POST['action'] === 'set_retention_days' && isset($_POST['retention_days'])) {
        $retDays = max(30, min(3650, (int) $_POST['retention_days']));
        Database::query(
            'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
            ['rate_history_retention_days', (string) $retDays, (string) $retDays]
        );
        $message = t('admin.retention_updated');
        $messageType = 'success';
    }

    if ($_POST['action'] === 'toggle_noindex') {
        $currentNoindex = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['site_noindex']);
        $newValue = ($currentNoindex && ($currentNoindex['value'] ?? '0') === '1') ? '0' : '1';
        Database::query(
            'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
            ['site_noindex', $newValue, $newValue]
        );
        $message = t('admin.noindex_updated');
        $messageType = 'success';
    }

    if ($_POST['action'] === 'save_deposit_rate' && isset($_POST['deposit_interest_rate'])) {
        $depositRate = max(0, min(200, (float) $_POST['deposit_interest_rate']));
        Database::query(
            'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
            ['deposit_interest_rate', (string) $depositRate, (string) $depositRate]
        );
        $message = t('admin.deposit_rate_updated');
        $messageType = 'success';
    }

    if ($_POST['action'] === 'toggle_deposit_comparison') {
        $currentValue = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['deposit_comparison_enabled']);
        $newValue = ($currentValue && ($currentValue['value'] ?? '1') === '1') ? '0' : '1';
        Database::query(
            'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
            ['deposit_comparison_enabled', $newValue, $newValue]
        );
        $message = t('admin.deposit_comparison_toggled');
        $messageType = 'success';
    }

    if ($_POST['action'] === 'toggle_layout_default') {
        $currentLayout = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['layout_fullwidth_default']);
        $newValue = ($currentLayout && ($currentLayout['value'] ?? '0') === '1') ? '0' : '1';
        Database::query(
            'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
            ['layout_fullwidth_default', $newValue, $newValue]
        );
        $message = t('admin.layout_default_toggled');
        $messageType = 'success';
    }

    if ($_POST['action'] === 'save_openrouter_settings') {
        $orApiKey = trim((string) ($_POST['openrouter_api_key'] ?? ''));
        $orModel = trim((string) ($_POST['openrouter_model'] ?? ''));
        $orKeyOk = $orApiKey === '' || (strlen($orApiKey) <= 500 && preg_match('/^[a-zA-Z0-9_\-:.]+$/', $orApiKey));
        $orModelOk = $orModel === '' || preg_match('/^[a-zA-Z0-9._\/-]{3,120}$/', $orModel);

        if ($orApiKey !== '' && $orKeyOk) {
            $encryptedKey = encryptSettingValue($orApiKey);
            Database::query(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                ['openrouter_api_key', $encryptedKey, $encryptedKey]
            );
        }

        if ($orModel !== '' && $orModelOk) {
            Database::query(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                ['openrouter_model', $orModel, $orModel]
            );
        }

        $orAllSaved = $orKeyOk && $orModelOk;
        $message = t($orAllSaved ? 'admin.openrouter_settings_saved' : 'admin.partly_saved');
        $messageType = $orAllSaved ? 'success' : 'error';
    }

    if ($_POST['action'] === 'save_inflation_settings') {
        $infRaw = str_replace(',', '.', trim((string) ($_POST['inflation_annual_rate'] ?? '')));
        $infRate = is_numeric($infRaw) ? (float) $infRaw : -1.0; // empty or text must not save 0
        $infLocked = isset($_POST['inflation_locked']);

        if ($infRate >= 0 && $infRate <= 500) {
            InflationProvider::setRate($infRate, 'manual');
            InflationProvider::setLocked($infLocked);
            $message = t('admin.inflation_settings_saved');
            $messageType = 'success';
        } else {
            $message = t('admin.inflation_settings_error');
            $messageType = 'error';
        }
    }

    if ($_POST['action'] === 'save_inflation_monthly') {
        $imSource = (string) ($_POST['inflation_source'] ?? '');
        $imPeriod = trim((string) ($_POST['inflation_period'] ?? ''));
        $imRateRaw = str_replace(',', '.', trim((string) ($_POST['inflation_monthly_rate'] ?? '')));

        if (
            in_array($imSource, InflationProvider::SOURCES, true)
            && InflationProvider::isValidPeriod($imPeriod)
            && is_numeric($imRateRaw)
            && (float) $imRateRaw > -50
            && (float) $imRateRaw < 100
        ) {
            InflationProvider::setMonthlyRate($imSource, $imPeriod, (float) $imRateRaw);
            $message = t('admin.inflation_monthly_saved', ['source' => strtoupper($imSource), 'period' => $imPeriod]);
            $messageType = 'success';
        } else {
            $message = t('admin.inflation_monthly_error');
            $messageType = 'error';
        }
    }

    if ($_POST['action'] === 'save_leverage_settings') {
        $leverageEnabled = isset($_POST['leverage_enabled']) ? '1' : '0';
        $leverageAiEnabled = isset($_POST['leverage_ai_enabled']) ? '1' : '0';
        $leverageAiModel = trim((string) ($_POST['leverage_ai_model'] ?? ''));
        $leverageCheckInterval = max(5, (int) ($_POST['leverage_check_interval_minutes'] ?? 15));
        $leverageCooldown = max(15, (int) ($_POST['leverage_cooldown_minutes'] ?? 60));
        $sendgridEnabled = isset($_POST['sendgrid_enabled']) ? '1' : '0';
        $sendgridApiKey = trim((string) ($_POST['sendgrid_api_key'] ?? ''));
        $sendgridFromEmail = trim((string) ($_POST['sendgrid_from_email'] ?? ''));
        $sendgridFromName = trim((string) ($_POST['sendgrid_from_name'] ?? ''));
        $leverageNotifyEmailsRaw = trim((string) ($_POST['leverage_notify_emails'] ?? ''));

        $upsertSettings = [
            'leverage_enabled' => $leverageEnabled,
            'leverage_ai_enabled' => $leverageAiEnabled,
            'leverage_check_interval_minutes' => (string) $leverageCheckInterval,
            'leverage_cooldown_minutes' => (string) $leverageCooldown,
            'sendgrid_enabled' => $sendgridEnabled,
        ];

        $levSkipped = false;

        // AI model
        $levSkipped = $levSkipped || ($leverageAiModel !== '' && !preg_match('/^[a-zA-Z0-9._\/-]{3,120}$/', $leverageAiModel));
        if ($leverageAiModel !== '' && preg_match('/^[a-zA-Z0-9._\/-]{3,120}$/', $leverageAiModel)) {
            $upsertSettings['leverage_ai_model'] = $leverageAiModel;
        }

        // SendGrid API key — encrypt if non-empty, skip if empty (don't overwrite)
        $levSkipped = $levSkipped || strlen($sendgridApiKey) > 500;
        if ($sendgridApiKey !== '' && strlen($sendgridApiKey) <= 500) {
            $upsertSettings['sendgrid_api_key'] = encryptSettingValue($sendgridApiKey);
        }

        // SendGrid from email — validate
        $levSkipped = $levSkipped || ($sendgridFromEmail !== '' && !filter_var($sendgridFromEmail, FILTER_VALIDATE_EMAIL));
        if ($sendgridFromEmail !== '' && filter_var($sendgridFromEmail, FILTER_VALIDATE_EMAIL)) {
            $upsertSettings['sendgrid_from_email'] = $sendgridFromEmail;
        }

        // SendGrid from name
        if ($sendgridFromName !== '') {
            $upsertSettings['sendgrid_from_name'] = substr($sendgridFromName, 0, 100);
        }

        // Notification emails — comma-separated → JSON array, validate each, max 10
        if ($leverageNotifyEmailsRaw !== '') {
            $emailParts = array_filter(array_map('trim', explode(',', $leverageNotifyEmailsRaw)), static fn(string $part): bool => $part !== '');
            $validEmails = [];
            foreach ($emailParts as $emailPart) {
                if ($emailPart !== '' && filter_var($emailPart, FILTER_VALIDATE_EMAIL) && count($validEmails) < 10) {
                    $validEmails[] = $emailPart;
                }
            }
            $levSkipped = $levSkipped || count($validEmails) < count($emailParts);
            // A typo in the only address must not empty the saved list
            if ($validEmails !== []) {
                $upsertSettings['leverage_notify_emails'] = json_encode($validEmails, JSON_UNESCAPED_UNICODE);
            }
        } else {
            $upsertSettings['leverage_notify_emails'] = json_encode([], JSON_UNESCAPED_UNICODE);
        }

        foreach ($upsertSettings as $settKey => $settVal) {
            Database::query(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                [$settKey, $settVal, $settVal]
            );
        }

        // Telegram
        $telegramEnabledPost = isset($_POST['telegram_enabled']) ? '1' : '0';
        Database::query(
            'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
            ['telegram_enabled', $telegramEnabledPost, $telegramEnabledPost]
        );

        if (!empty($_POST['telegram_bot_token'])) {
            $token = trim($_POST['telegram_bot_token']);
            // Only update if not the masked placeholder
            if ($token !== '••••••••' && strpos($token, '•') === false) {
                $encToken = encryptSettingValue($token);
                Database::query(
                    'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                    ['telegram_bot_token', $encToken, $encToken]
                );
            }
        }

        if (isset($_POST['telegram_chat_id'])) {
            $telegramChatIdPost = trim($_POST['telegram_chat_id']);
            Database::query(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                ['telegram_chat_id', $telegramChatIdPost, $telegramChatIdPost]
            );
        }

        // Webhook
        $webhookEnabledPost = isset($_POST['webhook_enabled']) ? '1' : '0';
        Database::query(
            'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
            ['webhook_enabled', $webhookEnabledPost, $webhookEnabledPost]
        );

        // Backtesting
        $backtestingEnabledPost = isset($_POST['backtesting_enabled']) ? '1' : '0';
        Database::query(
            'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
            ['backtesting_enabled', $backtestingEnabledPost, $backtestingEnabledPost]
        );

        $backtestingDefaultSourcePost = $_POST['backtesting_default_source'] ?? 'rate_history';
        Database::query(
            'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
            ['backtesting_default_source', $backtestingDefaultSourcePost, $backtestingDefaultSourcePost]
        );

        if (!empty($_POST['backtesting_metals_dev_api_key'])) {
            $key = trim($_POST['backtesting_metals_dev_api_key']);
            if ($key !== '••••••••' && strpos($key, '•') === false) {
                $encKey = encryptSettingValue($key);
                Database::query(
                    'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                    ['backtesting_metals_dev_api_key', $encKey, $encKey]
                );
            }
        }

        if (!empty($_POST['backtesting_exchangerate_host_api_key'])) {
            $key = trim($_POST['backtesting_exchangerate_host_api_key']);
            if ($key !== '••••••••' && strpos($key, '•') === false) {
                $encKey = encryptSettingValue($key);
                Database::query(
                    'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                    ['backtesting_exchangerate_host_api_key', $encKey, $encKey]
                );
            }
        }

        // Weekly Report
        $weeklyReportEnabledPost = isset($_POST['weekly_report_enabled']) ? '1' : '0';
        Database::query(
            'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
            ['leverage_weekly_report_enabled', $weeklyReportEnabledPost, $weeklyReportEnabledPost]
        );

        $allowedDays = ['monday','tuesday','wednesday','thursday','friday','saturday','sunday'];
        $weeklyReportDayPost = strtolower(trim($_POST['weekly_report_day'] ?? 'monday'));
        if (in_array($weeklyReportDayPost, $allowedDays, true)) {
            Database::query(
                'INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?',
                ['leverage_weekly_report_day', $weeklyReportDayPost, $weeklyReportDayPost]
            );
        }

        $message = t($levSkipped ? 'admin.partly_saved' : 'admin.leverage.saved');
        $messageType = $levSkipped ? 'error' : 'success';
    }

    if ($_POST['action'] === 'test_leverage_email') {
        require_once __DIR__ . '/includes/SendGridMailer.php';
        $notifyEmails = SendGridMailer::getNotifyEmails();
        if (empty($notifyEmails)) {
            $message = t('admin.leverage.test_email_error', ['error' => 'No notification recipients configured']);
            $messageType = 'error';
        } else {
            $testSubject = '[Cybokron] Test Email';
            $testTimestamp = date('Y-m-d H:i:s');
            $testHtml = '<p>This is a test email from Cybokron Leverage system.</p><p>Timestamp: ' . htmlspecialchars($testTimestamp) . '</p>';
            $testText = 'This is a test email from Cybokron Leverage system. Timestamp: ' . $testTimestamp;
            $result = SendGridMailer::send($notifyEmails, $testSubject, $testHtml, $testText);
            if ($result['success']) {
                $message = t('admin.leverage.test_email_success');
                $messageType = 'success';
            } else {
                $message = t('admin.leverage.test_email_error', ['error' => $result['error']]);
                $messageType = 'error';
            }
        }
    }

    if ($_POST['action'] === 'test_telegram') {
        require_once __DIR__ . '/includes/TelegramNotifier.php';
        $telegram = new TelegramNotifier(Database::getInstance());
        $result = $telegram->sendTestMessage();
        if ($result['success']) {
            $message = t('admin.leverage.telegram_test_success');
            $messageType = 'success';
        } else {
            $message = t('admin.leverage.telegram_test_fail') . ': ' . $result['error'];
            $messageType = 'error';
        }
    }

    if ($_POST['action'] === 'test_leverage_signal_buy' || $_POST['action'] === 'test_leverage_signal_sell') {
        require_once __DIR__ . '/includes/LeverageEngine.php';
        $dir = $_POST['action'] === 'test_leverage_signal_buy' ? 'buy' : 'sell';
        $result = LeverageEngine::sendTestSignal($dir);
        if ($result['success']) {
            $message = t('admin.leverage.test_signal_success', ['direction' => $dir === 'buy' ? t('leverage.email.signal_buy') : t('leverage.email.signal_sell')]);
            $messageType = 'success';
        } else {
            $message = t('admin.leverage.test_email_error', ['error' => $result['error'] ?? 'Unknown error']);
            $messageType = 'error';
        }
    }

    if (!in_array($_POST['action'], ['update_rates', 'toggle_bank', 'toggle_currency', 'toggle_homepage', 'set_default_bank', 'update_rate_order', 'set_chart_defaults', 'save_widget_config', 'toggle_noindex', 'set_retention_days', 'save_deposit_rate', 'toggle_deposit_comparison', 'save_openrouter_settings', 'save_inflation_settings', 'save_inflation_monthly', 'toggle_layout_default', 'save_leverage_settings', 'test_leverage_email', 'test_leverage_signal_buy', 'test_leverage_signal_sell', 'test_telegram'], true)) {
        header('Location: admin.php?section=' . $section);
        exit;
    }
}

$banks = Database::query('SELECT id, name, slug, is_active, last_scraped_at FROM banks ORDER BY name');
$currencies = Database::query('SELECT id, code, name_tr, name_en, is_active, type FROM currencies ORDER BY code');
$users = Database::query('SELECT id, username, role, is_active, created_at FROM users ORDER BY username');

$allRates = Database::query('
    SELECT 
        r.id,
        r.show_on_homepage,
        r.display_order,
        r.buy_rate,
        r.sell_rate,
        r.scraped_at,
        c.code AS currency_code,
        c.name_tr AS currency_name_tr,
        c.name_en AS currency_name_en,
        b.name AS bank_name,
        b.slug AS bank_slug
    FROM rates r
    JOIN currencies c ON c.id = r.currency_id
    JOIN banks b ON b.id = r.bank_id
    WHERE b.is_active = 1 AND c.is_active = 1
    ORDER BY r.display_order ASC, b.name, c.code
');

$activeCurrencies = Database::query('SELECT code, name_tr, name_en FROM currencies WHERE is_active = 1 ORDER BY code');
$lastRateUpdate = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['last_rate_update']);
$defaultBank = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['default_bank']);
$defaultBankValue = $defaultBank['value'] ?? 'all';
$chartDefaultCurrency = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['chart_default_currency']);
$chartDefaultCurrencyValue = $chartDefaultCurrency['value'] ?? 'USD';
$chartDefaultDays = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['chart_default_days']);
$chartDefaultDaysValue = (int) ($chartDefaultDays['value'] ?? 30);
$retentionDaysRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['rate_history_retention_days']);
$retentionDaysValue = (int) ($retentionDaysRow['value'] ?? (defined('RATE_HISTORY_RETENTION_DAYS') ? RATE_HISTORY_RETENTION_DAYS : 1825));
$depositRateRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['deposit_interest_rate']);
$depositRateValue = $depositRateRow ? (float) $depositRateRow['value'] : 40.0;
$depositComparisonRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['deposit_comparison_enabled']);
$isDepositComparisonEnabled = !$depositComparisonRow || ($depositComparisonRow['value'] ?? '1') === '1';
$currentLocale = getAppLocale();
$csrfToken = getCsrfToken();
$version = getAppVersion();

// Widget configuration
$widgetConfigRaw = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['widget_config']);
$defaultWidgets = [
    ['id' => 'bank_selector', 'visible' => true, 'order' => 0],
    ['id' => 'converter', 'visible' => true, 'order' => 1],
    ['id' => 'widgets', 'visible' => true, 'order' => 2],
    ['id' => 'chart', 'visible' => true, 'order' => 3],
    ['id' => 'rates', 'visible' => true, 'order' => 4],
];
$widgetConfig = $defaultWidgets;
if (!empty($widgetConfigRaw['value'])) {
    $parsed = json_decode($widgetConfigRaw['value'], true);
    if (is_array($parsed)) {
        $widgetConfig = $parsed;
    }
}
usort($widgetConfig, fn($a, $b) => ($a['order'] ?? 0) <=> ($b['order'] ?? 0));

// Leverage settings
$leverageEnabledRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['leverage_enabled']);
$leverageEnabledVal = $leverageEnabledRow ? $leverageEnabledRow['value'] : (defined('LEVERAGE_ENABLED') ? (LEVERAGE_ENABLED ? '1' : '0') : '0');
$leverageAiEnabledRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['leverage_ai_enabled']);
$leverageAiEnabledVal = $leverageAiEnabledRow ? $leverageAiEnabledRow['value'] : (defined('LEVERAGE_AI_ENABLED') ? (LEVERAGE_AI_ENABLED ? '1' : '0') : '0');
$leverageAiModelRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['leverage_ai_model']);
$leverageAiModelVal = trim($leverageAiModelRow['value'] ?? '');
if ($leverageAiModelVal === '') {
    $leverageAiModelVal = defined('LEVERAGE_AI_MODEL') ? trim((string) LEVERAGE_AI_MODEL) : 'google/gemini-3.1-pro-preview';
}
$leverageCheckIntervalRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['leverage_check_interval_minutes']);
$leverageCheckIntervalVal = (int) ($leverageCheckIntervalRow['value'] ?? (defined('LEVERAGE_CHECK_INTERVAL_MINUTES') ? LEVERAGE_CHECK_INTERVAL_MINUTES : 15));
$leverageCooldownRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['leverage_cooldown_minutes']);
$leverageCooldownVal = (int) ($leverageCooldownRow['value'] ?? (defined('LEVERAGE_COOLDOWN_MINUTES') ? LEVERAGE_COOLDOWN_MINUTES : 60));
$sendgridEnabledRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['sendgrid_enabled']);
$sendgridEnabledVal = $sendgridEnabledRow ? $sendgridEnabledRow['value'] : (defined('SENDGRID_ENABLED') ? (SENDGRID_ENABLED ? '1' : '0') : '0');
$sendgridApiKeyRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['sendgrid_api_key']);
$sendgridApiKeyDbVal = trim($sendgridApiKeyRow['value'] ?? '');
$sendgridApiKeyExists = false;
$sendgridApiKeyMasked = '';
if ($sendgridApiKeyDbVal !== '') {
    $decrypted = decryptSettingValue($sendgridApiKeyDbVal);
    if ($decrypted !== '') {
        $sendgridApiKeyExists = true;
        $sendgridApiKeyMasked = str_repeat('•', 8) . substr($decrypted, -4);
    }
} elseif (defined('SENDGRID_API_KEY') && trim((string) SENDGRID_API_KEY) !== '') {
    $sendgridApiKeyExists = true;
    $configKey = trim((string) SENDGRID_API_KEY);
    $sendgridApiKeyMasked = str_repeat('•', 8) . substr($configKey, -4);
}
$sendgridFromEmailRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['sendgrid_from_email']);
$sendgridFromEmailVal = trim($sendgridFromEmailRow['value'] ?? '');
if ($sendgridFromEmailVal === '') {
    $sendgridFromEmailVal = defined('SENDGRID_FROM_EMAIL') ? trim((string) SENDGRID_FROM_EMAIL) : '';
}
$sendgridFromNameRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['sendgrid_from_name']);
$sendgridFromNameVal = trim($sendgridFromNameRow['value'] ?? '');
if ($sendgridFromNameVal === '') {
    $sendgridFromNameVal = defined('SENDGRID_FROM_NAME') ? trim((string) SENDGRID_FROM_NAME) : 'Cybokron';
}
$leverageNotifyEmailsRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['leverage_notify_emails']);
$leverageNotifyEmailsJson = trim($leverageNotifyEmailsRow['value'] ?? '');
$leverageNotifyEmailsList = [];
if ($leverageNotifyEmailsJson !== '') {
    $decoded = json_decode($leverageNotifyEmailsJson, true);
    if (is_array($decoded)) {
        $leverageNotifyEmailsList = array_filter($decoded, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
    }
}
$leverageNotifyEmailsDisplay = implode(', ', $leverageNotifyEmailsList);

// Telegram
$telegramEnabledRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['telegram_enabled']);
$telegramEnabled = $telegramEnabledRow ? $telegramEnabledRow['value'] : (defined('LEVERAGE_TELEGRAM_ENABLED') ? (LEVERAGE_TELEGRAM_ENABLED ? '1' : '0') : '0');
$telegramBotTokenRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['telegram_bot_token']);
$telegramBotToken = trim($telegramBotTokenRow['value'] ?? '');
$telegramBotTokenMasked = !empty($telegramBotToken) ? '••••••••' : '';
$telegramChatIdRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['telegram_chat_id']);
$telegramChatId = trim($telegramChatIdRow['value'] ?? '');
if ($telegramChatId === '' && defined('ALERT_TELEGRAM_CHAT_ID')) {
    $telegramChatId = (string) ALERT_TELEGRAM_CHAT_ID;
}

// Webhook
$webhookEnabledRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['webhook_enabled']);
$webhookEnabled = $webhookEnabledRow ? $webhookEnabledRow['value'] : (defined('LEVERAGE_WEBHOOK_ENABLED') ? (LEVERAGE_WEBHOOK_ENABLED ? '1' : '0') : '0');

// Backtesting
$backtestingEnabledRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['backtesting_enabled']);
$backtestingEnabled = $backtestingEnabledRow ? $backtestingEnabledRow['value'] : (defined('BACKTESTING_ENABLED') ? (BACKTESTING_ENABLED ? '1' : '0') : '1');
$backtestingDefaultSourceRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['backtesting_default_source']);
$backtestingDefaultSource = trim($backtestingDefaultSourceRow['value'] ?? '');
if ($backtestingDefaultSource === '') {
    $backtestingDefaultSource = defined('BACKTESTING_DEFAULT_SOURCE') ? BACKTESTING_DEFAULT_SOURCE : 'rate_history';
}
$backtestingMetalsDevKeyRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['backtesting_metals_dev_api_key']);
$backtestingMetalsDevKey = trim($backtestingMetalsDevKeyRow['value'] ?? '');
$backtestingMetalsDevKeyMasked = !empty($backtestingMetalsDevKey) ? '••••••••' : '';
$backtestingExchangeRateHostKeyRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['backtesting_exchangerate_host_api_key']);
$backtestingExchangeRateHostKey = trim($backtestingExchangeRateHostKeyRow['value'] ?? '');
$backtestingExchangeRateHostKeyMasked = !empty($backtestingExchangeRateHostKey) ? '••••••••' : '';

// Weekly Report
$weeklyReportEnabledRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['leverage_weekly_report_enabled']);
$weeklyReportEnabled = $weeklyReportEnabledRow ? $weeklyReportEnabledRow['value'] : (defined('LEVERAGE_WEEKLY_REPORT_ENABLED') ? (LEVERAGE_WEEKLY_REPORT_ENABLED ? '1' : '0') : '0');
$weeklyReportDayRow = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['leverage_weekly_report_day']);
$weeklyReportDay = trim($weeklyReportDayRow['value'] ?? '');
if ($weeklyReportDay === '') {
    $weeklyReportDay = defined('LEVERAGE_WEEKLY_REPORT_DAY') ? LEVERAGE_WEEKLY_REPORT_DAY : 'monday';
}

$widgetLabels = [
    'bank_selector' => t('admin.widget_bank_selector'),
    'converter' => t('admin.widget_converter'),
    'widgets' => t('admin.widget_summary'),
    'chart' => t('admin.widget_chart'),
    'rates' => t('admin.widget_rates'),
];

// Collect unique bank names for filter
$bankNames = [];
foreach ($allRates as $r) {
    $bankNames[$r['bank_slug']] = $r['bank_name'];
}

define('CYBOKRON_VIEW', $section);
$viewCss = [];
$viewScripts = [];
$viewDialogs = '';
ob_start();
require __DIR__ . '/includes/views/admin/' . $section . '.php';
$viewHtml = ob_get_clean();

ui_page_start([
    'title' => t('admin.title'),
    'description' => t('seo.admin_description'),
    'page' => 'admin.php',
    'active' => 'admin',
    'css' => $viewCss,
]);
echo ui_head(t('admin.title'));
echo ui_flash($message, $messageType);
?>
        <div class="adm">
            <div>
                <nav class="side" aria-label="<?= ui_e(t('admin.title')) ?>">
<?php foreach ($adminSections as $key => [$label, $icon]): ?>
                    <a href="admin.php?section=<?= $key ?>"<?= $key === $section ? ' aria-current="page"' : '' ?>><?= ui_icon($icon) . $label ?></a>
<?php endforeach; ?>
                </nav>
                <form class="m-only" method="get" action="admin.php"><?= ui_select(t('admin.nav.section'), array_combine(array_keys($adminSections), array_column($adminSections, 0)), $section, ['name' => 'section', 'data-goto' => true]) ?></form>
            </div>
            <div class="stack" style="gap:20px"><?= $viewHtml ?></div>
        </div>
<?php
ui_page_end($viewScripts, $viewDialogs);
