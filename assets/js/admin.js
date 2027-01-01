/* Moderation and settings screens: photo preview, selective delete guards, and live cap warnings. */
jQuery(function($) {
    const text = window.aisleAlbumAdmin || {};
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

    const bulkForm = $('#wpu-bulk-form');
    const bulkSelect = $('#wpu-bulk-action');
    const bulkApply = $('#wpu-bulk-apply');
    const bulkHint = $('#wpu-bulk-hint');
    const bulkConfirm = $('#wpu-bulk-delete-confirm');
    const bulkConfirmMessage = $('#wpu-bulk-delete-message');
    const selectAll = $('#cb-select-all-1');

    function getRowCheckboxes() {
        return bulkForm.find('input[name="photo_ids[]"]');
    }

    function hideBulkConfirm(restoreFocus) {
        if (!bulkConfirm.length || bulkConfirm.prop('hidden')) {
            return;
        }
        bulkConfirm.prop('hidden', true);
        if (restoreFocus && bulkApply.length) {
            bulkApply.trigger('focus');
        }
    }

    function closeRowConfirm(row, restoreFocus) {
        const $row = $(row);
        $row.removeClass('wpu-row-confirming');
        $row.find('[data-row-confirm]').prop('hidden', true);
        $row.find('[data-row-actions]').prop('hidden', false);
        if (restoreFocus) {
            $row.find('.wpu-row-delete').trigger('focus');
        }
    }

    function closeAllRowConfirms() {
        bulkForm.find('tr.wpu-row-confirming').each(function() {
            closeRowConfirm(this, false);
        });
    }

    function updateBulkState() {
        if (!bulkForm.length) {
            return;
        }
        const checkboxes = getRowCheckboxes();
        const selected = checkboxes.filter(':checked').length;
        const action = bulkSelect.val();
        const ready = Boolean(action && action !== '-1' && selected > 0);

        bulkApply.prop('disabled', !ready);
        bulkHint.prop('hidden', ready);

        if (selectAll.length && checkboxes.length) {
            selectAll.prop('checked', selected === checkboxes.length);
        }
    }

    if (bulkForm.length) {
        updateBulkState();

        selectAll.on('change', function() {
            getRowCheckboxes().prop('checked', this.checked);
            hideBulkConfirm(false);
            updateBulkState();
        });

        bulkForm.on('change', 'input[name="photo_ids[]"]', function() {
            hideBulkConfirm(false);
            updateBulkState();
        });

        bulkSelect.on('change', function() {
            hideBulkConfirm(false);
            updateBulkState();
        });

        bulkForm.on('submit', function(e) {
            const action = bulkSelect.val();
            const selected = getRowCheckboxes().filter(':checked').length;

            if (!action || action === '-1' || selected === 0) {
                e.preventDefault();
                updateBulkState();
                return;
            }

            if (action === 'delete') {
                e.preventDefault();
                closeAllRowConfirms();
                const template = selected === 1
                    ? (text.deleteBulkOne || 'Delete 1 item permanently?')
                    : (text.deleteBulkMany || 'Delete %d items permanently?');
                bulkConfirmMessage.text(template.replace('%d', String(selected)));
                bulkConfirm.prop('hidden', false);
                $('#wpu-bulk-confirm-delete').trigger('focus');
            }
        });

        $('#wpu-bulk-confirm-delete').on('click', function() {
            const action = bulkSelect.val();
            const selected = getRowCheckboxes().filter(':checked').length;
            if (action === 'delete' && selected > 0) {
                bulkForm[0].submit();
            }
        });

        $('#wpu-bulk-confirm-cancel').on('click', function() {
            hideBulkConfirm(true);
        });

        bulkForm.on('click', '.wpu-row-delete', function(e) {
            e.preventDefault();
            const $row = $(this).closest('tr');
            hideBulkConfirm(false);
            closeAllRowConfirms();
            $row.addClass('wpu-row-confirming');
            $row.find('[data-row-actions]').prop('hidden', true);
            $row.find('[data-row-confirm]').prop('hidden', false);
            $row.find('[data-row-confirm] .wpu-confirm-delete').trigger('focus');
        });

        bulkForm.on('click', '[data-row-confirm] .wpu-confirm-cancel', function() {
            closeRowConfirm($(this).closest('tr'), true);
        });
    }

    $(document).on('keydown', function(e) {
        if (e.key !== 'Escape') {
            return;
        }
        if (modal.is(':visible')) {
            closeModal();
            return;
        }
        if (bulkConfirm.length && !bulkConfirm.prop('hidden')) {
            hideBulkConfirm(true);
            return;
        }
        const activeRow = bulkForm.find('tr.wpu-row-confirming').first();
        if (activeRow.length) {
            closeRowConfirm(activeRow, true);
        }
    });

    $('input[data-server-max-bytes]').on('input change', function() {
        const maxBytes = parseInt($(this).attr('data-server-max-bytes'), 10);
        const targetId = $(this).attr('data-cap-warning-target');
        const warning = targetId ? document.getElementById(targetId) : null;
        if (!warning || !maxBytes) {
            return;
        }
        const valueMb = parseFloat($(this).val());
        const exceeds = !Number.isNaN(valueMb) && (valueMb * 1048576) > maxBytes;
        warning.hidden = !exceeds;
    });
});
