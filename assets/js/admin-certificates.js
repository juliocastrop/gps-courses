/**
 * GPS Courses › Certificates › Course certificates (admin.php?page=gps-certificates).
 *
 * Lists the checked-in attendees of a course with their certificate state,
 * the KPI cards and the bulk bar. Same AJAX actions, nonce and payloads as
 * before: gps_get_event_attendees, gps_generate_certificate,
 * gps_regenerate_certificate, gps_send_certificate,
 * gps_bulk_regenerate_certificates and gps_bulk_send_certificates
 * (gps_send_certificate / gps_bulk_send_certificates generate a missing
 * certificate before emailing it).
 */
(function ($) {
    'use strict';

    var cfg = window.gpsCertificates || {};
    var BATCH = 5; // tickets per bulk request, so the bar can show progress

    var state = {
        eventId: '',
        rows: [],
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

    // Message of a wp_send_json_error / success payload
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

    function post(data) {
        return $.ajax({ url: window.ajaxurl || cfg.ajaxurl, type: 'POST', data: data });
    }

    function stateOf(row) {
        if (row.certificate_sent_at) {
            return 'sent';
        }
        return row.certificate_path ? 'generated' : 'none';
    }

    function rowById(id) {
        for (var i = 0; i < state.rows.length; i++) {
            if (String(state.rows[i].ticket_id) === String(id)) {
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
        return '<tr><td colspan="5" class="gps-cl-empty">' + esc(text) + '</td></tr>';
    }

    function actionButton(act, label, row) {
        return '<button type="button" class="gps-cl-action" data-act="' + act + '" data-ticket-id="' + esc(row.ticket_id) + '">' +
            esc(label) + '<span class="screen-reader-text"> ' + esc(row.user_name) + '</span></button>';
    }

    function downloadLink(row) {
        return '<a class="gps-cl-action" href="' + esc(row.certificate_url) + '" target="_blank" rel="noopener">' +
            'Download<span class="screen-reader-text"> certificate of ' + esc(row.user_name) + ' (opens in a new tab)</span></a>';
    }

    function renderRow(row) {
        var st = stateOf(row);
        var pill, sub = '', actions = '';

        if (st === 'sent') {
            pill = '<span class="gps-cl-pill is-ok">Sent</span>';
            sub = formatDate(row.certificate_sent_at);
            actions = (row.certificate_url ? downloadLink(row) : '') + actionButton('send', 'Resend', row) + actionButton('regenerate', 'Regenerate', row);
        } else if (st === 'generated') {
            pill = '<span class="gps-cl-pill is-info">Generated</span>';
            sub = 'not sent yet';
            actions = (row.certificate_url ? downloadLink(row) : '') + actionButton('send', 'Send', row);
        } else {
            pill = '<span class="gps-cl-pill is-warn">Not generated</span>';
            actions = actionButton('generate', 'Generate', row) + actionButton('gensend', 'Generate & send', row);
        }

        return '<tr data-ticket-id="' + esc(row.ticket_id) + '">' +
            '<td class="gps-cl-col-check"><input type="checkbox" class="attendee-checkbox" value="' + esc(row.ticket_id) + '" data-user-id="' + esc(row.user_id) + '" aria-label="Select ' + esc(row.user_name) + '"></td>' +
            '<td><div class="gps-cl-person"><span class="gps-cl-name">' + esc(row.user_name) + '</span><span class="gps-cl-sub">' + esc(row.user_email) + '</span></div></td>' +
            '<td><span class="gps-cl-code">' + esc(row.ticket_code) + '</span></td>' +
            '<td><div class="gps-cl-status">' + pill + (sub ? '<span class="gps-cl-sub">' + esc(sub) + '</span>' : '') + '</div></td>' +
            '<td class="gps-cl-col-actions"><div class="gps-cl-actions">' + actions + '</div></td>' +
            '</tr>';
    }

    function render() {
        var rows = state.rows;
        if (!state.eventId) {
            $tbody.html(emptyRow('Choose a course to see who checked in.'));
        } else if (!rows.length) {
            $tbody.html(emptyRow('Nobody has checked in to this course yet.'));
        } else {
            $tbody.html(rows.map(renderRow).join(''));
        }
        $selectAll.prop('checked', false).prop('indeterminate', false).prop('disabled', !rows.length);
        updateStats();
        updateBulk();
    }

    function updateStats() {
        var total = state.rows.length, generated = 0, sent = 0;
        state.rows.forEach(function (row) {
            if (row.certificate_path) {
                generated++;
            }
            if (row.certificate_sent_at) {
                sent++;
            }
        });
        $('#stat-total').text(total);
        $('#stat-generated').text(generated);
        $('#stat-sent').text(sent);
        $('#stat-pending').text(total - sent);
    }

    function selectedIds() {
        return $tbody.find('.attendee-checkbox:checked').map(function () {
            return $(this).val();
        }).get();
    }

    function pendingIds() {
        return state.rows.filter(function (row) {
            return stateOf(row) !== 'sent';
        }).map(function (row) {
            return String(row.ticket_id);
        }).filter(function (id, i, all) {
            return all.indexOf(id) === i; // one email per ticket, even if listed twice
        });
    }

    function updateBulk() {
        var $boxes = $tbody.find('.attendee-checkbox');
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
            .text(pending ? 'Generate & send to the ' + pending + ' pending' : 'Nothing pending');
    }

    // ------------------------------------------------------------------
    // Loading
    // ------------------------------------------------------------------

    function load(focusTicket, focusAct) {
        if (!state.eventId) {
            state.rows = [];
            render();
            return;
        }
        if (state.request && state.request.abort) {
            state.request.abort();
        }
        $table.attr('aria-busy', 'true');
        if (!state.rows.length) {
            $tbody.html(emptyRow('Loading attendees...'));
        }

        var eventId = state.eventId;
        state.request = post({
            action: 'gps_get_event_attendees',
            nonce: cfg.nonce,
            event_id: eventId
        }).done(function (response) {
            if (eventId !== state.eventId) {
                return;
            }
            if (!response || !response.success) {
                state.rows = [];
                render();
                flash('error', messageOf(response, 'Failed to load attendees.'));
                return;
            }
            state.rows = $.isArray(response.data) ? response.data : [];
            render();
            restoreFocus(focusTicket, focusAct);
        }).fail(function (xhr, status) {
            if (status === 'abort') {
                return;
            }
            state.rows = [];
            render();
            flash('error', 'Failed to load attendees. Please try again.');
        }).always(function () {
            if (eventId === state.eventId) {
                $table.removeAttr('aria-busy');
            }
        });
    }

    // After a row action the list is redrawn: put focus back on that row
    function restoreFocus(ticketId, act) {
        if (!ticketId) {
            return;
        }
        var $row = $tbody.find('tr[data-ticket-id="' + ticketId + '"]');
        var $target = $row.find('.gps-cl-action[data-act="' + act + '"]');
        if (!$target.length) {
            $target = $row.find('.gps-cl-action').first();
        }
        if (!$target.length) {
            $target = $row.find('.attendee-checkbox');
        }
        $target.trigger('focus');
    }

    // ------------------------------------------------------------------
    // Row actions
    // ------------------------------------------------------------------

    var ROW_ACTIONS = {
        generate: { action: 'gps_generate_certificate', busy: 'Generating...', done: 'Certificate generated for %s. CE credits awarded.', fail: 'Failed to generate the certificate.' },
        gensend: { action: 'gps_send_certificate', busy: 'Sending...', done: 'Certificate generated and sent to %s.', fail: 'Failed to send the certificate.' },
        send: { action: 'gps_send_certificate', busy: 'Sending...', done: 'Certificate sent to %s.', fail: 'Failed to send the certificate.' },
        regenerate: { action: 'gps_regenerate_certificate', busy: 'Regenerating...', done: 'Certificate regenerated for %s.', fail: 'Failed to regenerate the certificate.' }
    };

    function confirmRow(act, row) {
        var email = row.user_email || row.user_name;
        if (act === 'send') {
            return window.confirm('Send the certificate to ' + email + '?');
        }
        if (act === 'gensend') {
            return window.confirm('Generate the certificate (this awards the CE credits) and email it to ' + email + '?');
        }
        if (act === 'regenerate') {
            return window.confirm('Regenerate this certificate? The PDF is replaced with one using the current design settings. It is not emailed.');
        }
        return true;
    }

    function onRowAction(e) {
        e.preventDefault();
        var $btn = $(e.currentTarget);
        var act = $btn.data('act');
        var ticketId = $btn.data('ticket-id'); // number, as before
        var row = rowById(ticketId);
        var def = ROW_ACTIONS[act];

        if (!def || !row || state.busy || $btn.prop('disabled')) {
            return;
        }
        if (!confirmRow(act, row)) {
            return;
        }

        var original = $btn.html();
        $btn.prop('disabled', true).attr('aria-busy', 'true').text(def.busy);
        clearFlash();

        post({
            action: def.action,
            nonce: cfg.nonce,
            ticket_id: ticketId
        }).done(function (response) {
            if (response && response.success) {
                flash('success', def.done.replace('%s', row.user_name || row.user_email));
                load(ticketId, act === 'generate' ? 'send' : act);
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

    function runBatches(ids, action, label, onDone) {
        var total = ids.length, done = 0, ok = 0, errors = [];
        state.busy = true;
        updateBulk();
        $root.find('.gps-cl-action').prop('disabled', true);

        function next() {
            if (!ids.length) {
                state.busy = false;
                progress(false);
                onDone(ok, errors);
                return;
            }
            var chunk = ids.splice(0, BATCH);
            progress(label + ' ' + done + ' of ' + total + '...', done, total);
            post({
                action: action,
                nonce: cfg.nonce,
                ticket_ids: chunk
            }).done(function (response) {
                if (response && response.success && response.data) {
                    ok += (response.data.success || []).length;
                    errors = errors.concat(response.data.errors || []);
                } else {
                    errors.push(messageOf(response, 'Request failed'));
                }
            }).fail(function () {
                errors.push(chunk.length + ' ' + plural(chunk.length, 'certificate', 'certificates') + ': request failed');
            }).always(function () {
                done += chunk.length;
                progress(label + ' ' + done + ' of ' + total + '...', done, total);
                next();
            });
        }
        next();
    }

    function report(ok, errors, verb) {
        var message = ok + ' ' + plural(ok, 'certificate', 'certificates') + ' ' + verb + '.';
        if (errors.length) {
            message += '\n' + errors.length + ' failed:\n- ' + errors.join('\n- ');
        }
        flash(errors.length ? (ok ? 'warning' : 'error') : 'success', message);
    }

    function onBulkRegenerate(e) {
        e.preventDefault();
        if (state.busy) {
            return;
        }
        var ids = selectedIds();
        // Regenerating replaces an existing PDF: rows without one need Generate
        var withPdf = ids.filter(function (id) {
            var row = rowById(id);
            return row && row.certificate_path;
        });
        var skipped = ids.length - withPdf.length;

        if (!withPdf.length) {
            flash('warning', 'None of the selected attendees has a certificate yet. Use Generate, or "Generate & send" for the pending ones.');
            return;
        }
        var msg = 'Regenerate ' + withPdf.length + ' ' + plural(withPdf.length, 'certificate', 'certificates') +
            ' with the current design settings? They are not emailed.';
        if (skipped) {
            msg += '\n\n' + skipped + ' selected ' + plural(skipped, 'attendee has', 'attendees have') + ' no certificate yet and will be skipped.';
        }
        if (!window.confirm(msg)) {
            return;
        }
        clearFlash();
        runBatches(withPdf.slice(), 'gps_bulk_regenerate_certificates', 'Regenerating', function (ok, errors) {
            report(ok, errors, 'regenerated');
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
        var msg = 'Generate (where missing) and email the certificate to ' + ids.length + ' ' + plural(ids.length, 'attendee', 'attendees') +
            ' who ' + plural(ids.length, 'has', 'have') + ' not been sent one yet?\n\nGenerating a certificate awards its CE credits.';
        if (!window.confirm(msg)) {
            return;
        }
        clearFlash();
        runBatches(ids.slice(), 'gps_bulk_send_certificates', 'Sending', function (ok, errors) {
            report(ok, errors, 'sent');
            load();
        });
    }

    // ------------------------------------------------------------------
    // Start
    // ------------------------------------------------------------------

    $(function () {
        $root = $('#gps-certificates-page');
        if (!$root.length) {
            return;
        }
        $table = $('#attendees-table');
        $tbody = $table.find('tbody');
        $selectAll = $('#select-all-attendees');
        $selected = $root.find('[data-gps-cl-selected]');
        $regen = $('#bulk-regenerate-certificates');
        $pending = $('#gps-cl-send-pending');
        $flash = $root.find('.gps-cl-flash');
        $progress = $root.find('[data-gps-cl-progress]');

        $('#event-selector').on('change', function () {
            state.eventId = String($(this).val() || '');
            state.rows = [];
            clearFlash();
            load();
        });

        $selectAll.on('change', function () {
            $tbody.find('.attendee-checkbox').prop('checked', this.checked);
            updateBulk();
        });
        $tbody.on('change', '.attendee-checkbox', updateBulk);
        $tbody.on('click', 'button.gps-cl-action', onRowAction);
        $regen.on('click', onBulkRegenerate);
        $pending.on('click', onSendPending);

        // A course already chosen (back button, or opened from an edition)
        var initial = $('#event-selector').val();
        if (initial) {
            $('#event-selector').trigger('change');
        } else {
            render();
        }
    });

})(jQuery);
