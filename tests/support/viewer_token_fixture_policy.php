<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/viewer_token_fixture_policy.php
 * Module Type: Test Policy
 * Purpose: Share the optional opaque-token entropy default across Viewer fixtures.
 * Responsibilities:
 *   - Define the common byte count used by isolated opaque-token generator doubles.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

/**
 * Optional opaque-token entropy default shared by Viewer test doubles.
 * Type: int.
 * Units: bytes.
 * Scope: optional default argument for four isolated Viewer token-generator fixtures.
 * Consumers: anti-automation context, Phase 4.1 registration, Phase 4.2 resend,
 *   and Phase 4.3 anti-automation fixture doubles.
 * Rationale: match the production generator's 32-byte default across the
 *   deterministic and random token doubles.
 */
const VIEWER_TOKEN_FIXTURE_DEFAULT_ENTROPY_BYTES = 32;
