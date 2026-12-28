<?php
/**
 * Portfolio overview: is the money beating inflation, what was made, what is still owed, where it sits.
 * Uses from portfolio.php: $summary, $distribution, $oldestDate, $annualizedReturn
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['pf-ov'];

if (empty($summary['items'])) {
    echo '<div class="panel pf-ov-empty">' . ui_empty('portfolio', t('portfolio.empty_title'), t('portfolio.overview.empty'),
        ui_btn(t('portfolio.nav.new_purchase'), 'pri', 'plus', ['href' => 'portfolio.php?view=purchase_form'])) . '</div>';

    return;
}

$cost = (float) $summary['total_cost'];
$ask = (float) $summary['total_value'];
$bid = (float) ($summary['total_value_buy'] ?? $ask);
$target = (float) ($summary['inflation_target'] ?? 0);

$gapCell = static function (float $gap, ?float $percent): array|string {
    $tone = $gap >= 0 ? 'gain' : 'loss';

    return '<span class="num ' . $tone . '">' . ($gap >= 0 ? '▲ ' : '▼ ') . ui_money(abs($gap)) . '</span>'
        . ($percent !== null ? '<span class="sub ' . $tone . '">' . ui_percent($percent) . '</span>' : '');
};

/* ─── Lead: sell-back value against the inflation target ─── */
$gap = (float) ($summary['inflation_gap'] ?? 0);
$gapPercent = $summary['inflation_gap_percent'] ?? null;
$ahead = $gap >= 0;
$name = static fn(string $title, string $sub): string => '<span class="hi">' . $title . '</span><span class="sub">' . $sub . '</span>';

if (($summary['inflation_method'] ?? 'annual') === 'monthly') {
    $tuikTarget = $summary['inflation_target_tuik'] ?? null;
    $rows = [
        [$name('ENAG', t('portfolio.overview.enag_sub')), ui_money($target), $gapCell($gap, $gapPercent), ui_month($summary['inflation_enag_last'] ?? null)],
        [$name('TÜİK', t('portfolio.overview.tuik_sub')),
            $tuikTarget !== null ? ui_money((float) $tuikTarget) : t('ui.no_data'),
            $tuikTarget !== null ? $gapCell((float) ($summary['inflation_gap_tuik'] ?? 0), $summary['inflation_gap_percent_tuik'] ?? null) : t('ui.no_data'),
            $tuikTarget !== null ? ui_month($summary['inflation_tuik_last'] ?? null) : t('ui.no_data')],
    ];
    $lastColumn = t('portfolio.overview.last_data');
    $how = t('portfolio.overview.how_monthly');
} else {
    $meta = $summary['inflation_meta'] ?? ['source' => 'manual', 'updated_at' => null];
    $rows = [[
        $name(t('portfolio.overview.annual_rate'), t('portfolio.summary.inflation_note', [
            'rate' => formatNumberLocalized((float) ($summary['inflation_rate'] ?? 0), 2),
            'source' => (string) $meta['source'],
            'date' => $meta['updated_at'] ? formatDate((string) $meta['updated_at']) : '–',
        ])),
        ui_money($target), $gapCell($gap, $gapPercent), ui_percent((float) ($summary['inflation_rate'] ?? 0)),
    ]];
    $lastColumn = t('portfolio.overview.rate');
    $how = t('portfolio.overview.how_annual');
}
?>
<section class="panel pf-ov-hero">
    <div class="ph"><h2><?= t('portfolio.overview.title') ?></h2></div>
    <div class="pb">
        <div class="pf-ov-lead">
            <div class="stack" style="gap:6px">
                <p class="muted"><?= t('portfolio.overview.if_sold') ?></p>
                <p class="big"><?= ui_money($bid) ?></p>
            </div>
            <div class="pf-ov-verdict">
                <p class="strong"><?= t($ahead ? 'portfolio.overview.ahead' : 'portfolio.overview.behind') ?></p>
                <p class="pf-ov-gap <?= $ahead ? 'gain' : 'loss' ?>"><span class="num"><?= ($ahead ? '▲ ' : '▼ ') . ui_money(abs($gap)) ?></span><?= $gapPercent !== null ? ' ' . ui_percent((float) $gapPercent) : '' ?></p>
                <p class="s muted"><?= t($ahead ? 'portfolio.overview.above' : 'portfolio.overview.below') ?></p>
            </div>
        </div>
        <div class="pf-ov-axis"><?= ui_axis($cost, $bid, $target, ($summary['inflation_method'] ?? '') === 'monthly') ?></div>
    </div>
    <?= ui_table([[t('portfolio.overview.measure'), ''], [t('portfolio.overview.target_today'), 'r'], [t('portfolio.summary.inflation_gap'), 'r'], [$lastColumn, 'r']], $rows, t('portfolio.overview.targets'), ['widths' => [34, 22, 28, 16]]) ?>
    <div class="pf"><p class="s muted"><?= $how ?></p></div>
</section>
<?php

/* ─── Against cost ─── */
$valuation = static function (string $title, string $sub, float $value) use ($cost, $name): array {
    $diff = $value - $cost;

    return [$name($title, $sub), '<span class="hi">' . ui_money($value) . '</span>',
        '<span class="' . ui_tone($diff) . '">' . ui_money($diff, 2, true) . '</span><span class="sub">' . ui_delta($cost > 0 ? $diff / $cost * 100 : 0.0) . '</span>'];
};
ob_start();
?>
<section class="panel">
    <div class="ph"><h2><?= t('portfolio.overview.against_cost') ?></h2></div>
    <div class="pb"><div class="stack" style="gap:4px"><p class="muted"><?= t('portfolio.summary.total_cost') ?></p><p class="pf-ov-fig"><?= ui_money($cost) ?></p></div></div>
    <div class="pf-ov-flush"><?= ui_table([[t('portfolio.overview.valued_at'), ''], [t('portfolio.overview.value_today'), 'r'], [t('portfolio.overview.profit_loss'), 'r']], [
        $valuation(t('portfolio.overview.bid'), t('portfolio.overview.bid_sub'), $bid),
        $valuation(t('portfolio.overview.ask'), t('portfolio.overview.ask_sub'), $ask),
    ], t('portfolio.overview.against_cost'), ['widths' => [40, 29, 31]]) ?></div>
    <div class="pb">
        <div class="stack" style="gap:4px">
            <h3><?= t('portfolio.overview.annualised') ?></h3>
<?php if ($annualizedReturn === null): ?>
            <p class="muted"><?= t('portfolio.overview.annualised_none') ?></p>
<?php else: ?>
            <p class="pf-ov-fig"><?= ui_delta($annualizedReturn * 100) ?> <span class="s muted"><?= t('portfolio.overview.per_year') ?></span></p>
            <p class="s muted"><?= t('portfolio.overview.approx') ?> <?= ui_date($oldestDate) ?></p>
<?php endif; ?>
        </div>
    </div>
</section>
<?php
$costPanel = ob_get_clean();

/* ─── Distribution ─── */
$names = [];
foreach ($summary['items'] as $item) {
    $names[$item['currency_code']] = $item;
}
$distributionTotal = array_sum(array_column($distribution, 'value'));
$distributionMax = max(array_column($distribution, 'value') ?: [0]);
$rows = array_map(static fn(array $d): array => [
    ui_asset($names[$d['currency_code']]),
    '<span class="pf-ov-share"><span class="pf-ov-track" aria-hidden="true"><i style="width:' . round($distributionMax > 0 ? $d['value'] / $distributionMax * 100 : 0, 1) . '%"></i></span><span class="strong">' . ui_percent((float) $d['percent'], 1) . '</span></span>',
    ui_money((float) $d['value']),
], $distribution);
$distributionPanel = ui_panel(t('portfolio.overview.distribution'), ui_table(
    [[t('portfolio.overview.asset'), ''], [t('portfolio.overview.share'), ''], [t('portfolio.overview.value_ask'), 'r']],
    $rows, t('portfolio.overview.distribution'),
    ['class' => 'cards pf-ov-dist', 'foot' => [t('ui.total'), ui_percent(100, 0), ui_money($distributionTotal)], 'widths' => [26, 54, 20]]
), ['pad' => false]);

/* ─── Installments ─── */
$withPlan = array_values(array_filter($summary['items'], static fn(array $it): bool => !empty($it['installments'])));
$active = array_values(array_filter($withPlan, static fn(array $it): bool => ($it['installments']['active'] ?? false) === true));

if ($active === []) {
    $done = $withPlan === [] ? '' : ui_panel(t('portfolio.overview.debt'), '<div class="stack" style="gap:4px"><p class="strong">' . t('portfolio.installment.completed') . '</p><p class="muted">' . t('portfolio.overview.all_paid') . '</p></div>');
    echo '<div class="cols c2">' . $costPanel . '<div class="stack" style="gap:20px">' . $done . $distributionPanel . '</div></div>';

    return;
}

$remaining = (float) $summary['installment_remaining'];
$monthlyDue = $summary['installment_monthly_due'] ?? [];
$maxDue = $monthlyDue !== [] ? max($monthlyDue) : 0;
$nextMonth = array_key_first($monthlyDue);
$facts = [
    [t('portfolio.overview.debt_count'), ui_num((int) $summary['installment_active_count'], 0)],
    [t('portfolio.overview.debt_net'), ui_money($bid - $remaining)],
];
if ($nextMonth !== null) {
    $facts[] = [t('portfolio.overview.next_due') . ', ' . ui_month((string) $nextMonth), ui_money((float) $monthlyDue[$nextMonth])];
}
?>
<div class="cols c2 pf-ov-even">
    <?= $costPanel ?>
    <section class="panel">
        <div class="ph"><h2><?= t('portfolio.overview.debt') ?></h2></div>
        <div class="pb">
            <div class="stack" style="gap:4px"><p class="muted"><?= t('portfolio.overview.debt_left') ?></p><p class="pf-ov-fig"><?= ui_money($remaining) ?></p></div>
            <?= ui_kv($facts) ?>
<?php if ($monthlyDue !== []): ?>
            <div class="sec">
                <h3><?= t('portfolio.overview.by_month') ?></h3>
                <ul class="pf-ov-months">
<?php foreach ($monthlyDue as $month => $due): $strong = $month === $nextMonth ? 'strong' : ''; ?>
                    <li><span class="<?= $strong ?>"><?= ui_month((string) $month) ?></span><span class="pf-ov-track" aria-hidden="true"><i style="width:<?= round($maxDue > 0 ? $due / $maxDue * 100 : 0, 1) ?>%"></i></span><span class="<?= $strong ?>"><?= ui_money((float) $due) ?></span></li>
<?php endforeach; ?>
                </ul>
            </div>
<?php endif; ?>
        </div>
    </section>
</div>
<?php
$rows = [];
foreach ($active as $it) {
    $plan = $it['installments'];
    $lists = ['paid' => '', 'due' => ''];
    $counts = ['paid' => 0, 'due' => 0];
    foreach ($plan['installments'] as $row) {
        $key = $row['paid'] ? 'paid' : 'due';
        $lists[$key] .= '<li class="' . ($key === 'due' && $counts['due'] === 0 ? 'strong' : '') . '">' . ui_icon($row['paid'] ? 'check' : 'clock')
            . '<span class="num">' . (int) $row['no'] . '/' . (int) $plan['count'] . '</span><span>' . ui_date((string) $row['due_date']) . '</span><span>' . ui_money((float) $row['amount']) . '</span></li>';
        $counts[$key]++;
    }
    $rows[] = [
        ui_asset($it, ui_num((float) $it['amount'], 2) . ' ' . ui_e($it['currency_symbol'] ?? '') . ', ' . ui_date((string) $it['buy_date'])),
        ui_e($it['installment_card'] ?? ''),
        ui_money((float) $plan['total']),
        ['<div class="pf-ov-sch"><div><span class="sub">' . t('portfolio.overview.paid') . ': ' . $counts['paid'] . '</span><ul class="pf-ov-paid">' . $lists['paid'] . '</ul></div><div><span class="sub">' . t('portfolio.overview.to_pay') . ': ' . $counts['due'] . '</span><ul>' . $lists['due'] . '</ul></div></div>', 'pf-ov-cell'],
        '<span class="hi">' . ui_money((float) $plan['remaining']) . '</span>',
    ];
}
echo ui_panel(t('portfolio.installment.title'), ui_table(
    [[t('portfolio.installment.col_item'), ''], [t('portfolio.installment.col_card'), ''], [t('portfolio.installment.col_total'), 'r'], [t('portfolio.installment.col_schedule'), ''], [t('portfolio.installment.col_remaining'), 'r']],
    $rows, t('portfolio.installment.title'),
    ['class' => 'cards pf-ov-inst', 'foot' => [t('ui.total'), '', ui_money(array_sum(array_map(static fn(array $it): float => (float) $it['installments']['total'], $active))), '', ui_money($remaining)], 'widths' => [22, 8, 14, 42, 14]]
), ['pad' => false, 'id' => 'installments', 'foot' => '<p class="s muted">' . t('portfolio.installment.footnote') . '</p>']);
echo $distributionPanel;
