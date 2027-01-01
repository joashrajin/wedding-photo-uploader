jQuery(document).ready(function($) {
    const form = $('#wedding-photo-form');
    const submitButton = $('#submit-photos');
    const messagesDiv = $('#upload-messages');
    const fileInput = $('#photo_upload');
    const dragDropArea = $('.drag-drop-area');
    const stagedContainer = $('#wpu-staged-media');
    const limits = window.aisleAlbum || {};
    const buttonText = submitButton.text();
    const maxFiles = Number(limits.maxFiles) > 0 ? Number(limits.maxFiles) : 200;

    let stagedFiles = [];
    let nextFileId = 1;
    let isUploading = false;

    // Escape a string for safe insertion into HTML (prevents DOM-based XSS from
    // attacker-controlled values such as File.name).
    function escapeHtml(str) {
        return $('<div>').text(str == null ? '' : String(str)).html();
    }

    function getFileKey(file) {
        return `${file.name}::${file.size}::${file.lastModified}`;
    }

    function isVideoFile(file) {
        return (file.type && file.type.startsWith('video/'))
            || /\.(mp4|mov|avi|mkv|webm)$/i.test(file.name);
    }

    function isNonRenderableImage(file) {
        return /\.(heic|heif)$/i.test(file.name)
            || file.type === 'image/heic'
            || file.type === 'image/heif';
    }

    function isRenderableImage(file) {
        if (isVideoFile(file) || isNonRenderableImage(file)) {
            return false;
        }
        return (file.type && file.type.startsWith('image/'))
            || /\.(jpe?g|png|gif|webp)$/i.test(file.name);
    }

    function getFileExtension(name) {
        const match = /\.([^.]+)$/.exec(name || '');
        return match ? match[1].toUpperCase() : 'FILE';
    }

    function revokeItemUrl(item) {
        if (item && item.objectUrl) {
            URL.revokeObjectURL(item.objectUrl);
            item.objectUrl = null;
        }
    }

    function clearStagedFiles() {
        stagedFiles.forEach(revokeItemUrl);
        stagedFiles = [];
        fileInput.val('');
        renderStagedFiles();
    }

    function removeStagedFile(fileId) {
        const index = stagedFiles.findIndex(item => item.id === fileId);
        if (index === -1) {
            return;
        }
        revokeItemUrl(stagedFiles[index]);
        stagedFiles.splice(index, 1);
        renderStagedFiles();
    }

    function addFiles(fileList) {
        if (isUploading || !fileList || fileList.length === 0) {
            return;
        }

        const incoming = Array.from(fileList);
        const existingKeys = new Set(stagedFiles.map(item => item.key));
        let addedCount = 0;
        let skippedLimit = 0;

        for (let i = 0; i < incoming.length; i++) {
            const file = incoming[i];
            const key = getFileKey(file);

            if (existingKeys.has(key)) {
                continue;
            }

            if (stagedFiles.length >= maxFiles) {
                skippedLimit++;
                continue;
            }

            existingKeys.add(key);
            const isVideo = isVideoFile(file);
            const renderable = isRenderableImage(file);
            const objectUrl = renderable ? URL.createObjectURL(file) : null;

            stagedFiles.push({
                id: nextFileId++,
                file,
                key,
                objectUrl,
                isVideo,
                isRenderableImage: renderable,
                sizeProblem: getSizeProblem(file),
            });
            addedCount++;
        }

        renderStagedFiles();

        if (skippedLimit > 0) {
            showMessage(
                escapeHtml(`You can select up to ${maxFiles} file${maxFiles === 1 ? '' : 's'} at a time. ${skippedLimit} additional file${skippedLimit === 1 ? ' was' : 's were'} not added.`),
                'info'
            );
        } else if (addedCount > 0 && messagesDiv.hasClass('error')) {
            messagesDiv.hide().removeClass('error success info').empty();
        }
    }

    function renderPlaceholderInner(item) {
        if (item.isVideo) {
            return `
                <span class="wpu-video-badge" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false">
                        <path d="M8 5.14v14l11-7-11-7z" />
                    </svg>
                </span>
            `;
        }

        const extLabel = escapeHtml(getFileExtension(item.file.name));
        return `
            <span class="wpu-placeholder-icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                    <rect x="3" y="4" width="18" height="16" rx="2" />
                    <circle cx="8.5" cy="9.5" r="1.5" />
                    <path d="m21 15-5-5L5 20" />
                </svg>
            </span>
            <span class="wpu-placeholder-ext">${extLabel}</span>
        `;
    }

    function renderStagedFiles() {
        if (stagedFiles.length === 0) {
            dragDropArea.removeClass('is-compact');
            stagedContainer.empty().prop('hidden', true);
            return;
        }

        dragDropArea.addClass('is-compact');

        const totalBytes = stagedFiles.reduce((sum, item) => sum + item.file.size, 0);
        const countLabel = `${stagedFiles.length} file${stagedFiles.length === 1 ? '' : 's'} selected \u00b7 ${formatFileSize(totalBytes)}`;
        const disabledAttr = isUploading ? ' disabled' : '';

        const cardsHtml = stagedFiles.map(item => {
            const safeName = escapeHtml(item.file.name);
            const safeSize = escapeHtml(formatFileSize(item.file.size));
            const safeProblem = item.sizeProblem ? escapeHtml(item.sizeProblem) : '';
            const cardClasses = ['wpu-thumb-card'];
            const mediaClasses = ['wpu-thumb-media'];

            if (item.sizeProblem) {
                cardClasses.push('is-oversized');
            }

            let mediaInner = '';
            if (item.objectUrl) {
                mediaInner = `<img class="wpu-thumb-img" src="${item.objectUrl}" alt="${safeName}" data-file-id="${item.id}" loading="lazy">`;
            } else if (item.isVideo) {
                mediaClasses.push('is-video');
                mediaInner = renderPlaceholderInner(item);
            } else {
                mediaClasses.push('is-placeholder');
                mediaInner = renderPlaceholderInner(item);
            }

            const warningBadge = item.sizeProblem
                ? `<span class="wpu-size-badge" title="${safeProblem}">Too large</span>`
                : '';

            const warningText = item.sizeProblem
                ? `<p class="wpu-thumb-warning" role="alert">${safeProblem}</p>`
                : '';

            return `
                <div class="${cardClasses.join(' ')}" data-file-id="${item.id}">
                    <div class="${mediaClasses.join(' ')}">
                        ${mediaInner}
                        ${warningBadge}
                        <button type="button" class="wpu-thumb-remove" data-file-id="${item.id}" aria-label="Remove ${safeName}"${disabledAttr}>
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                                <path d="M6 18 18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>
                    <p class="wpu-thumb-caption" title="${safeName}">${safeName} &middot; ${safeSize}</p>
                    ${warningText}
                </div>
            `;
        }).join('');

        const addMoreTile = stagedFiles.length < maxFiles
            ? `
                <div class="wpu-thumb-card wpu-add-more-wrap">
                    <button type="button" class="wpu-add-more-tile"${disabledAttr}>
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                            <path d="M12 4.5v15m7.5-7.5h-15" />
                        </svg>
                        <span>Add more</span>
                    </button>
                </div>
            `
            : '';

        stagedContainer
            .html(`
                <div class="wpu-staged-header">
                    <span class="wpu-staged-summary">${escapeHtml(countLabel)}</span>
                    <button type="button" class="wpu-clear-all"${disabledAttr}>Clear all</button>
                </div>
                <div class="wpu-thumb-grid">
                    ${cardsHtml}
                    ${addMoreTile}
                </div>
            `)
            .prop('hidden', false);

        // Fall back to a placeholder card if the browser fails to decode an image preview.
        stagedContainer.find('.wpu-thumb-img').on('error', function() {
            const img = $(this);
            const fileId = Number(img.data('fileId'));
            const item = stagedFiles.find(entry => entry.id === fileId);
            if (!item) {
                return;
            }
            revokeItemUrl(item);
            item.isRenderableImage = false;
            const mediaBox = img.closest('.wpu-thumb-media');
            img.remove();
            mediaBox.addClass('is-placeholder').prepend(renderPlaceholderInner(item));
        });
    }

    function setQueueControlsDisabled(disabled) {
        fileInput.prop('disabled', disabled);
        dragDropArea.toggleClass('is-disabled', disabled);
        stagedContainer.find('.wpu-thumb-remove, .wpu-clear-all, .wpu-add-more-tile').prop('disabled', disabled);
    }

    // Handle drag and drop on the drop bar
    dragDropArea.on('dragenter dragover', function(e) {
        e.preventDefault();
        e.stopPropagation();
        if (!isUploading) {
            $(this).addClass('dragging');
        }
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

        const files = e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.files;
        addFiles(files);
    });

    // Handle file selection via input, then reset so the same file can be re-picked later
    fileInput.on('change', function() {
        const files = Array.from(this.files || []);
        addFiles(files);
        fileInput.val('');
    });

    // Delegated handlers for staged queue actions
    stagedContainer.on('click', '.wpu-thumb-remove', function() {
        if (isUploading) {
            return;
        }
        const fileId = Number($(this).data('fileId'));
        removeStagedFile(fileId);
    });

    stagedContainer.on('click', '.wpu-clear-all', function() {
        if (isUploading) {
            return;
        }
        clearStagedFiles();
    });

    stagedContainer.on('click', '.wpu-add-more-tile', function() {
        if (isUploading) {
            return;
        }
        fileInput.trigger('click');
    });

    // Release any remaining blob URLs on page unload
    $(window).on('beforeunload', function() {
        stagedFiles.forEach(revokeItemUrl);
    });

    function formatFileSize(bytes) {
        if (bytes === 0) return '0 Bytes';
        const k = 1024;
        const sizes = ['Bytes', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    }

    // Explain why a file is too large, or return '' if it is not. Checking here
    // saves guests from sending a large file only to have it refused.
    function getSizeProblem(file) {
        const isVideo = isVideoFile(file);
        const max = isVideo ? limits.maxVideoBytes : limits.maxPhotoBytes;
        return file.size > max
            ? `This file is too large. The limit for ${isVideo ? 'videos' : 'photos'} is ${formatFileSize(max)}.`
            : '';
    }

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
                </div>
            </div>
        `;
    }

    // Update progress bar
    function updateProgress(percent, status, currentFile = '') {
        $('.wpu-progress-fill').css('width', percent + '%');
        $('.wpu-progress-percent').text(Math.round(percent) + '%');
        $('.wpu-progress-status').text(status);
        if (currentFile) {
            $('.wpu-current-file').text(currentFile);
        }
    }

    // Upload single file with progress tracking
    function uploadFile(file, uploaderName, fileIndex, totalFiles) {
        return new Promise((resolve, reject) => {
            const formData = new FormData();
            formData.append('action', 'aisle_album_upload');
            formData.append('aisle_album_nonce', form.find('[name="aisle_album_nonce"]').val());
            formData.append('uploader_name', uploaderName);
            // The access code, if the form asks for one, and a field only spam fills in.
            form.find('[name="aisle_album_code"], [name="aisle_album_extra"]').each(function() {
                formData.append(this.name, this.value);
            });
            formData.append('photo_upload[]', file);

            const xhr = new XMLHttpRequest();
            
            // Track individual file upload progress
            xhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable) {
                    const filePercent = (e.loaded / e.total) * 100;
                    const overallPercent = ((fileIndex - 1) / totalFiles) * 100 + (filePercent / totalFiles);
                    
                    updateProgress(
                        overallPercent,
                        `Uploading file ${fileIndex} of ${totalFiles}`,
                        `Current: ${file.name}`
                    );
                }
            });

            // Handle completion
            xhr.addEventListener('load', function() {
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

            // Handle errors
            xhr.addEventListener('error', function() {
                reject(new Error('The connection was lost. Please check your internet connection and try again.'));
            });

            xhr.addEventListener('abort', function() {
                reject(new Error('Upload was cancelled'));
            });

            // Send the request
            xhr.open('POST', limits.ajaxUrl, true);
            xhr.send(formData);
        });
    }

    // Handle form submission with individual file progress tracking
    form.on('submit', async function(e) {
        e.preventDefault();
        
        // Get form data
        const uploaderName = $('#uploader_name').val();
        // Snapshot the staged queue so clearing after upload does not affect the loop.
        const files = stagedFiles.map(item => item.file);
        
        // Validate
        if (files.length === 0) {
            showMessage('Please select at least one file to upload.', 'error');
            return;
        }

        if (!uploaderName || uploaderName.trim() === '') {
            showMessage('Please enter your name.', 'error');
            return;
        }

        // Disable form and queue controls during upload
        isUploading = true;
        submitButton.prop('disabled', true).text('Uploading...');
        setQueueControlsDisabled(true);
        
        // Show progress bar
        showMessage(createProgressBar(), 'info');
        updateProgress(0, 'Starting upload...', `Preparing ${files.length} file${files.length > 1 ? 's' : ''}`);

        const failures = [];
        let successCount = 0;

        try {
            // Upload files one by one
            for (let i = 0; i < files.length; i++) {
                const file = files[i];
                const fileIndex = i + 1;

                updateProgress(
                    (i / files.length) * 100,
                    `Uploading file ${fileIndex} of ${files.length}`,
                    `Preparing: ${file.name}`
                );

                const sizeProblem = getSizeProblem(file);
                if (sizeProblem) {
                    failures.push(`${file.name}: ${sizeProblem}`);
                    continue;
                }

                try {
                    await uploadFile(file, uploaderName, fileIndex, files.length);
                    successCount++;
                } catch (error) {
                    if (error.stop) {
                        // Not about this file: the others would fail in the same way.
                        const left = files.length - i;
                        failures.push(error.message + (files.length > 1 ? ` (${left} file${left > 1 ? 's' : ''} not sent)` : ''));
                        break;
                    }
                    // Server messages already start with the file name.
                    failures.push(error.message.includes(': ') ? error.message : `${file.name}: ${error.message}`);
                }
            }

            updateProgress(100, 'Upload complete!', `Processed ${files.length} file${files.length > 1 ? 's' : ''}`);

            // Show final results after a brief pause
            await new Promise(resolve => setTimeout(resolve, 600));

            let message = '';
            if (successCount > 0) {
                message += `<p>Successfully uploaded ${successCount} file${successCount > 1 ? 's' : ''}. Thank you! They will appear in the gallery once approved.</p>`;
            }
            if (failures.length > 0) {
                // escapeHtml: file names are user-controlled.
                message += '<p>Some files could not be uploaded:</p>'
                    + `<ul>${failures.map(failure => `<li>${escapeHtml(failure)}</li>`).join('')}</ul>`;
            }
            showMessage(message, failures.length === 0 ? 'success' : (successCount > 0 ? 'info' : 'error'));

            if (successCount > 0) {
                clearStagedFiles();
            }

        } catch (error) {
            showMessage('Upload process failed. Please try again.', 'error');
        } finally {
            // Re-enable button and queue controls
            isUploading = false;
            submitButton.prop('disabled', false).text(buttonText);
            setQueueControlsDisabled(false);
        }
    });

    function showMessage(message, type) {
        messagesDiv
            .removeClass('error success info')
            .addClass(type)
            .html(message)
            .show();
    }
});
