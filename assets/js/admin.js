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

    const form = $('#wpu-bulk-form');
    const actionSelect = $('#wpu-bulk-action');
    const submitButton = form.find('input[type="submit"]');
    const selectAll = $('#cb-select-all-1');
    const statusBox = $('#wpu-bulk-status');
    const statusSpinner = statusBox.find('.spinner');
    const statusText = statusBox.find('.wpu-bulk-status-text');
    const statusActions = statusBox.find('.wpu-bulk-status-actions');
    const retryButton = statusBox.find('.wpu-bulk-retry');
    const reloadButton = statusBox.find('.wpu-bulk-reload');

    let isRunning = false;
    let activeBatch = null;

    function formatMessage(template, ...values) {
        let output = template || '';
        values.forEach(function(value, index) {
            output = output.replace(new RegExp('%' + (index + 1) + '\\$[ds]', 'g'), String(value));
        });
        return output;
    }

    function setControlsDisabled(disabled) {
        actionSelect.prop('disabled', disabled);
        submitButton.prop('disabled', disabled);
        selectAll.prop('disabled', disabled);
        form.find('input[name="photo_ids[]"]').each(function() {
            const box = $(this);
            if (box.data('wpu-processed')) {
                box.prop('disabled', true);
            } else {
                box.prop('disabled', disabled);
            }
        });
    }

    function markChunkProcessed(ids) {
        ids.forEach(function(id) {
            const box = form.find('input[name="photo_ids[]"][value="' + id + '"]');
            box.prop('checked', false).prop('disabled', true).data('wpu-processed', true);
            box.closest('tr').addClass('wpu-row-processed');
        });
        selectAll.prop('checked', false);
    }

    function buildRedirectUrl(tab, page, action, totals) {
        const base = text && text.adminPageUrl ? text.adminPageUrl : window.location.href;
        const url = new URL(base, window.location.origin);
        url.searchParams.set('tab', tab);
        url.searchParams.set('paged', String(page || '1'));
        url.searchParams.set('result', action);
        url.searchParams.set('count', String(totals.count));
        url.searchParams.set('failed', String(totals.failed));
        url.searchParams.set('exposed', String(totals.exposed));
        return url.toString();
    }

    function showProgress(message) {
        statusBox.removeClass('wpu-bulk-status-error').prop('hidden', false);
        statusSpinner.addClass('is-active');
        statusText.text(message);
        statusActions.prop('hidden', true);
    }

    function showError(message, canRetry) {
        statusBox.addClass('wpu-bulk-status-error').prop('hidden', false);
        statusSpinner.removeClass('is-active');
        statusText.text(message);
        retryButton.prop('hidden', !canRetry);
        statusActions.prop('hidden', false);
    }

    function runBatch(batch) {
        if (isRunning || !batch || batch.remaining.length === 0) {
            return;
        }

        const chunkSize = Math.max(1, parseInt(text.chunkSize, 10) || 25);
        const progressText = text.progress || {};
        isRunning = true;
        activeBatch = batch;
        setControlsDisabled(true);
        showProgress(formatMessage(progressText.working || 'Processed %1$d of %2$d items', batch.processed, batch.total));

        function sendNextChunk() {
            if (batch.remaining.length === 0) {
                isRunning = false;
                window.location.assign(buildRedirectUrl(batch.tab, batch.page, batch.action, batch.totals));
                return;
            }

            const chunk = batch.remaining.slice(0, chunkSize);
            $.ajax({
                url: text.ajaxUrl,
                method: 'POST',
                dataType: 'json',
                data: {
                    action: 'aisle_album_bulk_action',
                    bulk_action: batch.action,
                    bulk_nonce: batch.nonce,
                    current_tab: batch.tab,
                    photo_ids: chunk,
                },
            }).done(function(response) {
                if (!response || !response.success || !response.data) {
                    const serverMessage = response && response.data && response.data.message ? response.data.message : '';
                    handleChunkFailure(serverMessage);
                    return;
                }

                batch.totals.count += parseInt(response.data.count, 10) || 0;
                batch.totals.failed += parseInt(response.data.failed, 10) || 0;
                batch.totals.exposed += parseInt(response.data.exposed, 10) || 0;
                batch.processed += chunk.length;
                batch.remaining = batch.remaining.slice(chunk.length);

                markChunkProcessed(chunk);
                showProgress(formatMessage(progressText.working || 'Processed %1$d of %2$d items', batch.processed, batch.total));
                sendNextChunk();
            }).fail(function(jqXHR) {
                const serverMessage = jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.data && jqXHR.responseJSON.data.message
                    ? jqXHR.responseJSON.data.message
                    : '';
                handleChunkFailure(serverMessage);
            });
        }

        function handleChunkFailure(serverMessage) {
            isRunning = false;
            setControlsDisabled(false);

            let message;
            if (batch.processed > 0) {
                message = formatMessage(
                    progressText.interrupted || 'Stopped after %1$d of %2$d items (%3$d failed). Completed items were saved. Reload the page or retry the remaining items.',
                    batch.processed,
                    batch.total,
                    batch.totals.failed
                );
                if (serverMessage) {
                    message += ' ' + serverMessage;
                }
            } else {
                message = serverMessage || progressText.error || 'The request could not be completed. Please try again.';
            }

            showError(message, batch.remaining.length > 0);
        }

        sendNextChunk();
    }

    retryButton.on('click', function() {
        if (activeBatch && activeBatch.remaining.length > 0) {
            runBatch(activeBatch);
        }
    });

    reloadButton.on('click', function() {
        if (activeBatch && activeBatch.processed > 0) {
            window.location.assign(buildRedirectUrl(activeBatch.tab, activeBatch.page, activeBatch.action, activeBatch.totals));
        } else {
            window.location.reload();
        }
    });

    form.on('submit', function(e) {
        if (isRunning) {
            e.preventDefault();
            return;
        }

        const action = actionSelect.val();
        const checkedBoxes = form.find('input[name="photo_ids[]"]:checked:not(:disabled)');
        const selected = checkedBoxes.length;
        const problem = action === '-1' ? text.noAction : (selected === 0 ? text.noItems : '');

        if (problem) {
            e.preventDefault();
            window.alert(problem);
            return;
        }
        if (!window.confirm(text.confirm[action])) {
            e.preventDefault();
            return;
        }
        if (!text || !text.ajaxUrl) {
            return;
        }

        e.preventDefault();
        const ids = checkedBoxes.map(function() {
            return $(this).val();
        }).get();

        runBatch({
            action: action,
            tab: form.find('input[name="current_tab"]').val() || 'pending',
            page: form.find('input[name="current_page"]').val() || '1',
            nonce: form.find('input[name="bulk_nonce"]').val() || '',
            total: ids.length,
            processed: 0,
            totals: { count: 0, failed: 0, exposed: 0 },
            remaining: ids,
        });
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
