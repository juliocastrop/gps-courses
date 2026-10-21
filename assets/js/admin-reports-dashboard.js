/* GPS Courses › Reports dashboard: course table sort / search / filter,
 * attendee filters, edition picker, exports live row count + preview.
 * Vanilla JS, no dependencies. Everything works without it except the
 * client-side sorting / filtering and the live count. */
(function () {
    'use strict';

    var cfg = window.gpsReportsDashboard || { i18n: {} };
    var t = function (key, fallback) { return (cfg.i18n && cfg.i18n[key]) || fallback; };
    var root = document.getElementById('gps-rd');
    if (!root) { return; }

    /* ---------- Course table ---------- */
    root.querySelectorAll('[data-gps-rd-table]').forEach(function (card) {
        var tbody = card.querySelector('tbody');
        if (!tbody) { return; }
        var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
        var search = card.querySelector('[data-gps-rd-search]');
        var state = card.querySelector('[data-gps-rd-state]');
        var none = card.querySelector('[data-gps-rd-none]');
        var shown = card.querySelector('[data-gps-rd-shown]');

        function apply() {
            var q = search ? search.value.trim().toLowerCase() : '';
            var s = state ? state.value : '';
            var n = 0;
            rows.forEach(function (tr) {
                var ok = (!q || (tr.getAttribute('data-search') || '').indexOf(q) !== -1) &&
                         (!s || tr.getAttribute('data-state') === s);
                tr.hidden = !ok;
                if (ok) { n++; }
            });
            if (none) { none.hidden = n > 0; }
            if (shown) { shown.textContent = (q || s) ? '· ' + t('shown', '%d shown').replace('%d', n) : ''; }
        }
        if (search) { search.addEventListener('input', apply); }
        if (state) { state.addEventListener('change', apply); }

        card.querySelectorAll('[data-gps-rd-sort]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var key = btn.getAttribute('data-gps-rd-sort');
                var num = btn.getAttribute('data-type') === 'num';
                var th = btn.closest('th');
                var dir = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
                card.querySelectorAll('th[aria-sort]').forEach(function (h) { h.setAttribute('aria-sort', 'none'); });
                th.setAttribute('aria-sort', dir);
                var mul = dir === 'ascending' ? 1 : -1;
                rows.sort(function (a, b) {
                    var x = a.getAttribute('data-' + key) || '';
                    var y = b.getAttribute('data-' + key) || '';
                    if (num) { return (parseFloat(x) - parseFloat(y)) * mul; }
                    return x.localeCompare(y) * mul;
                });
                rows.forEach(function (tr) { tbody.appendChild(tr); });
            });
        });
    });

    /* ---------- Attendee filters ---------- */
    root.querySelectorAll('[data-gps-rd-attendees]').forEach(function (card) {
        var buttons = card.querySelectorAll('[data-gps-rd-filter]');
        var rows = card.querySelectorAll('tbody tr');
        var none = card.querySelector('[data-gps-rd-none]');
        buttons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                var f = btn.getAttribute('data-gps-rd-filter');
                var n = 0;
                buttons.forEach(function (b) { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
                rows.forEach(function (tr) {
                    var ok = !f || tr.getAttribute('data-state') === f;
                    tr.hidden = !ok;
                    if (ok) { n++; }
                });
                if (none) { none.hidden = n > 0; }
            });
        });
    });

    /* ---------- Edition picker: submit on change ---------- */
    root.querySelectorAll('[data-gps-rd-autosubmit] select').forEach(function (sel) {
        sel.addEventListener('change', function () { sel.form.submit(); });
    });

    /* ---------- Exports: live count + preview ---------- */
    var form = root.querySelector('[data-gps-rd-export]');
    if (form && cfg.ajaxurl) {
        var out = form.querySelector('[data-gps-rd-rows]');
        var preview = form.querySelector('[data-gps-rd-preview]');
        var fileEl = form.querySelector('[data-gps-rd-filename]');
        var timer = null;
        var seq = 0;

        var count = function () {
            var data = new FormData(form);
            data.set('action', 'gps_report_export_count');
            data.set('nonce', cfg.nonce || '');
            data.delete('_wpnonce');
            if (!form.querySelector('input[name="cols[]"]:checked')) {
                out.textContent = t('nocols', 'Pick at least one column.');
                if (preview) { preview.hidden = true; }
                return;
            }
            var mine = ++seq;
            out.textContent = t('counting', 'Counting rows…');
            fetch(cfg.ajaxurl, { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (mine !== seq) { return; }
                    if (!res || !res.success) { throw new Error('fail'); }
                    var n = res.data.count;
                    out.textContent = n === 1 ? t('row', '1 row will be exported') : t('rows', '%s rows will be exported').replace('%s', n.toLocaleString());
                    if (fileEl && res.data.filename) {
                        var ext = form.querySelector('button[value="xlsx"]') ? '' : '.csv';
                        fileEl.textContent = ext ? res.data.filename.replace(/\.xlsx$/, ext) : res.data.filename;
                    }
                    renderPreview(res.data);
                })
                .catch(function () {
                    if (mine === seq) { out.textContent = t('error', 'Could not count the rows. Try again.'); }
                });
        };

        var renderPreview = function (d) {
            if (!preview) { return; }
            preview.textContent = '';
            if (!d.preview || !d.preview.length) { preview.hidden = true; return; }
            var table = document.createElement('table');
            var cap = document.createElement('caption');
            cap.textContent = t('preview', 'Preview of the first 5 rows');
            table.appendChild(cap);
            var thead = document.createElement('thead');
            var hr = document.createElement('tr');
            d.columns.forEach(function (c) {
                var th = document.createElement('th');
                th.scope = 'col';
                th.textContent = c;
                hr.appendChild(th);
            });
            thead.appendChild(hr);
            table.appendChild(thead);
            var tb = document.createElement('tbody');
            d.preview.forEach(function (row) {
                var tr = document.createElement('tr');
                row.forEach(function (cell) {
                    var td = document.createElement('td');
                    td.textContent = cell;
                    tr.appendChild(td);
                });
                tb.appendChild(tr);
            });
            table.appendChild(tb);
            preview.appendChild(table);
            preview.hidden = false;
        };

        var later = function () {
            clearTimeout(timer);
            timer = setTimeout(count, 300);
        };
        form.addEventListener('change', later);
        form.addEventListener('input', function (e) {
            if (e.target && e.target.type === 'date') { later(); }
        });
        // Typing a date fires input + change: both go through the same 300 ms debounce
        form.addEventListener('submit', function (e) {
            if (!form.querySelector('input[name="cols[]"]:checked')) {
                e.preventDefault();
                out.textContent = t('nocols', 'Pick at least one column.');
            }
        });
        count();
    }
})();
