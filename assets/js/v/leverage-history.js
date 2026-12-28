/**
 * Both leverage views: opens the backtest dialog for a rule, keeps what was typed when a backtest or
 * webhook POST fails, and shows that a backtest is running.
 * leverage.php redirects after every POST, so the input of a failed one survives only in this tab.
 */
(function () {
    'use strict';

    var KEY = 'cybokron_levh_draft';
    var state = uiData('levh-state') || {};

    function takeDraft() {
        try {
            var raw = sessionStorage.getItem(KEY);
            sessionStorage.removeItem(KEY);
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    function keepDraft(form) {
        var values = {};
        new FormData(form).forEach(function (value, name) {
            if (name !== 'csrf_token' && name !== 'action') values[name] = value;
        });
        try {
            sessionStorage.setItem(KEY, JSON.stringify({ form: form.id, values: values }));
        } catch (e) { /* private mode: the form just comes back empty */ }
    }

    function setBusy(on) {
        var form = document.getElementById('backtest-form');
        if (!form) return;
        var button = form.querySelector('button[type=submit]');
        var label = button.lastChild;
        if (on) button.dataset.label = label.textContent;
        else if (!button.dataset.label) return;
        label.textContent = on ? button.dataset.busy : button.dataset.label;
        button.disabled = on;
        document.getElementById('backtest-busy').hidden = !on;
    }

    /** Rule cards: data-click="openBacktestModal" data-args="[RULE_ID]" */
    window.openBacktestModal = function (ruleId) {
        var select = document.getElementById('backtest_rule_id');
        if (select) select.value = String(ruleId);
        var output = document.getElementById('backtest-output');
        output.hidden = output.dataset.rule !== String(ruleId);
        document.querySelectorAll('#backtest-form [aria-invalid]').forEach(function (field) {
            field.removeAttribute('aria-invalid');
            field.removeAttribute('aria-describedby');
            field.parentNode.querySelector('.err').remove();
        });
        uiDialog('backtest');
    };

    var draft = takeDraft();
    var form = draft && state.failed ? document.getElementById(draft.form) : null;
    if (form) {
        Object.keys(draft.values).forEach(function (name) {
            var field = form.elements[name];
            if (!field) return;
            field.value = draft.values[name];
            // A rule deleted meanwhile has no option any more: fall back to the first one.
            if (field instanceof HTMLSelectElement && field.selectedIndex < 0) field.selectedIndex = 0;
        });
        var box = form.closest('dialog');
        if (box) uiDialog(box);
        var target = form.querySelector('[aria-invalid=true]');
        if (target) target.focus();
        else if (!box) form.scrollIntoView({ block: 'center' });
    }

    document.addEventListener('submit', function (e) {
        if (e.defaultPrevented || !e.target.hasAttribute('data-draft')) return;
        keepDraft(e.target);
        if (e.target.id === 'backtest-form') setBusy(true);
    });

    // Back button: the page may return exactly as it was left, still busy.
    window.addEventListener('pageshow', function (e) {
        if (e.persisted) setBusy(false);
    });
})();
