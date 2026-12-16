(function () {
    'use strict';

    var form = document.getElementById('pr-form');
    if (!form) { return; }

    var all = document.getElementById('pr-all');
    var picks = Array.prototype.slice.call(form.querySelectorAll('.pr-pick'));
    var count = document.getElementById('pr-count');
    var msg = document.getElementById('pr-msg');
    var find = document.getElementById('pr-find');

    function chosen() { return picks.filter(function (p) { return p.checked; }); }
    function tally() { count.textContent = chosen().length + ' selected'; }

    all.addEventListener('change', function () {
        picks.forEach(function (p) { if (p.closest('tr').hidden === false) { p.checked = all.checked; } });
        tally();
    });
    picks.forEach(function (p) { p.addEventListener('change', tally); });

    find.addEventListener('input', function () {
        var q = find.value.trim().toLowerCase();
        Array.prototype.forEach.call(document.querySelectorAll('#pr-body tr'), function (tr) {
            tr.hidden = q !== '' && tr.getAttribute('data-find').indexOf(q) === -1;
        });
    });
    tally();

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var ids = chosen().map(function (p) { return p.value; });
        var reason = document.getElementById('pr-reason').value.trim();
        if (ids.length === 0) { msg.textContent = 'Tick at least one person.'; return; }
        if (reason.length < 5) { msg.textContent = 'Write the reason first.'; return; }
        if (!document.getElementById('pr-confirm').checked) { msg.textContent = 'Tick the confirmation box first.'; return; }
        if (!window.confirm('Take back points for ' + ids.length + ' person(s) from PMS?')) { return; }

        var go = document.getElementById('pr-go');
        var total = { r: 0, f: 0, u: 0 };
        var done = 0;
        go.disabled = true;

        function finish() {
            window.location.href = form.getAttribute('data-next') + '&r=' + total.r + '&f=' + total.f + '&u=' + total.u;
        }

        function step() {
            var chunk = ids.splice(0, 25);
            var body = new URLSearchParams({ csrf_token: form.getAttribute('data-csrf'), action: 'retract_step', reason: reason, confirm: '1' });
            chunk.forEach(function (id) { body.append('ids[]', id); });
            fetch(form.getAttribute('data-url'), { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (!d.ok) { msg.textContent = d.message; go.disabled = false; if (done > 0) { finish(); } return; }
                    total.r += d.retracted; total.f += d.failed; total.u += d.uncertain;
                    done += chunk.length;
                    if (ids.length === 0 || d.uncertain > 0 || (d.retracted === 0 && d.failed > 0)) { finish(); return; }
                    msg.textContent = 'Retracted ' + total.r + '…';
                    step();
                })
                .catch(function () { msg.textContent = 'Stopped. Reload to see what was retracted before trying again.'; });
        }
        msg.textContent = 'Working…';
        step();
    });
})();
