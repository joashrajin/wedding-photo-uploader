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

    function loadVideoPreview(el) {
        if (!el.dataset.src) {
            return;
        }
        el.preload = 'metadata';
        el.src = el.dataset.src;
        el.removeAttribute('data-src');
        el.load();
    }

    const videoObserver = 'IntersectionObserver' in window
        ? new IntersectionObserver((entries, observer) => {
            entries.forEach((entry) => {
                if (!entry.isIntersecting) {
                    return;
                }
                const item = entry.target.closest('.gallery-item');
                if (item && item.hidden) {
                    return;
                }
                observer.unobserve(entry.target);
                loadVideoPreview(entry.target);
            });
        }, { rootMargin: '200px 0px' })
        : null;

    function observeVideos(scope) {
        const root = scope ? $(scope) : $('.wedding-gallery');
        if (videoObserver) {
            root.find('.gallery-item[hidden] video[data-src]').each(function() {
                videoObserver.unobserve(this);
            });
        }
        root.find('.gallery-item:not([hidden]) video[data-src]').each(function() {
            if (videoObserver) {
                videoObserver.observe(this);
            } else {
                loadVideoPreview(this);
            }
        });
    }
    observeVideos();

    $('.wedding-gallery-container').on('click', '.filter-btn', function() {
        const type = this.dataset.filter;
        const gallery = $(this).closest('.wedding-gallery-container');

        gallery.find('.filter-btn').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');
        gallery.find('.gallery-item').each(function() {
            this.hidden = type !== 'all' && this.dataset.type !== type;
        });
        startLightboxes();
        observeVideos(gallery);
    });
});
