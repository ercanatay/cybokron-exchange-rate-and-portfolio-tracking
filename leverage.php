<?php
/**
 * leverage.php — Leverage Rule Management Page
 * Cybokron Exchange Rate & Portfolio Tracking
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/LeverageEngine.php';
require_once __DIR__ . '/includes/ui.php';
cybokron_init();
applySecurityHeaders();
ensureWebSessionStarted();
Auth::init();

if (!Auth::check() || !Auth::isAdmin()) {
    header('Location: login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? 'leverage.php'));
    exit;
}

// ─── POST Handlers ──────────────────────────────────────────────────────────
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $message = t('common.invalid_request');
        $messageType = 'error';
    }

    $action = $_POST['action'] ?? '';

    if ($messageType === '' && $action === 'create_rule') {
        try {
            LeverageEngine::create([
                'name' => trim((string) ($_POST['name'] ?? '')),
                'source_type' => trim((string) ($_POST['source_type'] ?? 'currency')),
                'source_id' => $_POST['source_id'] ?? null,
                'currency_code' => trim((string) ($_POST['currency_code'] ?? '')),
                'buy_threshold' => (float) ($_POST['buy_threshold'] ?? -15.00),
                'sell_threshold' => (float) ($_POST['sell_threshold'] ?? 30.00),
                'reference_price' => (float) ($_POST['reference_price'] ?? 0),
                'ai_enabled' => isset($_POST['ai_enabled']) ? 1 : 0,
                'strategy_context' => trim((string) ($_POST['strategy_context'] ?? '')),
                'trailing_stop_enabled' => (int) ($_POST['trailing_stop_enabled'] ?? 0),
                'trailing_stop_type' => $_POST['trailing_stop_type'] ?? 'auto',
                'trailing_stop_pct' => !empty($_POST['trailing_stop_pct']) ? (float) $_POST['trailing_stop_pct'] : null,
                'buy_threshold_weak' => !empty($_POST['buy_threshold_weak']) ? (float) $_POST['buy_threshold_weak'] : null,
                'sell_threshold_weak' => !empty($_POST['sell_threshold_weak']) ? (float) $_POST['sell_threshold_weak'] : null,
            ]);
            $message = t('leverage.message.created');
            $messageType = 'success';
        } catch (Throwable $e) {
            cybokron_log('Leverage create failed: ' . $e->getMessage(), 'ERROR');
            $message = ($e instanceof InvalidArgumentException)
                ? $e->getMessage()
                : t('leverage.message.error', ['error' => $e->getMessage()]);
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'update_rule' && !empty($_POST['rule_id'])) {
        try {
            LeverageEngine::update((int) $_POST['rule_id'], [
                'name' => trim((string) ($_POST['name'] ?? '')),
                'buy_threshold' => (float) ($_POST['buy_threshold'] ?? -15.00),
                'sell_threshold' => (float) ($_POST['sell_threshold'] ?? 30.00),
                'reference_price' => (float) ($_POST['reference_price'] ?? 0),
                'ai_enabled' => isset($_POST['ai_enabled']) ? 1 : 0,
                'strategy_context' => trim((string) ($_POST['strategy_context'] ?? '')),
                'trailing_stop_enabled' => (int) ($_POST['trailing_stop_enabled'] ?? 0),
                'trailing_stop_type' => $_POST['trailing_stop_type'] ?? 'auto',
                'trailing_stop_pct' => !empty($_POST['trailing_stop_pct']) ? (float) $_POST['trailing_stop_pct'] : null,
                'buy_threshold_weak' => !empty($_POST['buy_threshold_weak']) ? (float) $_POST['buy_threshold_weak'] : null,
                'sell_threshold_weak' => !empty($_POST['sell_threshold_weak']) ? (float) $_POST['sell_threshold_weak'] : null,
            ]);
            $message = t('leverage.message.updated');
            $messageType = 'success';
        } catch (Throwable $e) {
            cybokron_log('Leverage update failed: ' . $e->getMessage(), 'ERROR');
            $message = ($e instanceof InvalidArgumentException)
                ? $e->getMessage()
                : t('leverage.message.error', ['error' => $e->getMessage()]);
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'delete_rule' && !empty($_POST['rule_id'])) {
        try {
            LeverageEngine::delete((int) $_POST['rule_id']);
            $message = t('leverage.message.deleted');
            $messageType = 'success';
        } catch (Throwable $e) {
            cybokron_log('Leverage delete failed: ' . $e->getMessage(), 'ERROR');
            $message = t('leverage.message.error', ['error' => $e->getMessage()]);
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'pause_rule' && !empty($_POST['rule_id'])) {
        try {
            LeverageEngine::pause((int) $_POST['rule_id']);
            $message = t('leverage.message.paused');
            $messageType = 'success';
        } catch (Throwable $e) {
            cybokron_log('Leverage pause failed: ' . $e->getMessage(), 'ERROR');
            $message = t('leverage.message.error', ['error' => $e->getMessage()]);
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'resume_rule' && !empty($_POST['rule_id'])) {
        try {
            LeverageEngine::resume((int) $_POST['rule_id']);
            $message = t('leverage.message.resumed');
            $messageType = 'success';
        } catch (Throwable $e) {
            cybokron_log('Leverage resume failed: ' . $e->getMessage(), 'ERROR');
            $message = t('leverage.message.error', ['error' => $e->getMessage()]);
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'update_reference' && !empty($_POST['rule_id'])) {
        try {
            LeverageEngine::updateReference((int) $_POST['rule_id']);
            $message = t('leverage.message.reference_updated');
            $messageType = 'success';
        } catch (Throwable $e) {
            cybokron_log('Leverage update reference failed: ' . $e->getMessage(), 'ERROR');
            $message = t('leverage.message.error', ['error' => $e->getMessage()]);
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'run_backtest') {
        require_once __DIR__ . '/includes/BacktestEngine.php';
        $ruleId = (int) ($_POST['rule_id'] ?? 0);
        $source = $_POST['source'] ?? 'rate_history';
        $dateFrom = $_POST['date_from'] ?? '';
        $dateTo = $_POST['date_to'] ?? '';

        $engine = new BacktestEngine(Database::getInstance());
        if (!$engine->isEnabled()) {
            $message = 'Backtesting is disabled';
            $messageType = 'error';
        } else {
            $backtestResult = $engine->run($ruleId, $source, $dateFrom, $dateTo);
            if ($backtestResult['success']) {
                $message = t('leverage.backtest.results');
                $messageType = 'success';
                // Store backtest result in session so it survives the PRG redirect
                $_SESSION['leverage_backtest_result'] = $backtestResult;
                $_SESSION['leverage_backtest_rule_id'] = $ruleId;
            } else {
                $message = $backtestResult['error'];
                $messageType = 'error';
            }
        }
    }

    if ($messageType === '' && $action === 'create_webhook') {
        require_once __DIR__ . '/includes/LeverageWebhookDispatcher.php';
        $result = LeverageWebhookDispatcher::createWebhook([
            'name' => $_POST['webhook_name'] ?? '',
            'url' => $_POST['webhook_url'] ?? '',
            'platform' => $_POST['webhook_platform'] ?? 'generic',
        ]);
        if ($result['success']) {
            $message = t('leverage.webhook.created');
            $messageType = 'success';
        } else {
            $message = $result['error'];
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'delete_webhook') {
        require_once __DIR__ . '/includes/LeverageWebhookDispatcher.php';
        $webhookId = (int) ($_POST['webhook_id'] ?? 0);
        if (LeverageWebhookDispatcher::deleteWebhook($webhookId)) {
            $message = t('leverage.webhook.deleted');
            $messageType = 'success';
        } else {
            $message = 'Failed to delete webhook';
            $messageType = 'error';
        }
    }

    if ($messageType === '' && $action === 'toggle_webhook') {
        require_once __DIR__ . '/includes/LeverageWebhookDispatcher.php';
        $webhookId = (int) ($_POST['webhook_id'] ?? 0);
        if (LeverageWebhookDispatcher::toggleWebhook($webhookId)) {
            $message = t('leverage.webhook.toggled');
            $messageType = 'success';
        } else {
            $message = 'Failed to toggle webhook';
            $messageType = 'error';
        }
    }

    // PRG: redirect after POST
    if ($messageType !== '') {
        $_SESSION['leverage_flash'] = ['message' => $message, 'type' => $messageType];
        header('Location: leverage.php' . (($_GET['view'] ?? '') === 'history' ? '?view=history' : ''));
        exit;
    }
}

// Check for flash message from redirect
if (isset($_SESSION['leverage_flash'])) {
    $message = $_SESSION['leverage_flash']['message'] ?? '';
    $messageType = $_SESSION['leverage_flash']['type'] ?? '';
    unset($_SESSION['leverage_flash']);
}

// Recover backtest result from session (survives PRG redirect)
$backtestResult = null;
$backtestRuleId = null;
if (isset($_SESSION['leverage_backtest_result'])) {
    $backtestResult = $_SESSION['leverage_backtest_result'];
    $backtestRuleId = $_SESSION['leverage_backtest_rule_id'] ?? null;
    unset($_SESSION['leverage_backtest_result'], $_SESSION['leverage_backtest_rule_id']);
}

// ─── Data Fetch ─────────────────────────────────────────────────────────────
$rules = LeverageEngine::getAllRules();
$history = LeverageEngine::getHistory(50);
$stats = LeverageEngine::getSummaryStats();

// For modal dropdowns
$groups = Portfolio::getGroups();
$tags = Portfolio::getTags();
$currencies = Database::query('SELECT code, name_tr, name_en FROM currencies WHERE is_active = 1 ORDER BY code');

// Get current rates for each rule's currency
$currentRates = [];
$latestRates = getLatestRates(null, null, true);
foreach ($latestRates as $lr) {
    $code = strtoupper($lr['currency_code'] ?? '');
    $sell = (float) ($lr['sell_rate'] ?? 0);
    if ($code !== '' && $sell > 0 && (!isset($currentRates[$code]) || $sell > $currentRates[$code])) {
        $currentRates[$code] = $sell;
    }
}

$csrfToken = getCsrfToken();
$currentLocale = getAppLocale();
$availableLocales = getAvailableLocales();
$version = getAppVersion();
$newTabText = t('common.opens_new_tab');

$view = ($_GET['view'] ?? '') === 'history' ? 'history' : 'rules';
define('CYBOKRON_VIEW', $view);
$viewCss = [];
$viewScripts = [];
$viewDialogs = '';
$headActions = '';
ob_start();
require __DIR__ . '/includes/views/leverage/' . $view . '.php';
$viewHtml = ob_get_clean();
ob_start();
require __DIR__ . '/includes/views/leverage/glossary.php';
$viewDialogs .= ob_get_clean();

ui_page_start([
    'title' => t('leverage.page_title'),
    'page' => 'leverage.php',
    'active' => 'leverage',
    'css' => array_values(array_unique([...$viewCss, 'levh'])),
]);
echo ui_head(t('nav.leverage'), t('leverage.subtitle'), $headActions);
echo ui_tabs(['rules' => [t('leverage.nav.rules'), 'leverage.php'], 'history' => [t('leverage.nav.history'), 'leverage.php?view=history']], $view, t('nav.leverage'));
// The engines answer in English; views match on that text, so it is translated only here
foreach ([
    'Backtesting is disabled' => 'leverage.backtest.disabled',
    'Rule not found' => 'leverage.backtest.error_rule',
    'Invalid date' => 'leverage.backtest.error_date',
    'date_from must be before' => 'leverage.backtest.error_order',
    'Date range exceeds' => 'leverage.backtest.error_range',
    'date_to cannot be in the future' => 'leverage.backtest.error_future',
    'Failed to fetch price data' => 'leverage.backtest.error_source',
    'Invalid data source' => 'leverage.backtest.error_source',
    'No price data available' => 'leverage.backtest.error_no_data',
    'Webhook name' => 'leverage.webhook.error_name',
    'Invalid URL format' => 'leverage.webhook.error_format',
    'Only HTTPS' => 'leverage.webhook.error_https',
    'Private/reserved' => 'leverage.webhook.error_local',
    'URL too long' => 'leverage.webhook.error_long',
    'Failed to delete webhook' => 'leverage.webhook.error_action',
    'Failed to toggle webhook' => 'leverage.webhook.error_action',
    'No current rate available' => 'leverage.error.no_rate',
] as $english => $key) {
    if ($messageType === 'error' && str_contains($message, $english)) {
        $message = t($key);
        break;
    }
}
echo ui_flash($message, $messageType);
echo $viewHtml;
ui_page_end($viewScripts, $viewDialogs);
