"""Tkinter desktop interface for the Office Time Tracker."""
from __future__ import annotations

import json
import logging
import queue
import socket
import threading
import tkinter as tk
from datetime import date, datetime
from pathlib import Path
from tkinter import messagebox, ttk

import autostart
import alerts
from api_client import ApiClient, ApiError
from config import (
    APP_NAME,
    APP_VERSION,
    DEFAULT_API_URL,
    ROOT_DIR,
    apply_schedule_payload,
    break_summary,
    dhaka_now,
    format_clock,
    format_duration,
    format_local,
    load_saved_schedule,
    parse_iso,
    schedule_status,
    schedule_windows_label,
    schedule_windows_multiline,
)
from database import Database
from engine import TrackingEngine
from session_events import SessionEventListener
from settings_watcher import SettingsWatcher
from sync_service import SyncService

import config

log = logging.getLogger(__name__)

BG = "#f3f6f4"
SURFACE = "#ffffff"
SOFT = "#f8faf9"
BORDER = "#dfe7e2"
TEXT = "#16231d"
MUTED = "#68776f"
GREEN = "#0f7a53"
GREEN_DARK = "#0a5138"
GREEN_SOFT = "#e5f5ed"
ORANGE = "#c77715"
ORANGE_SOFT = "#fff3d8"
PURPLE = "#7553a6"
PURPLE_SOFT = "#f0eafa"
BLUE = "#2f6fb0"
BLUE_SOFT = "#e7f0fb"
RED = "#c2413b"
RED_SOFT = "#fdeceb"
DARK = "#10271f"
DARK_SOFT = "#17372b"
SIDEBAR_TEXT = "#c4d8cf"

FONT = "Segoe UI"
MONO = "Cascadia Code"


class TrackerApp:
    def __init__(self, root: tk.Tk):
        self.root = root
        self.root.title(f"{APP_NAME} · Dhaka")
        screen_w = self.root.winfo_screenwidth()
        screen_h = self.root.winfo_screenheight()
        width = min(1160, max(940, screen_w - 80))
        height = min(780, max(660, screen_h - 100))
        self.root.geometry(f"{width}x{height}")
        self.root.minsize(min(940, width), min(640, height))
        self.root.configure(bg=BG)

        self.db = Database()
        # The endpoint is a deployment setting, not a user session setting.
        # Always honor config.py / OTT_API_URL, even when this database has a
        # URL saved by an earlier login (for example, the production server).
        self.api_url = DEFAULT_API_URL
        self.db.set_setting("api_url", self.api_url)
        load_saved_schedule(self.db)
        self.engine = TrackingEngine(self.db)
        self.engine.start_listeners()
        self._lock_stopped_tracking = False
        self.session_events = SessionEventListener(
            on_lock=self._on_workstation_lock,
            on_unlock=self._on_workstation_unlock,
        )
        self.session_events.start()
        self.sync = SyncService(
            self.db,
            on_schedule_change=self._on_settings_changed,
            on_auth_error=self._on_auth_error,
        )
        self.sync.start()
        self.settings = SettingsWatcher(
            self.db,
            on_change=self._on_settings_changed,
            on_auth_error=self._on_auth_error,
        )

        self.token = self.db.get_setting("api_token")
        cached_user = self.db.get_setting("user_json")
        try:
            self.user = json.loads(cached_user) if cached_user else None
        except json.JSONDecodeError:
            self.user = None

        cached_door = self.db.get_setting("door_opening_json")
        try:
            self.door_opening = json.loads(cached_door) if cached_door else None
        except json.JSONDecodeError:
            self.door_opening = None
        # A cached claim from a previous day must not block today's button.
        if self.door_opening and self.door_opening.get("date") != dhaka_now().date().isoformat():
            self.door_opening = None

        self.view = "login"
        self._tick_job: str | None = None
        self._last_activity_refresh = 0.0
        self._last_log_text = ""
        self._login_busy = False
        self._session_display_uuid: str | None = None
        self._pending_settings: queue.Queue = queue.Queue()
        self.settings_applied_at: datetime | None = None
        self._door_busy = False
        self._last_door_refresh = 0.0

        self.root.protocol("WM_DELETE_WINDOW", self.on_close)
        self._build_login()
        self.root.after(350, self._try_auto_login)

    # ------------------------------------------------------------------ helpers
    def _clear(self) -> None:
        for child in self.root.winfo_children():
            child.destroy()

    def _button(self, parent, text, command, bg=GREEN, fg="#ffffff", **kwargs):
        button = tk.Button(
            parent,
            text=text,
            command=command,
            bg=bg,
            fg=fg,
            activebackground=kwargs.pop("activebackground", bg),
            activeforeground=fg,
            relief="flat",
            bd=0,
            cursor="hand2",
            font=(FONT, 10, "bold"),
            padx=14,
            pady=9,
            highlightthickness=0,
        )
        for key, value in kwargs.items():
            button.configure(**{key: value})
        return button

    def _card(self, parent, **kwargs):
        frame = tk.Frame(
            parent,
            bg=kwargs.pop("bg", SURFACE),
            highlightbackground=BORDER,
            highlightthickness=1,
            bd=0,
            **kwargs,
        )
        return frame

    # ------------------------------------------------------------------ login
    def _build_login(self, message: str | None = None) -> None:
        self.view = "login"
        self._clear()
        self.root.configure(bg=DARK)

        wrap = tk.Frame(self.root, bg=DARK)
        wrap.place(relx=0.5, rely=0.5, anchor="center", relwidth=1, relheight=1)
        wrap.grid_columnconfigure(0, weight=55, uniform="login")
        wrap.grid_columnconfigure(1, weight=45, uniform="login")
        wrap.grid_rowconfigure(0, weight=1)

        story = tk.Frame(wrap, bg=DARK)
        story.grid(row=0, column=0, sticky="nsew", padx=(24, 14), pady=22)

        brand = tk.Frame(story, bg=DARK)
        brand.pack(anchor="w")
        tk.Label(brand, text="OT", bg=GREEN, fg="#ffffff", font=(FONT, 15, "bold"), width=3, height=1).pack(side="left", padx=(0, 10))
        brand_text = tk.Frame(brand, bg=DARK)
        brand_text.pack(side="left")
        tk.Label(brand_text, text=APP_NAME, bg=DARK, fg="#ffffff", font=(FONT, 12, "bold")).pack(anchor="w")
        tk.Label(brand_text, text="DHAKA · BANGLADESH", bg=DARK, fg="#86a899", font=(FONT, 7, "bold")).pack(anchor="w")

        tk.Label(
            story,
            text="Every working\nminute, accounted for.",
            bg=DARK,
            fg="#eaf7f1",
            font=(FONT, 30, "bold"),
            justify="left",
            anchor="w",
        ).pack(anchor="w", pady=(38, 12))
        tk.Label(
            story,
            text="A complete office time tracker for your PC. It opens with the computer, enforces office hours, counts activity, captures random screenshots and reports prayer breaks.",
            bg=DARK,
            fg="#9dc2b2",
            font=(FONT, 9),
            justify="left",
            wraplength=390,
            anchor="w",
        ).pack(anchor="w")

        features = [
            f"{schedule_windows_label()} office windows",
            "Keyboard and mouse activity, counted privately",
            "Away mode for work away from this PC",
            self._inactivity_rule_text(),
            f"Random screenshots every {config.SCREENSHOT_INTERVAL_SECONDS // 60} minutes",
            f"{break_summary()} break allowances",
            "Automatic API sync with the Laravel admin panel",
        ]
        for feature in features:
            row = tk.Frame(story, bg=DARK)
            row.pack(anchor="w", pady=2)
            tk.Label(row, text="●", bg=DARK, fg="#4bd39e", font=(FONT, 6)).pack(side="left", padx=(0, 8))
            tk.Label(row, text=feature, bg=DARK, fg="#c7ded4", font=(FONT, 8)).pack(side="left")

        tk.Label(story, text="All timestamps use Asia/Dhaka (UTC+6).", bg=DARK, fg="#719687", font=(FONT, 7)).pack(anchor="w", side="bottom")

        panel_wrap = tk.Frame(wrap, bg=DARK)
        panel_wrap.grid(row=0, column=1, sticky="nsew", padx=(8, 24), pady=22)
        panel = tk.Frame(panel_wrap, bg=SURFACE, padx=28, pady=24)
        panel.pack(fill="both", expand=True)

        tk.Label(panel, text="Welcome back", bg=SURFACE, fg=TEXT, font=(FONT, 21, "bold"), anchor="w").pack(fill="x")
        tk.Label(panel, text="Sign in to start your office tracker.", bg=SURFACE, fg=MUTED, font=(FONT, 9), anchor="w").pack(fill="x", pady=(3, 16))

        if message:
            box = tk.Label(
                panel,
                text=message,
                bg=ORANGE_SOFT,
                fg="#76520f",
                font=(FONT, 9),
                justify="left",
                wraplength=340,
                padx=12,
                pady=9,
                anchor="w",
            )
            box.pack(fill="x", pady=(0, 16))

        self.login_error = tk.Label(panel, text="", bg=RED_SOFT, fg=RED, font=(FONT, 9), justify="left", wraplength=340, padx=10, pady=7, anchor="w")
        self.login_error.pack_forget()

        tk.Label(panel, text="EMAIL ADDRESS", bg=SURFACE, fg=MUTED, font=(FONT, 8, "bold"), anchor="w").pack(fill="x", pady=(0, 5))
        self.login_email = tk.Entry(panel, bg="#ffffff", fg=TEXT, insertbackground=TEXT, relief="solid", bd=1, font=(FONT, 10), highlightthickness=0)
        self.login_email.pack(fill="x", ipady=8, pady=(0, 14))
        self.login_email.insert(0, self.db.get_setting("last_email", "") or "")

        tk.Label(panel, text="PASSWORD", bg=SURFACE, fg=MUTED, font=(FONT, 8, "bold"), anchor="w").pack(fill="x", pady=(0, 5))
        self.login_password = tk.Entry(panel, show="•", bg="#ffffff", fg=TEXT, insertbackground=TEXT, relief="solid", bd=1, font=(FONT, 10), highlightthickness=0)
        self.login_password.pack(fill="x", ipady=8, pady=(0, 18))

        self.login_button = self._button(panel, "Sign in & open tracker", self._do_login, bg=GREEN, pady=11)
        self.login_button.pack(fill="x")

        tk.Label(
            panel,
            text=f"Desktop app v{APP_VERSION} · API {self.api_url}",
            bg=SURFACE,
            fg="#9aa9a1",
            font=(FONT, 7),
            anchor="w",
        ).pack(fill="x", pady=(16, 0))

        self.login_password.bind("<Return>", lambda _e: self._do_login())
        self.login_email.focus_set()
        self.root.after(50, self._focus_login_password)

    def _focus_login_password(self) -> None:
        try:
            self.login_password.focus_set()
        except tk.TclError:
            pass

    def _set_login_busy(self, busy: bool, text: str = "Signing in…") -> None:
        self._login_busy = busy
        try:
            self.login_button.configure(state="disabled" if busy else "normal", text=text)
        except tk.TclError:
            pass

    def _show_login_error(self, message: str) -> None:
        try:
            self.login_error.configure(text=message)
            self.login_error.pack(fill="x", pady=(0, 14), before=self.login_email)
        except tk.TclError:
            pass

    def _do_login(self) -> None:
        if self._login_busy:
            return
        email = self.login_email.get().strip()
        password = self.login_password.get()
        api_url = (self.api_url or DEFAULT_API_URL).strip() or DEFAULT_API_URL
        if not email or not password:
            self._show_login_error("Email and password are required.")
            return
        try:
            api_url = ApiClient.normalise_url(api_url)
        except ApiError as exc:
            self._show_login_error(str(exc))
            return

        self._set_login_busy(True)
        self._show_login_error("")

        def worker() -> None:
            try:
                client = ApiClient(api_url)
                data = client.login(email, password, socket.gethostname())
                apply_schedule_payload(data.get("schedule"), self.db)
                self.db.set_setting("api_url", api_url)
                self.db.set_setting("api_token", data["token"])
                self.db.set_setting("user_json", json.dumps(data["user"]))
                self.db.set_setting("door_opening_json", json.dumps(data.get("door_opening")))
                self.db.set_setting("last_email", email)
                self.root.after(
                    0,
                    lambda: self._login_success(api_url, data["token"], data["user"], data.get("door_opening")),
                )
            except ApiError as exc:
                # Exception variables are cleared when the except block exits.
                # Capture the message before scheduling work on Tk's thread.
                message = str(exc)
                self.root.after(0, lambda msg=message: self._login_failed(msg))
            except Exception as exc:  # pragma: no cover
                log.exception("Login failed")
                message = f"Unexpected error: {exc}"
                self.root.after(0, lambda msg=message: self._login_failed(msg))

        threading.Thread(target=worker, daemon=True).start()

    def _login_failed(self, message: str) -> None:
        self._set_login_busy(False)
        self._show_login_error(message)

    def _login_success(self, api_url: str, token: str, user: dict, door_opening: dict | None = None) -> None:
        self._set_login_busy(False)
        self.api_url = api_url
        self.token = token
        self.user = user
        self.door_opening = door_opening
        self.sync.trigger()
        self.settings.reset()
        self._build_main()
        self.settings.start()
        self.settings.trigger()

    def _try_auto_login(self) -> None:
        if not self.token or not self.user:
            return
        cached_user = self.user
        api_url = self.api_url
        token = self.token

        def worker() -> None:
            try:
                client = ApiClient(api_url, token)
                data = client.me()
                apply_schedule_payload(data.get("schedule"), self.db)
                self.db.set_setting("user_json", json.dumps(data["user"]))
                if "door_opening" in data:
                    self.db.set_setting("door_opening_json", json.dumps(data.get("door_opening")))
                    self.door_opening = data.get("door_opening")
                self.root.after(0, lambda: self._auto_login_done(api_url, data["user"], None))
            except ApiError as exc:
                if exc.is_auth_error:
                    self.db.set_setting("api_token", None)
                    message = "Your saved session expired. Please sign in again."
                    if exc.payload.get("code") == "device_replaced":
                        message = (
                            "This account is now active on another device. "
                            "Tracking is disabled on this PC. Sign in again here to take over."
                        )
                    self.root.after(0, lambda msg=message: self._auto_login_done(api_url, None, msg))
                else:
                    self.root.after(0, lambda: self._auto_login_done(api_url, cached_user, None, offline=True))
            except Exception:
                self.root.after(0, lambda: self._auto_login_done(api_url, cached_user, None, offline=True))

        threading.Thread(target=worker, daemon=True).start()

    def _auto_login_done(self, api_url: str, user: dict | None, message: str | None, offline: bool = False) -> None:
        if user:
            self.api_url = api_url
            self.user = user
            self._build_main()
            self.settings.start()
            self.settings.trigger()
            if offline:
                self._append_log("Starting offline. Data will sync when the office server is reachable.")
        else:
            self.token = None
            self._build_login(message)

    # ------------------------------------------------------------------ main view
    def _build_main(self) -> None:
        self.view = "main"
        self._clear()
        self.root.configure(bg=BG)

        top = tk.Frame(self.root, bg=DARK, height=58)
        top.pack(fill="x")
        top.pack_propagate(False)

        brand = tk.Frame(top, bg=DARK)
        brand.pack(side="left", padx=(16, 0))
        tk.Label(brand, text="OT", bg=GREEN, fg="#ffffff", font=(FONT, 13, "bold"), width=2, height=1).pack(side="left", padx=(0, 9))
        brand_text = tk.Frame(brand, bg=DARK)
        brand_text.pack(side="left")
        tk.Label(brand_text, text=APP_NAME, bg=DARK, fg="#ffffff", font=(FONT, 12, "bold")).pack(anchor="w")
        tk.Label(brand_text, text="ASIA/DHAKA · OFFICE TRACKER", bg=DARK, fg="#86a899", font=(FONT, 7, "bold")).pack(anchor="w")

        right = tk.Frame(top, bg=DARK)
        right.pack(side="right", padx=(0, 16))
        self._button(
            right,
            "Sign out",
            self._logout,
            bg=DARK_SOFT,
            fg="#dfece6",
            font=(FONT, 8, "bold"),
            padx=9,
            pady=6,
            activebackground="#1f4637",
        ).pack(side="right")

        user_box = tk.Frame(right, bg=DARK)
        user_box.pack(side="right", padx=(0, 12))
        name = (self.user or {}).get("name", "Staff")
        self.top_user = tk.Label(user_box, text=name, bg=DARK, fg="#dfece6", font=(FONT, 8, "bold"))
        self.top_user.pack(anchor="e")
        tk.Label(user_box, text="STAFF", bg=DARK, fg="#86a899", font=(FONT, 6, "bold")).pack(anchor="e")

        self.top_clock = tk.Label(right, text="", bg=DARK, fg="#ffffff", font=(MONO, 11, "bold"))
        self.top_clock.pack(side="right", padx=(0, 14))

        # Compact sync chip lives in the top bar: status dot, short label, and
        # the manual "Sync now" action all in one place.
        sync_chip = tk.Frame(right, bg=DARK)
        sync_chip.pack(side="right", padx=(0, 14))
        self.sync_dot = tk.Label(sync_chip, text="●", bg=DARK, fg=ORANGE, font=(FONT, 10, "bold"))
        self.sync_dot.pack(side="left")
        self.sync_label = tk.Label(
            sync_chip,
            text="Connecting…",
            bg=DARK,
            fg="#cfe5da",
            font=(FONT, 8, "bold"),
            width=18,
            anchor="e",
        )
        self.sync_label.pack(side="left", padx=(4, 6))
        self._button(
            sync_chip,
            "Sync now",
            self._sync_now,
            bg=DARK_SOFT,
            fg="#dfece6",
            font=(FONT, 8, "bold"),
            padx=8,
            pady=4,
            activebackground="#1f4637",
        ).pack(side="left")

        content = tk.Frame(self.root, bg=BG)
        content.pack(fill="both", expand=True, padx=16, pady=10)

        schedule = tk.Frame(content, bg=SURFACE, highlightbackground=BORDER, highlightthickness=1)
        schedule.pack(fill="x", pady=(0, 10))
        self.schedule_badge = tk.Label(schedule, text="", bg=GREEN_SOFT, fg=GREEN_DARK, font=(FONT, 7, "bold"), padx=8, pady=4)
        self.schedule_badge.pack(side="left", padx=12, pady=7)
        self.schedule_text = tk.Label(schedule, text="", bg=SURFACE, fg=MUTED, font=(FONT, 8))
        self.schedule_text.pack(side="left", padx=(0, 10))
        self.schedule_right = tk.Label(schedule, text="", bg=SURFACE, fg=MUTED, font=(FONT, 8, "bold"))
        self.schedule_right.pack(side="right", padx=12)

        body = tk.Frame(content, bg=BG)
        body.pack(fill="x")
        body.grid_columnconfigure(0, weight=58, uniform="body")
        body.grid_columnconfigure(1, weight=42, uniform="body")
        body.grid_rowconfigure(0, weight=1)

        left = tk.Frame(body, bg=BG)
        left.grid(row=0, column=0, sticky="nsew", padx=(0, 10))
        right_col = tk.Frame(body, bg=BG)
        right_col.grid(row=0, column=1, sticky="nsew", padx=(10, 0))

        # Session card
        session = self._card(left)
        session.pack(fill="x")
        head = tk.Frame(session, bg=SURFACE)
        head.pack(fill="x", padx=18, pady=(12, 0))
        self.session_heading = tk.Label(head, text="WINDOW SESSION", bg=SURFACE, fg=MUTED, font=(FONT, 7, "bold"))
        self.session_heading.pack(side="left")
        self.status_pill = tk.Label(head, text="NOT TRACKING", bg="#eef2ef", fg=MUTED, font=(FONT, 7, "bold"), padx=8, pady=3)
        self.status_pill.pack(side="right")
        self.session_status = tk.Label(session, text="Ready to start", bg=SURFACE, fg=TEXT, font=(FONT, 13, "bold"), anchor="w")
        self.session_status.pack(fill="x", padx=18, pady=(6, 0))
        self.timer_label = tk.Label(session, text="00:00:00", bg=SURFACE, fg=TEXT, font=(MONO, 34, "bold"), anchor="w")
        self.timer_label.pack(fill="x", padx=18, pady=(0, 1))
        self.session_sub = tk.Label(session, text="Active 00:00:00   ·   Idle 00:00:00   ·   Break 00:00:00", bg=SURFACE, fg=MUTED, font=(FONT, 8), anchor="w")
        self.session_sub.pack(fill="x", padx=18)
        self.idle_hint = tk.Label(session, text="", bg=SURFACE, fg=MUTED, font=(FONT, 8), anchor="w", justify="left", wraplength=460)
        self.idle_hint.pack(fill="x", padx=18, pady=(5, 0))

        controls = tk.Frame(session, bg=SURFACE)
        controls.pack(fill="x", padx=18, pady=(10, 12))

        # One toggle button: Start when idle, Stop while tracking/on break.
        control_row = tk.Frame(controls, bg=SURFACE)
        control_row.pack(fill="x")
        self.session_button = self._button(
            control_row,
            "▶  Start tracking",
            self._toggle_session,
            bg=GREEN,
            font=(FONT, 10, "bold"),
            padx=14,
            pady=8,
            disabledforeground="#cfe5da",
        )
        self.session_button.pack(side="left", padx=(0, 6))
        self.away_button = self._button(
            control_row,
            "◉  Away mode",
            self._toggle_away,
            bg=PURPLE_SOFT,
            fg=PURPLE,
            font=(FONT, 8, "bold"),
            padx=9,
            pady=8,
        )
        self.away_button.pack(side="left", padx=(0, 6))
        self.end_break_button = self._button(
            control_row,
            "End break",
            self._end_break,
            bg=ORANGE_SOFT,
            fg=ORANGE,
            font=(FONT, 8, "bold"),
            padx=9,
            pady=8,
        )
        self.end_break_button.pack(side="left")

        # Break + door bonus buttons share one compact five-column row.
        quick_row = tk.Frame(controls, bg=SURFACE)
        quick_row.pack(fill="x", pady=(8, 0))
        break_count = len(config.BREAK_TYPES)
        quick_columns = break_count + 1
        for column in range(quick_columns):
            quick_row.grid_columnconfigure(column, weight=1, uniform="quick")
        self.break_buttons: dict[str, tk.Button] = {}
        for index, (break_type, rule) in enumerate(config.BREAK_TYPES.items()):
            button = self._button(
                quick_row,
                self._short_break_label(break_type, rule),
                lambda selected=break_type: self._start_break(selected),
                bg=SOFT,
                fg=TEXT,
                font=(FONT, 8, "bold"),
                padx=4,
                pady=6,
                highlightbackground=BORDER,
                highlightthickness=1,
                activebackground=SOFT,
            )
            button.grid(
                row=0,
                column=index,
                sticky="ew",
                padx=(0, 5) if index < quick_columns - 1 else (0, 0),
            )
            self.break_buttons[break_type] = button

        self.door_button = self._button(
            quick_row,
            "Door bonus +5m",
            self._claim_door,
            bg=GREEN_SOFT,
            fg=GREEN_DARK,
            font=(FONT, 8, "bold"),
            padx=4,
            pady=6,
            activebackground=GREEN_SOFT,
        )
        self.door_button.grid(row=0, column=break_count, sticky="ew")
        self.door_status = tk.Label(
            controls,
            text="",
            bg=SURFACE,
            fg=MUTED,
            font=(FONT, 7),
            anchor="w",
            justify="left",
            wraplength=460,
        )
        self.door_status.pack(fill="x", pady=(4, 0))
        session.bind("<Configure>", self._on_session_resize)

        # Metrics: compact 4 x 2 grid.
        metrics_head = tk.Frame(right_col, bg=BG)
        metrics_head.pack(fill="x", pady=(0, 6))
        tk.Label(metrics_head, text="LIVE METRICS", bg=BG, fg=MUTED, font=(FONT, 7, "bold")).pack(side="left")

        metrics = tk.Frame(right_col, bg=BG)
        metrics.pack(fill="x")
        for col in range(4):
            metrics.grid_columnconfigure(col, weight=1, uniform="metrics")

        self.metric_vars: dict[str, tk.StringVar] = {}
        self.metric_notes: dict[str, tk.Label] = {}
        metric_specs = [
            ("active", "ACTIVE", GREEN, GREEN_SOFT),
            ("idle", "IDLE", ORANGE, ORANGE_SOFT),
            ("away", "AWAY", PURPLE, PURPLE_SOFT),
            ("namaz", "BREAK", PURPLE, PURPLE_SOFT),
            ("screens", "SHOTS", BLUE, BLUE_SOFT),
            ("keys", "KEYS", GREEN, GREEN_SOFT),
            ("clicks", "CLICKS", BLUE, BLUE_SOFT),
            ("today", "TODAY", GREEN_DARK, GREEN_SOFT),
        ]
        for index, (key, title, color, soft) in enumerate(metric_specs):
            row, column = divmod(index, 4)
            card = tk.Frame(metrics, bg=SURFACE, highlightbackground=BORDER, highlightthickness=1)
            card.grid(
                row=row,
                column=column,
                sticky="nsew",
                padx=(0, 6) if column < 3 else (0, 0),
                pady=(0, 6) if row == 0 else (0, 0),
            )
            tk.Label(card, text=title, bg=SURFACE, fg=MUTED, font=(FONT, 6, "bold")).pack(anchor="w", padx=8, pady=(7, 0))
            var = tk.StringVar(value="0")
            tk.Label(card, textvariable=var, bg=SURFACE, fg=color, font=(MONO, 11, "bold")).pack(anchor="w", padx=8)
            note = tk.Label(card, text=self._metric_note_text(key), bg=SURFACE, fg=MUTED, font=(FONT, 6))
            note.pack(anchor="w", padx=8, pady=(0, 7))
            self.metric_vars[key] = var
            self.metric_notes[key] = note

        # Today's totals sit under the live metrics in a compact card.
        today_card = tk.Frame(right_col, bg=SURFACE, highlightbackground=BORDER, highlightthickness=1)
        today_card.pack(fill="both", expand=True, pady=(2, 0))
        tk.Label(today_card, text="TODAY SO FAR", bg=SURFACE, fg=MUTED, font=(FONT, 6, "bold")).pack(anchor="w", padx=10, pady=(7, 2))
        self.today_label = tk.Label(
            today_card,
            text="Active 0m · Idle 0m · Away 0m · Namaz 0m · Toilet 0m",
            bg=SURFACE,
            fg=TEXT,
            font=(FONT, 8, "bold"),
            anchor="w",
            justify="left",
            wraplength=320,
        )
        self.today_label.pack(fill="x", padx=10, pady=(0, 8))
        today_card.bind("<Configure>", self._on_today_resize)

        # Bottom area
        bottom = tk.Frame(content, bg=BG)
        bottom.pack(fill="both", expand=True, pady=(10, 0))
        bottom.grid_columnconfigure(0, weight=62, uniform="bottom")
        bottom.grid_columnconfigure(1, weight=38, uniform="bottom")
        bottom.grid_rowconfigure(0, weight=1)

        activity_card = self._card(bottom)
        activity_card.grid(row=0, column=0, sticky="nsew", padx=(0, 10))
        act_head = tk.Frame(activity_card, bg=SURFACE)
        act_head.pack(fill="x", padx=12, pady=(8, 4))
        tk.Label(act_head, text="MINUTE ACTIVITY", bg=SURFACE, fg=MUTED, font=(FONT, 7, "bold")).pack(side="left")
        self.activity_meta = tk.Label(act_head, text="", bg=SURFACE, fg=MUTED, font=(FONT, 7))
        self.activity_meta.pack(side="right")

        tree_wrap = tk.Frame(activity_card, bg=SURFACE)
        tree_wrap.pack(fill="both", expand=True, padx=8, pady=(0, 6))
        style = ttk.Style(self.root)
        style.theme_use("clam")
        style.configure("Activity.Treeview", background=SURFACE, fieldbackground=SURFACE, foreground=TEXT, rowheight=21, font=(FONT, 8), borderwidth=0)
        style.configure("Activity.Treeview.Heading", background=SOFT, foreground=MUTED, font=(FONT, 7, "bold"), borderwidth=0, relief="flat")
        style.map("Activity.Treeview", background=[("selected", GREEN_SOFT)], foreground=[("selected", TEXT)])
        self.activity_tree = ttk.Treeview(
            tree_wrap,
            columns=("time", "keys", "clicks", "active", "idle", "away", "kind"),
            show="headings",
            style="Activity.Treeview",
            height=4,
        )
        for column, label, width in (
            ("time", "MINUTE", 80),
            ("keys", "KEYS", 50),
            ("clicks", "CLICKS", 50),
            ("active", "ACTIVE", 55),
            ("idle", "IDLE", 55),
            ("away", "AWAY", 55),
            ("kind", "TYPE", 55),
        ):
            self.activity_tree.heading(column, text=label)
            self.activity_tree.column(column, width=width, anchor="w", stretch=True)
        self.activity_tree.pack(fill="both", expand=True)
        self.activity_tree.tag_configure("idle", foreground=ORANGE)
        self.activity_tree.tag_configure("away", foreground=PURPLE)
        self.activity_tree.tag_configure("active", foreground=TEXT)

        side = tk.Frame(bottom, bg=BG)
        side.grid(row=0, column=1, sticky="nsew", padx=(10, 0))

        info_card = self._card(side)
        info_card.pack(fill="x")
        rules_head = tk.Frame(info_card, bg=SURFACE)
        rules_head.pack(fill="x", padx=12, pady=(8, 3))
        tk.Label(rules_head, text="OFFICE RULES", bg=SURFACE, fg=MUTED, font=(FONT, 7, "bold")).pack(side="left")
        self.settings_meta = tk.Label(rules_head, text="", bg=SURFACE, fg=MUTED, font=(FONT, 6))
        self.settings_meta.pack(side="right")
        self.rules_box = tk.Frame(info_card, bg=SURFACE)
        self.rules_box.pack(fill="x", padx=12, pady=0)
        self._render_rules()
        self.rules_box.bind("<Configure>", self._on_rules_resize)

        self.autostart_button = self._button(
            info_card,
            "",
            self._toggle_autostart,
            bg=SOFT,
            fg=TEXT,
            font=(FONT, 7, "bold"),
            padx=8,
            pady=4,
            activebackground=SOFT,
        )
        self.autostart_button.pack(anchor="w", padx=12, pady=(6, 8))

        log_card = self._card(side)
        log_card.pack(fill="both", expand=True, pady=(8, 0))
        tk.Label(log_card, text="ACTIVITY LOG", bg=SURFACE, fg=MUTED, font=(FONT, 7, "bold"), anchor="w").pack(fill="x", padx=12, pady=(6, 2))
        self.log_text = tk.Text(log_card, bg=SURFACE, fg=MUTED, font=(FONT, 6), relief="flat", bd=0, height=3, wrap="word", state="disabled")
        self.log_text.pack(fill="both", expand=True, padx=10, pady=(0, 6))

        self._refresh_autostart_button()
        self._append_log("Tracker ready. Office hours and idle rules are enforced.")
        self._render_door_status()
        if self.engine.resume_if_possible():
            self.sync.trigger()
        self._tick_loop()

    # ------------------------------------------------------------------ schedule
    def _on_session_resize(self, event) -> None:
        width = max(160, event.width - 40)
        try:
            self.idle_hint.configure(wraplength=width)
            self.door_status.configure(wraplength=width)
        except tk.TclError:
            pass

    def _on_rules_resize(self, event) -> None:
        width = max(120, event.width - 4)
        try:
            for label in self.rules_box.winfo_children():
                label.configure(wraplength=width)
        except tk.TclError:
            pass

    def _on_today_resize(self, event) -> None:
        try:
            self.today_label.configure(wraplength=max(120, event.width - 24))
        except tk.TclError:
            pass

    def _inactivity_rule_text(self) -> str:
        idle_minutes = config.IDLE_THRESHOLD_SECONDS // 60
        stop_minutes = config.STOP_AFTER_SECONDS // 60

        if idle_minutes > 0 and stop_minutes > 0:
            if idle_minutes < stop_minutes:
                return (
                    f"Idle after {idle_minutes} min, tracking stops after "
                    f"{stop_minutes} min without input"
                )
            return f"Tracking stops after {stop_minutes} min without input (no idle time)"
        if idle_minutes > 0:
            return f"Idle time starts after {idle_minutes} minutes without input"
        if stop_minutes > 0:
            return f"Tracking stops after {stop_minutes} minutes without input"
        return "Idle tracking and automatic stop are disabled"

    def _short_break_name(self, break_type: str, rule: dict) -> str:
        label = str(rule.get("label") or break_type.title())
        return label.split(" ", 1)[0]

    def _short_break_label(self, break_type: str, rule: dict) -> str:
        return f"{self._short_break_name(break_type, rule)} {int(rule.get('minutes', 0))}m"

    def _rule_texts(self) -> list[str]:
        texts = [
            f"Window {index + 1} · {start.strftime('%I:%M %p').lstrip('0')} – {end.strftime('%I:%M %p').lstrip('0')}"
            for index, (start, end) in enumerate(config.WORK_WINDOWS)
        ]
        idle_minutes = config.IDLE_THRESHOLD_SECONDS // 60
        stop_minutes = config.STOP_AFTER_SECONDS // 60
        if idle_minutes > 0 and stop_minutes > 0:
            inactivity = f"Idle {idle_minutes}m · stop {stop_minutes}m no input"
        elif idle_minutes > 0:
            inactivity = f"Idle after {idle_minutes}m no input"
        elif stop_minutes > 0:
            inactivity = f"Auto-stop after {stop_minutes}m no input"
        else:
            inactivity = "Idle tracking & auto-stop off"
        texts.append(f"Inactivity · {inactivity}")
        texts.append("Away · screenshots & idle stop paused")
        texts.append(f"Screenshots · random every {config.SCREENSHOT_INTERVAL_SECONDS // 60}m")
        enabled_breaks = " · ".join(
            f"{self._short_break_name(key, rule)} {int(rule.get('minutes', 0))}m"
            for key, rule in config.BREAK_TYPES.items()
            if int(rule.get("minutes", 0)) > 0
        )
        texts.append(f"Breaks · {enabled_breaks or 'none enabled'}")
        if enabled_breaks:
            texts.append("Break over allowance stops tracking")
        return texts

    def _render_rules(self) -> None:
        box = getattr(self, "rules_box", None)
        if box is None:
            return
        for child in box.winfo_children():
            child.destroy()
        for text in self._rule_texts():
            tk.Label(
                box,
                text="•  " + text,
                bg=SURFACE,
                fg=MUTED,
                font=(FONT, 7),
                anchor="w",
                justify="left",
                wraplength=300,
            ).pack(fill="x", pady=0)

    def _metric_note_text(self, key: str) -> str:
        if config.IDLE_THRESHOLD_SECONDS > 0:
            idle_note = f"After {config.IDLE_THRESHOLD_SECONDS // 60}m idle"
        else:
            idle_note = "Idle tracking off"
        return {
            "active": "Window total",
            "idle": idle_note,
            "away": "Window total",
            "namaz": "Break total",
            "screens": f"Every {config.SCREENSHOT_INTERVAL_SECONDS // 60} min",
            "keys": "This session",
            "clicks": "This session",
            "today": "Active today",
        }.get(key, "")

    def _refresh_metric_notes(self) -> None:
        for key, label in getattr(self, "metric_notes", {}).items():
            try:
                label.configure(text=self._metric_note_text(key))
            except tk.TclError:
                pass

    def _refresh_break_buttons(self) -> None:
        for break_type, button in getattr(self, "break_buttons", {}).items():
            rule = config.BREAK_TYPES.get(break_type, {})
            try:
                minutes = int(rule.get("minutes", 0))
                if minutes > 0:
                    button.configure(text=self._short_break_label(break_type, rule))
                    button.grid()
                else:
                    button.grid_remove()
            except tk.TclError:
                pass

    def _on_settings_changed(self, schedule: dict | None = None) -> None:
        """Called from the settings watcher thread when the admin changed something.

        Tkinter may only be touched from the main thread, so the change is
        queued here and picked up by the UI tick loop.
        """
        self._pending_settings.put(schedule or {})

    def _drain_settings(self) -> None:
        """Apply queued setting changes. Runs on the Tk main thread."""
        latest = None
        while True:
            try:
                latest = self._pending_settings.get_nowait()
            except queue.Empty:
                break

        if latest is None:
            return

        self.settings_applied_at = dhaka_now()
        before = self._schedule_display_snapshot()
        try:
            self.engine.refresh_schedule()
            self._render_rules()
            self._refresh_metric_notes()
            self._refresh_break_buttons()
        except Exception as exc:  # pragma: no cover - defensive
            log.exception("Could not refresh the schedule labels")
            self._append_log(f"Settings warning: {exc}")
            return

        if self.view == "main" and before != self._schedule_display_snapshot():
            self._append_log("Office settings were updated by the admin and applied instantly.")

    def _schedule_display_snapshot(self) -> tuple:
        """What the screen currently shows about the office rules."""
        parts: list = []

        box = getattr(self, "rules_box", None)
        if box is not None:
            try:
                parts.append(tuple(label.cget("text") for label in box.winfo_children()))
            except tk.TclError:
                parts.append(())

        for widget in getattr(self, "break_buttons", {}).values():
            try:
                parts.append(widget.cget("text"))
            except tk.TclError:
                parts.append("")

        for label in getattr(self, "metric_notes", {}).values():
            try:
                parts.append(label.cget("text"))
            except tk.TclError:
                parts.append("")

        return tuple(parts)

    # ------------------------------------------------------------------ actions
    def _on_workstation_lock(self) -> None:
        if self.engine.stop_for_workstation_lock():
            self._lock_stopped_tracking = True

    def _on_workstation_unlock(self) -> None:
        if self._lock_stopped_tracking:
            self._lock_stopped_tracking = False
            self.engine.emit(
                "Computer unlocked. Tracking stays stopped; press Start tracking to continue this window session."
            )

    def _toggle_session(self) -> None:
        """Single Start/Stop button: stops while tracking, starts when idle."""
        state = self.engine.snapshot()["state"]
        if state in ("running", "on_break"):
            self._stop()
        else:
            self._start()

    def _start(self) -> None:
        if self.engine.start_session():
            self._clear_auto_stop_alert()
            self.sync.trigger()
            self._append_log("Session started. Screenshot timer is running.")
        else:
            status = schedule_status()
            messagebox.showinfo(
                "Tracking unavailable",
                "Time tracking can only start inside your office windows:\n\n"
                + schedule_windows_multiline()
                + " (Asia/Dhaka)\n\n"
                + status.label,
                parent=self.root,
            )

    def _stop(self) -> None:
        snap = self.engine.snapshot()
        if snap["state"] not in ("running", "on_break"):
            return
        if not messagebox.askyesno("Stop tracking?", "Stop this work session now? The time will be saved and synced.", parent=self.root):
            return
        self.engine.stop_session()
        self.sync.trigger()
        self._append_log("Session stopped and queued for sync.")

    def _start_break(self, break_type: str) -> None:
        break_config = config.BREAK_TYPES[break_type]
        if int(break_config.get("minutes", 0)) <= 0:
            return
        if not messagebox.askyesno(
            f"Start {break_config['label']}?",
            f"{break_config['label']} is {break_config['minutes']} minutes.\n\n"
            "Time tracking and screenshots will pause during the break. "
            "If you do not return and end the break before the allowance ends, "
            "time tracking stops automatically.",
            parent=self.root,
        ):
            return
        if self.engine.start_break(break_type):
            self.sync.trigger()

    def _end_break(self) -> None:
        self.engine.end_break()
        self.sync.trigger()

    def _toggle_away(self) -> None:
        snap = self.engine.snapshot()
        if snap["state"] != "running":
            return
        turning_on = not snap["away"]
        if turning_on:
            confirmed = messagebox.askyesno(
                "Work away from this PC?",
                "Time will keep counting without keyboard or mouse input, and screenshots "
                "and idle auto-stop will be paused.\n\n"
                "Use this when you are working in the office with another device or without "
                "this computer. Office hours still apply. Turn it off as soon as you return.",
                parent=self.root,
            )
            if not confirmed:
                return
        if self.engine.set_away(turning_on):
            self.sync.trigger()
            self._append_log(
                "Away mode on. Away time is shown separately in daily and monthly reports."
                if turning_on
                else "Away mode off. Active and idle tracking resumed."
            )

    def _sync_now(self) -> None:
        self.sync.trigger()
        self._append_log("Manual sync requested.")

    # ------------------------------------------------------------------ door bonus
    def _claim_door(self) -> None:
        if self._door_busy or not self.token:
            return
        opening = self.door_opening or {}
        if opening.get("is_mine"):
            return
        if not messagebox.askyesno(
            "Claim the door-open bonus?",
            "Only the first staff member to claim each day receives the 5-minute bonus. "
            "The admin will then accept or reject it.\n\nClaim it now?",
            parent=self.root,
        ):
            return

        self._door_busy = True
        self._render_door_status()
        api_url, token = self.api_url, self.token

        def worker() -> None:
            try:
                data = ApiClient(api_url, token).claim_door_opening()
                self.root.after(0, lambda: self._door_claim_done(data, None))
            except ApiError as exc:
                self.root.after(0, lambda error=exc: self._door_claim_done(error.payload or {}, error))
            except Exception as exc:  # pragma: no cover
                log.exception("Door-open claim failed")
                self.root.after(
                    0,
                    lambda error=exc: self._door_claim_done({}, ApiError(f"Unexpected error: {error}")),
                )

        threading.Thread(target=worker, daemon=True).start()

    def _door_claim_done(self, data: dict, error: ApiError | None) -> None:
        self._door_busy = False
        opening = data.get("door_opening")
        if opening:
            self.door_opening = opening
            self.db.set_setting("door_opening_json", json.dumps(opening))

        if error is not None and error.status != 409:
            self._render_door_status()
            self._append_log(f"Door-open claim failed: {error}")
            messagebox.showerror("Door-open bonus", str(error), parent=self.root)
            return

        self._render_door_status()
        if error is not None:
            winner = (opening or {}).get("user", {}).get("name", "another staff member")
            self._append_log(f"Door-open bonus already claimed by {winner} today.")
            messagebox.showinfo(
                "Door-open bonus",
                f"Today's door-open bonus was already claimed by {winner}.",
                parent=self.root,
            )
        elif data.get("claimed"):
            self._append_log(
                "Door-open bonus claimed. Waiting for admin approval."
                if not data.get("already_claimed")
                else "You already claimed today's door-open bonus."
            )

    def _refresh_door_status_async(self) -> None:
        if self._door_busy or not self.token:
            return
        api_url, token = self.api_url, self.token

        def worker() -> None:
            try:
                data = ApiClient(api_url, token).door_opening_today()
            except Exception:
                return
            self.root.after(0, lambda: self._apply_door_status(data.get("door_opening")))

        threading.Thread(target=worker, daemon=True).start()

    def _apply_door_status(self, opening: dict | None) -> None:
        self.door_opening = opening
        self.db.set_setting("door_opening_json", json.dumps(opening))
        self._render_door_status()

    def _render_door_status(self) -> None:
        button = getattr(self, "door_button", None)
        status = getattr(self, "door_status", None)
        if button is None or status is None:
            return

        opening = self.door_opening or {}
        bonus_seconds = int(opening.get("bonus_seconds") or 300)
        bonus_minutes = max(1, round(bonus_seconds / 60))

        try:
            if not opening:
                button.configure(
                    text=f"Door bonus +{bonus_minutes}m",
                    state="normal" if not self._door_busy else "disabled",
                    bg=GREEN_SOFT,
                    fg=GREEN_DARK,
                    activebackground=GREEN_SOFT,
                )
                status.configure(
                    text="Door bonus not claimed today · the first staff member to claim gets it.",
                    fg=MUTED,
                )
                return

            claimed_at = parse_iso(opening.get("claimed_at"))
            claimed_text = format_local(claimed_at, "%I:%M %p") if claimed_at else "earlier today"
            name = (opening.get("user") or {}).get("name") or "another staff member"

            if opening.get("is_mine"):
                state = opening.get("status")
                if state == "accepted":
                    text = (
                        f"Admin accepted your +{bonus_minutes} min door bonus. "
                        "It is included in your monthly total."
                    )
                    button_text, fg = "Door accepted", GREEN_DARK
                elif state == "rejected":
                    text = f"Admin rejected today's +{bonus_minutes} min door bonus."
                    button_text, fg = "Door rejected", RED
                else:
                    text = (
                        f"You claimed today's +{bonus_minutes} min door bonus at {claimed_text}. "
                        "Waiting for admin approval."
                    )
                    button_text, fg = "Door pending", ORANGE
                button.configure(
                    text=button_text,
                    state="disabled",
                    bg=SOFT,
                    fg=fg,
                    activebackground=SOFT,
                )
                status.configure(text=text, fg=fg)
                return

            button.configure(
                text="Door taken",
                state="disabled",
                bg=SOFT,
                fg=MUTED,
                activebackground=SOFT,
            )
            status.configure(
                text=(
                    f"Door bonus claimed by {name} at {claimed_text} · "
                    "only the first staff member each day receives it."
                ),
                fg=MUTED,
            )
        except tk.TclError:
            pass

    def _toggle_autostart(self) -> None:
        try:
            if autostart.is_installed():
                autostart.uninstall()
                self._append_log("Auto-start on login disabled.")
            else:
                target = autostart.install(ROOT_DIR / "main.py")
                self._append_log(f"Auto-start on login enabled: {target.name}")
            self._refresh_autostart_button()
        except Exception as exc:
            messagebox.showerror("Auto-start", f"Could not update Windows auto-start:\n{exc}", parent=self.root)

    def _refresh_autostart_button(self) -> None:
        try:
            installed = autostart.is_installed()
            self.autostart_button.configure(
                text=("✓ Auto-start on login" if installed else "+ Enable auto-start on login"),
                fg=GREEN_DARK if installed else TEXT,
                bg=GREEN_SOFT if installed else SOFT,
                activebackground=GREEN_SOFT if installed else SOFT,
            )
        except tk.TclError:
            pass

    def _logout(self) -> None:
        snap = self.engine.snapshot()
        if snap["state"] in ("running", "on_break"):
            if not messagebox.askyesno("Sign out?", "Tracking is running. Signing out will stop the session. Continue?", parent=self.root):
                return
            self.engine.stop_session()
            self.sync.trigger()
        token = self.token
        api_url = self.api_url
        self.token = None
        self.user = None
        self.settings.stop()
        self.db.set_setting("api_token", None)
        self.db.set_setting("user_json", None)
        self.db.set_setting("door_opening_json", None)
        self.door_opening = None
        if token:
            def worker() -> None:
                try:
                    ApiClient(api_url, token).logout()
                except Exception:
                    pass
            threading.Thread(target=worker, daemon=True).start()
        self._clear_auto_stop_alert()
        if self._tick_job:
            try:
                self.root.after_cancel(self._tick_job)
            except tk.TclError:
                pass
            self._tick_job = None
        self._build_login("Signed out. Sign in to resume tracking.")

    def _on_auth_error(self, token: str, message: str) -> None:
        """Called from sync/settings worker threads when the token is revoked.

        A second login from another PC (or an admin reset) invalidates this
        desktop token. Stop tracking and return to the login screen so the
        same account can never keep tracking on two PCs at once.
        """
        try:
            self.root.after(0, lambda tok=token, msg=message: self._force_logout(tok, msg))
        except tk.TclError:
            pass

    def _force_logout(self, token: str, message: str) -> None:
        if self.view != "main" or (token and token != self.token):
            return
        snap = self.engine.snapshot()
        if snap["state"] in ("running", "on_break"):
            self.engine.stop_session("Signed in on another device")
        self.token = None
        self.user = None
        self.settings.stop()
        self.db.set_setting("api_token", None)
        self.db.set_setting("user_json", None)
        self.db.set_setting("door_opening_json", None)
        self.door_opening = None
        self._clear_auto_stop_alert()
        if self._tick_job:
            try:
                self.root.after_cancel(self._tick_job)
            except tk.TclError:
                pass
            self._tick_job = None
        self._build_login(
            "This desktop was signed out by a newer login or server security check. "
            f"{message} Sign in again to continue on this PC."
        )

    # ------------------------------------------------------------------ refresh
    def _clear_auto_stop_alert(self) -> None:
        alerts.set_alert_icon(self.root, False)
        popup = getattr(self.root, "_auto_stop_popup", None)
        if popup is not None:
            try:
                popup.destroy()
            except tk.TclError:
                pass
            self.root._auto_stop_popup = None

    def _open_from_auto_stop(self) -> None:
        alerts.bring_to_front(self.root)

    def _handle_auto_stops(self) -> None:
        for info in self.engine.consume_auto_stops():
            reason = str(info.get("reason") or "Automatic stop")
            alerts.set_alert_icon(self.root, True)
            alerts.play_alert_sound(self.root)
            alerts.flash_taskbar(self.root)
            alerts.show_auto_stop_popup(
                self.root, info, on_open=self._open_from_auto_stop
            )
            self.sync.trigger()
            self._append_log(
                f"Auto-stopped: {reason}. Taskbar icon changed to red and notice shown."
            )

    def _tick_loop(self) -> None:
        if self.view != "main":
            return
        try:
            self.engine.tick()
            self._handle_auto_stops()
            self._drain_settings()
            self._refresh_ui()
            self._drain_messages()
            now = datetime.now().timestamp()
            if now - self._last_activity_refresh >= 5:
                self._refresh_activity_table()
                self._last_activity_refresh = now
            if now - self._last_door_refresh >= 30:
                self._last_door_refresh = now
                self._refresh_door_status_async()
        except Exception as exc:  # pragma: no cover
            log.exception("UI tick failed")
            self._append_log(f"UI warning: {exc}")
        self._tick_job = self.root.after(1000, self._tick_loop)

    def _refresh_ui(self) -> None:
        snap = self.engine.snapshot()
        state = snap["state"]
        schedule = snap["schedule"]
        window_active = snap.get("window_active_seconds", snap["active_seconds"])
        window_idle = snap.get("window_idle_seconds", snap["idle_seconds"])
        window_away = snap.get("window_away_seconds", snap["away_seconds"])
        window_break = snap.get("window_break_seconds", snap["break_seconds"])
        window_elapsed = snap.get("window_elapsed", snap["elapsed"])
        window_start = snap.get("window_start")
        window_end = snap.get("window_end")
        if window_start and window_end:
            self.session_heading.configure(
                text=(
                    f"WINDOW SESSION · {format_local(window_start, '%I:%M %p').lstrip('0')} – "
                    f"{format_local(window_end, '%I:%M %p').lstrip('0')}"
                )
            )
        # The big timer counts up during a window session (continuing across
        # Start/Stop), but counts down while on a break.
        display_seconds = window_elapsed
        self.top_clock.configure(text=format_clock())

        if schedule.is_open:
            self.schedule_badge.configure(text="OFFICE OPEN", bg=GREEN_SOFT, fg=GREEN_DARK)
            self.schedule_text.configure(text=f"{schedule_windows_label()}  ·  Asia/Dhaka")
            self.schedule_right.configure(text="Tracking allowed now", fg=GREEN_DARK)
        else:
            self.schedule_badge.configure(text="OFFICE CLOSED", bg="#eef2ef", fg=MUTED)
            self.schedule_text.configure(text=f"{schedule_windows_label()}  ·  Asia/Dhaka")
            self.schedule_right.configure(text=f"Next start {format_local(schedule.next_start, '%d %b, %I:%M %p')}", fg=MUTED)

        if state == "running" and snap["away"]:
            status_text = "TRACKING · AWAY"
            status_bg, status_fg = PURPLE_SOFT, PURPLE
            session_text = "Working away from this PC"
            hint = (
                "Away mode is on — time keeps counting without input. "
                "Screenshots and idle auto-stop are paused. "
                f"Away time so far: {format_duration(snap['away_seconds'], True)}."
            )
            hint_fg = PURPLE
            self.timer_label.configure(fg=PURPLE)
        elif state == "running":
            status_text = "TRACKING"
            status_bg, status_fg = GREEN_SOFT, GREEN_DARK
            session_text = "Work session in progress"
            if config.STOP_AFTER_SECONDS > 0:
                limit = max(1, int(config.STOP_AFTER_SECONDS))
                remaining = max(0, limit - int(snap["idle_age"]))
                hint = f"Activity detected just now · tracking stops after {limit // 60} minutes without input"
                hint_fg = MUTED
                if snap["idle_age"] >= 60 and snap["is_idle"]:
                    hint = (
                        f"Idle for {format_duration(snap['idle_age'])} — recording idle; "
                        f"tracking stops in {format_duration(remaining)}"
                    )
                    hint_fg = ORANGE
                elif snap["idle_age"] >= 60:
                    hint = (
                        f"No input for {format_duration(snap['idle_age'])} — "
                        f"tracking stops in {format_duration(remaining)}"
                    )
                    hint_fg = ORANGE
            elif config.IDLE_THRESHOLD_SECONDS > 0:
                hint = f"Activity detected just now · idle starts after {config.IDLE_THRESHOLD_SECONDS // 60} minutes without input"
                hint_fg = MUTED
                if snap["is_idle"]:
                    hint = f"Idle for {format_duration(snap['idle_age'])} — this time is being recorded as idle"
                    hint_fg = ORANGE
            else:
                hint = "Activity detected just now · idle tracking and automatic stop are disabled"
                hint_fg = MUTED
            self.timer_label.configure(fg=TEXT)
        elif state == "on_break":
            break_type = snap["break_type"] or ""
            status_text = "ON TOILET BREAK" if break_type == "toilet" else "ON NAMAZ BREAK"
            status_bg, status_fg = ORANGE_SOFT, ORANGE
            label = config.BREAK_TYPES.get(break_type, {}).get("label", "Break")
            remaining = 0
            if snap["break_ends_at"]:
                remaining = max(0, int((snap["break_ends_at"] - datetime.now(snap["break_ends_at"].tzinfo)).total_seconds()))
            display_seconds = remaining
            session_text = f"{label} · {format_duration(remaining, True)} remaining"
            hint = "Tracking and screenshots are paused. Press End break when finished; tracking stops automatically at 00:00."
            hint_fg = ORANGE
            self.timer_label.configure(fg=ORANGE)
        else:
            status_text = "NOT TRACKING"
            status_bg, status_fg = "#eef2ef", MUTED
            display_seconds = window_elapsed
            if schedule.is_open and window_elapsed > 0:
                session_text = "Window session paused · Start continues the totals"
                hint = "Click Start tracking to continue this window session. Active and idle totals do not reset."
            else:
                session_text = "Ready to start" if schedule.is_open else "Outside office hours"
                hint = "Click Start tracking during an allowed window." if schedule.is_open else schedule.label
            hint_fg = MUTED
            self.timer_label.configure(fg="#9aa9a1")

        self.status_pill.configure(text=status_text, bg=status_bg, fg=status_fg)
        self.session_status.configure(text=session_text)
        self.timer_label.configure(text=format_duration(display_seconds, clock=True))
        self.session_sub.configure(
            text=(
                f"Active {format_duration(window_active, True)}   ·   "
                f"Idle {format_duration(window_idle, True)}   ·   "
                f"Away {format_duration(window_away, True)}   ·   "
                f"Break {format_duration(window_break, True)}"
            )
        )
        self.idle_hint.configure(text=hint, fg=hint_fg)

        if state in ("running", "on_break"):
            self.session_button.configure(
                text="■  Stop",
                state="normal",
                bg=RED_SOFT,
                fg=RED,
                activebackground=RED_SOFT,
                activeforeground=RED,
            )
        else:
            self.session_button.configure(
                text="▶  Start tracking",
                state="normal" if schedule.is_open else "disabled",
                bg=GREEN,
                fg="#ffffff",
                activebackground=GREEN,
                activeforeground="#ffffff",
            )
        self.away_button.configure(
            state="normal" if state == "running" else "disabled",
            text=("←  Back to PC" if snap["away"] else "◉  Away mode"),
            bg=PURPLE if snap["away"] else PURPLE_SOFT,
            fg="#ffffff" if snap["away"] else PURPLE,
            activebackground=PURPLE if snap["away"] else PURPLE_SOFT,
        )
        for button in getattr(self, "break_buttons", {}).values():
            button.configure(state="normal" if state == "running" and not snap["away"] else "disabled")
        self.end_break_button.configure(state="normal" if state == "on_break" else "disabled")

        self.metric_vars["active"].set(format_duration(window_active, True))
        self.metric_vars["idle"].set(format_duration(window_idle, True))
        self.metric_vars["away"].set(format_duration(window_away, True))
        self.metric_vars["namaz"].set(format_duration(window_break, True))
        self.metric_vars["screens"].set(str(snap["screenshot_count"]))
        session_uuid = self.engine.session_uuid
        keys = clicks = 0
        if session_uuid:
            rows = self.db.recent_activity(session_uuid, 200)
            keys = sum(int(row["keystrokes"]) for row in rows)
            clicks = sum(int(row["clicks"]) for row in rows)
        self.metric_vars["keys"].set(f"{keys:,}")
        self.metric_vars["clicks"].set(f"{clicks:,}")

        today = self.db.today_summary(dhaka_now().date())
        today_breaks = self.db.today_break_totals(dhaka_now().date())
        self.metric_vars["today"].set(format_duration(today["active_seconds"], True))
        self.today_label.configure(
            text=(
                f"Active {format_duration(today['active_seconds'])} · "
                f"Idle {format_duration(today['idle_seconds'])} · "
                f"Away {format_duration(today['away_seconds'])} · "
                f"Namaz {format_duration(today_breaks['namaz'])} · "
                f"Toilet {format_duration(today_breaks['toilet'])}"
            )
        )

        sync = self.sync.status()
        if sync["last_error"]:
            self.sync_dot.configure(fg="#ff8b84")
            self.sync_label.configure(text="Sync issue", fg="#ffb3ad")
        elif sync["online"]:
            self.sync_dot.configure(fg="#5fd6a6")
            synced_at = format_local(sync["last_sync_at"], "%I:%M %p") if sync.get("last_sync_at") else "now"
            self.sync_label.configure(text=f"Synced {synced_at}", fg="#cfe5da")
        else:
            self.sync_dot.configure(fg="#f0b357")
            self.sync_label.configure(text="Offline · retrying", fg="#f0c27a")

        self._refresh_settings_status()

    def _refresh_settings_status(self) -> None:
        """Show whether admin setting changes are arriving live."""
        watcher = getattr(self, "settings", None)
        if watcher is None or not watcher.is_running:
            self.settings_meta.configure(text="Live settings off", fg=ORANGE)
            return

        if watcher.last_error:
            self.settings_meta.configure(text="Live settings retrying", fg=ORANGE)
            return

        if watcher.last_applied_at:
            self.settings_meta.configure(
                text=f"Live settings · {format_local(watcher.last_applied_at, '%I:%M %p')}",
                fg=GREEN_DARK,
            )
        else:
            self.settings_meta.configure(text="Live settings on", fg=MUTED)

    def _refresh_activity_table(self) -> None:
        for item in self.activity_tree.get_children():
            self.activity_tree.delete(item)

        session_uuid = self.engine.session_uuid
        if not session_uuid:
            latest = self.db.latest_session()
            session_uuid = latest["uuid"] if latest else None
        if not session_uuid:
            self.activity_meta.configure(text="No activity yet")
            return

        rows = self.db.recent_activity(session_uuid, 24)
        self.activity_meta.configure(text=f"{len(rows)} minute(s) recorded")
        for row in rows:
            moment = parse_iso(row["minute_start"])
            minute = format_local(moment, "%I:%M %p") if moment else row["minute_start"]
            away_seconds = int(row["away_seconds"])
            if away_seconds:
                kind = "Away"
            elif row["is_idle"]:
                kind = "Idle"
            else:
                kind = "Active"
            self.activity_tree.insert(
                "",
                "end",
                values=(
                    minute,
                    f"{int(row['keystrokes']):,}",
                    f"{int(row['clicks']):,}",
                    f"{int(row['active_seconds'])}s",
                    f"{int(row['idle_seconds'])}s",
                    f"{away_seconds}s",
                    kind,
                ),
                tags=("away" if away_seconds else ("idle" if row["is_idle"] else "active"),),
            )

    def _append_log(self, message: str) -> None:
        try:
            self.log_text.configure(state="normal")
            self.log_text.insert("end", message + "\n")
            self.log_text.see("end")
            line_count = int(self.log_text.index("end-1c").split(".")[0])
            if line_count > 120:
                self.log_text.delete("1.0", f"{line_count - 100}.0")
            self.log_text.configure(state="disabled")
        except (tk.TclError, AttributeError):
            pass

    def _drain_messages(self) -> None:
        for message in self.engine.pop_messages():
            self._append_log(message)

    # ------------------------------------------------------------------ close
    def on_close(self) -> None:
        snap = self.engine.snapshot()
        if snap["state"] in ("running", "on_break"):
            if not messagebox.askyesno(
                "Close tracker?",
                "Tracking is still running. Closing will stop this session and save it locally for the next sync.\n\nClose anyway?",
                parent=self.root,
            ):
                return
            self.engine.stop_session("App closed")
            self.sync.trigger()
        self.session_events.stop()
        self.engine.stop_listeners()
        self.sync.stop()
        self.settings.stop()
        try:
            self.db.close()
        except Exception:
            pass
        self.root.destroy()
