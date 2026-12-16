<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/gallery_description_layout.php
 * Module Type: Service
 *
 * Purpose:
 *   Resolves public gallery-card description layout settings and safe description rendering.
 *
 * Responsibilities:
 *   - Keep the global Theme default separate from optional per-gallery overrides
 *   - Normalize layout values before they reach templates or CSS classes
 *   - Render a small, safe Markdown subset for public gallery descriptions
 *   - Produce compact public-card excerpts while keeping full descriptions available on gallery pages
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
 *   2026-05-11
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\e;

require_once __DIR__ . '/gallery_description_layout_compatibility.php';

/**
 * Return the public gallery-card description layouts supported by the renderer.
 *
 * @return list<'vertical'|'horizontal'> The two public gallery-card layout identifiers accepted by the renderer.
 */
function gallery_description_layout_options(): array
{
    return ['vertical', 'horizontal'];
}

/**
 * Normalize a submitted or stored description-layout value.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Stored/form value cast and lowercased for comparison with supported layouts; unsupported cast text uses the fallback.
 * @param string $fallback Fallback value.
 * @return string Normalized layout, either 'vertical' or 'horizontal'; invalid input uses the supported fallback or 'vertical'.
 */
function gallery_description_layout_normalize(
    mixed $value,
    string $fallback = 'vertical',
): string {
    // $layout stores the lowercase database or form value before validation.
    $layout = strtolower(trim((string) $value));
    if (in_array($layout, gallery_description_layout_options(), true)) {
        return $layout;
    }
    return in_array($fallback, gallery_description_layout_options(), true)
        ? $fallback
        : 'vertical';
}

/**
 * Return true when per-gallery description-layout overrides can be stored.
 *
 * @return bool True when the condition matches.
 */
function gallery_description_layout_schema_ready(): bool
{
    return db_column_exists('galleries', 'description_layout');
}

/**
 * Return the global Theme fallback used by gallery cards without an override.
 *
 * @return string Text result for the caller.
 */
function theme_gallery_description_layout(): string
{
    return gallery_description_layout_normalize(
        app_setting('theme_gallery_description_layout', 'vertical'),
        'vertical',
    );
}

/**
 * Return the gallery-card layout dedicated to public tag landing pages.
 *
 * The global Theme layout is the compatibility fallback for installations that
 * have not saved the new Gallery tags controls yet.
 *
 * @return string Normalized gallery-card layout identifier.
 */
function tag_page_gallery_description_layout(): string
{
    $fallback = theme_gallery_description_layout();
    return gallery_description_layout_normalize(
        app_setting('tag_page_gallery_description_layout', $fallback),
        $fallback,
    );
}

/**
 * Normalize a per-gallery override for database storage.
 *
 * A null return value means the gallery inherits the global Theme setting.
 *
 * @param scalar|array<array-key,mixed>|Stringable|resource|null $value Submitted or stored override; cast text is normalized before checking supported values.
 * @return ?string A supported layout identifier, or null when the override is empty, inherited, or invalid.
 */
function gallery_description_layout_storage_value(mixed $value): ?string
{
    // $layout stores the raw form value used by the Admin editor.
    $layout = strtolower(trim((string) $value));
    if ($layout === '' || $layout === 'inherit') {
        return null;
    }
    return in_array($layout, gallery_description_layout_options(), true)
        ? $layout
        : null;
}

/**
 * Return the description layout that should be used for one gallery card.
 *
 * @param array{description_layout?:string|null} $gallery Gallery row with its optional stored layout override.
 * @return 'vertical'|'horizontal' Stored override when available, otherwise the Theme layout.
 */
function gallery_effective_description_layout(array $gallery): string
{
    if (gallery_description_layout_schema_ready()) {
        // $storedLayout stores the optional per-gallery override.
        $storedLayout = gallery_description_layout_storage_value(
            $gallery['description_layout'] ?? null,
        );
        if ($storedLayout !== null) {
            return $storedLayout;
        }
    }
    return theme_gallery_description_layout();
}

/**
 * Return a translated label for one layout value.
 *
 * @param string $layout Layout value.
 * @return string Text result for the caller.
 */
function gallery_description_layout_label(string $layout): string
{
    return match (gallery_description_layout_normalize($layout)) {
        'horizontal' => t(
            'gallery.description_layout.horizontal',
            'Horizontal system',
        ),
        default => t('gallery.description_layout.vertical', 'Vertical system'),
    };
}

/**
 * Return a readable summary of the current source for Admin forms.
 *
 * @param array{description_layout?:string|null} $gallery Gallery row with its optional stored layout override.
 * @return string Translated label identifying the gallery override or Theme default.
 */
function gallery_description_layout_source_label(array $gallery): string
{
    if (
        gallery_description_layout_schema_ready()
        && gallery_description_layout_storage_value(
            $gallery['description_layout'] ?? null,
        ) !== null
    ) {
        return t(
            'admin.gallery_editor.description_layout_source_gallery',
            'gallery override',
        );
    }
    return t(
        'admin.gallery_editor.description_layout_source_theme',
        'Theme default',
    );
}

/**
 * Trim a UTF-8 string without requiring mbstring on shared hosting.
 *
 * @param string $text Text value.
 * @param int $limit Maximum number of items.
 * @return string Text result for the caller.
 */
function gallery_description_utf8_excerpt(string $text, int $limit): string
{
    if ($limit <= 0) {
        return '';
    }
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }
        return (string) mb_substr($text, 0, $limit, 'UTF-8');
    }
    if (strlen($text) <= $limit) {
        return $text;
    }
    return substr($text, 0, $limit);
}

/**
 * Set the public card excerpt's default Markdown character budget.
 * @var int
 * Units: characters. Scope: public gallery-card description excerpt.
 * Consumers: gallery_description_markdown_excerpt() default argument.
 * Rationale: preserve the established 360-character preview length.
 */
const GALLERY_DESCRIPTION_CARD_EXCERPT_LIMIT = 360;

/**
 * Produce the shortened Markdown text used by public gallery cards.
 *
 * @param string $markdown Markdown text to shorten.
 * @param int $limit Maximum number of characters retained before the continuation marker.
 * @return string The normalized Markdown unchanged when within the limit, otherwise a shortened excerpt with a continuation marker.
 */
function gallery_description_markdown_excerpt(
    string $markdown,
    int $limit = GALLERY_DESCRIPTION_CARD_EXCERPT_LIMIT,
): string {
    // $normalized stores the description with predictable line endings so user-entered newlines survive in cards.
    $normalized = trim(str_replace(["\r\n", "\r"], "\n", $markdown));
    if ($normalized === '') {
        return '';
    }
    if (
        function_exists('mb_strlen')
        && mb_strlen($normalized, 'UTF-8') <= $limit
    ) {
        return $normalized;
    }
    if (!function_exists('mb_strlen') && strlen($normalized) <= $limit) {
        return $normalized;
    }
    // $excerpt stores a safe-length text preview before a visible continuation marker is appended.
    $excerpt = gallery_description_utf8_excerpt($normalized, max(
        1,
        $limit - 6,
    ));
    $excerpt = preg_replace('/[ \t]+\S*$/u', '', $excerpt) ?: $excerpt;
    return rtrim($excerpt, " \t\n\r\0\x0B.,;:") . ' (...)';
}

/**
 * Render a safe public-description subset of Markdown.
 *
 * Supported inline syntax: **bold**, __bold__, *italic*, _italic_, `code`, and http or https links.
 *
 * @param string $markdown Markdown value.
 * @return string Text result for the caller.
 */
function gallery_description_markdown_html(string $markdown): string
{
    // $normalized stores line endings in one form before paragraph handling.
    $normalized = trim(str_replace(["\r\n", "\r"], "\n", $markdown));
    if ($normalized === '') {
        return '';
    }
    // $paragraphs stores prose separated by blank lines. Each paragraph is escaped before inline formatting is restored.
    $paragraphs = preg_split('/\n{2,}/u', $normalized) ?: [$normalized];
    // $html stores escaped and lightly formatted paragraph fragments.
    $html = [];
    foreach ($paragraphs as $paragraph) {
        $paragraph = trim((string) $paragraph);
        if ($paragraph === '') {
            continue;
        }
        $escaped = e($paragraph);
        $escaped =
            preg_replace('/`([^`\n]+)`/u', '<code>$1</code>', $escaped)
            ?? $escaped;
        $escaped =
            preg_replace(
                '/\*\*([^*\n]+)\*\*/u',
                '<strong>$1</strong>',
                $escaped,
            ) ?? $escaped;
        $escaped =
            preg_replace('/__([^_\n]+)__/u', '<strong>$1</strong>', $escaped)
            ?? $escaped;
        $escaped =
            preg_replace(
                '/(?<!\*)\*([^*\n]+)\*(?!\*)/u',
                '<em>$1</em>',
                $escaped,
            ) ?? $escaped;
        $escaped =
            preg_replace('/(?<!_)_([^_\n]+)_(?!_)/u', '<em>$1</em>', $escaped)
            ?? $escaped;
        $escaped =
            preg_replace_callback(
                '/\[([^\]\n]{1,160})\]\((https?:\/\/[^\s<>")]+)\)/iu',
                static function (array $matches): string {
                    // $href stores the decoded URL so it can be escaped specifically for the href attribute.
                    $href = html_entity_decode(
                        (string) $matches[2],
                        ENT_QUOTES | ENT_HTML5,
                        'UTF-8',
                    );
                    return (
                        '<a href="'
                            . e($href)
                            . '" rel="noopener noreferrer" target="_blank">'
                            . $matches[1]
                            . '</a>'
                    );
                },
                $escaped,
            ) ?? $escaped;
        $html[] = '<p>' . str_replace("\n", '<br>', $escaped) . '</p>';
    }
    return implode('', $html);
}

/**
 * Project supported rich description markup into safe, readable plain text.
 *
 * Link labels survive Markdown/BBCode projection. HTML remains text-only;
 * consumers still escape the returned value for their presentation context.
 *
 * @param string $markdown Authored description containing optional rich markup.
 * @return string Plain description text with paragraph and inline boundaries.
 */
function gallery_description_plain_text(string $markdown): string
{
    $text = preg_replace('/<\/?(?:p|div|br|li|h[1-6])\b[^>]*>/iu', ' ', $markdown)
        ?? $markdown;
    // Decode authored entities once, after removing raw HTML. Encoded literal
    // markup stays text and is escaped again by the existing renderer below.
    $text = html_entity_decode(
        strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8',
    );
    $text = preg_replace('/\[(url|link)=[^\]\r\n]+\]([^\[]*)\[\/\1\]/iu', '$2', $text)
        ?? $text;
    $text = preg_replace('/\[(url|link)\]([^\[]*)\[\/\1\]/iu', '$2', $text)
        ?? $text;
    // Keep a link's label when its destination contains balanced parentheses.
    $text = preg_replace('/!?\[([^\]\n]+)\](\((?:[^()\n]++|(?2))*\))/u', '$1', $text)
        ?? $text;
    $tokens = [];
    // Protect code and literal URLs before emphasis processing. The control
    // delimiter is removed from authored input so it cannot impersonate a token.
    $text = str_replace("\x1F", '', $text);
    $text = preg_replace_callback(
        '/`([^`\n]+)`|https?:\/\/[^\s<>]+/u',
        static function (array $matches) use (&$tokens): string {
            $token = "\x1F" . count($tokens) . "\x1F";
            $tokens[$token] = (string) (
                ($matches[1] ?? '') !== '' ? $matches[1] : $matches[0]
            );
            return $token;
        },
        $text,
    ) ?? $text;
    // Reuse the description owner's supported emphasis/code syntax. Separators
    // replace generated block tags before entity decoding, keeping literals safe.
    $html = gallery_description_markdown_html($text);
    $html = str_replace(['</p>', '<br>'], ' ', $html);
    $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(strtr($plain, $tokens));
}

/**
 * Project an authored description into one natural line for crawler metadata.
 *
 * @param string $description Gallery or photo description with optional markup.
 * @return string Plain Unicode text, or an empty string when no text remains.
 */
function gallery_description_metadata_text(string $description): string
{
    $text = gallery_description_plain_text($description);
    return trim(preg_replace('/[\p{Z}\s]+/u', ' ', $text) ?? $text);
}
