# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_overlay_guide.py
# Module Type: Qt overlay setup and synthetic test guide
# Purpose: Help users configure the actual OBS Browser Source from WinApp.
# Responsibilities: Select the OBS profile and canvas, verify live and test
#   output, and expose advanced listener settings.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from PySide6.QtCore import QSize, QSignalBlocker, Qt, QTimer, QUrl, Signal
from PySide6.QtGui import QDesktopServices, QHideEvent, QShowEvent
from PySide6.QtWidgets import (
    QApplication, QComboBox, QDialog, QFormLayout, QFrame, QHBoxLayout, QLabel,
    QLineEdit, QScrollArea, QSizePolicy, QSpinBox, QStyle, QTabWidget, QVBoxLayout, QWidget,
)

from .localization import gettext, gettext_noop
from .overlay.profile_schema import MAX_TCP_PORT
from .overlay.profiles import CanvasChange
from .overlay.runtime import OverlayRuntime, SourceAvailability
from .overlay.scenarios import TEST_FLIGHT
from .qt_overlay_panels import CanvasSizeDialog, fit_overlay_dialog
from .qt_read_lane import QtReadLane
from .qt_theme import ActionButton, RaisedSurface, ToggleSwitch

OBS_DOCUMENTATION = "https://obsproject.com/kb/browser-source"
OBS_SOURCE = "/overlay"
TEST_SOURCE = "/test"
SETUP_ERRORS = (KeyError, OSError, RuntimeError, ValueError)

# Type: QSize. Units: device-independent pixels. Scope: OBS setup.
# Consumers: QtOverlayGuide. Rationale: fit the basic setup on one small dialog.
GUIDE_SIZE = QSize(610, 415)
# Type: int. Units: milliseconds. Scope: open OBS setup.
# Consumers: QtOverlayGuide. Rationale: update flight status without HTTP polling.
FLIGHT_STATUS_INTERVAL = 1000

SOURCE_ERRORS = {
    "composition": gettext_noop("The selected source is unavailable."),
    "renderer": gettext_noop("Overlay renderer files could not be loaded."),
    "state": gettext_noop("The source could not load its layout."),
    "context": gettext_noop("The source returned a different layout."),
    "listener": gettext_noop("The local Overlay server is unavailable."),
}

FLIGHT_STATUS_LABELS = {
    "waiting_for_msfs": gettext_noop("Waiting for Microsoft Flight Simulator"),
    "waiting_for_simconnect": gettext_noop("Waiting for SimConnect"),
    "dll_unavailable": gettext_noop("SimConnect is unavailable"),
    "unsupported": gettext_noop("Live flight telemetry requires Windows"),
    "paused": gettext_noop("Simulator paused"),
    "stale": gettext_noop("Flight data is stale"),
    "unavailable": gettext_noop("SimConnect is unavailable"),
    "sample_failed": gettext_noop("Flight data is unavailable"),
}


class QtOverlayGuide(QDialog):
    """Offer one verified Browser Source with an optional port setting."""

    library_changed = Signal()
    test_changed = Signal()
    simbrief_requested = Signal()
    simbrief_clear_requested = Signal()

    def __init__(
        self, runtime: OverlayRuntime, parent: QWidget | None = None,
    ) -> None:
        """Build the setup dialog using the existing native WinApp controls.

        Args:
            runtime (OverlayRuntime): Overlay owner for the exact desktop profile.
            parent (QWidget | None): The owning main window.
        Returns:
            None: Opens no browser and leaves output consent unchanged.
        """
        super().__init__(parent)
        self.runtime = runtime
        self.setWindowTitle(gettext("OBS setup"))
        self._resize: CanvasChange | None = None
        self._checks: dict[str, SourceAvailability] = {}
        self._action: tuple[str, bool] | None = None
        self._opened = False
        self._summary = False
        self._configuring = False
        self._wanted_enabled = bool(runtime.settings()["enabled"])
        self._origin = runtime.base_url
        self._profiles: list[tuple[str, str]] = []
        self._probe = QtReadLane[dict[str, SourceAvailability]](
            self._receive_checks, self._probe_finished, self,
        )
        self._output = QtReadLane[bool](lambda _value: None, self._output_finished, self)
        self._flight_status = QTimer(self)
        self._flight_status.setInterval(FLIGHT_STATUS_INTERVAL)
        self._flight_status.timeout.connect(self._paint_status)

        outer = QVBoxLayout(self)
        self.tabs = QTabWidget()
        outer.addWidget(self.tabs, 1)
        self._build_setup(self._add_page(gettext("Setup")))
        self._build_advanced(self._add_page(gettext("Advanced")))
        for index in range(self.tabs.count()):
            scroll = self.tabs.widget(index)
            scrollbar = scroll.style().pixelMetric(QStyle.PixelMetric.PM_ScrollBarExtent)
            scroll.setMinimumWidth(scroll.widget().minimumSizeHint().width() + scrollbar)

        footer = QHBoxLayout()
        self.notice = QLabel()
        self.notice.setWordWrap(True)
        self.notice.setObjectName("status")
        footer.addWidget(self.notice, 1)
        close = ActionButton(gettext("Close"), self.close)
        close.setObjectName("overlayGuideClose")
        footer.addWidget(close, alignment=Qt.AlignmentFlag.AlignBottom)
        outer.addLayout(footer)
        self.refresh()

    def _add_page(self, title: str) -> QVBoxLayout:
        """Create a tab whose content scrolls independently of the footer.

        Args:
            title (str): Localized tab caption.
        Returns:
            QVBoxLayout: Layout for the scrollable page content.
        """
        scroll = QScrollArea()
        scroll.setWidgetResizable(True)
        scroll.setHorizontalScrollBarPolicy(Qt.ScrollBarPolicy.ScrollBarAlwaysOff)
        scroll.setFrameShape(QFrame.Shape.NoFrame)
        content = QWidget()
        page = QVBoxLayout(content)
        scroll.setWidget(content)
        self.tabs.addTab(scroll, title)
        return page

    def _build_setup(self, page: QVBoxLayout) -> None:
        """Put profile, size, consent and one URL in a compact workspace.

        Args:
            page (QVBoxLayout): Primary setup tab.
        Returns:
            None: Adds the source fields and their in-place actions.
        """
        card = RaisedSurface(page.parentWidget(), "overlayGuideOutput")
        body = QVBoxLayout(card)
        form = QFormLayout()
        form.setRowWrapPolicy(QFormLayout.RowWrapPolicy.WrapLongRows)
        body.addLayout(form)

        self.profile = QComboBox()
        self.profile.setAccessibleName(gettext("OBS profile"))
        self.profile.setSizeAdjustPolicy(QComboBox.SizeAdjustPolicy.AdjustToMinimumContentsLengthWithIcon)
        self.profile.setSizePolicy(QSizePolicy.Policy.Expanding, QSizePolicy.Policy.Fixed)
        self.profile.activated.connect(self._select_profile)
        form.addRow(gettext("OBS profile"), self.profile)

        size_row = QHBoxLayout()
        self.dimensions = QLabel()
        self.dimensions.setTextInteractionFlags(
            Qt.TextInteractionFlag.TextSelectableByMouse | Qt.TextInteractionFlag.TextSelectableByKeyboard,
        )
        size_row.addWidget(self.dimensions)
        self.change_size = ActionButton(gettext("Change size…"), self._change_size, icon="fit")
        size_row.addWidget(self.change_size)
        self.undo_size = ActionButton(gettext("Undo"), self._undo_size, icon="back")
        size_row.addWidget(self.undo_size)
        size_row.addStretch(1)
        form.addRow(gettext("Canvas size"), size_row)

        self.enabled = ToggleSwitch(gettext("Enable Overlay"))
        self.enabled.toggled.connect(self._toggle_output)
        form.addRow(self.enabled)
        self.address = QLineEdit()
        self.address.setReadOnly(True)
        self.address.setAccessibleName(gettext("Overlay URL"))
        self.copy = ActionButton(gettext("Copy URL"), self._copy, primary=True)
        self.copy.setObjectName("overlayGuideCopy")
        url_row = QHBoxLayout()
        url_row.addWidget(self.address, 1)
        url_row.addWidget(self.copy)
        form.addRow(gettext("URL"), url_row)

        status_row = QHBoxLayout()
        self.status = QLabel()
        self.status.setObjectName("status")
        self.status.setWordWrap(True)
        status_row.addWidget(self.status, 1)
        self.retry = ActionButton(gettext("Try again"), self._retry)
        status_row.addWidget(self.retry)
        body.addLayout(status_row)
        actions = QHBoxLayout()
        self.open_button = ActionButton(gettext("Preview"), self._open_source, icon="external")
        actions.addWidget(self.open_button)
        self.test_button = ActionButton(gettext("Test flight"), self._toggle_test)
        actions.addWidget(self.test_button)
        actions.addStretch(1)
        body.addLayout(actions)
        plans = QHBoxLayout()
        plans.addWidget(ActionButton(gettext("Load SimBrief plan…"), self.simbrief_requested.emit))
        plans.addWidget(ActionButton(gettext("Clear SimBrief plan"), self.simbrief_clear_requested.emit))
        plans.addStretch(1)
        body.addLayout(plans)
        page.addWidget(card)

        instructions = QLabel(gettext(
            "In OBS, add a Browser Source, paste the URL and enter the width and height above. "
            "Place the source above the simulator capture.",
        ))
        instructions.setWordWrap(True)
        page.addWidget(instructions)
        page.addStretch(1)

    def _build_advanced(self, page: QVBoxLayout) -> None:
        """Keep port recovery and flight statistics accessible.

        Args:
            page (QVBoxLayout): Advanced setup page.
        Returns:
            None: Adds secondary settings and the published statistics action.
        """
        form = QFormLayout()
        form.setRowWrapPolicy(QFormLayout.RowWrapPolicy.WrapLongRows)
        page.addLayout(form)
        self.port = QSpinBox()
        self.port.setObjectName("overlayPort")
        self.port.setRange(1, MAX_TCP_PORT)
        self.port.setValue(int(self.runtime.settings()["port"]))
        port_row = QHBoxLayout()
        port_row.addWidget(self.port)
        self.save_port = ActionButton(gettext("Save port"), self._change_port)
        port_row.addWidget(self.save_port)
        port_row.addStretch(1)
        form.addRow(gettext("Local port"), port_row)

        self.summary = ActionButton(gettext("Show flight statistics"), self._toggle_summary)
        advanced_actions = QHBoxLayout()
        advanced_actions.addWidget(self.summary)
        advanced_actions.addWidget(ActionButton(
            gettext("OBS Browser Source help"), self._open_help, icon="external",
        ))
        advanced_actions.addStretch(1)
        page.addLayout(advanced_actions)
        page.addStretch(1)

    def showEvent(self, event: QShowEvent) -> None:
        """Fit the dialog to its screen and observe flight-data availability.

        Args:
            event (QShowEvent): Native window visibility event.
        Returns:
            None: Preserves a valid user size across repeated opens.
        """
        super().showEvent(event)
        fit_overlay_dialog(self, None if self._opened else GUIDE_SIZE)
        self._opened = True
        self._flight_status.start()
        self._verify()

    def hideEvent(self, event: QHideEvent) -> None:
        """Suspend presentation updates for a hidden dialog.

        Args:
            event (QHideEvent): Native window hide event.
        Returns:
            None: Withdraws pending browser actions and keeps accepted settings.
        """
        self._flight_status.stop()
        self._action = None
        super().hideEvent(event)

    def refresh(self) -> None:
        """Reconcile the open setup with selection, publication and test changes.

        Returns:
            None: Displays current dimensions and rechecks the stable route.
        """
        if self._configuring:
            return
        self._action = None
        self._checks.clear()
        settings = self.runtime.settings()
        selected = self.runtime.store.selected_profile_id
        profiles = [(item["name"], item["id"]) for item in self.runtime.store.list_profiles()]
        with QSignalBlocker(self.profile), QSignalBlocker(self.enabled):
            if profiles != self._profiles:
                self._profiles = profiles
                self.profile.clear()
                for name, identity in profiles:
                    self.profile.addItem(name, identity)
            self.profile.setCurrentIndex(self.profile.findData(selected))
            self.enabled.setChecked(bool(settings["enabled"]))
        profile = self.runtime.store.published()
        self.change_size.setEnabled(profile is not None)
        self.dimensions.setText(f"{profile['width']} × {profile['height']}" if profile else "—")
        self.undo_size.setVisible(self._resize is not None and self._resize.after["id"] == selected)
        self._origin = self.runtime.base_url
        self.address.setText(f"{self._origin}{OBS_SOURCE}")
        self.address.setCursorPosition(0)
        self._verify()

    def _verify(self) -> None:
        """Check the stable OBS route and a requested test preview.

        Returns:
            None: Schedules a bounded HTTP check off the UI event loop.
        """
        self._paint_status()
        if self._configuring:
            return
        paths = {OBS_SOURCE}
        if self._action is not None:
            paths.add(self._action[0])
        self._probe.submit(lambda stop, publish: publish({
            path: self.runtime.check_source(path) for path in paths if not stop.is_set()
        }))

    def _receive_checks(self, result: dict[str, SourceAvailability]) -> None:
        """Update readiness and perform an action only after its route verifies.

        Args:
            result (dict[str, SourceAvailability]): Outcomes for requested OBS routes.
        Returns:
            None: Updates the UI and copies or previews the matching verified URL.
        """
        self._checks = result
        self._paint_status()
        action, self._action = self._action, None
        if action is None or not self.isVisible():
            return
        path, copy = action
        availability = result.get(path)
        if availability is None or not availability.ready:
            self.notice.setText(self._source_label(availability))
            return
        url = f"{self.runtime.base_url}{path}"
        if copy:
            QApplication.clipboard().setText(url)
            self.notice.setText(gettext("URL copied."))
        elif not QDesktopServices.openUrl(QUrl(url)):
            self.notice.setText(gettext("Could not open the overlay preview."))

    def _probe_finished(self, failure: str) -> None:
        """Reflect an unexpected read failure in the current dialog.

        Args:
            failure (str): Safe error class from the worker or empty on success.
        Returns:
            None: Withdraws copy and open when verification failed.
        """
        if failure:
            self._receive_checks({OBS_SOURCE: SourceAvailability("listener")})

    def _source_label(self, availability: SourceAvailability | None) -> str:
        """Present HTTP availability independently of the flight-data state.

        Args:
            availability (SourceAvailability | None): Verified route or pending check.
        Returns:
            str: Localized source status and an actionable reason when possible.
        """
        if availability is None:
            return gettext("Starting…")
        if availability.ready:
            return gettext("Ready")
        if availability.reason == "disabled":
            return gettext("Disabled · URL inactive")
        if availability.reason == "test_stopped":
            return gettext("Test source stopped.")
        if availability.reason == "port":
            port = self.runtime.fault_port
            reason = gettext("Overlay port {port} is unavailable. Change it in Advanced.").format(port=port)
        else:
            reason = gettext(SOURCE_ERRORS.get(availability.reason, SOURCE_ERRORS["listener"]))
        return f"{gettext('Error')} · {reason}"

    def _paint_status(self) -> None:
        """Render current source availability and independent flight status.

        Returns:
            None: Shows readiness and gates the copy and preview actions.
        """
        available = self._checks.get(OBS_SOURCE)
        ready = available is not None and available.ready and not self._configuring
        label = self._source_label(None if self._configuring else available)
        if ready and not self.runtime.has_flight_data:
            label += " · " + gettext("Waiting for flight data")
            reason = FLIGHT_STATUS_LABELS.get(self.runtime.flight_status)
            if reason:
                label += "\n" + gettext(reason)
            self.status.setToolTip(gettext("Some widgets stay hidden until flight data is available."))
        else:
            self.status.setToolTip("")
        testing = self.runtime.scenario is not None
        if testing:
            label += "\n" + gettext("Test flight running")
        self.status.setText(label)
        self.copy.setEnabled(ready)
        self.open_button.setEnabled(ready)
        self.test_button.setText(gettext("Stop test") if testing else gettext("Test flight"))
        self.test_button.setEnabled(not self._configuring)
        self.retry.setVisible(
            not self._configuring and available is not None and available.reason not in {"ready", "disabled"},
        )

    def _request_source(self, path: str, *, copy: bool = False) -> None:
        """Check that the requested URL still works before using it.

        Args:
            path (str): Browser Source route owned by the active controls.
            copy (bool): Copy to clipboard instead of opening the local browser.
        Returns:
            None: Queues the action for the resulting verified source.
        """
        if path and not self._configuring:
            self._action = (path, copy)
            self._verify()

    def _copy(self) -> None:
        """Copy the verified stable Browser Source URL.

        Returns:
            None: Leaves the clipboard alone if the final check fails.
        """
        self._request_source(OBS_SOURCE, copy=True)

    def _open_source(self) -> None:
        """Preview the same live address provided to OBS.

        Returns:
            None: Opens the browser once the stable URL verifies.
        """
        self._request_source(OBS_SOURCE)

    def _select_profile(self, index: int) -> None:
        """Activate the selected published profile for the stable OBS URL.

        Args:
            index (int): Explicitly chosen profile row.
        Returns:
            None: Refreshes the source without restarting the listener.
        """
        identity = self.profile.itemData(index)
        if identity:
            try:
                self.runtime.store.select_profile(identity)
            except SETUP_ERRORS:
                self.notice.setText(gettext("Could not select the OBS profile."))
            else:
                self.notice.clear()
                self.library_changed.emit()
            self.refresh()

    def _change_size(self) -> None:
        """Change the configured canvas without publishing private edits.

        Returns:
            None: Reports one atomic resize and offers exact undo.
        """
        profile = self.runtime.store.published()
        if profile is None:
            return
        identity = profile["id"]
        dialog = CanvasSizeDialog(profile, self, self.runtime.store.get_draft(identity))
        if dialog.exec() != QDialog.DialogCode.Accepted:
            return
        if dialog.values()[:2] == (profile["width"], profile["height"]):
            return
        try:
            self._resize = self.runtime.store.set_canvas_size(identity, profile["revision"], *dialog.values())
        except SETUP_ERRORS:
            self.notice.setText(gettext("Could not change the canvas size. Try again."))
        else:
            self.notice.clear()
            self.library_changed.emit()
        self.refresh()

    def _undo_size(self) -> None:
        """Restore the canvas layout from before an accepted resize.

        Returns:
            None: Leaves any later edit intact if its revision superseded the resize.
        """
        if self._resize is None:
            return
        try:
            self.runtime.store.undo_canvas_size(self._resize)
        except SETUP_ERRORS:
            self.notice.setText(gettext("Could not undo the resize. The profile may have changed."))
        else:
            self.notice.clear()
            self._resize = None
            self.library_changed.emit()
        self.refresh()

    def _toggle_output(self, enabled: bool) -> None:
        """Apply the primary switch on the saved port in one operation.

        Args:
            enabled (bool): User's choice to expose or stop the OBS source.
        Returns:
            None: Starts or stops output and verifies the resulting route.
        """
        self._configure_output(enabled, int(self.runtime.settings()["port"]))

    def _change_port(self) -> None:
        """Apply the selected advanced port and retry pending enablement.

        Returns:
            None: Reports a bind failure without silently switching ports.
        """
        self._configure_output(self._wanted_enabled, self.port.value())

    def _retry(self) -> None:
        """Retry the configured source without changing the address.

        Returns:
            None: Restarts saved enablement and rechecks the current selection.
        """
        self._configure_output(True, int(self.runtime.settings()["port"]))

    def _configure_output(self, enabled: bool, port: int) -> None:
        """Submit one settings mutation to the existing Qt worker bridge.

        Args:
            enabled (bool): Requested OBS consent.
            port (int): Exact requested IPv4 loopback port.
        Returns:
            None: Acknowledges the operation before listener I/O completes.
        """
        self._wanted_enabled = enabled
        self._configuring = True
        self._action = None
        self._checks.clear()
        self.notice.clear()
        self._probe.cancel()
        for control in (self.enabled, self.port, self.save_port, self.profile, self.change_size, self.undo_size):
            control.setEnabled(False)
        self._paint_status()
        self._output.submit(lambda _stop, _publish: self.runtime.configure(enabled, port))

    def _output_finished(self, failure: str) -> None:
        """Update setup after a settings write or a failed bind.

        Args:
            failure (str): Safe operation error class or empty on success.
        Returns:
            None: Displays actual settings and enables recovery in the same dialog.
        """
        self._configuring = False
        for control in (self.enabled, self.port, self.save_port, self.profile, self.undo_size):
            control.setEnabled(True)
        if failure == "OverlayPortError":
            self.notice.setText(gettext("Overlay port {port} is unavailable. Change it in Advanced.").format(
                port=self.runtime.fault_port,
            ))
        elif failure == "OverlayRendererError":
            self.notice.setText(gettext(SOURCE_ERRORS["renderer"]))
        elif failure:
            self.notice.setText(gettext("Could not save overlay output settings."))
        else:
            self.port.setValue(int(self.runtime.settings()["port"]))
            self.library_changed.emit()
        self.refresh()

    def _toggle_test(self) -> None:
        """Start or stop the shared test without changing production telemetry.

        Returns:
            None: Offers the running scenario at the stable test source.
        """
        starting = self.runtime.scenario is None
        try:
            self.runtime.set_scenario(TEST_FLIGHT if starting else None)
        except SETUP_ERRORS:
            fault = self.runtime.fault_port
            if fault is not None:
                self.notice.setText(gettext("Overlay port {port} is unavailable. Change it in Advanced.").format(port=fault))
            else:
                self.notice.setText(gettext("Could not start the overlay source."))
            return
        self.test_changed.emit()
        self.refresh()
        if starting:
            self._request_source(TEST_SOURCE)

    def _toggle_summary(self) -> None:
        """Toggle measured flight statistics in the published source.

        Returns:
            None: Reports whether flight totals are available.
        """
        wanted = not self._summary
        self._summary = self.runtime.show_summary(wanted)
        self.summary.setText(
            gettext("Hide flight statistics") if self._summary else gettext("Show flight statistics"),
        )
        if wanted and not self._summary:
            self.notice.setText(gettext("Flight statistics are not available yet."))
        else:
            self.notice.clear()

    def _open_help(self) -> None:
        """Open the official OBS Browser Source documentation.

        Returns:
            None: Uses the user's default browser.
        """
        QDesktopServices.openUrl(QUrl(OBS_DOCUMENTATION))

    def shutdown(self) -> None:
        """Withdraw Setup's worker results as the owning application exits.

        Returns:
            None: Cancels presentation and releases the dialog.
        """
        self.hide()
        self._probe.close()
        self._output.close()
