/*
 * Small page actions, driven by data- attributes instead of inline onclick/onchange handlers
 * (the Content-Security-Policy does not allow inline handlers).
 *
 *   data-confirm="Question?"       on a button, link or form: ask first; Cancel stops the click or submit
 *   data-prompt-note="Question"    on a submit button: ask for an optional note, put it in the form's review_note field; Cancel stops
 *   data-autosubmit                on a select: submit its form when the choice changes
 *   data-print                     on a button: open the print dialog
 *   data-href="/where"             on a table row: a click anywhere on the row (not on a link or control) goes there
 */
(function () {
    'use strict';

    if (window.__uiActions) { return; }   // the pager template can include this more than once
    window.__uiActions = true;

    function text(value) {
        return String(value || '').replace(/\\n/g, '\n');
    }

    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-print],[data-prompt-note],[data-confirm],[data-href]');
        if (!el) { return; }

        if (el.hasAttribute('data-print')) {
            window.print();
            return;
        }

        if (el.hasAttribute('data-prompt-note')) {
            var note = window.prompt(text(el.getAttribute('data-prompt-note')));
            if (note === null) {
                e.preventDefault();
                return;
            }
            if (el.form && el.form.elements.review_note) {
                el.form.elements.review_note.value = note;
            }
            return;
        }

        if (el.hasAttribute('data-confirm') && el.tagName !== 'FORM') {
            if (!window.confirm(text(el.getAttribute('data-confirm')))) {
                e.preventDefault();
            }
            return;
        }

        if (el.hasAttribute('data-href') && !e.target.closest('a,button,input,select,textarea,label')) {
            window.location.href = el.getAttribute('data-href');
        }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (form && form.tagName === 'FORM' && form.hasAttribute('data-confirm')) {
            if (!window.confirm(text(form.getAttribute('data-confirm')))) {
                e.preventDefault();
            }
        }
    });

    document.addEventListener('change', function (e) {
        var el = e.target;
        if (el && el.hasAttribute && el.hasAttribute('data-autosubmit') && el.form) {
            el.form.submit();
        }
    });
})();
