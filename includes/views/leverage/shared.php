<?php
/**
 * Small formatters shared by history.php and glossary.php (signal history and backtest dialog).
 * Uses from leverage.php: $currencies, $message, $messageType
 */
if (!defined('CYBOKRON_VIEW')) {
    http_response_code(404);
    exit;
}

$levhNames = array_column($currencies, null, 'code');
$levhAsset = static function (string $code) use ($levhNames): string {
    $name = isset($levhNames[$code]) ? localizedCurrencyName($levhNames[$code]) : '';

    return $name !== '' && $name !== $code ? $name . ' (' . $code . ')' : $code;
};
$levhPlain = static fn(string $html): string => html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$levhSigned = static fn(float $value, int $decimals = 2): string => '<span class="num">' . ($value < 0 ? '−' : ($value > 0 ? '+' : '')) . ui_percent($value, $decimals) . '</span>';
$levhEvent = static function (string $type): string {
    $kind = ['buy_signal' => 'info', 'sell_signal' => 'info', 'weak_buy_signal' => 'warn', 'weak_sell_signal' => 'warn', 'trailing_stop_signal' => 'warn'][$type] ?? '';
    $known = in_array($type, ['buy_signal', 'sell_signal', 'weak_buy_signal', 'weak_sell_signal', 'trailing_stop_signal', 'ai_analysis', 'price_update', 'status_change'], true);

    return ui_badge($known ? t('leverage.history.event.' . $type) : ui_e($type), $kind);
};

/* The engines return fixed English messages; each one belongs to a field or to a state of the form. */
$levhFailed = $messageType === 'error';
$levhError = static function (array $map) use ($levhFailed, $message): string {
    if ($levhFailed) {
        foreach ($map as $start => $key) {
            if (str_starts_with($message, $start)) {
                return t($key);
            }
        }
    }

    return '';
};
