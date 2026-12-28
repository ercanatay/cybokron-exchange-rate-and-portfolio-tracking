/**
 * Groups and tags: open and close the edit forms, keep the colour fields of a form in step.
 */
(function () {
    'use strict';

    function setColour(form, value) {
        var hex = value.toUpperCase();
        var label = hex;
        form.querySelectorAll('.grp-opts input').forEach(function (radio) {
            radio.checked = radio.value === hex;
            if (radio.checked) label = radio.getAttribute('aria-label');
        });
        form.querySelector('input[type=color]').value = hex.toLowerCase();
        form.querySelector('[data-grp-hex]').value = hex;
        form.querySelector('.grp-pick .dot').style.setProperty('--c', hex);
        form.querySelector('[data-grp-label]').textContent = label;
    }

    function show(form) {
        form.hidden = false;
        form.querySelector('input[name$=_name]').focus();
    }

    document.addEventListener('click', function (e) {
        var button = e.target.closest('[data-grp-edit],[data-grp-cancel],[data-grp-first]');
        if (!button) return;
        if (button.dataset.grpEdit) {
            show(document.getElementById(button.dataset.grpEdit));
        } else if (button.dataset.grpFirst) {
            show(document.getElementById(button.dataset.grpFirst));
            button.hidden = true;
        } else {
            var form = document.getElementById(button.dataset.grpCancel);
            form.reset();
            setColour(form, form.querySelector('input[type=color]').value);
            form.hidden = true;
            document.querySelector('[data-grp-edit="' + form.id + '"]').focus();
        }
    });

    document.querySelectorAll('.grp-form,.grp-add').forEach(function (form) {
        var colour = form.querySelector('input[type=color]');
        colour.addEventListener('input', function () { setColour(form, colour.value); });
        form.querySelector('.grp-opts').addEventListener('change', function (e) { setColour(form, e.target.value); });
        // "2f6fde" works too; anything that is not a colour goes back to the last good one.
        form.querySelector('[data-grp-hex]').addEventListener('change', function (e) {
            var code = '#' + e.target.value.trim().replace(/^#/, '');
            setColour(form, /^#[0-9a-f]{6}$/i.test(code) ? code : colour.value);
        });
    });
})();
