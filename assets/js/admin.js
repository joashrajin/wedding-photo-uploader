/* Moderation screen: photo preview, caption editor, and bulk actions. */
jQuery(function($) {
    const text = window.aisleAlbumAdmin || {};
    const captionStrings = text.captions || {};
    const modal = $('#wpu-photo-modal');
    const captionsModal = $('#wpu-captions-modal');
    const captionsForm = $('#wpu-captions-form');
    const captionsError = $('#wpu-captions-error');
    const captionsFile = $('#wpu-captions-file');
    const captionsPhotoId = $('#wpu-captions-photo-id');
    const captionsLang = $('#wpu-captions-lang');
    const captionsVtt = $('#wpu-captions-vtt');
    const captionsTranscript = $('#wpu-captions-transcript');
    const captionsSubtitle = $('#wpu-captions-subtitle');
    const captionsSaveBtn = $('#wpu-captions-save');
    const MAX_BYTES = 524288;
    let lastFocused = null;
    let lastCaptionTrigger = null;

    function enableCaptionTracks(videoEl) {
        if (!videoEl || !videoEl.textTracks) {
            return;
        }
        for (let i = 0; i < videoEl.textTracks.length; i++) {
            const track = videoEl.textTracks[i];
            if (track.kind === 'captions' || track.kind === 'subtitles') {
                track.mode = 'showing';
            }
        }
    }

    $('.wpu-video-preview video').each(function() {
        const videoEl = this;
        videoEl.addEventListener('loadedmetadata', function() {
            enableCaptionTracks(videoEl);
        });
        enableCaptionTracks(videoEl);
    });

    function closeModal() {
        modal.hide();
        if (lastFocused) {
            lastFocused.focus();
        }
    }

    function showCaptionsError(message) {
        captionsError.text(message).prop('hidden', false);
    }

    function clearCaptionsError() {
        captionsError.text('').prop('hidden', true);
    }

    function closeCaptionsModal() {
        captionsModal.prop('hidden', true);
        clearCaptionsError();
        captionsFile.val('');
        if (lastCaptionTrigger) {
            lastCaptionTrigger.focus();
        }
    }

    function updateRowPlayer(data) {
        const row = $('tr[data-photo-id="' + data.photo_id + '"]');
        if (!row.length) {
            return;
        }

        const badge = row.find('.wpu-caption-status');
        badge
            .text(data.has_captions ? (captionStrings.captioned || 'Captioned') : (captionStrings.noCaptions || 'No captions'))
            .toggleClass('wpu-caption-status--captioned', Boolean(data.has_captions))
            .toggleClass('wpu-caption-status--missing', !data.has_captions);

        row.find('.wpu-a11y-reminder').prop('hidden', Boolean(data.has_captions));

        const preview = row.find('.wpu-video-preview');
        const videoEl = preview.find('video')[0];
        if (videoEl) {
            $(videoEl).find('track').remove();
            if (data.has_captions && data.track_url) {
                const track = document.createElement('track');
                track.kind = 'captions';
                track.src = data.track_url;
                track.srclang = data.lang || text.defaultLang || 'en';
                track.label = data.label || track.srclang;
                track.default = true;
                track.addEventListener('load', function() {
                    enableCaptionTracks(videoEl);
                });
                videoEl.appendChild(track);
            }
            if (videoEl.dataset.src && !videoEl.getAttribute('src')) {
                videoEl.src = videoEl.dataset.src;
            }
            videoEl.load();
            enableCaptionTracks(videoEl);
        }

        const transcriptPanel = preview.find('.wpu-video-transcript')[0];
        const transcriptBody = preview.find('.wpu-video-transcript-body');
        if (transcriptPanel && transcriptBody.length) {
            const transcript = (data.transcript || '').trim();
            if (transcript) {
                transcriptBody.text(transcript);
                transcriptPanel.hidden = false;
            } else {
                transcriptBody.text('');
                transcriptPanel.open = false;
                transcriptPanel.hidden = true;
            }
        }
    }

    $('.wpu-thumbnail-preview').on('click', function(e) {
        e.preventDefault();
        lastFocused = this;
        $('#wpu-modal-image').attr('src', this.href);
        modal.show().find('.wpu-modal-close').trigger('focus');
    });

    modal.on('click', function(e) {
        if (e.target === this || $(e.target).is('.wpu-modal-close')) {
            closeModal();
        }
    });

    $('.wpu-captions-btn').on('click', function() {
        const btn = this;
        const photoId = btn.dataset.photoId;
        const filename = btn.dataset.filename || '';
        const uploader = btn.dataset.uploader || '';

        lastCaptionTrigger = btn;
        clearCaptionsError();
        captionsFile.val('');
        captionsPhotoId.val(photoId);
        captionsSubtitle.text(uploader ? filename + ' — ' + uploader : filename);
        captionsLang.val(text.defaultLang || 'en');
        captionsVtt.val('').prop('disabled', true);
        captionsTranscript.val('').prop('disabled', true);
        captionsSaveBtn.prop('disabled', true).text(captionStrings.loading || 'Loading captions…');
        captionsModal.prop('hidden', false);
        captionsModal.find('.wpu-captions-close').trigger('focus');

        $.ajax({
            url: text.ajaxUrl,
            method: 'GET',
            dataType: 'json',
            data: {
                action: 'aisle_album_get_captions',
                photo_id: photoId,
                nonce: text.captionsNonce
            }
        }).done(function(response) {
            if (!response || !response.success || !response.data) {
                showCaptionsError((response && response.data && response.data.message) || captionStrings.loadError || 'Could not load captions.');
                return;
            }
            captionsLang.val(response.data.lang || text.defaultLang || 'en');
            captionsVtt.val(response.data.vtt || '');
            captionsTranscript.val(response.data.transcript || '');
        }).fail(function(xhr) {
            const message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
            showCaptionsError(message || captionStrings.loadError || 'Could not load captions.');
        }).always(function() {
            captionsVtt.prop('disabled', false);
            captionsTranscript.prop('disabled', false);
            captionsSaveBtn.prop('disabled', false).text(captionStrings.save || 'Save Captions');
            captionsVtt.trigger('focus');
        });
    });

    captionsFile.on('change', function() {
        const file = this.files && this.files[0];
        if (!file) {
            return;
        }
        clearCaptionsError();
        if (file.size > MAX_BYTES) {
            showCaptionsError(captionStrings.fileTooLarge || 'The selected file exceeds the 512 KB limit.');
            this.value = '';
            return;
        }
        const reader = new window.FileReader();
        reader.onload = function(event) {
            captionsVtt.val(String(event.target.result || ''));
        };
        reader.onerror = function() {
            showCaptionsError(captionStrings.fileReadError || 'Could not read the selected .vtt file.');
        };
        reader.readAsText(file, 'UTF-8');
    });

    captionsForm.on('submit', function(e) {
        e.preventDefault();
        clearCaptionsError();
        captionsSaveBtn.prop('disabled', true).text(captionStrings.saving || 'Saving…');

        $.ajax({
            url: text.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'aisle_album_save_captions',
                nonce: text.captionsNonce,
                photo_id: captionsPhotoId.val(),
                lang: captionsLang.val(),
                vtt: captionsVtt.val(),
                transcript: captionsTranscript.val()
            }
        }).done(function(response) {
            if (!response || !response.success || !response.data) {
                showCaptionsError((response && response.data && response.data.message) || captionStrings.saveError || 'Could not save captions.');
                return;
            }
            updateRowPlayer(response.data);
            closeCaptionsModal();
        }).fail(function(xhr) {
            const message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
            showCaptionsError(message || captionStrings.saveError || 'Could not save captions.');
        }).always(function() {
            captionsSaveBtn.prop('disabled', false).text(captionStrings.save || 'Save Captions');
        });
    });

    captionsModal.on('click', function(e) {
        if (e.target === this || $(e.target).is('.wpu-captions-close, .wpu-captions-cancel')) {
            closeCaptionsModal();
        }
    });

    $(document).on('keydown', function(e) {
        if (e.key === 'Escape') {
            if (!captionsModal.prop('hidden')) {
                closeCaptionsModal();
            } else if (modal.is(':visible')) {
                closeModal();
            }
        }
    });

    $('#wpu-bulk-form').on('submit', function(e) {
        const action = $('#wpu-bulk-action').val();
        const selected = $(this).find('input[name="photo_ids[]"]:checked').length;
        const problem = action === '-1' ? text.noAction : (selected === 0 ? text.noItems : '');

        if (problem) {
            e.preventDefault();
            window.alert(problem);
        } else if (!window.confirm(text.confirm[action])) {
            e.preventDefault();
        }
    });

    // Load the picture of a video only when it comes into view, to save data.
    const videos = new IntersectionObserver((entries) => {
        entries.filter((entry) => entry.isIntersecting).forEach((entry) => {
            if (entry.target.dataset.src) {
                entry.target.src = entry.target.dataset.src;
            }
            videos.unobserve(entry.target);
        });
    }, { rootMargin: '200px' });
    $('.wpu-video-preview video').each(function() {
        videos.observe(this);
    });
});
