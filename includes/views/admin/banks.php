<?php
/**
 * Admin, banks and currencies: switch each one on or off.
 * Uses from admin.php: $banks, $currencies
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['adm1'];

// Name, detail, status and button of one row; an inactive row is shaded.
$activeRow = static function (string $first, string $second, bool $on, string $action, int $id, string $name): array {
    $label = t($on ? 'admin.deactivate' : 'admin.activate');
    $cells = [
        $first,
        $second,
        $on ? ui_badge(t('admin.active'), 'gain', 'check') : ui_badge(t('admin.inactive'), '', 'pause'),
        ui_post_button(ui_btn($label, 'sm', null, ['type' => 'submit', 'aria-label' => $label . ': ' . $name]), ['action' => $action, 'id' => $id]),
    ];

    return $on ? $cells : array_map(static fn(string $html): array => [$html, 'adm1-cell-off'], $cells);
};
$tableOptions = ['class' => 'cards dense adm1-tb adm1-act', 'widths' => [34, 28, 18, 20]];

$bankRows = [];
foreach ($banks as $bank) {
    $bankRows[] = $activeRow(
        '<span><span class="strong">' . ui_e($bank['name']) . '</span><span class="sub code">' . ui_e($bank['slug']) . '</span></span>',
        $bank['last_scraped_at'] ? ui_datetime($bank['last_scraped_at']) : '<span class="muted">' . t('admin.banks.never_fetched') . '</span>',
        (bool) $bank['is_active'], 'toggle_bank', (int) $bank['id'], $bank['name']
    );
}
echo ui_panel(t('admin.banks'), $bankRows === []
    ? ui_empty('bank', t('admin.banks.none'), t('admin.banks.none_text'))
    : ui_table([[t('observability.bank'), ''], [t('admin.banks.last_fetched'), ''], [t('admin.status'), ''], [t('admin.banks.action'), 'r']], $bankRows, t('admin.banks'), $tableOptions),
    ['sub' => t('admin.banks.text'), 'pad' => false]);

$typeLabels = ['fiat' => t('admin.banks.type_fiat'), 'precious_metal' => t('admin.banks.type_metal'), 'physical_gold' => t('admin.banks.type_physical_gold'), 'crypto' => t('admin.banks.type_crypto')];
$currencyRows = [];
foreach ($currencies as $currency) {
    $type = $currency['type'] ?? 'fiat';
    $currencyRows[] = $activeRow(ui_asset($currency), $typeLabels[$type] ?? ui_e($type), (bool) $currency['is_active'], 'toggle_currency', (int) $currency['id'], localizedCurrencyName($currency));
}
echo ui_panel(t('admin.banks.currencies'), $currencyRows === []
    ? ui_empty('swap', t('admin.banks.no_currency'), t('admin.banks.no_currency_text'))
    : ui_table([[t('admin.banks.currency'), ''], [t('admin.type'), ''], [t('admin.status'), ''], [t('admin.banks.action'), 'r']], $currencyRows, t('admin.banks.currencies'), $tableOptions),
    ['sub' => t('admin.banks.currencies_text'), 'pad' => false]);
