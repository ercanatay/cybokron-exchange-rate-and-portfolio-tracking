<?php
/**
 * Parts shared by goals.php and goal_form.php: figures, progress, deposit comparison, source labels.
 * $ctx: groups and tags (id => row), items (id => row), rates (code => lira), deposit (comparison switched on).
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

const GOAL_TYPES = ['value', 'cost', 'amount', 'currency_value', 'percent', 'cagr', 'drawdown'];
const GOAL_PERCENT_MODES = ['all', 'range', 'since_first', 'weighted'];
const GOAL_SOURCE_ICONS = ['group' => 'group', 'tag' => 'tag', 'item' => 'portfolio'];

function goal_context(array $groups, array $tags, array $items, array $rates, bool $deposit): array
{
    return [
        'groups' => array_column($groups, null, 'id'),
        'tags' => array_column($tags, null, 'id'),
        'items' => array_column($items, null, 'id'),
        'rates' => $rates,
        'deposit' => $deposit,
    ];
}

/** Two decimals, or up to four when the number needs them (0.0025 XAU). */
function goal_number(float $x): string
{
    $decimals = 2;
    while ($decimals < 4 && abs($x - round($x, $decimals)) > 0.00001) {
        $decimals++;
    }

    return ($x < 0 ? '−' : '') . formatNumberLocalized(abs($x), $decimals);
}

/** A figure in the unit of the goal, plain text. */
function goal_plain(array $goal, float $x): string
{
    $sign = $x < 0 ? '−' : '';

    return match ($goal['target_type']) {
        'percent', 'cagr', 'drawdown' => $sign . strip_tags(ui_percent($x)),
        'amount' => goal_number($x) . ' ' . $goal['target_currency'],
        'currency_value' => $sign . formatNumberLocalized(abs($x), 2) . ' ' . $goal['target_currency'],
        default => $sign . goal_lira(abs($x)),
    };
}

/** Whole lira, with kuruş only for small amounts. */
function goal_lira(float $x): string
{
    return formatTRY($x, $x > 0 && $x < 1000 ? 2 : 0);
}

function goal_fig(string $text): string
{
    return '<span class="num">' . ui_e($text) . '</span>';
}

/** What a source points at, as plain text: name, detail (kind and date), option (text in the add list). */
function goal_source(array $ctx, string $type, int $id): array
{
    if ($type === 'item') {
        $item = $ctx['items'][$id] ?? null;
        if (!$item) {
            return ['name' => goal_text('source_gone_item', ['id' => $id]), 'detail' => goal_text('source_gone_item_sub')];
        }
        $amount = goal_number((float) $item['amount']);
        $date = formatDate((string) $item['buy_date']);

        return [
            'name' => localizedCurrencyName($item) . ' ' . $amount,
            'detail' => goal_text('source_item') . ' · ' . $date,
            'option' => $item['currency_code'] . ' · ' . $amount . ' · ' . $date,
        ];
    }
    $row = $ctx[$type === 'group' ? 'groups' : 'tags'][$id] ?? null;
    $name = $row ? trim(($type === 'group' ? ($row['icon'] ?? '') . ' ' : '') . $row['name']) : goal_text('source_gone_' . $type);

    return ['name' => $name, 'detail' => goal_text('source_' . $type), 'option' => $name];
}

/** Locale text as plain text, for attributes and data that are escaped later. */
function goal_text(string $key, array $params = []): string
{
    return html_entity_decode(t('portfolio.goal.' . $key, $params), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** The lira value could not be turned into the chosen currency because no bank quotes it. */
function goal_rate_missing(array $ctx, array $goal): bool
{
    return $goal['target_type'] === 'currency_value' && ($ctx['rates'][strtoupper((string) $goal['target_currency'])] ?? 0) <= 0;
}

function goal_reached(array $goal, array $gp): bool
{
    return $goal['target_type'] !== 'drawdown' && $gp['target'] > 0 && $gp['current'] >= $gp['target'];
}

function goal_progress(array $ctx, array $goal, array $gp): string
{
    $current = (float) $gp['current'];
    $target = (float) $gp['target'];
    $percent = (float) $gp['percent'];
    $rest = $target - $current;
    $two = static fn(string $a, string $x, string $b, string $y, string $tone = ''): string => '<div class="goal-fig"><div><span class="k">' . $a . '</span><span class="' . trim('v ' . $tone) . '">' . $x
        . '</span></div><div class="e"><span class="k">' . $b . '</span><span class="g">' . $y . '</span></div></div>';

    if ($goal['target_type'] === 'drawdown') {
        $tone = $percent > 50 ? 'gain' : ($percent > 0 ? 'warn' : 'loss');

        return '<div class="goal-prog">' . $two(t('portfolio.goal.loss_now'), ($current > 0 ? '▼ ' : '') . ui_percent($current), t('portfolio.goal.type_drawdown'), ui_percent($target), $current > 0 ? 'loss' : '')
            . ui_bar($percent, $tone, t('portfolio.goal.bar_drawdown'))
            . '<div class="goal-ends"><span>' . t('portfolio.goal.limit_full') . '</span><span>' . t('portfolio.goal.no_loss') . '</span></div><p>'
            . ($rest > 0
                ? '<span class="strong">' . ui_percent($percent, 1) . '</span> ' . t('portfolio.goal.room_left', ['points' => formatNumberLocalized($rest, 2)])
                : t('portfolio.goal.limit_passed_text')) . '</p></div>';
    }

    if (goal_rate_missing($ctx, $goal)) {
        return '<div class="goal-prog">' . $two(t('portfolio.goal.now'), t('ui.no_data'), t('portfolio.goal.target'), goal_fig(goal_plain($goal, $target)))
            . ui_note(t('portfolio.goal.no_rate', ['code' => $goal['target_currency']]), 'warn') . '</div>';
    }

    $done = goal_reached($goal, $gp);
    if ($done) {
        $line = '<span class="strong">' . t('portfolio.goal.reached') . '</span>' . ($rest < 0 ? ', ' . t('portfolio.goal.above', ['amount' => goal_plain($goal, -$rest)]) : '');
    } else {
        $left = in_array($goal['target_type'], ['percent', 'cagr'], true) ? goal_text('points', ['n' => formatNumberLocalized($rest, 2)]) : goal_plain($goal, $rest);
        // Rounding must not show 100% for a goal that is not there yet
        $line = '<span class="strong">' . ui_percent(min($percent, 99.9), 1) . '</span> ' . t('portfolio.goal.left', ['rest' => $left]);
    }

    return '<div class="goal-prog">' . $two(t('portfolio.goal.now'), goal_fig(goal_plain($goal, $current)), t('portfolio.goal.target'), goal_fig(goal_plain($goal, $target)), $current < 0 ? 'loss' : '')
        . ui_bar($percent, $done ? 'gain' : '', t('portfolio.goal.bar')) . '<p>' . $line . '</p></div>';
}

/** '' when the admin switched the comparison off or nothing is counted. */
function goal_deposit(array $ctx, array $goal, array $gp): string
{
    $deposit = (float) ($gp['deposit_value'] ?? 0);
    if (!$ctx['deposit'] || $deposit <= 0 || $gp['item_count'] <= 0) {
        return '';
    }
    $days = (int) $gp['deposit_days'];
    $rate = rtrim(rtrim(formatNumberLocalized((float) $gp['deposit_rate'], 2), '0'), ',.');
    $info = '<p class="s muted">' . t('portfolio.goal.deposit_info' . ($days === 1 ? '_one' : ''), ['rate' => $rate, 'days' => $days]) . '</p>';

    // Only these two are measured in lira, so only they can be set against the deposit
    if (!in_array($goal['target_type'], ['value', 'cost'], true)) {
        return '<div class="goal-dep"><h3>' . t('portfolio.goals.deposit_label') . '</h3><p class="goal-dep-one">' . goal_fig(goal_lira($deposit)) . '</p>' . $info . '</div>';
    }
    $current = (float) $gp['current'];
    $gap = $deposit - $current;
    $lead = abs($gap) < 0.5
        ? '<p class="strong">' . t('portfolio.goal.deposit_equal') . '</p>'
        : '<p class="strong ' . ($gap > 0 ? 'loss' : 'gain') . '">' . ($gap > 0 ? '▼ ' : '▲ ') . t('portfolio.goal.' . ($gap > 0 ? 'deposit_ahead' : 'portfolio_ahead'), ['amount' => goal_lira(abs($gap))]) . '</p>';

    return '<div class="goal-dep"><h3>' . t('portfolio.goal.deposit_title') . '</h3>'
        . ui_kv([[t('portfolio.goals.deposit_portfolio'), goal_fig(goal_lira($current))], [t('portfolio.goals.deposit_short'), goal_fig(goal_lira($deposit))]]) . $lead . $info . '</div>';
}
