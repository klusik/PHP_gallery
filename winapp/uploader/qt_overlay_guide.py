# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_overlay_guide.py
# Module Type: Qt overlay setup and synthetic test guide
# Purpose: Help users configure the actual OBS Browser Source from WinApp.
# Responsibilities: Display stable URLs and dimensions, preview the published
#   layout, and control dedicated synthetic scenarios explicitly.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from PySide6.QtCore import QUrl
from PySide6.QtGui import QDesktopServices
from PySide6.QtWidgets import (
    QApplication, QComboBox, QDialog, QFormLayout, QFrame, QHBoxLayout, QLabel,
    QLineEdit, QScrollArea, QSpinBox, QVBoxLayout, QWidget,
)

from .localization import gettext, gettext_noop
from .overlay.runtime import OverlayPortError, OverlayRuntime
from .overlay.profile_schema import MAX_TCP_PORT
from .overlay.scenarios import SCENARIOS
from .qt_theme import ActionButton, RaisedSurface, ToggleSwitch

OBS_DOCUMENTATION = "https://obsproject.com/kb/browser-source"

SCENARIO_LABELS = {
    "preflight": gettext_noop("Preflight"),
    "taxi": gettext_noop("Taxi"),
    "takeoff": gettext_noop("Takeoff"),
    "climb": gettext_noop("Climb"),
    "cruise": gettext_noop("Cruise"),
    "descent": gettext_noop("Descent"),
    "approach": gettext_noop("Approach"),
    "landing": gettext_noop("Landing"),
    "parked": gettext_noop("Parked"),
    "missing": gettext_noop("Missing data"),
    "stale": gettext_noop("Stale data"),
}


class QtOverlayGuide(QDialog):
    """Show OBS instructions, exact source addresses and isolated test controls."""

    def __init__(
        self, runtime: OverlayRuntime, parent: QWidget | None = None,
    ) -> None:
        """Build the setup guide using shared native WinApp controls.

        Args:
            runtime (OverlayRuntime): Overlay owner for the exact desktop profile.
            parent (QWidget | None): The owning Overlay designer or main window.
        Returns:
            None: Provides a nonmodal guide with an inactive synthetic source.
        """
        super().__init__(parent)
        self.runtime = runtime
        self.setWindowTitle(gettext("OBS setup"))
        self._preview: str | None = None
        self._preview_widget: str | None = None
        self._testing = False
        self._summary = False

        outer = QVBoxLayout(self)
        scroll = QScrollArea(self)
        scroll.setWidgetResizable(True)
        scroll.setFrameShape(QFrame.Shape.NoFrame)
        content = QWidget(scroll)
        scroll.setWidget(content)
        outer.addWidget(scroll)
        body = QVBoxLayout(content)
        source_card = RaisedSurface(content, "overlayGuideSource")
        source_form = QFormLayout(source_card)
        settings = self.runtime.settings()
        self.enabled = ToggleSwitch()
        self.enabled.setAccessibleName(gettext("Enable live overlay output"))
        self.enabled.setChecked(settings["enabled"] is True)
        source_form.addRow(gettext("Enable live overlay output"), self.enabled)
        self.port = QSpinBox()
        self.port.setObjectName("overlayPort")
        self.port.setRange(1, MAX_TCP_PORT)
        self.port.setValue(int(settings["port"]))
        port_row = QHBoxLayout()
        port_row.addWidget(self.port)
        port_row.addWidget(ActionButton(gettext("Save output settings"), self._save_output))
        source_form.addRow(gettext("Local port"), port_row)
        self.source = QComboBox()
        self.source.currentIndexChanged.connect(self._show_source)
        source_form.addRow(gettext("Browser Source"), self.source)
        self.address = QLineEdit()
        self.address.setReadOnly(True)
        self.address.setAccessibleName(gettext("Overlay URL"))
        self.copy = ActionButton(gettext("Copy URL"), self._copy)
        url_row = QHBoxLayout()
        url_row.addWidget(self.address, 1)
        url_row.addWidget(self.copy)
        source_form.addRow(gettext("URL"), url_row)
        self.dimensions = QLabel()
        source_form.addRow(gettext("Width × height"), self.dimensions)
        self.notice = QLabel()
        self.notice.setWordWrap(True)
        self.notice.setObjectName("status")
        source_form.addRow(self.notice)
        body.addWidget(source_card)

        steps = QLabel(gettext(
            "In OBS, add a Browser Source. Paste the URL and set the width and "
            "height shown above. Place the Browser Source above the simulator "
            "capture in Sources. The simulator should show through the empty "
            "areas."
        ))
        steps.setWordWrap(True)
        body.addWidget(steps)

        order = RaisedSurface(content, "overlayGuideSourceOrder")
        order_layout = QVBoxLayout(order)
        order_layout.addWidget(QLabel(gettext("Browser Source · Flight overlay")))
        order_layout.addWidget(QLabel(gettext("Game Capture · Simulator")))
        body.addWidget(order)

        details = QLabel(gettext(
            "A composed source follows the selected profile. Choose a pinned "
            "profile to keep its own layout, or add a source for each widget you "
            "want to position and layer in OBS. Changing canvas dimensions "
            "requires updating the dimensions in OBS."
        ))
        details.setWordWrap(True)
        body.addWidget(details)

        tests = QFormLayout()
        self.scenario = QComboBox()
        for phase in SCENARIOS:
            self.scenario.addItem(gettext(SCENARIO_LABELS.get(phase, phase)), phase)
        self.scenario.currentIndexChanged.connect(self._change_scenario)
        tests.addRow(gettext("Synthetic scenario"), self.scenario)
        test_actions = QHBoxLayout()
        self.run_test = ActionButton(gettext("Start test source"), self._toggle_test)
        test_actions.addWidget(self.run_test)
        test_actions.addWidget(
            ActionButton(gettext("Open transparent preview"), self._open_preview),
        )
        tests.addRow(test_actions)
        body.addLayout(tests)

        help_text = QLabel(gettext(
            "If a source is empty, check that WinApp is running, live output "
            "is enabled, and OBS has the matching URL and dimensions. For a "
            "connection failure after a restart or scene change, open the "
            "Browser Source properties and refresh the cache of the current "
            "page. If the port is occupied, close the other service or set a "
            "free port above and update your OBS URLs."
        ))
        help_text.setWordWrap(True)
        body.addWidget(help_text)
        actions = QHBoxLayout()
        actions.addWidget(
            ActionButton(gettext("OBS Browser Source documentation"), self._open_help),
        )
        self.summary = ActionButton(gettext("Show flight statistics"), self._toggle_summary)
        actions.addWidget(self.summary)
        actions.addStretch()
        actions.addWidget(ActionButton(gettext("Close"), self.close))
        outer.addLayout(actions)
        self.refresh()

    def refresh(self) -> None:
        """Show the current published profile and its stable individual sources.

        Returns:
            None: Preserves a selected source when it still exists.
        """
        previous = self.source.currentData()
        store = self.runtime.store
        profile = store.published()
        self.source.blockSignals(True)
        self.source.clear()
        if profile is not None:
            self.source.addItem(
                gettext("Composed overlay"),
                ("/overlay", profile["width"], profile["height"]),
            )
            self.source.addItem(
                gettext("Pinned profile"),
                (f"/overlay/profile/{profile['id']}", profile["width"], profile["height"]),
            )
            for widget in profile["widgets"]:
                self.source.addItem(
                    widget.get("name") or widget["kind"],
                    (
                        f"/overlay/widget/{widget['id']}",
                        widget["width"], widget["height"],
                    ),
                )
            if self._testing:
                self.source.addItem(
                    gettext("Test overlay"),
                    ("/test", profile["width"], profile["height"]),
                )
        for index in range(self.source.count()):
            if self.source.itemData(index) == previous:
                self.source.setCurrentIndex(index)
                break
        self.source.blockSignals(False)
        self._show_source()

    def _show_source(self, _index: int = -1) -> None:
        """Display dimensions and an address for the selected Browser Source.

        Args:
            _index (int): Optional index emitted by the combo box.
        Returns:
            None: Updates the read-only URL and enables copying when available.
        """
        current = self.source.currentData()
        self.address.clear()
        self.dimensions.clear()
        self.copy.setEnabled(current is not None)
        if current is None:
            return
        path, width, height = current
        self.address.setText(f"{self.runtime.base_url}{path}")
        self.dimensions.setText(f"{round(width)} × {round(height)}")

    def _copy(self) -> None:
        """Copy the generated address for OBS.

        Returns:
            None: Places the complete local URL on the desktop clipboard.
        """
        QApplication.clipboard().setText(self.address.text())
        self.notice.setText(gettext("URL copied."))

    def _save_output(self) -> None:
        """Publish the explicit live-output preference and configured port.

        Returns:
            None: Updates addresses after success or displays recovery details.
        """
        enabled = self.enabled.isChecked()
        try:
            self.runtime.configure(enabled, self.port.value())
        except OverlayPortError as error:
            self.notice.setText(gettext("Overlay port {port} is unavailable.").format(
                port=error.port,
            ))
            return
        except (OSError, ValueError):
            self.notice.setText(gettext("Could not save overlay output settings."))
            return
        self._show_source()
        self.notice.setText(
            gettext("Live overlay output enabled.") if enabled
            else gettext("Live overlay output disabled."),
        )

    def _toggle_summary(self) -> None:
        """Manually reveal available measured statistics in published output.

        Returns:
            None: Updates the summary action and availability notice.
        """
        wanted = not self._summary
        self._summary = self.runtime.show_summary(wanted)
        self.summary.setText(
            gettext("Hide flight statistics") if self._summary
            else gettext("Show flight statistics"),
        )
        if wanted and not self._summary:
            self.notice.setText(gettext("Flight statistics are not available yet."))
        elif self._summary:
            self.notice.setText(gettext("Flight statistics are visible in configured widgets."))
        else:
            self.notice.setText(gettext("Flight statistics hidden."))

    def _toggle_test(self) -> None:
        """Explicitly activate or stop the dedicated synthetic source.

        Returns:
            None: Changes only synthetic rendering and current guide controls.
        """
        active = not self._testing
        if not self._activate_test(self.scenario.currentData() if active else None):
            return
        self._testing = active
        self.run_test.setText(gettext("Stop test source") if active else gettext("Start test source"))
        self.refresh()
        if active:
            self.source.setCurrentIndex(self.source.count() - 1)
            self.notice.setText(gettext("Synthetic data is available at the test URL."))
        else:
            self.notice.setText(gettext("Test source stopped."))

    def _change_scenario(self, _index: int) -> None:
        """Apply a scenario to an already active test output.

        Args:
            _index (int): Changed combo-box index.
        Returns:
            None: Leaves the test source inactive until Start is clicked.
        """
        if self._testing:
            self._activate_test(self.scenario.currentData())

    def _activate_test(self, phase: str | None) -> bool:
        """Present an actionable native status if the source cannot start.

        Args:
            phase (str | None): Requested synthetic scenario or explicit stop.
        Returns:
            bool: True if the runtime accepted the transition.
        """
        try:
            self.runtime.set_scenario(phase)
        except OverlayPortError as error:
            self.notice.setText(gettext("Overlay port {port} is unavailable.").format(
                port=error.port,
            ))
            return False
        except (OSError, ValueError):
            self.notice.setText(gettext("Could not start the overlay source."))
            return False
        return True

    def _open_preview(self) -> None:
        """Open the shared transparent renderer in the user's browser.

        Returns:
            None: Uses a private capability or the explicitly active test URL.
        """
        try:
            selected = self.source.currentData()
            path = selected[0] if selected is not None else ""
            if self._testing and path == "/test":
                url = self.runtime.test_url()
            else:
                profile = self.runtime.store.published()
                marker = "/overlay/widget/"
                widget_id = path.removeprefix(marker) if path.startswith(marker) else None
                if self._preview is not None and self._preview_widget != widget_id:
                    self.runtime.remove_preview(self._preview)
                    self._preview = None
                if self._preview is None:
                    self._preview = self.runtime.new_preview(profile, widget_id=widget_id)
                    self._preview_widget = widget_id
                else:
                    self.runtime.set_preview(self._preview, profile)
                url = self.runtime.preview_url(self._preview)
            QDesktopServices.openUrl(QUrl(url))
        except OverlayPortError as error:
            self.notice.setText(gettext("Overlay port {port} is unavailable.").format(
                port=error.port,
            ))
        except (OSError, ValueError):
            self.notice.setText(gettext("Could not open the overlay preview."))

    def _open_help(self) -> None:
        """Open the official OBS Browser Source reference on request.

        Returns:
            None: Opens the official OBS documentation.
        """
        QDesktopServices.openUrl(QUrl(OBS_DOCUMENTATION))

    def release(self) -> None:
        """Release preview capability at application teardown.

        Returns:
            None: Retires the guide's isolated preview and hides its controls.
        """
        if self._preview is not None:
            self.runtime.remove_preview(self._preview)
            self._preview = None
        self.hide()
