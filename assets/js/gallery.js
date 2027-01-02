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

    const config = window.aisleAlbumGalleryView || {};
    const activeRequests = new WeakMap();

    function normalizeFilter(filter) {
        if (filter === 'photo' || filter === 'video') {
            return filter;
        }
        return 'both';
    }

    function updateNextPageLink(link, nextPage) {
        const pageArg = config.pageArg || 'aisle_page';
        link.dataset.nextPage = String(nextPage);
        try {
            const url = new URL(link.getAttribute('href') || window.location.href, window.location.href);
            url.searchParams.set(pageArg, String(nextPage));
            link.setAttribute('href', url.toString());
        } catch (err) {
            // Keep existing href if URL parsing fails in an unusual environment.
        }
    }

    function setLoadingState(container, isLoading) {
        const loadMore = container.find('.wedding-gallery-load-more');
        const status = container.find('.wedding-gallery-status');
        loadMore.attr('aria-busy', isLoading ? 'true' : 'false');
        loadMore.text(isLoading ? (config.loading || 'Loading…') : (config.loadMore || 'Load more'));
        if (isLoading) {
            status.prop('hidden', true).text('');
        }
    }

    function fetchGalleryPage(container, options) {
        const containerEl = container[0];
        const previous = activeRequests.get(containerEl);
        if (previous && previous.readyState !== 4) {
            previous.abort();
        }

        const page = options.page;
        const filterType = normalizeFilter(options.filterType);
        const replace = Boolean(options.replace);
        const grid = container.find('.wedding-gallery');
        const pagination = container.find('.wedding-gallery-pagination');
        const loadMore = container.find('.wedding-gallery-load-more');
        const emptyMessage = container.find('.wedding-gallery-empty');
        const status = container.find('.wedding-gallery-status');

        setLoadingState(container, true);

        const xhr = $.ajax({
            url: config.ajaxUrl,
            method: 'GET',
            dataType: 'json',
            data: {
                action: config.action || 'aisle_album_gallery_page',
                page: page,
                per_page: containerEl.dataset.perPage || '24',
                filter_type: filterType,
                sort_by: containerEl.dataset.sortBy || 'date_desc',
                image_size: containerEl.dataset.imageSize || 'medium',
                show_uploader_info: containerEl.dataset.showUploaderInfo || '1'
            }
        });

        activeRequests.set(containerEl, xhr);

        xhr.done(function(response) {
            if (!response || !response.success || !response.data) {
                status.text(config.error || 'Could not load more items. Please try again.').prop('hidden', false);
                return;
            }

            const html = response.data.html || '';
            const hasMore = Boolean(response.data.has_more);

            if (replace) {
                grid.html(html);
            } else if (html) {
                grid.append(html);
            }

            const hasItems = grid.children('.gallery-item').length > 0;
            emptyMessage.prop('hidden', hasItems);

            containerEl.dataset.page = String(page);
            containerEl.dataset.filterType = filterType;
            containerEl.dataset.hasMore = hasMore ? '1' : '0';

            if (loadMore.length) {
                updateNextPageLink(loadMore[0], page + 1);
            }
            pagination.prop('hidden', !hasMore);

            startLightboxes();
            observeVideos(grid);
        }).fail(function(jqXHR, textStatus) {
            if (textStatus === 'abort') {
                return;
            }
            status.text(config.error || 'Could not load more items. Please try again.').prop('hidden', false);
        }).always(function() {
            if (activeRequests.get(containerEl) === xhr) {
                activeRequests.delete(containerEl);
                setLoadingState(container, false);
            }
        });
    }

    $('.wedding-gallery-container').on('click', '.wedding-gallery-load-more', function(e) {
        if (!config.ajaxUrl) {
            return;
        }
        e.preventDefault();

        const container = $(this).closest('.wedding-gallery-container');
        if ($(this).attr('aria-busy') === 'true') {
            return;
        }

        const currentPage = parseInt(container[0].dataset.page || '1', 10) || 1;
        const filterType = container[0].dataset.filterType || 'both';
        fetchGalleryPage(container, {
            page: currentPage + 1,
            filterType: filterType,
            replace: false
        });
    });

    $('.wedding-gallery-container').on('click', '.filter-btn', function() {
        const type = this.dataset.filter;
        const gallery = $(this).closest('.wedding-gallery-container');

        gallery.find('.filter-btn').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');

        if (!config.ajaxUrl) {
            gallery.find('.gallery-item').each(function() {
                this.hidden = type !== 'all' && this.dataset.type !== type;
            });
            startLightboxes();
            return;
        }

        fetchGalleryPage(gallery, {
            page: 1,
            filterType: type,
            replace: true
        });
    });

    // Load the picture of a video only when it comes into view, to save data.
    const videos = typeof window.IntersectionObserver === 'function'
        ? new IntersectionObserver((entries) => {
            entries.filter((entry) => entry.isIntersecting).forEach((entry) => {
                if (entry.target.dataset.src) {
                    entry.target.src = entry.target.dataset.src;
                }
                videos.unobserve(entry.target);
            });
        }, { rootMargin: '200px' })
        : null;

    function observeVideos(scope) {
        $(scope).find('.video-thumbnail video[data-src]').each(function() {
            if (this.src) {
                return;
            }
            if (videos) {
                videos.observe(this);
            } else {
                this.src = this.dataset.src;
            }
        });
    }
    observeVideos(document);
});
