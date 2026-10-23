/**
 * GPS Courses › Certificates › Design (admin.php?page=gps-certificate-settings).
 *
 * Course / Monthly seminar switch, live HTML preview, PDF preview, media pickers,
 * color pickers, "Use GPS brand colors" and the unsaved-changes save bar.
 * Each certificate type keeps its own form and option (gps_certificate_settings /
 * gps_seminar_certificate_settings); nothing is saved until "Save changes".
 */
jQuery(function ($) {
    'use strict';

    var $root = $('#gps-settings.gps-cd');
    if (!$root.length) {
        return;
    }

    var cfg = window.gpsCertDesign || {};
    var t = cfg.i18n || {};
    var nonces = cfg.nonces || {};
    var activeTab = cfg.activeTab === 'seminar' ? 'seminar' : 'course';
    var snapshots = {};
    var submitting = false;

    // Brand: navy, white, dates blue, gold
    var BRAND = {
        header_bg_color: '#13254D',
        header_text_color: '#FFFFFF',
        primary_color: '#13254D',
        secondary_color: '#B08D4F',
        date_color: '#0B52AC',
        code_bg_color: '#B08D4F'
    };

    // Design size of the HTML preview (scaled to fit its column)
    var STAGE_WIDTH = 1000;

    function prefixOf(type) {
        return type === 'seminar' ? 'gps_seminar_certificate_settings' : 'gps_certificate_settings';
    }

    function $panelOf(type) {
        return $root.find('[data-tab-content="' + type + '"]');
    }

    function $formOf(type) {
        return $panelOf(type).find('form');
    }

    function $fieldsOf(type) {
        return $formOf(type).find('[name^="' + prefixOf(type) + '["]');
    }

    function typeOf(el) {
        return $(el).closest('[data-tab-content]').data('tab-content');
    }

    // ------------------------------------------------------------------
    // Settings → preview (same keys the PDF preview endpoints expect)
    // ------------------------------------------------------------------

    function collectSettings(certificateType) {
        var settings = {};
        var settingsPrefix = prefixOf(certificateType);

        $formOf(certificateType).find('[name^="' + settingsPrefix + '"]').each(function () {
            var name = $(this).attr('name');
            if (name) {
                var key = name.replace(settingsPrefix + '[', '').replace(']', '');
                if ($(this).attr('type') === 'checkbox') {
                    settings[key] = $(this).is(':checked');
                } else {
                    settings[key] = $(this).val();
                }
            }
        });

        return settings;
    }

    function renderLivePreview(certificateType) {
        var settings = collectSettings(certificateType);
        var previewId = certificateType === 'seminar' ? '#seminar-certificate-preview' : '#course-certificate-preview';
        var $preview = $(previewId);

        // Get colors
        var headerBg = settings.header_bg_color || '#193463';
        var headerText = settings.header_text_color || '#FFFFFF';
        var primaryColor = settings.primary_color || '#193463';
        var secondaryColor = settings.secondary_color || '#BC9D67';
        var dateColor = settings.date_color || '#3498db';
        var codeBg = settings.code_bg_color || '#BC9D67';

        var html = '<div style="width: 100%; height: 100%; padding: 15px; font-family: Helvetica, Arial, sans-serif; position: relative; box-sizing: border-box;">';

        // Inner container
        html += '<div style="border: 2px solid #c8c8c8; border-radius: 8px; width: 100%; height: 100%; position: relative; padding: 15px; box-sizing: border-box;">';

        // Header section
        html += '<div style="background: ' + headerBg + '; color: ' + headerText + '; padding: 18px; text-align: center; border-radius: 4px; margin-bottom: 15px;">';
        if (settings.logo) {
            html += '<img src="' + settings.logo + '" style="max-height: 50px; max-width: 250px;" alt="" />';
        } else {
            html += '<div style="font-size: 24px; font-weight: bold;">' + (settings.header_title || 'GPS DENTAL') + '</div>';
            html += '<div style="font-size: 16px; color: ' + headerText + '; margin-top: 3px;">' + (settings.header_subtitle || 'TRAINING') + '</div>';
        }
        html += '</div>';

        // Main title
        html += '<div style="text-align: center; margin: 12px 0 8px 0;">';
        html += '<div style="font-size: 32px; font-weight: bold; color: ' + primaryColor + '; letter-spacing: 2px;">' + (settings.main_title || 'CERTIFICATE') + '</div>';
        html += '<div style="font-size: 14px; color: ' + primaryColor + '; margin-top: 3px; letter-spacing: 1px;">' + (settings.main_subtitle || 'OF COMPLETION') + '</div>';
        html += '</div>';

        // Description
        html += '<div style="text-align: center; margin: 8px 30px; font-size: 10px; line-height: 1.4; color: #555;">';
        html += (settings.description_text || 'This letter certifies completion of the course.');
        html += '</div>';

        // Participant name
        html += '<div style="text-align: center; margin: 10px 0 4px 0; font-size: 24px; font-weight: bold; color: ' + primaryColor + ';">John Doe Sample</div>';

        // Program provider
        if (settings.program_provider) {
            html += '<div style="text-align: center; margin: 4px 0; font-size: 10px; font-weight: bold; color: #444;">';
            html += settings.program_provider;
            html += '</div>';
        }

        if (certificateType === 'seminar') {
            // Same slots as the course certificate: period, program, sessions and CE
            html += '<div style="text-align: center; margin: 8px 0; font-size: 12px; color: ' + dateColor + ';">January \u2013 June ' + new Date().getFullYear() + '</div>';
            html += '<div style="text-align: center; margin: 8px 0; font-size: 10px; color: #999;">Program</div>';
            html += '<div style="text-align: center; margin: 3px 0; font-size: 16px; font-weight: bold; color: ' + primaryColor + ';">GPS Monthly Seminars ' + new Date().getFullYear() + '</div>';
            html += '<div style="text-align: center; margin: 8px 0; font-size: 12px; font-weight: bold; color: ' + secondaryColor + ';">5 sessions attended \u00b7 10 CE Credit Hours</div>';
        } else {
            // Event date
            html += '<div style="text-align: center; margin: 8px 0; font-size: 12px; color: ' + dateColor + ';">March 6-7, 2026</div>';

            // Course Title label and value
            html += '<div style="text-align: center; margin: 8px 0; font-size: 10px; color: #999;">' + (settings.course_title_label || 'Course Title') + '</div>';
            html += '<div style="text-align: center; margin: 3px 0; font-size: 16px; font-weight: bold; color: ' + primaryColor + ';">Sample Course Title - Advanced Dental Implants</div>';

            // CE Credits
            html += '<div style="text-align: center; margin: 8px 0; font-size: 12px; font-weight: bold; color: ' + secondaryColor + ';">7 CE Credit Hours</div>';
        }

        // Certificate code
        html += '<div style="text-align: center; margin: 10px 0;">';
        html += '<div style="background: ' + codeBg + '; color: white; padding: 5px 16px; display: inline-block; border-radius: 4px; font-size: 10px; font-weight: bold;">';
        html += (settings.code_label || 'CODE') + ' #PREVIEW-' + previewCode(certificateType);
        html += '</div>';
        html += '</div>';

        // Signature section
        if (settings.signature_image) {
            html += '<div style="text-align: center; margin: 12px 0 6px 0;">';
            html += '<img src="' + settings.signature_image + '" style="max-height: 40px; max-width: 160px;" alt="" />';
            html += '</div>';
        } else {
            html += '<div style="text-align: center; margin: 12px 0 6px 0; font-size: 30px; color: #bbb;">&#10003;</div>';
        }

        // Instructor label
        html += '<div style="text-align: center; margin: 4px 0; font-size: 10px; font-weight: bold; color: ' + primaryColor + ';">';
        html += (settings.instructor_label || 'Instructor Name:') + ' Carlos Castro DDS, FACP';
        html += '</div>';

        // Course method
        if (certificateType !== 'seminar') {
            html += '<div style="text-align: center; margin: 3px 0; font-size: 10px; font-weight: bold; color: ' + primaryColor + ';">';
            html += (settings.course_method_label || 'Course Method:') + ' ' + (settings.course_method_default || 'In Person');
            html += '</div>';

            // Location
            html += '<div style="text-align: center; margin: 3px 0; font-size: 10px; color: #555;">';
            html += (settings.location_label || 'Course Location:') + ' GPS Dental Training Center';
            html += '</div>';
        }

        // QR Code placeholder (bottom right or left). A bi-annual seminar
        // certificate has no code the validation page knows, so no QR.
        if (certificateType !== 'seminar' && (settings.enable_qr_code == '1' || settings.enable_qr_code === true)) {
            var qrPosition = settings.qr_code_position === 'bottom-left' ? 'left: 25px;' : 'right: 25px;';
            html += '<div style="position: absolute; bottom: 25px; ' + qrPosition + ' width: 70px; height: 70px; background: #fff; border: 2px solid #ddd; display: flex; align-items: center; justify-content: center; font-size: 10px; color: #999; text-align: center; padding: 5px; box-sizing: border-box;">QR Code</div>';
        }

        // PACE section at bottom
        if (settings.show_pace == '1' || settings.show_pace === true) {
            var qrShown = certificateType !== 'seminar' && (settings.enable_qr_code == '1' || settings.enable_qr_code === true);
            var qrLeft = qrShown && settings.qr_code_position === 'bottom-left';
            html += '<div style="position: absolute; bottom: 25px; left: ' + (qrLeft ? '110px' : '25px') + '; right: ' + (qrShown && !qrLeft ? '110px' : '25px') + '; background: #f0f5fa; padding: 12px 15px; border-radius: 5px; font-size: 10px; line-height: 1.5; color: #444;">';
            html += (settings.pace_text || 'GPS Dental Training LLC.<br>Nationally Approved PACE Program Provider for FAGD/MAGD credit.').replace(/\n/g, '<br>');
            html += '</div>';
        }

        html += '</div></div>';

        $preview.html(html);

        // The logo tile sits on the header color, like on the certificate
        $panelOf(certificateType).find('.gps-cd-image__box.is-on-header').css('background-color', headerBg);
    }

    // A stable sample code per type (a new random one on every keystroke flickered)
    var codes = {};
    function previewCode(type) {
        if (!codes[type]) {
            codes[type] = Math.random().toString(36).substr(2, 6).toUpperCase();
        }
        return codes[type];
    }

    // Scale the 1000px-wide preview to its column
    function fitPreview(type) {
        var $stage = $panelOf(type).find('.gps-cd-stage');
        var width = $stage.innerWidth();
        if (!width) {
            return;
        }
        $stage.children('.certificate-preview').css('transform', 'scale(' + (width / STAGE_WIDTH) + ')');
    }

    // ------------------------------------------------------------------
    // Unsaved changes
    // ------------------------------------------------------------------

    function readValues(type) {
        var values = [];
        $fieldsOf(type).each(function () {
            values.push(this.type === 'checkbox' ? (this.checked ? '1' : '') : String($(this).val()).toLowerCase());
        });
        return values.join('\u0001');
    }

    function takeSnapshot(type) {
        var items = [];
        $fieldsOf(type).each(function () {
            items.push({ el: this, value: $(this).val(), checked: this.checked });
        });
        snapshots[type] = { items: items, serial: readValues(type) };
    }

    function isDirty(type) {
        return !!snapshots[type] && readValues(type) !== snapshots[type].serial;
    }

    function updateDirty(type) {
        var dirty = isDirty(type);
        var $bar = $panelOf(type).find('[data-gps-cd-savebar]');
        $bar.toggleClass('is-dirty', dirty);
        $bar.find('[data-gps-cd-status]').text(dirty ? (t.dirty || 'Unsaved changes') : (t.clean || 'No unsaved changes'));
        $bar.find('[data-gps-cd-discard]').prop('disabled', !dirty);
    }

    function refresh(type) {
        if (!type) {
            return;
        }
        renderLivePreview(type);
        updateDirty(type);
    }

    // ------------------------------------------------------------------
    // Color pickers
    // ------------------------------------------------------------------

    function syncSwatch(input) {
        var $input = $(input);
        var hex = String($input.val() || '').toUpperCase();
        $input.closest('.wp-picker-container').find('.wp-color-result-text').text(hex || '—');
    }

    function initPickers(type) {
        $panelOf(type).find('.gps-color-picker').each(function () {
            var input = this;
            var $input = $(input);
            if ($input.data('gpsCdPicker')) {
                return;
            }
            $input.wpColorPicker({
                change: function () {
                    // Iris updates the input right after this callback
                    setTimeout(function () {
                        syncSwatch(input);
                        refresh(type);
                    }, 0);
                },
                clear: function () {
                    setTimeout(function () {
                        syncSwatch(input);
                        refresh(type);
                    }, 0);
                }
            });
            $input.data('gpsCdPicker', true);

            // The toggle button reads "<label> <hex>"
            var $button = $input.closest('.wp-picker-container').find('.wp-color-result');
            var $text = $button.find('.wp-color-result-text');
            var textId = input.id + '-hex';
            $text.attr('id', textId);
            $button.attr('aria-labelledby', input.id + '-label ' + textId);
            syncSwatch(input);
        });
    }

    function setColor(input, hex) {
        var $input = $(input);
        if ($input.data('gpsCdPicker')) {
            $input.wpColorPicker('color', hex);
        } else {
            $input.val(hex);
        }
        syncSwatch(input);
    }

    // ------------------------------------------------------------------
    // Images (media library)
    // ------------------------------------------------------------------

    function showImage($tile, url) {
        $tile.find('.gps-logo-input').val(url);
        $tile.find('.gps-logo-preview').attr('src', url || '').prop('hidden', !url);
        $tile.find('.gps-cd-image__empty').prop('hidden', !!url);
        $tile.find('.gps-remove-button').prop('hidden', !url);
        $tile.find('.gps-upload-button').text(url ? (t.change || 'Change') : (t.choose || 'Choose image'));
    }

    $root.on('click', '.gps-upload-button', function (e) {
        e.preventDefault();
        var $tile = $(this).closest('[data-gps-cd-image]');
        var type = typeOf(this);
        if (!window.wp || !wp.media) {
            return;
        }
        var uploader = wp.media({
            title: t.selectImage || 'Select image',
            button: { text: t.useImage || 'Use this image' },
            multiple: false
        }).on('select', function () {
            var attachment = uploader.state().get('selection').first().toJSON();
            showImage($tile, attachment.url);
            refresh(type);
        }).open();
    });

    $root.on('click', '.gps-remove-button', function (e) {
        e.preventDefault();
        var $tile = $(this).closest('[data-gps-cd-image]');
        showImage($tile, '');
        $tile.find('.gps-upload-button').trigger('focus');
        refresh(typeOf(this));
    });

    // ------------------------------------------------------------------
    // Certificate type switch (tabs)
    // ------------------------------------------------------------------

    function withTab(url, type) {
        url = String(url || '').replace(/([?&])tab=[^&#]*(&?)/, function (m, sep, amp) {
            return amp ? sep : '';
        });
        if (type === 'course') {
            return url;
        }
        var hash = '';
        var i = url.indexOf('#');
        if (i > -1) {
            hash = url.slice(i);
            url = url.slice(0, i);
        }
        return url + (url.indexOf('?') > -1 ? '&' : '?') + 'tab=' + type + hash;
    }

    function selectTab(type, focus) {
        activeTab = type;
        $root.find('.gps-cert-tab').each(function () {
            var on = $(this).data('tab') === type;
            $(this).toggleClass('is-active', on).attr({ 'aria-selected': on ? 'true' : 'false', tabindex: on ? '0' : '-1' });
            if (on && focus) {
                this.focus();
            }
        });
        $root.find('.gps-cert-tab-content').each(function () {
            $(this).prop('hidden', $(this).data('tab-content') !== type);
        });

        initPickers(type);
        renderLivePreview(type);
        fitPreview(type);

        // Saving returns to this certificate type
        $formOf(type).find('input[name="_wp_http_referer"]').val(function (i, v) {
            return withTab(v, type);
        });
        if (window.history && history.replaceState) {
            history.replaceState(null, '', withTab(window.location.href, type));
        }
    }

    $root.on('click', '.gps-cert-tab', function (e) {
        e.preventDefault();
        selectTab($(this).data('tab'), false);
    });

    $root.on('keydown', '.gps-cert-tab', function (e) {
        var $tabs = $root.find('.gps-cert-tab');
        var i = $tabs.index(this);
        var next = -1;
        if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
            next = (i + 1) % $tabs.length;
        } else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
            next = (i - 1 + $tabs.length) % $tabs.length;
        } else if (e.key === 'Home') {
            next = 0;
        } else if (e.key === 'End') {
            next = $tabs.length - 1;
        }
        if (next > -1) {
            e.preventDefault();
            selectTab($tabs.eq(next).data('tab'), true);
        }
    });

    // ------------------------------------------------------------------
    // Field changes → preview + save bar
    // ------------------------------------------------------------------

    $root.on('input change', 'input, textarea, select', function () {
        refresh(typeOf(this));
    });

    // Use GPS brand colors (fills the inputs only; Save applies them)
    $root.on('click', '[data-gps-cd-brand]', function () {
        var type = typeOf(this);
        var prefix = prefixOf(type);
        initPickers(type);
        $.each(BRAND, function (key, hex) {
            var $input = $formOf(type).find('[name="' + prefix + '[' + key + ']"]');
            if ($input.length) {
                setColor($input[0], hex);
            }
        });
        // After Iris has reported the new values (asynchronously)
        setTimeout(function () {
            refresh(type);
            if (isDirty(type)) {
                $panelOf(type).find('[data-gps-cd-status]').text(t.brandApplied || 'GPS brand colors filled in. Save to apply them.');
            }
        }, 0);
    });

    // Discard: back to the values the page loaded with
    $root.on('click', '[data-gps-cd-discard]', function () {
        var type = typeOf(this);
        var snap = snapshots[type];
        if (!snap) {
            return;
        }
        $.each(snap.items, function (i, item) {
            var $el = $(item.el);
            if (item.el.type === 'checkbox') {
                item.el.checked = item.checked;
            } else if ($el.hasClass('gps-color-picker')) {
                setColor(item.el, item.value);
            } else if ($el.hasClass('gps-logo-input')) {
                showImage($el.closest('[data-gps-cd-image]'), item.value);
            } else {
                $el.val(item.value);
            }
        });
        // Iris reports its change asynchronously
        setTimeout(function () {
            refresh(type);
            $panelOf(type).find('[data-gps-cd-status]').text(t.discarded || 'Changes discarded.');
            $formOf(type).find('button[type="submit"]').trigger('focus');
        }, 0);
    });

    $root.on('submit', 'form', function () {
        submitting = true;
    });

    // A field the browser rejects inside the closed "Text sizes" panel would
    // block Save silently: open the panel so its message is visible
    if ($root[0]) {
        $root[0].addEventListener('invalid', function (e) {
            var details = e.target && e.target.closest ? e.target.closest('details') : null;
            if (details && !details.open) {
                details.open = true;
            }
        }, true);
    }

    $(window).on('beforeunload', function (e) {
        if (submitting) {
            return undefined;
        }
        if (isDirty('course') || isDirty('seminar')) {
            e.preventDefault();
            e.returnValue = '';
            return '';
        }
        return undefined;
    });

    // ------------------------------------------------------------------
    // PDF preview (same endpoints and payload as before)
    // ------------------------------------------------------------------

    $root.on('click', '.gps-cd-pdf', function () {
        var $button = $(this);
        var $label = $button.find('.gps-cd-pdf__label');
        var original = $label.text();
        var certificateType = $button.data('type') === 'seminar' ? 'seminar' : 'course';

        $button.prop('disabled', true).attr('aria-busy', 'true');
        $label.text(t.generating || 'Generating PDF...');

        var settings = collectSettings(certificateType);
        var ajaxAction = certificateType === 'seminar' ? 'gps_preview_seminar_certificate' : 'gps_preview_certificate';

        function done() {
            $button.prop('disabled', false).removeAttr('aria-busy');
            $label.text(original);
        }

        $.ajax({
            url: window.ajaxurl,
            type: 'POST',
            data: {
                action: ajaxAction,
                settings: settings,
                nonce: nonces[certificateType]
            },
            xhrFields: {
                responseType: 'blob'
            },
            success: function (blob) {
                var url = window.URL.createObjectURL(blob);
                window.open(url, '_blank');
                done();
            },
            error: function () {
                window.alert(t.pdfError || 'Error generating PDF. Please try again.');
                done();
            }
        });
    });

    // ------------------------------------------------------------------
    // Start
    // ------------------------------------------------------------------

    takeSnapshot('course');
    takeSnapshot('seminar');
    selectTab(activeTab, false);
    updateDirty('course');
    updateDirty('seminar');

    if (window.ResizeObserver) {
        var ro = new ResizeObserver(function () {
            fitPreview(activeTab);
        });
        $root.find('.gps-cd-stage').each(function () {
            ro.observe(this);
        });
    } else {
        $(window).on('resize', function () {
            fitPreview(activeTab);
        });
    }
});
