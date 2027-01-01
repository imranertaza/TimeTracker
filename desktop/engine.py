"""Activity tracking engine: global input counts, idle split, breaks and screenshots."""
from __future__ import annotations

import ctypes
import logging
import math
import random
import threading
import time
import uuid as uuid_module
from collections import deque
from datetime import datetime, timedelta, timezone
from pathlib import Path

from config import (
    SCREENSHOT_DIR,
    SCREENSHOT_JPEG_QUALITY,
    SCREENSHOT_MAX_WIDTH,
    dhaka_now,
    format_duration,
    is_within_work_window,
    iso_utc,
    minute_iso,
    schedule_status,
    to_local,
    utc_now,
    window_session_bounds,
)
from database import Database

import config

log = logging.getLogger(__name__)

# When the app was frozen (or the PC was asleep) the gap is not billed as
# working time. Anything up to this many seconds is still counted.
MAX_CATCH_UP_SECONDS = 60.0

# Away mode is meant to keep counting time without this PC (for example while
# working from another device). The normal 60s watchdog cap would drop that
# time when the PC sleeps, so away gaps are capped at one office day instead.
MAX_AWAY_CATCH_UP_SECONDS = 12 * 60 * 60.0

try:  # pynput is an optional runtime dependency; the rest still works without it.
    from pynput import keyboard, mouse

    PYNPUT_AVAILABLE = True
except Exception as exc:  # pragma: no cover
    keyboard = None
    mouse = None
    PYNPUT_AVAILABLE = False
    log.warning("pynput unavailable: %s", exc)

try:
    from PIL import ImageGrab

    PIL_AVAILABLE = True
except Exception as exc:  # pragma: no cover
    ImageGrab = None
    PIL_AVAILABLE = False
    log.warning("Pillow unavailable: %s", exc)


class WindowsIdle:
    """Read the operating system's last-input timer on Windows."""

    def __init__(self) -> None:
        self.available = False
        if not hasattr(ctypes, "windll"):
            return

        class LASTINPUTINFO(ctypes.Structure):
            _fields_ = [("cbSize", ctypes.c_uint), ("dwTime", ctypes.c_uint)]

        self._struct = LASTINPUTINFO
        self._info = LASTINPUTINFO()
        self._info.cbSize = ctypes.sizeof(LASTINPUTINFO)
        self._user32 = ctypes.windll.user32
        self._kernel32 = ctypes.windll.kernel32
        self.available = bool(self._user32.GetLastInputInfo(ctypes.byref(self._info)))

    def seconds(self) -> float | None:
        if not self.available:
            return None
        if not self._user32.GetLastInputInfo(ctypes.byref(self._info)):
            return None
        tick = self._kernel32.GetTickCount() & 0xFFFFFFFF
        elapsed = (tick - self._info.dwTime) & 0xFFFFFFFF
        return elapsed / 1000.0


class TrackingEngine:
    def __init__(self, db: Database):
        self.db = db
        self._lock = threading.RLock()
        self._messages: deque[str] = deque(maxlen=80)
        self._auto_stops: list[dict] = []

        self.state = "idle"  # idle | running | on_break
        self.session_uuid: str | None = None
        self.started_at: datetime | None = None
        self.ended_at: datetime | None = None

        self.active_seconds = 0
        self.idle_seconds = 0
        self.away_seconds = 0
        self.break_seconds = 0
        # While away, wall-clock time is billed as "outside office" time and
        # idle auto-stop and screenshots are paused. Office hours still apply.
        self.away = False

        self._current_minute: str | None = None
        self._minutes: dict[str, dict[str, int]] = {}
        self._last_tick = time.monotonic()
        self._last_tick_wall: datetime | None = None
        self._last_persist = 0.0
        self._partial_second = 0.0

        self._last_input = utc_now()
        self._win_idle = WindowsIdle()

        self.break_uuid: str | None = None
        self.break_type: str | None = None
        self.break_started_at: datetime | None = None
        self.break_ends_at: datetime | None = None
        self.break_planned_seconds = 0

        self.next_screenshot_at: datetime | None = None
        self.last_screenshot_at: datetime | None = None
        self.screenshot_count = 0

        self._keyboard_listener = None
        self._mouse_listener = None
        self._running_listeners = False

    # ------------------------------------------------------------------ messages
    def emit(self, message: str) -> None:
        with self._lock:
            self._messages.append(f"{dhaka_now().strftime('%I:%M:%S %p').lstrip('0')}  {message}")
        log.info(message)

    def pop_messages(self) -> list[str]:
        with self._lock:
            messages = list(self._messages)
            self._messages.clear()
        return messages

    def consume_auto_stops(self) -> list[dict]:
        """Return and clear automatic stop events for the UI to announce."""
        with self._lock:
            events = list(self._auto_stops)
            self._auto_stops.clear()
        return events

    def _record_auto_stop(
        self,
        reason: str,
        now: datetime,
        active_seconds: float = 0,
        idle_seconds: float = 0,
        away_seconds: float = 0,
        break_seconds: float = 0,
    ) -> None:
        self._auto_stops.append(
            {
                "reason": reason,
                "at": iso_utc(now),
                "active_seconds": int(active_seconds),
                "idle_seconds": int(idle_seconds),
                "away_seconds": int(away_seconds),
                "break_seconds": int(break_seconds),
            }
        )

    # ------------------------------------------------------------------ listeners
    def start_listeners(self) -> None:
        if not PYNPUT_AVAILABLE or self._running_listeners:
            return
        try:
            self._keyboard_listener = keyboard.Listener(on_press=self._on_key_press)
            self._mouse_listener = mouse.Listener(on_click=self._on_click)
            self._keyboard_listener.daemon = True
            self._mouse_listener.daemon = True
            self._keyboard_listener.start()
            self._mouse_listener.start()
            self._running_listeners = True
            self.emit("Keyboard and mouse monitoring started (counts only, no content).")
        except Exception as exc:  # pragma: no cover
            self.emit(f"Input monitoring could not start: {exc}")

    def stop_listeners(self) -> None:
        for listener in (self._keyboard_listener, self._mouse_listener):
            try:
                if listener:
                    listener.stop()
            except Exception:
                pass
        self._keyboard_listener = None
        self._mouse_listener = None
        self._running_listeners = False

    def _on_key_press(self, _key) -> None:
        self.record_key()

    def _on_click(self, _x, _y, _button, _pressed) -> None:
        # Win32 reports both the button press and the release for one physical
        # click, so count only the press half to avoid double counting.
        if _pressed:
            self.record_click()

    def record_key(self) -> None:
        self._record_event("keystrokes")

    def record_click(self) -> None:
        self._record_event("clicks")

    def _record_event(self, field: str) -> None:
        now = utc_now()
        with self._lock:
            if self.state == "running" and self.session_uuid and not self.away:
                # Close the idleness segment at the exact input moment before
                # resetting the idle timer. Activity has resumed right now, so
                # the time before this input is billed as idle if we were
                # already past the idle threshold and the time after it will
                # be billed as active.
                was_idle = self._is_idle_at(now)
                self._account_time(now, idle_override=was_idle)
            self._last_input = now
            if self.state != "running" or not self.session_uuid:
                return
            key = minute_iso(now)
            data = self._minutes.setdefault(key, self._blank_minute())
            data[field] += 1

    # ------------------------------------------------------------------ session
    def start_session(self) -> bool:
        with self._lock:
            if self.state in ("running", "on_break"):
                return False
            if not is_within_work_window():
                self.emit(f"Start blocked. {schedule_status().label}.")
                return False

            open_row = self.db.get_open_session()
            if open_row:
                self._stop_open_row(open_row)

            now = utc_now()
            self.session_uuid = str(uuid_module.uuid4())
            self.started_at = now
            self.ended_at = None
            self.state = "running"
            self.active_seconds = 0
            self.idle_seconds = 0
            self.away_seconds = 0
            self.break_seconds = 0
            self.away = False
            self._minutes.clear()
            self._current_minute = minute_iso(now)
            self._minutes[self._current_minute] = self._blank_minute()
            self._last_tick = time.monotonic()
            self._last_tick_wall = now
            self._last_persist = 0.0
            self._partial_second = 0.0
            self._last_input = now
            self.screenshot_count = 0
            self.break_uuid = None
            self.break_type = None
            self.break_started_at = None
            self.break_ends_at = None
            self._schedule_next_screenshot(now, skip_current=False)
            self.db.create_session(self.session_uuid, iso_utc(now) or "", self._device_name())
            self.emit("Time tracking started. Dhaka office window is open.")
            return True

    def stop_session(
        self,
        reason: str = "Stopped by staff",
        account: bool = True,
        auto: bool = False,
    ) -> None:
        with self._lock:
            if self.state not in ("running", "on_break") or not self.session_uuid:
                return
            now = utc_now()
            if self.state == "on_break":
                self._finish_break_locked(now, auto=True, resume=False)
            elif account:
                # Count the seconds between the last tick and the stop.
                self._account_time(now)

            self._flush_finished_minutes()
            self._persist_current_locked(now, force=True)
            self.ended_at = now
            self.state = "idle"
            self.db.update_session(
                self.session_uuid,
                status="stopped",
                ended_at=iso_utc(now),
                active_seconds=self.active_seconds,
                idle_seconds=self.idle_seconds,
                away_seconds=self.away_seconds,
                break_seconds=self.break_seconds,
                away=0,
                stop_synced=0,
            )
            self.emit(
                f"Tracking stopped ({reason}). Active {format_duration(self.active_seconds)}, "
                f"idle {format_duration(self.idle_seconds)}, "
                f"away {format_duration(self.away_seconds)}."
            )
            self.session_uuid = None
            self.started_at = None
            self.next_screenshot_at = None
            self.away = False
            self._minutes.clear()
            self._current_minute = None
            if auto:
                self._record_auto_stop(
                    reason,
                    now,
                    self.active_seconds,
                    self.idle_seconds,
                    self.away_seconds,
                    self.break_seconds,
                )

    def stop_for_workstation_lock(self) -> bool:
        """Stop an active work session when Windows locks the PC.

        Locking must not stop tracking while the staff member is working away
        from the PC (away mode) or on a namaz/toilet break: away time keeps
        counting, and a break keeps its own allowance timer so it stops when
        the allowance ends. Only a normal active session is stopped
        immediately. The session stays stopped after unlocking so the staff
        member presses Start again, while window-session totals continue from
        the saved sessions.
        """
        with self._lock:
            if self.state != "running" or not self.session_uuid or self.away:
                return False
            self.stop_session("Computer locked", auto=True)
            return True

    def _stop_open_row(self, row, ended_at: str | None = None) -> None:
        self.db.update_session(
            row["uuid"],
            status="stopped",
            ended_at=ended_at or iso_utc(utc_now()),
            away=0,
            stop_synced=0,
        )

    def resume_if_possible(self) -> bool:
        """Resume today's open session after a crash/restart when still in office hours."""
        row = self.db.get_open_session()
        if not row:
            return False

        from config import parse_iso

        now = utc_now()
        started = parse_iso(row["started_at"])
        if not started or to_local(started).date() != dhaka_now().date():
            self._stop_open_row(row)
            self.emit("A previous day's open session was closed.")
            self._record_auto_stop("Previous day's open session closed", now)
            return False

        last_saved = parse_iso(row["updated_at"]) or started
        if last_saved < started:
            last_saved = started
        if last_saved > now:
            last_saved = now

        # A break may have been left open if the app crashed or was restarted
        # while the staff member was away. Rebuild that state instead of
        # silently resuming the session and counting break time as active.
        active_break: tuple | None = None
        saw_open_break = False
        for open_break in self.db.open_breaks(row["uuid"]):
            saw_open_break = True
            break_started = parse_iso(open_break["started_at"])
            if not break_started:
                continue
            planned = int(config.BREAK_TYPES.get(open_break["type"], {}).get("minutes", 15)) * 60
            ends_at = break_started.replace(microsecond=0) + timedelta(seconds=planned)
            actual = max(0, int((now - break_started).total_seconds()))

            if now >= ends_at:
                # The allowance ran out while the app was closed.
                self.db.finish_break(
                    open_break["uuid"],
                    iso_utc(now) or "",
                    min(planned, actual),
                    completed=True,
                )
            else:
                active_break = (open_break, break_started, ends_at, planned)

        if saw_open_break and active_break is None:
            total_break = sum(
                int(item["duration_seconds"] or 0)
                for item in self.db.breaks_for_session(row["uuid"])
            )
            self.db.update_session(
                row["uuid"],
                status="stopped",
                ended_at=iso_utc(now),
                away=0,
                break_seconds=total_break,
                stop_synced=0,
            )
            self.emit(
                "A break ran past its allowance while the tracker was closed. "
                "Tracking stays stopped."
            )
            self._record_auto_stop(
                "Break allowance ended",
                now,
                row["active_seconds"] or 0,
                row["idle_seconds"] or 0,
                row["away_seconds"] or 0,
                total_break,
            )
            return False

        recovering_away = bool(row["away"]) and active_break is None
        with self._lock:
            self.session_uuid = row["uuid"]
            self.started_at = started
            self.active_seconds = int(row["active_seconds"] or 0)
            self.idle_seconds = int(row["idle_seconds"] or 0)
            self.away_seconds = int(row["away_seconds"] or 0)
            self.break_seconds = int(row["break_seconds"] or 0)
            self.away = recovering_away
            self.screenshot_count = self.db.screenshot_count(row["uuid"])
            self._last_tick = time.monotonic()
            self._last_tick_wall = last_saved
            self._last_persist = 0.0
            self._partial_second = 0.0
            self._last_input = now
            self._current_minute = minute_iso(now)
            self._minutes[self._current_minute] = self._blank_minute()

            if recovering_away:
                # The app may have been closed or the PC asleep while the staff
                # member was away. Bill only the office seconds in that gap.
                self._account_time(now, away_override=True)
                self._flush_finished_minutes()
                self._persist_current_locked(now, force=True)
                self.emit(
                    f"Recovered away time while the tracker was closed "
                    f"({format_duration(self.away_seconds)} total)."
                )

            if not is_within_work_window(now):
                self._stop_open_row(row)
                self.emit("A previous open session was closed because office hours ended.")
                self._record_auto_stop(
                    "Office hours ended",
                    now,
                    row["active_seconds"] or 0,
                    row["idle_seconds"] or 0,
                    row["away_seconds"] or 0,
                    row["break_seconds"] or 0,
                )
                return False

            if active_break is not None:
                break_row, break_started, break_ends_at, planned = active_break
                self.break_uuid = break_row["uuid"]
                self.break_type = break_row["type"]
                self.break_started_at = break_started
                self.break_ends_at = break_ends_at
                self.break_planned_seconds = planned
                self.state = "on_break"
                self.away = False
                self.db.update_session(
                    row["uuid"],
                    status="paused",
                    away=0,
                    away_seconds=self.away_seconds,
                )
                self.emit(
                    "Recovered an open break. Tracking is still paused; it stops "
                    "automatically when the allowance ends."
                )
                return True

            if not self.away:
                # A normal active session left open by a PC restart, crash or
                # forced close must not auto-start again when the tracker
                # boots. Close it at the last saved moment and raise the usual
                # auto-stop alert so the staff member presses Start again.
                self._stop_open_row(row, iso_utc(last_saved))
                self.session_uuid = None
                self.started_at = None
                self.ended_at = None
                self.active_seconds = 0
                self.idle_seconds = 0
                self.away_seconds = 0
                self.break_seconds = 0
                self.state = "idle"
                self._minutes.clear()
                self._current_minute = None
                self.emit(
                    "Tracking was active when the PC restarted. "
                    "Tracking stays stopped; press Start tracking to continue."
                )
                self._record_auto_stop(
                    "Computer restarted",
                    now,
                    row["active_seconds"] or 0,
                    row["idle_seconds"] or 0,
                    row["away_seconds"] or 0,
                    row["break_seconds"] or 0,
                )
                return False

            self.state = "running"
            self.emit("Recovered and resumed today's open tracking session in away mode.")
            return True

    # ------------------------------------------------------------------ breaks
    def start_break(self, break_type: str) -> bool:
        with self._lock:
            if self.state != "running" or not self.session_uuid:
                self.emit("Start a work session before taking a break.")
                return False
            if self.away:
                self.emit("Switch off away mode before starting a break.")
                return False
            break_config = config.BREAK_TYPES.get(break_type)
            if not break_config or int(break_config.get("minutes", 0)) <= 0:
                return False

            now = utc_now()
            self._account_time(now)
            self._flush_finished_minutes()
            self._persist_current_locked(now, force=True)
            self.break_uuid = str(uuid_module.uuid4())
            self.break_type = break_type
            self.break_started_at = now
            self.break_planned_seconds = int(break_config["minutes"]) * 60
            self.break_ends_at = now.replace(microsecond=0) + timedelta(seconds=self.break_planned_seconds)
            self.state = "on_break"
            self.db.add_break(self.break_uuid, self.session_uuid, break_type, iso_utc(now) or "")
            self.db.update_session(self.session_uuid, status="paused")
            self.emit(f"{break_config['label']} break started ({break_config['minutes']} minutes). Tracking is paused.")
            return True

    def end_break(self) -> None:
        with self._lock:
            if self.state != "on_break":
                return

            now = utc_now()
            if self._break_is_overdue(now):
                # The staff member came back after the allowance: stop tracking
                # instead of resuming the session.
                self._finish_break_locked(now, auto=True, resume=False)
                self.stop_session("Break allowance ended", auto=True)
            else:
                self._finish_break_locked(now, auto=False)

    def _break_is_overdue(self, now: datetime) -> bool:
        return bool(self.break_ends_at and now >= self.break_ends_at)

    def _finish_break_locked(self, now: datetime, auto: bool, resume: bool = True) -> None:
        if not self.break_uuid or not self.break_started_at or not self.session_uuid:
            self.state = "running" if self.session_uuid else "idle"
            return
        duration = min(
            self.break_planned_seconds,
            max(0, int((now - self.break_started_at).total_seconds())),
        )
        self.db.finish_break(self.break_uuid, iso_utc(now) or "", duration, completed=True)
        self.break_seconds += duration
        if resume:
            self.db.update_session(
                self.session_uuid,
                status="running",
                break_seconds=self.break_seconds,
            )
        label = config.BREAK_TYPES.get(self.break_type or "", {}).get("label", "Break")
        if resume:
            self.emit(f"{label} ended ({format_duration(duration)}). Tracking resumed.")
        else:
            self.emit(f"{label} ended ({format_duration(duration)}). Break allowance is over.")
        self.break_uuid = None
        self.break_type = None
        self.break_started_at = None
        self.break_ends_at = None
        self.break_planned_seconds = 0
        self.state = "running"
        self._last_tick = time.monotonic()
        self._last_tick_wall = now
        self._partial_second = 0.0
        self._last_input = now
        if resume:
            self._schedule_next_screenshot(now, skip_current=True)

    # ------------------------------------------------------------------ ticking
    def tick(self) -> None:
        now = utc_now()
        with self._lock:
            if self.state == "on_break":
                if self._break_is_overdue(now):
                    self._finish_break_locked(now, auto=True, resume=False)
                    self.stop_session("Break allowance ended", auto=True)
                    return
                if not is_within_work_window(now):
                    self.stop_session("Office hours ended", auto=True)
                return

            if self.state != "running" or not self.session_uuid:
                return

            if not is_within_work_window(now):
                if self.away:
                    # Count away time up to the last allowed office second even
                    # when the PC slept past the window boundary.
                    self._account_time(now, away_override=True)
                    self._flush_finished_minutes()
                    self._persist_current_locked(now, force=True)
                self.stop_session("Office hours ended", account=False, auto=True)
                return

            # Away mode deliberately bypasses the inactivity stop timer. The
            # staff member may be working from another device with no input
            # here; office hours remain enforced above.
            if (
                not self.away
                and config.STOP_AFTER_SECONDS > 0
                and self._idle_age(now) >= config.STOP_AFTER_SECONDS
            ):
                self._stop_for_inactivity(now)
                return

            self._account_time(now)
            self._flush_finished_minutes()

            if time.monotonic() - self._last_persist >= 5:
                self._persist_current_locked(now, force=False)
                self._last_persist = time.monotonic()

            if not self.away and self.next_screenshot_at and now >= self.next_screenshot_at:
                self._capture_screenshot(now)

    @staticmethod
    def _idle_time_enabled() -> bool:
        """Whether time can be recorded as idle at all.

        Idle needs a positive idle timer. When a stop timer is also set, idle
        only applies while it is shorter than the stop timer: at equal or
        earlier stop times the stop wins and no idle time is recorded.
        """
        idle_seconds = config.IDLE_THRESHOLD_SECONDS
        stop_seconds = config.STOP_AFTER_SECONDS

        if idle_seconds <= 0:
            return False

        return stop_seconds <= 0 or idle_seconds < stop_seconds

    def _stop_for_inactivity(self, now: datetime) -> None:
        """Stop at the stop timer.

        The stop timer has priority over idle, so the session ends at the exact
        timeout moment instead of a few seconds later when the tick loop
        notices it. Time between the idle timer and the stop timer is recorded
        as idle, but time at or after the stop timer is not.
        """
        limit = max(1, int(config.STOP_AFTER_SECONDS))
        cutoff = self._last_input + timedelta(seconds=limit)

        if cutoff > now:
            cutoff = now
        if self._last_tick_wall and cutoff < self._last_tick_wall:
            cutoff = self._last_tick_wall

        self._account_time(cutoff, idle_override=self._idle_time_enabled(), away_override=False)
        self._flush_finished_minutes()
        self.stop_session("Inactivity timeout", account=False, auto=True)

    def _account_time(
        self,
        now: datetime,
        idle_override: bool | None = None,
        away_override: bool | None = None,
    ) -> None:
        """Add the time since the previous tick to the tracked minutes.

        The seconds are split over the minute buckets they really belong to, so
        a minute boundary that falls between two ticks is neither lost nor
        counted twice. The tracked total therefore matches the wall clock.

        Idle time is only recorded when the idle timer is enabled and it is
        not overruled by the stop timer. Away time uses wall-clock time instead
        of the watchdog cap because the PC may be asleep while staff work
        elsewhere.
        """
        away = self.away if away_override is None else away_override
        if away:
            self._account_away_time(now)
            return

        elapsed = time.monotonic() - self._last_tick

        if elapsed <= 0:
            self._last_tick = time.monotonic()
            self._last_tick_wall = now
            return

        if elapsed > MAX_CATCH_UP_SECONDS:
            # The PC was asleep or the app was frozen: that gap is not billed.
            elapsed = MAX_CATCH_UP_SECONDS

        wall_start = self._last_tick_wall or now
        self._last_tick = time.monotonic()
        self._last_tick_wall = now

        self._partial_second += elapsed
        whole = int(self._partial_second)
        if whole <= 0:
            return
        self._partial_second -= whole

        previous_anchor = self._last_input
        new_anchor = previous_anchor
        if idle_override is None:
            # Keep the last-input anchor in step with the OS timer. A real
            # click/keypress resets it even when the pynput hook missed the
            # event, so idle stops and active time starts again.
            new_anchor = self._sync_last_input(now)

        cursor = wall_start.replace(microsecond=0)
        for _ in range(whole):
            bucket_end = cursor + timedelta(seconds=1)
            if idle_override is not None:
                idle = idle_override
            else:
                # Seconds before a newly detected input use the old input
                # anchor; seconds at/after it are active again.
                anchor = new_anchor if bucket_end > new_anchor else previous_anchor
                idle = self._is_idle_at(bucket_end, anchor)
            self._add_to_bucket(minute_iso(cursor), 1, idle)
            cursor = bucket_end

    def _account_away_time(self, now: datetime) -> None:
        """Bill the wall-clock gap as away time, counting only office seconds."""
        wall_start = self._last_tick_wall or now
        if self.started_at and wall_start < self.started_at:
            wall_start = self.started_at

        self._last_tick = time.monotonic()
        self._last_tick_wall = now
        if now <= wall_start:
            return

        end = min(now, wall_start + timedelta(seconds=MAX_AWAY_CATCH_UP_SECONDS))
        self._partial_second += (end - wall_start).total_seconds()
        whole = int(self._partial_second)
        if whole <= 0:
            return
        self._partial_second -= whole

        moment = wall_start
        for _ in range(whole):
            if self._is_work_second(moment):
                self._add_to_bucket(minute_iso(moment), 1, idle=False, away=True)
            moment += timedelta(seconds=1)

    @staticmethod
    def _is_work_second(moment: datetime) -> bool:
        """Cheap office-window check used for away-minute reconstruction."""
        local_time = to_local(moment).time().replace(microsecond=0)
        return any(start <= local_time < end for start, end in config.WORK_WINDOWS)

    def _add_to_bucket(self, bucket: str, seconds: int, idle: bool, away: bool = False) -> None:
        data = self._minutes.setdefault(bucket, self._blank_minute())

        if away:
            data["away_seconds"] += seconds
            self.away_seconds += seconds
        elif idle:
            data["idle_seconds"] += seconds
            self.idle_seconds += seconds
        else:
            data["active_seconds"] += seconds
            self.active_seconds += seconds

        data["is_idle"] = 1 if data["idle_seconds"] > data["active_seconds"] else 0
        self._current_minute = bucket

    def _flush_finished_minutes(self) -> None:
        """Write every completed minute to the local database."""
        for bucket in [key for key in list(self._minutes.keys()) if key != self._current_minute]:
            self._flush_minute(bucket)

    def _blank_minute(self) -> dict[str, int]:
        return {
            "keystrokes": 0,
            "clicks": 0,
            "active_seconds": 0,
            "idle_seconds": 0,
            "away_seconds": 0,
            "is_idle": 0,
        }

    def _idle_age(self, now: datetime) -> float:
        """Seconds since the last real input.

        The OS last-input timer is authoritative when available because it
        resets on every mouse/keyboard event. The hook timestamp is only a
        fallback; taking the larger of the two would pin the age forever when
        the pynput hook is unavailable or misses an event.
        """
        windows_age = self._win_idle.seconds()
        if windows_age is not None:
            return max(0.0, windows_age)
        return max(0.0, (now - self._last_input).total_seconds())

    def _sync_last_input(self, now: datetime) -> datetime:
        """Move the input anchor forward when the OS timer reports new input."""
        windows_age = self._win_idle.seconds()
        if windows_age is not None:
            detected = now - timedelta(seconds=max(0.0, windows_age))
            if detected > now:
                detected = now
            if detected > self._last_input:
                self._last_input = detected
        return self._last_input

    def _is_idle_at(self, moment: datetime, anchor: datetime | None = None) -> bool:
        """Whether ``moment`` falls after the idle threshold past ``anchor``."""
        if not self._idle_time_enabled():
            return False
        last_input = self._last_input if anchor is None else anchor
        return (moment - last_input).total_seconds() > config.IDLE_THRESHOLD_SECONDS

    def set_away(self, away: bool) -> bool:
        """Turn away mode on/off for the active session.

        The time before the toggle is accounted normally (or as away when
        returning), so the two categories never overlap or lose seconds.
        """
        with self._lock:
            if self.state != "running" or not self.session_uuid:
                return False
            away = bool(away)
            if self.away == away:
                return True

            now = utc_now()
            if away:
                self._account_time(now, away_override=False)
                self.away = True
                self.next_screenshot_at = None
                self.emit(
                    "Away mode on. Time keeps counting without input; screenshots "
                    "and idle auto-stop are paused. Office hours still apply."
                )
            else:
                self._account_time(now, away_override=True)
                self.away = False
                # Restart the idle timer so the long away gap cannot trigger an
                # immediate auto-stop on the next tick.
                self._last_input = now
                self._schedule_next_screenshot(now, skip_current=True)
                self.emit("Away mode off. Active and idle tracking resumed.")

            self._flush_finished_minutes()
            self._persist_current_locked(now, force=True)
            self.db.update_session(
                self.session_uuid,
                away=1 if self.away else 0,
                away_seconds=self.away_seconds,
            )
            return True

    def _persist_current_locked(self, now: datetime, force: bool = False) -> None:
        if not self.session_uuid or not self._current_minute:
            return
        data = self._minutes.get(self._current_minute)
        if not data:
            return
        if not force and (
            data["active_seconds"] + data["idle_seconds"] + data["away_seconds"] == 0
            and data["keystrokes"] + data["clicks"] == 0
        ):
            return
        self.db.upsert_activity(
            self.session_uuid,
            self._current_minute,
            data["keystrokes"],
            data["clicks"],
            data["active_seconds"],
            data["idle_seconds"],
            bool(data["is_idle"]),
            away_seconds=data["away_seconds"],
        )
        self.db.update_session(
            self.session_uuid,
            active_seconds=self.active_seconds,
            idle_seconds=self.idle_seconds,
            away_seconds=self.away_seconds,
            break_seconds=self.break_seconds,
        )

    def _flush_minute(self, key: str) -> None:
        if not self.session_uuid:
            return
        data = self._minutes.pop(key, None)
        if not data:
            return
        self.db.upsert_activity(
            self.session_uuid,
            key,
            data["keystrokes"],
            data["clicks"],
            data["active_seconds"],
            data["idle_seconds"],
            bool(data["is_idle"]),
            away_seconds=data["away_seconds"],
        )

    # ------------------------------------------------------------------ screenshots
    def refresh_schedule(self) -> None:
        """Re-arm schedule driven timers after the admin changed a setting.

        The screenshot interval is baked into the next scheduled capture, so a
        new interval only takes effect once the timer is re-armed.
        """
        with self._lock:
            if self.state == "running":
                self._schedule_next_screenshot(utc_now(), skip_current=True)

    def _schedule_next_screenshot(self, now: datetime, skip_current: bool) -> None:
        interval = max(60, int(config.SCREENSHOT_INTERVAL_SECONDS))
        timestamp = now.timestamp()
        block = int(timestamp // interval)
        block_end = (block + 1) * interval
        if skip_current or block_end - timestamp < 45:
            block += 1
            start = block * interval + 15
            end = block * interval + interval - 15
        else:
            start = timestamp + 8
            end = block_end - 8
        if end <= start:
            end = start + 60
        self.next_screenshot_at = datetime.fromtimestamp(random.uniform(start, end), tz=timezone.utc)

    def _capture_screenshot(self, now: datetime) -> None:
        if self.state != "running" or not self.session_uuid:
            return
        if not PIL_AVAILABLE:
            self.emit("Screenshot skipped: Pillow is not installed.")
            self._schedule_next_screenshot(now, skip_current=True)
            return
        try:
            image = ImageGrab.grab(all_screens=True)
            if image.width > SCREENSHOT_MAX_WIDTH:
                ratio = SCREENSHOT_MAX_WIDTH / image.width
                image = image.resize((SCREENSHOT_MAX_WIDTH, int(image.height * ratio)))
            local = to_local(now)
            folder = SCREENSHOT_DIR / local.strftime("%Y-%m-%d")
            folder.mkdir(parents=True, exist_ok=True)
            filename = f"{local.strftime('%H%M%S')}-{uuid_module.uuid4().hex[:8]}.jpg"
            path = folder / filename
            image.convert("RGB").save(path, "JPEG", quality=SCREENSHOT_JPEG_QUALITY, optimize=True)
            self.db.add_screenshot(self.session_uuid, str(path), iso_utc(now) or "")
            self.screenshot_count += 1
            self.last_screenshot_at = now
            self.emit(f"Random screenshot captured ({self.screenshot_count} this session).")
        except Exception as exc:
            self.emit(f"Screenshot failed: {exc}")
        finally:
            self._schedule_next_screenshot(now, skip_current=True)

    # ------------------------------------------------------------------ summary
    def snapshot(self) -> dict:
        with self._lock:
            now = utc_now()
            elapsed = (
                self.active_seconds + self.idle_seconds + self.away_seconds
                if self.state in ("running", "on_break")
                else 0
            )
            idle_age = self._idle_age(now) if self.state == "running" else 0

            window_start, window_end = window_session_bounds(now)
            current_open = self.state in ("running", "on_break") and bool(self.session_uuid)
            try:
                base = self.db.window_summary(
                    window_start,
                    window_end,
                    exclude_uuid=self.session_uuid if current_open else None,
                )
            except Exception:  # pragma: no cover - keep the UI alive on a DB hiccup
                log.exception("Could not load window session totals")
                base = {
                    "active_seconds": 0,
                    "idle_seconds": 0,
                    "away_seconds": 0,
                    "break_seconds": 0,
                }
            if current_open:
                window_active = int(base["active_seconds"]) + int(self.active_seconds)
                window_idle = int(base["idle_seconds"]) + int(self.idle_seconds)
                window_away = int(base["away_seconds"]) + int(self.away_seconds)
                window_break = int(base["break_seconds"]) + int(self.break_seconds)
            else:
                window_active = int(base["active_seconds"])
                window_idle = int(base["idle_seconds"])
                window_away = int(base["away_seconds"])
                window_break = int(base["break_seconds"])
            window_elapsed = window_active + window_idle + window_away

            return {
                "state": self.state,
                "session_uuid": self.session_uuid,
                "started_at": self.started_at,
                "elapsed": elapsed,
                "active_seconds": self.active_seconds,
                "idle_seconds": self.idle_seconds,
                "away_seconds": self.away_seconds,
                "break_seconds": self.break_seconds,
                "window_start": window_start,
                "window_end": window_end,
                "window_elapsed": window_elapsed,
                "window_active_seconds": window_active,
                "window_idle_seconds": window_idle,
                "window_away_seconds": window_away,
                "window_break_seconds": window_break,
                "away": self.away,
                "idle_age": idle_age,
                "is_idle": (
                    not self.away
                    and self._idle_time_enabled()
                    and idle_age > config.IDLE_THRESHOLD_SECONDS
                ),
                "screenshot_count": self.screenshot_count,
                "next_screenshot_at": self.next_screenshot_at,
                "break_type": self.break_type,
                "break_ends_at": self.break_ends_at,
                "schedule": schedule_status(now),
            }

    @staticmethod
    def _device_name() -> str:
        import platform

        return f"{platform.node() or 'Windows PC'} · {platform.system()}"
