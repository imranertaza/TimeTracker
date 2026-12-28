# Office Time Tracker API

Base URL (local demo):

```
http://127.0.0.1:8000/api/v1
```

All authenticated requests need:

```http
Authorization: Bearer <token>
Accept: application/json
X-Device-Id: <stable desktop device id>
```

Timestamps are ISO 8601. The server stores UTC and applies Asia/Dhaka rules for office windows and reports.

---

## 1. Login

```http
POST /auth/login
Content-Type: application/json
```

```json
{
  "email": "staff@officetracker.test",
  "password": "Staff@12345",
  "device_name": "OFFICE-PC-01",
  "device_id": "9f2c5a4e-4d2f-4c9d-9a52-0d6b8c7e1f30"
}
```

Response `200`:

```json
{
  "message": "Login successful.",
  "token": "80-character-token",
  "user": {
    "id": 2,
    "name": "Demo Staff",
    "email": "staff@officetracker.test",
    "role": "staff",
    "timezone": "Asia/Dhaka"
  },
  "server_time": "2026-11-09T16:00:00+06:00",
  "schedule": {
    "timezone": "Asia/Dhaka",
    "windows": [
      {"start": "09:00", "end": "13:15", "start_minutes": 540, "end_minutes": 795},
      {"start": "14:15", "end": "18:30", "start_minutes": 855, "end_minutes": 1110}
    ],
    "idle_threshold_minutes": 5,
    "stop_after_minutes": 0,
    "screenshot_interval_minutes": 10,
    "breaks": {
      "asor": {"label": "Asor Namaz", "minutes": 20},
      "johor": {"label": "Johor Namaz", "minutes": 20},
      "maghrib": {"label": "Maghrib Namaz", "minutes": 15},
      "toilet": {"label": "Toilet Break", "minutes": 15}
    },
    "status": {
      "is_open": true,
      "window": {"start": "09:00", "end": "13:15"},
      "starts_at": "2026-11-09 09:00",
      "ends_at": "2026-11-09 13:15",
      "next_start": null
    }
  }
}
```

Each account can use the desktop app on only one device at a time. While the
currently logged-in PC is online, a login attempt from a different `device_id`
is rejected with `409` and `{"code": "device_conflict", "message": "..."}`.
Logging in again from the same `device_id` rotates the token. If the previous
PC has been offline for more than 2 minutes (closed/crashed), a new device may
take over; the old token is revoked and the old tracker stops tracking and
returns to the login screen on its next request.

Desktop API requests must send the same `device_id` in the `X-Device-Id`
header. A token used without the matching header is rejected with `401` and
`{"code": "device_replaced", "message": "..."}`. Web panel logins are not
affected by this restriction.

The `schedule` object is per user. If an admin has set a custom office time for
this staff member, `schedule.windows` contains those custom windows. Otherwise
it contains the global office windows. The screenshot interval comes from the
global office settings.

`idle_threshold_minutes` and `stop_after_minutes` are two independent timers
measured from the last keyboard or mouse input.

- `idle_threshold_minutes`: after this many minutes without input, time is
  recorded as idle. `0` disables idle time.
- `stop_after_minutes`: after this many minutes without input, the session is
  stopped automatically. `0` disables the automatic stop.

The stop timer always has priority. When both are enabled and the idle timer is
shorter, the time between them is idle and the session stops at the stop timer.
When the stop timer is equal to or shorter than the idle timer, the session
stops without recording any idle time.

The inactivity timers and every break allowance are global unless that staff
member has a per-staff override. A `null` per-staff value inherits the global
setting, `0` disables an inactivity timer for the staff member, and a positive
number overrides it. Overridden values appear in the same `schedule` fields for
that staff member's token.

---

## 2. Validate token / get schedule

```http
GET /auth/me
```

Response:

```json
{
  "user": {...},
  "server_time": "2026-11-09T16:00:00+06:00",
  "schedule": {...},
  "current_session": null
}
```

---

## 3. Logout

```http
POST /auth/logout
```

Revokes the current token.

---

## 4. Live settings (global + custom staff schedule)

```http
GET /settings
GET /settings?since={version}
```

The desktop app calls this endpoint every couple of seconds with the version it
already knows. The server answers with a small payload and only sends the full
schedule when the version changed, so an admin change in the panel reaches
every running tracker within seconds.

Response when nothing changed:

```json
{
  "version": "6f1c0d5a2b9e4c7f8a1d3e5b7c9d0f21",
  "changed": false,
  "server_time": "2026-11-09T16:00:00+06:00"
}
```

Response when the admin changed the global office settings or this staff
member's custom office time:

```json
{
  "version": "a91f7c2e4b8d6f0a3c5e7b9d1f3a5c7e",
  "changed": true,
  "schedule": {
    "timezone": "Asia/Dhaka",
    "windows": [
      {"start": "01:00", "end": "06:58", "start_minutes": 60, "end_minutes": 418},
      {"start": "14:15", "end": "18:30", "start_minutes": 855, "end_minutes": 1110}
    ],
    "idle_threshold_minutes": 5,
    "stop_after_minutes": 0,
    "screenshot_interval_minutes": 10,
    "breaks": {
      "asor": {"label": "Asor Namaz", "minutes": 20},
      "johor": {"label": "Johor Namaz", "minutes": 20},
      "maghrib": {"label": "Maghrib Namaz", "minutes": 15},
      "toilet": {"label": "Toilet Break", "minutes": 15}
    },
    "status": {
      "is_open": true,
      "window": {"start": "01:00", "end": "06:58"},
      "starts_at": "2026-11-09 01:00",
      "ends_at": "2026-11-09 06:58",
      "next_start": null
    }
  },
  "server_time": "2026-11-09T16:00:00+06:00"
}
```

The `version` is a fingerprint of the global office settings **and** the
staff member's own overrides (custom office schedule, idle/stop timers and break
allowances). A global change produces a new version for every user; a per-staff
change only produces a new version for that staff member.

---

## 5. Start a session

```http
POST /sessions/start
Content-Type: application/json
```

```json
{
  "uuid": "0e5b7c96-8a7a-4e29-a62b-97b85d6e5b84",
  "started_at": "2026-11-09T04:00:00Z",
  "device_name": "OFFICE-PC-01"
}
```

- `started_at` must fall inside the staff member's office windows (global or custom) in Asia/Dhaka.
- The client generates the UUID, so offline sessions can be retried idempotently.
- Any older open session is closed at the new start time.
- Returns `422` outside office hours.

Response `201`:

```json
{
  "message": "Session started.",
  "session": {
    "uuid": "0e5b7c96-8a7a-4e29-a62b-97b85d6e5b84",
    "started_at": "2026-11-09T04:00:00+00:00",
    "ended_at": null,
    "status": "running",
    "away": false,
    "active_seconds": 0,
    "idle_seconds": 0,
    "away_seconds": 0,
    "break_seconds": 0
  },
  "schedule": {...}
}
```

---

## 6. Sync minute activity and breaks

```http
POST /sessions/{uuid}/sync
Content-Type: application/json
```

```json
{
  "status": "running",
  "away": true,
  "activity": [
    {
      "minute_start": "2026-11-09T04:00:00Z",
      "keystrokes": 35,
      "clicks": 7,
      "active_seconds": 60,
      "idle_seconds": 0,
      "away_seconds": 0,
      "is_idle": false
    },
    {
      "minute_start": "2026-11-09T04:01:00Z",
      "keystrokes": 0,
      "clicks": 0,
      "active_seconds": 0,
      "idle_seconds": 60,
      "away_seconds": 0,
      "is_idle": true
    }
  ],
  "breaks": [
    {
      "uuid": "7b30d28a-b5f4-4f3e-a6e4-86af03e43811",
      "type": "asor",
      "started_at": "2026-11-09T04:05:00Z",
      "ended_at": "2026-11-09T04:25:00Z",
      "duration_seconds": 1200,
      "completed": true
    }
  ]
}
```

Notes:

- Activity rows are idempotent per `(session, minute_start)`.
- `active_seconds`, `idle_seconds` and `away_seconds` are capped at 60. The three
  categories are mutually exclusive; `away_seconds` is used while the staff
  member has enabled **Working away from PC**.
- `away` is the live away state of the session. The server clears it on stop and
  when a break starts.
- Break `type` is `asor`, `johor`, `maghrib` or `toilet`.
- Break duration is capped at the configured allowance (Asor 1200 seconds, Johor 1200 seconds, Maghrib 900 seconds, toilet 900 seconds by default, or the staff member's override).
- The server recalculates session totals from all activity and break rows.

Response:

```json
{
  "message": "Session synced.",
  "session": {
    "uuid": "...",
    "status": "running",
    "away": true,
    "active_seconds": 60,
    "idle_seconds": 60,
    "away_seconds": 0,
    "break_seconds": 1200
  },
  "server_time": "2026-11-09T16:30:00+06:00"
}
```

---

## 7. Stop a session

```http
POST /sessions/{uuid}/stop
Content-Type: application/json
```

```json
{
  "ended_at": "2026-11-09T05:30:00Z"
}
```

Any open break is closed and capped at its allowance.

---

## 8. Current open session

```http
GET /sessions/current
```

Returns the current `running` or `paused` session, or `null`.

---

## 9. Namaz breaks

### Start

```http
POST /breaks/start
Content-Type: application/json
```

```json
{
  "uuid": "7b30d28a-b5f4-4f3e-a6e4-86af03e43811",
  "session_uuid": "0e5b7c96-8a7a-4e29-a62b-97b85d6e5b84",
  "type": "asor",
  "started_at": "2026-11-09T04:05:00Z"
}
```

`type` is `asor`, `johor`, `maghrib` or `toilet`. The session status becomes `paused`.

### End

```http
POST /breaks/{uuid}/end
Content-Type: application/json
```

```json
{
  "ended_at": "2026-11-09T04:25:00Z"
}
```

The actual duration is capped at the configured allowance. If the break is ended
after its allowance has already run out, the work session is stopped instead of
resuming tracking.

---

## 10. Upload a screenshot

```http
POST /screenshots
Content-Type: multipart/form-data
```

Fields:

| Field | Type | Description |
|---|---|---|
| `session_uuid` | text | Work session UUID |
| `taken_at` | text | ISO timestamp |
| `screenshot` | file | JPG, PNG or WebP, max 10 MB |

Response `201`:

```json
{
  "message": "Screenshot uploaded.",
  "screenshot": {
    "id": 12,
    "taken_at": "2026-11-09T04:03:00+00:00",
    "url": "http://127.0.0.1:8000/screenshots/12"
  }
}
```

The screenshot URL requires an authenticated web session; staff can only see their own, admins can see all.

---

## 11. Error format

Validation errors return `422`:

```json
{
  "message": "Tracking can only start between 09:00-13:15 or 14:15-18:30 Bangladesh time.",
  "errors": {
    "started_at": [
      "Tracking can only start between 09:00-13:15 or 14:15-18:30 Bangladesh time."
    ]
  }
}
```

Authentication errors return `401`:

```json
{
  "message": "Invalid or expired authentication token."
}
```
