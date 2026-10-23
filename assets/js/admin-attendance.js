/**
 * GPS Courses - Admin Attendance Scanner
 *
 * Course scanner (admin.php?page=gps-attendance) and the course picker of
 * the attendance report. Requests (actions, nonce, fields) are the same as
 * before the redesign; gps_undo_checkin is new.
 */

(function($) {
    'use strict';

    var Kit = window.GPSCheckinKit;

    var GPSAttendance = {
        selectedEventId: null,
        camera: null,
        card: null,
        tabs: null,
        busy: false,

        init: function() {
            var self = this;
            var L = gpsAttendance.i18n;
            this.$root = $('.gps-attendance-scanner');
            this.card = new Kit.ResultCard($('#gps-scan-result'));

            this.tabs = Kit.tabs(this.$root.find('.gps-ci-tabs'), function(mode) {
                self.switchMode(mode);
            });

            this.camera = new Kit.Camera({
                readerId: 'gps-qr-reader',
                $box: this.$root.find('[data-ci="camera"]'),
                $start: $('#gps-start-scanner'),
                $stop: $('#gps-stop-scanner'),
                $switch: $('#gps-switch-camera'),
                $status: $('#gps-ci-camstatus'),
                startLabel: L.start_scanner,
                canStart: function() {
                    if (!self.selectedEventId) {
                        self.showError(L.select_course);
                        return false;
                    }
                    return true;
                },
                onDecode: function(text) { self.processScan(text); }
            });

            Kit.Sound.bind($('#gps-ci-sound'));

            this.bindEvents();

            var preset = parseInt(this.$root.data('event'), 10) || 0;
            if (preset) {
                this.selectEvent(String(preset));
            }

            // Auto-refresh recent check-ins and the counters every 30 seconds
            setInterval(function() {
                if (self.selectedEventId && !document.hidden) {
                    self.loadRecentCheckins();
                    self.loadEventStats(self.selectedEventId);
                }
            }, 30000);
        },

        bindEvents: function() {
            var self = this;

            // Event selector
            $('#gps-select-event').on('change', function() {
                self.selectEvent($(this).val());
            });

            // Manual check-in (form submit = button click or Enter)
            $('#gps-ci-code-form').on('submit', function(e) {
                e.preventDefault();
                self.handleManualCheckin();
            });

            // Search attendees
            $('#gps-ci-search-form').on('submit', function(e) {
                e.preventDefault();
                var query = $('#search-attendee').val().trim();
                if (query.length < 3) {
                    self.showResults('<p class="gps-ci-results__note">' + Kit.esc(gpsAttendance.i18n.search_min_chars) + '</p>');
                    return;
                }
                clearTimeout(self.searchTimeout);
                self.performSearch(query);
            });
            $('#search-attendee').on('input', function() {
                var query = $(this).val().trim();
                clearTimeout(self.searchTimeout);
                if (query.length >= 3) {
                    self.searchTimeout = setTimeout(function() {
                        self.performSearch(query);
                    }, 500);
                }
            });

            // Check-in from search results
            $(document).on('click', '.gps-checkin-attendee', function(e) {
                e.preventDefault();
                self.checkInFromSearch($(this));
            });
        },

        selectEvent: function(eventId) {
            var $opt = $('#gps-select-event option[value="' + eventId + '"]');

            if (eventId && $opt.length) {
                $('#gps-select-event').val(eventId);
                this.selectedEventId = eventId;
                this.$root.find('[data-ci-needs-course]').prop('hidden', false);
                this.$root.find('[data-ci-empty]').prop('hidden', true);
                this.$root.find('[data-ci="coursename"]').text($opt.data('title') || $opt.text());
                this.$root.find('[data-ci="seewho"]').attr('href', gpsAttendance.reportUrl + '&event_id=' + encodeURIComponent(eventId) + '&show=noshow');
                this.$root.find('[data-ci="checked"], [data-ci="total"], [data-ci="remaining"]').text('0');
                this.$root.find('[data-ci="last"]').text('—');
                this.$root.find('[data-ci="bar"]').css('width', '0');
                $('#search-results').empty();
                this.card.clear();

                // Load event-specific stats + recent check-ins for this event
                this.loadEventStats(eventId);
                this.loadRecentCheckins();
            } else {
                this.camera.stop();
                this.selectedEventId = null;
                this.$root.find('[data-ci-needs-course]').prop('hidden', true);
                this.$root.find('[data-ci-empty]').prop('hidden', false);
                this.$root.find('[data-ci="coursename"]').text('');
            }
        },

        switchMode: function(mode) {
            // Stop the camera when switching away from QR mode
            if (mode !== 'qr') {
                this.camera.stop();
            }
            if (mode === 'manual') {
                setTimeout(function() { $('#manual-ticket-code').trigger('focus'); }, 50);
            } else if (mode === 'search') {
                setTimeout(function() { $('#search-attendee').trigger('focus'); }, 50);
            }
        },

        /* ---------------- Requests (unchanged payloads) ---------------- */

        loadEventStats: function(eventId) {
            var self = this;
            if (!eventId) return;

            $.ajax({
                url: gpsAttendance.ajaxurl,
                type: 'POST',
                data: {
                    action: 'gps_get_event_stats',
                    nonce: gpsAttendance.nonce,
                    event_id: eventId
                },
                success: function(response) {
                    if (response.success && String(eventId) === String(self.selectedEventId)) {
                        self.renderStats(response.data);
                    }
                }
            });
        },

        renderStats: function(d) {
            var total = parseInt(d.total, 10) || 0;
            var checked = parseInt(d.checked_in, 10) || 0;
            var remaining = parseInt(d.remaining, 10) || 0;
            this.$root.find('[data-ci="total"]').text(total);
            this.$root.find('[data-ci="checked"]').text(checked);
            this.$root.find('[data-ci="remaining"]').text(remaining);
            this.$root.find('[data-ci="bar"]').css('width', (total ? Math.min(100, Math.round(checked / total * 100)) : 0) + '%');
        },

        processScan: function(qrData) {
            var self = this;
            var L = gpsAttendance.i18n;

            if (!this.selectedEventId) {
                this.showError(L.select_course);
                this.camera.resume(2000);
                return;
            }

            this.card.show({ type: 'busy', title: L.processing });

            $.ajax({
                url: gpsAttendance.ajaxurl,
                type: 'POST',
                data: {
                    action: 'gps_scan_ticket',
                    nonce: gpsAttendance.nonce,
                    qr_data: qrData,
                    event_id: this.selectedEventId
                },
                success: function(response) {
                    if (response.success) {
                        self.checkedIn(response.data);
                        self.camera.resume(1500);
                    } else {
                        self.failed(response.data);
                        self.camera.resume(2500);
                    }
                },
                error: function() {
                    self.showError(L.ajax_error);
                    self.camera.resume(2500);
                }
            });
        },

        handleManualCheckin: function() {
            var self = this;
            var L = gpsAttendance.i18n;
            var $input = $('#manual-ticket-code');
            var $btn = $('#btn-manual-checkin');
            var ticketCode = $input.val().trim();

            if (!ticketCode) {
                this.showError(L.enter_ticket_code);
                $input.trigger('focus');
                return;
            }
            if (!this.selectedEventId) {
                this.showError(L.select_course);
                return;
            }
            if (this.busy) return;
            this.busy = true;
            $btn.prop('disabled', true);
            this.card.show({ type: 'busy', title: L.processing });

            $.ajax({
                url: gpsAttendance.ajaxurl,
                type: 'POST',
                data: {
                    action: 'gps_manual_checkin',
                    nonce: gpsAttendance.nonce,
                    ticket_code: ticketCode,
                    event_id: this.selectedEventId
                },
                success: function(response) {
                    if (response.success) {
                        $input.val('');
                        self.checkedIn(response.data);
                    } else {
                        self.failed(response.data);
                    }
                },
                error: function() {
                    self.showError(L.ajax_error);
                },
                complete: function() {
                    self.busy = false;
                    $btn.prop('disabled', false);
                    $input.trigger('focus');
                }
            });
        },

        performSearch: function(query) {
            var self = this;
            var L = gpsAttendance.i18n;

            if (!this.selectedEventId) {
                this.showError(L.select_course);
                return;
            }

            this.showResults('<p class="gps-ci-results__note"><span class="gps-ci-spin" aria-hidden="true"></span> ' + Kit.esc(L.searching) + '</p>');

            $.ajax({
                url: gpsAttendance.ajaxurl,
                type: 'POST',
                data: {
                    action: 'gps_search_attendees',
                    nonce: gpsAttendance.nonce,
                    query: query,
                    event_id: this.selectedEventId
                },
                success: function(response) {
                    if (response.success) {
                        self.showSearchResults(response.data || []);
                    } else {
                        var message = response.data && response.data.message ? response.data.message : L.ajax_error;
                        self.showResults('<p class="gps-ci-results__note is-bad">' + Kit.esc(message) + '</p>');
                    }
                },
                error: function() {
                    self.showResults('<p class="gps-ci-results__note is-bad">' + Kit.esc(L.ajax_error) + '</p>');
                }
            });
        },

        checkInFromSearch: function($button) {
            var self = this;
            var L = gpsAttendance.i18n;
            var ticketId = $button.data('ticket-id');
            var $row = $button.closest('.gps-ci-person');

            $button.prop('disabled', true).text(L.processing);

            $.ajax({
                url: gpsAttendance.ajaxurl,
                type: 'POST',
                data: {
                    action: 'gps_manual_checkin',
                    nonce: gpsAttendance.nonce,
                    ticket_id: ticketId,
                    notes: 'Checked in from search'
                },
                success: function(response) {
                    if (response.success) {
                        $row.find('.gps-ci-pill').removeClass('is-muted').addClass('is-ok')
                            .text(Kit.sprintf(L.checked_at, Kit.timeOf(response.data.checked_in_at)));
                        $button.remove();
                        self.checkedIn(response.data, $row);
                    } else {
                        $button.prop('disabled', false).text(L.check_in);
                        self.failed(response.data);
                    }
                },
                error: function() {
                    $button.prop('disabled', false).text(L.check_in);
                    self.showError(L.ajax_error);
                }
            });
        },

        undo: function(attendanceId, name, $btn, $row) {
            var self = this;
            var L = gpsAttendance.i18n;
            $btn.prop('disabled', true).text(L.undoing);

            $.ajax({
                url: gpsAttendance.ajaxurl,
                type: 'POST',
                data: {
                    action: 'gps_undo_checkin',
                    nonce: gpsAttendance.nonce,
                    attendance_id: attendanceId
                },
                success: function(response) {
                    if (response.success) {
                        self.card.show({ type: 'warn', title: L.undone, sub: Kit.sprintf(L.undone_sub, response.data.attendee_name || name) });
                        var query = $('#search-attendee').val().trim();
                        if ($row && $row.length && query.length >= 3) {
                            self.performSearch(query);
                        }
                        self.refresh();
                    } else {
                        // Refused (too late, certificate issued...): keep the card and the button, say why
                        self.undoRefused($btn, response.data && response.data.message ? response.data.message : L.ajax_error);
                    }
                },
                error: function() {
                    self.undoRefused($btn, L.ajax_error);
                }
            });
        },

        undoRefused: function($btn, message) {
            var L = gpsAttendance.i18n;
            var $card = $btn.prop('disabled', false).text(L.undo).closest('.gps-ci-result');
            var $note = $card.find('.gps-ci-result__note');
            if (!$note.length) {
                $note = $('<span class="gps-ci-result__note" role="alert"></span>').appendTo($card.find('.gps-ci-result__text'));
            }
            $note.text(message);
            Kit.Sound.beep('bad');
        },

        loadRecentCheckins: function() {
            var self = this;
            var L = gpsAttendance.i18n;
            var $container = $('#gps-recent-checkins');
            var eventId = this.selectedEventId || 0;

            if (!$container.length) return;

            $.ajax({
                url: gpsAttendance.ajaxurl,
                type: 'POST',
                data: {
                    action: 'gps_get_recent_checkins',
                    nonce: gpsAttendance.nonce,
                    event_id: eventId
                },
                success: function(response) {
                    if (String(eventId) !== String(self.selectedEventId || 0)) return;
                    var list = response.success && response.data ? response.data : [];
                    if (list.length > 0) {
                        var html = '';
                        list.forEach(function(c) {
                            html += '<li class="gps-ci-list__item">' +
                                '<span class="gps-ci-list__who"><strong>' + Kit.esc(c.attendee_name) + '</strong>' +
                                '<span>' + Kit.esc(c.how || self.howLabel(c.method)) + '</span></span>' +
                                '<time datetime="' + Kit.esc(c.checked_in_at) + '" title="' + Kit.esc(c.time_ago) + '">' + Kit.esc(Kit.timeOf(c.checked_in_at)) + '</time>' +
                                '</li>';
                        });
                        $container.html(html);
                        self.$root.find('[data-ci="last"]').text(Kit.timeOf(list[0].checked_in_at));
                    } else {
                        $container.html('<li class="gps-ci-list__empty">' + Kit.esc(L.noCheckins) + '</li>');
                        self.$root.find('[data-ci="last"]').text('—');
                    }
                }
            });
        },

        /* ---------------- Rendering ---------------- */

        howLabel: function(method) {
            var L = gpsAttendance.i18n;
            if (method === 'qr_code' || method === 'qr_scan') return L.how_qr;
            return L.how_manual;
        },

        refresh: function() {
            this.loadRecentCheckins();
            this.loadEventStats(this.selectedEventId);
        },

        attendeeName: function(d) {
            if (d.attendee_name) return d.attendee_name;
            if (d.ticket) return d.ticket.designated_attendee_name || d.ticket.attendee_name || '';
            return '';
        },

        checkedIn: function(d, $row) {
            var self = this;
            var L = gpsAttendance.i18n;
            var name = this.attendeeName(d) || L.unknown;
            var code = d.ticket && d.ticket.ticket_code ? d.ticket.ticket_code : (d.ticket_code || '');
            var type = d.ticket_type || L.ticket;
            var time = Kit.timeOf(d.checked_in_at);
            var card = {
                type: 'ok',
                title: Kit.sprintf(L.checked_in_name, name),
                titleLarge: Kit.sprintf(L.welcome, Kit.firstName(name) || name),
                sub: [type, code, time].filter(Boolean).join(' · '),
                subLarge: type + ' · ' + Kit.sprintf(L.checked_in_at, time)
            };
            if (d.attendance_id) {
                card.action = {
                    label: L.undo,
                    onClick: function($btn) { self.undo(d.attendance_id, name, $btn, $row); }
                };
            }
            this.card.show(card);
            Kit.Sound.beep('ok');
            Kit.vibrate(200);
            this.refresh();
        },

        failed: function(d) {
            var L = gpsAttendance.i18n;
            d = d || {};
            var dup = d.error === 'duplicate' || d.error === 'already_checked_in';
            if (dup) {
                var bits = [];
                if (d.attendee_name) bits.push(d.attendee_name);
                var when = [];
                if (d.checked_in_at) when.push(Kit.sprintf(L.at_time, Kit.timeOf(d.checked_in_at)));
                if (d.checked_in_by_name) when.push(Kit.sprintf(L.by_staff, d.checked_in_by_name));
                if (when.length) bits.push(when.join(' '));
                this.card.show({ type: 'warn', title: L.already, sub: bits.join(' · ') });
                Kit.Sound.beep('warn');
                Kit.vibrate([80, 60, 80]);
                return;
            }
            this.showError(d.message || L.ajax_error);
        },

        showError: function(message) {
            this.card.show({ type: 'bad', title: gpsAttendance.i18n.problem, sub: message });
            Kit.Sound.beep('bad');
        },

        showResults: function(html) {
            $('#search-results').html(html);
        },

        showSearchResults: function(results) {
            var L = gpsAttendance.i18n;

            if (results.length === 0) {
                this.showResults('<p class="gps-ci-results__note">' + Kit.esc(L.no_results) + '</p>');
                return;
            }

            var html = '<p class="gps-ci-results__count">' + Kit.esc(results.length === 1 ? L.one_found : Kit.sprintf(L.n_found, results.length)) + '</p>';
            html += '<ul class="gps-ci-people">';
            results.forEach(function(r) {
                html += '<li class="gps-ci-person">';
                html += '<span class="gps-ci-person__who"><strong>' + Kit.esc(r.attendee_name) + '</strong>' +
                    '<span>' + Kit.esc(r.attendee_email) + '</span>' +
                    '<span class="gps-ci-mono">' + Kit.esc(r.ticket_code) + '</span></span>';
                if (r.checked_in) {
                    html += '<span class="gps-ci-pill is-ok">' + Kit.esc(Kit.sprintf(L.checked_at, r.checked_in_at || '')) + '</span>';
                } else {
                    html += '<span class="gps-ci-pill is-muted">' + Kit.esc(L.not_checked) + '</span>';
                    html += '<button type="button" class="gps-set-btn gps-set-btn--primary gps-ci-btn gps-checkin-attendee" data-ticket-id="' + Kit.esc(r.ticket_id) + '">' +
                        Kit.esc(L.check_in) + '<span class="screen-reader-text"> ' + Kit.esc(r.attendee_name) + '</span></button>';
                }
                html += '</li>';
            });
            html += '</ul>';

            this.showResults(html);
        }
    };

    // Attendance report: the course picker opens the report of that course
    var GPSAttendanceReport = {
        init: function() {
            var $root = $('.gps-attendance-report');
            $root.find('.gps-ci-nojs').prop('hidden', true);
            $root.find('[data-ci-autosubmit]').on('change', function() {
                this.form.submit();
            });
        }
    };

    // Initialize when document is ready
    $(document).ready(function() {
        if ($('.gps-attendance-scanner').length && Kit) {
            GPSAttendance.init();
        }
        if ($('.gps-attendance-report').length) {
            GPSAttendanceReport.init();
        }
    });

    window.GPSAttendance = GPSAttendance;

})(jQuery);
