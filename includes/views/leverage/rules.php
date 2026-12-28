<?php
/**
 * Leverage rules: where today's price stands between the levels of each rule, and the rule form.
 * Uses from leverage.php: $rules, $stats, $groups, $tags, $currencies, $currentRates
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['lev'];
$viewScripts = ['v/leverage-rules.js'];

$newRuleButton = ui_btn(t('leverage.list.new'), 'pri', 'plus', ['data-open' => 'rule-modal']);
$headActions = '<div class="row">' . ui_btn(t('leverage.list.glossary'), '', 'book', ['data-open' => 'glossary']) . $newRuleButton . '</div>';

/* ─── Formatting: plain text, because t() escapes its parameters ─── */
$pctText = static function (float $value, int $decimals = 1, bool $signed = false): string {
    $number = formatNumberLocalized(abs($value), $decimals);

    return ($signed ? ($value < 0 ? '−' : ($value > 0 ? '+' : '')) : '') . (getAppLocale() === 'tr' ? '%' . $number : $number . '%');
};
$pctShort = static fn(float $value): string => $pctText($value, fmod($value, 1.0) === 0.0 ? 0 : 2);
$decimalsFor = static fn(float $price): int => $price < 10 ? 4 : 2;
$num = static fn(string $text): string => '<span class="num">' . $text . '</span>';
/** Database decimal without trailing zeros, at least two decimals: '84.500000' → '84.50'. */
$inputNumber = static function (mixed $value): string {
    if ($value === null || $value === '') {
        return '';
    }
    [$whole, $fraction] = explode('.', (string) $value) + [1 => ''];

    return $whole . '.' . str_pad(rtrim($fraction, '0'), 2, '0');
};

/* ─── Lookups ─── */
$currencyByCode = array_column($currencies, null, 'code');
$groupNames = array_column($groups, 'name', 'id');
$tagNames = array_column($tags, 'name', 'id');
$lastAdvice = array_column(Database::query(
    'SELECT h.rule_id, h.ai_recommendation, h.ai_response, h.created_at
     FROM leverage_history h
     JOIN (SELECT MAX(id) AS id FROM leverage_history WHERE ai_recommendation IS NOT NULL GROUP BY rule_id) last ON last.id = h.id'
), null, 'rule_id');

/** Prices of one rule, computed the way LeverageEngine::checkRule() does. */
$levelsOf = static function (array $rule) use ($currentRates): array {
    $reference = (float) $rule['reference_price'];
    $current = (float) ($currentRates[strtoupper(trim((string) $rule['currency_code']))] ?? 0);
    $weakBuy = $rule['buy_threshold_weak'] ?? null;
    $weakSell = $rule['sell_threshold_weak'] ?? null;
    $at = static fn(float $percent): float => $reference * (1 + $percent / 100);
    $peak = $stop = $stopPercent = null;
    if (!empty($rule['trailing_stop_enabled'])) {
        $stopPercent = (float) ($rule['trailing_stop_pct'] ?? 5.0);
        if (($rule['trailing_stop_type'] ?? 'auto') === 'auto') {
            $peak = (float) ($rule['peak_price'] ?? $reference);
            // The engine raises the peak to today's price before it measures the drop.
            if ($rule['status'] === 'active') {
                $peak = max($peak, $current);
            }
        }
        $stop = ($peak ?? $reference) * (1 - $stopPercent / 100);
    }

    return [
        'reference' => $reference,
        'current' => $current > 0 ? $current : null,
        'change' => $reference > 0 && $current > 0 ? ($current / $reference - 1) * 100 : 0.0,
        'buyPct' => (float) $rule['buy_threshold'],
        'sellPct' => (float) $rule['sell_threshold'],
        'weakBuyPct' => $weakBuy !== null ? (float) $weakBuy : null,
        'weakSellPct' => $weakSell !== null ? (float) $weakSell : null,
        'buy' => $at((float) $rule['buy_threshold']),
        'sell' => $at((float) $rule['sell_threshold']),
        'weakBuy' => $weakBuy !== null ? $at((float) $weakBuy) : null,
        'weakSell' => $weakSell !== null ? $at((float) $weakSell) : null,
        'peak' => $peak,
        'stop' => $stop,
        'stopPct' => $stopPercent,
    ];
};

/** What has to happen next, in one sentence. */
$nextStep = static function (array $rule, array $l) use ($pctText): string {
    if ($rule['status'] !== 'active') {
        return t($rule['status'] === 'paused' ? 'leverage.line.paused' : 'leverage.line.completed');
    }
    $current = $l['current'];
    if ($current === null || $l['reference'] <= 0) {
        return t('leverage.line.no_price');
    }
    if ($l['stop'] !== null && $current <= $l['stop']) {
        return t('leverage.line.at_stop');
    }
    // The engine does not send the same strong signal twice in a row.
    $locked = $rule['last_trigger_direction'] ?? null;
    if ($l['change'] <= $l['buyPct']) {
        return t($locked === 'buy' ? 'leverage.line.locked_buy' : 'leverage.line.at_buy');
    }
    if ($l['change'] >= $l['sellPct']) {
        return t($locked === 'sell' ? 'leverage.line.locked_sell' : 'leverage.line.at_sell');
    }
    $toBuy = (1 - $l['buy'] / $current) * 100;
    $toSell = ($l['sell'] / $current - 1) * 100;
    if ($l['weakBuyPct'] !== null && $l['change'] <= $l['weakBuyPct']) {
        return t($locked === 'buy' ? 'leverage.line.weak_buy_only' : 'leverage.line.weak_buy', ['percent' => $pctText($toBuy)]);
    }
    if ($l['weakSellPct'] !== null && $l['change'] >= $l['weakSellPct']) {
        return t($locked === 'sell' ? 'leverage.line.weak_sell_only' : 'leverage.line.weak_sell', ['percent' => $pctText($toSell)]);
    }
    $next = array_filter([
        'wait_buy' => $locked === 'buy' ? null : $toBuy,
        'wait_sell' => $locked === 'sell' ? null : $toSell,
        'wait_stop' => $l['stop'] !== null ? (1 - $l['stop'] / $current) * 100 : null,
    ], static fn(?float $distance): bool => $distance !== null);
    $key = array_search(min($next), $next, true);

    return t('leverage.line.' . $key, ['percent' => $pctText($next[$key])]);
};

/** Buy level on the left, sell level on the right, today's price between them; linear in price. */
$scaleOf = static function (array $l) use ($pctText, $decimalsFor, $num): string {
    if ($l['reference'] <= 0) {
        return '';
    }
    $dec = $decimalsFor($l['reference']);
    $points = array_filter([$l['buy'], $l['sell'], $l['reference'], $l['current'], $l['stop'], $l['weakBuy'], $l['weakSell']], static fn(?float $x): bool => $x !== null);
    $pad = max((max($points) - min($points)) * .1, $l['reference'] * .001);
    $lo = min($points) - $pad;
    $hi = max($points) + $pad;
    $pos = static fn(float $x): float => round(($x - $lo) / ($hi - $lo) * 100, 1);
    $zone = static fn(string $class, float $from, float $to): string => $to <= $from ? '' : '<span class="lev-zone lev-' . $class . '" style="left:' . $from . '%;width:' . round($to - $from, 1) . '%"></span>';
    $label = static fn(string $class, float $p, string $html): string => '<span class="lev-lab lev-' . $class . ($p < 34 ? '' : ($p > 66 ? ' lev-r' : ' lev-c')) . '" style="left:' . $p . '%">' . $html . '</span>';
    $mark = static fn(string $class, float $p): string => '<span class="lev-' . $class . '" style="left:' . $p . '%"></span>';
    $level = static fn(string $key, string $name, float $price, float $percent): string => '<span class="lev-lv"><span><i class="lev-key lev-' . $key . '"></i>' . $name . '</span><span><b>' . ui_money($price, $dec) . '</b> ' . $num('(' . $pctText($percent, 1, true) . ')') . '</span></span>';

    $zones = $zone('b', 0, $pos($l['buy']))
        . ($l['weakBuy'] !== null ? $zone('wb', $pos($l['buy']), $pos($l['weakBuy'])) : '')
        . ($l['weakSell'] !== null ? $zone('ws', $pos($l['weakSell']), $pos($l['sell'])) : '')
        . $zone('s', $pos($l['sell']), 100);
    $today = $l['current'] !== null
        ? $label('up', $pos($l['current']), t('leverage.list.today') . ' <b>' . ui_money($l['current'], $dec) . '</b> ' . ui_delta(round($l['change'], 2)))
        : $label('up', 0, t('leverage.list.today') . ': ' . t('leverage.list.no_price'));
    $aria = t('leverage.list.scale', [
        'buy' => formatTRY($l['buy'], $dec),
        'reference' => formatTRY($l['reference'], $dec),
        'current' => $l['current'] !== null ? formatTRY($l['current'], $dec) : '-',
        'sell' => formatTRY($l['sell'], $dec),
    ]);

    return '<div class="lev-scale"><div class="lev-plot" role="img" aria-label="' . $aria . '"><span class="lev-rail">' . $zones . '</span>'
        . $mark('ref', $pos($l['reference']))
        . ($l['stop'] !== null ? $mark('stop', $pos($l['stop'])) : '')
        . ($l['current'] !== null ? $mark('now', $pos($l['current'])) : '')
        . $today . $label('dn', $pos($l['reference']), t('leverage.rules.reference') . ' <b>' . ui_money($l['reference'], $dec) . '</b>')
        . '</div><div class="lev-ends"><div class="lev-end">'
        . $level('b', t('leverage.list.buy_level'), $l['buy'], $l['buyPct'])
        . ($l['weakBuy'] !== null ? $level('wb', t('leverage.list.weak_buy_level'), $l['weakBuy'], $l['weakBuyPct']) : '')
        . '</div><div class="lev-end">'
        . $level('s', t('leverage.list.sell_level'), $l['sell'], $l['sellPct'])
        . ($l['weakSell'] !== null ? $level('ws', t('leverage.list.weak_sell_level'), $l['weakSell'], $l['weakSellPct']) : '')
        . '</div></div></div>';
};

$factsOf = static function (array $rule, array $l) use ($pctShort, $decimalsFor, $num, $lastAdvice): string {
    $dec = $decimalsFor($l['reference']);
    $trailing = t('leverage.list.off');
    if ($l['stop'] !== null) {
        $trailing = t($l['peak'] !== null ? 'leverage.list.from_peak' : 'leverage.list.from_reference', ['percent' => $pctShort($l['stopPct'])])
            . '<br><span class="s muted lev-small">' . ($l['peak'] !== null ? $num(t('leverage.list.peak', ['price' => formatTRY($l['peak'], $dec)])) . '<br>' : '')
            . '<i class="lev-key lev-dash"></i>' . $num(t('leverage.list.signal_at', ['price' => formatTRY($l['stop'], $dec)])) . '</span>';
    }
    $advice = $lastAdvice[$rule['id']] ?? null;
    $adviceHtml = '<span class="muted">' . t('leverage.ai.no_analysis') . '</span>';
    if ($advice !== null) {
        $confidence = json_decode((string) $advice['ai_response'], true)['confidence'] ?? null;
        $kind = ['strong_buy' => 'info', 'buy' => 'info', 'sell' => 'warn', 'strong_sell' => 'warn'][$advice['ai_recommendation']] ?? '';
        $adviceHtml = ui_badge(t('leverage.ai.' . $advice['ai_recommendation']), $kind) . '<br><span class="s muted lev-small">'
            . (is_numeric($confidence) ? $num(t('leverage.list.confidence', ['percent' => $pctShort((float) $confidence)])) . '<br>' : '')
            . ui_datetime($advice['created_at']) . '</span>';
    }

    return ui_kv([
        [t('leverage.list.trailing'), $trailing],
        [t('leverage.list.ai_on_signal'), t((int) ($rule['ai_enabled'] ?? 1) ? 'leverage.list.on' : 'leverage.list.off')],
        [t('leverage.list.ai_recommendation'), $adviceHtml],
        [t('leverage.rules.last_check'), !empty($rule['last_checked_at']) ? ui_datetime($rule['last_checked_at']) : '<span class="muted">' . t('leverage.list.never_checked') . '</span>'],
    ]);
};

$actionsOf = static function (array $rule): string {
    $id = (int) $rule['id'];
    $button = static fn(string $label, string $icon, array $attrs, string $kind = 'sm'): string => ui_btn($label, $kind, $icon, $attrs + ['aria-label' => html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8') . ': ' . $rule['name']]);
    $post = static fn(string $action, string $label, string $icon): string => ui_post_button($button($label, $icon, ['type' => 'submit']), ['action' => $action, 'rule_id' => $id]);
    $flip = [
        'active' => ['pause_rule', t('leverage.rules.pause'), 'pause'],
        'paused' => ['resume_rule', t('leverage.list.resume'), 'play'],
    ][$rule['status']] ?? null;

    return '<div class="lev-acts">'
        . $button(t('leverage.list.edit'), 'edit', ['data-rule-edit' => $id])
        . ($flip !== null ? $post(...$flip) : '')
        . $button(t('leverage.list.backtest'), 'chart', ['data-click' => 'openBacktestModal', 'data-args' => [$id]])
        . $post('update_reference', t('leverage.list.update_reference'), 'refresh')
        . $button(t('common.delete'), 'trash', ['data-rule-delete' => $id], 'sm quiet danger')
        . '</div>';
};

/* ─── List ─── */
echo ui_stats([
    [t('leverage.list.active'), ui_num((int) $stats['active_rules'], 0)],
    [t('leverage.list.signals_today'), ui_num((int) $stats['triggered_today'], 0)],
    [t('leverage.list.checks_today'), ui_num((int) $stats['checks_today'], 0)],
    [t('leverage.list.ai_today'), ui_num((int) $stats['ai_today'], 0)],
], 4);

$ruleData = [];
if ($rules === []) {
    echo '<section class="panel">' . ui_empty('lever', t('leverage.rules.empty_title'), t('leverage.list.empty'), '<div class="lev-cta">' . $newRuleButton . '</div>') . '</section>';
} else {
    ?>
<section class="lev-rules">
    <div class="lev-listhead"><h2><?= t('leverage.list.title') ?></h2><p class="s muted"><?= t('leverage.list.price_note') ?></p></div>
<?php
    foreach ($rules as $rule) {
        $ruleCode = strtoupper(trim((string) $rule['currency_code']));
        $levels = $levelsOf($rule);
        $sourceName = ['group' => $groupNames, 'tag' => $tagNames][$rule['source_type']][$rule['source_id'] ?? 0] ?? null;
        $sourceText = $rule['source_type'] === 'currency'
            ? t('leverage.list.source_currency')
            : t('leverage.list.source_' . $rule['source_type'] . ($sourceName === null ? '_none' : ''), ['name' => $sourceName]);
        $ruleStatus = ui_badge(t('leverage.rules.status.' . $rule['status']), ['active' => 'gain', 'paused' => 'warn'][$rule['status']] ?? '', $rule['status'] === 'paused' ? 'pause' : 'check');
        // A currency that was switched off later is no longer in the list; its code still names it.
        $assetRow = $currencyByCode[$ruleCode] ?? ['code' => $ruleCode, 'name_tr' => $ruleCode, 'name_en' => $ruleCode];
        $ruleData[(int) $rule['id']] = [
            'name' => (string) $rule['name'],
            'source_type' => $rule['source_type'],
            'source_id' => (string) ($rule['source_id'] ?? ''),
            'currency_code' => $ruleCode,
            'reference_price' => $inputNumber($rule['reference_price']),
            'buy_threshold' => $inputNumber($rule['buy_threshold']),
            'sell_threshold' => $inputNumber($rule['sell_threshold']),
            'buy_threshold_weak' => $inputNumber($rule['buy_threshold_weak'] ?? null),
            'sell_threshold_weak' => $inputNumber($rule['sell_threshold_weak'] ?? null),
            'trailing_stop_enabled' => !empty($rule['trailing_stop_enabled']),
            'trailing_stop_type' => $rule['trailing_stop_type'] ?? 'auto',
            'trailing_stop_pct' => $inputNumber($rule['trailing_stop_pct'] ?? null),
            'ai_enabled' => (int) ($rule['ai_enabled'] ?? 1) === 1,
            'strategy_context' => (string) ($rule['strategy_context'] ?? ''),
        ];
        ?>
    <article class="panel lev-card" id="rule-<?= (int) $rule['id'] ?>">
        <div class="ph"><div class="lev-title"><div class="lev-name"><h3><?= ui_e($rule['name']) ?></h3><?= $ruleStatus ?></div><?= ui_asset($assetRow, ui_e($ruleCode) . ' · ' . $sourceText) ?></div></div>
        <div class="pb"><div class="lev-body"><div class="lev-main"><p class="lev-line"><?= $nextStep($rule, $levels) ?></p><?= $scaleOf($levels) ?></div><?= $factsOf($rule, $levels) ?></div></div>
        <div class="pf"><?= $actionsOf($rule) ?></div>
    </article>
<?php
    }
    echo "</section>\n";
}

/* ─── Rule form: one dialog for create and edit, filled by leverage-rules.js ─── */
$radioSet = static function (string $legend, string $name, array $options, string $hint = ''): string {
    $out = '';
    foreach ($options as $value => $label) {
        $out .= '<label class="check"><input type="radio"' . ui_attrs(['name' => $name, 'value' => $value, 'checked' => $value === array_key_first($options)]) . '><span>' . $label . '</span></label>';
    }

    return '<fieldset class="f"><legend class="lb strong">' . $legend . '</legend><div class="lev-radios">' . $out . '</div>' . $hint . '</fieldset>';
};
$pick = ['' => t('portfolio.form.select')];
$currencyOptions = $pick;
foreach ($currencies as $currencyRow) {
    $currencyOptions[$currencyRow['code']] = ui_e($currencyRow['code'] . ' · ' . localizedCurrencyName($currencyRow));
}
$errorText = static fn(string $key): string => html_entity_decode(t('leverage.form.error.' . $key), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$percentInput = static fn(string $label, string $name, string $id, string $hint, array $attrs = []): string => ui_input($label, $attrs + [
    'id' => $id, 'name' => $name, 'type' => 'number', 'step' => '0.01', 'data-error' => $errorText('threshold'),
], $hint);

ob_start();
?>
<?= ui_input(t('leverage.edit.name'), ['id' => 'rule-name', 'name' => 'name', 'maxlength' => 100, 'required' => true, 'placeholder' => html_entity_decode(t('leverage.form.name_placeholder'), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'data-error' => $errorText('name')], t('leverage.edit.name_hint')) ?>
<?= $radioSet(t('leverage.edit.source'), 'source_type', [
    'currency' => t('leverage.edit.source_currency'),
    'group' => t('leverage.edit.source_group'),
    'tag' => t('leverage.edit.source_tag'),
], '<span class="hint" id="rule-locked" hidden>' . t('leverage.edit.locked') . '</span>') ?>
<div class="fg g2">
    <div data-source="group" hidden><?= ui_select(t('leverage.form.group'), $pick + array_map('ui_e', $groupNames), '', ['id' => 'source-group', 'name' => 'source_id', 'disabled' => true, 'data-error' => $errorText('source')]) ?></div>
    <div data-source="tag" hidden><?= ui_select(t('leverage.form.tag'), $pick + array_map('ui_e', $tagNames), '', ['id' => 'source-tag', 'name' => 'source_id', 'disabled' => true, 'data-error' => $errorText('source')]) ?></div>
    <?= ui_select(t('leverage.edit.source_currency'), $currencyOptions, '', ['id' => 'rule-currency', 'name' => 'currency_code', 'required' => true, 'data-error' => $errorText('currency')]) ?>
</div>
<?= ui_field(t('leverage.edit.reference'), static fn(string $id, array $aria): string => '<div class="lev-join"><input class="in"' . ui_attrs(['id' => $id, 'name' => 'reference_price', 'type' => 'number', 'step' => 'any', 'min' => '0', 'required' => true, 'data-error' => $errorText('reference_price')] + $aria) . '>'
    . '<button type="button" class="btn" id="btn-get-current-price">' . ui_icon('refresh', 'lev-idle') . ui_icon('clock', 'lev-busy') . '<span>' . t('leverage.edit.fetch') . '</span></button></div>', t('leverage.edit.reference_hint'), '', '', 'rule-reference-price') ?>
<div class="sec">
    <h3><?= t('leverage.edit.levels') ?></h3>
    <div class="stack" id="rule-preview" hidden><div class="lev-preview"></div><p class="s muted"><?= t('leverage.edit.saved_levels') ?></p></div>
    <div class="fg g2">
        <?= $percentInput(t('leverage.edit.buy'), 'buy_threshold', 'rule-buy-threshold', t('leverage.edit.buy_hint'), ['value' => '-15.00', 'required' => true]) ?>
        <?= $percentInput(t('leverage.edit.sell'), 'sell_threshold', 'rule-sell-threshold', t('leverage.edit.sell_hint'), ['value' => '30.00', 'required' => true]) ?>
        <?= $percentInput(t('leverage.edit.weak_buy'), 'buy_threshold_weak', 'buy_threshold_weak', t('leverage.edit.optional'), ['placeholder' => '-10']) ?>
        <?= $percentInput(t('leverage.edit.weak_sell'), 'sell_threshold_weak', 'sell_threshold_weak', t('leverage.edit.optional'), ['placeholder' => '20']) ?>
    </div>
    <p class="s muted"><?= t('leverage.edit.weak_hint') ?></p>
</div>
<div class="sec">
    <?= ui_switch(t('leverage.list.trailing'), false, ['id' => 'trailing_stop_enabled', 'name' => 'trailing_stop_enabled', 'value' => '1'], t('leverage.edit.trailing_hint')) ?>
    <div class="stack" id="trailing-stop-options" hidden>
        <?= $radioSet(t('leverage.edit.measure'), 'trailing_stop_type', ['auto' => t('leverage.edit.measure_peak'), 'threshold' => t('leverage.edit.measure_reference')]) ?>
        <div class="fg g2"><?= $percentInput(t('leverage.edit.drop'), 'trailing_stop_pct', 'trailing_stop_pct', t('leverage.edit.drop_hint'), ['min' => '0.01', 'placeholder' => '5.00']) ?></div>
    </div>
</div>
<div class="sec">
    <?= ui_switch(t('leverage.edit.ai'), true, ['id' => 'rule-ai-enabled', 'name' => 'ai_enabled', 'value' => '1'], t('leverage.edit.ai_hint')) ?>
    <?= ui_textarea(t('leverage.edit.note'), '', ['id' => 'rule-strategy', 'name' => 'strategy_context', 'maxlength' => 500, 'placeholder' => html_entity_decode(t('leverage.form.strategy_placeholder'), ENT_QUOTES | ENT_HTML5, 'UTF-8')],
        t('leverage.edit.optional') . ' <span class="num"><span id="strategy-chars">0</span>/500 ' . t('leverage.edit.characters') . '</span>') ?>
</div>
<template id="rule-error"><span class="err"><?= ui_icon('alert') ?><span></span></span></template>
<?php
$viewDialogs = ui_dialog('rule-modal', t('leverage.list.new'), ob_get_clean(), [
    'form' => ['id' => 'rule-form', 'novalidate' => true, 'hidden' => ['action' => 'create_rule', 'rule_id' => '']],
    'foot' => ui_btn(t('leverage.form.cancel'), 'quiet', null, ['data-close' => true])
        . '<button type="submit" class="btn pri" id="form-submit-btn">' . ui_icon('check') . '<span>' . t('leverage.edit.create') . '</span></button>',
]) . ui_dialog('rule-delete', t('leverage.delete.title'), '<p>' . t('leverage.rules.delete_confirm') . '</p><p><span class="strong" id="rule-delete-name"></span> <span class="muted" id="rule-delete-code"></span></p><p class="muted">' . t('leverage.delete.text') . '</p>', [
    'class' => 'small',
    'form' => ['id' => 'rule-delete-form', 'hidden' => ['action' => 'delete_rule', 'rule_id' => '']],
    'foot' => ui_btn(t('common.cancel'), 'quiet', null, ['data-close' => true]) . ui_btn(t('leverage.delete.ok'), 'solid-danger', 'trash', ['type' => 'submit']),
]) . ui_data('leverage-data', [
    'rules' => (object) $ruleData,
    'rates' => (object) $currentRates,
    'text' => array_map(static fn(string $key): string => html_entity_decode(t($key), ENT_QUOTES | ENT_HTML5, 'UTF-8'), [
        'titleCreate' => 'leverage.list.new',
        'titleEdit' => 'leverage.edit.title',
        'submitCreate' => 'leverage.edit.create',
        'submitEdit' => 'leverage.edit.save',
        'fetch' => 'leverage.edit.fetch',
        'fetching' => 'leverage.edit.fetching',
        'fetched' => 'leverage.edit.fetched',
        'fetchPick' => 'leverage.edit.fetch_pick',
        'fetchFailed' => 'leverage.edit.fetch_failed',
        'referenceHint' => 'leverage.edit.reference_hint',
    ]),
]);
