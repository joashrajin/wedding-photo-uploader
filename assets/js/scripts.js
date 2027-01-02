jQuery(document).ready(function($) {
    const form = $('#wedding-photo-form');
    const submitButton = $('#submit-photos');
    const messagesDiv = $('#upload-messages');
    const fileInput = $('#photo_upload');
    const dragDropArea = $('.drag-drop-area');
    const dragDropMessage = $('.drag-drop-message');
    const limits = window.aisleAlbum;
    const buttonText = submitButton.text();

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
        // Not while an upload runs, and not for text or links, which would clear the list.
        if (fileInput.prop('disabled') || files.length === 0) {
            return;
        }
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
            fileInput.val('').trigger('focus');
            $('.selected-files').remove();
            dragDropMessage.show();
        });
    }

    // Select only these files. Older browsers cannot do that and select none.
    function selectFiles(files) {
        fileInput.val('');
        try {
            const list = new DataTransfer();
            files.forEach(file => list.items.add(file));
            fileInput[0].files = list.files;
        } catch (error) {
            // The message names the files, so the guest can choose them again.
        }
        updateFileList(fileInput[0].files);
    }

    // Files chosen or removed during an upload would be lost when it ends.
    function lockFiles(locked) {
        fileInput.prop('disabled', locked);
        $('.clear-files').prop('disabled', locked);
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
            <div class="wpu-progress-container" aria-live="off">
                <div class="wpu-progress-bar" role="progressbar" aria-labelledby="submit-photos" aria-valuemin="0" aria-valuemax="100">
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
        $('.wpu-progress-bar').attr('aria-valuenow', Math.round(percent));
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
                            problem.refused = true;
                            reject(problem);
                        }
                    } catch (error) {
                        reject(new Error('The server sent an unexpected response. Please try again.'));
                    }
                } else {
                    const problem = new Error(xhr.status === 413
                        ? 'This file is larger than the server accepts.'
                        : `The server could not accept this file (error ${xhr.status}).`);
                    problem.refused = xhr.status === 413;
                    reject(problem);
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
        lockFiles(true);
        
        // Show progress bar
        showMessage(createProgressBar(), 'info');
        updateProgress(0, 'Starting upload...', `Preparing ${files.length} file${files.length > 1 ? 's' : ''}`);

        const failures = [];
        const unsent = []; // Files that may well arrive if they are sent again.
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
                        unsent.push(...files.slice(i));
                        break;
                    }
                    if (!error.refused) {
                        unsent.push(file);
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
                selectFiles(unsent);
                message += `<p>Successfully uploaded ${successCount} file${successCount > 1 ? 's' : ''}. Thank you! They will appear in the gallery once approved.</p>`;
            }
            if (failures.length > 0) {
                // escapeHtml: file names are user-controlled.
                message += '<p>Some files could not be uploaded:</p>'
                    + `<ul>${failures.map(failure => `<li>${escapeHtml(failure)}</li>`).join('')}</ul>`;
                if (successCount > 0 && fileInput[0].files.length > 0) {
                    message += '<p>The files that were not sent are still selected.</p>';
                }
            }
            showMessage(message, failures.length === 0 ? 'success' : (successCount > 0 ? 'info' : 'error'));

        } catch (error) {
            showMessage('Upload process failed. Please try again.', 'error');
        } finally {
            // Re-enable button
            submitButton.prop('disabled', false).text(buttonText);
            lockFiles(false);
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
