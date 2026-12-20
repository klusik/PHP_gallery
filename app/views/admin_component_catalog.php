<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/views/admin_component_catalog.php
 * Module Type: View
 * Purpose: Render the read-only library of production UI components.
 * Responsibilities:
 *   - Show real controls, accessible states and escaped markup examples.
 *   - Display the built-in Admin palette or a local light or dark sample.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\asset_url;
use function Gallery\Core\e;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Core\url_for;
use function Gallery\Services\t;

/**
 * Render the component library inside the normal Admin Theme layout.
 * @param string $palette Prepared Admin, light or dark sample identifier.
 * @return void Emits interactive samples and source references without persistence.
 */
function view_render_admin_component_catalog(string $palette = 'active'): void
{
    $title = t('admin.components.title', 'Component Library');
    render_header($title);
    echo '<div class="admin-component-catalog" data-component-catalog>';
    echo '<header class="admin-workspace-header component-catalog-header"><h1>' . e($title)
        . '</h1><a class="ui-button ui-button--quiet" href="'
        . e(url_for('admin_theme')) . '">'
        . e(t('admin.components.back', 'Back to Theme')) . '</a></header>';
    echo '<nav class="component-catalog-row" aria-label="'
        . e(t('admin.components.palette', 'Example palette')) . '">';
    foreach ([
        'active' => t('admin.components.active_theme', 'Admin palette'),
        'light' => t('admin.components.light_sample', 'Light sample'),
        'dark' => t('admin.components.dark_sample', 'Dark sample'),
    ] as $value => $label) {
        echo '<a class="ui-button ui-button--secondary" href="'
            . e(url_for('admin_theme', ['components' => '1', 'palette' => $value]))
            . '"' . ($value === $palette ? ' aria-current="page"' : '')
            . '>' . e($label) . '</a>';
    }
    echo '</nav><p class="muted component-catalog-intro">'
        . e(t('admin.components.intro', 'Try the controls. Examples never save data.'))
        . '</p><div class="component-catalog-samples" data-ui-theme-scope'
        . ' data-catalog-palette="' . e($palette) . '">';

    $actions = '<div class="component-catalog-row">'
        . '<button class="ui-button" type="button" popovertarget="catalog-action-result">'
        . e(t('admin.components.primary', 'Primary')) . '</button>'
        . '<button class="ui-button ui-button--secondary" type="button" popovertarget="catalog-action-result">'
        . e(t('admin.components.secondary', 'Secondary')) . '</button>'
        . '<button class="ui-button ui-button--quiet" type="button" popovertarget="catalog-action-result">'
        . e(t('admin.components.quiet', 'Quiet')) . '</button>'
        . '<button class="ui-button ui-button--quiet ui-button--icon" type="button"'
        . ' popovertarget="catalog-action-result" aria-label="'
        . e(t('admin.components.save_example', 'Sample save action')) . '">'
        . view_admin_menu_icon('save') . '</button>'
        . '<button class="ui-button ui-button--danger" type="button"'
        . ' data-catalog-component="danger" popovertarget="catalog-action-result">'
        . e(t('admin.components.danger', 'Remove sample')) . '</button>'
        . '<button class="ui-button" type="button" disabled>'
        . e(t('admin.components.disabled', 'Disabled')) . '</button>'
        . '<button class="ui-button" type="button" hidden>'
        . e(t('admin.components.hidden', 'Hidden')) . '</button></div>'
        . '<div popover id="catalog-action-result" role="status" class="ui-surface ui-surface--elevated">'
        . e(t('admin.components.sample_action', 'Sample action activated.')) . '</div>';
    view_admin_component_catalog_example('actions', [
        'title' => t('admin.components.actions', 'Buttons and icon actions'),
        'usage' => t('admin.components.actions_use', 'Use buttons for actions and links for destinations. Give icon actions a name and keep native disabled and hidden attributes.'),
        'avoid' => t('admin.components.actions_avoid', 'A clickable span or an icon with no accessible name.'),
        'example' => $actions,
    ]);

    view_admin_component_catalog_example('switches', [
        'title' => t('admin.components.switches', 'Switches and selection'),
        'usage' => t('admin.components.switches_use', 'Use a switch for a preference and a checkbox for selecting an item. Keep the full label clickable.'),
        'avoid' => t('admin.components.switches_avoid', 'Using a switch to select rows or items in a list.'),
        'example' => '<div class="component-catalog-row">'
            . '<label class="component-catalog-choice"><input type="checkbox" class="ui-switch" checked> '
            . e(t('admin.components.preference', 'Show labels')) . '</label>'
            . '<label class="component-catalog-choice"><input type="checkbox" class="ui-switch" disabled> '
            . e(t('admin.components.disabled', 'Disabled')) . '</label>'
            . '<label class="component-catalog-choice"><input type="checkbox"> '
            . e(t('admin.components.select_example', 'Select sample image')) . '</label></div>',
    ]);

    view_admin_component_catalog_example('fields', [
        'title' => t('admin.components.fields', 'Fields'),
        'usage' => t('admin.components.fields_use', 'Associate a visible label with each native control. Use required, readonly and disabled as appropriate, and connect error text with aria-describedby.'),
        'avoid' => t('admin.components.fields_avoid', 'A placeholder used as the label, or a file or color picker painted as a text field.'),
        'example' => '<div class="component-catalog-fields">'
            . view_ui_field('catalog-required', t('admin.components.required_name', 'Title (required)'), 'input',
                attributes: ['required' => true])
            . view_ui_field('catalog-email', t('viewer.common.email', 'Email'), 'input', 'sample',
                t('admin.components.email_hint', 'Example address is never submitted.'),
                t('admin.components.email_error', 'Enter a complete email address.'),
                ['type' => 'email', 'aria-invalid' => 'true'])
            . view_ui_field('catalog-select', t('admin.components.layout', 'Layout'), 'select', 'list',
                options: [
                    ['value' => 'list', 'label' => t('admin.components.list', 'List')],
                    ['value' => 'grid', 'label' => t('admin.components.grid', 'Grid')],
                ])
            . view_ui_field('catalog-description', t('admin.components.description', 'Description'),
                'textarea', t('admin.components.example_text', 'Sample gallery notes.'),
                attributes: ['rows' => '2'])
            . view_ui_field('catalog-readonly', t('admin.components.readonly', 'Read-only title'),
                'input', t('admin.components.example_title', 'Frozen lake'),
                attributes: ['readonly' => true])
            . view_ui_field('catalog-disabled', t('admin.components.disabled', 'Disabled'),
                'input', attributes: ['disabled' => true]) . '</div>',
    ]);

    view_admin_component_catalog_example('surfaces', [
        'title' => t('admin.components.surfaces', 'Surfaces'),
        'usage' => t('admin.components.surfaces_use', 'Choose flat, subtle, translucent or elevated according to the content and its background. Check foreground contrast over photos.'),
        'avoid' => t('admin.components.surfaces_avoid', 'Framing each field or changing a media card’s crop to change its surface.'),
        'example' => '<div class="component-catalog-row">'
            . view_ui_surface(e(t('admin.components.flat', 'Flat')), 'flat')
            . view_ui_surface(e(t('admin.components.subtle', 'Subtle')), 'subtle')
            . view_ui_surface(e(t('admin.components.translucent_label', 'Translucent')), 'translucent')
            . view_ui_surface(e(t('admin.components.elevated', 'Elevated')), 'elevated')
            . '</div><div class="component-catalog-photo">'
            . '<img alt="" src="' . e(asset_url('assets/component-library-photo.jpg')) . '">'
            . view_ui_surface(e(t('admin.components.translucent', 'Translucent over a photograph')), 'media')
            . '</div>',
    ]);

    view_admin_component_catalog_example('help', [
        'title' => t('admin.components.help', 'Contextual help'),
        'usage' => t('admin.components.help_use', 'Give the question mark an accessible name and keep the explanation beside its control. Use a light-dismiss popover for transient help.'),
        'avoid' => t('admin.components.help_avoid', 'A hover-only tooltip or a modal that blocks the rest of the page.'),
        'example' => '<div class="component-catalog-row">'
            . '<span>' . e(t('admin.components.layout', 'Layout')) . '</span>'
            . view_ui_help(
                t('admin.components.help_trigger', 'About the sample layout'),
                e(t('admin.components.help_body', 'Choose the presentation that fits your content.')),
                'catalog-layout-help',
            ) . '</div>',
    ]);

    view_admin_component_catalog_example('disclosure', [
        'title' => t('admin.components.disclosure', 'Disclosure'),
        'usage' => t('admin.components.disclosure_use', 'Use details and summary to reveal secondary content in place. Keep the summary short and keyboard focus visible.'),
        'avoid' => t('admin.components.disclosure_avoid', 'Using disclosure as a menu of commands or a blocking confirmation.'),
        'example' => '<div class="component-catalog-stack">' . view_ui_disclosure(
            t('admin.components.disclosure_summary', 'Show details'),
            e(t('admin.components.disclosure_body', 'Secondary information appears here.')),
        ) . view_ui_disclosure(
            t('admin.components.flat', 'Flat'),
            e(t('admin.components.disclosure_body', 'Secondary information appears here.')),
            flat: true,
        ) . '</div>',
    ]);

    view_render_admin_component_catalog_operation_examples();
    view_render_admin_component_catalog_content_examples();
    echo '</div></div>';
    render_footer();
}

/**
 * Render read-only feedback, transfer and native dialog examples from shared contracts.
 * @return void Emits each family with localized example content and registry references.
 */
function view_render_admin_component_catalog_operation_examples(): void
{
    $families = view_ui_component_registry();
    $feedbackLabels = [
        'info' => t('admin.components.status_example', 'Sample ready.'),
        'working' => t('download.progress.preparing', 'Preparing download…'),
        'saving' => t('admin.settings.workspace.saving', 'Saving…'),
        'saved' => t('admin.settings.notice.saved', 'Settings saved.'),
        'unsaved' => t('admin.settings.workspace.unsaved', '{count} unsaved changes', ['count' => 2]),
        'recovering' => t('admin.components.recovering', 'Reconnecting automatically…'),
        'waiting' => t('admin.components.confirming', 'Waiting for confirmation…'),
        'uncertain' => t('admin.features.save_unknown', 'Save could not be verified.'),
        'success' => t('download.progress.complete', 'Download complete'),
        'warning' => t('download.progress.memory_warning', 'This browser must temporarily keep the archive in memory.'),
        'error' => t('download.progress.failed', 'Download failed'),
        'decision' => t('download.progress.choosing', 'Choose where to save the ZIP archive.'),
    ];
    $feedback = '<div class="component-catalog-stack">';
    foreach ($families['feedback']['states'] as $state) {
        $notice = in_array($state, ['warning', 'error'], true) ? ' ui-feedback--notice' : '';
        $feedback .= '<p class="ui-feedback' . $notice . '" data-ui-state="' . e($state) . '">'
            . e($feedbackLabels[$state]) . '</p>';
    }
    view_admin_component_catalog_example('feedback', [
        'title' => t('admin.components.feedback', 'Feedback and status'),
        'usage' => t('admin.components.feedback_use', 'Use a polite status for updates. Show uncertainty until there is confirmation, and announce an urgent error once.'),
        'avoid' => t('admin.components.status_avoid', 'A permanent alert for successful routine work, or an exact percentage when progress is unknown.'),
        'example' => $feedback . '</div>',
    ]);

    // The sample transfer contains five files with either two or all five measured.
    $transferLabels = [
        'preparing' => t('download.progress.preparing', 'Preparing download…'),
        'transferring' => t('download.progress.file_count', '{done} / {total} files', ['done' => 2, 'total' => 5]),
        'confirming' => t('admin.components.confirming', 'Waiting for confirmation…'),
        'complete' => t('download.progress.complete', 'Download complete'),
        'retrying' => t('admin.components.recovering', 'Reconnecting automatically…'),
        'failed' => t('download.progress.failed', 'Download failed'),
        'waiting' => t('admin.components.waiting', 'Waiting for an available connection…'),
        'ready' => t('download.progress.ready', 'Ready to create the ZIP archive.'),
        'running' => t('admin.maintenance_center.status.running', 'Maintenance running'),
        'paused' => t('admin.maintenance_center.status.paused', 'Maintenance paused'),
        'cancelled' => t('admin.maintenance_center.status.cancelled', 'Maintenance cancelled'),
    ];
    $progress = '<div class="component-catalog-stack">';
    foreach ($families['progress']['states'] as $state) {
        $measure = match ($state) {
            'transferring', 'running', 'paused' => ' max="5" value="2"',
            'complete' => ' max="5" value="5"',
            'failed', 'ready', 'cancelled' => ' hidden',
            default => '',
        };
        $labelId = 'catalog-progress-' . e($state);
        $progress .= '<div class="ui-progress" data-ui-state="' . e($state) . '">'
            . '<p class="ui-progress__label" id="' . $labelId . '">'
            . e($transferLabels[$state]) . '</p>'
            . '<progress class="ui-progress__bar" aria-labelledby="' . $labelId . '"'
            . $measure . '></progress></div>';
    }
    view_admin_component_catalog_example('progress', [
        'title' => t('admin.components.progress', 'Progress'),
        'usage' => t('admin.components.progress_use', 'Give the native indicator a name, and show a measured value only when the work has a known total.'),
        'avoid' => t('admin.components.progress_avoid', 'An estimated transfer percentage during preparation or confirmation.'),
        'example' => $progress . '</div>',
    ]);

    $cancel = t('download.progress.cancel', 'Cancel');
    $review = t('admin.components.dialog_review', 'Review sample');
    $remove = t('admin.components.danger', 'Remove sample');
    $body = t('admin.components.dialog_body', 'Use Tab to move between actions, and Escape to return to the catalog.');
    view_admin_component_catalog_example('dialog', [
        'title' => t('admin.components.dialog', 'Modal dialogs'),
        'usage' => t('admin.components.dialog_use', 'Give the dialog a title and a safe initial action. Keep focus inside until it closes.'),
        'avoid' => t('admin.components.dialog_avoid', 'A blocking dialog for a routine save, help tip or automatic retry.'),
        'example' => '<div class="component-catalog-row">'
            . view_admin_component_catalog_dialog('catalog-example-dialog', $review, $body, $cancel,
                t('admin.components.dialog_done', 'Done'))
            . view_admin_component_catalog_dialog('catalog-remove-dialog', $remove, $body, $cancel, $remove, true)
            . '</div>',
    ]);
}

/**
 * Render a native dialog example whose controls only close the sample.
 * @param string $id Static unique dialog identifier.
 * @param string $title Localized heading and opener label.
 * @param string $body Localized keyboard instructions.
 * @param string $cancel Localized safe dismissal label.
 * @param string $action Localized sample action label.
 * @param bool $danger Whether to display the destructive button variant.
 * @return string Catalog opener and canonical dialog markup with no mutation controls.
 */
function view_admin_component_catalog_dialog(
    string $id,
    string $title,
    string $body,
    string $cancel,
    string $action,
    bool $danger = false,
): string {
    $safeId = e($id);
    $variant = $danger ? ' ui-button--danger' : '';
    return '<button class="ui-button ui-button--secondary" type="button" data-catalog-dialog-open'
        . ' aria-haspopup="dialog" aria-controls="' . $safeId . '">' . e($title) . '</button>'
        . '<dialog class="ui-dialog" id="' . $safeId . '" aria-labelledby="' . $safeId . '-title"'
        . ' aria-describedby="' . $safeId . '-body">'
        . '<h3 class="ui-dialog__title" id="' . $safeId . '-title">' . e($title) . '</h3>'
        . '<p class="ui-dialog__body" id="' . $safeId . '-body">' . e($body) . '</p>'
        . '<div class="ui-dialog__actions">'
        . '<button class="ui-button ui-button--secondary" type="button" data-catalog-dialog-close autofocus>'
        . e($cancel) . '</button>'
        . '<button class="ui-button' . $variant . '" type="button" data-catalog-dialog-close>'
        . e($action) . '</button>'
        . '<button class="ui-button" type="button" disabled>' . e(t('admin.components.disabled', 'Disabled')) . '</button>'
        . '<button class="ui-button" type="button" hidden>' . e(t('admin.components.hidden', 'Hidden')) . '</button>'
        . '</div></dialog>';
}

/**
 * Render one compact, labelled family and its expandable source and usage notes.
 * @param string $id Static unique fragment identifier for the family.
 * @param array{title:string,usage:string,avoid:string,example:string} $entry Translated notes and trusted production example HTML.
 * @return void Emits the live example and its escaped HTML source.
 */
function view_admin_component_catalog_example(string $id, array $entry): void
{
    $family = match ($id) {
        'actions' => 'button',
        'switches' => 'switch',
        'fields' => 'field',
        'surfaces' => 'surface',
        default => $id,
    };
    $contract = view_ui_component_registry()[$family];
    $tokens = [...$contract['tokens'], ...($contract['theme_tokens'] ?? [])];
    $safeId = e($id);
    echo '<section class="component-catalog-family" data-catalog-section="' . $safeId
        . '" aria-labelledby="catalog-heading-' . $safeId . '"><h2 id="catalog-heading-'
        . $safeId . '">' . e($entry['title']) . '</h2>' . $entry['example'];
    echo view_ui_disclosure(
        t('admin.components.usage', 'Usage and markup'),
        '<dl class="component-catalog-notes"><dt>' . e(t('admin.components.owner', 'Owner'))
        . '</dt><dd><code>' . e(implode(' · ', [$contract['stylesheet'], ...$contract['renderers']])) . '</code></dd><dt>'
        . e(t('admin.components.tokens', 'Tokens')) . '</dt><dd><code>'
        . e(implode(', ', $tokens)) . '</code></dd><dt>'
        . e(t('admin.components.variants', 'Variants')) . '</dt><dd>'
        . e(implode(', ', $contract['variants'])) . '</dd><dt>'
        . e(t('admin.components.states', 'States')) . '</dt><dd>'
        . e(implode(', ', $contract['states'])) . '</dd><dt>' . e(t('admin.components.use', 'Use'))
        . '</dt><dd>' . e($entry['usage']) . '</dd><dt>' . e(t('admin.components.avoid', 'Avoid'))
        . '</dt><dd>' . e($entry['avoid']) . '</dd></dl><pre><code>'
        . e($entry['example']) . '</code></pre>',
    );
    echo '</section>';
}

/**
 * Render read-only navigation, data and tag examples using production markup.
 * @return void Emits catalog sections and local-only interactive samples.
 */
function view_render_admin_component_catalog_content_examples(): void
{
    $gallery = t('admin.components.example_title', 'Frozen lake');
    $longLabel = t('admin.components.long_label', 'Photographs and artwork from the northern shoreline');
    $layout = t('admin.components.layout', 'Layout');
    $list = t('admin.components.list', 'List');
    $grid = t('admin.components.grid', 'Grid');
    $disabled = t('admin.components.disabled', 'Disabled');

    ob_start();
    echo '<div data-catalog-component="tabs">';
    view_render_admin_tabs([
        ['id' => 'catalog-tab-gallery', 'label' => $gallery],
        ['id' => 'catalog-tab-layout', 'label' => $longLabel],
        ['id' => 'catalog-tab-disabled', 'label' => $disabled, 'disabled' => true],
    ], 'catalog-tab-gallery');
    view_render_admin_tab_panel('catalog-tab-gallery', '<p>' . e($gallery) . '</p>', true);
    view_render_admin_tab_panel('catalog-tab-layout', '<p>' . e($longLabel) . '</p>', false);
    echo '<div class="admin-subtab-scope">';
    view_render_admin_subtabs([
        ['id' => 'catalog-subtab-list', 'label' => $list, 'icon' => 'overview'],
        ['id' => 'catalog-subtab-grid', 'label' => $grid],
    ], 'catalog-subtab-list', $layout);
    view_render_admin_subtab_panel('catalog-subtab-list', '<p>' . e($list) . '</p>', true);
    view_render_admin_subtab_panel('catalog-subtab-grid', '<p>' . e($grid) . '</p>', false);
    echo '</div><div class="ui-tabs ui-tabs--segments ui-tabs__list" role="radiogroup"'
        . ' data-catalog-component="segments" aria-label="' . e($layout) . '">';
    foreach (['list' => $list, 'grid' => $grid] as $choice => $label) {
        echo '<label><input type="radio" class="ui-tabs__radio" name="catalog-layout" value="'
            . e($choice) . '"' . ($choice === 'list' ? ' checked' : '')
            . '><span class="ui-tabs__item">' . e($label) . '</span></label>';
    }
    echo '</div></div>';
    view_admin_component_catalog_example('tabs', [
        'title' => t('admin.components.tabs', 'Tabs and segmented controls'),
        'usage' => t('admin.components.tabs_use', 'Link tabs to panels and keep keyboard focus visible. Use native radios for one in-place choice.'),
        'avoid' => t('admin.components.tabs_avoid', 'Giving a page link the role of a tab.'),
        'example' => (string) ob_get_clean(),
    ]);

    ob_start();
    view_render_breadcrumbs([
        'aria_label' => t('admin.components.breadcrumbs', 'Breadcrumb navigation'),
        'items' => [
            ['label' => t('admin.menu.galleries', 'Galleries'), 'url' => '#catalog-heading-tabs', 'current' => false],
            ['label' => $longLabel, 'url' => '#catalog-heading-table', 'current' => false],
            ['label' => $gallery, 'url' => null, 'current' => true],
        ],
    ]);
    echo '<nav class="ui-navigation" aria-label="'
        . e(t('admin.menu.galleries', 'Galleries')) . '">'
        . '<a class="ui-navigation__link" href="#catalog-heading-navigation" aria-current="page">'
        . view_admin_menu_icon('overview') . e($gallery) . '</a>'
        . '<a class="ui-navigation__link" href="#catalog-heading-chip">'
        . view_admin_menu_icon('tags') . e(t('admin.menu.edit_tags', 'Edit tags')) . '</a></nav>';
    view_admin_component_catalog_example('navigation', [
        'title' => t('admin.components.navigation', 'Navigation and breadcrumbs'),
        'usage' => t('admin.components.navigation_use', 'Use native links for destinations and identify the current page with aria-current.'),
        'avoid' => t('admin.components.navigation_avoid', 'Using a breadcrumb as a mode control.'),
        'example' => (string) ob_get_clean(),
    ]);

    view_admin_component_catalog_example('table', [
        'title' => t('admin.components.table', 'Tables and row actions'),
        'usage' => t('admin.components.table_use', 'Keep column headers, numeric alignment and native row selection. Give each action a name.'),
        'avoid' => t('admin.components.table_avoid', 'Using a table for a list of destinations or a switch for bulk selection.'),
        'example' => '<table class="ui-table" data-catalog-component="table"><thead><tr>'
            . '<th class="ui-table__heading" scope="col">' . e(t('admin.dashboard.column_gallery', 'Gallery')) . '</th>'
            . '<th class="ui-table__heading ui-table__numeric" scope="col">' . e(t('admin.dashboard.column_images', 'Images')) . '</th>'
            . '<th class="ui-table__heading" scope="col">' . e(t('admin.dashboard.column_actions', 'Actions')) . '</th>'
            . '</tr></thead><tbody><tr class="ui-table__row">'
            . '<th class="ui-table__row-heading" scope="row"><input type="checkbox" aria-label="'
            . e(t('admin.dashboard.column_select', 'Select') . ' ' . $gallery) . '"> ' . e($gallery) . '</th>'
            . '<td class="ui-table__cell ui-table__numeric">12</td><td class="ui-table__cell">'
            . '<div class="ui-table__actions" role="group" aria-label="' . e(t('admin.dashboard.column_actions', 'Actions')) . '">'
            . '<button type="button" class="ui-button ui-button--quiet ui-button--icon" popovertarget="catalog-action-result" aria-label="'
            . e(t('admin.dashboard.edit_gallery', 'Edit gallery')) . '">' . view_admin_menu_icon('rename')
            . '</button></div></td></tr></tbody></table>',
    ]);

    ob_start();
    echo '<div data-catalog-component="tags">';
    view_render_tag_list([
        'items' => [
            ['name' => $gallery, 'href' => '#catalog-heading-navigation'],
            ['name' => $longLabel, 'href' => null],
            ['name' => $grid, 'href' => null],
        ],
        'inline_disclosure' => true,
        'visible_limit' => 2,
    ]);
    echo '</div><div data-catalog-component="tag-editor">'
        . view_ui_field('catalog-tags', t('gallery.tags', 'Gallery tags'), 'input', 'shore',
            attributes: ['data-tag-input' => true, 'list' => 'catalog-tag-options'])
        . '<datalist id="catalog-tag-options"><option value="marsh"><option value="river"></datalist></div>'
        . '<span class="ui-chip-badge" data-catalog-component="badge" data-ui-state="positive">'
        . e(t('admin.features.badge.public', 'Public')) . '</span>';
    view_admin_component_catalog_example('chip', [
        'title' => t('admin.components.chips', 'Tags, suggestions and badges'),
        'usage' => t('admin.components.chips_use', 'Use links for tag destinations, plain metadata for context and named remove buttons for editable tags.'),
        'avoid' => t('admin.components.chips_avoid', 'Using a badge as a live status message or applying public tag styling to editable pills.'),
        'example' => (string) ob_get_clean(),
    ]);
}
