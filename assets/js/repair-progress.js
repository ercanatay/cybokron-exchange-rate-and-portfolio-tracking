/**
 * Cybokron — live repair dialog, fed by the event stream of api_repair_stream.php.
 *
 * Read with fetch instead of EventSource: EventSource hides the HTTP status (rate limit, expired session)
 * and reconnects by itself, which would start a second repair.
 */
(function () {
    'use strict';

    var data = uiData('repair-data');
    var dialog = document.getElementById('repair-dialog');
    if (!data || !dialog) return;

    var text = data.text;
    var byId = function (id) { return document.getElementById(id); };
    var title = byId('repair-dialog-title');
    var result = byId('repair-result');
    var list = byId('repair-steps');
    var bar = dialog.querySelector('.bar');
    var select = byId('repair-bank');
    var startButton = byId('repair-start');
    var startHtml = startButton ? startButton.innerHTML : '';

    var bankId = '';
    var running = false;
    var started = false;   // the server began a repair, so the page behind is out of date
    var steps = {};        // step → { status, message }
    var stop = null;       // the step that ended the repair early
    var beganAt = 0;
    var timer = null;
    var tokenReady = Promise.resolve();

    function fill(template, values) {
        return template.replace(/\{\{(\w+)\}\}/g, function (all, name) { return name in values ? values[name] : all; });
    }

    function translate(message) {
        for (var i = 0; i < data.messages.length; i++) {
            var m = new RegExp(data.messages[i][0]).exec(message || '');
            if (m) return fill(data.messages[i][1], m);
        }
        return message || '';
    }

    function el(tag, className, content) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (content) node.textContent = content;
        return node;
    }

    function seconds(ms) {
        var digits = ms >= 100 ? 1 : 2;
        return fill(text.seconds, { n: (ms / 1000).toLocaleString(document.documentElement.lang, { minimumFractionDigits: digits, maximumFractionDigits: digits }) });
    }

    function drawStep(name, status, message, ms) {
        var li = list.querySelector('[data-step="' + CSS.escape(name) + '"]');
        if (!li) return;
        steps[name] = { status: status, message: message };
        li.className = 'obs-' + status;
        if (status === 'in_progress') li.setAttribute('aria-current', 'step');
        else li.removeAttribute('aria-current');

        var mark = li.querySelector('.obs-mark');
        if (status === 'in_progress') mark.replaceChildren(el('span', 'obs-spin'));
        else if (data.icons[status]) mark.innerHTML = data.icons[status];
        else mark.textContent = li.dataset.number;

        var body = li.querySelector('.obs-body');
        body.replaceChildren(body.firstChild);
        if (message) body.appendChild(el('span', 's muted obs-x', message));

        var end = li.querySelector('.obs-end');
        end.replaceChildren(el('b', '', data.states[status] || status));
        if (typeof ms === 'number') end.appendChild(el('span', 's muted num', seconds(ms)));
    }

    function drawProgress() {
        var done = data.steps.filter(function (s) { return ['success', 'skipped'].indexOf(steps[s[0]].status) !== -1; }).length;
        var percent = Math.round(done / data.steps.length * 100);
        byId('repair-count').textContent = fill(text.done, { done: done, total: data.steps.length });
        bar.setAttribute('aria-valuenow', percent);
        bar.firstElementChild.style.width = percent + '%';
    }

    function drawTime() {
        var s = Math.floor((Date.now() - beganAt) / 1000);
        byId('repair-time').textContent = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    }

    function drawControls() {
        byId('repair-hide').hidden = !running;
        byId('repair-wait').hidden = !running;
        if (!startButton) return;
        select.disabled = running;
        if (running) startButton.replaceChildren(el('span', 'obs-spin'), text.running);
        else startButton.innerHTML = startHtml;
    }

    function reset() {
        steps = {};
        stop = null;
        started = false;
        result.replaceChildren();
        list.replaceChildren.apply(list, data.steps.map(function (s, i) {
            var li = el('li');
            li.dataset.step = s[0];
            li.dataset.number = i + 1;
            var mark = el('span', 'obs-mark');
            mark.setAttribute('aria-hidden', 'true');
            var body = el('div', 'obs-body');
            body.appendChild(el('span', 'obs-lab', s[1]));
            li.append(mark, body, el('span', 'obs-end'));
            return li;
        }));
        data.steps.forEach(function (s) { drawStep(s[0], 'pending'); });
        drawProgress();
        ['repair-retry', 'repair-fetch', 'repair-close'].forEach(function (id) { byId(id).hidden = true; });
    }

    /** Ends the run. kind: gain | loss | warn; rest: the state of steps that never reported an end. */
    function finish(kind, strong, message, rest) {
        if (!running) return;
        running = false;
        clearInterval(timer);
        drawTime();
        data.steps.forEach(function (s) {
            var step = steps[s[0]];
            if (step.status === 'pending' || step.status === 'in_progress') drawStep(s[0], rest, step.message);
        });
        drawProgress();
        drawControls();

        var note = el('div', 'note ' + kind);
        note.innerHTML = data.icons[kind];
        var body = el('div', 'obs-x');
        if (strong) body.append(el('strong', '', strong + '.'), ' ');
        body.append(message);
        note.append(body);
        result.replaceChildren(note);

        title.textContent = fill(text.ended, { bank: data.banks[bankId] });
        byId('repair-retry').hidden = kind === 'gain';
        byId('repair-fetch').hidden = kind !== 'gain';
        byId('repair-close').hidden = false;
        byId('repair-close').textContent = started ? text.closeReload : text.close;
        uiDialog(dialog);
        dialog.scrollTop = 0;
        byId('repair-close').focus({ preventScroll: true });
    }

    function complete(event) {
        if (event.status === 'success') {
            finish('gain', text.success, fill(text.rates, { n: event.rates_count }), 'none');
            return;
        }
        if (stop && stop.status === 'skipped') {
            finish('warn', text.notStarted, stop.message, 'none');
            return;
        }
        var message = translate(event.message);
        if (stop) {
            message = fill(text.stopped, { step: stop.number, reason: stop.message });
            // Saving switches the old configuration off first, so from that step on this is not certain.
            if (stop.number < 6) message += (/[.!?]$/.test(message) ? ' ' : '. ') + text.unchanged;
        }
        finish('loss', text.failed, message, 'none');
    }

    function handle(name, event) {
        if (name === 'step') {
            started = true;
            var message = translate(event.message);
            drawStep(event.step, event.status, message, event.duration_ms);
            drawProgress();
            var number = data.steps.findIndex(function (s) { return s[0] === event.step; }) + 1;
            // A failed or skipped GitHub step does not end the repair.
            if (number && event.step !== 'github_commit' && (event.status === 'error' || event.status === 'skipped')) {
                stop = { number: number, status: event.status, message: message };
            }
            var li = list.querySelector('[data-step="' + CSS.escape(event.step) + '"]');
            if (li && dialog.open) li.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        } else if (name === 'complete') {
            complete(event);
        } else if (name === 'error') {
            finish('loss', '', translate(event.message), 'none');
        }
    }

    /** One "event: …\ndata: …" block. */
    function parse(block) {
        var name = 'message';
        var body = '';
        block.split(/\r?\n/).forEach(function (line) {
            if (line.indexOf('event:') === 0) name = line.slice(6).trim();
            else if (line.indexOf('data:') === 0) body += line.slice(5).trim();
        });
        var event;
        try {
            event = JSON.parse(body);
        } catch (e) {
            return;
        }
        handle(name, event);
    }

    /** The server accepts a token once, so every answer leaves this page (all its forms too) with an old one. */
    async function renewToken() {
        try {
            var html = await (await fetch('observability.php', { cache: 'no-store' })).text();
            var fresh = new DOMParser().parseFromString(html, 'text/html').getElementById('repair-data');
            data.csrf = JSON.parse(fresh.textContent).csrf;
            document.querySelectorAll('input[name="csrf_token"]').forEach(function (input) { input.value = data.csrf; });
        } catch (e) {
            // Signed out or offline: the next request reports it.
        }
    }

    async function read(id) {
        var response;
        await tokenReady;
        var url = 'api_repair_stream.php?bank_id=' + encodeURIComponent(id) + '&csrf_token=' + encodeURIComponent(data.csrf);
        try {
            response = await fetch(url, { headers: { Accept: 'text/event-stream' }, cache: 'no-store' });
        } catch (e) {
            finish('loss', '', text.unreachable, 'none');
            return;
        }
        tokenReady = renewToken();
        if (!response.ok || (response.headers.get('Content-Type') || '').indexOf('text/event-stream') !== 0) {
            var refused = { 429: text.rateLimit, 400: text.invalid, 403: text.invalid }[response.status];
            finish('loss', refused ? text.notStarted : '', refused || text.connection, refused ? 'none' : 'unknown');
            return;
        }
        var reader = response.body.getReader();
        var decoder = new TextDecoder();
        var buffer = '';
        try {
            while (running) {
                var chunk = await reader.read();
                if (chunk.done) break;
                buffer += decoder.decode(chunk.value, { stream: true });
                var blocks = buffer.split(/\r?\n\r?\n/);
                buffer = blocks.pop();
                blocks.forEach(parse);
            }
        } catch (e) {
            // Dropped mid-stream; reported below.
        }
        finish('loss', '', text.connection, 'unknown');
    }

    function start(id) {
        if (running) {
            uiDialog(dialog);
            if (String(id) !== bankId) uiToast(fill(text.busy, { bank: data.banks[bankId] }), 'info');
            return;
        }
        if (!data.banks[id]) return;
        bankId = String(id);
        running = true;
        beganAt = Date.now();
        if (select) select.value = bankId;
        byId('repair-fetch').elements.bank_id.value = bankId;
        title.textContent = fill(text.repairing, { bank: data.banks[bankId] });
        reset();
        drawControls();
        drawTime();
        timer = setInterval(drawTime, 1000);
        uiDialog(dialog);
        read(bankId);
    }

    document.addEventListener('click', function (e) {
        var button = e.target.closest('[data-repair]');
        if (button) start(button.getAttribute('data-repair'));
        else if (e.target.closest('#repair-start')) start(running ? bankId : select.value);
        else if (e.target.closest('#repair-retry')) start(bankId);
    });

    // Closing while it runs only hides the window. Afterwards the tables behind need the new log rows.
    dialog.addEventListener('close', function () {
        // The event can arrive late, when finish() has already opened the window again.
        if (!running && started && !dialog.open) window.location.reload();
    });

    window.addEventListener('beforeunload', function (e) {
        if (running) e.preventDefault();
    });
})();
