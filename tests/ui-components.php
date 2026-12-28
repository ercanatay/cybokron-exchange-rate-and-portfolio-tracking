<?php
/**
 * Tests for the shared interface components in includes/ui.php.
 * Runs on its own (php tests/ui-components.php) or from tests/run.php.
 */

defined('AVAILABLE_LOCALES') || define('AVAILABLE_LOCALES', ['tr', 'en']);
defined('DEFAULT_LOCALE') || define('DEFAULT_LOCALE', 'tr');
defined('FALLBACK_LOCALE') || define('FALLBACK_LOCALE', 'en');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/ui.php';

if (!function_exists('assertSameStrict')) {
    function assertSameStrict($actual, $expected, string $message): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException($message . ' | actual=' . var_export($actual, true) . ' expected=' . var_export($expected, true));
        }
    }
}
if (!function_exists('assertTrueStrict')) {
    function assertTrueStrict(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}

(static function (): void {
    $previousLocale = $GLOBALS['cybokron_locale'] ?? null;
    $GLOBALS['cybokron_locale'] = 'tr';
    $has = static fn(string $html, string $part, string $message) => assertTrueStrict(str_contains($html, $part), $message . ' | missing ' . $part . ' in ' . $html);
    $lacks = static fn(string $html, string $part, string $message) => assertTrueStrict(!str_contains($html, $part), $message . ' | unexpected ' . $part . ' in ' . $html);

    // Escaping
    assertSameStrict(ui_e('<a href="x">\'&'), '&lt;a href=&quot;x&quot;&gt;&#039;&amp;', 'ui_e escapes tags, both quotes and ampersands');
    assertSameStrict(ui_e(null), '', 'ui_e turns null into an empty string');
    assertSameStrict(ui_e("a\xFFb"), "a\u{FFFD}b", 'ui_e keeps text with a broken byte instead of dropping all of it');
    assertSameStrict(
        ui_attrs(['name' => 'x', 'required' => true, 'disabled' => false, 'id' => null, 'value' => '"><script>']),
        ' name="x" required value="&quot;&gt;&lt;script&gt;"',
        'ui_attrs escapes values, prints true as a bare name and skips false and null'
    );
    assertSameStrict(ui_attrs(['value' => '', 'min' => 0]), ' value="" min="0"', 'ui_attrs keeps empty strings and zero');
    assertSameStrict(ui_attrs(['data-args' => ['ğ', 1, '"']]), ' data-args="[&quot;ğ&quot;,1,&quot;\&quot;&quot;]"', 'ui_attrs prints arrays as escaped JSON');

    // Money and percent
    $num = static fn(string $text): string => '<span class="num">' . $text . '</span>';
    assertSameStrict(ui_money(1234.5), $num('1.234,50 ₺'), 'Turkish amount');
    assertSameStrict(ui_money(-1234.5), $num('−1.234,50 ₺'), 'Turkish negative amount');
    assertSameStrict(ui_money(1234.5, 0, true), $num('+1.235 ₺'), 'Signed gain without decimals');
    assertSameStrict(ui_money(-5, 2, true), $num('−5,00 ₺'), 'Signed loss has one sign');
    assertSameStrict(ui_money(0, 2, true), $num('0,00 ₺'), 'Signed zero has no sign');
    assertSameStrict(ui_percent(12.345), $num('%12,35'), 'Turkish percent sign comes first');
    assertSameStrict(ui_percent(-3.1, 1), $num('%3,1'), 'ui_percent shows size only; ui_delta shows direction');
    assertSameStrict(ui_delta(-3.1, 1), '<span class="num loss">▼ ' . $num('%3,1') . '</span>', 'Loss arrow');
    assertSameStrict(ui_delta(3.1, 1), '<span class="num gain">▲ ' . $num('%3,1') . '</span>', 'Gain arrow');
    assertSameStrict(ui_delta(0, 1), '<span class="num muted">■ ' . $num('%0,0') . '</span>', 'No change');
    $GLOBALS['cybokron_locale'] = 'en';
    assertSameStrict(ui_money(-1234.5), $num('−₺1,234.50'), 'English negative amount');
    assertSameStrict(ui_money(1234.5, 2, true), $num('+₺1,234.50'), 'English signed gain');
    assertSameStrict(ui_percent(1234.5, 1), $num('1,234.5%'), 'English percent sign comes last');
    $GLOBALS['cybokron_locale'] = 'tr';

    // Axis and mini chart: nothing to draw without data, everything inside the rail otherwise
    foreach (['ui_axis', 'ui_mini'] as $draw) {
        foreach (['zero cost' => [0, 100, 120], 'zero value' => [100, 0, 120], 'null target' => [100, 100, null], 'zero target' => [100, 100, 0.0]] as $case => $args) {
            assertSameStrict($draw(...$args), '', "$draw is empty with $case");
        }
        $cases = [
            'ordinary' => [100000, 92000, 118000],
            'value far above target' => [100, 1e7, 150],
            'value far below target' => [1e6, 1, 2e6],
            'value and target far below cost' => [1e7, 5, 10],
            'cost far below the rest' => [0.01, 5e6, 6e6],
            'all equal' => [100, 100, 100],
        ];
        foreach ($cases as $case => $args) {
            $html = $draw(...$args);
            preg_match_all('/style="([^"]*)"/', $html, $styles);
            assertTrueStrict(count($styles[1]) >= 3, "$draw draws its parts: $case");
            foreach ($styles[1] as $style) {
                assertTrueStrict((bool) preg_match_all('/(-?[\d.]+(?:E[+-]?\d+)?)%/', $style, $m), "$draw has a position in every style: $case | $style");
                foreach ($m[1] as $percent) {
                    assertTrueStrict((float) $percent >= 0 && (float) $percent <= 100, "$draw stays within 0-100%: $case | $style");
                }
                if (preg_match('/^left:([\d.]+)%;width:([\d.]+)%$/', $style, $m)) {
                    assertTrueStrict((float) $m[1] + (float) $m[2] <= 100.001, "$draw gap ends inside the rail: $case | $style");
                }
            }
            $isGain = (bool) preg_match($draw === 'ui_axis' ? '/class="gap gain"/' : '/class="g gain"/', $html);
            assertSameStrict($isGain, $args[1] >= $args[2], "$draw colours the gap by value against target: $case");
        }
    }

    // Table
    $table = ui_table(
        [['Varlık', ''], ['Değer &amp; <b>kur</b>', 'r'], ['', '']],
        [['Altın', '10', ''], [['Gümüş', 'x'], ['20', 'gain'], 'Sil']],
        'Özet &quot;1&quot;',
        ['foot' => ['Toplam', '30', ''], 'id' => 't"1', 'widths' => [50, 30, 20], 'row_attrs' => static fn(int $i): array => ['data-row' => $i, 'hidden' => $i > 0]]
    );
    $has($table, '<th scope="row" class="full">Altın</th>', 'First cell names the row');
    $has($table, '<th scope="row" class="full x">Gümüş</th>', 'First cell takes extra classes');
    $has($table, '<td class="r" data-l="Değer &amp; kur"><span>10</span></td>', 'Cell label is the plain column title, escaped once');
    $has($table, '<td class="r gain" data-l="Değer &amp; kur"><span>20</span></td>', 'Cell takes extra classes');
    $has($table, '<td class="nil"><span><br></span></td>', 'Empty cell without a column title has no label');
    $has($table, '<tr data-row="0">', 'Row attributes');
    $has($table, '<tr data-row="1" hidden>', 'Row attributes by index');
    $has($table, '<th scope="col" class="r" style="width:30%">', 'Column width');
    $has($table, 'aria-label="Özet &quot;1&quot;"', 'Caption names the scroll area');
    $has($table, 'id="t&quot;1"', 'Table id is escaped');
    assertSameStrict(preg_match('#<tfoot><tr><th scope="row" class="full">Toplam</th><td class="r" data-l="Değer &amp; kur"><span>30</span></td>.*</tr></tfoot>#', $table), 1, 'Foot row has the same labels');
    $empty = ui_table([['A', '']], [], 'B');
    $has($empty, '<tbody></tbody>', 'Table without rows');
    $lacks($empty, '<tfoot>', 'No foot unless given');

    // Dialog
    $dialog = ui_dialog('d1', 'Başlık', '<p>Gövde</p>', ['foot' => 'F', 'class' => 'small', 'open' => true, 'form' => ['id' => 'f1', 'hidden' => ['action' => 'save', 'id' => 7, 'name' => '"><b>']]]);
    $has($dialog, '<dialog class="dlg small" id="d1" aria-labelledby="d1-title" data-autoopen>', 'Dialog attributes');
    $has(
        $dialog,
        '<form id="f1" method="POST"><input type="hidden" name="csrf_token" value="' . ui_e(getCsrfToken()) . '">'
            . '<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="7"><input type="hidden" name="name" value="&quot;&gt;&lt;b&gt;">'
            . '<div class="db"><p>Gövde</p></div><div class="df">F</div></form></dialog>',
        'Dialog form holds the token, the hidden fields, the body and the footer'
    );
    assertTrueStrict(getCsrfToken() !== '', 'Token is not empty');
    $has(ui_dialog('d2', 'T', 'B', ['form' => ['method' => 'GET']]), '<form method="GET">', 'Dialog form method can be changed');
    $plain = ui_dialog('d3', 'T', 'B');
    foreach (['<form', 'csrf_token', 'data-autoopen', 'class="df"'] as $part) {
        $lacks($plain, $part, 'Dialog without a form');
    }

    // Colour dot
    assertSameStrict(ui_dot('#1E8A6E'), '<span class="dot" style="--c:#1E8A6E"></span>', 'Valid colour');
    foreach ([null, '', 'red', '#12', '#GGGGGG', '1E8A6E', '#fff;background:url(x)', '#fff" onclick="x'] as $bad) {
        assertSameStrict(ui_dot($bad), '<span class="dot"></span>', 'Bad colour is dropped: ' . var_export($bad, true));
    }

    if ($previousLocale === null) {
        unset($GLOBALS['cybokron_locale']);
    } else {
        $GLOBALS['cybokron_locale'] = $previousLocale;
    }
})();

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    fwrite(STDOUT, "UI component tests passed.\n");
}
