# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/photos/qt/link_management.py
# Module Type: Qt Photos domain mixin
# Purpose: Keep one cohesive Photos interaction domain outside the widget facade.
# Responsibilities: Preserve the QtPhotos lifecycle while grouping its callbacks.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Qt Photos behavior mixin declarations."""

from contextlib import AbstractContextManager, nullcontext
from dataclasses import dataclass, field
from pathlib import Path
from typing import Literal

from .support import (
    ActionButton,
    Callable,
    ConnectionActions,
    CredentialStoreUnavailable,
    DESKTOP_DIALOG_MARGIN,
    DesktopLinkedSite,
    Event,
    GALLERIES_SCOPE,
    LINKING_ADDRESS_PANEL_WIDTH,
    LINKING_ADDRESS_VISIBLE_ROWS,
    LinkedPhotos,
    LinkedUploadTarget,
    LinkPresentationFence,
    LinkWriteOwner,
    LinkingAttempt,
    LinkingError,
    LinkingProgress,
    SavedLinkReapproved,
    LinkingReconnectRequired,
    LinkingRefreshRejected,
    LinkingResponseError,
    LinkingSession,
    LinkingUnavailable,
    LiveSiteCatalogue,
    ModeRecord,
    NativeCredentialStore,
    OfflineBinding,
    OfflineRefreshPending,
    PhotoCatalogue,
    PhotosLoadResult,
    QT_PHOTOS_LOGGER,
    PhotosUploadUpgrade,
    QCheckBox,
    QDialog,
    QHBoxLayout,
    QLabel,
    QLineEdit,
    QMessageBox,
    QModelIndex,
    QSignalBlocker,
    QSortFilterProxyModel,
    QTreeView,
    QTreeWidget,
    QTreeWidgetItem,
    QVBoxLayout,
    QWidget,
    Qt,
    RECENT_GALLERY_ADDRESS_LIMIT,
    ReadCancelled,
    SavedLinkRecovery,
    UPLOAD_SCOPE,
    UnlinkedSite,
    delete_transient,
    desktop_upload_vault,
    discover_linking_capabilities,
    enable_rolling_renewal,
    find_live_link,
    forget_browser_upload_grant,
    gettext,
    gettext_noop,
    linking_issuer,
    linking_prompt_issuer,
    live_link_sites,
    load_offline_binding,
    load_photos_tree_preferences,
    load_transient,
    logging,
    open_saved_upload_session,
    persist_browser_gallery_grant,
    persist_browser_scope_upgrade,
    persist_browser_upload_grant,
    photos_account_tree_path,
    read_gallery_tree,
    remember_desktop_transient_link,
    remove_offline_binding,
    replace,
    requested_linking_scope,
    restore_desktop_gallery_link,
    revoke_saved_gallery_grant,
    save_offline_binding,
    save_recent_gallery_addresses,
    saved_browse_target,
    saved_desktop_gallery_addresses,
    saved_desktop_gallery_binding,
    saved_offline_hint_path,
    scope_base,
    store_approved_refresh,
    sys,
    time,
    tr,
    uuid4,
    verify_linked_upload_target,
    webbrowser,
)


@dataclass(frozen=True)
class ScopeManagementSetup:
    """Carry one scoped-link authority observation to the Qt receiver.

    Attributes:
        generation (int): Exact explicit Manage click that requested the read.
        issuer (str): Canonical installation selected for this dialog.
        address (str): Gallery address observed by the requesting view.
        saved (ModeRecord | None): Saved mode observed off the Qt event loop.
        active_target (LinkedUploadTarget | None): Existing in-process owner
            reference; its credential material is not copied or displayed.
        storage_available (bool): Whether the local credential store opened.
        binding (OfflineBinding | None): Matching saved account/scope hint.
    """

    generation: int
    issuer: str
    address: str
    saved: ModeRecord | None
    active_target: LinkedUploadTarget | None = field(repr=False, compare=False)
    storage_available: bool
    binding: OfflineBinding | None


@dataclass(frozen=True)
class AdminAuthorizationPreflight:
    """Carry exact Admin consent observations from the bounded Qt read lane.

    Attributes:
        generation (int): Exact consent submission that requested these reads.
        issuer (str): Validated issuer submitted in the native consent dialog.
        opening_address (str): Address visible when the submission was admitted.
        session (LinkingSession): Existing live session used for Admin consent.
        identity (tuple[str, int]): Exact existing issuer and account identity.
        connections (ConnectionActions | None): Original upload-mode authority.
        profile (Path): Exact local configuration profile.
        available (bool): Whether the existing session remained available.
        matches_issuer (bool): Whether it still attests the exact issuer.
        uploads (bool): Existing session's upload permission snapshot.
        current_scope (str): Existing session's approved scope snapshot.
        mode_readable (bool): Whether persisted mode and active target were read.
        mode (ModeRecord | None): Exact persisted mode observed off the UI thread.
        target (LinkedUploadTarget | None): Exact active in-process target observed.
        binding (OfflineBinding | None): Hint matching the exact expected account/scope.
        store (NativeCredentialStore | None): Vault paired with that matching hint.
        upgrade_target (LinkedUploadTarget | None): Exact target eligible for upgrade.
    """

    generation: int
    issuer: str
    opening_address: str
    session: LinkingSession = field(repr=False, compare=False)
    identity: tuple[str, int]
    connections: ConnectionActions | None = field(repr=False, compare=False)
    profile: Path
    available: bool
    matches_issuer: bool
    uploads: bool
    current_scope: str
    mode_readable: bool
    mode: ModeRecord | None
    target: LinkedUploadTarget | None = field(repr=False, compare=False)
    binding: OfflineBinding | None
    store: NativeCredentialStore | None = field(repr=False, compare=False)
    upgrade_target: LinkedUploadTarget | None = field(repr=False, compare=False)


ScopeLinkAction = Literal['apply', 'disconnect', 'forget', 'reconnect']


@dataclass(frozen=True)
class ScopeLinkAuthority:
    """Keep the non-secret authority from one explicit Manage link snapshot.

    The cached Qt projection can hide or disable controls. Only current mode,
    target and hint verification on a worker can admit a command.

    Attributes:
        connections (ConnectionActions | None): The original profile's authority.
        profile (Path): The profile owning the original offline hint.
        issuer (str): Exact approved gallery installation.
        saved (ModeRecord | None): Persisted mode shown by the dialog.
        target (LinkedUploadTarget | None): Existing active upload owner.
        binding (OfflineBinding | None): Original hint for this installation.
    """

    connections: ConnectionActions | None = field(repr=False, compare=False)
    profile: Path
    issuer: str
    saved: ModeRecord | None
    target: LinkedUploadTarget | None = field(repr=False, compare=False)
    binding: OfflineBinding | None

    def verify(self, cancelled: Event) -> None:
        """Check exact saved authority after any potentially blocking reads.

        Args:
            cancelled (Event): View or worker lifetime for this action.
        Returns:
            None: The original mode, live owner and hint still match.
        Raises:
            ReadCancelled: The owning operation withdrew the request.
            LinkingError: The saved mode, active target or hint changed.
        """
        if cancelled.is_set():
            raise ReadCancelled
        binding = saved_desktop_gallery_binding(
            self.profile / 'offline-link.json', self.issuer,
        )
        connections = self.connections
        mode = connections.saved() if connections is not None else None
        target = connections.active() if connections is not None else None
        if cancelled.is_set():
            raise ReadCancelled
        if binding != self.binding or mode != self.saved or target is not self.target:
            raise LinkingError('Gallery connection is unavailable.')

    def hold(self) -> AbstractContextManager[None]:
        """Keep the original verified upload mode stable across a mutation.

        Returns:
            AbstractContextManager[None]: Native mode lease when configured,
                or the no-mode context for browse-only use.
        """
        connections = self.connections
        if connections is not None and connections.hold_link_authority is not None:
            return connections.hold_link_authority(self.saved, self.target)
        return nullcontext()


@dataclass(frozen=True)
class ScopeLinkIntent:
    """Bind the explicit choice to its original Qt dialog and Photos owner."""

    action: ScopeLinkAction
    dialog: QDialog
    address: str
    authority: ScopeLinkAuthority = field(repr=False, compare=False)
    session: LinkingSession | None = field(repr=False, compare=False)
    identity: tuple[str, int] | None
    scope: str | None


@dataclass(frozen=True)
class SavedLinkReapprovalPreflight:
    """Carry exact saved-link authority to the existing authorization worker.

    Attributes:
        generation (int): Exact explicit Reapprove command that requested reads.
        authority (ScopeLinkAuthority): Saved mode, active target and binding.
        previous_session (LinkingSession | None): Photos context at admission.
        previous_identity (tuple[str, int] | None): Existing Photos identity.
        opening_address (str): Address visible when the command was admitted.
        startup_expected (ModeRecord | None): Failed-startup mode being rechecked.
    """

    generation: int
    authority: ScopeLinkAuthority = field(repr=False, compare=False)
    previous_session: LinkingSession | None = field(repr=False, compare=False)
    previous_identity: tuple[str, int] | None
    opening_address: str
    startup_expected: ModeRecord | None


class QtPhotosLinkMixin:
    """Own one cohesive set of Qt Photos widget behaviors."""

    def _publish_saved_browse(
        self, issuer: str, cancelled: Event, publish: Callable[[
            LinkedPhotos | LiveSiteCatalogue | PhotoCatalogue | LinkingProgress
        ], None],
    ) -> bool:
        """Transfer a restored gallery session to the current Photos generation.

        Args:
            issuer (str): Exact canonical address chosen by profile or operator.
            cancelled (Event): Current lifetime of the owning Photos read.
            publish (Callable[[LinkedPhotos | LiveSiteCatalogue | PhotoCatalogue | LinkingProgress], None]):
                Queued receiver for the verified browsing session and tree.
        Returns:
            bool: True when a verified grant was published, false when absent.
        Raises:
            RuntimeError: Secure storage or gallery verification failed.
            ReadCancelled: The operation was replaced before publication.
        """
        site = restore_desktop_gallery_link(
            self.profile, issuer, cancelled, retry_safe_transients=True,
        )
        if site is None:
            return False
        try:
            galleries = read_gallery_tree(site.session, cancelled)
            path = photos_account_tree_path(self.profile, site.issuer, site.user_id)
            tree_state = load_photos_tree_preferences(path)
            if cancelled.is_set():
                raise ReadCancelled
            publish(LinkedPhotos(site.session, site.issuer, site.user_id, galleries, tree_state))
        except Exception:
            site.session.close()
            raise
        return True
    def _live_sites(self) -> tuple[DesktopLinkedSite, ...]:
        """Project available grants and retire expired parked sessions.

        Returns:
            tuple[DesktopLinkedSite, ...]: Current Photos grant followed by
                reusable parked grants that remain available.
        """
        selected = None
        if self._session is not None and self._identity is not None:
            selected = DesktopLinkedSite(
                self._identity[0], self._session, self._identity[1],
            )
        sites = live_link_sites(selected, self._parked_links)
        retained = tuple(
            parked for parked in self._parked_links
            if any(site.session is parked.session for site in sites)
        )
        expired = tuple(
            parked for parked in self._parked_links
            if not any(site.session is parked.session for site in retained)
        )
        self._parked_links = retained
        for site in expired:
            site.session.close()
        return sites
    def _park_current_link(self) -> None:
        """Retain the current exact grant while leaving its gallery view.

        Returns:
            None: Keeps only the grant identity and session, never its old view.
        """
        if self._session is None or self._identity is None:
            return
        current = DesktopLinkedSite(
            self._identity[0], self._session, self._identity[1],
        )
        if not self._contains_live_site(current):
            return
        self._parked_links = (
            current,
            *(site for site in self._parked_links if site.session is not current.session),
        )
    def _contains_live_site(self, site: DesktopLinkedSite) -> bool:
        """Match a projected live grant by issuer, session identity, and account.

        Args:
            site (DesktopLinkedSite): Exact grant candidate to validate.
        Returns:
            bool: True only while that exact grant remains selected or parked.
        """
        return any(
            candidate.issuer == site.issuer
            and candidate.session is site.session
            and candidate.user_id == site.user_id
            for candidate in self._live_sites()
        )
    def _select_live_site(self, site: DesktopLinkedSite) -> None:
        """Reload and mount one already approved site's tree on the read lane.

        Args:
            site (DesktopLinkedSite): Exact live grant chosen by the operator.
        Returns:
            None: Leaves the old site visible until the selected tree is verified.
        """
        if site.session is self._session and self._identity == (site.issuer, site.user_id):
            self._close_authorization_dialog()
            return
        if (self._authorization_active or self._pending_live_site is not None
                or not self._contains_live_site(site)
                or not self._can_switch_photos_site()):
            return
        self._retire_preload()
        self._pending_live_site = site
        self._start_progress()
        self.status.setText(gettext('Loading galleries…'))
        self._sync_authorization_dialog()
        self._sync_connection_state()

        def load_tree(
            cancelled: Event,
            publish: Callable[
                [LinkedPhotos | LiveSiteCatalogue | PhotoCatalogue | LinkingProgress], None
            ],
        ) -> None:
            """Read one parked grant's current tree and account preferences.

            Args:
                cancelled (Event): Cancellation event for this lane generation.
                publish (Callable[[LinkedPhotos | LiveSiteCatalogue | PhotoCatalogue | LinkingProgress], None]):
                    GUI-thread delivery callback owned by the current read lane.
            Returns:
                None: Publishes only the selected grant's exact tree snapshot.
            """
            if cancelled.is_set():
                raise ReadCancelled
            galleries = (
                read_gallery_tree(site.session, cancelled)
                if site.session.can_list_galleries() else ()
            )
            path = photos_account_tree_path(self.profile, site.issuer, site.user_id)
            tree_state = load_photos_tree_preferences(path)
            if cancelled.is_set():
                raise ReadCancelled
            publish(LiveSiteCatalogue(site, galleries, tree_state))

        self._load.submit(load_tree)
    def approve_admin(self) -> None:
        """Request explicit Admin media consent for the currently linked site.

        Returns:
            None: Preserves existing Photos access until a replacement is verified.
        """
        session, identity = self._session, self._identity
        if session is not None and identity is not None:
            self._authorize(
                False, admin_previous=identity,
            )

    def _start_admin_authorization_preflight(
        self, admin_previous: tuple[str, int], issuer: str,
    ) -> None:
        """Read exact Admin consent prerequisites away from the Qt event loop.

        Args:
            admin_previous (tuple[str, int]): Current approved issuer and account.
            issuer (str): Validated issuer submitted in the consent dialog.
        Returns:
            None: Admits one cancellable read owned by this Photos view.
        """
        session, identity = self._session, self._identity
        if session is None or identity != admin_previous:
            self.status_message('Gallery connection is unavailable.')
            return
        self._admin_preflight_generation += 1
        generation = self._admin_preflight_generation
        opening_address = self.gallery_address
        connections = self.connections
        profile = self.profile
        self._admin_preflight_pending = True
        self._sync_authorization_dialog()
        self.status_message(gettext('Checking the securely saved connection…'))

        def read(
            cancelled: Event,
            publish: Callable[[AdminAuthorizationPreflight], None],
        ) -> None:
            """Read the captured consent prerequisites under the lane lifetime.

            Args:
                cancelled (Event): Read-lane generation cancellation fence.
                publish (Callable[[AdminAuthorizationPreflight], None]):
                    Queued sink for the captured exact result.
            Returns:
                None: Publishes one observation only while it remains current.
            """
            result = self._read_admin_authorization_preflight(
                generation, issuer, opening_address, session, identity,
                connections, profile, cancelled,
            )
            if cancelled.is_set():
                raise ReadCancelled
            publish(result)

        self._admin_authorization_preflight.submit(read)

    @staticmethod
    def _read_admin_authorization_preflight(
        generation: int, issuer: str, opening_address: str,
        session: LinkingSession, identity: tuple[str, int],
        connections: ConnectionActions | None, profile: Path,
        cancelled: Event,
    ) -> AdminAuthorizationPreflight:
        """Capture the existing Admin scope, target, binding and vault state.

        Args:
            generation (int): Exact consent submission that requested the read.
            issuer (str): Validated issuer submitted by the operator.
            opening_address (str): Address visible at admission time.
            session (LinkingSession): Existing approved Photos session.
            identity (tuple[str, int]): Exact issuer and user ID for that session.
            connections (ConnectionActions | None): Existing upload-mode owner.
            profile (Path): Exact profile owning the native hint and vault.
            cancelled (Event): Read-lane cancellation fence.
        Returns:
            AdminAuthorizationPreflight: Read-only observations for exact handoff.
        Raises:
            ReadCancelled: The consent read was withdrawn before completion.
        """
        if cancelled.is_set():
            raise ReadCancelled
        available = session.available()
        matches_issuer = session.matches_issuer(identity[0])
        uploads = session.can_upload()
        current_scope = session.approved_scope()
        mode = None
        target = None
        matched_binding = None
        matched_store = None
        upgrade_target = None
        mode_readable = False
        if connections is not None:
            try:
                mode = connections.saved()
                target = connections.active()
            except RuntimeError:
                mode = None
                target = None
                mode_readable = False
            else:
                mode_readable = True
        if cancelled.is_set():
            raise ReadCancelled
        same_account_mode = bool(
            mode is not None and mode.mode == 'linked'
            and (mode.issuer, mode.account_id) == identity
        )
        same_account_target = bool(
            target is not None and (target.issuer, target.user_id) == identity
        )
        exact_target_mode = bool(
            same_account_mode and same_account_target and mode is not None
            and target is not None and mode.gallery_id == target.gallery_id
            and mode.scope == target.session.approved_scope()
            and target.session.available() and target.session.can_upload()
            and target.session.matches_issuer(identity[0])
        )
        if (connections is not None and mode_readable
                and (exact_target_mode or not same_account_mode and not same_account_target)
                and (exact_target_mode or not uploads)
                and (exact_target_mode or current_scope.endswith(' offline_access'))):
            try:
                observed_binding = saved_desktop_gallery_binding(
                    profile / 'offline-link.json', identity[0],
                )
                observed_store = desktop_upload_vault(profile)
            except (OSError, RuntimeError, ValueError):
                observed_binding = None
                observed_store = None
            expected_scope = (
                mode.scope if exact_target_mode and mode is not None else current_scope
            )
            if (observed_store is not None and observed_binding is not None
                    and (observed_binding.issuer, observed_binding.account_id,
                         observed_binding.scope)
                    == (*identity, expected_scope)):
                matched_binding = observed_binding
                matched_store = observed_store
                if exact_target_mode:
                    upgrade_target = target
        if cancelled.is_set():
            raise ReadCancelled
        return AdminAuthorizationPreflight(
            generation, issuer, opening_address, session, identity, connections, profile,
            available, matches_issuer, uploads, current_scope, mode_readable,
            mode, target, matched_binding, matched_store, upgrade_target,
        )

    def _receive_admin_authorization_preflight(
        self, result: AdminAuthorizationPreflight,
    ) -> None:
        """Admit an exact consent continuation only for its original view.

        Args:
            result (AdminAuthorizationPreflight): Worker-owned read snapshot.
        Returns:
            None: Continues unchanged consent or leaves the current view intact.
        """
        dialog = self._authorization_dialog
        submit = self._authorization_submit
        if (not self._admin_preflight_pending
                or result.generation != self._admin_preflight_generation):
            return
        if (self._session is not result.session
                or self._identity != result.identity
                or self.connections is not result.connections
                or self.profile != result.profile
                or self.gallery_address != result.opening_address
                or dialog is None or submit is None
                or submit.property('authorizationSubmittedIssuer') != result.issuer):
            self._cancel_admin_authorization_preflight()
            self._sync_authorization_dialog()
            return
        self._admin_preflight_pending = False
        if not result.available or not result.matches_issuer:
            self.status_message('Gallery connection is unavailable.')
            self._sync_authorization_dialog()
            return
        self._sync_authorization_dialog()
        self._authorize(
            result.uploads, admin_previous=result.identity,
            address_override=result.issuer, _admin_preflight=result,
        )

    def _admin_authorization_preflight_finished(self, failure: str) -> None:
        """Report an unavailable local preflight without changing permissions.

        Args:
            failure (str): Sanitized read-lane failure class, or empty success.
        Returns:
            None: Leaves the existing approved Photos session unchanged.
        """
        if not self._admin_preflight_pending or not failure:
            return
        self._admin_preflight_pending = False
        self._admin_preflight_generation += 1
        self._sync_authorization_dialog()
        self.status_message('Gallery connection is unavailable.')

    def _cancel_admin_authorization_preflight(self) -> None:
        """Withdraw pending consent reads after dialog or view cancellation.

        Returns:
            None: Prevents a withdrawn address choice from starting authorization.
        """
        if not self._admin_preflight_pending:
            return
        self._admin_preflight_pending = False
        self._admin_preflight_generation += 1
        self._admin_authorization_preflight.cancel()
        self._sync_connection_state()
    def reconnect_uploads(self) -> None:
        """Reconnect the exact previously selected gallery and Admin account.

        Returns:
            None: Verifies the saved target through renewed browser consent.
        """
        try:
            saved = self.connections.saved() if self.connections is not None else None
            if saved is not None and saved.mode == 'linked':
                self._authorize(True, saved)
            else:
                self.status_message('Gallery connection is unavailable.')
        except RuntimeError:
            self.status_message('Gallery connection is unavailable.')

    def _start_saved_link_reapproval(
        self, startup_expected: ModeRecord | None = None,
    ) -> None:
        """Read exact saved-link authority before starting fresh consent.

        Args:
            startup_expected (ModeRecord | None): Exact mode retained by failed
                startup restore, or None for a direct operator Reapprove action.
        Returns:
            None: Admits one cancellable read without changing current Photos access.
        """
        connections = self.connections
        if connections is None or not self._can_disconnect():
            return
        self._saved_reapproval_generation += 1
        generation = self._saved_reapproval_generation
        profile = self.profile
        opening_address = self.gallery_address
        previous_session, previous_identity = self._session, self._identity
        self._saved_reapproval_startup_expected = startup_expected
        self._saved_reapproval_pending = True
        self._sync_connection_state()
        self.status_message(gettext('Checking the securely saved connection…'))

        def inspect(
            cancelled: Event,
            publish: Callable[[SavedLinkReapprovalPreflight], None],
        ) -> None:
            """Read saved mode, target, binding and store off the Qt thread.

            Args:
                cancelled (Event): Exact lane generation withdrawal fence.
                publish (Callable[[SavedLinkReapprovalPreflight], None]):
                    Queued result receiver for this explicit command.
            Returns:
                None: Publishes only a complete exact saved-link observation.
            """
            if cancelled.is_set():
                raise ReadCancelled
            saved = connections.saved()
            target = connections.active()
            if (saved is None or saved.mode != 'linked' or not saved.issuer
                    or saved.account_id is None or saved.gallery_id is None
                    or not saved.scope or 'gallery:upload' not in saved.scope.split()
                    or startup_expected is not None and saved != startup_expected
                    or linking_issuer(saved.issuer + '/index.php') != saved.issuer):
                raise LinkingError('Gallery connection is unavailable.')
            issuer = saved.issuer
            if target is not None and (
                target.issuer != issuer or target.user_id != saved.account_id
                or target.gallery_id != saved.gallery_id
                or target.session.approved_scope() != saved.scope
                or not target.session.available()
                or not target.session.can_upload()
                or not target.session.matches_issuer(issuer)
            ):
                raise LinkingError('Gallery connection is unavailable.')
            if cancelled.is_set():
                raise ReadCancelled
            binding = saved_desktop_gallery_binding(
                profile / 'offline-link.json', issuer,
            )
            expected_binding = (issuer, saved.account_id, saved.scope)
            offline_scope = 'offline_access' in saved.scope.split()
            if (binding is not None and (binding.issuer, binding.account_id, binding.scope)
                    != expected_binding):
                raise LinkingError('The securely saved gallery connection is unavailable.')
            store = desktop_upload_vault(profile)
            if (offline_scope and (store is None or binding is None
                                   and store.read(issuer, saved.account_id) is not None)):
                raise LinkingError('The securely saved gallery connection is unavailable.')
            if binding is not None and store is None:
                raise LinkingError('The securely saved gallery connection is unavailable.')
            if cancelled.is_set():
                raise ReadCancelled
            if (connections.saved() != saved or connections.active() is not target):
                raise ReadCancelled
            authority = ScopeLinkAuthority(
                connections, profile, issuer, saved, target, binding,
            )
            publish(SavedLinkReapprovalPreflight(
                generation, authority, previous_session, previous_identity,
                opening_address, startup_expected,
            ))

        self._saved_link_reapproval.submit(inspect)

    def _receive_saved_link_reapproval(
        self, result: SavedLinkReapprovalPreflight,
    ) -> None:
        """Continue consent only for the original Photos and mode owners.

        Args:
            result (SavedLinkReapprovalPreflight): Exact worker observation.
        Returns:
            None: Starts the shared authorization owner or leaves the view intact.
        """
        if (not self._saved_reapproval_pending
                or result.generation != self._saved_reapproval_generation):
            return
        authority = result.authority
        if (self.connections is not authority.connections
                or self.profile != authority.profile
                or self._session is not result.previous_session
                or self._identity != result.previous_identity
                or self.gallery_address != result.opening_address
                or result.startup_expected is not None
                and self._startup_saved_mode != result.startup_expected):
            self._cancel_saved_link_reapproval()
            return
        saved = authority.saved
        if saved is None:
            self._cancel_saved_link_reapproval()
            self.status_message('The securely saved gallery connection is unavailable.')
            return
        self._saved_reapproval_pending = False
        self._saved_reapproval_startup_expected = None
        self._sync_connection_state()
        self._authorize(
            True, saved, reapprove=True, _saved_link_reapproval=result,
        )

    def _saved_link_reapproval_finished(self, failure: str) -> None:
        """Leave saved mode unchanged when exact preflight cannot complete.

        Args:
            failure (str): Sanitized lane failure class, or empty success.
        Returns:
            None: Clears pending presentation and preserves the old Photos grant.
        """
        if not self._saved_reapproval_pending or not failure:
            return
        startup_expected = self._saved_reapproval_startup_expected
        self._saved_reapproval_pending = False
        self._saved_reapproval_startup_expected = None
        self._saved_reapproval_generation += 1
        if (startup_expected is not None
                and self._startup_saved_mode == startup_expected):
            self._startup_saved_mode = None
            self.link_button.setText(tr(self.language, 'linking_start'))
        self._sync_connection_state()
        self.status_message('The securely saved gallery connection is unavailable.')

    def _cancel_saved_link_reapproval(self) -> None:
        """Fence a withdrawn Reapprove read before any browser or storage effect.

        Returns:
            None: Clears only the pending observation and leaves current grants live.
        """
        if not self._saved_reapproval_pending:
            return
        self._saved_reapproval_pending = False
        self._saved_reapproval_startup_expected = None
        self._saved_reapproval_generation += 1
        self._saved_link_reapproval.cancel()
        self._sync_connection_state()

    def reapprove_uploads(self) -> None:
        """Request fresh browser consent for the exact selected saved upload mode.

        Returns:
            None: Replacement requires explicit consent for the same account,
                gallery and approved scope.
        """
        self._start_saved_link_reapproval()
    def _reapprove_startup_saved(self) -> None:
        """Reapprove only the exact linked mode retained by failed startup restore.

        Returns:
            None: Starts explicit browser consent for the captured saved binding.
        """
        saved = self._startup_saved_mode
        if (saved is None or saved.mode != 'linked' or self.busy()
                or self._authorization_active or self._startup_browse):
            return
        self._start_saved_link_reapproval(saved)
    def forget_uploads(self) -> None:
        """Ask about removing the currently displayed saved local credential.

        Returns:
            None: The worker verifies the projected selection before any removal.
        """
        connections = self.connections
        if (connections is None or self._authorization_active
                or not self._can_disconnect()):
            return
        present = connections.present_mode
        saved = present() if present is not None else None
        if (saved is None or saved.mode != 'linked' or not saved.issuer
                or not saved.scope or not saved.scope.endswith(' offline_access')):
            self.status_message('The securely saved gallery connection is unavailable.')
            return
        if self._confirm_forget_uploads(saved.issuer) and self.connections is connections:
            self._forget_verified_uploads(connections, saved)

    def _confirm_forget_uploads(self, issuer: str) -> bool:
        """Ask for one explicit, site-specific local removal decision.

        Args:
            issuer (str): Installation whose saved credential will be removed.
        Returns:
            bool: The operator chose the action labeled Forget saved link.
        """
        prompt = QMessageBox(self._scope_dialog or self)
        prompt.setIcon(QMessageBox.Icon.Question)
        prompt.setWindowTitle(gettext('Forget saved link'))
        prompt.setTextFormat(Qt.TextFormat.PlainText)
        prompt.setText(gettext(
            'Remove the saved local credential? The current session remains active. '
            'This does not revoke the server grant. Manage gallery links to review or revoke it.',
        ))
        prompt.setInformativeText(issuer)
        forget = prompt.addButton(
            gettext('Forget saved link'), QMessageBox.ButtonRole.DestructiveRole,
        )
        cancel = prompt.addButton(QMessageBox.StandardButton.Cancel)
        cancel.setText(gettext('Cancel'))
        prompt.setDefaultButton(cancel)
        prompt.setEscapeButton(cancel)
        prompt.exec()
        return prompt.clickedButton() is forget

    def _forget_verified_uploads(
        self, connections: ConnectionActions, saved: ModeRecord, *,
        scope_authority: ScopeLinkAuthority | None = None,
    ) -> None:
        """Send an explicitly confirmed Forget to the current native owner.

        Args:
            connections (ConnectionActions): Original profile's authority.
            saved (ModeRecord): Exact displayed and confirmed linked mode.
            scope_authority (ScopeLinkAuthority | None): The exact hint and
                target Manage verified before confirmation, if opened there.
        Returns:
            None: One maintenance worker owns removal until the vault settles.
        """
        profile = self.profile

        def remove(cancelled: Event) -> None:
            """Remove only the local binding owned by the confirmed mode.

            Args:
                cancelled (Event): Lifetime of the explicit local removal.
            Returns:
                None: Any current same-scope bearer stays usable until expiry.
            """
            hold = connections.hold_link_authority
            active = scope_authority.target if scope_authority else connections.active()
            with hold(saved, active) if hold is not None else nullcontext():
                if cancelled.is_set():
                    raise ReadCancelled
                if scope_authority is not None:
                    scope_authority.verify(cancelled)
                elif connections.saved() != saved:
                    raise LinkingError('Gallery connection is unavailable.')
                forget_browser_upload_grant(
                    profile, saved, expected_binding=(
                        scope_authority.binding if scope_authority is not None else None
                    ),
                )
                if (active is not None and active.issuer == saved.issuer
                        and active.user_id == saved.account_id
                        and active.session.approved_scope() == saved.scope):
                    active.session.disable_renewal()

        self._run_gallery_action(remove, gettext_noop(
            'Saved local credential removed; the current session and server grant may still exist.',
        ), protects_link=True)
    def unlink(self) -> None:
        """Withdraw the selected gallery approval through its existing owner.

        Returns:
            None: Removes only the current grant and keeps its saved destination
                eligible for the normal verified reconnect and recovery workflow.
        """
        if self._identity is not None and self._session is not None:
            issuer, account = self._identity
            self._unlink_site(issuer, site=DesktopLinkedSite(issuer, self._session, account))

    def _unlink_site(
        self, issuer: str, *, site: DesktopLinkedSite | None = None,
        scope_authority: ScopeLinkAuthority | None = None,
    ) -> None:
        """Remove one selected pairing through the exact session or vault binding.

        Args:
            issuer (str): Canonical installation selected for removal.
            site (DesktopLinkedSite | None): Exact session for a direct disconnect.
                None resolves the site's current live or saved pairing.
            scope_authority (ScopeLinkAuthority | None): Original verified mode,
                upload owner and hint when invoked from Manage.
        Returns:
            None: Starts guarded removal, or retains the pairing on refusal.
        """
        if not issuer or not self._can_disconnect():
            return
        if (self._authorization_active or self._startup_browse
                or self._pending_live_site is not None):
            self.status_message('Wait for the current gallery request to finish.')
            return
        if site is None:
            site = find_live_link(self._live_sites(), issuer)
        hint = self.profile / 'offline-link.json'
        saved_binding = None
        if site is None:
            try:
                saved_binding = saved_desktop_gallery_binding(hint, issuer)
            except (OSError, RuntimeError, ValueError):
                self.status_message('The securely saved gallery connection is unavailable.')
                return
            if saved_binding is None:
                return
        session = site.session if site is not None else None
        self._retire_preload()
        self._keepalive.cancel()
        if session is not None and session is self._session:
            self._load.cancel()
            self._details.cancel()
            self._cancel_thumbnail_group()
        QT_PHOTOS_LOGGER.info('Qt gallery unlink: stage=started')
        self.status_message('Removing the saved connection…')
        self.link_action_reported.emit(self.status.text())

        def remove(cancelled: Event) -> UnlinkedSite:
            """Remove only this exact binding and request its one server revocation.

            Args:
                cancelled (Event): Lifetime of the guarded unlink operation.
            Returns:
                UnlinkedSite: Exact local unlink and its sanitized server outcome.
            """
            with scope_authority.hold() if scope_authority is not None else nullcontext():
                if cancelled.is_set():
                    raise ReadCancelled
                scope = session.approved_scope() if session is not None else ''
                binding = saved_binding
                if site is not None:
                    current = (
                        scope_authority.binding if scope_authority is not None
                        else saved_desktop_gallery_binding(hint, issuer)
                    )
                    if (current is not None and current.account_id == site.user_id
                            and current.scope == scope):
                        binding = current
                store = desktop_upload_vault(hint.parent) if binding is not None else None
                if scope_authority is not None:
                    scope_authority.verify(cancelled)
                    if session is None or not session.available():
                        raise LinkingError('Gallery connection is unavailable.')
                if site is not None and sys.platform == 'darwin':
                    transient = load_transient(issuer)
                    if (transient is not None and transient.account_id == site.user_id
                            and transient.scope == scope):
                        delete_transient(issuer)
                revoked = None
                if binding is not None:
                    if store is None:
                        raise LinkingError('Secure storage is unavailable.')
                    revoked = revoke_saved_gallery_grant(
                        hint.parent, issuer, binding.account_id, binding, store,
                    )
                if session is not None:
                    session.disable_renewal()
                    if revoked is None:
                        try:
                            session.revoke()
                        except (RuntimeError, OSError):
                            revoked = False
                        else:
                            revoked = True
                    session.close()
                return UnlinkedSite(session, bool(revoked))

        self._run_gallery_action(
            remove, '', protects_link=True, failure_caption=gettext_noop(
                'The saved secure reconnect could not be removed. The gallery remains connected.',
            ),
        )
        self._unlink_pending = self._maintenance_busy
        self._sync_authorization_dialog()
    def _authorize(
        self, uploads: bool, saved: ModeRecord | None = None, *,
        admin_previous: tuple[str, int] | None = None,
        reapprove: bool = False,
        address_override: str | None = None,
        requested_scope: str | None = None,
        anchor: QWidget | None = None,
        upload_gallery: int | None = None,
        scope_authority: ScopeLinkAuthority | None = None,
        _admin_preflight: AdminAuthorizationPreflight | None = None,
        _saved_link_reapproval: SavedLinkReapprovalPreflight | None = None,
    ) -> None:
        """Obtain an explicit scoped grant without admitting background transfers.

        Args:
            uploads (bool): Request upload permission in addition to browsing.
            saved (ModeRecord | None): Original target when explicitly reconnecting.
            admin_previous (tuple[str, int] | None): Current verified site and
                account for a separately approved Admin grant.
            reapprove (bool): Request a new browser handoff for the exact saved scope.
            address_override (str | None): Validated address submitted by the
                persistent Photos authorization dialog.
            requested_scope (str | None): Exact scope chosen in the management
                controls, never a persisted upload-target transition.
            anchor (QWidget | None): Visible header trigger for the address chooser.
            upload_gallery (int | None): Exact gallery already chosen for uploads
                on the current read-only connection, or None for link-only work.
            scope_authority (ScopeLinkAuthority | None): Exact mode, active
                owner and hint from Manage. Required for a scoped request.
            _admin_preflight (AdminAuthorizationPreflight | None): Exact
                background-read result for the explicit Admin consent submission.
            _saved_link_reapproval (SavedLinkReapprovalPreflight | None): Exact
                read result for saved-link reapproval.
        Returns:
            None: Opens approval and mounts a verified live gallery catalogue.
        """
        if uploads or saved is not None or admin_previous is not None:
            if not self._can_disconnect():
                return
        elif not self._can_switch_photos_site():
            return
        if requested_scope is not None and (
            saved is not None or admin_previous is not None or self._session is not None
            or scope_base(requested_scope) is None or scope_authority is None
            or scope_authority.connections is not self.connections
            or scope_authority.issuer != address_override
        ):
            self.status_message('Gallery connection is unavailable.')
            return
        if self._pending_live_site is not None:
            self.status_message('Wait for the current gallery request to finish.')
            return
        if self._admin_preflight_pending and _admin_preflight is None:
            self.status_message('Wait for the current gallery request to finish.')
            return
        if self._saved_reapproval_pending and _saved_link_reapproval is None:
            self.status_message('Wait for the current gallery request to finish.')
            return
        if address_override is None and (saved is None or admin_previous is not None):
            self._open_authorization_dialog(
                uploads, saved, admin_previous, reapprove, anchor=anchor,
            )
            return
        if admin_previous is not None:
            address = admin_previous[0]
        elif address_override is not None:
            address = address_override
        elif saved is None:
            address = self.gallery_address
        else:
            address = saved.issuer or ''
        current, current_identity = self._session, self._identity
        opening_local_photos = self._local_photos_active
        connections = self.connections
        opening_address = self.gallery_address
        reapproval_authority = None
        if reapprove and _saved_link_reapproval is None:
            self._start_saved_link_reapproval(saved)
            return
        if reapprove and _saved_link_reapproval is not None:
            preflight = _saved_link_reapproval
            reapproval_authority = preflight.authority
            if (saved != reapproval_authority.saved
                    or connections is not reapproval_authority.connections
                    or self.profile != reapproval_authority.profile
                    or address != reapproval_authority.issuer
                    or self._session is not preflight.previous_session
                    or self._identity != preflight.previous_identity
                    or opening_address != preflight.opening_address
                    or preflight.generation != self._saved_reapproval_generation):
                self.status_message('The securely saved gallery connection is unavailable.')
                return
        if admin_previous is not None and _admin_preflight is None:
            if address_override is None:
                self.status_message('Gallery connection is unavailable.')
                return
            self._start_admin_authorization_preflight(admin_previous, address_override)
            return
        if admin_previous is not None and _admin_preflight is not None:
            preflight = _admin_preflight
            if (preflight.issuer != address_override
                    or preflight.generation != self._admin_preflight_generation
                    or preflight.session is not current
                    or preflight.identity != admin_previous
                    or preflight.identity != current_identity
                    or preflight.connections is not connections
                    or preflight.profile != self.profile
                    or preflight.opening_address != opening_address
                    or not preflight.available or not preflight.matches_issuer):
                self.status_message('Gallery connection is unavailable.')
                return
            current = preflight.session
        if upload_gallery is not None and (
            not uploads or saved is not None or admin_previous is not None
            or requested_scope is not None or connections is None or current is None
            or current_identity is None or address != current_identity[0]
            or not self._owns_gallery(current, upload_gallery)
        ):
            self.status_message('Gallery connection is unavailable.')
            return
        admin_mode_snapshot = None
        admin_target_snapshot = None
        admin_binding_snapshot = None
        admin_store = None
        admin_upgrade_target = None
        if admin_previous is not None:
            if current is None or _admin_preflight is None:
                self.status_message('Gallery connection is unavailable.')
                return
            admin_mode_snapshot = _admin_preflight.mode
            admin_target_snapshot = _admin_preflight.target
            admin_binding_snapshot = _admin_preflight.binding
            admin_store = _admin_preflight.store
            admin_upgrade_target = _admin_preflight.upgrade_target
            if admin_upgrade_target is not None:
                # The worker will verify these exact observations immediately
                # before browser handoff and again before committing the upgrade.
                scope_authority = ScopeLinkAuthority(
                    connections, self.profile, admin_previous[0],
                    admin_mode_snapshot, admin_upgrade_target,
                    admin_binding_snapshot,
                )
        fresh_browse = (
            requested_scope is None and saved is None
            and admin_previous is None and not uploads
        )
        prefer_upload = fresh_browse and connections is not None
        reusable = None
        if (admin_previous is None and saved is not None and not reapprove and current is not None
                and self._identity == (saved.issuer, saved.account_id)
                and current.available() and current.can_upload()
                and current.approved_scope() == saved.scope):
            reusable = current
        preserve_current = (
            admin_previous is not None or saved is None or reusable is not None
            or reapproval_authority is not None
        )
        preserve_reapproval_view = reapproval_authority is not None and (
            current is not None or opening_local_photos
        )
        if not preserve_current:
            self.disconnect()
        if self._attempt is not None:
            self._attempt.close()
        attempt = None
        try:
            issuer = linking_issuer(address)
            if fresh_browse and issuer:
                live_site = find_live_link(self._live_sites(), issuer)
                if live_site is not None:
                    self._select_live_site(live_site)
                    return
            if requested_scope is not None:
                scope = requested_scope
            elif admin_previous is not None:
                scope = (
                    UPLOAD_SCOPE if uploads or admin_upgrade_target is not None
                    else GALLERIES_SCOPE
                )
            elif saved is not None:
                scope = saved.scope
            else:
                scope = UPLOAD_SCOPE if uploads else GALLERIES_SCOPE
            if scope is None:
                raise LinkingError('Saved gallery access is unavailable.')
            if reusable is None and (
                admin_previous is not None or reapprove
                or not (saved is not None and scope.endswith(' offline_access'))
            ):
                attempt = LinkingAttempt(issuer, scope=scope)
        except LinkingError:
            if self._authorization_status is not None:
                self._authorization_status.setText(gettext("Gallery connection is unavailable."))
                self._authorization_status.show()
            else:
                self.status.setText(gettext("Gallery connection is unavailable."))
            return
        self._pending_live_site = None
        self._startup_browse = False
        self._attempt = attempt
        if not preserve_reapproval_view:
            self._retire_preload()
        self._authorization_active = True
        scope_write = (
            LinkWriteOwner()
            if scope_authority is not None or reapproval_authority is not None
            else None
        )
        self._scope_link_write = scope_write
        if scope_write is not None:
            self._link_write = scope_write
        self._authorization_failure = ''
        self._selecting_saved_target = (
            saved is not None or upload_gallery is not None
        )
        self._link_cancel_button.setVisible(
            self._authorization_dialog is None and not self._selecting_saved_target,
        )
        self.link_button.setEnabled(False)
        saved_link_prompt = gettext("Checking the securely saved connection…")
        self.status.setText(
            tr(self.language, 'linking_requesting') if attempt is not None
            else saved_link_prompt
        )
        self._sync_authorization_dialog()
        if not preserve_reapproval_view:
            self.progress.hide()
        self._sync_connection_state()
        if self._selecting_saved_target:
            self.work_changed.emit(True)

        def present_scope(expected_target: LinkedUploadTarget | None = None) -> bool:
            """Keep the queued grant out of a newer Photos or mode selection.

            Args:
                expected_target (LinkedUploadTarget | None): Newly published
                    same-gallery owner when reapproval replaced a grant.
            Returns:
                bool: The original display still owns the worker-verified grant.
            """
            if ((scope_authority is None and reapproval_authority is None)
                    or not self._authorization_active
                    or self.connections is not connections or self._session is not current
                    or self._identity != current_identity or self.gallery_address != opening_address
                    or (reapproval_authority is not None
                        and self._local_photos_active != opening_local_photos)):
                return False
            present = connections.present_mode if connections is not None else None
            present_target = connections.present_target if connections is not None else None
            try:
                expected_mode = (
                    scope_authority.saved if scope_authority is not None
                    else reapproval_authority.saved
                )
                return (present is None or present() == expected_mode) and (
                    expected_target is None or present_target is None
                    or present_target() is expected_target
                )
            except RuntimeError:
                return False

        def authorize(
            cancelled: Event,
            publish: Callable[[PhotosLoadResult], None],
        ) -> None:
            """Exchange an explicit browser grant and verify its exact scope.

            Args:
                cancelled (Event): Current linking operation cancellation.
                publish (Callable[[PhotosLoadResult], None]): Queued receiver for
                    approved grants, authorized catalogues and progress.
            Returns:
                None: Transfers a live authorized grant or closes it on failure.
            """
            session = reusable
            saved_storage_unavailable = False
            step = 'restore'
            try:
                if scope_authority is not None:
                    scope_authority.verify(cancelled)
                if reapproval_authority is not None:
                    reapproval_authority.verify(cancelled)
                    if connections is None or connections.select_reapproved is None:
                        raise LinkingError('Gallery connection is unavailable.')
                expected_mode = (
                    connections.saved() if upload_gallery is not None
                    and connections is not None else saved
                )
                store = admin_store
                reapproval_binding = (
                    reapproval_authority.binding
                    if reapproval_authority is not None else None
                )
                refresh = None
                refresh_deadline = None
                if attempt is not None:
                    if fresh_browse:
                        try:
                            if self._publish_saved_browse(issuer, cancelled, publish):
                                return
                        except CredentialStoreUnavailable:
                            # Explicit Connect may continue with browser consent
                            # when a saved native grant cannot be read safely.
                            saved_storage_unavailable = True
                        except (LinkingReconnectRequired, LinkingRefreshRejected):
                            # An explicit Connect may ask the user for fresh consent.
                            pass
                    if cancelled.is_set():
                        raise ReadCancelled
                    if fresh_browse or (
                        uploads and self.connections is not None
                        and (reapprove or (saved is None and admin_previous is None))
                    ) or (requested_scope is not None
                          and 'offline_access' in requested_scope.split()):
                        store = (
                            None if saved_storage_unavailable
                            else desktop_upload_vault(self.profile)
                        )
                    if cancelled.is_set():
                        raise ReadCancelled
                    if reapprove and scope.endswith(' offline_access') and store is None:
                        raise LinkingError('The securely saved gallery connection is unavailable.')
                    if (requested_scope is not None
                            and 'offline_access' in requested_scope.split()
                            and store is None):
                        raise LinkingError('Secure offline storage is unavailable.')
                    step = 'request'
                    request = attempt.push_request(
                        prefer_upload=prefer_upload,
                        prefer_admin_media=(
                            admin_previous is not None
                            or saved is None and requested_scope is None
                        ),
                        require_admin_media=admin_previous is not None,
                        prefer_rolling=(
                            store is not None and (
                                admin_upgrade_target is not None
                                or saved is None and requested_scope is None
                            )
                        ),
                        prefer_presentation=(
                            saved is None and requested_scope is None
                        ),
                    )
                    if cancelled.is_set():
                        raise ReadCancelled
                    if scope_authority is not None:
                        step = 'authority'
                        scope_authority.verify(cancelled)
                    if reapproval_authority is not None:
                        step = 'authority'
                        reapproval_authority.verify(cancelled)
                    step = 'browser'
                    if not webbrowser.open(request.authorization_url):
                        raise LinkingError("Browser could not open the approval page.")
                    publish(LinkingProgress(tr(self.language, 'linking_approve_browser')))
                    step = 'callback'
                    if attempt.wait_for_callback() != "approved" or cancelled.is_set():
                        raise LinkingError("Browser access was not approved.")
                    if scope_authority is not None:
                        step = 'authority'
                        scope_authority.verify(cancelled)
                    if reapproval_authority is not None:
                        step = 'authority'
                        reapproval_authority.verify(cancelled)
                    step = 'exchange'
                    publish(LinkingProgress(gettext('Checking the approved identity…')))
                    if attempt.requests_offline_access():
                        exchange_started = time.monotonic()
                        session, refresh, lifetime = attempt.exchange_offline_once()
                        refresh_deadline = exchange_started + lifetime
                    else:
                        session = attempt.exchange_once()
                elif session is None:
                    assert saved is not None
                    session = open_saved_upload_session(self.profile, saved, cancelled)
                step = 'identity'
                if requested_scope is None:
                    request_upload = uploads or admin_upgrade_target is not None
                    if (request_upload and not session.can_upload()
                            or not request_upload and (
                                not session.can_read_media()
                                or session.can_upload() and not prefer_upload
                            )):
                        raise LinkingError('Gallery connection is unavailable.')
                else:
                    requested_tokens = set(requested_scope.split())
                    approved_scope = session.approved_scope()
                    approved_tokens = set(approved_scope.split())
                    if (
                        not requested_tokens.issubset(approved_tokens)
                        or approved_tokens - requested_tokens - {'galleries:search'}
                        or scope_base(approved_scope) != scope_base(requested_scope)
                        or not session.matches_issuer(issuer)
                    ):
                        raise LinkingError('Gallery connection is unavailable.')
                    selected_permissions = (
                        ('galleries:list', session.can_list_galleries()),
                        ('gallery:upload', session.can_upload()),
                        ('gallery:read', session.can_read_gallery_detail()),
                        ('galleries:create', session.can_create_gallery()),
                        ('gallery:visibility', session.can_change_gallery_visibility()),
                    )
                    if any(
                        token in requested_tokens and not admitted
                        for token, admitted in selected_permissions
                    ):
                        raise LinkingError('Gallery connection is unavailable.')
                    if (('media:read' in requested_tokens or 'media:admin' in requested_tokens)
                            and not session.can_read_media()):
                        raise LinkingError('Gallery connection is unavailable.')
                identity = session.identity()
                if upload_gallery is not None and current_identity != (issuer, identity.user_id):
                    raise LinkingError('Gallery connection is unavailable.')
                if admin_previous is not None and (
                    not session.can_read_admin_media() or identity.user_id != admin_previous[1]
                ):
                    raise LinkingError('Admin photo access is unavailable.')
                if (reapproval_authority is not None
                        and 'offline_access' in scope.split() and refresh is None):
                    raise LinkingError('The securely saved gallery connection is unavailable.')
                target = None
                selected = None
                if admin_upgrade_target is not None:
                    if (self.connections is None or admin_mode_snapshot is None
                            or admin_binding_snapshot is None or admin_store is None
                            or admin_upgrade_target.issuer != issuer
                            or admin_upgrade_target.user_id != identity.user_id
                            or admin_mode_snapshot.gallery_id != admin_upgrade_target.gallery_id
                            or admin_mode_snapshot.scope != admin_binding_snapshot.scope
                            or session.approved_scope() == admin_binding_snapshot.scope
                            or not session.can_upload()
                            or not session.can_read_admin_media()):
                        raise LinkingError('Admin photo access is unavailable.')
                    target = verify_linked_upload_target(
                        session, issuer, identity.user_id, session.approved_scope(),
                        admin_upgrade_target.gallery_id, cancelled,
                    )
                elif saved is not None:
                    if (self.connections is None or saved.account_id != identity.user_id
                            or saved.gallery_id is None or saved.scope != session.approved_scope()):
                        raise LinkingError('Gallery connection is unavailable.')
                    target = verify_linked_upload_target(
                        session, issuer, identity.user_id, session.approved_scope(),
                        saved.gallery_id, cancelled,
                    )
                    if cancelled.is_set() or self.connections.saved() != saved:
                        raise ReadCancelled
                elif upload_gallery is not None:
                    target = verify_linked_upload_target(
                        session, issuer, identity.user_id, session.approved_scope(),
                        upload_gallery, cancelled,
                    )
                step = 'catalogue'
                if not preserve_reapproval_view:
                    publish(LinkingProgress(gettext('Loading galleries…')))
                galleries = (
                    read_gallery_tree(session, cancelled)
                    if not preserve_reapproval_view and session.can_list_galleries() else ()
                )
                if (admin_upgrade_target is not None and refresh is not None
                        and refresh_deadline is not None and admin_store is not None):
                    remaining = int(refresh_deadline - time.monotonic())
                    if cancelled.is_set() or remaining <= 0 or target is None:
                        raise ReadCancelled
                    binding = OfflineBinding(issuer, identity.user_id, session.approved_scope())
                    if (self.connections is None
                            or self.connections.saved() != admin_mode_snapshot
                            or self.connections.active() is not admin_upgrade_target
                            or saved_desktop_gallery_binding(
                                self.profile / 'offline-link.json', issuer,
                            ) != admin_binding_snapshot):
                        raise LinkingError('Saved gallery credential changed.')
                    tree_state = load_photos_tree_preferences(
                        photos_account_tree_path(self.profile, issuer, identity.user_id),
                    )
                    publish(PhotosUploadUpgrade(
                        session, current, target, admin_mode_snapshot,
                        admin_upgrade_target, binding, admin_store,
                        admin_binding_snapshot.scope, refresh, refresh_deadline,
                        galleries, tree_state,
                    ))
                    session = None
                    return
                if scope_authority is not None:
                    assert scope_write is not None
                    path = photos_account_tree_path(
                        scope_authority.profile, issuer, identity.user_id,
                    )
                    tree_state = load_photos_tree_preferences(path)
                    step = 'storage'
                    with scope_authority.hold():
                        scope_authority.verify(cancelled)
                        if not session.available():
                            raise LinkingError('Gallery connection is unavailable.')
                        if refresh is not None and refresh_deadline is not None and store is not None:
                            remaining = int(refresh_deadline - time.monotonic())
                            if remaining <= 0:
                                raise LinkingError('Secure offline storage is unavailable.')
                            approved_scope = session.approved_scope()
                            binding = OfflineBinding(issuer, identity.user_id, approved_scope)
                            hint = saved_offline_hint_path(
                                scope_authority.profile / 'offline-link.json', issuer, approved_scope,
                            )
                            with store.binding_transaction(issuer, identity.user_id):
                                if (load_offline_binding(hint, issuer) is not None
                                        or store.read(issuer, identity.user_id) is not None):
                                    raise LinkingError('Saved gallery credential changed.')
                                scope_write.begin(cancelled)
                                save_offline_binding(hint, binding)
                                try:
                                    store_approved_refresh(
                                        store, issuer, identity.user_id, approved_scope,
                                        refresh, remaining,
                                    )
                                except Exception:
                                    remove_offline_binding(hint, binding)
                                    raise
                        else:
                            scope_write.begin(cancelled)
                            remember_desktop_transient_link(session, identity.user_id)
                        writer = scope_authority.target
                        publish(LinkedPhotos(
                            session, issuer, identity.user_id, galleries, tree_state,
                            scope_fence=LinkPresentationFence(
                                present_scope, writer.session if writer is not None else None,
                            ),
                        ))
                    session = None
                    return
                if refresh is not None and refresh_deadline is not None and store is not None:
                    step = 'storage'
                    remaining = int(refresh_deadline - time.monotonic())
                    if fresh_browse and not session.can_upload():
                        persist_browser_gallery_grant(
                            self.profile, store, issuer, identity, session,
                            refresh, remaining, cancelled,
                        )
                    elif (saved is None and admin_upgrade_target is None and current is not None
                          and current_identity == (issuer, identity.user_id)
                          and not current.can_upload()
                          and current.approved_scope().endswith(' offline_access')):
                        if admin_previous is not None:
                            if (admin_store is None or admin_binding_snapshot is None
                                    or self.connections is None
                                    or self.connections.saved() != admin_mode_snapshot
                                    or self.connections.active() != admin_target_snapshot
                                    or saved_desktop_gallery_binding(
                                        self.profile / 'offline-link.json', issuer,
                                    ) != admin_binding_snapshot):
                                raise LinkingError('Saved gallery credential changed.')
                        if cancelled.is_set() or remaining <= 0 or not current.available():
                            raise ReadCancelled
                        prior_mode = self.connections.saved() if self.connections is not None else None
                        approved_scope = session.approved_scope()
                        if (prior_mode is not None and prior_mode.mode == 'linked'
                                and (prior_mode.issuer, prior_mode.account_id) == current_identity
                                and prior_mode.scope != approved_scope):
                            raise LinkingError('Reconnect with the original Watcher upload permissions.')
                        binding = OfflineBinding(issuer, identity.user_id, approved_scope)
                        persist_browser_scope_upgrade(
                            self.profile / 'offline-link.json', store, binding,
                            current.approved_scope(),
                            refresh, remaining,
                        )
                        current.disable_renewal()
                        hint = saved_offline_hint_path(
                            self.profile / 'offline-link.json', issuer, approved_scope,
                        )
                        enable_rolling_renewal(session, store, hint, binding)
                    else:
                        if reapproval_authority is not None:
                            assert scope_write is not None
                            with reapproval_authority.hold():
                                reapproval_authority.verify(cancelled)
                                if cancelled.is_set() or remaining <= 0:
                                    raise ReadCancelled
                                scope_write.begin(cancelled)
                                persist_browser_upload_grant(
                                    self.profile, store, issuer, identity, session,
                                    refresh, remaining, cancelled, previous_mode=saved,
                                )
                                reapproval_binding = OfflineBinding(
                                    issuer, identity.user_id, session.approved_scope(),
                                )
                        else:
                            persist_browser_upload_grant(
                                self.profile, store, issuer, identity, session, refresh,
                                remaining, cancelled,
                                previous_mode=saved if reapprove else None,
                            )
                elif (attempt is not None
                      and (not fresh_browse or store is not None)):
                    if reapproval_authority is not None:
                        assert scope_write is not None
                        with reapproval_authority.hold():
                            reapproval_authority.verify(cancelled)
                            scope_write.begin(cancelled)
                            remember_desktop_transient_link(session, identity.user_id)
                    else:
                        remember_desktop_transient_link(session, identity.user_id)
                if target is not None and admin_upgrade_target is None:
                    assert connections is not None
                    if cancelled.is_set() or connections.saved() != expected_mode:
                        raise ReadCancelled
                    step = 'target'
                    if reapproval_authority is not None:
                        assert scope_write is not None
                        if not scope_write.active():
                            scope_write.begin(cancelled)
                        if connections.select_reapproved is None:
                            raise LinkingError('Gallery connection is unavailable.')
                        connections.select_reapproved(
                            target, reapproval_authority.saved,
                            reapproval_authority.target, reapproval_binding,
                        )
                        # The accepted upload target now owns the grant. A stale
                        # or closed presentation cannot dispose of that grant.
                        session = None
                        if preserve_reapproval_view:
                            publish(SavedLinkReapproved(lambda: present_scope(target)))
                            return
                    else:
                        connections.select(target)
                    selected = target.gallery_id
                path = photos_account_tree_path(self.profile, issuer, identity.user_id)
                tree_state = load_photos_tree_preferences(path)
                if selected is not None:
                    tree_state = replace(tree_state, selected=selected)
                if reapproval_authority is not None:
                    assert target is not None
                    presentation_fence = LinkPresentationFence(
                        lambda: present_scope(target), target.session,
                    )
                    publish(LinkedPhotos(
                        target.session, issuer, identity.user_id, galleries, tree_state,
                        owns_session=False, scope_fence=presentation_fence,
                    ))
                    return
                publish(LinkedPhotos(
                    session, issuer, identity.user_id, galleries, tree_state,
                    owns_session=reusable is None,
                ))
                session = None
            except ReadCancelled:
                raise
            except Exception as error:
                if not cancelled.is_set():
                    caption = self._authorization_failure_caption(step, error)
                    publish(LinkingProgress(caption, failed=True))
                raise
            finally:
                try:
                    if attempt is not None:
                        attempt.close()
                    if session is not None and session is not reusable:
                        session.close()
                finally:
                    if scope_write is not None:
                        scope_write.settle()

        self._load.submit(authorize)
    def _authorization_failure_caption(self, step: str, error: Exception) -> str:
        """Report a linking failure without logging the address or credentials.

        Args:
            step (str): Fixed phase owned by the current authorization worker.
            error (Exception): Worker failure; only bounded protocol facts or its
                class are admitted to the log.
        Returns:
            str: Localized failure caption for the current dialog or Photos status.
        """
        logger = QT_PHOTOS_LOGGER
        if isinstance(error, (LinkingResponseError, LinkingUnavailable)):
            logger.warning('Qt gallery linking failed: step=%s; %s', step, error.safe_summary)
            if isinstance(error, LinkingUnavailable):
                if error.reason == 'scope_unavailable':
                    return tr(self.language, 'linking_permission_unavailable')
                return tr(self.language, 'linking_website_address_unavailable')
            transport_message = {
                'dns_failure': gettext_noop('Could not resolve the gallery address (DNS).'),
                'connect_failure': gettext_noop('Could not connect to the gallery service.'),
                'tls_failure': gettext_noop('Could not establish secure HTTPS to the gallery.'),
                'timeout': gettext_noop('The gallery request timed out.'),
            }.get(error.reason)
            if transport_message:
                return gettext(transport_message)
        else:
            logger.warning('Qt gallery linking failed: step=%s; reason=%s',
                           step, type(error).__name__)
        if step == 'callback':
            return tr(self.language, 'linking_browser_approval_failed')
        message = {
            'request': gettext_noop('Could not connect to the gallery service.'),
            'browser': gettext_noop('Could not open the browser. Try connecting again.'),
            'exchange': gettext_noop('The linking response could not be accepted.'),
            'identity': gettext_noop('The linking response could not be accepted.'),
            'catalogue': gettext_noop('Could not load galleries.'),
            'storage': gettext_noop('The approved Photos connection could not be saved safely.'),
            'target': tr(self.language, 'linking_upload_target_unavailable'),
        }.get(step, gettext_noop('Gallery connection is unavailable.'))
        return gettext(message)
    def _open_authorization_dialog(
        self, uploads: bool, saved: ModeRecord | None,
        admin_previous: tuple[str, int] | None, reapprove: bool,
        *, anchor: QWidget | None = None,
    ) -> None:
        """Present the persistent address and approval controls for Photos.

        Args:
            uploads (bool): Whether the submitted grant requests upload scope.
            saved (ModeRecord | None): Existing saved target, when reconnecting.
            admin_previous (tuple[str, int] | None): Existing Admin identity.
            reapprove (bool): Whether the existing scope requires a new grant.
            anchor (QWidget | None): Visible header control for contextual placement.
        Returns:
            None: Opens the modal address form without blocking Qt's event loop.
        """
        if self._authorization_dialog is not None:
            self._authorization_dialog.raise_()
            self._authorization_dialog.activateWindow()
            return
        if self._startup_browse:
            self._startup_browse = False
            self._load.cancel()
            self.status.clear()
        owner = self.window()
        dialog = QDialog(owner)
        dialog.setObjectName('photosAuthorizationDialog')
        dialog.setWindowTitle(tr(self.language, 'linking_connect_website'))
        dialog.setWindowModality(Qt.WindowModality.WindowModal)
        dialog.setProperty('shellCard', True)
        layout = QVBoxLayout(dialog)
        title = QLabel(tr(self.language, 'linking_website_address'))
        title.setObjectName('heading')
        layout.addWidget(title)
        address = QLineEdit(self.gallery_address)
        address.setObjectName('photosAuthorizationAddress')
        address.setPlaceholderText(tr(self.language, 'linking_website_address'))
        active_issuer = self._identity[0] if self._identity is not None else ''
        initial_address = active_issuer or (
            self._recent_gallery_addresses[0]
            if self._recent_gallery_addresses else self.gallery_address
        )
        address.setText(initial_address)
        if saved is not None or admin_previous is not None:
            address.setReadOnly(True)
            address.setText(
                admin_previous[0] if admin_previous is not None
                else saved.issuer if saved is not None else ''
            )
        layout.addWidget(address)
        recent = QTreeWidget(dialog)
        recent.setObjectName('photosAuthorizationRecent')
        recent.setAccessibleName(tr(self.language, 'linking_website_address'))
        recent.setHeaderHidden(True)
        recent.setUniformRowHeights(True)
        recent.setHorizontalScrollBarPolicy(Qt.ScrollBarPolicy.ScrollBarAlwaysOff)
        layout.addWidget(recent)
        status = QLabel(tr(self.language, 'linking_website_address_hint'))
        status.setObjectName('photosAuthorizationStatus')
        status.setWordWrap(True)
        layout.addWidget(status)

        def submit_address() -> None:
            """Validate the visible address before starting authorization.

            Returns:
                None: Retains the dialog on invalid input or starts the request.
            """
            issuer = linking_prompt_issuer(address.text())
            if not issuer:
                status.setText(tr(self.language, 'linking_website_address_invalid'))
                address.setFocus()
                return
            address.setText(issuer)
            submit.setProperty('authorizationSubmittedIssuer', issuer)
            self._sync_authorization_history_actions(issuer)
            self.gallery_address = issuer
            self._authorize(
                uploads, saved, admin_previous=admin_previous,
                reapprove=reapprove, address_override=issuer,
            )

        buttons = QHBoxLayout()
        forget = ActionButton(
            tr(self.language, 'linking_forget_address'),
            self._forget_authorization_recent_address,
            icon='close', icon_only=True,
        )
        forget.setObjectName('photosAuthorizationForget')
        buttons.addWidget(forget)
        unlink = ActionButton(
            tr(self.language, 'linking_unlink_address'),
            lambda: self._unlink_site(linking_prompt_issuer(address.text())),
            icon='power', icon_only=True,
        )
        unlink.setObjectName('photosAuthorizationUnlink')
        buttons.addWidget(unlink)
        buttons.addStretch()
        cancel = ActionButton(gettext('Cancel'), self.cancel_authorization)
        cancel.setObjectName('photosAuthorizationCancel')
        buttons.addWidget(cancel)
        submit = ActionButton(
            tr(self.language, 'linking_connect_website'), submit_address, primary=True,
        )
        submit.setObjectName('photosAuthorizationSubmit')
        submit.setDefault(True)
        submit.setProperty('mayReplaceWebsiteRequest', saved is None and admin_previous is None and not uploads)
        buttons.addWidget(submit)
        layout.addLayout(buttons)
        self._authorization_dialog = dialog
        self._authorization_address = address
        self._authorization_status = status
        self._authorization_submit = submit
        self._authorization_recent = recent
        self._authorization_forget = forget
        self._authorization_unlink = unlink
        self._render_authorization_addresses()
        recent.currentItemChanged.connect(self._select_authorization_recent_address)
        address.textChanged.connect(self._sync_authorization_history_actions)
        self._sync_authorization_history_actions(address.text())
        margin = DESKTOP_DIALOG_MARGIN
        bounds = owner.rect().adjusted(margin, margin, -margin, -margin)
        width = min(LINKING_ADDRESS_PANEL_WIDTH, bounds.width())
        height = max(dialog.minimumSizeHint().height(), layout.totalHeightForWidth(width))
        dialog.resize(width, height)
        origin = bounds.center() - dialog.rect().center()
        if anchor is not None and anchor.isVisible():
            origin = owner.mapFromGlobal(anchor.mapToGlobal(anchor.rect().bottomLeft()))
            origin.setX(max(bounds.x(), min(origin.x(), bounds.x() + bounds.width() - width)))
            origin.setY(max(bounds.y(), min(origin.y(), bounds.y() + bounds.height() - height)))
        dialog.move(owner.mapToGlobal(origin))
        dialog.finished.connect(self._authorization_dialog_closed)
        dialog.open()
        if self._authorization_active:
            self._sync_authorization_dialog()
        self._sync_connection_state()
        address.setFocus()
    def _sync_authorization_dialog(self) -> None:
        """Mirror the active authorization, switch or removal inside its modal.

        Returns:
            None: Freezes the address and permits replacement of a browser request
                only during browsing authorization.
        """
        dialog = self._authorization_dialog
        address = self._authorization_address
        status = self._authorization_status
        submit = self._authorization_submit
        if dialog is None or status is None or address is None or submit is None:
            return
        if self.status.text():
            status.setText(self.status.text())
        changing_pairing = (
            self._pending_live_site is not None or self._unlink_pending
            or self._admin_preflight_pending
        )
        address.setEnabled(not self._authorization_active and not changing_pairing)
        submit.setEnabled(
            not changing_pairing and (not self._authorization_active
                                      or bool(submit.property('mayReplaceWebsiteRequest'))),
        )
        self._sync_authorization_history_actions(address.text())
    def _render_authorization_addresses(self) -> None:
        """Show paired websites and recent addresses in compact inline groups.

        Returns:
            None: Keeps the prefilled address as a keyboard starting point.
                Only user input marks a history row selected. Bound addresses
                remain read-only.
        """
        tree = self._authorization_recent
        address = self._authorization_address
        if tree is None or address is None:
            return
        paired: tuple[str, ...] = ()
        self._authorization_saved_addresses = ()
        if not address.isReadOnly():
            entered = linking_prompt_issuer(address.text())
            known = tuple(dict.fromkeys((*self._recent_gallery_addresses, entered)))
            self._authorization_saved_addresses = saved_desktop_gallery_addresses(
                self.profile, tuple(issuer for issuer in known if issuer),
            )
            live = tuple(site.issuer for site in self._live_sites())
            paired = tuple(dict.fromkeys((*live, *self._authorization_saved_addresses)))
        current = self._identity[0] if self._identity is not None else ''
        recent = tuple(issuer for issuer in self._recent_gallery_addresses
                       if issuer not in paired and not (address.isReadOnly() and issuer == current))
        count = 0
        with QSignalBlocker(tree):
            tree.clear()
            for group_name, issuers in (
                ('linking_paired_addresses', paired), ('linking_recent_addresses', recent),
            ):
                if not issuers:
                    continue
                group = QTreeWidgetItem(tree, [tr(self.language, group_name)])
                group.setFlags(group.flags() & ~Qt.ItemFlag.ItemIsSelectable)
                for issuer in issuers:
                    label = f'✓ {issuer}' if issuer in paired else issuer
                    if issuer == current:
                        label += ' · ' + tr(self.language, 'linking_current_address')
                    item = QTreeWidgetItem(group, [label])
                    item.setData(0, Qt.ItemDataRole.UserRole, issuer)
                    item.setToolTip(0, label)
                    if issuer == address.text():
                        tree.setCurrentItem(item)
                group.setExpanded(True)
                count += len(issuers) + 1  # The group label occupies one row.
            tree.clearSelection()
        tree.setVisible(count > 0)
        if count:
            row_height = max(tree.fontMetrics().height(), tree.sizeHintForRow(0))
            # The scrollable list has one frame edge above and below its rows.
            tree.setFixedHeight(
                min(count, LINKING_ADDRESS_VISIBLE_ROWS) * row_height + 2 * tree.frameWidth(),
            )
    def _select_authorization_recent_address(
        self, current: QTreeWidgetItem | None, _previous: QTreeWidgetItem | None,
    ) -> None:
        """Prefill the address field from the shared local recent list.

        Args:
            current (QTreeWidgetItem | None): Newly selected address or group.
            _previous (QTreeWidgetItem | None): Former selection emitted by Qt.
        Returns:
            None: Copies only an admitted history value into the address field.
        """
        address = self._authorization_address
        issuer = current.data(0, Qt.ItemDataRole.UserRole) if current is not None else None
        if (not isinstance(issuer, str) or not issuer or address is None
                or not address.isEnabled() or address.isReadOnly()
                or (issuer not in self._recent_gallery_addresses
                    and issuer not in self._authorization_saved_addresses
                    and find_live_link(self._live_sites(), issuer) is None)):
            return
        address.setText(issuer)
    def _sync_authorization_history_actions(self, text: str) -> None:
        """Update the paired-site action and local history removal state.

        Args:
            text (str): Current field text emitted by QLineEdit.
        Returns:
            None: Keeps the submit caption and removal affordance aligned with
                the visible address without changing any grant or target.
        """
        recent = self._authorization_recent
        forget = self._authorization_forget
        unlink = self._authorization_unlink
        address = self._authorization_address
        submit = self._authorization_submit
        if recent is None or forget is None or unlink is None or address is None or submit is None:
            return
        issuer = linking_prompt_issuer(text)
        live = find_live_link(self._live_sites(), issuer)
        paired = live is not None or issuer in self._authorization_saved_addresses
        editable = not address.isReadOnly()
        ready = editable and address.isEnabled()
        recent.setEnabled(ready)
        caption = 'linking_connect_website'
        if self._authorization_active or (
            issuer and submit.property('authorizationSubmittedIssuer') == issuer
        ):
            caption = 'linking_connect_again'
        elif bool(submit.property('mayReplaceWebsiteRequest')) and paired:
            caption = 'linking_open_saved_link'
        submit.setText(tr(self.language, caption))
        forget.setVisible(editable and issuer in self._recent_gallery_addresses and not paired)
        forget.setEnabled(ready)
        unlink.setVisible(editable and paired)
        unlink.setEnabled(ready)
    def _forget_authorization_recent_address(self) -> None:
        """Remove the selected inactive address from shared profile history.

        Returns:
            None: Removes only the local non-secret history entry; grants remain.
        """
        recent = self._authorization_recent
        address = self._authorization_address
        status = self._authorization_status
        if recent is None or address is None or status is None:
            return
        issuer = linking_prompt_issuer(address.text())
        if (not address.isEnabled() or address.isReadOnly()
                or issuer not in self._recent_gallery_addresses
                or issuer in self._authorization_saved_addresses
                or find_live_link(self._live_sites(), issuer) is not None):
            return
        remaining = tuple(
            value for value in self._recent_gallery_addresses if value != issuer
        )
        try:
            save_recent_gallery_addresses(
                self._recent_gallery_address_path, remaining,
            )
        except (OSError, ValueError):
            self.status.setText(tr(self.language, 'linking_address_history_error'))
            status.setText(self.status.text())
            return
        self._recent_gallery_addresses = remaining
        address.clear()
        self._render_authorization_addresses()
        self.status.setText(tr(self.language, 'linking_address_removed'))
        status.setText(self.status.text())
        self._sync_authorization_history_actions(address.text())
    def _remember_recent_address(self, issuer: str) -> None:
        """Move a verified site to the front of the bounded shared history.

        Args:
            issuer (str): Exact canonical issuer from an accepted Photos session.
        Returns:
            None: Records only non-secret address history; failure preserves old data.
        """
        if not issuer or linking_issuer(issuer + '/index.php') != issuer:
            return
        updated = (issuer, *(value for value in self._recent_gallery_addresses
                             if value != issuer))
        addresses = updated[:RECENT_GALLERY_ADDRESS_LIMIT]
        if addresses == self._recent_gallery_addresses:
            return
        try:
            save_recent_gallery_addresses(
                self._recent_gallery_address_path, addresses,
            )
        except (OSError, ValueError):
            self.status.setText(tr(self.language, 'linking_address_history_error'))
            return
        self._recent_gallery_addresses = addresses
    def _authorization_dialog_closed(self, result: int) -> None:
        """Cancel pending authorization when the native modal is dismissed.

        Args:
            result (int): Native QDialog completion code.
        Returns:
            None: Clears dialog references after fencing active work.
        """
        dialog = self._authorization_dialog
        self._authorization_dialog = None
        self._authorization_address = None
        self._authorization_status = None
        self._authorization_submit = None
        self._authorization_recent = None
        self._authorization_forget = None
        self._authorization_unlink = None
        self._authorization_saved_addresses = ()
        if dialog is not None:
            dialog.deleteLater()
        self._cancel_admin_authorization_preflight()
        self._cancel_saved_link_reapproval()
        if self._authorization_active or self._pending_live_site is not None:
            self.cancel_authorization()
        else:
            self._sync_connection_state()
    def _close_authorization_dialog(self) -> None:
        """Close a completed Photos authorization prompt safely.

        Returns:
            None: Dismisses the modal and releases its stored widget references.
        """
        dialog = self._authorization_dialog
        if dialog is not None:
            dialog.done(0)
    def cancel_authorization(self) -> None:
        """Cancel only the active link request while retaining prior approvals.

        Returns:
            None: Fences pending Photos results and leaves any current grant live.
        """
        scope_write = self._scope_link_write
        if self._selecting_saved_target and scope_write is None:
            return
        if scope_write is not None and not scope_write.withdraw():
            return
        self._scope_link_write = None
        if not self._authorization_active and self._pending_live_site is None:
            self._close_authorization_dialog()
            return
        self._authorization_active = False
        self._pending_live_site = None
        selecting_saved_target = self._selecting_saved_target
        self._selecting_saved_target = False
        self._load.cancel()
        attempt, self._attempt = self._attempt, None
        if attempt is not None:
            attempt.close()
        self.link_button.setEnabled(True)
        self._link_cancel_button.hide()
        self.progress.hide()
        if selecting_saved_target:
            self.work_changed.emit(False)
        self.status.setText(gettext('Gallery linking cancelled.'))
        self._close_authorization_dialog()
        self._sync_connection_state()
    def status_message(self, message: str) -> None:
        """Display one localized gallery result without copying remote details.

        Args:
            message (str): Fixed local status or a structured sanitized caption.
        Returns:
            None: Updates the workspace, modal and picker status owners.
        """
        caption = gettext(message)
        self.status.setText(caption)
        if self._authorization_status is not None:
            self._authorization_status.setText(caption)
        if self._gallery_picker_feedback is not None:
            self._gallery_picker_feedback.setText(caption)
    def _text(self, key: str) -> str:
        """Use the shared localized Photos action and metadata catalogue.

        Args:
            key (str): Photos translation key without its namespace.
        Returns:
            str: Label in the active interface language.
        """
        return tr(self.language, f'photos_workspace_{key}')
    def busy(self) -> bool:
        """Identify a gallery operation that must settle before replacing its session.

        Returns:
            bool: True while the gallery action owner can still publish a result.
        """
        return (
            self._maintenance_busy or self._selecting_saved_target
            or self._admin_preflight_pending
            or self._saved_reapproval_pending
            or (self._link_write is not None and self._link_write.active())
            or self._gallery_editor is not None and self._gallery_editor.busy()
        )

    def link_write_owner(self) -> LinkWriteOwner | None:
        """Identify the physical link command followed by a pending shell close.

        Returns:
            LinkWriteOwner | None: Latest link command, retained after it settles.
        """
        return self._link_write

    def removing_link(self) -> bool:
        """Report when the worker still owns removal of a shared credential.

        Returns:
            bool: A new capture must wait to use the affected connection.
        """
        return self._link_removal_pending
    def _can_disconnect(
        self, *, transfer_busy: Callable[[], bool] | None = None,
    ) -> bool:
        """Check for active work before an exclusive gallery action.

        Args:
            transfer_busy (Callable[[], bool] | None): Transfer check for a
                gallery action using the current grant. None checks transfers
                that protect the connection from replacement.
        Returns:
            bool: True when the action can proceed without interfering with work.
        """
        check_transfers = self.transfer_busy if transfer_busy is None else transfer_busy
        if self.busy() or check_transfers():
            self.status_message('Wait for the current operation to finish.')
            return False
        return True
    def _can_switch_photos_site(self) -> bool:
        """Guard view replacement while leaving the independent upload target alone.

        Returns:
            bool: True when no Photos mutation owns the current gallery view.
        """
        if self.busy():
            self.status_message('Wait for the current operation to finish.')
            return False
        return True
    def select_saved_key(self) -> None:
        """Request the existing explicit return to the saved API-key mode.

        Returns:
            None: Keeps the browsing grant separate from the newly selected mode.
        """
        connections = self.connections
        if connections is None or not self._can_disconnect():
            return
        caption = gettext('Use saved API key')
        if QMessageBox.question(self, caption, caption) == QMessageBox.StandardButton.Yes:
            self._run_gallery_action(
                lambda _cancel: connections.legacy(), gettext_noop('Saved API-key connection selected.'),
            )
    def open_gallery_picker(self) -> None:
        """Offer the verified site's gallery list from the global header.

        Returns:
            None: Opens a scoped searchable chooser using the current tree model.
        """
        session, identity = self._session, self._identity
        if session is None or identity is None or not session.can_list_galleries():
            self.status_message('Link the gallery to load its gallery list.')
            return
        if self._gallery_picker is not None:
            self._gallery_picker.raise_()
            self._gallery_picker.activateWindow()
            return
        dialog = QDialog(self.window())
        dialog.setObjectName('linkedGalleryPicker')
        dialog.setAttribute(Qt.WidgetAttribute.WA_DeleteOnClose)
        dialog.setWindowModality(Qt.WindowModality.WindowModal)
        picker_token = uuid4()
        title = gettext('Choose gallery')
        dialog.setWindowTitle(title)
        layout = QVBoxLayout(dialog)
        layout.addWidget(QLabel(identity[0]))
        search_label = tr(self.language, 'linking_gallery_search')
        search_row = QHBoxLayout()
        search = QLineEdit()
        search.setObjectName('linkedGallerySearch')
        search.setPlaceholderText(search_label)
        search.setAccessibleName(search_label)
        search_row.addWidget(search, stretch=1)
        search_row.addWidget(ActionButton(
            tr(self.language, 'linking_clear_gallery_search'), search.clear,
            icon='close', icon_only=True,
        ))
        layout.addLayout(search_row)
        model = QSortFilterProxyModel(dialog)
        model.setSourceModel(self._gallery_tree.model())
        model.setRecursiveFilteringEnabled(True)
        model.setFilterCaseSensitivity(Qt.CaseSensitivity.CaseInsensitive)
        tree = QTreeView()
        tree.setObjectName('linkedGalleryChoices')
        tree.setAccessibleName(title)
        tree.setModel(model)
        tree.setHeaderHidden(True)
        tree.expandAll()
        tree.setCurrentIndex(model.mapFromSource(self._gallery_tree.currentIndex()))
        layout.addWidget(tree, stretch=1)
        feedback = QLabel()
        feedback.setWordWrap(True)
        feedback.setObjectName('status')
        layout.addWidget(feedback)
        recovery = self.connections.recovery if self.connections is not None else None
        recovery_target = self._current_linked_recovery_target(session, identity)
        recovery_row = QWidget(dialog)
        recovery_layout = QHBoxLayout(recovery_row)
        recovery_layout.setContentsMargins(0, 0, 0, 0)
        check_recovery = ActionButton(
            gettext('Check uncertain upload'),
            lambda: self._check_linked_recovery(
                dialog, session, identity, recovery_target, recovery, picker_token,
            ),
        )
        check_recovery.setObjectName('linkedRecoveryCheck')
        review_recovery = ActionButton(
            tr(self.language, 'linking_review_title'),
            lambda: self._review_linked_recovery(
                dialog, session, identity, recovery_target, recovery,
            ),
        )
        review_recovery.setObjectName('linkedRecoveryReview')
        recovery_layout.addWidget(check_recovery)
        recovery_layout.addWidget(review_recovery)
        recovery_layout.addStretch()
        recovery_available = recovery_target is not None and recovery is not None
        recovery_row.setVisible(recovery_available)
        layout.addWidget(recovery_row)

        def recovery_work_changed(active: bool) -> None:
            """Keep recovery actions inside the exact current writer fence.

            Args:
                active (bool): Whether a Photos operation currently owns work.
            Returns:
                None: Stale or busy target actions cannot be newly admitted.
            """
            allowed = bool(
                not active and not self.transfer_busy()
                and recovery_target is not None
                and self._current_linked_recovery_target(session, identity)
                is recovery_target
            )
            check_recovery.setEnabled(allowed)
            review_recovery.setEnabled(allowed)

        recovery_work_changed(self.busy())
        footer = QHBoxLayout()
        select_for_upload = self.connections is not None
        caption = tr(self.language, 'linking_use_for_upload' if select_for_upload else 'linking_select_gallery')

        def choose() -> None:
            """Apply the exact gallery only while its original site owns the tree.

            Returns:
                None: Selects the Photos gallery or queues one verified upload target.
            """
            selected = tree.currentIndex().data(Qt.ItemDataRole.UserRole)
            if (not selected or self._session is not session or self._identity != identity
                    or not session.available()):
                return
            gallery = int(selected)
            if gallery not in self._gallery_items:
                return
            if select_for_upload:
                self.select_upload_gallery(gallery)
            else:
                self._gallery_tree.setCurrentItem(self._gallery_items[gallery])

        select = ActionButton(caption, choose, primary=True)
        select.setObjectName('linkedGalleryChoose')
        select.setEnabled(tree.currentIndex().isValid())

        def selection_changed(index: QModelIndex, _previous: QModelIndex) -> None:
            """Enable actions only after a currently filtered row is selected.

            Args:
                index (QModelIndex): New selection in the shared model projection.
                _previous (QModelIndex): Previous selection, unused.
            Returns:
                None: Updates just the modal's primary action.
            """
            select.setEnabled(index.isValid() and not self.busy())

        def work_changed(active: bool) -> None:
            """Hold repeating selection while exact upload admission is pending.

            Args:
                active (bool): Whether a guarded Photos operation is still active.
            Returns:
                None: Reflects work ownership in the current dialog's action.
            """
            select.setEnabled(not active and tree.currentIndex().isValid())

        def closed(_result: int) -> None:
            """Release the dialog-owned status and operation observer.

            Args:
                _result (int): Native close code, unused.
            Returns:
                None: Pending owner work may finish safely after its view closes.
            """
            self.work_changed.disconnect(work_changed)
            self.work_changed.disconnect(recovery_work_changed)
            self._gallery_picker = None
            if self._gallery_picker_token == picker_token:
                self._gallery_picker_token = None
            self._gallery_picker_feedback = None

        tree.selectionModel().currentChanged.connect(selection_changed)
        tree.doubleClicked.connect(lambda _index: choose())
        search.textChanged.connect(model.setFilterFixedString)
        search.returnPressed.connect(tree.setFocus)
        footer.addWidget(select)
        footer.addStretch()
        footer.addWidget(ActionButton(gettext('Close'), dialog.reject))
        layout.addLayout(footer)
        self._gallery_picker = dialog
        self._gallery_picker_token = picker_token
        self._gallery_picker_feedback = feedback
        self.work_changed.connect(work_changed)
        self.work_changed.connect(recovery_work_changed)
        dialog.finished.connect(closed)
        dialog.open()
        search.setFocus(Qt.FocusReason.ShortcutFocusReason)

    def linked_gallery_address(self) -> str:
        """Return the verified link issuer without exposing account credentials.

        Returns:
            str: Current canonical issuer or empty when no gallery is linked.
        """
        return self._identity[0] if self._identity is not None else ""

    def manage_link(self) -> None:
        """Open the scoped grant controls for the exact current gallery issuer.

        Returns:
            None: Discovery is read-only; selected grants change only after an
                explicit browser authorization and the existing validation lane.
        """
        if self._scope_dialog is not None:
            self._scope_dialog.raise_()
            self._scope_dialog.activateWindow()
            return
        if self._scope_setup_pending:
            return
        if self._authorization_active or not self._can_disconnect():
            return
        connections = self.connections
        profile, address = self.profile, self.gallery_address
        self._scope_setup_generation += 1
        generation = self._scope_setup_generation
        session, identity = self._session, self._identity
        self._scope_setup_pending = True
        self._scope_setup_session = session
        self._scope_setup_identity = identity
        self._scope_setup_notice = tr(self.language, 'linking_requesting')
        self.status.setText(self._scope_setup_notice)

        def inspect_authority(
            cancelled: Event,
            publish: Callable[[ScopeManagementSetup], None],
        ) -> None:
            """Read authoritative mode and vault hints off the Qt event loop.

            Args:
                cancelled (Event): Exact explicit Manage request lifetime.
                publish (Callable[[ScopeManagementSetup], None]): GUI result sink.
            Returns:
                None: Publishes one bounded observation for this click.
            Raises:
                RuntimeError: Saved mode could not be authoritatively read.
                ReadCancelled: The selection or view no longer owns this read.
            """
            saved = connections.saved() if connections is not None else None
            active_target = connections.active() if connections is not None else None
            issuer_hint = identity[0] if identity is not None else ''
            if not issuer_hint and saved is not None and saved.mode == 'linked':
                issuer_hint = saved.issuer or ''
            issuer = linking_issuer(issuer_hint or address)
            if cancelled.is_set():
                raise ReadCancelled
            storage_available = False
            binding = None
            if issuer:
                try:
                    store = desktop_upload_vault(profile)
                    binding = saved_desktop_gallery_binding(profile / 'offline-link.json', issuer)
                    storage_available = store is not None
                except (OSError, RuntimeError, ValueError):
                    pass
            if (cancelled.is_set() or connections is not None and (
                    connections.saved() != saved
                    or connections.active() is not active_target)):
                raise ReadCancelled
            publish(ScopeManagementSetup(
                generation, issuer, address, saved, active_target, storage_available, binding,
            ))

        self._scope_discovery.submit(inspect_authority)

    def _receive_scope_setup(self, setup: ScopeManagementSetup) -> None:
        """Open Manage for the same live Photos and explicit click intent.

        Args:
            setup (ScopeManagementSetup): Non-secret mode and vault observation.
        Returns:
            None: Builds controls on Qt's thread after the read lane completes.
        """
        if (setup.generation != self._scope_setup_generation
                or not self._scope_setup_pending):
            return
        self._scope_setup_pending = False
        self._clear_scope_setup_notice()
        session, self._scope_setup_session = self._scope_setup_session, None
        identity, self._scope_setup_identity = self._scope_setup_identity, None
        if (self._session is not session or self._identity != identity
                or self.gallery_address != setup.address
                or self._authorization_active or not self._can_disconnect()):
            return
        if not setup.issuer:
            self.link()
            return
        self._scope_issuer = setup.issuer
        self._scope_capabilities = frozenset()
        self._scope_saved_mode = setup.saved
        self._scope_active_target = setup.active_target
        self._scope_offline_storage_ready = (
            setup.storage_available and setup.binding is None
        )
        self._scope_offline_store_available = setup.storage_available
        self._scope_offline_binding = setup.binding
        self._scope_live_session = self._session
        self._scope_live_identity = self._identity
        self._build_scope_dialog()
        if self._scope_live_session is not None:
            self._populate_scope_checks(self._scope_live_session)
            self._scope_status.clear()
            self._sync_scope_controls()
            return
        self._scope_status.setText(tr(self.language, 'linking_requesting'))

        def inspect(
            cancelled: Event,
            publish: Callable[[tuple[str, frozenset[str]]], None],
        ) -> None:
            """Read public linking capabilities without saved credentials.

            Args:
                cancelled (Event): Exact management-dialog discovery lifetime.
                publish (Callable[[tuple[str, frozenset[str]]], None]): Current
                    generation's GUI-thread result sink.
            Returns:
                None: Publishes only the validated issuer and bounded names.
            """
            capabilities = discover_linking_capabilities(setup.issuer, cancelled)
            if cancelled.is_set():
                raise ReadCancelled
            publish((setup.issuer, capabilities))

        self._scope_discovery.submit(inspect)

    def _receive_scope_result(
        self, result: ScopeManagementSetup | tuple[str, frozenset[str]] | bool,
    ) -> None:
        """Dispatch setup, capability discovery or reconnect verification on Qt.

        Args:
            result (ScopeManagementSetup | tuple[str, frozenset[str]] | bool):
                Local setup, remote public capabilities or whether Reconnect's
                exact saved mode, active target and offline binding match.
        Returns:
            None: Delegates to the matching scoped-link presentation receiver.
        """
        if isinstance(result, ScopeManagementSetup):
            self._receive_scope_setup(result)
        elif isinstance(result, bool):
            self._receive_scope_action(result)
        else:
            self._receive_scope_capabilities(result)

    def _build_scope_dialog(self) -> None:
        """Build the scope, secure-storage and grant-management controls.

        Returns:
            None: Shows only permissions represented by the shared linking owner.
        """
        dialog = QDialog(self.window())
        dialog.setObjectName('photosLinkManagementDialog')
        dialog.setWindowTitle(gettext('Manage link'))
        dialog.setWindowModality(Qt.WindowModality.WindowModal)
        dialog.setProperty('shellCard', True)
        dialog.setAttribute(Qt.WidgetAttribute.WA_DeleteOnClose)
        layout = QVBoxLayout(dialog)
        heading = QLabel(gettext('Manage link'))
        heading.setObjectName('heading')
        layout.addWidget(heading)
        issuer = QLabel(self._scope_issuer)
        issuer.setObjectName('photosLinkManagementIssuer')
        issuer.setTextFormat(Qt.TextFormat.PlainText)
        issuer.setWordWrap(True)
        layout.addWidget(issuer)
        explanation = QLabel(gettext(
            'Choose permissions for this connection. Optional secure storage '
            'requires separate browser consent and permits renewal for up to '
            '30 days, with a seven-day inactivity limit. The saved API key '
            'remains available; server grants may remain until revoked.',
        ))
        explanation.setObjectName('photosLinkManagementExplanation')
        explanation.setWordWrap(True)
        layout.addWidget(explanation)
        self._scope_checks = {}
        for key, text in (
            ('browse', gettext('Allow listing galleries')),
            ('upload', gettext('Allow gallery uploads')),
            ('read', gettext('Read gallery details')),
            ('create', gettext('Allow creating galleries')),
            ('visibility', tr(self.language, 'linking_visibility_action')),
            ('media', tr(self.language, 'linking_media_consent')),
            ('remember', gettext('Remember securely')),
        ):
            control = QCheckBox(text)
            control.setObjectName(f'photosLinkScope{key.title()}')
            control.setEnabled(False)
            control.toggled.connect(self._scope_controls_changed)
            layout.addWidget(control)
            self._scope_checks[key] = control
        self._scope_status = QLabel()
        self._scope_status.setObjectName('photosLinkManagementStatus')
        self._scope_status.setWordWrap(True)
        layout.addWidget(self._scope_status)
        actions = QHBoxLayout()
        self._scope_update_button = ActionButton(
            tr(self.language, 'linking_start'),
            self._submit_scope_request, primary=True,
        )
        self._scope_update_button.setObjectName('photosLinkScopeUpdate')
        actions.addWidget(self._scope_update_button)
        self._scope_disconnect_button = ActionButton(
            gettext('Disconnect'), self._disconnect_managed_link,
        )
        self._scope_disconnect_button.setObjectName('photosLinkDisconnect')
        actions.addWidget(self._scope_disconnect_button)
        actions.addStretch()
        layout.addLayout(actions)
        secondary = QHBoxLayout()
        self._scope_reconnect_button = ActionButton(
            gettext('Reconnect saved link'), self._reconnect_managed_link,
        )
        self._scope_reconnect_button.setObjectName('photosLinkReconnectSaved')
        secondary.addWidget(self._scope_reconnect_button)
        self._scope_forget_button = ActionButton(
            gettext('Forget saved link'), self._forget_managed_link,
        )
        self._scope_forget_button.setObjectName('photosLinkForgetSaved')
        secondary.addWidget(self._scope_forget_button)
        manage_browser = ActionButton(
            gettext('Manage gallery links'), self._open_managed_browser_grants,
        )
        manage_browser.setObjectName('photosLinkBrowserGrants')
        secondary.addWidget(manage_browser)
        secondary.addStretch()
        secondary.addWidget(ActionButton(gettext('Close'), dialog.reject))
        layout.addLayout(secondary)
        self._scope_dialog = dialog
        dialog.finished.connect(self._scope_dialog_finished)
        self._sync_scope_controls()
        dialog.show()

    def _populate_scope_checks(self, session: LinkingSession) -> None:
        """Reflect the exact active grant in read-only consent controls.

        Args:
            session (LinkingSession): Current live grant shown by the dialog.
        Returns:
            None: Never infers server permission from the saved upload target.
        """
        if not session.available():
            return
        grants = {
            'browse': session.can_list_galleries(),
            'upload': session.can_upload(),
            'read': session.can_read_gallery_detail(),
            'create': session.can_create_gallery(),
            'visibility': session.can_change_gallery_visibility(),
            'media': session.can_read_media(),
            'remember': 'offline_access' in session.approved_scope().split(),
        }
        for key, granted in grants.items():
            control = self._scope_checks[key]
            blocker = QSignalBlocker(control)
            control.setChecked(granted)
            del blocker

    def _receive_scope_capabilities(
        self, result: tuple[str, frozenset[str]],
    ) -> None:
        """Apply discovery only to the issuer and dialog that requested it.

        Args:
            result (tuple[str, frozenset[str]]): Canonical issuer and public
                capability names returned by the linking transport.
        Returns:
            None: Unsupported controls stay disabled and no authority is added.
        """
        issuer, capabilities = result
        if (self._scope_dialog is None or issuer != self._scope_issuer
                or self._session is not None or not self._scope_dialog.isVisible()):
            return
        self._scope_capabilities = capabilities
        browse = self._scope_checks.get('browse')
        if browse is not None and 'galleries:list' not in capabilities:
            browse.setChecked(False)
        media = self._scope_checks.get('media')
        if media is not None:
            media.setText(tr(
                self.language,
                'linking_admin_media_consent' if 'media:admin' in capabilities
                else 'linking_media_consent',
            ))
        if capabilities:
            self._scope_status.clear()
        else:
            self._scope_status.setText(gettext('Gallery connection is unavailable.'))
        self._sync_scope_controls()

    def _scope_discovery_finished(self, failure: str) -> None:
        """Report a fixed discovery failure and refresh gated controls.

        Args:
            failure (str): Safe exception class from the bounded read lane.
        Returns:
            None: No discovery error text or remote response is displayed.
        """
        if self._scope_setup_pending:
            self._scope_setup_pending = False
            self._scope_setup_session = None
            self._scope_setup_identity = None
            if failure:
                self.status_message('Gallery connection is unavailable.')
            self._clear_scope_setup_notice()
        if self._scope_dialog is None:
            return
        if failure:
            self._scope_action = None
            self._scope_status.setText(gettext('Gallery connection is unavailable.'))
        self._sync_scope_controls()

    def _scope_controls_changed(self, _checked: bool = False) -> None:
        """Apply Tk's permission dependencies before enabling submission.

        Args:
            _checked (bool): Toggle state supplied by Qt; current state is read
                from the owned controls.
        Returns:
            None: Dependent write/read scopes imply listing and visibility implies read.
        """
        if self._scope_live_session is None:
            dependent = any(
                self._scope_checks[key].isChecked()
                for key in ('upload', 'read', 'create', 'visibility', 'media')
            )
            if dependent:
                blocker = QSignalBlocker(self._scope_checks['browse'])
                self._scope_checks['browse'].setChecked(True)
                del blocker
            if self._scope_checks['visibility'].isChecked():
                blocker = QSignalBlocker(self._scope_checks['read'])
                self._scope_checks['read'].setChecked(True)
                del blocker
            if self._scope_checks['media'].isChecked():
                blocker = QSignalBlocker(self._scope_checks['remember'])
                self._scope_checks['remember'].setChecked(False)
                del blocker
        self._sync_scope_controls()

    def _scope_presentation_matches(self) -> bool:
        """Compare only the immutable projected mode for display gating.

        Returns:
            bool: Whether the last lock-free selection projection matches the
                dialog snapshot; it grants no permission to perform an action.
        """
        connections = self.connections
        if connections is None:
            return self._scope_saved_mode is None
        present_mode = connections.present_mode
        if present_mode is None:
            return True
        try:
            return present_mode() == self._scope_saved_mode
        except RuntimeError:
            return False

    def _clear_scope_setup_notice(self) -> None:
        """Clear only the passive Manage notice still owned by this request.

        Returns:
            None: A newer Photos status message is never erased.
        """
        notice = self._scope_setup_notice
        self._scope_setup_notice = None
        if notice and self.status.text() == notice:
            self.status.clear()

    def _sync_scope_controls(self) -> None:
        """Gate each visible consent and action against live owner state.

        Returns:
            None: Current grants stay read-only until the live grant is disconnected.
        """
        if self._scope_dialog is None:
            return
        active = self._scope_live_session is not None
        idle = self._scope_action is None and not self._scope_discovery.busy()
        selection_matches = self._scope_presentation_matches()
        capabilities = self._scope_capabilities
        supported = {
            'browse': 'galleries:list' in capabilities,
            'upload': 'gallery:upload' in capabilities,
            'read': 'gallery:read' in capabilities,
            'create': 'galleries:create' in capabilities,
            'visibility': 'gallery:visibility' in capabilities,
            'media': 'media:read' in capabilities,
            'remember': ('offline_access' in capabilities
                         and self._scope_offline_storage_ready),
        }
        if active:
            same_live = (
                selection_matches
                and self._session is self._scope_live_session
                and self._identity == self._scope_live_identity
                and self._session is not None and self._session.available()
            )
            supported = {key: same_live for key in supported}
            disconnect_ready = same_live
        else:
            disconnect_ready = False
        for key, control in self._scope_checks.items():
            control.setEnabled(
                not active and supported[key] and self._scope_action is None,
            )
        request_ready = bool(
            not active and selection_matches and capabilities and idle
            and not self._authorization_active and not self.busy()
            and not self.transfer_busy()
        )
        if request_ready:
            try:
                self._current_requested_scope()
            except LinkingError:
                request_ready = False
        self._scope_update_button.setEnabled(request_ready)
        self._scope_disconnect_button.setEnabled(disconnect_ready and idle)
        saved = self._scope_saved_mode
        same_saved_link = bool(
            selection_matches and saved is not None and saved.mode == 'linked'
            and saved.issuer == self._scope_issuer
        )
        binding = self._scope_offline_binding
        saved_offline = bool(
            same_saved_link and saved is not None and saved.scope
            and saved.scope.endswith(' offline_access')
            and self._scope_offline_store_available
            and binding is not None
            and (binding.issuer, binding.account_id, binding.scope)
            == (saved.issuer, saved.account_id, saved.scope)
        )
        self._scope_reconnect_button.setVisible(True)
        self._scope_reconnect_button.setEnabled(saved_offline and not active and idle)
        self._scope_forget_button.setVisible(True)
        self._scope_forget_button.setEnabled(saved_offline and not active and idle)

    def _current_requested_scope(self) -> str:
        """Resolve the current controls through the shared Tk/Qt scope mapper.

        Returns:
            str: Exact ordered scope for the explicit browser request.
        Raises:
            LinkingError: Selection, capabilities or native storage are unavailable.
        """
        return requested_linking_scope(
            list_galleries=self._scope_checks['browse'].isChecked(),
            upload=self._scope_checks['upload'].isChecked(),
            read_details=self._scope_checks['read'].isChecked(),
            create_galleries=self._scope_checks['create'].isChecked(),
            change_visibility=self._scope_checks['visibility'].isChecked(),
            read_media=self._scope_checks['media'].isChecked(),
            remember_securely=self._scope_checks['remember'].isChecked(),
            capabilities=self._scope_capabilities,
            visibility_ready=True,
            native_media_ready=True,
            offline_storage_ready=self._scope_offline_storage_ready,
        )

    def _submit_scope_request(self) -> None:
        """Remember the exact permission choice while authority is checked.

        Returns:
            None: Browser approval alone cannot select the upload target.
        """
        if self._scope_dialog is None or self._session is not None:
            return
        try:
            scope = self._current_requested_scope()
        except LinkingError:
            self._scope_status.setText(gettext('Gallery connection is unavailable.'))
            return
        self._start_scope_action('apply', scope=scope)

    def _disconnect_managed_link(self) -> None:
        """Queue disconnect for the exact live grant shown in Manage.

        Returns:
            None: Existing target, capture and revocation guards remain authoritative.
        """
        if (self._session is not self._scope_live_session
                or self._identity != self._scope_live_identity
                or self._session is None or not self._session.available()):
            return
        self._start_scope_action('disconnect')

    def _reconnect_managed_link(self) -> None:
        """Reconnect only the saved linked account captured when opened.

        Returns:
            None: A background owner checks the captured hint before authorization.
        """
        self._start_scope_action('reconnect')

    def _forget_managed_link(self) -> None:
        """Check the selected grant before asking for local removal consent.

        Returns:
            None: Uses the same credential owner as the header's Forget action.
        """
        self._start_scope_action('forget')

    def _start_scope_action(
        self, action: ScopeLinkAction, *, scope: str | None = None,
    ) -> None:
        """Observe the original authority without occupying the Qt event loop.

        Args:
            action (ScopeLinkAction): Exact protected command chosen in Manage.
            scope (str | None): Captured permission choice for Apply.
        Returns:
            None: No browser or mutation starts while the dialog awaits verification.
        """
        dialog = self._scope_dialog
        issuer = self._scope_issuer
        connections = self.connections
        saved, binding = self._scope_saved_mode, self._scope_offline_binding
        if (dialog is None or self._scope_action is not None
                or self._scope_discovery.busy() or not issuer
                or linking_issuer(issuer) != issuer
                or self._session is not self._scope_live_session
                or self._identity != self._scope_live_identity
                or self._authorization_active or self._startup_browse
                or self._pending_live_site is not None
                or not self._scope_presentation_matches()
                or not self._can_disconnect()):
            return
        if action in ('reconnect', 'forget') and (
            connections is None or saved is None or saved.mode != 'linked'
            or binding is None or self._session is not None
            or not self._scope_offline_store_available
            or (binding.issuer, binding.account_id, binding.scope)
            != (saved.issuer, saved.account_id, saved.scope)
        ):
            return
        authority = ScopeLinkAuthority(
            connections, self.profile, issuer, saved, self._scope_active_target, binding,
        )
        self._scope_action = ScopeLinkIntent(
            action, dialog, self.gallery_address, authority,
            self._session, self._identity, scope,
        )
        self._scope_status.setText(gettext('Checking the gallery connection…'))
        self._sync_scope_controls()

        def verify(cancelled: Event, publish: Callable[[bool], None]) -> None:
            """Check the exact mode, active owner and hint for this explicit click.

            Args:
                cancelled (Event): Current Manage dialog request lifetime.
                publish (Callable[[bool], None]): Queued verification receiver.
            Returns:
                None: Publishes one non-secret comparison result.
            Raises:
                ReadCancelled: The dialog withdrew the check before delivery.
            """
            try:
                authority.verify(cancelled)
            except ReadCancelled:
                raise
            except (OSError, RuntimeError, ValueError):
                publish(False)
            else:
                publish(True)

        self._scope_discovery.submit(verify)

    def _scope_action_is_current(self, intent: ScopeLinkIntent) -> bool:
        """Keep a queued worker result bound to its unchanged Qt presentation.

        Args:
            intent (ScopeLinkIntent): Original dialog and the command it owns.
        Returns:
            bool: The same dialog and Photos owner still want this action.
        """
        return (
            self._scope_action is intent and self._scope_dialog is intent.dialog
            and intent.dialog.isVisible() and self.connections is intent.authority.connections
            and self.gallery_address == intent.address
            and self._scope_issuer == intent.authority.issuer
            and self._session is intent.session and self._identity == intent.identity
            and self._scope_presentation_matches()
            and not self._authorization_active and not self._startup_browse
            and self._pending_live_site is None and self._can_disconnect()
        )

    def _receive_scope_action(self, matches: bool) -> None:
        """Hand one verified choice to its existing command owner.

        Args:
            matches (bool): Exact selected mode, active owner and hint matched.
        Returns:
            None: A closed or replaced dialog never admits the original command.
        """
        intent = self._scope_action
        if intent is None:
            return
        if not matches or not self._scope_action_is_current(intent):
            self._scope_action = None
            if self._scope_status is not None:
                self._scope_status.setText(gettext('Gallery connection is unavailable.'))
            return
        authority = intent.authority
        if intent.action == 'forget':
            if not self._confirm_forget_uploads(authority.issuer):
                if self._scope_action is intent and self._scope_status is not None:
                    self._scope_action = None
                    self._scope_status.clear()
                    self._sync_scope_controls()
                return
            if not self._scope_action_is_current(intent):
                if self._scope_action is intent:
                    self._scope_action = None
                    self._sync_scope_controls()
                return
        intent.dialog.accept()
        if intent.action == 'apply' and intent.scope is not None:
            self._authorize(
                'gallery:upload' in intent.scope.split(), address_override=authority.issuer,
                requested_scope=intent.scope, scope_authority=authority,
            )
        elif (intent.action == 'disconnect' and intent.session is not None
              and intent.identity is not None):
            self._unlink_site(
                authority.issuer, site=DesktopLinkedSite(
                    authority.issuer, intent.session, intent.identity[1],
                ), scope_authority=authority,
            )
        elif (intent.action == 'forget' and authority.saved is not None
              and authority.connections is not None):
            self._forget_verified_uploads(
                authority.connections, authority.saved,
                scope_authority=authority,
            )
        elif intent.action == 'reconnect' and authority.saved is not None:
            self._authorize(True, authority.saved)

    def _open_managed_browser_grants(self) -> None:
        """Open only the exact validated installation's grant-management page.

        Returns:
            None: No user-entered URL or unvalidated remote redirect is followed.
        """
        issuer = linking_issuer(self._scope_issuer + '/index.php')
        if issuer != self._scope_issuer:
            return
        try:
            if not webbrowser.open(issuer + '/index.php?page=app_linking_devices'):
                self._scope_status.setText(gettext('Could not open the gallery in your browser.'))
        except (OSError, RuntimeError):
            self._scope_status.setText(gettext('Could not open the gallery in your browser.'))

    def _scope_dialog_finished(self, _result: int) -> None:
        """Fence capability reads when the management dialog is dismissed.

        Args:
            _result (int): Native modal result; no grant state is inferred from it.
        Returns:
            None: Clears only this dialog's view-owned discovery generation.
        """
        self._scope_discovery.cancel()
        self._scope_action = None
        self._scope_dialog = None
        self._scope_checks.clear()
        self._scope_status = None
        self._scope_update_button = None
        self._scope_disconnect_button = None
        self._scope_reconnect_button = None
        self._scope_forget_button = None
        self._scope_issuer = ''
        self._scope_capabilities = frozenset()
        self._scope_saved_mode = None
        self._scope_active_target = None
        self._scope_offline_storage_ready = False
        self._scope_offline_store_available = False
        self._scope_offline_binding = None
        self._scope_live_session = None
        self._scope_live_identity = None

    def close_scope_link(self) -> None:
        """Withdraw a Manage check while the shell is closing.

        Returns:
            None: Admitted maintenance retains its independent worker lifetime.
        """
        if self._scope_dialog is not None:
            self._scope_dialog.reject()
        self._cancel_admin_authorization_preflight()
        self._cancel_saved_link_reapproval()
        if self._scope_setup_pending:
            self._scope_discovery.cancel()
            self._scope_setup_pending = False
            self._scope_setup_session = None
            self._scope_setup_identity = None
            self._clear_scope_setup_notice()
        if self._scope_link_write is not None and self._authorization_active:
            self.cancel_authorization()

    def _sync_connection_state(self) -> None:
        """Show the single connect card or the active Photos workspace.

        Returns:
            None: Offline actions stay in shell menus while local or linked
                photo surfaces retain their existing owner and session.
        """
        active = self._identity is not None or self._local_photos_active
        connecting = self._authorization_active or (
            self._identity is None and not self.link_button.isEnabled()
        )
        detail = self._lightbox_layout_restore is not None
        self._connect_card_outer.setVisible(not active and not detail)
        self._connect_card.setVisible(not active and not detail)
        self._center_toolbar.setVisible(active and not detail)
        self._split.setVisible(active or detail)
        self._gallery_panel.setVisible(
            self._identity is not None
            and self._gallery_tree.topLevelItemCount() > 0 and not detail,
        )
        offline_prompt = gettext("Link a gallery or open local photos.")
        self.status.setVisible(
            self._authorization_dialog is None
            and (connecting or active
             or (bool(self.status.text()) and self.status.text() != offline_prompt))
            and not detail,
        )
        self._sync_folder_section()

    def resume_saved_browse(self) -> None:
        """Restore the last verified Photos website after native readiness.

        Returns:
            None: Requests at most one saved browsing grant on the read lane.
                Reopening Photos leaves upload admission with its explicit owner.
        """
        if (sys.platform not in ('win32', 'darwin') or self._session is not None
                or self._local_photos_active or self._load.busy()
                or self._authorization_dialog is not None):
            return
        recent = self._recent_gallery_addresses
        if self.connections is None and not recent:
            return
        self._startup_browse = True
        self._startup_saved_mode = None
        self.link_button.setText(tr(self.language, 'linking_start'))

        def restore(
            cancelled: Event,
            publish: Callable[[
                LinkedPhotos | LiveSiteCatalogue | PhotoCatalogue | LinkingProgress
                | SavedLinkRecovery
            ], None],
        ) -> None:
            """Resolve the stored issuer and restore it without browser consent.

            Args:
                cancelled (Event): Lifetime of this startup read.
                publish (Callable[[LinkedPhotos | LiveSiteCatalogue | PhotoCatalogue | LinkingProgress | SavedLinkRecovery], None]):
                    Current UI owner's catalogue sink.
            Returns:
                None: Mounts a verified account or publishes exact saved recovery.
            """
            try:
                saved = self.connections.saved() if self.connections is not None else None
            except RuntimeError:
                saved = None
            # Before a profile has Photos history, honor its legacy upload hint.
            # Keep this fallback for upgraded profiles without an address history.
            issuer = recent[0] if recent else (
                saved.issuer if saved is not None and saved.mode == 'linked' else None
            )
            if issuer:
                publish(LinkingProgress(gettext('Checking the securely saved connection…')))
                active_target = (
                    self.connections.active()
                    if self.connections is not None else None
                )
                browse_target = saved_browse_target(saved, issuer, active_target)
                if browse_target is not None:
                    galleries = read_gallery_tree(
                        browse_target.session, cancelled,
                    )
                    path = photos_account_tree_path(
                        self.profile, issuer, browse_target.user_id,
                    )
                    tree_state = load_photos_tree_preferences(path)
                    if (cancelled.is_set()
                            or self.connections.saved() != saved
                            or self.connections.active() is not browse_target):
                        raise ReadCancelled
                    publish(LinkedPhotos(
                        browse_target.session, issuer, browse_target.user_id,
                        galleries, tree_state, owns_session=False,
                    ))
                    return
                try:
                    self._publish_saved_browse(issuer, cancelled, publish)
                except OfflineRefreshPending:
                    if saved is None or saved.mode != 'linked' or saved.issuer != issuer:
                        raise
                    if cancelled.is_set():
                        return
                    binding = saved_desktop_gallery_binding(
                        self.profile / 'offline-link.json', issuer,
                    )
                    if (binding is None or binding.issuer != saved.issuer
                            or binding.account_id != saved.account_id
                            or binding.scope != saved.scope):
                        raise
                    QT_PHOTOS_LOGGER.warning(
                        'Qt saved-link startup recovery offered: '
                        'phase=restore; reason=OfflineRefreshPending',
                    )
                    publish(SavedLinkRecovery(saved))

        self._load.submit(restore)
