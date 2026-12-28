<?php
/**
 * Goals: one card per goal with progress, deposit comparison, sources and purchase period.
 * Uses from portfolio.php: $goals, $goalProgress, $goalSources, $groups, $tags, $itemTags, $banks, $summary,
 * $currencyRatesMap, $isDepositComparisonEnabled
 * ?goal=ID&period=3m counts only recent purchases for that one goal; goals.js loads the card from there.
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/goal_parts.php';

$viewCss = ['goal'];
$viewScripts = ['v/goals.js'];
$goalNew = ui_btn(t('portfolio.goal.new'), 'pri', 'plus', ['href' => 'portfolio.php?view=goal_form']);
$headActions = $goalNew;

if ($goals === []) {
    echo '<div class="panel">' . ui_empty('goal', t('portfolio.goal.empty_title'), t('portfolio.goal.empty_text'), $goalNew) . '</div>';

    return;
}

$goalCtx = goal_context($groups, $tags, $summary['items'] ?? [], $currencyRatesMap, $isDepositComparisonEnabled);
$goalBankNames = array_column($banks, 'name', 'slug');
// After a POST the address can still be the form's, so every form here names the list
$goalForm = ['action' => 'portfolio.php?view=goals'];

$goalPeriods = ['' => t('portfolio.goals.period_all')];
foreach (['7d', '14d', '1m', '3m', '6m', '9m', '1y'] as $goalKey) {
    $goalPeriods[$goalKey] = t('portfolio.goal.period_' . $goalKey);
}
$goalPeriod = is_string($_GET['period'] ?? null) && isset($goalPeriods[$_GET['period']]) ? $_GET['period'] : '';
$goalPeriodId = $goalPeriod !== '' && is_string($_GET['goal'] ?? null) ? (int) $_GET['goal'] : 0;

$goalDeadline = static function (?string $date, ?int $months): string {
    if (!$date) {
        return '';
    }
    if ($date < date('Y-m-d')) {
        return ui_badge(t('portfolio.goals.deadline_expired'), 'loss', 'alert');
    }
    if (!$months) {
        return ui_badge(t('portfolio.goal.deadline_soon'), 'warn', 'clock');
    }

    return ui_badge($months === 1 ? t('portfolio.goal.deadline_one') : str_replace(':months', (string) $months, t('portfolio.goals.deadline_remaining')), '', 'clock');
};

/** Which purchase dates a percent goal counts; null when the visitor can choose a period instead. */
$goalDates = static function (array $goal, array $sources) use ($itemTags, $goalCtx): ?string {
    $mode = $goal['target_type'] === 'percent' ? $goal['percent_date_mode'] : null;
    if (!in_array($mode, ['range', 'since_first'], true)) {
        return null;
    }
    [$from, $to] = [$goal['percent_date_start'], $goal['percent_date_end']];
    if ($mode === 'since_first') {
        $from = $to = null;
        foreach ($goalCtx['items'] as $id => $item) {
            if (!empty($goal['bank_slug']) && ($item['bank_slug'] ?? '') !== $goal['bank_slug']) {
                continue;
            }
            $itemTagIds = array_map('intval', array_column($itemTags[$id] ?? [], 'id'));
            foreach ($sources as $source) {
                $sourceId = (int) $source['source_id'];
                $match = match ($source['source_type']) {
                    'group' => (int) ($item['group_id'] ?? 0) === $sourceId,
                    'tag' => in_array($sourceId, $itemTagIds, true),
                    default => (int) $id === $sourceId,
                };
                if ($match && ($from === null || $item['buy_date'] < $from)) {
                    $from = $item['buy_date'];
                }
            }
        }
        if ($from !== null) {
            $to = (new DateTime($from))->modify('+' . (int) ($goal['percent_period_months'] ?? 12) . ' months')->format('Y-m-d');
        }
    }

    return $from && $to
        ? t('portfolio.goal.counted_between', ['from' => formatDate($from), 'to' => formatDate($to)])
        : t('portfolio.goal.counted_all');
};

$goalCodes = array_unique(array_filter(array_column($goals, 'target_currency')));
sort($goalCodes);
?>
<div class="goal-filter" id="goal-filter" role="group" aria-label="<?= t('portfolio.goal.filter_label') ?>">
    <div class="row">
<?php foreach (['favorites' => ['star', t('portfolio.goals.favorites')], 'group' => ['group', t('portfolio.goal.filter_group')], 'tag' => ['tag', t('portfolio.goal.filter_tag')]] as $goalKey => [$goalIcon, $goalLabel]): ?>
        <button type="button" class="pill" aria-pressed="false" data-filter="<?= $goalKey ?>"><?= ui_icon($goalIcon) . $goalLabel ?></button>
<?php endforeach; ?>
    </div>
    <?= ui_select(t('portfolio.goal.filter_currency'), ['' => t('portfolio.goal.all_currencies')] + array_combine($goalCodes, array_map('ui_e', $goalCodes)), '', ['id' => 'goal-filter-currency', 'autocomplete' => 'off']) ?>
    <?= ui_btn(t('portfolio.goal.filter_clear'), 'quiet', 'x', ['data-filter-clear' => true, 'hidden' => true]) ?>
</div>
<div class="goal-list" data-period-error="<?= t('portfolio.goal.period_error') ?>">
<?php
foreach ($goals as $goal):
    $goalId = (int) $goal['id'];
    $goalSrc = $goalSources[$goalId] ?? [];
    $gp = $goalProgress[$goalId];
    if ($goalId === $goalPeriodId) {
        $gp = Portfolio::computeGoalProgress([$goal], $summary['items'] ?? [], $itemTags, $goalSources, $currencyRatesMap, $goalPeriod)[$goalId];
    }
    $goalType = $goal['target_type'];
    $goalFav = !empty($goal['is_favorite']);
    $goalName = (string) $goal['name'];
    $goalUnit = in_array($goalType, ['amount', 'currency_value'], true) ? (string) $goal['target_currency'] : '';
    $goalBank = $goalBankNames[$goal['bank_slug'] ?? ''] ?? '';
    $goalCount = (int) $gp['item_count'];

    $goalStatus = '';
    if ($goalType === 'drawdown') {
        $goalStatus = $gp['percent'] <= 0 ? ui_badge(t('portfolio.goal.limit_passed'), 'loss', 'alert') : ($gp['percent'] < 25 ? ui_badge(t('portfolio.goal.limit_near'), 'warn', 'alert') : '');
    } elseif (goal_reached($goal, $gp) && !goal_rate_missing($goalCtx, $goal)) {
        $goalStatus = ui_badge(t('portfolio.goal.reached'), 'gain', 'check');
    }
    $goalDatesText = $goalDates($goal, $goalSrc);
    $goalDep = goal_deposit($goalCtx, $goal, $gp);
    ?>
    <article class="panel" id="goal-<?= $goalId ?>" data-favorite="<?= (int) $goalFav ?>" data-sources="<?= ui_e(implode(' ', array_unique(array_column($goalSrc, 'source_type')))) ?>" data-currency="<?= ui_e($goal['target_currency']) ?>">
        <div class="goal-top">
            <?= ui_post_button(ui_ibtn('star', t($goalFav ? 'portfolio.goals.favorite_remove' : 'portfolio.goals.favorite_add'), $goalFav ? 'quiet goal-fav' : 'quiet', ['type' => 'submit']), ['action' => 'toggle_goal_favorite', 'goal_id' => $goalId], '', $goalForm) ?>
            <h2><?= ui_e($goalName) ?></h2>
            <div class="goal-act">
                <?= ui_ibtn('edit', t('portfolio.goal.edit_named', ['name' => $goalName]), 'quiet', ['href' => 'portfolio.php?view=goal_form&goal=' . $goalId]) ?>
                <?= ui_post_button(ui_ibtn('trash', t('portfolio.goal.delete_named', ['name' => $goalName]), 'quiet danger', ['type' => 'submit']), ['action' => 'delete_goal', 'goal_id' => $goalId], goal_text('delete_confirm', ['name' => $goalName]), $goalForm) ?>
            </div>
            <div class="goal-meta">
                <span><?= t('portfolio.goal.type_' . $goalType) ?></span>
                <?= $goalType === 'percent' ? ui_badge(t('portfolio.goal.mode_' . ($goal['percent_date_mode'] ?: 'all'))) : '' ?>
                <?= $goalUnit !== '' ? ui_badge(ui_e($goalUnit)) : '' ?>
                <?= $goalBank !== '' ? ui_badge(ui_e($goalBank), '', 'bank') : '' ?>
                <span class="num"><?= t('portfolio.goal.count' . ($goalCount === 1 ? '_one' : ''), ['n' => $goalCount]) ?></span>
                <?= $goalStatus . $goalDeadline($goal['goal_deadline'], $gp['deadline_months']) ?>
                <span class="goal-busy" hidden><?= ui_badge(t('portfolio.goal.busy'), 'info', 'refresh') ?></span>
            </div>
        </div>
        <div class="goal-body<?= $goalDep === '' ? ' goal-one' : '' ?>">
            <?= goal_progress($goalCtx, $goal, $gp) . $goalDep ?>
<?php if ($goalSrc === []): ?>
            <?= ui_note(t('portfolio.goal.no_sources'), 'warn') ?>
            <div><?= ui_btn(t('portfolio.goal.add_a_source'), '', 'plus', ['href' => 'portfolio.php?view=goal_form&goal=' . $goalId . '#goal-sources']) ?></div>
<?php endif; ?>
        </div>
<?php if ($goalSrc !== []): ?>
        <div class="goal-foot">
            <div class="goal-src"><span class="s muted"><?= t('portfolio.goal.sources') ?></span><?php foreach ($goalSrc as $goalRow) {
                echo ui_badge(ui_e(goal_source($goalCtx, $goalRow['source_type'], (int) $goalRow['source_id'])['name']), '', GOAL_SOURCE_ICONS[$goalRow['source_type']]);
            } ?></div>
            <?= $goalDatesText !== null
                ? '<p class="s muted">' . $goalDatesText . '</p>'
                : ui_select(t('portfolio.goal.period'), $goalPeriods, $goalId === $goalPeriodId ? $goalPeriod : '', ['data-goal-period' => $goalId, 'autocomplete' => 'off']) ?>
        </div>
<?php endif; ?>
    </article>
<?php endforeach; ?>
</div>
<div class="panel" id="goal-none" hidden><?= ui_empty('filter', t('portfolio.goal.none_title'), t('portfolio.goal.none_text'), ui_btn(t('portfolio.goal.filter_clear'), '', 'x', ['data-filter-clear' => true])) ?></div>
<p class="s muted"><?= t('portfolio.goal.footnote') ?></p>
