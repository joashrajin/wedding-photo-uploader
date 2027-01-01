jQuery(document).ready(function($) {
    const form = $('#wedding-photo-form');
    const submitButton = $('#submit-photos');
    const messagesDiv = $('#upload-messages');
    const fileInput = $('#photo_upload');
    const dragDropArea = $('.drag-drop-area');
    const dragDropMessage = $('.drag-drop-message');
    const limits = window.aisleAlbum;
    const buttonText = submitButton.text();
    const MAX_CONCURRENT_UPLOADS = 3;

    // Escape a string for safe insertion into HTML (prevents DOM-based XSS from
    // attacker-controlled values such as File.name).
    function escapeHtml(str) {
        return $('<div>').text(str == null ? '' : String(str)).html();
    }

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
        updateFileList(files);
    });

    // Handle file selection via input
    fileInput.on('change', function() {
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
    function uploadFile(file, uploaderName, options = {}) {
        const { onProgress, activeXhrs } = options;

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
            const cleanup = () => {
                if (activeXhrs) {
                    activeXhrs.delete(xhr);
                }
            };

            // Track individual file upload progress
            xhr.upload.addEventListener('progress', function(e) {
                if (e.lengthComputable && e.total > 0 && typeof onProgress === 'function') {
                    const fileLoaded = Math.min(file.size || 0, (e.loaded / e.total) * (file.size || 0));
                    onProgress(fileLoaded);
                }
            });

            // Handle completion
            xhr.addEventListener('load', function() {
                cleanup();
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
                cleanup();
                reject(new Error('The connection was lost. Please check your internet connection and try again.'));
            });

            xhr.addEventListener('abort', function() {
                cleanup();
                const problem = new Error('Upload was cancelled');
                problem.aborted = true;
                reject(problem);
            });

            // Send the request
            xhr.open('POST', limits.ajaxUrl, true);
            if (activeXhrs) {
                activeXhrs.add(xhr);
            }
            xhr.send(formData);
        });
    }

    // Handle form submission with bounded concurrent uploads and byte-based progress tracking
    form.on('submit', async function(e) {
        e.preventDefault();
        
        // Get form data
        const uploaderName = $('#uploader_name').val();
        // Copy the list: clearing the input below would empty the original.
        const files = Array.from(fileInput[0].files);
        
        // Validate
        if (files.length === 0) {
            showMessage('Please select at least one file to upload.', 'error');
            return;
        }

        if (!uploaderName || uploaderName.trim() === '') {
            showMessage('Please enter your name.', 'error');
            return;
        }

        // Disable form during upload
        submitButton.prop('disabled', true).text('Uploading...');
        
        // Show progress bar
        showMessage(createProgressBar(), 'info');
        updateProgress(0, 'Starting upload...', `Preparing ${files.length} file${files.length > 1 ? 's' : ''}`);

        const failures = [];
        const validFiles = [];
        let successCount = 0;

        try {
            // Pre-validate all selected files before starting network requests.
            for (let i = 0; i < files.length; i++) {
                const file = files[i];
                const sizeProblem = getSizeProblem(file);
                if (sizeProblem) {
                    failures.push(`${file.name}: ${sizeProblem}`);
                } else {
                    validFiles.push(file);
                }
            }

            if (validFiles.length > 0) {
                const totalValid = validFiles.length;
                const totalBytes = validFiles.reduce((sum, file) => sum + (file.size || 0), 0);
                const uploadedBytes = new Array(totalValid).fill(0);
                const activeFileNames = new Map();
                const activeXhrs = new Set();

                let nextIndex = 0;
                let settledCount = 0;
                let maxPercent = 0;
                let stopped = false;
                let stopErrorMessage = null;

                const renderBatchProgress = () => {
                    if (stopped) {
                        return;
                    }

                    let rawPercent;
                    if (totalBytes > 0) {
                        let totalLoaded = 0;
                        for (let i = 0; i < uploadedBytes.length; i++) {
                            totalLoaded += uploadedBytes[i];
                        }
                        rawPercent = Math.min(100, (totalLoaded / totalBytes) * 100);
                    } else {
                        rawPercent = (settledCount / totalValid) * 100;
                    }

                    if (rawPercent > maxPercent) {
                        maxPercent = rawPercent;
                    }

                    const activeCount = activeFileNames.size;
                    const status = activeCount > 0
                        ? `Uploading (${settledCount} of ${totalValid} complete, ${activeCount} active)`
                        : `Completed ${settledCount} of ${totalValid} file${totalValid === 1 ? '' : 's'}`;
                    const details = activeCount > 0
                        ? `Active: ${Array.from(activeFileNames.values()).join(', ')}`
                        : `Processed ${settledCount} of ${totalValid} file${totalValid === 1 ? '' : 's'}`;

                    updateProgress(maxPercent, status, details);
                };

                const abortActiveUploads = () => {
                    for (const xhr of Array.from(activeXhrs)) {
                        xhr.abort();
                    }
                };

                const runWorker = async () => {
                    while (!stopped && nextIndex < totalValid) {
                        const fileIndex = nextIndex++;
                        const file = validFiles[fileIndex];
                        activeFileNames.set(fileIndex, file.name);
                        renderBatchProgress();

                        try {
                            await uploadFile(file, uploaderName, {
                                activeXhrs,
                                onProgress(loadedBytes) {
                                    if (stopped) {
                                        return;
                                    }
                                    if (loadedBytes > uploadedBytes[fileIndex]) {
                                        uploadedBytes[fileIndex] = loadedBytes;
                                    }
                                    renderBatchProgress();
                                },
                            });

                            activeFileNames.delete(fileIndex);
                            uploadedBytes[fileIndex] = file.size || 0;
                            settledCount++;
                            successCount++;
                            renderBatchProgress();
                        } catch (error) {
                            activeFileNames.delete(fileIndex);

                            if (error.stop) {
                                if (!stopped) {
                                    stopped = true;
                                    stopErrorMessage = error.message;
                                    abortActiveUploads();
                                }
                                return;
                            }

                            if (stopped || error.aborted) {
                                return;
                            }

                            uploadedBytes[fileIndex] = file.size || 0;
                            settledCount++;
                            // Server messages already start with the file name.
                            failures.push(error.message.includes(': ') ? error.message : `${file.name}: ${error.message}`);
                            renderBatchProgress();
                        }
                    }
                };

                const workerCount = Math.min(MAX_CONCURRENT_UPLOADS, totalValid);
                const workers = [];
                for (let w = 0; w < workerCount; w++) {
                    workers.push(runWorker());
                }

                await Promise.all(workers);

                if (stopped) {
                    const unsentCount = totalValid - settledCount;
                    failures.push(
                        stopErrorMessage + (files.length > 1 ? ` (${unsentCount} file${unsentCount > 1 ? 's' : ''} not sent)` : '')
                    );
                } else {
                    updateProgress(100, 'Upload complete!', `Processed ${files.length} file${files.length > 1 ? 's' : ''}`);
                }
            }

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
                fileInput.val('');
                updateFileList([]);
            }

        } catch (error) {
            showMessage('Upload process failed. Please try again.', 'error');
        } finally {
            // Re-enable button
            submitButton.prop('disabled', false).text(buttonText);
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
