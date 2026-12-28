/**
 * Leverage rules view: the create and edit dialog, today's price, checks before submit, delete dialog.
 */
(function () {
    'use strict';

    var data = window.uiData('leverage-data');
    var form = document.getElementById('rule-form');
    if (!data || !form) return;

    var text = data.text;
    var el = form.elements;
    var currency = document.getElementById('rule-currency');
    var price = document.getElementById('rule-reference-price');
    var priceHint = document.getElementById('rule-reference-price-hint');
    var fetchButton = document.getElementById('btn-get-current-price');
    var strategy = document.getElementById('rule-strategy');
    var trailing = document.getElementById('trailing_stop_enabled');
    var preview = document.getElementById('rule-preview');
    var sources = { group: document.getElementById('source-group'), tag: document.getElementById('source-tag') };
    var STASH = 'cybokron_leverage_rule';
    var fetchRun = 0;

    /* ─── Field errors ─── */

    function clearError(input) {
        var error = document.getElementById(input.id + '-error');
        if (!error) return;
        error.remove();
        input.removeAttribute('aria-invalid');
        var hint = document.getElementById(input.id + '-hint');
        if (hint) {
            hint.hidden = false;
            input.setAttribute('aria-describedby', hint.id);
        } else {
            input.removeAttribute('aria-describedby');
        }
    }

    function showError(input) {
        clearError(input);
        var error = document.getElementById('rule-error').content.firstElementChild.cloneNode(true);
        error.id = input.id + '-error';
        error.lastElementChild.textContent = input.getAttribute('data-error');
        input.closest('.f').appendChild(error);
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', error.id);
        var hint = document.getElementById(input.id + '-hint');
        if (hint) hint.hidden = true;
    }

    /* ─── Dependent parts of the form ─── */

    function sync() {
        var editing = el.action.value === 'update_rule';
        Object.keys(sources).forEach(function (type) {
            var on = el.source_type.value === type;
            sources[type].closest('[data-source]').hidden = !on;
            // Both selects are named source_id: only the visible one may be sent.
            sources[type].disabled = editing || !on;
        });
        el.source_type.forEach(function (radio) { radio.disabled = editing; });
        currency.disabled = editing;
        document.getElementById('rule-locked').hidden = !editing;
        document.getElementById('trailing-stop-options').hidden = !trailing.checked;
        document.getElementById('strategy-chars').textContent = strategy.value.length;
    }

    function idle() {
        fetchRun++;
        fetchButton.disabled = false;
        fetchButton.removeAttribute('aria-busy');
        fetchButton.lastElementChild.textContent = text.fetch;
    }

    function select(input, value) {
        input.value = value;
        // Switched off since the rule was made: keep the code visible.
        if (input === currency && value && input.value !== value) {
            input.add(new Option(value, value));
            input.value = value;
        }
    }

    /** id '' starts a new rule; values override the defaults or the saved rule. */
    function fill(id, values) {
        var rule = id ? data.rules[id] : null;
        form.reset();
        form.querySelectorAll('[aria-invalid]').forEach(clearError);
        idle();
        priceHint.textContent = text.referenceHint;
        el.action.value = rule ? 'update_rule' : 'create_rule';
        el.rule_id.value = rule ? id : '';
        document.getElementById('rule-modal-title').textContent = rule ? text.titleEdit : text.titleCreate;
        document.getElementById('form-submit-btn').lastElementChild.textContent = rule ? text.submitEdit : text.submitCreate;

        var v = Object.assign({}, rule, values);
        ['name', 'reference_price', 'buy_threshold', 'sell_threshold', 'buy_threshold_weak', 'sell_threshold_weak', 'trailing_stop_pct', 'strategy_context', 'source_type', 'trailing_stop_type'].forEach(function (name) {
            if (v[name] !== undefined) el[name].value = v[name];
        });
        if (v.trailing_stop_enabled !== undefined) trailing.checked = v.trailing_stop_enabled;
        if (v.ai_enabled !== undefined) el.ai_enabled.checked = v.ai_enabled;
        select(currency, v.currency_code || '');
        if (sources[v.source_type]) select(sources[v.source_type], v.source_id || '');

        var scale = rule && document.querySelector('#rule-' + id + ' .lev-scale');
        preview.hidden = !scale;
        preview.firstElementChild.replaceChildren(scale ? scale.cloneNode(true) : '');
        sync();
    }

    form.addEventListener('change', sync);
    form.addEventListener('input', function (e) {
        clearError(e.target);
        if (e.target === strategy) sync();
    });
    currency.addEventListener('change', function () {
        idle();
        priceHint.textContent = text.referenceHint;
    });

    document.addEventListener('click', function (e) {
        var button = e.target.closest('[data-open="rule-modal"], [data-rule-edit], [data-rule-delete]');
        if (!button) return;
        var id = button.getAttribute('data-rule-delete');
        if (id) {
            document.getElementById('rule-delete-form').elements.rule_id.value = id;
            document.getElementById('rule-delete-name').textContent = data.rules[id].name;
            document.getElementById('rule-delete-code').textContent = '(' + data.rules[id].currency_code + ')';
            window.uiDialog('rule-delete');
            return;
        }
        fill(button.getAttribute('data-rule-edit') || '');
        window.uiDialog('rule-modal');
    });

    /* ─── Today's price ─── */

    function setPrice(rate) {
        // Two decimals, or four where two would lose too much.
        price.value = rate.toFixed(rate < 10 ? 4 : 2);
        clearError(price);
        priceHint.textContent = text.fetched;
    }

    fetchButton.addEventListener('click', function () {
        var code = currency.value;
        clearError(price);
        if (!code) {
            priceHint.textContent = text.fetchPick;
            currency.focus();
            return;
        }
        if (data.rates[code] > 0) {
            setPrice(Number(data.rates[code]));
            return;
        }
        idle();
        var run = fetchRun;
        fetchButton.disabled = true;
        fetchButton.setAttribute('aria-busy', 'true');
        fetchButton.lastElementChild.textContent = text.fetching;
        fetch('api.php?action=rates&currency=' + encodeURIComponent(code))
            .then(function (response) { return response.json(); })
            .then(function (result) {
                var rows = result.status === 'ok' && Array.isArray(result.data) ? result.data : [];
                return Math.max.apply(null, [0].concat(rows.map(function (row) { return parseFloat(row.sell_rate) || 0; })));
            })
            .catch(function () { return 0; })
            .then(function (best) {
                // The dialog was reused or another currency was chosen meanwhile.
                if (run !== fetchRun) return;
                idle();
                if (best > 0) setPrice(best);
                else priceHint.textContent = text.fetchFailed;
            });
    });

    /* ─── Submit ─── */

    function badNumber(input, test) {
        if (input.validity.badInput) return true;
        if (input.value === '') return input.required;
        return !test(Number(input.value));
    }

    function invalidFields() {
        var editing = el.action.value === 'update_rule';
        var source = sources[el.source_type.value];
        var any = function () { return true; };
        return [
            [el.name, !el.name.value.trim()],
            [source, !editing && source && !source.value],
            [currency, !editing && !currency.value],
            [price, badNumber(price, function (x) { return x > 0; })],
            [el.buy_threshold, badNumber(el.buy_threshold, function (x) { return x < 0; })],
            [el.sell_threshold, badNumber(el.sell_threshold, function (x) { return x > 0; })],
            [el.buy_threshold_weak, badNumber(el.buy_threshold_weak, any)],
            [el.sell_threshold_weak, badNumber(el.sell_threshold_weak, any)],
            [el.trailing_stop_pct, trailing.checked && badNumber(el.trailing_stop_pct, function (x) { return x > 0; })]
        ].filter(function (row) { return row[1]; }).map(function (row) { return row[0]; });
    }

    form.addEventListener('submit', function (e) {
        form.querySelectorAll('[aria-invalid]').forEach(clearError);
        var invalid = invalidFields();
        if (invalid.length) {
            e.preventDefault();
            invalid.forEach(showError);
            invalid[0].focus();
            return;
        }
        // The server redirects after every POST; keep the input in case it answers with an error.
        var values = { id: el.rule_id.value };
        ['name', 'reference_price', 'buy_threshold', 'sell_threshold', 'buy_threshold_weak', 'sell_threshold_weak', 'trailing_stop_pct', 'strategy_context', 'source_type', 'trailing_stop_type'].forEach(function (name) {
            values[name] = el[name].value;
        });
        values.trailing_stop_enabled = trailing.checked;
        values.ai_enabled = el.ai_enabled.checked;
        values.currency_code = currency.value;
        values.source_id = sources[values.source_type] ? sources[values.source_type].value : '';
        try { sessionStorage.setItem(STASH, JSON.stringify(values)); } catch (err) { /* storage is off */ }
    });

    var stash = null;
    try {
        stash = JSON.parse(sessionStorage.getItem(STASH));
        sessionStorage.removeItem(STASH);
    } catch (err) { /* storage is off */ }
    if (stash && document.querySelector('.page > .note.loss') && (!stash.id || data.rules[stash.id])) {
        fill(stash.id, stash);
        window.uiDialog('rule-modal');
    }
})();
