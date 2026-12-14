/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery-modules/admin-operations.js
 * Module Type: Browser Module
 *
 * Purpose:
 *   Re-exports focused admin browser modules while preserving the legacy import contract.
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
 *   2026-10-03
 */

export { setupAdminTabs } from './admin-tabs.js?v=20261214-stage5b-qualification-r3';
export { setupAdminNestedTabs } from './admin-nested-tabs.js?v=20261027-appearance-state-v1-20261203-r1';
export { setupGalleryRefreshProgress } from './admin-refresh-progress.js?v=20261214-stage5b-qualification-r3';
export { setupGalleryUploadProgress, setupAdminGallerySidePanel, completeCoreGalleryMutationInCurrentView } from './admin-side-panel.js?v=20261214-stage5b-qualification-r3';
export { setupThumbnailProgress } from './admin-thumbnail-progress.js?v=20261214-stage5b-qualification-r3';
export { setupAdminNavdataUpdateFeedback } from './admin-navdata-update.js?v=20261021-smart-photo-tags-v2-20261203-r1';
export { setupPictureGame } from './admin-picture-game.js?v=20260512-modular-admin-v1-20261203-r1';
export { setupAdminLogStatusForms, setupAdminLogLiveFilters } from './admin-logs.js?v=20261214-stage5b-qualification-r3';
export { setupAdminGalleryFilters, setupAdminGalleryTree, setupAdminGalleryReordering, setupPublicGalleryPageReordering } from './admin-gallery-list.js?v=20261214-stage5b-qualification-r3';
export { setupAdminImageReordering } from './admin-image-reordering.js?v=20261214-stage5b-qualification-r3';
export { setupAdminMediaRenamer } from './admin-media-renamer.js?v=20261214-stage5b-qualification-r3';
export { setupAdminMetadataOrganizer } from './admin-metadata-organizer.js?v=20261214-stage5b-qualification-r3';
export { setupAdminTrashActions } from './admin-trash.js?v=20261214-stage5b-r1';
