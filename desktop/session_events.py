"""Windows workstation lock/unlock notifications.

A hidden top-level window is created on a daemon thread and registered with
``WTSRegisterSessionNotification``. Windows sends ``WM_WTSSESSION_CHANGE``
whenever the current session is locked or unlocked, which lets the tracker
stop immediately instead of waiting for the inactivity stop timer.
"""
from __future__ import annotations

import ctypes
import logging
import os
import threading

log = logging.getLogger(__name__)

WM_WTSSESSION_CHANGE = 0x02B1
WM_CLOSE = 0x0010
WM_DESTROY = 0x0002
WTS_SESSION_LOCK = 0x7
WTS_SESSION_UNLOCK = 0x8
NOTIFY_FOR_THIS_SESSION = 0
CLASS_NAME = "OfficeTimeTrackerSessionEvents"
WINDOW_TITLE = "Office Time Tracker Session Events"


class SessionEventListener:
    """Listen for Windows workstation lock/unlock notifications.

    Callbacks run on the listener's background thread, so they must be
    thread-safe (the tracking engine locks its own state).
    """

    def __init__(self, on_lock=None, on_unlock=None) -> None:
        self._on_lock = on_lock
        self._on_unlock = on_unlock
        self._thread: threading.Thread | None = None
        self._ready = threading.Event()
        self._stop_requested = threading.Event()
        self._hwnd = None
        self._wndproc_ref = None
        self.available = False

    def start(self) -> bool:
        if os.name != "nt":
            return False
        if self._thread and self._thread.is_alive():
            return self.available
        self._ready.clear()
        self._stop_requested.clear()
        self.available = False
        self._thread = threading.Thread(
            target=self._run,
            name="session-lock-events",
            daemon=True,
        )
        self._thread.start()
        self._ready.wait(timeout=5.0)
        return self.available

    def stop(self) -> None:
        self._stop_requested.set()
        hwnd = self._hwnd
        if hwnd and os.name == "nt":
            try:
                user32 = ctypes.WinDLL("user32", use_last_error=True)
                user32.PostMessageW.argtypes = [
                    ctypes.c_void_p,
                    ctypes.c_uint,
                    ctypes.c_size_t,
                    ctypes.c_ssize_t,
                ]
                user32.PostMessageW.restype = ctypes.c_int
                user32.PostMessageW(hwnd, WM_CLOSE, 0, 0)
            except Exception:
                log.debug("Could not close session event window", exc_info=True)
        thread = self._thread
        if thread and thread.is_alive() and thread is not threading.current_thread():
            thread.join(timeout=2.0)
        self._thread = None
        self.available = False

    def _dispatch(self, callback) -> None:
        if callback is None:
            return
        try:
            callback()
        except Exception:
            log.exception("Session event callback failed")

    def _run(self) -> None:
        try:
            self._run_message_loop()
        except Exception:
            log.exception("Session lock listener stopped unexpectedly")
        finally:
            self.available = False
            self._hwnd = None
            self._ready.set()

    def _run_message_loop(self) -> None:
        from ctypes import wintypes

        LRESULT = ctypes.c_ssize_t
        WNDPROC = ctypes.WINFUNCTYPE(
            LRESULT,
            wintypes.HWND,
            wintypes.UINT,
            wintypes.WPARAM,
            wintypes.LPARAM,
        )

        class WNDCLASSW(ctypes.Structure):
            _fields_ = [
                ("style", wintypes.UINT),
                ("lpfnWndProc", WNDPROC),
                ("cbClsExtra", ctypes.c_int),
                ("cbWndExtra", ctypes.c_int),
                ("hInstance", wintypes.HINSTANCE),
                ("hIcon", wintypes.HICON),
                ("hCursor", wintypes.HANDLE),
                ("hbrBackground", wintypes.HBRUSH),
                ("lpszMenuName", wintypes.LPCWSTR),
                ("lpszClassName", wintypes.LPCWSTR),
            ]

        user32 = ctypes.WinDLL("user32", use_last_error=True)
        kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
        try:
            wtsapi32 = ctypes.WinDLL("wtsapi32", use_last_error=True)
        except OSError:
            log.warning("wtsapi32 unavailable; session lock detection disabled")
            return

        user32.DefWindowProcW.argtypes = [
            wintypes.HWND,
            wintypes.UINT,
            wintypes.WPARAM,
            wintypes.LPARAM,
        ]
        user32.DefWindowProcW.restype = LRESULT
        user32.RegisterClassW.argtypes = [ctypes.POINTER(WNDCLASSW)]
        user32.RegisterClassW.restype = wintypes.ATOM
        user32.UnregisterClassW.argtypes = [wintypes.LPCWSTR, wintypes.HINSTANCE]
        user32.UnregisterClassW.restype = wintypes.BOOL
        user32.CreateWindowExW.argtypes = [
            wintypes.DWORD,
            wintypes.LPCWSTR,
            wintypes.LPCWSTR,
            wintypes.DWORD,
            ctypes.c_int,
            ctypes.c_int,
            ctypes.c_int,
            ctypes.c_int,
            wintypes.HWND,
            wintypes.HMENU,
            wintypes.HINSTANCE,
            wintypes.LPVOID,
        ]
        user32.CreateWindowExW.restype = wintypes.HWND
        user32.DestroyWindow.argtypes = [wintypes.HWND]
        user32.DestroyWindow.restype = wintypes.BOOL
        user32.PostMessageW.argtypes = [
            wintypes.HWND,
            wintypes.UINT,
            wintypes.WPARAM,
            wintypes.LPARAM,
        ]
        user32.PostMessageW.restype = wintypes.BOOL
        user32.GetMessageW.argtypes = [
            ctypes.POINTER(wintypes.MSG),
            wintypes.HWND,
            wintypes.UINT,
            wintypes.UINT,
        ]
        user32.GetMessageW.restype = ctypes.c_int
        user32.TranslateMessage.argtypes = [ctypes.POINTER(wintypes.MSG)]
        user32.TranslateMessage.restype = wintypes.BOOL
        user32.DispatchMessageW.argtypes = [ctypes.POINTER(wintypes.MSG)]
        user32.DispatchMessageW.restype = LRESULT
        user32.PostQuitMessage.argtypes = [ctypes.c_int]
        user32.PostQuitMessage.restype = None
        kernel32.GetModuleHandleW.argtypes = [wintypes.LPCWSTR]
        kernel32.GetModuleHandleW.restype = wintypes.HMODULE
        wtsapi32.WTSRegisterSessionNotification.argtypes = [wintypes.HWND, wintypes.DWORD]
        wtsapi32.WTSRegisterSessionNotification.restype = wintypes.BOOL
        wtsapi32.WTSUnRegisterSessionNotification.argtypes = [wintypes.HWND]
        wtsapi32.WTSUnRegisterSessionNotification.restype = wintypes.BOOL

        @WNDPROC
        def wnd_proc(hwnd, msg, wparam, lparam):
            try:
                if msg == WM_WTSSESSION_CHANGE:
                    if int(wparam) == WTS_SESSION_LOCK:
                        self._dispatch(self._on_lock)
                    elif int(wparam) == WTS_SESSION_UNLOCK:
                        self._dispatch(self._on_unlock)
                    return 0
                if msg == WM_CLOSE:
                    user32.DestroyWindow(hwnd)
                    return 0
                if msg == WM_DESTROY:
                    user32.PostQuitMessage(0)
                    return 0
            except Exception:
                log.exception("Session event window procedure failed")
            return user32.DefWindowProcW(hwnd, msg, wparam, lparam)

        self._wndproc_ref = wnd_proc
        hinstance = kernel32.GetModuleHandleW(None)
        window_class = WNDCLASSW()
        window_class.style = 0
        window_class.lpfnWndProc = wnd_proc
        window_class.hInstance = hinstance
        window_class.lpszClassName = CLASS_NAME
        if not user32.RegisterClassW(ctypes.byref(window_class)):
            error = ctypes.get_last_error()
            if error != 1410:  # ERROR_CLASS_ALREADY_EXISTS
                log.warning("Could not register session event window class (%s)", error)
                return

        hwnd = user32.CreateWindowExW(
            0,
            CLASS_NAME,
            WINDOW_TITLE,
            0,
            0,
            0,
            0,
            0,
            None,
            None,
            hinstance,
            None,
        )
        if not hwnd:
            log.warning("Could not create session event window (%s)", ctypes.get_last_error())
            return

        self._hwnd = hwnd
        if not wtsapi32.WTSRegisterSessionNotification(hwnd, NOTIFY_FOR_THIS_SESSION):
            log.warning(
                "Could not register for Windows session notifications (%s)",
                ctypes.get_last_error(),
            )
            user32.DestroyWindow(hwnd)
            self._hwnd = None
            return

        self.available = True
        self._ready.set()
        if self._stop_requested.is_set():
            user32.PostMessageW(hwnd, WM_CLOSE, 0, 0)

        try:
            message = wintypes.MSG()
            while True:
                result = user32.GetMessageW(ctypes.byref(message), None, 0, 0)
                if result <= 0:
                    break
                user32.TranslateMessage(ctypes.byref(message))
                user32.DispatchMessageW(ctypes.byref(message))
        finally:
            try:
                wtsapi32.WTSUnRegisterSessionNotification(hwnd)
            except Exception:
                pass
            try:
                user32.DestroyWindow(hwnd)
            except Exception:
                pass
            try:
                user32.UnregisterClassW(CLASS_NAME, hinstance)
            except Exception:
                pass
            self._hwnd = None
            self.available = False
