/** Admin: inflation period picker and history, and the test buttons of the leverage settings. */
(function () {
    'use strict';

    var period = document.getElementById('inflation_period');
    var month = document.getElementById('inflation_period_month');
    if (period && month) {
        // Both fields share one name; the disabled one is not sent.
        var sync = function () {
            var other = period.value === '';
            document.getElementById('inflation_period_other').hidden = !other;
            month.disabled = !other;
            return other;
        };
        period.addEventListener('change', function () {
            if (sync()) month.focus();
        });
        sync();
    }

    var all = document.getElementById('inflation_history_all');
    if (all) {
        all.addEventListener('click', function () {
            var rows = document.querySelectorAll('#inflation_history tr[hidden]');
            rows.forEach(function (row) { row.hidden = false; });
            all.closest('.pf').remove();
            rows[0].tabIndex = -1;
            rows[0].focus({ preventScroll: true });
        });
    }

    // One click sends one message: the button stays off until the page answers.
    document.querySelectorAll('form[data-sending]').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            var button = e.submitter;
            if (!button) return;
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            button.lastChild.textContent = form.getAttribute('data-sending');
        });
    });
})();
