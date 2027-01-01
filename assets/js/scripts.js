jQuery(document).ready(function($) {
    const form = $('#wedding-photo-form');
    const submitButton = $('#submit-photos');
    const messagesDiv = $('#upload-messages');
    const fileInput = $('#photo_upload');
    const dragDropArea = $('.drag-drop-area');
    const dragDropMessage = $('.drag-drop-message');
    const limits = window.aisleAlbum || {};
    const buttonText = submitButton.text();

    const DEFAULT_PHOTO_TIMEOUT_MS = 60000;
    const DEFAULT_VIDEO_TIMEOUT_MS = 300000;

    let queue = [];
    let nextItemId = 1;
    let isUploading = false;
    let activeXhr = null;
    let cancelRequested = false;

    // Escape a string for safe insertion into HTML (prevents DOM-based XSS from
    // attacker-controlled values such as File.name or server error strings).
    function escapeHtml(str) {
        return $('<div>').text(str == null ? '' : String(str)).html();
    }

    function isVideoFile(file) {
        return Boolean(
            (file.type && file.type.startsWith('video/')) ||
            /\.(mp4|mov|avi|mkv|webm)$/i.test(file.name)
        );
    }

    function getTimeoutMs(file) {
        const video = isVideoFile(file);
        const configured = video ? Number(limits.videoTimeoutMs) : Number(limits.photoTimeoutMs);
        if (Number.isFinite(configured) && configured > 0) {
            return configured;
        }
        return video ? DEFAULT_VIDEO_TIMEOUT_MS : DEFAULT_PHOTO_TIMEOUT_MS;
    }

    function formatFileSize(bytes) {
        if (!bytes || bytes <= 0) return '0 Bytes';
        const k = 1024;
        const sizes = ['Bytes', 'KB', 'MB', 'GB'];
        const i = Math.min(Math.floor(Math.log(bytes) / Math.log(k)), sizes.length - 1);
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    }

    // Explain why a file is too large, or return '' if it is not. Checking here
    // saves guests from sending a large file only to have it refused.
    function getSizeProblem(file) {
        const isVideo = isVideoFile(file);
        const max = isVideo ? limits.maxVideoBytes : limits.maxPhotoBytes;
        if (!max) {
            return '';
        }
        return file.size > max
            ? `This file is too large. The limit for ${isVideo ? 'videos' : 'photos'} is ${formatFileSize(max)}.`
            : '';
    }

    function stripFilenamePrefix(message, filename) {
        const text = message == null ? '' : String(message);
        const prefix = `${filename}: `;
        if (text.startsWith(prefix)) {
            return text.slice(prefix.length);
        }
        return text;
    }

    function syncFileInput() {
        if (queue.length === 0) {
            fileInput.val('');
            return;
        }
        if (typeof DataTransfer !== 'undefined') {
            try {
                const dt = new DataTransfer();
                queue.forEach(item => dt.items.add(item.file));
                fileInput[0].files = dt.files;
            } catch (e) {
                // Some older browsers disallow assigning input.files; queue remains source of truth.
            }
        }
    }

    function setQueueFromFiles(fileList) {
        queue = Array.from(fileList || []).map(file => ({
            id: nextItemId++,
            file,
            state: 'pending',
            error: '',
            isVideo: isVideoFile(file),
        }));
        syncFileInput();
        clearMessage();
        renderFileList();
    }

    function handleBeforeUnload(e) {
        e.preventDefault();
        e.returnValue = '';
        return '';
    }

    function setFormLocked(locked) {
        isUploading = locked;
        $('#uploader_name').prop('disabled', locked);
        form.find('[name="aisle_album_code"]').prop('disabled', locked);
        fileInput.prop('disabled', locked);
        dragDropArea
            .toggleClass('is-disabled', locked)
            .attr('aria-disabled', locked ? 'true' : 'false');
        dragDropArea.find('.clear-files, .wpu-remove-file').prop('disabled', locked);
        submitButton.prop('disabled', locked).text(locked ? 'Uploading...' : buttonText);
    }

    function clearMessage() {
        messagesDiv
            .removeClass('error success info warning')
            .empty()
            .hide();
    }

    function showMessage(message, type) {
        messagesDiv
            .removeClass('error success info warning')
            .addClass(type)
            .html(message)
            .show();
    }

    function updateBannerRetryCount() {
        const retryButton = messagesDiv.find('.wpu-retry-button');
        if (!retryButton.length) {
            return;
        }
        if (queue.length === 0) {
            messagesDiv.find('.wpu-banner-actions').remove();
            if (messagesDiv.hasClass('error') || messagesDiv.find('.wpu-banner-cancelled').length) {
                clearMessage();
            }
            return;
        }
        const label = retryButton.data('retry-label') || 'Retry Failed';
        retryButton.find('.wpu-retry-label').text(`${label} (${queue.length})`);
    }

    function renderFileList() {
        dragDropArea.find('.selected-files').remove();

        if (queue.length === 0) {
            dragDropMessage.show();
            updateBannerRetryCount();
            return;
        }

        const rowsHtml = queue.map(item => {
            const iconClass = item.isVideo ? 'dashicons-video-alt3' : 'dashicons-format-image';
            const fileSize = formatFileSize(item.file.size);
            let statusHtml = '';

            if (item.error) {
                statusHtml = `
                    <p class="file-error">
                        <span class="dashicons dashicons-warning" aria-hidden="true"></span>
                        <span>${escapeHtml(item.error)}</span>
                    </p>
                `;
            } else if (item.state === 'cancelled') {
                statusHtml = '<p class="file-status-note">Upload cancelled — ready to retry.</p>';
            } else if (item.state === 'uploading') {
                statusHtml = '<p class="file-status-note">Uploading...</p>';
            } else if (item.state === 'processing') {
                statusHtml = '<p class="file-status-note">Processing on server...</p>';
            }

            return `
                <div class="selected-file is-${escapeHtml(item.state)}" data-item-id="${item.id}">
                    <div class="wpu-file-icon" aria-hidden="true">
                        <span class="dashicons ${iconClass}"></span>
                    </div>
                    <div class="wpu-file-info">
                        <div class="wpu-file-header">
                            <span class="file-name">${escapeHtml(item.file.name)}</span>
                            <span class="file-size">${escapeHtml(fileSize)}</span>
                        </div>
                        ${statusHtml}
                    </div>
                    <button type="button"
                            class="wpu-remove-file"
                            data-item-id="${item.id}"
                            aria-label="Remove ${escapeHtml(item.file.name)}"${isUploading ? ' disabled' : ''}>
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
            `;
        }).join('');

        dragDropMessage.hide();
        dragDropArea.append(`
            <div class="selected-files">
                ${rowsHtml}
                <button type="button" class="clear-files"${isUploading ? ' disabled' : ''}>Clear Selection</button>
            </div>
        `);

        updateBannerRetryCount();
    }

    // Handle drag and drop
    dragDropArea.on('dragenter dragover', function(e) {
        e.preventDefault();
        e.stopPropagation();
        if (isUploading) return;
        $(this).addClass('dragging');
    });

    dragDropArea.on('dragleave', function(e) {
        e.preventDefault();
        e.stopPropagation();
        $(this).removeClass('dragging');
    });

    dragDropArea.on('drop', function(e) {
        e.preventDefault();
        e.stopPropagation();
        $(this).removeClass('dragging');
        if (isUploading) return;

        const files = e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.files;
        if (files && files.length > 0) {
            setQueueFromFiles(files);
        }
    });

    // Handle file selection via input
    fileInput.on('change', function() {
        if (isUploading) return;
        if (this.files && this.files.length > 0) {
            setQueueFromFiles(this.files);
        }
    });

    // Delegated handlers for file list controls
    dragDropArea.on('click', '.clear-files', function(e) {
        e.preventDefault();
        e.stopPropagation();
        if (isUploading) return;
        queue = [];
        syncFileInput();
        renderFileList();
        clearMessage();
    });

    dragDropArea.on('click', '.wpu-remove-file', function(e) {
        e.preventDefault();
        e.stopPropagation();
        if (isUploading) return;
        const id = Number($(this).data('item-id'));
        queue = queue.filter(item => item.id !== id);
        syncFileInput();
        renderFileList();
    });

    // Delegated handlers for banner actions and cancel button
    messagesDiv.on('click', '.wpu-retry-button', function(e) {
        e.preventDefault();
        if (isUploading) return;
        runUploadBatch();
    });

    messagesDiv.on('click', '.wpu-clear-failed-button', function(e) {
        e.preventDefault();
        if (isUploading) return;
        queue = [];
        syncFileInput();
        renderFileList();
        clearMessage();
    });

    messagesDiv.on('click', '.wpu-cancel-upload', function(e) {
        e.preventDefault();
        if (!isUploading || cancelRequested) return;
        cancelRequested = true;
        $(this).prop('disabled', true).text('Cancelling...');
        if (activeXhr) {
            activeXhr.abort();
        }
    });

    // Create progress bar HTML
    function createProgressBar() {
        return `
            <div class="wpu-progress-container">
                <div class="wpu-progress-bar">
                    <div class="wpu-progress-fill" style="width: 0%"></div>
                </div>
                <div class="wpu-progress-text">
                    <span class="wpu-progress-percent">0%</span>
                    <span class="wpu-progress-status">Preparing upload...</span>
                </div>
                <div class="wpu-progress-details">
                    <span class="wpu-current-file"></span>
                    <button type="button" class="wpu-cancel-upload">Cancel Upload</button>
                </div>
            </div>
        `;
    }

    // Update progress bar
    function updateProgress(percent, status, currentFile = '', isProcessing = false) {
        const clamped = Math.max(0, Math.min(100, percent));
        $('.wpu-progress-container').toggleClass('is-processing', Boolean(isProcessing));
        $('.wpu-progress-fill').css('width', clamped + '%');
        $('.wpu-progress-percent').text(Math.round(clamped) + '%');
        $('.wpu-progress-status').text(status);
        if (currentFile) {
            $('.wpu-current-file').text(currentFile);
        }
    }

    // Upload single file with byte progress, server processing transition, timeout, and cancellation
    function uploadFile(item, uploaderName, callbacks) {
        return new Promise((resolve, reject) => {
            const formData = new FormData();
            formData.append('action', 'aisle_album_upload');
            formData.append('aisle_album_nonce', form.find('[name="aisle_album_nonce"]').val() || '');
            formData.append('uploader_name', uploaderName);
            // The access code, if the form asks for one, and a field only spam fills in.
            form.find('[name="aisle_album_code"], [name="aisle_album_extra"]').each(function() {
                formData.append(this.name, this.value);
            });
            formData.append('photo_upload[]', item.file);

            const xhr = new XMLHttpRequest();
            activeXhr = xhr;

            let processingNotified = false;
            function notifyProcessing() {
                if (processingNotified || cancelRequested) {
                    return;
                }
                processingNotified = true;
                if (callbacks && typeof callbacks.onProcessing === 'function') {
                    callbacks.onProcessing();
                }
            }

            // Track individual file upload progress by bytes
            xhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable && e.total > 0) {
                    if (callbacks && typeof callbacks.onProgress === 'function') {
                        callbacks.onProgress(e.loaded, e.total);
                    }
                    if (e.loaded >= e.total) {
                        notifyProcessing();
                    }
                }
            });

            // All request bytes finished transferring; waiting on server EXIF/HEIC/thumbnail processing
            xhr.upload.addEventListener('load', function() {
                notifyProcessing();
            });

            // Handle completion
            xhr.addEventListener('load', function() {
                activeXhr = null;
                if (xhr.status === 200) {
                    try {
                        const response = JSON.parse(xhr.responseText);
                        if (response.success) {
                            resolve(response.data);
                        } else {
                            const data = response.data || {};
                            const problem = new Error(data.message || 'Upload failed');
                            problem.stop = Boolean(data.stop);
                            reject(problem);
                        }
                    } catch (error) {
                        reject(new Error('The server sent an unexpected response. Please try again.'));
                    }
                } else {
                    reject(new Error(xhr.status === 413
                        ? 'This file is larger than the server accepts.'
                        : `The server could not accept this file (error ${xhr.status}).`));
                }
            });

            // Handle network errors
            xhr.addEventListener('error', function() {
                activeXhr = null;
                reject(new Error('Connection lost. Check your signal and retry.'));
            });

            // Handle timeout
            xhr.addEventListener('timeout', function() {
                activeXhr = null;
                reject(new Error('Connection timed out while uploading. Please try again.'));
            });

            // Handle cancellation
            xhr.addEventListener('abort', function() {
                activeXhr = null;
                const cancelledError = new Error('Upload was cancelled.');
                cancelledError.cancelled = true;
                reject(cancelledError);
            });

            // Configure and send the request
            xhr.open('POST', limits.ajaxUrl, true);
            xhr.timeout = getTimeoutMs(item.file);
            xhr.send(formData);
        });
    }

    function renderTerminalBanner(outcome) {
        const {
            batchTotal,
            successCount,
            remainingCount,
            cancelled,
            stopped,
            stopError,
        } = outcome;

        if (!cancelled && !stopped && remainingCount === 0 && successCount === batchTotal) {
            return {
                type: 'success',
                html: `
                    <div class="wpu-banner">
                        <div class="wpu-banner-header">
                            <span class="dashicons dashicons-yes-alt wpu-banner-icon" aria-hidden="true"></span>
                            <div class="wpu-banner-copy">
                                <p class="wpu-banner-title">Successfully uploaded ${successCount} file${successCount === 1 ? '' : 's'}</p>
                                <p class="wpu-banner-body">Thank you! ${successCount === 1 ? 'It' : 'They'} will appear in the gallery once approved.</p>
                            </div>
                        </div>
                    </div>
                `,
            };
        }

        const retryLabel = cancelled ? 'Retry Remaining' : 'Retry Failed';
        const clearLabel = cancelled ? 'Clear Selection' : 'Clear Failed';
        const actionsHtml = remainingCount > 0
            ? `
                <div class="wpu-banner-actions">
                    <button type="button" class="wpu-retry-button" data-retry-label="${escapeHtml(retryLabel)}">
                        <span class="dashicons dashicons-update" aria-hidden="true"></span>
                        <span class="wpu-retry-label">${escapeHtml(retryLabel)} (${remainingCount})</span>
                    </button>
                    <button type="button" class="wpu-clear-failed-button">${escapeHtml(clearLabel)}</button>
                </div>
            `
            : '';

        if (cancelled) {
            const title = successCount > 0
                ? `Upload cancelled — ${successCount} of ${batchTotal} files uploaded`
                : 'Upload cancelled';
            const body = successCount > 0
                ? `${successCount} file${successCount === 1 ? '' : 's'} uploaded before cancellation. ${remainingCount} unsent file${remainingCount === 1 ? '' : 's'} ${remainingCount === 1 ? 'is' : 'are'} kept below.`
                : `No files were uploaded. ${remainingCount} unsent file${remainingCount === 1 ? '' : 's'} ${remainingCount === 1 ? 'is' : 'are'} kept below.`;

            return {
                type: 'warning',
                html: `
                    <div class="wpu-banner wpu-banner-cancelled">
                        <div class="wpu-banner-header">
                            <span class="dashicons dashicons-warning wpu-banner-icon" aria-hidden="true"></span>
                            <div class="wpu-banner-copy">
                                <p class="wpu-banner-title">${escapeHtml(title)}</p>
                                <p class="wpu-banner-body">${escapeHtml(body)}</p>
                            </div>
                        </div>
                        ${actionsHtml}
                    </div>
                `,
            };
        }

        if (successCount > 0) {
            const title = `${successCount} of ${batchTotal} files uploaded`;
            const body = `Thank you! ${successCount === 1 ? 'That file' : `Those ${successCount} files`} will appear in the gallery once approved. ${remainingCount} file${remainingCount === 1 ? '' : 's'} could not be uploaded and ${remainingCount === 1 ? 'is' : 'are'} kept below.`;
            const stopHtml = stopped && stopError
                ? `<p class="wpu-banner-stop-reason">${escapeHtml(stopError)}</p>`
                : '';

            return {
                type: 'warning',
                html: `
                    <div class="wpu-banner wpu-banner-partial">
                        <div class="wpu-banner-header">
                            <span class="dashicons dashicons-warning wpu-banner-icon" aria-hidden="true"></span>
                            <div class="wpu-banner-copy">
                                <p class="wpu-banner-title">${escapeHtml(title)}</p>
                                <p class="wpu-banner-body">${escapeHtml(body)}</p>
                                ${stopHtml}
                            </div>
                        </div>
                        ${actionsHtml}
                    </div>
                `,
            };
        }

        const title = stopped
            ? 'Upload stopped'
            : `0 of ${batchTotal} files uploaded`;
        const body = stopped && stopError
            ? `${stopError} ${remainingCount} file${remainingCount === 1 ? '' : 's'} ${remainingCount === 1 ? 'was' : 'were'} not sent and ${remainingCount === 1 ? 'is' : 'are'} kept below.`
            : `None of the ${batchTotal} file${batchTotal === 1 ? '' : 's'} could be uploaded. Check the reasons below and retry.`;

        return {
            type: 'error',
            html: `
                <div class="wpu-banner wpu-banner-failed">
                    <div class="wpu-banner-header">
                        <span class="dashicons dashicons-dismiss wpu-banner-icon" aria-hidden="true"></span>
                        <div class="wpu-banner-copy">
                            <p class="wpu-banner-title">${escapeHtml(title)}</p>
                            <p class="wpu-banner-body">${escapeHtml(body)}</p>
                        </div>
                    </div>
                    ${actionsHtml}
                </div>
            `,
        };
    }

    async function runUploadBatch() {
        if (isUploading) {
            return;
        }

        // Fallback: if queue wasn't populated yet (e.g. files set directly on input)
        if (queue.length === 0 && fileInput[0] && fileInput[0].files && fileInput[0].files.length > 0) {
            setQueueFromFiles(fileInput[0].files);
        }

        const uploaderName = $('#uploader_name').val();
        const codeInput = form.find('[name="aisle_album_code"]');

        // Validate
        if (queue.length === 0) {
            showMessage('Please select at least one file to upload.', 'error');
            return;
        }

        if (!uploaderName || uploaderName.trim() === '') {
            showMessage('Please enter your name.', 'error');
            return;
        }

        if (codeInput.length && codeInput.prop('required') && (!codeInput.val() || codeInput.val().trim() === '')) {
            showMessage('Please enter the event access code.', 'error');
            return;
        }

        cancelRequested = false;
        setFormLocked(true);
        window.addEventListener('beforeunload', handleBeforeUnload);

        const batchItems = queue.slice();
        const batchTotal = batchItems.length;
        const totalWeight = batchItems.reduce((sum, item) => sum + Math.max(item.file.size, 1), 0);
        const displayTotalBytes = batchItems.reduce((sum, item) => sum + item.file.size, 0);

        // Reset item states for this batch attempt
        batchItems.forEach(item => {
            item.state = 'pending';
            item.error = '';
        });
        renderFileList();

        showMessage(createProgressBar(), 'info');
        updateProgress(
            0,
            'Starting upload...',
            `Preparing ${batchTotal} file${batchTotal === 1 ? '' : 's'} (${formatFileSize(displayTotalBytes)})`,
            false
        );

        let successCount = 0;
        let completedWeight = 0;
        let displayCompletedBytes = 0;
        let stopped = false;
        let stopError = '';

        try {
            for (let i = 0; i < batchItems.length; i++) {
                if (cancelRequested) {
                    break;
                }

                const item = batchItems[i];
                const fileIndex = i + 1;
                const itemWeight = Math.max(item.file.size, 1);

                const sizeProblem = getSizeProblem(item.file);
                if (sizeProblem) {
                    item.state = 'failed';
                    item.error = sizeProblem;
                    completedWeight += itemWeight;
                    displayCompletedBytes += item.file.size;
                    continue;
                }

                item.state = 'uploading';
                const startPercent = Math.min(99, (completedWeight / totalWeight) * 100);
                updateProgress(
                    startPercent,
                    `Uploading file ${fileIndex} of ${batchTotal}`,
                    `Current: ${item.file.name}`,
                    false
                );

                try {
                    await uploadFile(item, uploaderName, {
                        onProgress: (loaded, total) => {
                            const fraction = total > 0 ? Math.min(1, loaded / total) : 0;
                            const weightedSent = completedWeight + itemWeight * fraction;
                            const overallPercent = Math.min(99, (weightedSent / totalWeight) * 100);
                            const displaySent = Math.min(
                                displayTotalBytes,
                                Math.round(displayCompletedBytes + item.file.size * fraction)
                            );
                            updateProgress(
                                overallPercent,
                                `Uploading file ${fileIndex} of ${batchTotal} (${formatFileSize(displaySent)} / ${formatFileSize(displayTotalBytes)})`,
                                `Current: ${item.file.name}`,
                                false
                            );
                        },
                        onProcessing: () => {
                            item.state = 'processing';
                            const weightedSent = completedWeight + itemWeight;
                            const overallPercent = Math.min(99, (weightedSent / totalWeight) * 100);
                            updateProgress(
                                overallPercent,
                                `Processing on server... (file ${fileIndex} of ${batchTotal})`,
                                `Processing: ${item.file.name}`,
                                true
                            );
                        },
                    });

                    item.state = 'succeeded';
                    successCount++;
                    completedWeight += itemWeight;
                    displayCompletedBytes += item.file.size;

                    const afterPercent = Math.min(99, (completedWeight / totalWeight) * 100);
                    updateProgress(
                        afterPercent,
                        `Uploaded ${successCount} of ${batchTotal} file${batchTotal === 1 ? '' : 's'}`,
                        `Completed: ${item.file.name}`,
                        false
                    );
                } catch (error) {
                    if (error.cancelled || cancelRequested) {
                        item.state = 'cancelled';
                        item.error = '';
                        cancelRequested = true;
                        break;
                    }

                    if (error.stop) {
                        item.state = 'failed';
                        item.error = stripFilenamePrefix(error.message, item.file.name);
                        stopError = error.message;
                        stopped = true;
                        break;
                    }

                    item.state = 'failed';
                    item.error = stripFilenamePrefix(error.message, item.file.name);
                    completedWeight += itemWeight;
                    displayCompletedBytes += item.file.size;
                }
            }

            // Remove only succeeded files; keep failed, cancelled, and unsent files
            queue = queue.filter(item => item.state !== 'succeeded');
            syncFileInput();

            const allSucceeded = !cancelRequested && !stopped && queue.length === 0 && successCount === batchTotal;
            if (allSucceeded) {
                updateProgress(
                    100,
                    'Upload complete!',
                    `Processed ${batchTotal} file${batchTotal === 1 ? '' : 's'}`,
                    false
                );
                await new Promise(resolve => setTimeout(resolve, 350));
            }

            const banner = renderTerminalBanner({
                batchTotal,
                successCount,
                remainingCount: queue.length,
                cancelled: cancelRequested,
                stopped,
                stopError,
            });
            showMessage(banner.html, banner.type);
        } catch (error) {
            showMessage('Upload process failed. Please try again.', 'error');
        } finally {
            activeXhr = null;
            window.removeEventListener('beforeunload', handleBeforeUnload);
            setFormLocked(false);
            renderFileList();
        }
    }

    // Handle form submission
    form.on('submit', function(e) {
        e.preventDefault();
        runUploadBatch();
    });
});
