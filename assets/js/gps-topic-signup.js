/**
 * GPS Courses - topic sign-up ("Be the first to know") on the topic pages
 * (Audience_Signup::render_section).
 *
 * Topic pages are served from the FlyingPress cache, so the nonce printed in
 * the HTML may have expired: ask admin-ajax for a fresh one (gpsc_form_nonce)
 * right before sending, like the "next dates" form.
 */
(function () {
    'use strict';

    var cfg = window.gpsTopicSignup || {};
    var i18n = cfg.i18n || {};

    function ajaxUrl(form) {
        return cfg.ajaxUrl || form.getAttribute('action') || '/wp-admin/admin-ajax.php';
    }

    function post(url, data) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: data
        }).then(function (r) { return r.json(); });
    }

    function freshNonce(url) {
        var data = new FormData();
        data.append('action', 'gpsc_form_nonce');
        data.append('for', 'gpsc_topic_signup');
        return post(url, data)
            .then(function (json) { return json && json.success && json.data ? json.data.nonce : null; })
            .catch(function () { return null; });
    }

    function show(form, ok, message) {
        var box = form.querySelector('.gps-tsign__msg');
        if (!box) { return; }
        box.textContent = message;
        box.classList.toggle('is-ok', ok);
        box.classList.toggle('is-error', !ok);
        box.hidden = false;
    }

    function setBusy(form, busy) {
        var btn = form.querySelector('.gps-tsign__btn');
        if (!btn) { return; }
        if (busy) {
            btn.dataset.label = btn.dataset.label || btn.textContent;
            btn.textContent = i18n.sending || 'Sending…';
        } else if (btn.dataset.label) {
            btn.textContent = btn.dataset.label;
        }
        btn.disabled = busy;
        form.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    function send(form, nonce, retried) {
        var data = new FormData(form);
        data.set('ajax', '1');
        if (nonce) { data.set('nonce', nonce); }
        return post(ajaxUrl(form), data).then(function (json) {
            if (!json.success && json.data && json.data.code === 'bad_nonce' && !retried) {
                return freshNonce(ajaxUrl(form)).then(function (n) { return send(form, n, true); });
            }
            return json;
        });
    }

    function submit(form) {
        var email = form.querySelector('input[name="email"]');
        if (email && (!email.value.trim() || (email.checkValidity && !email.checkValidity()))) {
            email.setAttribute('aria-invalid', 'true');
            show(form, false, i18n.email || 'Enter a valid email address.');
            email.focus();
            return;
        }
        if (email) { email.removeAttribute('aria-invalid'); }

        setBusy(form, true);
        freshNonce(ajaxUrl(form))
            .then(function (nonce) { return send(form, nonce, false); })
            .then(function (json) {
                var msg = json && json.data && json.data.message ? json.data.message : (i18n.error || 'Something went wrong. Please try again.');
                if (json && json.success) {
                    var fields = form.querySelector('.gps-tsign__fields');
                    if (fields) { fields.hidden = true; }
                    show(form, true, msg);
                    var box = form.querySelector('.gps-tsign__msg');
                    if (box) { box.setAttribute('tabindex', '-1'); box.focus(); }
                } else {
                    show(form, false, msg);
                    setBusy(form, false);
                }
            })
            .catch(function () {
                show(form, false, i18n.error || 'Something went wrong. Please try again.');
                setBusy(form, false);
            });
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.classList || !form.classList.contains('gps-tsign')) { return; }
        if (!window.fetch || !window.FormData) { return; } // plain POST fallback
        e.preventDefault();
        submit(form);
    });

    // "Get notified of new dates": move focus into the form after the jump
    document.addEventListener('click', function (e) {
        var link = e.target && e.target.closest ? e.target.closest('a[href="#gps-topic-notify"]') : null;
        if (!link) { return; }
        var section = document.getElementById('gps-topic-notify');
        if (!section) { return; }
        e.preventDefault();
        section.scrollIntoView({ behavior: 'smooth', block: 'start' });
        var field = section.querySelector('.gps-tsign__fields:not([hidden]) input:not([type="hidden"]), .gps-tsign__fields:not([hidden]) button');
        if (field) {
            setTimeout(function () { field.focus({ preventScroll: true }); }, 350);
        }
        if (history.replaceState) { history.replaceState(null, '', '#gps-topic-notify'); }
    });
})();
