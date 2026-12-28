/**
 * Cybokron — currency converter on the home page.
 */
(function () {
    'use strict';

    const ratesData = window.cybokronRates || {};
    const text = window.uiData('rates-text') || {};
    const numberLocale = (document.documentElement.lang || 'tr').toLowerCase() === 'tr' ? 'tr-TR' : 'en-US';
    const byId = (id) => document.getElementById(id);
    const amountEl = byId('converter-amount');
    const fromEl = byId('converter-from');
    const toEl = byId('converter-to');
    const rateTypeEl = byId('converter-rate-type');
    const bankEl = byId('converter-bank');
    const resultEl = byId('converter-result');
    const detailEl = byId('converter-detail');

    if (!amountEl || !fromEl || !toEl || !rateTypeEl || !bankEl || !resultEl || !detailEl) return;

    const LIRA = 'TRY';

    function getRate(code, useBuy) {
        if (code === LIRA) return 1;
        const currency = (ratesData[bankEl.value] || {})[code];
        const rate = currency ? parseFloat(useBuy ? currency.buy : currency.sell) : 0;
        return rate > 0 ? rate : null;
    }

    function format(value, min, max) {
        return value.toLocaleString(numberLocale, { minimumFractionDigits: min, maximumFractionDigits: max });
    }

    function show(result, detail) {
        resultEl.textContent = result;
        detailEl.textContent = detail;
    }

    function calculate() {
        const amount = parseFloat(amountEl.value) || 0;
        const from = fromEl.value;
        const to = toEl.value;
        const useBuy = rateTypeEl.value === 'buy';
        const bankName = bankEl.selectedOptions[0].textContent.trim();

        if (from === to) {
            show(`${format(amount, 0, 4)} ${to}`, text.same);
            return;
        }

        // The currency you give up uses the chosen side, the one you receive uses the other side.
        const fromRate = getRate(from, useBuy);
        const toRate = getRate(to, !useBuy);
        if (fromRate === null || toRate === null) {
            show('–', text.none.replace('__BANK__', () => bankName).replace('__CODE__', fromRate === null ? from : to));
            return;
        }

        const result = (amount * fromRate) / toRate;
        const size = Math.abs(result);
        const value = `${format(result, 2, size === 0 || size >= 100 ? 2 : size >= 0.01 ? 4 : 8)} ${to}`;
        if (from !== LIRA && to !== LIRA) {
            show(value, `1 ${from} = ${format(fromRate / toRate, 4, 4)} ${to} · ${text.cross}`);
            return;
        }
        const usedBuy = to === LIRA ? useBuy : !useBuy;
        show(value, `1 ${to === LIRA ? from : to} = ${format(to === LIRA ? fromRate : toRate, 4, 4)} ${LIRA} · ${bankName}, ${usedBuy ? text.usedBuy : text.usedSell}`);
    }

    [amountEl, fromEl, toEl, rateTypeEl, bankEl].forEach((el) => el.addEventListener('input', calculate));

    byId('converter-swap')?.addEventListener('click', () => {
        [fromEl.value, toEl.value] = [toEl.value, fromEl.value];
        calculate();
    });

    document.addEventListener('cybokron:rates', calculate);
    calculate();
})();
