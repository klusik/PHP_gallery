<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_gallery_metadata_organizer.php
 * Module Type: View
 *
 * Purpose:
 *   Renders the EXIF-date metadata organizer from controller-prepared state.
 *
 * Responsibilities:
 *   - Render organizer configuration, progress, preview, and confirmation controls
 *   - Keep organizer page markup independent from request globals and persistence
 *
 * Author:
 *   Rudolf Klusal
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Plan construction, validation, URLs, and CSRF issuance remain in the controller.
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Services\t;

/**
 * Render the metadata organizer tab from controller-prepared state.
 *
 * @param array<string,mixed> $viewModel Controller-prepared organizer state.
 * @return void
 */
function view_render_admin_gallery_metadata_organizer_panel(array $viewModel): void
{
    echo
        '<div class="admin-metadata-organizer-heading"><h2>'
            . e(t(
                'admin.metadata_organizer.title',
                'Create subgalleries from EXIF dates',
            ))
            . '</h2>';
    echo
        '<details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.metadata_organizer.kicker', 'Metadata organizer'))
            . '" title="'
            . e(t('admin.metadata_organizer.kicker', 'Metadata organizer'))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.metadata_organizer.description',
                'Builds a draft from capture dates already stored in the database. The preview does not scan files or move anything. Applying the draft creates or reuses child galleries and then physically moves the originals and generated derivatives.',
            ))
            . '</div></details></div>';

    if (empty($viewModel['schema_ready'])) {
        echo
            '<section class="ui-feedback ui-feedback--notice" data-ui-state="warning"><p>'
                . e(t(
                    'admin.metadata_organizer.schema_unavailable',
                    'Metadata organizer requires scanned EXIF capture-date data in the image database.',
                ))
                . '</p></section>';
        return;
    }

    $galleryId = (int) ($viewModel['gallery_id'] ?? 0);
    $options = (array) ($viewModel['options'] ?? []);
    $plan = is_array($viewModel['plan'] ?? null) ? $viewModel['plan'] : null;
    $previewRequested = !empty($viewModel['preview_requested']);
    $errorMessage = (string) ($viewModel['error_message'] ?? '');

    if ($errorMessage !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="error" role="alert">' . e($errorMessage) . '</div>';
    }

    echo
        '<div class="admin-metadata-organizer" data-admin-metadata-organizer data-admin-metadata-organizer-gallery-id="'
            . $galleryId
            . '"><section class="admin-metadata-organizer-settings ui-surface ui-surface--translucent">';
    echo
        '<form method="get" action="'
            . e((string) ($viewModel['preview_action_url'] ?? ''))
            . '" class="admin-edit-card-grid admin-metadata-organizer-fields" data-admin-metadata-organizer-preview-form data-admin-metadata-organizer-batch-size="200" data-admin-metadata-organizer-preview-url="'
            . e((string) ($viewModel['preview_batch_url'] ?? ''))
            . '" data-admin-metadata-organizer-apply-url="'
            . e((string) ($viewModel['apply_batch_url'] ?? ''))
            . '">'
            . (string) ($viewModel['csrf_html'] ?? '');
    echo
        '<input type="hidden" name="page" value="admin_edit_gallery"><input type="hidden" name="id" value="'
            . $galleryId
            . '"><input type="hidden" name="tab" value="admin-edit-organizer"><input type="hidden" name="metadata_organizer_preview" value="1">';
    echo
        '<div class="admin-metadata-organizer-control ui-field"><div class="admin-metadata-organizer-label"><label class="ui-field__label" for="metadata-organizer-primary">'
            . e(t(
                'admin.metadata_organizer.primary_grouping',
                'Primary grouping',
            ))
            . '</label><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t(
                'admin.metadata_organizer.primary_grouping',
                'Primary grouping',
            ))
            . '" title="'
            . e(t(
                'admin.metadata_organizer.primary_grouping',
                'Primary grouping',
            ))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.metadata_organizer.primary_help',
                'Phase 1 groups by EXIF capture date. GPS/place grouping will use the same draft model later.',
            ))
            . '</div></details></div><select class="ui-field__control" id="metadata-organizer-primary" name="primary_grouping"><option value="date" selected>'
            . e(t('admin.metadata_organizer.group_by_date', 'Date'))
            . '</option></select></div>';
    echo
        '<div class="admin-metadata-organizer-control ui-field"><div class="admin-metadata-organizer-label"><label class="ui-field__label" for="metadata-organizer-secondary">'
            . e(t(
                'admin.metadata_organizer.secondary_grouping',
                'Secondary grouping',
            ))
            . '</label><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t(
                'admin.metadata_organizer.secondary_grouping',
                'Secondary grouping',
            ))
            . '" title="'
            . e(t(
                'admin.metadata_organizer.secondary_grouping',
                'Secondary grouping',
            ))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.metadata_organizer.secondary_help',
                'Prepared for future date plus location or location plus date grouping.',
            ))
            . '</div></details></div><select class="ui-field__control" id="metadata-organizer-secondary" name="secondary_grouping"><option value="none" selected>'
            . e(t('admin.metadata_organizer.secondary_none', 'None'))
            . '</option><option value="location" disabled>'
            . e(t(
                'admin.metadata_organizer.secondary_location_future',
                'Location, planned',
            ))
            . '</option></select></div>';
    echo
        '<div class="admin-metadata-organizer-control ui-field"><div class="admin-metadata-organizer-label"><label class="ui-field__label" for="metadata-organizer-min-date">'
            . e(t('admin.metadata_organizer.min_date', 'Minimum EXIF date'))
            . '</label><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.metadata_organizer.min_date', 'Minimum EXIF date'))
            . '" title="'
            . e(t('admin.metadata_organizer.min_date', 'Minimum EXIF date'))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.metadata_organizer.min_date_help',
                'Photos before this date are ignored, useful for unset camera clocks.',
            ))
            . '</div></details></div><input class="ui-field__control" id="metadata-organizer-min-date" type="date" name="min_date" value="'
            . e(
                (string) (
                    $options['min_date']
                    ?? $viewModel['default_min_date']
                    ?? ''
                ),
            )
            . '"></div>';
    echo
        '<div class="admin-metadata-organizer-control ui-field"><div class="admin-metadata-organizer-label"><label class="ui-field__label" for="metadata-organizer-max-date">'
            . e(t('admin.metadata_organizer.max_date', 'Maximum EXIF date'))
            . '</label><details class="ui-help" data-gallery-media-widget><summary class="ui-help__trigger" aria-label="'
            . e(t('admin.metadata_organizer.max_date', 'Maximum EXIF date'))
            . '" title="'
            . e(t('admin.metadata_organizer.max_date', 'Maximum EXIF date'))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel" data-gallery-media-panel>'
            . e(t(
                'admin.metadata_organizer.max_date_help',
                'Photos after this date are ignored.',
            ))
            . '</div></details></div><input class="ui-field__control" id="metadata-organizer-max-date" type="date" name="max_date" value="'
            . e(
                (string) (
                    $options['max_date']
                    ?? $viewModel['default_max_date']
                    ?? ''
                ),
            )
            . '"></div>';
    echo
        '<div class="admin-metadata-organizer-actions"><button type="submit" class="ui-button ui-button--secondary" data-admin-metadata-organizer-preview-button>'
            . e(t('admin.metadata_organizer.preview_button', 'Preview draft'))
            . '</button></div></form>';
    echo
        '<div class="ui-progress ui-surface ui-surface--subtle admin-metadata-organizer-progress" data-ui-state="ready" data-admin-metadata-organizer-progress hidden><progress class="ui-progress__bar" max="100" aria-label="'
            . e(t('admin.metadata_organizer.title', 'Metadata Organizer'))
            . '" data-admin-metadata-organizer-progress-bar></progress><p class="ui-progress__label" role="status" data-admin-metadata-organizer-progress-text></p></div><pre class="admin-metadata-organizer-log" data-admin-metadata-organizer-log hidden></pre></section>';

    if (!$previewRequested || !$plan) {
        echo
            '<section class="admin-metadata-organizer-results ui-surface ui-surface--translucent" data-admin-metadata-organizer-results><p class="muted">'
                . e(t(
                    'admin.metadata_organizer.preview_prompt',
                    'Choose the date boundaries and preview the draft before applying any move.',
                ))
                . '</p></section></div>';
        return;
    }

    $groups = (array) ($plan['groups'] ?? []);
    echo
        '<section class="admin-metadata-organizer-results ui-surface ui-surface--translucent" data-admin-metadata-organizer-results><h3>'
            . e(t('admin.metadata_organizer.preview_title', 'Draft structure'))
            . '</h3>';
    echo
        '<p class="muted">'
            . e(t(
                'admin.metadata_organizer.preview_summary',
                'Direct photos in this gallery: {total}. Candidate photos: {candidates}. Proposed subgalleries: {groups}. Ignored without EXIF date: {without}. Ignored before minimum: {before}. Ignored after maximum: {after}.',
                [
                    'total' => (string) (int) ($plan['total_images'] ?? 0),
                    'candidates' => (string) (int) (
                        $plan['candidate_images'] ?? 0
                    ),
                    'groups' => (string) count($groups),
                    'without' => (string) (int) (
                        $plan['ignored_without_date'] ?? 0
                    ),
                    'before' => (string) (int) (
                        $plan['ignored_before_min'] ?? 0
                    ),
                    'after' => (string) (int) ($plan['ignored_after_max'] ?? 0),
                ],
            ))
            . '</p>';

    if (!$groups) {
        echo
            '<p class="muted">'
                . e(t(
                    'admin.metadata_organizer.empty_preview',
                    'No photos match the current date boundaries.',
                ))
                . '</p></section></div>';
        return;
    }

    echo
        '<div class="admin-metadata-organizer-table-wrap"><table class="ui-table"><thead><tr><th class="ui-table__heading" scope="col">'
            . e(t(
                'admin.metadata_organizer.target_gallery',
                'Target subgallery',
            ))
            . '</th><th class="ui-table__heading" scope="col">'
            . e(t('admin.metadata_organizer.status', 'Status'))
            . '</th><th class="ui-table__heading" scope="col">'
            . e(t('admin.metadata_organizer.photos', 'Photos'))
            . '</th><th class="ui-table__heading" scope="col">'
            . e(t('admin.metadata_organizer.sample', 'Sample'))
            . '</th></tr></thead><tbody>';
    foreach ($groups as $group) {
        $status = (string) ($group['destination_status'] ?? '') === 'existing'
            ? t(
                'admin.metadata_organizer.status_existing',
                'Existing gallery, photos will be added',
            )
            : t(
                'admin.metadata_organizer.status_new',
                'New gallery will be created',
            );
        echo
            '<tr class="ui-table__row"><td class="ui-table__cell"><strong>'
                . e((string) ($group['title'] ?? ''))
                . '</strong><br><span class="muted">'
                . e((string) ($group['date'] ?? ''))
                . '</span></td><td class="ui-table__cell">'
                . e($status)
                . '</td><td class="ui-table__cell">'
                . (int) ($group['image_count'] ?? 0)
                . '</td><td class="ui-table__cell">'
                . e((string) ($group['sample'] ?? ''))
                . '</td></tr>';
    }
    echo '</tbody></table></div>';

    echo
        '<form method="post" action="'
            . e((string) ($viewModel['apply_action_url'] ?? ''))
            . '" data-admin-metadata-organizer-apply-form data-admin-metadata-organizer-batch-size="1">'
            . (string) ($viewModel['csrf_html'] ?? '');
    echo
        '<input type="hidden" name="id" value="'
            . $galleryId
            . '"><input type="hidden" name="return_tab" value="admin-edit-organizer"><input type="hidden" name="action" value="apply_metadata_organizer_date_plan"><input type="hidden" name="primary_grouping" value="date"><input type="hidden" name="secondary_grouping" value="none">';
    echo
        '<input type="hidden" name="min_date" value="'
            . e(
                (string) (
                    $options['min_date']
                    ?? $viewModel['default_min_date']
                    ?? ''
                ),
            )
            . '"><input type="hidden" name="max_date" value="'
            . e(
                (string) (
                    $options['max_date']
                    ?? $viewModel['default_max_date']
                    ?? ''
                ),
            )
            . '">';
    echo
        '<label class="checkbox-label"><input type="checkbox" name="confirm_metadata_organizer" value="1" required> '
            . e(t(
                'admin.metadata_organizer.confirm_label',
                'I reviewed the draft and want to create/reuse these subgalleries and move the matching photos now.',
            ))
            . '</label>';
    echo
        '<div class="admin-edit-gallery-savebar"><button type="submit" class="ui-button ui-button--danger" data-admin-metadata-organizer-apply-button>'
            . e(t(
                'admin.metadata_organizer.apply_button',
                'Apply draft and move photos',
            ))
            . '</button><span class="muted">'
            . e(t(
                'admin.metadata_organizer.apply_help',
                'The operation uses the same physical move path as the existing bulk image move tool.',
            ))
            . '</span></div></form></section></div>';
}
