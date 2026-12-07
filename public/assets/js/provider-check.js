/* Provider check: tick all, filter, search and the count of ticked rows. No page logic beyond that. */
(function () {
    'use strict';
    document.querySelectorAll('form[data-pc]').forEach(init);

    function init(form) {
    var count = form.querySelector('[data-pc-count]');
    var rows = Array.prototype.slice.call(form.querySelectorAll('[data-pc-row]'));
    var kind = 'all';
    var needle = '';

    function shown(tr) { return !tr.hidden; }

    function refresh() {
        var n = rows.filter(function (box) { return box.checked && shown(box.closest('tr')); }).length;
        if (count) { count.textContent = n + ' selected'; }
    }

    function applyFilter() {
        form.querySelectorAll('tbody tr[data-kind]').forEach(function (tr) {
            var okKind = kind === 'all' || tr.getAttribute('data-kind') === kind;
            var okText = needle === '' || (tr.getAttribute('data-text') || '').indexOf(needle) !== -1;
            tr.hidden = !(okKind && okText);
        });
        refresh();
    }

    form.addEventListener('change', function (e) {
        var all = e.target.closest('[data-pc-all]');
        if (all) {
            var group = all.getAttribute('data-pc-all');
            rows.forEach(function (box) {
                if (box.getAttribute('data-pc-row') === group && shown(box.closest('tr'))) { box.checked = all.checked; }
            });
        }
        refresh();
    });

    form.addEventListener('click', function (e) {
        var chip = e.target.closest('[data-pc-filter]');
        if (!chip) { return; }
        kind = chip.getAttribute('data-pc-filter');
        form.querySelectorAll('[data-pc-filter]').forEach(function (c) { c.classList.toggle('on', c === chip); });
        applyFilter();
    });

    var search = form.querySelector('[data-pc-search]');
    if (search) {
        search.addEventListener('input', function () { needle = search.value.trim().toLowerCase(); applyFilter(); });
    }

    refresh();
    }
})();

/* Provider check: runs a long job (asking PMS, registering people) a few at a time so no request runs long. */
(function () {
    'use strict';
    var box = document.querySelector('[data-pc-ajax]');
    if (!box) { return; }

    var msg = box.querySelector('[data-pc-msg]');
    var busy = false;

    function say(text) { if (msg) { msg.textContent = text; msg.hidden = text === ''; } }

    function step(button, action, first) {
        var body = new FormData();
        body.append('csrf_token', box.getAttribute('data-csrf'));
        body.append('upload', box.getAttribute('data-upload'));
        body.append('action', action);
        if (first) { body.append('first', '1'); }
        return fetch(box.getAttribute('data-pc-ajax'), { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (r) {
                if (r.message) { say(r.message); }
                if (r.left > 0) { say((r.message ? r.message + ' ' : '') + r.left + ' left'); return step(button, action, false); }
                window.location.reload();
            });
    }

    box.addEventListener('click', function (e) {
        var button = e.target.closest('[data-pc-run]');
        if (!button || busy) { return; }
        var ask = button.getAttribute('data-pc-confirm');
        if (ask && !window.confirm(ask)) { return; }
        busy = true;
        box.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
        say('Working...');
        step(button, button.getAttribute('data-pc-run'), true).catch(function () {
            say('That stopped part-way. Reload the page and try again.');
            busy = false;
        });
    });
})();
