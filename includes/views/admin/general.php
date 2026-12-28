<?php
/**
 * Admin, general: system health, home page defaults, deposit rate, retention, layout and search engines.
 * Uses from admin.php: $lastRateUpdate, $banks, $defaultBankValue, $activeCurrencies, $chartDefaultCurrencyValue,
 * $chartDefaultDaysValue, $retentionDaysValue, $depositRateValue, $isDepositComparisonEnabled
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['adm1'];
$viewScripts = ['v/adm1.js'];

$setting = static fn(string $title, string $text, string $control): string => '<div class="adm1-set"><div class="tx"><h3>' . $title . '</h3><p class="s muted">' . $text . '</p></div><div class="ct">' . $control . '</div></div>';
$settingForm = static fn(string $action, string $fields, string $name, string $class = '', bool $disabled = false): string => '<form method="POST" class="' . trim('adm1-line ' . $class) . '">' . ui_hidden(['action' => $action]) . $fields
    . ui_btn(t('admin.save'), '', null, ['type' => 'submit', 'aria-label' => t('admin.save') . ': ' . $name, 'disabled' => $disabled]) . '</form>';
// autocomplete off: the browser must not restore an old position of a switch that saves on change.
$settingSwitch = static fn(string $action, string $label, bool $on, string $hint): string => '<form method="POST">' . ui_hidden(['action' => $action])
    . ui_switch($label, $on, ['data-autosubmit' => true, 'autocomplete' => 'off'], $hint) . '</form>';
$buttonState = static fn(string $state, string $icon, string $label): string => '<span class="adm1-s" data-s="' . $state . '"' . ($state === 'idle' ? '' : ' hidden') . '>'
    . ($icon === 'spin' ? '<span class="adm1-spin" aria-hidden="true"></span>' : ui_icon($icon)) . $label . '</span>';

/* ─── Health ─── */
echo ui_panel(t('admin.health'), '<div class="adm1-health"><div class="stack" style="gap:4px"><span class="s muted">' . t('admin.last_rate_update') . '</span><span class="when">'
    . (!empty($lastRateUpdate['value']) ? ui_datetime($lastRateUpdate['value']) : t('admin.general.never_updated')) . '</span><span class="s muted">' . t('admin.general.cache_note') . '</span></div>'
    . '<div class="adm1-acts"><span role="status">'
    . ui_btn($buttonState('idle', 'trash', t('admin.clear_cache')) . $buttonState('busy', 'spin', t('admin.general.clearing')) . $buttonState('done', 'check', t('admin.cache_cleared')), '', null, ['id' => 'clear-cache-btn', 'data-click' => 'clearServiceWorkerCache', 'data-args' => '["$el"]'])
    . '</span><form method="POST" id="update-rates-form">' . ui_hidden(['action' => 'update_rates'])
    . ui_btn($buttonState('idle', 'refresh', t('admin.update_rates_now')) . $buttonState('busy', 'spin', t('admin.general.updating')), 'pri', null, ['type' => 'submit'])
    . '</form></div></div>');

/* ─── Home page defaults ─── */
$bankOptions = ['all' => t('admin.all_banks')];
foreach ($banks as $bank) {
    if ($bank['is_active']) {
        $bankOptions[$bank['slug']] = ui_e($bank['name']);
    }
}
$currencyOptions = [];
foreach ($activeCurrencies as $currency) {
    $currencyOptions[$currency['code']] = ui_e($currency['code'] . ' · ' . localizedCurrencyName($currency));
}
// A stored value outside the list is added: otherwise the first option would look like the current one.
$chartDays = array_unique([7, 30, 90, 180, 365, $chartDefaultDaysValue]);
sort($chartDays);
$dayOptions = [];
foreach ($chartDays as $days) {
    $dayOptions[$days] = $days . ' ' . t('index.chart.days_unit');
}
echo ui_panel(t('admin.general.home_defaults'),
    $setting(t('admin.general.opening_bank'), t('admin.general.opening_bank_text'),
        $settingForm('set_default_bank', ui_select(t('admin.default_bank'), $bankOptions, $defaultBankValue, ['id' => 'default_bank', 'name' => 'default_bank']), t('admin.default_bank')))
    . $setting(t('admin.widget_chart'), t('admin.general.chart_text'),
        $settingForm('set_chart_defaults', ui_select(t('index.table.currency'), $currencyOptions, $chartDefaultCurrencyValue, ['id' => 'chart_currency', 'name' => 'chart_currency'])
            . ui_select(t('index.chart.days'), $dayOptions, $chartDefaultDaysValue, ['id' => 'chart_days', 'name' => 'chart_days']), t('admin.widget_chart'), 'two')),
    ['pad' => false]);

/* ─── Calculation and data ─── */
$retentionPeriods = [30 => [1, 'month'], 90 => [3, 'months'], 180 => [6, 'months'], 365 => [1, 'year'], 730 => [2, 'years'], 1095 => [3, 'years'], 1825 => [5, 'years'], 3650 => [10, 'years']];
$retentionOptions = [];
foreach ($retentionPeriods as $days => [$count, $unit]) {
    $period = $count . ' ' . t('admin.general.unit_' . $unit);
    $retentionOptions[$days] = [
        'label' => $period . ' (' . $days . ' ' . t('index.chart.days_unit') . ')',
        'data-warn' => $days < $retentionDaysValue ? t('admin.general.retention_warning', ['period' => $period]) : null,
    ];
}
$retentionOptions[$retentionDaysValue] ??= ['label' => $retentionDaysValue . ' ' . t('index.chart.days_unit')];
ksort($retentionOptions);

$depositDisabled = !$isDepositComparisonEnabled;
echo ui_panel(t('admin.general.calculation'),
    $setting(t('admin.deposit_rate_title'),
        t('admin.general.deposit_text') . '<br><br>' . t('admin.general.example') . ': ' . ui_money(100000, 0) . ', 365 ' . t('index.chart.days_unit') . ', ' . ui_percent($depositRateValue, floor($depositRateValue) === $depositRateValue ? 0 : 1) . ' → ' . ui_money(100000 * (1 + $depositRateValue / 100), 0),
        $settingSwitch('toggle_deposit_comparison', t('admin.general.deposit_switch'), $isDepositComparisonEnabled, t($isDepositComparisonEnabled ? 'admin.deposit_status_on' : 'admin.deposit_status_off'))
        . $settingForm('save_deposit_rate', ui_input(t('admin.deposit_rate_label'), ['id' => 'deposit_interest_rate', 'name' => 'deposit_interest_rate', 'type' => 'number', 'value' => $depositRateValue, 'step' => '0.1', 'min' => '0', 'max' => '200', 'required' => true, 'disabled' => $depositDisabled]), t('admin.deposit_rate_label'), '', $depositDisabled))
    . $setting(t('admin.general.retention'), t('admin.general.retention_text'),
        '<div>' . $settingForm('set_retention_days', ui_select(t('admin.retention_label'), $retentionOptions, $retentionDaysValue, ['id' => 'retention_days', 'name' => 'retention_days', 'autocomplete' => 'off']), t('admin.retention_label'))
        . '<div role="status"><div class="note warn" id="retention-warning" hidden>' . ui_icon('alert') . '<div></div></div></div></div>'),
    ['pad' => false]);

/* ─── Appearance ─── */
$isFullwidth = isFullwidthDefault();
$isNoindex = isSiteNoindex();
echo ui_panel(t('admin.general.appearance'),
    $setting(t('admin.general.width'), t('admin.general.width_text'),
        $settingSwitch('toggle_layout_default', t('admin.general.width_switch'), $isFullwidth, t($isFullwidth ? 'admin.general.width_on' : 'admin.general.width_off')))
    . $setting(t('admin.general.search'), t('admin.general.search_text'),
        $settingSwitch('toggle_noindex', t('admin.general.search_switch'), $isNoindex, t($isNoindex ? 'admin.general.search_on' : 'admin.general.search_off'))),
    ['pad' => false]);
