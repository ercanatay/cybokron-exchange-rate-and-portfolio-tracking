<?php
/**
 * Dialogs on both leverage views: glossary (data-open="glossary") and backtest (openBacktestModal(RULE_ID)
 * or data-open="backtest"). Runs after the view, so scripts are appended here.
 * Uses from leverage.php: $rules, $currencies, $backtestResult, $backtestRuleId, $message, $messageType
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/BacktestEngine.php';
require_once __DIR__ . '/shared.php';

if (!in_array('v/leverage-history.js', $viewScripts, true)) {
    $viewScripts[] = 'v/leverage-history.js';
}

/* ─── Glossary ─── */
$glossaryBody = '';
foreach ([
    'basics' => ['leverage', 'signal', 'reference_price', 'update_reference', 'source_type'],
    'thresholds' => ['buy_threshold', 'sell_threshold', 'weak_threshold'],
    'peak' => ['trailing_stop', 'peak_price', 'cooldown', 'direction_lock'],
    'tools' => ['ai_analysis', 'backtest', 'webhook'],
] as $glossaryGroup => $glossaryTerms) {
    $glossaryBody .= '<section class="' . ($glossaryBody === '' ? 'stack' : 'sec') . '"><h3 class="levh-grp">' . t('leverage.glossary.group.' . $glossaryGroup) . '</h3><dl class="levh-terms">';
    foreach ($glossaryTerms as $glossaryTerm) {
        $glossaryBody .= '<div><dt>' . t('leverage.glossary.' . $glossaryTerm) . '</dt><dd>' . t('leverage.glossary.' . $glossaryTerm . '_desc') . '</dd></div>';
    }
    $glossaryBody .= '</dl></section>';
}

echo ui_dialog('glossary', t('leverage.glossary.title'), $glossaryBody, [
    'class' => 'wide',
    'foot' => ui_btn(t('ui.close'), '', null, ['data-close' => true]),
]);

/* ─── Backtest ─── */
$levhEngine = new BacktestEngine(Database::getInstance());
$levhRun = null;
if (!empty($backtestResult['backtest_id'])) {
    $levhRun = $levhEngine->getBacktest((int) $backtestResult['backtest_id']);
}
$levhRules = array_column($rules, null, 'id');
$levhRuleId = (int) $backtestRuleId;
$levhLastDay = date('Y-m-d');
$levhErrors = [
    'rule' => $levhError(['Rule not found' => 'leverage.backtest.error_rule']),
    'from' => $levhError(['Invalid date_from' => 'leverage.backtest.error_date', 'date_from must be before' => 'leverage.backtest.error_order', 'Date range exceeds' => 'leverage.backtest.error_range']),
    'to' => $levhError(['Invalid date_to' => 'leverage.backtest.error_date', 'date_to cannot be in the future' => 'leverage.backtest.error_future']),
];
$levhSourceError = $levhError(['Failed to fetch price data' => 'leverage.backtest.error_source', 'Invalid data source' => 'leverage.backtest.error_source']);
$levhNoData = $levhError(['No price data available' => 'leverage.backtest.no_data']);
$levhOpen = !empty($backtestResult['success']) || implode('', $levhErrors) . $levhSourceError . $levhNoData !== '';

if (!$levhEngine->isEnabled()) {
    $levhBody = ui_note(t('leverage.backtest.disabled'), 'info', null, ui_btn(t('admin.title'), 'sm', null, ['href' => 'admin.php?section=leverage']));
} elseif (!$rules) {
    $levhBody = ui_note(t('leverage.backtest.no_rules'), 'info', null, ui_btn(t('leverage.history.go_rules'), 'sm', null, ['href' => 'leverage.php']));
} else {
    $levhOptions = [];
    foreach ($rules as $levhRule) {
        $levhOptions[(int) $levhRule['id']] = ui_e($levhRule['name'] . ' (' . $levhRule['currency_code'] . ')');
    }
    $levhBody = '<form method="POST" class="levh-run" id="backtest-form" data-draft>' . ui_hidden(['action' => 'run_backtest'])
        . ui_select(t('leverage.history.rule'), $levhOptions, $levhRuleId, ['name' => 'rule_id', 'id' => 'backtest_rule_id', 'required' => true], '', $levhErrors['rule'])
        . ui_select(t('leverage.backtest.source'), [
            'rate_history' => t('admin.leverage.backtesting_source_rate_history'),
            'metals_dev' => t('admin.leverage.backtesting_source_metals_dev'),
            'exchangerate_host' => t('admin.leverage.backtesting_source_exchangerate_host'),
        ], $levhRun['data_source'] ?? 'rate_history', ['name' => 'source', 'id' => 'backtest_source'])
        . ui_input(t('leverage.backtest.date_from'), ['type' => 'date', 'name' => 'date_from', 'id' => 'backtest_date_from', 'required' => true, 'value' => $levhRun['date_from'] ?? date('Y-m-d', strtotime('-30 days'))], '', $levhErrors['from'])
        . ui_input(t('leverage.backtest.date_to'), ['type' => 'date', 'name' => 'date_to', 'id' => 'backtest_date_to', 'required' => true, 'max' => $levhLastDay, 'value' => $levhRun['date_to'] ?? $levhLastDay], '', $levhErrors['to'])
        . ui_btn(t('leverage.backtest.run'), 'pri', 'play', ['type' => 'submit', 'data-busy' => $levhPlain(t('leverage.backtest.running'))])
        . '<p class="hint">' . t('leverage.backtest.hint') . '</p></form>'
        . '<div id="backtest-busy" hidden>' . ui_note(t('leverage.backtest.running_text'), 'info', 'clock') . '</div>';
}

// A result or message belongs to one run; the script hides it when the dialog opens for another rule.
$levhBody .= '<div class="stack" id="backtest-output" data-rule="' . $levhRuleId . '">';
if ($levhSourceError !== '') {
    $levhBody .= ui_note($levhSourceError, 'loss');
} elseif ($levhNoData !== '') {
    $levhBody .= ui_empty('chart', $levhNoData, t('leverage.backtest.no_data_text'));
}

if (!empty($backtestResult['success'])) {
    $levhSum = $backtestResult['summary'];
    $levhTotal = (int) $levhSum['total_signals'];
    $levhTrades = (int) ($levhSum['completed_trades'] ?? 0);
    $levhReturn = (float) $levhSum['total_return_pct'];
    $levhDrop = (float) $levhSum['max_drawdown_pct'];
    $levhGap = (float) ($levhSum['avg_signal_interval_days'] ?? 0);
    $levhData = json_decode((string) ($levhRun['result_data'] ?? ''), true);
    $levhSignals = is_array($levhData['signals'] ?? null) ? $levhData['signals'] : [];

    // A purchase stays open until a later sell signal closes it (same pairing as BacktestEngine::calculateSummary).
    $levhHeld = 0;
    $levhRows = [];
    foreach ($levhSignals as $levhSignal) {
        $levhHeld = str_ends_with($levhSignal['direction'], 'buy') ? $levhHeld + 1 : max(0, $levhHeld - 1);
        $levhRows[] = ['<span class="hi">' . ui_date($levhSignal['date']) . '</span>', $levhEvent($levhSignal['direction'] . '_signal'), ui_money((float) $levhSignal['price']), ui_money((float) $levhSignal['reference']), ui_delta((float) $levhSignal['change_pct'])];
    }

    $levhBody .= '<section class="sec" id="backtest-result"><h3>' . t('leverage.backtest.results') . '</h3>';
    if (isset($levhRules[$levhRuleId])) {
        $levhRule = $levhRules[$levhRuleId];
        // The word joiner keeps the minus sign on the line of its number.
        $levhLimit = static fn(string $value): string => str_replace('−', "−\u{2060}", $levhPlain($levhSigned((float) $value, (float) $value == round((float) $value) ? 0 : 2)));
        $levhBody .= '<p class="levh-name"><span class="strong">' . ui_e($levhRule['name']) . '</span> <span class="muted">' . t('leverage.backtest.thresholds', [
            'asset' => $levhAsset((string) $levhRule['currency_code']),
            'buy' => $levhLimit((string) $levhRule['buy_threshold']),
            'sell' => $levhLimit((string) $levhRule['sell_threshold']),
        ]) . '</span></p>';
    }
    if ($levhTotal === 0) {
        $levhBody .= ui_note(t('leverage.backtest.no_signals'));
    } else {
        $levhPercent = $levhPlain($levhSigned($levhReturn));
        $levhVerdict = [
            $levhTotal === 1 ? t('leverage.backtest.verdict_one') : t('leverage.backtest.verdict', ['count' => $levhTotal]),
            $levhTrades === 0 ? t('leverage.backtest.verdict_no_trades') : t('leverage.backtest.verdict_trades' . ($levhTrades === 1 ? '_one' : ''), ['count' => $levhTrades, 'percent' => $levhPercent]),
        ];
        if ($levhHeld > 0) {
            $levhVerdict[] = $levhHeld === 1 ? t('leverage.backtest.verdict_open_one') : t('leverage.backtest.verdict_open', ['count' => $levhHeld]);
        }
        $levhBody .= '<p class="levh-verdict">' . implode(' ', $levhVerdict) . '</p>';
    }
    $levhBody .= ui_stats([
        [t('leverage.backtest.total_return'), $levhSigned($levhReturn), t('leverage.backtest.trades', ['count' => $levhTrades]), $levhReturn == 0 ? '' : ui_tone($levhReturn)],
        [t('leverage.backtest.win_rate'), $levhTrades > 0 ? ui_percent((float) $levhSum['win_rate_pct']) : '–', t('leverage.backtest.win_rate_text')],
        [t('leverage.backtest.max_drawdown'), $levhSigned(-$levhDrop), t('leverage.backtest.drawdown_text'), $levhDrop > 0 ? 'loss' : ''],
        [t('leverage.backtest.total_signals'), $levhTotal, $levhGap > 0 ? t('leverage.backtest.interval', ['days' => formatNumberLocalized($levhGap, 1)]) : ''],
        [t('leverage.backtest.buy_signals'), (int) $levhSum['buy_signals']],
        [t('leverage.backtest.sell_signals'), (int) $levhSum['sell_signals']],
    ]) . '</section>';
    if ($levhRows) {
        $levhBody .= '<section class="sec levh-signals"><h3>' . t('leverage.backtest.signals') . '</h3>' . ui_table([
            [t('leverage.history.date')], [t('leverage.history.event')], [t('leverage.history.price'), 'r'], [t('leverage.rules.reference'), 'r'], [t('leverage.rules.change'), 'r'],
        ], $levhRows, t('leverage.backtest.signals'), ['widths' => [20, 26, 18, 18, 18]]) . '</section>';
    }
    $levhBody .= '<p class="s muted">' . t('leverage.backtest.disclaimer') . '</p>';
}

echo ui_dialog('backtest', t('leverage.backtest.title'), $levhBody . '</div>', [
    'class' => 'wide',
    'open' => $levhOpen,
    'foot' => ui_btn(t('ui.close'), '', null, ['data-close' => true]),
]);
echo ui_data('levh-state', ['failed' => $levhFailed]);
