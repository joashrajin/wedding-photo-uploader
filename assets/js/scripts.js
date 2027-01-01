jQuery(document).ready(function($) {
    const form = $('#wedding-photo-form');
    const submitButton = $('#submit-photos');
    const progressDiv = $('#upload-progress');
    const messagesDiv = $('#upload-messages');
    const errorsDiv = $('#upload-errors');
    const nameInput = $('#uploader_name');
    const accessCodeInput = form.find('[name="aisle_album_code"]');
    const fileInput = $('#photo_upload');
    const dragDropArea = $('.drag-drop-area');
    const dragDropMessage = $('.drag-drop-message');
    const limits = window.aisleAlbum;
    const buttonText = submitButton.text();
    const ANNOUNCE_INTERVAL_MS = 2000;

    // Use accessible custom validation when JavaScript is active while keeping
    // native `required` attributes in the HTML for semantics and no-JS fallback.
    form.attr('novalidate', 'novalidate');

    // Escape a string for safe insertion into HTML (prevents DOM-based XSS from
    // attacker-controlled values such as File.name).
    function escapeHtml(str) {
        return $('<div>').text(str == null ? '' : String(str)).html();
    }

    function addDescribedBy(field, id) {
        if (!field || !field.length) {
            return;
        }
        const existing = (field.attr('aria-describedby') || '').trim();
        const ids = existing ? existing.split(/\s+/) : [];
        if (!ids.includes(id)) {
            ids.push(id);
            field.attr('aria-describedby', ids.join(' '));
        }
    }

    function removeDescribedBy(field, id) {
        if (!field || !field.length) {
            return;
        }
        const existing = (field.attr('aria-describedby') || '').trim();
        if (!existing) {
            return;
        }
        const remaining = existing.split(/\s+/).filter(item => item !== id);
        if (remaining.length > 0) {
            field.attr('aria-describedby', remaining.join(' '));
        } else {
            field.removeAttr('aria-describedby');
        }
    }

    function clearFieldError(field) {
        if (!field || !field.length) {
            return;
        }
        field.removeAttr('aria-invalid');
        removeDescribedBy(field, 'upload-errors');
    }

    function clearErrorAlert() {
        errorsDiv.removeClass('error').empty();
    }

    function clearErrorAlertIfNoInvalidFields() {
        if (form.find('[aria-invalid="true"]').length === 0) {
            clearErrorAlert();
        }
    }

    function clearAllFieldErrors() {
        clearFieldError(nameInput);
        clearFieldError(accessCodeInput);
        clearFieldError(fileInput);
        clearErrorAlert();
    }

    function showStatus(message, type) {
        clearErrorAlert();
        messagesDiv
            .removeClass('error success info')
            .addClass(type)
            .html(message);
    }

    function showError(message, invalidField = null) {
        messagesDiv.removeClass('error success info').empty();
        clearAllFieldErrors();
        errorsDiv.addClass('error').html(message);

        if (invalidField && invalidField.length) {
            invalidField.attr('aria-invalid', 'true');
            addDescribedBy(invalidField, 'upload-errors');
            invalidField[0].focus();
        }
    }

    nameInput.on('input', function() {
        if (nameInput.attr('aria-invalid') === 'true') {
            clearFieldError(nameInput);
            clearErrorAlertIfNoInvalidFields();
        }
    });

    accessCodeInput.on('input', function() {
        if (accessCodeInput.attr('aria-invalid') === 'true') {
            clearFieldError(accessCodeInput);
            clearErrorAlertIfNoInvalidFields();
        }
    });

    // Handle drag and drop
    dragDropArea.on('dragenter dragover', function(e) {
        e.preventDefault();
        e.stopPropagation();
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
        
        const files = e.originalEvent.dataTransfer.files;
        fileInput[0].files = files;
        clearFieldError(fileInput);
        clearErrorAlertIfNoInvalidFields();
        updateFileList(files);
    });

    // Handle file selection via input
    fileInput.on('change', function() {
        clearFieldError(fileInput);
        clearErrorAlertIfNoInvalidFields();
        updateFileList(this.files);
    });

    function updateFileList(files) {
        let fileList = '';
        
        for (let i = 0; i < files.length; i++) {
            const file = files[i];
            const fileSize = formatFileSize(file.size);
            // Escape file.name — it is user-controlled and injected into HTML below.
            fileList += `
                <div class="selected-file">
                    <span class="file-name">${escapeHtml(file.name)}</span>
                    <span class="file-size">${escapeHtml(fileSize)}</span>
                </div>
            `;
        }
        
        $('.selected-files').remove();
        if (fileList) {
            dragDropMessage.hide();
            dragDropArea.append(`
                <div class="selected-files">
                    ${fileList}
                    <button type="button" class="clear-files">Clear Selection</button>
                </div>
            `);
        } else {
            dragDropMessage.show();
        }

        // Add clear button functionality
        $('.clear-files').on('click', function() {
            fileInput.val('');
            $('.selected-files').remove();
            dragDropMessage.show();
            clearFieldError(fileInput);
            clearErrorAlertIfNoInvalidFields();
        });
    }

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
        const isVideo = file.type.startsWith('video/') || /\.(mp4|mov|avi|mkv|webm)$/i.test(file.name);
        const max = isVideo ? limits.maxVideoBytes : limits.maxPhotoBytes;
        return file.size > max
            ? `This file is too large. The limit for ${isVideo ? 'videos' : 'photos'} is ${formatFileSize(max)}.`
            : '';
    }

    // Create progress bar HTML
    function createProgressBar() {
        return `
            <div class="wpu-progress-container">
                <div class="wpu-progress-bar" role="progressbar" aria-label="Upload progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-valuetext="0%, preparing upload">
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
        const clampedPercent = Math.min(100, Math.max(0, percent));
        const roundedPercent = Math.round(clampedPercent);
        $('.wpu-progress-fill').css('width', clampedPercent + '%');
        $('.wpu-progress-percent').text(roundedPercent + '%');
        $('.wpu-progress-status').text(status);
        $('.wpu-progress-bar')
            .attr('aria-valuenow', String(roundedPercent))
            .attr('aria-valuetext', `${roundedPercent}%, ${status}`);
        if (currentFile) {
            $('.wpu-current-file').text(currentFile);
        }
    }

    // Upload single file with progress tracking
    function uploadFile(file, uploaderName, fileIndex, totalFiles, onProgress) {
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
                    if (onProgress) {
                        onProgress(overallPercent, fileIndex, totalFiles);
                    }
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
        clearAllFieldErrors();
        
        // Get form data
        const uploaderName = nameInput.val();
        // Copy the list: clearing the input below would empty the original.
        const files = Array.from(fileInput[0].files);
        
        // Validate
        if (files.length === 0) {
            showError('Please select at least one file to upload.', fileInput);
            return;
        }

        if (!uploaderName || uploaderName.trim() === '') {
            showError('Please enter your name.', nameInput);
            return;
        }

        if (accessCodeInput.length && accessCodeInput.prop('required') && (!accessCodeInput.val() || accessCodeInput.val().trim() === '')) {
            showError('Please enter the event access code.', accessCodeInput);
            return;
        }

        // Disable form during upload
        submitButton.prop('disabled', true).text('Uploading...');
        
        // Mount progress bar in the non-live progress container
        progressDiv.html(createProgressBar()).prop('hidden', false);
        updateProgress(0, 'Starting upload...', `Preparing ${files.length} file${files.length > 1 ? 's' : ''}`);

        // Throttle live-region announcements to upload start, file transitions
        // or 25% milestones (at most once every 2 seconds), and completion.
        let lastAnnouncementTime = Date.now();
        let lastAnnouncedMilestone = 0;
        let lastAnnouncedFileIndex = 1;

        showStatus(
            `Starting upload of ${files.length} file${files.length > 1 ? 's' : ''}...`,
            'info'
        );

        function maybeAnnounceProgress(overallPercent, fileIndex, totalFiles) {
            const clampedPercent = Math.min(100, Math.max(0, overallPercent));
            const milestone = Math.floor(clampedPercent / 25) * 25;
            const isNewFile = fileIndex !== lastAnnouncedFileIndex;
            const isNewMilestone = milestone >= 25 && milestone < 100 && milestone > lastAnnouncedMilestone;
            const now = Date.now();

            if ((isNewFile || isNewMilestone) && (now - lastAnnouncementTime >= ANNOUNCE_INTERVAL_MS)) {
                lastAnnouncementTime = now;
                if (milestone > lastAnnouncedMilestone) {
                    lastAnnouncedMilestone = milestone;
                }
                lastAnnouncedFileIndex = fileIndex;
                showStatus(
                    `Uploading file ${fileIndex} of ${totalFiles} (${Math.round(clampedPercent)}%)`,
                    'info'
                );
            }
        }

        const failures = [];
        let successCount = 0;

        try {
            // Upload files one by one
            for (let i = 0; i < files.length; i++) {
                const file = files[i];
                const fileIndex = i + 1;
                const fileStartPercent = (i / files.length) * 100;

                updateProgress(
                    fileStartPercent,
                    `Uploading file ${fileIndex} of ${files.length}`,
                    `Preparing: ${file.name}`
                );
                maybeAnnounceProgress(fileStartPercent, fileIndex, files.length);

                const sizeProblem = getSizeProblem(file);
                if (sizeProblem) {
                    failures.push(`${file.name}: ${sizeProblem}`);
                    continue;
                }

                try {
                    await uploadFile(file, uploaderName, fileIndex, files.length, maybeAnnounceProgress);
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
            progressDiv.prop('hidden', true).empty();

            let message = '';
            if (successCount > 0) {
                message += `<p>Successfully uploaded ${successCount} file${successCount > 1 ? 's' : ''}. Thank you! They will appear in the gallery once approved.</p>`;
            }
            if (failures.length > 0) {
                // escapeHtml: file names are user-controlled.
                message += '<p>Some files could not be uploaded:</p>'
                    + `<ul>${failures.map(failure => `<li>${escapeHtml(failure)}</li>`).join('')}</ul>`;
            }

            if (failures.length === 0) {
                showStatus(message, 'success');
            } else {
                // Route both partial and full upload failures once through #upload-errors
                // without double-announcing in #upload-messages.
                showError(message);
            }

            if (successCount > 0) {
                fileInput.val('');
                updateFileList([]);
            }

        } catch (error) {
            progressDiv.prop('hidden', true).empty();
            showError('Upload process failed. Please try again.');
        } finally {
            // Re-enable button
            submitButton.prop('disabled', false).text(buttonText);
        }
    });
});
