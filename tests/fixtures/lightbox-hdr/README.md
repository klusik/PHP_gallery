<!--
Project: PHP Gallery
Repository: https://github.com/klusik/PHP_gallery
File: tests/fixtures/lightbox-hdr/README.md
Module Type: Browser Fixture Asset Notes
Purpose: Record provenance and limits of the synthetic gain-map fixture pair.
Responsibilities:
  - Identify the exact test-only SDR, preview, and Ultra HDR JPEG assets.
  - State what their encoded samples establish and what browser tests cannot prove.
Author: Rudolf Klusal
License: MIT License (see LICENSE file in repository)
-->
# Synthetic lightbox HDR fixture

These are deterministic geometric color patches, not personal or third-party
photographs. The 480×320 SDR JPEG is the base image for the 480×320 Ultra HDR
JPEG; the 120×80 JPEG is its intentionally low-resolution preview.

| File | Bytes | Contents |
| --- | ---: | --- |
| `lightbox-hdr.jpg` | 10,676 | Ultra HDR JPEG with ISO 21496-1 and XMP gain-map metadata |
| `lightbox-sdr.jpg` | 7,248 | SDR base JPEG, sRGB/ICC |
| `lightbox-preview.jpg` | 3,172 | SDR preview derivative |

The HDR bytes were encoded with libultrahdr 2.0.2. The encoder probe reported
maximum boost 4.2635 and capacity 4.92611. Decoded half-float sample pixels at
(360,160) and (440,160) have linear red values 1.97754 and 3.92969, while the
corresponding SDR base samples both have value 246 in the 8-bit channel. The
test only verifies production source selection, readiness, transition geometry,
and cleanup using those bytes. Headless Chromium screenshots, image decode,
and `dynamic-range` media queries do not establish physical HDR output.

The regression server serves these assets directly from this fixture directory
over its isolated loopback HTTP server. They are not application media or
authorized gallery URLs.

The race browser test also builds a 4032×3024 SDR and Ultra HDR pair at run
time. Chromium renders the existing NASA lake photograph as a textured SDR
base and a quarter-resolution gain map. The fixture copies the synthetic
sample's XMP and ISO metadata and updates the MPF offsets and JPEG lengths.
Both encodings use the same primary JPEG. The generated pair exercises real
multi-MiB transfers and decoded memory without storing large binaries. Under
the constrained memory tier, the existing project screenshot exercises
decoded reuse while the full-size HDR fixture exercises HTTP warming and
foreground adoption.
