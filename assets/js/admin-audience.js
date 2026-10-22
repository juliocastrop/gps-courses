/**
 * GPS Courses - Audience admin.
 *
 *  - Settings › Topics and roles: reorder rows by dragging the handle or with
 *    the up / down buttons (then "Save order"); confirm merge and archive.
 *  - Course editor › "Interested people": automatic / by-hand topics, live
 *    announcement counts, the list of people, test email and the confirmed send.
 */
(function () {
    'use strict';

    var cfg = window.gpsAudience || {};
    var t = cfg.i18n || {};

    function fmt(text, value) {
        return String(text || '').replace('%s', value);
    }

    function num(n) {
        try { return Number(n).toLocaleString(); } catch (e) { return String(n); }
    }

    /* ---------------------------------------------------------------
     * Settings: order
     * ------------------------------------------------------------- */

    function markMoved(form, row) {
        var status = form.querySelector('[data-gps-aud-order-status]');
        if (status) { status.textContent = t.moved || 'Order changed. Save the order to apply it.'; }
        if (row) { row.classList.add('is-moved'); }
        var save = form.querySelector('[data-gps-aud-save-order]');
        if (save) { save.classList.add('gps-set-btn--primary'); save.classList.remove('gps-set-btn--secondary'); }
    }

    document.querySelectorAll('[data-gps-aud-order]').forEach(function (form) {
        var body = form.querySelector('[data-gps-aud-sort]');
        if (!body) { return; }

        form.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-gps-aud-move]');
            if (!btn) { return; }
            e.preventDefault();
            var row = btn.closest('tr');
            var dir = btn.getAttribute('data-gps-aud-move');
            if (dir === 'up' && row.previousElementSibling) {
                body.insertBefore(row, row.previousElementSibling);
            } else if (dir === 'down' && row.nextElementSibling) {
                body.insertBefore(row.nextElementSibling, row);
            } else {
                return;
            }
            markMoved(form, row);
            btn.focus();
        });

        // Drag by the handle
        var dragging = null;
        body.addEventListener('mousedown', function (e) {
            var handle = e.target.closest('.gps-aud-handle');
            var row = e.target.closest('tr');
            if (row) { row.draggable = !!handle; }
        });
        body.addEventListener('dragstart', function (e) {
            dragging = e.target.closest('tr');
            if (!dragging) { return; }
            dragging.classList.add('is-dragging');
            if (e.dataTransfer) { e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', dragging.getAttribute('data-id') || ''); }
        });
        body.addEventListener('dragover', function (e) {
            if (!dragging) { return; }
            e.preventDefault();
            var over = e.target.closest('tr');
            if (!over || over === dragging) { return; }
            var box = over.getBoundingClientRect();
            body.insertBefore(dragging, (e.clientY - box.top) > box.height / 2 ? over.nextElementSibling : over);
        });
        body.addEventListener('dragend', function () {
            if (!dragging) { return; }
            dragging.classList.remove('is-dragging');
            dragging.draggable = false;
            markMoved(form, dragging);
            dragging = null;
        });
    });

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-gps-aud-confirm]');
        if (!btn) { return; }
        var kind = btn.getAttribute('data-gps-aud-confirm');
        var msg = kind === 'merge' ? t.confirmMerge : t.confirmArchive;
        if (msg && !window.confirm(msg)) { e.preventDefault(); }
    });

    /* ---------------------------------------------------------------
     * Course editor: "Interested people"
     * ------------------------------------------------------------- */

    var ann = document.querySelector('[data-gps-ann]');
    if (!ann || !window.fetch) { return; }

    var postId = ann.getAttribute('data-post');
    var statusEl = ann.querySelector('[data-gps-ann-status]');
    var peopleEl = ann.querySelector('[data-gps-ann-people]');
    var confirmEl = ann.querySelector('[data-gps-ann-confirm]');
    var sendBtn = ann.querySelector('[data-gps-ann-send]');
    var listBtn = ann.querySelector('[data-gps-ann-list]');
    var testBtn = ann.querySelector('[data-gps-ann-test]');
    var targetEl = ann.querySelector('[data-gps-ann-target]');
    var previewEl = ann.querySelector('[data-gps-ann-preview]');
    var topicsBox = ann.querySelector('[data-gps-ann-topics]');

    function status(text, tone) {
        if (!statusEl) { return; }
        statusEl.textContent = text || '';
        statusEl.classList.toggle('is-ok', tone === 'ok');
        statusEl.classList.toggle('is-error', tone === 'error');
    }

    // Automatic / by hand
    ann.querySelectorAll('[data-gps-ann-mode]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            var manual = ann.querySelector('[data-gps-ann-mode][value="manual"]').checked;
            if (topicsBox) {
                topicsBox.classList.toggle('is-off', !manual);
                topicsBox.querySelectorAll('input').forEach(function (i) { i.disabled = !manual; });
            }
            status(t.unsaved, '');
        });
    });
    if (topicsBox) {
        topicsBox.addEventListener('change', function () { status(t.unsaved, ''); });
    }

    function params(extra) {
        var data = new FormData();
        data.append('nonce', cfg.nonce || '');
        data.append('post_id', postId);
        data.append('target', targetEl ? targetEl.value : '');
        ann.querySelectorAll('[data-gps-ann-leave]').forEach(function (box) {
            if (box.checked) { data.append('leave[]', box.value); }
        });
        Object.keys(extra || {}).forEach(function (k) { data.append(k, extra[k]); });
        return data;
    }

    function call(action, extra) {
        var data = params(extra);
        data.append('action', 'gps_announce_' + action);
        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data })
            .then(function (r) { return r.json(); });
    }

    function setCount(n) {
        if (sendBtn) {
            sendBtn.setAttribute('data-count', n);
            sendBtn.textContent = fmt(t.sendN, num(n));
            sendBtn.disabled = !n;
        }
        if (listBtn) {
            listBtn.textContent = fmt(t.seeN, num(n));
            listBtn.disabled = !n;
        }
    }

    function render(d) {
        ['interest', 'topics', 'final'].forEach(function (k) {
            var el = ann.querySelector('[data-gps-ann-n="' + k + '"]');
            if (el) { el.textContent = num(d[k]); }
        });
        Object.keys(d.excluded || {}).forEach(function (k) {
            var el = ann.querySelector('[data-gps-ann-ex="' + k + '"]');
            if (el) { el.textContent = d.excluded[k] ? fmt(t.leftOut || '(%s left out)', num(d.excluded[k])) : ''; }
        });
        var subject = ann.querySelector('[data-gps-ann-subject]');
        if (subject && d.subject) { subject.textContent = d.subject; }
        setCount(d.final);
    }

    function refresh() {
        if (peopleEl) { peopleEl.hidden = true; peopleEl.innerHTML = ''; }
        if (confirmEl) { confirmEl.hidden = true; }
        status(t.counting, '');
        return call('count').then(function (json) {
            if (json && json.success) {
                render(json.data);
                status('', '');
            } else {
                status(json && json.data && json.data.message ? json.data.message : t.error, 'error');
            }
        }).catch(function () { status(t.error, 'error'); });
    }

    ann.querySelectorAll('[data-gps-ann-leave]').forEach(function (box) {
        box.addEventListener('change', refresh);
    });
    if (targetEl && targetEl.tagName === 'SELECT') {
        targetEl.addEventListener('change', function () {
            if (previewEl) {
                var url = new URL(previewEl.href, window.location.href);
                url.searchParams.set('target', targetEl.value);
                previewEl.href = url.toString();
            }
            refresh();
        });
    }

    function cell(row, text) {
        var td = document.createElement('td');
        td.textContent = text || '';
        row.appendChild(td);
    }

    if (listBtn) {
        listBtn.addEventListener('click', function () {
            if (peopleEl && !peopleEl.hidden) { peopleEl.hidden = true; return; }
            status(t.counting, '');
            call('count', { list: 1 }).then(function (json) {
                if (!json || !json.success) { status(t.error, 'error'); return; }
                render(json.data);
                status('', '');
                var table = document.createElement('table');
                var head = document.createElement('tr');
                [t.colName, t.colWhy, t.colRole].forEach(function (h) {
                    var th = document.createElement('th');
                    th.scope = 'col';
                    th.textContent = h;
                    head.appendChild(th);
                });
                var thead = document.createElement('thead');
                thead.appendChild(head);
                table.appendChild(thead);
                var tbody = document.createElement('tbody');
                (json.data.people || []).forEach(function (p) {
                    var tr = document.createElement('tr');
                    cell(tr, (p.name ? p.name + ' · ' : '') + p.email);
                    cell(tr, p.why);
                    cell(tr, p.role);
                    tbody.appendChild(tr);
                });
                table.appendChild(tbody);
                peopleEl.innerHTML = '';
                peopleEl.appendChild(table);
                peopleEl.hidden = false;
            }).catch(function () { status(t.error, 'error'); });
        });
    }

    if (testBtn) {
        testBtn.addEventListener('click', function () {
            testBtn.disabled = true;
            status(t.sending, '');
            call('test').then(function (json) {
                status(json && json.data && json.data.message ? json.data.message : t.error, json && json.success ? 'ok' : 'error');
            }).catch(function () { status(t.error, 'error'); })
              .then(function () { testBtn.disabled = false; });
        });
    }

    if (sendBtn && confirmEl) {
        sendBtn.addEventListener('click', function () {
            var n = parseInt(sendBtn.getAttribute('data-count') || '0', 10);
            if (!n) { status(t.nobody, 'error'); return; }
            confirmEl.innerHTML = '';
            var p = document.createElement('p');
            p.textContent = fmt(t.confirm, num(n));
            var yes = document.createElement('button');
            yes.type = 'button';
            yes.className = 'button button-primary';
            yes.textContent = t.yes || 'Send';
            var no = document.createElement('button');
            no.type = 'button';
            no.className = 'button';
            no.textContent = t.cancel || 'Cancel';
            no.style.marginLeft = '8px';
            confirmEl.appendChild(p);
            confirmEl.appendChild(yes);
            confirmEl.appendChild(no);
            confirmEl.hidden = false;
            yes.focus();

            no.addEventListener('click', function () { confirmEl.hidden = true; sendBtn.focus(); });
            yes.addEventListener('click', function () {
                yes.disabled = true;
                no.disabled = true;
                status(t.sending, '');
                call('send', { expected: n }).then(function (json) {
                    confirmEl.hidden = true;
                    if (json && json.success) {
                        status(json.data.message, 'ok');
                        sendBtn.disabled = true;
                    } else {
                        status(json && json.data && json.data.message ? json.data.message : t.error, 'error');
                        if (json && json.data && json.data.count !== null && json.data.count !== undefined) {
                            refresh().then(function () {
                                status(json.data.message, 'error');
                            });
                        }
                    }
                }).catch(function () { status(t.error, 'error'); confirmEl.hidden = true; });
            });
        });
    }
})();
