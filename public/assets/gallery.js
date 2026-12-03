/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: public/assets/gallery.js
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
 *   2026-10-03
 */

/**
 * PHP Gallery browser entrypoint.
 *
 * This file deliberately contains orchestration only. Feature code lives in
 * focused ES modules under `public/assets/gallery-modules/`. The split keeps the
 * historic single-file behavior intact while making each subsystem easier to
 * read, test in the browser console, and modify without scrolling through the
 * full viewer implementation.
 *
 * Loading model:
 * 1. `render_gallery_assets()` emits this file as `<script type="module">`.
 * 2. Browser module scripts are deferred by default, so the DOM is parsed before
 *    this entrypoint runs in normal page loads.
 * 3. Features that are sensitive to late DOM availability still use
 *    `runWhenDomReady()` as a defensive guard.
 */

import {
    setupAdminNavigation,
} from './gallery-modules/admin-navigation.js?v=20261027-responsive-v2';
import { setupThemeOverrideForm } from './gallery-modules/theme-form.js?v=20261010-visual-editor-draft-availability-20261203-r1';
import { setupAdminPublicWidgets } from './gallery-modules/admin-public-widgets.js?v=20261023-discovery-clearance-v1';
import { setupPublicContentWidgets } from './gallery-modules/public-content-widgets.js?v=20261023-discovery-clearance-v1';
import { setupHeroTagDisclosure } from './gallery-modules/hero-tags.js?v=20261005-hero-info-panel-v2-20261203-r1';
import { setupThumbnailWarmup } from './gallery-modules/thumbnail-warmup.js?v=20260608-thumbnail-warmup-v1-20261203-r1';
import { setupFaviconCropper } from './gallery-modules/favicon-cropper.js';
import { setupBackToTopButton } from './gallery-modules/back-to-top.js?v=20261023-compact-scroll-v2-20261203-r1';
import { setupGallerySearchPickers } from './gallery-modules/searchable-gallery-picker.js?v=20260920-bounded-gallery-picker-v2-20261203-r1';
import { setupPictureManager } from './gallery-modules/picture-manager.js?v=20261127-gallery-move-v3-20261203-r1';
import { setupAdminDatePickers } from './gallery-modules/admin-date-picker.js?v=20261023-publication-local-time-v2-20261203-r1';
import { setupSimbriefDescriptionGenerator } from './gallery-modules/admin-simbrief-description.js?v=20261008-legacy-ofp-dispatch-fl-v3-20261203-r1';
import { setupSimbriefOfpViewer } from './gallery-modules/simbrief-ofp-viewer.js?v=20261012-gallery-pdf-documents';
import {
    setupGalleryPdfDocuments,
} from './gallery-modules/admin-pdf-documents.js?v=20261115-pdf-title-v2-20261203-r1';
import { setupGalleryMusic } from './gallery-modules/admin-gallery-music.js?v=20261102-repeat-modes-v1-20261203-r1';
import { setupAdminMusic } from './gallery-modules/admin-music.js?v=20261102-album-song-edit-20261203-r1';
import {
    setupGalleryMusicPlayback,
} from './gallery-modules/gallery-music-player.js?v=20261102-repeat-modes-v1';
import {
    setupGalleryMediaPanels,
} from './gallery-modules/gallery-media-panels.js?v=20261024-short-presentation-v1-20261203-r1';
import { setupAdminRouteNavdata } from './gallery-modules/admin-route-navdata.js?v=20261021-smart-photo-tags-v2-20261203-r1';
import { setupAdminGalleryCompactEditor } from './gallery-modules/admin-gallery-compact-editor.js?v=20261102-images-preference-v2-20261203-r1';
import { setupAdminGalleryImages } from './gallery-modules/admin-gallery-images.js?v=20261020-shift-range-v1';
import { setupAdminNavigationDataPanel } from './gallery-modules/admin-navdata-panel.js?v=20261002-navdata-layout-v1-20261203-r1';
import { setupOpenAITextAssist } from './gallery-modules/admin-openai-text-assist.js?v=20261003-admin-scoped-i18n-v1-20261203-r1';
import { setupPublicHomeSearch } from './gallery-modules/public-home-search.js?v=20261022-search-keyboard-v2-20261203-r1';
import { setupAdminSettingsSearch } from './gallery-modules/admin-settings-search.js?v=20261002-settings-workspace-v1-20261203-r1';
import { setupThemeAppearanceWorkspace } from './gallery-modules/admin-theme-appearance-workspace.js?v=20261027-compact-appearance-v2-20261203-r1';
import { setupThemeLanguageWorkspace } from './gallery-modules/admin-theme-language-workspace.js?v=20261027-compact-language-v3-20261203-r1';
import { setupAdminTelemetryWorkspace } from './gallery-modules/admin-telemetry-workspace.js?v=20261027-compact-telemetry-v2-20261203-r1';
import { setupAdminTagsWorkspace } from './gallery-modules/admin-tags-workspace.js?v=20261027-compact-tags-v2';
import { setupAdminFeatures } from './gallery-modules/admin-features.js?v=20261113-account-release-email-v1-20261203-r1';
import { setupAdminSettingsWorkspace } from './gallery-modules/admin-settings-workspace.js?v=20261027-compact-feature-settings-v1-20261203-r1';
import { setupAdminDashboardWorkspace } from './gallery-modules/admin-dashboard-workspace.js?v=20261102-gallery-motion-v2-20261203-r1';
import { setupAdminSetupWizard } from './gallery-modules/admin-setup-wizard.js?v=20261009-visual-editor-overlay-routing-20261203-r1';
import { setupAdminLanguageSelectorDesign } from './gallery-modules/admin-language-selector-design.js?v=20261002-theme-language-v1-20261203-r1';
import { setupAdminSmartGalleries } from './gallery-modules/admin-smart-galleries.js?v=20261021-smart-photo-tags-v2-20261203-r1';
import { setupAdminUpdateJobs } from './gallery-modules/admin-update-jobs.js?v=20261202-automatic-retry-v2-20261203-r1';
import { setupAdminGalleryMigration } from './gallery-modules/admin-gallery-migration.js?v=20260920-gallery-migration-policy-v3-20261203-r1';
import { setupAdminGalleryDateSuggestions } from './gallery-modules/admin-gallery-date-suggestion.js?v=20261003-admin-scoped-i18n-v1-20261203-r1';
import { setupAdminGalleryTitleCompletion } from './gallery-modules/admin-gallery-title-completion.js?v=20260920-gallery-title-completion-policy-v4-20261203-r1';
import { setupAdminCooperativeGalleries } from './gallery-modules/admin-cooperative-galleries.js?v=20261021-smart-photo-tags-v2-20261203-r1';
import { setupAdminDuplicatePhotoDetector } from './gallery-modules/admin-duplicate-photo-detector.js?v=20260902-mutation-stage3-v2-20261203-r1';
import { setupAdminStorageStatistics } from './gallery-modules/admin-storage-statistics.js?v=20261004-storage-update-all-v3-20261203-r1';
import { setupAdminGalleryReport } from './gallery-modules/admin-gallery-report.js?v=20260920-admin-gallery-report-policy-v3-20261203-r1';
import { setupGalleryConsistency } from './gallery-modules/gallery-consistency.js?v=20261101-consistency-findings-v8-20261203-r1';
import { setupAdminCron } from './gallery-modules/admin-cron.js?v=20261023-cron-v6';
import { setupAdminMaintenanceCenter } from './gallery-modules/admin-maintenance-center.js?v=20261102-shared-switch-v2-20261203-r1';
import { setupAdminGalleryBenchmark } from './gallery-modules/admin-gallery-benchmark.js?v=20260820-benchmark-diagnostics-v4.2-r2-20261203-r1';
import { setupAdminSearchDiagnostics } from './gallery-modules/admin-search-diagnostics.js?v=20260913-search-diagnostics-v1-20261203-r1';
import { setupPublicThumbnailRenderDiagnostics } from './gallery-modules/public-thumbnail-render-diagnostics.js?v=20260809-thumbnail-render-diagnostics-v3-20261203-r1';
import { setupVoteForms } from './gallery-modules/votes.js?v=20260512-lightbox-vote-clone-widget-v6-20261203-r1';
import { setupViewerFavourites } from './gallery-modules/viewer-favourites.js?v=20260818-viewer-favourites-v1-20261203-r1';
import { setupGalleryDownload } from './gallery-modules/gallery-download.js?v=20260903-download-capability-stage4-v3-20261203-r1';
import { setupAdminBulkSelection, setupGalleryBulkDeleteConfirmation, setupImageBulkDeleteConfirmation, setupImageBulkMoveFields, setupThumbnailCacheDeleteConfirmation } from './gallery-modules/admin-bulk-actions.js?v=20261102-gallery-search-v2-20261203-r1';
import { setupTagSuggestions, setupGalleryLightbox } from './gallery-modules/lightbox-deferred.js?v=20261102-repeat-modes-v3-20261203-r1';
import { setupQuickPhotoTags } from './gallery-modules/quick-photo-tags.js?v=20261127-quick-tag-viewport-guard-v6-20261203-r1';
import {
    setupAdminGalleryFilters,
    setupAdminGalleryTree,
    setupAdminTabs,
    setupAdminNestedTabs,
    setupAdminGalleryReordering,
    setupAdminImageReordering,
    setupPublicGalleryPageReordering,
    setupAdminLogStatusForms,
    setupAdminLogLiveFilters,
    setupGalleryRefreshProgress,
    setupGalleryUploadProgress,
    setupAdminGallerySidePanel,
    completeCoreGalleryMutationInCurrentView,
    setupPictureGame,
    setupThumbnailProgress,
    setupAdminNavdataUpdateFeedback,
    setupAdminMediaRenamer,
    setupAdminMetadataOrganizer,
    setupAdminTrashActions,
} from './gallery-modules/admin-operations.js?v=20261127-gallery-move-v5-20261203-r1';

/**
 * Runs a setup callback after the DOM is ready.
 *
 * Most module scripts run after parsing, but this helper documents the expected
 * timing and protects the few setup routines that measure DOM layout or attach
 * pointer handlers to late-rendered admin tables.
 *
 * @param {function():void} callback Feature setup function that expects parsed DOM nodes.
 * @return {void} Runs the callback immediately or installs a one-time DOMContentLoaded handler.
 */
function runWhenDomReady(callback) {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', callback, {once: true});
        return;
    }
    callback();
}

/**
 * Load progressive public thumbnail behavior only when the server selected that renderer for this page.
 *
 * Logged-in visitors share gallery.js with Admin pages, so a conditional dynamic import keeps the progressive
 * implementation out of Admin-only module work while preserving the same public renderer lifecycle as anonymous pages.
 *
 * @returns {void} Requests the renderer module when progressive thumbnail markup is present.
 */
function setupProgressiveThumbnailRendererWhenPresent() {
    if (!document.querySelector('img[data-progressive-thumbnail]')) {
        return;
    }
    import('./gallery-modules/progressive-thumbnail-renderer.js?v=20260824-aspect-aware-thumbnail-selection-v2-20261203-r1')
        .then((module) => module.setupProgressiveThumbnailRenderer?.())
        .catch(() => {});
}

/**
 * Load the browser probe runner only on the server-rendered active Test run.
 * The start form remains usable before the reload that introduces the panel.
 *
 * @returns {void} Starts optional probe setup after loading its module.
 */
function setupAdminTestRunWhenActive() {
    if (!document.querySelector('[data-admin-test-run-panel][data-test-run-active="1"]')) {
        return;
    }
    import('./gallery-modules/admin-test-run.js?v=20260821-admin-test-run-v1.1.3-20261203-r1')
        .then((module) => module.setupAdminTestRun())
        .catch((error) => {
            console.error('The active Admin Test run module could not start.', error);
        });
}

/**
 * Boots all gallery browser features.
 *
 * Each setup function is null-safe. Pages that do not contain the corresponding
 * controls simply return from that module, so the same entrypoint can be loaded
 * on public gallery pages, admin pages, setup pages, and utility screens.
 *
 * @returns {void} Start the available browser features.
 */
function bootGalleryBrowserFeatures() {
    setupAdminBulkSelection();
    setupAdminGalleryDateSuggestions();
    setupAdminGalleryTitleCompletion();
    setupAdminCooperativeGalleries();
    setupAdminDuplicatePhotoDetector();
    setupAdminStorageStatistics();
    setupAdminGalleryReport();
    setupGalleryConsistency();
    setupAdminMaintenanceCenter();
    setupAdminCron();
    setupAdminGalleryBenchmark();
    setupAdminSearchDiagnostics();
    setupAdminTestRunWhenActive();
    setupPublicThumbnailRenderDiagnostics();
    setupGalleryBulkDeleteConfirmation();
    setupImageBulkDeleteConfirmation();
    setupGallerySearchPickers();
    setupImageBulkMoveFields();
    setupThumbnailCacheDeleteConfirmation();
    setupAdminNavigation();
    // Consume the explicit editor target before tabs normalize dashboard URLs.
    setupAdminGallerySidePanel();
    setupAdminTabs();
    setupAdminNestedTabs();
    setupAdminDatePickers();
    setupSimbriefDescriptionGenerator();
    setupAdminGalleryCompactEditor();
    setupAdminGalleryImages();
    setupOpenAITextAssist();
    setupAdminGalleryMigration();
    setupAdminMediaRenamer();
    setupAdminMetadataOrganizer();
    setupAdminTrashActions();
    setupAdminGalleryFilters();
    setupAdminGalleryTree();
    setupAdminGalleryReordering();
    setupThumbnailProgress();
    setupGalleryRefreshProgress();
    setupGalleryUploadProgress();
    setupPictureGame();
    setupAdminLogStatusForms();
    setupAdminLogLiveFilters();
    setupVoteForms();
    setupViewerFavourites();
    setupGalleryDownload();
    setupBackToTopButton();
    setupThemeOverrideForm();
    setupAdminPublicWidgets();
    setupPublicContentWidgets();
    setupHeroTagDisclosure();
    setupFaviconCropper();
    setupTagSuggestions();
    setupQuickPhotoTags();
    setupGalleryLightbox();
    setupSimbriefOfpViewer();
    setupGalleryPdfDocuments();
    setupGalleryMusic();
    setupAdminMusic();
    setupGalleryMusicPlayback();
    setupGalleryMediaPanels();
    setupPictureManager(completeCoreGalleryMutationInCurrentView);
    setupPublicHomeSearch();
    setupAdminTagsWorkspace();
    setupAdminFeatures();
    setupAdminSettingsWorkspace();
    setupAdminDashboardWorkspace();
    setupAdminSettingsSearch();
    setupAdminSetupWizard();
    setupAdminLanguageSelectorDesign();
    setupThemeLanguageWorkspace();
    setupAdminTelemetryWorkspace();
    setupThemeAppearanceWorkspace();
    setupAdminSmartGalleries();
    setupAdminUpdateJobs();

    runWhenDomReady(setupAdminNavdataUpdateFeedback);
    runWhenDomReady(setupAdminRouteNavdata);
    runWhenDomReady(setupAdminNavigationDataPanel);
    runWhenDomReady(setupProgressiveThumbnailRendererWhenPresent);
    runWhenDomReady(setupThumbnailWarmup);
    runWhenDomReady(setupAdminImageReordering);
    runWhenDomReady(setupPublicGalleryPageReordering);
}

bootGalleryBrowserFeatures();
