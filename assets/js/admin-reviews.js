/**
 * GPS Courses › Course reviews (admin) and Settings › Course reviews.
 * Everything works without this script; it adds confirmations, autosubmit
 * filters, "Approve with reply" wording, copy buttons and the "same list"
 * switch for the notification recipients.
 */
(function () {
    'use strict';

    var cfg  = window.gpsReviewsAdmin || {};
    var i18n = cfg.i18n || {};

    function each(sel, fn) {
        Array.prototype.forEach.call(document.querySelectorAll(sel), fn);
    }

    // Confirm hide / archive
    each('[data-gps-rv-confirm]', function (btn) {
        btn.addEventListener('click', function (e) {
            var kind = btn.getAttribute('data-gps-rv-confirm');
            var msg  = kind === 'archive' ? i18n.confirmArchive : i18n.confirmHide;
            if (msg && !window.confirm(msg)) {
                e.preventDefault();
            }
        });
    });

    // Filters: change → submit
    each('[data-gps-autosubmit]', function (sel) {
        sel.addEventListener('change', function () {
            if (sel.form) {
                sel.form.submit();
            }
        });
    });

    // "Approve & publish" says "Approve with reply" once a reply is written
    each('.gps-rv-row__form', function (form) {
        var btn  = form.querySelector('[data-gps-rv-approve]');
        var area = form.querySelector('textarea[name="reply"]');
        if (!btn || !area) {
            return;
        }
        var plain = btn.textContent;
        var sync = function () {
            btn.textContent = area.value.trim() ? btn.getAttribute('data-with-reply') : plain;
        };
        area.addEventListener('input', sync);
        sync();
    });

    // Requests: copy the review link
    each('[data-gps-rv-copy]', function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-gps-rv-copy'));
            var cell  = btn.closest('td');
            var out   = cell ? cell.querySelector('.gps-rv-copied') : null;
            if (!input) {
                return;
            }
            var say = function (t) { if (out) { out.textContent = t; } };
            var fallback = function () {
                input.focus();
                input.select();
                try {
                    say(document.execCommand('copy') ? i18n.copied : i18n.copyFail);
                } catch (err) {
                    say(i18n.copyFail);
                }
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(input.value).then(function () { say(i18n.copied); }, fallback);
            } else {
                fallback();
            }
        });
    });

    // Settings: the own recipients list is only used when "same list" is off
    var same = document.querySelector('[data-gps-rv-same]');
    var box  = document.querySelector('[data-gps-rv-emails] textarea');
    if (same && box) {
        var own = box.getAttribute('data-own') || '';
        var shared = box.getAttribute('data-shared') || '';
        var syncSame = function () {
            if (same.checked) {
                if (!box.readOnly) {
                    own = box.value;
                }
                box.readOnly = true;
                box.value = shared;
            } else {
                box.readOnly = false;
                box.value = own;
            }
        };
        same.addEventListener('change', syncSame);
        box.readOnly = same.checked;
    }
})();
