<?php
/**
 * Leverage history: signal history and webhook addresses. The backtest dialog is in glossary.php.
 * Uses from leverage.php: $history
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/LeverageWebhookDispatcher.php';
require_once __DIR__ . '/shared.php';

$viewCss = ['levh'];
$headActions = '<div class="row">' . ui_btn(t('leverage.backtest.open'), '', 'play', ['data-open' => 'backtest'])
    . ui_btn(t('leverage.glossary.button'), '', 'book', ['data-open' => 'glossary']) . '</div>';
$levhNone = '<span class="muted">–</span>';


/* ─── Signal history ─── */
$levhRows = [];
foreach ($history as $levhItem) {
    $levhTime = strtotime((string) ($levhItem['created_at'] ?? ''));
    $levhPrice = $levhItem['price_at_event'];
    $levhReference = $levhItem['reference_price_at_event'];
    $levhAdvice = (string) ($levhItem['ai_recommendation'] ?? '');
    $levhConfidence = json_decode((string) ($levhItem['ai_response'] ?? ''), true)['confidence'] ?? null;

    $levhChannels = [];
    foreach (array_filter(array_map('trim', explode(',', (string) ($levhItem['notification_channel'] ?? '')))) as $levhChannel) {
        $levhChannels[] = in_array($levhChannel, ['email', 'telegram', 'webhook'], true) ? t('leverage.history.channel.' . $levhChannel) : ui_e($levhChannel);
    }

    $levhRows[] = [
        $levhTime ? '<span class="levh-when"><span class="hi">' . ui_date(date('Y-m-d', $levhTime)) . '</span><span class="sub">' . date('H:i', $levhTime) . '</span></span>' : $levhNone,
        '<span class="strong levh-name">' . ui_e($levhItem['rule_name'] ?? '') . '</span><span class="sub">' . ui_e($levhAsset((string) ($levhItem['currency_code'] ?? ''))) . '</span>',
        $levhEvent((string) ($levhItem['event_type'] ?? '')),
        ($levhPrice !== null ? ui_money((float) $levhPrice) : $levhNone)
            . ($levhReference !== null ? '<span class="sub">' . t('leverage.history.reference', ['price' => $levhPlain(ui_money((float) $levhReference))]) . '</span>' : ''),
        $levhItem['change_percent'] !== null ? ui_delta((float) $levhItem['change_percent']) : $levhNone,
        $levhAdvice !== ''
            ? t('leverage.ai.' . $levhAdvice) . (is_numeric($levhConfidence) ? '<span class="sub">' . t('leverage.history.confidence', ['percent' => $levhPlain(ui_percent((float) $levhConfidence, 0))]) . '</span>' : '')
            : '<span class="muted">' . t('leverage.history.none') . '</span>',
        !empty($levhItem['notification_sent'])
            ? t('leverage.history.sent') . ($levhChannels ? '<span class="sub">' . implode(', ', $levhChannels) . '</span>' : '')
            : '<span class="muted">' . t('leverage.history.not_sent') . '</span>',
    ];
}

echo $levhRows
    ? ui_panel(t('leverage.history.title'), ui_table([
        [t('leverage.history.date')], [t('leverage.history.rule')], [t('leverage.history.event')], [t('leverage.history.price'), 'r'],
        [t('leverage.history.change'), 'r'], [t('leverage.history.ai_recommendation')], [t('leverage.history.notification')],
    ], $levhRows, t('leverage.history.title'), ['class' => 'cards dense', 'widths' => [12, 18, 18, 16, 10, 13, 13]]), ['sub' => t('leverage.history.sub'), 'pad' => false])
    : ui_panel(t('leverage.history.title'), ui_empty('clock', t('leverage.history.empty'), t('leverage.history.empty_text'), ui_btn(t('leverage.history.go_rules'), '', null, ['href' => 'leverage.php'])));

/* ─── Webhooks ─── */
$levhPlatforms = ['generic' => t('leverage.webhook.platform_generic'), 'discord' => 'Discord', 'slack' => 'Slack'];
// The end of a webhook address is its secret: anyone who has it can post to the channel.
$levhMask = static function (string $url): string {
    $parts = parse_url($url);
    if (empty($parts['host'])) {
        return '••••';
    }
    $path = array_values(array_filter(explode('/', $parts['path'] ?? ''), static fn(string $p): bool => $p !== ''));
    $shown = array_slice($path, 0, min(2, max(0, count($path) - 1)));

    return ($parts['scheme'] ?? 'https') . '://' . implode('/', [$parts['host'], ...$shown, '••••']);
};

$levhRows = [];
foreach (LeverageWebhookDispatcher::getAllWebhooks() as $levhHook) {
    $levhName = (string) $levhHook['name'];
    $levhOn = (int) $levhHook['is_active'] === 1;
    $levhToggle = t($levhOn ? 'leverage.webhook.turn_off' : 'leverage.webhook.turn_on');
    $levhCode = (int) $levhHook['last_status_code'];
    if ($levhHook['last_sent_at'] === null) {
        $levhState = '<span class="muted">' . t('leverage.webhook.never_sent') . '</span>';
    } else {
        $levhGood = $levhCode >= 200 && $levhCode < 300;
        $levhState = ui_datetime($levhHook['last_sent_at']) . '<span class="sub ' . ($levhGood ? 'gain' : 'loss') . '">'
            . ($levhCode === 0 ? t('leverage.webhook.no_reply') : t($levhGood ? 'leverage.webhook.delivered' : 'leverage.webhook.not_delivered', ['code' => $levhCode])) . '</span>';
    }
    $levhConfirm = $levhPlain(t('leverage.webhook.delete_confirm', ['name' => $levhName]) . "\n\n" . t('leverage.webhook.delete_tip'));

    $levhRows[] = [
        '<span><span class="strong levh-name">' . ui_e($levhName) . '</span><span class="levh-url">' . ui_e($levhMask((string) $levhHook['url'])) . '</span></span>',
        $levhPlatforms[$levhHook['platform']] ?? ui_e($levhHook['platform']),
        $levhOn ? ui_badge(t('leverage.webhook.on'), 'gain') : ui_badge(t('leverage.webhook.off')),
        $levhState,
        '<span class="levh-acts">'
            . ui_post_button(ui_btn($levhToggle, 'sm', null, ['type' => 'submit', 'aria-label' => $levhPlain($levhToggle) . ': ' . $levhName]), ['action' => 'toggle_webhook', 'webhook_id' => (int) $levhHook['id']])
            . ui_post_button(ui_ibtn('trash', t('leverage.webhook.delete', ['name' => $levhName]), 'quiet danger sm', ['type' => 'submit']), ['action' => 'delete_webhook', 'webhook_id' => (int) $levhHook['id']], $levhConfirm)
            . '</span>',
    ];
}

$levhList = $levhRows
    ? ui_panel(t('leverage.webhook.title'), ui_table([
        [t('leverage.webhook.name')], [t('leverage.webhook.platform')], [t('leverage.webhook.status')], [t('leverage.webhook.last_delivery')], [''],
    ], $levhRows, t('leverage.webhook.title'), ['class' => 'cards dense', 'widths' => [28, 12, 10, 21, 29]]), ['sub' => t('leverage.webhook.sub'), 'pad' => false])
    : ui_panel(t('leverage.webhook.title'), ui_empty('link', t('leverage.webhook.no_webhooks'), t('leverage.webhook.empty_text')));

$levhForm = '<form method="POST" class="stack" id="webhook-form" data-draft>' . ui_hidden(['action' => 'create_webhook'])
    . ui_input(t('leverage.webhook.name'), ['name' => 'webhook_name', 'maxlength' => 100, 'required' => true, 'placeholder' => $levhPlain(t('leverage.webhook.name_placeholder'))],
        t('leverage.webhook.name_hint'), $levhError(['Webhook name' => 'leverage.webhook.error_name']))
    . ui_input(t('leverage.webhook.url'), ['type' => 'url', 'name' => 'webhook_url', 'maxlength' => 500, 'required' => true, 'placeholder' => 'https://…'],
        t('leverage.webhook.url_hint'), $levhError([
            'Invalid URL format' => 'leverage.webhook.error_format', 'Only HTTPS' => 'leverage.webhook.error_https',
            'Private/reserved' => 'leverage.webhook.error_local', 'URL too long' => 'leverage.webhook.error_long',
        ]))
    . ui_select(t('leverage.webhook.platform'), $levhPlatforms, 'generic', ['name' => 'webhook_platform'], t('leverage.webhook.platform_hint'))
    . ui_btn(t('leverage.webhook.add'), 'pri', null, ['type' => 'submit']) . '</form>';

echo '<div class="cols c21">' . $levhList . ui_panel(t('leverage.webhook.new'), $levhForm) . '</div>';
