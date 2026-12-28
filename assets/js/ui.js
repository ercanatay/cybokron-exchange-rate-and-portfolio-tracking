/**
 * Cybokron — shared interface behaviour: dialogs, confirm, menus, toasts.
 *
 *   data-open="id"      open <dialog id>          data-close   close the dialog around the element
 *   data-autoopen       on a dialog: open it when the page loads
 *   data-menu="id"      show or hide #id (language menu, phone menu, tag menu)
 *   data-confirm="…"    on a form or a button: ask in the shared dialog first
 *   data-goto           on a select: go to the chosen option's value
 *
 * Globals: uiDialog(id), uiClose(id), uiConfirm(text, onOk), uiToast(text, 'gain'|'loss'|'info'), uiData(id)
 */
(function () {
    'use strict';

    function dialog(id) {
        var el = typeof id === 'string' ? document.getElementById(id) : id;
        if (el && !el.open) el.showModal();
        return el;
    }

    function close(id) {
        var el = typeof id === 'string' ? document.getElementById(id) : id;
        if (el && el.open) el.close();
    }

    var onOk = null;

    function ask(text, callback) {
        var box = document.getElementById('ui-confirm');
        if (!box) {
            if (window.confirm(text)) callback();
            return;
        }
        document.getElementById('ui-confirm-text').textContent = text;
        onOk = callback;
        dialog(box);
    }

    function toast(text, kind) {
        var host = document.getElementById('ui-toasts');
        if (!host) return;
        var note = document.createElement('div');
        note.className = 'note ' + (kind || 'info');
        note.setAttribute('role', kind === 'loss' ? 'alert' : 'status');
        note.textContent = text;
        host.appendChild(note);
        setTimeout(function () { note.remove(); }, kind === 'loss' ? 8000 : 4000);
    }

    function data(id) {
        var el = document.getElementById(id);
        try {
            return el ? JSON.parse(el.textContent) : null;
        } catch (e) {
            return null;
        }
    }

    function menu(button, open) {
        var target = document.getElementById(button.getAttribute('data-menu'));
        if (!target) return;
        target.hidden = !open;
        button.setAttribute('aria-expanded', String(open));
    }

    function closeMenus(except) {
        document.querySelectorAll('[data-menu][aria-expanded="true"]').forEach(function (button) {
            if (button !== except) menu(button, false);
        });
    }

    window.uiDialog = dialog;
    window.uiClose = close;
    window.uiConfirm = ask;
    window.uiToast = toast;
    window.uiData = data;

    // Capture phase: the question comes before any other handler of the same click or submit.
    document.addEventListener('click', function (e) {
        var el = e.target.closest('button[data-confirm], a[data-confirm]');
        if (!el || el.dataset.confirmed) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        ask(el.getAttribute('data-confirm'), function () {
            el.dataset.confirmed = '1';
            el.click();
            delete el.dataset.confirmed;
        });
    }, true);

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm') || form.dataset.confirmed) return;
        var submitter = e.submitter;
        e.preventDefault();
        e.stopImmediatePropagation();
        ask(form.getAttribute('data-confirm'), function () {
            form.dataset.confirmed = '1';
            form.requestSubmit(submitter || undefined);
            delete form.dataset.confirmed;
        });
    }, true);

    document.addEventListener('click', function (e) {
        var target = e.target;
        if (!(target instanceof Element)) return;

        if (target.closest('#ui-confirm-ok')) {
            var callback = onOk;
            onOk = null;
            close('ui-confirm');
            if (callback) callback();
            return;
        }
        var opener = target.closest('[data-open]');
        if (opener) dialog(opener.getAttribute('data-open'));

        var closer = target.closest('[data-close]');
        if (closer) close(closer.closest('dialog'));

        // A click on the dialog element itself lands on its backdrop or bare edge.
        if (target.matches('dialog[open]')) {
            var r = target.getBoundingClientRect();
            if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) close(target);
        }

        var button = target.closest('[data-menu]');
        if (button) {
            closeMenus(button);
            menu(button, button.getAttribute('aria-expanded') !== 'true');
        } else {
            document.querySelectorAll('[data-menu][aria-expanded="true"]').forEach(function (b) {
                var box = document.getElementById(b.getAttribute('data-menu'));
                if (box && !box.contains(target)) menu(b, false);
            });
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        var open = document.querySelector('[data-menu][aria-expanded="true"]');
        if (open) {
            closeMenus();
            open.focus();
        }
    });

    document.addEventListener('change', function (e) {
        if (e.target instanceof HTMLSelectElement && e.target.hasAttribute('data-goto')) {
            var to = new URL(e.target.value, window.location.href);
            // Same site only, so a value can never run as a javascript: address.
            if (to.origin === window.location.origin) window.location.assign(to.pathname + to.search + to.hash);
        }
    });

    document.querySelectorAll('dialog[data-autoopen]').forEach(dialog);
})();
