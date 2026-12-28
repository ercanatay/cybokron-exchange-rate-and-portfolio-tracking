# Changelog

All notable changes to this project will be documented in this file.

## [2.0.2] - 2026-12-28

### Fixed
- Leverage and AI settings said "saved" even when a field was refused. The page now says which fields were not saved, and a mistyped recipient no longer empties the saved list.
- Editing a purchase whose price source is switched off removed the source. It now stays unless you choose another one.
- Updating a leverage rule's reference price left the old peak in place, so the trailing stop could fire straight away. The peak now starts over with the reference, also after a signal.
- Weak signals were repeated on every check. They now respect the cooldown between signals.
- Signal emails showed the strong threshold for weak and trailing stop signals, and said the reference was reset when it was not.
- Tags could share the same name, and groups with similar names ("Doviz", "Döviz") were refused. Both now refuse only the same name and say so.
- Editing a deleted group or tag reported success.
- "Fetch now" on the observability page did nothing for a missing or inactive bank and reported failed fetches as done.
- A repair no longer stops halfway when the page is closed.
- Installment card, statement day and payment period errors now appear under their own field.
- The value bar said "ENAG target" when only the annual rate was used.

## [2.0.1] - 2026-12-28

### Fixed
- The currency converter used the opposite rate side when converting lira to a foreign currency: choosing the bank's selling rate calculated with its buying rate. The chosen rate type now applies in both directions.
- Between two foreign currencies the converter now always uses the bank's buying rate for the currency you give and its selling rate for the one you get, and says so.

## [2.0.0] - 2026-12-28

### Changed
- **New interface on every page**, for phone, tablet and desktop, in light and dark. One stylesheet (`assets/css/invest.css`) with self-hosted IBM Plex fonts replaces the six old ones; page rules live in `assets/css/v/`.
- **Portfolio has its own views:** Overview, Purchases, Goals and Groups (`portfolio.php?view=…`), plus separate purchase and goal forms. Old links with filters or `?edit=` still open the right view.
- **Admin has sections** (`admin.php?section=…`) and leverage has a history view (`leverage.php?view=history`).
- Markup comes from shared components in `includes/ui.php` and `includes/views/`. Dialogs are native `<dialog>` elements and confirmations use one shared dialog.
- New texts are available in all five languages.

### Fixed
- The rate history chart ran backwards and mixed all banks in one line. It now shows one named bank.
- Editing only the sources of a goal failed; goal errors were always in English.
- Unticking a tag while editing a purchase did not remove it.
- A leverage rule created with AI switched off was saved with AI on.
- A backtest ending today was refused as a future date.
- An empty annual inflation rate was saved as 0.
- A second reorder in Admin, or a second repair, was refused because the security token had already been used.
- CSV export no longer prints PHP deprecation notices into the file on PHP 8.4.
- `index.php?bank[]=x` no longer causes a server error.

## [1.15.1] - 2026-10-09

### Security
- **CSP without `unsafe-inline`.** Production `script-src` now uses the per-request nonce instead of `'unsafe-inline'`. `CSP_POLICY` may contain a `{nonce}` placeholder; an empty `CSP_POLICY` uses the built-in nonce policy, which now allows Cloudflare Turnstile when it is enabled.
- **No inline event handlers.** All 41 `on*` attributes are replaced by `data-click` / `data-change` / `data-submit` / `data-confirm` / `data-toggle-hidden` / `data-toggle-password` / `data-autosubmit`, handled by the new `assets/js/actions.js` (loaded from the shared header).
- **Pinned SSH host keys in CI.** Deploy and rollback read `known_hosts` from the new `SSH_KNOWN_HOSTS` secret and connect with `StrictHostKeyChecking=yes`, replacing `ssh-keyscan` + `StrictHostKeyChecking=no`.
- **No default admin password.** The `admin` row seeded by `database.sql` (also used by Docker) no longer carries a known hash; set the password with `database/update_admin_password.php` before the first login.
- **Chart.js served locally** on the portfolio page instead of from the jsDelivr CDN.

## [1.15.0] - 2026-10-09

### Added
- **1-year target per portfolio row.** A new "1-Year Target" column shows, for each purchase, its ENAG inflation target exactly one year after its own buy date. Under the amount it shows that date and the growth still needed from today's buy-side value, or "Target beaten ✓" if the value is already above it.
  - **Realised part:** buy date → today uses the monthly ENAG series, the same as today's target.
  - **Projected part:** today → buy date + 1 year uses the latest annual ENAG rate (the admin annual rate setting), `multiplier ^ (remaining days / 365.25)`.
  - **Lots older than a year:** the year is fully realised, nothing is projected.
- The existing column is renamed "Inflation Target (today)" so the two are clearly distinguished.
- The admin annual rate hint now says the rate also drives the projection and should be updated monthly.

### Files Modified
- `includes/InflationProvider.php` — `oneYearFactor()`
- `includes/Portfolio.php` — `inflation_target_1y`, `inflation_target_1y_date`, `inflation_target_1y_needed_percent` per row; projection multiplier passed in so the row builder stays DB-free
- `portfolio.php` — new column
- `locales/tr.php`, `locales/en.php` — column, tooltip, admin hint
- `tests/run.php` — 9 new cases (leap-day buy, fully realised year, no series, zero rate)

## [1.14.1] - 2026-10-09

### Added
- **Inflation target per row in the portfolio table.** A new "Inflation Target" column shows, for each purchase, its cost grown by monthly ENAG inflation from its own buy date to today. Under it are the row's real gap (buy-side value against that target, green when inflation is beaten) and the TÜİK equivalent. The header tooltip explains the figures.
- Row targets are now computed once in `Portfolio::getSummary()` and the card total is their sum, so the card and the table cannot drift apart.

### Files Modified
- `includes/Portfolio.php` — `withInflationTargets()` adds `inflation_target`, `inflation_target_tuik` and `inflation_gap_percent` to each item; totals sum the rows
- `portfolio.php`, `assets/css/style.css` — new column and its sub-lines
- `locales/tr.php`, `locales/en.php` — column title and tooltip
- `tests/run.php` — 7 new cases

## [1.14.0] - 2026-10-09

### Changed
- **The inflation-protected target now uses realised monthly inflation instead of one annual rate.** Each purchase is grown from its own buy date by the monthly rate of every month it was held, compounded by days held in that month: `(1 + r/100) ^ (days held / days in month)`. The old formula applied the latest 12-month rate to every day held. That overstates the target whenever inflation has been falling: for example, a portfolio whose realised ENAG target is 102,000 ₺ could show 104,000 ₺ with the single rate.
- ENAG and TÜİK are kept as separate series. ENAG stays the main target (and still drives the dashboard widget). The portfolio card now also shows the TÜİK target and its real gap, plus the latest month each series covers.
- Months not yet published (including the current month) reuse the latest published rate for that source. Gaps inside the series take the nearest earlier month. Months before the series starts take its first month.
- The annual rate setting is kept as a fallback, used only when the ENAG series is empty.

### Added
- `inflation_monthly` table (migration `018`), seeded with ENAG and TÜİK monthly figures for 2025-12 to 2026-09.
- Admin → Inflation Settings: form to add or correct a month for either source, and a table of the last 18 months.
- `InflationProvider::compoundFactor()` as a pure function, with tests pinned to an independent Python calculation.

### Files Modified
- `database/migrations/018_inflation_monthly_series.sql` — new table and seed
- `includes/InflationProvider.php` — series read/write, `compoundFactor()`
- `includes/Portfolio.php` — monthly target for ENAG and TÜİK, annual fallback
- `portfolio.php`, `assets/css/style.css` — TÜİK line and series note on the inflation card
- `admin.php` — monthly series form and table
- `locales/tr.php`, `locales/en.php` — new strings
- `tests/run.php` — 14 new cases

## [1.13.9] - 2026-10-09

### Added
- **Albaraka Türk rates now come straight from the bank** (`https://www.albaraka.com.tr/tr/doviz-kurlari`) instead of the `kur.doviz.com` mirror, and the bank is active by default. New `AlbarakaTurk` scraper reads the ISO code from the parentheses in each row label, so no Turkish-name map is needed. The page has buy/sell only, so `change` is always null. 23 rows parse today; `BHD` and `IQD` are dropped by `saveRates` because they are not in `currencies`.
- The page's first header row is `Son Güncelleme: <timestamp>`. The base table hash includes every `thead th`, which would flag a "table changed" on every cron run and reset the per-hash OpenRouter cooldown. `AlbarakaTurk` overrides `computeTableHashFromXPath()` to skip `colspan` headers, so the hash only covers the column names.

### Files Modified
- `banks/AlbarakaTurk.php` — new scraper
- `database/migrations/017_albaraka_direct_scraper.sql` — repoints the existing `albaraka-turk` row (from 005, `DovizComScraper`, inactive) to the new scraper and activates it; clears the stale `table_hash`
- `database/database.sql` — seed row matches the migration
- `.github/workflows/deploy.yml`, `config.sample.php`, `config.docker.php` — `albaraka.com.tr` added to `SCRAPE_ALLOWED_HOSTS`

## [1.13.8] - 2026-08-21

### Fixed
- **The `Secure` cookie flag would silently disappear if Cloudflare is ever switched to Flexible SSL.** Every cookie in the app (`PHPSESSID`, `cybokron_remember`, `cybokron_locale`) decided `Secure` from `$_SERVER['HTTPS']` alone, which only reflects the CDN-to-origin hop. Production is on Full/Strict today, so that hop is TLS and `HTTPS` is set — but a future switch to Flexible makes that hop plain HTTP, and `HTTPS` goes empty with no error, even though the browser is still talking HTTPS to Cloudflare. New `requestIsHttps()` helper also checks `X-Forwarded-Proto` and Cloudflare's `CF-Visitor` header, both of which describe the visitor's original scheme regardless of the CDN-to-origin hop. These headers are attacker-controllable on a request that bypasses the CDN entirely, but that can only push the result toward `true` — the failure mode is a `Secure` cookie the browser then refuses to store over a genuinely plain-HTTP connection (visible breakage), never a cookie sent without `Secure` that needed it. Applied to all 5 call sites (session cookie, HSTS header, locale cookie, remember-me issue and clear).

### Files Modified
- `includes/helpers.php` — new `requestIsHttps()` helper, applied to the session cookie, HSTS header and locale cookie
- `includes/Auth.php` — remember-me cookie issue and clear now use `requestIsHttps()`
- `tests/run.php` — 11 new cases; confirmed to actually fail when the `X-Forwarded-Proto` branch is removed

## [1.13.7] - 2026-08-20

### Changed
- **Removed dead code from the cron deploy step** — `MAIN_CRON` and `CLEANUP_CRON` were assigned and never read. They mirrored the crontab entries defined further down in the heredoc, so they read like the source of truth while having no effect; a later edit to one and not the other would have been silently misleading. No behaviour change: the two real crontab lines and the verification loop are untouched.

### Files Modified
- `.github/workflows/deploy.yml` — dropped 4 dead lines from the cron script (59 → 55 lines)

## [1.13.6] - 2026-08-20

### Fixed
- **Cron configuration still never reached production** — the retry added in 1.13.5 did not help: all three attempts were refused across 75 seconds of backoff, so the block lasts minutes, not seconds. The trigger is the connection *count*, not timing — the deploy opens six SSH connections in about six seconds and the host refuses from the sixth onward. Every ssh/rsync call in the job now shares a single TCP connection via OpenSSH multiplexing (`ControlMaster=auto`, `ControlPath=/tmp/cybokron-ssh-%C`, `ControlPersist=300`), taking the deploy from six connections to one. The retry loop stays as a safety net, and the unconditional 15-second wait from 1.13.5 is gone since it no longer buys anything.

  The 1.13.5 warning annotation did its job — it is what made this visible instead of a buried `exit 255`.

### Files Modified
- `.github/workflows/deploy.yml` — job-level `SSH_MUX`, applied to all six ssh/rsync invocations

## [1.13.5] - 2026-08-20

### Fixed
- **Cron configuration never reached production** — the "Configure cron jobs" deploy step failed with `ssh: connect to host *** port 22: Connection refused` on every run. It is the sixth SSH connection in about six seconds and the host's brute-force protection refuses it at the TCP level, while all five earlier steps (backup, rsync, post-deploy setup, error log, migrations) succeed on the same key and port. Because the step is `continue-on-error: true` the run still reported success, so the failure had been passing unnoticed since at least v1.13.2. The remote script is now sent from a file and retried up to 3 times with backoff after letting the throttle window pass. A cron hiccup still cannot block a deploy, but it now raises a `::warning::` annotation on the run instead of a buried error.

  Nothing was broken in production as a result: the crontab was installed previously and the failing step could not modify it. The risk was silent drift — changes under `cron/` would not have been applied.

### Files Modified
- `.github/workflows/deploy.yml` — cron step wrapped in a retry loop; the 59-line remote script is unchanged

## [1.13.4] - 2026-08-20

### Fixed
- **Static asset changes took up to a week to reach browsers** — JS files were referenced by plain filename while being served with `Cache-Control: max-age=604800`, which Cloudflare honours. A deployed JS change therefore sat behind the CDN cache for days. Found while verifying 1.13.3: `sw.js?v=4` came back `cf-cache-status: HIT`, `age: 159497`, `last-modified: 2026-02-14` — the edge was still serving February's worker, so the 1.13.3 service-worker fix could not reach any client. New `assetUrl()` helper appends `filemtime` so every revision gets its own URL; applied to all 11 local script/stylesheet references. `currency-icons.css` had no cache-buster at all and now has one.
- **Service worker registration version was stale** — `bootstrap.js` registered `sw.js?v=4`. `updateViaCache: 'none'` only bypasses the *browser's* HTTP cache; the CDN still serves the old file for an unchanged URL, so the query has to change for a new worker to install. Bumped to `?v=5` to match `CACHE_NAME`, with a comment recording that the two must move together.
- **`leverage.js` was never cacheable** — its cache-buster was `?v=<?= time() ?>`, giving a fresh URL on every page load. Now uses `assetUrl()`, so it caches until the file actually changes.

### Files Modified
- `includes/helpers.php` — new `assetUrl()` helper
- `assets/js/bootstrap.js` — service worker registration bumped to `?v=5`
- `index.php`, `includes/header.php`, `portfolio.php`, `leverage.php`, `observability.php` — asset references routed through `assetUrl()`

## [1.13.3] - 2026-08-20

### Fixed
- **"Remember me" logged users out after a few hours** — `Auth::loginFromRememberToken()` deleted the token row and immediately issued a replacement. Because requests that carry the same cookie arrive concurrently (a page navigation next to the 5-minute rate poll, several tabs, the PWA precache), only one could win the rotation; every sibling found no row, failed to authenticate and rendered a logged-out page — and on `portfolio.php` was redirected to `login.php`. The outgoing token now stays valid for a 60-second grace window and exactly one request mints the replacement, so concurrent requests all authenticate and the browser is handed a single new cookie. Reproduced at 0/5 concurrent requests authenticating before the fix, 5/5 after.
- **Token pruning could evict a token still in use** — the "keep newest 4" cleanup ordered by `created_at`, which only has second granularity, so tokens minted in the same second tied and the retained set was arbitrary. Now orders by the monotonic `id` and keeps 5, leaving room for the predecessor sitting in its grace window.
- **Service worker cached authenticated pages** — the fetch handler stored every `.php` response, including signed-in dashboards, in a shared Cache Storage bucket, and `STATIC_ASSETS` precached `/`, `/index.php` and `/login.php`. That leaked one visit's markup into the next (a four-month-old signed-in `/leverage.php` snapshot was found in a live browser cache) and re-served stale "signed out" pages over valid sessions. The precache also fired several credentialed requests at once during install, which is one of the things that raced the token rotation. HTML/PHP responses are no longer cached; only static assets are, and navigations fall back to a state-free offline page. `CACHE_NAME` bumped to `cybokron-v5` so existing clients evict the old bucket.

### Files Modified
- `includes/Auth.php` — added `ROTATION_GRACE`, replaced the delete-then-reissue rotation with a guarded atomic `UPDATE` claim, made token pruning deterministic
- `sw.js` — static assets only, no HTML/PHP caching, offline fallback page, cache version bump
- `tests/integration/remember_me_race.php` — new manual regression test for concurrent recovery (not run by CI; needs a live server and database)

## [1.13.2] - 2026-02-26

### Fixed
- **metals.dev API integration** — fixed timeseries response parsing to handle actual nested format (`rates.date.metals.{metal}`), added USD/troy oz to TRY/gram conversion using local USD/TRY rate (API ignores `base=TRY` parameter), added 30-day chunking for requests exceeding API's date range limit, added `getUsdTryRate()` helper

### Added
*The four items below merged on 2026-06-16 without a version bump — `VERSION` stayed at 1.13.2 until 1.13.3, so they are documented here retroactively rather than under a version number that was never cut.*

- **Physical gold tracking (Harem)** — `HaremAltinScraper` reads `altin.doviz.com/harem`'s socket-bound bid/ask cells instead of misusing XAU (ounce spot) for physical holdings. New `GRAMALTIN` and `BILEZIK22` currencies, "Harem Fiziki Altın" bank source.
- **Buy/sell split for portfolio value & P/L** — `Portfolio::getSummary()` now also returns bid-based `total_value_buy`, `profit_loss_buy`, `profit_percent_buy` (real liquidation value) alongside the existing ask-based figures. `portfolio.php` shows both as separate cards (buy primary); the `index.php` widget mirrors it.
- **Buy/sell split for the K/Z% table column** — the portfolio table now shows both `profit_percent_buy` (primary) and the existing `profit_percent` per row.
- **Inflation-protected target value** — shows the nominal TRY the portfolio must reach in 1 year so the invested principal doesn't lose real value to inflation (`total_cost * (1 + annual_rate)`). New `InflationProvider` (settings-backed), migration for `inflation_annual_rate`/`source`/`locked`, admin manual-rate entry (ENAG) with lock, cards on `portfolio.php` and `index.php`. Rate is manual; auto-scrape from enagrup.org deferred (unreachable/525 at the time).

### Files Added
- `banks/HaremAltinScraper.php`
- `includes/InflationProvider.php`
- `database/migrations/015_add_physical_gold.sql`, `database/migrations/016_add_inflation_settings.sql`

### Files Modified
- `includes/BacktestEngine.php` — rewritten `fetchFromMetalsDev()`, added `splitDateRange()` and `getUsdTryRate()`
- `includes/Portfolio.php` — buy-side summary fields
- `includes/helpers.php` — inflation helper wiring
- `index.php`, `portfolio.php` — buy/sell split cards + table column, inflation target cards
- `admin.php` — inflation rate manual-entry form with lock
- `config.sample.php`, `.github/workflows/deploy.yml` — allow `altin.doviz.com` in `SCRAPE_ALLOWED_HOSTS`
- `locales/tr.php`, `locales/en.php` — new labels for both features (`{{...}}` placeholder fix included)

## [1.13.1] - 2026-02-26

### Added
- **Glossary modal** — clickable "Terimler" button on leverage page opens an accordion-style glossary explaining 15 key terms (leverage, reference price, thresholds, trailing stop, backtest, AI analysis, signals, cooldown, direction lock, webhook, source type) in plain language. Uses native `<details>` elements. Full i18n support across all 5 languages (TR/EN/DE/FR/AR).

### Files Modified
- `leverage.php` — glossary button, modal HTML, CSS, JS
- `assets/js/leverage.js` — Escape key handler for glossary modal
- `locales/tr.php`, `en.php`, `de.php`, `fr.php`, `ar.php` — 32 new glossary keys each

## [1.13.0] - 2026-02-25

Leverage system major expansion — Telegram notifications, webhook dispatch, backtesting engine, trailing stop, weak thresholds, and weekly reports.

### Added
- **Telegram notifications** — `TelegramNotifier.php` sends leverage signals via Telegram Bot API with HTML formatting, encrypted bot token (AES-256-GCM), host validation
- **Webhook dispatch** — `LeverageWebhookDispatcher.php` sends signals to multiple endpoints with platform-specific payloads (generic JSON, Discord embeds, Slack blocks), HTTPS-only with SSRF protection
- **Backtesting engine** — `BacktestEngine.php` simulates rule signals against historical data from 3 sources: local rate_history, metals.dev API, exchangerate.host API
- **Trailing stop** — two modes per rule: auto (peak price tracking with high watermark) and threshold (drop from reference), configurable percentage
- **Weak thresholds** — early warning signals (`buy_threshold_weak`, `sell_threshold_weak`) that fire without AI analysis, cooldown, or reference update
- **Multi-channel dispatch** — `dispatchAllChannels()` in LeverageEngine sends to email + Telegram + webhook independently with per-channel error handling
- **Weekly leverage report** — `cron/weekly_leverage_report.php` sends 7-day signal summary email with HTML formatting
- **Admin panel settings** — 4 new sections: Telegram (token, chat ID, test button), Webhook (enable/disable), Backtesting (source select, 2 API keys), Weekly Report (enable, day selector)
- **Backtest UI** — modal with source/date range selection, summary cards (total return, max drawdown, win rate)
- **Webhook management UI** — CRUD table on leverage page for endpoint management
- **i18n** — 80+ new translation keys across all 5 languages (TR/EN/DE/FR/AR)

### Database
- New tables: `leverage_webhooks`, `leverage_backtests`
- `leverage_rules`: 6 new columns (trailing_stop_enabled, trailing_stop_type, trailing_stop_pct, peak_price, buy_threshold_weak, sell_threshold_weak)
- `leverage_history`: notification_channel expanded to VARCHAR(100), event_type ENUM expanded with weak_buy_signal, weak_sell_signal, trailing_stop_signal
- 10 new settings seed values

### Files Added
- `includes/TelegramNotifier.php`, `includes/LeverageWebhookDispatcher.php`, `includes/BacktestEngine.php`
- `cron/weekly_leverage_report.php`
- `database/migrations/014_leverage_enhancements.sql`

### Files Modified
- `includes/LeverageEngine.php` — trailing stop, weak threshold, multi-channel dispatch
- `leverage.php`, `assets/js/leverage.js` — trailing stop/backtest/webhook UI
- `admin.php` — 4 new settings sections
- `config.sample.php` — 7 new defines
- `locales/tr.php`, `en.php`, `de.php`, `fr.php`, `ar.php` — 80+ new keys each
- `cron/check_leverage.php` — new require_once for notification classes
- `database/database.sql` — fresh install schema updated

## [1.12.0] - 2026-02-25

Leverage system enhancements — automatic reference price cycling, enriched portfolio data in signal emails, full i18n for email templates, automated cron deployment.

### Added
- **Auto reference reset** — after a buy/sell signal triggers, reference price automatically resets to current price, enabling continuous buy→sell→buy circulation cycles without manual intervention
- **Enhanced portfolio info in emails** — signal emails now include total cost (₺), current value (₺), P/L amount (₺), P/L percentage, and position count alongside existing amount and average cost
- **Reference reset notice** — yellow info banner in signal emails notifying that reference has been auto-updated for the next cycle
- **Email i18n** — all hardcoded Turkish text in email templates replaced with `t()` locale keys; 21 email keys added to TR/EN, ~100 leverage keys added to DE/FR/AR locales
- **Automated cron deployment** — deploy pipeline now auto-configures cron jobs (adds `check_leverage.php` to chain or installs full crontab if missing)

### Fixed
- **Email encoding** — replaced HTML entities (`&gbreve;`, `&scedil;`, `&imath;`) with direct UTF-8 characters; added `<meta charset="UTF-8">` to email HTML wrapper
- **Database API** — fixed `Database::lastInsertId()` calls (method doesn't exist) to use `Database::insert()` return value
- **Deploy workflow** — added `LEVERAGE_*` and `SENDGRID_*` defines to config.php template, `SENDGRID_API_KEY` secret injection

### Files Modified
- `includes/LeverageEngine.php` — auto-reset logic, enriched `getPortfolioContext()`, updated email builders
- `locales/tr.php`, `locales/en.php`, `locales/de.php`, `locales/fr.php`, `locales/ar.php` — new email + leverage keys
- `.github/workflows/deploy.yml` — cron auto-configuration step

## [1.11.0] - 2026-02-25

AI-powered leverage tracking system — monitors precious metals, forex, and other assets against configurable buy/sell thresholds, triggers Gemini AI pre-analysis, and sends email signals via SendGrid.

### Added
- **Leverage rule engine** — define rules per currency (XAG, XAU, USD, etc.) with customizable buy/sell thresholds (default: -15%/+30% based on 3-year silver volatility analysis); supports portfolio group and tag scoping
- **AI pre-analysis** — when a threshold is breached, Gemini 3.1 Pro Preview (via OpenRouter) analyzes price trend, gold/silver ratio, portfolio position, and user strategy context; returns recommendation with confidence score
- **SendGrid email notifications** — HTML+text signal emails with price summary, AI recommendation, portfolio position, and rule details; multiple recipients configurable from admin panel
- **Leverage management page** (`leverage.php`) — summary cards, rule cards with visual progress bars (red=buy zone, gray=neutral, green=sell zone), create/edit modal, signal history table
- **Admin leverage settings** — AI model selection, SendGrid API key (AES-256-GCM encrypted), notification recipients, check interval, cooldown period, test email functionality
- **Cron job** (`cron/check_leverage.php`) — periodic rule evaluation with cooldown and direction-aware repeat prevention
- **Navigation link** — "Kaldıraç" menu item in header (admin-only, desktop + mobile)
- **Database tables** — `leverage_rules` and `leverage_history` with settings seed (migration 013)
- **Localization** — Turkish and English translations for all leverage UI elements

### Security
- SendGrid API key encrypted at rest (AES-256-GCM, same pattern as OpenRouter key)
- SendGrid host allowlist validation (`SENDGRID_ALLOWED_HOSTS`)
- Strategy context isolated in `<user_context>` block with 500-char limit and control character stripping
- Email recipient validation (FILTER_VALIDATE_EMAIL, max 10 recipients)
- CSRF protection on all leverage POST actions

### Files Added
- `includes/LeverageEngine.php`, `includes/SendGridMailer.php`
- `leverage.php`, `assets/js/leverage.js`
- `cron/check_leverage.php`
- `database/migrations/013_leverage.sql`

### Files Modified
- `includes/header.php`, `admin.php`
- `config.sample.php`, `locales/tr.php`, `locales/en.php`
- `database/database.sql`

## [1.10.12] - 2026-02-18

Fullwidth layout toggle — users can switch between normal (1200px) and fullwidth (100%) container layout across all pages.

### Added
- **Fullwidth layout toggle** — header button (desktop + mobile) to switch `.container` max-width between 1200px and 100% with smooth 0.35s CSS transition
- **Layout persistence** — user preference saved in `localStorage('cybokron_layout')` and restored on page load with flash-prevention inline script
- **Admin layout default** — admin panel toggle to set default layout mode (`fullwidth` / `normal`) for new visitors via `layout_fullwidth_default` setting
- **`isFullwidthDefault()` helper** — cached DB lookup for server-side default, follows `isSiteNoindex()` pattern
- **Flash-prevention script** — inline `<script>` in all 5 pages reads localStorage + falls back to `data-layout-default` attribute to prevent layout shift
- **Localization** — 10 new translation keys across all 5 languages (TR, EN, DE, FR, AR)
- **Accessibility** — `aria-pressed` state on toggle buttons, `aria-label` on both desktop and mobile variants
- **Login page protection** — CSS specificity guard ensures `.login-container` max-width (400px) is never overridden by fullwidth rule

### Files Changed
- `assets/js/layout.js` (new), `assets/css/style.css`, `includes/helpers.php`, `includes/header.php`
- `index.php`, `portfolio.php`, `admin.php`, `observability.php`, `openrouter.php`
- `locales/tr.php`, `locales/en.php`, `locales/de.php`, `locales/fr.php`, `locales/ar.php`

## [1.10.11] - 2026-02-17

Currency totals per filter — shows total native amounts (XAU, XAG, etc.) when a group or tag filter is active.

### Features
- **Currency totals strip** — when filtering by group or tag, a new strip displays total amounts per currency code (e.g. "XAU 58.8200 Altın", "XAG 67.6300 Gümüş") with color-coded chips for precious metals, crypto, and fiat
- **Tag analytics strip** — selecting a tag filter now shows cost, current value, and profit/loss summary (matching the existing group analytics strip)
- **Mixed group support** — groups containing multiple currency types show each currency total separately (e.g. gold and silver chips side by side)

### Localization
- Added `portfolio.analytics.currency_totals` translation key in all 5 languages (TR, EN, DE, FR, AR)

## [1.10.10] - 2026-02-15

Security hardening v4 — CSP nonce system, strict ownership enforcement, schema integrity, and defense-in-depth improvements.

### Security Fixes
- **CSP nonce for inline scripts** — Replaced `unsafe-inline` in `script-src` with per-request nonce (`getCspNonce()`); all inline `<script>` tags across index.php, portfolio.php, admin.php, openrouter.php, observability.php, and includes/header.php now carry nonce attributes
- **Strict goal source ownership** — `addGoalSource()` now requires `user_id = ?` match (removed `user_id IS NULL OR` fallback) to prevent cross-user source linking
- **Icon MIME sniffing prevention** — `icon.php` now sends `X-Content-Type-Options: nosniff` header
- **HTML parser error suppression removed** — `Scraper.php` replaced `@loadHTML` with `libxml_use_internal_errors()` pattern for proper error handling
- **Updater file backup** — `Updater.php` now copies current files to backup directory before overwriting during updates

### Schema & Migrations
- `portfolio_groups.user_id`, `portfolio_tags.user_id`, `portfolio_goals.user_id` changed from `DEFAULT NULL` to `NOT NULL` in fresh schema
- Migration `012_remember_tokens_and_user_id.sql` extended to enforce `NOT NULL` on all four ownership tables (portfolio, portfolio_groups, portfolio_tags, portfolio_goals)

## [1.10.9] - 2026-02-15

Addresses remaining PR #25 findings: Remember Me token system, idempotent updates, statement cache limit, portfolio ownership enforcement.

### Security Fixes
- **Secure Remember Me** — Replaced session-cookie-extension approach with proper `selector:validator` token system stored in `remember_tokens` table; tokens hashed with SHA-256, rotated on each use, invalidated on logout; theft detection wipes all user tokens
- **portfolio.user_id NOT NULL** — Portfolio table now enforces `user_id NOT NULL` with `ON DELETE CASCADE`; migration assigns orphaned NULL rows to admin user before schema change

### Bug Fixes
- **Update API idempotent** — `Portfolio::update()`, `updateGroup()`, `updateTag()` now return `true` when row exists but data is unchanged (MySQL returns 0 affected rows for identical updates); existence check before update prevents false 404s
- **Statement cache bounded** — `Database::prepare()` cache limited to 100 entries with FIFO eviction (25% purge), preventing memory growth in long-running CLI scripts

### Schema & Migrations
- New table: `remember_tokens` (selector/validator token pairs with expiry)
- Migration `012_remember_tokens_and_user_id.sql`
- Fresh schema: `portfolio.user_id` changed from `DEFAULT NULL` to `NOT NULL`, FK changed from `ON DELETE SET NULL` to `ON DELETE CASCADE`

## [1.10.8] - 2026-02-15

Security hardening v3 — addresses remaining audit findings and PR #25 analysis (Jules AI, Codex).

### Security Fixes
- **CSRF token rotation** — Token is regenerated after each successful POST verification, preventing replay attacks
- **API key encryption at rest** — OpenRouter API key stored encrypted (AES-256-GCM) in database settings instead of plaintext; backwards-compatible decryption for existing plaintext values
- **Env hash validation** — `update_admin_password.php` now validates bcrypt prefix (`$2y$`/`$2b$`/`$2a$`) before accepting ADMIN_HASH, rejecting arbitrary strings
- **Logout cookie expiry** — `Auth::logout()` now explicitly expires the session cookie via `setcookie()` to clear it from the browser
- **Repair rate limit hardened** — `api_repair_stream.php` now uses IP-based rate limiting (`enforceIpRateLimit`) instead of session-only, preventing bypass via session cycling
- **Translation XSS prevention** — `t()` function now HTML-escapes replacement values to prevent injection through user-controllable parameters

### Bug Fixes
- **Cron race condition** — `cron/update_rates.php` now uses `flock(LOCK_EX|LOCK_NB)` to prevent concurrent execution when cron interval is shorter than execution time

### Configuration
- `config.sample.php` now defaults APP_URL to `https://` instead of `http://`

## [1.10.7] - 2026-02-15

Security hardening based on Codex AI v2 audit — 10 fixes across authentication, SSRF, authorization, and schema integrity.

### Critical Fixes
- Fix Basic Auth fail-open: bind DB user to session after credential verification, return false when user not found in database
- Fix catch-all hard-delete in `Portfolio::delete()`: only fall back to hard-delete when `deleted_at` column is missing (schema mismatch), rethrow all other exceptions
- Block SSRF via private/reserved IP addresses on webhook URLs — new `isPrivateOrReservedHost()` helper with DNS resolution and `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` validation

### High Fixes
- Add brute-force throttling to Basic Auth: `enforceIpRateLimit('basic_auth', 10, 300)` on all 3 auth entry points (`requirePortfolioAccessForWeb`, `requirePortfolioAccessForApi`, `requireAuthenticatedApiUser`)
- Add goal source ownership validation in `addGoalSource()`: verify source entity exists and belongs to current user before linking (group→portfolio_groups, tag→portfolio_tags, item→portfolio)

### Medium Fixes
- Remove placeholder password hash from `database.sql` seed data — admin user created exclusively by `update_admin_password.php` with proper bcrypt hash
- Auto-delete plaintext password temp files (`.admin_password.tmp`, `.admin_hash.tmp`) after hashing in `update_admin_password.php`
- Fix goal `target_value` precision mismatch: `DECIMAL(18,2)` → `DECIMAL(18,6)` to match other decimal columns

### Schema & Migrations
- Make migration `008_schema_integrity_fixes.sql` idempotent with `information_schema` existence checks (safe to re-run)
- Fix hardcoded `user_id=1` and `group_id=1` in migrations 001/002 — replaced with dynamic subqueries
- New migration: `011_goal_target_precision.sql`

## [1.10.6] - 2026-02-15

Security hardening based on AI-assisted code review (Codex, Claude Code, Jules AI).

### Security Fixes
- **Basic Auth identity binding** — `verifyPortfolioAuthCredentials()` now binds the authenticated user to the session, preventing `Auth::id()` from returning NULL on write operations
- **Session revalidation** — `Auth::check()` revalidates user against database every 5 minutes, revoking access for deactivated or demoted users
- **Ownership query hardening** — Removed 19 instances of `user_id IS NULL OR user_id = ?` pattern across `Portfolio.php` that could expose NULL-owned records to all users
- **Goal edit return value check** — `Portfolio::updateGoal()` return value is now checked; throws exception on failure
- **Admin JS injection fix** — Replaced raw PHP string interpolation with `json_encode()` in 10 admin.php JS strings to prevent apostrophe injection from locale translations
- **getAllItemTags() user scoping** — Tag mapping query now filters by current user and excludes soft-deleted items

### Database
- Added `fk_alerts_user` foreign key constraint on `alerts.user_id` → `users.id`
- Added composite index `idx_portfolio_user_deleted` on `portfolio(user_id, deleted_at)`
- Fixed admin user seed comment (removed plain-text password reference)
- Migration `010_security_hardening.sql`

### Improvements
- `migrate.php` admin password seeding now uses `CYBOKRON_ADMIN_PASSWORD` env var or generates a random 32-char hex password

### Localization
- Added `portfolio.goals.update_failed` translation key across all 5 languages (TR, EN, DE, FR, AR)

## [1.10.5] - 2026-02-15

Fix theme flash (FOUC) on page load.

### Bug Fixes
- Fix brief dark mode flash when light mode is active on page refresh
- Add blocking inline script before CSS in all pages to read theme preference from `localStorage` and set `data-theme` attribute immediately
- Affected pages: index, portfolio, admin, observability, openrouter

## [1.10.4] - 2026-02-15

Add "Remember me for 30 days" checkbox to login form.

### Authentication
- New "Remember me" checkbox on login form extends session cookie to 30 days
- `Auth::login()` accepts `$remember` parameter to set extended cookie lifetime
- Session `gc_maxlifetime` and cookie expiry set to 30 days when checked
- Secure cookie attributes: `httponly`, `samesite=Lax`, auto-detect `secure` flag

### Localization
- Added `auth.remember_me` translation key across all 5 languages (TR, EN, DE, FR, AR)

### UI
- Styled `.remember-me` checkbox group with flex layout and cursor pointer

## [1.10.3] - 2026-02-15

Production timezone consistency and goal card UX refinements.

### Timezone Consistency
- Set MySQL session timezone on connection using `APP_TIMEZONE` offset
- Fix observability mismatch where `Son Loglar` could appear 9 hours behind `Son Scrape` on non-Istanbul servers

### Goal Card UX
- Show effective deposit rate, elapsed days, and deposit current value on goal cards
- Improve deposit comparison card layout and translations across TR/EN/DE/FR/AR locales

## [1.10.2] - 2026-02-15

Admin toggle and calculation info for deposit comparison.

### Deposit Comparison Toggle
- Enable/disable deposit interest comparison from admin panel
- Toggle button on deposit card header with active/disabled badge
- Rate input and save button disabled when feature is off
- Portfolio goal cards respect the toggle setting

### Calculation Info Box
- Added info box in admin deposit card explaining the compound interest formula
- Shows: Cost x (1 + Rate/100) ^ (Days/365) per asset, summed across all items
- Mentions per-goal rate override capability

### Localization
- 8 new translation keys across all 5 languages (TR, EN, DE, FR, AR)

## [1.10.1] - 2026-02-15

Per-goal deposit interest rate override.

### Per-Goal Deposit Rate Override
- Each goal can now have its own deposit interest rate (overrides admin default)
- New `deposit_rate` column on `portfolio_goals` table (NULL = use admin default)
- Deposit rate input field on both goal add and edit forms with placeholder showing admin default
- `computeGoalProgress()` uses per-goal rate when set, falls back to admin default
- Migration `009_add_goal_deposit_rate.sql`

### Localization
- 2 new translation keys across all 5 languages (TR, EN, DE, FR, AR)
- `deposit_rate_label` and `deposit_rate_placeholder` strings

## [1.10.0] - 2026-02-15

Goal deposit interest comparison and edit form UI improvements.

### Deposit Interest Comparison
- Each goal card now shows "what if this money was in a deposit account?" comparison
- Compound interest calculation from each item's buy date to today
- Admin-configurable annual net deposit interest rate (default 40%)
- New admin panel card for deposit rate setting with validation (0-200%)
- Color-coded comparison: green when portfolio outperforms deposit, red when deposit wins
- Diff display limited to value/cost goals where currency units match (TRY)

### Goal Edit Form UI
- Improved goal edit form padding and spacing (20px padding, background, border-radius)
- Wider grid columns in 4-column layout (minmax 200px)
- Better action button spacing with separator border
- Dashed border separator for sources section in edit mode
- Increased gap values in edit form grid

### Localization
- 7 new translation keys across all 5 languages (TR, EN, DE, FR, AR)
- Admin deposit rate labels and portfolio comparison strings

## [1.9.2] - 2026-02-14

Additional security hardening based on PR #24 codebase analysis report.

### Critical Fixes
- Enforce authentication on all API write operations regardless of AUTH_REQUIRE_PORTFOLIO setting
- Fix unauthenticated alerts access — require login, return empty array for anonymous users

### High Fixes
- Fix Local File Inclusion (LFI) risk in loadBankScraper — alphanumeric class name validation + realpath() path traversal check
- Fix CAGR calculation overflow — require minimum 30-day holding period to prevent extreme exponents
- Add email validation (filter_var) in AlertChecker before sending

## [1.9.1] - 2026-02-14

Security hardening based on consolidated audit across the PHP codebase.

### Critical Fixes
- Fix broken object-level authorization (IDOR) on tag/group assignment — ownership checks on assignTag, removeTag, bulkAssignGroup, and group_id in add/update
- Fix IDOR in goal_progress API — owner-scoped getGoal and getAllGoalSources methods
- Fix SSRF via alert webhook URLs — HTTPS-only enforcement + CURLOPT_PROTOCOLS on AlertChecker, WebhookDispatcher, and Turnstile
- Validate webhook URL on alert creation to prevent stored SSRF

### High Fixes
- Harden login redirect with strict allowlist regex (blocks backslash, absolute path, and crafted payloads)
- Fix XSS on CSRF token output in rate update form (htmlspecialchars)
- Add input validation on admin settings (normalizeBankSlug, normalizeCurrencyCode, API key format/length)

### Medium Fixes
- Fix non-admin alert scope — strict user_id scoping instead of including global rows
- Fix repair endpoints for generic scraper banks — pass full bank row to loadBankScraper
- Fix goal mutation false-positive success (>= 0 changed to > 0)
- Add SQL column whitelist for currencies name field

### Schema Integrity
- Add foreign keys on portfolio_tags.user_id, portfolio_goals.user_id, repair_configs.bank_id, repair_logs.bank_id
- Add INDEX on alerts.user_id for user-scoped queries
- Remove 4 redundant duplicate indexes (idx_username, idx_slug, idx_code, idx_bank_currency)
- New migration: 008_schema_integrity_fixes.sql

### Other
- Remove hardcoded ServBay PHP binary path — use PHP_BINARY
- Add periodic stale file cleanup to file-based rate limiter

## [1.9.0] - 2026-02-14

Live repair progress tracker with real-time SSE streaming and responsive observability redesign.

### Live Repair Tracker
- New SSE endpoint (`api_repair_stream.php`) streams self-healing pipeline steps in real-time
- Progress callback mechanism in `ScraperAutoRepair` emits step-by-step events (fetch_html, check_enabled, cooldown, generate_config, validate, save, commit, complete)
- Stepper/timeline UI with animated status icons (pending, spinner, success/error)
- `Scraper::prepareRepairContext()` public API for SSE endpoint to access HTML fetch + hash without Reflection
- Admin auth + CSRF + rate limit (5/min) security on SSE endpoint

### Observability UI/UX Redesign
- Complete responsive redesign of `observability.php` with card-based section layout
- Section icons (stats, healing, live, logs) with gradient backgrounds
- Sub-panels for self-healing area (active configs, repair logs, manual trigger)
- Mobile (640px and below): tables transform to card view using `data-label` attribute pattern
- Tablet (641-900px) and desktop (901px+) responsive breakpoints
- New `assets/css/observability.css` stylesheet (~400 lines)
- Manual trigger buttons with bank emoji icons and hover states

### Localization
- 17 new `repair.*` translation keys across all 5 languages (TR, EN, DE, FR, AR)

## [1.8.0] - 2026-02-14

Autonomous self-healing scraper system with AI-powered configuration recovery.

### Self-Healing Pipeline
- New `ScraperAutoRepair` class detects broken scraper configs and auto-recovers via OpenRouter AI
- Pipeline: detect failure, fetch HTML, generate new config via AI, validate, save, commit to GitHub
- Cooldown management prevents repeated API calls for the same table hash
- Detailed step logging with duration tracking for each pipeline phase
- GitHub auto-commit of repaired configs via Personal Access Token

### Scraper Improvements
- `DunyaKatilimScraper` returns empty array instead of throwing on parse failure (enables self-healing trigger)
- Table change detection with SHA-256 hash comparison

### Observability Integration
- Repair history logs displayed in observability panel
- Active repair configurations listed with bank/status/timestamp
- Manual repair trigger buttons per bank with CSRF protection

### CI/CD
- Deploy workflow updated with `CYBOKRON_GITHUB_PAT` secret for self-healing GitHub commits

## [1.7.4] - 2026-02-14

Fix cache persistence and dark mode header rendering.

### Cache
- Add `Cache-Control: no-cache, must-revalidate` header for HTML pages to prevent browser/proxy caching
- Service Worker registration with `updateViaCache: 'none'` and version query parameter to force update checks
- Bump SW cache to `cybokron-v4`

### Dark Mode
- Add `--surface-rgb` CSS variable for proper header glass-morphism transparency in dark mode

## [1.7.3] - 2026-02-14

Kapalicarsi scraper fix, Service Worker cache improvements, and admin cache management.

### Bug Fixes
- Fix DovizComScraper targeting wrong table on multi-table pages (kur.doviz.com)
- Kapalicarsi now correctly scrapes 19 currency rates from kur.doviz.com

### Service Worker
- Change from cache-first to network-first strategy
- Bump cache version to `cybokron-v3`
- Add `CLEAR_CACHE` message listener for admin-triggered cache clearing

### Admin Panel
- Add "Clear Cache" button in System Health section
- Cache clear button with visual feedback (loading, success, reset)

## [1.7.2] - 2026-02-14

Header UI/UX redesign, bank toggle fix, and portfolio rate update button.

### Header Redesign
- Complete header rewrite with glass-morphism design and centered pill-group navigation
- Language switcher changed from inline pills to dropdown menu with animation
- Separate mobile menu overlay with nav links, language row, and action buttons
- Consistent header across all pages
- Responsive: brand text hidden at 1100px, full mobile menu at 900px

### Bug Fixes
- Fix bank/currency toggle not saving
- Add success messages for bank and currency toggle operations

### Portfolio
- Add manual rate update button to portfolio page (admin only)

## [1.7.1] - 2026-02-14

Bug fixes for admin panel settings and version display on production.

### Admin Panel Fixes
- Fix widget drag-drop not saving
- All admin settings verified working

### Version Display
- Add `getAppVersion()` helper with VERSION file + database fallback
- Replace all `file_get_contents('VERSION')` calls across 7 files

### UI/UX
- Redesign Groups and Tags sections with grid layouts, card styling, and hover-reveal actions
- Redesign Portfolio table with sticky headers, zebra striping, gradient accents, and card wrapper
- Responsive breakpoints for tablet (768px) and mobile (480px)

## [1.7.0] - 2026-02-14

Goal period filtering and deadline tracking for portfolio goals.

### Goal Period Filter
- New period dropdown on goal cards: 7d, 14d, 1m, 3m, 6m, 9m, 1y, custom range
- AJAX-powered progress recalculation via `goal_progress` API endpoint
- Period filter respects goal sources (groups, tags, individual items)

### Goal Deadlines
- Optional deadline field on goals with preset shortcuts (1m, 3m, 6m, 9m, 1y) or custom date
- Remaining time display on goal cards
- Deadline stored in `goal_deadline` column on `portfolio_goals` table

### Bug Fixes
- Fix 401 auth error on goal period AJAX calls
- Sync `database/database.sql` schema with actual DB

### Localization
- 20 new translation keys for period and deadline in all 5 languages (TR, EN, DE, AR, FR)

## [1.6.1] - 2026-02-14

SEO controls, data retention settings, and localization completeness.

### Admin SEO Settings
- noindex toggle in admin panel
- Per-page SEO description meta tags for all public pages

### Data Retention
- Configurable rate history retention period in admin panel (months/years)
- Settings persisted in DB, consumed by cleanup cron

### Localization
- SEO description keys and data retention keys added across all 5 languages

## [1.5.5] - 2026-02-14

Security hardening based on consolidated audit from Codex, Claude Code, and Jules AI.

### Critical Fixes
- Fix CSRF bypass on all goal mutations
- Fix IDOR on goal operations
- Add admin auth guard on index.php rate update action

### High Fixes
- Fix destructive side effects in deleteGroup/deleteTag
- Fix stored XSS in goal source builder
- Hide error output from users

### Medium Fixes
- Fix race condition in tag assignment
- Add CSV formula injection protection
- Update database.sql with all migrated columns

## [1.5.4] - 2026-02-13

Security, performance, and accessibility improvements.

### Security
- Fix IDOR vulnerability in alerts API
- User-scoped WHERE clauses added to alerts endpoints

### Performance
- Optimize `computeGoalProgress()` from O(N*M) to O(N+M) using hash map pre-indexing

### Accessibility
- Add `aria-label` attributes to all icon-only buttons

## [1.5.3] - 2026-02-13

Goal favorites and client-side filtering for the Goals tab.

### Portfolio Goals
- Star/unstar goals to mark favorites
- New `is_favorite` column on `portfolio_goals` with DB index

### Goal Filtering
- New filter bar above the goals list with pill-style toggle buttons
- Filter by: Favorites, Source Type (Group / Tag), Currency

## [1.5.2] - 2026-02-13

Security hardening, accessibility improvements, and performance optimizations.

### Security
- Added CSRF token validation to login form
- Converted logout from GET to POST with CSRF protection
- Added explicit SSL verification to webhook and alert curl calls

### Performance
- Fixed N+1 query issue in OpenRouter panel
- Added `defer` attribute to all script tags
- Lazy-loaded heavy includes

## [1.5.1] - 2026-02-13

Admin panel improvements: editable OpenRouter settings and redesigned system configuration UI.

### Admin OpenRouter Settings
- API key and model editable from admin panel (password field with show/hide toggle)
- DB-backed API key resolution: database value takes priority over config.php constant
- Key source indicator shows whether API key comes from DB, config.php, or is not configured
- Default model `z-ai/glm-5` pre-filled, validated with regex before save

### System Configuration Redesign
- Replaced flat key-value grid with themed card layout (6 sections: Security, Scraping, Market Hours, Notifications, API Limits, System)
- Human-readable localized labels instead of raw PHP constant names
- Color-coded status indicators with icons per section
- Responsive grid (3→2→1 columns)

### Localization
- Added 40+ translation keys for config labels, day names, and OpenRouter settings in Turkish and English

## [1.5.0] - 2026-02-13

OpenRouter AI management, model tuning, and admin observability.

### OpenRouter AI Management Panel
- New `openrouter.php` admin page with connection testing, model management, per-bank AI repair statistics, and table change logs
- Live connection test with response time measurement against OpenRouter API
- Model switching from admin UI (DB-backed, no code edits needed)
- Per-bank AI repair cards showing last call time, cooldown status, and extracted rate counts

### AI Repair Tuning
- Increased `OPENROUTER_AI_MAX_TOKENS` from 600 to 4000 for GLM-5 reasoning model compatibility
- Increased `OPENROUTER_AI_TIMEOUT_SECONDS` from 25 to 60 to accommodate reasoning token generation
- GLM-5 now successfully extracts 14/14 currency rates from Dünya Katılım

### Pipeline & Deployment
- Added `OPENROUTER_API_KEY` to GitHub Actions deploy pipeline with secret injection
- Config template placeholder + sed replacement for production API key

### Navigation & UI
- Added OpenRouter AI link in header navigation and admin footer
- New `assets/css/openrouter.css` with responsive card layout and status indicators

### Localization
- Added 36 OpenRouter-related translation keys for Turkish and English

## [1.4.0] - 2026-02-13

Admin UX, homepage configurability, expanded bank coverage, and production deployment automation.

### New Features
- Added İş Bankası scraper (`banks/IsBank.php`) and integrated additional currency icon assets
- Added manual "Update Rates Now" action on both `admin.php` and `index.php`
- Added homepage visibility toggle and drag-drop custom ordering for rates (`show_on_homepage`, `display_order`)
- Added default bank and chart default settings managed in admin and consumed by homepage widgets
- Added widget layout persistence (visibility + order) through settings-backed configuration
- Added shared header include and broader UI refresh across rates, portfolio, login, and observability screens
- Added Cloudflare Turnstile CAPTCHA on login page (managed mode)
- Added automated CI/CD pipeline with backup, migration, and rollback support

### API / Portfolio
- Extended portfolio update endpoint to accept `bank_slug` updates
- Expanded portfolio model capabilities around grouping metadata and edit flows

### Database
- Added `rates.show_on_homepage` and `rates.display_order` columns with indexes
- Consolidated schema into single `database/database.sql` for fresh installs
- Migration system (`database/migrator.php`) with `schema_migrations` tracking table

## [1.3.1] - 2026

Localization completeness and stability fixes.

### Localization & UX
- Localized API error/success payloads and endpoint descriptions through i18n keys
- Expanded translation coverage across Turkish, English, Arabic, German, and French
- Localized chart dataset labels, theme toggle accessibility labels, and CSV export headers
- Locale-aware number formatting improvements in portfolio analytics widgets

### Fixes
- Hardened login redirect validation against unsafe redirect targets
- Improved portfolio form error mapping with field-level localized validation messages
- Fixed dashboard mini-portfolio summary metrics (`total_value`, `profit_percent`)

## [1.3.0] - 2026

Initial public release with multi-bank scraping, portfolio tracking, authentication, RBAC, alerts, PWA support, Docker, and webhook integrations.

### Authentication & RBAC
- Session-based login (`login.php`, `Auth.php`)
- User table, admin/user roles
- Portfolio `user_id` scoping (admin sees all, users see own)
- Login rate limiting (brute-force protection)

### Multi-bank
- TCMB scraper (XML source: today.xml)
- 12 additional currencies (DKK, NOK, SEK, KWD, RON, RUB, etc.)

### Alerts
- Alerts table, cron checker (`check_alerts.php`)
- Email, Telegram, webhook channels
- API: `alerts`, `alerts_add`, `alerts_delete`

### Portfolio
- Edit form, soft delete (`deleted_at`)
- CSV export
- Analytics: distribution pie chart, annualized return

### Dashboard & UI
- Chart.js rate history
- Currency converter widget
- Top movers, mini portfolio summary
- Dark/Light theme toggle

### PWA
- `manifest.json`, service worker (`sw.js`)
- Offline cache, "Add to Home Screen"

### Admin & Observability
- Admin dashboard (`admin.php`) — bank/currency toggle, user list
- Observability panel (`observability.php`) — scrape logs, success rates

### Integrations
- Webhook dispatch on rate updates
- Signed update pipeline (`docs/SIGNED-UPDATE.md`, `generate_signature.php`)

### Other
- Docker: Dockerfile, docker-compose
- Localization: Arabic, German, French
- Extended test coverage
- Hardened API input validation and CSRF requirements for state-changing actions
- Scraper/page-fetch caching, currency lookup caching, and transaction-wrapped rate writes
