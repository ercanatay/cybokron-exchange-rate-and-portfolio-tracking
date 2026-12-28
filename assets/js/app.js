/**
 * Cybokron — home page: live rate refresh, sortable rate tables, update button.
 *
 * Fires "cybokron:rates" on document after new rates arrive; window.cybokronRates holds them.
 */
(function () {
    'use strict';

    const BASE_REFRESH_INTERVAL = 5 * 60 * 1000;
    const MAX_REFRESH_INTERVAL = 15 * 60 * 1000;
    const isTurkish = (document.documentElement.lang || 'tr').toLowerCase() === 'tr';
    const numberLocale = isTurkish ? 'tr-TR' : 'en-US';
    const text = window.uiData('rates-text') || {};
    const rates = window.cybokronRates || {};
    const statusEl = document.getElementById('rates-refresh-status');
    const formatters = new Map();
    const rowCache = new Map();
    let latestRatesVersion = '';
    let unchangedRefreshCount = 0;
    let refreshTimerId = null;

    document.querySelectorAll('tr[data-currency][data-bank]').forEach((row) => {
        rowCache.set(`${row.dataset.bank}::${row.dataset.currency}`, {
            row,
            buy: row.querySelector('.rate-buy'),
            sell: row.querySelector('.rate-sell'),
            // Twice in the markup: under the sell rate on phones, in its own column from tablet up.
            changes: row.querySelectorAll('.rate-change'),
        });
    });

    /* ─── Refresh ─── */

    async function refreshRates() {
        try {
            const version = latestRatesVersion !== '' ? `&version=${encodeURIComponent(latestRatesVersion)}` : '';
            const response = await fetch(`api.php?action=rates${version}`, { cache: 'no-store' });
            const json = await response.json();
            if (!response.ok || json.status !== 'ok') throw new Error(json.message || `HTTP ${response.status}`);

            if (typeof json.version === 'string' && json.version !== '') latestRatesVersion = json.version;

            if (json.unchanged === true || !json.data) {
                unchangedRefreshCount = Math.min(unchangedRefreshCount + 1, 2);
                if (statusEl && statusEl.dataset.current === 'failed') setStatus('ready');
                return;
            }

            unchangedRefreshCount = 0;
            json.data.forEach(applyRate);
            setStatus('updated', clock(new Date()));
            document.dispatchEvent(new CustomEvent('cybokron:rates'));
        } catch (error) {
            console.error('[Cybokron] Failed to refresh rates:', error);
            setStatus('failed', shownTime());
        } finally {
            scheduleNextRefresh();
        }
    }

    function applyRate(rate) {
        const known = rates[rate.bank_slug] && rates[rate.bank_slug][rate.currency_code];
        if (known) {
            known.buy = parseFloat(rate.buy_rate);
            known.sell = parseFloat(rate.sell_rate);
        }

        const cells = rowCache.get(`${rate.bank_slug}::${rate.currency_code}`);
        if (!cells) return;
        const change = parseFloat(rate.change_percent) || 0;
        cells.row.dataset.buy = rate.buy_rate;
        cells.row.dataset.sell = rate.sell_rate;
        cells.row.dataset.change = change;
        setText(cells.buy, formatNumber(rate.buy_rate, 4));
        setText(cells.sell, formatNumber(rate.sell_rate, 4));
        cells.changes.forEach((cell) => {
            const label = changeLabel(change);
            if (cell.textContent === label) return;
            const span = document.createElement('span');
            span.className = `num ${change > 0 ? 'gain' : change < 0 ? 'loss' : 'muted'}`;
            span.textContent = label;
            cell.replaceChildren(span);
        });

        const when = rate.scraped_at && document.querySelector(`[data-scraped="${CSS.escape(rate.bank_slug)}"]`);
        if (when && when.dataset.at < rate.scraped_at) {
            const [date, time] = rate.scraped_at.split(' ');
            when.dataset.at = rate.scraped_at;
            when.textContent = `${isTurkish ? date.split('-').reverse().join('.') : date} ${time.slice(0, 5)}`;
        }
    }

    function setText(el, value) {
        if (el && el.textContent !== value) el.textContent = value;
    }

    /** Same output as ui_delta() in PHP. */
    function changeLabel(change) {
        const number = formatNumber(Math.abs(change), 2);
        return `${change > 0 ? '▲' : change < 0 ? '▼' : '■'} ${isTurkish ? `%${number}` : `${number}%`}`;
    }

    function formatNumber(value, decimals) {
        const numeric = parseFloat(value);
        if (Number.isNaN(numeric)) return '0';
        if (!formatters.has(decimals)) {
            formatters.set(decimals, new Intl.NumberFormat(numberLocale, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }));
        }
        return formatters.get(decimals).format(numeric);
    }

    function clock(date) {
        return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
    }

    /** Time of the newest rate on the page. */
    function shownTime() {
        const times = [...document.querySelectorAll('[data-scraped]')].map((el) => el.dataset.at).sort();
        return times.length ? times[times.length - 1].slice(11, 16) : '–';
    }

    function setStatus(state, time) {
        if (!statusEl) return;
        statusEl.dataset.current = state;
        statusEl.classList.remove('muted', 'gain', 'loss');
        statusEl.classList.add(state === 'updated' ? 'gain' : state === 'failed' ? 'loss' : 'muted');
        statusEl.querySelectorAll('[data-state]').forEach((icon) => { icon.hidden = icon.dataset.state !== state; });
        setText(statusEl.querySelector('[data-text]'), (text[state] || '').replace('__TIME__', time || ''));
    }

    /** Slower while the data is stable, slowest while the tab is hidden. */
    function scheduleNextRefresh(delay) {
        clearTimeout(refreshTimerId);
        refreshTimerId = setTimeout(refreshRates, delay
            ?? (document.hidden ? MAX_REFRESH_INTERVAL : BASE_REFRESH_INTERVAL * (1 + unchangedRefreshCount)));
    }

    if (rowCache.size > 0 || Object.keys(rates).length > 0) {
        document.addEventListener('visibilitychange', () => {
            setStatus(document.hidden ? 'hidden' : 'ready');
            // Back in the tab: refresh once, soon.
            scheduleNextRefresh(document.hidden ? MAX_REFRESH_INTERVAL : 1000);
        });
        scheduleNextRefresh(BASE_REFRESH_INTERVAL);
    }

    /* ─── Sorting: first click, reverse, back to the order set in admin ─── */

    document.querySelectorAll('.rates-t').forEach((table) => {
        const body = table.tBodies[0];
        const original = [...body.rows];
        const heads = [...table.tHead.rows[0].cells];
        const keys = ['name', 'buy', 'sell', 'change'];
        const value = (row, key) => (key === 'name' ? row.querySelector('.strong').textContent : parseFloat(row.dataset[key]));

        heads.forEach((head, i) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'rates-sort';
            button.append(...head.childNodes);
            head.append(button);

            button.addEventListener('click', () => {
                const key = keys[i];
                const first = key === 'name' ? 'ascending' : 'descending';
                const second = first === 'ascending' ? 'descending' : 'ascending';
                const current = head.getAttribute('aria-sort');
                const next = !current ? first : current === first ? second : null;

                heads.forEach((other) => other.removeAttribute('aria-sort'));
                let rows = original;
                if (next) {
                    head.setAttribute('aria-sort', next);
                    const direction = next === 'ascending' ? 1 : -1;
                    rows = [...original].sort((a, b) => {
                        const x = value(a, key);
                        const y = value(b, key);
                        return direction * (key === 'name' ? x.localeCompare(y, numberLocale) : x - y);
                    });
                }
                body.append(...rows);
            });
        });
    });

    /* ─── Update button: the request takes a while ─── */

    const updateForms = document.querySelectorAll('form[data-rates-update]');
    updateForms.forEach((form) => form.addEventListener('submit', () => {
        updateForms.forEach((other) => {
            const button = other.querySelector('button');
            button.disabled = true;
            button.lastChild.textContent = button.dataset.busy;
        });
    }));
    window.addEventListener('pageshow', (e) => {
        if (e.persisted && document.querySelector('form[data-rates-update] button:disabled')) window.location.reload();
    });
})();
