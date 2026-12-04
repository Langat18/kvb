/* Provider check: tick all, filter, search and the count of ticked rows. No page logic beyond that. */
(function () {
    'use strict';
    var form = document.querySelector('form[data-pc]');
    if (!form) { return; }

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
})();
