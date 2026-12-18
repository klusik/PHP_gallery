# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_overlay_guide.py
# Module Type: Qt overlay setup and synthetic test guide
# Purpose: Help users configure the actual OBS Browser Source from WinApp.
# Responsibilities: Display stable URLs and dimensions, preview the published
#   layout, and control dedicated synthetic scenarios explicitly.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from PySide6.QtCore import QSize, Qt, QUrl
from PySide6.QtGui import QDesktopServices, QShowEvent
from PySide6.QtWidgets import (
    QApplication, QComboBox, QDialog, QFormLayout, QFrame, QHBoxLayout, QLabel,
    QLineEdit, QScrollArea, QSizePolicy, QSpinBox, QStyle, QTabWidget, QVBoxLayout,
    QWidget,
)

from .localization import gettext, gettext_noop
from .overlay.runtime import OverlayPortError, OverlayRuntime
from .overlay.profile_schema import MAX_TCP_PORT
from .overlay.scenarios import SCENARIOS
from .qt_overlay_panels import PANEL_SPACING, fit_overlay_dialog
from .qt_theme import ActionButton, RaisedSurface, ToggleSwitch

OBS_DOCUMENTATION = "https://obsproject.com/kb/browser-source"

# Fit the three setup steps on a notebook and keep the scrolled view usable.
# Type: QSize and int. Units: device-independent pixels. Scope: OBS setup.
# Consumers: QtOverlayGuide. Rationale: show output, source and test controls
# together at first open, with room for multiple rows at minimum height.
GUIDE_SIZE = QSize(760, 560)
GUIDE_MIN_TAB_HEIGHT = 308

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
        self._opened = False

        outer = QVBoxLayout(self)
        self.tabs = QTabWidget()
        self.tabs.setMinimumHeight(GUIDE_MIN_TAB_HEIGHT)
        outer.addWidget(self.tabs, 1)
        self._build_setup(self._add_page(gettext("Setup")))
        self._build_source_details(self._add_page(gettext("Source types")))
        self._build_troubleshooting(self._add_page(gettext("Troubleshooting")))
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
        """Create a tab whose content can scroll independently of the footer.

        Args:
            title (str): Localized tab caption.
        Returns:
            QVBoxLayout: Layout for the vertically scrollable page content.
        """
        scroll = QScrollArea()
        scroll.setWidgetResizable(True)
        scroll.setHorizontalScrollBarPolicy(Qt.ScrollBarPolicy.ScrollBarAlwaysOff)
        scroll.setFrameShape(QFrame.Shape.NoFrame)
        content = QWidget()
        page = QVBoxLayout(content)
        page.setSpacing(PANEL_SPACING * 2)
        scroll.setWidget(content)
        self.tabs.addTab(scroll, title)
        return page

    def _build_setup(self, page: QVBoxLayout) -> None:
        """Keep the live, Browser Source and test controls in workflow order.

        Args:
            page (QVBoxLayout): Primary setup tab.
        Returns:
            None: Adds the source fields and their in-place actions.
        """
        live = RaisedSurface(page.parentWidget(), "overlayGuideOutput")
        live_layout = QVBoxLayout(live)
        settings = self.runtime.settings()
        self.enabled = ToggleSwitch()
        self.enabled.setAccessibleName(gettext("Enable live overlay output"))
        self.enabled.setChecked(settings["enabled"] is True)
        output_heading = QLabel(gettext("1. Enable live output"))
        output_heading.setObjectName("heading")
        output_heading.setBuddy(self.enabled)
        output_row = QHBoxLayout()
        output_row.addWidget(output_heading)
        output_row.addWidget(self.enabled)
        output_row.addStretch(1)
        live_layout.addLayout(output_row)
        self.port = QSpinBox()
        self.port.setObjectName("overlayPort")
        self.port.setRange(1, MAX_TCP_PORT)
        self.port.setValue(int(settings["port"]))
        port_label = QLabel(gettext("Local port"))
        port_label.setBuddy(self.port)
        port_row = QHBoxLayout()
        port_row.addWidget(port_label)
        port_row.addWidget(self.port)
        port_row.addWidget(ActionButton(gettext("Save output settings"), self._save_output))
        port_row.addStretch(1)
        live_layout.addLayout(port_row)
        page.addWidget(live)

        source_card = RaisedSurface(page.parentWidget(), "overlayGuideSource")
        source_layout = QVBoxLayout(source_card)
        self._add_text(source_layout, gettext("2. Add a Browser Source"), gettext(
            "In OBS, add a Browser Source above the simulator capture. "
            "Paste this URL and enter the width and height shown here."
        ))
        source_form = QFormLayout()
        source_form.setRowWrapPolicy(QFormLayout.RowWrapPolicy.WrapLongRows)
        self.source = QComboBox()
        self.source.setSizeAdjustPolicy(QComboBox.SizeAdjustPolicy.AdjustToMinimumContentsLengthWithIcon)
        self.source.setSizePolicy(QSizePolicy.Policy.Expanding, QSizePolicy.Policy.Fixed)
        self.source.currentIndexChanged.connect(self._show_source)
        source_form.addRow(gettext("Source"), self.source)
        self.address = QLineEdit()
        self.address.setReadOnly(True)
        self.address.setAccessibleName(gettext("Overlay URL"))
        self.copy = ActionButton(gettext("Copy URL"), self._copy, primary=True)
        self.copy.setObjectName("overlayGuideCopy")
        url_label = QLabel(gettext("URL"))
        url_label.setBuddy(self.address)
        url_row = QHBoxLayout()
        url_row.addWidget(self.address, 1)
        url_row.addWidget(self.copy)
        source_form.addRow(url_label, url_row)
        self.dimensions = QLabel()
        self.dimensions.setAccessibleName(gettext("Width × height"))
        self.dimensions.setTextInteractionFlags(
            Qt.TextInteractionFlag.TextSelectableByMouse
            | Qt.TextInteractionFlag.TextSelectableByKeyboard,
        )
        dimensions_row = QHBoxLayout()
        dimensions_row.addWidget(self.dimensions)
        dimensions_row.addStretch(1)
        dimensions_row.addWidget(
            ActionButton(gettext("Open transparent preview"), self._open_preview, icon="external"),
        )
        source_form.addRow(gettext("Width × height"), dimensions_row)
        source_layout.addLayout(source_form)
        page.addWidget(source_card)

        test = RaisedSurface(page.parentWidget(), "overlayGuideTest")
        test_layout = QVBoxLayout(test)
        self._add_text(test_layout, gettext("3. Test in OBS"), gettext(
            "Start a test and copy its URL above. When done, stop the test and use the live URL in OBS."
        ))
        self.scenario = QComboBox()
        self.scenario.setAccessibleName(gettext("Synthetic scenario"))
        for phase in SCENARIOS:
            self.scenario.addItem(gettext(SCENARIO_LABELS.get(phase, phase)), phase)
        self.scenario.currentIndexChanged.connect(self._change_scenario)
        scenario_label = QLabel(gettext("Synthetic scenario"))
        scenario_label.setBuddy(self.scenario)
        test_actions = QHBoxLayout()
        test_actions.addWidget(scenario_label)
        test_actions.addWidget(self.scenario)
        self.run_test = ActionButton(gettext("Start test source"), self._toggle_test)
        self.run_test.setObjectName("overlayGuideTestToggle")
        test_actions.addWidget(self.run_test)
        test_actions.addStretch(1)
        test_layout.addLayout(test_actions)
        page.addWidget(test)
        page.addStretch(1)

    def _add_text(self, layout: QVBoxLayout, title: str, detail: str = "") -> None:
        """Place a readable heading and its optional short instruction together.

        Args:
            layout (QVBoxLayout): Card or tab section receiving the instruction.
            title (str): Localized heading.
            detail (str): Optional localized explanation below the heading.
        Returns:
            None: Adds wrapping text using the shared Qt heading treatment.
        """
        section = QVBoxLayout()
        section.setSpacing(PANEL_SPACING)
        heading = QLabel(title)
        heading.setObjectName("heading")
        heading.setWordWrap(True)
        section.addWidget(heading)
        if detail:
            text = QLabel(detail)
            text.setWordWrap(True)
            section.addWidget(text)
        layout.addLayout(section)

    def _build_source_details(self, page: QVBoxLayout) -> None:
        """Explain the stable OBS destinations and private preview choices.

        Args:
            page (QVBoxLayout): Source types tab.
        Returns:
            None: Adds secondary information and the flight statistics control.
        """
        self._add_text(page, gettext("Composed overlay"), gettext(
            "Follows the profile marked ‘Use for OBS’ in the designer."
        ))
        self._add_text(page, gettext("Pinned profile"), gettext(
            "Keeps the same profile when you select a different one for OBS."
        ))
        self._add_text(page, gettext("Single widget"), gettext(
            "Add one source per widget to arrange them in OBS. Update the OBS "
            "dimensions when you resize a widget or the composed canvas."
        ))
        self._add_text(page, gettext("Draft preview"), gettext(
            "Use Browser preview in the designer to check private edits. "
            "Apply the draft when it is ready for OBS."
        ))
        self._add_text(page, gettext("Test overlay"), gettext(
            "Uses a separate URL with simulated data. Use a live source URL for actual flights."
        ))
        self.summary = ActionButton(gettext("Show flight statistics"), self._toggle_summary)
        page.addWidget(self.summary, alignment=Qt.AlignmentFlag.AlignLeft)
        page.addStretch(1)

    def _build_troubleshooting(self, page: QVBoxLayout) -> None:
        """Group recovery steps by the symptom visible to the OBS operator.

        Args:
            page (QVBoxLayout): Troubleshooting tab.
        Returns:
            None: Adds native guidance and the official reference action.
        """
        self._add_text(page, gettext("Empty source"), gettext(
            "Keep WinApp running and enable live output. Check the URL, width "
            "and height in OBS. Empty areas should show the simulator beneath."
        ))
        self._add_text(page, gettext("Stopped after restart or scene change"), gettext(
            "Open the Browser Source properties in OBS and refresh the cache of the current page."
        ))
        self._add_text(page, gettext("Local port in use"), gettext(
            "Close the service using the port or save a free port in Setup. Update the URL in OBS."
        ))
        page.addWidget(
            ActionButton(gettext("OBS Browser Source documentation"), self._open_help, icon="external"),
            alignment=Qt.AlignmentFlag.AlignLeft,
        )
        page.addStretch(1)

    def showEvent(self, event: QShowEvent) -> None:
        """Give setup a readable first size and recover displaced geometry.

        Args:
            event (QShowEvent): Native window visibility event.
        Returns:
            None: Keeps valid user sizing and tab selection between opens.
        """
        super().showEvent(event)
        fit_overlay_dialog(self, None if self._opened else GUIDE_SIZE)
        self._opened = True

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
                    gettext("Widget · {name}").format(name=widget.get("name") or widget["kind"]),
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
            self.source.setItemData(index, self.source.itemText(index), Qt.ItemDataRole.ToolTipRole)
            if previous is not None and self.source.itemData(index)[0] == previous[0]:
                self.source.setCurrentIndex(index)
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
        self.source.setToolTip(self.source.currentText())
        self.address.clear()
        self.dimensions.clear()
        self.copy.setEnabled(current is not None)
        if current is None:
            return
        path, width, height = current
        self.address.setText(f"{self.runtime.base_url}{path}")
        self.address.setCursorPosition(0)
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
