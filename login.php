<?php
/**
 * login.php — User login
 * Cybokron Exchange Rate & Portfolio Tracking
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/ui.php';
cybokron_init();
applySecurityHeaders();
ensureWebSessionStarted();
Auth::init();

// If already logged in, redirect
if (Auth::check()) {
    header('Location: index.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = t('common.invalid_request');
    } elseif (!enforceLoginRateLimit()) {
        $error = t('auth.error_rate_limit');
    } elseif (defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED && !verifyTurnstile($_POST['cf-turnstile-response'] ?? '')) {
        $error = t('auth.error_captcha');
    } else {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        if ($username === '' || $password === '') {
            $error = t('auth.error_empty');
        } elseif (Auth::login($username, $password, !empty($_POST['remember']))) {
            $redirect = trim((string) ($_GET['redirect'] ?? 'index.php'));
            if (
                $redirect === ''
                || str_starts_with($redirect, '//')
                || str_contains($redirect, '://')
                || str_contains($redirect, '..')
                || str_contains($redirect, '\\')
                || str_starts_with($redirect, '/')
                || !preg_match('/^[a-zA-Z0-9_\-]+\.php(\?.*)?$/', $redirect)
            ) {
                $redirect = 'index.php';
            }
            header('Location: ' . $redirect);
            exit;
        } else {
            $error = t('auth.error_invalid');
        }
    }
}

$turnstile = defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED;

ui_page_start([
    'title' => t('auth.login_title'),
    'description' => t('seo.login_description'),
    'page' => 'login.php',
    'css' => ['login'],
    'head' => $turnstile ? '    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>' : '',
]);
?>
        <div class="cols c2 login">
            <section class="stack" style="gap:24px">
                <h1><?= t('auth.hero_title') ?></h1>
                <p class="muted login-text"><?= t('auth.hero_text') ?></p>
                <div>
                    <?= ui_axis(100000, 92000, 118000) ?>
                    <p class="s muted"><?= t('auth.hero_sample') ?></p>
                </div>
            </section>
            <section class="panel">
                <div class="ph"><h2><?= t('auth.login_title') ?></h2></div>
                <div class="pb">
                    <?= $error !== '' ? ui_note(ui_e($error), 'loss') : '' ?>
                    <form method="POST" class="stack">
                        <?= ui_hidden() ?>
                        <?= ui_input(t('auth.username'), ['name' => 'username', 'id' => 'username', 'required' => true, 'autofocus' => true, 'autocomplete' => 'username', 'value' => (string) ($_POST['username'] ?? '')]) ?>
                        <?= ui_input(t('auth.password'), ['type' => 'password', 'name' => 'password', 'id' => 'password', 'required' => true, 'autocomplete' => 'current-password']) ?>
                        <?= ui_check(t('auth.remember_me'), !empty($_POST['remember']), ['name' => 'remember', 'value' => '1']) ?>
<?php if ($turnstile): ?>
                        <div class="cf-turnstile" data-sitekey="<?= ui_e(TURNSTILE_SITE_KEY) ?>" data-theme="auto"></div>
<?php endif; ?>
                        <?= ui_btn(t('auth.login'), 'pri', null, ['type' => 'submit']) ?>
                    </form>
                    <a class="login-back" href="index.php"><?= t('auth.back') ?></a>
                </div>
            </section>
        </div>
<?php
ui_page_end();
