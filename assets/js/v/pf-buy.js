/**
 * Purchases: row selection with bulk actions, the tag menu's position, and the delete dialog's details.
 */
(function () {
    'use strict';

    var all = document.getElementById('select-all');
    var bar = document.getElementById('bulk-actions-bar');
    if (!all || !bar) return;

    var boxes = Array.from(document.querySelectorAll('.row-checkbox'));
    var count = document.getElementById('bulk-count');
    var status = document.getElementById('bulk-status');

    function selected() {
        return boxes.filter(function (box) { return box.checked; });
    }

    function update() {
        var n = selected().length;
        var text = n === 1 ? count.dataset.one : count.dataset.many.replace('#', n);
        bar.hidden = n === 0;
        count.textContent = text;
        status.textContent = n === 0 ? '' : text;
        all.checked = n === boxes.length;
        all.indeterminate = n > 0 && n < boxes.length;
    }

    function tickAll(on) {
        boxes.forEach(function (box) { box.checked = on; });
        update();
    }

    all.addEventListener('change', function () { tickAll(all.checked); });
    boxes.forEach(function (box) { box.addEventListener('change', update); });
    document.getElementById('bulk-clear').addEventListener('click', function () {
        tickAll(false);
        all.focus();
    });
    bar.querySelectorAll('form').forEach(function (form) {
        form.addEventListener('formdata', function (e) {
            selected().forEach(function (box) { e.formData.append('selected_ids[]', box.value); });
        });
    });
    // The browser may restore ticks after a reload or when going back.
    window.addEventListener('pageshow', update);
    update();

    // The table scrolls sideways, so the menu sits in the top layer and is placed by hand.
    document.querySelectorAll('.pf-buy-pop').forEach(function (pop) {
        pop.addEventListener('toggle', function (e) {
            if (e.newState !== 'open') return;
            var at = document.querySelector('[popovertarget="' + pop.id + '"]').getBoundingClientRect();
            var width = document.documentElement.clientWidth;
            var top = at.bottom + 4;
            if (top + pop.offsetHeight > window.innerHeight && at.top - 4 - pop.offsetHeight > 0) {
                top = at.top - 4 - pop.offsetHeight;
            }
            pop.style.top = top + window.scrollY + 'px';
            pop.style.left = Math.max(8, Math.min(at.left, width - pop.offsetWidth - 8)) + 'px';
        });
    });

    var dialog = document.getElementById('pf-buy-delete');
    document.querySelectorAll('[data-delete]').forEach(function (button) {
        button.addEventListener('click', function () {
            document.getElementById('pf-buy-delete-id').value = button.dataset.delete;
            dialog.querySelectorAll('[data-fill]').forEach(function (cell) {
                cell.textContent = button.dataset[cell.dataset.fill];
            });
        });
    });
})();
