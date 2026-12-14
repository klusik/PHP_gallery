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
