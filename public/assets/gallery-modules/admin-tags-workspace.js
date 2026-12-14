/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: public/assets/gallery-modules/admin-tags-workspace.js
 * Module Type: Browser Module
 * Purpose: Own immediate tag-catalog filters.
 * Responsibilities: Submit native catalog reads and preserve the selected tag across sorts.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

let tagsWorkspaceBound = false;
const tagSelectionResetReads = new WeakSet();

/**
 * Enhance native filter and sort reads exactly once.
 * @return {void} Submit filters on change and retain native Apply without JavaScript.
 */
export function setupAdminTagsWorkspace() {
    if (tagsWorkspaceBound) return;
    tagsWorkspaceBound = true;
    document.querySelectorAll('.admin-tags-sort-form').forEach(form => {
        form.classList.add('is-enhanced');
        form.addEventListener('formdata', event => {
            if (tagSelectionResetReads.has(form)) event.formData.delete('id');
        });
    });
    document.addEventListener('change', event => {
        const control = event.target;
        if (!(control instanceof HTMLSelectElement)
            || !control.matches('[name="media_type"], [name="sort"]')) return;
        const form = control.closest('form.admin-tags-sort-form');
        if (!(form instanceof HTMLFormElement)) return;
        if (control.name === 'media_type') {
            // A new usage scope selects its own first tag; sorting retains the
            // selected tag. Change this read's entries without altering the
            // native fields retained by browser Back/Forward restoration.
            tagSelectionResetReads.add(form);
        }
        try {
            form.requestSubmit();
        } finally {
            tagSelectionResetReads.delete(form);
        }
    });
}
