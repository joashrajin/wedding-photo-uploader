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

    function isLightboxOpen() {
        return lightboxes.some(
            (lightbox) => lightbox.isOpen || lightbox.isAnimating || lightbox.isClosing
        ) || $('.sl-wrapper:visible, .sl-overlay:visible').length > 0;
    }

    function isItemHovered(item) {
        return item.matches(':hover');
    }

    function isItemFocused(item, nextTarget) {
        const active = nextTarget === undefined ? document.activeElement : nextTarget;
        return Boolean(active && item.contains(active));
    }

    $('.wedding-gallery').on('click', '.video-container', function() {
        openVideo(this);
    }).on('keydown', '.video-container', function(e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            openVideo(this);
        }
    }).on('mouseleave', '.gallery-item', function() {
        if (!isItemFocused(this)) {
            $(this).removeClass('is-meta-dismissed');
        }
    }).on('focusout', '.gallery-item', function(e) {
        if (!isItemHovered(this) && !isItemFocused(this, e.relatedTarget)) {
            $(this).removeClass('is-meta-dismissed');
        }
    });

    player.on('click', function(e) {
        if (e.target === this || $(e.target).is('.wpu-video-modal-close')) {
            closeVideo();
        }
    });

    $(document).on('keydown', function(e) {
        if (e.key !== 'Escape') {
            return;
        }
        if (!player.prop('hidden')) {
            closeVideo();
            return;
        }
        if (isLightboxOpen()) {
            return;
        }
        $('.wedding-gallery .gallery-item').filter(function() {
            return isItemHovered(this) || isItemFocused(this);
        }).addClass('is-meta-dismissed');
    });

    $('.wedding-gallery-container').on('click', '.filter-btn', function() {
        const type = this.dataset.filter;
        const gallery = $(this).closest('.wedding-gallery-container');

        gallery.find('.filter-btn').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');
        gallery.find('.gallery-item').removeClass('is-meta-dismissed').each(function() {
            this.hidden = type !== 'all' && this.dataset.type !== type;
        });
        startLightboxes();
    });

    // Load the picture of a video only when it comes into view, to save data.
    const videos = new IntersectionObserver((entries) => {
        entries.filter((entry) => entry.isIntersecting).forEach((entry) => {
            entry.target.src = entry.target.dataset.src;
            videos.unobserve(entry.target);
        });
    }, { rootMargin: '200px' });
    $('.video-thumbnail video').each(function() {
        videos.observe(this);
    });
});
