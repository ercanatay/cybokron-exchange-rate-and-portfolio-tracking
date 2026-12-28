/** Cybokron: OpenRouter page. Busy state of the connection test, and the rest of the log rows. */
(function () {
    'use strict';

    var form = document.getElementById('aip-test');

    function busy(on) {
        var buttons = form.querySelectorAll('button');
        buttons[0].hidden = on;
        buttons[1].hidden = !on;
    }

    form.addEventListener('submit', function () { busy(true); });

    // The browser may restore the page from its cache with the busy button still showing.
    window.addEventListener('pageshow', function () { busy(false); });

    var more = document.getElementById('aip-more');
    if (more) {
        more.addEventListener('click', function () {
            var rows = document.querySelectorAll('#aip-logs tr[hidden]');
            rows.forEach(function (row) { row.hidden = false; });
            more.closest('.pf').remove();
            if (rows[0]) {
                rows[0].tabIndex = -1;
                rows[0].focus({ preventScroll: true });
            }
        });
    }
})();
