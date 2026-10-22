/* GPS Courses › Purchased tickets (admin.php?page=gps-purchased-tickets).
 * Filters auto-submit, resend confirmation, and the Change attendee dialog
 * (accessible modal: focus trap, Esc, focus back to the button). The dialog
 * posts to gps_assign_attendee with the same fields as before:
 *   save:  action, nonce, ticket_id, attendee_name, attendee_email, regenerate_qr, send_email
 *   clear: action, nonce, ticket_id, clear_attendee
 * "Find an existing account" only fills the name and email fields. */
(function ($) {
    'use strict';

    var cfg = window.gpsTicketsAdmin || {};
    var t = cfg.i18n || {};

    function fmt(str) {
        var args = Array.prototype.slice.call(arguments, 1), i = 0;
        return String(str || '').replace(/%(\d+\$)?[sd]/g, function (m, pos) {
            var v = pos ? args[parseInt(pos, 10) - 1] : args[i++];
            return v === undefined ? '' : String(v);
        });
    }

    var Dialog = {
        $root: null,
        $box: null,
        trigger: null,
        searchTimer: null,
        searchXhr: null,
        results: [],
        active: -1,

        init: function () {
            this.$root = $('#gps-assign-modal');
            this.$box = this.$root.find('.gps-pt-dialog');
            if (!this.$root.length) {
                return;
            }
            var self = this;

            $(document).on('click', '.gps-assign-attendee-btn', function (e) {
                e.preventDefault();
                self.open($(this));
            });
            this.$root.on('click', '[data-gps-close]', function (e) {
                e.preventDefault();
                self.close();
            });
            this.$root.on('keydown', function (e) { self.onKeydown(e); });
            $('#gps-save-attendee').on('click', function (e) { e.preventDefault(); self.save(); });
            $('#gps-clear-attendee').on('click', function (e) { e.preventDefault(); self.clear(); });

            $('#assign-attendee-name, #assign-attendee-email').on('input', function () {
                $(this).removeAttr('aria-invalid');
            });

            var $search = $('#assign-user-search');
            $search.on('input', function () { self.queueSearch($.trim($search.val())); });
            $search.on('keydown', function (e) { self.onSearchKey(e); });
            $('#assign-user-results').on('mousedown', 'li', function (e) {
                e.preventDefault(); // keep focus in the search field
                self.pick(parseInt($(this).attr('data-index'), 10));
            });
        },

        isOpen: function () {
            return !this.$root.prop('hidden');
        },

        open: function ($btn) {
            this.trigger = $btn.get(0);
            var designatedName = $btn.attr('data-designated-name') || '';
            var designatedEmail = $btn.attr('data-designated-email') || '';
            var hasDesignated = $btn.attr('data-has-designated') === '1';
            var buyer = $btn.attr('data-buyer-name') || $btn.attr('data-buyer-email') || '';
            var label = $btn.attr('data-ticket-label') || '';

            $('#assign-ticket-id').val($btn.attr('data-ticket-id'));
            $('#gps-pt-dlg-sub').text(label + (buyer ? ' · ' + fmt(t.subtitle, buyer) : ''));
            $('#assign-attendee-name').val(designatedName).removeAttr('aria-invalid');
            $('#assign-attendee-email').val(designatedEmail).removeAttr('aria-invalid');
            $('#assign-regenerate-qr').prop('checked', true);
            $('#assign-send-email').prop('checked', true);
            $('#assign-user-search').val('');
            $('#assign-user-status').text('');
            this.clearResults();
            this.error('');
            $('#gps-clear-attendee').prop('hidden', !hasDesignated);

            this.$root.prop('hidden', false);
            $('body').addClass('gps-pt-modal-open');
            $('#assign-user-search').trigger('focus');
        },

        close: function () {
            if (!this.isOpen()) {
                return;
            }
            if (this.searchXhr) {
                this.searchXhr.abort();
            }
            this.$root.prop('hidden', true);
            $('body').removeClass('gps-pt-modal-open');
            if (this.trigger && document.body.contains(this.trigger)) {
                this.trigger.focus();
            }
        },

        focusables: function () {
            return this.$box.find('a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])')
                .filter(function () {
                    return !this.disabled && this.type !== 'hidden' && !$(this).closest('[hidden]').length;
                });
        },

        onKeydown: function (e) {
            if (e.key === 'Escape' || e.key === 'Esc') {
                e.preventDefault();
                this.close();
                return;
            }
            if (e.key !== 'Tab') {
                return;
            }
            var $f = this.focusables();
            if (!$f.length) {
                e.preventDefault();
                return;
            }
            var first = $f.get(0), last = $f.get($f.length - 1);
            if (e.shiftKey && (document.activeElement === first || !this.$box.get(0).contains(document.activeElement))) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && (document.activeElement === last || !this.$box.get(0).contains(document.activeElement))) {
                e.preventDefault();
                first.focus();
            }
        },

        error: function (msg) {
            var $e = $('#gps-pt-dlg-error');
            $e.text(msg || '').prop('hidden', !msg);
        },

        /* ---------- Find an existing account ---------- */

        queueSearch: function (term) {
            var self = this;
            clearTimeout(this.searchTimer);
            if (term.length < 2) {
                if (this.searchXhr) {
                    this.searchXhr.abort();
                }
                this.clearResults();
                $('#assign-user-status').text('');
                return;
            }
            this.searchTimer = setTimeout(function () { self.search(term); }, 250);
        },

        search: function (term) {
            var self = this;
            if (this.searchXhr) {
                this.searchXhr.abort();
            }
            $('#assign-user-status').text(t.searching || '');
            this.searchXhr = $.ajax({
                url: cfg.ajaxurl,
                type: 'POST',
                dataType: 'json',
                data: { action: 'gps_pt_search_users', nonce: cfg.searchNonce, term: term }
            }).done(function (res) {
                var users = (res && res.success && res.data && res.data.users) ? res.data.users : [];
                self.showResults(users);
            }).fail(function (xhr, status) {
                if (status !== 'abort') {
                    self.clearResults();
                    $('#assign-user-status').text(t.connection || '');
                }
            });
        },

        showResults: function (users) {
            var $list = $('#assign-user-results').empty();
            this.results = users;
            this.active = -1;
            if (!users.length) {
                this.clearResults();
                $('#assign-user-status').text(t.noResults || '');
                return;
            }
            $.each(users, function (i, u) {
                $('<li role="option" aria-selected="false"></li>')
                    .attr({ id: 'assign-user-opt-' + i, 'data-index': i })
                    .append($('<span class="gps-pt-results__name"></span>').text(u.name || u.email))
                    .append($('<span class="gps-pt-results__email"></span>').text(u.email))
                    .appendTo($list);
            });
            $list.prop('hidden', false);
            $('#assign-user-search').attr('aria-expanded', 'true').removeAttr('aria-activedescendant');
            $('#assign-user-status').text(fmt(t.results, users.length));
        },

        clearResults: function () {
            this.results = [];
            this.active = -1;
            $('#assign-user-results').empty().prop('hidden', true);
            $('#assign-user-search').attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
        },

        setActive: function (i) {
            var $items = $('#assign-user-results li');
            if (!$items.length) {
                return;
            }
            i = (i + $items.length) % $items.length;
            this.active = i;
            $items.attr('aria-selected', 'false').removeClass('is-active');
            var $cur = $items.eq(i).attr('aria-selected', 'true').addClass('is-active');
            $('#assign-user-search').attr('aria-activedescendant', $cur.attr('id'));
            if ($cur.get(0).scrollIntoView) {
                $cur.get(0).scrollIntoView({ block: 'nearest' });
            }
        },

        onSearchKey: function (e) {
            if (!this.results.length) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                }
                return;
            }
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                this.setActive(this.active + 1);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                this.setActive(this.active - 1);
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (this.active >= 0) {
                    this.pick(this.active);
                }
            } else if (e.key === 'Escape' || e.key === 'Esc') {
                e.preventDefault();
                e.stopPropagation(); // first Esc closes the list, the next one the dialog
                this.clearResults();
            }
        },

        pick: function (i) {
            var u = this.results[i];
            if (!u) {
                return;
            }
            $('#assign-attendee-name').val(u.name || '').removeAttr('aria-invalid');
            $('#assign-attendee-email').val(u.email || '').removeAttr('aria-invalid');
            $('#assign-user-search').val('');
            this.clearResults();
            $('#assign-user-status').text(fmt(t.picked, u.name, u.email));
            $('#assign-attendee-name').trigger('focus');
        },

        /* ---------- Save / give back ---------- */

        save: function () {
            var self = this;
            var ticketId = $('#assign-ticket-id').val();
            var $name = $('#assign-attendee-name'), $email = $('#assign-attendee-email');
            var name = $.trim($name.val());
            var email = $.trim($email.val());

            if (!name || !email) {
                (!name ? $name : $email).attr('aria-invalid', 'true').trigger('focus');
                this.error(t.required);
                return;
            }
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                $email.attr('aria-invalid', 'true').trigger('focus');
                this.error(t.badEmail);
                return;
            }
            this.error('');

            var sendEmail = $('#assign-send-email').is(':checked');
            var $btn = $('#gps-save-attendee');
            $btn.prop('disabled', true).text(t.saving);

            $.ajax({
                url: cfg.ajaxurl,
                type: 'POST',
                data: {
                    action: 'gps_assign_attendee',
                    nonce: cfg.nonce,
                    ticket_id: ticketId,
                    attendee_name: name,
                    attendee_email: email,
                    regenerate_qr: $('#assign-regenerate-qr').is(':checked') ? '1' : '0',
                    send_email: sendEmail ? '1' : '0'
                }
            }).done(function (response) {
                if (response && response.success) {
                    var d = response.data || {};
                    self.updateRow(ticketId, d);
                    self.close();
                    var notes = (d.warnings || []).slice();
                    if (sendEmail && !d.email_sent) {
                        notes.push(t.emailFailed);
                    }
                    Flash.show(d.message, notes, sendEmail && !d.email_sent);
                } else {
                    self.error((response && response.data && response.data.message) || t.error);
                }
            }).fail(function () {
                self.error(t.connection);
            }).always(function () {
                $btn.prop('disabled', false).text(t.save);
            });
        },

        clear: function () {
            var self = this;
            if (!window.confirm(t.confirmClear)) {
                return;
            }
            var ticketId = $('#assign-ticket-id').val();
            var $btn = $('#gps-clear-attendee');
            $btn.prop('disabled', true).text(t.removing);

            $.ajax({
                url: cfg.ajaxurl,
                type: 'POST',
                data: {
                    action: 'gps_assign_attendee',
                    nonce: cfg.nonce,
                    ticket_id: ticketId,
                    clear_attendee: '1'
                }
            }).done(function (response) {
                if (response && response.success) {
                    self.updateRow(ticketId, response.data || {});
                    self.close();
                    Flash.show(response.data.message, [], false);
                } else {
                    self.error((response && response.data && response.data.message) || t.error);
                }
            }).fail(function () {
                self.error(t.connection);
            }).always(function () {
                $btn.prop('disabled', false).text(t.clear);
            });
        },

        updateRow: function (ticketId, data) {
            var $row = $('tr[data-ticket-id="' + ticketId + '"]');
            if (!$row.length) {
                return;
            }
            var $btn = $row.find('.gps-assign-attendee-btn');
            var buyerName = $btn.attr('data-buyer-name') || '';
            var buyerEmail = $btn.attr('data-buyer-email') || '';
            // Without a designation the buyer attends: fall back to what the row already shows
            var name = data.effective_name || (data.has_designated ? '' : buyerName);
            var email = data.effective_email || (data.has_designated ? '' : buyerEmail);

            $row.find('.gps-attendee-name').text(name || '—');
            $row.find('.gps-attendee-email').text(email);
            // The phone shown belonged to the previous attendee
            $row.find('.gps-pt-phone').remove();

            var differs = !!data.has_designated &&
                String(email).toLowerCase() !== String(buyerEmail).toLowerCase();
            $row.find('.gps-pt-boughtby').text(fmt(t.boughtBy, buyerName || buyerEmail)).prop('hidden', !differs);

            $btn.attr({
                'data-designated-name': data.has_designated ? (data.designated_name || '') : '',
                'data-designated-email': data.has_designated ? (data.designated_email || '') : '',
                'data-has-designated': data.has_designated ? '1' : '0'
            });
        }
    };

    var Flash = {
        show: function (message, notes, isWarning) {
            var $f = $('.gps-pt-flash');
            if (!$f.length) {
                return;
            }
            $f.empty().removeClass('is-warn');
            if (isWarning) {
                $f.addClass('is-warn');
            }
            $('<p class="gps-pt-flash__msg"></p>').text(message || '').appendTo($f);
            $.each(notes || [], function (i, n) {
                $('<p class="gps-pt-flash__note"></p>').text(n).appendTo($f);
            });
            $f.prop('hidden', false);
        }
    };

    $(function () {
        // Course and Status filters apply on change, like the old course select
        $('.gps-pt-filters').on('change', 'select[data-gps-autosubmit]', function () {
            var form = this.form;
            if (form) {
                $(form).find('input[name="paged"]').remove();
                form.submit();
            }
        });

        // Resend ticket: same POST, with the confirmation the old button had
        $(document).on('submit', 'form[data-gps-confirm]', function (e) {
            if (!window.confirm($(this).attr('data-gps-confirm'))) {
                e.preventDefault();
            }
        });

        Dialog.init();
    });

})(jQuery);
