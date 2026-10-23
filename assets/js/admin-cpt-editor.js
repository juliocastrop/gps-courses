/**
 * GPS Courses: Agenda, Speaker and Sponsor edit screens (post.php /
 * post-new.php for gps_schedule, gps_speaker, gps_sponsor), printed by
 * CPT_Editors (Schedules::edit_screen for the agenda).
 *
 * The WordPress form is posted as is. This script only moves real WordPress
 * nodes into the cards (same nodes, so post.js keeps working):
 *  - the post title input (#title) into the Name field,
 *  - the Save draft / Publish / Update buttons into the Save card, plus the
 *    slug editor (#edit-slug-box), Preview (#post-preview) and the status /
 *    visibility / schedule controls (#misc-publishing-actions, under "More
 *    options"),
 *  - the Featured image box (#postimagediv) into the photo / logo slot,
 *  - the Order box (#pageparentdiv) under the Save card.
 * Without it, WordPress's title, Publish box and side boxes stay where they
 * are and every field still posts.
 *
 * It runs from a jQuery ready callback queued after post.js's own (the script
 * depends on "post"), so the buttons and links are moved only once post.js
 * has bound them (beforeunload release, autosave pause, spinner, double-submit
 * guard, slug editor, preview, featured image).
 */
(function ($) {
    'use strict';

    var cfg = window.gpsCptEditor || {};
    var t = cfg.i18n || {};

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
        // button (Save draft on a draft, Update on a published post)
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

    /** A WordPress meta box, moved as is into a slot (card frame only). */
    function moveBox(id, selector, app) {
        var box = document.getElementById(id);
        var slot = app.querySelector(selector);
        if (box && slot) {
            slot.appendChild(box);
            box.classList.remove('closed');
            return true;
        }
        return false;
    }

    function init() {
        var app = document.querySelector('#gps-settings.gps-ce');
        if (!app) {
            return;
        }
        // Controls that need this script
        Array.prototype.forEach.call(app.querySelectorAll('[data-gps-js-only]'), function (el) {
            el.hidden = false;
        });
        if (moveTitleAndSave(app)) {
            moveWpBits(app);
            if (moveBox('postimagediv', '[data-gps-image-slot]', app)) {
                app.classList.add('has-image-box');
            }
            moveBox('pageparentdiv', '[data-gps-order-slot]', app);
            app.classList.add('is-ready');
            document.body.classList.add('gps-ce-ready');
        }
    }

    // After post.js's ready callback (enqueued before this script)
    $(init);
})(jQuery);
