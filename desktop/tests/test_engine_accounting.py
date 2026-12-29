"""Self running checks for the desktop time accounting.

Run with:  python desktop/tests/test_engine_accounting.py
"""
from __future__ import annotations

import os
import sys
import tempfile
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

DESKTOP_DIR = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(DESKTOP_DIR))

os.environ.setdefault("OTT_DATA_DIR", tempfile.mkdtemp(prefix="ott-engine-test-"))

from api_client import ApiClient  # noqa: E402
from config import dhaka_now, format_duration, iso_utc, minute_iso, to_utc, utc_now  # noqa: E402
from database import Database  # noqa: E402
from engine import TrackingEngine  # noqa: E402
import config as config_module  # noqa: E402
import engine as engine_module  # noqa: E402

FAILURES: list[str] = []


def check(label: str, actual, expected, tolerance: float = 0) -> None:
    if isinstance(expected, (int, float)) and isinstance(actual, (int, float)):
        ok = abs(actual - expected) <= tolerance
    else:
        ok = actual == expected
    print(f"{'PASS' if ok else 'FAIL'}  {label}: {actual!r}" + ("" if ok else f" (expected {expected!r})"))
    if not ok:
        FAILURES.append(label)


def test_durations_keep_their_seconds() -> None:
    print("\n-- duration formatting --")
    check("258 seconds", format_duration(258), "4m 18s")
    check("45 seconds", format_duration(45), "45s")
    check("0 seconds", format_duration(0), "0s")
    check("60 seconds", format_duration(60), "1m")
    check("3600 seconds", format_duration(3600), "1h 00m")
    check("3678 seconds", format_duration(3678), "1h 01m 18s")
    check("clock format", format_duration(258, clock=True), "00:04:18")


def test_engine_counts_the_wall_clock() -> None:
    print("\n-- engine time accounting --")
    db = Database()
    engine = TrackingEngine(db)
    engine.state = "running"
    engine.session_uuid = "accounting-check"
    engine._current_minute = None
    engine._minutes.clear()

    base = datetime(2026, 11, 11, 2, 20, 40, tzinfo=timezone.utc)
    wall = base

    # Normal one second ticks with two stalls. The old engine capped every
    # tick at two seconds and silently lost the rest.
    pattern = [1.0] * 40 + [3.0] + [1.0] * 40 + [5.0] + [1.0] * 40

    for step in pattern:
        wall = wall + timedelta(seconds=step)
        engine._last_tick = time.monotonic() - step
        engine._last_tick_wall = wall - timedelta(seconds=step)
        engine._account_time(wall)
        engine._flush_finished_minutes()

    wall = wall + timedelta(seconds=0.5)
    engine._last_tick = time.monotonic() - 0.5
    engine._last_tick_wall = wall - timedelta(seconds=0.5)
    engine._account_time(wall)
    engine._flush_finished_minutes()
    engine._persist_current_locked(wall, force=True)

    elapsed = (wall - base).total_seconds()
    tracked = engine.active_seconds + engine.idle_seconds
    rows = db.recent_activity("accounting-check", 100)
    row_total = sum(int(row["active_seconds"]) + int(row["idle_seconds"]) for row in rows)
    over_60 = [
        row["minute_start"]
        for row in rows
        if int(row["active_seconds"]) + int(row["idle_seconds"]) > 60
    ]

    check("wall clock is counted", tracked, elapsed, tolerance=1.0)
    check("stored minutes match the counter", row_total, tracked)
    check("no minute holds more than 60 seconds", over_60, [])
    check(
        "minutes are split on the real boundaries",
        sorted(int(row["active_seconds"]) + int(row["idle_seconds"]) for row in rows),
        [20, 48, 60],
    )

    db.close()


def test_one_physical_click_is_counted_once() -> None:
    print("\n-- mouse click counting --")
    db = Database()
    engine = TrackingEngine(db)
    engine.state = "running"
    engine.session_uuid = "click-check"
    engine._minutes.clear()
    engine._current_minute = minute_iso(utc_now())
    engine._minutes[engine._current_minute] = engine._blank_minute()

    # The Windows listener reports a press and a release for one click.
    engine._on_click(0, 0, "left", True)
    engine._on_click(0, 0, "left", False)

    clicks = sum(int(row["clicks"]) for row in engine._minutes.values())
    check("one physical click counted once", clicks, 1)
    db.close()


def test_break_allowance_expiry_stops_tracking() -> None:
    print("\n-- break allowance expiry --")
    db = Database()
    engine = TrackingEngine(db)
    now = utc_now()

    def prime_break(session_uuid: str, break_uuid: str, break_type: str, minutes_ago: int, ends_in: int) -> None:
        db.create_session(session_uuid, iso_utc(now), "test-pc")
        db.add_break(break_uuid, session_uuid, break_type, iso_utc(now - timedelta(minutes=minutes_ago)))
        with engine._lock:
            engine.state = "on_break"
            engine.session_uuid = session_uuid
            engine.started_at = now
            engine.active_seconds = 0
            engine.idle_seconds = 0
            engine.break_seconds = 0
            engine.break_uuid = break_uuid
            engine.break_type = break_type
            engine.break_started_at = now - timedelta(minutes=minutes_ago)
            engine.break_planned_seconds = 15 * 60
            engine.break_ends_at = now + timedelta(seconds=ends_in)
            engine._current_minute = minute_iso(now)
            engine._minutes.clear()
            engine._minutes[engine._current_minute] = engine._blank_minute()
            engine._last_tick = time.monotonic()
            engine._last_tick_wall = now

    # A break that ended before its allowance lets tracking continue.
    prime_break("break-in-time", "break-in-time-uuid", "asor", minutes_ago=5, ends_in=600)
    engine.end_break()
    check("early return keeps tracking", engine.state, "running")
    check("early return leaves session open", db.get_session("break-in-time")["status"], "running")
    engine.stop_session("test cleanup")

    # A break that runs past its allowance stops tracking automatically.
    prime_break("break-overdue", "break-overdue-uuid", "toilet", minutes_ago=20, ends_in=-5)
    engine.tick()
    check("overdue break stops tracking", engine.state, "idle")
    check("overdue break stops the session", db.get_session("break-overdue")["status"], "stopped")
    check(
        "break duration is capped at the allowance",
        int(db.get_session("break-overdue")["break_seconds"]),
        900,
    )

    db.close()


def test_inactivity_timers_and_stop_priority() -> None:
    print("\n-- inactivity timers --")
    db = Database()
    engine = TrackingEngine(db)
    now = utc_now()

    class NoIdle:
        def seconds(self):
            return None

    original_window_check = engine_module.is_within_work_window
    original_idle = config_module.IDLE_THRESHOLD_SECONDS
    original_stop = config_module.STOP_AFTER_SECONDS
    engine_module.is_within_work_window = lambda at=None: True
    engine._win_idle = NoIdle()

    def prime(session_uuid: str, idle_minutes: int) -> None:
        db.create_session(session_uuid, iso_utc(now - timedelta(minutes=10)), "test-pc")
        with engine._lock:
            engine.state = "running"
            engine.session_uuid = session_uuid
            engine.started_at = now - timedelta(minutes=10)
            engine.ended_at = None
            engine.active_seconds = 0
            engine.idle_seconds = 0
            engine.break_seconds = 0
            engine._current_minute = minute_iso(now)
            engine._minutes.clear()
            engine._minutes[engine._current_minute] = engine._blank_minute()
            engine._last_tick = time.monotonic() - 2
            engine._last_tick_wall = now - timedelta(seconds=2)
            engine._partial_second = 0.0
            engine._last_input = now - timedelta(minutes=idle_minutes)

    def configure(idle_minutes: int, stop_minutes: int) -> None:
        config_module.IDLE_THRESHOLD_SECONDS = idle_minutes * 60
        config_module.STOP_AFTER_SECONDS = stop_minutes * 60

    try:
        # idle 2, stop 4: idle time starts at 2 minutes and the session stops
        # at 4 minutes.
        configure(2, 4)
        prime("timers-idle-between", idle_minutes=3)
        engine.tick()
        check("idle between timers keeps tracking", engine.state, "running")
        check("idle between timers is recorded", engine.idle_seconds > 0, True)
        engine.stop_session("test cleanup")

        prime("timers-idle-then-stop", idle_minutes=5)
        engine.tick()
        check("stop timer stops the session", engine.state, "idle")
        check(
            "stop timer closes the session",
            db.get_session("timers-idle-then-stop")["status"],
            "stopped",
        )

        # idle 4, stop 2: stop wins, so no idle time is ever recorded.
        configure(4, 2)
        prime("timers-stop-early", idle_minutes=1)
        engine.tick()
        check("stop priority keeps early input active", engine.state, "running")
        check("stop priority records active time", engine.active_seconds > 0, True)
        check("stop priority records no idle time", engine.idle_seconds, 0)
        engine.stop_session("test cleanup")

        prime("timers-stop-before-idle", idle_minutes=3)
        engine.tick()
        check("earlier stop timer stops the session", engine.state, "idle")
        check("earlier stop timer records no idle time", engine.idle_seconds, 0)

        # idle 2, stop 2: equal timers stop without idle time.
        configure(2, 2)
        prime("timers-stop-equal", idle_minutes=3)
        engine.tick()
        check("equal timers stop the session", engine.state, "idle")
        check("equal timers record no idle time", engine.idle_seconds, 0)

        # idle 2, stop 0: idle works and tracking never auto-stops.
        configure(2, 0)
        prime("timers-idle-only", idle_minutes=30)
        engine.tick()
        check("idle only keeps tracking", engine.state, "running")
        check("idle only records idle time", engine.idle_seconds > 0, True)
        engine.stop_session("test cleanup")

        # idle 0, stop 4: no idle time, tracking stops at 4 minutes.
        configure(0, 4)
        prime("timers-stop-only", idle_minutes=3)
        engine.tick()
        check("stop only records active time", engine.active_seconds > 0, True)
        check("stop only records no idle time", engine.idle_seconds, 0)
        engine.stop_session("test cleanup")

        prime("timers-stop-only-late", idle_minutes=5)
        engine.tick()
        check("stop only stops at its timer", engine.state, "idle")
        check("stop only never records idle time", engine.idle_seconds, 0)

        # idle 0, stop 0: both timers disabled.
        configure(0, 0)
        prime("timers-disabled", idle_minutes=30)
        engine.tick()
        check("disabled timers keep tracking", engine.state, "running")
        check("disabled timers record active time", engine.active_seconds > 0, True)
        check("disabled timers record no idle time", engine.idle_seconds, 0)
        engine.stop_session("test cleanup")
    finally:
        engine_module.is_within_work_window = original_window_check
        config_module.IDLE_THRESHOLD_SECONDS = original_idle
        config_module.STOP_AFTER_SECONDS = original_stop
        db.close()


def test_restart_keeps_an_open_break_paused() -> None:
    print("\n-- restart during break --")
    db = Database()
    engine = TrackingEngine(db)
    now = utc_now()

    original_window_check = engine_module.is_within_work_window
    engine_module.is_within_work_window = lambda at=None: True
    try:
        # The break is still inside its allowance: keep the session paused.
        db.create_session("resume-open-break", iso_utc(now - timedelta(minutes=5)), "test-pc")
        db.add_break(
            "resume-open-break-uuid",
            "resume-open-break",
            "toilet",
            iso_utc(now - timedelta(minutes=2)),
        )
        check("open break is recovered", engine.resume_if_possible(), True)
        check("open break keeps the engine paused", engine.state, "on_break")
        check("open break keeps the session paused", db.get_session("resume-open-break")["status"], "paused")
        check("open break keeps its type", engine.break_type, "toilet")
        engine.stop_session("test cleanup")

        # The allowance ran out while the app was closed: stay stopped.
        db.create_session("resume-expired-break", iso_utc(now - timedelta(minutes=25)), "test-pc")
        db.add_break(
            "resume-expired-break-uuid",
            "resume-expired-break",
            "asor",
            iso_utc(now - timedelta(minutes=21)),
        )
        check("expired break is not resumed", engine.resume_if_possible(), False)
        row = db.get_session("resume-expired-break")
        check("expired break leaves tracking stopped", row["status"], "stopped")
        check("expired break time is recorded and capped", int(row["break_seconds"]), 1200)
    finally:
        engine_module.is_within_work_window = original_window_check
        db.close()


def test_away_time_is_billed_from_the_wall_clock() -> None:
    print("\n-- away time accounting --")
    db = Database()
    engine = TrackingEngine(db)
    base = datetime(2026, 11, 11, 3, 0, 0, tzinfo=timezone.utc)  # 09:00 Dhaka

    with engine._lock:
        engine.state = "running"
        engine.session_uuid = "away-accounting"
        engine.started_at = base - timedelta(minutes=5)
        engine.away = True
        engine._current_minute = minute_iso(base)
        engine._minutes.clear()
        engine._last_tick = time.monotonic() - 130
        engine._last_tick_wall = base

    engine._account_time(base + timedelta(seconds=130))
    engine._flush_finished_minutes()
    engine._persist_current_locked(base + timedelta(seconds=130), force=True)

    rows = db.recent_activity("away-accounting", 100)
    check("away seconds counted", engine.away_seconds, 130)
    check("active time stays zero while away", engine.active_seconds, 0)
    check("idle time stays zero while away", engine.idle_seconds, 0)
    check(
        "stored away minutes match the counter",
        sum(int(row["away_seconds"]) for row in rows),
        130,
    )
    check(
        "no away minute holds more than 60 seconds",
        [row["minute_start"] for row in rows if int(row["away_seconds"]) > 60],
        [],
    )
    check(
        "away minutes split on real boundaries",
        sorted(int(row["away_seconds"]) for row in rows),
        [10, 60, 60],
    )
    db.close()


def test_away_mode_bypasses_inactivity_stop() -> None:
    print("\n-- away mode and auto-stop --")
    db = Database()
    engine = TrackingEngine(db)
    now = utc_now()

    class NoIdle:
        def seconds(self):
            return None

    original_window_check = engine_module.is_within_work_window
    original_now = engine_module.utc_now
    original_idle = config_module.IDLE_THRESHOLD_SECONDS
    original_stop = config_module.STOP_AFTER_SECONDS
    engine_module.is_within_work_window = lambda at=None: True
    engine_module.utc_now = lambda: now
    engine._win_idle = NoIdle()
    engine._is_work_second = lambda moment: True
    config_module.IDLE_THRESHOLD_SECONDS = 30 * 60
    config_module.STOP_AFTER_SECONDS = 60 * 60

    try:
        db.create_session("away-stop-check", iso_utc(now), "test-pc")
        with engine._lock:
            engine.state = "running"
            engine.session_uuid = "away-stop-check"
            engine.started_at = now - timedelta(minutes=5)
            engine._current_minute = minute_iso(now)
            engine._minutes.clear()
            engine._last_tick = time.monotonic()
            engine._last_tick_wall = now
            engine._partial_second = 0.0
            # The last input is far in the past, which would normally stop us.
            engine._last_input = now - timedelta(minutes=30)

        check("away mode turns on", engine.set_away(True), True)
        with engine._lock:
            engine._last_tick = time.monotonic() - 2
            engine._last_tick_wall = now - timedelta(seconds=2)
        engine.tick()
        check("away bypasses the stop timer", engine.state, "running")
        check("away tick is recorded", engine.away_seconds >= 2, True)
        check("screenshots are paused", engine.next_screenshot_at, None)

        check("away mode turns off", engine.set_away(False), True)
        check("returning keeps tracking", engine.state, "running")
        with engine._lock:
            engine._last_input = utc_now() - timedelta(minutes=30)
        engine.tick()
        check("idle timer restarts after returning", engine.state, "running")
        check("away flag is cleared", engine.away, False)
        check("away state is synced locally", bool(db.get_session("away-stop-check")["away"]), False)
    finally:
        engine_module.is_within_work_window = original_window_check
        engine_module.utc_now = original_now
        config_module.IDLE_THRESHOLD_SECONDS = original_idle
        config_module.STOP_AFTER_SECONDS = original_stop
        engine.stop_session("test cleanup")
        db.close()


def test_restart_recovers_away_time() -> None:
    print("\n-- restart during away mode --")
    db = Database()
    engine = TrackingEngine(db)
    local_date = dhaka_now().date()
    local_start = datetime.combine(local_date, datetime.min.time().replace(hour=10), tzinfo=config_module.DHAKA_TZ)
    fixed_now = local_start + timedelta(minutes=30)
    started = to_utc(local_start)
    now = to_utc(fixed_now)

    original_window_check = engine_module.is_within_work_window
    original_now = engine_module.utc_now
    engine_module.is_within_work_window = lambda at=None: True
    engine_module.utc_now = lambda: now
    try:
        db.create_session("resume-away", iso_utc(started), "test-pc")
        db.update_session("resume-away", away=1)
        with db._lock, db.connection:
            db.connection.execute(
                "UPDATE sessions SET updated_at = ? WHERE uuid = ?",
                (iso_utc(started), "resume-away"),
            )

        check("away session is resumed", engine.resume_if_possible(), True)
        check("engine restores away mode", engine.away, True)
        check("gap is billed as away time", engine.away_seconds, 1800)
        check(
            "stored away seconds are restored",
            int(db.get_session("resume-away")["away_seconds"]),
            1800,
        )
        check("no screenshots are scheduled while away", engine.next_screenshot_at, None)
        engine.stop_session("test cleanup")
    finally:
        engine_module.is_within_work_window = original_window_check
        engine_module.utc_now = original_now
        db.close()


def test_sync_payload_includes_away_fields() -> None:
    print("\n-- sync payload --")
    captured: dict = {}

    class StubApi(ApiClient):
        def _request(self, method: str, path: str, payload: dict | None = None) -> dict:
            captured.update(method=method, path=path, payload=payload or {})
            return {}

    StubApi("http://example.test").sync_session(
        "session-uuid",
        "running",
        [{"minute_start": "2026-11-11T03:00:00Z", "away_seconds": 60}],
        [],
        away=True,
    )
    payload = captured["payload"]
    check("sync sends the live away flag", payload.get("away"), True)
    check(
        "sync sends per-minute away seconds",
        payload["activity"][0].get("away_seconds"),
        60,
    )


def test_idle_stops_and_active_resumes_on_input() -> None:
    print("\n-- idle / active switching --")
    from types import SimpleNamespace

    db = Database()
    engine = TrackingEngine(db)
    start = datetime(2026, 11, 11, 4, 0, 0, tzinfo=timezone.utc)

    class Clock:
        def __init__(self):
            self.t = start
            self.mono = 1000.0

        def utc_now(self):
            return self.t

        def monotonic(self):
            return self.mono

        def advance(self, seconds: float) -> None:
            self.t = self.t + timedelta(seconds=seconds)
            self.mono += seconds

    clock = Clock()

    class StubWindowsIdle:
        """Simulates the OS last-input timer resetting on a real click/key."""

        def __init__(self):
            self.last_input = start

        def seconds(self):
            return max(0.0, (clock.t - self.last_input).total_seconds())

        def press(self):
            self.last_input = clock.t

    original_window_check = engine_module.is_within_work_window
    original_now = engine_module.utc_now
    original_time = engine_module.time
    original_idle = config_module.IDLE_THRESHOLD_SECONDS
    original_stop = config_module.STOP_AFTER_SECONDS
    engine_module.is_within_work_window = lambda at=None: True
    engine_module.utc_now = clock.utc_now
    engine_module.time = SimpleNamespace(monotonic=clock.monotonic)
    engine._win_idle = StubWindowsIdle()
    config_module.IDLE_THRESHOLD_SECONDS = 2
    config_module.STOP_AFTER_SECONDS = 0

    try:
        db.create_session("idle-toggle", iso_utc(start), "test-pc")
        with engine._lock:
            engine.state = "running"
            engine.session_uuid = "idle-toggle"
            engine.started_at = start
            engine.ended_at = None
            engine.active_seconds = 0
            engine.idle_seconds = 0
            engine.away_seconds = 0
            engine.break_seconds = 0
            engine._current_minute = minute_iso(start)
            engine._minutes.clear()
            engine._minutes[engine._current_minute] = engine._blank_minute()
            engine._last_tick = clock.mono
            engine._last_tick_wall = start
            engine._partial_second = 0.0
            engine._last_input = start
            engine.next_screenshot_at = None

        # 2s active, then 2s idle.
        for _ in range(4):
            clock.advance(1)
            engine.tick()
        check("active starts", engine.active_seconds, 2)
        check("idle starts after threshold", engine.idle_seconds, 2)
        check("snapshot reports idle", engine.snapshot()["is_idle"], True)

        # OS-level input with no pynput hook callback must end idle.
        clock.advance(1)
        engine._win_idle.press()
        engine.tick()
        active_before = engine.active_seconds
        idle_before = engine.idle_seconds
        check("input ends idle in snapshot", engine.snapshot()["is_idle"], False)
        clock.advance(1)
        engine.tick()
        check("active time resumes after input", engine.active_seconds, active_before + 1)
        check("idle time stops after input", engine.idle_seconds, idle_before)

        # Stay active for one more second, then go idle again.
        clock.advance(1)
        engine.tick()
        active_peak = engine.active_seconds
        idle_peak = engine.idle_seconds
        clock.advance(1)
        engine.tick()
        clock.advance(1)
        engine.tick()
        check("active time stops when idle again", engine.active_seconds, active_peak)
        check("idle time resumes after threshold", engine.idle_seconds, idle_peak + 2)

        # A hook key press also switches idle back to active.
        clock.advance(1)
        engine.record_key()
        idle_before_key = engine.idle_seconds
        active_before_key = engine.active_seconds
        clock.advance(1)
        engine.tick()
        check("keypress stops idle", engine.idle_seconds, idle_before_key)
        check("keypress restarts active", engine.active_seconds, active_before_key + 1)
    finally:
        engine_module.is_within_work_window = original_window_check
        engine_module.utc_now = original_now
        engine_module.time = original_time
        config_module.IDLE_THRESHOLD_SECONDS = original_idle
        config_module.STOP_AFTER_SECONDS = original_stop
        engine.stop_session("test cleanup")
        db.close()


def test_door_opening_api_calls() -> None:
    print("\n-- door-open api --")
    captured: list[tuple] = []

    class StubApi(ApiClient):
        def _request(self, method: str, path: str, payload: dict | None = None) -> dict:
            captured.append((method, path, payload or {}))
            return {}

    api = StubApi("http://example.test")
    api.claim_door_opening()
    api.door_opening_today()

    check("claim uses the claim endpoint", captured[0][:2], ("POST", "door-openings/claim"))
    check("today uses the today endpoint", captured[1][:2], ("GET", "door-openings/today"))


def test_auto_stop_events_are_recorded() -> None:
    print("\n-- auto-stop alerts --")
    db = Database()
    engine = TrackingEngine(db)
    now = utc_now()

    class NoIdle:
        def seconds(self):
            return None

    original_window_check = engine_module.is_within_work_window
    original_idle = config_module.IDLE_THRESHOLD_SECONDS
    original_stop = config_module.STOP_AFTER_SECONDS
    engine_module.is_within_work_window = lambda at=None: True
    engine._win_idle = NoIdle()
    config_module.IDLE_THRESHOLD_SECONDS = 0
    config_module.STOP_AFTER_SECONDS = 60

    try:
        # Inactivity timeout records an alert event with the saved totals.
        db.create_session("alerts-inactivity", iso_utc(now), "test-pc")
        with engine._lock:
            engine.state = "running"
            engine.session_uuid = "alerts-inactivity"
            engine.started_at = now - timedelta(minutes=5)
            engine.ended_at = None
            engine.active_seconds = 0
            engine.idle_seconds = 0
            engine.away_seconds = 0
            engine.break_seconds = 0
            engine.away = False
            engine._current_minute = minute_iso(now)
            engine._minutes.clear()
            engine._minutes[engine._current_minute] = engine._blank_minute()
            engine._last_tick = time.monotonic() - 2
            engine._last_tick_wall = now - timedelta(seconds=2)
            engine._partial_second = 0.0
            engine._last_input = now - timedelta(minutes=5)
        engine.tick()
        events = engine.consume_auto_stops()
        check("inactivity emits one alert event", len(events), 1)
        check(
            "inactivity alert reason",
            events[0]["reason"] if events else None,
            "Inactivity timeout",
        )
        check("alert event carries saved totals", "active_seconds" in (events[0] if events else {}), True)
        check("alert events are consumed once", engine.consume_auto_stops(), [])

        # Manual stop does not create an auto-stop alert.
        check("session starts for manual stop", engine.start_session(), True)
        engine.stop_session()
        check("manual stop emits no alert", engine.consume_auto_stops(), [])

        # Break allowance expiry records an alert event.
        check("session starts for break test", engine.start_session(), True)
        check("break starts", engine.start_break("toilet"), True)
        with engine._lock:
            engine.break_ends_at = utc_now() - timedelta(seconds=1)
        engine.tick()
        events = engine.consume_auto_stops()
        check(
            "break expiry alert reason",
            events[0]["reason"] if events else None,
            "Break allowance ended",
        )

        # Office hours ending records an alert event.
        check("session starts for office hours test", engine.start_session(), True)
        engine_module.is_within_work_window = lambda at=None: False
        engine.tick()
        events = engine.consume_auto_stops()
        check(
            "office hours alert reason",
            events[0]["reason"] if events else None,
            "Office hours ended",
        )
    finally:
        engine_module.is_within_work_window = original_window_check
        config_module.IDLE_THRESHOLD_SECONDS = original_idle
        config_module.STOP_AFTER_SECONDS = original_stop
        db.close()


def test_window_session_totals_continue_across_start_stop() -> None:
    print("\n-- window session totals --")
    saved_windows = config_module.WORK_WINDOWS
    config_module.WORK_WINDOWS = (
        (config_module.time(9, 0), config_module.time(13, 15)),
        (config_module.time(14, 15), config_module.time(18, 30)),
    )
    try:
        morning = datetime(2026, 12, 27, 11, 0, tzinfo=config_module.DHAKA_TZ)
        between = datetime(2026, 12, 27, 13, 45, tzinfo=config_module.DHAKA_TZ)
        afternoon = datetime(2026, 12, 27, 15, 0, tzinfo=config_module.DHAKA_TZ)
        before = datetime(2026, 12, 27, 8, 0, tzinfo=config_module.DHAKA_TZ)
        w_start, w_end = config_module.window_session_bounds(morning)
        check("morning window bounds", (w_start.hour, w_start.minute, w_end.hour, w_end.minute), (9, 0, 13, 15))
        w_start, w_end = config_module.window_session_bounds(between)
        check("between windows keeps last window", (w_start.hour, w_start.minute, w_end.hour, w_end.minute), (9, 0, 13, 15))
        w_start, w_end = config_module.window_session_bounds(afternoon)
        check("afternoon window bounds", (w_start.hour, w_start.minute, w_end.hour, w_end.minute), (14, 15, 18, 30))
        w_start, w_end = config_module.window_session_bounds(before)
        check("before first window uses first window", (w_start.hour, w_start.minute, w_end.hour, w_end.minute), (9, 0, 13, 15))
    finally:
        config_module.WORK_WINDOWS = saved_windows

    db = Database(Path(tempfile.mkdtemp(prefix="ott-window-test-")) / "tracker.db")
    engine = TrackingEngine(db)
    original_window_check = engine_module.is_within_work_window
    engine_module.is_within_work_window = lambda at=None: True
    try:
        start, _end = config_module.window_session_bounds()
        db.create_session("window-prior", iso_utc(start + timedelta(seconds=60)), "test-pc")
        db.update_session(
            "window-prior",
            status="stopped",
            ended_at=iso_utc(start + timedelta(minutes=5)),
            active_seconds=120,
            idle_seconds=45,
            away_seconds=10,
            break_seconds=20,
        )

        snap = engine.snapshot()
        check("window prior active is shown while stopped", snap["window_active_seconds"], 120)
        check("window prior idle is shown while stopped", snap["window_idle_seconds"], 45)

        check("new session starts inside the same window", engine.start_session(), True)
        with engine._lock:
            engine.active_seconds = 30
            engine.idle_seconds = 15
        snap = engine.snapshot()
        check("window active continues across restart", snap["window_active_seconds"], 150)
        check("window idle continues across restart", snap["window_idle_seconds"], 60)
        check("current session active stays separate", snap["active_seconds"], 30)
        check("current session idle stays separate", snap["idle_seconds"], 15)

        engine.stop_session("test cleanup", account=False)
        snap = engine.snapshot()
        check("window totals stay after stop", snap["window_active_seconds"], 150)
        check("window idle stays after stop", snap["window_idle_seconds"], 60)
    finally:
        engine_module.is_within_work_window = original_window_check
        try:
            engine.stop_session("test cleanup")
        except Exception:
            pass
        db.close()


def test_workstation_lock_stops_tracking() -> None:
    print("\n-- workstation lock --")
    saved_windows = config_module.WORK_WINDOWS
    config_module.WORK_WINDOWS = (
        (config_module.time(0, 0), config_module.time(23, 59)),
    )
    db = Database(Path(tempfile.mkdtemp(prefix="ott-lock-test-")) / "tracker.db")
    engine = TrackingEngine(db)
    original_window_check = engine_module.is_within_work_window
    engine_module.is_within_work_window = lambda at=None: True

    class NoIdle:
        def seconds(self):
            return None

    engine._win_idle = NoIdle()
    try:
        check("session starts before lock", engine.start_session(), True)
        with engine._lock:
            engine.active_seconds = 45
            engine.idle_seconds = 10
        check("lock stops active session", engine.stop_for_workstation_lock(), True)
        snap = engine.snapshot()
        check("tracking is stopped after lock", snap["state"], "idle")
        check("no live session after lock", snap["session_uuid"], None)
        check("no open session row after lock", db.get_open_session(), None)
        events = engine.consume_auto_stops()
        check("lock emits one alert event", len(events), 1)
        check("lock alert reason", events[0]["reason"] if events else None, "Computer locked")
        check("saved active total includes time before lock", events[0]["active_seconds"] >= 45 if events else False, True)
        check("second lock while idle does nothing", engine.stop_for_workstation_lock(), False)
        check("no extra alert when already idle", engine.consume_auto_stops(), [])

        check("new session starts after unlock and Start", engine.start_session(), True)
        snap = engine.snapshot()
        check("window active continues after lock restart", snap["window_active_seconds"] >= 45, True)
        check("window idle continues after lock restart", snap["window_idle_seconds"] >= 10, True)

        # Locking during away mode keeps counting: working away from the PC.
        engine.set_away(True)
        check("lock does not stop away session", engine.stop_for_workstation_lock(), False)
        snap = engine.snapshot()
        check("away session stays running after lock", snap["state"], "running")
        check("away mode stays on after lock", snap["away"], True)
        check("away lock emits no alert", engine.consume_auto_stops(), [])
        engine.set_away(False)

        # Locking during a namaz/toilet break keeps the break running until
        # its allowance ends, which still stops tracking automatically.
        check("break starts before lock", engine.start_break("asor"), True)
        check("lock does not stop break session", engine.stop_for_workstation_lock(), False)
        snap = engine.snapshot()
        check("break stays paused after lock", snap["state"], "on_break")
        check("break lock emits no alert", engine.consume_auto_stops(), [])
        with engine._lock:
            engine.break_ends_at = utc_now() - timedelta(seconds=1)
        engine.tick()
        events = engine.consume_auto_stops()
        check(
            "break allowance still stops tracking after lock",
            events[0]["reason"] if events else None,
            "Break allowance ended",
        )
        check("break expiry leaves tracking stopped", engine.snapshot()["state"], "idle")
    finally:
        engine_module.is_within_work_window = original_window_check
        config_module.WORK_WINDOWS = saved_windows
        try:
            engine.stop_session("test cleanup")
        except Exception:
            pass
        db.close()


def test_restart_stops_active_session() -> None:
    print("\n-- restart while active --")
    db = Database(Path(tempfile.mkdtemp(prefix="ott-restart-test-")) / "tracker.db")
    engine = TrackingEngine(db)
    original_window_check = engine_module.is_within_work_window
    engine_module.is_within_work_window = lambda at=None: True
    try:
        now = utc_now()
        db.create_session("restart-active", iso_utc(now - timedelta(minutes=10)), "test-pc")
        db.update_session(
            "restart-active",
            active_seconds=240,
            idle_seconds=30,
            away_seconds=15,
            break_seconds=20,
        )
        last_saved = db.get_session("restart-active")["updated_at"]

        check("active open session is not auto-resumed", engine.resume_if_possible(), False)
        snap = engine.snapshot()
        check("tracking stays stopped after restart", snap["state"], "idle")
        check("no live session after restart", snap["session_uuid"], None)
        row = db.get_session("restart-active")
        check("open session is closed on restart", row["status"], "stopped")
        check("restart stop uses last saved time", row["ended_at"], last_saved)
        check("saved active total is kept", int(row["active_seconds"]), 240)
        check("window active total continues after restart", snap["window_active_seconds"], 240)

        events = engine.consume_auto_stops()
        check("restart emits one alert event", len(events), 1)
        check("restart alert reason", events[0]["reason"] if events else None, "Computer restarted")
        check("restart alert carries saved totals", events[0]["active_seconds"] if events else None, 240)

        check("session can still be started manually", engine.start_session(), True)
        engine.stop_session("test cleanup")
    finally:
        engine_module.is_within_work_window = original_window_check
        db.close()


if __name__ == "__main__":
    test_durations_keep_their_seconds()
    test_engine_counts_the_wall_clock()
    test_one_physical_click_is_counted_once()
    test_break_allowance_expiry_stops_tracking()
    test_inactivity_timers_and_stop_priority()
    test_restart_keeps_an_open_break_paused()
    test_away_time_is_billed_from_the_wall_clock()
    test_away_mode_bypasses_inactivity_stop()
    test_restart_recovers_away_time()
    test_sync_payload_includes_away_fields()
    test_idle_stops_and_active_resumes_on_input()
    test_auto_stop_events_are_recorded()
    test_window_session_totals_continue_across_start_stop()
    test_workstation_lock_stops_tracking()
    test_restart_stops_active_session()
    test_door_opening_api_calls()

    print()
    if FAILURES:
        print(f"{len(FAILURES)} check(s) failed: {', '.join(FAILURES)}")
        sys.exit(1)

    print("All checks passed.")
