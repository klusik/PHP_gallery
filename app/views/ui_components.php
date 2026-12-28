<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/views/ui_components.php
 * Module Type: Shared View Helpers
 * Purpose: Render canonical semantic interface components.
 * Responsibilities:
 *   - Provide escaped markup for fields, surfaces, contextual help and disclosure.
 *   - Preserve native HTML semantics and caller supplied accessible attributes.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;

/** Machine-readable contracts for shared presentation components.
 * Source scopes and exceptions are intentionally narrow so callers can build
 * deterministic checks without inferring ownership from every repeated class.
 *
 * @return array<string,array{
 *     stylesheet:string, classes:list<string>, tokens:list<string>, states:list<string>,
 *     variants:list<string>, legacy_consumers:list<string>, verification:list<string>,
 *     semantic_markup:string, renderers:list<string>, js_responsibilities:list<string>,
 *     properties:list<string>, source_scope:array<string,array<string,string>>,
 *     legacy_exceptions:list<string>, css_aliases:list<string>, owned_declarations:list<string>,
 *     rendered_parts?:array<string,array{tags:list<string>,properties:list<string>,attributes?:array<string,?string>}>,
 *     js_scope?:array<string,list<string>>, token_sources?:array<string,list<string>>,
 *     passive_specimens?:array<string,array<string,array{renderer:string,tag:string,class:string,
 *         reason:string,browser_fixture:string}>>,
 *     specialized_consumers?:array<string,array<string,array{owner:string,purpose:string,
 *         reason:string,browser_fixture:string}>>,
 *     theme_tokens?:list<string>
 * }> Contracts indexed by family. Source scopes map files to stable markup hooks
 *     and their required classes. Declaration names also match longhands.
 */
function view_ui_component_registry(): array
{
    $standardAppearance = [
        'background', 'border', 'outline', 'font', 'color', 'box-shadow',
        'backdrop-filter', '-webkit-backdrop-filter', 'line-height', 'text-decoration',
    ];
    return [
        'field' => [
            'stylesheet' => 'ui-field.css',
            'classes' => ['ui-field', 'ui-field__label', 'ui-field__control', 'ui-field__description', 'ui-field__feedback'],
            'tokens' => [
                '--ui-control-height', '--ui-control-radius', '--ui-danger',
                '--ui-field-bg', '--ui-field-border', '--ui-field-padding-x',
                '--ui-focus-ring', '--ui-text', '--ui-text-muted',
                '--ui-touch-height',
            ],
            'states' => ['invalid', 'disabled'],
            'variants' => ['Native input', 'Textarea', 'Select'],
            'semantic_markup' => 'Label associated with native input, textarea, or select; descriptions and feedback referenced by aria-describedby.',
            'renderers' => ['view_ui_field'],
            'js_responsibilities' => [],
            'properties' => ['native control semantics', 'accessible name', 'description and feedback association'],
            'source_scope' => [
                'app/views/admin_settings.php' => ['.admin-settings-field' => 'ui-field'],
                'app/views/admin_gallery_edit_tabs.php' => [
                    '#admin-gallery-title' => 'ui-field__control',
                    '#admin-gallery-description' => 'ui-field__control',
                    '#admin-gallery-tags' => 'ui-field__control',
                ],
                'app/views/admin_cooperative_galleries.php' => ['data-cooperative-code' => 'ui-field__control'],
                'app/views/admin_gallery_forms.php' => [
                    'data-simbrief-identifier' => 'ui-field__control',
                    'data-gallery-title-completion-input' => 'ui-field__control',
                    'data-gallery-description-textarea' => 'ui-field__control',
                    'data-content-language-select' => 'ui-field__control',
                ],
                'app/views/admin_uploads.php' => ['data-icloud-url' => 'ui-field__control'],
                'app/views/admin_media_renamer.php' => [
                    '.admin-media-renamer-single' => 'ui-field',
                    '.admin-media-renamer-search' => 'ui-field',
                ],
                'app/views/gallery_consistency.php' => ['data-consistency-scope' => 'ui-field__control'],
                'app/views/admin_music.php' => ['#admin-music-query' => 'ui-field__control'],
                'app/views/admin_configuration_audit.php' => [
                    'data-audit-search' => 'ui-field__control',
                    'data-audit-filter' => 'ui-field__control',
                ],
                'app/views/admin_log_archive_policy.php' => ['data-admin-log-processing-mode' => 'ui-field__control'],
                'app/views/public_search.php' => ['.public-home-search-input' => 'ui-field__control'],
                'app/views/public_gallery_controls.php' => ['#gallery-access-password' => 'ui-field__control'],
                'app/views/viewer_collections.php' => [
                    '#viewer-collection-create-title' => 'ui-field__control',
                    '#viewer-collection-detail-title' => 'ui-field__control',
                ],
                'app/views/viewer_collection_shares.php' => ['.viewer-collection-share-url' => 'ui-field__control'],
                'app/views/admin_public_inline.php' => [
                    'name="title"' => 'ui-field__control',
                    'name="visibility"' => 'ui-field__control',
                    'name="sort_order"' => 'ui-field__control',
                    'name="editorial_rating"' => 'ui-field__control',
                    'name="tags"' => 'ui-field__control',
                ],
                'app/views/navigation_data.php' => ['name="ident"' => 'ui-field__control'],
                'app/views/smart_galleries.php' => ['data-smart-gallery-placement-mode' => 'ui-field__control'],
                'app/views/upload_automation.php' => ['data-admin-copy-input' => 'ui-field__control'],
                'app/views/viewer_accounts.php' => ['#viewer-login-remember-description' => 'ui-field__description'],
            ],
            'rendered_parts' => [
                'ui-field__control' => [
                    'tags' => ['input', 'textarea', 'select'],
                    'properties' => [
                        'color', 'background-color', 'border-top-color', 'border-top-style',
                        'border-radius', 'font-size', 'line-height', 'min-height',
                    ],
                ],
            ],
            'js_scope' => [
                'public/assets/gallery-modules/admin-refresh-progress.js' => [
                    '<select class="ui-field__control" name="target_gallery_id">',
                ],
            ],
            'legacy_consumers' => [],
            'legacy_exceptions' => ['Date, range, file and color inputs have specialist controls and native semantics.'],
            'verification' => ['Literal pilot hooks and CSS ownership', 'Settings, mounted editor and viewer browser fixtures'],
            'css_aliases' => [],
            'owned_declarations' => [
                'background', 'border', 'outline', 'font', 'color',
                'box-shadow', 'backdrop-filter', 'line-height',
            ],
        ],
        'surface' => [
            'stylesheet' => 'ui-surface.css',
            'classes' => ['ui-surface', 'ui-surface--flat', 'ui-surface--subtle', 'ui-surface--translucent', 'ui-surface--elevated', 'ui-surface--media', 'admin-gallery-identity-card'],
            'tokens' => [
                '--ui-border', '--ui-surface-bg', '--ui-surface-media',
                '--ui-surface-padding', '--ui-surface-radius', '--ui-surface-shadow',
                '--ui-surface-subtle', '--ui-surface-translucent', '--ui-text',
            ],
            'states' => [],
            'variants' => ['Standard', 'Flat', 'Subtle', 'Translucent', 'Elevated', 'Media'],
            'semantic_markup' => 'Neutral wrapper; variant changes surface treatment only.',
            'renderers' => ['view_ui_surface'],
            'js_responsibilities' => [],
            'properties' => ['surface', 'border', 'radius'],
            'source_scope' => [
                'app/views/admin_settings.php' => ['data-admin-settings-savebar' => 'ui-surface ui-surface--elevated'],
                'app/views/admin_gallery_edit_tabs.php' => [
                    '.admin-gallery-identity-card' => 'ui-surface ui-surface--subtle',
                    '.admin-gallery-smart-attachments' => 'ui-surface',
                ],
                'app/views/admin_gallery_forms.php' => [
                    '.gallery-create-content' => 'ui-surface',
                    '.gallery-create-settings' => 'ui-surface',
                    '.gallery-create-destination' => 'ui-surface ui-surface--subtle',
                    '.admin-content-language-options' => 'ui-surface ui-surface--elevated',
                    '.admin-gallery-route-content' => 'ui-surface ui-surface--elevated',
                    'data-content-translation-language' => 'ui-surface ui-surface--flat',
                    'data-simbrief-description-tool' => 'ui-surface',
                ],
                'app/views/admin_cooperative_galleries.php' => ['.cooperative-card' => 'ui-surface ui-surface--translucent'],
                'app/views/admin_cooperative_proposals.php' => ['.cooperative-card' => 'ui-surface ui-surface--translucent'],
                'app/views/admin_uploads.php' => ['data-gallery-upload-preview' => 'ui-surface ui-surface--subtle'],
                'app/views/admin_music.php' => [
                    '.admin-music-catalog' => 'ui-surface',
                    '.admin-music-album-sidebar' => 'ui-surface',
                    '.admin-music-album-detail' => 'ui-surface',
                    '.admin-music-bulk' => 'ui-surface',
                ],
                'app/views/admin_log_archive_policy.php' => ['.admin-log-archive-segment-picker' => 'ui-surface'],
                'app/views/admin_gallery_discovery.php' => ['.gallery-create-actions' => 'ui-surface ui-surface--elevated'],
                'app/views/navigation_data.php' => ['.admin-navdata-panel' => 'ui-surface ui-surface--subtle'],
                'app/views/public_search.php' => ['.public-home-search-results' => 'ui-surface ui-surface--media ui-surface--elevated'],
                'app/views/public_gallery_controls.php' => [
                    '.public-subgallery-sort-toolbar' => 'ui-surface',
                    '.picture-manager-toolbar' => 'ui-surface ui-surface--elevated',
                    '.picture-manager-panel' => 'ui-surface ui-surface--translucent ui-surface--elevated',
                ],
                'app/views/viewer_collections.php' => ['.viewer-collection-add-menu' => 'ui-surface'],
                'app/views/admin_media_renamer.php' => ['.admin-media-renamer-gallery-picker' => 'ui-surface'],
                'app/views/public_gallery_pages.php' => ['.quick-photo-tag-popover' => 'ui-surface ui-surface--media'],
                'app/views/public_gallery_lightbox.php' => [
                    '.gallery-media-panel' => 'ui-surface',
                    '.presentation-consent' => 'ui-surface',
                ],
                'app/views/smart_galleries.php' => [
                    'data-smart-gallery-editor-workspace' => 'ui-surface',
                    '.admin-smart-gallery-save-bar' => 'ui-surface',
                ],
                'app/views/upload_automation.php' => [
                    '.admin-gallery-api' => 'ui-surface',
                    '.admin-upload-automation-manager-heading' => 'ui-surface',
                    '.admin-upload-automation-manager' => 'ui-surface',
                ],
                'app/views/viewer_accounts.php' => ['.viewer-login' => 'ui-surface ui-surface--subtle'],
            ],
            'legacy_consumers' => [],
            'legacy_exceptions' => ['Fullscreen viewer media, map layers and thumbnail aspect ratios remain feature layout.'],
            'verification' => ['Literal pilot hooks and CSS ownership', 'Catalog palette and actual mounted panel cascade'],
            'css_aliases' => [],
            'owned_declarations' => [
                'background', 'border', 'outline', 'font', 'color',
                'box-shadow', 'backdrop-filter', 'line-height',
            ],
        ],
        'help' => [
            'stylesheet' => 'ui-help.css',
            'classes' => ['ui-help', 'ui-help__trigger', 'ui-help__panel'],
            'tokens' => [
                '--ui-accent', '--ui-border', '--ui-control-height',
                '--ui-control-radius', '--ui-focus-ring', '--ui-surface-bg',
                '--ui-surface-radius', '--ui-surface-shadow', '--ui-surface-translucent',
                '--ui-text', '--ui-touch-height',
            ],
            'states' => ['open'],
            'variants' => ['Native details fallback', 'Native popover'],
            'semantic_markup' => 'Native details/summary disclosure with trigger-anchored help panel.',
            'renderers' => ['view_ui_help'],
            'js_responsibilities' => [],
            'properties' => ['trigger', 'panel', 'focus appearance'],
            'source_scope' => [
                'app/views/admin_settings.php' => [
                    '.admin-settings-help' => 'ui-help__trigger',
                    '.admin-settings-help-panel' => 'ui-help__panel',
                ],
                'app/views/admin_cron.php' => ['.cron-help' => 'ui-help'],
                'app/views/admin_music.php' => ['.admin-music-upload-help' => 'ui-help'],
                'app/views/admin_storage_statistics.php' => ['.admin-storage-help' => 'ui-help'],
                'app/views/admin_dashboard_sections.php' => ['data-cache-help' => 'ui-help'],
                'app/views/admin_gallery_forms.php' => ['.gallery-description-format-help' => 'ui-help'],
                'app/views/public_gallery_controls.php' => [
                    '.public-gallery-control-help' => 'ui-help',
                    '.public-gallery-control-help-panel' => 'ui-help__panel',
                    '.picture-manager-help-toggle' => 'ui-help__trigger',
                    '.picture-manager-help' => 'ui-help__panel',
                ],
                'app/views/gallery_consistency.php' => [
                    '.consistency-help' => 'ui-help',
                    '.consistency-help-content' => 'ui-help__panel',
                ],
            ],
            'legacy_consumers' => [],
            'legacy_exceptions' => ['Fullscreen viewer help retains its overlay lifecycle.'],
            'verification' => ['Literal trigger and panel hooks', 'Catalog and Settings keyboard/dismissal checks'],
            'css_aliases' => [],
            'owned_declarations' => [
                'background', 'border', 'outline', 'font', 'color',
                'box-shadow', 'backdrop-filter', 'line-height',
            ],
        ],
        'disclosure' => [
            'stylesheet' => 'ui-disclosure.css',
            'classes' => [
                'ui-disclosure', 'ui-disclosure--flat', 'ui-disclosure--popover',
                'ui-disclosure__summary', 'ui-disclosure__body', 'admin-content-translations',
            ],
            'tokens' => [
                '--ui-border', '--ui-control-height', '--ui-control-radius', '--ui-focus-ring',
                '--ui-surface-bg', '--ui-surface-radius', '--ui-surface-subtle', '--ui-text',
                '--ui-touch-height',
            ],
            'states' => ['open'],
            'variants' => ['In-flow details', 'Flat group', 'Anchored action popover'],
            'semantic_markup' => 'Native details/summary with a content body. The anchored variant uses a named native trigger for its action popover.',
            'renderers' => ['view_ui_disclosure'],
            'js_responsibilities' => [],
            'properties' => ['summary', 'body', 'open state'],
            'source_scope' => [
                'app/views/admin_gallery_forms.php' => [
                    '.admin-content-translations' => 'ui-disclosure',
                    '.admin-content-translation-list' => 'ui-disclosure__body',
                    '.gallery-create-simbrief' => 'ui-disclosure ui-disclosure--flat',
                    '.admin-gallery-advanced-settings' => 'ui-disclosure ui-disclosure--flat',
                    'data-content-language-picker' => 'ui-disclosure ui-disclosure--popover',
                    '.admin-gallery-route-disclosure' => 'ui-disclosure ui-disclosure--popover',
                ],
                'app/views/admin_gallery_edit_tabs.php' => [
                    '.admin-simbrief-legacy-disclosure' => 'ui-disclosure',
                    '.admin-simbrief-legacy-replace' => 'ui-disclosure',
                    '.admin-smart-attachment-picker' => 'ui-disclosure',
                ],
                'app/views/admin_gallery_edit_components.php' => ['.admin-editor-advanced-tools' => 'ui-disclosure'],
                'app/views/admin_uploads.php' => ['.gallery-upload-advanced' => 'ui-disclosure'],
                'app/views/admin_cron.php' => ['.cron-row-detail' => 'ui-disclosure ui-disclosure--popover'],
                'app/views/admin_configuration_audit.php' => ['.admin-configuration-audit-more' => 'ui-disclosure ui-disclosure--popover'],
                'app/views/admin_dashboard.php' => ['.admin-navdata-import-details' => 'ui-disclosure ui-disclosure--flat'],
                'app/views/admin_dashboard_sections.php' => [
                    '.admin-media-details' => 'ui-disclosure ui-disclosure--flat',
                    '.admin-content-reset-details' => 'ui-disclosure ui-disclosure--flat',
                    '.admin-thumbnail-check-galleries' => 'ui-disclosure ui-disclosure--flat',
                    'data-cache-unverified' => 'ui-disclosure ui-disclosure--flat',
                    'data-cache-diagnostics' => 'ui-disclosure ui-disclosure--flat',
                ],
                'app/views/admin_log_archive_policy.php' => [
                    '.admin-log-archive-policy-editor' => 'ui-disclosure',
                    '.admin-log-archive-policy-form' => 'ui-disclosure__body',
                    '.admin-log-archive-diagnostics' => 'ui-disclosure',
                    '.admin-log-archive-diagnostics-content' => 'ui-disclosure__body',
                    '.admin-log-archive-evidence' => 'ui-disclosure ui-disclosure--flat',
                    '.admin-log-archive-evidence-content' => 'ui-disclosure__body',
                ],
                'app/views/admin_log_incidents.php' => ['.admin-log-archive-help' => 'ui-disclosure ui-disclosure--flat'],
                'app/views/admin_language_settings.php' => [
                    '.theme-language-design-colors' => 'ui-disclosure ui-disclosure--flat',
                    '.theme-language-design-spacing' => 'ui-disclosure ui-disclosure--flat',
                ],
                'app/views/admin_theme.php' => [
                    '.theme-language-import' => 'ui-disclosure ui-disclosure--flat',
                    '.admin-language-key-details' => 'ui-disclosure ui-disclosure--flat',
                    '.admin-language-conventions' => 'ui-disclosure ui-disclosure--flat',
                    '.theme-layout-details' => 'ui-disclosure ui-disclosure--flat',
                    '.theme-media-details' => 'ui-disclosure ui-disclosure--flat',
                ],
                'app/views/admin_render_profiler.php' => ['data-admin-render-profile' => 'ui-disclosure'],
                'app/views/navigation_data.php' => ['.admin-navdata-rules-panel' => 'ui-disclosure'],
                'app/views/viewer_accounts.php' => [
                    'data-admin-viewer-security' => 'ui-disclosure ui-disclosure--flat',
                    '.admin-viewer-row-actions' => 'ui-disclosure ui-disclosure--flat',
                ],
                'app/views/admin_media_renamer.php' => ['.admin-media-renamer-plan-card' => 'ui-disclosure'],
                'app/views/admin_music.php' => [
                    '.admin-music-preferences' => 'ui-disclosure ui-disclosure--popover',
                    '.admin-music-merge' => 'ui-disclosure ui-disclosure--popover',
                    '.admin-music-variants' => 'ui-disclosure ui-disclosure--popover',
                    '.admin-music-locations' => 'ui-disclosure ui-disclosure--popover',
                    '.admin-music-edit' => 'ui-disclosure ui-disclosure--popover',
                    '.admin-music-split' => 'ui-disclosure ui-disclosure--popover',
                    '.admin-music-album-options' => 'ui-disclosure ui-disclosure--popover',
                ],
                'app/views/viewer_collections.php' => [
                    '.viewer-collection-add-button' => 'ui-disclosure__summary',
                    '.viewer-collection-add-menu' => 'ui-disclosure__body',
                ],
                'app/views/public_gallery_controls.php' => ['.picture-manager-create-disclosure' => 'ui-disclosure'],
                'app/views/public_gallery_lightbox.php' => ['.gallery-media-widget' => 'ui-disclosure ui-disclosure--popover'],
            ],
            'rendered_parts' => [
                'ui-disclosure' => [
                    'tags' => ['details'],
                    'properties' => ['background-color', 'border-top-color', 'border-top-width', 'border-radius'],
                ],
                'ui-disclosure__summary' => [
                    'tags' => ['summary'],
                    'properties' => ['color', 'font-size', 'min-height'],
                ],
            ],
            'legacy_consumers' => [],
            'legacy_exceptions' => [
                'Public tag disclosure uses compact chip presentation and the native details lifecycle.',
            ],
            'verification' => ['Literal pilot hooks and CSS ownership', 'Catalog and mounted translation content behavior'],
            'css_aliases' => [],
            'owned_declarations' => [
                'background', 'border', 'outline', 'font', 'color',
                'box-shadow', 'backdrop-filter', 'line-height',
            ],
        ],
        'feedback' => [
            'stylesheet' => 'ui-feedback.css',
            'classes' => ['ui-feedback', 'ui-feedback--notice'],
            'tokens' => [
                '--ui-border', '--ui-control-radius', '--ui-danger',
                '--ui-feedback-caution', '--ui-feedback-positive', '--ui-surface-subtle',
                '--ui-text',
            ],
            'states' => ['info', 'working', 'saving', 'saved', 'unsaved', 'recovering', 'waiting', 'uncertain', 'success', 'warning', 'error', 'decision'],
            'variants' => ['Inline', 'Notice'],
            'semantic_markup' => 'Status container uses data-ui-state; role/live-region are chosen by feature according to message urgency. Optional notice variant.',
            'renderers' => [],
            'js_responsibilities' => [
                'admin-settings-workspace.js publishes save, retry and recovery states.',
                'gallery-download.js, lightbox.js and admin-browser-upload.js publish feature feedback.',
            ],
            'properties' => ['state accent', 'compact layout', 'notice variant'],
            'source_scope' => [
                'app/views/admin_settings.php' => [
                    'data-admin-settings-changes' => 'ui-feedback',
                    'data-admin-settings-feedback' => 'ui-feedback',
                    'data-admin-settings-errors' => 'ui-feedback ui-feedback--notice',
                ],
                'app/views/admin_tags.php' => ['data-admin-tags-empty' => 'ui-feedback'],
                'app/views/admin_configuration_audit.php' => ['.admin-configuration-audit-feedback' => 'ui-feedback'],
                'app/views/public_gallery_pages.php' => [
                    'data-download-warning' => 'ui-feedback',
                    'id="gallery-download-status"' => 'ui-feedback',
                    '.quick-photo-tag-status' => 'ui-feedback',
                ],
                'app/views/public_gallery_controls.php' => ['.picture-manager-status' => 'ui-feedback'],
                'app/views/public_gallery_lightbox.php' => [
                    'data-lightbox-description-status' => 'ui-feedback',
                ],
                'app/views/admin_gallery_edit_tabs.php' => [
                    'data-simbrief-dispatch-error' => 'ui-feedback',
                ],
                'app/views/admin_dashboard.php' => [
                    'data-admin-gallery-list-empty' => 'ui-feedback',
                    'data-admin-gallery-order-status' => 'ui-feedback',
                    'data-gallery-filter-summary' => 'ui-feedback',
                    'data-navdata-update-status' => 'ui-feedback',
                ],
                'app/views/admin_theme.php' => [
                    '.theme-custom-css-error' => 'ui-feedback ui-feedback--notice',
                    'data-visual-editor-availability' => 'ui-feedback',
                    'data-css-override-status' => 'ui-feedback',
                    'data-css-override-message' => 'ui-feedback',
                ],
                'app/views/navigation_data.php' => ['data-admin-navdata-lookup-result' => 'ui-feedback ui-feedback--notice'],
                'app/views/admin_cooperative_galleries.php' => [
                    'data-cooperative-status' => 'ui-feedback',
                    'data-cooperative-error-message' => 'ui-feedback ui-feedback--notice',
                ],
                'app/views/admin_gallery_forms.php' => ['data-simbrief-status' => 'ui-feedback'],
                'app/views/admin_logs.php' => [
                    'data-admin-log-live-state' => 'ui-feedback',
                    'data-admin-log-export-state' => 'ui-feedback',
                    'data-admin-log-group-members-state' => 'ui-feedback',
                ],
                'app/views/admin_telemetry.php' => ['data-telemetry-feedback' => 'ui-feedback'],
                'app/views/admin_trash.php' => [
                    'data-admin-trash-settings-status' => 'ui-feedback',
                    'data-admin-trash-status' => 'ui-feedback',
                ],
                'app/views/admin_music.php' => ['data-admin-music-upload-status' => 'ui-feedback'],
                'app/views/gallery_consistency.php' => ['data-consistency-status' => 'ui-feedback'],
                'app/views/upload_automation.php' => ['data-admin-copy-status' => 'ui-feedback'],
            ],
            'js_scope' => [
                'public/assets/gallery-modules/public-home-search.js' => [
                    "status.className = 'public-home-search-status ui-feedback'",
                ],
                'public/assets/gallery-modules/theme-customization.js' => [
                    "status.dataset.uiState = unsaved ? 'unsaved' : 'saved'",
                    "message.dataset.uiState = confirmed ? 'success' : 'error'",
                ],
                'public/assets/gallery-modules/admin-navdata-panel.js' => ['result.dataset.uiState = state'],
            ],
            'legacy_exceptions' => [
                'admin_theme.php Theme reset and Custom CSS errors retain the .notice compatibility markup.',
                'ui-feedback.css owns the shared .notice compatibility treatment.',
            ],
            'legacy_consumers' => [],
            'verification' => ['Literal and generated markup, state and CSS ownership', 'Live region and contrast browser fixtures'],
            'css_aliases' => [
                'admin-settings-feedback',
                'admin-settings-form-errors',
                'gallery-download-warning',
                'gallery-download-status',
                'lightbox-description-status',
                'admin-simbrief-dispatch-error',
            ],
            'owned_declarations' => [
                'background', 'border', 'outline', 'font', 'color',
                'box-shadow', 'backdrop-filter', 'line-height', '--feedback-indicator',
            ],
        ],
        'progress' => [
            'stylesheet' => 'ui-progress.css',
            'variants' => ['Determinate', 'Indeterminate', 'Compact detail meter', 'Thin schedule meter'],
            'legacy_consumers' => [],
            'verification' => ['Native tag and Admin progress builder checks', 'Download, Admin upload and operational workspace journeys'],
            'classes' => ['ui-progress', 'ui-progress__bar', 'ui-progress__bar--compact', 'ui-progress__bar--thin', 'ui-progress__label', 'ui-progress__value', 'ui-progress__actions'],
            'tokens' => [
                '--ui-accent', '--ui-border', '--ui-control-radius',
                '--ui-surface-subtle', '--ui-text',
            ],
            'states' => ['preparing', 'transferring', 'confirming', 'complete', 'retrying', 'failed', 'waiting', 'ready', 'running', 'paused', 'cancelled'],
            'semantic_markup' => 'Wrapper carries data-ui-state; native progress.ui-progress__bar has accessible name and honest max/value when determinate.',
            'renderers' => [],
            'js_responsibilities' => [
                'gallery-download.js owns progress measurement and download phases.',
                'admin-core.js builds the shared Admin meter. Upload phases and confirmed counts remain with their transport or job owners.',
                'admin-cron.js recreates the native thin schedule meter when the next run has a measured wait interval.',
            ],
            'properties' => ['label', 'determinate value', 'indeterminate mode', 'optional value and actions'],
            'source_scope' => [
                'app/views/public_gallery_pages.php' => [
                    'data-download-progress-wrap' => 'ui-progress',
                    'data-download-progress' => 'ui-progress__bar',
                ],
                'app/views/admin_dashboard_sections.php' => [
                    'data-admin-discovery-progress' => 'ui-progress',
                    'data-admin-discovery-progress-bar' => 'ui-progress__bar',
                    'data-cache-lifecycle-progress' => 'ui-progress__bar',
                    'data-cache-progress' => 'ui-progress__bar',
                ],
                'app/views/admin_gallery_migration.php' => ['data-gallery-migration-progress-fill' => 'ui-progress__bar'],
                'app/views/admin_gallery_metadata_organizer.php' => ['data-admin-metadata-organizer-progress-bar' => 'ui-progress__bar'],
                'app/views/admin_media_renamer.php' => ['data-admin-media-renamer-progress-bar' => 'ui-progress__bar'],
                'app/views/admin_duplicate_photos.php' => ['data-duplicate-photo-progress-card' => 'ui-progress'],
                'app/views/admin_music.php' => ['data-admin-music-upload-progress' => 'ui-progress'],
                'app/views/admin_maintenance_center.php' => [
                    'data-maintenance-progress-shell' => 'ui-progress',
                    'data-maintenance-progress-bar' => 'ui-progress__bar',
                ],
                'app/views/admin_storage_statistics.php' => ['data-admin-storage-progress-fill' => 'ui-progress__bar'],
                'app/views/admin_cron.php' => ['.cron-wait-progress' => 'ui-progress__bar ui-progress__bar--thin'],
                'app/views/admin_updates.php' => ['data-update-job-progress' => 'ui-progress__bar'],
                'app/views/gallery_consistency.php' => [
                    'data-consistency-progress' => 'ui-progress',
                    'data-consistency-browser-progress' => 'ui-progress',
                    'data-thumbnail-progress-fill' => 'ui-progress__bar',
                ],
                'app/views/public_render_profiler.php' => ['data-gallery-benchmark-progress-bar' => 'ui-progress__bar'],
            ],
            'js_scope' => [
                'public/assets/gallery-modules/admin-browser-upload.js' => [
                    "document.createElement('progress')",
                    "bar.className = 'ui-progress__bar ui-progress__bar--compact'",
                ],
                'public/assets/gallery-modules/admin-cron.js' => [
                    "document.createElement('progress')",
                    "bar.className = 'ui-progress__bar ui-progress__bar--thin cron-wait-progress'",
                ],
            ],
            'legacy_exceptions' => [
                'Cached progress class names resolve to the shared track. The thumbnail-progress wrapper remains a layout hook.',
            ],
            'css_aliases' => [
                'gallery-download-progress-wrap',
                'gallery-download-progress-text',
                'gallery-download-current',
                'thumbnail-progress-bar',
                'thumbnail-progress-bar--compact',
            ],
            'rendered_parts' => [
                'ui-progress__bar' => ['tags' => ['progress'], 'properties' => ['color', 'background-color', 'border-color', 'height']],
                'ui-progress__bar--compact' => ['tags' => ['progress'], 'properties' => ['height']],
            ],
            'owned_declarations' => [
                'background', 'border', 'outline', 'font', 'color',
                'box-shadow', 'backdrop-filter', 'line-height', 'accent-color', 'appearance',
            ],
        ],
        'dialog' => [
            'stylesheet' => 'ui-dialog.css',
            'variants' => ['Modal surface', 'Anchored editor', 'Workspace'],
            'legacy_consumers' => [],
            'verification' => ['Native dialog and CSS ownership', 'Focus, scrim and appearance in production browser fixtures'],
            'classes' => [
                'ui-dialog', 'ui-dialog--anchored', 'ui-dialog__title',
                'ui-dialog__header', 'ui-dialog__body', 'ui-dialog__description',
                'ui-dialog__actions', 'ui-dialog--workspace', 'ui-dialog__workspace-header',
            ],
            'tokens' => [
                '--ui-admin-color-scheme', '--ui-border', '--ui-focus-ring', '--ui-surface-bg',
                '--ui-surface-media', '--ui-surface-radius', '--ui-surface-shadow', '--ui-text',
            ],
            'states' => ['open', 'closed'],
            'semantic_markup' => 'Native dialog labelled by an id-bearing .ui-dialog__title, with .ui-dialog__body and .ui-dialog__actions. The anchored variant leaves the edited object visible. The workspace variant uses a contextual header and expands within the viewport.',
            'renderers' => [],
            'js_responsibilities' => [
                'gallery-download.js and lightbox.js own their native dialog lifecycle and restore focus.',
                'admin-simbrief-description.js owns dispatch dialog lifecycle and dismissal.',
                'admin-theme-appearance-workspace.js drives the catalog dialog examples.',
                'admin-storage-inspector.js owns the contextual workspace lifecycle and focus restoration.',
            ],
            'properties' => ['surface', 'scrim', 'responsive geometry', 'content and action layout', 'focus appearance'],
            'source_scope' => [
                'app/views/admin_storage_statistics.php' => [
                    'data-storage-inspector' => 'ui-dialog ui-dialog--workspace',
                ],
                'app/views/public_gallery_pages.php' => [
                    'data-gallery-download-dialog' => 'ui-dialog',
                ],
                'app/views/public_gallery_lightbox.php' => [
                    'data-lightbox-description-dialog' => 'ui-dialog',
                    'data-lightbox-description-form' => 'ui-dialog__body',
                ],
                'app/views/admin_gallery_edit_tabs.php' => [
                    'data-simbrief-dispatch-dialog' => 'ui-dialog',
                    'data-simbrief-dispatch-form' => 'ui-dialog__body',
                ],
            ],
            'js_scope' => [
                'public/assets/gallery-modules/admin-logs.js' => [
                    "document.createElement('dialog')",
                    "dialog.className = 'ui-dialog admin-log-copy-dialog'",
                ],
                'public/assets/gallery-modules/admin-upload-preview.js' => [
                    "document.createElement('dialog')",
                    "prompt.className = 'gallery-upload-queue-discard-prompt ui-dialog ui-dialog--anchored'",
                ],
            ],
            'legacy_exceptions' => [
                'public_gallery_lightbox.php media viewer and help overlay manage media geometry and player controls.',
                'admin-side-panel.js workspace drawer manages mounted forms, retained upload state and navigation.',
                'theme-visual-editor.js provides a full-viewport editing workspace and isolated preview with native dismissal.',
                'simbrief-ofp-viewer.js provides a native fullscreen document viewer with its own PDF stage and transport.',
            ],
            'specialized_consumers' => [
                'public/assets/gallery-modules/theme-visual-editor.js' => [
                    'visual-css-workspace' => [
                        'owner' => 'public/assets/gallery-modules/theme-visual-editor.js',
                        'purpose' => 'Edit a reversible CSS draft against an isolated public preview.',
                        'reason' => 'The preview and editing controls occupy the viewport as a single workspace.',
                        'browser_fixture' => 'tests/theme_visual_editor_browser_test.mjs',
                    ],
                ],
                'public/assets/gallery-modules/simbrief-ofp-viewer.js' => [
                    'simbrief-ofp-document' => [
                        'owner' => 'public/assets/styles/lightbox.css',
                        'purpose' => 'Present the flight-plan PDF with paging, zoom and fullscreen.',
                        'reason' => 'The native document stage and its transport require viewport-specific PDF geometry.',
                        'browser_fixture' => 'tests/simbrief_ofp_lightbox_browser_test.mjs',
                    ],
                ],
            ],
            'css_aliases' => [
                'gallery-download-dialog',
                'gallery-download-panel',
                'gallery-download-header',
                'gallery-download-actions',
                'lightbox-description-dialog',
                'lightbox-description-actions',
                'admin-simbrief-dispatch-dialog',
            ],
            'owned_declarations' => [
                'background', 'border', 'outline', 'font', 'color',
                'box-shadow', 'backdrop-filter', 'line-height', '-webkit-backdrop-filter',
            ],
        ],
        'button' => [
            'stylesheet' => 'ui-button.css',
            'classes' => [
                'ui-button', 'ui-button--secondary', 'ui-button--quiet',
                'ui-button--danger', 'ui-button--icon',
            ],
            'variants' => ['Default', 'Secondary', 'Quiet', 'Danger', 'Icon-only'],
            'tokens' => [
                '--ui-accent', '--ui-border', '--ui-button-radius', '--ui-control-height',
                '--ui-control-radius', '--ui-danger', '--ui-focus-ring', '--ui-surface-subtle',
                '--ui-text', '--ui-touch-height',
            ],
            'token_sources' => ['--ui-button-radius' => ['admin.css', 'admin-theme-preview.css']],
            'states' => ['enabled', 'hover', 'focus-visible', 'disabled', 'hidden', 'current'],
            'semantic_markup' => 'Use native buttons or submit inputs for actions and anchors for destinations. Name icon-only targets and hide decorative glyphs from assistive technology.',
            'renderers' => ['view_admin_menu_icon', 'view_admin_trash_icon'],
            'js_responsibilities' => ['Feature code owns availability, action dispatch and focus return.'],
            'properties' => ['foreground', 'surface', 'border', 'type', 'focus appearance', 'icon target'],
            'source_scope' => [
                'app/views/admin_settings.php' => [
                    'data-admin-settings-reset' => 'ui-button ui-button--quiet',
                    'data-admin-settings-save' => 'ui-button',
                ],
                'app/views/admin_dashboard.php' => [
                    '.is-edit-action' => 'ui-button ui-button--quiet ui-button--icon',
                    '.is-thumbnail-action' => 'ui-button ui-button--quiet ui-button--icon',
                    'data-navdata-update-submit' => 'ui-button',
                ],
                'app/views/admin_configuration_audit.php' => [
                    '.admin-configuration-audit-action' => 'ui-button ui-button--quiet',
                    '.admin-configuration-audit-configure' => 'ui-button ui-button--quiet',
                    '.admin-configuration-audit-export' => 'ui-button ui-button--quiet',
                ],
                'app/views/admin_gallery_edit_tabs.php' => ['data-admin-gallery-settings-save' => 'ui-button ui-button--icon'],
                'app/views/admin_dashboard_sections.php' => ['data-cache-status-refresh' => 'ui-button ui-button--icon'],
                'app/views/admin_music.php' => ['.admin-music-row-play' => 'ui-button ui-button--quiet ui-button--icon'],
                'app/views/admin_language_settings.php' => ['data-language-design-reset-all' => 'ui-button'],
                'app/views/admin_gallery_forms.php' => [
                    'data-gallery-panel-submit' => 'ui-button',
                    'data-openai-generate' => 'ui-button ui-button--secondary',
                    'data-openai-bulk-generate' => 'ui-button ui-button--secondary',
                ],
                'app/views/public_search.php' => ['data-public-home-search-clear' => 'ui-button ui-button--quiet ui-button--icon'],
                'app/views/http.php' => [
                    'data-back-to-top-button' => 'ui-button ui-button--secondary ui-button--icon',
                    'data-scroll-to-bottom-button' => 'ui-button ui-button--secondary ui-button--icon',
                ],
                'app/views/public_gallery_controls.php' => [
                    '.public-subgallery-sort-save-button' => 'ui-button ui-button--secondary',
                    '.picture-manager-toggle' => 'ui-button ui-button--quiet',
                    '.picture-manager-icon-button' => 'ui-button',
                ],
                'app/views/public_gallery_lightbox.php' => ['.gallery-media-close' => 'ui-button'],
            ],
            'js_scope' => [
                'public/assets/gallery-modules/admin-side-panel.js' => [
                    'class="button secondary ui-button ui-button--secondary" data-admin-side-panel-close',
                ],
                'public/assets/gallery-modules/public-content-widgets.js' => [
                    "close.className = 'public-widget-dismiss ui-button ui-button--secondary ui-button--icon'",
                ],
            ],
            'rendered_parts' => [
                'ui-button' => [
                    'tags' => ['a', 'button', 'input'],
                    'properties' => ['color', 'background-color', 'border-top-style', 'font-size', 'min-height'],
                ],
            ],
            'passive_specimens' => [
                'app/views/admin_theme.php' => [
                    '.theme-preview-link' => [
                        'renderer' => 'view_render_admin_theme_live_preview',
                        'tag' => 'span',
                        'class' => 'ui-button',
                        'reason' => 'Read-only specimens display the staged Theme colors and shared button appearance without adding destinations or actions.',
                        'browser_fixture' => 'tests/theme_appearance_browser_test.mjs',
                    ],
                ],
            ],
            'legacy_consumers' => [],
            'legacy_exceptions' => ['Map, PDF, music, fullscreen and media-player commands keep their specialist geometry.'],
            'verification' => ['Scoped native markup and CSS ownership', 'Row actions, catalog icon names, contrast and focus'],
            'css_aliases' => ['gallery-row-action'],
            'owned_declarations' => $standardAppearance,
        ],
        'switch' => [
            'stylesheet' => 'ui-switch.css',
            'classes' => ['ui-switch'],
            'variants' => ['Native checkbox with switch presentation'],
            'tokens' => ['--ui-accent', '--ui-focus-ring', '--ui-surface-bg', '--ui-text'],
            'states' => ['unchecked', 'checked', 'mixed', 'focus-visible', 'disabled'],
            'semantic_markup' => 'A labelled native checkbox for a binary preference with its checked or indeterminate property. Keep selection checkboxes native.',
            'renderers' => [],
            'js_responsibilities' => ['Feature code owns preference storage and the native indeterminate property.'],
            'properties' => ['track', 'thumb', 'focus appearance', 'native forced-colors fallback'],
            'source_scope' => [
                'app/views/viewer_accounts.php' => ['name="remember_me"' => 'ui-switch'],
                'app/views/admin_public_inline.php' => ['name="nsfw_enabled"' => 'ui-switch'],
                'app/views/admin_gallery_edit_tabs.php' => [
                    'data-admin-image-names-toggle' => 'ui-switch',
                    'data-gallery-grid-override-enabled' => 'ui-switch',
                ],
            ],
            'rendered_parts' => [
                'ui-switch' => [
                    'tags' => ['input'], 'attributes' => ['type' => 'checkbox'],
                    'properties' => ['appearance', 'border-radius', 'background-color', 'width', 'height'],
                ],
            ],
            'legacy_consumers' => [],
            'legacy_exceptions' => ['Bulk selection, row selection and media toolbar mode choices keep their own semantics.'],
            'verification' => ['Scoped native checkbox markup and ownership', 'Catalog checked, mixed and disabled states'],
            'css_aliases' => [],
            'owned_declarations' => [...$standardAppearance, 'appearance', '-webkit-appearance'],
        ],
        'tabs' => [
            'stylesheet' => 'ui-tabs.css',
            'classes' => ['ui-tabs', 'ui-tabs--nested', 'ui-tabs--segments', 'ui-tabs__list', 'ui-tabs__item', 'ui-tabs__radio'],
            'variants' => ['Top-level tabs', 'Nested tabs', 'Segmented choices'],
            'tokens' => [
                '--ui-border', '--ui-control-height', '--ui-control-radius', '--ui-focus-ring',
                '--ui-surface-subtle', '--ui-text', '--ui-touch-height',
            ],
            'states' => ['inactive', 'selected', 'current', 'checked', 'hover', 'focus-visible', 'disabled', 'hidden'],
            'semantic_markup' => 'In-page tabs use tablist, tab and tabpanel semantics. Native links represent URLs. Use native radios for a mutually exclusive in-place choice.',
            'renderers' => ['view_render_admin_tabs', 'view_render_admin_subtabs', 'view_render_public_subgallery_date_sort_toolbar'],
            'js_responsibilities' => [
                'admin-tabs.js and admin-nested-tabs.js own roving focus, panel activation and history.',
                'Admin gallery editor and media renamer own draft, mount and radio choice effects.',
            ],
            'properties' => ['foreground', 'active indicator', 'target height', 'focus appearance', 'compact type'],
            'source_scope' => [
                'app/views/admin_chrome.php' => [
                    'data-admin-tabs' => 'ui-tabs',
                    'data-admin-subtabs' => 'ui-tabs ui-tabs--nested',
                    'data-admin-tab-target' => 'ui-tabs__item',
                    'data-admin-subtab-target' => 'ui-tabs__item',
                ],
                'app/views/admin_gallery_edit_tabs.php' => [
                    'data-admin-subtabs' => 'ui-tabs ui-tabs--nested',
                    'data-admin-subtab-target' => 'ui-tabs__item',
                ],
                'app/views/admin_settings.php' => [
                    'data-admin-settings-navigation' => 'ui-tabs',
                    'data-admin-tab-target' => 'ui-tabs__item',
                ],
                'app/views/admin_logs.php' => [
                    '.admin-log-section-tabs' => 'ui-tabs ui-tabs--nested',
                    '.admin-subtab' => 'ui-tabs__item',
                ],
                'app/views/admin_media_renamer.php' => [
                    '.admin-media-renamer-scope-buttons' => 'ui-tabs ui-tabs--segments',
                    '.admin-media-renamer-scope-button' => 'ui-tabs__item',
                    'data-renamer-scope-choice' => 'ui-tabs__radio',
                ],
                'app/views/public_gallery_controls.php' => ['.public-subgallery-sort-button' => 'ui-tabs__item'],
            ],
            'rendered_parts' => [
                'ui-tabs' => ['tags' => ['nav', 'div'], 'properties' => ['min-width']],
                'ui-tabs__item' => [
                    'tags' => ['a', 'button', 'span', 'label'],
                    'properties' => ['color', 'background-color', 'border-bottom-color', 'font-weight', 'min-height'],
                ],
                'ui-tabs__radio' => ['tags' => ['input'], 'properties' => [], 'attributes' => ['type' => 'radio']],
            ],
            'legacy_consumers' => ['Utility and Admin workspace mode controls outside the migrated tab renderers.'],
            'legacy_exceptions' => ['Sidebar and Admin Settings retain context placement and responsive disclosure.'],
            'verification' => ['Tabs and segmented hook usage', 'Mounted activation, relationships, native routes, contrast and focus'],
            'css_aliases' => ['admin-tab', 'admin-subtab', 'admin-media-renamer-scope-button', 'public-subgallery-sort-button'],
            'owned_declarations' => $standardAppearance,
        ],
        'navigation' => [
            'stylesheet' => 'breadcrumbs.css',
            'classes' => [
                'ui-navigation', 'ui-navigation__link', 'ui-navigation--pagination', 'ui-navigation__position',
                'breadcrumbs', 'breadcrumbs__list', 'breadcrumbs__item',
                'breadcrumbs__link', 'breadcrumbs__current', 'breadcrumbs__label',
            ],
            'variants' => ['Destination links', 'Pagination', 'Public and Admin trails', 'Theme and gallery breadcrumb presets'],
            'tokens' => [
                '--ui-border', '--ui-control-height', '--ui-control-radius', '--ui-feedback-caution',
                '--ui-focus-ring', '--ui-surface-bg', '--ui-surface-media', '--ui-surface-subtle',
                '--ui-text', '--ui-touch-height',
            ],
            'theme_tokens' => ['--accent', '--accent-dark', '--ink', '--line', '--muted', '--panel', '--radius'],
            'states' => ['current', 'disabled', 'hover', 'focus-visible', 'update-pending', 'hidden'],
            'semantic_markup' => 'Use a labelled navigation landmark and native links. Use an ordered list for a trail. In pagination, current or unavailable positions are passive and use aria-current or aria-disabled.',
            'renderers' => ['view_render_breadcrumbs', 'view_render_breadcrumb_style_picker', 'view_render_pagination_controls'],
            'js_responsibilities' => [
                'The Admin sidebar owns disclosure, storage and focus.',
                'Admin dashboard tabs synchronize the sidebar current-page state with the selected hash.',
                'The Theme workspace owns its local breadcrumb preview.',
            ],
            'properties' => ['Theme-selected trail surface', 'separator', 'destination target', 'current marker', 'focus appearance'],
            'source_scope' => [
                'app/views/breadcrumbs.php' => [
                    '.breadcrumbs__link' => 'breadcrumbs__link',
                    'aria-current="page"' => 'breadcrumbs__current',
                ],
                'app/views/admin_chrome.php' => [
                    '.admin-menu-links' => 'ui-navigation',
                    '.admin-menu-link' => 'ui-navigation__link',
                ],
                'app/views/pagination.php' => ['.pagination' => 'ui-navigation ui-navigation--pagination'],
                'app/views/admin_media_renamer.php' => ['.admin-media-renamer-detail-navigation' => 'ui-navigation'],
                'app/views/admin_music.php' => ['.admin-music-pagination' => 'ui-navigation'],
            ],
            'rendered_parts' => [
                'ui-navigation' => ['tags' => ['nav'], 'properties' => []],
                'ui-navigation__link' => [
                    'tags' => ['a'],
                    'properties' => ['color', 'background-color', 'min-height'],
                    'attributes' => ['href' => null],
                ],
                'ui-navigation__position' => ['tags' => ['span'], 'properties' => ['min-height', 'color']],
                'breadcrumbs__link' => ['tags' => ['a'], 'properties' => ['color', 'background-color'], 'attributes' => ['href' => null]],
                'breadcrumbs__current' => ['tags' => ['span'], 'properties' => ['color', 'font-weight']],
            ],
            'legacy_consumers' => ['Public header menu outside the breadcrumb trail.'],
            'legacy_exceptions' => ['Admin sidebar collapse, preview and navigation focus are owned by admin-navigation.js and admin-navigation.css.'],
            'verification' => ['Native breadcrumb and Admin sidebar hooks', 'Production trail and responsive Admin navigation fixtures'],
            'css_aliases' => ['admin-menu-link'],
            'owned_declarations' => $standardAppearance,
        ],
        'table' => [
            'stylesheet' => 'ui-table.css',
            'classes' => [
                'ui-table', 'ui-table__heading', 'ui-table__row', 'ui-table__cell',
                'ui-table__row-heading',
                'ui-table__numeric', 'ui-table__actions', 'ui-list', 'ui-list__row', 'ui-list__group', 'ui-list__numeric',
            ],
            'variants' => ['Data table', 'Navigable list', 'List row with several actions', 'Numeric alignment', 'Row action group'],
            'tokens' => [
                '--ui-border', '--ui-control-height', '--ui-focus-ring', '--ui-surface-bg',
                '--ui-surface-subtle', '--ui-text', '--ui-touch-height',
            ],
            'states' => ['default', 'hover', 'checked', 'current', 'focus-visible', 'hidden'],
            'semantic_markup' => 'Use native column and row headers with the appropriate scope. Use lists for linked records and native checkboxes for bulk selection. Row actions use the button family.',
            'renderers' => ['view_render_admin_dashboard_galleries_panel', 'view_render_admin_tags', 'view_render_admin_configuration_audit_detail'],
            'js_responsibilities' => ['Admin gallery list owns drag, filter, selection and refresh.', 'Admin Tags owns filtering and the edit destination.'],
            'properties' => ['shared row surface', 'header and divider', 'numeric alignment', 'hover and selection', 'action group'],
            'source_scope' => [
                'app/views/admin_dashboard.php' => [
                    'data-admin-gallery-order-table' => 'ui-table',
                    'data-gallery-row' => 'ui-table__row',
                    '.admin-gallery-select-heading' => 'ui-table__heading',
                    '.gallery-row-action-set' => 'ui-table__actions',
                ],
                'app/views/admin_tags.php' => [
                    '.admin-tags-list' => 'ui-list',
                    '.admin-tag-row' => 'ui-list__row',
                ],
                'app/views/smart_galleries.php' => ['.admin-smart-gallery-row' => 'ui-list__group'],
                'app/views/upload_automation.php' => ['.admin-upload-automation-table' => 'ui-table'],
                'app/views/admin_music.php' => ['.admin-music-title' => 'ui-table__row-heading'],
                'app/views/admin_trash.php' => ['.admin-trash-table' => 'ui-table'],
                'app/views/admin_dashboard_sections.php' => ['.admin-cache-owners' => 'ui-table'],
                'app/views/admin_gallery_dates.php' => ['.admin-gallery-dates-table' => 'ui-table'],
                'app/views/admin_theme.php' => ['.admin-language-table' => 'ui-table'],
                'app/views/admin_media_renamer.php' => [
                    '.admin-media-renamer-gallery-picker' => 'ui-list',
                    '.admin-media-renamer-gallery-choice' => 'ui-list__group',
                    '.admin-media-renamer-plan-table' => 'ui-table',
                    '.admin-media-renamer-process-table' => 'ui-table',
                ],
                'app/views/viewer_collections.php' => [
                    '.viewer-collection-list' => 'ui-list',
                    '.viewer-collection-list-item' => 'ui-list__group',
                    '.viewer-collection-list-actions' => 'ui-table__actions',
                ],
                'app/views/admin_configuration_audit.php' => [
                    '.admin-configuration-audit-table' => 'ui-table',
                    '.admin-configuration-audit-setting' => 'ui-table__row-heading',
                    '.admin-configuration-audit-actions' => 'ui-table__actions',
                ],
            ],
            'js_scope' => [
                'public/assets/gallery-modules/admin-refresh-progress.js' => [
                    '<table class="ui-table">',
                    '<th class="ui-table__row-heading" scope="row">',
                ],
            ],
            'rendered_parts' => [
                'ui-table' => ['tags' => ['table'], 'properties' => ['color', 'background-color']],
                'ui-table__heading' => ['tags' => ['th'], 'properties' => ['color', 'background-color', 'font-weight'], 'attributes' => ['scope' => 'col']],
                'ui-table__row-heading' => [
                    'tags' => ['th'],
                    'properties' => ['color', 'background-color', 'border-bottom-color'],
                    'attributes' => ['scope' => 'row'],
                ],
                'ui-table__row' => ['tags' => ['tr'], 'properties' => ['color']],
                'ui-table__cell' => ['tags' => ['td'], 'properties' => ['color', 'background-color', 'border-bottom-color']],
                'ui-list' => ['tags' => ['ul', 'ol'], 'properties' => ['list-style-type']],
                'ui-list__row' => ['tags' => ['a'], 'properties' => ['color', 'background-color', 'box-shadow', 'min-height'], 'attributes' => ['href' => null]],
                'ui-list__group' => ['tags' => ['li', 'div'], 'properties' => ['color', 'background-color', 'min-height']],
                'ui-table__actions' => ['tags' => ['div'], 'properties' => ['display', 'gap'], 'attributes' => ['role' => 'group']],
            ],
            'legacy_consumers' => [],
            'legacy_exceptions' => ['Gallery hierarchy rails, sticky headings, drag placeholders and column widths remain contextual.'],
            'verification' => ['Native table/list markup and appearance ownership', 'Actual gallery tree, Admin Tags and Configuration Audit rendered states'],
            'css_aliases' => ['admin-gallery-tree-table', 'admin-tags-list', 'admin-tag-row', 'gallery-row-action-set'],
            'owned_declarations' => $standardAppearance,
        ],
        'chip' => [
            'stylesheet' => 'ui-chip.css',
            'classes' => [
                'ui-chip', 'ui-chip--link', 'ui-chip--metadata', 'ui-chip--overflow', 'ui-chip--disclosure',
                'ui-chip-badge', 'ui-chip-pills', 'ui-chip-pill', 'ui-chip-pill__remove',
                'ui-chip-suggestions', 'ui-chip-suggestions__option',
            ],
            'variants' => ['Linked tag', 'Read-only metadata', 'Overflow marker', 'Tag disclosure', 'Removable pill', 'Suggestion', 'Status badge'],
            'tokens' => [
                '--ui-chip-admin-bg', '--ui-chip-admin-border', '--ui-chip-admin-hover-bg',
                '--ui-chip-admin-surface', '--ui-chip-admin-text', '--ui-chip-public-bg', '--ui-chip-public-border',
                '--ui-chip-public-focus', '--ui-chip-public-font-size', '--ui-chip-public-gap',
                '--ui-chip-public-hover-bg', '--ui-chip-public-hover-border',
                '--ui-chip-public-line-height', '--ui-chip-public-padding', '--ui-chip-public-radius',
                '--ui-chip-public-text', '--ui-chip-status-bg', '--ui-chip-status-border', '--ui-chip-status-text',
                '--ui-control-height', '--ui-control-radius', '--ui-danger', '--ui-feedback-caution',
                '--ui-feedback-positive', '--ui-focus-ring', '--ui-text', '--ui-touch-height',
            ],
            'states' => ['neutral', 'positive', 'caution', 'danger', 'selected', 'open', 'hidden', 'hover', 'focus-visible'],
            'semantic_markup' => 'Public tag anchors navigate. Read-only tags and badges are text. Tag disclosure is native summary. Pills are named remove buttons and suggestions are listbox options.',
            'renderers' => ['view_render_tag_list', 'view_render_gallery_card_tags', 'view_render_public_hero_tags', 'view_render_compact_tag_list'],
            'js_responsibilities' => [
                'tag-suggestions.js owns option focus, removable buttons and serialization.',
                'hero-tags.js and quick-photo-tags.js own tag display and mutation lifecycle.',
            ],
            'properties' => ['paired foreground and surface', 'border', 'geometry', 'focus appearance', 'selected suggestion'],
            'source_scope' => [
                'app/views/public_tags.php' => [
                    '.tag' => 'ui-chip',
                    '.gallery-card-tags-toggle' => 'ui-chip ui-chip--disclosure',
                ],
                'app/views/admin_tags.php' => ['.admin-tag-media-type' => 'ui-chip-badge'],
                'app/views/admin_log_archive_policy.php' => ['.admin-log-archive-state-chip' => 'ui-chip-badge'],
                'app/views/pagination.php' => ['.pagination-status' => 'ui-chip-badge'],
                'app/views/viewer_favourites.php' => ['.pagination-status' => 'ui-chip-badge'],
                'app/views/public_gallery_controls.php' => ['.picture-manager-count' => 'ui-chip-badge'],
                'app/views/public_gallery_pages.php' => ['.quick-photo-tag-options' => 'ui-chip-suggestions'],
                'app/views/admin_configuration_audit.php' => ['.admin-configuration-audit-status' => 'ui-chip-badge'],
                'app/views/admin_chrome.php' => [
                    '.admin-tab-badge' => 'ui-chip-badge',
                    '.admin-subtab-badge' => 'ui-chip-badge',
                ],
            ],
            'js_scope' => [
                'public/assets/gallery-modules/public-home-search.js' => [
                    "label.className = 'public-home-search-result-kind ui-chip-badge'",
                ],
                'public/assets/gallery-modules/quick-photo-tags.js' => [
                    "option.className = 'ui-chip-suggestions__option'",
                ],
                'public/assets/gallery-modules/tag-suggestions.js' => [
                    "selectedPills.className = 'tag-selected-pills ui-chip-pills'",
                    "suggestions.className = 'tag-suggestions ui-chip-suggestions'",
                    "suggestions.setAttribute('role', 'listbox')",
                    "pill.className = 'tag-selected-pill ui-chip-pill'",
                    "pill.type = 'button'",
                    "remove.className = 'tag-selected-pill-remove ui-chip-pill__remove'",
                    "button.className = 'ui-chip-suggestions__option'",
                    "button.setAttribute('role', 'option')",
                ],
            ],
            'rendered_parts' => [
                'ui-chip' => ['tags' => ['a', 'span', 'summary'], 'properties' => ['color', 'background-color', 'border-color', 'border-radius', 'font-size']],
                'ui-chip--link' => ['tags' => ['a'], 'properties' => [], 'attributes' => ['href' => null]],
                'ui-chip--metadata' => ['tags' => ['span'], 'properties' => []],
                'ui-chip--overflow' => ['tags' => ['span'], 'properties' => []],
                'ui-chip--disclosure' => ['tags' => ['summary'], 'properties' => []],
                'ui-chip-pill' => ['tags' => ['button'], 'properties' => ['color', 'background-color', 'border-radius']],
                'ui-chip-suggestions' => ['tags' => ['div'], 'properties' => ['background-color', 'border-radius']],
                'ui-chip-suggestions__option' => ['tags' => ['button'], 'properties' => ['color', 'background-color', 'border-radius']],
                'ui-chip-badge' => ['tags' => ['span'], 'properties' => ['color', 'background-color', 'border-color']],
            ],
            'legacy_consumers' => [],
            'legacy_exceptions' => ['Hero and card feature CSS owns clipping, wrapping, scroll and overlay placement.'],
            'verification' => ['Public/Admin variant, tokens, dynamic constructs and CSS ownership', 'Actual card, hero, tag-entry and status fixtures'],
            'css_aliases' => ['tag', 'tag-selected-pill', 'tag-suggestions'],
            'owned_declarations' => $standardAppearance,
        ],
    ];
}

/**
 * Render a labelled native form field and its optional supporting messages.
 * The control's tag, value, and attributes are escaped and constrained here.
 *
 * @param string $id Unique control identifier.
 * @param string $label Visible field label.
 * @param string $controlTag Native input, textarea, or select element name.
 * @param string $value Initial plain-text value or selected option value.
 * @param ?string $description Optional plain-text description.
 * @param ?string $feedback Optional plain-text status or error message.
 * @param array<string,string|bool> $attributes Allowlisted native control attributes.
 * @param list<array{value:string,label:string,disabled?:bool}> $options Prepared select options, empty for an input or textarea.
 * @return string Complete field markup.
 */
function view_ui_field(
    string $id,
    string $label,
    string $controlTag,
    string $value = '',
    ?string $description = null,
    ?string $feedback = null,
    array $attributes = [],
    array $options = [],
): string {
    $tags = ['input', 'textarea', 'select'];
    if (!in_array($controlTag, $tags, true)) {
        throw new \InvalidArgumentException('Unsupported field control tag.');
    }
    if ($controlTag === 'input') {
        $type = $attributes['type'] ?? 'text';
        if (!in_array($type, ['text', 'search', 'email', 'password', 'url', 'number', 'tel'], true)) {
            throw new \InvalidArgumentException('Unsupported input type for a shared field.');
        }
    }
    $safeId = e($id);
    $descriptionId = $description !== null ? $id . '-description' : null;
    $feedbackId = $feedback !== null ? $id . '-feedback' : null;
    $attrText = ' id="' . $safeId . '" class="ui-field__control"';
    $allowed = match ($controlTag) {
        'input' => ['type', 'placeholder', 'min', 'max', 'step', 'inputmode', 'readonly', 'list', 'data-tag-input'],
        'textarea' => ['placeholder', 'rows', 'cols', 'readonly'],
        default => [],
    };
    $allowed = [...$allowed, 'name', 'autocomplete', 'required', 'disabled', 'aria-invalid'];
    foreach ($attributes as $name => $attributeValue) {
        if (!in_array($name, $allowed, true)) {
            continue;
        }
        if (in_array($name, ['required', 'disabled', 'readonly'], true)) {
            if ($attributeValue === true) {
                $attrText .= ' ' . $name;
            }
            continue;
        }
        $attrText .= ' ' . $name . '="' . e((string) $attributeValue) . '"';
    }
    $describedBy = array_filter([$descriptionId, $feedbackId]);
    if ($describedBy !== []) {
        $attrText .= ' aria-describedby="' . e(implode(' ', $describedBy)) . '"';
    }
    $optionHtml = '';
    foreach ($options as $option) {
        $optionHtml .= '<option value="' . e($option['value']) . '"'
            . ($option['value'] === $value ? ' selected' : '')
            . (!empty($option['disabled']) ? ' disabled' : '') . '>'
            . e($option['label']) . '</option>';
    }
    $inner = match ($controlTag) {
        'input' => '<input' . $attrText . ' value="' . e($value) . '">',
        'textarea' => '<textarea' . $attrText . '>' . e($value) . '</textarea>',
        'select' => '<select' . $attrText . '>' . $optionHtml . '</select>',
    };
    $help = $descriptionId !== null
        ? '<p class="ui-field__description" id="' . e($descriptionId) . '">' . e($description ?? '') . '</p>'
        : '';
    $status = $feedbackId !== null
        ? '<p class="ui-field__feedback" id="' . e($feedbackId) . '" role="status">' . e($feedback ?? '') . '</p>'
        : '';
    return '<div class="ui-field"><label class="ui-field__label" for="' . $safeId . '">'
        . e($label) . '</label>' . $inner . $help . $status . '</div>';
}

/** Render a surface wrapper using one canonical surface variant.
 * @param string $content Trusted, view-generated HTML content.
 * @param string $variant One of flat, subtle, translucent, elevated, or media for higher-opacity translucency over photos.
 * @param ?string $id Optional stable element identifier.
 * @return string Surface markup.
 */
function view_ui_surface(string $content, string $variant = 'flat', ?string $id = null): string
{
    $variants = ['flat', 'subtle', 'translucent', 'elevated', 'media'];
    if (!in_array($variant, $variants, true)) {
        $variant = 'flat';
    }
    $idAttribute = $id === null ? '' : ' id="' . e($id) . '"';
    return '<div class="ui-surface ui-surface--' . $variant . '"' . $idAttribute . '>'
        . $content . '</div>';
}

/** Render trigger-anchored help with a native disclosure fallback.
 * @param string $triggerLabel Accessible name for the help trigger.
 * @param string $content Trusted, view-generated help markup.
 * @param string $id Stable unique panel identifier.
 * @return string Help disclosure markup.
 */
function view_ui_help(string $triggerLabel, string $content, string $id): string
{
    $safeId = e($id);
    return '<details class="ui-help"><summary class="ui-help__trigger" aria-label="'
        . e($triggerLabel) . '" aria-controls="' . $safeId . '">?</summary><div class="ui-help__panel" id="'
        . $safeId . '">' . $content . '</div></details>';
}

/** Render native progressive disclosure markup.
 * @param string $summary Visible summary text.
 * @param string $content Trusted, view-generated disclosure body markup.
 * @param bool $open Whether the disclosure starts expanded.
 * @param bool $flat Whether a nested group uses only a divider for its boundary.
 * @return string Native details markup.
 */
function view_ui_disclosure(
    string $summary,
    string $content,
    bool $open = false,
    bool $flat = false,
): string {
    return '<details class="ui-disclosure' . ($flat ? ' ui-disclosure--flat' : '') . '"'
        . ($open ? ' open' : '')
        . '><summary class="ui-disclosure__summary">' . e($summary)
        . '</summary><div class="ui-disclosure__body">' . $content . '</div></details>';
}
