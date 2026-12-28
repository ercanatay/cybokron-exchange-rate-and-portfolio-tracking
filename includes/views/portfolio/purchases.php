<?php
/**
 * Purchases: filters, bulk group and tag actions, and one row per purchase.
 * Uses from portfolio.php: $summary, $filteredItems, $filteredTotalCost, $filteredTotalValue, $filteredCurrencyTotals,
 * $hasFilters, $filterGroup, $filterTag, $filterCurrencyType, $filterDateFrom, $filterDateTo,
 * $groups, $tags, $itemTags, $metalCurrencyTypes, $messageType
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['pf-buy'];

if (empty($summary['items'])) {
    echo '<div class="panel">' . ui_empty('portfolio', t('portfolio.empty_title'), t('portfolio.purchases.empty'),
        ui_btn(t('portfolio.nav.new_purchase'), 'pri', 'plus', ['href' => 'portfolio.php?view=purchase_form'])) . '</div>';

    return;
}

$viewScripts = ['v/pf-buy.js'];

/* ─── Filters in the URL ─── */
$activeFilters = array_filter([
    'group' => $filterGroup, 'currency_type' => $filterCurrencyType, 'tag' => $filterTag,
    'date_from' => $filterDateFrom, 'date_to' => $filterDateTo,
], static fn(mixed $value): bool => is_string($value) && $value !== '');
$listUrl = static fn(array $filters): string => 'portfolio.php?' . http_build_query(['view' => 'purchases'] + $filters);
// This list also appears after saving a purchase, where the current URL still belongs to the form.
$hereUrl = $listUrl($activeFilters);
$clearUrl = $listUrl([]);

$groupOptions = $tagOptions = $groupColors = $tagColors = [];
foreach ($groups as $row) {
    $groupOptions[(int) $row['id']] = ui_e(trim(($row['icon'] ?? '') . ' ' . $row['name']));
    $groupColors[(int) $row['id']] = $row['color'];
}
foreach ($tags as $row) {
    $tagOptions[(int) $row['id']] = ui_e($row['name']);
    $tagColors[(int) $row['id']] = $row['color'];
}
$typeOptions = ['precious_metal' => t('portfolio.purchases.type_metal'), 'fiat' => t('portfolio.purchases.type_fiat')];

/* ─── Small formatters ─── */
$trimmed = static function (float $value, int $min, int $max): string {
    $fraction = rtrim(substr(strrchr(number_format($value, $max, '.', ''), '.'), 1), '0');

    return ui_num($value, max($min, strlen($fraction)));
};
// Four decimals only matter for low rates such as USD or JPY.
$rateText = static fn(float $rate): string => $trimmed($rate, 2, $rate >= 100 ? 2 : 4);
$quantity = static fn(float $amount, string $code, ?string $type): string => '<span class="num">' . $trimmed($amount, 0, 6) . ' '
    . (in_array($type, $metalCurrencyTypes, true) ? t('portfolio.purchases.gram') : ui_e($code)) . '</span>';
$subline = static fn(string $html, string $class = ''): string => '<span class="' . trim('sub ' . $class) . '">' . $html . '</span>';
$pair = static fn(string $label, string $value): string => '<span class="pf-buy-lv"><span>' . $label . '</span> <span>' . $value . '</span></span>';

$tools = '<div class="row">'
    . (Auth::check() && Auth::isAdmin() ? ui_post_button(ui_btn(t('portfolio.purchases.update_rates'), 'sm', 'refresh', ['type' => 'submit']), ['action' => 'update_rates'], '', ['action' => $hereUrl]) : '')
    . ui_btn(t('portfolio.purchases.export'), 'sm', 'down', ['href' => 'portfolio_export.php', 'download' => true]) . '</div>';

/* ─── Filter form ─── */
ob_start();
?>
<div class="pf-buy-top">
    <form method="GET" action="portfolio.php" class="pf-buy-filters" aria-label="<?= ui_e(t('portfolio.filter.title')) ?>">
        <?= ui_select(t('portfolio.filter.group'), ['' => t('portfolio.groups.all')] + $groupOptions + ['none' => t('portfolio.groups.no_group')], $activeFilters['group'] ?? '', ['name' => 'group']) ?>
        <?= ui_select(t('portfolio.purchases.type'), ['' => t('portfolio.filter.all_types')] + $typeOptions, $activeFilters['currency_type'] ?? '', ['name' => 'currency_type']) ?>
<?php if ($tags !== []): ?>
        <?= ui_select(t('portfolio.filter.tag'), ['' => t('portfolio.purchases.all_tags')] + $tagOptions + ['none' => t('portfolio.tags.no_tag')], $activeFilters['tag'] ?? '', ['name' => 'tag'], '', '', 'pf-buy-wide') ?>
<?php endif; ?>
        <?= ui_input(t('portfolio.purchases.from'), ['type' => 'date', 'name' => 'date_from', 'id' => 'date_from', 'value' => $activeFilters['date_from'] ?? '']) ?>
        <?= ui_input(t('portfolio.purchases.until'), ['type' => 'date', 'name' => 'date_to', 'id' => 'date_to', 'value' => $activeFilters['date_to'] ?? '']) ?>
        <div class="pf-buy-go"><?= ui_btn(t('portfolio.filter.apply'), '', 'filter', ['type' => 'submit']) ?></div>
        <?= ui_hidden(['view' => 'purchases'], false) ?>
    </form>
<?php
/* ─── Result of the filter: count, removable filters, totals ─── */
if ($hasFilters) {
    $chips = [];
    foreach ($activeFilters as $key => $value) {
        [$label, $text, $dot] = match ($key) {
            'group' => [t('portfolio.filter.group'), $value === 'none' ? t('portfolio.groups.no_group') : ($groupOptions[(int) $value] ?? ui_e($value)), $groupColors[(int) $value] ?? null],
            'tag' => [t('portfolio.filter.tag'), $value === 'none' ? t('portfolio.tags.no_tag') : ($tagOptions[(int) $value] ?? ui_e($value)), $tagColors[(int) $value] ?? null],
            'currency_type' => [t('portfolio.purchases.type_short'), $typeOptions[$value] ?? ui_e($value), null],
            'date_from' => [t('portfolio.purchases.from'), ui_date($value), null],
            'date_to' => [t('portfolio.purchases.until'), ui_date($value), null],
        };
        $plain = html_entity_decode(strip_tags($label . ': ' . $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $chips[] = '<a class="pill"' . ui_attrs(['href' => $listUrl(array_diff_key($activeFilters, [$key => 1])), 'aria-label' => t('portfolio.purchases.remove_filter') . ': ' . $plain]) . '>'
            . ($dot !== null ? ui_dot($dot) : '') . '<span>' . $label . ': ' . $text . '</span>' . ui_icon('x') . '</a>';
    }
    ?>
    <section class="pf-buy-sum" aria-label="<?= ui_e(t('portfolio.purchases.result')) ?>">
        <div class="row">
            <h3 class="pf-buy-count"><?= t('portfolio.purchases.result_count', ['count' => count($filteredItems), 'total' => (int) $summary['item_count']]) ?></h3>
            <?= implode('', $chips) ?>
            <?= ui_btn(t('portfolio.purchases.clear_filters'), 'quiet sm', null, ['href' => $clearUrl]) ?>
        </div>
<?php if ($filteredItems !== []):
        $bidTotal = array_sum(array_map(static fn(array $it): float => (float) ($it['value_try_buy'] ?? $it['value_try']), $filteredItems));
        $targetTotal = array_sum(array_map(static fn(array $it): float => (float) ($it['inflation_target'] ?? 0), $filteredItems));
        $change = static function (float $value) use ($filteredTotalCost): string {
            $diff = $value - $filteredTotalCost;

            return '<span class="' . ui_tone($diff) . '">' . ui_money($diff, 0, true) . '</span> ' . ui_delta($filteredTotalCost > 0 ? $diff / $filteredTotalCost * 100 : 0.0);
        };
        echo ui_stats([
            [t('portfolio.purchases.total_cost'), ui_money($filteredTotalCost, 0), t('portfolio.purchases.at_buy_rate')],
            [t('portfolio.purchases.value_bid'), ui_money($bidTotal, 0), $change($bidTotal)],
            [t('portfolio.purchases.value_ask'), ui_money($filteredTotalValue, 0), $change($filteredTotalValue)],
            [t(($summary['inflation_method'] ?? 'annual') === 'monthly' ? 'portfolio.purchases.target_today' : 'portfolio.purchases.target_today_annual'),
                ui_money($targetTotal, 0), $targetTotal > 0 ? t('portfolio.summary.inflation_gap') . ' ' . ui_delta(($bidTotal - $targetTotal) / $targetTotal * 100) : ''],
        ], 2, 4);
        $names = array_column($filteredItems, null, 'currency_code');
        ?>
        <div class="pf-buy-cur"><span class="muted"><?= t('portfolio.purchases.total_amount') ?></span><ul>
<?php foreach ($filteredCurrencyTotals as $total): ?>
            <li><span class="pf-buy-code"><?= ui_e($total['code']) ?></span> <?= $quantity((float) $total['total_amount'], $total['code'], $total['type']) ?> <span class="muted"><?= ui_e(localizedCurrencyName($names[$total['code']])) ?></span></li>
<?php endforeach; ?>
        </ul></div>
<?php endif; ?>
    </section>
<?php
}
echo '</div>';

if ($filteredItems === []) {
    echo '<div class="pf-buy-none">' . ui_empty('filter', t('portfolio.purchases.none_title'), t('portfolio.purchases.none_text'), ui_btn(t('portfolio.purchases.clear_filters'), '', null, ['href' => $clearUrl])) . '</div>';
    echo ui_panel(t('portfolio.purchases.title', ['count' => (int) $summary['item_count']]), ob_get_clean(), ['pad' => false, 'actions' => $tools]);

    return;
}

/* ─── Selection and bulk actions ─── */
// A refused bulk action keeps the ticks and the chosen group or tag.
$posted = $messageType === 'error' && $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
$ticked = is_array($posted['selected_ids'] ?? null) ? array_map('intval', array_filter($posted['selected_ids'], 'is_scalar')) : [];
$chosen = static fn(string $field): string => is_string($posted[$field] ?? null) ? $posted[$field] : '';
?>
<div class="pf-buy-bar">
    <label class="check pf-buy-ck"><input type="checkbox" id="select-all"><span><?= t('common.select_all') ?></span></label>
    <span class="s muted"><?= t('portfolio.purchases.newest_first') ?></span>
</div>
<section class="pf-buy-bulk" id="bulk-actions-bar" aria-label="<?= ui_e(t('portfolio.purchases.bulk_label')) ?>" hidden>
    <div class="pf-buy-bn"><strong id="bulk-count" data-one="<?= ui_e(t('portfolio.purchases.selected_one')) ?>" data-many="<?= ui_e(t('portfolio.purchases.selected', ['count' => '#'])) ?>"></strong><?= ui_btn(t('portfolio.purchases.clear_selection'), 'quiet sm', null, ['id' => 'bulk-clear']) ?></div>
<?php if ($groupOptions !== []): ?>
    <form method="POST" action="<?= ui_e($hereUrl) ?>" class="pf-buy-bf">
        <?= ui_hidden() ?>
        <?= ui_select(t('portfolio.filter.group'), ['' => t('portfolio.bulk.select_group')] + $groupOptions, $chosen('bulk_group_id'), ['name' => 'bulk_group_id', 'required' => true]) ?>
        <?= ui_btn(t('portfolio.purchases.assign_group'), '', null, ['type' => 'submit', 'name' => 'action', 'value' => 'bulk_assign_group']) ?>
        <?= ui_btn(t('portfolio.purchases.remove_group'), 'quiet', null, ['type' => 'submit', 'name' => 'action', 'value' => 'bulk_remove_group', 'formnovalidate' => true]) ?>
    </form>
<?php endif; ?>
<?php if ($tagOptions !== []): ?>
    <form method="POST" action="<?= ui_e($hereUrl) ?>" class="pf-buy-bf">
        <?= ui_hidden() ?>
        <?= ui_select(t('portfolio.filter.tag'), ['' => t('portfolio.bulk.select_tag')] + $tagOptions, $chosen('bulk_tag_id'), ['name' => 'bulk_tag_id', 'required' => true]) ?>
        <?= ui_btn(t('portfolio.purchases.assign_tag'), '', null, ['type' => 'submit', 'name' => 'action', 'value' => 'bulk_assign_tag']) ?>
        <?= ui_btn(t('portfolio.purchases.remove_tag'), 'quiet', null, ['type' => 'submit', 'name' => 'action', 'value' => 'bulk_remove_tag']) ?>
    </form>
<?php endif; ?>
</section>
<p class="sr" id="bulk-status" role="status"></p>
<?php

/* ─── Cells ─── */
$tagMenu = static function (int $id, string $name, array $own) use ($tags, $hereUrl): string {
    $ownIds = array_map(static fn(array $tag): int => (int) $tag['id'], $own);
    $line = static function (array $tag, bool $on) use ($id, $hereUrl): string {
        $label = t($on ? 'portfolio.inline.remove_tag' : 'portfolio.inline.assign_tag') . ': ' . $tag['name'];

        return ui_post_button(
            '<button type="submit" aria-label="' . ui_e($label) . '">' . ui_dot($tag['color']) . '<span class="pf-buy-tn">' . ui_e($tag['name']) . '</span><span class="pf-buy-act">' . ui_icon($on ? 'x' : 'plus') . t($on ? 'common.remove' : 'common.add') . '</span></button>',
            ['action' => $on ? 'inline_remove_tag' : 'inline_assign_tag', 'portfolio_id' => $id, 'tag_id' => (int) $tag['id']],
            '',
            ['action' => $hereUrl]
        );
    };
    $free = array_filter($tags, static fn(array $tag): bool => !in_array((int) $tag['id'], $ownIds, true));
    $head = static fn(string $text): string => '<span class="pf-buy-ph">' . $text . '</span>';

    return ui_btn(t('portfolio.filter.tag'), 'quiet sm', 'plus', ['popovertarget' => 'pf-buy-tags-' . $id, 'aria-label' => t('portfolio.purchases.tag_menu') . ': ' . $name])
        . '<div class="pop pf-buy-pop" popover id="pf-buy-tags-' . $id . '" role="group" aria-label="' . ui_e(t('portfolio.table.tags') . ': ' . $name) . '">'
        . ($own !== [] ? $head(t('portfolio.purchases.tags_on')) . implode('', array_map(static fn(array $tag): string => $line($tag, true), $own)) : '')
        . ($free !== [] ? $head(t('portfolio.purchases.tags_free')) . implode('', array_map(static fn(array $tag): string => $line($tag, false), $free)) : $head(t('portfolio.purchases.tags_all_on')))
        . '</div>';
};

$rows = [];
foreach ($filteredItems as $it) {
    $id = (int) $it['id'];
    $code = (string) $it['currency_code'];
    $name = localizedCurrencyName($it);
    $own = $itemTags[$id] ?? [];
    $cost = (float) $it['cost_try'];
    $ask = (float) $it['value_try'];
    $bid = (float) ($it['value_try_buy'] ?? $ask);
    $rate = (float) ($it['current_rate'] ?? 0);
    $amount = $quantity((float) $it['amount'], $code, $it['currency_type'] ?? null);

    $asset = '<div class="pf-buy-a"><label class="check pf-buy-ck"><input type="checkbox" class="row-checkbox"' . ui_attrs(['value' => $id, 'checked' => in_array($id, $ticked, true), 'aria-label' => $name . ', ' . formatDate((string) $it['buy_date']) . ': ' . t('portfolio.purchases.select')]) . '></label>'
        . '<div class="pf-buy-b">' . ui_asset($it) . '<div class="pf-buy-meta">'
        . (!empty($it['group_name']) ? ui_dot_badge('<span class="pf-buy-tn">' . ui_e(trim(($it['group_icon'] ?? '') . ' ' . $it['group_name'])) . '</span>', $it['group_color'] ?? null) : '<span class="s muted">' . t('portfolio.groups.no_group') . '</span>')
        . implode('', array_map(static fn(array $tag): string => '<span class="pf-buy-tag">' . ui_icon('tag') . '<span class="pf-buy-tn">' . ui_e($tag['name']) . '</span></span>', $own))
        . ($tags !== [] ? $tagMenu($id, $name, $own) : '') . '</div>'
        . (trim((string) ($it['notes'] ?? '')) !== '' ? '<p class="s muted pf-buy-tn">' . t('portfolio.purchases.note') . ': ' . ui_e($it['notes']) . '</p>' : '')
        . '</div></div>';

    $amountCell = '<span class="hi">' . $amount . '</span>';
    $plan = $it['installments'] ?? null;
    if ($plan !== null) {
        $amountCell .= $subline((trim((string) ($it['installment_card'] ?? '')) !== '' ? ui_e($it['installment_card']) . ', ' : '') . '<span class="num">' . t('portfolio.purchases.installments', ['paid' => (int) $plan['paid_count'], 'count' => (int) $plan['count']]) . '</span>');
        $amountCell .= $plan['active']
            ? $subline($pair(t('portfolio.installment.remaining_short'), ui_money((float) $plan['remaining'], 0))) . $subline($pair(t('portfolio.installment.next_due_short'), ui_date((string) $plan['next_due_date'])))
            : $subline(ui_icon('check') . t('portfolio.installment.completed'), 'gain pf-buy-ok');
    }

    $rateCell = '<span class="hi">' . $rateText((float) $it['buy_rate']) . '</span>' . $subline(ui_date((string) $it['buy_date']))
        . $subline($pair(t('portfolio.purchases.now'), $rate > 0 ? '<b class="pf-buy-n">' . $rateText($rate) . '</b>' : t('common.not_available')));

    $valueCell = $rate > 0
        ? '<span class="hi">' . ui_money($bid, 0) . '</span>' . $subline($pair(t('portfolio.purchases.cost'), ui_money($cost, 0)))
            . $subline($pair(t('portfolio.purchases.pl_bid'), ui_delta((float) ($it['profit_percent_buy'] ?? $it['profit_percent']))))
            . $subline($pair(t('portfolio.purchases.pl_ask'), ui_delta((float) $it['profit_percent'])))
            . $subline($pair(t('portfolio.purchases.ask_value'), ui_money($ask, 0)))
        : '<span class="hi">' . ui_money($cost, 0) . '</span>' . $subline(t('portfolio.purchases.no_rate'));

    $inflationCell = $yearCell = '<span class="muted">' . t('common.not_available') . '</span>';
    if (isset($it['inflation_target'])) {
        $target = (float) $it['inflation_target'];
        $inflationCell = ($rate > 0 && ($it['inflation_gap_percent'] ?? null) !== null
            ? '<span class="pf-buy-gap">' . ui_delta((float) $it['inflation_gap_percent']) . '</span>' . ui_mini($cost, $bid, $target)
            : $subline(t('portfolio.purchases.gap_later')))
            . $subline($pair(t('portfolio.purchases.target'), '<b class="pf-buy-n">' . ui_money($target, 0) . '</b>'))
            . (($it['inflation_target_tuik'] ?? null) !== null ? $subline($pair('TÜİK', ui_money((float) $it['inflation_target_tuik'], 0))) : '');
    }
    if (isset($it['inflation_target_1y'])) {
        $needed = $rate > 0 ? ($it['inflation_target_1y_needed_percent'] ?? null) : null;
        $yearCell = '<span class="hi">' . ui_money((float) $it['inflation_target_1y'], 0) . '</span>' . $subline(ui_date((string) $it['inflation_target_1y_date']))
            . ($needed === null ? '' : ((float) $needed > 0
                ? $subline($pair(t('portfolio.purchases.needed'), '<span class="num">▲ ' . ui_percent((float) $needed) . '</span>'))
                : $subline(ui_icon('check') . t('portfolio.purchases.beaten'), 'gain pf-buy-ok')));
    }

    $plainText = static fn(string $html): string => html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $actions = '<span class="pf-buy-acts">'
        . ui_ibtn('edit', t('portfolio.table.edit_action', ['currency' => $name]), 'quiet sm', ['href' => 'portfolio.php?edit=' . $id])
        . ui_ibtn('trash', t('portfolio.table.delete_action', ['currency' => $name]), 'quiet danger sm', [
            'data-open' => 'pf-buy-delete', 'data-delete' => $id, 'data-asset' => $name, 'data-amount' => $plainText($amount),
            'data-date' => formatDate((string) $it['buy_date']), 'data-cost' => $plainText(ui_money($cost)),
        ]) . '</span>';

    $rows[] = [$asset, [$amountCell, 'pf-buy-o3'], [$rateCell, 'pf-buy-o4'], [$valueCell, 'pf-buy-o1'], [$inflationCell, 'pf-buy-o2'], [$yearCell, 'pf-buy-o5'], [$actions, 'pf-buy-o6']];
}

echo '<div class="pf-buy-list">' . ui_table([
    [t('portfolio.purchases.col_purchase'), ''], [t('portfolio.table.amount'), 'r'], [t('portfolio.purchases.col_buy_rate'), 'r'], [t('portfolio.purchases.col_value'), 'r'],
    [t('portfolio.purchases.col_inflation'), 'r'], [t('portfolio.purchases.col_one_year'), 'r'], ['<span class="sr">' . t('portfolio.table.actions') . '</span>', 'r'],
], $rows, t('portfolio.table.caption'), ['class' => 'cards dense', 'id' => 'portfolio-table', 'widths' => [29, 12, 11, 15, 16, 12, 5]]) . '</div>';
?>
<details class="pf-buy-help">
    <summary><?= ui_icon('info') . t('portfolio.purchases.help') ?></summary>
    <dl>
<?php foreach ([
    'portfolio.purchases.col_value' => 'portfolio.purchases.help_value',
    'portfolio.purchases.col_inflation' => 'portfolio.table.inflation_target_hint',
    'portfolio.purchases.help_bar' => 'portfolio.purchases.help_bar_text',
    'portfolio.purchases.col_one_year' => 'portfolio.table.inflation_target_1y_hint',
    'portfolio.purchases.help_round' => 'portfolio.purchases.help_round_text',
] as $term => $text): ?>
        <div><dt><?= t($term) ?></dt><dd><?= t($text) ?></dd></div>
<?php endforeach; ?>
    </dl>
</details>
<?php
echo ui_panel(t('portfolio.purchases.title', ['count' => (int) $summary['item_count']]), ob_get_clean(), ['pad' => false, 'actions' => $tools]);

$viewDialogs = ui_dialog('pf-buy-delete', t('portfolio.purchases.delete_title'),
    '<form method="POST" id="pf-buy-delete-form"' . ui_attrs(['action' => $hereUrl]) . ' hidden>' . ui_hidden(['action' => 'delete']) . '<input type="hidden" name="id" id="pf-buy-delete-id" value=""></form><p>' . t('portfolio.table.delete_confirm') . ' ' . t('portfolio.purchases.delete_text') . '</p>'
    . ui_kv([
        [t('portfolio.overview.asset'), '<span data-fill="asset"></span>'],
        [t('portfolio.table.amount'), '<span data-fill="amount"></span>'],
        [t('portfolio.purchases.buy_date'), '<span data-fill="date"></span>'],
        [t('portfolio.purchases.cost'), '<span data-fill="cost"></span>'],
    ]), [
        'foot' => ui_btn(t('portfolio.purchases.keep'), '', null, ['data-close' => true]) . ui_btn(t('portfolio.purchases.delete'), 'solid-danger', 'trash', ['type' => 'submit', 'form' => 'pf-buy-delete-form']),
    ]);
