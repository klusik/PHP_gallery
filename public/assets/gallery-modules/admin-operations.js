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

export { setupAdminTabs } from './admin-tabs.js?v=20261027-appearance-state-v1-20261203-r1';
export { setupAdminNestedTabs } from './admin-nested-tabs.js?v=20261027-appearance-state-v1-20261203-r1';
export { setupGalleryRefreshProgress } from './admin-refresh-progress.js?v=20260611-admin-discovery-actions-v1-20261203-r1';
export { setupGalleryUploadProgress, setupAdminGallerySidePanel, completeCoreGalleryMutationInCurrentView } from './admin-side-panel.js?v=20261127-gallery-move-v5-20261203-r1';
export { setupThumbnailProgress } from './admin-thumbnail-progress.js?v=20261105-discovery-refusal-v1-20261203-r1';
export { setupAdminNavdataUpdateFeedback } from './admin-navdata-update.js?v=20261021-smart-photo-tags-v2-20261203-r1';
export { setupPictureGame } from './admin-picture-game.js?v=20260512-modular-admin-v1-20261203-r1';
export { setupAdminLogStatusForms, setupAdminLogLiveFilters } from './admin-logs.js?v=20261015-cache-worker-log-filters-v1-20261203-r1';
export { setupAdminGalleryFilters, setupAdminGalleryTree, setupAdminGalleryReordering, setupPublicGalleryPageReordering } from './admin-gallery-list.js?v=20261102-gallery-motion-v2-20261203-r1';
export { setupAdminImageReordering } from './admin-image-reordering.js?v=20261102-newest-order-v1-20261203-r1';
export { setupAdminMediaRenamer } from './admin-media-renamer.js?v=20261122-plan-once-v1-20261203-r1';
export { setupAdminMetadataOrganizer } from './admin-metadata-organizer.js?v=20261105-uncertain-progress-v1-20261203-r1';
export { setupAdminTrashActions } from './admin-trash.js?v=20261027-trash-settings-v3-20261203-r1';
