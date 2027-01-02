/* Gallery block: photo lightbox, video player and type filter. */
jQuery(function($) {
    const i18n = Object.assign({
        videoDialogLabel: 'Video player',
        lightboxDialogLabel: 'Photo lightbox',
        closeLabel: 'Close',
        previousLabel: 'Previous photo',
        nextLabel: 'Next photo'
    }, window.aisleAlbumGalleryView || {});

    const player = $(`
        <dialog class="wpu-video-modal">
            <button type="button" class="wpu-video-modal-close">&times;</button>
            <div class="wpu-video-modal-content">
                <video controls playsinline></video>
                <div class="wpu-video-modal-caption"></div>
            </div>
        </dialog>
    `).appendTo('body');
    player.attr('aria-label', i18n.videoDialogLabel);
    player.find('.wpu-video-modal-close').attr('aria-label', i18n.closeLabel);

    const playerEl = player[0];
    const video = player.find('video')[0];
    const focusableSelector = 'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

    let lightboxes = [];
    let lastFocused = null;
    let lightboxTrigger = null;
    let inertNodes = [];
    let lightboxTrapHandler = null;

    function getVisibleFocusables(container) {
        return Array.from(container.querySelectorAll(focusableSelector)).filter((el) => {
            if (el.getClientRects().length === 0) {
                return false;
            }
            const style = window.getComputedStyle(el);
            return style.display !== 'none' && style.visibility !== 'hidden';
        });
    }

    function teardownLightboxA11y(restoreFocus) {
        if (lightboxTrapHandler) {
            document.removeEventListener('keydown', lightboxTrapHandler);
            lightboxTrapHandler = null;
        }
        inertNodes.forEach((node) => {
            node.inert = false;
        });
        inertNodes = [];

        if (restoreFocus && lightboxTrigger && document.contains(lightboxTrigger)) {
            lightboxTrigger.focus();
        }
        lightboxTrigger = null;
    }

    function syncLightboxImageAlt(lightbox, link) {
        const wrapper = (lightbox.domNodes && lightbox.domNodes.wrapper) || document.querySelector('.sl-wrapper');
        if (!wrapper) {
            return;
        }
        const lightboxImg = wrapper.querySelector('.sl-image img');
        if (!lightboxImg) {
            return;
        }
        const thumbImg = link ? link.querySelector('img') : null;
        const altText = (thumbImg && thumbImg.getAttribute('alt'))
            || (link && link.getAttribute('data-caption'))
            || i18n.lightboxDialogLabel;
        lightboxImg.setAttribute('alt', altText);
    }

    function activateLightboxA11y(lightbox, trigger) {
        const wrapper = (lightbox.domNodes && lightbox.domNodes.wrapper) || document.querySelector('.sl-wrapper');
        if (!wrapper) {
            return;
        }

        teardownLightboxA11y(false);
        lightboxTrigger = trigger || lightboxTrigger;

        wrapper.setAttribute('aria-modal', 'true');
        wrapper.setAttribute('aria-label', i18n.lightboxDialogLabel);
        syncLightboxImageAlt(lightbox, lightboxTrigger);

        const closeBtn = wrapper.querySelector('.sl-close');
        const prevBtn = wrapper.querySelector('.sl-prev');
        const nextBtn = wrapper.querySelector('.sl-next');

        if (closeBtn) {
            closeBtn.setAttribute('type', 'button');
            closeBtn.setAttribute('aria-label', i18n.closeLabel);
        }
        if (prevBtn) {
            prevBtn.setAttribute('type', 'button');
            prevBtn.setAttribute('aria-label', i18n.previousLabel);
        }
        if (nextBtn) {
            nextBtn.setAttribute('type', 'button');
            nextBtn.setAttribute('aria-label', i18n.nextLabel);
        }

        Array.from(document.body.children).forEach((child) => {
            if (child === wrapper || child.classList.contains('sl-overlay') || child.inert) {
                return;
            }
            child.inert = true;
            inertNodes.push(child);
        });

        lightboxTrapHandler = function(e) {
            if (e.key !== 'Tab') {
                return;
            }
            const focusables = getVisibleFocusables(wrapper);
            if (!focusables.length) {
                e.preventDefault();
                wrapper.focus();
                return;
            }
            const first = focusables[0];
            const last = focusables[focusables.length - 1];
            const active = document.activeElement;

            if (e.shiftKey) {
                if (active === first || !wrapper.contains(active)) {
                    e.preventDefault();
                    last.focus();
                }
            } else if (active === last || !wrapper.contains(active)) {
                e.preventDefault();
                first.focus();
            }
        };
        document.addEventListener('keydown', lightboxTrapHandler);

        if (closeBtn) {
            closeBtn.focus();
        } else {
            wrapper.focus();
        }
    }

    function attachLightboxA11y(lightbox) {
        lightbox.on('show.simplelightbox', function(e) {
            lightboxTrigger = e.target;
        });
        lightbox.on('shown.simplelightbox', function(e) {
            activateLightboxA11y(lightbox, lightboxTrigger || e.target);
        });
        lightbox.on('changed.simplelightbox', function(e) {
            syncLightboxImageAlt(lightbox, e.target);
        });
        lightbox.on('closed.simplelightbox', function() {
            teardownLightboxA11y(true);
        });
        return lightbox;
    }

    // Only photos that are currently shown take part in the lightbox.
    function startLightboxes() {
        teardownLightboxA11y(false);
        lightboxes.forEach((lightbox) => lightbox.destroy());
        lightboxes = $('.wedding-gallery').map(function() {
            const links = $(this).find('.gallery-item:not([hidden]) a.gallery-image').get();
            return links.length ? attachLightboxA11y(new window.SimpleLightbox(links, {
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
            })) : null;
        }).get();
    }
    startLightboxes();

    function openVideo(container) {
        lastFocused = container;
        video.src = container.dataset.videoUrl;
        player.find('.wpu-video-modal-caption').text(container.dataset.caption || '');
        if (!playerEl.open) {
            playerEl.showModal();
        }
        player.find('.wpu-video-modal-close').trigger('focus');
        // Browsers may refuse to start playback; the controls are still there.
        video.play().catch(() => {});
    }

    function closeVideo() {
        if (playerEl.open) {
            playerEl.close();
        }
    }

    function resetVideo() {
        video.pause();
        video.removeAttribute('src');
        video.load();
        if (lastFocused) {
            lastFocused.focus();
            lastFocused = null;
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
    }).on('cancel', function() {
        // Let native Escape dismissal close the dialog; cleanup runs in 'close'.
    }).on('close', function() {
        resetVideo();
    });

    $('.wedding-gallery-container').on('click', '.filter-btn', function() {
        const type = this.dataset.filter;
        const gallery = $(this).closest('.wedding-gallery-container');

        gallery.find('.filter-btn').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');
        gallery.find('.gallery-item').each(function() {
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
