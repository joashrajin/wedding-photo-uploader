/* Gallery block: photo lightbox, video player and type filter. */
jQuery(function($) {
    const labels = window.aisleAlbumGalleryView || {};
    const closeLabel = labels.close || 'Close';
    const transcriptLabel = labels.transcript || 'Transcript';

    const player = $(`
        <div class="wpu-video-modal" role="dialog" aria-modal="true" hidden>
            <button type="button" class="wpu-video-modal-close"></button>
            <div class="wpu-video-modal-content">
                <video controls playsinline></video>
                <div class="wpu-video-modal-caption"></div>
                <details class="wpu-video-transcript" hidden>
                    <summary></summary>
                    <div class="wpu-video-transcript-body"></div>
                </details>
            </div>
        </div>
    `).appendTo('body');
    player.find('.wpu-video-modal-close').attr('aria-label', closeLabel).html('&times;');
    player.find('.wpu-video-transcript > summary').text(transcriptLabel);

    const video = player.find('video')[0];
    const transcriptPanel = player.find('.wpu-video-transcript')[0];
    const transcriptBody = player.find('.wpu-video-transcript-body');
    let lightboxes = [];
    let lastFocused = null;

    function clearTracks(videoEl) {
        $(videoEl).find('track').remove();
    }

    function enableCaptionTracks(videoEl) {
        if (!videoEl.textTracks) {
            return;
        }
        for (let i = 0; i < videoEl.textTracks.length; i++) {
            const track = videoEl.textTracks[i];
            if (track.kind === 'captions' || track.kind === 'subtitles') {
                track.mode = 'showing';
            }
        }
    }

    video.addEventListener('loadedmetadata', function() {
        enableCaptionTracks(video);
    });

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
        clearTracks(video);
        video.src = container.dataset.videoUrl || '';

        const trackUrl = container.dataset.trackUrl || '';
        if (trackUrl) {
            const track = document.createElement('track');
            track.kind = 'captions';
            track.src = trackUrl;
            track.srclang = container.dataset.trackLang || 'en';
            track.label = container.dataset.trackLabel || track.srclang;
            track.default = true;
            track.addEventListener('load', function() {
                enableCaptionTracks(video);
            });
            video.appendChild(track);
            enableCaptionTracks(video);
        }

        const transcript = (container.dataset.transcript || '').trim();
        if (transcript) {
            transcriptBody.text(transcript);
            transcriptPanel.open = false;
            transcriptPanel.hidden = false;
        } else {
            transcriptBody.text('');
            transcriptPanel.open = false;
            transcriptPanel.hidden = true;
        }

        player.find('.wpu-video-modal-caption').text(container.dataset.caption || '');
        player.prop('hidden', false).find('.wpu-video-modal-close').trigger('focus');
        // Browsers may refuse to start playback; the controls are still there.
        video.play().catch(() => {});
    }

    function closeVideo() {
        video.pause();
        clearTracks(video);
        video.removeAttribute('src');
        video.load();
        transcriptBody.text('');
        transcriptPanel.open = false;
        transcriptPanel.hidden = true;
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
