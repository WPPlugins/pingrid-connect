(function($) {
    'use strict';

    var Wizard = {
        currentStep: 1,
        totalSteps: 7,
        doneStep: 7,
        logoFrame: null,
        logoId: 0,
        isImporting: false,

        init: function() {
            // The Demo Content step is absent when the importer is not shipped,
            // so the total and the final ("Done") step come from the server.
            this.totalSteps = parseInt(pinpressWizard.totalSteps, 10) || 7;
            this.doneStep = parseInt(pinpressWizard.doneStep, 10) || this.totalSteps;
            this.bindEvents();
            this.updateProgress();
            this.loadCurrentValues();
        },

        loadCurrentValues: function() {
            var self = this;

            // Logo
            if (pinpressWizard.currentLogo > 0) {
                self.logoId = parseInt(pinpressWizard.currentLogo, 10);
                var attachment = wp.media.attachment(self.logoId);
                attachment.fetch().then(function() {
                    var thumbUrl = attachment.get('sizes') && attachment.get('sizes').thumbnail
                        ? attachment.get('sizes').thumbnail.url
                        : attachment.get('url');
                    $('#wizard-logo-preview').html('<img src="' + thumbUrl + '" alt="Logo preview" />');
                    $('[data-action="remove-logo"]').show();
                    $('#wizard-logo-id').val(self.logoId);
                });
            }

            // Accent color
            if (pinpressWizard.currentAccentColor) {
                $('#wizard-accent-color').val(pinpressWizard.currentAccentColor);
                $('#wizard-color-value').text(pinpressWizard.currentAccentColor);
            }

            // Tagline
            if (pinpressWizard.currentTagline) {
                $('#wizard-tagline').val(pinpressWizard.currentTagline);
            }

            // Image search status
            if (pinpressWizard.imageSearchConfigured) {
                $('#wizard-vs-status').show();
                if (pinpressWizard.imageSearchEmail) {
                    $('#wizard-vs-email').text(pinpressWizard.imageSearchEmail);
                }
                $('#wizard-enable-vs').prop('checked', true);
            }

            // Settings
            if (pinpressWizard.currentSettings) {
                var settings = pinpressWizard.currentSettings;

                if (settings.pins_per_page) {
                    $('#wizard-pins-per-page').val(settings.pins_per_page);
                }
                if (settings.default_board_privacy) {
                    $('#wizard-board-privacy').val(settings.default_board_privacy);
                }
                if (settings.enable_comments) {
                    $('#wizard-enable-comments').prop('checked', settings.enable_comments === true || settings.enable_comments === 'true');
                }
                if (settings.enable_likes) {
                    $('#wizard-enable-likes').prop('checked', settings.enable_likes === true || settings.enable_likes === 'true');
                }
                if (settings.enable_saves) {
                    $('#wizard-enable-saves').prop('checked', settings.enable_saves === true || settings.enable_saves === 'true');
                }
                if (settings.moderate_new_pins) {
                    $('#wizard-require-approval').prop('checked', settings.moderate_new_pins === true || settings.moderate_new_pins === 'true');
                }
                if (settings.enable_follows !== undefined) {
                    $('#wizard-enable-follows').prop('checked', settings.enable_follows === true || settings.enable_follows === 'true');
                }
                if (settings.show_pin_titles !== undefined) {
                    $('#wizard-show-pin-titles').prop('checked', settings.show_pin_titles === true || settings.show_pin_titles === 'true');
                }
                if (settings.feed_type) {
                    $('#wizard-feed-type').val(settings.feed_type);
                }
            }
        },

        bindEvents: function() {
            var self = this;

            $(document).on('click', '.pinpress-wizard-btn', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var action = $btn.data('action');

                switch (action) {
                    case 'custom-setup':
                        self.goToStep(2);
                        break;
                    case 'quick-setup':
                        self.goToStep(6);
                        break;
                    case 'next':
                    case 'skip-to-next':
                        self.goToStep(self.currentStep + 1);
                        break;
                    case 'prev':
                        self.goToStep(self.currentStep - 1);
                        break;
                    case 'save-branding':
                        self.saveBranding();
                        break;
                    case 'save-settings':
                        self.saveSettings();
                        break;
                    case 'save-image-search':
                        self.saveImageSearch();
                        break;
                    case 'upload-logo':
                        self.openMediaUploader();
                        break;
                    case 'remove-logo':
                        self.removeLogo();
                        break;
                    case 'import-demo':
                        self.startImport();
                        break;
                    case 'create-pages':
                        self.createPages($btn);
                        break;
                }
            });

            $('#wizard-accent-color').on('input', function() {
                $('#wizard-color-value').text($(this).val());
            });
        },

        goToStep: function(step) {
            if (step < 1 || step > this.totalSteps) {
                return;
            }

            $('.pinpress-wizard-step').hide();
            $('.pinpress-wizard-step[data-step="' + step + '"]').show();

            this.currentStep = step;
            this.updateProgress();

            if (step === this.doneStep) {
                this.completeWizard();
            }

            $('html, body').animate({
                scrollTop: $('.pinpress-wizard-wrapper').offset().top
            }, 400);
        },

        updateProgress: function() {
            var step = this.currentStep;
            var fillWidth = ((step - 1) / (this.totalSteps - 1)) * 100;

            $('.pinpress-wizard-progress-fill').css('width', fillWidth + '%');

            $('.pinpress-wizard-step-indicator').each(function() {
                var $indicator = $(this);
                var indicatorStep = parseInt($indicator.data('step'), 10);

                $indicator.removeClass('active completed');

                if (indicatorStep === step) {
                    $indicator.addClass('active');
                } else if (indicatorStep < step) {
                    $indicator.addClass('completed');
                }
            });
        },

        openMediaUploader: function() {
            var self = this;

            if (self.logoFrame) {
                self.logoFrame.open();
                return;
            }

            self.logoFrame = wp.media({
                title: 'Select Site Logo',
                button: {
                    text: 'Use as Logo'
                },
                multiple: false,
                library: {
                    type: 'image'
                }
            });

            self.logoFrame.on('select', function() {
                var attachment = self.logoFrame.state().get('selection').first().toJSON();
                self.logoId = attachment.id;

                var thumbUrl = attachment.sizes && attachment.sizes.thumbnail
                    ? attachment.sizes.thumbnail.url
                    : attachment.url;

                $('#wizard-logo-preview').html('<img src="' + thumbUrl + '" alt="Logo preview" />');
                $('#wizard-logo-id').val(attachment.id);
                $('[data-action="remove-logo"]').show();
            });

            self.logoFrame.open();
        },

        removeLogo: function() {
            this.logoId = 0;
            $('#wizard-logo-preview').html('<span class="dashicons dashicons-format-image"></span>');
            $('#wizard-logo-id').val('');
            $('[data-action="remove-logo"]').hide();
        },

        saveBranding: function() {
            var self = this;
            var $btn = $('[data-action="save-branding"]');

            $btn.addClass('loading').prop('disabled', true);

            $.post(pinpressWizard.ajaxUrl, {
                action: 'pinpress_wizard_save_branding',
                nonce: pinpressWizard.nonce,
                logo_id: self.logoId,
                accent_color: $('#wizard-accent-color').val(),
                tagline: $('#wizard-tagline').val()
            })
            .always(function() {
                $btn.removeClass('loading').prop('disabled', false);
            })
            .done(function(response) {
                if (response.success) {
                    self.goToStep(4);
                } else {
                    alert(response.data && response.data.message ? response.data.message : 'Failed to save branding settings.');
                }
            })
            .fail(function() {
                alert('An error occurred while saving branding settings. Please try again.');
            });
        },

        saveSettings: function() {
            var self = this;
            var $btn = $('[data-action="save-settings"]');

            $btn.addClass('loading').prop('disabled', true);

            $.post(pinpressWizard.ajaxUrl, {
                action: 'pinpress_wizard_save_settings',
                nonce: pinpressWizard.nonce,
                pins_per_page: $('#wizard-pins-per-page').val(),
                enable_comments: $('#wizard-enable-comments').is(':checked') ? 'true' : 'false',
                enable_likes: $('#wizard-enable-likes').is(':checked') ? 'true' : 'false',
                enable_saves: $('#wizard-enable-saves').is(':checked') ? 'true' : 'false',
                enable_follows: $('#wizard-enable-follows').is(':checked') ? 'true' : 'false',
                show_pin_titles: $('#wizard-show-pin-titles').is(':checked') ? 'true' : 'false',
                feed_type: $('#wizard-feed-type').val(),
                default_board_privacy: $('#wizard-board-privacy').val(),
                moderate_new_pins: $('#wizard-require-approval').is(':checked') ? 'true' : 'false'
            })
            .always(function() {
                $btn.removeClass('loading').prop('disabled', false);
            })
            .done(function(response) {
                if (response.success) {
                    self.goToStep(5);
                } else {
                    alert(response.data && response.data.message ? response.data.message : 'Failed to save settings.');
                }
            })
            .fail(function() {
                alert('An error occurred while saving settings. Please try again.');
            });
        },

        saveImageSearch: function() {
            var self = this;
            var $btn = $('[data-action="save-image-search"]');

            var enableVs = $('#wizard-enable-vs').is(':checked') ? 'true' : 'false';
            var credentialsRaw = $('#wizard-vs-credentials').val().trim();

            // If nothing to save, just proceed.
            if (enableVs === 'false' && !credentialsRaw) {
                self.goToStep(6);
                return;
            }

            $btn.addClass('loading').prop('disabled', true);

            $.post(pinpressWizard.ajaxUrl, {
                action: 'pinpress_wizard_save_image_search',
                nonce: pinpressWizard.nonce,
                enable_visual_search: enableVs,
                credentials_raw: credentialsRaw
            })
            .always(function() {
                $btn.removeClass('loading').prop('disabled', false);
            })
            .done(function(response) {
                if (response.success) {
                    // Update status indicator if credentials were saved.
                    if (response.data && response.data.email) {
                        $('#wizard-vs-email').text(response.data.email);
                        $('#wizard-vs-status').show();
                        $('#wizard-vs-credentials').val('');
                    }
                    self.goToStep(6);
                } else {
                    alert(response.data && response.data.message ? response.data.message : 'Failed to save image search settings.');
                }
            })
            .fail(function() {
                alert('An error occurred while saving image search settings. Please try again.');
            });
        },

        startImport: function() {
            var self = this;

            if (self.isImporting) {
                return;
            }

            self.isImporting = true;

            var $importBtn = $('[data-action="import-demo"]');
            $importBtn.prop('disabled', true);
            $('#wizard-import-progress').show();

            // Use the curated demo importer (same as the Demo Content admin page).
            var steps = [
                { step: 'users',  label: 'Creating demo users...',                    percent: 10 },
                { step: 'topics', label: 'Creating topics...',                        percent: 15 },
                { step: 'boards', label: 'Creating boards...',                        percent: 20 },
                { step: 'pins',   label: 'Creating pins and downloading images...',   percent: 85 },
                { step: 'engage', label: 'Creating likes, saves, comments, follows...', percent: 100 }
            ];

            var index = 0;
            var pinOffset = 0;

            function runNext() {
                if (index >= steps.length) {
                    self.importComplete();
                    return;
                }

                var step = steps[index];
                var postData = {
                    action: 'pinpress_import_curated_demo',
                    step: step.step,
                    nonce: pinpressWizard.importNonce
                };

                // For pins step, send the offset for batched importing.
                if (step.step === 'pins') {
                    postData.offset = pinOffset;
                }

                $('#wizard-import-status').text(step.label);
                $('#wizard-import-fill').css('width', step.percent + '%');

                $.post(pinpressWizard.ajaxUrl, postData)
                    .done(function(response) {
                        if (response.success) {
                            // Handle pin batching — keep calling until has_more is false.
                            if (step.step === 'pins' && response.data && response.data.has_more) {
                                pinOffset = response.data.next_offset || (pinOffset + 10);
                                var total = response.data.total || 201;
                                var imported = Math.min(pinOffset, total);
                                var pinPercent = 20 + Math.round((imported / total) * 65); // 20% to 85%
                                $('#wizard-import-fill').css('width', pinPercent + '%');
                                $('#wizard-import-status').text('Creating pins... ' + imported + '/' + total);
                                runNext(); // Don't increment index — run pins again with new offset.
                                return;
                            }

                            index++;
                            pinOffset = 0;
                            runNext();
                        } else {
                            var errorMsg = response.data && response.data.message
                                ? response.data.message
                                : 'An error occurred during import.';
                            self.importError(errorMsg);
                        }
                    })
                    .fail(function() {
                        self.importError('Network error during import.');
                    });
            }

            runNext();
        },

        importComplete: function() {
            this.isImporting = false;

            $('#wizard-import-status').text('Import complete!');
            $('#wizard-import-fill').css('width', '100%');
            $('[data-action="import-demo"]').hide();

            var self = this;
            setTimeout(function() {
                self.goToStep(7);
            }, 1500);
        },

        importError: function(message) {
            this.isImporting = false;
            $('#wizard-import-status').text('Error: ' + message);
            $('[data-action="import-demo"]').prop('disabled', false);
        },

        completeWizard: function() {
            $.post(pinpressWizard.ajaxUrl, {
                action: 'pinpress_wizard_complete',
                nonce: pinpressWizard.nonce
            });
        },

        createPages: function($btn) {
            $btn.addClass('loading').prop('disabled', true);

            $.post(pinpressWizard.ajaxUrl, {
                action: 'pinpress_wizard_create_pages',
                nonce: pinpressWizard.nonce
            })
            .done(function(response) {
                if (response.success) {
                    window.location.reload();
                } else {
                    alert(response.data && response.data.message ? response.data.message : 'Failed to create pages.');
                    $btn.removeClass('loading').prop('disabled', false);
                }
            })
            .fail(function() {
                alert('An error occurred while creating pages. Please try again.');
                $btn.removeClass('loading').prop('disabled', false);
            });
        }
    };

    $(document).ready(function() {
        Wizard.init();
    });

})(jQuery);
