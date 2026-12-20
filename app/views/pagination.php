<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/pagination.php
 * Module Type: View Module
 *
 * Purpose:
 *   Renders accessible public pagination controls from prepared pagination data.
 *
 * Responsibilities:
 *   - Render previous, numbered, gap, next, and status controls
 *   - Keep pagination HTML outside service orchestration
 *   - Consume only controller/service-prepared URLs and page metadata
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
 *   - This view performs no request or persistence lookup.
 *
 * Last Updated:
 *   2026-09-14
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Services\t;

/**
 * Render accessible public pagination controls for one listing.
 *
 * @param array{pagination_needed:bool,current_page:int,total_pages:int,previous_url:string,next_url:string,page_urls:list<array{page:int,url:string,current:bool}>} $pagination Prepared page window and its navigation URLs.
 * @param string $label Optional translated navigation label.
 * @return void Emits the navigation when pagination is needed.
 */
function view_render_pagination_controls(
    array $pagination,
    string $label = '',
): void {
    if (empty($pagination['pagination_needed'])) {
        return;
    }

    $navLabel = $label !== '' ? $label : t('pagination.label', 'Pagination');
    echo "\n\n                    <!-- Pagination: page "
        . (int) $pagination['current_page'] . ' of ' . (int) $pagination['total_pages']
        . " -->\n"
        . '                    <nav class="pagination ui-navigation ui-navigation--pagination" aria-label="' . e($navLabel) . '">';
    if ((string) $pagination['previous_url'] !== '') {
        echo
            "\n                        " . '<a class="pagination-link ui-navigation__link" href="'
                . e((string) $pagination['previous_url'])
                . '">'
                . e(t('pagination.previous', 'Previous'))
                . '</a>';
    } else {
        echo
            "\n                        " . '<span class="pagination-link is-disabled ui-navigation__position" aria-disabled="true">'
                . e(t('pagination.previous', 'Previous'))
                . '</span>';
    }

    // $previousPage stores the last rendered page number so gaps can be shown.
    $previousPage = 0;
    foreach ((array) $pagination['page_urls'] as $pageLink) {
        // $pageNumber stores the visible page number for this link.
        $pageNumber = (int) $pageLink['page'];
        if ($previousPage > 0 && $pageNumber > ($previousPage + 1)) {
            echo "\n                        " . '<span class="pagination-gap" aria-hidden="true">...</span>';
        }
        if (!empty($pageLink['current'])) {
            echo
                "\n                        " . '<span class="pagination-link is-current ui-navigation__position" aria-current="page">'
                    . $pageNumber
                    . '</span>';
        } else {
            echo
                "\n                        " . '<a class="pagination-link ui-navigation__link" href="'
                    . e((string) $pageLink['url'])
                    . '">'
                    . $pageNumber
                    . '</a>';
        }
        $previousPage = $pageNumber;
    }

    if ((string) $pagination['next_url'] !== '') {
        echo
            "\n                        " . '<a class="pagination-link ui-navigation__link" href="'
                . e((string) $pagination['next_url'])
                . '">'
                . e(t('pagination.next', 'Next'))
                . '</a>';
    } else {
        echo
            "\n                        " . '<span class="pagination-link is-disabled ui-navigation__position" aria-disabled="true">'
                . e(t('pagination.next', 'Next'))
                . '</span>';
    }
    echo
        "\n                        " . '<span class="pagination-status ui-chip-badge" data-ui-state="neutral">'
            . e(t('pagination.status', 'Page {current} of {total}', [
                'current' => (string) $pagination['current_page'],
                'total' => (string) $pagination['total_pages'],
            ]))
            . '</span>';
    echo "\n                    </nav>";
}
