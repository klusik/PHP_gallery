# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/dependency_versions.py
# Module Type: Build and Qualification Dependency Evidence
# Purpose: Report exact Python and relevant package versions.
# Responsibilities:
#   - Collect package metadata without importing optional GUI stacks.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Collect bounded dependency version evidence without importing Qt."""

import importlib.metadata
import platform


DEPENDENCY_DISTRIBUTIONS = {
    "pillow": "Pillow",
    "pystray": "pystray",
    "reportlab": "reportlab",
    "pypdf": "pypdf",
    "polib": "polib",
    "pyside6_essentials": "PySide6-Essentials",
    "shiboken6": "Shiboken6",
    "pyinstaller": "PyInstaller",
    "altgraph": "altgraph",
    "packaging": "packaging",
    "pyinstaller_hooks_contrib": "pyinstaller-hooks-contrib",
    "pefile": "pefile",
    "pywin32_ctypes": "pywin32-ctypes",
    "psutil": "psutil",
    "charset_normalizer": "charset-normalizer",
    "six": "six",
    "setuptools": "setuptools",
    "pyobjc_core": "pyobjc-core",
    "pyobjc_framework_cocoa": "pyobjc-framework-Cocoa",
    "pyobjc_framework_quartz": "pyobjc-framework-Quartz",
}


def dependency_versions() -> dict[str, str | None]:
    """Return Python and selected installed distribution versions.

    Returns:
        dict[str, str | None]: Flat lower_snake keys for interpreter and
            distribution versions. Missing optional distributions and runtime
            versions unavailable to this process are represented by None.
    """
    versions: dict[str, str | None] = {
        "python": platform.python_version(),
        "python_implementation": platform.python_implementation(),
    }
    for key, distribution in DEPENDENCY_DISTRIBUTIONS.items():
        try:
            versions[key] = importlib.metadata.version(distribution)
        except (importlib.metadata.PackageNotFoundError, OSError):
            versions[key] = None
    return versions
