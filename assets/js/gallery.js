/* Gallery block: unified media lightbox and type filter. */
jQuery(function($) {
    const i18n = window.aisleAlbumGalleryView || {};

    function formatPosition(template, current, total) {
        if (!template) {
            return '';
        }
        return String(template)
            .replace('%1$d', String(current))
            .replace('%2$d', String(total));
    }

    const lightbox = $(`
        <div class="aisle-lightbox" role="dialog" aria-modal="true" hidden>
            <div class="aisle-lightbox-toolbar">
                <a class="aisle-lightbox-btn aisle-lightbox-download" download>
                    <svg class="aisle-lightbox-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                        <polyline points="7 10 12 15 17 10"></polyline>
                        <line x1="12" y1="15" x2="12" y2="3"></line>
                    </svg>
                    <span class="aisle-lightbox-download-label"></span>
                </a>
                <button type="button" class="aisle-lightbox-btn aisle-lightbox-close">
                    <svg class="aisle-lightbox-icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <div class="aisle-lightbox-stage">
                <button type="button" class="aisle-lightbox-nav aisle-lightbox-prev">
                    <svg class="aisle-lightbox-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <polyline points="15 18 9 12 15 6"></polyline>
                    </svg>
                </button>
                <div class="aisle-lightbox-media">
                    <img class="aisle-lightbox-image" alt="" hidden>
                    <video class="aisle-lightbox-video" controls playsinline hidden></video>
                </div>
                <button type="button" class="aisle-lightbox-nav aisle-lightbox-next">
                    <svg class="aisle-lightbox-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <polyline points="9 18 15 12 9 6"></polyline>
                    </svg>
                </button>
            </div>
            <div class="aisle-lightbox-footer">
                <p class="aisle-lightbox-caption"></p>
                <span class="aisle-lightbox-counter" aria-hidden="true"></span>
                <span class="aisle-lightbox-sr-only" aria-live="polite" aria-atomic="true"></span>
            </div>
        </div>
    `).appendTo('body');

    const lightboxEl = lightbox[0];
    const closeBtn = lightbox.find('.aisle-lightbox-close')[0];
    const downloadLink = lightbox.find('.aisle-lightbox-download')[0];
    const downloadLabel = lightbox.find('.aisle-lightbox-download-label')[0];
    const prevBtn = lightbox.find('.aisle-lightbox-prev')[0];
    const nextBtn = lightbox.find('.aisle-lightbox-next')[0];
    const stageEl = lightbox.find('.aisle-lightbox-stage')[0];
    const imgEl = lightbox.find('.aisle-lightbox-image')[0];
    const videoEl = lightbox.find('.aisle-lightbox-video')[0];
    const captionEl = lightbox.find('.aisle-lightbox-caption')[0];
    const counterEl = lightbox.find('.aisle-lightbox-counter')[0];
    const liveRegionEl = lightbox.find('.aisle-lightbox-sr-only')[0];

    if (i18n.dialogLabel) {
        lightboxEl.setAttribute('aria-label', i18n.dialogLabel);
    }
    if (i18n.close) {
        closeBtn.setAttribute('aria-label', i18n.close);
    }
    if (i18n.previous) {
        prevBtn.setAttribute('aria-label', i18n.previous);
    }
    if (i18n.next) {
        nextBtn.setAttribute('aria-label', i18n.next);
    }
    if (i18n.download) {
        downloadLabel.textContent = i18n.download;
        downloadLink.setAttribute('aria-label', i18n.download);
    }

    let items = [];
    let currentIndex = -1;
    let lastFocused = null;
    let touchStartX = null;
    let touchStartY = null;

    function unloadVideo() {
        videoEl.pause();
        videoEl.removeAttribute('src');
        videoEl.load();
    }

    function collectVisibleItems(galleryEl) {
        const collected = [];
        $(galleryEl).find('.gallery-item:not([hidden])').each(function() {
            const type = this.dataset.type === 'video' ? 'video' : 'photo';
            if (type === 'video') {
                const trigger = this.querySelector('.video-container');
                if (!trigger || !trigger.dataset.videoUrl) {
                    return;
                }
                collected.push({
                    type: 'video',
                    url: trigger.dataset.videoUrl,
                    caption: trigger.dataset.caption || '',
                    alt: trigger.getAttribute('aria-label') || '',
                    filename: trigger.dataset.filename || '',
                    trigger: trigger
                });
            } else {
                const trigger = this.querySelector('a.gallery-image');
                const thumb = trigger ? trigger.querySelector('img') : null;
                if (!trigger || !trigger.getAttribute('href')) {
                    return;
                }
                collected.push({
                    type: 'photo',
                    url: trigger.getAttribute('href'),
                    caption: trigger.dataset.caption || '',
                    alt: thumb ? (thumb.getAttribute('alt') || '') : '',
                    filename: trigger.dataset.filename || '',
                    trigger: trigger
                });
            }
        });
        return collected;
    }

    function renderCurrentItem() {
        if (currentIndex < 0 || currentIndex >= items.length) {
            return;
        }

        unloadVideo();

        const item = items[currentIndex];
        const multiple = items.length > 1;

        prevBtn.hidden = !multiple;
        nextBtn.hidden = !multiple;

        if (item.type === 'video') {
            imgEl.hidden = true;
            imgEl.removeAttribute('src');
            imgEl.alt = '';

            videoEl.hidden = false;
            videoEl.src = item.url;
            if (item.alt) {
                videoEl.setAttribute('aria-label', item.alt);
            } else {
                videoEl.removeAttribute('aria-label');
            }
            // Browsers may refuse to start playback; the controls are still there.
            videoEl.play().catch(() => {});
        } else {
            videoEl.hidden = true;

            imgEl.hidden = false;
            imgEl.src = item.url;
            imgEl.alt = item.alt;
        }

        downloadLink.setAttribute('href', item.url);
        if (item.filename) {
            downloadLink.setAttribute('download', item.filename);
        } else {
            downloadLink.setAttribute('download', '');
        }

        // Captions contain guest names: always render as plain text.
        captionEl.textContent = item.caption;
        captionEl.hidden = !item.caption;

        const positionText = formatPosition(i18n.position, currentIndex + 1, items.length);
        counterEl.textContent = positionText;
        counterEl.hidden = !positionText;

        const announcement = formatPosition(i18n.positionAnnouncement, currentIndex + 1, items.length);
        liveRegionEl.textContent = announcement || positionText;
    }

    function openLightbox(galleryEl, triggerEl) {
        const visible = collectVisibleItems(galleryEl);
        const index = visible.findIndex((entry) => entry.trigger === triggerEl);
        if (index === -1) {
            return;
        }

        items = visible;
        currentIndex = index;
        lastFocused = triggerEl;

        lightboxEl.hidden = false;
        document.body.classList.add('aisle-album-lightbox-open');
        renderCurrentItem();
        closeBtn.focus();
    }

    function closeLightbox() {
        if (lightboxEl.hidden) {
            return;
        }

        unloadVideo();
        imgEl.removeAttribute('src');
        imgEl.hidden = true;
        videoEl.hidden = true;

        lightboxEl.hidden = true;
        document.body.classList.remove('aisle-album-lightbox-open');

        items = [];
        currentIndex = -1;

        if (lastFocused && document.contains(lastFocused)) {
            lastFocused.focus();
        }
        lastFocused = null;
    }

    function step(delta) {
        if (items.length <= 1) {
            return;
        }
        currentIndex = (currentIndex + delta + items.length) % items.length;
        renderCurrentItem();
    }

    function getFocusableElements() {
        const selector = 'a[href], button:not([disabled]), video[controls], [tabindex]:not([tabindex="-1"])';
        return Array.from(lightboxEl.querySelectorAll(selector)).filter((el) => {
            return !el.hidden && el.offsetParent !== null;
        });
    }

    $('.wedding-gallery').on('click', 'a.gallery-image', function(e) {
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) {
            return;
        }
        e.preventDefault();
        openLightbox($(this).closest('.wedding-gallery')[0], this);
    }).on('click', '.video-container', function() {
        openLightbox($(this).closest('.wedding-gallery')[0], this);
    }).on('keydown', '.video-container', function(e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            openLightbox($(this).closest('.wedding-gallery')[0], this);
        }
    });

    closeBtn.addEventListener('click', closeLightbox);
    prevBtn.addEventListener('click', () => step(-1));
    nextBtn.addEventListener('click', () => step(1));

    lightboxEl.addEventListener('click', (e) => {
        if (e.target === lightboxEl || e.target === stageEl) {
            closeLightbox();
        }
    });

    stageEl.addEventListener('touchstart', (e) => {
        if (e.touches.length !== 1) {
            touchStartX = null;
            touchStartY = null;
            return;
        }
        touchStartX = e.touches[0].clientX;
        touchStartY = e.touches[0].clientY;
    }, { passive: true });

    stageEl.addEventListener('touchend', (e) => {
        if (touchStartX === null || touchStartY === null || e.changedTouches.length === 0) {
            return;
        }
        const dx = e.changedTouches[0].clientX - touchStartX;
        const dy = e.changedTouches[0].clientY - touchStartY;
        touchStartX = null;
        touchStartY = null;

        if (Math.abs(dx) >= 40 && Math.abs(dx) > Math.abs(dy) * 1.2) {
            step(dx < 0 ? 1 : -1);
        }
    }, { passive: true });

    document.addEventListener('keydown', (e) => {
        if (lightboxEl.hidden) {
            return;
        }

        if (e.key === 'Escape') {
            e.preventDefault();
            closeLightbox();
            return;
        }

        if (e.key === 'ArrowLeft') {
            e.preventDefault();
            step(-1);
            return;
        }

        if (e.key === 'ArrowRight') {
            e.preventDefault();
            step(1);
            return;
        }

        if (e.key === 'Tab') {
            const focusable = getFocusableElements();
            if (focusable.length === 0) {
                e.preventDefault();
                return;
            }
            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            const active = document.activeElement;

            if (e.shiftKey) {
                if (active === first || !lightboxEl.contains(active)) {
                    e.preventDefault();
                    last.focus();
                }
            } else if (active === last || !lightboxEl.contains(active)) {
                e.preventDefault();
                first.focus();
            }
        }
    });

    function applyFilter(container, type) {
        container.find('.filter-btn').each(function() {
            const isActive = this.dataset.filter === type;
            $(this).toggleClass('active', isActive).attr('aria-pressed', isActive ? 'true' : 'false');
        });

        let visibleCount = 0;
        container.find('.gallery-item').each(function() {
            const hide = type !== 'all' && this.dataset.type !== type;
            this.hidden = hide;
            if (!hide) {
                visibleCount++;
            }
        });

        const emptyNotice = container.find('.wedding-gallery-filter-empty')[0];
        if (emptyNotice) {
            emptyNotice.hidden = visibleCount > 0;
        }
    }

    $('.wedding-gallery-container').on('click', '.filter-btn', function() {
        const container = $(this).closest('.wedding-gallery-container');
        applyFilter(container, this.dataset.filter);
    }).on('click', '.gallery-filter-reset', function() {
        const container = $(this).closest('.wedding-gallery-container');
        applyFilter(container, 'all');
        const allBtn = container.find('.filter-btn[data-filter="all"]')[0];
        if (allBtn) {
            allBtn.focus();
        }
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
