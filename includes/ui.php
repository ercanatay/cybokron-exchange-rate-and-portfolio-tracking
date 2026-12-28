<?php
/**
 * ui.php — Shared interface components
 * Cybokron Exchange Rate & Portfolio Tracking
 *
 * One escaping rule for every function here:
 *   - $attrs arrays, $value, $options keys and $id are plain text; they are escaped here.
 *   - every other string (label, title, text, body, hint, cell…) is HTML. t() output may be passed
 *     as is; anything from the database or the request goes through ui_e() first.
 */

function ui_e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** ['name' => 'x', 'required' => true, 'disabled' => false] → ' name="x" required' */
function ui_attrs(array $attrs): string
{
    $out = '';
    foreach ($attrs as $name => $value) {
        if ($value === false || $value === null) {
            continue;
        }
        $out .= ' ' . $name . ($value === true ? '' : '="' . ui_e(is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value) . '"');
    }

    return $out;
}

/* ─── Numbers ─────────────────────────────────────────────────────────────── */

function ui_num(float $value, int $decimals = 2): string
{
    return '<span class="num">' . ($value < 0 ? '−' : '') . formatNumberLocalized(abs($value), $decimals) . '</span>';
}

/** Lira amount. $signed adds a plus sign to gains. */
function ui_money(float $value, int $decimals = 2, bool $signed = false): string
{
    $sign = $value < 0 ? '−' : ($signed && $value > 0 ? '+' : '');

    return '<span class="num">' . $sign . formatTRY(abs($value), $decimals) . '</span>';
}

function ui_percent(float $value, int $decimals = 2): string
{
    $number = formatNumberLocalized(abs($value), $decimals);

    return '<span class="num">' . (getAppLocale() === 'tr' ? '%' . $number : $number . '%') . '</span>';
}

/** gain | loss | muted */
function ui_tone(float $value): string
{
    return $value > 0 ? 'gain' : ($value < 0 ? 'loss' : 'muted');
}

/** Arrow plus percent; the direction never relies on colour alone. */
function ui_delta(float $value, int $decimals = 2): string
{
    $arrow = $value > 0 ? '▲' : ($value < 0 ? '▼' : '■');

    return '<span class="num ' . ui_tone($value) . '">' . $arrow . ' ' . ui_percent($value, $decimals) . '</span>';
}

function ui_date(?string $date): string
{
    return '<span class="num">' . ui_e($date ? formatDate($date) : '–') . '</span>';
}

/** Date and time without seconds. */
function ui_datetime(?string $datetime): string
{
    $ts = $datetime ? strtotime($datetime) : false;
    if ($ts === false) {
        return '<span class="num">–</span>';
    }

    return '<span class="num">' . date(getAppLocale() === 'tr' ? 'd.m.Y' : 'Y-m-d', $ts) . '</span> <span class="num">' . date('H:i', $ts) . '</span>';
}

/** '2026-11' (or a full date) → 11.2026 / 2026-11 */
function ui_month(?string $month): string
{
    if (!$month || !preg_match('/^(\d{4})-(\d{2})/', $month, $m)) {
        return '<span class="num">–</span>';
    }

    return '<span class="num">' . (getAppLocale() === 'tr' ? $m[2] . '.' . $m[1] : $m[1] . '-' . $m[2]) . '</span>';
}

/* ─── Controls ────────────────────────────────────────────────────────────── */

function ui_icon(string $name, string $class = ''): string
{
    static $icons = null;
    $icons ??= require __DIR__ . '/ui_icons.php';

    return '<svg class="i' . ($class !== '' ? ' ' . ui_e($class) : '') . '" viewBox="0 0 24 24" aria-hidden="true"><path d="' . ($icons[$name] ?? $icons['info']) . '"/></svg>';
}

/**
 * $kind: '' | pri | quiet | danger | solid-danger, plus sm / ico.
 * With an href in $attrs it is a link, otherwise a button (type="button" unless given).
 */
function ui_btn(string $label, string $kind = '', ?string $icon = null, array $attrs = []): string
{
    $tag = isset($attrs['href']) ? 'a' : 'button';
    if ($tag === 'button') {
        $attrs += ['type' => 'button'];
    }

    return '<' . $tag . ' class="' . trim('btn ' . $kind) . '"' . ui_attrs($attrs) . '>' . ($icon ? ui_icon($icon) : '') . $label . '</' . $tag . '>';
}

/** Icon-only button; $label becomes its accessible name and tooltip. */
function ui_ibtn(string $icon, string $label, string $kind = 'quiet', array $attrs = []): string
{
    $plain = html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return ui_btn('', $kind . ' ico', $icon, $attrs + ['aria-label' => $plain, 'title' => $plain]);
}

function ui_id(string $prefix = 'f'): string
{
    static $n = 0;

    return $prefix . '-' . (++$n);
}

/** Label, control, hint or error. $control receives (id, attribute array for aria). */
function ui_field(string $label, callable $control, string $hint = '', string $error = '', string $class = '', ?string $id = null): string
{
    $id ??= ui_id();
    $aria = ($hint !== '' || $error !== '') ? ['aria-describedby' => $id . '-hint'] : [];
    if ($error !== '') {
        $aria['aria-invalid'] = 'true';
    }
    $note = $error !== ''
        ? '<span class="err" id="' . ui_e($id) . '-hint">' . ui_icon('alert') . '<span>' . $error . '</span></span>'
        : ($hint !== '' ? '<span class="hint" id="' . ui_e($id) . '-hint">' . $hint . '</span>' : '');

    return '<div class="' . trim('f ' . $class) . '"><label for="' . ui_e($id) . '">' . $label . '</label>' . $control($id, $aria) . $note . '</div>';
}

/** $attrs: name, type, value, required… plus id to keep an existing one. */
function ui_input(string $label, array $attrs = [], string $hint = '', string $error = '', string $class = ''): string
{
    return ui_field($label, static fn(string $id, array $aria): string => '<input class="in"' . ui_attrs(['id' => $id] + $aria + $attrs + ['type' => 'text']) . '>', $hint, $error, $class, $attrs['id'] ?? null);
}

/** $options: [value => label HTML] or [value => ['label' => …, 'data-type' => …]]. */
function ui_select(string $label, array $options, mixed $selected = '', array $attrs = [], string $hint = '', string $error = '', string $class = ''): string
{
    return ui_field($label, static fn(string $id, array $aria): string => '<select class="in"' . ui_attrs(['id' => $id] + $aria + $attrs) . '>' . ui_options($options, $selected) . '</select>', $hint, $error, $class, $attrs['id'] ?? null);
}

function ui_options(array $options, mixed $selected = ''): string
{
    $out = '';
    foreach ($options as $value => $option) {
        $extra = is_array($option) ? $option : ['label' => $option];
        $text = $extra['label'];
        unset($extra['label']);
        $out .= '<option' . ui_attrs(['value' => (string) $value, 'selected' => (string) $value === (string) $selected] + $extra) . '>' . $text . '</option>';
    }

    return $out;
}

function ui_textarea(string $label, string $value = '', array $attrs = [], string $hint = '', string $error = '', string $class = ''): string
{
    return ui_field($label, static fn(string $id, array $aria): string => '<textarea class="in"' . ui_attrs(['id' => $id] + $aria + $attrs) . '>' . ui_e($value) . '</textarea>', $hint, $error, $class, $attrs['id'] ?? null);
}

function ui_check(string $label, bool $on = false, array $attrs = []): string
{
    return '<label class="check"><input type="checkbox"' . ui_attrs(['checked' => $on] + $attrs) . '><span>' . $label . '</span></label>';
}

function ui_switch(string $label, bool $on = false, array $attrs = [], string $hint = ''): string
{
    return '<label class="sw"><input type="checkbox" role="switch"' . ui_attrs(['checked' => $on] + $attrs) . '><span><span class="strong">' . $label . '</span>'
        . ($hint !== '' ? '<br><span class="s muted">' . $hint . '</span>' : '') . '</span></label>';
}

/** Hidden csrf_token plus any other hidden fields. */
function ui_hidden(array $fields = [], bool $csrf = true): string
{
    $out = $csrf ? '<input type="hidden" name="csrf_token" value="' . ui_e(getCsrfToken()) . '">' : '';
    foreach ($fields as $name => $value) {
        $out .= '<input type="hidden"' . ui_attrs(['name' => $name, 'value' => (string) $value]) . '>';
    }

    return $out;
}

/** One-button POST form, for example delete. $confirm opens the shared confirm dialog first. */
function ui_post_button(string $button, array $fields, string $confirm = '', array $formAttrs = []): string
{
    return '<form method="POST" class="inline-form"' . ui_attrs($formAttrs + ($confirm !== '' ? ['data-confirm' => $confirm] : [])) . '>' . ui_hidden($fields) . $button . '</form>';
}

/* ─── Display ─────────────────────────────────────────────────────────────── */

function ui_badge(string $label, string $kind = '', ?string $icon = null): string
{
    return '<span class="' . trim('badge ' . $kind) . '">' . ($icon ? ui_icon($icon) : '') . $label . '</span>';
}

/** Badge with a coloured dot, for groups and tags. */
function ui_dot_badge(string $label, ?string $color): string
{
    return '<span class="badge">' . ui_dot($color) . $label . '</span>';
}

function ui_dot(?string $color): string
{
    return '<span class="dot"' . (preg_match('/^#[0-9a-fA-F]{3,8}$/D', (string) $color) ? ' style="--c:' . $color . '"' : '') . '></span>';
}

/** $kind: info | gain | loss | warn */
function ui_note(string $text, string $kind = 'info', ?string $icon = null, string $action = '', ?string $role = null): string
{
    $icon ??= ['gain' => 'check', 'loss' => 'alert', 'warn' => 'alert'][$kind] ?? 'info';

    return '<div class="note ' . $kind . '" role="' . ($role ?? ($kind === 'loss' ? 'alert' : 'status')) . '">' . ui_icon($icon) . '<div>' . $text . '</div>' . $action . '</div>';
}

/** Result message of a POST; $message is plain text. */
function ui_flash(string $message, string $type): string
{
    return $message === '' ? '' : ui_note(ui_e(html_entity_decode($message, ENT_QUOTES | ENT_HTML5, 'UTF-8')), $type === 'error' ? 'loss' : ($type === 'success' ? 'gain' : 'info'));
}

function ui_empty(string $icon, string $title, string $text = '', string $action = ''): string
{
    return '<div class="empty">' . ui_icon($icon) . '<h3>' . $title . '</h3>' . ($text !== '' ? '<p class="muted">' . $text . '</p>' : '') . $action . '</div>';
}

/** Options: actions, foot, sub, id, class, pad (default true: wrap the body in .pb), level. */
function ui_panel(string $title, string $body, array $o = []): string
{
    $h = 'h' . ($o['level'] ?? 2);

    return '<section class="' . trim('panel ' . ($o['class'] ?? '')) . '"' . ui_attrs(['id' => $o['id'] ?? null]) . '><div class="ph"><div><' . $h . '>' . $title . '</' . $h . '>'
        . (!empty($o['sub']) ? '<p class="s muted">' . $o['sub'] . '</p>' : '') . '</div>' . ($o['actions'] ?? '') . '</div>'
        . (($o['pad'] ?? true) ? '<div class="pb">' . $body . '</div>' : $body)
        . (!empty($o['foot']) ? '<div class="pf">' . $o['foot'] . '</div>' : '') . '</section>';
}

/** Page heading with optional buttons. */
function ui_head(string $title, string $sub = '', string $actions = ''): string
{
    return '<div class="head"><div><h1>' . $title . '</h1>' . ($sub !== '' ? '<p class="muted">' . $sub . '</p>' : '') . '</div>' . $actions . '</div>';
}

/** Currency chip with name and code. $row needs currency_code and the name fields localizedCurrencyName() reads. */
function ui_asset(array $row, ?string $sub = null): string
{
    $code = (string) ($row['currency_code'] ?? $row['code'] ?? '');

    return '<span class="asset">' . ui_chip($code) . '<span class="nm"><span class="strong">' . ui_e(localizedCurrencyName($row)) . '</span><small>' . ($sub ?? ui_e($code)) . '</small></span></span>';
}

function ui_chip(string $code): string
{
    $metal = ['XAU' => 'au', 'BILEZIK22' => 'au', 'GRAMALTIN' => 'au', 'XAG' => 'ag', 'XPT' => 'pt', 'XPD' => 'pt'][$code] ?? '';
    $short = ['BILEZIK22' => '22K', 'GRAMALTIN' => 'GRAM'][$code] ?? $code;

    return '<span class="' . trim('chip ' . $metal) . '" aria-hidden="true">' . ui_e($short) . '</span>';
}

/**
 * Real table from tablet up, labelled blocks on phones. Never colspan.
 * $cols: [[label, 'r' or '']]; the first column names the row.
 * $rows: lists of cell HTML; a cell may be [html, 'extra classes'].
 * Options: class (default 'cards'), foot (one row of cells), widths (percent list), row_attrs (fn(int $i): array), id.
 */
function ui_table(array $cols, array $rows, string $caption, array $o = []): string
{
    $count = count($cols);
    $widths = $o['widths'] ?? array_map(static fn(int $i): float => round(100 * ($i === 0 ? 2 : 1) / ($count + 1), 1), range(0, $count - 1));
    $head = '';
    foreach ($cols as $i => $col) {
        $head .= '<th scope="col" class="' . ($col[1] ?? '') . '" style="width:' . $widths[$i] . '%">' . ($col[0] !== '' ? $col[0] : '<br>') . '</th>';
    }
    $line = static function (array $cells, array $attrs = []) use ($cols): string {
        $out = '<tr' . ui_attrs($attrs) . '>';
        foreach ($cols as $i => $col) {
            [$html, $class] = is_array($cells[$i]) ? $cells[$i] : [$cells[$i], ''];
            $label = html_entity_decode(trim(strip_tags($col[0])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $out .= $i === 0
                ? '<th scope="row" class="' . trim('full ' . $class) . '">' . ($html !== '' ? $html : '<br>') . '</th>'
                : '<td class="' . trim(($col[1] ?? '') . ' ' . $class . ($html === '' ? ' nil' : '')) . '"' . ($label !== '' ? ' data-l="' . ui_e($label) . '"' : '') . '><span>' . ($html !== '' ? $html : '<br>') . '</span></td>';
        }

        return $out . '</tr>';
    };
    $body = '';
    foreach (array_values($rows) as $i => $row) {
        $body .= $line($row, isset($o['row_attrs']) ? $o['row_attrs']($i) : []);
    }
    $plain = html_entity_decode(strip_tags($caption), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return '<div class="tw" tabindex="0" role="region" aria-label="' . ui_e($plain) . '"><table class="t ' . ($o['class'] ?? 'cards') . '"' . ui_attrs(['id' => $o['id'] ?? null]) . '><caption class="sr">' . $caption . '</caption><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody>'
        . (!empty($o['foot']) ? '<tfoot>' . $line($o['foot']) . '</tfoot>' : '') . '</table></div>';
}

/** $rows: [[label, value]] */
function ui_kv(array $rows): string
{
    return '<dl class="kv">' . implode('', array_map(static fn(array $r): string => '<div><dt>' . $r[0] . '</dt><dd>' . $r[1] . '</dd></div>', $rows)) . '</dl>';
}

/** $items: [[label, value, detail?, tone?]]; $n columns on tablet, $nd on desktop. */
function ui_stats(array $items, int $n = 3, ?int $nd = null): string
{
    $out = '<div class="stats" style="--n:' . $n . ';--nd:' . ($nd ?? $n) . '">';
    foreach ($items as $x) {
        $out .= '<div class="stat"><span class="k">' . $x[0] . '</span><span class="' . trim('v ' . ($x[3] ?? '')) . '">' . $x[1] . '</span>' . (!empty($x[2]) ? '<span class="d">' . $x[2] . '</span>' : '') . '</div>';
    }

    return $out . '</div>';
}

function ui_bar(float $percent, string $kind = '', string $label = ''): string
{
    $p = max(0.0, min(100.0, $percent));

    return '<div class="bar" role="progressbar" aria-valuenow="' . round($p) . '" aria-valuemin="0" aria-valuemax="100" aria-label="' . ui_e(html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8')) . '"><i class="' . $kind . '" style="width:' . round($p, 2) . '%"></i></div>';
}

/** Cost and sell-back value above the rail, inflation target below; the coloured stretch is the real gap. '' without data. $enag is false when the target comes from the annual rate alone. */
function ui_axis(float $cost, float $value, ?float $target, bool $enag = true): string
{
    if ($cost <= 0 || $value <= 0 || $target === null || $target <= 0) {
        return '';
    }
    $min = min($cost, $value, $target);
    $max = max($cost, $value, $target);
    // The left label needs room, so a far lower value starts from a lower origin.
    $lo = max(0.0, $min - max($min * .45, ($max - $min) * .6));
    $hi = max($cost, $value) >= $target ? $lo + (max($cost, $value) - $lo) / .7 : $max * 1.04;
    $at = static fn(float $x): float => round(max(0.0, min(100.0, ($x - $lo) / ($hi - $lo) * 100)), 2);
    [$v, $c, $g] = [$at($value), $at($cost), $at($target)];
    [$a, $b] = [min($v, $g), max($v, $g)];
    $costLabel = t('ui.axis.cost');
    $valueLabel = t('ui.axis.value');
    $targetLabel = t($enag ? 'ui.axis.target' : 'ui.axis.target_annual');

    return '<div class="axis" role="img" aria-label="' . ui_e(t('ui.axis.label')) . ': ' . ui_e(strip_tags($costLabel . ' ' . formatTRY($cost, 0) . ', ' . $valueLabel . ' ' . formatTRY($value, 0) . ', ' . $targetLabel . ' ' . formatTRY($target, 0))) . '">'
        . '<span class="m up r" style="left:max(110px,' . min($v, $c) . '%)">' . ($v <= $c ? $valueLabel : $costLabel) . '<b>' . ui_money(min($value, $cost), 0) . '</b></span>'
        . '<span class="m up l" style="left:calc(' . max($v, $c) . '% - 2px)">' . ($v <= $c ? $costLabel : $valueLabel) . '<b>' . ui_money(max($value, $cost), 0) . '</b></span>'
        . '<span class="rail"></span><span class="to" style="width:' . $a . '%"></span><span class="gap ' . ($value >= $target ? 'gain' : '') . '" style="left:' . $a . '%;width:' . round($b - $a, 2) . '%"></span>'
        . '<span class="tick" style="left:' . $c . '%"></span><span class="tick" style="left:' . $v . '%"></span><span class="tick" style="left:' . $g . '%"></span>'
        . '<span class="m dn r" style="left:max(110px,' . $g . '%)">' . $targetLabel . '<b>' . ui_money($target, 0) . '</b></span></div>';
}

function ui_mini(float $cost, float $value, ?float $target): string
{
    if ($cost <= 0 || $value <= 0 || $target === null || $target <= 0) {
        return '';
    }
    $hi = max($cost, $value, $target);
    $lo = min($cost, $value, $target) * .5;
    $at = static fn(float $x): float => round(($x - $lo) / ($hi - $lo) * 100, 1);
    [$a, $b] = [min($at($value), $at($target)), max($at($value), $at($target))];

    return '<span class="mini" aria-hidden="true"><i style="left:0;width:' . $a . '%"></i><i class="g ' . ($value >= $target ? 'gain' : '') . '" style="left:' . $a . '%;width:' . round($b - $a, 1) . '%"></i><i class="k" style="left:' . $at($cost) . '%"></i></span>';
}

/**
 * Native modal dialog. Open it with data-open="ID" on any button, or uiDialog('ID') in JS.
 * Options: foot, class (wide | small), open (open on page load).
 * Put a form around the body and footer with the 'form' option: attribute array, plus 'hidden' => [name => value].
 */
function ui_dialog(string $id, string $title, string $body, array $o = []): string
{
    $form = $o['form'] ?? null;
    $open = $close = '';
    if ($form !== null) {
        $hidden = $form['hidden'] ?? [];
        unset($form['hidden']);
        $open = '<form' . ui_attrs($form + ['method' => 'POST']) . '>' . ui_hidden($hidden);
        $close = '</form>';
    }

    return '<dialog class="' . trim('dlg ' . ($o['class'] ?? '')) . '"' . ui_attrs(['id' => $id, 'aria-labelledby' => $id . '-title', 'data-autoopen' => !empty($o['open'])]) . '>'
        . '<div class="dh"><h2 id="' . ui_e($id) . '-title">' . $title . '</h2>' . ui_ibtn('x', t('ui.close'), 'quiet', ['data-close' => true]) . '</div>'
        . $open . '<div class="db">' . $body . '</div>' . (!empty($o['foot']) ? '<div class="df">' . $o['foot'] . '</div>' : '') . $close . '</dialog>';
}

/** Section tabs. $items: [key => [label, href]] */
function ui_tabs(array $items, string $current, string $label): string
{
    $out = '<nav class="tabs" aria-label="' . ui_e($label) . '">';
    foreach ($items as $key => [$text, $href]) {
        $out .= '<a' . ui_attrs(['href' => $href, 'aria-current' => $key === $current ? 'page' : null]) . '>' . $text . '</a>';
    }

    return $out . '</nav>';
}

/* ─── Page shell ──────────────────────────────────────────────────────────── */

/**
 * Doctype to the opening <main>. Options:
 *   title, description, page (canonical file), active (nav key), css (list of assets/css/v names), head (extra HTML)
 */
function ui_page_start(array $o): void
{
    $currentLocale = getAppLocale();
    $activePage = $o['active'] ?? '';
    $title = $o['title'] . ' — ' . APP_NAME;
    ?>
<!DOCTYPE html>
<html lang="<?= ui_e($currentLocale) ?>" data-layout-default="<?= isFullwidthDefault() ? 'fullwidth' : 'normal' ?>">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $title ?></title>
<?= renderSeoMeta(['title' => $title, 'description' => $o['description'] ?? $o['title'], 'page' => $o['page']]) ?>
    <script nonce="<?= getCspNonce() ?>">(function(d){var t,l;try{t=localStorage.getItem('cybokron_theme');l=localStorage.getItem('cybokron_layout')}catch(e){}if(t!=='light'&&t!=='dark'){t=window.matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'}if(l!=='fullwidth'&&l!=='normal'){l=d.getAttribute('data-layout-default')||'normal'}d.setAttribute('data-theme',t);d.setAttribute('data-layout',l)})(document.documentElement);</script>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#1746a2">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="preload" href="assets/fonts/ibm-plex-sans-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= assetUrl('assets/css/invest.css') ?>">
<?php foreach ($o['css'] ?? [] as $css): ?>
    <link rel="stylesheet" href="<?= assetUrl('assets/css/v/' . $css . '.css') ?>">
<?php endforeach; ?>
<?= $o['head'] ?? '' ?>
</head>

<body class="app">
    <a href="#main-content" class="skip"><?= t('common.skip_to_content') ?></a>
<?php include __DIR__ . '/header.php'; ?>
    <main class="page" id="main-content">
<?php
}

/** Closing </main> to </html>. $scripts: paths under assets/js; $after: HTML placed after main (dialogs). */
function ui_page_end(array $scripts = [], string $after = ''): void
{
    $repo = 'https://github.com/ercanatay/cybokron-exchange-rate-and-portfolio-tracking';
    $newTab = '<span class="sr"> ' . ui_e(t('common.opens_new_tab')) . '</span>';
    ?>
    </main>
    <footer class="foot">
        <span class="push" style="margin:0 auto 0 0">Cybokron v<?= ui_e(getAppVersion()) ?></span>
        <a href="<?= $repo ?>" target="_blank" rel="noopener noreferrer"><?= t('footer.github') . $newTab ?></a>
        <a href="<?= $repo ?>/blob/main/CODE_OF_CONDUCT.md" target="_blank" rel="noopener noreferrer"><?= t('footer.code_of_conduct') . $newTab ?></a>
        <a href="LICENSE" target="_blank" rel="noopener noreferrer"><?= t('footer.license') . $newTab ?></a>
    </footer>
<?= $after ?>
    <dialog class="dlg small" id="ui-confirm" aria-labelledby="ui-confirm-title">
        <div class="dh"><h2 id="ui-confirm-title"><?= t('ui.confirm.title') ?></h2></div>
        <div class="db"><p id="ui-confirm-text" style="white-space:pre-line"></p></div>
        <div class="df"><?= ui_btn(t('ui.cancel'), '', null, ['data-close' => true]) ?><?= ui_btn(t('ui.confirm.ok'), 'pri', null, ['id' => 'ui-confirm-ok']) ?></div>
    </dialog>
    <div class="toasts" id="ui-toasts" aria-live="polite"></div>
    <script src="<?= assetUrl('assets/js/bootstrap.js') ?>" defer></script>
<?php foreach ($scripts as $src): ?>
    <script src="<?= assetUrl('assets/js/' . $src) ?>" defer></script>
<?php endforeach; ?>
</body>

</html>
<?php
}

/** Data for a page script: read it with uiData('ID'). */
function ui_data(string $id, mixed $data): string
{
    return '<script type="application/json" id="' . ui_e($id) . '" nonce="' . getCspNonce() . '">' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
}
