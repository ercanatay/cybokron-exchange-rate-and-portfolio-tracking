/** Observability: "show all" under the two log tables. */
(function () {
    'use strict';

    document.addEventListener('click', function (e) {
        var button = e.target.closest('[data-show-rows]');
        if (!button) return;
        var table = document.getElementById(button.getAttribute('data-show-rows'));
        table.querySelectorAll('tr[hidden]').forEach(function (row) { row.hidden = false; });
        table.parentElement.focus({ preventScroll: true });
        button.parentElement.remove();
    });
})();
