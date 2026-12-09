# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: scripts/source_contracts/qt_only.py
# Module Type: Absolute Python Desktop Toolkit Policy
# Purpose: Reject retired Tk dependencies without importing examined code.
# Responsibilities:
#   - Inspect import statements, literal dynamic imports and freezing inputs.
#   - Ignore inert documentation, negative assertions and exclusion lists.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import ast


def retired_module(name: str) -> bool:
    """Identify a retired toolkit or removed desktop module.

    Args:
        name (str): Absolute module name or relative module path.

    Returns:
        bool: True only for a forbidden module or its descendants.
    """
    normalized = name.lstrip(".").lower()
    prefixes = (
        "tkinter", "_tkinter", "ttk", "tix", "customtkinter",
        "ttkbootstrap", "tkinterdnd2", "tkinterweb", "turtle",
        "idlelib", "pil.imagetk", "matplotlib.backends.backend_tkagg",
        "matplotlib.backends.backend_tkcairo",
        "matplotlib.backends._backend_tk", "matplotlib.backends._tkagg",
        "uploader.native_gallery_viewer", "uploader.photos_workspace",
        "uploader.gui_backend",
    )
    return any(
        normalized == prefix or normalized.startswith(prefix + ".")
        for prefix in prefixes
    )


def dotted_name(node: ast.AST) -> str:
    """Read a qualified callable or attribute name without evaluation.

    Args:
        node (ast.AST): Parsed expression to inspect.

    Returns:
        str: Dotted name, or an empty string for other expressions.
    """
    if isinstance(node, ast.Name):
        return node.id
    if isinstance(node, ast.Attribute):
        base = dotted_name(node.value)
        return base + "." + node.attr if base else ""
    return ""


def literal_string(node: ast.AST | None) -> str | None:
    """Resolve plain strings and statically concatenated string literals.

    Args:
        node (ast.AST | None): Parsed argument, if present.

    Returns:
        str | None: Literal value when statically known; otherwise None.
    """
    if isinstance(node, ast.Constant) and isinstance(node.value, str):
        return node.value
    if isinstance(node, ast.BinOp) and isinstance(node.op, ast.Add):
        left = literal_string(node.left)
        right = literal_string(node.right)
        if left is not None and right is not None:
            return left + right
    return None


def qt_only_findings(tree: ast.AST) -> list[dict[str, str | int]]:
    """Inspect actual Python import and packaging expressions for Tk.

    Args:
        tree (ast.AST): Parsed module, including a PyInstaller specification.

    Returns:
        list[dict[str, str | int]]: Unique located policy findings; no source
            values or fixture contents are returned.
    """
    nodes = list(ast.walk(tree))
    aliases: dict[str, str] = {}
    findings: set[tuple[int, str]] = set()
    for node in nodes:
        if isinstance(node, ast.Import):
            for alias in node.names:
                aliases[alias.asname or alias.name.split(".")[0]] = (
                    alias.name if alias.asname else alias.name.split(".")[0]
                )
                if retired_module(alias.name):
                    findings.add((node.lineno, "python.retired_tk_import"))
        elif isinstance(node, ast.ImportFrom):
            module = node.module or ""
            if node.level and module.split(".")[0] in (
                "native_gallery_viewer", "photos_workspace", "gui_backend",
            ):
                module = "uploader." + module
            for alias in node.names:
                qualified = module + "." + alias.name if module else alias.name
                if node.level and not module and alias.name in (
                    "native_gallery_viewer", "photos_workspace", "gui_backend",
                ):
                    qualified = "uploader." + alias.name
                if not node.level:
                    aliases[alias.asname or alias.name] = qualified
                if retired_module(module) or retired_module(qualified):
                    findings.add((node.lineno, "python.retired_tk_import"))

    for node in nodes:
        if not isinstance(node, ast.Call):
            continue
        name = dotted_name(node.func)
        head, separator, tail = name.partition(".")
        resolved = aliases.get(head, head) + separator + tail
        argument = node.args[0] if node.args else next(
            (keyword.value for keyword in node.keywords
             if keyword.arg in ("name", "module", "package", "backend")),
            None,
        )
        value = literal_string(argument)
        if resolved in ("__import__", "builtins.__import__", "importlib.import_module"):
            if value is not None and retired_module(value):
                findings.add((node.lineno, "python.retired_tk_dynamic_import"))
        elif resolved == "matplotlib.use":
            if value is not None and value.lower() in ("tkagg", "tkcairo"):
                findings.add((node.lineno, "python.retired_tk_backend"))
        elif resolved in (
            "PyInstaller.utils.hooks.collect_all",
            "PyInstaller.utils.hooks.collect_submodules",
            "PyInstaller.utils.hooks.collect_data_files",
            "PyInstaller.utils.hooks.collect_dynamic_libs",
        ):
            if value is not None and retired_module(value):
                findings.add((node.lineno, "python.retired_tk_packaging"))
        if resolved.rsplit(".", 1)[-1] == "Analysis":
            for keyword in node.keywords:
                if keyword.arg != "hiddenimports":
                    continue
                for item in ast.walk(keyword.value):
                    literal = literal_string(item)
                    if literal is not None and retired_module(literal):
                        findings.add((node.lineno, "python.retired_tk_packaging"))
    return [{"line": line, "rule": rule} for line, rule in sorted(findings)]
