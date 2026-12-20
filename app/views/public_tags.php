<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/public_tags.php
 * Module Type: View
 *
 * Purpose:
 *   Renders public tag pages and reusable tag presentation fragments.
 *
 * Responsibilities:
 *   - Render tag landing-page structure from prepared presentation data
 *   - Render tag chips and passive photo-card preview ellipses without
 *     feature-policy or request lookups
 *   - Render Admin tag controls from controller-prepared URLs and labels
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
 *   - Do not call controllers, models, or domain services from this view.
 *
 * Last Updated:
 *   2026-10-21
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\csrf_field;
use function Gallery\Core\e;
use function Gallery\Services\t;

/**
 * Emit the tag page's escaped canonical URL for the shared layout head.
 *
 * @param string $canonicalUrl Server-generated canonical tag URL.
 * @return void Writes one escaped canonical link element.
 */
function view_render_public_tag_canonical_link(string $canonicalUrl): void
{
    echo "\n        <!-- Canonical URL -->\n"
        . '        <link rel="canonical" href="' . e($canonicalUrl) . '">' . "\n";
}

/**
 * Render the public tag landing page body.
 *
 * @param array{title?:string,breadcrumbs?:array{
 *     items:list<array{label:string,url:?string,current:bool}>,
 *     aria_label:string,style_class:string},tag_id?:int,gallery_count?:int,
 *     canonical_url?:string,admin_actions?:array{enabled:bool,tag_id?:int,
 *         name?:string,edit_label?:string,delete_label?:string,edit_url?:string,
 *         panel_url?:string,panel_kicker?:string,panel_title?:string,
 *         delete_url?:string,return_url?:string},description_enabled?:bool,
 *     description?:string,gallery_count_label?:string,has_galleries?:bool,
 *     pagination_top_html?:string,pagination_bottom_html?:string,
 *     grid_class?:string,gallery_cards_html?:string,
 *     back_to_top_html?:string} $viewModel Prepared tag identity, counts, links and
 *     optional authorized Admin actions.
 * @return void Emits the tag heading and its authorized gallery results.
 */
function view_render_public_tag_page(array $viewModel): void
{
    view_render_breadcrumbs((array) ($viewModel['breadcrumbs'] ?? []));
    echo
        "\n            " . '<section class="hero"'
            . "\n                " . 'data-public-tag-page data-tag-id="'
            . (int) ($viewModel['tag_id'] ?? 0)
            . '"'
                . "\n                " . 'data-public-tag-gallery-count="'
            . (int) ($viewModel['gallery_count'] ?? 0) . '"';
    if (!empty($viewModel['admin_actions']['enabled']) && !empty($viewModel['canonical_url'])) {
        echo "\n                " . 'data-admin-mutation-canonical-url="'
            . e((string) $viewModel['canonical_url']) . '"';
    }
    echo '>'
        . "\n                " . '<div class="hero-title-row"><div><h1>'
            . e((string) ($viewModel['title'] ?? ''))
            . '</h1></div>';
    view_render_public_tag_admin_actions(
        (array) ($viewModel['admin_actions'] ?? []),
    );
    echo '</div>';
    if (
        !empty($viewModel['description_enabled'])
        && trim((string) ($viewModel['description'] ?? '')) !== ''
    ) {
        echo "\n                <p>" . nl2br(e((string) $viewModel['description'])) . '</p>';
    }
    echo
        "\n                " . '<p class="muted">'
            . e((string) ($viewModel['gallery_count_label'] ?? ''))
            . "</p>\n            </section>";

    if (empty($viewModel['has_galleries'])) {
        return;
    }

    echo "\n            " . '<div class="gallery-list-frame"'
        . "\n                " . 'data-back-to-top-scope>';
    echo "\n                " . '<div class="gallery-list-content"'
        . "\n                " . 'data-back-to-top-list>';
    echo (string) ($viewModel['pagination_top_html'] ?? '');
    echo
        "\n                    " . '<section class="grid public-tag-gallery-grid'
            . e((string) ($viewModel['grid_class'] ?? ''))
            . '">';
    echo (string) ($viewModel['gallery_cards_html'] ?? '');
    echo "\n            </section>";
    echo (string) ($viewModel['pagination_bottom_html'] ?? '');
    echo '</div>';
    echo (string) ($viewModel['back_to_top_html'] ?? '');
    echo '</div>';
}

/**
 * Render compact public tag Admin controls.
 *
 * @param array<string, mixed> $viewModel Prepared Admin action presentation model.
 * @return void
 */
function view_render_public_tag_admin_actions(array $viewModel): void
{
    if (empty($viewModel['enabled'])) {
        return;
    }

    echo '<div class="hero-actions public-tag-admin-actions">';
    echo
        '<a class="public-admin-edit-button public-admin-edit-button-hero public-admin-edit-button-tag ui-button ui-button--secondary ui-button--icon" href="'
            . e((string) ($viewModel['edit_url'] ?? ''))
            . '" data-gallery-side-panel-link data-admin-side-panel-workflow="tag-edit" data-admin-side-panel-kicker="'
            . e((string) ($viewModel['panel_kicker'] ?? ''))
            . '" data-admin-side-panel-title="'
            . e((string) ($viewModel['panel_title'] ?? ''))
            . '" data-gallery-side-panel-url="'
            . e((string) ($viewModel['panel_url'] ?? ''))
            . '" aria-label="'
            . e((string) ($viewModel['edit_label'] ?? ''))
            . '" title="'
            . e((string) ($viewModel['edit_label'] ?? ''))
            . '"><span aria-hidden="true">&#9998;</span><span class="visually-hidden">'
            . e((string) ($viewModel['edit_label'] ?? ''))
            . '</span></a>';
    view_render_public_tag_admin_delete_form($viewModel);
    echo '</div>';
}

/**
 * Render the public tag delete action.
 *
 * @param array<string, mixed> $viewModel Prepared Admin action presentation model.
 * @return void
 */
function view_render_public_tag_admin_delete_form(array $viewModel): void
{
    if (empty($viewModel['enabled'])) {
        return;
    }

    echo
        '<form class="public-admin-delete-form public-admin-delete-form-hero public-admin-delete-form-tag" method="post" action="'
            . e((string) ($viewModel['delete_url'] ?? ''))
            . '" data-public-admin-card-action data-public-admin-delete-form data-public-admin-delete-name="'
            . e((string) ($viewModel['name'] ?? ''))
            . '" data-public-admin-delete-kind="tag">';
    echo csrf_field();
    echo
        '<input type="hidden" name="tag_id" value="'
            . (int) ($viewModel['tag_id'] ?? 0)
            . '">';
    echo '<input type="hidden" name="action" value="delete">';
    echo
        '<input type="hidden" name="return_url" value="'
            . e((string) ($viewModel['return_url'] ?? ''))
            . '">';
    echo
        '<button type="submit" class="public-admin-card-action-button public-admin-delete-button ui-button ui-button--danger ui-button--icon" aria-label="'
            . e((string) ($viewModel['delete_label'] ?? ''))
            . '" title="'
            . e((string) ($viewModel['delete_label'] ?? ''))
            . '"><span aria-hidden="true">&#128465;</span><span class="visually-hidden">'
            . e((string) ($viewModel['delete_label'] ?? ''))
            . '</span></button>';
    echo '</form>';
}

/**
 * Render clickable or read-only tag pills.
 *
 * @param array{
 *     items?:list<array{name?:string,href?:string|null}>,
 *     label?:string|null,
 *     inline_disclosure?:bool,
 *     visible_limit?:int,
 *     photo_card_preview_limit?:int
 * } $viewModel Prepared tag-list presentation and optional card-preview state.
 * @return void Emits tag pills, an optional disclosure, or a passive preview ellipsis.
 */
function view_render_tag_list(array $viewModel): void
{
    $items = (array) ($viewModel['items'] ?? []);
    if ($items === []) {
        return;
    }

    $inlineDisclosure = !empty($viewModel['inline_disclosure']);
    $photoCardPreviewLimit = (int) (
        $viewModel['photo_card_preview_limit'] ?? 0
    );
    $photoCardPreview = $photoCardPreviewLimit > 0;
    $containerTag = $inlineDisclosure ? 'div' : 'p';
    echo '<' . $containerTag . ' class="tag-list">';
    if (array_key_exists('label', $viewModel) && $viewModel['label'] !== null) {
        $label = (string) $viewModel['label'];
        echo
            '<span class="tag-list-label" title="'
                . e($label)
                . '">'
                . e($label)
                . '</span>';
    }
    $visibleLimit = max(1, (int) ($viewModel['visible_limit'] ?? 20));
    $visibleItems = $photoCardPreview
        ? array_slice($items, 0, $photoCardPreviewLimit)
        : ($inlineDisclosure
            ? array_slice($items, 0, $visibleLimit)
            : $items);
    $overflowItems = $photoCardPreview
        ? array_slice($items, $photoCardPreviewLimit)
        : ($inlineDisclosure
            ? array_slice($items, $visibleLimit)
            : []);
    $hasOverflow = $overflowItems !== [];
    foreach ($visibleItems as $index => $item) {
        if (!$photoCardPreview
            && $hasOverflow
            && $index === (count($visibleItems) - 1)
        ) {
            echo '<div class="gallery-card-tag-tail">';
        }
        $href = $item['href'] ?? null;
        $name = (string) ($item['name'] ?? '');
        if (is_string($href) && $href !== '') {
            echo
                '<a class="ui-chip ui-chip--link tag" data-public-tag-pill href="'
                    . e($href)
                    . '" title="'
                    . e($name)
                    . '">'
                    . e($name)
                    . '</a>';
        } else {
            echo
                '<span class="ui-chip ui-chip--metadata tag" data-public-tag-pill title="'
                    . e($name)
                    . '">'
                    . e($name)
                    . '</span>';
        }
    }
    if ($photoCardPreview && $overflowItems !== []) {
        echo '<span class="ui-chip ui-chip--overflow tag tag-more" aria-hidden="true">…</span>';
    } elseif ($overflowItems !== []) {
        $showAllLabel = e(t('gallery.show_all_tags', 'Display all tags'));
        $showFewerLabel = e(t('gallery.show_fewer_tags', 'Show fewer tags'));
        echo '<details class="hero-tag-disclosure" data-hero-tags-disclosure>';
        echo
            '<summary class="ui-chip ui-chip--disclosure tag gallery-card-tags-toggle"><span class="hero-tag-summary-collapsed" aria-hidden="true">[...]</span><span class="hero-tag-summary-expanded" aria-hidden="true">[−]</span><span class="visually-hidden"><span class="hero-tag-summary-label-collapsed">'
                . $showAllLabel
                . '</span><span class="hero-tag-summary-label-expanded">'
                . $showFewerLabel
                . '</span></span></summary>';
        foreach ($overflowItems as $item) {
            $href = $item['href'] ?? null;
            $name = (string) ($item['name'] ?? '');
            if (is_string($href) && $href !== '') {
                echo
                    '<a class="ui-chip ui-chip--link tag" data-public-tag-pill href="'
                        . e($href)
                        . '" title="'
                        . e($name)
                        . '">'
                        . e($name)
                        . '</a>';
            } else {
                echo
                    '<span class="ui-chip ui-chip--metadata tag" data-public-tag-pill title="'
                        . e($name)
                        . '">'
                        . e($name)
                        . '</span>';
            }
        }
        echo '</details>';
        echo '</div>';
    }
    echo '</' . $containerTag . '>';
}

/**
 * Render the gallery header's globally limited direct and contained tags.
 *
 * The native details element is present in the initial response, so the
 * configured preview and shared information panel do not depend on JavaScript startup.
 *
 * @param array<string, mixed> $viewModel Prepared groups and Theme settings.
 * @return void Emits one ordered tag list and its native disclosure.
 */
function view_render_public_hero_tags(array $viewModel): void
{
    $groups = (array) ($viewModel['groups'] ?? []);
    $tagCount = max(0, (int) ($viewModel['tag_count'] ?? 0));
    if ($tagCount === 0) {
        return;
    }

    $visibleLimit = max(1, (int) ($viewModel['visible_limit'] ?? 20));
    $displayAll = !empty($viewModel['display_all']);
    $scrollbarEnabled = !empty($viewModel['scrollbar_enabled']);
    $scrollbarRows = max(1, min(12, (int) ($viewModel['scrollbar_rows'] ?? 5)));
    echo
        '<div class="hero-tags" aria-label="'
            . e(t('gallery.tags', 'Gallery tags'))
            . '" data-hero-tags data-hero-tags-native="1" data-hero-tag-visible-limit="'
            . $visibleLimit
            . '" data-hero-tag-display-all="'
            . ($displayAll ? '1' : '0')
            . '" data-hero-tag-scrollbar-enabled="'
            . ($scrollbarEnabled ? '1' : '0')
            . '" data-hero-tag-scrollbar-rows="'
            . $scrollbarRows
            . '"'
            . ($scrollbarEnabled
                ? ' style="--hero-tag-scrollbar-rows:' . $scrollbarRows . '"'
                : '')
            . '>';
    echo
        '<div class="hero-tags-content" data-hero-tags-content><div class="tag-list">';

    $renderedTags = 0;
    foreach ($groups as $group) {
        $items = (array) ($group['items'] ?? []);
        $visibleItems = $displayAll
            ? $items
            : array_slice($items, 0, max(0, $visibleLimit - $renderedTags));
        if ($visibleItems === []) {
            continue;
        }
        if (array_key_exists('label', $group) && $group['label'] !== null) {
            $label = (string) $group['label'];
            echo
                '<span class="tag-list-label" title="'
                    . e($label)
                    . '">'
                    . e($label)
                    . '</span>';
        }
        view_render_public_gallery_card_tag_items($visibleItems);
        $renderedTags += count($visibleItems);
    }
    if (!$displayAll && $tagCount > $visibleLimit) {
        view_render_public_gallery_tag_info_panel([
            'groups' => $groups,
            'tags_only' => true,
        ]);
    }
    echo '</div></div></div>';
}

/**
 * Render a compact card preview with a native public-information disclosure.
 *
 * The server applies the Theme limit before first paint. Overflow details open a
 * positioned panel that contains the public card summary and every prepared tag.
 *
 * @param array<string, mixed> $viewModel Prepared tags and canonical Theme preferences.
 * @return void Emits tag pills and the optional public-information panel.
 */
function view_render_gallery_card_tags(array $viewModel): void
{
    $items = (array) ($viewModel['items'] ?? []);
    if ($items === []) {
        return;
    }

    $visibleLimit = max(1, (int) ($viewModel['visible_limit'] ?? 20));
    $displayAll = !empty($viewModel['display_all']);
    $scrollbarEnabled = !empty($viewModel['scrollbar_enabled']);
    $scrollbarRows = max(1, min(12, (int) ($viewModel['scrollbar_rows'] ?? 5)));
    $hasInfoPanel = !$displayAll && count($items) > $visibleLimit;
    $visibleItems = $displayAll
        ? $items
        : array_slice($items, 0, $visibleLimit);
    echo
        '<div class="gallery-card-tags'
            . ($scrollbarEnabled ? ' has-tag-scrollbar' : '')
            . '" aria-label="'
            . e(t('gallery.tags', 'Gallery tags'))
            . '" data-hero-tags data-hero-tags-native="1" data-hero-tag-visible-limit="'
            . $visibleLimit
            . '" data-hero-tag-display-all="'
            . ($displayAll ? '1' : '0')
            . '" data-hero-tag-scrollbar-enabled="'
            . ($scrollbarEnabled ? '1' : '0')
            . '" data-hero-tag-scrollbar-rows="'
            . $scrollbarRows
            . '"'
            . ($scrollbarEnabled
                ? ' style="--hero-tag-scrollbar-rows:' . $scrollbarRows . '"'
                : '')
            . '>';
    echo
        '<div class="gallery-card-tags-content" data-hero-tags-content><div class="tag-list gallery-card-tag-preview">';
    view_render_public_gallery_card_tag_items($visibleItems);
    if ($hasInfoPanel) {
        view_render_public_gallery_tag_info_panel($viewModel);
    }
    echo '</div></div>';
    echo '</div>';
}

/**
 * Render the shared animated tag disclosure for gallery cards and headers.
 *
 * @param array<string, mixed> $viewModel Prepared tag groups and optional public card information.
 * @return void Emits a native disclosure with every tag in a wrapping panel.
 */
function view_render_public_gallery_tag_info_panel(array $viewModel): void
{
    $tagsOnly = !empty($viewModel['tags_only']);
    $infoLabel = e(
        $tagsOnly
            ? t('gallery.all_tags', 'All tags')
            : t('gallery.public_info', 'Gallery information'),
    );
    $groups = (array) (
        $viewModel['groups'] ?? [[
            'items' => (array) ($viewModel['items'] ?? []),
        ]]
    );
    $publicTitle = trim((string) ($viewModel['public_title'] ?? ''));
    $publicDescriptionHtml = trim(
        (string) ($viewModel['public_description_html'] ?? ''),
    );
    $publicDateHtml = trim((string) ($viewModel['public_date_html'] ?? ''));
    echo
        '<details class="hero-tag-disclosure gallery-card-info-disclosure" data-hero-tags-disclosure data-gallery-card-info-disclosure>';
    echo
        '<summary class="ui-chip ui-chip--disclosure tag gallery-card-tags-toggle gallery-card-info-toggle" aria-label="'
            . $infoLabel
            . '" title="'
            . $infoLabel
            . '"><span aria-hidden="true">…</span><span class="visually-hidden">'
            . $infoLabel
            . '</span></summary>';
    echo
        '<section class="gallery-card-public-info-panel'
            . ($tagsOnly ? ' hero-tag-info-panel' : '')
            . '" role="region" aria-label="'
            . $infoLabel
            . '">';
    echo '<h3>' . $infoLabel . '</h3>';
    if ($publicTitle !== '') {
        echo
            '<h4 class="gallery-card-public-info-title">'
                . e($publicTitle)
                . '</h4>';
    }
    if ($publicDescriptionHtml !== '') {
        echo
            '<div class="gallery-card-public-info-description">'
                . $publicDescriptionHtml
                . '</div>';
    }
    if ($publicDateHtml !== '') {
        echo
            '<div class="gallery-card-public-info-date">'
                . $publicDateHtml
                . '</div>';
    }
    echo '<div class="gallery-card-public-info-tags">';
    if (!$tagsOnly) {
        echo '<h4>' . e(t('gallery.all_tags', 'All tags')) . '</h4>';
    }
    foreach ($groups as $group) {
        $items = (array) ($group['items'] ?? []);
        if ($items === []) {
            continue;
        }
        if (isset($group['label'])) {
            echo '<h4>' . e((string) $group['label']) . '</h4>';
        }
        echo '<div class="gallery-card-public-info-tag-list">';
        view_render_public_gallery_card_tag_items($items);
        echo '</div>';
    }
    echo '</div></section></details>';
}

/**
 * Render prepared public gallery tag links or read-only tag pills.
 *
 * @param array<int, array<string, mixed>> $items Ordered prepared tag items.
 * @return void Emits escaped tag pills without changing their order.
 */
function view_render_public_gallery_card_tag_items(array $items): void
{
    foreach ($items as $item) {
        $href = $item['href'] ?? null;
        $name = (string) ($item['name'] ?? '');
        if (is_string($href) && $href !== '') {
            echo
                '<a class="ui-chip ui-chip--link tag" data-public-tag-pill href="'
                    . e($href)
                    . '" title="'
                    . e($name)
                    . '">'
                    . e($name)
                    . '</a>';
        } else {
            echo
                '<span class="ui-chip ui-chip--metadata tag" data-public-tag-pill title="'
                    . e($name)
                    . '">'
                    . e($name)
                    . '</span>';
        }
    }
}

/**
 * Render compact gallery-card tag pills.
 *
 * @param array<string, mixed> $viewModel Prepared compact tag-list presentation model.
 * @return void
 */
function view_render_compact_tag_list(array $viewModel): void
{
    $items = (array) ($viewModel['items'] ?? []);
    if ($items === []) {
        return;
    }

    echo '<p class="tag-list tag-list-compact">';
    foreach ($items as $item) {
        $href = $item['href'] ?? null;
        if (is_string($href) && $href !== '') {
            echo
                '<a class="ui-chip ui-chip--link tag" data-public-tag-pill href="'
                    . e($href)
                    . '">'
                    . e((string) ($item['name'] ?? ''))
                    . '</a>';
        } else {
            echo
                '<span class="ui-chip ui-chip--metadata tag" data-public-tag-pill>'
                    . e((string) ($item['name'] ?? ''))
                    . '</span>';
        }
    }
    if ((int) ($viewModel['hidden_count'] ?? 0) > 0) {
        $moreLabel = (string) ($viewModel['more_label'] ?? '');
        echo
            '<span class="ui-chip ui-chip--overflow tag tag-more" title="'
                . e($moreLabel)
                . '" aria-label="'
                . e($moreLabel)
                . '">...</span>';
    }
    echo '</p>';
}
