/* Moderation screen: AJAX triage, filters, bulk actions, and interactive lightbox. */
jQuery(function($) {
    const config = window.aisleAlbumAdmin || {};
    const i18n = config.i18n || {};
    const pageWrap = $('.wpu-moderation-page');
    const currentTab = pageWrap.data('current-tab') || 'pending';
    const hasFilters = String(pageWrap.data('has-filters')) === '1';
    const noticesContainer = $('#wpu-ajax-notices');
    const tableBody = $('#wpu-moderation-table tbody');

    const modal = $('#wpu-photo-modal');
    const modalImage = $('#wpu-modal-image');
    const modalVideo = $('#wpu-modal-video');
    const modalMissing = $('#wpu-modal-missing');
    const lightboxNotice = $('#wpu-lightbox-notice');
    const prevBtn = $('#wpu-lightbox-prev');
    const nextBtn = $('#wpu-lightbox-next');
    const closeBtn = $('#wpu-lightbox-close');
    const approveBtn = $('#wpu-lightbox-approve');
    const rejectBtn = $('#wpu-lightbox-reject');
    const metaUploader = $('#wpu-meta-uploader');
    const metaType = $('#wpu-meta-type');
    const metaFilename = $('#wpu-meta-filename');
    const metaDate = $('#wpu-meta-date');
    const metaPosition = $('#wpu-meta-position');

    const inFlightIds = new Set();
    let lastFocused = null;
    let currentIndex = -1;
    let currentPhotoId = null;
    let lightboxInFlight = false;

    function formatPosition(index, total) {
        const template = i18n.positionOf || '%1$d of %2$d';
        return template.replace('%1$d', String(index)).replace('%2$d', String(total));
    }

    function updateTabCounts(counts) {
        if (!counts || typeof counts !== 'object') {
            return;
        }
        ['pending', 'approved', 'rejected'].forEach(function(tabKey) {
            if (typeof counts[tabKey] !== 'undefined') {
                $('[data-count-tab="' + tabKey + '"]').text('(' + counts[tabKey] + ')');
            }
        });
    }

    function getActiveTabCount() {
        const textVal = $('[data-count-tab="' + currentTab + '"]').text();
        const match = textVal.match(/\d+/);
        return match ? parseInt(match[0], 10) : 0;
    }

    function showPageNotice(message, type) {
        if (!message) {
            return;
        }
        const noticeType = type === 'error' ? 'notice-error' : 'notice-success';
        const notice = $('<div class="notice is-dismissible"></div>').addClass(noticeType);
        const paragraph = $('<p></p>').text(message);
        const dismiss = $('<button type="button" class="notice-dismiss"></button>');
        dismiss.append($('<span class="screen-reader-text"></span>').text(i18n.dismissNotice || 'Dismiss this notice.'));
        dismiss.on('click', function() {
            notice.fadeOut(150, function() {
                notice.remove();
            });
        });

        notice.append(paragraph, dismiss);
        noticesContainer.empty().append(notice);
    }

    function showLightboxNotice(message) {
        if (!message) {
            lightboxNotice.prop('hidden', true).text('');
            return;
        }
        lightboxNotice.text(message).prop('hidden', false);
    }

    function shouldRemoveRow(action) {
        if (currentTab === 'approved' && action === 'approve') {
            return false;
        }
        if (currentTab === 'rejected' && action === 'reject') {
            return false;
        }
        return true;
    }

    function getQueueRows() {
        return tableBody.find('tr[data-photo-id]');
    }

    function checkEmptyTable() {
        if (getQueueRows().length > 0) {
            return;
        }

        const remainingInTab = getActiveTabCount();
        let emptyMessage = i18n.emptyPending || 'Nothing is waiting for review.';
        if (currentTab === 'approved') {
            emptyMessage = i18n.emptyApproved || 'No approved media.';
        } else if (currentTab === 'rejected') {
            emptyMessage = i18n.emptyRejected || 'No rejected media.';
        }
        if (hasFilters) {
            emptyMessage = i18n.emptyFiltered || emptyMessage;
        }

        const emptyCell = $('<td colspan="7" class="wpu-empty-table-cell"></td>');
        if (remainingInTab > 0 && !hasFilters) {
            const p = $('<p></p>').text(i18n.pageCleared || 'All items on this page have been reviewed.');
            const reloadLink = $('<a class="button button-secondary"></a>')
                .attr('href', window.location.href)
                .text(i18n.loadMore || 'Load remaining items');
            emptyCell.append(p, ' ', reloadLink);
        } else {
            emptyCell.append($('<p></p>').text(emptyMessage));
        }

        tableBody.empty().append($('<tr class="wpu-empty-row"></tr>').append(emptyCell));
        $('#cb-select-all-1').prop('checked', false);
    }

    function setRowLoading(row, action, isLoading) {
        const buttons = row.find('.wpu-row-action');
        if (isLoading) {
            row.addClass('wpu-row-loading');
            buttons.addClass('disabled').attr('aria-disabled', 'true');
            buttons.filter('[data-action="' + action + '"]').addClass('is-loading');
        } else {
            row.removeClass('wpu-row-loading');
            buttons.removeClass('disabled is-loading').removeAttr('aria-disabled');
        }
    }

    function setLightboxLoading(action, isLoading) {
        lightboxInFlight = isLoading;
        if (isLoading) {
            approveBtn.prop('disabled', true);
            rejectBtn.prop('disabled', true);
            prevBtn.prop('disabled', true);
            nextBtn.prop('disabled', true);
            if (action === 'approve') {
                approveBtn.addClass('is-loading');
            } else if (action === 'reject') {
                rejectBtn.addClass('is-loading');
            }
        } else {
            approveBtn.removeClass('is-loading').prop('disabled', false);
            rejectBtn.removeClass('is-loading').prop('disabled', false);
            updateNavButtons();
        }
    }

    function stopVideo() {
        const videoEl = modalVideo.get(0);
        if (videoEl) {
            videoEl.pause();
            videoEl.removeAttribute('src');
            videoEl.load();
        }
    }

    function updateNavButtons() {
        const rows = getQueueRows();
        prevBtn.prop('disabled', lightboxInFlight || currentIndex <= 0);
        nextBtn.prop('disabled', lightboxInFlight || currentIndex < 0 || currentIndex >= rows.length - 1);
    }

    function renderLightboxItem(index) {
        const rows = getQueueRows();
        if (rows.length === 0 || index < 0 || index >= rows.length) {
            closeModal();
            return;
        }

        currentIndex = index;
        const row = rows.eq(index);
        currentPhotoId = String(row.attr('data-photo-id'));

        rows.removeClass('wpu-row-active');
        row.addClass('wpu-row-active');

        stopVideo();
        showLightboxNotice('');

        const mediaUrl = row.attr('data-media-url') || '';
        const fileType = row.attr('data-file-type') || 'photo';
        const uploader = row.attr('data-uploader') || '';
        const filename = row.attr('data-filename') || '';
        const dateLabel = row.attr('data-date') || '';
        const canApprove = row.attr('data-can-approve') === '1';
        const canReject = row.attr('data-can-reject') === '1';

        if (!mediaUrl) {
            modalImage.prop('hidden', true).attr('src', '').attr('alt', '');
            modalVideo.prop('hidden', true);
            modalMissing.prop('hidden', false);
        } else if (fileType === 'video') {
            modalImage.prop('hidden', true).attr('src', '').attr('alt', '');
            modalMissing.prop('hidden', true);
            modalVideo.attr('src', mediaUrl).prop('hidden', false);
            const videoEl = modalVideo.get(0);
            if (videoEl) {
                videoEl.load();
            }
        } else {
            modalVideo.prop('hidden', true);
            modalMissing.prop('hidden', true);
            modalImage
                .attr('src', mediaUrl)
                .attr('alt', filename || uploader)
                .prop('hidden', false);
        }

        metaUploader.text(uploader);
        metaType.text(fileType === 'video' ? (i18n.video || 'Video') : (i18n.photo || 'Photo'));
        metaFilename.text(filename).attr('title', filename);
        metaDate.text(dateLabel);
        metaPosition.text(formatPosition(index + 1, rows.length));

        approveBtn.prop('hidden', !canApprove);
        rejectBtn.prop('hidden', !canReject);
        updateNavButtons();
    }

    function openModalByPhotoId(photoId, triggerEl) {
        const rows = getQueueRows();
        let targetIndex = -1;
        rows.each(function(idx) {
            if (String($(this).attr('data-photo-id')) === String(photoId)) {
                targetIndex = idx;
                return false;
            }
        });
        if (targetIndex === -1) {
            return;
        }

        lastFocused = triggerEl || null;
        modal.addClass('is-open');
        $('body').addClass('wpu-modal-open');
        renderLightboxItem(targetIndex);
        closeBtn.trigger('focus');
    }

    function closeModal() {
        stopVideo();
        showLightboxNotice('');
        modal.removeClass('is-open');
        $('body').removeClass('wpu-modal-open');
        getQueueRows().removeClass('wpu-row-active');
        currentIndex = -1;
        currentPhotoId = null;

        if (lastFocused && document.body.contains(lastFocused)) {
            lastFocused.focus();
        }
        lastFocused = null;
    }

    function navigateLightbox(delta) {
        if (lightboxInFlight || !modal.hasClass('is-open')) {
            return;
        }
        const rows = getQueueRows();
        const nextIndex = currentIndex + delta;
        if (nextIndex >= 0 && nextIndex < rows.length) {
            renderLightboxItem(nextIndex);
        }
    }

    function sendModerationRequest(photoId, action) {
        return $.ajax({
            url: config.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'aisle_album_moderate',
                nonce: config.nonce,
                photo_id: photoId,
                moderation_action: action
            }
        });
    }

    function moderateRow(row, action, fromLightbox) {
        const photoId = String(row.attr('data-photo-id') || '');
        if (!photoId || !config.ajaxUrl || !config.nonce) {
            return false;
        }
        if (inFlightIds.has(photoId) || (fromLightbox && lightboxInFlight)) {
            return true;
        }

        inFlightIds.add(photoId);
        setRowLoading(row, action, true);
        if (fromLightbox) {
            showLightboxNotice('');
            setLightboxLoading(action, true);
        }

        sendModerationRequest(photoId, action)
            .done(function(response) {
                const data = (response && response.data) ? response.data : {};
                if (data.counts) {
                    updateTabCounts(data.counts);
                }

                if (response && response.success) {
                    showPageNotice(data.message || '', 'success');

                    if (shouldRemoveRow(action)) {
                        if (fromLightbox) {
                            const removedIndex = currentIndex;
                            row.remove();
                            setLightboxLoading(action, false);
                            const remaining = getQueueRows();
                            if (remaining.length === 0) {
                                closeModal();
                                checkEmptyTable();
                            } else {
                                renderLightboxItem(Math.min(removedIndex, remaining.length - 1));
                            }
                        } else {
                            row.fadeOut(180, function() {
                                row.remove();
                                checkEmptyTable();
                                if (modal.hasClass('is-open') && currentPhotoId === photoId) {
                                    const remaining = getQueueRows();
                                    if (remaining.length === 0) {
                                        closeModal();
                                    } else {
                                        renderLightboxItem(Math.min(currentIndex, remaining.length - 1));
                                    }
                                }
                            });
                        }
                    } else {
                        // Item remains on current tab (e.g. re-rejecting an exposed item on Rejected tab).
                        setRowLoading(row, action, false);
                        if (action === 'reject') {
                            row.attr('data-can-reject', '0');
                            row.find('.wpu-row-action[data-action="reject"]').remove();
                        }
                        if (fromLightbox) {
                            setLightboxLoading(action, false);
                            renderLightboxItem(currentIndex);
                        }
                    }
                } else {
                    const errorMsg = data.message || i18n.networkError || 'Request failed. Please try again.';
                    setRowLoading(row, action, false);
                    showPageNotice(errorMsg, 'error');
                    if (fromLightbox) {
                        setLightboxLoading(action, false);
                        showLightboxNotice(errorMsg);
                    }
                }
            })
            .fail(function(jqXHR) {
                let errorMsg = i18n.networkError || 'Request failed. Please try again.';
                if (jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.data && jqXHR.responseJSON.data.message) {
                    errorMsg = jqXHR.responseJSON.data.message;
                }
                setRowLoading(row, action, false);
                showPageNotice(errorMsg, 'error');
                if (fromLightbox) {
                    setLightboxLoading(action, false);
                    showLightboxNotice(errorMsg);
                }
            })
            .always(function() {
                inFlightIds.delete(photoId);
            });

        return true;
    }

    function isEditableTarget(target) {
        if (!target) {
            return false;
        }
        const tag = target.tagName ? target.tagName.toLowerCase() : '';
        return tag === 'input' || tag === 'textarea' || tag === 'select' || Boolean(target.isContentEditable);
    }

    // Media preview clicks (photos and videos) open the interactive triage lightbox.
    tableBody.on('click', '.wpu-media-preview', function(e) {
        const row = $(this).closest('tr[data-photo-id]');
        if (!row.length) {
            return;
        }
        e.preventDefault();
        openModalByPhotoId(row.attr('data-photo-id'), this);
    });

    // Row Approve / Reject AJAX actions (with non-JS href fallback if ajaxUrl/nonce missing).
    tableBody.on('click', '.wpu-row-action', function(e) {
        const btn = $(this);
        const action = btn.attr('data-action');
        const row = btn.closest('tr[data-photo-id]');
        if (!action || !row.length || !config.ajaxUrl || !config.nonce) {
            return;
        }
        e.preventDefault();
        moderateRow(row, action, false);
    });

    // Lightbox controls.
    closeBtn.on('click', function() {
        if (!lightboxInFlight) {
            closeModal();
        }
    });

    modal.on('click', function(e) {
        if (e.target === this && !lightboxInFlight) {
            closeModal();
        }
    });

    prevBtn.on('click', function() {
        navigateLightbox(-1);
    });

    nextBtn.on('click', function() {
        navigateLightbox(1);
    });

    approveBtn.on('click', function() {
        if (lightboxInFlight || approveBtn.prop('hidden')) {
            return;
        }
        const row = getQueueRows().eq(currentIndex);
        if (row.length) {
            moderateRow(row, 'approve', true);
        }
    });

    rejectBtn.on('click', function() {
        if (lightboxInFlight || rejectBtn.prop('hidden')) {
            return;
        }
        const row = getQueueRows().eq(currentIndex);
        if (row.length) {
            moderateRow(row, 'reject', true);
        }
    });

    // Keyboard shortcuts inside the lightbox.
    $(document).on('keydown', function(e) {
        if (!modal.hasClass('is-open')) {
            return;
        }
        if (e.ctrlKey || e.metaKey || e.altKey || isEditableTarget(e.target) || lightboxInFlight) {
            return;
        }

        const key = e.key;
        if (key === 'Escape') {
            e.preventDefault();
            closeModal();
        } else if (key === 'ArrowLeft') {
            e.preventDefault();
            navigateLightbox(-1);
        } else if (key === 'ArrowRight') {
            e.preventDefault();
            navigateLightbox(1);
        } else if (key === 'a' || key === 'A') {
            if (!approveBtn.prop('hidden') && !approveBtn.prop('disabled')) {
                e.preventDefault();
                const row = getQueueRows().eq(currentIndex);
                if (row.length) {
                    moderateRow(row, 'approve', true);
                }
            }
        } else if (key === 'r' || key === 'R') {
            if (!rejectBtn.prop('hidden') && !rejectBtn.prop('disabled')) {
                e.preventDefault();
                const row = getQueueRows().eq(currentIndex);
                if (row.length) {
                    moderateRow(row, 'reject', true);
                }
            }
        }
    });

    // Auto-submit media type filter on change.
    $('#wpu-media-type-filter').on('change', function() {
        $(this).closest('form').trigger('submit');
    });

    // Bulk action validation.
    $('#wpu-bulk-form').on('submit', function(e) {
        const action = $('#wpu-bulk-action').val();
        const selected = $(this).find('input[name="photo_ids[]"]:checked').length;
        const problem = action === '-1' ? config.noAction : (selected === 0 ? config.noItems : '');

        if (problem) {
            e.preventDefault();
            window.alert(problem);
        } else if (!window.confirm(config.confirm[action])) {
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
