/**
 * GPS Courses › Agenda edit screen (post.php / post-new.php for gps_schedule),
 * printed by Schedules::edit_screen. Works with admin-cpt-editor.js (title and
 * Publish buttons) and replaces the old schedule-admin.js on this screen.
 *
 * Over the markup WordPress posts as before (gps_topics[i][...]):
 *  - speakers show as chips with "+ Speaker"; the real
 *    <select multiple name="gps_topics[i][speakers][]"> stays in the DOM (only
 *    hidden while this script runs) and is the source of truth,
 *  - the description is a <details>; its editor (wp.editor.initialize, the
 *    same call the old "Add topic" used) starts the first time it is opened,
 *    so TinyMCE never starts inside a closed box. Never opened: the textarea is
 *    posted as it is,
 *  - topics are reordered with up / down buttons that swap the row values
 *    (no node is moved, so a running editor is never reloaded). The server
 *    keeps the posted order (class-schedules.php is unchanged),
 *  - Add topic clones the template with a new, unused index; Remove asks first.
 * Without this script the select, the plain textareas and every field still
 * post.
 */
(function ($) {
    'use strict';

    var cfg = window.gpsAgenda || {};
    var t = cfg.i18n || {};

    var container, template, live, emptyMsg, nextIndex = 0;

    var EDITOR = {
        tinymce: {
            wpautop: true,
            plugins: 'lists,link,paste',
            toolbar1: 'bold,italic,bullist,numlist,link,unlink',
            toolbar2: '',
            forced_root_block: 'p',
            force_p_newlines: true,
            force_br_newlines: false,
            convert_newlines_to_brs: false,
            remove_linebreaks: false,
            keep_styles: true,
            valid_elements: '*[*]',
            extended_valid_elements: 'ul[*],ol[*],li[*],p[*],strong,em,a[href|target],br'
        },
        quicktags: true,
        mediaButtons: false
    };

    function fmt(text, value) {
        return String(text || '').replace('%d', value).replace('%s', value);
    }

    function say(message) {
        if (!live) {
            return;
        }
        live.textContent = '';
        window.setTimeout(function () {
            live.textContent = message;
        }, 40);
    }

    function rows() {
        return Array.prototype.filter.call(container.children, function (el) {
            return el.classList.contains('gps-ag-row');
        });
    }

    function field(row, key) {
        return row.querySelector('[name$="[' + key + ']"]');
    }

    /* ---------- Description ---------- */

    function descArea(row) {
        return row.querySelector('textarea.wp-editor-area');
    }

    function editorFor(ta) {
        return ta && ta.id && window.tinymce ? window.tinymce.get(ta.id) : null;
    }

    function getDesc(row) {
        var ta = descArea(row);
        var ed = editorFor(ta);
        if (ed && !ed.isHidden()) {
            ed.save();
        }
        return ta ? ta.value : '';
    }

    function setDesc(row, value) {
        var ta = descArea(row);
        if (!ta) {
            return;
        }
        ta.value = value;
        var ed = editorFor(ta);
        if (ed && !ed.isHidden()) {
            // stored text has its paragraphs stripped (wpautop): restore them for the visual editor
            ed.setContent(window.wp && wp.editor && wp.editor.autop ? wp.editor.autop(value) : value);
        }
        descTag(row);
    }

    function descTag(row) {
        var ta = descArea(row);
        var tag = row.querySelector('[data-gps-desc-tag]');
        if (!ta || !tag) {
            return;
        }
        var ed = editorFor(ta);
        var text = ed && !ed.isHidden() ? ed.getContent() : ta.value;
        tag.hidden = String(text || '').replace(/\s+|<[^>]*>/g, '') === '' && !/<img/i.test(text || '');
    }

    function startEditor(row) {
        var ta = descArea(row);
        if (!ta || ta.getAttribute('data-gps-ed') || !window.wp || !window.wp.editor || !window.wp.editor.initialize) {
            return;
        }
        ta.setAttribute('data-gps-ed', '1');
        try {
            window.wp.editor.initialize(ta.id, EDITOR);
        } catch (error) {
            ta.removeAttribute('data-gps-ed');
            if (window.console) {
                window.console.error('GPS Agenda: editor did not start for ' + ta.id, error);
            }
        }
    }

    function stopEditor(row) {
        var ta = descArea(row);
        var ed = editorFor(ta);
        if (ed) {
            try {
                ed.remove();
            } catch (error) {
                // The row is going away anyway
            }
        }
    }

    /* ---------- Speakers (chips over the real select) ---------- */

    function speakerOptions(select) {
        return Array.prototype.filter.call(select.options, function (o) {
            return o.value !== '';
        });
    }

    function renderSpeakers(row) {
        var ui = row.gpsSpeakers;
        if (!ui) {
            return;
        }
        var options = speakerOptions(ui.select);
        var chosen = options.filter(function (o) { return o.selected; });
        var free = options.filter(function (o) { return !o.selected; });

        ui.list.innerHTML = '';
        chosen.forEach(function (o) {
            var li = document.createElement('li');
            li.className = 'gps-ag-chip';
            var name = document.createElement('span');
            name.textContent = o.text.trim();
            var x = document.createElement('button');
            x.type = 'button';
            x.className = 'gps-ag-chip__x';
            x.setAttribute('data-value', o.value);
            x.setAttribute('aria-label', fmt(t.removeSpeaker, o.text.trim()));
            x.innerHTML = '<span aria-hidden="true">×</span>';
            li.appendChild(name);
            li.appendChild(x);
            ui.list.appendChild(li);
        });
        ui.none.hidden = chosen.length > 0;

        ui.picker.innerHTML = '';
        var first = document.createElement('option');
        first.value = '';
        first.textContent = t.chooseSpeaker || '';
        ui.picker.appendChild(first);
        free.forEach(function (o) {
            var opt = document.createElement('option');
            opt.value = o.value;
            opt.textContent = o.text.trim();
            ui.picker.appendChild(opt);
        });
        ui.add.setAttribute('aria-disabled', free.length ? 'false' : 'true');
        if (!free.length) {
            closePicker(row, false);
        }
    }

    function closePicker(row, focus) {
        var ui = row.gpsSpeakers;
        if (!ui) {
            return;
        }
        ui.picker.hidden = true;
        ui.add.setAttribute('aria-expanded', 'false');
        if (focus) {
            ui.add.focus();
        }
    }

    function enhanceSpeakers(row) {
        var wrap = row.querySelector('[data-gps-sp]');
        var nativeBox = wrap && wrap.querySelector('[data-gps-sp-native]');
        var select = nativeBox && nativeBox.querySelector('select');
        if (!select || row.gpsSpeakers) {
            return;
        }
        var labelId = (select.id || 'gps-ag-sp') + '-chips';
        var ui = document.createElement('div');
        ui.className = 'gps-ag-chips';
        ui.setAttribute('role', 'group');
        ui.setAttribute('aria-labelledby', labelId);

        var label = document.createElement('span');
        label.className = 'gps-ag-chips__label';
        label.id = labelId;
        var nativeLabel = nativeBox.querySelector('label');
        label.textContent = nativeLabel ? nativeLabel.textContent.replace(/\(s\)/, 's') : 'Speakers';

        var list = document.createElement('ul');
        list.className = 'gps-ag-chiplist';

        var none = document.createElement('span');
        none.className = 'gps-ag-chips__none';
        none.textContent = t.noSpeakers || '';

        var add = document.createElement('button');
        add.type = 'button';
        add.className = 'gps-ag-addsp';
        add.setAttribute('aria-expanded', 'false');
        add.textContent = t.addSpeaker || '+ Speaker';

        var picker = document.createElement('select');
        picker.className = 'gps-ag-picker';
        picker.setAttribute('aria-label', t.pickSpeaker || '');
        picker.hidden = true;

        ui.appendChild(label);
        ui.appendChild(list);
        ui.appendChild(none);
        ui.appendChild(add);
        ui.appendChild(picker);
        wrap.appendChild(ui);
        nativeBox.hidden = true;

        row.gpsSpeakers = { select: select, list: list, none: none, add: add, picker: picker };
        renderSpeakers(row);
    }

    /* ---------- Rows ---------- */

    function refreshRows() {
        var all = rows();
        all.forEach(function (row, i) {
            row.setAttribute('aria-label', fmt(t.topic, i + 1));
            var up = row.querySelector('.gps-ag-up');
            var down = row.querySelector('.gps-ag-down');
            if (up) {
                up.setAttribute('aria-disabled', i === 0 ? 'true' : 'false');
            }
            if (down) {
                down.setAttribute('aria-disabled', i === all.length - 1 ? 'true' : 'false');
            }
        });
        if (emptyMsg) {
            emptyMsg.hidden = all.length > 0;
        }
    }

    function setupRow(row) {
        Array.prototype.forEach.call(row.querySelectorAll('[data-gps-js-only]'), function (el) {
            el.hidden = false;
        });
        enhanceSpeakers(row);
        descTag(row);
        var details = row.querySelector('[data-gps-desc]');
        if (details && details.open) {
            startEditor(row);
        }
    }

    function snapshot(row) {
        var select = row.gpsSpeakers ? row.gpsSpeakers.select : row.querySelector('select[multiple]');
        return {
            start: field(row, 'start_time').value,
            end: field(row, 'end_time').value,
            name: field(row, 'name').value,
            loc: field(row, 'location').value,
            speakers: Array.prototype.filter.call(select.options, function (o) { return o.selected; }).map(function (o) { return o.value; }),
            desc: getDesc(row),
            open: !!(row.querySelector('[data-gps-desc]') || {}).open
        };
    }

    function apply(row, v) {
        field(row, 'start_time').value = v.start;
        field(row, 'end_time').value = v.end;
        field(row, 'name').value = v.name;
        field(row, 'location').value = v.loc;
        var select = row.gpsSpeakers ? row.gpsSpeakers.select : row.querySelector('select[multiple]');
        Array.prototype.forEach.call(select.options, function (o) {
            o.selected = v.speakers.indexOf(o.value) !== -1;
        });
        renderSpeakers(row);
        setDesc(row, v.desc);
    }

    function move(row, step) {
        var all = rows();
        var at = all.indexOf(row);
        var other = all[at + step];
        if (!other) {
            return;
        }
        var a = snapshot(row);
        var b = snapshot(other);
        apply(row, b);
        apply(other, a);
        // The text of a row follows its <details> state too
        var da = row.querySelector('[data-gps-desc]');
        var db = other.querySelector('[data-gps-desc]');
        if (da && db) {
            da.open = b.open;
            db.open = a.open;
        }
        refreshRows();
        var btn = other.querySelector(step < 0 ? '.gps-ag-up' : '.gps-ag-down');
        if (btn) {
            btn.focus();
        }
        say(fmt(t.moved, at + step + 1));
    }

    function removeRow(row) {
        if (!window.confirm(t.confirmDelete || '')) {
            return;
        }
        var all = rows();
        var at = all.indexOf(row);
        stopEditor(row);
        row.parentNode.removeChild(row);
        refreshRows();
        var left = rows();
        var next = left[Math.min(at, left.length - 1)];
        var target = next ? next.querySelector('.gps-ag-f-name input') : document.getElementById('gps-add-topic');
        if (target) {
            target.focus();
        }
        say(t.removed || '');
    }

    function addRow() {
        var holder = document.createElement('div');
        holder.innerHTML = template.innerHTML.replace(/\{\{INDEX\}\}/g, String(nextIndex));
        var row = holder.querySelector('.gps-ag-row');
        if (!row) {
            return;
        }
        nextIndex++;
        container.appendChild(row);
        setupRow(row);
        refreshRows();
        var name = row.querySelector('.gps-ag-f-name input');
        if (name) {
            name.focus();
        }
        say(t.added || '');
    }

    /* ---------- Events ---------- */

    function bind() {
        $(container).on('click', '.gps-ag-up, .gps-ag-down', function () {
            if (this.getAttribute('aria-disabled') === 'true') {
                return;
            }
            move($(this).closest('.gps-ag-row')[0], $(this).hasClass('gps-ag-up') ? -1 : 1);
        });

        $(container).on('click', '.gps-ag-remove', function () {
            removeRow($(this).closest('.gps-ag-row')[0]);
        });

        $(container).on('click', '.gps-ag-chip__x', function () {
            var row = $(this).closest('.gps-ag-row')[0];
            var ui = row.gpsSpeakers;
            var value = this.getAttribute('data-value');
            var name = $(this).siblings('span').text();
            Array.prototype.forEach.call(ui.select.options, function (o) {
                if (o.value === value) {
                    o.selected = false;
                }
            });
            renderSpeakers(row);
            var rest = ui.list.querySelector('.gps-ag-chip__x');
            (rest || ui.add).focus();
            say(fmt(t.speakerGone, name));
        });

        $(container).on('click', '.gps-ag-addsp', function () {
            var row = $(this).closest('.gps-ag-row')[0];
            var ui = row.gpsSpeakers;
            if (this.getAttribute('aria-disabled') === 'true') {
                return;
            }
            if (ui.picker.hidden) {
                ui.picker.hidden = false;
                this.setAttribute('aria-expanded', 'true');
                ui.picker.focus();
            } else {
                closePicker(row, true);
            }
        });

        $(container).on('change', '.gps-ag-picker', function () {
            var row = $(this).closest('.gps-ag-row')[0];
            var ui = row.gpsSpeakers;
            var value = this.value;
            if (value === '') {
                return;
            }
            var name = '';
            Array.prototype.forEach.call(ui.select.options, function (o) {
                if (o.value === value) {
                    o.selected = true;
                    name = o.text.trim();
                }
            });
            renderSpeakers(row);
            closePicker(row, true);
            say(fmt(t.speakerAdded, name));
        });

        $(container).on('keydown', '.gps-ag-picker', function (e) {
            if (e.key === 'Escape' || e.which === 27) {
                e.preventDefault();
                closePicker($(this).closest('.gps-ag-row')[0], true);
            }
        });

        $(container).on('focusout', '.gps-ag-picker', function () {
            var row = $(this).closest('.gps-ag-row')[0];
            window.setTimeout(function () {
                var ui = row && row.gpsSpeakers;
                if (ui && !ui.picker.hidden && document.activeElement !== ui.picker) {
                    closePicker(row, false);
                }
            }, 150);
        });

        // <details> toggle does not bubble: capture it
        container.addEventListener('toggle', function (e) {
            var details = e.target;
            if (!details || !details.matches || !details.matches('[data-gps-desc]')) {
                return;
            }
            var row = details.closest('.gps-ag-row');
            if (details.open) {
                startEditor(row);
            } else {
                descTag(row);
            }
        }, true);

        $(container).on('input', '.gps-ag-desc textarea', function () {
            descTag($(this).closest('.gps-ag-row')[0]);
        });

        // Enter in a text field must not save the agenda by accident
        $(document).on('keydown', '.gps-ag-row input[type="text"], #gps_tab_label', function (e) {
            if (e.key === 'Enter' || e.which === 13) {
                e.preventDefault();
            }
        });

        $('#gps-add-topic').on('click', addRow);

        // Running editors write their content back before WordPress posts the form
        $('#post').on('submit', function () {
            if (window.tinymce && window.tinymce.triggerSave) {
                window.tinymce.triggerSave();
            }
        });
    }

    function init() {
        container = document.getElementById('gps-topics-container');
        template = document.getElementById('gps-topic-template');
        if (!container || !template) {
            return;
        }
        live = document.querySelector('[data-gps-live]');
        emptyMsg = document.querySelector('[data-gps-empty]');
        if (emptyMsg && t.empty) {
            emptyMsg.textContent = t.empty;
        }

        rows().forEach(function (row) {
            var n = parseInt(row.getAttribute('data-index'), 10);
            if (!isNaN(n) && n >= nextIndex) {
                nextIndex = n + 1;
            }
            setupRow(row);
        });
        refreshRows();
        bind();
        container.classList.add('is-enhanced');
    }

    // After post.js's ready callback (the script depends on "post")
    $(init);
})(jQuery);
