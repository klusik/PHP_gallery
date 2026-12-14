<?php

/**
 * Project: PHP Gallery
 * Module Type: Regression Test
 * Purpose: Protect Admin multilingual form and side-panel ownership.
 * Responsibilities:
 *   - Check localized editor fields and the existing in-place mutation path.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/admin_content_localization_test.php
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 */
/** Protect Admin multilingual form and side-panel ownership contracts. */

declare(strict_types=1);

require_once __DIR__ . '/support/php_source.php';

require_once __DIR__ . '/support/module_source.php';

$root = dirname(__DIR__);
$view = (string) file_get_contents($root
    . '/app/views/admin_gallery_forms.php');
// The edit page is split into part files; assert against the whole module.
$galleryPage = module_source($root
    . '/app/controllers/admin_galleries_edit_page.php');
$gallerySave = (string) file_get_contents($root
    . '/app/controllers/admin_galleries_edit_actions.php');
$imageEdit = (string) file_get_contents($root
    . '/app/controllers/admin_public_inline.php');
$imageEditView = (string) file_get_contents($root
    . '/app/views/admin_public_inline.php');
$creationController = (string) file_get_contents($root
    . '/app/controllers/admin_galleries_discovery.php');
$creationService = strstr(
    (string) file_get_contents($root . '/app/services/gallery_sidecars.php'),
    'function create_empty_gallery_owned',
);
$formModels = (string) file_get_contents($root
    . '/app/controllers/admin_gallery_form_models.php');
$sidePanel = (string) file_get_contents($root
    . '/public/assets/gallery-modules/admin-side-panel.js');
$openaiService = (string) file_get_contents($root
    . '/app/services/openai_text_assist.php');
$openaiBrowser = (string) file_get_contents($root
    . '/public/assets/gallery-modules/admin-openai-text-assist.js');

/**
 * Assert one Admin localization source or workflow contract.
 *
 * @param bool $condition Assertion result.
 * @param string $label Failure label.
 * @return void Returns normally when the localization assertion holds.
 */
function admin_content_assert(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

admin_content_assert(
    php_source_contains($view, 'function view_render_content_localization_fields'),
    'Reusable localization form renderer missing.',
);
admin_content_assert(
    php_source_contains($view, 'name="content_language"'),
    'Source-language selector missing.',
);
admin_content_assert(
    php_source_contains($view, 'translations['),
    'Nested translated fields missing.',
);
admin_content_assert(
    php_source_contains($view, '<details class="ui-disclosure admin-content-translations"')
        && php_source_contains($view, '<summary class="ui-disclosure__summary"')
        && php_source_contains($view, 'class="ui-disclosure__body admin-content-translation-list"'),
    'Optional translations are not hidden behind a disclosure control.',
);
admin_content_assert(
    php_source_contains(
        $galleryPage,
        "view_render_content_localization_fields('gallery'",
    ),
    'Gallery editor does not render localization controls.',
);
admin_content_assert(
    php_source_contains(
        $imageEditView,
        "view_render_content_localization_fields('image'",
    ),
    'Image editor does not render localization controls.',
);
admin_content_assert(
    php_source_contains($gallerySave, "content_save_localizations('gallery'"),
    'Gallery save does not persist localizations.',
);
admin_content_assert(
    php_source_contains($imageEdit, "content_save_localizations('image'"),
    'Image save does not persist localizations.',
);
admin_content_assert(
    str_contains($sidePanel, "body.set('ajax', '1')")
        && str_contains($sidePanel, 'new FormData(form)'),
    'Side-panel edit forms do not retain AJAX FormData submission.',
);
admin_content_assert(
    !php_source_contains($view, 'window.location'),
    'Localization renderer must not navigate the browser.',
);
admin_content_assert(
    php_source_contains($view, 'view_render_content_translation_suggestion_tool')
        && php_source_contains($view, 'translate_text'),
    'Optional translation suggestion controls missing.',
);
admin_content_assert(
    php_source_contains($openaiService, "'translate_text' =>")
        && php_source_contains($openaiService, "'de' =>")
        && php_source_contains($openaiService, "'sv' =>"),
    'OpenAI translation task does not cover all maintained languages.',
);
admin_content_assert(
    str_contains($openaiBrowser, "task === 'translate_text' ? sourceText"),
    'Translation suggestion does not send the source field.',
);
admin_content_assert(
    php_source_contains($view, 'data-openai-status')
        && !php_source_contains($view, 'content_save_localizations('),
    'Suggestion UI must remain draft-only.',
);

admin_content_assert(
    php_source_contains($formModels, "'default_source_language' => \$entityType")
        && php_source_contains($formModels, '? translation_public_language()'),
    'The default source language must come from configured public display language.',
);
admin_content_assert(
    php_source_contains(
        $view,
        "if (\$sourceLanguage === '' && \$entityType === 'gallery')",
    )
        && php_source_contains($view, "['default_source_language']"),
    'Only unspecified gallery source language may use the prepared public default.',
);

admin_content_assert(
    php_source_contains(
        $creationController,
        "'translations' => is_array(\$input['translations']",
    )
        && php_source_contains(
            $creationController,
            "\$formModel['localization']['translations'] = \$formModel['submitted']['translations'];",
        ),
    'Creation must preserve translated draft input and its validation retry.',
);
admin_content_assert(
    php_source_contains(
        $creationService,
        "content_save_localizations('gallery', (int) \$gallery['id'], \$contentLanguage, \$translations);",
    ),
    'Creation must persist all generated translation drafts through the shared localization owner.',
);
admin_content_assert(
    preg_match(
        "/schema_inspection_is_available\\s*\\(\\s*content_localization_schema_status\\s*\\(\\s*'gallery'\\s*,?\\s*\\)\\s*\\)/",
        $creationService,
        $schemaGuardMatch,
        PREG_OFFSET_CAPTURE,
    ) === 1
        && preg_match(
            '/if\s*\(\s*!\s*mkdir\s*\(/',
            $creationService,
            $directoryCreationMatch,
            PREG_OFFSET_CAPTURE,
        ) === 1
        && $schemaGuardMatch[0][1] < $directoryCreationMatch[0][1]
        && php_source_contains(
            $creationService,
            "\$contentLanguage !== '' || \$translations !== []",
        ),
    'Source or translated creation content requires verified schema before a directory is created.',
);

echo "Admin content localization checks passed.\n";
