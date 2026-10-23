/**
 * GPS Courses - Check-in kit
 *
 * Shared by the course scanner (admin-attendance.js) and the seminar
 * sessions check-in (admin-seminar-checkin.js): method tabs, the camera
 * (html5-qrcode), the "Sound on scan" beep, the result card and small
 * formatting helpers. No AJAX here: each screen keeps its own requests.
 */
(function (window, $) {
    'use strict';

    var L = (window.gpsCheckinKit && window.gpsCheckinKit.i18n) || {};
    var SOUND_KEY = 'gpsCheckinSound';
    var TABLET = '(max-width: 1024px)';

    function t(key, fallback) { return L[key] || fallback; }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function sprintf(str) {
        var args = Array.prototype.slice.call(arguments, 1), i = 0;
        return String(str).replace(/%(\d+\$)?[sd]/g, function (m, pos) {
            var v = pos ? args[parseInt(pos, 10) - 1] : args[i++];
            return v == null ? '' : v;
        });
    }

    function isTablet() {
        return !!(window.matchMedia && window.matchMedia(TABLET).matches);
    }

    /** "2026-10-22 09:14:05" (site time) -> Date, or null */
    function parseMysql(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/.exec(String(s || ''));
        if (!m) { return null; }
        return new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0));
    }

    /** "9:14 AM" from a MySQL datetime (no timezone shift: it is already site time) */
    function timeOf(s) {
        var d = parseMysql(s);
        if (!d) { return s ? String(s) : ''; }
        var h = d.getHours(), mm = ('0' + d.getMinutes()).slice(-2);
        return (h % 12 || 12) + ':' + mm + ' ' + (h < 12 ? 'AM' : 'PM');
    }

    function firstName(name) {
        var n = String(name || '').trim();
        if (!n) { return ''; }
        var parts = n.split(/\s+/);
        // "Dr. Ana Ruiz" -> "Dr. Ruiz" reads oddly; keep a title with the last name
        if (/^(dr|dra|mr|mrs|ms|prof)\.?$/i.test(parts[0]) && parts.length > 1) {
            return parts[0] + ' ' + parts[parts.length - 1];
        }
        return parts[0];
    }

    /* ------------------------------------------------------------
     * Tabs (WAI-ARIA tablist: click, arrows, Home/End)
     * ------------------------------------------------------------ */
    function tabs($list, onChange) {
        var $tabs = $list.find('[role="tab"]');

        function select($tab, focus) {
            $tabs.each(function () {
                var on = this === $tab[0];
                $(this).attr({ 'aria-selected': on ? 'true' : 'false', tabindex: on ? null : '-1' }).toggleClass('is-active', on);
                var panel = document.getElementById($(this).attr('aria-controls'));
                if (panel) { panel.hidden = !on; }
            });
            if (focus) { $tab.trigger('focus'); }
            if (onChange) { onChange($tab.data('mode'), $tab); }
        }

        $tabs.on('click', function (e) {
            e.preventDefault();
            select($(this), false);
        });
        $tabs.on('keydown', function (e) {
            var i = $tabs.index(this), n = $tabs.length, j = null;
            if (e.key === 'ArrowRight' || e.key === 'ArrowDown') { j = (i + 1) % n; }
            else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') { j = (i - 1 + n) % n; }
            else if (e.key === 'Home') { j = 0; }
            else if (e.key === 'End') { j = n - 1; }
            if (j !== null) {
                e.preventDefault();
                select($tabs.eq(j), true);
            }
        });
        return {
            select: function (mode) {
                var $tab = $tabs.filter('[data-mode="' + mode + '"]');
                if ($tab.length) { select($tab, false); }
            },
            current: function () { return $tabs.filter('[aria-selected="true"]').data('mode'); }
        };
    }

    /* ------------------------------------------------------------
     * Sound on scan (setting kept in localStorage)
     * ------------------------------------------------------------ */
    var audioCtx = null;

    var Sound = {
        isOn: function () {
            try { return window.localStorage.getItem(SOUND_KEY) !== '0'; } catch (e) { return true; }
        },
        set: function (on) {
            try { window.localStorage.setItem(SOUND_KEY, on ? '1' : '0'); } catch (e) { /* private mode */ }
        },
        bind: function ($checkbox) {
            $checkbox.prop('checked', Sound.isOn()).on('change', function () {
                Sound.set(this.checked);
                if (this.checked) { Sound.unlock(); Sound.beep('ok'); }
            });
        },
        /** Create / resume the AudioContext inside a user gesture (autoplay rules). */
        unlock: function () {
            try {
                var Ctx = window.AudioContext || window.webkitAudioContext;
                if (!Ctx) { return; }
                if (!audioCtx) { audioCtx = new Ctx(); }
                if (audioCtx.state === 'suspended' && audioCtx.resume) { audioCtx.resume(); }
            } catch (e) { /* no audio */ }
        },
        /** ok: one short high beep; warn: two mid beeps; bad: one low buzz */
        beep: function (type) {
            if (!Sound.isOn()) { return; }
            Sound.unlock();
            if (!audioCtx) { return; }
            var plan = type === 'bad' ? [[220, 0, 0.28]] : (type === 'warn' ? [[520, 0, 0.09], [520, 0.14, 0.09]] : [[880, 0, 0.12]]);
            try {
                var now = audioCtx.currentTime;
                plan.forEach(function (p) {
                    var osc = audioCtx.createOscillator(), gain = audioCtx.createGain();
                    osc.type = type === 'bad' ? 'square' : 'sine';
                    osc.frequency.value = p[0];
                    gain.gain.setValueAtTime(0.0001, now + p[1]);
                    gain.gain.exponentialRampToValueAtTime(type === 'bad' ? 0.12 : 0.25, now + p[1] + 0.01);
                    gain.gain.exponentialRampToValueAtTime(0.0001, now + p[1] + p[2]);
                    osc.connect(gain);
                    gain.connect(audioCtx.destination);
                    osc.start(now + p[1]);
                    osc.stop(now + p[1] + p[2] + 0.02);
                });
            } catch (e) { /* ignore */ }
        }
    };

    /* ------------------------------------------------------------
     * Camera (html5-qrcode)
     * ------------------------------------------------------------ */

    /**
     * opts: readerId, $box (.gps-ci-camera), $start, $stop, $switch, $status, onDecode(text)
     */
    function Camera(opts) {
        this.o = opts;
        this.qr = null;
        this.active = false;
        this.busy = false;
        this.cameras = [];
        this.camIndex = -1;
        this.lastText = '';
        this.lastAt = 0;
        this.paused = false;
        var self = this;
        opts.$start.on('click', function (e) { e.preventDefault(); Sound.unlock(); self.start(); });
        opts.$stop.on('click', function (e) { e.preventDefault(); self.stop(); });
        if (opts.$switch) { opts.$switch.on('click', function (e) { e.preventDefault(); self.next(); }); }
    }

    Camera.prototype.status = function (msg, type) {
        if (!this.o.$status) { return; }
        this.o.$status.text(msg || '').attr('data-type', type || '');
    };

    Camera.prototype.state = function (s) {
        this.o.$box.attr('data-state', s);
    };

    Camera.prototype.source = function () {
        if (this.camIndex >= 0 && this.cameras[this.camIndex]) {
            return this.cameras[this.camIndex].id;
        }
        return { facingMode: 'environment' };
    };

    Camera.prototype.start = function () {
        var self = this, o = this.o;
        if (this.active || this.busy) { return; }
        if (o.canStart && !o.canStart()) { return; }
        if (typeof window.Html5Qrcode === 'undefined') {
            this.status(t('camera_nolib', 'The scanner library did not load.'), 'error');
            return;
        }
        this.busy = true;
        o.$start.prop('disabled', true).text(t('starting', 'Starting…'));
        this.state('starting');
        if (!this.qr) { this.qr = new window.Html5Qrcode(o.readerId); }

        this.qr.start(
            this.source(),
            { fps: 10, disableFlip: false },
            function (text) { self.decoded(text); },
            function () { /* no QR in this frame */ }
        ).then(function () {
            self.busy = false;
            self.active = true;
            self.paused = false;
            self.state('on');
            o.$start.prop('hidden', true).prop('disabled', false).text(o.startLabel);
            o.$stop.prop('hidden', false);
            self.status(t('scanner_started', 'Camera on.'), 'info');
            self.listCameras();
        }).catch(function (err) {
            self.busy = false;
            var s = String(err || ''), msg = t('camera_error', 'Camera access error');
            if (/NotAllowedError|Permission/i.test(s)) { msg = t('camera_denied', msg); }
            else if (/NotFoundError|no camera|Requested device not found/i.test(s)) { msg = t('camera_missing', msg); }
            else if (/NotReadableError|in use/i.test(s)) { msg = t('camera_busy', msg); }
            else if (s) { msg += ': ' + s; }
            self.status(msg, 'error');
            self.state('off');
            o.$start.prop('disabled', false).prop('hidden', false).text(o.startLabel);
        });
    };

    Camera.prototype.stop = function () {
        var self = this, o = this.o;
        if (!this.qr || !this.active) { return Promise.resolve(); }
        return this.qr.stop().then(function () {
            self.active = false;
            self.paused = false;
            self.state('off');
            o.$stop.prop('hidden', true);
            if (o.$switch) { o.$switch.prop('hidden', true); }
            o.$start.prop('hidden', false).prop('disabled', false).text(o.startLabel);
            self.status(t('scanner_stopped', 'Camera off.'), 'info');
        }).catch(function () { /* already stopped */ });
    };

    /** Show "Switch camera" only when there is more than one camera. */
    Camera.prototype.listCameras = function () {
        var self = this;
        if (!this.o.$switch || typeof window.Html5Qrcode.getCameras !== 'function') { return; }
        window.Html5Qrcode.getCameras().then(function (list) {
            self.cameras = list || [];
            self.o.$switch.prop('hidden', self.cameras.length < 2);
            if (self.camIndex < 0 && self.cameras.length > 1 && self.qr && self.qr.getRunningTrackSettings) {
                // Which one did facingMode pick?
                try {
                    var id = self.qr.getRunningTrackSettings().deviceId;
                    self.cameras.forEach(function (c, i) { if (c.id === id) { self.camIndex = i; } });
                } catch (e) { /* not supported */ }
            }
        }).catch(function () { self.o.$switch.prop('hidden', true); });
    };

    Camera.prototype.next = function () {
        var self = this;
        if (this.cameras.length < 2 || this.busy) { return; }
        this.camIndex = (this.camIndex + 1) % this.cameras.length;
        this.stop().then(function () {
            self.start();
            self.status(sprintf(t('camera_n', 'Camera %1$d of %2$d'), self.camIndex + 1, self.cameras.length), 'info');
        });
    };

    Camera.prototype.decoded = function (text) {
        var now = Date.now();
        if (this.paused) { return; }
        // The same QR held in front of the camera: once every 5 seconds
        if (text === this.lastText && now - this.lastAt < 5000) { return; }
        this.lastText = text;
        this.lastAt = now;
        this.pause();
        this.o.onDecode(text);
    };

    Camera.prototype.pause = function () {
        if (this.qr && this.active && !this.paused) {
            try { this.qr.pause(); this.paused = true; } catch (e) { /* not scanning */ }
        }
    };

    Camera.prototype.resume = function (delay) {
        var self = this;
        window.setTimeout(function () {
            if (self.qr && self.active && self.paused) {
                try { self.qr.resume(); } catch (e) { /* not paused */ }
                self.paused = false;
            }
        }, delay || 0);
    };

    /* ------------------------------------------------------------
     * Result card
     * ------------------------------------------------------------ */

    var ICONS = {
        ok: '<svg viewBox="0 0 34 34" aria-hidden="true" focusable="false"><circle cx="17" cy="17" r="16" class="gps-ci-ico__bg"/><path d="M10 17.5l5 5 9-10" class="gps-ci-ico__fg"/></svg>',
        warn: '<svg viewBox="0 0 34 34" aria-hidden="true" focusable="false"><circle cx="17" cy="17" r="16" class="gps-ci-ico__bg"/><path d="M17 9v10M17 24v.5" class="gps-ci-ico__fg"/></svg>',
        bad: '<svg viewBox="0 0 34 34" aria-hidden="true" focusable="false"><circle cx="17" cy="17" r="16" class="gps-ci-ico__bg"/><path d="M11.5 11.5l11 11M22.5 11.5l-11 11" class="gps-ci-ico__fg"/></svg>',
        busy: '<span class="gps-ci-spin" aria-hidden="true"></span>'
    };

    /**
     * card.show({type, title, titleLarge, sub, subLarge, action: {label, onClick}})
     * On a tablet a green card clears itself after 3 seconds (paused while
     * the pointer or focus is on it).
     */
    function ResultCard($slot) {
        this.$slot = $slot;
        this.timer = null;
        this.hold = false;
        var self = this;
        $slot.on('pointerenter focusin', function () { self.hold = true; });
        $slot.on('pointerleave focusout', function () {
            self.hold = false;
            if (self.pending) { self.arm(1500); }
        });
    }

    ResultCard.prototype.arm = function (ms) {
        var self = this;
        window.clearTimeout(this.timer);
        this.pending = true;
        this.timer = window.setTimeout(function () {
            if (self.hold) { return; }
            self.pending = false;
            self.clear();
        }, ms);
    };

    ResultCard.prototype.clear = function () {
        window.clearTimeout(this.timer);
        this.pending = false;
        this.$slot.empty();
    };

    ResultCard.prototype.show = function (c) {
        window.clearTimeout(this.timer);
        this.pending = false;
        var type = c.type || 'ok';
        var html = '<div class="gps-ci-result is-' + type + '"' + (type === 'bad' ? ' role="alert"' : '') + '>';
        html += '<span class="gps-ci-result__icon">' + ICONS[type] + '</span>';
        html += '<span class="gps-ci-result__text">';
        if (c.titleLarge && c.titleLarge !== c.title) {
            html += '<strong class="gps-ci-result__title"><span class="gps-ci-desk">' + esc(c.title) + '</span><span class="gps-ci-tab">' + esc(c.titleLarge) + '</span></strong>';
        } else {
            html += '<strong class="gps-ci-result__title">' + esc(c.title) + '</strong>';
        }
        if (c.sub || c.subLarge) {
            if (c.subLarge && c.subLarge !== c.sub) {
                html += '<span class="gps-ci-result__sub"><span class="gps-ci-desk">' + esc(c.sub) + '</span><span class="gps-ci-tab">' + esc(c.subLarge) + '</span></span>';
            } else {
                html += '<span class="gps-ci-result__sub">' + esc(c.sub) + '</span>';
            }
        }
        html += '</span>';
        if (c.action) {
            html += '<button type="button" class="gps-ci-result__action">' + esc(c.action.label) + '</button>';
        }
        html += '</div>';
        this.$slot.html(html);
        if (c.action && c.action.onClick) {
            this.$slot.find('.gps-ci-result__action').on('click', function (e) {
                e.preventDefault();
                c.action.onClick($(this));
            });
        }
        if (type === 'ok' && isTablet()) {
            this.arm(3000);
        }
    };

    window.GPSCheckinKit = {
        esc: esc,
        sprintf: sprintf,
        isTablet: isTablet,
        parseMysql: parseMysql,
        timeOf: timeOf,
        firstName: firstName,
        tabs: tabs,
        Sound: Sound,
        Camera: Camera,
        ResultCard: ResultCard,
        vibrate: function (ms) {
            if (navigator.vibrate) { try { navigator.vibrate(ms); } catch (e) { /* ignore */ } }
        }
    };
})(window, jQuery);
