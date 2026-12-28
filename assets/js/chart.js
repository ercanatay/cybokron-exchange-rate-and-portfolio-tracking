/**
 * Cybokron — rate history chart on the home page.
 */
(function () {
    'use strict';

    const area = document.getElementById('rate-chart-area');
    const canvas = document.getElementById('rate-chart');
    const currencyEl = document.getElementById('chart-currency');
    const daysEl = document.getElementById('chart-days');
    if (!area || !canvas || !currencyEl || !daysEl) return;

    const PAGE_SIZE = 5000; // api.php maximum
    const MAX_PAGES = 4;
    const numberLocale = (document.documentElement.lang || 'tr').toLowerCase() === 'tr' ? 'tr-TR' : 'en-US';
    let chart = null;
    let request = 0;

    function show(state) {
        area.querySelectorAll('[data-chart]').forEach((el) => { el.hidden = el.dataset.chart !== state; });
        area.removeAttribute('aria-busy');
    }

    async function fetchHistory(currency, days, bank) {
        let rows = [];
        let before = '';
        for (let page = 0; page < MAX_PAGES; page++) {
            const query = new URLSearchParams({ action: 'history', currency, days, bank, limit: PAGE_SIZE });
            if (before) query.set('before', before);
            const response = await fetch(`api.php?${query}`, { cache: 'no-store' });
            const json = await response.json();
            if (!response.ok || json.status !== 'ok' || !Array.isArray(json.data)) throw new Error(json.message || `HTTP ${response.status}`);
            rows = json.data.concat(rows); // each page is oldest first
            before = json.next_before;
            if (!before) break;
        }
        return rows;
    }

    /** Last record of each day; a week keeps every record. */
    function reduce(rows, days) {
        if (days < 30) return rows;
        const byDay = new Map();
        rows.forEach((row) => byDay.set(row.scraped_at.slice(0, 10), row));
        return byDay.size > 1 ? [...byDay.values()] : rows;
    }

    function color(name) {
        return getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    }

    function number(value, decimals) {
        return new Intl.NumberFormat(numberLocale, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(value);
    }

    function applyColors() {
        const [buy, sell] = chart.data.datasets;
        buy.borderColor = buy.backgroundColor = color('--accent');
        sell.borderColor = sell.backgroundColor = color('--muted');
        const { x, y } = chart.options.scales;
        x.ticks.color = y.ticks.color = color('--muted');
        y.grid.color = color('--line');
        Object.assign(chart.options.plugins.tooltip, {
            backgroundColor: color('--raise'), borderColor: color('--line'), titleColor: color('--ink'), bodyColor: color('--text'),
        });
        chart.update('none');
    }

    /** First and last date plus two between them. */
    function fourTicks(axis) {
        const last = axis.chart.data.labels.length - 1;
        axis.ticks = [...new Set([0, last / 3, (2 * last) / 3, last].map(Math.round))].map((value) => ({ value }));
    }

    function createChart() {
        const font = { family: getComputedStyle(document.body).fontFamily, size: 14 };
        const line = { borderWidth: 2.5, pointRadius: 0, pointHoverRadius: 4, pointHitRadius: 12, tension: 0, fill: false };
        return new window.Chart(canvas, {
            type: 'line',
            data: {
                labels: [],
                datasets: [
                    { ...line, label: canvas.dataset.labelBuy, data: [] },
                    { ...line, label: canvas.dataset.labelSell, data: [], borderDash: [6, 5] },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { intersect: false, mode: 'index' },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        borderWidth: 1, padding: 10, titleFont: font, bodyFont: font, displayColors: false,
                        callbacks: { label: (item) => `${item.dataset.label}: ${number(item.parsed.y, 4)}` },
                    },
                },
                scales: {
                    x: { grid: { display: false }, border: { display: false }, ticks: { font, autoSkip: false, maxRotation: 0, align: 'inner' }, afterBuildTicks: fourTicks },
                    y: { grace: '12%', border: { display: false }, grid: { drawTicks: false }, ticks: { font, count: 5, padding: 10, callback: (v) => number(v, Math.abs(v) < 10 ? 4 : 2) } },
                },
            },
        });
    }

    function render(rows, days) {
        const sides = { buy: rows.map((r) => parseFloat(r.buy_rate)), sell: rows.map((r) => parseFloat(r.sell_rate)) };
        const format = new Intl.DateTimeFormat(numberLocale, { month: 'short', day: 'numeric', ...(days > 180 ? { year: '2-digit' } : {}) });

        // The canvas needs its real size before the first draw.
        show('ready');
        Object.entries(sides).forEach(([side, values]) => {
            area.querySelector(`[data-last="${side}"]`).textContent = number(values[values.length - 1], 4);
        });
        area.querySelector('[data-chart-bank]').textContent = currencyEl.selectedOptions[0].dataset.bankName;
        chart ??= createChart();
        chart.data.labels = rows.map((r) => format.format(new Date(r.scraped_at.replace(' ', 'T'))));
        chart.data.datasets[0].data = sides.buy;
        chart.data.datasets[1].data = sides.sell;
        applyColors();
    }

    async function loadChart() {
        const mine = ++request;
        const days = parseInt(daysEl.value, 10);
        if (area.querySelector('[data-chart="ready"]').hidden) {
            area.querySelector('[data-chart="loading"] p').textContent = `${currencyEl.value}, ${daysEl.selectedOptions[0].textContent.trim()}`;
            show('loading');
        } else {
            area.setAttribute('aria-busy', 'true'); // keep the old line until the new one is here
        }
        try {
            if (typeof window.Chart === 'undefined') throw new Error('Chart library missing');
            const rows = await fetchHistory(currencyEl.value, days, currencyEl.selectedOptions[0].dataset.bank);
            if (mine !== request) return;
            if (rows.length) render(reduce(rows, days), days);
            else show('none');
        } catch (error) {
            if (mine !== request) return;
            console.error('[Cybokron] Rate history failed:', error);
            show('failed');
        }
    }

    currencyEl.addEventListener('change', loadChart);
    daysEl.addEventListener('change', loadChart);
    document.getElementById('chart-retry').addEventListener('click', loadChart);
    document.addEventListener('cybokron:theme', () => { if (chart) applyColors(); });

    loadChart();
})();
