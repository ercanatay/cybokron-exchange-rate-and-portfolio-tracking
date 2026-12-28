<?php
/**
 * Read-only list of the values in config.php. Secrets show only whether they are set.
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$viewCss = ['adm2'];

$sysGet = static fn(string $name, mixed $default = null): mixed => defined($name) ? constant($name) : $default;
$sysState = static fn(bool $on, string $yes, string $no): string => '<span class="adm2-val ' . ($on ? 'on' : 'adm2-off') . '">' . ui_icon($on ? 'check' : 'x') . t($on ? $yes : $no) . '</span>';
$sysBool = static fn(string $name, bool $default = false): string => $sysState((bool) $sysGet($name, $default), 'admin.alerts.on', 'admin.alerts.off');
$sysSecret = static fn(string $name): string => $sysState((string) $sysGet($name, '') !== '', 'admin.config_set', 'admin.config_not_set');
/** $show receives the value and returns HTML; a missing constant reads as a dash. */
$sysValue = static fn(string $name, callable $show): string => defined($name) ? $show(constant($name)) : '–';
$sysMinutes = static fn(string $name): string => $sysValue($name, static fn(mixed $v): string => t('admin.sys.minutes', ['n' => $v]));
$sysCode = static fn(string $name): string => $sysValue($name, static fn(mixed $v): string => '<span class="code">' . ui_e($v) . '</span>');
$sysHour = static fn(string $name): string => $sysValue($name, static fn(mixed $v): string => '<span class="num">' . sprintf('%02d:00', $v) . '</span>');
$sysLimit = static fn(string $key, string $count, string $window, int $default): string => $sysValue($count, static fn(mixed $v): string => t($key, ['count' => $v, 'seconds' => $sysGet($window, $default)]));
$sysInConfig = static fn(string $label): string => '<span class="adm2-lab"><span>' . $label . '</span><span class="s">' . t('admin.sys.in_config') . '</span></span>';
$sysDay = static fn(mixed $d): string => (int) $d >= 1 && (int) $d <= 7 ? t('admin.day_' . ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'][(int) $d - 1]) : ui_e($d);

$sysPanel = static fn(string $title, array $rows): string => ui_panel($title, '<div class="adm2-kv">' . ui_kv($rows) . '</div>', ['level' => 3]);

$sysLeft = $sysPanel(t('admin.config_section_security'), [
    ['Turnstile CAPTCHA', $sysBool('TURNSTILE_ENABLED')],
    [t('admin.sys.headers'), $sysBool('ENABLE_SECURITY_HEADERS')],
    [t('admin.sys.csrf'), $sysBool('API_REQUIRE_CSRF', true)],
    [t('admin.sys.cli_cron'), $sysBool('ENFORCE_CLI_CRON', true)],
    [t('admin.sys.login_limit'), $sysLimit('admin.sys.attempts', 'LOGIN_RATE_LIMIT', 'LOGIN_RATE_WINDOW_SECONDS', 300)],
    [t('admin.sys.portfolio_auth'), $sysBool('AUTH_REQUIRE_PORTFOLIO')],
]) . $sysPanel(t('admin.sys.market'), [
    [t('admin.sys.interval'), $sysMinutes('UPDATE_INTERVAL_MINUTES')],
    [t('admin.cfg_market_open'), $sysHour('MARKET_OPEN_HOUR')],
    [t('admin.cfg_market_close'), $sysHour('MARKET_CLOSE_HOUR')],
    [t('admin.sys.days'), $sysValue('MARKET_DAYS', static fn(mixed $v): string => implode(', ', array_map($sysDay, (array) $v)))],
    [t('admin.sys.retention'), $sysValue('RATE_HISTORY_RETENTION_DAYS', static fn(mixed $v): string => ui_num((float) $v, 0) . ' ' . t('index.chart.days_unit'))],
]) . $sysPanel(t('admin.sys.api'), [
    [t('admin.sys.cors'), $sysBool('API_ALLOW_CORS')],
    [t('admin.sys.read_limit'), $sysLimit('admin.sys.requests', 'API_READ_RATE_LIMIT', 'API_READ_RATE_WINDOW_SECONDS', 60)],
    [t('admin.sys.write_limit'), $sysLimit('admin.sys.requests', 'API_WRITE_RATE_LIMIT', 'API_WRITE_RATE_WINDOW_SECONDS', 60)],
]);

$sysRight = $sysPanel(t('admin.sys.scraping'), [
    [t('admin.sys.timeout'), $sysValue('SCRAPE_TIMEOUT', static fn(mixed $v): string => t('admin.sys.seconds', ['n' => $v]))],
    [t('admin.sys.retries'), $sysValue('SCRAPE_RETRY_COUNT', ui_e(...))],
    [t('admin.sys.ai_repair'), $sysBool('OPENROUTER_AI_REPAIR_ENABLED')],
    [$sysInConfig(t('admin.alerts.ai_model')), $sysCode('OPENROUTER_MODEL')],
    [$sysInConfig(t('admin.sys.openrouter_key')), $sysSecret('OPENROUTER_API_KEY')],
]) . $sysPanel(t('admin.config_section_alerts'), [
    [t('admin.sys.email'), $sysSecret('ALERT_EMAIL_TO')],
    [t('admin.sys.telegram'), $sysSecret('ALERT_TELEGRAM_BOT_TOKEN')],
    ['Webhook', $sysSecret('ALERT_WEBHOOK_URL')],
    [t('admin.sys.cooldown'), $sysMinutes('ALERT_COOLDOWN_MINUTES')],
    [t('admin.sys.rate_webhook'), $sysSecret('RATE_UPDATE_WEBHOOK_URL')],
]) . $sysPanel(t('admin.config_section_system'), [
    [t('admin.sys.debug'), $sysBool('APP_DEBUG')],
    [t('admin.sys.timezone'), $sysCode('APP_TIMEZONE')],
    [t('admin.sys.locale'), $sysValue('DEFAULT_LOCALE', static fn(mixed $v): string => ui_e(strtoupper((string) $v)))],
    [t('admin.sys.auto_update'), $sysBool('AUTO_UPDATE')],
    [t('admin.sys.logging'), $sysBool('LOG_ENABLED')],
    [t('admin.sys.persistent'), $sysBool('DB_PERSISTENT')],
]);
?>
<div class="stack" style="gap:6px"><h2><?= t('admin.nav.system') ?></h2><p class="muted" style="max-width:75ch"><?= t('admin.sys.intro') ?></p></div>
<div class="cols c2"><div class="stack" style="gap:20px"><?= $sysLeft ?></div><div class="stack" style="gap:20px"><?= $sysRight ?></div></div>
