"""User login auto-start management (Windows shortcut / Linux XDG entry).

On Windows the startup shortcut lives in the current user's Startup folder.
On Linux/Ubuntu an XDG autostart .desktop entry is written to
~/.config/autostart, so no administrator rights are needed either.
"""
from __future__ import annotations

import os
import shlex
import subprocess
import sys
from pathlib import Path

SHORTCUT_NAME = "Office Time Tracker.lnk"
LINUX_ENTRY_NAME = "attendance-software.desktop"


def _is_windows() -> bool:
    return os.name == "nt"


def startup_folder() -> Path:
    appdata = os.environ.get("APPDATA")
    if appdata:
        return Path(appdata) / "Microsoft" / "Windows" / "Start Menu" / "Programs" / "Startup"
    return Path.home() / "AppData" / "Roaming" / "Microsoft" / "Windows" / "Start Menu" / "Programs" / "Startup"


def linux_autostart_path() -> Path:
    config_home = os.environ.get("XDG_CONFIG_HOME")
    base = Path(config_home).expanduser() if config_home else Path.home() / ".config"
    return base / "autostart" / LINUX_ENTRY_NAME


def shortcut_path() -> Path:
    if not _is_windows():
        return linux_autostart_path()
    return startup_folder() / SHORTCUT_NAME


def is_installed() -> bool:
    return shortcut_path().exists()


def pythonw_path() -> Path:
    executable = Path(sys.executable)
    candidate = executable.with_name("pythonw.exe")
    return candidate if candidate.exists() else executable


def _powershell(script: str) -> None:
    flags = 0
    if hasattr(subprocess, "CREATE_NO_WINDOW"):
        flags = subprocess.CREATE_NO_WINDOW
    completed = subprocess.run(
        ["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-Command", script],
        capture_output=True,
        text=True,
        creationflags=flags,
        timeout=30,
    )
    if completed.returncode != 0:
        raise RuntimeError(completed.stderr.strip() or completed.stdout.strip() or "PowerShell failed")


def install(main_script: str | Path) -> Path:
    target = shortcut_path()
    target.parent.mkdir(parents=True, exist_ok=True)
    if not _is_windows():
        if getattr(sys, "frozen", False):
            command = shlex.quote(str(Path(sys.executable).resolve()))
        else:
            script_path = Path(main_script).resolve()
            command = f"{shlex.quote(str(Path(sys.executable).resolve()))} {shlex.quote(str(script_path))}"
        icon_path = Path(main_script).resolve().parent / "assets" / "app-icon.png"
        content = (
            "[Desktop Entry]\n"
            "Type=Application\n"
            "Name=Office Time Tracker\n"
            "Comment=Attendance Software office tracker\n"
            f"Exec={command}\n"
            f"Icon={icon_path}\n"
            "Terminal=false\n"
            "X-GNOME-Autostart-enabled=true\n"
        )
        target.write_text(content, encoding="utf-8")
        return target

    if getattr(sys, "frozen", False):
        # Installed/PyInstaller build: run the exe directly, not pythonw+main.py.
        executable = Path(sys.executable).resolve()
        target_exe = str(executable)
        arguments = ""
        working_dir = executable.parent
        icon_location = f"{executable},0"
    else:
        script_path = Path(main_script).resolve()
        working_dir = script_path.parent
        target_exe = str(pythonw_path())
        arguments = f'"{script_path}"'
        icon_location = str(working_dir / "assets" / "app.ico")
    escaped_target = str(target).replace("'", "''")
    escaped_exe = target_exe.replace("'", "''")
    escaped_args = arguments.replace("'", "''")
    escaped_workdir = str(working_dir).replace("'", "''")
    escaped_icon = icon_location.replace("'", "''")
    script = (
        "$ws = New-Object -ComObject WScript.Shell; "
        f"$sc = $ws.CreateShortcut('{escaped_target}'); "
        f"$sc.TargetPath = '{escaped_exe}'; "
        f"$sc.Arguments = '{escaped_args}'; "
        f"$sc.WorkingDirectory = '{escaped_workdir}'; "
        "$sc.WindowStyle = 1; "
        "$sc.Description = 'Office Time Tracker - Dhaka'; "
        f"$sc.IconLocation = '{escaped_icon}'; "
        "$sc.Save()"
    )
    _powershell(script)
    return target


def uninstall() -> None:
    target = shortcut_path()
    if target.exists():
        target.unlink()
