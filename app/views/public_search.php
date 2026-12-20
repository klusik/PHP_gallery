<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/public_search.php
 * Module Type: View
 *
 * Purpose:
 *   Renders the optional progressive public-search control on public gallery pages.
 *
 * Responsibilities:
 *   - Render accessible search input, context control, clear button, and result container
 *   - Expose phase scheduling configuration as presentation data attributes
 *   - Keep public-search HTML out of controller modules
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
 *   - Search execution and database access must remain outside the view layer.
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;

/**
 * Render the optional thin public search bar above public gallery content.
 *
 * @param array{enabled?:bool,search_id?:string,context_id?:string,
 *     gallery_id?:int,aria_label?:string,placeholder?:string,search_url?:string,
 *     min_length?:int,delay_ms?:int,media_delay_ms?:int,
 *     descriptive_delay_ms?:int,deep_delay_ms?:int,loading_label?:string,
 *     empty_label?:string,error_label?:string,context_label?:string,
 *     clear_label?:string} $viewModel Prepared search controls and labels.
 * @return void Emit the search bar when enabled; otherwise emit nothing.
 */
function view_render_public_search_bar(array $viewModel): void
{
    if (empty($viewModel['enabled'])) {
        return;
    }

    $searchId = (string) (
        $viewModel['search_id'] ?? 'public-home-search-input'
    );
    $contextId = (string) ($viewModel['context_id'] ?? '');
    $galleryId = isset($viewModel['gallery_id'])
        ? (int) $viewModel['gallery_id']
        : 0;
    $ariaLabel = (string) ($viewModel['aria_label'] ?? '');
    $placeholder = (string) ($viewModel['placeholder'] ?? '');

    echo
        "\n\n            <!-- Gallery search -->\n"
            . '            <section class="public-home-search"'
            . "\n                " . 'data-public-home-search data-search-url="'
            . e((string) ($viewModel['search_url'] ?? ''))
            . '"'
                . "\n                " . 'data-min-length="'
            . (int) ($viewModel['min_length'] ?? 2)
            . '"'
                . "\n                " . 'data-delay-ms="'
            . (int) ($viewModel['delay_ms'] ?? 200)
            . '"'
                . "\n                " . 'data-media-delay-ms="'
            . (int) ($viewModel['media_delay_ms'] ?? 100)
            . '"'
                . "\n                " . 'data-descriptive-delay-ms="'
            . (int) ($viewModel['descriptive_delay_ms'] ?? 300)
            . '"'
                . "\n                " . 'data-deep-delay-ms="'
            . (int) ($viewModel['deep_delay_ms'] ?? 550)
            . '"'
                . "\n                " . 'data-loading-label="'
            . e((string) ($viewModel['loading_label'] ?? ''))
            . '"'
                . "\n                " . 'data-empty-label="'
            . e((string) ($viewModel['empty_label'] ?? ''))
            . '"'
                . "\n                " . 'data-error-label="'
            . e((string) ($viewModel['error_label'] ?? ''))
            . '"'
            . ($galleryId > 0 ? "\n                " . 'data-gallery-id="' . $galleryId . '"' : '')
            . "\n                " . 'aria-label="'
            . e($ariaLabel)
            . '"'
                . "\n                " . 'aria-busy="false">';
    echo "\n                " . '<div class="public-home-search-shell">';
    echo "\n                    " . '<div class="public-home-search-field ui-field">';
    echo
        "\n                        " . '<label class="visually-hidden ui-field__label" for="'
            . e($searchId)
            . '">'
            . e($ariaLabel)
            . '</label>';
    echo
        "\n                        " . '<span class="public-home-search-icon"'
        . ' aria-hidden="true">&#128269;</span>';
    echo
        "\n                        " . '<input id="'
            . e($searchId)
            . '" class="public-home-search-input ui-field__control" data-public-home-search-input type="search" autocomplete="off" spellcheck="false" placeholder="'
            . e($placeholder)
            . '">';
    echo "\n                    </div>";
    if ($galleryId > 0 && $contextId !== '') {
        echo
            "\n                    " . '<label class="public-home-search-context" for="'
                . e($contextId)
                . '"><input id="'
                . e($contextId)
                . '" class="ui-switch" type="checkbox" checked data-public-home-search-context> <span>'
                . e((string) ($viewModel['context_label'] ?? ''))
                . '</span></label>';
    }
    echo
        "\n                    " . '<button type="button"'
            . "\n                        " . 'class="public-home-search-clear ui-button ui-button--quiet ui-button--icon"'
            . "\n                        data-public-home-search-clear"
            . "\n                        " . 'aria-label="'
            . e((string) ($viewModel['clear_label'] ?? ''))
            . '" hidden><span aria-hidden="true">&times;</span></button>';
    echo "\n                </div>";
    echo
        "\n                " . '<div class="public-home-search-results ui-surface ui-surface--media ui-surface--elevated" data-public-home-search-results role="region"'
            . "\n                " . 'aria-label="'
            . e($ariaLabel)
            . '" hidden></div>';
    echo "\n            </section>";
}
