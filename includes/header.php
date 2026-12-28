<?php
/**
 * Shared header component — Navigation Bar
 *
 * Set before include (ui_page_start() does this): $currentLocale, $activePage.
 */

$_locales = getAvailableLocales();
$_isAdmin = Auth::check() && Auth::isAdmin();
$_nav = ['rates' => ['index.php', 'rates', t('nav.rates')], 'portfolio' => ['portfolio.php', 'portfolio', t('nav.portfolio')]];
if ($_isAdmin) {
    $_nav += [
        'observability' => ['observability.php', 'eye', t('observability.title')],
        'openrouter' => ['openrouter.php', 'ai', 'AI'],
        'leverage' => ['leverage.php', 'lever', t('nav.leverage')],
        'admin' => ['admin.php', 'admin', t('admin.title')],
    ];
}
$_localeName = static function (string $locale): string {
    $name = t('nav.language_name.' . $locale);

    return str_contains($name, 'nav.language_name.') ? strtoupper($locale) : $name;
};
$_current = static fn(string $key): string => ($activePage ?? '') === $key ? ' aria-current="page"' : '';
$_themeLabels = ['data-label-light' => t('theme.switch_to_light'), 'data-label-dark' => t('theme.switch_to_dark')];
$_layoutLabels = ['data-label-expand' => t('layout.switch_to_fullwidth'), 'data-label-collapse' => t('layout.switch_to_normal')];
$_themeIcons = ui_icon('moon', 'when-light') . ui_icon('sun', 'when-dark');
?>
<header class="top">
    <div class="top-in">
        <a class="brand" href="index.php"><svg viewBox="0 0 28 28" aria-hidden="true"><rect width="28" height="28" rx="6" fill="var(--accent)"/><path d="M6 19h16" stroke="var(--on-accent)" stroke-width="3"/><path d="M10 14v10M18 6v18" stroke="var(--on-accent)" stroke-width="3"/></svg>Cybokron</a>
        <nav class="nav" aria-label="<?= ui_e(t('nav.main')) ?>">
<?php foreach ($_nav as $key => [$href, , $label]): ?>
            <a href="<?= $href ?>"<?= $_current($key) ?>><?= $label ?></a>
<?php endforeach; ?>
        </nav>
        <div class="tools">
            <div class="lang" id="header-lang">
                <?= ui_btn(strtoupper($currentLocale), 'quiet', 'globe', ['data-menu' => 'header-lang-menu', 'aria-expanded' => 'false', 'aria-controls' => 'header-lang-menu', 'aria-label' => t('nav.language') . ': ' . strtoupper($currentLocale), 'title' => t('nav.language')]) ?>
                <div class="pop" id="header-lang-menu" hidden>
<?php foreach ($_locales as $locale): ?>
                    <a href="<?= ui_e(buildLocaleUrl($locale)) ?>" lang="<?= ui_e($locale) ?>" hreflang="<?= ui_e($locale) ?>"<?= $currentLocale === $locale ? ' aria-current="true"' : '' ?>><span class="strong"><?= strtoupper($locale) ?></span> <?= ui_e($_localeName($locale)) ?></a>
<?php endforeach; ?>
                </div>
            </div>
            <?= ui_btn('<span class="sr" data-theme-label>' . t('nav.theme_toggle') . '</span>' . $_themeIcons, 'quiet ico', null, ['id' => 'theme-toggle', 'data-theme-toggle' => true] + $_themeLabels) ?>
            <?= ui_btn('<span class="sr" data-layout-label>' . t('nav.layout_toggle') . '</span>', 'quiet ico', 'wide', ['id' => 'layout-toggle', 'data-layout-toggle' => true, 'aria-pressed' => 'false'] + $_layoutLabels) ?>
<?php if (Auth::check()): ?>
            <form method="POST" action="logout.php" class="inline-form"><?= ui_hidden() ?><?= ui_btn(t('nav.logout'), 'quiet', 'out', ['type' => 'submit']) ?></form>
<?php else: ?>
            <?= ui_btn(t('nav.login'), '', 'in', ['href' => 'login.php']) ?>
<?php endif; ?>
        </div>
        <button type="button" class="btn quiet ico menu-btn" data-menu="menu" aria-expanded="false" aria-controls="menu" aria-label="<?= ui_e(t('nav.menu')) ?>"><?= ui_icon('menu', 'i-menu') . ui_icon('x', 'i-x') ?></button>
    </div>
</header>
<div class="sheet" id="menu" hidden>
<?php foreach ($_nav as $key => [$href, $icon, $label]): ?>
    <a class="go" href="<?= $href ?>"<?= $_current($key) ?>><?= ui_icon($icon) . $label ?></a>
<?php endforeach; ?>
    <div class="grp" role="group" aria-label="<?= ui_e(t('nav.language')) ?>">
<?php foreach ($_locales as $locale): ?>
        <a class="pill" href="<?= ui_e(buildLocaleUrl($locale)) ?>" lang="<?= ui_e($locale) ?>" aria-label="<?= ui_e($_localeName($locale)) ?>"<?= $currentLocale === $locale ? ' aria-current="true"' : '' ?>><?= strtoupper($locale) ?></a>
<?php endforeach; ?>
    </div>
    <div class="grp">
        <?= ui_btn($_themeIcons . '<span data-theme-label>' . t('nav.theme_toggle') . '</span>', '', null, ['data-theme-toggle' => true] + $_themeLabels) ?>
        <?= ui_btn('<span data-layout-label>' . t('nav.layout_toggle') . '</span>', '', 'wide', ['data-layout-toggle' => true, 'aria-pressed' => 'false'] + $_layoutLabels) ?>
<?php if (Auth::check()): ?>
        <form method="POST" action="logout.php" class="inline-form"><?= ui_hidden() ?><?= ui_btn(t('nav.logout'), 'danger', 'out', ['type' => 'submit']) ?></form>
<?php else: ?>
        <?= ui_btn(t('nav.login'), '', 'in', ['href' => 'login.php']) ?>
<?php endif; ?>
    </div>
</div>
<script src="<?= assetUrl('assets/js/theme.js') ?>" defer></script>
<script src="<?= assetUrl('assets/js/layout.js') ?>" defer></script>
<script src="<?= assetUrl('assets/js/ui.js') ?>" defer></script>
<script src="<?= assetUrl('assets/js/actions.js') ?>" defer></script>
