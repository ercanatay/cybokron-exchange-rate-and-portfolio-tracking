<?php
/**
 * Inflation data: monthly ENAG and TÜİK series, and the annual rate used for projections.
 * Uses from admin.php: $message, $messageType
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['adm2'];
$viewScripts = ['v/adm2.js'];

$inflSeries = ['enag' => InflationProvider::getMonthlySeries('enag'), 'tuik' => InflationProvider::getMonthlySeries('tuik')];
$inflNames = ['enag' => 'ENAG', 'tuik' => 'TÜİK'];
$inflMeta = InflationProvider::getMeta();

$inflPeriods = array_map('strval', array_keys($inflSeries['enag'] + $inflSeries['tuik']));
rsort($inflPeriods);

// ui_percent() drops the sign, and a monthly rate can be negative.
$inflPercent = static fn(float $rate): string => ($rate < 0 ? '−' : '') . ui_percent($rate);
$inflShift = static fn(string $period, int $months): string => (new DateTimeImmutable($period . '-01'))->modify(sprintf('%+d months', $months))->format('Y-m');
$inflMonth = static fn(string $period, bool $year = true): string => t('admin.month.' . (int) substr($period, 5)) . ($year ? ' ' . substr($period, 0, 4) : '');

// The newest month that can be published; a later entry wins.
$inflLatest = max($inflPeriods[0] ?? '', (new DateTimeImmutable('first day of last month'))->format('Y-m'));

/* ─── A refused form keeps what was typed ─── */
$inflPosted = static fn(string $field): string => is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
$inflFailed = $messageType === 'error' ? $inflPosted('action') : '';

$inflSource = isset($inflSeries['enag'][$inflLatest]) && !isset($inflSeries['tuik'][$inflLatest]) ? 'tuik' : 'enag';
$inflPeriod = $inflLatest;
$inflRate = $inflRateError = $inflPeriodError = '';
if ($inflFailed === 'save_inflation_monthly') {
    $inflSource = $inflPosted('inflation_source') === 'tuik' ? 'tuik' : 'enag';
    $inflPeriod = $inflPosted('inflation_period');
    $inflRate = $inflPosted('inflation_monthly_rate');
    $inflNumber = str_replace(',', '.', $inflRate);
    if (!InflationProvider::isValidPeriod($inflPeriod)) {
        $inflPeriodError = t('admin.infl.period_error');
        $inflPeriod = '';
    }
    if (!is_numeric($inflNumber)) {
        $inflRateError = t('admin.infl.number_error');
    } elseif ((float) $inflNumber <= -50 || (float) $inflNumber >= 100) {
        $inflRateError = t('admin.infl.range_error');
    }
}
$inflAnnualFailed = $inflFailed === 'save_inflation_settings';

/* ─── Latest month and the monthly form ─── */
$inflFact = static function (string $source) use ($inflSeries, $inflNames, $inflLatest, $inflMonth, $inflPercent): string {
    $series = $inflSeries[$source];
    if (isset($series[$inflLatest])) {
        $value = $inflPercent($series[$inflLatest]);
        $note = t('admin.infl.entered');
    } else {
        $value = ui_badge(t('admin.infl.missing'), 'warn');
        $earlier = array_filter(array_map('strval', array_keys($series)), static fn(string $p): bool => $p < $inflLatest);
        $note = $earlier === [] ? '' : t('admin.infl.fallback_' . $source, ['month' => $inflMonth(max($earlier))]);
    }

    return '<div><dt>' . $inflNames[$source] . '</dt><dd>' . $value . ($note !== '' ? '<span class="s">' . $note . '</span>' : '') . '</dd></div>';
};

$inflChoices = [];
for ($i = 0; $i < 12; $i++) {
    $inflChoices[$inflShift($inflLatest, -$i)] = $inflMonth($inflShift($inflLatest, -$i));
}
$inflOther = $inflPeriod !== '' && !isset($inflChoices[$inflPeriod]);
$inflChoices[''] = t('admin.infl.other_month');

$inflMonthlyForm = '<form method="POST" class="adm2-form">' . ui_hidden(['action' => 'save_inflation_monthly']) . '<div class="fg adm2-monthly">'
    . ui_select(t('admin.inflation_monthly_source'), $inflNames, $inflSource, ['id' => 'inflation_source', 'name' => 'inflation_source'])
    . ui_select(t('admin.inflation_monthly_period'), $inflChoices, $inflOther || $inflPeriodError !== '' ? '' : $inflPeriod, ['id' => 'inflation_period', 'name' => 'inflation_period'])
    . '<div id="inflation_period_other"' . ($inflOther || $inflPeriodError !== '' ? '' : ' hidden') . '>'
    . ui_input(t('admin.infl.other_label'), ['id' => 'inflation_period_month', 'name' => 'inflation_period', 'type' => 'month', 'value' => $inflOther ? $inflPeriod : '', 'placeholder' => '2024-05', 'pattern' => '(19|20)\d{2}-(0[1-9]|1[0-2])', 'required' => true, 'disabled' => !$inflOther && $inflPeriodError === ''], '', $inflPeriodError) . '</div>'
    . ui_input(t('admin.inflation_monthly_rate'), ['id' => 'inflation_monthly_rate', 'name' => 'inflation_monthly_rate', 'value' => $inflRate, 'placeholder' => html_entity_decode(t('admin.infl.example')), 'inputmode' => 'decimal', 'spellcheck' => 'false', 'autocomplete' => 'off', 'required' => true, 'pattern' => '\s*[+\-]?\d+([.,]\d+)?\s*', 'title' => t('admin.infl.number_error')], '', $inflRateError)
    . '</div>' . ui_btn(t('admin.infl.save_month'), 'pri', null, ['type' => 'submit'])
    . '<p class="s muted">' . t('admin.infl.replace_note') . '</p></form>';

$inflLatestPanel = ui_panel(t('admin.infl.latest', ['month' => $inflMonth($inflLatest)]),
    '<dl class="adm2-two">' . $inflFact('enag') . $inflFact('tuik') . '</dl><div class="sec"><h3>' . t('admin.infl.enter') . '</h3>' . $inflMonthlyForm . '</div>',
    ['sub' => t('admin.infl.next', ['month' => $inflMonth($inflShift($inflLatest, 1), false)])]);

/* ─── Annual rate ─── */
$inflAnnualPanel = ui_panel(t('admin.infl.annual'), '<form method="POST" class="adm2-form">' . ui_hidden(['action' => 'save_inflation_settings'])
    . ui_input(t('admin.infl.annual_label'), ['id' => 'inflation_annual_rate', 'name' => 'inflation_annual_rate', 'value' => $inflAnnualFailed ? $inflPosted('inflation_annual_rate') : formatNumberLocalized((float) $inflMeta['rate'], 2), 'inputmode' => 'decimal', 'spellcheck' => 'false', 'autocomplete' => 'off', 'required' => true, 'pattern' => '\s*\d+([.,]\d+)?\s*', 'title' => t('admin.infl.number_error')],
        t('admin.infl.annual_hint'), $inflAnnualFailed ? t('admin.infl.annual_error') : '')
    . ui_switch(t('admin.infl.lock'), $inflAnnualFailed ? isset($_POST['inflation_locked']) : (bool) $inflMeta['locked'], ['name' => 'inflation_locked', 'value' => '1'], t('admin.infl.lock_hint'))
    . ui_btn(t('admin.infl.save_annual'), '', null, ['type' => 'submit']) . '</form>',
    ['sub' => t($inflMeta['source'] === 'auto' ? 'admin.infl.source_auto' : 'admin.infl.source_manual') . ' · ' . ui_datetime($inflMeta['updated_at'])]);

echo '<div class="cols c21">' . $inflLatestPanel . $inflAnnualPanel . '</div>';

/* ─── Series ─── */
if ($inflPeriods === []) {
    echo ui_panel(t('admin.inflation_monthly_title'), ui_empty('chart', t('admin.infl.empty'), t('admin.infl.empty_text'), ui_btn(t('admin.infl.first'), '', null, ['href' => '#inflation_monthly_rate'])), ['pad' => false]);

    return;
}

$inflMonths = array_map(static fn(int $i): string => $inflShift($inflLatest, $i - 11), range(0, 11));
$inflShown = [0.0];
foreach ($inflSeries as $series) {
    foreach (array_intersect_key($series, array_flip($inflMonths)) as $rate) {
        $inflShown[] = $rate;
    }
}
// The chart is always five gridlines high; the step grows until the values fit, below zero too.
foreach ([1, 2, 5, 10, 20, 50] as $inflStep) {
    $inflBelow = (int) ceil(-min($inflShown) / $inflStep);
    if ($inflBelow + ceil(max($inflShown) / $inflStep) <= 5) {
        break;
    }
}
$inflBar = static function (?float $rate, string $class) use ($inflStep, $inflBelow): string {
    $height = abs($rate ?? 0) / $inflStep * 20;

    return '<i class="' . $class . '" style="height:' . round($height, 1) . '%;bottom:' . round($inflBelow * 20 - ($rate < 0 ? $height : 0), 1) . '%"></i>';
};
$inflBars = $inflLabels = '';
foreach ($inflMonths as $i => $period) {
    $now = $period === $inflLatest ? 'now' : '';
    $inflBars .= '<span class="' . $now . '">' . $inflBar($inflSeries['enag'][$period] ?? null, '') . $inflBar($inflSeries['tuik'][$period] ?? null, 'b') . '</span>';
    $inflLabels .= '<span class="' . trim(($i % 2 === 0 ? 'o ' : '') . $now) . '">' . mb_substr($inflMonth($period, false), 0, 3) . '</span>';
}

$inflListed = array_slice($inflPeriods, 0, 18);
$inflRows = [];
foreach ($inflListed as $period) {
    $now = $period === $inflLatest;
    $cells = [];
    foreach ($inflSeries as $series) {
        $cells[] = isset($series[$period]) ? '<span class="' . ($now ? 'hi' : '') . '">' . $inflPercent($series[$period]) . '</span>' : ui_badge(t('admin.infl.missing'), 'warn');
    }
    $inflRows[] = ['<span class="row"><span class="' . ($now ? 'strong' : '') . '">' . $inflMonth($period) . '</span>' . ($now ? ui_badge(t('admin.infl.newest'), 'info') : '') . '</span>', ...$cells];
}
?>
<section class="panel">
    <div class="ph"><h2><?= t('admin.inflation_monthly_title') ?></h2></div>
    <div class="pb">
        <p class="s muted" style="max-width:80ch"><?= t('admin.inflation_monthly_desc') ?></p>
        <figure class="adm2-chart">
            <figcaption class="stack" style="gap:6px">
                <h3><?= t('admin.infl.last12') ?></h3>
                <span class="adm2-key s"><span><i></i>ENAG</span><span><i class="b"></i>TÜİK</span><span class="muted"><?= $inflStep === 1 ? t('admin.infl.grid_one') : t('admin.infl.grid', ['n' => $inflStep]) ?></span></span>
            </figcaption>
            <div role="img" aria-label="<?= ui_e(html_entity_decode(t('admin.infl.chart_label'))) ?>">
                <div class="adm2-bars"><?= $inflBars . ($inflBelow > 0 ? '<b style="bottom:' . $inflBelow * 20 . '%"></b>' : '') ?></div>
                <div class="adm2-months"><?= $inflLabels ?></div>
            </div>
        </figure>
    </div>
    <div class="adm2-hist"><?= ui_table([[t('admin.inflation_monthly_period'), ''], ['ENAG', 'r'], ['TÜİK', 'r']], $inflRows, t('admin.inflation_monthly_title'), ['widths' => [46, 24, 30], 'id' => 'inflation_history', 'row_attrs' => static fn(int $i): array => ['hidden' => $i >= 8]]) ?></div>
<?php if (count($inflListed) > 8): ?>
    <div class="pf"><div class="adm2-more"><?= ui_btn(t('admin.infl.show_all', ['n' => count($inflListed)]), 'quiet', 'chev', ['id' => 'inflation_history_all']) ?></div></div>
<?php endif; ?>
</section>
