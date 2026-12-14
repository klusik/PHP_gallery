/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/admin-bulk-actions.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Provides client-side behavior for the PHP Gallery user interface.
 *
 * Responsibilities:
 *   - Attach behavior to existing server-rendered markup
 *   - Keep DOM interaction predictable and readable
 *   - Avoid unnecessary layout work in performance-sensitive paths
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-05-04
 */

/**
 * Admin table and destructive bulk-action helpers.
 *
 * These helpers are intentionally small because they apply to multiple admin
 * tables and should remain independent from the gallery tree, upload, and
 * thumbnail job modules.
 *
 * Example usage from the gallery entrypoint:
 *
 * import { setupAdminBulkSelection, setupGalleryBulkDeleteConfirmation } from './gallery-modules/admin-bulk-actions.js';
 * setupAdminBulkSelection();
 * setupGalleryBulkDeleteConfirmation();
 */


/**
 * Return a translated browser string with simple placeholder replacement.
 *
 * @param {string} key Translation key emitted by the server.
 * @param {string} fallback Safe English fallback.
 * @param {Object<string, string|number>} parameters Placeholder values.
 * @return {string} Browser-facing translated text.
 */
function i18n(key, fallback, parameters = {}) {
    const root = window.PHP_GALLERY_I18N && typeof window.PHP_GALLERY_I18N === 'object' ? window.PHP_GALLERY_I18N : {};
    const strings = root.strings && typeof root.strings === 'object' ? root.strings : {};
    let text = typeof strings[key] === 'string' ? strings[key] : fallback;
    Object.entries(parameters).forEach(([name, value]) => {
        text = text.split(`{${name}}`).join(String(value));
    });
    return text;
}

/** Remember the most recent checkbox anchor for a compatible bulk list.
 * @type {{checkbox:HTMLInputElement,form:HTMLFormElement|null,name:string,container:Element|Document}|null}
 */
let adminBulkSelectionRangeAnchor = null;

/** Clear a range anchor after the owning list or its filters change.
 * @returns {void} Removes the previous form, field name, and list identity.
 */
function resetAdminBulkSelectionRangeAnchor() {
    adminBulkSelectionRangeAnchor = null;
}

/** Find the nearest bounded list or table for one submitted checkbox.
 * @param {HTMLInputElement} checkbox Candidate bulk item checkbox.
 * @returns {Element|Document} Nearest item container, or its form/document fallback.
 */
function adminBulkSelectionList(checkbox) {
    return checkbox.closest(
        'table, [role="list"], ul, ol, #media-renamer-gallery-list, '
        + '.admin-database-table-selection',
    ) || checkbox.form || document;
}

/** Check whether an input is an enabled, visible item checkbox in a bulk list.
 * @param {Element} element Candidate control in the list.
 * @param {HTMLFormElement|null} form Form owner shared by the range.
 * @param {string} name Exact submitted checkbox name shared by the range.
 * @param {Element|Document} container Visible list or table shared by the range.
 * @returns {boolean} True only for a visible checkbox with matching ownership.
 */
function isAdminBulkSelectionChoice(element, form, name, container) {
    const style = element instanceof HTMLInputElement
        ? element.ownerDocument.defaultView.getComputedStyle(element)
        : null;
    return element instanceof HTMLInputElement
        && element.type === 'checkbox'
        && !element.matches(':disabled')
        && element.name === name
        && !element.matches(
            '[data-select-all], [data-admin-log-select-page], '
            + '[data-admin-log-export-filter], [data-admin-log-live-filter]',
        )
        && (element.form || element.closest('form') || null) === form
        && adminBulkSelectionList(element) === container
        && element.getClientRects().length > 0
        && style?.visibility !== 'hidden'
        && style?.visibility !== 'collapse';
}

/** Apply the clicked checkbox state across a compatible visible range.
 * @param {HTMLInputElement} checkbox Clicked bulk item checkbox.
 * @param {boolean} extendRange Whether Shift extends the saved range.
 * @returns {void} Updates enabled choices and emits their ordinary change events.
 */
function applyAdminBulkSelectionRange(checkbox, extendRange) {
    const name = checkbox.name;
    const form = checkbox.form || checkbox.closest('form') || null;
    const container = adminBulkSelectionList(checkbox);
    const eligibleName = /(?:^|_)(?:ids|tables)\[\]$/i.test(name)
        && !/^theme_/i.test(name);
    if (!eligibleName
        || !isAdminBulkSelectionChoice(checkbox, form, name, container)) {
        resetAdminBulkSelectionRangeAnchor();
        return;
    }

    const choices = Array.from(
        container.querySelectorAll('input[type="checkbox"]'),
    ).filter(element => isAdminBulkSelectionChoice(
        element,
        form,
        name,
        container,
    ));
    const anchor = adminBulkSelectionRangeAnchor;
    if (extendRange
        && anchor?.checkbox.isConnected
        && anchor.form === form
        && anchor.name === name
        && anchor.container === container
        && choices.includes(anchor.checkbox)) {
        const start = Math.min(
            choices.indexOf(anchor.checkbox),
            choices.indexOf(checkbox),
        );
        const end = Math.max(
            choices.indexOf(anchor.checkbox),
            choices.indexOf(checkbox),
        );
        for (const choice of choices.slice(start, end + 1)) {
            if (choice === checkbox || choice.checked === checkbox.checked) {
                continue;
            }
            choice.checked = checkbox.checked;
            choice.dispatchEvent(new Event('change', {bubbles: true}));
        }
        return;
    }

    adminBulkSelectionRangeAnchor = {checkbox, form, name, container};
}

/**
 * Handle setup admin bulk selection.
 *
 * Used by browser-side gallery behavior.
 *
 * @return {void} Installs delegated selection listeners for current and refreshed lists.
 */
export function setupAdminBulkSelection() {
    // Table-level select-all checkboxes are scoped by input name and form. When
    // a table is filtered, hidden rows are left untouched so bulk operations
    // only apply to what the admin can currently see.
    document.addEventListener('change', (event) => {
        // Variable `checkbox` stores this steps working value.
        const checkbox = event.target;
        if (checkbox instanceof HTMLInputElement
            && checkbox.matches('[data-select-all]')) {
            resetAdminBulkSelectionRangeAnchor();
        }
        if (!(checkbox instanceof HTMLInputElement) || !checkbox.matches('[data-select-all]')) {
            return;
        }
        // Variable `name` stores this steps working value.
        const name = checkbox.getAttribute('data-select-all') || '';
        if (!name) {
            return;
        }
        // Variable `scope` stores this steps working value.
        const scope = checkbox.closest('form') || document;
        // Variable `targets` stores checkboxes with the exact submitted field name.
        const targets = Array.from(scope.getElementsByTagName('input')).filter((item) => {
            if (!(item instanceof HTMLInputElement) || item.type !== 'checkbox' || item === checkbox) {
                return false;
            }
            return item.getAttribute('name') === name;
        });
        targets.forEach((item) => {
            // Variable `row` stores this steps working value.
            const row = item.closest('tr');
            if (item.matches(':disabled') || (row && row.hidden)) {
                return;
            }
            item.checked = checkbox.checked;
            item.dispatchEvent(new Event('change', {bubbles: true}));
        });
    });
    document.addEventListener('click', event => {
        const target = event.target;
        const checkbox = target instanceof Element
            ? target.closest('input[type="checkbox"]') : null;
        if (!(checkbox instanceof HTMLInputElement)) return;
        applyAdminBulkSelectionRange(checkbox, event.shiftKey === true);
    });
    document.addEventListener('input', event => {
        const target = event.target;
        if (!(target instanceof Element)
            || target.closest('[data-admin-log-filter-form]')
            || target.matches(
                '[data-gallery-visibility-filter], [data-gallery-name-filter], [data-media-renamer-search], '
                + '[data-admin-log-page-input], [data-admin-log-severity-filter] input',
            )) {
            resetAdminBulkSelectionRangeAnchor();
        }
    }, true);
    document.addEventListener('change', event => {
        const target = event.target;
        if (!(target instanceof Element)
            || target.closest('[data-admin-log-filter-form]')
            || target.matches(
                '[data-gallery-visibility-filter], [data-admin-log-page-input], '
                + '[data-admin-log-severity-filter] input',
            )) {
            resetAdminBulkSelectionRangeAnchor();
        }
    }, true);
    document.addEventListener('click', event => {
        const target = event.target;
        if (target instanceof Element
            && target.closest('[data-admin-log-page-link]')) {
            resetAdminBulkSelectionRangeAnchor();
        }
    }, true);
}

/**
 * Handle setup gallery bulk delete confirmation.
 *
 * Used by browser-side gallery behavior.
 * @return {void} Installs delegated submission confirmation for gallery deletion.
 */
export function setupGalleryBulkDeleteConfirmation() {
    // Confirm destructive gallery bulk deletes with the exact selected names.
    document.addEventListener('submit', (event) => {
        // Variable `form` stores this steps working value.
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.matches('[data-gallery-bulk-form]')) {
            return;
        }
        // Variable `action` stores this steps working value.
        const action = form.querySelector('select[name="action"]');
        if (!(action instanceof HTMLSelectElement) || action.value !== 'delete') {
            return;
        }
        // Variable `selectedRows` stores this steps working value.
        const selectedRows = Array.from(form.querySelectorAll('input[type="checkbox"][name="gallery_ids[]"]:checked'))
            .map((checkbox) => checkbox.closest('[data-gallery-row]'))
            .filter((row) => row instanceof HTMLElement);
        if (!selectedRows.length) {
            event.preventDefault();
            window.alert(i18n('admin.bulk.select_gallery_delete', 'Select at least one gallery to delete.'));
            return;
        }
        // Variable `names` stores this steps working value.
        const names = selectedRows.map((row) => row.dataset.galleryTitle || row.querySelector('.tree-title a')?.textContent?.trim() || i18n('admin.bulk.gallery_fallback', 'Gallery {id}', {id: row.dataset.galleryId || ''}).trim());
        // Variable `message` stores this steps working value.
        const trashEnabled = String(form.dataset.galleryTrashEnabled || '0') === '1';
        const autoPurgeEnabled = String(form.dataset.galleryTrashAutoPurgeEnabled || '0') === '1';
        const retentionDays = Math.max(1, Number(form.dataset.galleryTrashRetentionDays || 30));
        const message = [
            trashEnabled
                ? i18n('js.admin.bulk.trash_galleries_title', 'Move these gallery folders and all subgalleries to the trash?')
                : i18n('admin.bulk.delete_galleries_title', 'Delete these gallery folders and all subgalleries?'),
            '',
            ...names.map((name) => `• ${name}`),
            '',
            trashEnabled
                ? (autoPurgeEnabled
                    ? i18n('js.admin.bulk.trash_galleries_detail', 'They leave the live gallery immediately and can be restored for {days} day(s).', {days: retentionDays})
                    : i18n('js.admin.bulk.trash_galleries_detail_manual', 'They leave the live gallery immediately and stay in the trash until you restore or permanently delete them.'))
                : i18n('admin.bulk.delete_galleries_detail', 'This removes the folders from disk and deletes their database records. This cannot be undone.')
        ].join('\n');
        if (!window.confirm(message)) {
            event.preventDefault();
        }
    });
}


/**
 * Bind the Admin move panel to the current photo selection and destination.
 *
 * @return {void} Updates the owned native form without changing its submission contract.
 */
export function setupImageBulkMoveFields() {
    document.querySelectorAll('[data-admin-image-bulk-form]').forEach((form) => {
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        // Variable `panel` stores the guided physical-move panel.
        const panel = form.querySelector('[data-admin-image-move-panel]');
        // Variable `openButton` stores the toolbar action that reveals the move flow.
        const openButton = form.querySelector('[data-admin-image-move-open]');
        // Variable `cancelButtons` stores controls that hide the move flow without changing selection.
        const cancelButtons = Array.from(form.querySelectorAll('[data-admin-image-move-cancel]'));
        // Variable `actionSelect` stores the existing bulk action field submitted to the backend.
        const actionSelect = form.querySelector('[data-admin-image-bulk-action]');
        // Variable `existingFields` stores the destination selector for existing-gallery moves.
        const existingFields = form.querySelector('[data-admin-image-move-existing]');
        // Variable `newFields` stores the title and folder fields for new-gallery moves.
        const newFields = form.querySelector('[data-admin-image-move-new]');
        // Variable `destinationInput` stores the existing-gallery target ID from the shared searchable picker.
        const destinationInput = form.querySelector('input[name="destination_gallery_id"]');
        // Variable `newGalleryTitle` stores the required title for the new gallery path.
        const newGalleryTitle = form.querySelector('input[name="new_gallery_title"]');
        // Variable `summary` stores the live confirmation summary.
        const summary = form.querySelector('[data-admin-image-move-summary]');
        // Variable `submitButton` stores the final physical-move submit button.
        const submitButton = form.querySelector('[data-admin-image-move-submit]');
        // Variable `selectedCounts` stores the compact selected-photo counters.
        const selectedCounts = Array.from(form.querySelectorAll('[data-admin-image-selected-count]'));
        // Variable `stepItems` stores the visual progress markers for the guided move panel.
        const stepItems = Array.from(form.querySelectorAll('[data-admin-image-move-step]'));
        // Variable `choiceButtons` stores the two action choice cards.
        const choiceButtons = Array.from(form.querySelectorAll('[data-admin-image-move-choice]'));

        if (!(panel instanceof HTMLElement) || !(openButton instanceof HTMLElement) || !(actionSelect instanceof HTMLSelectElement)) {
            return;
        }

        // Variable `moveAction` stores the staged action selected inside the guided panel.
        let moveAction = actionSelect.value === 'move_existing' || actionSelect.value === 'move_new' ? actionSelect.value : '';

                /**
         * Return checked photo boxes from this form only.
         *
         * @return {HTMLInputElement[]} Selected image checkboxes.
         */
        function selectedImageCheckboxes() {
            return Array.from(form.querySelectorAll('input[type="checkbox"][name="image_ids[]"]:checked'))
                .filter((checkbox) => checkbox instanceof HTMLInputElement);
        }

                /**
         * Return readable names for selected photos.
         *
         * @return {string[]} Selected photo names.
         */
        function selectedImageNames() {
            return selectedImageCheckboxes()
                .map((checkbox) => checkbox.closest('[data-admin-image-order-row]'))
                .filter((row) => row instanceof HTMLElement)
                .map((row) => row.dataset.imageName || row.querySelector('[data-admin-image-name-cell]')?.textContent?.trim() || i18n('admin.bulk.image_fallback', 'Image {id}', {id: row.dataset.imageId || ''}).trim());
        }

                /**
         * Show or hide the staged target fields for the selected move action.
         * @return {void} Updates field visibility, disabled state, and choice button state.
         */
        function updateTargetVisibility() {
            if (existingFields instanceof HTMLElement) {
                existingFields.hidden = moveAction !== 'move_existing';
                existingFields.querySelectorAll('select, input, textarea').forEach((field) => {
                    if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement || field instanceof HTMLTextAreaElement) {
                        field.disabled = moveAction !== 'move_existing';
                    }
                });
            }
            if (newFields instanceof HTMLElement) {
                newFields.hidden = moveAction !== 'move_new';
                newFields.querySelectorAll('select, input, textarea').forEach((field) => {
                    if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement || field instanceof HTMLTextAreaElement) {
                        field.disabled = moveAction !== 'move_new';
                    }
                });
            }
            choiceButtons.forEach((button) => {
                if (!(button instanceof HTMLElement)) {
                    return;
                }
                const selected = button.dataset.adminImageMoveChoice === moveAction;
                button.setAttribute('aria-pressed', selected ? 'true' : 'false');
            });
        }

                /**
         * Return the current target label for the confirmation summary.
         *
         * @return {string} Human-readable target label.
         */
        function targetLabel() {
            if (moveAction === 'move_existing' && destinationInput instanceof HTMLInputElement) {
                const picker = destinationInput.closest('[data-gallery-search-picker]');
                const committedLabel = picker instanceof HTMLElement ? picker.dataset.gallerySearchCommittedLabel || '' : '';
                return destinationInput.value !== '' && destinationInput.value !== '0' ? committedLabel : '';
            }
            if (moveAction === 'move_new' && newGalleryTitle instanceof HTMLInputElement) {
                return newGalleryTitle.value.trim();
            }
            return '';
        }

                /**
         * Update selected count, summary text, and submit availability.
         * @return {void} Refreshes the panel summary and move-step controls from current selections.
         */
        function updateMoveState() {
            const names = selectedImageNames();
            const count = names.length;
            const target = targetLabel();
            const hasAction = moveAction === 'move_existing' || moveAction === 'move_new';
            const hasTarget = target !== '';
            const isReady = count > 0 && hasAction && hasTarget;

            selectedCounts.forEach((selectedCount) => {
                if (selectedCount instanceof HTMLElement) {
                    selectedCount.textContent = count === 1 ? i18n('admin.bulk.photo_selected_one', '1 photo selected') : i18n('admin.bulk.photo_selected_many', '{count} photos selected', {count});
                }
            });

            if (summary instanceof HTMLElement) {
                if (count === 0) {
                    summary.textContent = i18n('admin.bulk.select_photos_first', 'Select one or more photos first.');
                } else if (!hasAction) {
                    summary.textContent = i18n('admin.bulk.choose_move_action_summary', '{count} selected. Choose one of the move actions above.', {count});
                } else if (!hasTarget) {
                    summary.textContent = moveAction === 'move_existing'
                        ? i18n('admin.bulk.choose_destination_summary', '{count} selected. Choose the destination gallery.', {count})
                        : i18n('admin.bulk.enter_new_gallery_summary', '{count} selected. Enter the new gallery title.', {count});
                } else {
                    const actionLabel = moveAction === 'move_existing' ? i18n('admin.bulk.existing_gallery', 'existing gallery') : i18n('admin.bulk.new_gallery', 'new gallery');
                    summary.textContent = i18n('admin.bulk.move_summary', '{count} selected. Move originals, thumbnails, and generated display files to the {target_type}: {target}.', {count, target_type: actionLabel, target});
                }
            }

            if (submitButton instanceof HTMLButtonElement) {
                submitButton.disabled = !isReady;
            }

            stepItems.forEach((step) => {
                if (!(step instanceof HTMLElement)) {
                    return;
                }
                const stepName = step.dataset.adminImageMoveStep || '';
                const active = (stepName === 'action' && !hasAction)
                    || (stepName === 'target' && hasAction && !hasTarget)
                    || (stepName === 'confirm' && hasAction && hasTarget);
                const complete = (stepName === 'action' && hasAction)
                    || (stepName === 'target' && hasAction && hasTarget);
                step.classList.toggle('is-active', active);
                step.classList.toggle('is-complete', complete);
                if (active) step.setAttribute('aria-current', 'step');
                else step.removeAttribute('aria-current');
            });

            updateTargetVisibility();
        }

                /**
         * Set the active move action and mirror it into the submitted select field.
         *
         * @param {string} value Submitted backend action value.
         * @return {void} Stores the accepted action and refreshes the move panel state.
         */
        function chooseMoveAction(value) {
            moveAction = value === 'move_existing' || value === 'move_new' ? value : '';
            if (moveAction) {
                actionSelect.value = moveAction;
            }
            updateMoveState();
        }

        openButton.addEventListener('click', () => {
            panel.hidden = false;
            updateMoveState();
            const firstChoice = panel.querySelector('[data-admin-image-move-choice]');
            if (firstChoice instanceof HTMLElement) {
                firstChoice.focus({preventScroll: true});
            }
        });

        cancelButtons.forEach((cancelButton) => {
            if (!(cancelButton instanceof HTMLElement)) {
                return;
            }
            cancelButton.addEventListener('click', () => {
                panel.hidden = true;
                if (actionSelect.value === 'move_existing' || actionSelect.value === 'move_new') {
                    actionSelect.value = 'public';
                }
                moveAction = '';
                updateMoveState();
                openButton.focus({preventScroll: true});
            });
        });

        choiceButtons.forEach((button) => {
            if (!(button instanceof HTMLElement)) {
                return;
            }
            button.addEventListener('click', () => {
                chooseMoveAction(button.dataset.adminImageMoveChoice || '');
            });
        });

        form.addEventListener('change', (event) => {
            const target = event.target;
            if (target instanceof HTMLSelectElement && target === actionSelect) {
                if (target.value === 'move_existing' || target.value === 'move_new') {
                    panel.hidden = false;
                    chooseMoveAction(target.value);
                    return;
                }
                moveAction = '';
                panel.hidden = true;
            }
            updateMoveState();
        });

        form.addEventListener('input', updateMoveState);

        if (submitButton instanceof HTMLButtonElement) {
            submitButton.addEventListener('click', (event) => {
                const count = selectedImageCheckboxes().length;
                if (!moveAction) {
                    event.preventDefault();
                    window.alert(i18n('admin.bulk.choose_move_type', 'Choose whether to move to an existing gallery or a new gallery.'));
                    return;
                }
                if (count === 0) {
                    event.preventDefault();
                    window.alert(i18n('admin.bulk.select_photo_move', 'Select at least one photo to move.'));
                    return;
                }
                if (moveAction === 'move_existing' && (!(destinationInput instanceof HTMLInputElement) || (destinationInput.value === '' || destinationInput.value === '0'))) {
                    event.preventDefault();
                    window.alert(i18n('admin.bulk.choose_destination', 'Choose the destination gallery.'));
                    return;
                }
                if (moveAction === 'move_new' && (!(newGalleryTitle instanceof HTMLInputElement) || newGalleryTitle.value.trim() === '')) {
                    event.preventDefault();
                    window.alert(i18n('admin.bulk.enter_new_gallery', 'Enter the new gallery title.'));
                    return;
                }
                actionSelect.value = moveAction;
                form.dataset.adminImageMoveConfirmed = '1';
            });
        }

        updateMoveState();
    });
}

/**
 * Confirm the existing destructive image operations before their form is submitted.
 *
 * Row-action submitters take precedence over the toolbar select so an image visibility
 * action is never mistaken for a bulk delete selected in the toolbar.
 *
 * @param {HTMLFormElement} form Existing image bulk form.
 * @param {HTMLElement|null} submitter Actual submitter, when supplied by the browser or drawer.
 * @return {boolean} True when submission may continue; false when validation or confirmation stops it.
 */
export function confirmImageBulkSubmission(form, submitter) {
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-admin-image-bulk-form]')) {
        return true;
    }
    const actionSelect = form.querySelector('select[name="action"]');
    const rowAction = submitter instanceof HTMLElement && submitter.name === 'action'
        ? submitter.value
        : '';
    const actionValue = rowAction || (actionSelect instanceof HTMLSelectElement ? actionSelect.value : '');
    const isSingleDelete = actionValue.startsWith('delete:')
        || (submitter instanceof HTMLElement && submitter.matches('[data-admin-image-delete-single]'));
    const isBulkDelete = !rowAction && actionValue === 'delete';
    const isBulkMove = !rowAction && (actionValue === 'move_existing' || actionValue === 'move_new');
    if (!isSingleDelete && !isBulkDelete && !isBulkMove) {
        return true;
    }

    let names = [];
    if (isSingleDelete && submitter instanceof HTMLElement) {
        names = [submitter.dataset.imageName || i18n('admin.bulk.selected_photo_fallback', 'Selected photo')];
    } else {
        names = Array.from(form.querySelectorAll('input[type="checkbox"][name="image_ids[]"]:checked'))
            .map(/** Find the table row owning a selected image checkbox. @param {Element} checkbox Checked image selection control. @return {Element|null} Closest image row, when present. */ (checkbox) => checkbox.closest('[data-admin-image-order-row]'))
            .filter(/** Keep rows with the image metadata needed for a useful prompt. @param {Element|null} row Candidate checkbox owner. @return {boolean} Whether the row is an HTML element. */ (row) => row instanceof HTMLElement)
            .map(/** Resolve the image name shown in confirmation text. @param {HTMLElement} row Selected image row. @return {string} Row name or localized fallback. */ (row) => row.dataset.imageName || row.querySelector('[data-admin-image-name-cell]')?.textContent?.trim() || i18n('admin.bulk.image_fallback', 'Image {id}', {id: row.dataset.imageId || ''}).trim());
    }

    if (!names.length) {
        window.alert(isBulkMove ? i18n('admin.bulk.select_photo_move', 'Select at least one photo to move.') : i18n('admin.bulk.select_photo_delete', 'Select at least one photo to delete.'));
        return false;
    }

    if (isBulkMove) {
        const destinationInput = form.querySelector('input[name="destination_gallery_id"]');
        const newGalleryTitle = form.querySelector('input[name="new_gallery_title"]');
        if (actionValue === 'move_existing' && (!(destinationInput instanceof HTMLInputElement) || (destinationInput.value === '' || destinationInput.value === '0'))) {
            window.alert(i18n('admin.bulk.choose_destination', 'Choose the destination gallery.'));
            return false;
        }
        if (actionValue === 'move_new' && (!(newGalleryTitle instanceof HTMLInputElement) || newGalleryTitle.value.trim() === '')) {
            window.alert(i18n('admin.bulk.enter_new_gallery', 'Enter a title for the new gallery.'));
            return false;
        }
        if (form.dataset.adminImageMoveConfirmed === '1') {
            delete form.dataset.adminImageMoveConfirmed;
            return true;
        }
        const moveMessage = [
            names.length === 1 ? i18n('admin.bulk.move_photo_one', 'Move this photo?') : i18n('admin.bulk.move_photo_many', 'Move these photos?'),
            '',
            ...names.map(/** Format a selected image name for the move prompt. @param {string} name Image name. @return {string} Bulleted display line. */ (name) => `• ${name}`),
            '',
            i18n('admin.bulk.move_photo_detail', 'This physically moves the original files, generated thumbnails, and display derivatives. The source gallery will no longer contain them.')
        ].join('\n');
        return window.confirm(moveMessage);
    }

    const message = [
        names.length === 1 ? i18n('admin.bulk.delete_photo_one', 'Delete this photo from the gallery?') : i18n('admin.bulk.delete_photo_many', 'Delete these photos from the gallery?'),
        '',
        ...names.map(/** Format a selected image name for the delete prompt. @param {string} name Image name. @return {string} Bulleted display line. */ (name) => `• ${name}`),
        '',
        i18n('admin.bulk.delete_photo_detail', 'This removes the original file from disk, deletes its database record, and cleans generated thumbnails. This cannot be undone.')
    ].join('\n');
    return window.confirm(message);
}

/**
 * Bind delegated image bulk delete and move confirmation handling.
 *
 * @return {void} Prevents submission only when the existing validation or confirmation policy rejects it.
 */
export function setupImageBulkDeleteConfirmation() {
    document.addEventListener('submit', /** Enforce confirmation only for image bulk submissions not already owned by another handler. @param {SubmitEvent} event Delegated form submission event. @return {void} Prevents submission when the confirmation helper rejects it. */ (event) => {
        const form = event.target;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || !form.matches('[data-admin-image-bulk-form]')) {
            return;
        }
        const submitter = event.submitter instanceof HTMLElement ? event.submitter : null;
        if (!confirmImageBulkSubmission(form, submitter)) {
            event.preventDefault();
        }
    });
}
/**
 * Handle setup thumbnail cache delete confirmation.
 *
 * Used by browser-side gallery behavior.
 * @return {void} Installs delegated confirmation for all-thumbnail deletion.
 */
export function setupThumbnailCacheDeleteConfirmation() {
    // Confirm all-thumbnail deletion with a randomly selected simple word. The
    // server still verifies the posted word so a missed browser prompt cannot
    // silently delete the thumbnail cache.
    document.addEventListener('submit', (event) => {
        // Variable `form` stores this steps working value.
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.matches('[data-delete-all-thumbnails-form]')) {
            return;
        }
        // Variable `submitter` stores this steps working value.
        const submitter = event.submitter;
        if (!(submitter instanceof HTMLElement) || !submitter.matches('[data-delete-all-thumbnails]')) {
            return;
        }
        // Variable `words` stores the small confirmation vocabulary configured on the button.
        const words = (submitter.dataset.confirmWords || '')
            .split(',')
            .map((word) => word.trim().toLowerCase())
            .filter(Boolean);
        if (!words.length) {
            event.preventDefault();
            window.alert(i18n('admin.thumbnails.delete_not_configured', 'Thumbnail deletion is not configured correctly. No files were deleted.'));
            return;
        }
        // Variable `expectedWord` stores the randomly selected challenge word for this click.
        const expectedWord = words[Math.floor(Math.random() * words.length)];
        // Variable `typedWord` stores exactly what the admin entered in the browser prompt.
        const typedWord = window.prompt([
            i18n('admin.thumbnails.delete_prompt_intro', 'This will delete all generated thumbnail files for every gallery.'),
            i18n('admin.thumbnails.delete_prompt_originals', 'Original photos and gallery records will not be deleted.'),
            i18n('admin.thumbnails.delete_prompt_regenerate', 'The next public/admin view can regenerate thumbnails when needed.'),
            '',
            i18n('admin.thumbnails.delete_prompt_confirm', 'Type {word} to confirm.', {word: expectedWord})
        ].join('\n'));
        if ((typedWord || '').trim().toLowerCase() !== expectedWord) {
            event.preventDefault();
            window.alert(i18n('admin.thumbnails.delete_cancelled', 'Thumbnail deletion cancelled. No thumbnail files were deleted.'));
            return;
        }
        // Variable `expectedInput` stores the hidden value used by the server-side safety check.
        const expectedInput = form.querySelector('input[name="confirmation_expected"]');
        // Variable `typedInput` stores the hidden value used by the server-side safety check.
        const typedInput = form.querySelector('input[name="confirmation_typed"]');
        if (expectedInput instanceof HTMLInputElement) {
            expectedInput.value = expectedWord;
        }
        if (typedInput instanceof HTMLInputElement) {
            typedInput.value = typedWord.trim().toLowerCase();
        }
    });
}

