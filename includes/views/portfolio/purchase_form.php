<?php
/**
 * Purchase form, new and edit: fields, summary (live for a new purchase, the saved one on edit), save and cancel.
 * Uses from portfolio.php: $editItem, $formValues, $fieldErrors, $messageType, $currencies, $banks, $groups, $tags,
 * $itemTags, $latestRates, $summary
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['pf-form'];
$viewScripts = ['v/purchase-form.js'];
$headActions = '';

$pfFailed = $_SERVER['REQUEST_METHOD'] === 'POST' && $messageType === 'error';
// '15.500000' → '15.5'
$pfPlain = static fn(string $n): string => str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n;

/* ─── Values ─── */
$pfVals = $formValues;
if ($editItem && !$pfFailed) {
    $pfVals['amount'] = $pfPlain($pfVals['amount']);
    $pfVals['buy_rate'] = $pfPlain($pfVals['buy_rate']);
} elseif ($editItem) {
    // The controller merges the input only after a validation error; an expired token must not lose it either.
    foreach (array_diff(array_keys($pfVals), ['currency_code']) as $pfKey) {
        $pfPosted = $_POST[$pfKey] ?? null;
        if (is_string($pfPosted) && ($pfKey !== 'buy_date' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $pfPosted))) {
            $pfVals[$pfKey] = trim($pfPosted);
        }
    }
}
$pfCount = ctype_digit($pfVals['installment_count']) && (int) $pfVals['installment_count'] >= 2 ? (int) $pfVals['installment_count'] : 0;
if ($pfCount === 0) {
    // Card fields are not sent for a cash purchase, so they start from the defaults when opened.
    foreach (['installment_card' => Portfolio::INSTALLMENT_DEFAULT_CARD, 'installment_statement_day' => Portfolio::INSTALLMENT_DEFAULT_STATEMENT_DAY, 'installment_due_days' => Portfolio::INSTALLMENT_DEFAULT_DUE_DAYS] as $pfKey => $pfDefault) {
        $pfVals[$pfKey] = $pfVals[$pfKey] !== '' ? $pfVals[$pfKey] : (string) $pfDefault;
    }
}
$pfTagIds = $pfFailed
    ? array_map('intval', array_filter((array) ($_POST['tag_ids'] ?? []), 'is_scalar'))
    : array_map('intval', array_column($editItem ? ($itemTags[(int) $editItem['id']] ?? []) : [], 'id'));

/* ─── Options and data for the script ─── */
$pfMetals = array_column(Database::query("SELECT code FROM currencies WHERE type IN ('precious_metal', 'physical_gold')"), 'code');
$pfRows = $currencies;
if ($editItem && !in_array($editItem['currency_code'], array_column($currencies, 'code'), true)) {
    $pfRows[] = ['code' => $editItem['currency_code'], 'name_tr' => $editItem['currency_name_tr'], 'name_en' => $editItem['currency_name_en']];
}
$pfCurrencyOptions = ['' => t('portfolio.form.select')];
$pfCurrencyData = [];
foreach ($pfRows as $pfRow) {
    $pfCurrencyOptions[$pfRow['code']] = ui_e($pfRow['code'] . ' · ' . localizedCurrencyName($pfRow));
    $pfCurrencyData[$pfRow['code']] = ['metal' => in_array($pfRow['code'], $pfMetals, true), 'asset' => ui_asset($pfRow, '')];
}
$pfBankOptions = ['' => t('portfolio.form.select')];
foreach ($banks as $pfRow) {
    $pfBankOptions[$pfRow['slug']] = ui_e($pfRow['name']);
}
$pfGroupOptions = ['' => t('portfolio.buyform.no_group')];
foreach ($groups as $pfRow) {
    $pfGroupOptions[(int) $pfRow['id']] = ui_e(trim($pfRow['icon'] . ' ' . $pfRow['name']));
}
// A count that is not a preset (7, 18, …) stays selectable, so an unrelated edit never turns it into cash.
$pfCounts = array_unique(array_merge([2, 3, 4, 5, 6, 9, 12], $pfCount ? [$pfCount] : []));
sort($pfCounts);
$pfCountOptions = ['' => t('portfolio.form.installment_cash')];
foreach ($pfCounts as $pfKey) {
    $pfCountOptions[$pfKey] = t('portfolio.form.installment_option', ['count' => (string) $pfKey]);
}
$pfRates = [];
foreach ($latestRates as $pfRow) {
    $pfRates[$pfRow['bank_slug']][$pfRow['currency_code']] = [(float) $pfRow['buy_rate'], (float) $pfRow['sell_rate']];
}

/* ─── Pieces ─── */
$pfText = static fn(string $key): string => html_entity_decode(t($key), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$pfErr = static fn(string $name): string => $fieldErrors[$name] ?? '';
$pfAttrs = static fn(string $name, array $more = []): array => ['id' => $name, 'name' => $name, 'autofocus' => isset($fieldErrors[$name])] + $more;
$pfOpt = static fn(string $label): string => $label . ' ' . t('portfolio.buyform.optional');
$pfInput = static fn(string $label, string $name, array $more, string $hint = '', string $class = ''): string => ui_input($label, $pfAttrs($name, $more + ['value' => $pfVals[$name]]), $hint, $pfErr($name), $class);
$pfSec = static function (string $title, string $body): string {
    $id = ui_id('g');

    return '<div class="sec pf-form-sec" role="group" aria-labelledby="' . $id . '"><h3 id="' . $id . '">' . $title . '</h3>' . $body . '</div>';
};
$pfPlan = static fn(string $line, array $rows): string => '<div class="pf-form-planhead"><h3>' . t('portfolio.buyform.plan') . '</h3><p class="s muted" data-s="plan-line">' . $line . '</p></div>'
    . ui_table([[t('portfolio.buyform.col_no'), ''], [t('portfolio.buyform.col_due'), ''], [t('portfolio.buyform.col_amount'), 'r']], $rows, t('portfolio.buyform.plan'), ['class' => 'pf-form-plan', 'widths' => [14, 50, 36]])
    . '<p class="s muted pf-form-planfoot">' . t('portfolio.installment.footnote') . '</p>';
$pfCost = static fn(string $asset, string $cost): string => '<div class="stack" style="gap:12px"><div data-s="asset">' . $asset . '</div><div><p class="s muted">' . t('portfolio.summary.total_cost') . '</p><p class="pf-form-cost" data-s="cost">' . $cost . '</p></div></div>';

/* ─── Fields ─── */
$pfIsMetal = in_array($pfVals['currency_code'], $pfMetals, true);
$pfWhat = ui_select(t('portfolio.buyform.currency'), $pfCurrencyOptions, $pfVals['currency_code'], $pfAttrs('currency_code', $editItem ? ['disabled' => true] : ['required' => true]), $editItem ? t('portfolio.buyform.currency_locked') : '', $pfErr('currency_code'))
    . $pfInput(t('portfolio.form.amount'), 'amount', ['type' => 'number', 'step' => '0.000001', 'min' => '0', 'required' => true, 'placeholder' => '1000'], '<span data-s="unit-hint"' . ($pfIsMetal ? '' : ' hidden') . '>' . t('portfolio.buyform.in_grams') . '</span>')
    . $pfInput(t('portfolio.form.buy_rate'), 'buy_rate', ['type' => 'number', 'step' => '0.000001', 'min' => '0', 'required' => true, 'placeholder' => '43.5865'], '<span data-s="rate-hint">' . t($pfIsMetal ? 'portfolio.buyform.per_gram' : 'portfolio.buyform.per_unit') . '</span> <span data-s="rate-today"></span>');

$pfSource = t('portfolio.buyform.source_hint');
if ($editItem && !empty($editItem['bank_slug']) && !isset($pfBankOptions[$editItem['bank_slug']])) {
    $pfBankOptions[$editItem['bank_slug']] = ui_e((string) $editItem['bank_name']);
    $pfSource = '<span class="warn">' . t('portfolio.buyform.source_inactive', ['bank' => (string) $editItem['bank_name']]) . '</span>';
}
$pfWhen = $pfInput(t('portfolio.form.buy_date'), 'buy_date', ['type' => 'date', 'required' => true], t('portfolio.buyform.date_hint'))
    . ui_select($pfOpt(t('portfolio.buyform.source')), $pfBankOptions, $pfVals['bank_slug'], $pfAttrs('bank_slug'), $pfSource, $pfErr('bank_slug'));

$pfCard = ['disabled' => $pfCount === 0];
$pfCardClass = 'pf-form-card' . ($pfCount === 0 ? ' hidden' : '');
$pfPay = ui_select(t('portfolio.buyform.payment'), $pfCountOptions, $pfCount ?: '', $pfAttrs('installment_count'), '<span data-s="pay-hint"' . ($pfCount ? ' hidden' : '') . '>' . t('portfolio.buyform.payment_hint') . '</span>', $pfErr('installment_count'))
    . $pfInput(t('portfolio.form.installment_card'), 'installment_card', $pfCard + ['maxlength' => '50'], t('portfolio.buyform.card_hint'), $pfCardClass)
    . $pfInput(t('portfolio.form.installment_statement_day'), 'installment_statement_day', $pfCard + ['type' => 'number', 'min' => '1', 'max' => '31'], t('portfolio.buyform.statement_hint'), $pfCardClass)
    . $pfInput(t('portfolio.buyform.due_days'), 'installment_due_days', $pfCard + ['type' => 'number', 'min' => '1', 'max' => '31'], t('portfolio.buyform.due_hint'), $pfCardClass);

$pfSort = '<div class="fg g3">' . ui_select($pfOpt(t('portfolio.form.group')), $pfGroupOptions, $pfVals['group_id'], $pfAttrs('group_id'))
    . '<div class="pf-form-two">' . $pfInput($pfOpt(t('portfolio.form.notes')), 'notes', ['maxlength' => '500'], t('portfolio.buyform.notes_hint')) . '</div></div>';
if (!empty($tags)) {
    $pfSort .= '<div class="f" role="group" aria-labelledby="pf-form-tags"><span class="lb" id="pf-form-tags">' . $pfOpt(t('portfolio.form.tags')) . '</span><div class="pf-form-tags">';
    foreach ($tags as $pfRow) {
        $pfSort .= ui_check('<span class="pf-form-tag">' . ui_dot($pfRow['color']) . '<span>' . ui_e($pfRow['name']) . '</span></span>', in_array((int) $pfRow['id'], $pfTagIds, true), ['name' => 'tag_ids[]', 'value' => (int) $pfRow['id']]);
    }
    $pfSort .= '</div></div>';
}

/* ─── Summary ─── */
if ($editItem) {
    $pfPaid = (float) $editItem['cost_try'];
    $pfTarget = (float) ($editItem['inflation_target'] ?? 0);
    $pfSchedule = $editItem['installments'] ?? null;
    // Without a rate the model falls back to the buy rate, which would read as an exact 0%.
    $pfPriced = $editItem['current_rate'] !== null;
    $pfBid = (float) $editItem['value_try_buy'];
    $pfFacts = [[t('portfolio.overview.against_cost'), $pfPriced && $pfPaid > 0 ? ui_delta(($pfBid / $pfPaid - 1) * 100) : t('ui.no_data')]];
    if ($pfPriced && $pfTarget > 0) {
        $pfFacts[] = [t(($summary['inflation_method'] ?? '') === 'monthly' ? 'portfolio.buyform.vs_enag' : 'portfolio.buyform.vs_inflation'), ui_delta(($pfBid / $pfTarget - 1) * 100)];
    }
    if ($pfSchedule) {
        $pfFacts[] = [t('portfolio.installment.col_remaining'), ui_money((float) $pfSchedule['remaining'])];
        $pfFacts[] = [t('portfolio.buyform.next_payment'), $pfSchedule['next_due_date'] !== null ? ui_date($pfSchedule['next_due_date']) : t('portfolio.installment.completed')];
    }
    $pfAmount = $pfPlain(number_format((float) $editItem['amount'], 6, '.', ''));
    $pfUnit = in_array($editItem['currency_code'], $pfMetals, true) ? t('portfolio.buyform.unit_gram') : ui_e($editItem['currency_code']);
    $pfFigures = $pfCost(
        ui_asset($editItem, ui_num((float) $pfAmount, max(0, strlen((string) strrchr($pfAmount, '.')) - 1)) . ' ' . $pfUnit . ' × ' . ui_money((float) $editItem['buy_rate'])),
        ui_money($pfPaid)
    ) . ($pfPriced ? ui_axis($pfPaid, $pfBid, $pfTarget, ($summary['inflation_method'] ?? '') === 'monthly') : '') . ui_kv($pfFacts);
    $pfPlanHtml = '';
    if ($pfSchedule) {
        $pfPlanRows = [];
        foreach ($pfSchedule['installments'] as $pfRow) {
            $pfState = $pfRow['paid'] ? 'portfolio.overview.paid' : ($pfRow['no'] === $pfSchedule['paid_count'] + 1 ? 'portfolio.buyform.next' : 'portfolio.buyform.upcoming');
            $pfPlanRows[] = [(string) $pfRow['no'], ui_date($pfRow['due_date']) . '<span class="sub' . ($pfRow['paid'] ? ' gain' : '') . '">' . t($pfState) . '</span>', ui_money((float) $pfRow['amount'])];
        }
        $pfPlanHtml = '<div class="pf-form-planbox">' . $pfPlan(t('portfolio.buyform.plan_progress', ['count' => $pfSchedule['count'], 'done' => $pfSchedule['paid_count']]) . ' · ' . ui_e($editItem['installment_card'] ?? ''), $pfPlanRows) . '</div>';
    }
} else {
    // Filled in by v/purchase-form.js, which switches between the empty and the filled state.
    $pfFigures = $pfCost('', '')
        . ui_kv([[t('portfolio.buyform.if_sold'), '<span data-s="value"></span>'], [t('portfolio.buyform.first_payment'), '<span data-s="first"></span>'], [t('portfolio.buyform.last_payment'), '<span data-s="last"></span>']])
        . '<p class="s muted" data-s="note"></p>';
    $pfPlanHtml = '<div class="pf-form-planbox" data-s="plan" hidden>' . $pfPlan('', [['', '', '']]) . '</div>';
}
$pfTitle = $editItem ? 'portfolio.buyform.sum_saved' : 'portfolio.buyform.sum_new';
?>
<form method="POST" class="pf-form-grid" id="purchase-form">
    <?= ui_hidden(['action' => $editItem ? 'edit' : 'add'] + ($editItem ? ['id' => (int) $editItem['id'], 'tags_shown' => '1'] : [])) ?>
    <?= ui_panel(t($editItem ? 'portfolio.buyform.edit_title' : 'portfolio.nav.new_purchase'), '<div class="pf-form-secs">'
        . $pfSec(t('portfolio.buyform.what'), '<div class="fg g3">' . $pfWhat . '</div>')
        . $pfSec(t('portfolio.buyform.when'), '<div class="fg g3">' . $pfWhen . '</div>')
        . $pfSec(t('portfolio.buyform.how_paid'), '<div class="fg ' . ($pfCount ? 'g4' : 'g3') . '" data-s="pay">' . $pfPay . '</div>')
        . $pfSec(t('portfolio.buyform.sort'), $pfSort) . '</div>') ?>
    <aside class="panel pf-form-sum" aria-labelledby="pf-form-sum-title">
        <div class="ph"><div><h2 id="pf-form-sum-title"><?= t($pfTitle) ?></h2><?php if ($editItem): ?><p class="s muted"><?= t($pfFailed ? 'portfolio.buyform.sum_until_fixed' : 'portfolio.buyform.sum_after_save') ?></p><?php endif; ?></div></div>
<?php if (!$editItem): ?>
        <div data-s="empty"><?= ui_empty('portfolio', t('portfolio.buyform.empty_title'), t('portfolio.buyform.empty_text')) ?></div>
<?php endif; ?>
        <div class="pf-form-body" data-s="filled"<?= $editItem ? '' : ' hidden' ?>><div class="pf-form-figs"><?= $pfFigures ?></div><?= $pfPlanHtml ?></div>
    </aside>
    <div class="pf-form-act">
        <?= ui_btn(ui_icon('clock', 'pf-form-busy') . '<span data-s="save">' . t($editItem ? 'portfolio.buyform.save_edit' : 'portfolio.buyform.save_new') . '</span>', 'pri', 'check', ['type' => 'submit', 'id' => 'purchase-save']) ?>
        <?= ui_btn(t('portfolio.form.cancel'), '', null, ['href' => 'portfolio.php?view=purchases']) ?>
    </div>
</form>
<?= ui_data('purchase-form-data', [
    'live' => !$editItem,
    'turkish' => getAppLocale() === 'tr',
    'currencies' => $pfCurrencyData,
    'rates' => (object) $pfRates,
    'holidays' => InstallmentSchedule::FIXED_HOLIDAYS,
    'text' => [
        'perGram' => $pfText('portfolio.buyform.per_gram'),
        'perUnit' => $pfText('portfolio.buyform.per_unit'),
        'today' => $pfText('portfolio.buyform.today_ask'),
        'gram' => $pfText('portfolio.buyform.unit_gram'),
        'none' => $pfText('portfolio.buyform.not_available'),
        'spread' => $pfText('portfolio.buyform.spread'),
        'noPrice' => $pfText('portfolio.buyform.no_price'),
        'noSource' => $pfText('portfolio.buyform.no_source'),
        'saving' => $pfText('portfolio.buyform.saving'),
    ],
]) ?>
