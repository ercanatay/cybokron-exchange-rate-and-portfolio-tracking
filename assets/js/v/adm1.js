/**
 * Admin: general and home page sections. Sortable lists that save themselves, bank filter,
 * browser cache button, retention warning.
 */
(function () {
    'use strict';

    // Shows one of the pre-rendered [data-s] children of el.
    function setState(el, state) {
        el.querySelectorAll('[data-s]').forEach(function (part) { part.hidden = part.getAttribute('data-s') !== state; });
    }

    /* ─── General ─── */

    window.clearServiceWorkerCache = function (button) {
        button.disabled = true;
        setState(button, 'busy');
        var done = function () {
            setState(button, 'done');
            setTimeout(function () {
                button.disabled = false;
                setState(button, 'idle');
            }, 2000);
        };
        if (!('caches' in window)) {
            done();
            return;
        }
        caches.keys().then(function (keys) {
            return Promise.all(keys.map(function (key) { return caches.delete(key); }));
        }).then(done, done);
    };

    var updateForm = document.getElementById('update-rates-form');
    if (updateForm) {
        var updateButton = updateForm.querySelector('[type="submit"]');
        updateForm.addEventListener('submit', function () {
            updateButton.disabled = true;
            setState(updateButton, 'busy');
        });
        // Back button: the page may come from memory with the button still busy.
        window.addEventListener('pageshow', function () {
            updateButton.disabled = false;
            setState(updateButton, 'idle');
        });
    }

    var retention = document.getElementById('retention_days');
    if (retention) {
        retention.addEventListener('change', function () {
            var note = document.getElementById('retention-warning');
            var text = retention.selectedOptions[0].getAttribute('data-warn') || '';
            note.lastElementChild.textContent = text;
            note.hidden = text === '';
        });
    }

    /* ─── Home page ─── */

    var strings = window.uiData('adm1-data');

    // The server accepts each token once and does not return the next one, so requests go out one by one
    // and every save is followed by reading the new token for the next save and for the forms on this page.
    var queue = Promise.resolve();
    var waiting = 0;

    function renewToken() {
        return fetch('admin.php?section=general', { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
            var input = new DOMParser().parseFromString(html, 'text/html').querySelector('#update-rates-form [name="csrf_token"]');
            if (!input) return;
            strings.csrf = input.value;
            document.querySelectorAll('input[name="csrf_token"]').forEach(function (field) { field.value = input.value; });
        });
    }

    // Resolves to true when the server confirmed the save.
    function post(fields) {
        waiting++;
        var job = queue.then(function () {
            var body = new URLSearchParams(fields());
            body.set('csrf_token', strings.csrf);
            // keepalive: leaving the page does not cancel the request.
            return fetch('admin.php', { method: 'POST', body: body, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', keepalive: true });
        }).then(function (r) {
            // A refused token or an expired session answers with a page instead of JSON.
            return r.json();
        }).then(function (r) { return r.status === 'ok'; }).catch(function () { return false; }).then(function (ok) {
            var result = function () { return ok; };
            return renewToken().then(result, result);
        });
        queue = job.then(function () { waiting--; });
        return job;
    }

    // A form sent during a save would carry a used token: hold it until the save is done.
    document.addEventListener('submit', function (e) {
        if (waiting === 0) return;
        e.preventDefault();
        queue.then(function () { e.target.requestSubmit(e.submitter); });
    });

    function autosave(status, fields) {
        var idle = null;
        var queued = false;
        var latest = 0;

        function save() {
            clearTimeout(idle);
            setState(status, 'saving');
            // A save that has not started yet will read the newest state anyway.
            if (queued) return;
            queued = true;
            var mine = ++latest;
            post(function () {
                queued = false;
                return fields();
            }).then(function (ok) {
                if (mine !== latest) return;
                setState(status, ok ? 'saved' : 'error');
                window.uiToast(ok ? strings.saved : strings.error, ok ? 'gain' : 'loss');
                if (ok) idle = setTimeout(function () { setState(status, 'idle'); }, 2500);
            });
        }

        status.querySelector('[data-retry]').addEventListener('click', save);

        return save;
    }

    // Rows move by the handle (mouse, touch, arrow keys) or by the up and down buttons. Hidden rows are skipped.
    function sortable(list, onMove) {
        function visible() {
            return Array.from(list.children).filter(function (row) { return !row.hidden; });
        }

        function refresh() {
            Array.from(list.children).forEach(function (row, i) { row.querySelector('.adm1-no').textContent = i + 1; });
            var rows = visible();
            rows.forEach(function (row, i) {
                row.querySelector('[data-move="up"]').disabled = i === 0;
                row.querySelector('[data-move="down"]').disabled = i === rows.length - 1;
            });
        }

        function step(row, direction, button) {
            var rows = visible();
            var other = rows[rows.indexOf(row) + (direction === 'up' ? -1 : 1)];
            if (!other) return;
            if (direction === 'up') other.before(row); else other.after(row);
            refresh();
            onMove();
            // Moving a node drops its focus, and a disabled arrow cannot take it back.
            (button.disabled ? row.querySelector('[data-move]:not([disabled])') || button : button).focus();
        }

        list.addEventListener('click', function (e) {
            var button = e.target.closest('[data-move]');
            if (button) step(button.closest('li, tr'), button.getAttribute('data-move'), button);
        });

        list.addEventListener('keydown', function (e) {
            var grip = e.target.closest('.adm1-grip');
            if (!grip || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) return;
            e.preventDefault();
            step(grip.closest('li, tr'), e.key === 'ArrowUp' ? 'up' : 'down', grip);
        });

        list.addEventListener('pointerdown', function (e) {
            var grip = e.target.closest('.adm1-grip');
            if (!grip || e.button !== 0 || !e.isPrimary) return;
            var row = grip.closest('li, tr');
            var rows = visible();
            var from = rows.indexOf(row);
            var to = from;
            var boxes = rows.map(function (r) {
                var box = r.getBoundingClientRect();
                return { top: box.top + window.scrollY, height: box.height };
            });
            var last = boxes[boxes.length - 1];
            var own = boxes[from];
            var startY = e.clientY + window.scrollY;
            var y = e.clientY;
            var frame = null;

            function tick() {
                // Long lists: scroll while the pointer is held near the top or bottom edge.
                if (y < 60) window.scrollBy(0, -12);
                if (y > window.innerHeight - 60) window.scrollBy(0, 12);
                var at = y + window.scrollY;
                to = from;
                // The other rows make room, so the gap shows where the row will land.
                rows.forEach(function (r, i) {
                    var middle = boxes[i].top + boxes[i].height / 2;
                    var shift = i < from && at < middle ? 1 : (i > from && at > middle ? -1 : 0);
                    to -= shift;
                    if (r !== row) r.style.transform = shift ? 'translateY(' + shift * own.height + 'px)' : '';
                });
                var offset = Math.max(boxes[0].top - own.top, Math.min(last.top + last.height - own.height - own.top, at - startY));
                row.style.transform = 'translateY(' + offset + 'px)';
                frame = requestAnimationFrame(tick);
            }

            function move(ev) {
                y = ev.clientY;
                if (frame === null && Math.abs(y + window.scrollY - startY) > 4) {
                    row.classList.add('adm1-held');
                    tick();
                }
            }

            function stop(commit) {
                grip.removeEventListener('pointermove', move);
                grip.removeEventListener('pointerup', drop);
                grip.removeEventListener('pointercancel', cancel);
                document.removeEventListener('keydown', escape);
                if (frame === null) return;
                cancelAnimationFrame(frame);
                rows.forEach(function (r) { r.style.transform = ''; });
                row.classList.remove('adm1-held');
                if (!commit || to === from) return;
                if (to < from) rows[to].before(row); else rows[to].after(row);
                refresh();
                onMove();
            }

            function drop() { stop(true); }
            function cancel() { stop(false); }
            function escape(ev) { if (ev.key === 'Escape') stop(false); }

            grip.setPointerCapture(e.pointerId);
            grip.addEventListener('pointermove', move);
            grip.addEventListener('pointerup', drop);
            grip.addEventListener('pointercancel', cancel);
            document.addEventListener('keydown', escape);
        });

        return refresh;
    }

    var widgets = document.getElementById('widget-sortable-list');
    if (widgets) {
        var saveWidgets = autosave(document.getElementById('widget-save-status'), function () {
            return {
                action: 'save_widget_config',
                widget_config: JSON.stringify(Array.from(widgets.children).map(function (item, i) {
                    return { id: item.getAttribute('data-widget-id'), visible: item.querySelector('input[type="checkbox"]').checked, order: i };
                }))
            };
        });
        sortable(widgets, saveWidgets);
        widgets.addEventListener('change', saveWidgets);
    }

    var rates = document.querySelector('#rates-sortable-table tbody');
    if (rates) {
        var refreshRates = sortable(rates, autosave(document.getElementById('save-status'), function () {
            var orders = {};
            Array.from(rates.children).forEach(function (row, i) { orders[row.getAttribute('data-rate-id')] = i + 1; });
            return { action: 'update_rate_order', rate_orders: JSON.stringify(orders) };
        }));

        var filter = document.getElementById('rates-bank-filter');
        if (filter) {
            filter.addEventListener('click', function (e) {
                var tab = e.target.closest('[data-bank]');
                if (!tab) return;
                var bank = tab.getAttribute('data-bank');
                filter.querySelectorAll('[data-bank]').forEach(function (b) { b.setAttribute('aria-pressed', String(b === tab)); });
                Array.from(rates.children).forEach(function (row) { row.hidden = bank !== 'all' && row.getAttribute('data-bank') !== bank; });
                refreshRates();
            });
        }
    }
})();
