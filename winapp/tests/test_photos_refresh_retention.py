# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_photos_refresh_retention.py
# Module Type: Portable Python Regression Test
# Purpose: Preserve the mounted Photos catalogue while a refresh is pending.
# Responsibilities:
#   - Verify refresh keeps the exact current rows and selected IDs visible.
#   - Verify refresh queues only its existing selected-gallery read.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Verify a pending Qt Photos refresh retains its current catalogue."""

from pathlib import Path
import sys
from threading import Event
from types import SimpleNamespace
import unittest
from unittest import mock


WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

QT_LOAD_ERROR: ImportError | OSError | None = None
try:
    from uploader.gallery_thumbnail_retry import (
        GalleryThumbnailRetry, ThumbnailRetry,
    )
    from uploader.linking import LinkingMediaThrottled
    from uploader.photos.qt.media import (
        QtPhotosMediaMixin, _gallery_catalogue_task,
    )
    from uploader.photos.qt.support import (
        PhotoCatalogueRetry, PhotosLoadResult,
    )
    from uploader.qt_photo_source import PhotoRow
except (ImportError, OSError) as error:
    QT_LOAD_ERROR = error


if QT_LOAD_ERROR is None:
    class _PhotosFixture(SimpleNamespace, QtPhotosMediaMixin):
        """Use production refresh methods with deterministic GUI dependencies."""

        _catalogue_retry_caption = ''
        language = 'en'


@unittest.skipIf(QT_LOAD_ERROR is not None, f"Qt unavailable: {QT_LOAD_ERROR}")
class PhotosRefreshRetentionTests(unittest.TestCase):
    """Keep the active gallery mounted until its replacement is verified."""

    def test_refresh_retains_rows_selection_and_single_read(self) -> None:
        """Keep the exact current view intact while the read is pending.

        Returns:
            None: Assertions verify no empty intermediate catalogue is mounted.
        """
        row = PhotoRow(41, "Current photo", Path("current.jpg"))
        queued: list[bool] = []
        bindings: list[bool] = []
        installed: list[tuple[PhotoRow, ...]] = []
        session = SimpleNamespace(can_read_media=lambda: True)
        model = SimpleNamespace(rows=(row,), selected={41})
        status = SimpleNamespace(setText=lambda _text: None)
        load_lane = SimpleNamespace(
            submit=lambda _task: queued.append(True),
        )
        playback = SimpleNamespace(bind=lambda owner, gallery: bindings.append(
            owner is session and gallery == 7,
        ))
        photos = _PhotosFixture(
            _session=session,
            _gallery_id=7,
            _rendered_gallery=7,
            _rendered_session=session,
            _photo_info_cache={(7, 41): object()},
            _remember_viewport=lambda: None,
            _sync_folder_section=lambda: None,
            _start_progress=lambda: None,
            _update_preload_priority=lambda: None,
            _install_catalogue=lambda rows: installed.append(rows),
            _catalogue_retry=GalleryThumbnailRetry(),
            _catalogue_retry_timer=SimpleNamespace(stop=lambda: None),
            _catalogue_retry_target=None,
            _load=load_lane,
            model=model,
            status=status,
            playback=playback,
        )

        QtPhotosMediaMixin.refresh(photos)

        self.assertEqual(model.rows, (row,))
        self.assertEqual(model.selected, {41})
        self.assertEqual(queued, [True])
        self.assertEqual(bindings, [True])
        self.assertEqual(photos._photo_info_cache, {})
        self.assertEqual(installed, [])

    def test_changed_gallery_clears_previous_rows_before_read(self) -> None:
        """Never leave one gallery's rows mounted under a different selection.

        Returns:
            None: The prior physical gallery is cleared before the new read.
        """
        row = PhotoRow(41, "Prior photo", Path("prior.jpg"))
        queued: list[bool] = []
        installed: list[tuple[PhotoRow, ...]] = []
        session = SimpleNamespace(available=lambda: True)
        model = SimpleNamespace(rows=(row,), selected={41})
        photos = _PhotosFixture(
            _session=session,
            _gallery_id=8,
            _rendered_gallery=7,
            _rendered_session=session,
            _photo_info_cache={},
            _remember_viewport=lambda: None,
            _sync_folder_section=lambda: None,
            _start_progress=lambda: None,
            _update_preload_priority=lambda: None,
            _install_catalogue=lambda rows: installed.append(rows),
            _catalogue_retry=GalleryThumbnailRetry(),
            _catalogue_retry_timer=SimpleNamespace(stop=lambda: None),
            _catalogue_retry_target=None,
            _load=SimpleNamespace(submit=lambda _task: queued.append(True)),
            model=model,
            status=SimpleNamespace(setText=lambda _text: None),
            playback=SimpleNamespace(bind=lambda _owner, _gallery: None),
        )

        QtPhotosMediaMixin.refresh(photos)

        self.assertEqual(installed, [()])
        self.assertEqual(queued, [True])

    def test_replacement_session_clears_same_gallery_rows(self) -> None:
        """Never retain rows across a changed authorization owner.

        Returns:
            None: Same gallery IDs do not bridge distinct linked sessions.
        """
        previous_session = SimpleNamespace(available=lambda: True)
        current_session = SimpleNamespace(available=lambda: True)
        installed: list[tuple[PhotoRow, ...]] = []
        queued: list[bool] = []
        photos = _PhotosFixture(
            _session=current_session,
            _gallery_id=7,
            _rendered_gallery=7,
            _rendered_session=previous_session,
            _photo_info_cache={},
            _remember_viewport=lambda: None,
            _sync_folder_section=lambda: None,
            _start_progress=lambda: None,
            _update_preload_priority=lambda: None,
            _install_catalogue=lambda rows: installed.append(rows),
            _catalogue_retry=GalleryThumbnailRetry(),
            _catalogue_retry_timer=SimpleNamespace(stop=lambda: None),
            _catalogue_retry_target=None,
            _load=SimpleNamespace(submit=lambda _task: queued.append(True)),
            model=SimpleNamespace(rows=(), selected=set()),
            status=SimpleNamespace(setText=lambda _text: None),
            playback=SimpleNamespace(bind=lambda _owner, _gallery: None),
        )

        QtPhotosMediaMixin.refresh(photos)

        self.assertEqual(installed, [()])
        self.assertEqual(queued, [True])

    def test_only_typed_throttle_with_retry_after_becomes_retry_result(self) -> None:
        """Transfer validated 429 evidence without exposing response content.

        Returns:
            None: Exact route, selected gallery and safe delay are retained.
        """
        session = SimpleNamespace(media_page=mock.Mock(
            side_effect=LinkingMediaThrottled(
                3, route="app_linking_media",
            ),
        ))
        published: list[PhotosLoadResult] = []
        task = _gallery_catalogue_task(session, 7)

        task(Event(), published.append)

        result, = published
        self.assertIsInstance(result, PhotoCatalogueRetry)
        self.assertIs(result.session, session)
        self.assertEqual(result.gallery_id, 7)
        self.assertEqual(result.retry.delay_seconds, 3.0)

    def test_retry_waits_for_lane_and_rechecks_exact_authority(self) -> None:
        """Retry one exact gallery only after both delay and lane completion.

        Returns:
            None: Held workers rearm one timer and changed authority sends none.
        """
        session = SimpleNamespace(
            available=lambda: True,
            can_read_media=lambda: True,
        )
        lane = SimpleNamespace(busy=mock.Mock(return_value=True), submit=mock.Mock())
        timer = SimpleNamespace(start=mock.Mock(), stop=mock.Mock())
        retry = GalleryThumbnailRetry()
        retry.start(ThumbnailRetry(1.0, None), now=10.0)
        photos = _PhotosFixture(
            _catalogue_retry=retry,
            _catalogue_retry_timer=timer,
            _catalogue_retry_target=(session, 7),
            _load=lane,
            _session=session,
            _gallery_id=7,
            status=SimpleNamespace(
                text=lambda: 'Loading photos…', setText=mock.Mock(), clear=mock.Mock(),
            ),
        )

        with mock.patch(
            "uploader.photos.qt.media.time.monotonic", return_value=100.0,
        ):
            QtPhotosMediaMixin._resume_catalogue_retry(photos)

        lane.busy.assert_called_once_with()
        timer.start.assert_called_once()
        lane.busy.reset_mock(return_value=True)
        timer.start.reset_mock()
        lane.busy.return_value = False
        retry.start(ThumbnailRetry(1.0, None), now=10.0)
        photos._catalogue_retry_target = (session, 7)
        with mock.patch(
            "uploader.photos.qt.media.time.monotonic", return_value=100.0,
        ):
            QtPhotosMediaMixin._resume_catalogue_retry(photos)
        lane.submit.assert_called_once()

        lane.submit.reset_mock()
        retry.start(ThumbnailRetry(1.0, None), now=10.0)
        photos._catalogue_retry_target = (session, 7)
        photos._session = SimpleNamespace(
            available=lambda: True,
            can_read_media=lambda: True,
        )
        with mock.patch(
            "uploader.photos.qt.media.time.monotonic", return_value=100.0,
        ):
            QtPhotosMediaMixin._resume_catalogue_retry(photos)
        lane.submit.assert_not_called()


if __name__ == "__main__":
    unittest.main()
