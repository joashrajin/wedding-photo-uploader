/* Moderation screen: photo preview, video fallback, and bulk actions. */
jQuery(function($) {
    const text = window.aisleAlbumAdmin || {};
    const modalText = text.modal || {};
    const modal = $('#wpu-photo-modal');
    const modalImage = $('#wpu-modal-image');
    const modalLoading = $('#wpu-modal-loading');
    const modalError = $('#wpu-modal-error');
    const modalDownload = $('#wpu-modal-download');
    let lastFocused = null;
    let loadToken = 0;

    function showModalState(state) {
        modalLoading.prop('hidden', state !== 'loading');
        modalError.prop('hidden', state !== 'error');
        modalImage.prop('hidden', state !== 'image');
    }

    function closeModal() {
        loadToken++;
        modalImage.off('load error').removeAttr('src').attr('alt', '');
        showModalState('idle');
        modalDownload.attr('href', '#').removeAttr('download');
        modal.hide().prop('hidden', true);
        if (lastFocused) {
            lastFocused.focus();
            lastFocused = null;
        }
    }

    function getFocusableElements() {
        return modal.find('button:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])').filter(function() {
            return !this.hidden && !this.closest('[hidden]') && $(this).is(':visible');
        });
    }

    $('.wpu-thumbnail-preview').on('click', function(e) {
        e.preventDefault();
        lastFocused = this;
        loadToken++;
        const currentToken = loadToken;
        const trigger = $(this);
        const downloadUrl = trigger.data('download-url') || this.href;
        const filename = trigger.data('filename') || '';
        const alt = trigger.find('img').attr('alt') || '';

        if (modalText.loading) {
            modalLoading.find('.wpu-modal-status-text').text(modalText.loading);
        }
        if (modalText.previewError) {
            modalError.find('.wpu-modal-status-text').text(modalText.previewError);
        }
        if (modalText.download) {
            modalDownload.text(modalText.download);
        }

        modalDownload.attr('href', downloadUrl);
        if (filename) {
            modalDownload.attr('download', filename);
        } else {
            modalDownload.removeAttr('download');
        }

        modalImage.off('load error').removeAttr('src').attr('alt', alt);
        showModalState('loading');
        modal.prop('hidden', false).show().find('.wpu-modal-close').trigger('focus');

        modalImage.on('load', function() {
            if (currentToken !== loadToken) {
                return;
            }
            showModalState('image');
        }).on('error', function() {
            if (currentToken !== loadToken) {
                return;
            }
            showModalState('error');
        });

        modalImage.attr('src', this.href);
        if (modalImage[0] && modalImage[0].complete && modalImage[0].naturalWidth > 0) {
            showModalState('image');
        }
    });

    modal.on('click', function(e) {
        if (e.target === this || $(e.target).is('.wpu-modal-close')) {
            closeModal();
        }
    });

    $(document).on('keydown', function(e) {
        if (!modal.is(':visible')) {
            return;
        }
        if (e.key === 'Escape') {
            e.preventDefault();
            closeModal();
            return;
        }
        if (e.key === 'Tab') {
            const focusable = getFocusableElements();
            if (!focusable.length) {
                e.preventDefault();
                return;
            }
            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (e.shiftKey) {
                if (document.activeElement === first || !modal[0].contains(document.activeElement)) {
                    e.preventDefault();
                    last.focus();
                }
            } else if (document.activeElement === last || !modal[0].contains(document.activeElement)) {
                e.preventDefault();
                first.focus();
            }
        }
    });

    $('.wpu-video-preview video').on('error', function() {
        const video = $(this);
        if (video.data('wpuFallbackApplied')) {
            return;
        }
        video.data('wpuFallbackApplied', true);
        const fallback = $('<div>', { 'class': 'wpu-preview-fallback' }).append(
            $('<span>', { 'class': 'dashicons dashicons-video-alt3', 'aria-hidden': 'true' }),
            $('<span>', {
                'class': 'wpu-preview-fallback-label',
                text: modalText.videoPreviewUnavailable || 'Video preview unavailable'
            })
        );
        video.replaceWith(fallback);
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
            entry.target.src = entry.target.dataset.src;
            videos.unobserve(entry.target);
        });
    }, { rootMargin: '200px' });
    $('.wpu-video-preview video').each(function() {
        videos.observe(this);
    });
});
