/**
 * GPS Courses › Ticket types: editor (post.php / post-new.php for gps_ticket)
 * and grouped list (admin.php?page=gps-ticket-types).
 *
 * Editor: the WordPress form is posted as is. This script only
 *  - moves the post title input (#title) and the Publish / Update / Save
 *    draft buttons into the cards (same nodes, so post.js keeps working),
 *  - turns the "What's included" textarea (gps_ticket_features, one item per
 *    line) into a list of inputs and writes them back into the textarea,
 *  - copies a product picked with WooCommerce's search into gps_wc_product_id,
 *  - keeps the header, the sold counter, the timeline and the preview live.
 * Without it, WordPress's title, Publish box, textarea and ID input stay.
 */
(function ($) {
    'use strict';

    var cfg = window.gpsTicketTypes || {};
    var t = cfg.i18n || {};

    /** sprintf for %s / %d / %1$s */
    function fmt(str) {
        var args = Array.prototype.slice.call(arguments, 1);
        var i = 0;
        return String(str || '').replace(/%(\d+)\$[sd]|%[sd]/g, function (m, pos) {
            var v = pos ? args[parseInt(pos, 10) - 1] : args[i++];
            return v === undefined ? '' : String(v);
        });
    }

    function money(value) {
        var n = parseFloat(value);
        if (isNaN(n)) {
            return '';
        }
        var dec = Math.abs(n - Math.round(n)) < 0.005 ? 0 : 2;
        var s;
        try {
            s = n.toLocaleString(undefined, { minimumFractionDigits: dec, maximumFractionDigits: dec });
        } catch (e) {
            s = n.toFixed(dec);
        }
        return (cfg.currency || '$') + s;
    }

    /** "2026-10-01T09:00" or "2026-10-01" → Date (local), or null */
    function parseLocal(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?/.exec(String(v || ''));
        if (!m) {
            return null;
        }
        return new Date(+m[1], +m[2] - 1, +m[3], m[4] ? +m[4] : 0, m[5] ? +m[5] : 0);
    }

    function shortDate(d) {
        try {
            return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
        } catch (e) {
            return d.toDateString();
        }
    }

    var CHECK_SVG = '<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3 8.5l3 3 7-7" fill="none" stroke="#b08d4f" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

    /* ============================================================
     * Editor
     * ============================================================ */

    function initEditor(app) {
        var form = document.getElementById('post');
        var title = document.getElementById('title');
        var publish = document.getElementById('publish');
        var titleSlot = app.querySelector('[data-gps-title-slot]');
        var saveSlot = app.querySelector('[data-gps-save-slot]');
        if (!form || !title || !publish || !titleSlot || !saveSlot) {
            return; // keep WordPress's own title and Publish box
        }

        // 1. Title input into the Ticket card (the label there points to #title)
        var prompt = document.getElementById('title-prompt-text');
        if (prompt && prompt.parentNode) {
            prompt.parentNode.removeChild(prompt);
        }
        titleSlot.appendChild(title);
        title.removeAttribute('size');

        // 2. Save draft (when there is one) then Publish / Update. Same DOM
        // order as WordPress: pressing Enter in a field still triggers the
        // first one (Save draft on a draft, Update on a published ticket).
        var draft = document.getElementById('save-post');
        if (draft) {
            draft.value = t.saveDraft || draft.value;
            saveSlot.appendChild(draft);
        }
        if (publish.name === 'save') {
            publish.value = t.save || publish.value;
        } else if (app.getAttribute('data-can-publish') === '1' && /^(auto-draft|draft|pending)$/.test((document.getElementById('original_post_status') || {}).value || '')) {
            publish.value = t.publish || publish.value;
        }
        saveSlot.appendChild(publish);
        // While saving, post.js marks these buttons .disabled (styled in the CSS)

        app.classList.add('is-ready');
        document.body.classList.add('gps-tt-ready');

        var heading = app.querySelector('[data-gps-heading]');
        var price = document.getElementById('gps_ticket_price');
        var seats = document.getElementById('gps_ticket_quantity');
        var soldOut = document.getElementById('gps_manual_sold_out');
        var sold = parseInt(app.getAttribute('data-sold'), 10) || 0;

        var features = initFeatures(app, form, update);
        initProduct(app);
        var timeline = initTimeline(app);

        // 3. Header, sold counter and preview follow the fields
        var pvName = app.querySelector('[data-gps-pv-name]');
        var pvPrice = app.querySelector('[data-gps-pv-price]');
        var pvList = app.querySelector('[data-gps-pv-list]');
        var pvSeats = app.querySelector('[data-gps-pv-seats]');
        var soldOf = app.querySelector('[data-gps-sold-of]');
        var soldBar = app.querySelector('[data-gps-sold-bar]');

        function update() {
            var name = title.value.trim();
            if (heading) {
                heading.textContent = name || t.newTicket || '';
            }
            if (pvName) {
                pvName.textContent = name || t.untitled || '';
            }
            if (pvPrice) {
                pvPrice.textContent = money(price && price.value) || '—';
            }
            if (pvList) {
                pvList.innerHTML = '';
                features.items().forEach(function (text) {
                    var li = document.createElement('li');
                    var span = document.createElement('span');
                    li.innerHTML = CHECK_SVG;
                    span.textContent = text;
                    li.appendChild(span);
                    pvList.appendChild(li);
                });
            }
            var raw = seats ? seats.value.trim() : '';
            var total = raw === '' ? null : Math.max(0, parseInt(raw, 10) || 0);
            var left = total === null ? null : Math.max(0, total - sold);
            if (soldOf) {
                soldOf.textContent = total === null ? (t.noSeats || '') : fmt(t.ofSeats, total, left);
            }
            if (soldBar) {
                soldBar.style.width = (total ? Math.min(100, Math.round(sold * 100 / total)) : 0) + '%';
            }
            if (pvSeats) {
                var out = (soldOut && soldOut.checked) || left === 0;
                pvSeats.textContent = out ? (t.soldOut || '') : (left === null ? '' : fmt(t.seatsLeft, left));
                pvSeats.classList.toggle('is-out', !!out);
            }
        }

        [title, price, seats].forEach(function (el) {
            if (el) {
                el.addEventListener('input', update);
            }
        });
        if (soldOut) {
            soldOut.addEventListener('change', update);
        }
        update();
        if (timeline) {
            timeline();
        }
    }

    /**
     * "What's included": one input per line. The textarea keeps the posted
     * value; it is rewritten only once the list has been edited, so an
     * untouched ticket posts exactly what it had.
     */
    function initFeatures(app, form, onChange) {
        var plain = app.querySelector('[data-gps-features-plain]');
        var textarea = document.getElementById('gps_ticket_features');
        var box = app.querySelector('[data-gps-features]');
        var list = app.querySelector('[data-gps-features-list]');
        var addBtn = app.querySelector('[data-gps-feature-add]');
        var api = {
            items: function () {
                return textarea ? textarea.value.split(/\r\n|\r|\n/).map(function (s) { return s.trim(); }).filter(Boolean) : [];
            }
        };
        if (!plain || !textarea || !box || !list || !addBtn) {
            if (textarea) {
                textarea.addEventListener('input', function () { onChange(); });
            }
            return api;
        }
        var dirty = false;

        function inputs() {
            return Array.prototype.slice.call(list.querySelectorAll('input'));
        }
        api.items = function () {
            return inputs().map(function (i) { return i.value.trim(); }).filter(Boolean);
        };
        function sync() {
            if (dirty) {
                textarea.value = api.items().join('\n');
            }
            onChange();
        }
        function relabel() {
            inputs().forEach(function (input, n) {
                input.setAttribute('aria-label', fmt(t.item, n + 1));
                var btn = input.parentNode.querySelector('button');
                if (btn) {
                    btn.setAttribute('aria-label', fmt(t.removeItem, n + 1, input.value.trim()));
                }
            });
        }
        function addRow(value, after, focus) {
            var row = document.createElement('div');
            row.className = 'gps-tt-feature';
            var input = document.createElement('input');
            input.type = 'text';
            input.value = value || '';
            input.autocomplete = 'off';
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'gps-tt-feature__remove';
            btn.innerHTML = '<span aria-hidden="true">×</span>';
            row.appendChild(input);
            row.appendChild(btn);
            if (after && after.nextSibling) {
                list.insertBefore(row, after.nextSibling);
            } else {
                list.appendChild(row);
            }
            relabel();
            if (focus) {
                input.focus();
            }
            return input;
        }

        list.addEventListener('input', function () {
            dirty = true;
            relabel();
            sync();
        });
        list.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.gps-tt-feature__remove') : null;
            if (!btn) {
                return;
            }
            var row = btn.parentNode;
            var next = row.nextElementSibling || row.previousElementSibling;
            list.removeChild(row);
            dirty = true;
            relabel();
            sync();
            if (next) {
                next.querySelector('input').focus();
            } else {
                addBtn.focus();
            }
        });
        // Enter adds the next item instead of submitting the post form
        list.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.isComposing && e.target.tagName === 'INPUT') {
                e.preventDefault();
                addRow('', e.target.parentNode, true);
            }
        });
        addBtn.addEventListener('click', function () {
            addRow('', null, true);
        });

        var lines = textarea.value.split(/\r\n|\r|\n/).map(function (s) { return s.trim(); }).filter(Boolean);
        if (lines.length) {
            lines.forEach(function (line) { addRow(line); });
        } else {
            addRow('');
        }
        box.hidden = false;
        plain.hidden = true;
        form.addEventListener('submit', function () {
            if (dirty) {
                textarea.value = api.items().join('\n');
            }
        });
        return api;
    }

    /**
     * WooCommerce product: "Link another…" opens WooCommerce's product search
     * (select2, initialized by wc-enhanced-select). The pick only sets the
     * gps_wc_product_id input, which is what the form posts.
     */
    function initProduct(app) {
        var input = document.getElementById('gps_wc_product_id');
        var linkBtn = app.querySelector('[data-gps-product-link]');
        var pick = app.querySelector('[data-gps-product-pick]');
        var plain = app.querySelector('[data-gps-product-plain]');
        var cancel = app.querySelector('[data-gps-product-cancel]');
        var name = app.querySelector('[data-gps-product-name]');
        var meta = app.querySelector('[data-gps-product-meta]');
        if (!input || !linkBtn || !pick || !plain) {
            return;
        }
        var select = pick.querySelector('select');
        var $select = select ? $(select) : null;
        // Only once wc-enhanced-select has turned it into a product search
        if (!$select || !$select.hasClass('select2-hidden-accessible')) {
            return; // the product ID input stays as it is
        }
        var newBtn = app.querySelector('[data-gps-product-new]');
        var original = { id: input.value, name: name ? name.textContent : '', meta: meta ? meta.textContent : '' };
        plain.hidden = true;
        linkBtn.hidden = false;
        if (newBtn) {
            newBtn.hidden = false;
            newBtn.addEventListener('click', function () {
                input.value = '0'; // the save handler creates a product when the ID is 0
                if (name) {
                    name.textContent = t.newProduct || '';
                }
                if (meta) {
                    meta.textContent = t.newProductHelp || '';
                }
                if (cancel) {
                    pick.hidden = false;
                    linkBtn.setAttribute('aria-expanded', 'true');
                }
            });
        }

        function open() {
            pick.hidden = false;
            linkBtn.setAttribute('aria-expanded', 'true');
            var fn = $.fn.selectWoo ? 'selectWoo' : 'select2';
            if ($select.hasClass('select2-hidden-accessible')) {
                $select[fn]('open');
            } else {
                select.focus();
            }
        }
        function close() {
            pick.hidden = true;
            linkBtn.setAttribute('aria-expanded', 'false');
        }
        linkBtn.addEventListener('click', function () {
            if (pick.hidden) {
                open();
            } else {
                close();
            }
        });
        $select.on('change', function () {
            var id = $select.val();
            if (!id) {
                return;
            }
            input.value = id;
            if (name) {
                name.textContent = $select.find('option:selected').text() || ('#' + id);
            }
            if (meta) {
                meta.textContent = '#' + id + ' · ' + (t.linkOnSave || '');
            }
        });
        if (cancel) {
            cancel.addEventListener('click', function () {
                input.value = original.id;
                if (name) {
                    name.textContent = original.name;
                }
                if (meta) {
                    meta.textContent = original.meta;
                }
                $select.val(null).trigger('change.select2');
                close();
                linkBtn.focus();
            });
        }
    }

    /** Sale window bar: today, the From–Until window and the course start. */
    function initTimeline(app) {
        var box = app.querySelector('[data-gps-timeline]');
        var from = document.getElementById('gps_ticket_start_date');
        var until = document.getElementById('gps_ticket_end_date');
        var course = document.getElementById('gps_event_id');
        if (!box || !from || !until) {
            return null;
        }
        var win = box.querySelector('[data-gps-tl-window]');
        var now = box.querySelector('[data-gps-tl-now]');
        var right = box.querySelector('[data-gps-tl-right]');
        var today = parseLocal(app.getAttribute('data-now')) || new Date();
        var savedCourse = app.getAttribute('data-course');
        var courseStart = parseLocal(app.getAttribute('data-course-start'));
        var courseLabel = app.getAttribute('data-course-start-label') || '';
        var DAY = 864e5;

        function render() {
            // The saved course's date only while that course is selected
            var cs = course && course.value !== savedCourse ? null : courseStart;
            var s = parseLocal(from.value);
            var e = parseLocal(until.value);
            var lo = Math.min(s ? +s : +today, +today);
            var hi = Math.max(e ? +e : 0, cs ? +cs : 0, +today);
            if (hi - lo < DAY) {
                hi = lo + DAY;
            }
            var pos = function (d) { return Math.max(0, Math.min(100, (d - lo) * 100 / (hi - lo))); };
            var a = pos(s ? +s : lo);
            var b = pos(e ? +e : (cs ? +cs : hi));
            win.style.left = a + '%';
            win.style.right = (100 - Math.max(a, b)) + '%';
            win.classList.toggle('is-ended', !!(e && +e < +today));
            now.style.left = pos(+today) + '%';
            if (cs) {
                right.textContent = fmt(t.courseStarts, courseLabel || shortDate(cs));
            } else if (e) {
                right.textContent = fmt(t.saleEnds, shortDate(e));
            } else {
                right.textContent = '';
            }
            box.hidden = false;
        }
        [from, until].forEach(function (el) {
            el.addEventListener('input', render);
            el.addEventListener('change', render);
        });
        if (course) {
            course.addEventListener('change', render);
        }
        return render;
    }

    /* ============================================================
     * List: select all per course, selection count
     * ============================================================ */

    function initList(form) {
        var count = form.querySelector('[data-gps-bulk-count]');
        var submit = form.querySelector('button[name="action"]');
        function boxes(scope) {
            return Array.prototype.slice.call((scope || form).querySelectorAll('input[name="post[]"]'));
        }
        function refresh() {
            var n = boxes().filter(function (b) { return b.checked; }).length;
            if (count) {
                count.textContent = n ? fmt(t.selected, n) : '';
            }
            if (submit) {
                submit.disabled = !n;
            }
            Array.prototype.forEach.call(form.querySelectorAll('[data-gps-select-all]'), function (all) {
                var own = boxes(all.closest('table'));
                var on = own.filter(function (b) { return b.checked; }).length;
                all.checked = own.length > 0 && on === own.length;
                all.indeterminate = on > 0 && on < own.length;
            });
        }
        form.addEventListener('change', function (e) {
            if (e.target.hasAttribute('data-gps-select-all')) {
                boxes(e.target.closest('table')).forEach(function (b) { b.checked = e.target.checked; });
            }
            refresh();
        });
        refresh();
    }

    $(function () {
        var app = document.querySelector('#gps-settings.gps-tt-editor');
        if (app) {
            initEditor(app);
        }
        var bulk = document.querySelector('#gps-settings.gps-tt-list [data-gps-bulk]');
        if (bulk) {
            initList(bulk);
        }
    });
})(jQuery);
