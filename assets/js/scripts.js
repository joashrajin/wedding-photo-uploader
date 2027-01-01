jQuery(document).ready(function($) {
    const form = $('#wedding-photo-form');
    const submitButton = $('#submit-photos');
    const messagesDiv = $('#upload-messages');
    const fileInput = $('#photo_upload');
    const dragDropArea = $('.drag-drop-area');
    const dragDropMessage = $('.drag-drop-message');
    const config = window.aisleAlbum || {};
    const i18n = config.i18n || {};
    const allowedExtensions = Array.isArray(config.allowedExtensions)
        ? config.allowedExtensions.map(ext => String(ext).toLowerCase())
        : [];
    const videoExtensions = Array.isArray(config.videoExtensions)
        ? config.videoExtensions.map(ext => String(ext).toLowerCase())
        : [];
    const maxFiles = Number(config.maxFiles) || 0;
    const buttonText = submitButton.text();

    // Escape a string for safe insertion into HTML (prevents DOM-based XSS from
    // attacker-controlled values such as File.name).
    function escapeHtml(str) {
        return $('<div>').text(str == null ? '' : String(str)).html();
    }

    // Format a localized template containing %s, %d, %1$s, %2$d placeholders in a single pass.
    function formatString(template, ...args) {
        let seqIndex = 0;
        return String(template || '').replace(/%(?:(\d+)\$)?([sd])/g, function(match, pos) {
            const idx = pos ? parseInt(pos, 10) - 1 : seqIndex++;
            return idx >= 0 && idx < args.length ? String(args[idx]) : match;
        });
    }

    function getFileExtension(filename) {
        const name = String(filename || '');
        const lastDot = name.lastIndexOf('.');
        if (lastDot <= 0 || lastDot === name.length - 1) {
            return '';
        }
        return name.slice(lastDot + 1).toLowerCase();
    }

    function isVideoFile(file) {
        const ext = getFileExtension(file.name);
        return (typeof file.type === 'string' && file.type.startsWith('video/'))
            || (ext !== '' && videoExtensions.includes(ext));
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
                    <button type="button" class="clear-files">${escapeHtml(i18n.clearSelection)}</button>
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
        const units = Array.isArray(i18n.sizeUnits) && i18n.sizeUnits.length ? i18n.sizeUnits : ['', '', '', ''];
        if (bytes === 0) return '0 ' + units[0];
        const k = 1024;
        const i = Math.min(Math.floor(Math.log(bytes) / Math.log(k)), units.length - 1);
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + units[i];
    }

    // Explain why a file is not accepted by extension, or return '' if it is allowed.
    function getTypeProblem(file) {
        if (allowedExtensions.length === 0) {
            return '';
        }
        const ext = getFileExtension(file.name);
        if (!ext || !allowedExtensions.includes(ext)) {
            return formatString(i18n.invalidFileType, allowedExtensions.join(', '));
        }
        return '';
    }

    // Explain why a file is too large, or return '' if it is not. Checking here
    // saves guests from sending a large file only to have it refused.
    function getSizeProblem(file) {
        const isVideo = isVideoFile(file);
        const max = isVideo ? config.maxVideoBytes : config.maxPhotoBytes;
        return file.size > max
            ? formatString(isVideo ? i18n.videoTooLarge : i18n.photoTooLarge, formatFileSize(max))
            : '';
    }

    // Validate file count, extensions, and sizes before starting network uploads.
    function validateSelection(files) {
        const errors = [];

        if (maxFiles > 0 && files.length > maxFiles) {
            errors.push(formatString(
                maxFiles === 1 ? i18n.tooManyFilesSingular : i18n.tooManyFilesPlural,
                files.length,
                maxFiles
            ));
        }

        for (let i = 0; i < files.length; i++) {
            const file = files[i];
            const typeProblem = getTypeProblem(file);
            if (typeProblem) {
                errors.push(formatString(i18n.fileError, file.name, typeProblem));
                continue;
            }

            const sizeProblem = getSizeProblem(file);
            if (sizeProblem) {
                errors.push(formatString(i18n.fileError, file.name, sizeProblem));
            }
        }

        return errors;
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
                    <span class="wpu-progress-status">${escapeHtml(i18n.preparingUpload)}</span>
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
                        formatString(i18n.uploadingFile, fileIndex, totalFiles),
                        formatString(i18n.currentFile, file.name)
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
                            const problem = new Error(data.message || i18n.uploadFailed);
                            problem.stop = Boolean(data.stop);
                            reject(problem);
                        }
                    } catch (error) {
                        reject(new Error(i18n.unexpectedResponse));
                    }
                } else {
                    reject(new Error(xhr.status === 413
                        ? i18n.fileTooLargeServer
                        : formatString(i18n.serverError, xhr.status)));
                }
            });

            // Handle errors
            xhr.addEventListener('error', function() {
                reject(new Error(i18n.connectionLost));
            });

            xhr.addEventListener('abort', function() {
                reject(new Error(i18n.uploadCancelled));
            });

            // Send the request
            xhr.open('POST', config.ajaxUrl, true);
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
        
        // Validate required fields
        if (files.length === 0) {
            showMessage(`<p>${escapeHtml(i18n.selectFile)}</p>`, 'error');
            return;
        }

        if (!uploaderName || uploaderName.trim() === '') {
            showMessage(`<p>${escapeHtml(i18n.enterName)}</p>`, 'error');
            return;
        }

        // Pre-validate count, extensions, and sizes before sending any network requests
        const validationErrors = validateSelection(files);
        if (validationErrors.length > 0) {
            const errorHtml = `<p>${escapeHtml(i18n.someFilesCannotUpload)}</p>`
                + `<ul>${validationErrors.map(err => `<li>${escapeHtml(err)}</li>`).join('')}</ul>`;
            showMessage(errorHtml, 'error');
            return;
        }

        // Disable form during upload
        submitButton.prop('disabled', true).text(i18n.uploading);
        
        // Show progress bar
        showMessage(createProgressBar(), 'info');
        updateProgress(
            0,
            i18n.startingUpload,
            formatString(files.length === 1 ? i18n.preparingFilesSingular : i18n.preparingFilesPlural, files.length)
        );

        const failures = [];
        let successCount = 0;

        try {
            // Upload files one by one
            for (let i = 0; i < files.length; i++) {
                const file = files[i];
                const fileIndex = i + 1;

                updateProgress(
                    (i / files.length) * 100,
                    formatString(i18n.uploadingFile, fileIndex, files.length),
                    formatString(i18n.preparingFile, file.name)
                );

                try {
                    await uploadFile(file, uploaderName, fileIndex, files.length);
                    successCount++;
                } catch (error) {
                    if (error.stop) {
                        // Not about this file: the others would fail in the same way.
                        const left = files.length - i;
                        failures.push(files.length > 1
                            ? formatString(left === 1 ? i18n.filesNotSentSingular : i18n.filesNotSentPlural, error.message, left)
                            : error.message);
                        break;
                    }
                    // Server messages already start with the file name.
                    failures.push(error.message.includes(': ') ? error.message : formatString(i18n.fileError, file.name, error.message));
                }
            }

            updateProgress(
                100,
                i18n.uploadComplete,
                formatString(files.length === 1 ? i18n.processedFilesSingular : i18n.processedFilesPlural, files.length)
            );

            // Show final results after a brief pause
            await new Promise(resolve => setTimeout(resolve, 600));

            let message = '';
            if (successCount > 0) {
                const successText = formatString(
                    successCount === 1 ? i18n.uploadSuccessSingular : i18n.uploadSuccessPlural,
                    successCount
                );
                message += `<p>${escapeHtml(successText)}</p>`;
            }
            if (failures.length > 0) {
                // escapeHtml: file names are user-controlled.
                message += `<p>${escapeHtml(i18n.someFilesFailed)}</p>`
                    + `<ul>${failures.map(failure => `<li>${escapeHtml(failure)}</li>`).join('')}</ul>`;
            }
            showMessage(message, failures.length === 0 ? 'success' : (successCount > 0 ? 'info' : 'error'));

            if (successCount > 0) {
                fileInput.val('');
                updateFileList([]);
            }

        } catch (error) {
            showMessage(`<p>${escapeHtml(i18n.uploadProcessFailed)}</p>`, 'error');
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
