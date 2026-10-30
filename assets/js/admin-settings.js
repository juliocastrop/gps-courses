/**
 * GPS Courses › Settings
 *
 * Progressive enhancement only: every field works as plain HTML without it.
 *  - [data-gps-chips="email|pattern"]: the one-per-line textarea becomes
 *    removable chips plus an "Add" input. The textarea stays in the form
 *    (hidden) and is rewritten on every change, so options.php saves it as before.
 *    Patterns are grouped for display only (Contains / Whole domain / Exact address).
 *  - [data-gps-prefix]: live ticket code example.
 */
(function () {
    'use strict';

    var cfg  = window.gpsSettings || {};
    var i18n = cfg.i18n || {};
    var uid  = 0;

    function t(key, fallback) {
        return i18n[key] || fallback;
    }

    function fmt(str, value) {
        return String(str).replace('%s', value);
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    var EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    /** Same rules as Test_Orders::email_matches(). */
    function patternGroup(p) {
        if (p.charAt(0) === '@') {
            return 'domain';
        }
        if (p.indexOf('@') !== -1 && p.slice(-1) !== '@' && EMAIL.test(p)) {
            return 'exact';
        }
        return 'contains';
    }

    function initChips(field) {
        var mode     = field.getAttribute('data-gps-chips') === 'pattern' ? 'pattern' : 'email';
        var textarea = field.querySelector('textarea');
        var label    = field.querySelector('label[for="' + textarea.id + '"]');
        var help     = textarea.getAttribute('aria-describedby') || '';
        var form     = textarea.form;
        var values   = textarea.value.split(/\r\n|\r|\n/).map(function (v) { return v.trim(); }).filter(Boolean);

        var wrap   = el('div', 'gps-set-chips');
        var groups = {};
        var order  = mode === 'pattern' ? ['contains', 'domain', 'exact'] : ['all'];
        var titles = {
            contains: t('groupContains', 'Contains'),
            domain: t('groupDomain', 'Whole domain'),
            exact: t('groupExact', 'Exact address')
        };

        order.forEach(function (key) {
            var box  = el('div', 'gps-set-chipgroup');
            var list = el('ul', 'gps-set-chiplist');
            list.setAttribute('role', 'list');
            if (mode === 'pattern') {
                var title = el('p', 'gps-set-chipgroup__title', titles[key]);
                title.id = textarea.id + '-group-' + key;
                list.setAttribute('aria-labelledby', title.id);
                box.appendChild(title);
            }
            box.appendChild(list);
            wrap.appendChild(box);
            groups[key] = { box: box, list: list };
        });

        var empty = el('p', 'gps-set-chips__empty', mode === 'pattern' ? t('noPatterns', 'No test patterns.') : (field.getAttribute('data-gps-chips-empty') || t('noEmails', 'No recipients.')));
        wrap.appendChild(empty);

        var add    = el('div', 'gps-set-chipadd');
        var input  = el('input');
        var button = el('button', 'gps-set-btn gps-set-btn--secondary', mode === 'pattern' ? t('addPattern', 'Add') : t('addEmail', 'Add email'));
        input.type = 'text'; // validated here: a native email field would block Save with its own tooltip
        if (mode !== 'pattern') { input.inputMode = 'email'; input.autocomplete = 'off'; }
        input.id = textarea.id + '-add-' + (++uid);
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.className = 'gps-set-mono';
        input.placeholder = mode === 'pattern' ? '+test, @example.com' : 'name@example.com';
        if (help) {
            input.setAttribute('aria-describedby', help + ' ' + textarea.id + '-status');
        }
        button.type = 'button';
        add.appendChild(input);
        add.appendChild(button);
        wrap.appendChild(add);

        var status = el('p', 'gps-set-chips__status');
        status.id = textarea.id + '-status';
        status.setAttribute('aria-live', 'polite');
        wrap.appendChild(status);

        // The visible label now names the "add" input; the textarea stays for the form post
        if (label) {
            label.htmlFor = input.id;
        }
        textarea.hidden = true;
        textarea.setAttribute('aria-hidden', 'true');
        textarea.tabIndex = -1;
        textarea.parentNode.insertBefore(wrap, textarea.nextSibling);

        function say(msg, isError) {
            status.textContent = msg;
            status.classList.toggle('is-error', !!isError);
        }

        function sync() {
            textarea.value = values.join('\n');
        }

        function render(focusIndex) {
            Object.keys(groups).forEach(function (key) {
                groups[key].list.textContent = '';
            });
            values.forEach(function (value, index) {
                var key  = mode === 'pattern' ? patternGroup(value) : 'all';
                var chip = el('li', 'gps-set-chip');
                var text = el('span', 'gps-set-chip__text', value);
                var del  = el('button', 'gps-set-chip__remove');
                del.type = 'button';
                del.setAttribute('aria-label', fmt(t('remove', 'Remove %s'), value));
                del.innerHTML = '<span aria-hidden="true">&times;</span>';
                del.addEventListener('click', function () {
                    values.splice(index, 1);
                    sync();
                    render(index);
                    say(fmt(t('removed', '%s removed.'), value));
                });
                chip.appendChild(text);
                chip.appendChild(del);
                groups[key].list.appendChild(chip);
            });
            Object.keys(groups).forEach(function (key) {
                groups[key].box.hidden = !groups[key].list.children.length;
            });
            empty.hidden = values.length > 0;

            // After a removal keep the keyboard nearby: the next chip, else the input
            if (typeof focusIndex === 'number') {
                var buttons = wrap.querySelectorAll('.gps-set-chip__remove');
                var target  = null;
                Array.prototype.forEach.call(buttons, function (b) {
                    if (!target && b.getAttribute('aria-label') === fmt(t('remove', 'Remove %s'), values[focusIndex])) {
                        target = b;
                    }
                });
                (target || input).focus();
            }
        }

        /** Adds what was typed (several at once: comma, space or line separated). Returns false on an invalid entry. */
        function addTyped() {
            var parts = input.value.split(/[\s,;]+/).map(function (v) { return v.trim(); }).filter(Boolean);
            if (!parts.length) {
                return true;
            }
            var added = [];
            var bad   = [];
            parts.forEach(function (part) {
                var value = mode === 'pattern' ? part.toLowerCase() : part;
                if (mode === 'email' && !EMAIL.test(value)) {
                    bad.push(part);
                    return;
                }
                var exists = values.some(function (v) { return v.toLowerCase() === value.toLowerCase(); });
                if (exists) {
                    say(fmt(t('duplicate', '%s is already in the list.'), value), true);
                    return;
                }
                values.push(value);
                added.push(value);
            });
            sync();
            render();
            input.value = bad.join(', ');
            if (bad.length) {
                say(fmt(t('invalidEmail', '"%s" is not a valid email address.'), bad.join(', ')), true);
                input.setAttribute('aria-invalid', 'true');
                return false;
            }
            input.removeAttribute('aria-invalid');
            if (added.length) {
                say(fmt(t('added', '%s added.'), added.join(', ')));
            }
            return true;
        }

        button.addEventListener('click', function () {
            addTyped();
            input.focus();
        });
        input.addEventListener('keydown', function (e) {
            if (e.isComposing) { return; }
            if (e.key === 'Enter' || e.key === ',') {
                e.preventDefault(); // never submit the form from here
                addTyped();
            }
        });
        // Saving with something still typed: add it first, stop on an invalid email
        if (form) {
            form.addEventListener('submit', function (e) {
                if (!addTyped()) {
                    e.preventDefault();
                    input.focus();
                }
            });
        }

        render();
    }

    function initPrefix(input) {
        var out = document.querySelector('[data-gps-prefix-example]');
        if (!out) {
            return;
        }
        var update = function () {
            // Same rule as Settings::sanitize_ticket_prefix()
            out.textContent = input.value.replace(/[^A-Za-z0-9]/g, '').slice(0, 12) || 'GPST';
        };
        input.addEventListener('input', update);
        update();
    }

    function init() {
        var root = document.getElementById('gps-settings');
        if (!root) {
            return;
        }
        Array.prototype.forEach.call(root.querySelectorAll('[data-gps-chips]'), function (field) {
            if (field.querySelector('textarea')) {
                initChips(field);
            }
        });
        Array.prototype.forEach.call(root.querySelectorAll('[data-gps-prefix]'), initPrefix);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
