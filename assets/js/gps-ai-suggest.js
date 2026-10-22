/**
 * Course editor "AI suggestions" (GPSC\AI_Suggest). Builds the draft cards with
 * DOM nodes and textContent only (AI text is never parsed as HTML). Accepting
 * fills the editor's own fields; image alt texts and the meta description are
 * also saved right away.
 */
(function () {
    'use strict';

    var cfg = window.gpsAiSuggest || {};
    var t = cfg.i18n || {};
    var box = document.querySelector('#gpsc_ai_suggest .gps-ais');
    if (!box) { return; }
    var postId = box.getAttribute('data-post');
    var status = box.querySelector('.gps-ais__status');
    var results = box.querySelector('.gps-ais__results');

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined && text !== null) { n.textContent = text; }
        return n;
    }

    function button(label, cls) {
        var b = el('button', 'gps-ais__btn gps-ais__btn--small' + (cls ? ' ' + cls : ''), label);
        b.type = 'button';
        return b;
    }

    function post(action, data) {
        var body = new FormData();
        body.append('action', action);
        body.append('nonce', cfg.nonce);
        Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
        return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json(); });
    }

    function setStatus(text, isError) {
        status.textContent = text || '';
        status.classList.toggle('is-error', !!isError);
    }

    function issues(list) {
        if (!list || !list.length) { return null; }
        return el('p', 'gps-ais__issue', (t.check || 'Check:') + ' ' + list.join('; '));
    }

    function fire(input) {
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function done(card, text) {
        card.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
        card.appendChild(el('p', 'gps-ais__done', text));
    }

    /* ---------- Summary ---------- */
    function summaryCard(s) {
        var card = el('section', 'gps-ais__card');
        card.appendChild(el('h4', '', t.summary));
        card.appendChild(el('p', 'gps-ais__current', (t.current || 'Current:') + ' ' + (s.current || t.none)));
        var ta = el('textarea');
        ta.rows = 2;
        ta.maxLength = 220;
        ta.value = s.text;
        ta.setAttribute('aria-label', t.summary);
        card.appendChild(ta);
        var warn = issues(s.issues);
        if (warn) { card.appendChild(warn); }
        var row = el('div', 'gps-ais__row');
        var ok = button(t.accept, 'gps-ais__btn--primary');
        var no = button(t.discard, 'gps-ais__btn--ghost');
        ok.addEventListener('click', function () {
            var field = document.getElementById('gps-tagline');
            if (field) { field.value = ta.value.trim(); fire(field); }
            done(card, t.accepted);
        });
        no.addEventListener('click', function () { card.remove(); });
        row.appendChild(ok);
        row.appendChild(no);
        card.appendChild(row);
        return card;
    }

    /* ---------- FAQs ---------- */
    function addFaqRow(q, a) {
        var list = document.getElementById('gps-course-faqs');
        var tpl = document.getElementById('gps-course-faqs-tpl');
        if (!list || !tpl) { return false; }
        var holder = document.createElement('div');
        holder.innerHTML = tpl.innerHTML.trim(); // the plugin's own row template (no AI text)
        var row = holder.firstElementChild;
        if (!row) { return false; }
        var qi = row.querySelector('input');
        var ai = row.querySelector('textarea');
        if (qi) { qi.value = q; }
        if (ai) { ai.value = a; }
        list.appendChild(row);
        return true;
    }

    function faqsCard(faqs) {
        var card = el('section', 'gps-ais__card');
        card.appendChild(el('h4', '', t.faqs + ' (' + faqs.length + ')'));
        var items = [];
        faqs.forEach(function (f, i) {
            var wrap = el('div', 'gps-ais__faq' + (f.issues && f.issues.length ? ' is-check' : ''));
            var cb = el('input');
            cb.type = 'checkbox';
            cb.checked = !(f.issues && f.issues.length);
            cb.setAttribute('aria-label', (t.keep || 'Keep this question') + ' ' + (i + 1));
            var fields = el('div', 'gps-ais__faq-fields');
            var q = el('input');
            q.type = 'text';
            q.value = f.q;
            q.setAttribute('aria-label', 'Question ' + (i + 1));
            var a = el('textarea');
            a.rows = 3;
            a.value = f.a;
            a.setAttribute('aria-label', 'Answer ' + (i + 1));
            fields.appendChild(q);
            fields.appendChild(a);
            var warn = issues(f.issues);
            if (warn) { fields.appendChild(warn); }
            wrap.appendChild(cb);
            wrap.appendChild(fields);
            card.appendChild(wrap);
            items.push({ cb: cb, q: q, a: a });
        });
        var row = el('div', 'gps-ais__row');
        var ok = button(t.addFaqs, 'gps-ais__btn--primary');
        var no = button(t.discard, 'gps-ais__btn--ghost');
        ok.addEventListener('click', function () {
            var added = 0;
            items.forEach(function (it) {
                if (it.cb.checked && it.q.value.trim() && it.a.value.trim() && addFaqRow(it.q.value.trim(), it.a.value.trim())) { added++; }
            });
            if (added) { done(card, t.accepted); }
        });
        no.addEventListener('click', function () { card.remove(); });
        row.appendChild(ok);
        row.appendChild(no);
        card.appendChild(row);
        return card;
    }

    /* ---------- Meta description ---------- */
    function metaCard(m) {
        var card = el('section', 'gps-ais__card');
        card.appendChild(el('h4', '', t.meta));
        card.appendChild(el('p', 'gps-ais__current', (t.current || 'Current:') + ' ' + (m.current || t.none)));
        var ta = el('textarea');
        ta.rows = 2;
        ta.maxLength = 160;
        ta.value = m.text;
        ta.setAttribute('aria-label', t.meta);
        card.appendChild(ta);
        var warn = issues(m.issues);
        if (warn) { card.appendChild(warn); }
        var row = el('div', 'gps-ais__row');
        var ok = button(t.accept, 'gps-ais__btn--primary');
        var no = button(t.discard, 'gps-ais__btn--ghost');
        ok.addEventListener('click', function () {
            var text = ta.value.trim();
            var yoast = document.getElementById('yoast_wpseo_metadesc');
            post('gpsc_ai_save_meta', { post_id: postId, meta: text }).then(function (r) {
                if (yoast) { yoast.value = text; fire(yoast); } // so Update keeps it
                done(card, r && r.success ? t.saved : t.error);
                if (!yoast) { card.appendChild(el('p', 'gps-ais__issue', t.noYoast)); }
            }).catch(function () { setStatus(t.error, true); });
        });
        no.addEventListener('click', function () { card.remove(); });
        row.appendChild(ok);
        row.appendChild(no);
        card.appendChild(row);
        return card;
    }

    /* ---------- Image alt texts ---------- */
    function altCard(list) {
        var card = el('section', 'gps-ais__card');
        card.appendChild(el('h4', '', t.alt));
        if (!list.length) {
            card.appendChild(el('p', 'gps-ais__current', t.noAlt));
            return card;
        }
        card.appendChild(el('p', 'gps-ais__current', t.altNote));
        list.forEach(function (item) {
            var wrap = el('div', 'gps-ais__alt');
            var img = el('img');
            img.src = item.thumb || '';
            img.alt = '';
            var right = el('div', 'gps-ais__faq-fields');
            var input = el('input');
            input.type = 'text';
            input.value = item.alt;
            input.maxLength = 125;
            input.setAttribute('aria-label', t.alt);
            var warn = issues(item.issues);
            var row = el('div', 'gps-ais__row');
            var ok = button(t.accept, 'gps-ais__btn--primary');
            ok.addEventListener('click', function () {
                post('gpsc_ai_save_alt', { attachment_id: item.id, alt: input.value.trim() }).then(function (r) {
                    ok.disabled = true;
                    row.appendChild(el('span', 'gps-ais__done', r && r.success ? t.saved : t.error));
                }).catch(function () { setStatus(t.error, true); });
            });
            row.appendChild(ok);
            right.appendChild(input);
            if (warn) { right.appendChild(warn); }
            right.appendChild(row);
            wrap.appendChild(img);
            wrap.appendChild(right);
            card.appendChild(wrap);
        });
        return card;
    }

    box.querySelectorAll('.gps-ais__actions button').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var kind = btn.getAttribute('data-kind');
            box.querySelectorAll('.gps-ais__actions button').forEach(function (b) { b.disabled = true; });
            setStatus(t.working);
            post('gpsc_ai_suggest', { post_id: postId, kind: kind }).then(function (r) {
                if (!r || !r.success) { throw new Error((r && r.data && r.data.message) || t.error); }
                var d = r.data;
                results.textContent = '';
                if (d.kind === 'summary_faq') {
                    if (d.summary && d.summary.text) { results.appendChild(summaryCard(d.summary)); }
                    if (d.faqs && d.faqs.length) { results.appendChild(faqsCard(d.faqs)); }
                } else {
                    if (d.meta && d.meta.text) { results.appendChild(metaCard(d.meta)); }
                    results.appendChild(altCard(d.alt || []));
                }
                setStatus('');
            }).catch(function (e) {
                setStatus(e && e.message ? e.message : t.error, true);
            }).then(function () {
                box.querySelectorAll('.gps-ais__actions button').forEach(function (b) { b.disabled = false; });
            });
        });
    });
})();
