<?php
/**
 * observability.php — Scrape Logs & System Health Dashboard
 * Cybokron Exchange Rate & Portfolio Tracking
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/ui.php';
cybokron_init();
applySecurityHeaders();
ensureWebSessionStarted();
Auth::init();

if (!Auth::check() || !Auth::isAdmin()) {
    header('Location: login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? 'observability.php'));
    exit;
}

// Bank stats (last 7 days)
$bankStats = Database::query("
    SELECT
        b.id,
        b.name,
        b.slug,
        b.last_scraped_at,
        COUNT(sl.id) AS total_runs,
        SUM(CASE WHEN sl.status = 'success' THEN 1 ELSE 0 END) AS success_count,
        SUM(CASE WHEN sl.status = 'error' THEN 1 ELSE 0 END) AS error_count,
        AVG(sl.duration_ms) AS avg_duration_ms,
        MAX(sl.created_at) AS last_log_at
    FROM banks b
    LEFT JOIN scrape_logs sl ON sl.bank_id = b.id AND sl.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    WHERE b.is_active = 1
    GROUP BY b.id, b.name, b.slug, b.last_scraped_at
    ORDER BY b.name
");

// Recent logs (last 50)
$recentLogs = Database::query("
    SELECT
        sl.id,
        sl.status,
        sl.message,
        sl.rates_count,
        sl.duration_ms,
        sl.table_changed,
        sl.created_at,
        b.name AS bank_name,
        b.slug AS bank_slug
    FROM scrape_logs sl
    JOIN banks b ON b.id = sl.bank_id
    ORDER BY sl.created_at DESC
    LIMIT 50
");

// Handle self-healing actions (deactivate repair config)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken(getRequestCsrfToken())) {
        $_SESSION['flash_error'] = t('common.invalid_request');
    } elseif ($_POST['action'] === 'deactivate_repair' && !empty($_POST['bank_id'])) {
        $bankId = (int) $_POST['bank_id'];
        $result = ScraperAutoRepair::rollbackRepairConfig($bankId, 'Manual deactivation via admin panel');
        $_SESSION['flash_success'] = $result
            ? t('selfhealing.config_deactivated')
            : t('selfhealing.no_active_config');
    } elseif ($_POST['action'] === 'trigger_repair' && !empty($_POST['bank_id'])) {
        $bankId = (int) $_POST['bank_id'];
        $bankRow = Database::queryOne('SELECT id, slug, name, url, scraper_class FROM banks WHERE id = ? AND is_active = 1', [$bankId]);
        if ($bankRow) {
            try {
                $scraper = loadBankScraper($bankRow['scraper_class'], $bankRow);
                $result = $scraper->run();
                if (($result['status'] ?? '') === 'error') {
                    $_SESSION['flash_error'] = t('selfhealing.repair_failed', ['error' => (string) ($result['message'] ?? '')]);
                } else {
                    $_SESSION['flash_success'] = t('selfhealing.repair_triggered', ['bank' => $bankRow['name']]);
                }
            } catch (Throwable $e) {
                $_SESSION['flash_error'] = t('selfhealing.repair_failed', ['error' => $e->getMessage()]);
            }
        } else {
            $_SESSION['flash_error'] = t('observability.msg.bank_missing');
        }
    }
    header('Location: observability.php');
    exit;
}

// Active repair configs
$activeRepairConfigs = Database::query("
    SELECT
        rc.id,
        rc.bank_id,
        rc.xpath_rows,
        rc.table_hash,
        rc.is_active,
        rc.github_issue_url,
        rc.github_commit_sha,
        rc.created_at,
        b.name AS bank_name,
        b.slug AS bank_slug
    FROM repair_configs rc
    JOIN banks b ON b.id = rc.bank_id
    WHERE rc.is_active = 1
    ORDER BY rc.created_at DESC
");

// Recent repair logs (last 30)
$repairLogs = Database::query("
    SELECT
        rl.id,
        rl.step,
        rl.status,
        rl.message,
        rl.duration_ms,
        rl.created_at,
        b.name AS bank_name
    FROM repair_logs rl
    JOIN banks b ON b.id = rl.bank_id
    ORDER BY rl.created_at DESC
    LIMIT 30
");

// Active banks with scraper class (for live repair dropdown)
$repairableBanks = Database::query(
    "SELECT id, name, slug FROM banks WHERE is_active = 1 AND scraper_class IS NOT NULL AND scraper_class != '' ORDER BY name"
);

$currentLocale = getAppLocale();
$csrfToken = getCsrfToken();
$version = getAppVersion();

/* ─── View ────────────────────────────────────────────────────────────────── */

$healing = defined('SELF_HEALING_ENABLED') && SELF_HEALING_ENABLED;
$repairable = $healing ? array_column($repairableBanks, 'name', 'id') : [];
$steps = ['fetch_html', 'check_enabled', 'cooldown_check', 'generate_config', 'validate_config', 'save_config', 'github_commit', 'pipeline_complete'];

// Log messages are stored in English. Known ones are shown in the page language, here and in repair-progress.js.
$messageMap = array_map(static fn(array $m): array => [$m[0], t('observability.msg.' . $m[1])], [
    ['^Scraped (\d+) rates successfully\.$', 'rates'],
    ['^Scraped (\d+) rates from TCMB XML\.$', 'rates'],
    ['^Table structure changed\. Scraped (\d+) rates\.$', 'rates'],
    ['^No rates parsed from (.+)$', 'no_rates'],
    ['^Failed to fetch (\S+): .*timed out after (\d+) milliseconds.*$', 'timeout'],
    ['^Failed to fetch (\S+): Could not resolve host: (.+)$', 'host'],
    ['^Failed to fetch (\S+): (.+)$', 'fetch_failed'],
    ['^Fetching bank page$', 'fetching'],
    ['^Page fetched successfully$', 'fetched'],
    ['^Checking if self-healing is enabled$', 'checking_enabled'],
    ['^Self-healing is enabled$', 'enabled'],
    ['^Self-healing is disabled$', 'disabled'],
    ['^Checking cooldown$', 'checking_cooldown'],
    ['^Cooldown clear$', 'no_cooldown'],
    ['^Cooldown active, skipping repair$', 'cooldown'],
    ['^Generating config via AI$', 'generating'],
    ['^Config generated via AI$', 'generated'],
    ['^Could not build HTML snapshot$', 'no_snapshot'],
    ['^AI returned invalid config$', 'invalid_config'],
    ['^Config contains dangerous XPath patterns$', 'unsafe_config'],
    ['^OPENROUTER_API_KEY not configured$', 'no_key'],
    ['^Validating config against live HTML$', 'validating'],
    ['^Config validated: (\d+) rates parsed$', 'validated'],
    ['^Config produced only (\d+) rates \(minimum: (\d+)\)$', 'too_few'],
    ['^Saving config to database$', 'saving'],
    ['^Config saved \(ID: (\d+)\)$', 'saved'],
    ['^Committing to GitHub$', 'committing'],
    ['^Committed to GitHub and issue created$', 'committed'],
    ['^GitHub integration not configured$', 'no_github'],
    ['^Repair completed in \d+ms, (\d+) rates$', 'completed'],
    ['^Config deactivated: Manual deactivation via admin panel$', 'deactivated'],
    ['^Bank not found or inactive$', 'bank_missing'],
    ['^No scraper class configured for this bank$', 'no_reader'],
    ['^Failed to fetch bank page$', 'page_failed'],
    ['^Repair failed or produced no rates$', 'no_result'],
]);
$message = static function (?string $text) use ($messageMap): string {
    foreach ($messageMap as [$pattern, $template]) {
        if (preg_match('/' . str_replace('/', '\/', $pattern) . '/', (string) $text, $m)) {
            return str_replace(['{{1}}', '{{2}}'], [ui_e($m[1] ?? ''), ui_e($m[2] ?? '')], $template);
        }
    }

    return ui_e($text);
};
$seconds = static fn(float $ms): string => '<span class="num">' . t('observability.seconds', ['n' => formatNumberLocalized($ms / 1000, $ms >= 100 ? 1 : 2)]) . '</span>';
$named = static fn(string $label, string $bank): array => ['aria-label' => $label . ': ' . $bank];
$stamp = static fn(string $bank, string $time): string => '<span><span class="strong">' . ui_e($bank) . '</span><span class="sub">' . ui_datetime($time) . '</span></span>';
$statusBadge = static function (string $status): string {
    $kinds = ['success' => ['gain', 'check'], 'warning' => ['warn', 'alert'], 'error' => ['loss', 'alert'], 'skipped' => ['warn', 'right'], 'in_progress' => ['info', 'clock']];

    return isset($kinds[$status]) ? ui_badge(t('observability.status_' . $status), ...$kinds[$status]) : ui_badge(ui_e($status));
};
$fetchButton = static fn(array $bank, string $kind = ''): string => ui_post_button(
    ui_btn(t('observability.fetch_now'), $kind, 'refresh', ['type' => 'submit'] + $named(t('observability.fetch_now'), $bank['name'])),
    ['action' => 'trigger_repair', 'bank_id' => (int) $bank['id']]
);

/* Worst bank first. A bank whose last success is two days old delivers nothing, whatever its weekly rate says. */
$states = ['none' => ['loss', 'alert'], 'often' => ['loss', 'alert'], 'never' => ['warn', 'clock'], 'some' => ['warn', 'alert'], 'ok' => ['gain', 'check']];
$banks = array_map(static function (array $b): array {
    $runs = (int) $b['total_runs'];
    $b['rate'] = $runs > 0 ? round((int) $b['success_count'] / $runs * 100) : 0;
    $b['days'] = $b['last_scraped_at'] ? intdiv(max(0, time() - (int) strtotime($b['last_scraped_at'])), 86400) : null;
    $b['state'] = match (true) {
        $runs === 0 && $b['days'] === null => 'never',
        $runs === 0, $b['rate'] < 20, $b['days'] === null, $b['days'] >= 2 => 'none',
        $b['rate'] < 70 => 'often',
        $b['rate'] < 90 => 'some',
        default => 'ok',
    };

    return $b;
}, $bankStats);
$severity = array_flip(array_keys($states));
usort($banks, static fn(array $a, array $b): int => [$severity[$a['state']], $a['rate']] <=> [$severity[$b['state']], $b['rate']]);
$stateBadge = static fn(array $b): string => ui_badge(t('observability.state_' . $b['state']), ...$states[$b['state']]);
$trouble = array_values(array_filter($banks, static fn(array $b): bool => in_array($b['state'], ['none', 'often'], true)));
$neverCount = count(array_filter($banks, static fn(array $b): bool => $b['state'] === 'never'));

// Steps written in the same second come back in any order; the id restores it.
$newestFirst = static fn(array $a, array $b): int => [$b['created_at'], (int) $b['id']] <=> [$a['created_at'], (int) $a['id']];
usort($recentLogs, $newestFirst);
usort($repairLogs, $newestFirst);

$shownRows = 8;
$logOptions = static fn(string $id): array => ['id' => $id, 'class' => 'cards dense obs-t obs-msg', 'row_attrs' => static fn(int $i): array => ['hidden' => $i >= $shownRows]];
$showAll = static fn(string $id, int $count): string => $count > $shownRows
    ? ui_btn(t('observability.show_all', ['n' => $count]), 'quiet obs-more', 'chev', ['data-show-rows' => $id, 'aria-controls' => $id]) : '';

$flash = '';
foreach (['flash_success' => 'success', 'flash_error' => 'error'] as $key => $type) {
    if (!empty($_SESSION[$key])) {
        $flash .= ui_flash($_SESSION[$key], $_SESSION[$key] === t('selfhealing.no_active_config') ? 'info' : $type);
        unset($_SESSION[$key]);
    }
}

$dialogs = '';
ui_page_start([
    'title' => t('observability.title'),
    'description' => t('seo.observability_description'),
    'page' => 'observability.php',
    'active' => 'observability',
    'css' => ['obs'],
]);
echo ui_head(t('observability.title'), t('observability.sub')), $flash;

/* ─── Banks that need attention ─── */
if ($trouble !== []) {
    $items = '';
    foreach ($trouble as $i => $b) {
        $lastError = Database::queryOne("SELECT message FROM scrape_logs WHERE bank_id = ? AND status = 'error' ORDER BY created_at DESC, id DESC LIMIT 1", [(int) $b['id']]);
        $text = match (true) {
            $b['days'] === null => t('observability.attention_no_rates'),
            $b['days'] >= 2 => t('observability.attention_stale', ['days' => $b['days'], 'date' => strip_tags(ui_datetime($b['last_scraped_at']))]),
            default => t('observability.attention_failing', ['runs' => (int) $b['total_runs'], 'errors' => (int) $b['error_count']]),
        };
        $items .= '<li><div class="obs-why"><div class="row"><h3>' . ui_e($b['name']) . '</h3>' . $stateBadge($b) . '</div><p>' . $text . '</p>'
            . (!empty($lastError['message']) ? '<p class="s muted">' . t('observability.last_error') . ': ' . $message($lastError['message']) . '</p>' : '') . '</div><div class="row obs-act">'
            . (isset($repairable[$b['id']]) ? ui_btn(t('repair.btn.start'), $i === 0 ? 'pri' : '', 'play', ['data-repair' => (int) $b['id']] + $named(t('repair.btn.start'), $b['name'])) : '')
            . $fetchButton($b) . '</div></li>';
    }
    echo ui_panel(
        count($trouble) === 1 ? t('observability.attention_one') : t('observability.attention_many', ['n' => count($trouble)]),
        '<ul class="obs-bad">' . $items . '</ul>',
        ['pad' => false, 'sub' => t('observability.attention_rest', ['ok' => count($banks) - count($trouble) - $neverCount])
            . ($neverCount > 0 ? ' ' . t('observability.attention_never', ['n' => $neverCount]) : '')]
    );
} elseif ($banks !== []) {
    echo '<section class="panel">' . ui_empty('check', t($neverCount > 0 ? 'observability.no_trouble' : 'observability.all_fine'),
        $neverCount > 0 ? t('observability.attention_never', ['n' => $neverCount]) : t('observability.all_fine_text')) . '</section>';
}

/* ─── Bank statistics ─── */
$rateTone = static fn(array $b): string => $b['rate'] >= 90 ? 'gain' : ($b['rate'] >= 70 ? 'warn' : 'loss');
$rows = array_map(static fn(array $b): array => [
    '<span class="strong">' . ui_e($b['name']) . '</span>',
    $stateBadge($b),
    $b['last_scraped_at'] ? ui_datetime($b['last_scraped_at']) : t('observability.none'),
    (int) $b['total_runs'] === 0 ? t('observability.no_runs')
        : '<span><span class="obs-rate ' . $rateTone($b) . '">' . ui_percent((float) $b['rate'], 0) . '</span><span class="sub">'
            . t((int) $b['error_count'] > 0 ? 'observability.runs_errors' : 'observability.runs_ok', ['runs' => (int) $b['total_runs'], 'errors' => (int) $b['error_count']]) . '</span></span>',
    $b['avg_duration_ms'] !== null ? $seconds((float) $b['avg_duration_ms']) : t('observability.none'),
    $fetchButton($b, 'sm'),
], $banks);
echo ui_panel(t('observability.bank_stats'), $banks === []
    ? ui_empty('bank', t('observability.no_banks'), t('observability.no_banks_text'), ui_btn(t('observability.go_banks'), '', null, ['href' => 'admin.php?section=banks']))
    : ui_table(
        [[t('observability.bank'), ''], [t('observability.status'), ''], [t('observability.last_scrape'), ''], [t('observability.success_rate'), 'r'], [t('observability.avg_duration'), 'r'], ['<span class="sr">' . t('portfolio.table.actions') . '</span>', 'r']],
        $rows, t('observability.bank_stats') . ', ' . t('observability.stats_period'), ['class' => 'cards dense obs-t', 'widths' => [19, 17, 20, 18, 11, 15]]
    ), ['pad' => false, 'sub' => $banks === [] ? '' : t('observability.stats_sub') . ($healing ? ' ' . t('observability.stats_sub_repair') : '')]);

/* ─── Recent fetch log ─── */
$rows = array_map(static fn(array $log): array => [
    $stamp($log['bank_name'], $log['created_at']),
    $statusBadge($log['status']),
    ui_num((int) $log['rates_count'], 0),
    $log['duration_ms'] !== null ? $seconds((float) $log['duration_ms']) : t('observability.not_timed'),
    '<span class="obs-x">' . $message($log['message']) . ($log['table_changed'] ? '<span class="sub obs-chg">' . ui_icon('info') . t('observability.table_changed') . '</span>' : '') . '</span>',
], $recentLogs);
echo ui_panel(t('observability.recent_logs'), $rows === []
    ? ui_empty('clock', t('observability.no_logs'), t('observability.no_logs_text'))
    : ui_table([[t('observability.bank_time'), ''], [t('observability.status'), ''], [t('observability.rates'), 'r'], [t('observability.duration'), 'r'], [t('observability.message'), '']],
        $rows, t('observability.recent_logs'), $logOptions('obs-logs') + ['widths' => [23, 14, 11, 10, 42]]),
    ['pad' => false, 'foot' => $showAll('obs-logs', count($rows))]);

/* ─── Automatic repair ─── */
if (!$healing) {
    echo ui_panel(t('selfhealing.title'), ui_empty('pause', t('selfhealing.off'), t('selfhealing.off_text')), ['pad' => false]);
} else {
    $live = ui_panel(t('repair.live_title'), $repairable === []
        ? '<p class="muted">' . t('repair.no_banks') . '</p>'
        : ui_select(t('repair.select_bank'), array_map('ui_e', $repairable), '', ['id' => 'repair-bank'], t('repair.select_hint'))
            . ui_btn(t('repair.btn.start'), '', 'play', ['id' => 'repair-start']),
        ['level' => 3, 'sub' => t('repair.live_desc')]);

    $rows = [];
    foreach ($activeRepairConfigs as $rc) {
        $dialogId = 'obs-off-' . (int) $rc['id'];
        $facts = [[t('selfhealing.created'), ui_datetime($rc['created_at'])]];
        foreach ($recentLogs as $log) {
            if ($log['bank_slug'] === $rc['bank_slug']) {
                $facts[] = [t('selfhealing.last_rates'), ui_num((int) $log['rates_count'], 0)];
                break;
            }
        }
        // Only a web address may become a link; the value comes from the database.
        $issue = preg_match('#^https?://#i', (string) $rc['github_issue_url'])
            ? '<a class="obs-link" href="' . ui_e($rc['github_issue_url']) . '" target="_blank" rel="noopener noreferrer">' . t('selfhealing.issue') . ui_icon('ext') . '<span class="sr">' . ui_e($rc['bank_name']) . ' ' . t('common.opens_new_tab') . '</span></a>' : '';
        $commit = $rc['github_commit_sha'] ? '<span class="sub">commit <code class="code">' . ui_e(substr($rc['github_commit_sha'], 0, 7)) . '</code></span>' : '';
        $rows[] = [
            $stamp($rc['bank_name'], $rc['created_at']),
            '<code class="code obs-x">' . ui_e($rc['xpath_rows']) . '</code>',
            $issue . $commit !== '' ? '<span>' . $issue . $commit . '</span>' : t('selfhealing.not_sent'),
            ui_btn(t('admin.deactivate'), 'sm danger', null, ['data-open' => $dialogId, 'aria-haspopup' => 'dialog'] + $named(t('admin.deactivate'), $rc['bank_name'])),
        ];
        $dialogs .= ui_dialog($dialogId, t('selfhealing.deactivate_title'), '<p>' . t('selfhealing.deactivate_text', ['bank' => $rc['bank_name']]) . '</p>' . ui_kv($facts), [
            'form' => ['hidden' => ['action' => 'deactivate_repair', 'bank_id' => (int) $rc['bank_id']]],
            'foot' => ui_btn(t('common.cancel'), '', null, ['data-close' => true]) . ui_btn(t('admin.deactivate'), 'solid-danger', null, ['type' => 'submit']),
        ]);
    }
    $configs = ui_panel(t('selfhealing.active_configs'), $rows === []
        ? ui_empty('admin', t('selfhealing.no_active_configs'), t('selfhealing.no_active_configs_text'))
        : ui_table([[t('observability.bank_time'), ''], [t('selfhealing.xpath'), ''], ['GitHub', ''], ['<span class="sr">' . t('portfolio.table.actions') . '</span>', 'r']],
            $rows, t('selfhealing.active_configs'), ['class' => 'cards dense obs-t', 'widths' => [24, 34, 20, 22]]),
        ['level' => 3, 'pad' => false, 'sub' => $rows === [] ? '' : t('selfhealing.active_sub')]);

    $rows = array_map(static fn(array $log): array => [
        $stamp($log['bank_name'], $log['created_at']),
        in_array($log['step'], [...$steps, 'rollback'], true) ? t('repair.step.' . $log['step']) : ui_e($log['step']),
        $statusBadge($log['status']),
        $log['duration_ms'] !== null ? $seconds((float) $log['duration_ms']) : t('observability.not_timed'),
        '<span class="obs-x">' . $message($log['message']) . '</span>',
    ], $repairLogs);
    $history = ui_panel(t('selfhealing.repair_logs'), $rows === []
        ? ui_empty('book', t('selfhealing.no_repair_logs'), t('selfhealing.no_repair_logs_text'))
        : ui_table([[t('observability.bank_time'), ''], [t('selfhealing.step'), ''], [t('observability.status'), ''], [t('observability.duration'), 'r'], [t('observability.message'), '']],
            $rows, t('selfhealing.repair_logs'), $logOptions('obs-repairs') + ['widths' => [21, 24, 13, 12, 30]]),
        ['level' => 3, 'pad' => false, 'foot' => $showAll('obs-repairs', count($rows))]);

    echo '<section class="stack obs-heal"><h2>' . t('selfhealing.title') . '</h2><div class="cols c12">' . $live . $configs . '</div>' . $history . '</section>';

    $dialogs .= ui_dialog('repair-dialog', t('repair.live_title'),
        '<div id="repair-result" aria-live="assertive"></div><div class="obs-live"><div class="stack"><div><p class="muted">' . t('repair.elapsed') . '</p><p class="big" id="repair-time">0:00</p></div>'
        . '<div class="stack" style="gap:8px"><p class="strong" id="repair-count"></p>' . ui_bar(0, '', t('repair.progress')) . '</div><p class="s muted" id="repair-wait">' . t('repair.keep_open') . '</p></div>'
        . '<div role="log" aria-label="' . ui_e(t('repair.log_aria')) . '"><ol class="obs-steps" id="repair-steps" aria-label="' . ui_e(t('repair.stepper_aria')) . '"></ol></div></div>',
        ['class' => 'wide', 'foot' => ui_btn(t('repair.btn.hide'), '', null, ['id' => 'repair-hide', 'data-close' => true])
            . ui_btn(t('repair.btn.retry'), '', 'refresh', ['id' => 'repair-retry', 'hidden' => true])
            . ui_post_button(ui_btn(t('observability.fetch_now'), '', 'refresh', ['type' => 'submit']), ['action' => 'trigger_repair', 'bank_id' => ''], '', ['id' => 'repair-fetch', 'hidden' => true])
            . ui_btn(t('repair.btn.close_reload'), 'pri', null, ['id' => 'repair-close', 'data-close' => true, 'hidden' => true])]);
    $dialogs .= ui_data('repair-data', [
        'csrf' => $csrfToken,
        'banks' => $repairable,
        'steps' => array_map(static fn(string $s): array => [$s, t('repair.step.' . $s)], $steps),
        'messages' => $messageMap,
        'icons' => ['success' => ui_icon('check'), 'error' => ui_icon('x'), 'skipped' => ui_icon('right'), 'gain' => ui_icon('check'), 'loss' => ui_icon('alert'), 'warn' => ui_icon('clock')],
        'states' => array_combine($k = ['success', 'in_progress', 'pending', 'skipped', 'error', 'none', 'unknown'], array_map(static fn(string $s): string => t('repair.state.' . $s), $k)),
        'text' => [
            'start' => t('repair.btn.start'), 'running' => t('repair.btn.running'), 'repairing' => t('repair.repairing'), 'ended' => t('repair.ended'),
            'busy' => t('repair.busy'), 'done' => t('repair.steps_done'), 'seconds' => t('observability.seconds'),
            'close' => t('ui.close'), 'closeReload' => t('repair.btn.close_reload'),
            'success' => t('repair.summary.success'), 'failed' => t('repair.summary.failed'), 'notStarted' => t('repair.summary.not_started'),
            'rates' => t('repair.summary.rates'), 'stopped' => t('repair.summary.stopped'), 'unchanged' => t('repair.summary.unchanged'),
            'invalid' => t('common.invalid_request'), 'rateLimit' => t('repair.error.rate_limit'), 'connection' => t('repair.error.connection'), 'unreachable' => t('repair.error.unreachable'),
        ],
    ]);
}

ui_page_end(['v/obs.js', ...($healing ? ['repair-progress.js'] : [])], $dialogs);
