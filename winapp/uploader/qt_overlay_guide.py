# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_overlay_guide.py
# Module Type: Qt overlay setup and synthetic test guide
# Purpose: Help users configure the actual OBS Browser Source from WinApp.
# Responsibilities: Display stable URLs and dimensions, preview the published
#   layout, and control dedicated synthetic scenarios explicitly.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from PySide6.QtCore import QSize, QSignalBlocker, Qt, QUrl
from PySide6.QtGui import QDesktopServices, QShowEvent
from PySide6.QtWidgets import (
    QApplication, QComboBox, QDialog, QFormLayout, QFrame, QHBoxLayout, QLabel,
    QLineEdit, QScrollArea, QSizePolicy, QSpinBox, QStyle, QTabWidget, QVBoxLayout,
    QWidget,
)

from .localization import gettext
from .overlay.runtime import OverlayPortError, OverlayRuntime
from .overlay.profile_schema import MAX_TCP_PORT
from .qt_overlay_panels import PANEL_SPACING, OverlayTestControls, fit_overlay_dialog
from .qt_theme import ActionButton, RaisedSurface, ToggleSwitch

OBS_DOCUMENTATION = "https://obsproject.com/kb/browser-source"

# Fit the three setup steps on a notebook and keep the scrolled view usable.
# Type: QSize and int. Units: device-independent pixels. Scope: OBS setup.
# Consumers: QtOverlayGuide. Rationale: show output, source and test controls
# together at first open, with room for multiple rows at minimum height.
GUIDE_SIZE = QSize(760, 560)
GUIDE_MIN_TAB_HEIGHT = 308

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
            None: Provides a nonmodal guide initially scoped to the live profile.
        """
        super().__init__(parent)
        self.runtime = runtime
        self.setWindowTitle(gettext("OBS setup"))
        self._profile_id: str | None = None
        self._widget_id: str | None = None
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
        self.test_flight.error.connect(self.notice.setText)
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
        self.context = QLabel()
        self.context.setTextFormat(Qt.TextFormat.PlainText)
        self.context.setWordWrap(True)
        source_layout.addWidget(self.context)
        source_form = QFormLayout()
        source_form.setRowWrapPolicy(QFormLayout.RowWrapPolicy.WrapLongRows)
        self.source = QComboBox()
        self.source.setPlaceholderText(gettext("Source unavailable"))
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
        self.open_button = ActionButton(gettext("Open source"), self._open_source, icon="external")
        dimensions_row.addWidget(self.open_button)
        source_form.addRow(gettext("Width × height"), dimensions_row)
        source_layout.addLayout(source_form)
        page.addWidget(source_card)

        test = RaisedSurface(page.parentWidget(), "overlayGuideTest")
        test_layout = QVBoxLayout(test)
        self._add_text(test_layout, gettext("3. Test in OBS"), gettext(
            "Start a test and copy its URL above. When done, stop the test and use the live URL in OBS."
        ))
        self.test_flight = OverlayTestControls(self.runtime)
        self.test_flight.toggle.setObjectName("overlayGuideTestToggle")
        self.test_flight.changed.connect(self._test_changed)
        test_layout.addWidget(self.test_flight, alignment=Qt.AlignmentFlag.AlignLeft)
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

    def set_context(self, profile_id: str | None, widget_id: str | None = None) -> None:
        """Select the OBS context supplied by Settings or the Designer.

        Args:
            profile_id (str | None): Pinned profile UUID, or None from Settings.
            widget_id (str | None): Optional standalone widget in this profile.
        Returns:
            None: Displays the requested source and its published configuration.
        """
        reset = (profile_id, widget_id) != (self._profile_id, self._widget_id)
        self._profile_id, self._widget_id = profile_id, widget_id
        if reset:
            self.notice.clear()
        self.refresh(reset_selection=reset)

    def refresh(self, *, reset_selection: bool = False, prefer_test: bool = False) -> None:
        """Rebuild the live and available test sources for this guide context.

        Args:
            reset_selection (bool): Select the source identified by the entry point.
            prefer_test (bool): Show the matching test URL after pressing Test flight.
        Returns:
            None: Keeps a selected output pinned to the same composition.
        """
        active = self.runtime.scenario is not None
        self.test_flight.refresh()
        profile = self.runtime.store.published(self._profile_id)
        self.test_flight.setEnabled(active or profile is not None)
        previous = self.source.currentData()
        path = previous[0] if previous is not None else ""
        if reset_selection or (previous is None and self._widget_id is not None):
            path = f"/overlay/widget/{self._widget_id}" if self._widget_id else ""
        elif prefer_test:
            path = path.replace("/overlay", "/test", 1)
        elif not active:
            path = path.replace("/test", "/overlay", 1)
        with QSignalBlocker(self.source):
            self.source.clear()
            if profile is None:
                self.context.setText(gettext("Profile unavailable"))
            else:
                revision = gettext("Published revision")
                self.context.setText(f"{profile['name']} · {revision} {profile['revision']}")
                width, height = profile["width"], profile["height"]
                compositions = []
                if self._profile_id is None:
                    compositions.append((gettext("Composed overlay"), "/overlay", width, height))
                compositions.append((
                    gettext("Pinned profile"), f"/overlay/profile/{profile['id']}", width, height,
                ))
                compositions.extend(
                    (
                        gettext("Widget · {name}").format(name=widget.get("name") or widget["kind"]),
                        f"/overlay/widget/{widget['id']}", widget["width"], widget["height"],
                    )
                    for widget in profile["widgets"]
                )
                for kind, live_path, width, height in compositions:
                    self.source.addItem(f"{gettext('Live source')} · {kind}", (live_path, width, height))
                    if active:
                        test_path = live_path.replace("/overlay", "/test", 1)
                        self.source.addItem(f"{gettext('Test source')} · {kind}", (test_path, width, height))
                indexes = {self.source.itemData(index)[0]: index for index in range(self.source.count())}
                self.source.setCurrentIndex(indexes.get(path, -1 if "/widget/" in path else 0))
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
        self.open_button.setEnabled(False)
        self.open_button.setToolTip("")
        if current is None:
            return
        path, width, height = current
        self.address.setText(f"{self.runtime.base_url}{path}")
        self.address.setCursorPosition(0)
        self.dimensions.setText(f"{round(width)} × {round(height)}")
        can_open = path.startswith("/test") or self.runtime.status == "Live"
        self.open_button.setEnabled(can_open)
        if not can_open:
            self.open_button.setToolTip(gettext("Enable live overlay output"))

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

    def _test_changed(self, started: bool) -> None:
        """Present the synthetic counterpart to the selected OBS source.

        Args:
            started (bool): Whether the guide just started the test flight.
        Returns:
            None: Updates source choices without changing their composition.
        """
        self.refresh(prefer_test=started)
        if started:
            self.notice.setText(gettext("Synthetic data is available at the test URL."))
        elif self.runtime.scenario is None:
            self.notice.setText(gettext("Test source stopped."))

    def _open_source(self) -> None:
        """Open the same exact Browser Source offered by Copy URL.

        Returns:
            None: Reports when the system browser could not be opened.
        """
        if not QDesktopServices.openUrl(QUrl(self.address.text())):
            self.notice.setText(gettext("Could not open the overlay preview."))

    def _open_help(self) -> None:
        """Open the official OBS Browser Source reference on request.

        Returns:
            None: Opens the official OBS documentation.
        """
        QDesktopServices.openUrl(QUrl(OBS_DOCUMENTATION))
