<?php
/**
 * New goal, or edit ?goal=ID. Shown again with the typed values after a failed save.
 * Uses from portfolio.php: $goals, $goalProgress, $goalSources, $groups, $tags, $banks, $currencies, $summary,
 * $currencyRatesMap, $adminDepositRate, $isDepositComparisonEnabled
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/goal_parts.php';

$viewCss = ['goal'];
$viewScripts = ['v/goals.js'];
$headActions = '';

$goalPosted = in_array($_POST['action'] ?? '', ['add_goal', 'edit_goal'], true);
$goalAsked = $goalPosted ? ($_POST['action'] === 'edit_goal' ? ($_POST['goal_id'] ?? '') : null) : ($_GET['goal'] ?? null);
$goalSaved = null;
if ($goalAsked !== null) {
    foreach ($goals as $goalRow) {
        // Compared as text, so "3abc" is not goal 3
        if (is_string($goalAsked) && $goalAsked === (string) $goalRow['id']) {
            $goalSaved = $goalRow;
        }
    }
    if ($goalSaved === null) {
        echo '<div class="panel">' . ui_empty('goal', t('portfolio.goal.not_found_title'), t('portfolio.goal.not_found_text'), ui_btn(t('portfolio.goal.back'), '', null, ['href' => 'portfolio.php?view=goals'])) . '</div>';

        return;
    }
}
$goalId = (int) ($goalSaved['id'] ?? 0);
$goalCtx = goal_context($groups, $tags, $summary['items'] ?? [], $currencyRatesMap, $isDepositComparisonEnabled);

/* ─── Field values: typed, saved or default ─── */
$goalPost = static fn(string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$goalErrors = [];
if ($goalPosted) {
    $goalValues = [];
    foreach (['name', 'target_type', 'target_currency', 'bank_slug', 'target_value', 'percent_date_mode', 'percent_date_start', 'percent_date_end', 'percent_period_months', 'deposit_rate', 'deadline', 'deadline_preset'] as $goalKey) {
        $goalValues[$goalKey] = $goalPost('goal_' . $goalKey);
    }
    if (trim($goalValues['name']) === '') {
        $goalErrors['name'] = t('portfolio.goal.error_name');
    }
    if ((float) $goalValues['target_value'] <= 0) {
        $goalErrors['target_value'] = t('portfolio.goal.error_target');
    }
    if (in_array($goalValues['target_type'], ['amount', 'currency_value'], true) && $goalValues['target_currency'] === '') {
        $goalErrors['target_currency'] = t('portfolio.goal.error_currency');
    }
    $goalRows = [];
    foreach ((array) ($_POST['goal_source_type'] ?? []) as $goalKey => $goalRow) {
        $goalSourceId = $_POST['goal_source_id'][$goalKey] ?? null;
        if (is_string($goalRow) && isset(GOAL_SOURCE_ICONS[$goalRow]) && is_string($goalSourceId) && (int) $goalSourceId > 0) {
            $goalRows[] = [$goalRow, (int) $goalSourceId];
        }
    }
} else {
    $goalValues = [
        'name' => $goalSaved['name'] ?? '',
        'target_type' => $goalSaved['target_type'] ?? 'value',
        'target_currency' => $goalSaved['target_currency'] ?? '',
        'bank_slug' => $goalSaved['bank_slug'] ?? '',
        'target_value' => $goalSaved ? rtrim(rtrim((string) $goalSaved['target_value'], '0'), '.') : '',
        'percent_date_mode' => $goalSaved['percent_date_mode'] ?? 'all',
        'percent_date_start' => $goalSaved['percent_date_start'] ?? '',
        'percent_date_end' => $goalSaved['percent_date_end'] ?? '',
        'percent_period_months' => $goalSaved['percent_period_months'] ?? 12,
        'deposit_rate' => isset($goalSaved['deposit_rate']) ? (float) $goalSaved['deposit_rate'] : '',
        'deadline' => $goalSaved['goal_deadline'] ?? '',
        'deadline_preset' => empty($goalSaved['goal_deadline']) ? '' : 'custom',
    ];
    $goalRows = array_map(static fn(array $s): array => [$s['source_type'], (int) $s['source_id']], $goalSources[$goalId] ?? []);
}
$goalType = in_array($goalValues['target_type'], GOAL_TYPES, true) ? $goalValues['target_type'] : 'value';
$goalMode = in_array($goalValues['percent_date_mode'], GOAL_PERCENT_MODES, true) ? $goalValues['percent_date_mode'] : 'all';
$goalPreset = $goalValues['deadline_preset'];

/* ─── Options ─── */
$goalCurrencyOptions = ['' => t('portfolio.goal.choose')];
foreach ($currencies as $goalRow) {
    $goalCurrencyOptions[$goalRow['code']] = ui_e($goalRow['code'] . ' · ' . localizedCurrencyName($goalRow));
}
$goalBankOptions = ['' => t('portfolio.goal.all_banks')];
foreach ($banks as $goalRow) {
    $goalBankOptions[$goalRow['slug']] = ui_e($goalRow['name']);
}
// A currency or bank that was switched off later must survive an edit
foreach ([['target_currency', &$goalCurrencyOptions], ['bank_slug', &$goalBankOptions]] as [$goalKey, &$goalOptions]) {
    $goalKept = (string) $goalValues[$goalKey];
    if ($goalKept !== '' && !isset($goalOptions[$goalKept])) {
        $goalOptions[$goalKept] = ui_e($goalKept);
    }
}
unset($goalOptions);

$goalLabels = $goalModeHints = $goalModeOptions = [];
foreach (GOAL_TYPES as $goalKey) {
    $goalLabels[$goalKey] = goal_text('label_' . (in_array($goalKey, ['value', 'cost'], true) ? 'lira' : $goalKey));
}
foreach (GOAL_PERCENT_MODES as $goalKey) {
    $goalModeHints[$goalKey] = goal_text('mode_hint_' . $goalKey);
    $goalModeOptions[$goalKey] = t('portfolio.goal.mode_' . $goalKey);
}
$goalSourceData = ['group' => [], 'tag' => [], 'item' => []];
foreach (['group' => 'groups', 'tag' => 'tags', 'item' => 'items'] as $goalKey => $goalList) {
    foreach (array_keys($goalCtx[$goalList]) as $goalSourceId) {
        $goalSourceData[$goalKey][] = ['id' => (string) $goalSourceId] + goal_source($goalCtx, $goalKey, (int) $goalSourceId);
    }
}

/** One source line; the empty ones in <template> are filled by goals.js. */
$goalSourceRow = static function (string $type, string $id = '', string $name = '', string $detail = ''): string {
    return '<li>' . ui_icon(GOAL_SOURCE_ICONS[$type]) . '<input type="hidden" name="goal_source_type[]" value="' . $type . '"><input type="hidden" name="goal_source_id[]" value="' . ui_e($id) . '">'
        . '<span><span class="strong">' . ui_e($name) . '</span><small>' . ui_e($detail) . '</small></span>'
        . ui_ibtn('x', t('common.remove') . ': ' . ui_e($name), 'quiet', ['data-source-remove' => true]) . '</li>';
};

/** Field group that belongs to some choices only; hidden fields are also disabled by goals.js. */
$goalWhen = static fn(string $name, bool $on, string $html): string => '<div data-when="' . $name . '"' . ($on ? '' : ' hidden') . '>' . $html . '</div>';
?>
<a class="goal-back" href="portfolio.php?view=goals"><?= ui_icon('right') . t('portfolio.goal.back') ?></a>
<div class="cols<?= $goalSaved ? ' c21' : '' ?>">
    <section class="panel<?= $goalSaved ? '' : ' goal-new' ?>">
        <div class="ph"><h2><?= t($goalSaved ? 'portfolio.goal.edit_title' : 'portfolio.goal.new') ?></h2></div>
        <form class="pb" id="goal-form" method="POST" action="portfolio.php?view=goals">
            <?= ui_hidden($goalSaved ? ['action' => 'edit_goal', 'goal_id' => $goalId] : ['action' => 'add_goal']) ?>
            <?= ui_input(t('portfolio.goal.name'), ['name' => 'goal_name', 'value' => $goalValues['name'], 'placeholder' => goal_text('name_placeholder'), 'maxlength' => 100, 'required' => true], '', $goalErrors['name'] ?? '') ?>
            <fieldset class="f">
                <legend class="strong goal-legend"><?= t('portfolio.goal.measure') ?></legend>
                <div class="goal-types">
<?php foreach (GOAL_TYPES as $goalKey): ?>
                    <label class="check goal-type"><input type="radio" name="goal_target_type" value="<?= $goalKey ?>"<?= $goalKey === $goalType ? ' checked' : '' ?>><span><span class="strong"><?= t('portfolio.goal.type_' . $goalKey) ?></span><small><?= t('portfolio.goal.about_' . $goalKey) ?></small></span></label>
<?php endforeach; ?>
                </div>
            </fieldset>
            <div class="sec">
                <h3><?= t('portfolio.goal.target') ?></h3>
                <div class="fg g2">
                    <?= $goalWhen('currency', in_array($goalType, ['amount', 'currency_value'], true), ui_select(t('portfolio.goal.currency'), $goalCurrencyOptions, $goalValues['target_currency'], ['name' => 'goal_target_currency', 'id' => 'goal-currency'], '', $goalErrors['target_currency'] ?? '')) ?>
                    <?= ui_input(ui_e($goalLabels[$goalType]), ['name' => 'goal_target_value', 'id' => 'goal-target', 'type' => 'number', 'value' => $goalValues['target_value'], 'step' => '0.000001', 'min' => '0.000001', 'inputmode' => 'decimal', 'placeholder' => in_array($goalType, ['value', 'cost'], true) ? '500000' : '', 'required' => true], t('portfolio.goal.drawdown_hint'), $goalErrors['target_value'] ?? '') ?>
                    <?= $goalWhen('percent', $goalType === 'percent', ui_select(t('portfolio.goal.mode'), $goalModeOptions, $goalMode, ['name' => 'goal_percent_date_mode', 'id' => 'goal-mode'], ui_e($goalModeHints[$goalMode]))) ?>
                    <?= $goalWhen('range', $goalType === 'percent' && $goalMode === 'range', ui_input(t('portfolio.goal.range_start'), ['name' => 'goal_percent_date_start', 'type' => 'date', 'value' => $goalValues['percent_date_start']])) ?>
                    <?= $goalWhen('range', $goalType === 'percent' && $goalMode === 'range', ui_input(t('portfolio.goal.range_end'), ['name' => 'goal_percent_date_end', 'type' => 'date', 'value' => $goalValues['percent_date_end']])) ?>
                    <?= $goalWhen('since_first', $goalType === 'percent' && $goalMode === 'since_first', ui_input(t('portfolio.goal.months'), ['name' => 'goal_percent_period_months', 'type' => 'number', 'value' => $goalValues['percent_period_months'], 'min' => 1, 'max' => 120, 'inputmode' => 'numeric'], t('portfolio.goal.months_hint'))) ?>
                    <?= $goalWhen('deadline', $goalType !== 'percent', ui_select(t('portfolio.goal.deadline'), [
                        '' => t('portfolio.goals.deadline_none'),
                        '1m' => t('portfolio.goal.deadline_1m'),
                        '3m' => t('portfolio.goal.deadline_3m'),
                        '6m' => t('portfolio.goal.deadline_6m'),
                        '9m' => t('portfolio.goal.deadline_9m'),
                        '1y' => t('portfolio.goal.deadline_1y'),
                        'custom' => t('portfolio.goal.deadline_custom'),
                    ], $goalPreset, ['name' => 'goal_deadline_preset', 'id' => 'goal-preset'])) ?>
                    <?= $goalWhen('date', $goalType !== 'percent' && $goalPreset !== '', ui_input(t('portfolio.goal.deadline_date'), ['name' => 'goal_deadline', 'id' => 'goal-deadline', 'type' => 'date', 'value' => $goalValues['deadline']], t('portfolio.goal.deadline_filled'))) ?>
                </div>
            </div>
            <div class="sec" id="goal-sources">
                <h3><?= t('portfolio.goal.count_title') ?></h3>
                <p class="s muted"><?= t('portfolio.goal.sources_help') ?></p>
                <ul class="goal-rows" id="goal-rows"<?= $goalRows === [] ? ' hidden' : '' ?>><?php foreach ($goalRows as [$goalKey, $goalSourceId]) {
                    $goalRow = goal_source($goalCtx, $goalKey, $goalSourceId);
                    echo $goalSourceRow($goalKey, (string) $goalSourceId, $goalRow['name'], $goalRow['detail']);
                } ?></ul>
                <p class="muted" id="goal-rows-none"<?= $goalRows === [] ? '' : ' hidden' ?>><?= t('portfolio.goal.sources_none') ?></p>
                <div class="goal-add">
                    <?= ui_select(t('portfolio.goal.source_type'), ['group' => t('portfolio.goal.source_group'), 'tag' => t('portfolio.goal.source_tag'), 'item' => t('portfolio.goal.source_item')], 'group', ['id' => 'goal-source-type', 'autocomplete' => 'off']) ?>
                    <?= ui_select(t('portfolio.goal.pick_group'), array_column(array_map(static fn(array $s): array => ['id' => $s['id'], 'text' => ui_e($s['option'])], $goalSourceData['group']), 'text', 'id'), '', ['id' => 'goal-source-id', 'autocomplete' => 'off']) ?>
                    <?= ui_btn(t('portfolio.goal.source_add'), '', 'plus', ['id' => 'goal-source-add']) ?>
                </div>
                <div class="fg g2"><?= ui_select(t('portfolio.goals.bank'), $goalBankOptions, $goalValues['bank_slug'], ['name' => 'goal_bank_slug'], t('portfolio.goal.bank_hint')) ?></div>
            </div>
            <div class="sec">
                <h3><?= t('portfolio.goal.deposit_title') ?></h3>
                <div class="fg g2"><?= ui_input(t('portfolio.goal.deposit_rate'), ['name' => 'goal_deposit_rate', 'type' => 'number', 'value' => $goalValues['deposit_rate'], 'step' => '0.01', 'min' => 0, 'max' => 200, 'inputmode' => 'decimal', 'placeholder' => t('portfolio.goals.deposit_rate_placeholder', ['rate' => rtrim(rtrim(formatNumberLocalized($adminDepositRate, 2), '0'), ',.')])], t('portfolio.goal.deposit_rate_hint')) ?></div>
            </div>
            <div class="sec"><div class="goal-save"><?= ui_btn(t($goalSaved ? 'portfolio.goal.save' : 'portfolio.goal.create'), 'pri', 'check', ['type' => 'submit']) . ui_btn(t('ui.cancel'), '', null, ['href' => 'portfolio.php?view=goals']) ?></div></div>
        </form>
    </section>
<?php if ($goalSaved): $gp = $goalProgress[$goalId]; ?>
    <aside class="panel goal-narrow">
        <div class="ph"><div><h2><?= t('portfolio.goal.saved_title') ?></h2><p class="s muted"><?= t('portfolio.goal.saved_text') ?></p></div></div>
        <div class="goal-body"><?= goal_progress($goalCtx, $goalSaved, $gp) . goal_deposit($goalCtx, $goalSaved, $gp) ?></div>
    </aside>
<?php endif; ?>
</div>
<?php
foreach (array_keys(GOAL_SOURCE_ICONS) as $goalKey) {
    echo '<template id="goal-row-' . $goalKey . '">' . $goalSourceRow($goalKey) . '</template>';
}
echo ui_data('goal-data', [
    'labels' => $goalLabels,
    'modeHints' => $goalModeHints,
    'sources' => $goalSourceData,
    'pick' => ['group' => goal_text('pick_group'), 'tag' => goal_text('pick_tag'), 'item' => goal_text('pick_item')],
    'remove' => html_entity_decode(t('common.remove'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
    'nothing' => goal_text('nothing_to_add'),
    'duplicate' => goal_text('source_duplicate'),
]);
