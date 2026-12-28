/**
 * Purchase form: card fields follow the payment choice, hints follow the currency and source,
 * and a new purchase gets a live summary with its installment plan.
 */
(function () {
    'use strict';

    var form = document.getElementById('purchase-form');
    var data = window.uiData('purchase-form-data');
    if (!form || !data) return;

    var text = data.text;
    var save = document.getElementById('purchase-save');
    var saveLabel = save.querySelector('[data-s="save"]').textContent;
    var MAX_COUNT = 36;

    function field(name) { return document.getElementById(name); }
    function slot(name) { return form.querySelector('[data-s="' + name + '"]'); }
    // A hint is absent while its field shows an error.
    function put(name, value) { var el = slot(name); if (el) el.textContent = value; }
    function show(name, on) { var el = slot(name); if (el) el.hidden = !on; }

    /* Same output as formatNumberLocalized(), formatTRY() and formatDate() */
    function number(value, min, max) {
        return Math.abs(value).toLocaleString(data.turkish ? 'tr-TR' : 'en-US', { minimumFractionDigits: min, maximumFractionDigits: max });
    }
    function money(value) {
        var n = number(value, 2, 2);
        return data.turkish ? n + ' ₺' : '₺' + n;
    }
    function date(iso) { return data.turkish ? iso.split('-').reverse().join('.') : iso; }

    function span(className, value) {
        var el = document.createElement('span');
        el.className = className;
        el.textContent = value;
        return el;
    }
    function lines(name, parts) {
        var el = slot(name);
        el.textContent = '';
        parts.forEach(function (part, i) {
            if (i) el.appendChild(document.createElement('br'));
            el.appendChild(part);
        });
    }

    /* InstallmentSchedule::build(), in UTC days */
    function statementIn(year, month, day) {
        var last = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();
        return new Date(Date.UTC(year, month, Math.min(day, last)));
    }
    function schedule(buyDate, total, count, day, dueDays) {
        var buy = new Date(buyDate + 'T00:00:00Z');
        var cents = Math.round(total * 100);
        var base = Math.floor(cents / count);
        var statement = statementIn(buy.getUTCFullYear(), buy.getUTCMonth(), day);
        if (statement <= buy) statement = statementIn(buy.getUTCFullYear(), buy.getUTCMonth() + 1, day);
        var rows = [];
        for (var i = 1; i <= count; i++) {
            var due = new Date(statement.getTime() + dueDays * 86400000);
            while (due.getUTCDay() % 6 === 0 || data.holidays.indexOf(due.toISOString().slice(5, 10)) !== -1) {
                due = new Date(due.getTime() + 86400000);
            }
            rows.push({ no: i, date: due.toISOString().slice(0, 10), amount: (i === count ? cents - base * (count - 1) : base) / 100 });
            statement = statementIn(statement.getUTCFullYear(), statement.getUTCMonth() + 1, day);
        }
        return rows;
    }

    function between(value, min, max) { return /^\d+$/.test(value) && +value >= min && +value <= max; }

    function payment() {
        var on = field('installment_count').value !== '';
        slot('pay').classList.toggle('g4', on);
        slot('pay').classList.toggle('g3', !on);
        show('pay-hint', !on);
        // Disabled as well as hidden: a hidden number out of range would block the submit without a word.
        form.querySelectorAll('.pf-form-card').forEach(function (box) {
            box.classList.toggle('hidden', !on);
            box.querySelector('input').disabled = !on;
        });
    }

    function price(code) {
        var bank = data.rates[field('bank_slug').value];
        return (bank && bank[code]) || null;
    }

    function hints() {
        var code = field('currency_code').value;
        var metal = !!(data.currencies[code] && data.currencies[code].metal);
        var rate = price(code);
        show('unit-hint', metal);
        put('rate-hint', metal ? text.perGram : text.perUnit);
        put('rate-today', rate && rate[1] > 0 ? text.today + ' ' + money(rate[1]) : '');
    }

    function plan(cost) {
        var select = field('installment_count');
        var card = field('installment_card');
        var day = field('installment_statement_day');
        var due = field('installment_due_days');
        var buyDate = field('buy_date').value;
        var valid = between(select.value, 2, MAX_COUNT) && between(day.value, 1, 31) && between(due.value, 1, 31) && /^\d{4}-/.test(buyDate);
        var rows = valid ? schedule(buyDate, cost, +select.value, +day.value, +due.value) : [];

        show('plan', valid);
        ['first', 'last'].forEach(function (name) { slot(name).closest('.kv > div').hidden = !valid; });
        if (!valid) return;

        lines('first', [span('num', date(rows[0].date)), span('num', money(rows[0].amount))]);
        lines('last', [span('num', date(rows[rows.length - 1].date))]);
        put('plan-line', [select.selectedOptions[0].textContent, card.value.trim()].filter(Boolean).join(' · '));

        var body = slot('plan').querySelector('tbody');
        var model = body.rows[0];
        body.replaceChildren.apply(body, rows.map(function (row) {
            var tr = model.cloneNode(true);
            tr.cells[0].textContent = row.no;
            [date(row.date), money(row.amount)].forEach(function (value, i) {
                tr.cells[i + 1].classList.remove('nil');
                tr.cells[i + 1].firstElementChild.replaceChildren(span('num', value));
            });
            return tr;
        }));
    }

    function summary() {
        var code = field('currency_code').value;
        var currency = data.currencies[code];
        var amount = parseFloat(field('amount').value);
        var buyRate = parseFloat(field('buy_rate').value);
        var ready = !!currency && amount > 0 && buyRate > 0;
        show('empty', !ready);
        show('filled', ready);
        if (!ready) return;

        // Drops binary noise first (134227.675 is stored as 134227.67499…), so half a kuruş rounds as on the server.
        var cost = Math.round(Number((amount * buyRate * 100).toPrecision(14))) / 100;
        slot('asset').innerHTML = currency.asset; // built and escaped by ui_asset()
        slot('asset').querySelector('small').textContent = number(amount, 0, 6) + ' ' + (currency.metal ? text.gram : code) + ' × ' + money(buyRate);
        put('cost', money(cost));

        var rate = price(code);
        var note = '';
        if (rate && rate[0] > 0) {
            var value = amount * rate[0];
            var percent = (value / cost - 1) * 100;
            var tone = percent > 0 ? 'gain' : percent < 0 ? 'loss' : 'muted';
            var digits = number(percent, 2, 2);
            lines('value', [span('num', money(value)), span('num ' + tone, (percent > 0 ? '▲ ' : percent < 0 ? '▼ ' : '■ ') + (data.turkish ? '%' + digits : digits + '%'))]);
            // Above today's selling rate the loss is not only the spread, so the sentence would be wrong.
            if (percent < 0 && buyRate <= rate[1]) note = text.spread;
        } else {
            lines('value', [span('', text.none)]);
            note = field('bank_slug').value ? text.noPrice : text.noSource;
        }
        put('note', note);
        show('note', note !== '');
        plan(cost);
    }

    function update() {
        payment();
        hints();
        if (data.live) summary();
        save.disabled = ['currency_code', 'amount', 'buy_rate', 'buy_date'].some(function (name) {
            // A half-typed number or date also reads ''; leave that to the browser's own message.
            return field(name).value === '' && !field(name).validity.badInput;
        });
    }

    function busy(on) {
        save.setAttribute('aria-busy', String(on));
        put('save', on ? text.saving : saveLabel);
        if (on) save.disabled = true; else update();
    }

    form.addEventListener('input', update);
    form.addEventListener('submit', function () { busy(true); });
    // Also covers coming back with the browser's back button.
    window.addEventListener('pageshow', function () { busy(false); });
    busy(false);
})();
