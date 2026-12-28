/**
 * Cybokron — Fullwidth / Normal layout toggle
 */
(function () {
    'use strict';

    var STORAGE_KEY = 'cybokron_layout';

    function getStoredLayout() {
        try {
            var stored = localStorage.getItem(STORAGE_KEY);
            return stored === 'fullwidth' || stored === 'normal' ? stored : null;
        } catch (e) {
            return null;
        }
    }

    function getDefaultLayout() {
        return document.documentElement.getAttribute('data-layout-default') || 'normal';
    }

    function applyLayout(layout) {
        document.documentElement.setAttribute('data-layout', layout);

        var isFullwidth = layout === 'fullwidth';

        document.querySelectorAll('[data-layout-toggle]').forEach(function (btn) {
            var label = isFullwidth
                ? btn.getAttribute('data-label-collapse') || 'Switch to normal'
                : btn.getAttribute('data-label-expand') || 'Switch to fullwidth';
            btn.setAttribute('aria-pressed', String(isFullwidth));
            btn.setAttribute('title', label);
            var text = btn.querySelector('[data-layout-label]');
            if (text) text.textContent = label;
        });
    }

    function initLayout() {
        var stored = getStoredLayout();
        var layout = stored || getDefaultLayout();
        applyLayout(layout);
    }

    function toggleLayout() {
        var current = document.documentElement.getAttribute('data-layout') || getDefaultLayout();
        var next = current === 'fullwidth' ? 'normal' : 'fullwidth';
        try {
            localStorage.setItem(STORAGE_KEY, next);
        } catch (e) {}
        applyLayout(next);
    }

    initLayout();

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initLayout);
    }

    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-layout-toggle]')) {
            toggleLayout();
        }
    });
})();
