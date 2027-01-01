/* Gallery block: photo lightbox, video player, lazy previews, pagination, and type filter. */
jQuery(function($) {
    const config = window.aisleAlbumGalleryView || {};
    const i18n = Object.assign({
        showing: 'Showing %1$d of %2$d',
        loadMore: 'Load more',
        loading: 'Loading…',
        loadError: 'Could not load more items. Please try again.',
        loadedAnnouncement: 'Loaded %1$d more items. Showing %2$d of %3$d.',
        filteredAnnouncement: 'Showing %1$d of %2$d items.',
        emptyFilter: 'No matching items found.',
        previewUnavailable: 'Preview unavailable',
        playbackErrorTitle: 'This browser cannot play this video',
        playbackErrorHelper: '%s videos from some phones need to be downloaded to watch on this device.',
        playbackErrorHelperGeneric: 'This video needs to be downloaded to watch on this device.',
        downloadVideo: 'Download video',
        close: 'Close'
    }, config.i18n || {});

    function formatString(template) {
        const args = Array.prototype.slice.call(arguments, 1);
        return String(template)
            .replace(/%(\d+)\$[ds]/g, function(match, index) {
                const value = args[Number(index) - 1];
                return value !== undefined ? String(value) : match;
            })
            .replace(/%[ds]/g, function() {
                return args.length ? String(args.shift()) : '';
            });
    }

    const player = $(`
        <div class="wpu-video-modal" role="dialog" aria-modal="true" aria-labelledby="wpu-video-modal-heading" hidden>
            <button type="button" class="wpu-video-modal-close" aria-label="Close">&times;</button>
            <div class="wpu-video-modal-content">
                <video controls playsinline></video>
                <div class="wpu-video-modal-fallback" hidden>
                    <div class="wpu-video-fallback-frame" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false">
                            <path d="M16 16v1a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h2m5.66 0H14a2 2 0 0 1 2 2v3.34l1 1L23 7v10" />
                            <line x1="1" y1="1" x2="23" y2="23" />
                        </svg>
                    </div>
                    <h2 class="wpu-video-fallback-title" id="wpu-video-modal-heading"></h2>
                    <p class="wpu-video-fallback-message"></p>
                    <a class="wpu-video-download-btn" href="#" download>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4" />
                            <polyline points="7 10 12 15 17 10" />
                            <line x1="12" y1="15" x2="12" y2="3" />
                        </svg>
                        <span class="wpu-video-download-label"></span>
                    </a>
                    <button type="button" class="wpu-video-fallback-close"></button>
                </div>
                <div class="wpu-video-modal-caption"></div>
            </div>
        </div>
    `).appendTo('body');

    player.find('.wpu-video-modal-close').attr('aria-label', i18n.close);
    player.find('.wpu-video-fallback-title').text(i18n.playbackErrorTitle);
    player.find('.wpu-video-download-label').text(i18n.downloadVideo);
    player.find('.wpu-video-fallback-close').text(i18n.close);

    const video = player.find('video')[0];
    const fallbackCard = player.find('.wpu-video-modal-fallback');
    const fallbackMessage = player.find('.wpu-video-fallback-message');
    const downloadLink = player.find('.wpu-video-download-btn');
    let lightboxes = [];
    let lastFocused = null;
    let currentVideoMeta = null;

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

    function markPreviewUnavailable(thumbnail) {
        const $thumb = $(thumbnail);
        $thumb.addClass('is-preview-unavailable');
        $thumb.find('.video-fallback-label').text(i18n.previewUnavailable).prop('hidden', false);
    }

    function loadVideoPreview(thumbnail) {
        const preview = thumbnail.querySelector('video[data-video-src]');
        if (!preview || preview.dataset.previewLoaded === '1') {
            return;
        }
        preview.dataset.previewLoaded = '1';

        const onError = function() {
            markPreviewUnavailable(thumbnail);
        };
        const onMetadata = function() {
            if (preview.videoWidth === 0) {
                markPreviewUnavailable(thumbnail);
            }
        };

        preview.addEventListener('error', onError, { once: true });
        preview.addEventListener('loadedmetadata', onMetadata, { once: true });
        preview.preload = 'metadata';
        preview.src = preview.dataset.videoSrc;
    }

    let videoObserver = null;
    if ('IntersectionObserver' in window) {
        videoObserver = new window.IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                if (entry.isIntersecting) {
                    videoObserver.unobserve(entry.target);
                    loadVideoPreview(entry.target);
                }
            });
        }, {
            rootMargin: '200px 0px'
        });
    }

    function observeVideoThumbnails(root) {
        const thumbnails = (root || document).querySelectorAll('.video-thumbnail');
        thumbnails.forEach(function(thumbnail) {
            const preview = thumbnail.querySelector('video[data-video-src]');
            if (!preview || preview.dataset.previewLoaded === '1' || preview.dataset.previewObserved === '1') {
                return;
            }
            preview.dataset.previewObserved = '1';
            if (videoObserver) {
                videoObserver.observe(thumbnail);
            } else {
                loadVideoPreview(thumbnail);
            }
        });
    }
    observeVideoThumbnails(document);

    function showPlaybackFallback() {
        if (player.prop('hidden') || !currentVideoMeta) {
            return;
        }
        video.pause();
        video.hidden = true;

        const format = currentVideoMeta.format || '';
        const helperText = format && format !== 'VIDEO'
            ? formatString(i18n.playbackErrorHelper, format)
            : i18n.playbackErrorHelperGeneric;
        fallbackMessage.text(helperText);
        downloadLink.attr('href', currentVideoMeta.url || '#');
        if (currentVideoMeta.filename) {
            downloadLink.attr('download', currentVideoMeta.filename);
        } else {
            downloadLink.attr('download', '');
        }
        fallbackCard.prop('hidden', false);
    }

    video.addEventListener('error', function() {
        if (!player.prop('hidden') && video.getAttribute('src')) {
            showPlaybackFallback();
        }
    });

    video.addEventListener('loadedmetadata', function() {
        if (!player.prop('hidden') && video.getAttribute('src') && video.videoWidth === 0) {
            showPlaybackFallback();
        }
    });

    function openVideo(container) {
        lastFocused = container;
        currentVideoMeta = {
            url: container.dataset.videoUrl || '',
            format: container.dataset.videoFormat || '',
            filename: container.dataset.videoFilename || ''
        };

        fallbackCard.prop('hidden', true);
        video.hidden = false;
        video.src = currentVideoMeta.url;
        player.find('.wpu-video-modal-caption').text(container.dataset.caption || '');
        player.prop('hidden', false).find('.wpu-video-modal-close').trigger('focus');

        const playPromise = video.play();
        if (playPromise && typeof playPromise.catch === 'function') {
            playPromise.catch(function(err) {
                if (err && err.name === 'NotSupportedError') {
                    showPlaybackFallback();
                }
                // NotAllowedError (autoplay policy) and AbortError leave controls usable.
            });
        }
    }

    function closeVideo() {
        currentVideoMeta = null;
        video.pause();
        video.removeAttribute('src');
        video.load();
        video.hidden = false;
        fallbackCard.prop('hidden', true);
        player.prop('hidden', true);
        if (lastFocused) {
            lastFocused.focus();
        }
    }

    function getFocusableInModal() {
        return player.find('a[href], button:not([disabled]), video[controls], [tabindex]:not([tabindex="-1"])')
            .filter(function() {
                return !this.hidden && $(this).is(':visible');
            });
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
        if (e.target === this || $(e.target).closest('.wpu-video-modal-close, .wpu-video-fallback-close').length) {
            closeVideo();
        }
    });

    $(document).on('keydown', function(e) {
        if (player.prop('hidden')) {
            return;
        }
        if (e.key === 'Escape') {
            closeVideo();
            return;
        }
        if (e.key === 'Tab') {
            const focusable = getFocusableInModal();
            if (!focusable.length) {
                return;
            }
            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    });

    function announceStatus($container, message) {
        $container.find('.wedding-gallery-status').text(message);
    }

    function fetchGalleryPage($container, options) {
        if (!config.ajaxUrl || !config.action) {
            return;
        }

        const page = options.page || 1;
        const filterType = options.filterType || 'all';
        const append = Boolean(options.append);
        const $grid = $container.find('.wedding-gallery');
        const $pagination = $container.find('.wedding-gallery-pagination');
        const $count = $pagination.find('.wedding-gallery-count');
        const $loadMore = $pagination.find('.wedding-gallery-load-more');

        const requestId = ($container.data('wpuRequestId') || 0) + 1;
        $container.data('wpuRequestId', requestId);

        $pagination.find('.wedding-gallery-error').remove();
        if (append) {
            $loadMore.prop('disabled', true).text(i18n.loading);
        } else {
            $grid.attr('aria-busy', 'true');
            $loadMore.prop('disabled', true);
        }

        $.ajax({
            url: config.ajaxUrl,
            method: 'GET',
            dataType: 'json',
            data: {
                action: config.action,
                page: page,
                per_page: $container.attr('data-per-page') || 24,
                filter_type: filterType,
                sort_by: $container.attr('data-sort-by') || 'date_desc',
                image_size: $container.attr('data-image-size') || 'medium',
                show_uploader_info: $container.attr('data-show-uploader-info') || '1'
            }
        }).done(function(response) {
            if ($container.data('wpuRequestId') !== requestId) {
                return;
            }
            if (!response || !response.success || !response.data) {
                $('<p class="wedding-gallery-error" role="alert"></p>').text(i18n.loadError).appendTo($pagination);
                announceStatus($container, i18n.loadError);
                return;
            }

            const data = response.data;
            const $newItems = $(data.html || '');

            if (append) {
                $grid.append($newItems);
            } else {
                $grid.empty();
                if ($newItems.length) {
                    $grid.append($newItems);
                } else {
                    $('<p class="no-items wedding-gallery-empty wedding-gallery-filter-empty"></p>')
                        .text(i18n.emptyFilter)
                        .appendTo($grid);
                }
            }

            const loaded = Number(data.loaded) || $grid.find('.gallery-item').length;
            const total = Number(data.total) || 0;
            const hasMore = Boolean(data.hasMore);

            $container.attr('data-page', String(data.page || page));
            $container.attr('data-loaded', String(loaded));
            $container.attr('data-total', String(total));
            $container.attr('data-filter-type', filterType);

            if (total > 0 && (hasMore || append)) {
                $count.text(formatString(i18n.showing, loaded, total));
                $pagination.prop('hidden', false);
                $loadMore.prop('hidden', !hasMore);
            } else {
                $pagination.prop('hidden', true);
                $loadMore.prop('hidden', true);
            }

            observeVideoThumbnails($grid[0]);
            startLightboxes();

            if (append) {
                announceStatus($container, formatString(i18n.loadedAnnouncement, Number(data.count) || 0, loaded, total));
            } else {
                announceStatus($container, total > 0 ? formatString(i18n.filteredAnnouncement, loaded, total) : i18n.emptyFilter);
            }
        }).fail(function() {
            if ($container.data('wpuRequestId') !== requestId) {
                return;
            }
            $pagination.prop('hidden', false);
            $('<p class="wedding-gallery-error" role="alert"></p>').text(i18n.loadError).appendTo($pagination);
            announceStatus($container, i18n.loadError);
        }).always(function() {
            if ($container.data('wpuRequestId') !== requestId) {
                return;
            }
            $grid.removeAttr('aria-busy');
            $loadMore.prop('disabled', false).text(i18n.loadMore);
        });
    }

    $('.wedding-gallery-container').on('click', '.wedding-gallery-load-more', function() {
        const $container = $(this).closest('.wedding-gallery-container');
        const currentPage = parseInt($container.attr('data-page'), 10) || 1;
        const filterType = $container.attr('data-filter-type') || 'all';
        fetchGalleryPage($container, {
            page: currentPage + 1,
            filterType: filterType,
            append: true
        });
    });

    $('.wedding-gallery-container').on('click', '.filter-btn', function() {
        const type = this.dataset.filter || 'all';
        const $container = $(this).closest('.wedding-gallery-container');

        $container.find('.filter-btn').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');

        if (config.ajaxUrl && config.action) {
            fetchGalleryPage($container, {
                page: 1,
                filterType: type,
                append: false
            });
            return;
        }

        $container.find('.gallery-item').each(function() {
            this.hidden = type !== 'all' && this.dataset.type !== type;
        });
        startLightboxes();
    });
});
