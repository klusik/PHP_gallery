# Effective language and authored metadata

<a id="cause-and-request-contract"></a>

## Request language ownership

`translation_bootstrap_request()` resolves the request. Both UI `t()` and
authored content use `translation_active_language()` by default. Prepare
presentation through the authored-content overlay. Explicit language arguments
remain supported. Admin session preference precedes the
persisted Admin cookie, with the historical shared cookie as fallback. Public
requests use permitted query selection, public session override, public cookie,
then site-wide `public_language`; `lang=default` clears the visitor override.
The cacheable browser-i18n asset's `lang` is an asset key, not a preference
write.
Admin and public preferences remain separate. There is no persisted per-account
language column: personal language persistence is browser-local, not a users-row
setting. Logging in does not make public requests use the Admin language.

<a id="presentation-audit"></a>

## Presentation ownership

| Surface | Effective-language contract |
| --- | --- |
| Public home physical gallery titles/descriptions | Batch overlay after pagination. |
| Public gallery and physical subgallery titles/descriptions | Shared authored-content overlay. |
| Image titles/captions, Lightbox and lazy metadata | Shared overlay and explicit request-language forwarding. |
| Breadcrumbs | Localize ancestor and current-gallery labels. |
| Page titles, SEO description, Open Graph, JSON-LD | Resolve gallery/image fields and social-preview captions even when the configured cover is outside the selected photo page. |
| Favorite header navigation | Overlay after listing policy. |
| Admin gallery workspace and parent labels | Overlay after source tree ordering. Compact reads retain verified source-language metadata. |
| Gallery editor heading | Localize the displayed heading. Editable title and description retain canonical source text. |
| Image editor | Source fields and separately labeled translation fields remain canonical by design. |
| Picture Game | Resolve gallery heading, photo titles/captions and physical source-gallery labels after eligibility selection. |
| GPS maps / flight map gallery title | Overlay gallery/marker text and bind marker cache identity to language. |
| Smart Gallery definitions | No localized variant exists for their own authored title/description. Virtual IDs never enter physical translation lookups. Existing translated physical provenance and images remain supported. |
| Public search / progressive and deferred results | Existing active-language queries and batch overlays retained. |

## Intentional source-oriented contexts

Editor source fields, source-language selectors, translation drafts, sidecars,
migration/Trash persistence and exports preserve all canonical source data and
translation rows. Operational gallery pickers/title completion, duplicate-name
checks, filesystem ordering, filenames/paths, audit logs and full administrative
inventory reports use source identity. They do not offer a separate localized
variant to edit or overwrite. EXIF facts, tags, AI indexing metadata and flight
waypoint identifiers have no authored per-language storage.

Gallery fallback remains independent per field. A missing photo translation
falls back to source; a present photo translation retains its intentionally
blank
fields. Disabled authored-content capability renders source text while keeping
UI translation active. Reapplying an overlay or changing language restores the
preserved source instead of treating a previous translation as source.

## Regression evidence

`content_request_language_test.php` exercises UI/content agreement, public
query,
session and cookie precedence, persisted Admin and legacy cookies, independent
Admin/public scopes, source reset, missing/blank fallback, explicit overrides,
capability OFF, repeated overlays and colliding virtual/physical IDs.
`content_language_workflow_integration_test.php` verifies real rendered home,
nested galleries, Admin fragments/editors, SEO, out-of-page Open Graph/Twitter
preview captions, photo metadata, favorites and map cache language changes
against the owned disposable HTTP/MySQL fixture.
The central audit is the verification entrypoint.
