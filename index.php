<?php
/**
 * index.php — Main Dashboard
 * Cybokron Exchange Rate & Portfolio Tracking
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/ui.php';
cybokron_init();
applySecurityHeaders();
ensureWebSessionStarted();
Auth::init();

// Handle manual rate update
$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_rates') {
    if (!Auth::check() || !Auth::isAdmin()) {
        header('Location: index.php');
        exit;
    }
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        header('Location: index.php');
        exit;
    }
    
    $result = executeRateUpdate();
    if ($result['success']) {
        $message = t('admin.rates_updated_success');
        $messageType = 'success';
    } else {
        $message = t('admin.rates_updated_error');
        $messageType = 'error';
    }
}

// Get default bank from settings
$defaultBankSetting = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['default_bank']);
$defaultBank = $defaultBankSetting['value'] ?? 'all';

// Get selected bank from query parameter (or use default)
$selectedBank = is_string($_GET['bank'] ?? null) ? $_GET['bank'] : $defaultBank;
$rates = $selectedBank === 'all' 
    ? getLatestRates(homepageOnly: true) 
    : getLatestRates(bankSlug: $selectedBank, homepageOnly: true);

$version = getAppVersion();
$currentLocale = getAppLocale();
$availableLocales = getAvailableLocales();
$newTabText = t('common.opens_new_tab');

// Get all banks for dropdown
$banks = Database::query('SELECT id, name, slug FROM banks WHERE is_active = 1 ORDER BY name');

// Group rates by bank
$ratesByBank = [];
foreach ($rates as $rate) {
    $ratesByBank[$rate['bank_slug']][] = $rate;
}

// Unique currencies for chart
$chartCurrencies = array_unique(array_column($rates, 'currency_code'));
sort($chartCurrencies);

// Get chart defaults from settings
$chartDefaultCurrency = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['chart_default_currency']);
$chartDefaultCurrencyValue = $chartDefaultCurrency['value'] ?? 'USD';

$chartDefaultDays = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['chart_default_days']);
$chartDefaultDaysValue = (int) ($chartDefaultDays['value'] ?? 30);

// Use default if currency exists in available currencies, otherwise use first available
$defaultChartCurrency = in_array($chartDefaultCurrencyValue, $chartCurrencies) ? $chartDefaultCurrencyValue : ($chartCurrencies[0] ?? 'USD');

// Rates map for converter: { bank_slug: { currency_code: { buy, sell } } }
$converterRates = [];
$converterBankNames = [];
foreach ($rates as $r) {
    $converterRates[$r['bank_slug']][$r['currency_code']] = [
        'buy' => (float) $r['buy_rate'],
        'sell' => (float) $r['sell_rate'],
    ];
    $converterBankNames[$r['bank_slug']] = $r['bank_name'] ?? $r['bank_slug'];
}
$converterCurrencies = array_unique(array_merge(['TRY'], $chartCurrencies));
sort($converterCurrencies);

// Top movers: currencies with largest absolute change (any bank)
$changeByCurrency = [];
$currencyNameMap = [];
foreach ($rates as $r) {
    $code = $r['currency_code'];
    $chg = (float) ($r['change_percent'] ?? 0);
    if (!isset($changeByCurrency[$code]) || abs($chg) > abs($changeByCurrency[$code])) {
        $changeByCurrency[$code] = $chg;
    }
    if (!isset($currencyNameMap[$code])) {
        $currencyNameMap[$code] = localizedCurrencyName($r);
    }
}
uasort($changeByCurrency, fn($a, $b) => abs($b) <=> abs($a));
$topMovers = array_slice(array_keys($changeByCurrency), 0, 5);

$portfolioSummary = null;
if (Auth::check()) {
    $portfolioSummary = Portfolio::getSummary();
}

// Load widget configuration
$widgetConfigRaw = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['widget_config']);
$defaultWidgets = [
    ['id' => 'bank_selector', 'visible' => true, 'order' => 0],
    ['id' => 'converter',     'visible' => true, 'order' => 1],
    ['id' => 'widgets',       'visible' => true, 'order' => 2],
    ['id' => 'chart',         'visible' => true, 'order' => 3],
    ['id' => 'rates',         'visible' => true, 'order' => 4],
];
$widgetConfig = $defaultWidgets;
if (!empty($widgetConfigRaw['value'])) {
    $parsed = json_decode($widgetConfigRaw['value'], true);
    if (is_array($parsed)) {
        $widgetConfig = $parsed;
    }
}
// Sort by order
usort($widgetConfig, fn($a, $b) => ($a['order'] ?? 0) <=> ($b['order'] ?? 0));
// Create a quick lookup map
$widgetVisible = [];
foreach ($widgetConfig as $w) {
    $widgetVisible[$w['id']] = $w['visible'] ?? true;
}

$isRatesAdmin = Auth::check() && Auth::isAdmin();
$singleBank = count($ratesByBank) === 1;
$jsText = static fn(string $key, array $tokens = []): string => html_entity_decode(t($key, $tokens), ENT_QUOTES | ENT_HTML5, 'UTF-8');

// The server ignores this request from anyone but an administrator, so only they get the button.
$updateForm = static fn(string $kind = '', string $label = ''): string => $isRatesAdmin
    ? '<form method="POST" class="rates-update" data-rates-update>' . ui_hidden(['action' => 'update_rates'])
        . ui_btn($label !== '' ? $label : t('rates.update_now'), $kind, 'refresh', ['type' => 'submit', 'data-busy' => $jsText('rates.updating')]) . '</form>'
    : '';

/* ─── Bank choice, update button, refresh status ─── */
$bankOptions = ['all' => t('rates.all_banks')];
foreach ($banks as $bank) {
    $bankOptions[$bank['slug']] = ui_e($bank['name']);
}
$bankTools = '<div class="rates-tools"><form method="get" action="index.php" class="rates-bank">'
    . ui_select(t('converter.bank'), $bankOptions, $selectedBank, ['id' => 'bank-select', 'name' => 'bank', 'data-autosubmit' => true]) . '</form>' . $updateForm() . '</div>';
$refreshStatus = '<p id="rates-refresh-status" class="rates-status s muted" role="status">';
foreach (['ready' => 'refresh', 'updated' => 'check', 'hidden' => 'pause', 'failed' => 'alert'] as $state => $icon) {
    $refreshStatus .= '<span data-state="' . $state . '"' . ($state === 'ready' ? '' : ' hidden') . '>' . ui_icon($icon) . '</span>';
}
$refreshStatus .= '<span data-text>' . t('index.refresh.status_ready') . '</span></p>';

/* ─── Blocks: id => HTML. "widgets" is two of them. ─── */
$blocks = [];

if ($ratesByBank === []) {
    $blocks['rates'] = '<div class="panel">' . ui_empty('rates', t('index.empty_title'), t($isRatesAdmin ? 'rates.empty_admin' : 'rates.empty_guest'),
        $isRatesAdmin ? '<code class="code">php cron/update_rates.php</code>' . $updateForm('pri') : '') . '</div>';
} else {
    $tables = [];
    foreach ($ratesByBank as $bankSlug => $bankRates) {
        $bankName = (string) ($bankRates[0]['bank_name'] ?? $bankSlug);
        $scrapedAt = (string) ($bankRates[0]['scraped_at'] ?? '');
        $rows = array_map(static function (array $rate): array {
            $change = (float) ($rate['change_percent'] ?? 0);

            return [
                ui_asset($rate),
                '<span class="rates-r rate-buy">' . formatRate((float) $rate['buy_rate']) . '</span>',
                '<span class="rates-r rate-sell">' . formatRate((float) $rate['sell_rate']) . '</span><span class="sub m-only rate-change">' . ui_delta($change) . '</span>',
                '<span class="rate-change">' . ui_delta($change) . '</span>',
            ];
        }, $bankRates);
        $tables[] = ui_panel(ui_e($bankName), ui_table(
            [[t('rates.currency'), ''], [t('rates.buy'), 'r'], [t('rates.sell') . ' <span class="m-only">' . t('rates.and_change') . '</span>', 'r'], [t('index.table.change'), 'r t-up']],
            $rows, t('index.table.caption', ['bank' => $bankName]),
            ['class' => 'rates-t', 'widths' => [40, 21, 21, 18], 'row_attrs' => static fn(int $i): array => [
                'data-currency' => $bankRates[$i]['currency_code'], 'data-bank' => $bankRates[$i]['bank_slug'],
                'data-buy' => (float) $bankRates[$i]['buy_rate'], 'data-sell' => (float) $bankRates[$i]['sell_rate'], 'data-change' => (float) ($bankRates[$i]['change_percent'] ?? 0),
            ]]
        ), ['pad' => false,
            'sub' => $scrapedAt !== '' ? t('rates.last_update') . ' <span' . ui_attrs(['data-scraped' => $bankSlug, 'data-at' => $scrapedAt]) . '>' . ui_datetime($scrapedAt) . '</span>' : '',
            'foot' => $tables === [] ? '<p class="s muted">' . t('rates.which_side') . '</p>' : '',
        ]);
    }
    $blocks['rates'] = '<div class="stack rates-gap' . ($singleBank ? ' rates-one' : '') . '">' . implode('', $tables) . '</div>';
}

if ($converterRates !== []) {
    $currencyOptions = [];
    foreach ($converterCurrencies as $code) {
        $currencyOptions[$code] = ui_e($code) . ' · ' . ($code === 'TRY' ? t('rates.converter.lira') : ui_e($currencyNameMap[$code] ?? $code));
    }
    $fromCurrency = in_array('USD', $chartCurrencies, true) ? 'USD' : $chartCurrencies[0];
    $blocks['converter'] = ui_panel(t('rates.converter.title'), '<div class="rates-conv">'
        . ui_input(t('converter.amount'), ['type' => 'number', 'id' => 'converter-amount', 'value' => '100', 'min' => '0', 'step' => '0.01', 'inputmode' => 'decimal'])
        . ui_select(t('converter.bank'), array_map('ui_e', $converterBankNames), array_key_first($converterBankNames), ['id' => 'converter-bank'])
        . '<div class="rates-pair">' . ui_select(t('converter.from'), $currencyOptions, $fromCurrency, ['id' => 'converter-from'])
        . ui_ibtn('swap', t('rates.converter.swap'), '', ['id' => 'converter-swap'])
        . ui_select(t('converter.to'), $currencyOptions, 'TRY', ['id' => 'converter-to']) . '</div>'
        . ui_select(t('rates.converter.type'), ['sell' => t('rates.converter.type_sell'), 'buy' => t('rates.converter.type_buy')], 'sell', ['id' => 'converter-rate-type'], '', '', 'rates-type')
        . '<div class="rates-res" role="status"><span class="muted">' . t('converter.result') . '</span><span id="converter-result" class="rates-out">–</span><span id="converter-detail" class="s muted"></span></div></div>');
}

if ($topMovers !== []) {
    $movers = '';
    foreach ($topMovers as $i => $code) {
        $chg = (float) $changeByCurrency[$code];
        $movers .= '<li><span class="muted">' . ($i + 1) . '</span><span class="asset">' . ui_chip($code) . '<span class="strong">' . ui_e($currencyNameMap[$code] ?? $code) . '<span class="sr"> ' . ui_e($code) . '</span></span></span>'
            . '<span class="rates-mbar" aria-hidden="true"><i class="' . ($chg < 0 ? 'l' : '') . '" style="width:' . round(min(abs($chg) * 20, 100)) . '%"></i></span>' . ui_delta($chg) . '</li>';
    }
    $blocks['movers'] = ui_panel(t('rates.movers'), '<ol class="rates-mov">' . $movers . '</ol>', ['pad' => false]);

    if ($portfolioSummary && !empty($portfolioSummary['items'])) {
        $cost = (float) ($portfolioSummary['total_cost'] ?? 0);
        $ask = (float) ($portfolioSummary['total_value'] ?? 0);
        $bid = (float) ($portfolioSummary['total_value_buy'] ?? $ask);
        $askPercent = (float) ($portfolioSummary['profit_percent'] ?? 0);
        $target = (float) ($portfolioSummary['inflation_target'] ?? 0);
        $facts = [
            [t('rates.portfolio.cost'), ui_money($cost)],
            [t('rates.portfolio.value_buy'), ui_money($bid)],
            [t('rates.portfolio.profit_buy'), ui_money($bid - $cost, 2, true), ui_delta((float) ($portfolioSummary['profit_percent_buy'] ?? $askPercent)), ui_tone($bid - $cost)],
            [t('rates.portfolio.value_sell'), ui_money($ask)],
            [t('rates.portfolio.profit_sell'), ui_money($ask - $cost, 2, true), ui_delta($askPercent), ui_tone($ask - $cost)],
            [t('rates.portfolio.target'), $target > 0 ? ui_money($target) : t('ui.no_data')],
        ];
        $lead = '';
        if ($target > 0) {
            $gap = $bid - $target;
            $amount = '<span class="num ' . ($gap >= 0 ? 'gain">▲ ' : 'loss">▼ ') . ui_money(abs($gap), 0) . '</span>';
            $lead = '<p class="rates-lead">' . str_replace('__AMOUNT__', $amount, t($gap >= 0 ? 'rates.portfolio.above' : 'rates.portfolio.below', ['amount' => '__AMOUNT__'])) . '</p>'
                . '<div class="rates-axis">' . ui_axis($cost, $bid, $target, ($portfolioSummary['inflation_method'] ?? '') === 'monthly') . '</div>';
        }
        $blocks['portfolio'] = ui_panel(t('rates.portfolio.title'), $lead . '<div class="rates-metrics">' . ui_stats($facts, 3, 6) . '</div>',
            ['actions' => ui_btn(t('rates.portfolio.open'), 'quiet rates-open', 'right', ['href' => 'portfolio.php'])]);
    }
}

if ($chartCurrencies !== []) {
    // One bank per chart: mixing banks would draw jumps that never happened.
    $chartOptions = [];
    foreach ($chartCurrencies as $code) {
        foreach ($converterRates as $bankSlug => $codes) {
            if (isset($codes[$code])) {
                $chartOptions[$code] = ['label' => ui_e($code) . ' · ' . ui_e($currencyNameMap[$code] ?? $code), 'data-bank' => $bankSlug, 'data-bank-name' => $converterBankNames[$bankSlug]];
                break;
            }
        }
    }
    $dayOptions = [];
    foreach ([7, 30, 90, 180, 365] as $days) {
        $dayOptions[$days] = $days . ' ' . t('index.chart.days_unit');
    }
    $chartBox = static fn(string $state, string $icon, string $title, string $text, string $role = 'status', string $action = ''): string =>
        '<div class="rates-box" role="' . $role . '" data-chart="' . $state . '"' . ($state === 'loading' ? '' : ' hidden') . '>' . ui_icon($icon) . '<h3>' . $title . '</h3><p class="muted">' . $text . '</p>' . $action . '</div>';
    $legend = static fn(string $side, string $color, string $dash): string => '<span class="rates-key"><svg width="26" height="8" aria-hidden="true"><line x1="0" x2="26" y1="4" y2="4" stroke="var(' . $color . ')" stroke-width="3"' . $dash . '/></svg>'
        . t('chart.label.' . $side) . ' <b class="strong num" data-last="' . $side . '"></b></span>';
    $blocks['chart'] = ui_panel(t('rates.history.title'), '<div class="rates-ctl">'
        . ui_select(t('index.chart.currency'), $chartOptions, $defaultChartCurrency, ['id' => 'chart-currency'])
        . ui_select(t('index.chart.days'), $dayOptions, isset($dayOptions[$chartDefaultDaysValue]) ? $chartDefaultDaysValue : 7, ['id' => 'chart-days']) . '</div>'
        . '<div id="rate-chart-area">'
        . $chartBox('loading', 'clock', t('rates.history.loading'), ui_e($defaultChartCurrency) . ', ' . $dayOptions[isset($dayOptions[$chartDefaultDaysValue]) ? $chartDefaultDaysValue : 7])
        . $chartBox('failed', 'alert', t('rates.history.failed'), t('rates.history.failed_text'), 'alert', ui_btn(t('rates.retry'), '', 'refresh', ['id' => 'chart-retry']))
        . $chartBox('none', 'chart', t('rates.history.none'), t('rates.history.none_text'))
        . '<div data-chart="ready" class="stack" style="gap:10px" hidden><div class="row s rates-legend">' . $legend('buy', '--accent', '') . $legend('sell', '--muted', ' stroke-dasharray="6 4"') . '<span class="muted" data-chart-bank></span></div>'
        . '<div class="rates-plot"><canvas id="rate-chart"' . ui_attrs(['role' => 'img', 'aria-label' => $jsText('index.chart.aria_label'), 'data-label-buy' => $jsText('chart.label.buy'), 'data-label-sell' => $jsText('chart.label.sell')]) . '></canvas></div></div></div>');
}

/* ─── Order from the admin page, grouped into rows ─── */
$sequence = [];
foreach ($widgetConfig as $widget) {
    if ($widget['visible'] ?? true) {
        array_push($sequence, ...($widget['id'] === 'widgets' ? ['movers', 'portfolio'] : [$widget['id']]));
    }
}
$sequence = array_values(array_filter($sequence, static fn(string $id): bool => $id === 'bank_selector' || isset($blocks[$id])));
$bankFirst = ($sequence[0] ?? '') === 'bank_selector';

// Neighbours of the rates table stack beside it, on the side the order puts them.
// The portfolio and a bank choice further down take a row of their own.
$rowsOut = [];
$run = [];
$closeRun = static function () use (&$rowsOut, &$run): void {
    if ($run !== []) {
        $rowsOut[] = $run;
        $run = [];
    }
};
foreach ($bankFirst ? array_slice($sequence, 1) : $sequence as $id) {
    if ($id === 'portfolio' || $id === 'bank_selector') {
        $closeRun();
        $rowsOut[] = [$id];
        continue;
    }
    $run[] = $id;
    if ($id === 'rates' && count($run) > 1) {
        $closeRun();
    }
}
$closeRun();

ui_page_start([
    'title' => t('index.page_title'),
    'description' => t('seo.index_description'),
    'page' => 'index.php',
    'active' => 'rates',
    'css' => ['rates'],
]);
?>
        <div class="rates-head"><div><h1><?= t('rates.title') ?></h1><?= $bankFirst ? $refreshStatus : '' ?></div><?= $bankFirst ? $bankTools : '' ?></div>
<?php
if ($messageType === 'error') {
    echo ui_note('<b>' . ui_e($message) . '</b><br>' . t('rates.kept'), 'loss', null, $updateForm('', t('rates.retry')));
} else {
    echo ui_flash($message, $messageType);
}

foreach ($rowsOut as $row) {
    if ($row === ['bank_selector']) {
        echo '<div class="rates-head"><div>' . $refreshStatus . '</div>' . $bankTools . '</div>';
        continue;
    }
    $html = array_map(static fn(string $id): string => $blocks[$id], $row);
    if (count($row) === 1) {
        echo $html[0];
    } elseif ($row[0] === 'rates') {
        echo '<div class="cols c21">' . $html[0] . '<div class="stack rates-gap">' . implode('', array_slice($html, 1)) . '</div></div>';
    } elseif (end($row) === 'rates') {
        echo '<div class="cols c12"><div class="stack rates-gap">' . implode('', array_slice($html, 0, -1)) . '</div>' . end($html) . '</div>';
    } else {
        echo '<div class="cols c2">' . implode('', $html) . '</div>';
    }
}

$scripts = ['app.js'];
if (in_array('converter', $sequence, true)) {
    $scripts[] = 'converter.js';
}
if (in_array('chart', $sequence, true)) {
    array_push($scripts, 'lib/chart.umd.min.js', 'chart.js');
}
ui_page_end($scripts, ui_data('cybokron-rates-data', $converterRates) . ui_data('rates-text', [
    'ready' => $jsText('index.refresh.status_ready'),
    'updated' => $jsText('index.refresh.status_updated'),
    'hidden' => $jsText('rates.status_hidden'),
    'failed' => $jsText('rates.status_failed', ['time' => '__TIME__']),
    'usedSell' => $jsText('rates.converter.used_sell'),
    'usedBuy' => $jsText('rates.converter.used_buy'),
    'none' => $jsText('rates.converter.none', ['bank' => '__BANK__', 'code' => '__CODE__']),
    'cross' => $jsText('rates.converter.cross'),
    'same' => $jsText('rates.converter.same'),
]));
