/**
 * GPS Courses › Monthly seminars: the program editor (post.php / post-new.php
 * for gps_seminar), printed by PostTypes::seminar_edit_screen.
 *
 * The WordPress form is posted as is. This script only
 *  - moves the post title input (#title) and the Save draft / Publish /
 *    Update buttons into the cards (same nodes, so post.js keeps working),
 *  - moves the slug editor (#edit-slug-box) under the name, and Preview
 *    (#post-preview) plus the status / visibility / schedule controls
 *    (#misc-publishing-actions, under "More options") into the Save card,
 *  - moves the Promotional QR box (#gps_qr_promotional) into the side column,
 *  - shows a session's ticket price / CE / product only while its
 *    "Individual ticket" box is ticked (hidden fields are still posted).
 * Without it, WordPress's title, Publish box and QR box stay where they are.
 *
 * It runs from a jQuery ready callback queued after post.js's own (the
 * script depends on "post"), so the buttons and links are moved only once
 * post.js has bound them (beforeunload release, autosave pause, spinner,
 * double-submit guard, slug editor, preview).
 */
(function ($) {
    'use strict';

    var cfg = window.gpsSeminarEditor || {};
    var t = cfg.i18n || {};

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

    function ce(value) {
        var n = parseFloat(value);
        return isNaN(n) ? '' : String(Math.round(n * 100) / 100);
    }

    function moveTitleAndSave(app) {
        var title = document.getElementById('title');
        var publish = document.getElementById('publish');
        var titleSlot = app.querySelector('[data-gps-title-slot]');
        var saveSlot = app.querySelector('[data-gps-save-slot]');
        if (!title || !publish || !titleSlot || !saveSlot) {
            return false;
        }
        var prompt = document.getElementById('title-prompt-text');
        if (prompt && prompt.parentNode) {
            prompt.parentNode.removeChild(prompt);
        }
        titleSlot.appendChild(title);
        title.removeAttribute('size');

        // Same DOM order as WordPress: Enter in a field triggers the first
        // button (Save draft on a draft, Update on a published program)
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

        var heading = app.querySelector('[data-gps-heading]');
        if (heading) {
            title.addEventListener('input', function () {
                heading.textContent = title.value.trim() || t.untitled || '';
            });
        }
        return true;
    }

    /** Real WordPress nodes, moved: slug editor, Preview, status / visibility / schedule. */
    function moveWpBits(app) {
        var slug = document.getElementById('edit-slug-box');
        var slugSlot = app.querySelector('[data-gps-slug-slot]');
        if (slug && slugSlot) {
            slugSlot.appendChild(slug);
        }
        var preview = document.getElementById('post-preview');
        var previewSlot = app.querySelector('[data-gps-preview-slot]');
        if (preview && previewSlot) {
            previewSlot.appendChild(preview);
        }
        var misc = document.getElementById('misc-publishing-actions');
        var more = app.querySelector('[data-gps-more]');
        var miscSlot = app.querySelector('[data-gps-misc-slot]');
        if (misc && more && miscSlot) {
            miscSlot.appendChild(misc);
            more.hidden = false;
        }
    }

    function moveQrBox(app) {
        var box = document.getElementById('gps_qr_promotional');
        var slot = app.querySelector('[data-gps-qr-slot]');
        if (box && slot) {
            slot.appendChild(box);
            box.classList.remove('closed');
        }
    }

    function initSessions(app) {
        Array.prototype.forEach.call(app.querySelectorAll('.gps-se-session'), function (row) {
            var box = row.querySelector('[data-gps-ind]');
            var fields = row.querySelector('[data-gps-ind-fields]');
            var text = row.querySelector('[data-gps-ind-text]');
            var price = row.querySelector('[data-gps-ind-price]');
            var credits = row.querySelector('[data-gps-ind-ce]');
            if (!box || !fields) {
                return;
            }
            function update() {
                fields.hidden = !box.checked;
                row.classList.toggle('has-ind', box.checked);
                if (text) {
                    text.textContent = box.checked
                        ? (money(price && price.value) || t.noPrice || '') + (ce(credits && credits.value) ? ' · ' + ce(credits.value) + ' CE' : '')
                        : (t.off || '');
                }
            }
            box.addEventListener('change', function () {
                update();
                if (box.checked && price && !price.value) {
                    price.focus();
                }
            });
            if (price) {
                price.addEventListener('input', update);
            }
            if (credits) {
                credits.addEventListener('input', update);
            }
            update();
        });
    }

    function init() {
        var app = document.querySelector('#gps-settings.gps-se');
        if (!app) {
            return;
        }
        initSessions(app);
        if (moveTitleAndSave(app)) {
            moveWpBits(app);
            app.classList.add('is-ready');
            document.body.classList.add('gps-se-ready');
        }
        moveQrBox(app);
    }

    // After post.js's ready callback (enqueued before this script)
    $(init);
})(jQuery);
