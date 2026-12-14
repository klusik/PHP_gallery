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
 *     semantic_markup:string, renderers:list<string>, js_responsibilities:list<string>,
 *     properties:list<string>, source_scope:array<string,array<string,string>>,
 *     legacy_exceptions:list<string>, css_aliases:list<string>, owned_declarations:list<string>
 * }> Contracts indexed by family. Source scopes map files to stable markup hooks
 *     and their required classes. Declaration names also match longhands.
 */
function view_ui_component_registry(): array
{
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
            'semantic_markup' => 'Label associated with native input, textarea, or select; descriptions and feedback referenced by aria-describedby.',
            'renderers' => ['view_ui_field'],
            'js_responsibilities' => [],
            'properties' => ['native control semantics', 'accessible name', 'description and feedback association'],
            'source_scope' => [],
            'legacy_exceptions' => [],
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
            'semantic_markup' => 'Neutral wrapper; variant changes surface treatment only.',
            'renderers' => ['view_ui_surface'],
            'js_responsibilities' => [],
            'properties' => ['surface', 'border', 'radius'],
            'source_scope' => [],
            'legacy_exceptions' => [],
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
            'semantic_markup' => 'Native details/summary disclosure with trigger-anchored help panel.',
            'renderers' => ['view_ui_help'],
            'js_responsibilities' => [],
            'properties' => ['trigger', 'panel', 'focus appearance'],
            'source_scope' => [],
            'legacy_exceptions' => [],
            'css_aliases' => [],
            'owned_declarations' => [
                'background', 'border', 'outline', 'font', 'color',
                'box-shadow', 'backdrop-filter', 'line-height',
            ],
        ],
        'disclosure' => [
            'stylesheet' => 'ui-disclosure.css',
            'classes' => ['ui-disclosure', 'ui-disclosure__summary', 'ui-disclosure__body', 'admin-content-translations'],
            'tokens' => [
                '--ui-border', '--ui-control-height', '--ui-focus-ring',
                '--ui-surface-bg', '--ui-surface-radius', '--ui-text',
                '--ui-touch-height',
            ],
            'states' => ['open'],
            'semantic_markup' => 'Native details/summary with a content body.',
            'renderers' => ['view_ui_disclosure'],
            'js_responsibilities' => [],
            'properties' => ['summary', 'body', 'open state'],
            'source_scope' => [],
            'legacy_exceptions' => [],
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
                'app/views/public_gallery_pages.php' => [
                    'data-download-warning' => 'ui-feedback',
                    'id="gallery-download-status"' => 'ui-feedback',
                ],
                'app/views/public_gallery_lightbox.php' => [
                    'data-lightbox-description-status' => 'ui-feedback',
                ],
                'app/views/admin_gallery_edit_tabs.php' => [
                    'data-simbrief-dispatch-error' => 'ui-feedback',
                ],
            ],
            'legacy_exceptions' => [
                'admin_theme.php Theme reset and Custom CSS errors retain the .notice compatibility markup.',
                'ui-feedback.css owns the shared .notice compatibility treatment.',
            ],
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
            'classes' => ['ui-progress', 'ui-progress__bar', 'ui-progress__label', 'ui-progress__value', 'ui-progress__actions'],
            'tokens' => [
                '--ui-accent', '--ui-border', '--ui-control-radius',
                '--ui-surface-subtle', '--ui-text',
            ],
            'states' => ['preparing', 'transferring', 'confirming', 'complete', 'retrying', 'failed', 'waiting', 'ready'],
            'semantic_markup' => 'Wrapper carries data-ui-state; native progress.ui-progress__bar has accessible name and honest max/value when determinate.',
            'renderers' => [],
            'js_responsibilities' => [
                'gallery-download.js owns progress measurement and download phases.',
                'admin-side-panel.js enables mounted presentation and admin-browser-upload.js supplies upload phases.',
            ],
            'properties' => ['label', 'determinate value', 'indeterminate mode', 'optional value and actions'],
            'source_scope' => [
                'app/views/public_gallery_pages.php' => [
                    'data-download-progress-wrap' => 'ui-progress',
                    'data-download-progress' => 'ui-progress__bar',
                ],
            ],
            'legacy_exceptions' => [
                'Non-mounted thumbnail and gallery index jobs in admin-side-panel.js keep .thumbnail-progress.',
                'admin-browser-upload.js retains a legacy branch for non-mounted callers of the shared builder.',
            ],
            'css_aliases' => [
                'gallery-download-progress-wrap',
                'gallery-download-progress-text',
                'gallery-download-current',
            ],
            'owned_declarations' => [
                'background', 'border', 'outline', 'font', 'color',
                'box-shadow', 'backdrop-filter', 'line-height', 'accent-color', 'appearance',
            ],
        ],
        'dialog' => [
            'stylesheet' => 'ui-dialog.css',
            'classes' => [
                'ui-dialog', 'ui-dialog--anchored', 'ui-dialog__title',
                'ui-dialog__header', 'ui-dialog__body', 'ui-dialog__description',
                'ui-dialog__actions',
            ],
            'tokens' => [
                '--ui-border', '--ui-focus-ring', '--ui-surface-bg',
                '--ui-surface-media', '--ui-surface-radius', '--ui-surface-shadow', '--ui-text',
            ],
            'states' => ['open', 'closed'],
            'semantic_markup' => 'Native dialog labelled by an id-bearing .ui-dialog__title, with .ui-dialog__body and .ui-dialog__actions. The anchored variant leaves the edited object visible.',
            'renderers' => [],
            'js_responsibilities' => [
                'gallery-download.js and lightbox.js own their native dialog lifecycle and restore focus.',
                'admin-simbrief-description.js owns dispatch dialog lifecycle and dismissal.',
                'admin-theme-appearance-workspace.js drives the catalog dialog examples.',
            ],
            'properties' => ['surface', 'scrim', 'responsive geometry', 'content and action layout', 'focus appearance'],
            'source_scope' => [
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
            'legacy_exceptions' => [
                'public_gallery_lightbox.php media viewer and help overlay manage media geometry and player controls.',
                'admin-side-panel.js workspace drawer manages mounted forms, retained upload state and navigation.',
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
        'input' => ['type', 'placeholder', 'min', 'max', 'step', 'inputmode', 'readonly'],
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
 * @return string Native details markup.
 */
function view_ui_disclosure(string $summary, string $content, bool $open = false): string
{
    return '<details class="ui-disclosure"' . ($open ? ' open' : '')
        . '><summary class="ui-disclosure__summary">' . e($summary)
        . '</summary><div class="ui-disclosure__body">' . $content . '</div></details>';
}
