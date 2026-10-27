/**
 * GPS Courses - course reviews (front end).
 *
 *  - Course page Reviews section: edition chips, sort, "Show all N reviews".
 *    Without this script every review is listed in the server order.
 *  - Review page: star labels, character count, remove confirmation, copy text.
 */
(function () {
    'use strict';

    var cfg  = window.gpsReviews || {};
    var i18n = cfg.i18n || {};

    function fmt(str) {
        var args = Array.prototype.slice.call(arguments, 1);
        var n = 0;
        return String(str || '').replace(/%(\d\$)?[sd]/g, function (m, pos) {
            var i = pos ? parseInt(pos, 10) - 1 : n++;
            return args[i] !== undefined ? args[i] : '';
        });
    }

    /* ------------------------------------------------------------
     * Course page section
     * ------------------------------------------------------------ */
    function initSection(root) {
        var grid   = root.querySelector('[data-gps-rv-grid]');
        var tools  = root.querySelector('[data-gps-rv-tools]');
        var more   = root.querySelector('[data-gps-rv-more]');
        var sort   = root.querySelector('[data-gps-rv-sort]');
        var status = root.querySelector('[data-gps-rv-status]');
        var chips  = root.querySelectorAll('.gps-rv-chip');
        if (!grid) {
            return;
        }
        var first   = parseInt(root.getAttribute('data-first'), 10) || 6;
        var cards   = Array.prototype.slice.call(grid.querySelectorAll('.gps-rv-card:not([data-gps-rv-fixed])'));
        var fixed   = grid.querySelector('[data-gps-rv-fixed]');
        var state   = { edition: '', sort: 'recent', all: false };

        if (tools) {
            tools.hidden = false;
        }

        function apply(announce) {
            var list = cards.filter(function (c) {
                return !state.edition || c.getAttribute('data-edition') === state.edition;
            });
            list.sort(function (a, b) {
                var ra = +a.getAttribute('data-rating'), rb = +b.getAttribute('data-rating');
                var ta = +a.getAttribute('data-time'), tb = +b.getAttribute('data-time');
                if (state.sort === 'high' && ra !== rb) { return rb - ra; }
                if (state.sort === 'low' && ra !== rb) { return ra - rb; }
                return tb - ta;
            });
            cards.forEach(function (c) { c.hidden = true; });
            list.forEach(function (c, i) {
                grid.appendChild(c);
                c.hidden = !state.all && i >= first;
            });
            if (fixed) {
                grid.appendChild(fixed);
            }
            if (more) {
                more.hidden = state.all || list.length <= first;
                more.textContent = fmt(i18n.showAll || 'Show all %d reviews', list.length);
            }
            if (announce && status) {
                var shown = list.filter(function (c) { return !c.hidden; }).length;
                status.textContent = fmt(i18n.shown || '%d reviews shown', shown);
            }
        }

        Array.prototype.forEach.call(chips, function (chip) {
            if (chip.tagName !== 'BUTTON') {
                return;
            }
            chip.addEventListener('click', function () {
                state.edition = chip.getAttribute('data-edition') || '';
                Array.prototype.forEach.call(chips, function (c) {
                    if (c.tagName === 'BUTTON') {
                        c.setAttribute('aria-pressed', c === chip ? 'true' : 'false');
                    }
                });
                apply(true);
            });
        });
        if (sort) {
            sort.addEventListener('change', function () {
                state.sort = sort.value;
                apply(true);
            });
        }
        if (more) {
            more.addEventListener('click', function () {
                var firstHidden = cards.filter(function (c) { return c.hidden && (!state.edition || c.getAttribute('data-edition') === state.edition); })[0];
                state.all = true;
                apply(true);
                if (firstHidden) {
                    firstHidden.setAttribute('tabindex', '-1');
                    firstHidden.focus({ preventScroll: false });
                }
            });
        }
        apply(false);
    }

    /* ------------------------------------------------------------
     * Review form
     * ------------------------------------------------------------ */
    function initForm(form) {
        var row   = form.querySelector('[data-gps-rv-stars]');
        var label = form.querySelector('[data-gps-rv-starlabel]');
        if (row) {
            var inputs = row.querySelectorAll('input[type="radio"]');
            var paint = function () {
                var val = 0;
                Array.prototype.forEach.call(inputs, function (i) { if (i.checked) { val = +i.value; } });
                Array.prototype.forEach.call(row.querySelectorAll('label'), function (l, idx) {
                    l.classList.toggle('is-on', idx < val);
                });
                if (label) {
                    var on = row.querySelector('label[for="gps-rvp-star-' + val + '"]');
                    label.textContent = on ? on.getAttribute('data-label') : '';
                }
            };
            Array.prototype.forEach.call(inputs, function (i) { i.addEventListener('change', paint); });
            paint();
        }

        var body  = form.querySelector('[data-gps-rv-body]');
        var count = form.querySelector('[data-gps-rv-count]');
        if (body && count) {
            var min = +count.getAttribute('data-min') || 40;
            var max = +count.getAttribute('data-max') || 3000;
            var initial = count.textContent;
            var timer = null;
            var update = function () {
                var len = body.value.trim().length;
                if (!len) {
                    count.textContent = initial;
                    count.classList.remove('is-short');
                    return;
                }
                count.classList.toggle('is-short', len < min);
                count.textContent = len < min
                    ? fmt(i18n.needMore || '%d more characters needed', min - len)
                    : fmt(i18n.chars || '%1$d / %2$d characters', len, max);
            };
            // Announce after typing pauses, not on every key
            body.addEventListener('input', function () {
                clearTimeout(timer);
                timer = setTimeout(update, 400);
            });
            update();
        }

        var alertBox = form.querySelector('[data-gps-rv-alert]');
        if (alertBox) {
            alertBox.focus();
        }
    }

    function initRemove(form) {
        form.addEventListener('submit', function (e) {
            if (!window.confirm(i18n.confirmRemove || 'Remove your review?')) {
                e.preventDefault();
            }
        });
    }

    function initCopy(btn) {
        var area = document.querySelector('[data-gps-rv-copytext]');
        var out  = document.querySelector('[data-gps-rv-copied]');
        if (!area) {
            return;
        }
        btn.addEventListener('click', function () {
            var done = function () { if (out) { out.textContent = i18n.copied || 'Copied'; } };
            var fail = function () {
                area.focus();
                area.select();
                if (out) { out.textContent = i18n.copyFail || 'Select the text and copy it.'; }
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(area.value).then(done, fail);
                return;
            }
            area.focus();
            area.select();
            try {
                if (document.execCommand('copy')) { done(); } else { fail(); }
            } catch (err) {
                fail();
            }
        });
    }

    function init() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-gps-rv]'), initSection);
        Array.prototype.forEach.call(document.querySelectorAll('[data-gps-rv-form]'), initForm);
        Array.prototype.forEach.call(document.querySelectorAll('[data-gps-rv-remove]'), initRemove);
        Array.prototype.forEach.call(document.querySelectorAll('[data-gps-rv-copy]'), initCopy);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
