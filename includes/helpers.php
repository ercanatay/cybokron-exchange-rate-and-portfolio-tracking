<?php
/**
 * helpers.php — Utility Functions
 * Cybokron Exchange Rate & Portfolio Tracking
 */

/**
 * Bootstrap the application: load config and includes.
 */
function cybokron_init(): void
{
    $configFile = __DIR__ . '/../config.php';
    if (!file_exists($configFile)) {
        die('Configuration file not found. Copy config.sample.php to config.php');
    }

    require_once $configFile;
    require_once __DIR__ . '/Database.php';
    require_once __DIR__ . '/Auth.php';
    require_once __DIR__ . '/Scraper.php';
    require_once __DIR__ . '/OpenRouterRateRepair.php';
    require_once __DIR__ . '/GitHubIntegration.php';
    require_once __DIR__ . '/ScraperAutoRepair.php';
    require_once __DIR__ . '/InflationProvider.php';
    require_once __DIR__ . '/InstallmentSchedule.php';
    require_once __DIR__ . '/Portfolio.php';

    date_default_timezone_set(defined('APP_TIMEZONE') ? APP_TIMEZONE : 'Europe/Istanbul');
    initializeLocale();
}

/**
 * Get application version: VERSION file first, then DB fallback.
 */
function getAppVersion(): string
{
    $versionFile = __DIR__ . '/../VERSION';
    if (file_exists($versionFile)) {
        return trim((string) file_get_contents($versionFile));
    }
    $row = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['app_version']);
    return $row['value'] ?? '0.0.0';
}

/**
 * Cache-busted URL for a static asset, e.g. assetUrl('assets/js/app.js').
 *
 * Assets are served with `Cache-Control: max-age=604800` and Cloudflare honours
 * it, so a plain filename means an edited JS/CSS file can take up to a week to
 * reach browsers. Appending filemtime gives every revision its own URL. Resolves
 * against the application root, so it works from any include depth.
 */
function assetUrl(string $relativePath): string
{
    $relativePath = ltrim($relativePath, '/');
    $absolute = dirname(__DIR__) . '/' . $relativePath;
    $version = is_file($absolute) ? (string) filemtime($absolute) : '0';

    return htmlspecialchars($relativePath . '?v=' . $version, ENT_QUOTES);
}

/**
 * Whether the visitor's original request was HTTPS.
 *
 * $_SERVER['HTTPS'] alone only reflects the CDN-to-origin hop. Production sits
 * behind Cloudflare in Full/Strict mode today, where that hop is TLS too, so
 * HTTPS is set. If the zone is ever switched to Flexible, the CDN-to-origin
 * hop becomes plain HTTP and HTTPS silently goes empty — every cookie in this
 * app would drop the Secure flag with no error, even though the browser is
 * still talking HTTPS to Cloudflare. X-Forwarded-Proto and CF-Visitor both
 * describe the visitor's original scheme regardless of that inner hop, so
 * checking them closes the gap.
 *
 * These headers are attacker-controllable on a direct request that bypasses
 * the CDN, but that can only push this function toward "true" — the failure
 * mode is a Secure-flagged cookie the browser then refuses to store over a
 * genuinely plain-HTTP connection (visible breakage), never a cookie sent
 * without Secure that didn't need it.
 */
function requestIsHttps(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }

    if ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443') {
        return true;
    }

    $forwardedProto = (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
    if ($forwardedProto !== '') {
        $first = trim(explode(',', $forwardedProto)[0]);
        if (strcasecmp($first, 'https') === 0) {
            return true;
        }
    }

    $cfVisitor = (string) ($_SERVER['HTTP_CF_VISITOR'] ?? '');
    if ($cfVisitor !== '' && stripos($cfVisitor, '"scheme":"https"') !== false) {
        return true;
    }

    return false;
}

/**
 * Start session for web requests when needed.
 */
function ensureWebSessionStarted(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    if (session_status() === PHP_SESSION_NONE) {
        $isSecure = requestIsHttps();

        // Security: harden session behavior before creating the session cookie.
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_secure', $isSecure ? '1' : '0');
        ini_set('session.cookie_samesite', 'Lax');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

/**
 * Apply secure-by-default HTTP headers.
 */
function applySecurityHeaders(string $context = 'html'): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }

    if (defined('ENABLE_SECURITY_HEADERS') && ENABLE_SECURITY_HEADERS === false) {
        return;
    }

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header('X-Permitted-Cross-Domain-Policies: none');

    $cspPolicy = defined('CSP_POLICY')
        ? trim((string) CSP_POLICY)
        : '';
    if ($cspPolicy === '') {
        // Nonce for inline scripts (avoids unsafe-inline); Turnstile needs its script and frame host.
        $turnstile = defined('TURNSTILE_ENABLED') && TURNSTILE_ENABLED ? ' https://challenges.cloudflare.com' : '';
        $cspPolicy = "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'; object-src 'none'; script-src 'self' 'nonce-{nonce}' https://cdn.jsdelivr.net{$turnstile}; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self' https://cdn.jsdelivr.net"
            . ($turnstile !== '' ? "; frame-src{$turnstile}" : '');
    }
    // A configured policy may carry a {nonce} placeholder for the per-request script nonce.
    $cspPolicy = str_replace('{nonce}', getCspNonce(), $cspPolicy);
    if ($cspPolicy !== '') {
        header('Content-Security-Policy: ' . $cspPolicy);
    }

    if (requestIsHttps()) {
        $hstsMaxAge = defined('HSTS_MAX_AGE_SECONDS') ? max(0, (int) HSTS_MAX_AGE_SECONDS) : 31536000;
        if ($hstsMaxAge > 0) {
            header('Strict-Transport-Security: max-age=' . $hstsMaxAge . '; includeSubDomains');
        }
    }

    if ($context === 'api') {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    } else {
        header('Cache-Control: no-cache, must-revalidate');
    }
}

/**
 * Apply CORS headers if explicitly enabled and origin is allowed.
 */
function applyApiCorsHeaders(): bool
{
    if (!defined('API_ALLOW_CORS') || API_ALLOW_CORS !== true) {
        return false;
    }

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return false;
    }

    $allowedOrigins = (defined('API_ALLOWED_ORIGINS') && is_array(API_ALLOWED_ORIGINS))
        ? API_ALLOWED_ORIGINS
        : [];

    if (!in_array($origin, $allowedOrigins, true)) {
        return false;
    }

    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');

    return true;
}

/**
 * Require CLI execution for scripts like cron jobs.
 */
function ensureCliExecution(): void
{
    if (defined('ENFORCE_CLI_CRON') && ENFORCE_CLI_CRON === false) {
        return;
    }

    if (PHP_SAPI === 'cli') {
        return;
    }

    http_response_code(403);
    echo t('common.forbidden');
    exit(1);
}

/**
 * Check whether portfolio endpoints/pages must be authenticated.
 */
function isPortfolioAuthRequired(): bool
{
    return !defined('AUTH_REQUIRE_PORTFOLIO') || AUTH_REQUIRE_PORTFOLIO === true;
}

/**
 * Get configured Basic Auth username.
 */
function getConfiguredAuthBasicUser(): string
{
    return defined('AUTH_BASIC_USER') ? trim((string) AUTH_BASIC_USER) : '';
}

/**
 * Get configured Basic Auth password hash.
 */
function getConfiguredAuthBasicPasswordHash(): string
{
    return defined('AUTH_BASIC_PASSWORD_HASH') ? trim((string) AUTH_BASIC_PASSWORD_HASH) : '';
}

/**
 * Return true when Basic Auth credentials are configured.
 */
function isPortfolioAuthConfigured(): bool
{
    return getConfiguredAuthBasicUser() !== '' && getConfiguredAuthBasicPasswordHash() !== '';
}

/**
 * Read Basic Auth credentials from server vars.
 *
 * @return array{user:string,pass:string}|null
 */
function getBasicAuthCredentials(): ?array
{
    $user = $_SERVER['PHP_AUTH_USER'] ?? null;
    $pass = $_SERVER['PHP_AUTH_PW'] ?? null;
    if (is_string($user) && is_string($pass)) {
        return ['user' => $user, 'pass' => $pass];
    }

    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (!is_string($authHeader) || $authHeader === '' || stripos($authHeader, 'Basic ') !== 0) {
        return null;
    }

    $encoded = trim(substr($authHeader, 6));
    $decoded = base64_decode($encoded, true);
    if (!is_string($decoded) || !str_contains($decoded, ':')) {
        return null;
    }

    [$decodedUser, $decodedPass] = explode(':', $decoded, 2);

    return ['user' => $decodedUser, 'pass' => $decodedPass];
}

/**
 * Validate provided Basic Auth credentials against config.
 *
 * @param array{user:string,pass:string}|null $credentials
 */
function verifyPortfolioAuthCredentials(?array $credentials): bool
{
    if ($credentials === null || !isPortfolioAuthConfigured()) {
        return false;
    }

    $expectedUser = getConfiguredAuthBasicUser();
    $expectedHash = getConfiguredAuthBasicPasswordHash();

    if (!hash_equals($expectedUser, (string) $credentials['user'])) {
        return false;
    }

    if (!password_verify((string) $credentials['pass'], $expectedHash)) {
        return false;
    }

    // Bind session to the DB user so Auth::check()/Auth::id() work correctly
    $dbUser = Database::queryOne(
        'SELECT id, username, role FROM users WHERE username = ? AND is_active = 1',
        [trim((string) $credentials['user'])]
    );
    if (!$dbUser) {
        return false;
    }

    ensureWebSessionStarted();
    $_SESSION['cybokron_user_id'] = (int) $dbUser['id'];
    $_SESSION['cybokron_username'] = $dbUser['username'];
    $_SESSION['cybokron_role'] = $dbUser['role'];
    session_regenerate_id(true);

    return true;
}

/**
 * Send a standard HTTP Basic Auth challenge header.
 */
function sendBasicAuthChallenge(string $realm): void
{
    if (!headers_sent()) {
        header('WWW-Authenticate: Basic realm="' . addslashes($realm) . '", charset="UTF-8"');
    }
}

/**
 * Require auth for portfolio UI.
 * Supports: session login, then Basic Auth fallback.
 */
function requirePortfolioAccessForWeb(): void
{
    if (!isPortfolioAuthRequired()) {
        return;
    }

    ensureWebSessionStarted();
    Auth::init();
    if (Auth::check()) {
        return;
    }

    if (enforceIpRateLimit('basic_auth', 10, 300) && verifyPortfolioAuthCredentials(getBasicAuthCredentials())) {
        return;
    }

    header('Location: login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? 'portfolio.php'));
    exit;
}

/**
 * Require auth for portfolio API actions.
 */
function requirePortfolioAccessForApi(): void
{
    if (!isPortfolioAuthRequired()) {
        return;
    }

    Auth::init();
    if (Auth::check()) {
        return;
    }

    if (enforceIpRateLimit('basic_auth', 10, 300) && verifyPortfolioAuthCredentials(getBasicAuthCredentials())) {
        return;
    }

    sendBasicAuthChallenge('Cybokron API');
    $message = isPortfolioAuthConfigured()
        ? t('api.error.auth_required')
        : t('api.error.auth_not_configured');
    jsonResponse(['status' => 'error', 'message' => $message], 401);
}

/**
 * Require authenticated user for write API operations.
 * Unlike requirePortfolioAccessForApi, this always enforces auth regardless of AUTH_REQUIRE_PORTFOLIO.
 */
function requireAuthenticatedApiUser(): void
{
    Auth::init();
    if (Auth::check()) {
        return;
    }

    if (enforceIpRateLimit('basic_auth', 10, 300) && verifyPortfolioAuthCredentials(getBasicAuthCredentials())) {
        return;
    }

    sendBasicAuthChallenge('Cybokron API');
    jsonResponse(['status' => 'error', 'message' => t('api.error.auth_required')], 401);
}

/**
 * Get request content length in bytes, normalized.
 */
function getRequestContentLength(): int
{
    $raw = $_SERVER['CONTENT_LENGTH'] ?? 0;
    if (is_string($raw) && ctype_digit($raw)) {
        return (int) $raw;
    }

    if (is_int($raw) && $raw > 0) {
        return $raw;
    }

    return 0;
}

/**
 * Check whether request body exceeds max allowed bytes.
 */
function requestBodyExceedsLimit(int $maxBytes): bool
{
    if ($maxBytes <= 0) {
        return false;
    }

    return getRequestContentLength() > $maxBytes;
}

/**
 * Resolve remote address for coarse rate limiting.
 */
function getRateLimitClientKey(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!is_string($remote) || $remote === '') {
        return 'unknown';
    }

    return substr($remote, 0, 64);
}

/**
 * Enforce login rate limit (brute-force protection).
 */
function verifyTurnstile(string $token): bool
{
    if ($token === '') {
        return false;
    }
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'secret'   => TURNSTILE_SECRET_KEY,
            'response' => $token,
            'remoteip' => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if (defined('CURLPROTO_HTTPS')) {
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
    }
    $body = curl_exec($ch);
    curl_close($ch);
    if (!is_string($body)) {
        return false;
    }
    $data = json_decode($body, true);
    return is_array($data) && ($data['success'] ?? false) === true;
}

function enforceLoginRateLimit(): bool
{
    $maxAttempts = defined('LOGIN_RATE_LIMIT') ? max(1, (int) LOGIN_RATE_LIMIT) : 5;
    $windowSeconds = defined('LOGIN_RATE_WINDOW_SECONDS') ? max(60, (int) LOGIN_RATE_WINDOW_SECONDS) : 300;

    return enforceIpRateLimit('login', $maxAttempts, $windowSeconds);
}

/**
 * Enforce simple fixed-window IP rate limit.
 */
function enforceIpRateLimit(string $scope, int $maxRequests, int $windowSeconds): bool
{
    if ($maxRequests <= 0 || $windowSeconds <= 0) {
        return true;
    }

    $baseDir = sys_get_temp_dir() . '/cybokron_rate_limits';
    if (!is_dir($baseDir) && !mkdir($baseDir, 0750, true) && !is_dir($baseDir)) {
        return true;
    }

    // Periodic stale file cleanup (~1% chance per request, delete files older than 1 hour)
    if (mt_rand(1, 100) === 1) {
        $cleanupCutoff = time() - 3600;
        $files = glob($baseDir . '/*.json');
        if (is_array($files)) {
            foreach ($files as $staleFile) {
                if (filemtime($staleFile) < $cleanupCutoff) {
                    @unlink($staleFile);
                }
            }
        }
    }

    $key = hash('sha256', $scope . '|' . getRateLimitClientKey());
    $file = $baseDir . '/' . $key . '.json';
    $fp = fopen($file, 'c+');
    if ($fp === false) {
        return true;
    }

    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return true;
    }

    $now = time();
    $state = ['window_start' => $now, 'count' => 0];
    $raw = stream_get_contents($fp);
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $windowStart = (int) ($decoded['window_start'] ?? $now);
            $count = (int) ($decoded['count'] ?? 0);
            $state = ['window_start' => $windowStart, 'count' => $count];
        }
    }

    if (($now - (int) $state['window_start']) >= $windowSeconds) {
        $state = ['window_start' => $now, 'count' => 0];
    }

    $state['count'] = (int) $state['count'] + 1;
    $allowed = (int) $state['count'] <= $maxRequests;

    rewind($fp);
    ftruncate($fp, 0);
    fwrite($fp, json_encode($state));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    return $allowed;
}

/**
 * Check whether a URL resolves to a private or reserved IP address (SSRF protection).
 */
function isPrivateOrReservedHost(string $url): bool
{
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return true;
    }

    // Resolve hostname to IP addresses
    $ips = gethostbynamel($host);
    if ($ips === false || empty($ips)) {
        return true; // unresolvable hosts are blocked
    }

    foreach ($ips as $ip) {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
            return true;
        }
    }

    return false;
}

/**
 * Encrypt a value for storage (e.g. API keys).
 * Uses AES-256-GCM with a key derived from DB_PASS.
 */
function encryptSettingValue(string $plaintext): string
{
    $key = hash('sha256', DB_PASS . '|cybokron_settings_enc', true);
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ciphertext === false) {
        throw new RuntimeException('Encryption failed');
    }
    return 'enc:' . base64_encode($iv . $tag . $ciphertext);
}

/**
 * Decrypt a value previously encrypted with encryptSettingValue().
 * Returns the original plaintext, or the input unchanged if not encrypted.
 */
function decryptSettingValue(string $stored): string
{
    if (!str_starts_with($stored, 'enc:')) {
        return $stored; // not encrypted, return as-is (backwards compatible)
    }
    $raw = base64_decode(substr($stored, 4), true);
    if ($raw === false || strlen($raw) < 28) { // 12 IV + 16 tag + min 0 ciphertext
        return '';
    }
    $key = hash('sha256', DB_PASS . '|cybokron_settings_enc', true);
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ciphertext = substr($raw, 28);
    $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $plaintext !== false ? $plaintext : '';
}

/**
 * Get available locales from config.
 */
function getAvailableLocales(): array
{
    $locales = (defined('AVAILABLE_LOCALES') && is_array(AVAILABLE_LOCALES))
        ? AVAILABLE_LOCALES
        : ['tr', 'en'];

    $normalized = [];
    foreach ($locales as $locale) {
        $candidate = strtolower(trim((string) $locale));
        if (preg_match('/^[a-z]{2}$/', $candidate)) {
            $normalized[] = $candidate;
        }
    }

    $normalized = array_values(array_unique($normalized));

    return !empty($normalized) ? $normalized : ['tr', 'en'];
}

/**
 * Normalize locale against available locales.
 */
function normalizeLocale(?string $locale): string
{
    $available = getAvailableLocales();

    $default = defined('DEFAULT_LOCALE')
        ? strtolower(trim((string) DEFAULT_LOCALE))
        : 'tr';

    if (!in_array($default, $available, true)) {
        $default = $available[0];
    }

    if ($locale === null || $locale === '') {
        return $default;
    }

    $candidate = strtolower(trim($locale));

    return in_array($candidate, $available, true) ? $candidate : $default;
}

/**
 * Normalize bank slug input.
 */
function normalizeBankSlug(?string $slug): ?string
{
    if ($slug === null) {
        return null;
    }

    $normalized = strtolower(trim($slug));
    if ($normalized === '') {
        return null;
    }

    return preg_match('/^[a-z0-9-]{1,100}$/', $normalized) ? $normalized : null;
}

/**
 * Normalize currency code input.
 */
function normalizeCurrencyCode(?string $code): ?string
{
    if ($code === null) {
        return null;
    }

    $normalized = strtoupper(trim($code));
    if ($normalized === '') {
        return null;
    }

    return preg_match('/^[A-Z0-9]{3,10}$/', $normalized) ? $normalized : null;
}

/**
 * Initialize locale from query/session/cookie.
 */
function initializeLocale(): void
{
    $locale = normalizeLocale(null);

    if (PHP_SAPI !== 'cli') {
        ensureWebSessionStarted();

        if (isset($_GET['lang'])) {
            $locale = normalizeLocale((string) $_GET['lang']);
        } elseif (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['cybokron_locale'])) {
            $locale = normalizeLocale((string) $_SESSION['cybokron_locale']);
        } elseif (!empty($_COOKIE['cybokron_locale'])) {
            $locale = normalizeLocale((string) $_COOKIE['cybokron_locale']);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['cybokron_locale'] = $locale;
        }

        if (!headers_sent()) {
            $isSecure = requestIsHttps();
            setcookie('cybokron_locale', $locale, [
                'expires' => time() + 31536000,
                'path' => '/',
                'secure' => $isSecure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    $GLOBALS['cybokron_locale'] = $locale;
}

/**
 * Get current app locale.
 */
function getAppLocale(): string
{
    return isset($GLOBALS['cybokron_locale'])
        ? (string) $GLOBALS['cybokron_locale']
        : normalizeLocale(null);
}

/**
 * Get fallback locale.
 */
function getFallbackLocale(): string
{
    $fallback = defined('FALLBACK_LOCALE')
        ? strtolower(trim((string) FALLBACK_LOCALE))
        : 'en';

    return normalizeLocale($fallback);
}

/**
 * Load locale messages from file.
 */
function loadLocaleMessages(string $locale): array
{
    static $cache = [];

    $locale = normalizeLocale($locale);

    if (isset($cache[$locale])) {
        return $cache[$locale];
    }

    $file = __DIR__ . '/../locales/' . $locale . '.php';
    if (!file_exists($file)) {
        $cache[$locale] = [];
        return $cache[$locale];
    }

    $messages = require $file;
    $cache[$locale] = is_array($messages) ? $messages : [];

    return $cache[$locale];
}

/**
 * Translate message key for current locale with fallback.
 */
function t(string $key, array $replacements = []): string
{
    $locale = getAppLocale();
    $fallback = getFallbackLocale();

    $messages = loadLocaleMessages($locale);
    $fallbackMessages = ($fallback === $locale)
        ? $messages
        : loadLocaleMessages($fallback);

    $text = $messages[$key] ?? $fallbackMessages[$key] ?? $key;

    foreach ($replacements as $placeholder => $value) {
        $text = str_replace('{{' . $placeholder . '}}', htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $text);
    }

    return $text;
}

/**
 * Build a URL for switching language while preserving query params.
 */
function buildLocaleUrl(string $locale): string
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (!$path) {
        $path = $_SERVER['PHP_SELF'] ?? 'index.php';
    }

    $params = $_GET;
    $params['lang'] = normalizeLocale($locale);

    return $path . '?' . http_build_query($params);
}

/**
 * Return the best currency name for the active locale.
 */
function localizedCurrencyName(array $row): string
{
    $locale = getAppLocale();

    $trKeys = ['currency_name_tr', 'name_tr', 'currency_name'];
    $enKeys = ['currency_name_en', 'name_en'];

    $primary = ($locale === 'en') ? $enKeys : $trKeys;
    $fallback = ($locale === 'en') ? $trKeys : $enKeys;

    foreach ($primary as $key) {
        if (!empty($row[$key])) {
            return (string) $row[$key];
        }
    }

    foreach ($fallback as $key) {
        if (!empty($row[$key])) {
            return (string) $row[$key];
        }
    }

    return '';
}

/**
 * Get or generate a CSP nonce for the current request.
 */
function getCspNonce(): string
{
    static $nonce = null;
    if ($nonce === null) {
        $nonce = base64_encode(random_bytes(16));
    }
    return $nonce;
}

/**
 * CSRF token getter/initializer.
 */
function getCsrfToken(): string
{
    ensureWebSessionStarted();

    if (empty($_SESSION['cybokron_csrf']) || !is_string($_SESSION['cybokron_csrf'])) {
        $_SESSION['cybokron_csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['cybokron_csrf'];
}

/**
 * Validate CSRF token.
 */
function verifyCsrfToken(?string $token): bool
{
    ensureWebSessionStarted();

    if (!is_string($token) || $token === '') {
        return false;
    }

    $stored = $_SESSION['cybokron_csrf'] ?? '';

    if (!is_string($stored) || $stored === '' || !hash_equals($stored, $token)) {
        return false;
    }

    // Rotate token after successful verification to prevent replay attacks
    $_SESSION['cybokron_csrf'] = bin2hex(random_bytes(32));

    return true;
}

/**
 * Read CSRF token from header or form body.
 */
function getRequestCsrfToken(): ?string
{
    $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if (is_string($headerToken) && $headerToken !== '') {
        return $headerToken;
    }

    $postToken = $_POST['csrf_token'] ?? null;
    return is_string($postToken) ? $postToken : null;
}

/**
 * Load a bank scraper class by name.
 */
function loadBankScraper(string $className, array $bankRow = []): Scraper
{
    // Validate class name: alphanumeric + underscore only (prevent path traversal / LFI)
    if (!preg_match('/^[A-Za-z0-9_]+$/', $className)) {
        throw new RuntimeException("Invalid scraper class name: {$className}");
    }

    $banksDir = realpath(__DIR__ . '/../banks');
    $file = $banksDir . '/' . $className . '.php';

    // Verify resolved path is within the banks directory
    $resolvedFile = realpath($file);
    if ($resolvedFile === false || !str_starts_with($resolvedFile, $banksDir . '/')) {
        throw new RuntimeException("Bank scraper not found: {$className}");
    }

    require_once $resolvedFile;

    if (!class_exists($className)) {
        throw new RuntimeException("Bank scraper class not found: {$className}");
    }

    $instance = new $className();

    if (!$instance instanceof Scraper) {
        throw new RuntimeException("{$className} must extend Scraper class.");
    }

    if (!empty($bankRow)) {
        $instance->setBankData($bankRow);
    }

    return $instance;
}

/**
 * Get latest rates from database.
 */
function getLatestRates(?string $bankSlug = null, ?string $currencyCode = null, bool $compact = false, bool $homepageOnly = false): array
{
    $normalizedBankSlug = normalizeBankSlug($bankSlug);
    $normalizedCurrencyCode = normalizeCurrencyCode($currencyCode);

    if ($bankSlug !== null && $bankSlug !== '' && $normalizedBankSlug === null) {
        return [];
    }

    if ($currencyCode !== null && $currencyCode !== '' && $normalizedCurrencyCode === null) {
        return [];
    }

    if ($compact) {
        $sql = "
            SELECT
                r.buy_rate,
                r.sell_rate,
                r.change_percent,
                c.code AS currency_code,
                b.slug AS bank_slug
            FROM rates r
            JOIN currencies c ON c.id = r.currency_id
            JOIN banks b ON b.id = r.bank_id
            WHERE b.is_active = 1 AND c.is_active = 1
        ";
    } else {
        $sql = "
            SELECT
                r.buy_rate,
                r.sell_rate,
                r.change_percent,
                r.scraped_at,
                c.code AS currency_code,
                c.name_tr AS currency_name_tr,
                c.name_en AS currency_name_en,
                c.name_tr AS currency_name,
                c.symbol,
                c.type AS currency_type,
                b.name AS bank_name,
                b.slug AS bank_slug
            FROM rates r
            JOIN currencies c ON c.id = r.currency_id
            JOIN banks b ON b.id = r.bank_id
            WHERE b.is_active = 1 AND c.is_active = 1
        ";
    }
    $params = [];

    // Homepage filter
    if ($homepageOnly) {
        $sql .= ' AND r.show_on_homepage = 1';
    }

    if ($normalizedBankSlug !== null) {
        $sql .= ' AND b.slug = ?';
        $params[] = $normalizedBankSlug;
    }

    if ($normalizedCurrencyCode !== null) {
        $sql .= ' AND c.code = ?';
        $params[] = $normalizedCurrencyCode;
    }

    $sql .= ' ORDER BY r.display_order ASC, b.name ASC, c.code ASC';

    return Database::query($sql, $params);
}

/**
 * Get rate history for a currency.
 */
function getRateHistory(
    string $currencyCode,
    int $days = 30,
    ?string $bankSlug = null,
    int $limit = 1000,
    ?string $before = null
): array {
    $normalizedCurrencyCode = normalizeCurrencyCode($currencyCode);
    if ($normalizedCurrencyCode === null) {
        throw new InvalidArgumentException('currency parameter required');
    }

    $days = max(1, min($days, 3650));
    $limit = max(1, min($limit, 5000));

    $normalizedBankSlug = normalizeBankSlug($bankSlug);
    if ($bankSlug !== null && $bankSlug !== '' && $normalizedBankSlug === null) {
        return [];
    }

    $normalizedBefore = null;
    if (is_string($before) && trim($before) !== '') {
        $normalizedBefore = trim($before);
        $parsed = DateTime::createFromFormat('Y-m-d H:i:s', $normalizedBefore);
        $errors = DateTime::getLastErrors();

        $hasDateErrors = is_array($errors)
            && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);

        if (!$parsed || $hasDateErrors || $parsed->format('Y-m-d H:i:s') !== $normalizedBefore) {
            throw new InvalidArgumentException('before must be in Y-m-d H:i:s format');
        }
    }

    $sql = "
        SELECT
            rh.buy_rate,
            rh.sell_rate,
            rh.change_percent,
            rh.scraped_at,
            b.name AS bank_name,
            b.slug AS bank_slug
        FROM rate_history rh
        JOIN currencies c ON c.id = rh.currency_id
        JOIN banks b ON b.id = rh.bank_id
        WHERE c.code = ?
          AND rh.scraped_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
    ";
    $params = [$normalizedCurrencyCode, $days];

    if ($normalizedBankSlug !== null) {
        $sql .= ' AND b.slug = ?';
        $params[] = $normalizedBankSlug;
    }

    if ($normalizedBefore !== null) {
        $sql .= ' AND rh.scraped_at < ?';
        $params[] = $normalizedBefore;
    }

    // Fetch newest first for efficient pagination, then restore ascending order for compatibility.
    $sql .= ' ORDER BY rh.scraped_at DESC LIMIT ' . $limit;
    $rows = Database::query($sql, $params);

    return array_reverse($rows);
}

/**
 * Format number for the selected locale.
 */
function formatNumberLocalized(float $value, int $decimals = 2, ?string $locale = null): string
{
    $activeLocale = $locale ? normalizeLocale($locale) : getAppLocale();

    $decimalSeparator = $activeLocale === 'tr' ? ',' : '.';
    $thousandsSeparator = $activeLocale === 'tr' ? '.' : ',';

    return number_format($value, $decimals, $decimalSeparator, $thousandsSeparator);
}

/**
 * Format a number as Turkish Lira.
 */
function formatTRY(float $amount, int $decimals = 2): string
{
    $locale = getAppLocale();
    $formatted = formatNumberLocalized($amount, $decimals, $locale);

    return $locale === 'tr' ? $formatted . ' ₺' : '₺' . $formatted;
}

/**
 * Format a rate value.
 */
function formatRate(float $rate, int $decimals = 4): string
{
    return formatNumberLocalized($rate, $decimals);
}

/**
 * Format datetime in current locale style.
 */
function formatDateTime(string $datetime): string
{
    $timestamp = strtotime($datetime);
    if ($timestamp === false) {
        return $datetime;
    }

    return getAppLocale() === 'tr'
        ? date('d.m.Y H:i:s', $timestamp)
        : date('Y-m-d H:i:s', $timestamp);
}

/**
 * Format date in current locale style.
 */
function formatDate(string $date): string
{
    $timestamp = strtotime($date);
    if ($timestamp === false) {
        return $date;
    }

    return getAppLocale() === 'tr'
        ? date('d.m.Y', $timestamp)
        : date('Y-m-d', $timestamp);
}

/**
 * Get CSS class for change percentage.
 */
function changeClass(float $change): string
{
    if ($change > 0)
        return 'text-success';
    if ($change < 0)
        return 'text-danger';
    return 'text-muted';
}

/**
 * Get arrow icon for change direction.
 */
function changeArrow(float $change): string
{
    if ($change > 0)
        return '▲';
    if ($change < 0)
        return '▼';
    return '–';
}

/**
 * Send JSON response.
 */
function jsonResponse(array $data, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');

    $options = JSON_UNESCAPED_UNICODE;
    if (defined('API_JSON_PRETTY_PRINT') && API_JSON_PRETTY_PRINT === true) {
        // Pretty JSON is useful for debugging but increases API payload size.
        $options |= JSON_PRETTY_PRINT;
    }

    $json = json_encode($data, $options);
    if ($json === false) {
        $json = '{"status":"error","message":"Failed to encode JSON response"}';
    }

    echo $json;
    exit;
}

/**
 * Check whether the site is set to noindex (hide from search engines).
 */
function isSiteNoindex(): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $row = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['site_noindex']);
        $cached = ($row && ($row['value'] ?? '0') === '1');
    } catch (\Throwable $e) {
        $cached = false;
    }
    return $cached;
}

function isFullwidthDefault(): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $row = Database::queryOne('SELECT value FROM settings WHERE `key` = ?', ['layout_fullwidth_default']);
        $cached = ($row && ($row['value'] ?? '0') === '1');
    } catch (\Throwable $e) {
        $cached = false;
    }
    return $cached;
}

/**
 * Generate SEO meta tags for the <head> section.
 *
 * @param array{title:string,description:string,canonical?:string,page?:string} $meta
 */
function renderSeoMeta(array $meta): string
{
    $title = htmlspecialchars($meta['title'] ?? APP_NAME, ENT_QUOTES, 'UTF-8');
    $description = htmlspecialchars($meta['description'] ?? '', ENT_QUOTES, 'UTF-8');
    $appUrl = defined('APP_URL') ? rtrim(APP_URL, '/') : '';
    $canonical = $meta['canonical'] ?? '';
    if ($canonical === '' && $appUrl !== '') {
        $page = $meta['page'] ?? basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
        $canonical = $appUrl . '/' . $page;
    }

    $out = '';

    // Description
    if ($description !== '') {
        $out .= '    <meta name="description" content="' . $description . '">' . "\n";
    }

    // Robots
    if (isSiteNoindex()) {
        $out .= '    <meta name="robots" content="noindex, nofollow">' . "\n";
    } else {
        $out .= '    <meta name="robots" content="index, follow">' . "\n";
    }

    // Canonical
    if ($canonical !== '') {
        $out .= '    <link rel="canonical" href="' . htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8') . '">' . "\n";
    }

    // Open Graph
    $out .= '    <meta property="og:type" content="website">' . "\n";
    $out .= '    <meta property="og:title" content="' . $title . '">' . "\n";
    if ($description !== '') {
        $out .= '    <meta property="og:description" content="' . $description . '">' . "\n";
    }
    if ($canonical !== '') {
        $out .= '    <meta property="og:url" content="' . htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8') . '">' . "\n";
    }
    $out .= '    <meta property="og:site_name" content="' . htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') . '">' . "\n";
    $out .= '    <meta property="og:locale" content="' . htmlspecialchars(getAppLocale(), ENT_QUOTES, 'UTF-8') . '">' . "\n";

    return $out;
}

/**
 * Simple logging.
 */
function cybokron_log(string $message, string $level = 'INFO'): void
{
    if (!defined('LOG_ENABLED') || !LOG_ENABLED)
        return;

    $logFile = defined('LOG_FILE')
        ? LOG_FILE
        : dirname(__DIR__, 2) . '/cybokron-logs/cybokron.log';
    $logDir = dirname($logFile);

    if (!is_dir($logDir)) {
        mkdir($logDir, 0755, true);
    }

    // Security: neutralize line breaks/control chars to prevent log forging.
    $safeMessage = str_replace(["\r", "\n"], ['\\r', '\\n'], $message);
    $safeMessage = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $safeMessage);
    if (!is_string($safeMessage)) {
        $safeMessage = '[invalid log message]';
    }

    $safeLevel = preg_replace('/[^A-Z]/', '', strtoupper($level));
    if (!is_string($safeLevel) || $safeLevel === '') {
        $safeLevel = 'INFO';
    }

    $timestamp = date('Y-m-d H:i:s');
    $entry = "[{$timestamp}] [{$safeLevel}] {$safeMessage}" . PHP_EOL;
    file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
}

/**
 * Run rate update scrapers inline (without exec/CLI).
 * Used as fallback when exec() is disabled on the hosting.
 *
 * @return array{success:bool,message:string,total_rates:int}
 */
function runRateUpdateInline(): array
{
    require_once __DIR__ . '/Scraper.php';
    require_once __DIR__ . '/OpenRouterRateRepair.php';
    require_once __DIR__ . '/WebhookDispatcher.php';

    $activeBanks = Database::query('SELECT id, name, slug, url, scraper_class FROM banks WHERE is_active = 1');

    if (empty($activeBanks)) {
        return ['success' => false, 'message' => 'No active banks configured.', 'total_rates' => 0];
    }

    $totalRates = 0;
    $messages = [];

    foreach ($activeBanks as $bankRow) {
        $bankClass = $bankRow['scraper_class'];
        try {
            $scraper = loadBankScraper($bankClass, $bankRow);
            $result = $scraper->run();

            if ($result['status'] === 'success') {
                $totalRates += $result['rates_count'];
                $messages[] = "{$result['bank']}: {$result['rates_count']} rates";
            } else {
                $messages[] = "{$result['bank']}: ERROR - {$result['message']}";
            }
        } catch (Throwable $e) {
            $messages[] = "{$bankClass}: EXCEPTION - {$e->getMessage()}";
            cybokron_log("{$bankClass}: EXCEPTION - {$e->getMessage()}", 'ERROR');
        }
    }

    Database::update(
        'settings',
        ['value' => date('Y-m-d H:i:s')],
        '`key` = ?',
        ['last_rate_update']
    );

    if ($totalRates > 0) {
        WebhookDispatcher::dispatchRateUpdate([
            'total_rates' => $totalRates,
            'banks' => array_column(array_filter($activeBanks, fn($b) => true), 'name'),
        ]);
    }

    cybokron_log("Inline rate update completed. Total: {$totalRates} rates.");

    return [
        'success' => $totalRates > 0,
        'message' => implode('; ', $messages),
        'total_rates' => $totalRates,
    ];
}

/**
 * Execute rate update via CLI exec() or inline fallback.
 *
 * @return array{success:bool,message:string}
 */
function executeRateUpdate(): array
{
    // Try exec() first (preferred — runs in separate process).
    // All arguments are hardcoded strings; no user input reaches the shell.
    $disabledFns = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    if (function_exists('exec') && !in_array('exec', $disabledFns, true)) {
        $output = [];
        $returnCode = 0;

        $phpBinary = PHP_BINARY ?: 'php';

        $baseDir = dirname(__DIR__);
        exec(
            'cd ' . escapeshellarg($baseDir) . ' && ' . escapeshellarg($phpBinary) . ' cron/update_rates.php 2>&1',
            $output,
            $returnCode
        );

        if ($returnCode === 0) {
            return ['success' => true, 'message' => implode("\n", $output)];
        }

        cybokron_log('exec() rate update failed (code ' . $returnCode . '): ' . implode(' ', $output), 'WARNING');
    }

    // Fallback: run scrapers inline
    $result = runRateUpdateInline();

    return ['success' => $result['success'], 'message' => $result['message']];
}
