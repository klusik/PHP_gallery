# Upload drawer selection and preview safety

## Scope and ownership

**Edit gallery → Upload media → Upload files** is the shared entry for photos,
PDF originals and music. A single picker/drop queue detects the media kind and
uses the existing protected image, PDF and audio owners. Media capabilities
still determine accepted formats. The Images, Music, PDF, Presentation, Artwork
and ZIP preferences are local sections of Upload media, not separate main tabs.
Former Images query/hash links continue opening the image manager.

The upload drawer shows its target, one file selector, the selected-file queue
and Upload. Format support, clipboard guidance and settings links live under a
plain `?`; click outside or press Escape to close help. Advanced contains PDF
conversion, iCloud and image preparation options. PDF conversion remains unchecked
by default. The sticky editor navigation includes a disk Save button associated
with the existing gallery-settings form. Uploads and photo ordering retain their
own immediate-save behavior.

The right-hand existing-gallery and create-with-upload drawers collect paste,
picker and drop inputs in one document-local queue. The native `images[]`
FileList is the submit authority. Stable occurrence IDs support intentional
duplicate screenshots, removal and ordering; a preview is never substituted for
its original. The standalone full-page picker keeps its established selection
behavior. Nothing is sent before the ordinary form submission.

`admin-upload-selection.js` filters clipboard image items and excludes text
editors. `admin-upload-queue.js` owns ordered File occurrences.
`admin-upload-preview.js` owns drawer DOM, focus and disposal.
`admin-upload-thumbnail.js` owns admission and decoding, not upload preparation.
`admin-side-panel.js`, `admin-browser-upload.js` and `browser-image-worker.js`
remain the existing submission/preparation pipeline; `admin-operation-keys.js`
retains exact retry authority and the mutation completion coordinator owns
public-context refresh.

## Preview budget

The [shared archive stream](ICLOUD_IMPORT.md#zip-and-existing-upload-ownership)
owns checked one-image pull, per-entry limits and exact pending ZIP/cursor
recovery for iCloud and manual ZIPs. Automatic sources stay outside the picker;
manual export feeds it and bearer URLs never persist or reach Gallery. Keep
mixed drawer order or standalone natural image order. ZIP previews share
archive admission; direct-file previews show the logical limit when the
fragmented transport is available.

| Resource | Bound | Effect outside the bound |
| --- | --- | --- |
| Encoded source admitted to miniature decoding | 24 MiB | Keep original selected with an icon |
| Raster header inspection | First 256 KiB | Unknown or metadata-heavy input uses an icon |
| Source dimensions | 8192 pixels per edge and 16 * 1024 * 1024 pixels total | No preview decode |
| Real concurrent decoder | One for the document, including cancelled work still inside a codec | Wait without starting another decode |
| Waiting decoder requests | Twelve | Safe icon fallback |
| Retained miniature edge | At most 256 pixels, preserving aspect ratio | Never upscale a smaller image |
| Renderer URLs plus pending requests | Twelve per current form | Lazy viewport admission |

Viewport admission observes the fixed-size visible placeholder, not the
initially hidden image. The scheduler assigns a miniature URL only after
admission; native image lazy loading is not layered on top of this lifecycle.

Only static PNG/JPEG/WebP headers are admitted for preview decoding. GIF,
animated PNG/WebP, HEIC/HEIF, DNG, AVIF, unknown types and malformed or
oversized headers may show format placeholders even when an upload path supports
the original. Missing bitmap/canvas support has the same fallback. Server upload
eligibility is separate. Encoded byte count alone is not used as a proxy for
decoded dimensions.

One admitted RGBA source surface accounts for at most 64 MiB; twelve
maximum-size miniature surfaces account for at most 3 MiB. Selected File
storage, compressed thumbnail bytes, temporary browser codec buffers and browser
internals are additional. These are deliberate allocation budgets, not a
measured process RSS limit. The registered Chromium fixture reports observed
URL/decode maxima and 100-item append duration; manual browser memory
measurements remain unclaimed.

## Security, compatibility and hosting boundaries

Clipboard text, HTML and remote URLs are not fetched or rendered. Filenames and
warning labels use textContent. Local previews are newly encoded PNG Blobs, with
no base64 DOM embedding, original-sized retained canvas or server write. No CSP
relaxation is required beyond the existing local image Blob support. Generation
tokens and abort signals prevent removed items or replaced drawers from
regaining resources.

JPEG orientation follows the browser bitmap decoder for the local miniature.
Original bytes and EXIF are unchanged by selection/preview; extraction,
stripping, derivative generation and metadata registration remain the
established worker/server responsibilities. The preview is not a privacy
scrubber for an original containing GPS/EXIF data.

The current picker exposes JPEG/PNG/GIF/WebP and optional server-capability
formats. Clipboard extraction accepts optional HEIC/HEIF/DNG only with the
existing explicit picker hint. Client warnings are advisory; MIME sniffing, path
validation, authentication, CSRF, target ownership, final collision-safe
filenames, ingestion and visibility remain server-owned. The browser original
staging directory is private. A gallery receives only the verified original.

Every occurrence with the same exact filename receives a repeated-name warning,
including intentional duplicate screenshots. The queue keeps all originals and
clears that warning when only one occurrence remains. Filenames do not serve as
upload identities. Empty files, reported server-size excess, unsupported formats
and unavailable previews likewise remain visible; one failed preview cannot
remove healthy sources. Disabling the native input directly or through its
fieldset prevents both paste and drop from appending files.

Shared-hosting limits remain in `app/services/browser_uploads/settings.php` and
the runtime limit registry. The form receives the effective
`upload_limit_bytes`; worker concurrency and maximum items per ZIP batch remain
administrator-bounded. The ZIP soft packing target is not the preview byte
ceiling, and the PHP request ceiling remains hard. ZIP entry/expansion/path
checks bound directory allocation, each extracted original and actual Deflate
output. Every selected archive is inspected before the first server write.
Existing bounded batch replay remains authoritative.
No actual WEDOS capacity or browser-process memory measurement is claimed here.

The displayed selection count and total byte size describe the local queue, not
one HTTP request: classic AJAX sends one image per request and prepared upload
applies its existing ZIP batch limits. No new total-selection limit is inferred
from PHP's multipart limits. A hosting-provided CSP must allow local `blob:`
image URLs for miniature display; a blocked miniature keeps its filename/icon
and original input rather than weakening that CSP or upload authorization.

## Failure and lifecycle

Remove and Clear affect only unsent local selection. Native reset also clears
its FileList and miniatures. Before a drawer close or context switch, the inline
warning offers Continue selecting or Discard selection; Escape cancels that
warning and restores focus. Server staging starts when the user submits.

Once an operation owns the input, queue mutations and reset are blocked until
its result is resolved. Lost replies or partial classic/prepared failure retain
the exact original File sequence and the existing operation/session identities.
Explicit retry reuses those identities and the prepared ZIP bytes rather than
blindly creating another upload. The operation guard takes precedence over local
discard. Only canonical acknowledgment clears the queue; public refresh remains
with the shared completion coordinator.

Removal, clear, reset, viewport eviction, canonical success, page hide and
external DOM detachment dispose of miniature URLs. A browser bfcache return may
rebuild previews from its retained page state, but an ordinary reload does not
preserve unsent Files. Uploads already acknowledged by the server are not undone
by losing the local page.

## Delivery boundary

Paste belongs to the local Admin drawer. It cannot authorize gallery-grid
paste, persistent unpublished batches or server draft writes.

Verify one Media management tab, preload beside media tools, legacy Images
deep links, a mixed image/PDF/music picker and collapsed PDF conversion.
Desktop and narrow disk Save submit the native gallery settings form. Upload
and ordering retain their existing owners, the URL and the open drawer.

On a disposable migrated Admin installation, verify prepared and classic
flows, existing/new gallery variants, actual target, original hashes, worker
progress and canonical completion without navigation. Try real OS screenshots
and copied raster data in Windows Chrome/Edge/Firefox and Linux
Chromium/Chrome/Firefox via Ctrl+V, and macOS Safari/Chrome/Firefox via Cmd+V.
Cover picker/drop plus repeated paste, distinct native or `clipboard-...` names,
local previews, per-form focus, replaced fragments, text editor exclusion and
explicit discard. Add 1/10/100+ queued items and review narrow width, keyboard,
URL release, warnings and exact retry order. Paste during transfer never alters
admitted bytes. Retain chooser/POST without JavaScript and use mobile picker
or share sheet when clipboard data is unavailable. Record unsupported cases
as unavailable and keep OS clipboard, actual bfcache and process memory
separate from headless event evidence.
The registered browser fixture holds the second classic chunk after commit
and exercises actual Worker/ZIP with repeat paste/reorder. Retrying preserves
the exact ZIP/session/batch key without duplicating fixture outcomes.

## Large original transport

The shared browser upload form automatically fragments an individual supported
original when its request cannot fit the effective safe payload budget. The
budget comes from the server's PHP upload/request capability with reserved space
for multipart metadata. Fragment size also follows the configured ZIP target
and a 16 MiB ceiling. Prepared image packages retain their original and
variants as one unit. The 24 MiB default ZIP target is soft: put a single
oversized package in its own ZIP if it fits the effective PHP upload limit.
Split multi-image batches at the configured target and item cap.
The browser sends bounded slices and reports acknowledged original bytes.
The server verifies the assembled original before registration. PDF validation
samples up to four KiB at each end for its MIME signature and EOF marker and
streams the complete file through SHA-256.

General gallery PDFs and staged image originals are limited to 64 MiB each.
Music retains its existing 64 MiB policy and gallery quota. SimBrief OFP and
WinApp/API PDF paths retain their separate 25 MiB policy. These are logical
source limits, independent of any single HTTP request limit. Oversized transport
uses private, actor- and gallery-bound staging with at most 4096 fragments, a
24-hour receiving idle lifetime and seven-day completed receipts. Fragment and
assembled SHA-256 checks and the durable media identity prevent conflicting
replays or duplicate registration. Admission and the Maintenance Center cache
task reclaim expired records in bounded passes. A pending transfer can resume in
the same tab after the browser verifies a reselected file's SHA-256 digest.

Use the registered large-file service and Chromium fixtures for mixed queues,
exact logical limits and one-byte-over, fragment retry, missing/conflicting
replay, lost final reply, changed authority, cancel/expiry and concurrent
finalization. Verify every request fits its safe payload, each final PDF
registers once, original hashes survive and no staging fragment is public.
Qualify cross-reload recovery only if implemented and separately exercised.
