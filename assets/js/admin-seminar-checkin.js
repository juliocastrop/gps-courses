/**
 * GPS Courses - Seminar sessions check-in (admin.php?page=gps-seminar-attendance)
 *
 * Same requests as before the redesign:
 *   gps_scan_seminar_qr        nonce, qr_code, session_id   (camera + typed code)
 *   gps_manual_seminar_checkin nonce, registration_id, session_id, is_makeup
 * and gps_get_session_attendance (session_id) to refresh the screen after a
 * check-in instead of reloading the page (the camera stays on).
 */
(function ($) {
    'use strict';

    var Kit = window.GPSCheckinKit;
    var C = window.gpsSeminarCheckin || {};
    var L = C.i18n || {};

    var App = {
        sessionId: 0,
        data: null,
        busy: false,

        init: function () {
            var self = this;
            this.$root = $('.gps-seminar-checkin');
            this.sessionId = parseInt(this.$root.data('session'), 10) || 0;

            // Session picker: opens that session
            this.$root.find('.gps-ci-nojs').prop('hidden', true);
            $('#session-filter').on('change', function () {
                var $opt = $(this).find('option:selected');
                $('#seminar-filter').val($opt.data('seminar') || '');
                if ($(this).val()) {
                    this.form.submit();
                }
            });

            if (!this.sessionId || !$('#gps-ci-semdata').length) {
                return;
            }
            try {
                this.data = JSON.parse($('#gps-ci-semdata').text() || 'null');
            } catch (e) {
                this.data = null;
            }

            this.card = new Kit.ResultCard($('#gps-ci-semresult'));
            this.tabs = Kit.tabs(this.$root.find('.gps-ci-tabs'), function (mode) {
                if (mode !== 'qr') { self.camera.stop(); }
                if (mode === 'code') { setTimeout(function () { $('#gps-ci-semcode').trigger('focus'); }, 50); }
                if (mode === 'name') { setTimeout(function () { $('#gps-ci-semfind').trigger('focus'); }, 50); }
            });
            this.camera = new Kit.Camera({
                readerId: 'gps-ci-semreader',
                $box: this.$root.find('[data-ci="camera"]'),
                $start: $('#gps-ci-cam-start'),
                $stop: $('#gps-ci-cam-stop'),
                $switch: $('#gps-ci-cam-switch'),
                $status: $('#gps-ci-camstatus'),
                startLabel: L.start_camera,
                onDecode: function (text) { self.scan(text, null); }
            });
            Kit.Sound.bind($('#gps-ci-sound'));

            $('#gps-ci-semcode-form').on('submit', function (e) {
                e.preventDefault();
                var code = $('#gps-ci-semcode').val().trim();
                if (!code) {
                    self.error(L.enter_code);
                    return;
                }
                self.scan(code, $('#gps-ci-semcode'));
            });
            $('#gps-ci-semfind').on('input', function () { self.renderPending(); });
            $(document).on('click', '.gps-ci-semcheckin', function (e) {
                e.preventDefault();
                self.checkInPerson($(this));
            });
            this.$root.find('[data-ci="seewho"]').on('click', function (e) {
                e.preventDefault();
                self.tabs.select('name');
                var panel = document.getElementById('gps-ci-panel-name');
                if (panel && panel.scrollIntoView) { panel.scrollIntoView({ block: 'nearest' }); }
            });

            this.render();

            setInterval(function () {
                if (!document.hidden && !self.busy) { self.refresh(); }
            }, 30000);
        },

        /* ---------------- Requests ---------------- */

        scan: function (qrCode, $input) {
            var self = this;
            if (!this.sessionId) {
                this.error(L.no_session);
                return;
            }
            if (this.busy) {
                this.camera.resume(1000);
                return;
            }
            this.busy = true;
            var $btn = $('#gps-ci-semcode-btn');
            if ($input) { $btn.prop('disabled', true); }
            this.card.show({ type: 'busy', title: L.processing });

            $.ajax({
                url: C.ajax_url,
                method: 'POST',
                data: {
                    action: 'gps_scan_seminar_qr',
                    nonce: C.nonce,
                    qr_code: qrCode,
                    session_id: this.sessionId
                },
                success: function (response) {
                    if (response.success) {
                        if ($input) { $input.val(''); }
                        self.success(response.data, null);
                        self.camera.resume(1500);
                    } else {
                        self.failed(response.data, null);
                        self.camera.resume(2500);
                    }
                },
                error: function () {
                    self.error(L.connection);
                    self.camera.resume(2500);
                },
                complete: function () {
                    self.busy = false;
                    $btn.prop('disabled', false);
                    if ($input) { $input.trigger('focus'); }
                }
            });
        },

        checkInPerson: function ($btn) {
            var self = this;
            var kind = $btn.data('kind');
            var name = String($btn.data('name') || '');
            if (!window.confirm(Kit.sprintf(L.confirm, name))) {
                return;
            }
            if (kind === 'ticket') {
                // An individual session ticket: same request as typing its code
                this.scan(String($btn.data('code')), null);
                return;
            }
            if (this.busy) { return; }
            this.busy = true;
            $btn.prop('disabled', true).text(L.processing);

            $.ajax({
                url: C.ajax_url,
                method: 'POST',
                data: {
                    action: 'gps_manual_seminar_checkin',
                    nonce: C.nonce,
                    registration_id: $btn.data('registration-id'),
                    session_id: this.sessionId,
                    is_makeup: false
                },
                success: function (response) {
                    if (response.success) {
                        self.success(response.data, name);
                    } else {
                        $btn.prop('disabled', false).text(L.check_in);
                        self.failed(response.data, name);
                    }
                },
                error: function () {
                    $btn.prop('disabled', false).text(L.check_in);
                    self.error(L.connection);
                },
                complete: function () {
                    self.busy = false;
                }
            });
        },

        refresh: function () {
            var self = this;
            $.ajax({
                url: C.ajax_url,
                method: 'POST',
                data: {
                    action: 'gps_get_session_attendance',
                    nonce: C.nonce,
                    session_id: this.sessionId
                },
                success: function (response) {
                    if (response.success && response.data) {
                        self.data = response.data;
                        self.render();
                    }
                }
            });
        },

        /* ---------------- Results ---------------- */

        success: function (d, knownName) {
            d = d || {};
            var info = d.data || {};
            var name = info.user_name || knownName || L.guest;
            var bits = [];
            if (d.ticket_type === 'individual') {
                bits.push(L.individual);
            } else if (info.sessions_completed) {
                bits.push(Kit.sprintf(L.session_n, info.sessions_completed, 10));
            } else if (d.ticket_type === 'package') {
                bits.push(L.package);
            }
            if (info.is_makeup) { bits.push(L.makeup); }
            if (info.credits_awarded) { bits.push(Kit.sprintf(L.credits, info.credits_awarded)); }
            var now = new Date();
            var time = Kit.timeOf(now.getFullYear() + '-' + ('0' + (now.getMonth() + 1)).slice(-2) + '-' + ('0' + now.getDate()).slice(-2) + ' ' + ('0' + now.getHours()).slice(-2) + ':' + ('0' + now.getMinutes()).slice(-2));
            this.card.show({
                type: 'ok',
                title: Kit.sprintf(L.checked_in_name, name),
                titleLarge: Kit.sprintf(L.welcome, Kit.firstName(name) || name),
                sub: bits.concat([time]).join(' · '),
                subLarge: (bits.length ? bits.join(' · ') + ' · ' : '') + Kit.sprintf(L.checked_in_at, time)
            });
            Kit.Sound.beep('ok');
            Kit.vibrate(200);
            this.refresh();
        },

        failed: function (d, knownName) {
            d = d || {};
            var msg = d.message || L.failed;
            if (d.error === 'duplicate' || /already checked in/i.test(msg)) {
                var bits = [];
                var who = knownName || d.attendee_name || '';
                if (who) { bits.push(who); }
                bits.push(d.checked_in_at ? Kit.sprintf(L.at_time, Kit.timeOf(d.checked_in_at)) : L.already_sub);
                this.card.show({ type: 'warn', title: L.already, sub: bits.join(' · ') });
                Kit.Sound.beep('warn');
                return;
            }
            this.error(msg);
        },

        error: function (msg) {
            this.card.show({ type: 'bad', title: L.problem, sub: msg });
            Kit.Sound.beep('bad');
        },

        /* ---------------- Rendering ---------------- */

        render: function () {
            var d = this.data || {};
            var s = d.stats || {};
            var total = (parseInt(s.total_registrants, 10) || 0) + (parseInt(s.individual_total, 10) || 0);
            var checked = (parseInt(s.checked_in, 10) || 0) + (parseInt(s.individual_checked_in, 10) || 0);
            this.$root.find('[data-ci="total"]').text(total);
            this.$root.find('[data-ci="checked"]').text(checked);
            this.$root.find('[data-ci="remaining"]').text(Math.max(0, total - checked));
            this.$root.find('[data-ci="bar"]').css('width', (total ? Math.min(100, Math.round(checked / total * 100)) : 0) + '%');

            var recent = [];
            (d.attendance || []).forEach(function (a) {
                var how = a.notes === 'Manual check-in' ? L.manual : L.scan;
                if (parseInt(a.is_makeup, 10)) { how += ' · ' + L.makeup; }
                recent.push({ name: a.display_name || L.guest, at: a.checked_in_at, how: how });
            });
            (d.individual_tickets || []).forEach(function (t) {
                if (t.checked_in_at) {
                    recent.push({ name: t.display_name || t.attendee_name || L.guest, at: t.checked_in_at, how: L.individual });
                }
            });
            recent.sort(function (a, b) { return String(b.at).localeCompare(String(a.at)); });

            var html = '';
            recent.slice(0, 10).forEach(function (r) {
                html += '<li class="gps-ci-list__item"><span class="gps-ci-list__who"><strong>' + Kit.esc(r.name) + '</strong><span>' + Kit.esc(r.how) + '</span></span>' +
                    '<time datetime="' + Kit.esc(r.at) + '">' + Kit.esc(Kit.timeOf(r.at)) + '</time></li>';
            });
            $('#gps-ci-semrecent').html(html || '<li class="gps-ci-list__empty">' + Kit.esc(L.no_checkins) + '</li>');
            this.$root.find('[data-ci="last"]').text(recent.length ? Kit.timeOf(recent[0].at) : '—');

            this.renderPending();
        },

        pending: function () {
            var d = this.data || {};
            var out = [];
            (d.unchecked || []).forEach(function (r) {
                out.push({ kind: 'registration', id: r.id, name: r.display_name || L.guest, email: r.user_email || '', code: r.qr_code || '', extra: Kit.sprintf(L.progress, parseInt(r.sessions_completed, 10) || 0) });
            });
            (d.individual_tickets || []).forEach(function (t) {
                if (!t.checked_in_at) {
                    out.push({ kind: 'ticket', id: t.id, name: t.attendee_name || t.display_name || L.guest, email: t.attendee_email || t.user_email || '', code: t.ticket_code || '', extra: L.individual });
                }
            });
            out.sort(function (a, b) { return a.name.localeCompare(b.name); });
            return out;
        },

        renderPending: function () {
            var all = this.pending();
            var q = String($('#gps-ci-semfind').val() || '').trim().toLowerCase();
            var list = q ? all.filter(function (p) {
                return (p.name + ' ' + p.email + ' ' + p.code).toLowerCase().indexOf(q) !== -1;
            }) : all;
            var html;
            if (!all.length) {
                html = '<p class="gps-ci-results__note">' + Kit.esc(L.nobody) + '</p>';
            } else if (!list.length) {
                html = '<p class="gps-ci-results__note">' + Kit.esc(L.no_match) + '</p>';
            } else {
                html = '<p class="gps-ci-results__count">' + Kit.esc(Kit.sprintf(L.n_waiting, all.length)) + '</p><ul class="gps-ci-people">';
                list.forEach(function (p) {
                    html += '<li class="gps-ci-person"><span class="gps-ci-person__who"><strong>' + Kit.esc(p.name) + '</strong>' +
                        (p.email ? '<span>' + Kit.esc(p.email) + '</span>' : '') +
                        '<span>' + Kit.esc(p.extra) + (p.code ? ' · <span class="gps-ci-mono">' + Kit.esc(p.code) + '</span>' : '') + '</span></span>' +
                        '<button type="button" class="gps-set-btn gps-set-btn--primary gps-ci-btn gps-ci-semcheckin" data-kind="' + p.kind + '"' +
                        (p.kind === 'ticket' ? ' data-code="' + Kit.esc(p.code) + '"' : ' data-registration-id="' + Kit.esc(p.id) + '"') +
                        ' data-name="' + Kit.esc(p.name) + '">' + Kit.esc(L.check_in) + '<span class="screen-reader-text"> ' + Kit.esc(p.name) + '</span></button></li>';
                });
                html += '</ul>';
            }
            $('#gps-ci-pending').html(html);
        }
    };

    $(function () {
        if ($('.gps-seminar-checkin').length && Kit) {
            App.init();
        }
    });

    window.GPSSeminarCheckin = App;
})(jQuery);
