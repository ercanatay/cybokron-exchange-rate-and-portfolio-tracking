<?php
/**
 * Groups and tags: totals per row, add, edit in place, delete.
 * Uses from portfolio.php: $summary, $groups, $tags, $itemTags, $messageType
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['grp'];
$viewScripts = ['v/groups.js'];

$grpColours = [
    '#C98A12' => 'mustard', '#C9472B' => 'brick', '#C4457C' => 'pink', '#7A5AD0' => 'purple',
    '#2F6FDE' => 'blue', '#0E7C9B' => 'teal', '#1E8A6E' => 'green', '#6B7A88' => 'grey',
];
$grpCount = static fn(int $n): string => $n === 1 ? t('portfolio.grp.count_one') : t('portfolio.grp.count_many', ['count' => $n]);

/* ─── Totals, keyed by group or tag id; 0 holds purchases without one ─── */
$grpTotals = ['group' => [], 'tag' => []];
foreach ($summary['items'] as $grpItem) {
    $grpKeys = [
        'group' => [(int) ($grpItem['group_id'] ?? 0)],
        'tag' => array_map(static fn(array $x): int => (int) $x['id'], $itemTags[(int) $grpItem['id']] ?? []) ?: [0],
    ];
    foreach ($grpKeys as $grpKind => $grpIds) {
        foreach ($grpIds as $grpId) {
            $grpTotals[$grpKind][$grpId] ??= ['count' => 0, 'cost' => 0.0, 'value' => 0.0];
            $grpTotals[$grpKind][$grpId]['count']++;
            $grpTotals[$grpKind][$grpId]['cost'] += (float) $grpItem['cost_try'];
            $grpTotals[$grpKind][$grpId]['value'] += (float) $grpItem['value_try'];
        }
    }
}

/* ─── A failed add or edit: its form comes back open with what was typed ─── */
$grpFailed = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $messageType === 'error'
    && preg_match('/^(add|edit)_(group|tag)$/', is_string($_POST['action'] ?? null) ? $_POST['action'] : '', $grpMatch)) {
    $grpKind = $grpMatch[2];
    $grpPosted = static fn(string $field): string => is_string($_POST[$grpKind . '_' . $field] ?? null) ? $_POST[$grpKind . '_' . $field] : '';
    $grpFailed = [
        'kind' => $grpKind,
        'id' => $grpMatch[1] === 'edit' ? (int) $grpPosted('id') : 0,
        'name' => $grpPosted('name'),
        'color' => $grpPosted('color'),
        'icon' => $grpPosted('icon'),
        'error' => '',
    ];
    $grpName = trim($grpFailed['name']);
    $grpMax = $grpKind === 'group' ? 100 : 50;
    if ($grpName === '') {
        $grpFailed['error'] = t('portfolio.grp.' . $grpKind . '.error_empty');
    } elseif (mb_strlen($grpName, 'UTF-8') > $grpMax) {
        $grpFailed['error'] = t('portfolio.grp.error_long', ['max' => $grpMax, 'count' => mb_strlen($grpName, 'UTF-8')]);
    } elseif ($grpKind === 'group') {
        // Groups are unique by slug and owner, so "Doviz" collides with "Döviz".
        $grpSlug = (new ReflectionMethod(Portfolio::class, 'generateSlug'))->invoke(null, $grpName);
        $grpOwner = array_column($groups, 'user_id', 'id')[$grpFailed['id']] ?? Auth::id();
        foreach ($groups as $grpOther) {
            if ($grpOther['slug'] === $grpSlug && (int) $grpOther['id'] !== $grpFailed['id'] && (int) $grpOther['user_id'] === (int) $grpOwner) {
                $grpFailed['error'] = mb_strtolower($grpOther['name'], 'UTF-8') === mb_strtolower($grpName, 'UTF-8')
                    ? t('portfolio.grp.group.error_taken')
                    : t('portfolio.grp.group.error_similar', ['name' => $grpOther['name']]);
                break;
            }
        }
    }
}

/* ─── Forms ─── */
// The native colour input is the submitted field; swatches and the code field only set it.
$grpColour = static function (string $kind, string $prefix, string $value) use ($grpColours): string {
    $value = preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtoupper($value) : ($kind === 'group' ? '#2F6FDE' : '#7A5AD0');
    $label = isset($grpColours[$value]) ? t('portfolio.grp.colour.' . $grpColours[$value]) : $value;
    $swatches = '';
    foreach ($grpColours as $hex => $key) {
        $name = t('portfolio.grp.colour.' . $key);
        $swatches .= '<span class="grp-opt"><input' . ui_attrs([
            'type' => 'radio', 'name' => $prefix . '-swatch', 'value' => $hex, 'aria-label' => $name, 'title' => $name, 'checked' => $hex === $value,
        ]) . '>' . ui_dot($hex) . '</span>';
    }

    return ui_field(t('portfolio.grp.colour'), static fn(string $id): string => '<button class="in grp-pick"' . ui_attrs([
            'type' => 'button', 'id' => $id, 'data-menu' => $prefix . '-pop', 'aria-controls' => $prefix . '-pop', 'aria-expanded' => 'false', 'aria-describedby' => $prefix . '-colour',
        ]) . '>' . ui_dot($value) . '<span id="' . $prefix . '-colour" data-grp-label>' . $label . '</span>' . ui_icon('chev') . '</button>')
        . '<div class="pop grp-pop" id="' . $prefix . '-pop" role="group" aria-label="' . t('portfolio.grp.colour_pick') . '" hidden>'
        . '<fieldset><legend class="grp-legend">' . t('portfolio.grp.colour_ready') . '</legend><div class="grp-opts">' . $swatches . '</div></fieldset>'
        . '<div class="grp-custom">'
        . ui_input(t('portfolio.grp.colour_custom'), ['id' => $prefix . '-color', 'type' => 'color', 'name' => $kind . '_color', 'value' => strtolower($value)])
        . ui_input(t('portfolio.grp.colour_code'), ['id' => $prefix . '-hex', 'value' => $value, 'maxlength' => 7, 'spellcheck' => 'false', 'data-grp-hex' => true])
        . '</div></div>';
};

// $row has an 'error' key only after a failed save.
$grpNameField = static function (string $kind, string $prefix, array $row, bool $hint): string {
    $max = $kind === 'group' ? 100 : 50;

    return ui_input(t('portfolio.grp.' . $kind . '.name'), [
        'id' => $prefix . '-name', 'name' => $kind . '_name', 'value' => $row['name'], 'maxlength' => $max,
        'required' => true, 'autofocus' => isset($row['error']),
    ], $hint ? t('portfolio.grp.max', ['count' => $max]) : '', $row['error'] ?? '');
};

$grpIconField = static fn(string $prefix, ?string $icon, bool $hint): string => ui_input(t('portfolio.grp.icon'),
    ['id' => $prefix . '-icon', 'name' => 'group_icon', 'value' => (string) $icon, 'maxlength' => 10],
    $hint ? t('portfolio.grp.icon_hint') : '');

$grpEditForm = static function (string $kind, array $row) use ($grpFailed, $grpColour, $grpNameField, $grpIconField): string {
    $id = (int) $row['id'];
    $prefix = 'edit-' . $kind . '-' . $id;
    $failed = $grpFailed !== null && $grpFailed['kind'] === $kind && $grpFailed['id'] === $id;
    $label = t('portfolio.grp.' . $kind . '.edit') . ': ' . ui_e($row['name']);
    $row = $failed ? array_merge($row, $grpFailed) : $row;
    // After a failed save the form's default values are the rejected ones, so cancel reloads the page.
    $cancel = $failed ? ['href' => 'portfolio.php?view=groups'] : ['data-grp-cancel' => $prefix];

    return '<form method="POST" class="grp-form" id="' . $prefix . '" aria-label="' . $label . '" autocomplete="off"' . ($failed ? '' : ' hidden') . '>'
        . ui_hidden(['action' => 'edit_' . $kind, $kind . '_id' => $id])
        . $grpNameField($kind, $prefix, $row, false)
        . '<div class="grp-pair">' . $grpColour($kind, $prefix, (string) $row['color']) . ($kind === 'group' ? $grpIconField($prefix, $row['icon'], false) : '') . '</div>'
        . '<div class="row">' . ui_btn(t('common.save'), 'pri', null, ['type' => 'submit']) . ui_btn(t('ui.cancel'), 'quiet', null, $cancel) . '</div></form>';
};

$grpAddForm = static function (string $kind, bool $empty) use ($grpFailed, $grpColour, $grpNameField, $grpIconField): string {
    $prefix = 'add-' . $kind;
    $failed = $grpFailed !== null && $grpFailed['kind'] === $kind && $grpFailed['id'] === 0;
    $row = $failed ? $grpFailed : ['name' => '', 'color' => '', 'icon' => ''];

    return '<form method="POST" class="grp-add ' . $kind . '" id="' . $prefix . '" aria-labelledby="' . $prefix . '-title" autocomplete="off"' . ($empty && !$failed ? ' hidden' : '') . '>'
        . ui_hidden(['action' => 'add_' . $kind])
        . '<h3 id="' . $prefix . '-title">' . t('portfolio.grp.' . $kind . '.new') . '</h3>'
        . $grpNameField($kind, $prefix, $row, true)
        . $grpColour($kind, $prefix, $row['color'])
        . ($kind === 'group' ? $grpIconField($prefix, $row['icon'], true) : '')
        . ui_btn(t('portfolio.grp.' . $kind . '.add'), '', 'plus', ['type' => 'submit']) . '</form>';
};

$grpDeleteDialog = static function (string $kind, array $row): string {
    $id = (int) $row['id'];
    $n = (int) $row['item_count'];
    $key = 'portfolio.grp.' . $kind . '.';

    return ui_dialog('del-' . $kind . '-' . $id, t($key . 'delete_title', ['name' => $row['name']]),
        '<p class="strong">' . t($key . ($n === 0 ? 'delete_none' : ($n === 1 ? 'delete_one' : 'delete_many')), ['count' => $n]) . '</p>'
        . '<p>' . t($n === 0 ? 'portfolio.grp.delete_final' : $key . 'delete_note') . '</p>',
        [
            'class' => 'small grp-dlg',
            'foot' => ui_btn(t('ui.cancel'), '', null, ['data-close' => true]) . ui_post_button(ui_btn(t($key . 'delete'), 'solid-danger', 'trash', ['type' => 'submit']), ['action' => 'delete_' . $kind, $kind . '_id' => $id]),
        ]);
};

/* ─── The two panels ─── */
foreach (['group' => $groups, 'tag' => $tags] as $grpKind => $grpList) {
    $grpKey = 'portfolio.grp.' . $grpKind . '.';
    $grpFilter = 'portfolio.php?view=purchases&' . $grpKind . '=';
    $grpRows = [];
    foreach ($grpList as $grpRow) {
        $grpId = (int) $grpRow['id'];
        $grpSum = $grpTotals[$grpKind][$grpId] ?? ['cost' => 0.0, 'value' => 0.0];
        $grpDiff = $grpSum['value'] - $grpSum['cost'];
        $grpN = (int) $grpRow['item_count'];
        $grpIcon = trim((string) ($grpRow['icon'] ?? ''));
        $grpRows[] = [
            '<span class="grp-name">' . ui_dot($grpRow['color']) . ($grpIcon !== '' ? '<span aria-hidden="true">' . ui_e($grpIcon) . '</span>' : '') . '<span>' . ui_e($grpRow['name']) . '</span></span>'
                . $grpEditForm($grpKind, $grpRow),
            '<a class="grp-link end" href="' . ui_e($grpFilter . $grpId) . '" aria-label="' . $grpCount($grpN) . ': ' . ui_e($grpRow['name']) . '">' . $grpCount($grpN) . '</a>',
            ui_money($grpSum['cost']),
            '<span class="hi">' . ui_money($grpSum['value']) . '</span>',
            $grpSum['cost'] > 0
                ? ui_delta($grpDiff / $grpSum['cost'] * 100) . '<span class="sub">' . ui_money($grpDiff, 2, true) . '</span>'
                : '<span class="muted">–</span>',
            '<span class="grp-act">'
                . ui_ibtn('edit', t('portfolio.grp.edit') . ': ' . ui_e($grpRow['name']), 'quiet', ['data-grp-edit' => 'edit-' . $grpKind . '-' . $grpId])
                . ui_ibtn('trash', t('common.delete') . ': ' . ui_e($grpRow['name']), 'quiet danger', ['data-open' => 'del-' . $grpKind . '-' . $grpId, 'aria-haspopup' => 'dialog'])
                . '</span>',
        ];
        $viewDialogs .= $grpDeleteDialog($grpKind, $grpRow);
    }

    $grpTitle = t('portfolio.' . $grpKind . 's.title');
    $grpLoose = $grpTotals[$grpKind][0]['count'] ?? 0;
    $grpAddOpen = $grpFailed !== null && $grpFailed['kind'] === $grpKind && $grpFailed['id'] === 0;
    $grpBody = $grpRows === []
        ? ui_empty($grpKind, t($grpKey . 'empty_title'), t($grpKey . 'empty_text'),
            $grpAddOpen ? '' : ui_btn(t($grpKey . 'first'), 'pri', 'plus', ['data-grp-first' => 'add-' . $grpKind]))
        : '<div class="grp-list">' . ui_table([
            [t($grpKey . 'column'), ''], [t('portfolio.grp.purchases'), 'r'], [t('portfolio.grp.cost'), 'r'],
            [t('portfolio.grp.value'), 'r'], [t('portfolio.grp.profit'), 'r'], ['', 'r'],
        ], $grpRows, $grpTitle, ['widths' => [34, 12, 15, 15, 14, 10]]) . '</div>';

    echo ui_panel($grpTitle . ' <span class="grp-n">' . count($grpList) . '</span>', $grpBody, [
        'id' => $grpKind . 's',
        'sub' => t($grpKey . 'sub'),
        'pad' => false,
        'actions' => $grpLoose > 0
            ? '<a class="grp-link" href="' . ui_e($grpFilter . 'none') . '">' . t('portfolio.' . $grpKind . 's.no_' . $grpKind) . ': ' . $grpCount($grpLoose) . '</a>'
            : '',
        'foot' => $grpAddForm($grpKind, $grpRows === []),
    ]);
}
