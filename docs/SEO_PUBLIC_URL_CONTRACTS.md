# Public SEO URL and markup contracts

This reference records the generated public URL shapes used by crawler-facing
pages and the corresponding query guard policy. Route access rules and
authorization remain owned by the route controllers and services.

## Route and query contracts

| Route | Query contract relevant to generated public URLs |
| --- | --- |
| `tag` | `slug` identifies the tag. When public pagination is enabled, `tag_gallery_page` is a canonical decimal integer from 1 through 1,000,000. Page 1 omits the query key. A later page keeps its effective page number in its canonical URL. Values above the result's last page are clamped for rendering and point canonically to the effective last page. When pagination is disabled, the full list uses the base canonical URL. Only one decoded occurrence is accepted, including percent-encoded spellings of the key. GET and HEAD use the same guard decision. |
| `gallery` | Gallery slug, gallery/photo page, access and presentation parameters listed in `seo_request_guard_allowed_parameters_for_page()`. `source_gallery_id` is not a physical-gallery query parameter. |
| `smart_gallery` | Its own allowlist includes `source_gallery_id` because the source filter changes the Smart Gallery result set. |
| `gallery_lightbox_data` | Its allowlist does not include `source_gallery_id`. |
| `smart_gallery_lightbox_data`, `smart_gallery_map_data` | These Smart Gallery subroutes accept `source_gallery_id` alongside their identifier and view context. |
| `gallery_map_data` | Its allowlist does not include `source_gallery_id`. |

The tag page bound is an input-shape and arithmetic bound. It does not grant
access to a tag or gallery. The public tag controller still resolves the tag,
filters to galleries that are publicly listable, and uses the existing access
policy when a gallery is opened. Rejected anonymous query shapes receive the
guard's not-found response and crawler exclusion headers; the guard does not
change protected-content decisions.

The `source_gallery_id` audit found generated `data-source-gallery-id`
attributes and client-side JSON state on gallery cards and lightbox views. It
did not find that value emitted as a query parameter for a physical `gallery`
route. The allowlist intentionally confines it to the Smart Gallery routes
whose controllers consume that filter. This is a source inventory, not proof
that no external client ever constructs such a URL.

## Encoding and escaping

- `url_for()` builds query-string routes with PHP `http_build_query()` and
  encodes clean tag and Smart Gallery path segments with `rawurlencode()`.
- `public_path_segment()` encodes each path component separately so stored
  slashes remain separators.
- Public pagination controls escape link URLs through the HTML `e()` helper.
  An ampersand therefore appears as `&amp;` in serialized HTML and the browser
  resolves it to `&` in the link's URL. This is normal HTML attribute escaping.
- Public canonical, Open Graph and Twitter URL metadata is emitted through
  escaped HTML attribute values. A later tag page's canonical URL includes its
  effective page number while page 1 and pagination-disabled tag listings use
  the base tag URL. Out-of-range values within the accepted input bound point
  to the last effective page.
- JSON-LD uses JSON encoding and replaces a literal `</` sequence with `<\/`
  before placing the payload in a script element. JSON placed in HTML
  attributes is HTML-escaped by its view. Sitemap URL, image title and caption
  text is escaped for XML through `e()`.

The reviewed public URL builders and templates do not intentionally emit
`quot`, `amp`, `amp;id`, or `amp;v` as query parameter names. An `amp;` spelling
can appear in serialized HTML as the entity encoding of an ordinary
ampersand; that does not make it a request parameter. The incident counters
contain only bounded reason codes and aggregate counts, not raw query keys or
values. Therefore the available log evidence cannot distinguish an external
crawler, a pasted malformed URL, or another producer when a malformed query is
requested. Keep unknown names rejected until a verified product URL producer
requires them.

## Expected-refusal telemetry

When rejection summaries are enabled in the crawler-safety setting, the guard
submits one fixed `seo.request_guard_rejected` event with one bounded reason:
`unexpected_parameter`, `invalid_tag_gallery_page`, or
`duplicate_tag_gallery_page`. The expected security traffic has `info`
severity. No visitor-supplied query name, query value, address, user agent or
full URL enters this event. The shared incident observer aggregates fixed
reason counters and publishes at most one receipt per policy scope per 24
hours. Its occurrence and reason counts are explicit lower bounds because
contended or unavailable checkpoints can coalesce observations.

The dashboard reports the observed lower bound and fixed reason counters.
Summaries appear in Admin Logs. Turning the setting off suppresses these
expected-refusal observations. The former per-request `app_settings` daily
counter is not a fallback telemetry path.

## Evidence and uncertainty

The implementation owners are `app/services/seo_request_guard.php`,
`app/controllers/public_tags.php`, `app/helpers_request.php`,
`app/views/seo.php`, and the public gallery and lightbox views. Focused query
contract coverage is in `tests/seo_request_guard_preview_test.php` and
`tests/tag_page_theme_model_test.php`. The anonymous Chromium regression in
`tests/seo_tag_pagination_browser.mjs`, launched by
`tests/gallery_workflow_browser_test.php`, follows a generated next link in the
real loopback fixture and checks the canonical URL, clamping,
pagination-disabled canonical behavior, and HEAD guard parity.

The route inventory describes current source behavior. It cannot establish
the historical source of malformed query requests because those request values
are intentionally excluded from telemetry.
