/**
 * Goals list (filters, purchase period) and goal form (fields per type, deadline presets, sources).
 */
(function () {
    'use strict';

    function all(selector, root) {
        return Array.prototype.slice.call((root || document).querySelectorAll(selector));
    }

    /* ─── List: filters ─── */
    var bar = document.getElementById('goal-filter');
    if (bar) {
        var currency = document.getElementById('goal-filter-currency');
        var pills = all('[data-filter]', bar);

        var filter = function () {
            var on = pills.filter(function (p) { return p.getAttribute('aria-pressed') === 'true'; }).map(function (p) { return p.dataset.filter; });
            var shown = 0;
            all('.goal-list > article').forEach(function (card) {
                var sources = card.dataset.sources.split(' ');
                var fits = on.every(function (f) { return f === 'favorites' ? card.dataset.favorite === '1' : sources.indexOf(f) !== -1; })
                    && (!currency.value || card.dataset.currency === currency.value);
                card.hidden = !fits;
                if (fits) shown++;
            });
            document.getElementById('goal-none').hidden = shown > 0;
            bar.querySelector('[data-filter-clear]').hidden = !on.length && !currency.value;
        };

        document.addEventListener('click', function (e) {
            var pill = e.target.closest('[data-filter]');
            if (pill) {
                pill.setAttribute('aria-pressed', String(pill.getAttribute('aria-pressed') !== 'true'));
                filter();
            } else if (e.target.closest('[data-filter-clear]')) {
                pills.forEach(function (p) { p.setAttribute('aria-pressed', 'false'); });
                currency.value = '';
                filter();
                pills[0].focus();
            }
        });
        currency.addEventListener('change', filter);
    }

    /* ─── List: purchase period. The server draws the card again, so every figure in it follows. ─── */
    all('[data-goal-period]').forEach(function (select) {
        var card = select.closest('article');
        var shown = select.value;
        var turn = 0;

        function busy(on) {
            card.setAttribute('aria-busy', String(on));
            card.querySelector('.goal-busy').hidden = !on;
        }

        select.addEventListener('change', function () {
            var mine = ++turn;
            var value = select.value;
            busy(true);
            fetch('portfolio.php?view=goals&goal=' + select.dataset.goalPeriod + '&period=' + encodeURIComponent(value), {credentials: 'same-origin'})
                .then(function (r) {
                    if (!r.ok) throw new Error(String(r.status));
                    return r.text();
                })
                .then(function (html) {
                    if (mine !== turn) return;
                    var fresh = new DOMParser().parseFromString(html, 'text/html').getElementById(card.id);
                    if (!fresh) throw new Error('goal');
                    ['.goal-meta', '.goal-body'].forEach(function (part) {
                        card.querySelector(part).replaceWith(document.importNode(fresh.querySelector(part), true));
                    });
                    shown = value;
                    busy(false);
                })
                .catch(function () {
                    if (mine !== turn) return;
                    select.value = shown;
                    busy(false);
                    window.uiToast(document.querySelector('.goal-list').dataset.periodError, 'loss');
                });
        });
    });

    /* ─── Form ─── */
    var form = document.getElementById('goal-form');
    if (!form) return;
    var data = window.uiData('goal-data');
    var mode = document.getElementById('goal-mode');
    var preset = document.getElementById('goal-preset');
    var date = document.getElementById('goal-deadline');
    var target = document.getElementById('goal-target');

    function hint(field) {
        return form.querySelector('#' + field.id + '-hint.hint');
    }

    function fields() {
        var type = form.querySelector('[name="goal_target_type"]:checked').value;
        var show = {
            currency: type === 'amount' || type === 'currency_value',
            percent: type === 'percent',
            range: type === 'percent' && mode.value === 'range',
            since_first: type === 'percent' && mode.value === 'since_first',
            deadline: type !== 'percent',
            date: type !== 'percent' && preset.value !== ''
        };
        all('[data-when]', form).forEach(function (box) {
            var on = show[box.dataset.when];
            box.hidden = !on;
            // A hidden field must not stop the form or be sent
            all('input, select', box).forEach(function (el) { el.disabled = !on; });
        });
        document.getElementById('goal-currency').required = show.currency;
        form.querySelector('label[for="goal-target"]').textContent = data.labels[type];
        target.placeholder = type === 'value' || type === 'cost' ? '500000' : '';
        if (hint(target)) hint(target).hidden = type !== 'drawdown';
        hint(mode).textContent = data.modeHints[mode.value];
        hint(date).hidden = preset.value === 'custom';
    }

    function inMonths(count) {
        var now = new Date();
        var day = new Date(now.getFullYear(), now.getMonth() + count, 1);
        var last = new Date(day.getFullYear(), day.getMonth() + 1, 0).getDate();
        day.setDate(Math.min(now.getDate(), last));
        return day.getFullYear() + '-' + String(day.getMonth() + 1).padStart(2, '0') + '-' + String(day.getDate()).padStart(2, '0');
    }

    form.addEventListener('change', function (e) {
        if (e.target === preset) {
            var months = {'1m': 1, '3m': 3, '6m': 6, '9m': 9, '1y': 12}[preset.value];
            if (months) date.value = inMonths(months);
            if (!preset.value) date.value = '';
        }
        if (e.target === preset || e.target === mode || e.target.name === 'goal_target_type') fields();
    });
    fields();

    /* ─── Form: sources ─── */
    var rows = document.getElementById('goal-rows');
    var none = document.getElementById('goal-rows-none');
    var kind = document.getElementById('goal-source-type');
    var pick = document.getElementById('goal-source-id');
    var add = document.getElementById('goal-source-add');

    function options() {
        var list = data.sources[kind.value];
        pick.replaceChildren.apply(pick, (list.length ? list : [{id: '', option: data.nothing}]).map(function (s) { return new Option(s.option, s.id); }));
        pick.disabled = add.disabled = !list.length;
        form.querySelector('label[for="goal-source-id"]').textContent = data.pick[kind.value];
    }

    function count() {
        rows.hidden = !rows.children.length;
        none.hidden = !rows.hidden;
    }

    kind.addEventListener('change', options);
    options();

    add.addEventListener('click', function () {
        var source = data.sources[kind.value].filter(function (s) { return s.id === pick.value; })[0];
        if (!source) return;
        var twin = all('li', rows).some(function (li) {
            return li.querySelector('[name="goal_source_type[]"]').value === kind.value && li.querySelector('[name="goal_source_id[]"]').value === source.id;
        });
        if (twin) {
            window.uiToast(data.duplicate, 'info');
            return;
        }
        var row = document.getElementById('goal-row-' + kind.value).content.firstElementChild.cloneNode(true);
        var remove = row.querySelector('[data-source-remove]');
        row.querySelector('[name="goal_source_id[]"]').value = source.id;
        row.querySelector('.strong').textContent = source.name;
        row.querySelector('small').textContent = source.detail;
        remove.title = data.remove + ': ' + source.name;
        remove.setAttribute('aria-label', remove.title);
        rows.appendChild(row);
        count();
    });

    rows.addEventListener('click', function (e) {
        var button = e.target.closest('[data-source-remove]');
        if (!button) return;
        button.closest('li').remove();
        count();
        kind.focus();
    });
})();
