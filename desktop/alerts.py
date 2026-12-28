"""Auto-stop alerts for the desktop tracker.

When a tracking session stops on its own (inactivity timeout, office hours
ended, or a break allowance running out) the taskbar/window icon is recoloured
red and a popup notice is shown so the staff member notices immediately.
"""
from __future__ import annotations

import ctypes
import logging
import os
import tkinter as tk
from pathlib import Path

from config import APP_NAME, DATA_DIR, ICON_PATH, ROOT_DIR, format_duration

log = logging.getLogger(__name__)

try:
    from PIL import Image, ImageTk

    PIL_AVAILABLE = True
except Exception:  # pragma: no cover - Pillow is optional for alerts
    Image = None
    ImageTk = None
    PIL_AVAILABLE = False

ALERT_BG = "#c2413b"
ALERT_DARK = "#8f1f1a"
SURFACE = "#ffffff"
TEXT = "#16231d"
MUTED = "#68776f"
GREEN = "#0f7a53"
SOFT = "#eef2ef"
FONT = "Segoe UI"

REASON_TITLES = {
    "Inactivity timeout": "Auto-stopped: inactivity timeout",
    "Office hours ended": "Auto-stopped: office hours ended",
    "Break allowance ended": "Auto-stopped: break allowance ended",
    "Computer locked": "Auto-stopped: computer locked",
    "Computer restarted": "Auto-stopped: computer restarted",
    "Previous day's open session closed": "Auto-stopped: previous day's session closed",
}

REASON_DETAILS = {
    "Inactivity timeout": "No keyboard or mouse activity was detected before the stop timer.",
    "Office hours ended": "The office work window has closed, so tracking was stopped.",
    "Break allowance ended": "The break ran past its allowed time, so tracking was stopped.",
    "Computer locked": "The computer was locked, so tracking was stopped. Unlock and press Start tracking to continue.",
    "Computer restarted": "The PC was restarted while tracking was active, so tracking stayed stopped. Press Start tracking to continue.",
    "Previous day's open session closed": "A session left open from a previous day was closed.",
}


def _source_icon_path() -> Path | None:
    for candidate in (ICON_PATH, ROOT_DIR / "assets" / "app-icon.png"):
        try:
            if candidate.exists():
                return candidate
        except OSError:
            pass
    return None


def _alert_icon_path() -> Path | None:
    """Create (once) a red-tinted copy of the app icon as an .ico file."""
    if not PIL_AVAILABLE:
        return None
    source = _source_icon_path()
    if source is None:
        return None
    try:
        cache_dir = DATA_DIR / "alerts"
        cache_dir.mkdir(parents=True, exist_ok=True)
        target = cache_dir / "auto_stop.ico"
        if target.exists() and target.stat().st_mtime >= source.stat().st_mtime:
            return target

        image = Image.open(source).convert("RGBA")
        red, green, blue, alpha = image.split()
        red = red.point(lambda value: min(255, int(value * 1.25 + 45)))
        green = green.point(lambda value: int(value * 0.28))
        blue = blue.point(lambda value: int(value * 0.28))
        alert = Image.merge("RGBA", (red, green, blue, alpha))
        alert.save(
            target,
            format="ICO",
            sizes=[(16, 16), (24, 24), (32, 32), (48, 48), (64, 64), (128, 128), (256, 256)],
        )
        return target
    except Exception as exc:  # pragma: no cover - defensive
        log.warning("Could not build alert icon: %s", exc)
        return None


def _alert_photo(width: int = 64):
    if not PIL_AVAILABLE:
        return None
    source = _source_icon_path()
    if source is None:
        return None
    try:
        image = Image.open(source).convert("RGBA")
        red, green, blue, alpha = image.split()
        red = red.point(lambda value: min(255, int(value * 1.25 + 45)))
        green = green.point(lambda value: int(value * 0.28))
        blue = blue.point(lambda value: int(value * 0.28))
        alert = Image.merge("RGBA", (red, green, blue, alpha))
        alert.thumbnail((width, width))
        return ImageTk.PhotoImage(alert)
    except Exception as exc:  # pragma: no cover - defensive
        log.warning("Could not build alert photo: %s", exc)
        return None


def _fallback_alert_photo() -> tk.PhotoImage:
    """Pure Tk red '!' icon used when Pillow is not installed."""
    photo = tk.PhotoImage(width=32, height=32)
    photo.put(ALERT_BG, to=(0, 0, 32, 32))
    photo.put("#ffffff", to=(13, 5, 19, 21))
    photo.put("#ffffff", to=(13, 24, 19, 29))
    return photo


def set_alert_icon(root: tk.Tk, alert: bool) -> bool:
    """Switch the window/taskbar icon between the normal green and alert red."""
    if bool(getattr(root, "_alert_icon_active", False)) == bool(alert):
        return True

    try:
        if alert:
            ico = _alert_icon_path()
            if os.name == "nt" and ico is not None:
                try:
                    root.iconbitmap(str(ico), default=True)
                    root._alert_icon_active = True
                    return True
                except tk.TclError:
                    pass
            photo = _alert_photo() or _fallback_alert_photo()
            root._alert_icon_ref = photo
            root.iconphoto(True, photo)
            root._alert_icon_active = True
            return True

        # Restore the normal icon.
        if os.name == "nt" and ICON_PATH.exists():
            try:
                root.iconbitmap(str(ICON_PATH), default=True)
                root._alert_icon_active = False
                return True
            except tk.TclError:
                pass
        original = getattr(root, "_app_icon", None)
        if original is None and PIL_AVAILABLE:
            source = _source_icon_path()
            if source is not None:
                icon = Image.open(source).convert("RGBA")
                icon.thumbnail((64, 64))
                original = ImageTk.PhotoImage(icon)
                root._app_icon = original
        if original is not None:
            root.iconphoto(True, original)
        root._alert_icon_active = False
        return True
    except Exception as exc:  # pragma: no cover - defensive
        log.warning("Could not update window icon: %s", exc)
        return False


def flash_taskbar(root: tk.Tk) -> None:
    """Flash the taskbar button until the user returns to the app."""
    if not hasattr(ctypes, "windll"):
        return
    try:
        class FLASHWINFO(ctypes.Structure):
            _fields_ = [
                ("cbSize", ctypes.c_uint),
                ("hwnd", ctypes.c_void_p),
                ("dwFlags", ctypes.c_uint),
                ("uCount", ctypes.c_uint),
                ("dwTimeout", ctypes.c_uint),
            ]

        hwnd = ctypes.windll.user32.GetParent(root.winfo_id()) or root.winfo_id()
        info = FLASHWINFO(
            ctypes.sizeof(FLASHWINFO),
            hwnd,
            3 | 12,  # FLASHW_ALL | FLASHW_TIMERNOFG
            0,
            0,
        )
        ctypes.windll.user32.FlashWindowEx(ctypes.byref(info))
    except Exception:
        pass


def play_alert_sound(root: tk.Tk) -> None:
    try:
        import winsound

        winsound.MessageBeep(winsound.MB_ICONEXCLAMATION)
    except Exception:
        try:
            root.bell()
        except tk.TclError:
            pass


def bring_to_front(root: tk.Tk) -> None:
    try:
        root.deiconify()
        root.lift()
        root.attributes("-topmost", True)
        root.after(500, lambda: root.attributes("-topmost", False))
        root.focus_force()
    except tk.TclError:
        pass


def show_auto_stop_popup(root: tk.Tk, info: dict, on_open=None) -> tk.Toplevel | None:
    """Show a non-blocking bottom-right popup describing the auto-stop."""
    reason = str(info.get("reason") or "Tracking stopped automatically")
    title = REASON_TITLES.get(reason, f"Auto-stopped: {reason}")
    detail = REASON_DETAILS.get(reason, "Tracking was stopped automatically.")

    parts = [f"{format_duration(info.get('active_seconds', 0))} active"]
    if int(info.get("idle_seconds", 0)):
        parts.append(f"{format_duration(info.get('idle_seconds', 0))} idle")
    if int(info.get("away_seconds", 0)):
        parts.append(f"{format_duration(info.get('away_seconds', 0))} away")
    if int(info.get("break_seconds", 0)):
        parts.append(f"{format_duration(info.get('break_seconds', 0))} break")
    summary = "Saved session: " + " · ".join(parts)

    try:
        previous = getattr(root, "_auto_stop_popup", None)
        if previous is not None:
            try:
                previous.destroy()
            except tk.TclError:
                pass

        popup = tk.Toplevel(root)
        popup.withdraw()
        popup.overrideredirect(True)
        popup.attributes("-topmost", True)
        popup.configure(bg=ALERT_BG)
        root._auto_stop_popup = popup

        inner = tk.Frame(popup, bg=SURFACE)
        inner.pack(fill="both", expand=True, padx=2, pady=2)

        header = tk.Frame(inner, bg=ALERT_BG)
        header.pack(fill="x")
        tk.Label(
            header,
            text=f"⚠  {APP_NAME.upper()}",
            bg=ALERT_BG,
            fg="#ffffff",
            font=(FONT, 8, "bold"),
            anchor="w",
        ).pack(fill="x", padx=14, pady=(7, 5))

        body = tk.Frame(inner, bg=SURFACE)
        body.pack(fill="both", expand=True, padx=14, pady=(10, 12))
        tk.Label(
            body,
            text=title,
            bg=SURFACE,
            fg=ALERT_DARK,
            font=(FONT, 11, "bold"),
            anchor="w",
            justify="left",
            wraplength=360,
        ).pack(fill="x")
        tk.Label(
            body,
            text=detail,
            bg=SURFACE,
            fg=TEXT,
            font=(FONT, 9),
            anchor="w",
            justify="left",
            wraplength=360,
        ).pack(fill="x", pady=(4, 2))
        tk.Label(
            body,
            text=summary,
            bg=SURFACE,
            fg=MUTED,
            font=(FONT, 8),
            anchor="w",
            justify="left",
            wraplength=360,
        ).pack(fill="x", pady=(0, 10))

        buttons = tk.Frame(body, bg=SURFACE)
        buttons.pack(fill="x")

        def close_popup() -> None:
            job = getattr(popup, "_auto_close_job", None)
            if job:
                try:
                    popup.after_cancel(job)
                except tk.TclError:
                    pass
            try:
                popup.destroy()
            except tk.TclError:
                pass
            if getattr(root, "_auto_stop_popup", None) is popup:
                root._auto_stop_popup = None

        def open_tracker() -> None:
            close_popup()
            if callable(on_open):
                on_open()
            else:
                bring_to_front(root)

        open_button = tk.Button(
            buttons,
            text="Open tracker",
            command=open_tracker,
            bg=GREEN,
            fg="#ffffff",
            activebackground="#0a5138",
            activeforeground="#ffffff",
            relief="flat",
            bd=0,
            cursor="hand2",
            font=(FONT, 9, "bold"),
            padx=12,
            pady=6,
            highlightthickness=0,
        )
        open_button.pack(side="left")
        tk.Button(
            buttons,
            text="Dismiss",
            command=close_popup,
            bg=SOFT,
            fg=TEXT,
            activebackground="#dfe7e2",
            activeforeground=TEXT,
            relief="flat",
            bd=0,
            cursor="hand2",
            font=(FONT, 9, "bold"),
            padx=12,
            pady=6,
            highlightthickness=0,
        ).pack(side="left", padx=(8, 0))

        popup.update_idletasks()
        width = 400
        height = max(120, popup.winfo_reqheight())
        x = max(0, popup.winfo_screenwidth() - width - 24)
        y = max(0, popup.winfo_screenheight() - height - 80)
        popup.geometry(f"{width}x{height}+{x}+{y}")
        popup.deiconify()
        popup.lift()
        popup._auto_close_job = popup.after(20000, close_popup)
        return popup
    except tk.TclError as exc:
        log.warning("Could not show auto-stop popup: %s", exc)
        return None
