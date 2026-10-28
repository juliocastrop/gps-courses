/**
 * GPS Courses › Settings › GoHighLevel.
 * Everything works without this script; it refills the stage lists when
 * another pipeline is chosen and adds the Copy button of the webhook address.
 */
(function () {
    'use strict';

    var cfg  = window.gpsGhlAdmin || {};
    var i18n = cfg.i18n || {};

    // Pipeline → its stages in every "Opportunity moves to" list
    var pipe = document.querySelector('[data-gps-ghl-pipeline]');
    if (pipe) {
        var pipelines = [];
        try {
            pipelines = JSON.parse(pipe.getAttribute('data-pipelines') || '[]');
        } catch (e) {
            pipelines = [];
        }
        pipe.addEventListener('change', function () {
            var stages = [];
            pipelines.forEach(function (p) {
                if (p.id === pipe.value) {
                    stages = p.stages || [];
                }
            });
            Array.prototype.forEach.call(document.querySelectorAll('[data-gps-ghl-stage]'), function (sel) {
                while (sel.options.length > 1) { // keeps "Do not move"
                    sel.remove(1);
                }
                stages.forEach(function (s) {
                    var o = document.createElement('option');
                    o.value = s.id;
                    o.textContent = s.name;
                    sel.appendChild(o);
                });
                sel.value = '';
            });
        });
    }

    // Copy the webhook address
    var btn = document.querySelector('[data-gps-ghl-copy]');
    var src = document.querySelector('[data-gps-ghl-copy-src]');
    var out = document.querySelector('[data-gps-ghl-copy-status]');
    if (btn && src) {
        btn.addEventListener('click', function () {
            var done = function (ok) {
                if (out) {
                    out.textContent = ok ? (i18n.copied || 'Copied') : (i18n.copyFail || '');
                }
                if (!ok) {
                    src.focus();
                    src.select();
                }
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(src.value).then(function () { done(true); }, function () { done(false); });
            } else {
                src.select();
                var ok = false;
                try {
                    ok = document.execCommand('copy');
                } catch (e) {
                    ok = false;
                }
                done(ok);
            }
        });
    }
}());
