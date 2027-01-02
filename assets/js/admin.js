/* Moderation screen: photo preview and bulk actions. */
jQuery(function($) {
    const text = window.aisleAlbumAdmin;
    const modal = $('#wpu-photo-modal');
    let lastFocused = null;

    function closeModal() {
        modal.hide();
        if (lastFocused) {
            lastFocused.focus();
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

    $(document).on('keydown', function(e) {
        if (e.key === 'Escape' && modal.is(':visible')) {
            closeModal();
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

    $('.wpu-copy-link-btn').on('click', function() {
        const $btn = $(this);
        const url = $btn.data('copyUrl');
        if (!url) {
            return;
        }

        const markCopied = function() {
            $btn.text(text.copied);
            window.setTimeout(function() {
                $btn.text(text.copyLink);
            }, 2000);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(url).then(markCopied, function() {
                window.alert(text.copyFailed);
            });
            return;
        }

        const $temp = $('<textarea>').val(url).css({ position: 'fixed', opacity: 0 }).appendTo('body');
        $temp[0].select();
        try {
            if (document.execCommand('copy')) {
                markCopied();
            } else {
                window.alert(text.copyFailed);
            }
        } catch (err) {
            window.alert(text.copyFailed);
        } finally {
            $temp.remove();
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
