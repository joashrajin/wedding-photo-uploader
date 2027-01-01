/* Gallery block: photo lightbox, video player and type filter. */
jQuery(function($) {
    const player = $(`
        <div class="wpu-video-modal" role="dialog" aria-modal="true" hidden>
            <button type="button" class="wpu-video-modal-close" aria-label="Close">&times;</button>
            <div class="wpu-video-modal-content">
                <video controls playsinline></video>
                <div class="wpu-video-modal-caption"></div>
            </div>
        </div>
    `).appendTo('body');
    const video = player.find('video')[0];
    let lightboxes = [];
    let lastFocused = null;

    // Only photos that are currently shown take part in the lightbox.
    function startLightboxes() {
        lightboxes.forEach((lightbox) => lightbox.destroy());
        lightboxes = $('.wedding-gallery').map(function() {
            const links = $(this).find('.gallery-item:not([hidden]) a.gallery-image').get();
            return links.length ? new window.SimpleLightbox(links, {
                captionSelector: 'self',
                captionType: 'data',
                captionsData: 'caption',
                // Captions contain guest names: never treat them as HTML.
                captionHTML: false,
                captionPosition: 'bottom',
                animationSpeed: 250,
                fadeSpeed: 300,
                navText: ['←', '→'],
                alertError: false
            }) : null;
        }).get();
    }
    startLightboxes();

    function openVideo(container) {
        lastFocused = container;
        video.src = container.dataset.videoUrl;
        player.find('.wpu-video-modal-caption').text(container.dataset.caption || '');
        player.prop('hidden', false).find('.wpu-video-modal-close').trigger('focus');
        // Browsers may refuse to start playback; the controls are still there.
        video.play().catch(() => {});
    }

    function closeVideo() {
        video.pause();
        video.removeAttribute('src');
        video.load();
        player.prop('hidden', true);
        if (lastFocused) {
            lastFocused.focus();
        }
    }

    $('.wedding-gallery').on('click', '.video-container', function() {
        openVideo(this);
    }).on('keydown', '.video-container', function(e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            openVideo(this);
        }
    });

    player.on('click', function(e) {
        if (e.target === this || $(e.target).is('.wpu-video-modal-close')) {
            closeVideo();
        }
    });

    $(document).on('keydown', function(e) {
        if (e.key === 'Escape' && !player.prop('hidden')) {
            closeVideo();
        }
    });

    const filterStrings = Object.assign({
        showingOne: 'Showing 1 item.',
        showingMany: 'Showing %d items.',
        noItems: 'No matching items in this gallery.'
    }, window.aisleAlbumGalleryView && window.aisleAlbumGalleryView.strings);

    function formatFilterStatus(count) {
        if (count === 0) {
            return filterStrings.noItems;
        }
        if (count === 1) {
            return filterStrings.showingOne;
        }
        return filterStrings.showingMany.replace('%d', String(count));
    }

    function announceFilterStatus(gallery, message) {
        const status = gallery.find('.gallery-filter-status');
        if (!status.length) {
            return;
        }
        const pendingTimer = status.data('statusTimer');
        if (pendingTimer) {
            clearTimeout(pendingTimer);
            status.removeData('statusTimer');
        }
        if (status.text() === message) {
            status.text('');
            const timer = setTimeout(() => {
                status.text(message);
                status.removeData('statusTimer');
            }, 0);
            status.data('statusTimer', timer);
        } else {
            status.text(message);
        }
    }

    $('.wedding-gallery-container').on('click', '.filter-btn', function() {
        const type = this.dataset.filter;
        const gallery = $(this).closest('.wedding-gallery-container');

        gallery.find('.filter-btn').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');
        let visibleCount = 0;
        gallery.find('.gallery-item').each(function() {
            const isHidden = type !== 'all' && this.dataset.type !== type;
            this.hidden = isHidden;
            if (!isHidden) {
                visibleCount++;
            }
        });
        gallery.find('.gallery-empty-state').prop('hidden', visibleCount > 0);
        announceFilterStatus(gallery, formatFilterStatus(visibleCount));
        startLightboxes();
    });
});
