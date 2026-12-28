<?php
/**
 * LeverageEngine.php — AI-powered leverage rule engine
 * Cybokron Exchange Rate & Portfolio Tracking
 *
 * Checks leverage rules against current rates, triggers AI analysis
 * via OpenRouter (Gemini), and dispatches email notifications via SendGrid.
 */

class LeverageEngine
{
    // ─── Cron entry point ───────────────────────────────────────────────────

    /**
     * Run the full leverage check cycle (called from cron).
     *
     * @return array{checked:int, triggered:int, sent:int, errors:string[]}
     */
    public static function run(): array
    {
        $rules = self::getActiveRules();
        $result = ['checked' => count($rules), 'triggered' => 0, 'sent' => 0, 'errors' => []];

        foreach ($rules as $rule) {
            try {
                $outcome = self::checkRule($rule);
                if ($outcome === null) {
                    continue;
                }
                $result['triggered']++;
                if ($outcome['notification_sent']) {
                    $result['sent']++;
                }
            } catch (Throwable $e) {
                $result['errors'][] = "Rule #{$rule['id']}: {$e->getMessage()}";
                cybokron_log("Leverage rule #{$rule['id']} failed: {$e->getMessage()}", 'ERROR');
            }
        }

        return $result;
    }

    // ─── Rule checking ──────────────────────────────────────────────────────

    /**
     * Check a single rule against current price.
     *
     * @return array|null Outcome if triggered, null otherwise
     */
    private static function checkRule(array $rule): ?array
    {
        $ruleId = (int) $rule['id'];
        $currencyCode = strtoupper(trim($rule['currency_code']));
        $referencePrice = (float) $rule['reference_price'];

        if ($referencePrice <= 0) {
            return null;
        }

        // Get current price
        $currentRate = self::getCurrentRate($currencyCode);
        if ($currentRate === null) {
            self::updateLastChecked($ruleId);
            return null;
        }

        $currentPrice = (float) $currentRate['sell_rate'];
        if ($currentPrice <= 0) {
            self::updateLastChecked($ruleId);
            return null;
        }

        $changePercent = (($currentPrice - $referencePrice) / $referencePrice) * 100;
        $buyThreshold = (float) $rule['buy_threshold'];
        $sellThreshold = (float) $rule['sell_threshold'];

        // ── Trailing stop check (before threshold check) ────────────────────
        if ((int) ($rule['trailing_stop_enabled'] ?? 0) === 1) {
            $trailingStopPct = (float) ($rule['trailing_stop_pct'] ?? 5.0);
            $trailingStopType = $rule['trailing_stop_type'] ?? 'auto';

            if ($trailingStopType === 'auto') {
                $peakPrice = (float) ($rule['peak_price'] ?? $referencePrice);

                // Update peak if current price exceeds it
                if ($currentPrice > $peakPrice) {
                    Database::update('leverage_rules', [
                        'peak_price' => $currentPrice,
                    ], 'id = ?', [$ruleId]);
                    $peakPrice = $currentPrice;
                }

                // Calculate drop from peak
                if ($peakPrice > 0) {
                    $dropFromPeak = (($peakPrice - $currentPrice) / $peakPrice) * 100;
                    if ($dropFromPeak >= $trailingStopPct) {
                        self::updateLastChecked($ruleId);
                        self::handleTrailingStopSignal($rule, $changePercent, $currentPrice);
                        return [
                            'direction' => 'sell',
                            'change_percent' => $changePercent,
                            'ai_recommendation' => null,
                            'notification_sent' => true,
                        ];
                    }
                }
            } elseif ($trailingStopType === 'threshold') {
                // Calculate drop from reference price
                if ($referencePrice > 0) {
                    $dropFromReference = (($referencePrice - $currentPrice) / $referencePrice) * 100;
                    if ($dropFromReference >= $trailingStopPct) {
                        self::updateLastChecked($ruleId);
                        self::handleTrailingStopSignal($rule, $changePercent, $currentPrice);
                        return [
                            'direction' => 'sell',
                            'change_percent' => $changePercent,
                            'ai_recommendation' => null,
                            'notification_sent' => true,
                        ];
                    }
                }
            }
        }

        // ── Weak threshold check (before strong threshold) ──────────────────
        $buyThresholdWeak = isset($rule['buy_threshold_weak']) && $rule['buy_threshold_weak'] !== null
            ? (float) $rule['buy_threshold_weak'] : null;
        $sellThresholdWeak = isset($rule['sell_threshold_weak']) && $rule['sell_threshold_weak'] !== null
            ? (float) $rule['sell_threshold_weak'] : null;

        if ($buyThresholdWeak !== null && $changePercent <= $buyThresholdWeak && $changePercent > $buyThreshold) {
            self::updateLastChecked($ruleId);
            if (self::isWeakSignalCoolingDown($ruleId, 'weak_buy_signal')) {
                return null;
            }
            self::handleWeakSignal($rule, 'buy', $changePercent, $currentPrice, 'weak_buy_signal');
            return [
                'direction' => 'buy',
                'change_percent' => $changePercent,
                'ai_recommendation' => null,
                'notification_sent' => true,
            ];
        }

        if ($sellThresholdWeak !== null && $changePercent >= $sellThresholdWeak && $changePercent < $sellThreshold) {
            self::updateLastChecked($ruleId);
            if (self::isWeakSignalCoolingDown($ruleId, 'weak_sell_signal')) {
                return null;
            }
            self::handleWeakSignal($rule, 'sell', $changePercent, $currentPrice, 'weak_sell_signal');
            return [
                'direction' => 'sell',
                'change_percent' => $changePercent,
                'ai_recommendation' => null,
                'notification_sent' => true,
            ];
        }

        // ── Strong threshold check ──────────────────────────────────────────
        // Determine signal direction
        $direction = null;
        if ($changePercent <= $buyThreshold) {
            $direction = 'buy';
        } elseif ($changePercent >= $sellThreshold) {
            $direction = 'sell';
        }

        self::updateLastChecked($ruleId);

        if ($direction === null) {
            return null;
        }

        // Cooldown check
        $cooldownMinutes = self::resolveIntSetting('leverage_cooldown_minutes', 'LEVERAGE_COOLDOWN_MINUTES', 60);
        $lastTriggered = $rule['last_triggered_at'] ?? null;
        if ($lastTriggered !== null && $lastTriggered !== '') {
            $lastTime = strtotime($lastTriggered);
            if ($lastTime !== false && (time() - $lastTime) < ($cooldownMinutes * 60)) {
                return null;
            }
        }

        // Direction check: don't re-trigger same direction unless price returned to reference
        $lastDirection = $rule['last_trigger_direction'] ?? null;
        if ($lastDirection === $direction) {
            return null;
        }

        // ── Signal triggered ────────────────────────────────────────────────

        $eventType = $direction === 'buy' ? 'buy_signal' : 'sell_signal';
        $aiResult = null;

        // AI pre-analysis
        if ((int) ($rule['ai_enabled'] ?? 1) === 1 && self::isAiEnabled()) {
            try {
                $aiResult = self::requestAiAnalysis($rule, $currentRate, $changePercent, $direction);
            } catch (Throwable $e) {
                cybokron_log("Leverage AI analysis failed for rule #{$ruleId}: {$e->getMessage()}", 'ERROR');
            }
        }

        // Save history
        $historyData = [
            'rule_id' => $ruleId,
            'event_type' => $eventType,
            'price_at_event' => $currentPrice,
            'reference_price_at_event' => $referencePrice,
            'change_percent' => round($changePercent, 2),
            'ai_response' => $aiResult !== null ? json_encode($aiResult, JSON_UNESCAPED_UNICODE) : null,
            'ai_recommendation' => $aiResult['recommendation'] ?? null,
            'notification_sent' => 0,
            'notification_channel' => null,
            'notes' => null,
        ];

        $historyId = Database::insert('leverage_history', $historyData);

        // Multi-channel dispatch
        $channels = self::dispatchAllChannels($rule, $direction, $changePercent, $aiResult, $eventType);
        if ($channels !== '') {
            Database::update('leverage_history', [
                'notification_sent' => 1,
                'notification_channel' => $channels,
            ], 'id = ?', [$historyId]);
        }

        // Update rule trigger state + auto-reset reference for next cycle
        Database::update('leverage_rules', [
            'last_triggered_at' => date('Y-m-d H:i:s'),
            'last_trigger_direction' => $direction,
            'reference_price' => $currentPrice,
            'peak_price' => $currentPrice,
        ], 'id = ?', [$ruleId]);

        cybokron_log("Leverage rule #{$ruleId} triggered: {$direction} signal, change={$changePercent}%, reference reset " . number_format($referencePrice, 2) . " → " . number_format($currentPrice, 2));

        return [
            'direction' => $direction,
            'change_percent' => $changePercent,
            'ai_recommendation' => $aiResult['recommendation'] ?? null,
            'notification_sent' => $channels !== '',
        ];
    }

    // ─── AI Analysis ────────────────────────────────────────────────────────

    /**
     * Request AI pre-analysis via OpenRouter.
     */
    private static function requestAiAnalysis(array $rule, array $currentRate, float $changePercent, string $direction): ?array
    {
        $model = self::resolveModel();
        $apiKey = self::resolveOpenRouterApiKey();
        if ($apiKey === '' || $model === '') {
            return null;
        }

        $apiUrl = defined('OPENROUTER_API_URL')
            ? (string) OPENROUTER_API_URL
            : 'https://openrouter.ai/api/v1/chat/completions';

        $timeout = self::resolveIntSetting('leverage_ai_timeout', 'LEVERAGE_AI_TIMEOUT_SECONDS', 30);
        $maxTokens = defined('LEVERAGE_AI_MAX_TOKENS') ? max(100, (int) LEVERAGE_AI_MAX_TOKENS) : 800;

        // Build prompt
        $prompt = self::buildAiPrompt($rule, $currentRate, $changePercent, $direction);

        $messages = [
            [
                'role' => 'system',
                'content' => 'You are a precious metals and forex investment analyst. Respond with JSON only, no markdown.',
            ],
            [
                'role' => 'user',
                'content' => $prompt,
            ],
        ];

        $payload = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => 0.1,
            'max_tokens' => $maxTokens,
        ];

        $headers = [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ];
        if (defined('APP_URL')) {
            $headers[] = 'HTTP-Referer: ' . APP_URL;
        }
        if (defined('APP_NAME')) {
            $headers[] = 'X-Title: ' . APP_NAME;
        }

        // Validate host
        $allowedHosts = (defined('OPENROUTER_ALLOWED_HOSTS') && is_array(OPENROUTER_ALLOWED_HOSTS))
            ? OPENROUTER_ALLOWED_HOSTS
            : ['openrouter.ai'];
        $host = strtolower(trim((string) (parse_url($apiUrl, PHP_URL_HOST) ?? '')));
        $hostAllowed = false;
        foreach ($allowedHosts as $ah) {
            if (strtolower(trim($ah)) === $host) {
                $hostAllowed = true;
                break;
            }
        }
        if (!$hostAllowed) {
            throw new RuntimeException("Blocked host '{$host}' for OpenRouter API");
        }

        $ch = curl_init($apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if (defined('CURLPROTO_HTTPS')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
        }

        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $raw === '') {
            throw new RuntimeException('OpenRouter request failed: ' . $curlError);
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new RuntimeException('OpenRouter HTTP error: ' . $httpCode);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('OpenRouter invalid JSON response');
        }

        $content = $decoded['choices'][0]['message']['content'] ?? '';
        if (!is_string($content) || $content === '') {
            return null;
        }

        return self::parseAiResponse($content);
    }

    /**
     * Build the AI analysis prompt.
     */
    private static function buildAiPrompt(array $rule, array $currentRate, float $changePercent, string $direction): string
    {
        $currencyCode = strtoupper(trim($rule['currency_code']));
        $referencePrice = (float) $rule['reference_price'];
        $currentPrice = (float) $currentRate['sell_rate'];
        $threshold = $direction === 'buy' ? $rule['buy_threshold'] : $rule['sell_threshold'];

        $currRow = Database::queryOne(
            'SELECT name_tr, name_en FROM currencies WHERE code = ? AND is_active = 1',
            [$currencyCode]
        );
        $currencyName = $currRow['name_en'] ?? $currencyCode;

        $auAgRatio = self::getGoldSilverRatio();
        $portfolio = self::getPortfolioContext($rule);
        $trend = self::getPriceTrendSummary($currencyCode);
        $strategyContext = self::sanitizeStrategyContext($rule['strategy_context'] ?? '');

        $prompt = "Asset: {$currencyCode} ({$currencyName})\n"
            . "Reference Price: " . number_format($referencePrice, 2) . " TRY\n"
            . "Current Price: " . number_format($currentPrice, 2) . " TRY\n"
            . "Change: " . number_format($changePercent, 2) . "%\n"
            . "Gold/Silver Ratio: {$auAgRatio} (context: >80 = silver undervalued, <60 = consider switching to gold)\n"
            . "Trigger: {$direction} threshold breached ({$threshold}%)\n\n";

        if ($strategyContext !== '') {
            $prompt .= "Strategy Context:\n<user_context>\n{$strategyContext}\n</user_context>\n\n";
        }

        $prompt .= "Portfolio Position:\n"
            . "- Total Amount: {$portfolio['amount']}\n"
            . "- Average Cost: {$portfolio['avg_cost']} TRY\n"
            . "- P/L: {$portfolio['pnl']}%\n\n"
            . "Last 30 days price trend: {$trend}\n\n"
            . "Respond with JSON only:\n"
            . "{\n"
            . "  \"recommendation\": \"strong_buy|buy|hold|sell|strong_sell\",\n"
            . "  \"confidence\": 0-100,\n"
            . "  \"reasoning\": \"brief analysis in Turkish\",\n"
            . "  \"risk_level\": \"low|medium|high\",\n"
            . "  \"suggested_action\": \"suggested action in Turkish\"\n"
            . "}";

        return $prompt;
    }

    /**
     * Parse AI response JSON.
     */
    private static function parseAiResponse(string $content): ?array
    {
        $json = self::extractJsonPayload($content);
        if ($json === null) {
            cybokron_log('Leverage AI: could not extract JSON from response', 'WARNING');
            return null;
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            cybokron_log('Leverage AI: invalid JSON in response', 'WARNING');
            return null;
        }

        $validRecs = ['strong_buy', 'buy', 'hold', 'sell', 'strong_sell'];
        $rec = strtolower(trim($decoded['recommendation'] ?? ''));
        if (!in_array($rec, $validRecs, true)) {
            $rec = 'hold';
        }

        return [
            'recommendation' => $rec,
            'confidence' => max(0, min(100, (int) ($decoded['confidence'] ?? 50))),
            'reasoning' => mb_substr(trim($decoded['reasoning'] ?? ''), 0, 1000, 'UTF-8'),
            'risk_level' => in_array($decoded['risk_level'] ?? '', ['low', 'medium', 'high'], true)
                ? $decoded['risk_level']
                : 'medium',
            'suggested_action' => mb_substr(trim($decoded['suggested_action'] ?? ''), 0, 500, 'UTF-8'),
        ];
    }

    // ─── Trailing stop & weak signal handlers ────────────────────────────────

    /**
     * Handle trailing stop signal — save history, dispatch all channels, reset peak+reference.
     */
    private static function handleTrailingStopSignal(array $rule, float $changePct, float $currentPrice): void
    {
        $ruleId = (int) $rule['id'];
        $eventType = 'trailing_stop_signal';
        $direction = 'sell'; // trailing stop is always a sell signal
        $referencePrice = (float) $rule['reference_price'];

        // Save to leverage_history (NO AI for trailing stop)
        $historyData = [
            'rule_id' => $ruleId,
            'event_type' => $eventType,
            'price_at_event' => $currentPrice,
            'reference_price_at_event' => $referencePrice,
            'change_percent' => round($changePct, 2),
            'ai_response' => null,
            'ai_recommendation' => null,
            'notification_sent' => 0,
            'notification_channel' => null,
            'notes' => 'Trailing stop triggered',
        ];

        $historyId = Database::insert('leverage_history', $historyData);

        // Dispatch to all channels
        $channels = self::dispatchAllChannels($rule, $direction, $changePct, null, $eventType);

        // Update history record with notification_channel
        if ($channels !== '') {
            Database::update('leverage_history', [
                'notification_sent' => 1,
                'notification_channel' => $channels,
            ], 'id = ?', [$historyId]);
        }

        // Reset: peak_price = current_price, reference_price = current_price
        // Update rule: last_triggered_at, last_trigger_direction = 'sell'
        Database::update('leverage_rules', [
            'peak_price' => $currentPrice,
            'reference_price' => $currentPrice,
            'last_triggered_at' => date('Y-m-d H:i:s'),
            'last_trigger_direction' => 'sell',
        ], 'id = ?', [$ruleId]);

        cybokron_log("Leverage rule #{$ruleId} trailing stop triggered: price={$currentPrice}, change={$changePct}%, reference+peak reset");
    }

    /**
     * A weak signal leaves the rule untouched, so its cooldown is read from the history.
     */
    private static function isWeakSignalCoolingDown(int $ruleId, string $eventType): bool
    {
        $minutes = self::resolveIntSetting('leverage_cooldown_minutes', 'LEVERAGE_COOLDOWN_MINUTES', 60);

        return Database::queryOne(
            'SELECT id FROM leverage_history WHERE rule_id = ? AND event_type = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? MINUTE) LIMIT 1',
            [$ruleId, $eventType, $minutes]
        ) !== null;
    }

    /** The threshold that the event crossed, for the email. */
    private static function crossedThreshold(array $rule, string $direction, string $eventType): string
    {
        if ($eventType === 'trailing_stop_signal') {
            return '-' . (float) ($rule['trailing_stop_pct'] ?? 5.0);
        }

        return (string) $rule[$direction . '_threshold' . (str_contains($eventType, 'weak_') ? '_weak' : '')];
    }

    /**
     * Handle weak signal — save history, dispatch all channels, NO reference/direction update.
     */
    private static function handleWeakSignal(array $rule, string $direction, float $changePct, float $currentPrice, string $eventType): void
    {
        $ruleId = (int) $rule['id'];
        $referencePrice = (float) $rule['reference_price'];

        // Save to leverage_history (NO AI for weak signals)
        $historyData = [
            'rule_id' => $ruleId,
            'event_type' => $eventType,
            'price_at_event' => $currentPrice,
            'reference_price_at_event' => $referencePrice,
            'change_percent' => round($changePct, 2),
            'ai_response' => null,
            'ai_recommendation' => null,
            'notification_sent' => 0,
            'notification_channel' => null,
            'notes' => null,
        ];

        $historyId = Database::insert('leverage_history', $historyData);

        // Dispatch to all channels
        $channels = self::dispatchAllChannels($rule, $direction, $changePct, null, $eventType);

        // Update history record with notification_channel
        if ($channels !== '') {
            Database::update('leverage_history', [
                'notification_sent' => 1,
                'notification_channel' => $channels,
            ], 'id = ?', [$historyId]);
        }

        // DO NOT update: reference_price, last_trigger_direction, last_triggered_at
        // Weak signals are informational only
        cybokron_log("Leverage rule #{$ruleId} weak signal: {$eventType}, direction={$direction}, change={$changePct}%");
    }

    /**
     * Dispatch signal to all enabled notification channels.
     *
     * @return string Comma-separated channel list (e.g., "email,telegram,webhook")
     */
    private static function dispatchAllChannels(array $rule, string $direction, float $changePct, ?array $aiResult, string $eventType): string
    {
        $channels = [];

        // 1. Email (SendGridMailer) — existing flow
        try {
            $recipients = SendGridMailer::getNotifyEmails();
            if (!empty($recipients)) {
                $currentRate = [
                    'sell_rate' => $rule['_current_price'] ?? $rule['reference_price'],
                    'buy_rate' => $rule['_current_price'] ?? $rule['reference_price'],
                ];
                // Resolve current rate from DB if not embedded in rule
                $currencyCode = strtoupper(trim($rule['currency_code'] ?? ''));
                if ($currencyCode !== '') {
                    $liveRate = self::getCurrentRate($currencyCode);
                    if ($liveRate !== null) {
                        $currentRate = $liveRate;
                    }
                }
                $emailSent = self::sendSignalEmail($rule, $currentRate, $changePct, $direction, $aiResult, $recipients, $eventType);
                if ($emailSent) {
                    $channels[] = 'email';
                }
            }
        } catch (\Throwable $e) {
            cybokron_log("Email dispatch failed: " . $e->getMessage(), 'ERROR');
        }

        // 2. Telegram (TelegramNotifier)
        if (class_exists('TelegramNotifier')) {
            $pdo = Database::getInstance();
            $telegram = new TelegramNotifier($pdo);
            if ($telegram->isEnabled()) {
                try {
                    $result = $telegram->sendLeverageSignal($rule, $direction, $changePct, $aiResult, $eventType);
                    if ($result['success']) {
                        $channels[] = 'telegram';
                    }
                } catch (\Throwable $e) {
                    cybokron_log("Telegram dispatch failed: " . $e->getMessage(), 'ERROR');
                }
            }
        }

        // 3. Webhooks (LeverageWebhookDispatcher)
        if (class_exists('LeverageWebhookDispatcher')) {
            if (LeverageWebhookDispatcher::isEnabled()) {
                try {
                    $result = LeverageWebhookDispatcher::dispatch($rule, $direction, $changePct, $aiResult, $eventType);
                    if ($result['sent'] > 0) {
                        $channels[] = 'webhook';
                    }
                } catch (\Throwable $e) {
                    cybokron_log("Webhook dispatch failed: " . $e->getMessage(), 'ERROR');
                }
            }
        }

        return implode(',', $channels);
    }

    // ─── Email ──────────────────────────────────────────────────────────────

    /**
     * Send signal email via SendGrid.
     */
    private static function sendSignalEmail(
        array $rule,
        array $currentRate,
        float $changePercent,
        string $direction,
        ?array $aiResult,
        array $recipients,
        string $eventType = 'leverage_signal'
    ): bool {
        $currencyCode = strtoupper(trim($rule['currency_code']));
        $changeStr = ($changePercent >= 0 ? '+' : '') . number_format($changePercent, 1) . '%';

        // Build subject based on event type
        $isWeakSignal = str_contains($eventType, 'weak_');
        $isTrailingStop = $eventType === 'trailing_stop_signal';

        if ($isWeakSignal) {
            $weakLabel = $direction === 'buy' ? t('leverage.email.signal_weak_buy') : t('leverage.email.signal_weak_sell');
            $subject = "[Cybokron] {$weakLabel} — {$currencyCode} ({$changeStr})";
        } elseif ($isTrailingStop) {
            $subject = "[Cybokron] Trailing Stop — {$currencyCode} ({$changeStr})";
        } elseif ($aiResult !== null) {
            $subjectKey = $direction === 'buy' ? 'leverage.email.subject_buy' : 'leverage.email.subject_sell';
            $subject = t($subjectKey, [
                'currency' => $currencyCode,
                'change' => $changeStr,
                'recommendation' => $aiResult['recommendation'],
                'confidence' => $aiResult['confidence'],
            ]);
        } else {
            $signal = $direction === 'buy' ? t('leverage.email.signal_buy') : t('leverage.email.signal_sell');
            $subject = t('leverage.email.subject_no_ai', [
                'signal' => $signal,
                'currency' => $currencyCode,
                'change' => $changeStr,
            ]);
        }

        $referencePrice = (float) $rule['reference_price'];
        $currentPrice = (float) $currentRate['sell_rate'];

        $html = self::buildEmailHtml($rule, $referencePrice, $currentPrice, $changePercent, $direction, $aiResult, $eventType);
        $text = self::buildEmailText($rule, $referencePrice, $currentPrice, $changePercent, $direction, $aiResult, $eventType);

        $result = SendGridMailer::send($recipients, $subject, $html, $text);
        return $result['success'];
    }

    private static function buildEmailHtml(
        array $rule,
        float $referencePrice,
        float $currentPrice,
        float $changePercent,
        string $direction,
        ?array $aiResult,
        string $eventType = 'leverage_signal'
    ): string {
        $currencyCode = strtoupper(trim($rule['currency_code']));
        $isWeakSignal = str_contains($eventType, 'weak_');
        $isTrailingStop = $eventType === 'trailing_stop_signal';

        if ($isWeakSignal) {
            $signalLabel = $direction === 'buy'
                ? t('leverage.email.signal_weak_buy')
                : t('leverage.email.signal_weak_sell');
        } elseif ($isTrailingStop) {
            $signalLabel = 'Trailing Stop';
        } else {
            $signalLabel = $direction === 'buy' ? t('leverage.email.signal_buy') : t('leverage.email.signal_sell');
        }
        $signalColor = $direction === 'buy' ? '#e74c3c' : '#27ae60';
        $changeStr = ($changePercent >= 0 ? '+' : '') . number_format($changePercent, 2) . '%';
        $threshold = self::crossedThreshold($rule, $direction, $eventType);
        $portfolio = self::getPortfolioContext($rule);
        $e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $td = '<td style="padding:8px;border:1px solid #ddd">';
        $th = '<td style="padding:8px;border:1px solid #ddd;font-weight:bold">';

        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>';
        $html .= '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px">';
        $html .= '<h2 style="color:' . $signalColor . '">' . $e(t('leverage.email.signal_label', ['signal' => $signalLabel, 'currency' => $currencyCode])) . '</h2>';

        $html .= '<table style="width:100%;border-collapse:collapse;margin:16px 0">';
        $html .= "<tr>{$th}" . $e(t('leverage.email.reference')) . "</td>{$td}₺" . number_format($referencePrice, 2, ',', '.') . '</td></tr>';
        $html .= "<tr>{$th}" . $e(t('leverage.email.current')) . "</td>{$td}₺" . number_format($currentPrice, 2, ',', '.') . '</td></tr>';
        $html .= "<tr>{$th}" . $e(t('leverage.email.change')) . "</td><td style=\"padding:8px;border:1px solid #ddd;color:{$signalColor}\">" . $changeStr . '</td></tr>';
        $html .= "<tr>{$th}" . $e(t('leverage.email.threshold')) . "</td>{$td}" . $e(t('leverage.email.threshold_breached', ['threshold' => $threshold])) . '</td></tr>';
        $html .= '</table>';

        if ($aiResult !== null) {
            $recLabel = self::getRecommendationLabel($aiResult['recommendation']);
            $html .= '<h3>' . $e(t('leverage.email.ai_title')) . '</h3>';
            $html .= '<table style="width:100%;border-collapse:collapse;margin:16px 0">';
            $html .= "<tr>{$th}" . $e(t('leverage.email.recommendation')) . "</td>{$td}" . $e($recLabel) . '</td></tr>';
            $html .= "<tr>{$th}" . $e(t('leverage.email.confidence')) . "</td>{$td}%" . $aiResult['confidence'] . '</td></tr>';
            $html .= "<tr>{$th}" . $e(t('leverage.email.risk')) . "</td>{$td}" . ucfirst($aiResult['risk_level']) . '</td></tr>';
            $html .= '</table>';
            if (!empty($aiResult['reasoning'])) {
                $html .= '<p style="background:#f8f9fa;padding:12px;border-radius:6px;font-style:italic">' . nl2br($e($aiResult['reasoning'])) . '</p>';
            }
            if (!empty($aiResult['suggested_action'])) {
                $html .= '<p><strong>' . $e(t('leverage.email.suggested_action')) . ':</strong> ' . $e($aiResult['suggested_action']) . '</p>';
            }
        }

        if ($portfolio['amount'] !== 'N/A') {
            $html .= '<h3>' . $e(t('leverage.email.portfolio_title')) . '</h3>';
            $html .= '<table style="width:100%;border-collapse:collapse;margin:16px 0">';
            $html .= "<tr>{$th}" . $e(t('leverage.email.amount')) . "</td>{$td}" . $portfolio['amount'] . '</td></tr>';
            $html .= "<tr>{$th}" . $e(t('leverage.email.avg_cost')) . "</td>{$td}₺" . $portfolio['avg_cost'] . '</td></tr>';
            $html .= "<tr>{$th}" . $e(t('leverage.email.total_cost')) . "</td>{$td}₺" . $portfolio['total_cost'] . '</td></tr>';
            $html .= "<tr>{$th}" . $e(t('leverage.email.current_value')) . "</td>{$td}₺" . $portfolio['current_value'] . '</td></tr>';
            $pnlColor = str_starts_with($portfolio['pnl_amount'], '+') ? '#27ae60' : '#e74c3c';
            $html .= "<tr>{$th}" . $e(t('leverage.email.pnl')) . "</td><td style=\"padding:8px;border:1px solid #ddd;color:{$pnlColor}\">₺" . $portfolio['pnl_amount'] . ' (' . $portfolio['pnl'] . '%)</td></tr>';
            $html .= "<tr>{$th}" . $e(t('leverage.email.position_count')) . "</td>{$td}" . $portfolio['position_count'] . '</td></tr>';
            $html .= '</table>';
        }

        $html .= '<p style="background:#fff3cd;padding:10px;border-radius:4px;border:1px solid #ffc107;font-size:13px;color:#856404">';
        $html .= $e(($isWeakSignal ? t('leverage.email.reference_kept') : t('leverage.email.reference_reset', ['price' => '₺' . number_format($currentPrice, 2, ',', '.')])));
        $html .= '</p>';

        $html .= '<hr style="margin:20px 0;border:none;border-top:1px solid #ddd">';
        $html .= '<p style="color:#666;font-size:12px">' . $e(t('leverage.email.rule')) . ': ' . $e($rule['name']) . '<br>';
        $html .= $e(t('leverage.email.date')) . ': ' . date('d.m.Y H:i') . '<br>';
        $appUrl = defined('APP_URL') ? APP_URL : '';
        if ($appUrl !== '') {
            $html .= '<a href="' . $e($appUrl) . '/leverage.php">' . $e(t('leverage.email.panel_link')) . '</a>';
        }
        $html .= '</p></div></body></html>';

        return $html;
    }

    private static function buildEmailText(
        array $rule,
        float $referencePrice,
        float $currentPrice,
        float $changePercent,
        string $direction,
        ?array $aiResult,
        string $eventType = 'leverage_signal'
    ): string {
        $currencyCode = strtoupper(trim($rule['currency_code']));
        $isWeakSignal = str_contains($eventType, 'weak_');
        $isTrailingStop = $eventType === 'trailing_stop_signal';

        if ($isWeakSignal) {
            $signalLabel = $direction === 'buy'
                ? t('leverage.email.signal_weak_buy')
                : t('leverage.email.signal_weak_sell');
        } elseif ($isTrailingStop) {
            $signalLabel = 'Trailing Stop';
        } else {
            $signalLabel = $direction === 'buy' ? t('leverage.email.signal_buy') : t('leverage.email.signal_sell');
        }
        $changeStr = ($changePercent >= 0 ? '+' : '') . number_format($changePercent, 2) . '%';
        $threshold = self::crossedThreshold($rule, $direction, $eventType);

        $text = t('leverage.email.signal_label', ['signal' => $signalLabel, 'currency' => $currencyCode]) . "\n\n";
        $text .= t('leverage.email.reference') . ": TL " . number_format($referencePrice, 2) . "\n";
        $text .= t('leverage.email.current') . ": TL " . number_format($currentPrice, 2) . "\n";
        $text .= t('leverage.email.change') . ": {$changeStr}\n";
        $text .= t('leverage.email.threshold') . ": " . t('leverage.email.threshold_breached', ['threshold' => $threshold]) . "\n\n";

        if ($aiResult !== null) {
            $recLabel = self::getRecommendationLabel($aiResult['recommendation']);
            $text .= t('leverage.email.ai_title') . ":\n";
            $text .= t('leverage.email.recommendation') . ": {$recLabel}\n";
            $text .= t('leverage.email.confidence') . ": %{$aiResult['confidence']}\n";
            $text .= t('leverage.email.risk') . ": " . ucfirst($aiResult['risk_level']) . "\n";
            if (!empty($aiResult['reasoning'])) {
                $text .= "\n{$aiResult['reasoning']}\n";
            }
            if (!empty($aiResult['suggested_action'])) {
                $text .= "\n" . t('leverage.email.suggested_action') . ": {$aiResult['suggested_action']}\n";
            }
        }

        $portfolio = self::getPortfolioContext($rule);
        if ($portfolio['amount'] !== 'N/A') {
            $text .= "\n" . t('leverage.email.portfolio_title') . ":\n";
            $text .= t('leverage.email.amount') . ": {$portfolio['amount']}\n";
            $text .= t('leverage.email.avg_cost') . ": TL {$portfolio['avg_cost']}\n";
            $text .= t('leverage.email.total_cost') . ": TL {$portfolio['total_cost']}\n";
            $text .= t('leverage.email.current_value') . ": TL {$portfolio['current_value']}\n";
            $text .= t('leverage.email.pnl') . ": TL {$portfolio['pnl_amount']} ({$portfolio['pnl']}%)\n";
            $text .= t('leverage.email.position_count') . ": {$portfolio['position_count']}\n";
        }

        $text .= "\n" . ($isWeakSignal ? t('leverage.email.reference_kept') : t('leverage.email.reference_reset', ['price' => 'TL ' . number_format($currentPrice, 2)])) . "\n";

        $text .= "\n---\n";
        $text .= t('leverage.email.rule') . ": {$rule['name']}\n";
        $text .= t('leverage.email.date') . ": " . date('d.m.Y H:i') . "\n";

        return $text;
    }

    // ─── Data helpers ───────────────────────────────────────────────────────

    /**
     * Get current sell rate for a currency (best bank rate).
     */
    private static function getCurrentRate(string $currencyCode): ?array
    {
        $row = Database::queryOne(
            'SELECT r.buy_rate, r.sell_rate, r.change_percent, r.scraped_at, b.slug AS bank_slug
             FROM rates r
             JOIN currencies c ON c.id = r.currency_id
             JOIN banks b ON b.id = r.bank_id
             WHERE c.code = ? AND b.is_active = 1 AND c.is_active = 1
             ORDER BY r.sell_rate DESC
             LIMIT 1',
            [$currencyCode]
        );
        return $row ?: null;
    }

    /**
     * Get portfolio context for a rule (amount, avg cost, P/L).
     */
    private static function getPortfolioContext(array $rule): array
    {
        $default = ['amount' => 'N/A', 'avg_cost' => 'N/A', 'pnl' => 'N/A',
                     'total_cost' => 'N/A', 'current_value' => 'N/A', 'pnl_amount' => 'N/A', 'position_count' => 'N/A'];
        $currencyCode = strtoupper(trim($rule['currency_code']));
        $sourceType = $rule['source_type'] ?? 'currency';
        $sourceId = isset($rule['source_id']) ? (int) $rule['source_id'] : null;

        $baseSql = 'SELECT SUM(p.amount) AS total_amount,
                           SUM(p.amount * p.buy_rate) AS total_cost,
                           COUNT(*) AS position_count
                    FROM portfolio p
                    JOIN currencies c ON c.id = p.currency_id
                    WHERE c.code = ? AND p.deleted_at IS NULL';
        $params = [$currencyCode];

        if ($sourceType === 'group' && $sourceId !== null) {
            $baseSql .= ' AND p.group_id = ?';
            $params[] = $sourceId;
        } elseif ($sourceType === 'tag' && $sourceId !== null) {
            $baseSql .= ' AND p.id IN (SELECT portfolio_id FROM portfolio_tag_items WHERE tag_id = ?)';
            $params[] = $sourceId;
        }

        $row = Database::queryOne($baseSql, $params);
        if (!$row || $row['total_amount'] === null || (float) $row['total_amount'] <= 0) {
            return $default;
        }

        $amount = (float) $row['total_amount'];
        $totalCost = (float) $row['total_cost'];
        $avgCost = $amount > 0 ? $totalCost / $amount : 0;
        $positionCount = (int) $row['position_count'];

        $currentRate = self::getCurrentRate($currencyCode);
        $pnl = 'N/A';
        $currentValue = 'N/A';
        $pnlAmount = 'N/A';
        if ($currentRate !== null && $avgCost > 0) {
            $currentPrice = (float) $currentRate['sell_rate'];
            $currentValueNum = $amount * $currentPrice;
            $pnlAmountNum = $currentValueNum - $totalCost;
            $pnl = number_format((($currentPrice - $avgCost) / $avgCost) * 100, 2);
            $currentValue = number_format($currentValueNum, 2, ',', '.');
            $pnlAmount = ($pnlAmountNum >= 0 ? '+' : '') . number_format($pnlAmountNum, 2, ',', '.');
        }

        return [
            'amount' => number_format($amount, 4),
            'avg_cost' => number_format($avgCost, 2),
            'pnl' => $pnl,
            'total_cost' => number_format($totalCost, 2, ',', '.'),
            'current_value' => $currentValue,
            'pnl_amount' => $pnlAmount,
            'position_count' => (string) $positionCount,
        ];
    }

    /**
     * Calculate Gold/Silver ratio from current rates.
     */
    private static function getGoldSilverRatio(): string
    {
        $xauRate = Database::queryOne(
            'SELECT r.sell_rate FROM rates r
             JOIN currencies c ON c.id = r.currency_id
             JOIN banks b ON b.id = r.bank_id
             WHERE c.code = ? AND b.is_active = 1 AND c.is_active = 1
             ORDER BY r.sell_rate DESC LIMIT 1',
            ['XAU']
        );
        $xagRate = Database::queryOne(
            'SELECT r.sell_rate FROM rates r
             JOIN currencies c ON c.id = r.currency_id
             JOIN banks b ON b.id = r.bank_id
             WHERE c.code = ? AND b.is_active = 1 AND c.is_active = 1
             ORDER BY r.sell_rate DESC LIMIT 1',
            ['XAG']
        );

        if (!$xauRate || !$xagRate || (float) $xagRate['sell_rate'] <= 0) {
            return 'N/A';
        }

        $ratio = (float) $xauRate['sell_rate'] / (float) $xagRate['sell_rate'];
        return number_format($ratio, 1) . ':1';
    }

    /**
     * Get 30-day price trend summary.
     */
    private static function getPriceTrendSummary(string $currencyCode): string
    {
        $rows = Database::query(
            'SELECT rh.sell_rate, rh.scraped_at
             FROM rate_history rh
             JOIN currencies c ON c.id = rh.currency_id
             WHERE c.code = ? AND rh.scraped_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
             ORDER BY rh.scraped_at ASC',
            [$currencyCode]
        );

        if (empty($rows)) {
            return 'No data available';
        }

        $prices = array_map(fn($r) => (float) $r['sell_rate'], $rows);
        $min = min($prices);
        $max = max($prices);
        $avg = array_sum($prices) / count($prices);

        $count = count($prices);
        $weekSize = max(1, (int) ($count / 4));
        $firstWeek = array_slice($prices, 0, $weekSize);
        $lastWeek = array_slice($prices, -$weekSize);
        $firstAvg = array_sum($firstWeek) / count($firstWeek);
        $lastAvg = array_sum($lastWeek) / count($lastWeek);

        if ($firstAvg > 0) {
            $trendPct = (($lastAvg - $firstAvg) / $firstAvg) * 100;
            if ($trendPct > 3) {
                $trendDir = 'upward';
            } elseif ($trendPct < -3) {
                $trendDir = 'downward';
            } else {
                $trendDir = 'sideways';
            }
            $trendStr = $trendDir . ' (' . ($trendPct >= 0 ? '+' : '') . number_format($trendPct, 1) . '%)';
        } else {
            $trendStr = 'insufficient data';
        }

        return "Min: " . number_format($min, 2) . " TRY, Max: " . number_format($max, 2)
            . " TRY, Avg: " . number_format($avg, 2) . " TRY, Trend: " . $trendStr
            . " (" . count($rows) . " data points)";
    }

    // ─── CRUD ───────────────────────────────────────────────────────────────

    /**
     * Create a new leverage rule.
     *
     * @return int Inserted rule ID
     */
    public static function create(array $data): int
    {
        $name = trim(mb_substr($data['name'] ?? '', 0, 100, 'UTF-8'));
        $sourceType = $data['source_type'] ?? 'currency';
        $sourceId = isset($data['source_id']) && $data['source_id'] !== '' ? (int) $data['source_id'] : null;
        $currencyCode = strtoupper(trim($data['currency_code'] ?? ''));
        $buyThreshold = (float) ($data['buy_threshold'] ?? -15.00);
        $sellThreshold = (float) ($data['sell_threshold'] ?? 30.00);
        $referencePrice = (float) ($data['reference_price'] ?? 0);
        $aiEnabled = !empty($data['ai_enabled']) ? 1 : 0;
        $strategyContext = self::sanitizeStrategyContext($data['strategy_context'] ?? '');

        // New fields: trailing stop & weak thresholds
        $trailingStopEnabled = isset($data['trailing_stop_enabled']) ? (int) (bool) $data['trailing_stop_enabled'] : 0;
        $trailingStopType = in_array($data['trailing_stop_type'] ?? 'auto', ['auto', 'threshold'], true)
            ? ($data['trailing_stop_type'] ?? 'auto') : 'auto';
        $trailingStopPct = isset($data['trailing_stop_pct']) && $data['trailing_stop_pct'] !== ''
            ? (float) $data['trailing_stop_pct'] : null;
        $buyThresholdWeak = isset($data['buy_threshold_weak']) && $data['buy_threshold_weak'] !== ''
            ? (float) $data['buy_threshold_weak'] : null;
        $sellThresholdWeak = isset($data['sell_threshold_weak']) && $data['sell_threshold_weak'] !== ''
            ? (float) $data['sell_threshold_weak'] : null;

        if ($name === '') {
            throw new InvalidArgumentException(t('leverage.form.error.name'));
        }
        if ($currencyCode === '') {
            throw new InvalidArgumentException(t('leverage.form.error.currency'));
        }
        if ($referencePrice <= 0) {
            throw new InvalidArgumentException(t('leverage.form.error.reference_price'));
        }

        if (!in_array($sourceType, ['group', 'tag', 'currency'], true)) {
            $sourceType = 'currency';
        }
        if ($sourceType === 'currency') {
            $sourceId = null;
        } elseif ($sourceType === 'group' && $sourceId !== null) {
            $exists = Database::queryOne('SELECT id FROM portfolio_groups WHERE id = ?', [$sourceId]);
            if (!$exists) {
                throw new InvalidArgumentException(t('leverage.form.error.source'));
            }
        } elseif ($sourceType === 'tag' && $sourceId !== null) {
            $exists = Database::queryOne('SELECT id FROM portfolio_tags WHERE id = ?', [$sourceId]);
            if (!$exists) {
                throw new InvalidArgumentException(t('leverage.form.error.source'));
            }
        }

        $insertData = [
            'name' => $name,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'currency_code' => $currencyCode,
            'buy_threshold' => $buyThreshold,
            'sell_threshold' => $sellThreshold,
            'reference_price' => $referencePrice,
            'ai_enabled' => $aiEnabled,
            'strategy_context' => $strategyContext !== '' ? $strategyContext : null,
            'trailing_stop_enabled' => $trailingStopEnabled,
            'trailing_stop_type' => $trailingStopType,
            'trailing_stop_pct' => $trailingStopPct,
            'buy_threshold_weak' => $buyThresholdWeak,
            'sell_threshold_weak' => $sellThresholdWeak,
            'status' => 'active',
        ];

        // If trailing stop enabled and type is 'auto', set peak_price = reference_price
        if ($trailingStopEnabled && $trailingStopType === 'auto') {
            $insertData['peak_price'] = $referencePrice;
        }

        return Database::insert('leverage_rules', $insertData);
    }

    /**
     * Update an existing rule.
     */
    public static function update(int $id, array $data): void
    {
        $rule = Database::queryOne('SELECT id FROM leverage_rules WHERE id = ?', [$id]);
        if (!$rule) {
            throw new InvalidArgumentException('Rule not found');
        }

        $update = [];

        if (isset($data['name'])) {
            $update['name'] = trim(mb_substr($data['name'], 0, 100, 'UTF-8'));
        }
        if (isset($data['buy_threshold'])) {
            $update['buy_threshold'] = (float) $data['buy_threshold'];
        }
        if (isset($data['sell_threshold'])) {
            $update['sell_threshold'] = (float) $data['sell_threshold'];
        }
        if (isset($data['reference_price']) && (float) $data['reference_price'] > 0) {
            $update['reference_price'] = (float) $data['reference_price'];
        }
        if (array_key_exists('ai_enabled', $data)) {
            $update['ai_enabled'] = $data['ai_enabled'] ? 1 : 0;
        }
        if (array_key_exists('strategy_context', $data)) {
            $ctx = self::sanitizeStrategyContext($data['strategy_context'] ?? '');
            $update['strategy_context'] = $ctx !== '' ? $ctx : null;
        }

        // Trailing stop fields
        if (array_key_exists('trailing_stop_enabled', $data)) {
            $update['trailing_stop_enabled'] = (int) (bool) $data['trailing_stop_enabled'];
        }
        if (isset($data['trailing_stop_type'])) {
            $update['trailing_stop_type'] = in_array($data['trailing_stop_type'], ['auto', 'threshold'], true)
                ? $data['trailing_stop_type'] : 'auto';
        }
        if (array_key_exists('trailing_stop_pct', $data)) {
            $update['trailing_stop_pct'] = ($data['trailing_stop_pct'] !== null && $data['trailing_stop_pct'] !== '')
                ? (float) $data['trailing_stop_pct'] : null;
        }

        // Weak threshold fields
        if (array_key_exists('buy_threshold_weak', $data)) {
            $update['buy_threshold_weak'] = ($data['buy_threshold_weak'] !== null && $data['buy_threshold_weak'] !== '')
                ? (float) $data['buy_threshold_weak'] : null;
        }
        if (array_key_exists('sell_threshold_weak', $data)) {
            $update['sell_threshold_weak'] = ($data['sell_threshold_weak'] !== null && $data['sell_threshold_weak'] !== '')
                ? (float) $data['sell_threshold_weak'] : null;
        }

        // If trailing stop enabled and type is auto, ensure peak_price is set
        if (isset($update['trailing_stop_enabled']) && $update['trailing_stop_enabled'] === 1) {
            $tsType = $update['trailing_stop_type'] ?? ($data['trailing_stop_type'] ?? 'auto');
            if ($tsType === 'auto') {
                $currentRule = Database::queryOne('SELECT reference_price, peak_price, trailing_stop_enabled, trailing_stop_type FROM leverage_rules WHERE id = ?', [$id]);
                if ($currentRule) {
                    $oldReference = (float) $currentRule['reference_price'];
                    $newReference = $update['reference_price'] ?? $oldReference;
                    $wasTracking = (int) $currentRule['trailing_stop_enabled'] === 1 && $currentRule['trailing_stop_type'] === 'auto';
                    // The peak starts over when tracking starts or the reference moves
                    if (!$wasTracking || (float) ($currentRule['peak_price'] ?? 0) <= 0 || abs($newReference - $oldReference) > 0.000001) {
                        $update['peak_price'] = $newReference;
                    }
                }
            }
        }

        if (!empty($update)) {
            Database::update('leverage_rules', $update, 'id = ?', [$id]);
        }
    }

    public static function delete(int $id): void
    {
        Database::execute('DELETE FROM leverage_rules WHERE id = ?', [$id]);
    }

    public static function pause(int $id): void
    {
        Database::update('leverage_rules', ['status' => 'paused'], 'id = ?', [$id]);
    }

    public static function resume(int $id): void
    {
        Database::update('leverage_rules', ['status' => 'active'], 'id = ?', [$id]);
    }

    public static function complete(int $id): void
    {
        Database::update('leverage_rules', ['status' => 'completed'], 'id = ?', [$id]);
    }

    /**
     * Update reference price to current market price.
     */
    public static function updateReference(int $id): void
    {
        $rule = Database::queryOne('SELECT currency_code FROM leverage_rules WHERE id = ?', [$id]);
        if (!$rule) {
            throw new InvalidArgumentException('Rule not found');
        }

        $currentRate = self::getCurrentRate(strtoupper(trim($rule['currency_code'])));
        if ($currentRate === null) {
            throw new RuntimeException('No current rate available');
        }

        Database::update('leverage_rules', [
            'reference_price' => (float) $currentRate['sell_rate'],
            'peak_price' => (float) $currentRate['sell_rate'], // an old peak would fire the trailing stop at once
            'last_trigger_direction' => null,
        ], 'id = ?', [$id]);
    }

    // ─── Query helpers ──────────────────────────────────────────────────────

    public static function getActiveRules(): array
    {
        return Database::query(
            'SELECT * FROM leverage_rules WHERE status = ? ORDER BY created_at ASC',
            ['active']
        );
    }

    public static function getAllRules(): array
    {
        return Database::query(
            'SELECT * FROM leverage_rules ORDER BY FIELD(status, "active", "paused", "completed"), created_at DESC'
        );
    }

    public static function getRule(int $id): ?array
    {
        return Database::queryOne('SELECT * FROM leverage_rules WHERE id = ?', [$id]) ?: null;
    }

    public static function getHistory(int $limit = 50, ?int $ruleId = null): array
    {
        $sql = 'SELECT h.*, r.name AS rule_name, r.currency_code
                FROM leverage_history h
                JOIN leverage_rules r ON r.id = h.rule_id';
        $params = [];

        if ($ruleId !== null) {
            $sql .= ' WHERE h.rule_id = ?';
            $params[] = $ruleId;
        }

        $sql .= ' ORDER BY h.created_at DESC LIMIT ' . max(1, min(200, $limit));
        return Database::query($sql, $params);
    }

    public static function getSummaryStats(): array
    {
        $activeCount = Database::queryOne(
            'SELECT COUNT(*) AS cnt FROM leverage_rules WHERE status = ?',
            ['active']
        );
        $triggeredToday = Database::queryOne(
            "SELECT COUNT(*) AS cnt FROM leverage_history
             WHERE event_type IN ('buy_signal','sell_signal') AND DATE(created_at) = CURDATE()"
        );
        $checksToday = Database::queryOne(
            "SELECT COUNT(*) AS cnt FROM leverage_rules WHERE DATE(last_checked_at) = CURDATE()"
        );
        $aiToday = Database::queryOne(
            "SELECT COUNT(*) AS cnt FROM leverage_history
             WHERE ai_recommendation IS NOT NULL AND DATE(created_at) = CURDATE()"
        );

        return [
            'active_rules' => (int) ($activeCount['cnt'] ?? 0),
            'triggered_today' => (int) ($triggeredToday['cnt'] ?? 0),
            'checks_today' => (int) ($checksToday['cnt'] ?? 0),
            'ai_today' => (int) ($aiToday['cnt'] ?? 0),
        ];
    }

    // ─── Internal utilities ─────────────────────────────────────────────────

    private static function updateLastChecked(int $ruleId): void
    {
        Database::update('leverage_rules', ['last_checked_at' => date('Y-m-d H:i:s')], 'id = ?', [$ruleId]);
    }

    private static function sanitizeStrategyContext(string $context): string
    {
        $context = mb_substr(trim($context), 0, 500, 'UTF-8');
        $context = preg_replace('/[\x00-\x1F\x7F]/', '', $context);
        return trim($context);
    }

    private static function extractJsonPayload(string $content): ?string
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            return null;
        }

        if (($trimmed[0] ?? '') === '{' || ($trimmed[0] ?? '') === '[') {
            return $trimmed;
        }

        if (preg_match('/```(?:json)?\s*([\s\S]*?)```/i', $trimmed, $m)) {
            $candidate = trim((string) $m[1]);
            if ($candidate !== '' && (($candidate[0] ?? '') === '{' || ($candidate[0] ?? '') === '[')) {
                return $candidate;
            }
        }

        $firstObj = strpos($trimmed, '{');
        $lastObj = strrpos($trimmed, '}');
        if ($firstObj !== false && $lastObj !== false && $lastObj > $firstObj) {
            return substr($trimmed, $firstObj, ($lastObj - $firstObj + 1));
        }

        return null;
    }

    private static function resolveModel(): string
    {
        $dbModel = self::getSettingValue('leverage_ai_model');
        if ($dbModel !== null && preg_match('/^[a-zA-Z0-9._\/-]{3,120}$/', $dbModel)) {
            return $dbModel;
        }
        $configModel = defined('LEVERAGE_AI_MODEL') ? trim((string) LEVERAGE_AI_MODEL) : '';
        if ($configModel !== '' && preg_match('/^[a-zA-Z0-9._\/-]{3,120}$/', $configModel)) {
            return $configModel;
        }
        return 'google/gemini-3.1-pro-preview';
    }

    private static function resolveOpenRouterApiKey(): string
    {
        $dbKey = self::getSettingValue('openrouter_api_key');
        if ($dbKey !== null && trim($dbKey) !== '') {
            return trim(decryptSettingValue(trim($dbKey)));
        }
        return trim((string) (defined('OPENROUTER_API_KEY') ? OPENROUTER_API_KEY : ''));
    }

    private static function isAiEnabled(): bool
    {
        $dbVal = self::getSettingValue('leverage_ai_enabled');
        if ($dbVal !== null) {
            return $dbVal === '1';
        }
        return defined('LEVERAGE_AI_ENABLED') ? (bool) LEVERAGE_AI_ENABLED : false;
    }

    private static function resolveIntSetting(string $settingKey, string $configConstant, int $default): int
    {
        $dbVal = self::getSettingValue($settingKey);
        if ($dbVal !== null && is_numeric($dbVal)) {
            return (int) $dbVal;
        }
        if (defined($configConstant)) {
            return (int) constant($configConstant);
        }
        return $default;
    }

    private static function getSettingValue(string $key): ?string
    {
        $row = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', [$key]);
        return ($row && array_key_exists('value', $row)) ? (string) $row['value'] : null;
    }

    private static function getRecommendationLabel(string $recommendation): string
    {
        $key = 'leverage.ai.' . $recommendation;
        $label = t($key);
        // If translation returns the key itself, fallback to uppercase
        return $label !== $key ? $label : strtoupper($recommendation);
    }

    /**
     * Send a realistic test signal to all enabled channels (for admin preview).
     *
     * @param string $direction 'buy' or 'sell'
     * @return array{success:bool, channels?:string, error?:string}
     */
    public static function sendTestSignal(string $direction): array
    {
        require_once __DIR__ . '/SendGridMailer.php';

        $rule = Database::queryOne(
            'SELECT * FROM leverage_rules WHERE status = ? ORDER BY id LIMIT 1',
            ['active']
        );
        if (!$rule) {
            return ['success' => false, 'error' => 'No active leverage rule found'];
        }

        $referencePrice = (float) $rule['reference_price'];
        $threshold = $direction === 'buy'
            ? abs((float) $rule['buy_threshold'])
            : abs((float) $rule['sell_threshold']);

        // Simulate a threshold breach
        $changePercent = $direction === 'buy'
            ? -($threshold + 1.5)
            : ($threshold + 1.5);
        $simulatedPrice = $referencePrice * (1 + $changePercent / 100);

        $aiResult = [
            'recommendation' => $direction === 'buy' ? 'strong_buy' : 'strong_sell',
            'confidence' => 82,
            'reasoning' => $direction === 'buy'
                ? 'Fiyat referans noktasından önemli ölçüde düşmüştür. Teknik destek bölgesine yaklaşılmıştır, alım fırsatı değerlendirilebilir.'
                : 'Fiyat hedef seviyenin üzerine çıkmıştır. Kâr realizasyonu için uygun bir zaman dilimindedir.',
            'risk_level' => 'medium',
            'suggested_action' => $direction === 'buy'
                ? 'Mevcut fiyat seviyesinde kademeli alım yapılması önerilir.'
                : 'Pozisyonun bir kısmının satılarak kâr realize edilmesi önerilir.',
        ];

        // Inject simulated current price into rule for channel dispatchers
        $rule['_current_price'] = $simulatedPrice;
        $rule['current_price'] = $simulatedPrice;

        $eventType = $direction === 'buy' ? 'buy_signal' : 'sell_signal';
        $channels = self::dispatchAllChannels($rule, $direction, $changePercent, $aiResult, $eventType);

        if ($channels !== '') {
            return ['success' => true, 'channels' => $channels];
        }
        return ['success' => false, 'error' => 'No notification channels delivered successfully'];
    }
}
