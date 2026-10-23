/**
 * GPS Courses › Certificates › Seminar certificates (admin.php?page=gps-seminar-certificates).
 *
 * Lists the active participants of a Monthly Seminars program for one half of
 * the year (first_half / second_half, the same period values as before) with
 * their sessions, CE and certificate state. Same AJAX actions, nonce and
 * payloads: gps_get_seminar_registrations, gps_regenerate_seminar_certificate,
 * gps_send_seminar_certificate (generates a missing certificate first),
 * gps_bulk_regenerate_seminar_certificates and gps_bulk_send_seminar_certificates.
 *
 * "Generate" uses gps_regenerate_seminar_certificate: it runs the same
 * generation as gps_generate_seminar_certificate, which checks a different
 * nonce (gps_seminars_nonce) that this page does not have.
 */
(function ($) {
    'use strict';

    var cfg = window.gpsSeminarCertificates || {};
    var BATCH = 5; // registrations per bulk request, so the bar can show progress

    var state = {
        seminarId: '',
        period: 'second_half',
        rows: [],
        held: null,
        busy: false,
        request: null
    };

    var $root, $table, $tbody, $selectAll, $selected, $regen, $pending, $flash, $progress;

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    function esc(value) {
        return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function (m) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m];
        });
    }

    function plural(n, one, many) {
        return n === 1 ? one : many;
    }

    function messageOf(response, fallback) {
        var data = response && response.data;
        if (data && typeof data === 'object' && data.message) {
            return String(data.message);
        }
        if (typeof data === 'string' && data) {
            return data;
        }
        return fallback;
    }

    // "2026-10-22 17:00:00" (site time) -> "Oct 22, 2026, 5:00 PM"
    function formatDate(mysql) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(mysql || ''));
        if (!m) {
            return '';
        }
        var d = new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]);
        try {
            return d.toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
        } catch (e) {
            return d.toLocaleString();
        }
    }

    // 10 -> "10", 7.5 -> "7.5"
    function formatCredits(value) {
        var n = Math.round((parseFloat(value) || 0) * 100) / 100;
        return String(n);
    }

    function post(data) {
        return $.ajax({ url: cfg.ajaxurl || window.ajaxurl, type: 'POST', data: data });
    }

    function stateOf(row) {
        if (!row.eligible_for_certificate) {
            return 'ineligible';
        }
        if (row.has_certificate && row.certificate_sent_at) {
            return 'sent';
        }
        return row.has_certificate ? 'generated' : 'none';
    }

    function rowById(id) {
        for (var i = 0; i < state.rows.length; i++) {
            if (String(state.rows[i].registration_id) === String(id)) {
                return state.rows[i];
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Feedback
    // ------------------------------------------------------------------

    function flash(type, message) {
        $flash.removeClass('is-warn is-error')
            .addClass(type === 'error' ? 'is-error' : (type === 'warning' ? 'is-warn' : ''))
            .text(message)
            .prop('hidden', false);
    }

    function clearFlash() {
        $flash.prop('hidden', true).text('');
    }

    function progress(text, done, total) {
        if (text === false) {
            $progress.prop('hidden', true);
            return;
        }
        $progress.prop('hidden', false);
        $progress.find('.gps-cl-progress__text').text(text);
        $progress.find('.gps-cl-progress__bar > span').css('width', (total ? Math.round((done / total) * 100) : 0) + '%');
    }

    // ------------------------------------------------------------------
    // Rendering
    // ------------------------------------------------------------------

    function emptyRow(text) {
        return '<tr><td colspan="6" class="gps-cl-empty">' + esc(text) + '</td></tr>';
    }

    function actionButton(act, label, row) {
        return '<button type="button" class="gps-cl-action" data-act="' + act + '" data-registration-id="' + esc(row.registration_id) + '">' +
            esc(label) + '<span class="screen-reader-text"> ' + esc(row.user_name) + '</span></button>';
    }

    function downloadLink(row) {
        return '<a class="gps-cl-action" href="' + esc(row.certificate_url) + '" target="_blank" rel="noopener">' +
            'Download<span class="screen-reader-text"> certificate of ' + esc(row.user_name) + ' (opens in a new tab)</span></a>';
    }

    function sessionsCell(row) {
        var attended = parseInt(row.sessions_attended, 10) || 0;
        var held = state.held;
        var text, pct;

        if (held !== null && held > 0) {
            text = attended + ' of ' + held + ' ' + plural(held, 'session', 'sessions');
            pct = Math.min(100, Math.round((attended / held) * 100));
        } else {
            text = attended + ' ' + plural(attended, 'session', 'sessions') + ' attended';
            pct = attended > 0 ? 100 : 0;
        }
        return '<div class="gps-cl-sessions"><span>' + esc(text) + '</span>' +
            '<span class="gps-cl-meter" aria-hidden="true"><span style="width:' + pct + '%"></span></span></div>';
    }

    function renderRow(row) {
        var st = stateOf(row);
        var pill, sub = '', actions = '';

        if (st === 'sent') {
            pill = '<span class="gps-cl-pill is-ok">Sent</span>';
            sub = formatDate(row.certificate_sent_at);
            actions = (row.certificate_url ? downloadLink(row) : '') + actionButton('send', 'Resend', row);
        } else if (st === 'generated') {
            pill = '<span class="gps-cl-pill is-info">Generated</span>';
            sub = 'not sent yet';
            actions = (row.certificate_url ? downloadLink(row) : '') + actionButton('send', 'Send', row);
        } else if (st === 'none') {
            pill = '<span class="gps-cl-pill is-warn">Not generated</span>';
            actions = actionButton('generate', 'Generate', row) + actionButton('gensend', 'Generate & send', row);
        } else {
            pill = '<span class="gps-cl-pill">Not eligible</span>';
            sub = 'no sessions attended';
        }

        var eligible = st !== 'ineligible';
        return '<tr data-registration-id="' + esc(row.registration_id) + '"' + (eligible ? '' : ' class="is-ineligible"') + '>' +
            '<td class="gps-cl-col-check"><input type="checkbox" class="registration-checkbox" value="' + esc(row.registration_id) + '"' +
            (eligible ? '' : ' disabled') + ' aria-label="Select ' + esc(row.user_name) + '"></td>' +
            '<td><div class="gps-cl-person"><span class="gps-cl-name">' + esc(row.user_name) + '</span><span class="gps-cl-sub">' + esc(row.user_email) + '</span></div></td>' +
            '<td>' + sessionsCell(row) + '</td>' +
            '<td class="gps-cl-col-num"><span class="gps-cl-ce">' + esc(formatCredits(row.credits_earned)) + '</span></td>' +
            '<td><div class="gps-cl-status">' + pill + (sub ? '<span class="gps-cl-sub">' + esc(sub) + '</span>' : '') + '</div></td>' +
            '<td class="gps-cl-col-actions">' + (actions ? '<div class="gps-cl-actions">' + actions + '</div>' : '') + '</td>' +
            '</tr>';
    }

    function render() {
        var rows = state.rows;
        if (!state.seminarId) {
            $tbody.html(emptyRow('Choose a program to see its participants.'));
        } else if (!rows.length) {
            $tbody.html(emptyRow('No active participants in this program.'));
        } else {
            $tbody.html(rows.map(renderRow).join(''));
        }
        $selectAll.prop('checked', false).prop('indeterminate', false)
            .prop('disabled', !$tbody.find('.registration-checkbox:not(:disabled)').length);
        updateStats();
        updateBulk();
    }

    function updateStats() {
        var eligible = 0, generated = 0, sent = 0;
        state.rows.forEach(function (row) {
            var st = stateOf(row);
            if (st !== 'ineligible') {
                eligible++;
            }
            if (row.has_certificate) {
                generated++;
            }
            if (st === 'sent') {
                sent++;
            }
        });
        $('#stat-total').text(state.rows.length);
        $('#stat-eligible').text(eligible);
        $('#stat-generated').text(generated);
        $('#stat-sent').text(sent);
    }

    function selectedIds() {
        return $tbody.find('.registration-checkbox:checked').map(function () {
            return $(this).val();
        }).get();
    }

    // Eligible participants who have not been sent this certificate
    function pendingIds() {
        return state.rows.filter(function (row) {
            var st = stateOf(row);
            return st === 'none' || st === 'generated';
        }).map(function (row) {
            return String(row.registration_id);
        }).filter(function (id, i, all) {
            return all.indexOf(id) === i; // one email per registration
        });
    }

    function updateBulk() {
        var $boxes = $tbody.find('.registration-checkbox:not(:disabled)');
        var checked = $boxes.filter(':checked').length;
        var pending = pendingIds().length;

        $boxes.each(function () {
            $(this).closest('tr').toggleClass('is-selected', this.checked);
        });
        $selectAll.prop('checked', $boxes.length > 0 && checked === $boxes.length)
            .prop('indeterminate', checked > 0 && checked < $boxes.length);
        $selected.text(checked + ' selected');
        $regen.prop('disabled', state.busy || checked === 0);
        $pending.prop('disabled', state.busy || pending === 0)
            .text(pending ? 'Generate & send to the ' + pending + ' eligible' : 'Nothing pending');
    }

    // ------------------------------------------------------------------
    // Loading
    // ------------------------------------------------------------------

    function load(focusId, focusAct) {
        if (!state.seminarId) {
            state.rows = [];
            render();
            return;
        }
        if (state.request && state.request.abort) {
            state.request.abort();
        }
        $table.attr('aria-busy', 'true');
        if (!state.rows.length) {
            $tbody.html(emptyRow('Loading participants...'));
        }

        var key = state.seminarId + '|' + state.period;
        state.request = post({
            action: 'gps_get_seminar_registrations',
            nonce: cfg.nonce,
            seminar_id: state.seminarId,
            period: state.period
        }).done(function (response) {
            if (key !== state.seminarId + '|' + state.period) {
                return;
            }
            if (!response || !response.success || !response.data) {
                state.rows = [];
                render();
                flash('error', messageOf(response, 'Failed to load participants.'));
                return;
            }
            state.rows = $.isArray(response.data.registrations) ? response.data.registrations : [];
            state.held = response.data.sessions_held !== undefined ? (parseInt(response.data.sessions_held, 10) || 0) : null;
            render();
            restoreFocus(focusId, focusAct);
        }).fail(function (xhr, status) {
            if (status === 'abort') {
                return;
            }
            state.rows = [];
            render();
            flash('error', (cfg.i18n && cfg.i18n.error) || 'An error occurred. Please try again.');
        }).always(function () {
            if (key === state.seminarId + '|' + state.period) {
                $table.removeAttr('aria-busy');
            }
        });
    }

    function restoreFocus(id, act) {
        if (!id) {
            return;
        }
        var $row = $tbody.find('tr[data-registration-id="' + id + '"]');
        var $target = $row.find('.gps-cl-action[data-act="' + act + '"]');
        if (!$target.length) {
            $target = $row.find('.gps-cl-action').first();
        }
        if (!$target.length) {
            $target = $row.find('.registration-checkbox');
        }
        $target.trigger('focus');
    }

    // ------------------------------------------------------------------
    // Row actions
    // ------------------------------------------------------------------

    var ROW_ACTIONS = {
        generate: { action: 'gps_regenerate_seminar_certificate', busy: 'Generating...', done: 'Certificate generated for %s.', fail: 'Failed to generate the certificate.' },
        gensend: { action: 'gps_send_seminar_certificate', busy: 'Sending...', done: 'Certificate generated and sent to %s.', fail: 'Failed to send the certificate.' },
        send: { action: 'gps_send_seminar_certificate', busy: 'Sending...', done: 'Certificate sent to %s.', fail: 'Failed to send the certificate.' }
    };

    function onRowAction(e) {
        e.preventDefault();
        var $btn = $(e.currentTarget);
        var act = $btn.data('act');
        var id = $btn.data('registration-id'); // number, as before
        var row = rowById(id);
        var def = ROW_ACTIONS[act];

        if (!def || !row || state.busy || $btn.prop('disabled')) {
            return;
        }
        if ((act === 'send' || act === 'gensend') && !window.confirm('Email the seminar certificate to ' + (row.user_email || row.user_name) + '?')) {
            return;
        }

        var original = $btn.html();
        $btn.prop('disabled', true).attr('aria-busy', 'true').text(def.busy);
        clearFlash();

        post({
            action: def.action,
            nonce: cfg.nonce,
            registration_id: id,
            period: state.period
        }).done(function (response) {
            if (response && response.success) {
                flash('success', def.done.replace('%s', row.user_name || row.user_email));
                load(id, act === 'generate' ? 'send' : act);
            } else {
                flash('error', messageOf(response, def.fail));
                $btn.prop('disabled', false).removeAttr('aria-busy').html(original);
            }
        }).fail(function () {
            flash('error', def.fail + ' Please try again.');
            $btn.prop('disabled', false).removeAttr('aria-busy').html(original);
        });
    }

    // ------------------------------------------------------------------
    // Bulk actions (sequential batches with progress)
    // ------------------------------------------------------------------

    function runBatches(ids, action, label, countKey, onDone) {
        var total = ids.length, done = 0, ok = 0, failed = 0;
        state.busy = true;
        updateBulk();
        $root.find('.gps-cl-action').prop('disabled', true);
        $root.find('input[name="gps-cl-period"], #seminar-selector').prop('disabled', true);

        function finish() {
            state.busy = false;
            progress(false);
            $root.find('input[name="gps-cl-period"], #seminar-selector').prop('disabled', false);
            onDone(ok, failed);
        }

        function next() {
            if (!ids.length) {
                finish();
                return;
            }
            var chunk = ids.splice(0, BATCH);
            progress(label + ' ' + done + ' of ' + total + '...', done, total);
            post({
                action: action,
                nonce: cfg.nonce,
                registration_ids: chunk,
                period: state.period
            }).done(function (response) {
                if (response && response.success && response.data) {
                    ok += parseInt(response.data[countKey], 10) || 0;
                    failed += parseInt(response.data.failed_count, 10) || 0;
                } else {
                    failed += chunk.length;
                }
            }).fail(function () {
                failed += chunk.length;
            }).always(function () {
                done += chunk.length;
                progress(label + ' ' + done + ' of ' + total + '...', done, total);
                next();
            });
        }
        next();
    }

    function report(ok, failed, verb) {
        var message = ok + ' ' + plural(ok, 'certificate', 'certificates') + ' ' + verb + '.';
        if (failed) {
            message += ' ' + failed + ' failed.';
        }
        flash(failed ? (ok ? 'warning' : 'error') : 'success', message);
    }

    function onBulkRegenerate(e) {
        e.preventDefault();
        if (state.busy) {
            return;
        }
        var ids = selectedIds();
        if (!ids.length) {
            return;
        }
        if (!window.confirm('Regenerate ' + ids.length + ' ' + plural(ids.length, 'certificate', 'certificates') +
            ' for this half with the current design settings? They are not emailed.')) {
            return;
        }
        clearFlash();
        runBatches(ids.slice(), 'gps_bulk_regenerate_seminar_certificates', 'Regenerating', 'generated_count', function (ok, failed) {
            report(ok, failed, 'regenerated');
            load();
        });
    }

    function onSendPending(e) {
        e.preventDefault();
        if (state.busy) {
            return;
        }
        var ids = pendingIds();
        if (!ids.length) {
            return;
        }
        if (!window.confirm('Generate (where missing) and email the certificate to ' + ids.length + ' eligible ' +
            plural(ids.length, 'participant who has', 'participants who have') + ' not been sent one yet?')) {
            return;
        }
        clearFlash();
        runBatches(ids.slice(), 'gps_bulk_send_seminar_certificates', 'Sending', 'sent_count', function (ok, failed) {
            report(ok, failed, 'sent');
            load();
        });
    }

    // ------------------------------------------------------------------
    // Start
    // ------------------------------------------------------------------

    $(function () {
        $root = $('#gps-seminar-certificates-page');
        if (!$root.length) {
            return;
        }
        $table = $('#registrations-table');
        $tbody = $table.find('tbody');
        $selectAll = $('#select-all-header');
        $selected = $root.find('[data-gps-cl-selected]');
        $regen = $('#bulk-regenerate-certificates');
        $pending = $('#gps-cl-send-pending');
        $flash = $root.find('.gps-cl-flash');
        $progress = $root.find('[data-gps-cl-progress]');

        var $checked = $root.find('input[name="gps-cl-period"]:checked');
        if ($checked.length) {
            state.period = $checked.val();
        }

        $('#seminar-selector').on('change', function () {
            state.seminarId = String($(this).val() || '');
            state.rows = [];
            clearFlash();
            load();
        });

        $root.on('change', 'input[name="gps-cl-period"]', function () {
            state.period = $(this).val() === 'first_half' ? 'first_half' : 'second_half';
            state.rows = [];
            clearFlash();
            load();
        });

        $selectAll.on('change', function () {
            $tbody.find('.registration-checkbox:not(:disabled)').prop('checked', this.checked);
            updateBulk();
        });
        $tbody.on('change', '.registration-checkbox', updateBulk);
        $tbody.on('click', 'button.gps-cl-action', onRowAction);
        $regen.on('click', onBulkRegenerate);
        $pending.on('click', onSendPending);

        if ($('#seminar-selector').val()) {
            $('#seminar-selector').trigger('change');
        } else {
            render();
        }
    });

})(jQuery);
