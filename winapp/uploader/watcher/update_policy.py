# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/watcher/update_policy.py
# Module Type: Windows Update Policy
# Purpose: Own bounded Watcher update handoff and continuation timing.
# Responsibilities:
#   - Bound checkpoint, readiness, retry and safe diagnostic operations.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Own update continuation limits shared by the desktop and Watcher UI."""

# Purpose: Wait for capture writers before an update handoff or Watcher reset.
# Type: float. Units: seconds. Scope: one in-app update checkpoint.
# Consumers: DesktopCapture._join_capture_writers and DesktopCapture.reset_watcher.
# Rationale: 120 seconds covers ordinary uploads. An unresolved transfer
# keeps ownership and postpones the handoff or reset.
UPDATE_CHECKPOINT_TIMEOUT_SECONDS = 120.0

# Purpose: Space repeat reads of the same durable Finish intent after local I/O fails.
# Type: float. Units: seconds. Scope: Qt startup Finish inspection.
# Consumers: QtCapture and qt_application startup recovery.
# Rationale: Two seconds avoids retrying on every Qt timer tick.
FINISH_INSPECTION_RETRY_SECONDS = 2.0
# Purpose: Bound unattended inspection of one startup Finish binding.
# Type: float. Units: seconds. Scope: One verified saved Watcher destination.
# Consumers: QtCapture.resume_pending_finish.
# Rationale: One minute matches the supported automatic continuation window.
FINISH_INSPECTION_WINDOW_SECONDS = 60.0
