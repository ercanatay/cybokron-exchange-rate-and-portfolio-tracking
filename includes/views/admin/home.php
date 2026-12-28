<?php
/**
 * Admin, home page: order and visibility of the sections and of the rates. Order saves itself (assets/js/v/adm1.js).
 * Uses from admin.php: $widgetConfig, $widgetLabels, $allRates, $bankNames, $csrfToken
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['adm1'];
$viewScripts = ['v/adm1.js'];

$dragHandle = static fn(string $name): string => '<button type="button" class="adm1-grip"' . ui_attrs(['aria-label' => t('admin.home.drag') . ': ' . $name, 'title' => t('admin.home.drag_hint')]) . '>' . ui_icon('drag') . '</button>';
$moveButtons = static fn(string $name, bool $first, bool $last): string => '<span class="adm1-mv mv">'
    . ui_ibtn('up', ui_e(t('admin.home.move_up') . ': ' . $name), 'quiet', ['data-move' => 'up', 'disabled' => $first])
    . ui_ibtn('chev', ui_e(t('admin.home.move_down') . ': ' . $name), 'quiet', ['data-move' => 'down', 'disabled' => $last]) . '</span>';
// The visible word is decoration for screen readers: the switch itself says on or off.
$showSwitch = static fn(string $name, bool $on, array $attrs = []): string => '<label class="sw"><input type="checkbox" role="switch"'
    . ui_attrs(['checked' => $on, 'aria-label' => $name . ': ' . t('admin.home.show'), 'autocomplete' => 'off'] + $attrs) . '><span aria-hidden="true"><span class="adm1-on">' . t('admin.visible') . '</span><span class="adm1-off">' . t('admin.hidden') . '</span></span></label>';
$saveStatus = static fn(string $id): string => '<div class="adm1-status" role="status" id="' . $id . '">'
    . '<span class="adm1-s" data-s="idle">' . ui_icon('check') . t('admin.home.autosave') . '</span>'
    . '<span class="adm1-s" data-s="saving" hidden><span class="adm1-spin" aria-hidden="true"></span>' . t('admin.order_saving') . '</span>'
    . '<span class="adm1-s gain" data-s="saved" hidden>' . ui_icon('check') . t('admin.order_saved') . '</span>'
    . '<span class="adm1-s loss" data-s="error" hidden>' . ui_icon('alert') . t('admin.home.save_failed') . ui_btn(t('admin.save_order'), 'sm', 'refresh', ['data-retry' => true]) . '</span></div>';

/* ─── Sections ─── */
$lastWidget = count($widgetConfig) - 1;
$list = '';
foreach ($widgetConfig as $i => $widget) {
    $label = $widgetLabels[$widget['id']] ?? $widget['id'];
    $list .= '<li' . ui_attrs(['data-widget-id' => $widget['id']]) . '>' . $dragHandle($label) . '<span class="adm1-no num">' . ($i + 1) . '</span><span class="nm">' . ui_e($label) . '</span>'
        . $showSwitch($label, (bool) ($widget['visible'] ?? true)) . $moveButtons($label, $i === 0, $i === $lastWidget) . '</li>';
}
echo ui_panel(t('admin.home.sections'), '<ol class="adm1-list" id="widget-sortable-list">' . $list . '</ol>',
    ['sub' => t('admin.home.sections_text'), 'actions' => $saveStatus('widget-save-status'), 'pad' => false]);

echo ui_data('adm1-data', ['csrf' => $csrfToken, 'saved' => t('admin.order_saved'), 'error' => t('admin.order_save_error')]);

/* ─── Rates ─── */
if ($allRates === []) {
    echo ui_panel(t('admin.homepage_rates'), ui_empty('rates', t('admin.home.no_rates'), t('admin.home.no_rates_text'), ui_btn(t('admin.nav.general'), '', null, ['href' => 'admin.php?section=general'])), ['pad' => false]);

    return;
}

$filter = '';
if (count($bankNames) > 1) {
    $filter = '<button type="button" data-bank="all" aria-pressed="true">' . t('admin.all') . '</button>';
    foreach ($bankNames as $slug => $bankName) {
        $filter .= '<button type="button"' . ui_attrs(['data-bank' => (string) $slug, 'aria-pressed' => 'false']) . '>' . ui_e($bankName) . '</button>';
    }
    $filter = '<div class="pb adm1-filter"><div class="seg" role="group" id="rates-bank-filter" aria-label="' . ui_e(t('admin.filter_bank')) . '">' . $filter . '</div></div>';
}

$lastRate = count($allRates) - 1;
$rateRows = [];
foreach ($allRates as $i => $rate) {
    $name = localizedCurrencyName($rate) . ', ' . $rate['bank_name'];
    $rateRows[] = [
        '<span class="adm1-cur">' . $dragHandle($name) . '<span class="adm1-no num">' . ($i + 1) . '</span>' . ui_asset($rate, ui_e($rate['currency_code'] . ' · ' . $rate['bank_name'])) . '</span>',
        ui_num((float) $rate['buy_rate'], 4),
        ui_num((float) $rate['sell_rate'], 4),
        '<form method="POST">' . ui_hidden(['action' => 'toggle_homepage', 'rate_id' => (int) $rate['id']]) . $showSwitch($name, (bool) $rate['show_on_homepage'], ['data-autosubmit' => true]) . '</form>',
        $moveButtons($name, $i === 0, $i === $lastRate),
    ];
}
echo ui_panel(t('admin.homepage_rates'), $filter . ui_table(
    [[t('admin.home.rate'), ''], [t('admin.home.buy'), 'r'], [t('admin.home.sell'), 'r'], [t('admin.home.on_home'), ''], [t('admin.home.position'), 'r']],
    $rateRows, t('admin.homepage_rates'),
    ['class' => 'cards dense adm1-tb adm1-act', 'widths' => [37, 14, 15, 20, 14], 'id' => 'rates-sortable-table',
        'row_attrs' => static fn(int $i): array => ['data-rate-id' => (int) $allRates[$i]['id'], 'data-bank' => $allRates[$i]['bank_slug']]]
), ['sub' => t('admin.home.rates_text'), 'actions' => $saveStatus('save-status'), 'pad' => false]);
