# Office Time Tracker

A working office time-tracking system with a **Python desktop tracker**, a **Laravel web admin panel**, and a **secured REST API** connecting them.

Built for an office in **Dhaka, Bangladesh (Asia/Dhaka, UTC+6)**.

---

## 1. What is included

### Python desktop tracker (`desktop/`)

- Starts when Windows starts (optional auto-start shortcut, no admin rights required).
- Uses a bundled green clock-and-briefcase icon for the window, taskbar and startup shortcut.
- Staff sign in with the account created by the admin.
- **Start** button starts a work session. Tracking is blocked outside the office windows.
- **Work windows enforced in both the desktop app and the API.** Defaults are:
  - 09:00 AM – 01:15 PM
  - 02:15 PM – 06:30 PM
  - The admin can change the global windows or give any staff member a custom office time from the web panel.
  - Any number of windows can be added with **+ Add window** on the settings or staff form.
- Automatically stops the session when the current office window closes.
- **Computer lock:** when Windows is locked while a normal work session is active (Win+L or automatic lock), the session stops immediately. After unlocking, tracking stays stopped until the staff member presses **Start tracking** again; window-session totals continue from the saved sessions. Locking during **away mode** or a **namaz/toilet break** does not stop tracking: away time keeps counting, and a break stops automatically only when its allowance ends.
- **PC restart:** if the PC restarts while a normal work session is active, the open session is closed at the last saved moment and tracking does **not** auto-start when the tracker opens again. The auto-stop alert appears and staff press **Start tracking** to continue. Open breaks stay paused (and still stop when the allowance ends) and away mode still keeps recovering while the PC was off.
- **Auto-stop alert:** when tracking stops automatically (inactivity stop timer, office hours ending, computer locked, computer restarted, or a break running past its allowance), the window/taskbar icon turns red, the taskbar button flashes, a sound plays, and a popup notice shows the reason with the saved totals. The icon returns to normal when a new session starts.
- Counts **every keyboard press and mouse click** (counts only — no key content is stored).
- Tracks the **wall clock exactly**: the seconds are split over the real minute boundaries, so the tracked total always matches the time the session was open.
- Uses the Windows last-input timer to detect inactivity.
- Two independent timers are measured from the last keyboard or mouse input, set globally by the admin and optionally overridden per staff member:
  - **Idle time:** after this many minutes without input, time is recorded as idle. `0` disables idle time.
  - **Stop time:** after this many minutes without input, tracking stops automatically. `0` disables the automatic stop.
- The stop timer always has priority. `idle 2, stop 4` records idle from 2 to 4 minutes and stops at 4; with a stop time equal to or shorter than the idle time, tracking stops without recording any idle time.
- **Working away from PC** button: staff can keep tracking while working in the office with another device (or with no device). Away mode bypasses the idle stop timer and pauses screenshots; office hours still apply. The time is recorded as "outside office" time and is shown separately to staff and admin.
- **Door-open bonus:** the first staff member to claim the office door each day gets a 5-minute bonus. The desktop app has a claim button; only the first claim is accepted for that Dhaka date. The admin accepts or rejects the claim in the reports, and accepted time is added to the monthly total.
- Takes a **random screenshot once in every 10-minute block** while tracking.
- Screenshots pause during namaz breaks and are uploaded to the Laravel server.
- **Asor namaz break: 20 minutes. Johor namaz break: 20 minutes. Maghrib namaz break: 15 minutes. Toilet break: 15 minutes.** These allowances are configurable by the admin globally and can also be overridden per staff member.
- Break time pauses active/idle tracking and is stored separately.
- **A break that runs past its allowance stops time tracking automatically** instead of resuming the session. This applies to every namaz break and the toilet break.
- Works offline: activity is queued in local SQLite and retried automatically.
- Shows live session timer, active time, idle time, outside-office (away) time, break time, today's namaz and toilet totals, keystrokes, clicks, screenshots and sync status.
- **Picks up admin setting changes instantly** (within ~2 seconds): office windows, idle/stop timers, screenshot interval, and namaz/toilet allowances are re-read from the server while the app is running, and the screen is refreshed to match.
- Auto-start can be toggled from the app footer.

### Laravel web panel (`web/`)

- Admin and staff logins.
- Uses the same green clock-and-briefcase icon as the desktop app for the browser tab and shortcut.
- **Admin dashboard:** live online staff, exact working time, idle time, outside-office time (with an "Away" badge on live sessions), namaz and toilet totals, keyboard/mouse counts, screenshots and last heartbeat.
- **Office time settings:** one global office schedule for every staff member, plus support for any number of office windows and an optional custom office schedule for any individual staff member. The global idle/stop timers and every namaz/toilet break allowance are configured here, with explicit global-or-custom choices per staff member under Staff accounts. Desktop apps receive the schedule on login and on every sync.
- **Live setting updates:** any change made in the admin panel (global office hours, idle/stop timers, screenshot interval, namaz/toilet allowances or a staff member's custom schedule) reaches every running desktop app within about 2 seconds. The app re-renders its office rules, break buttons and window badge and enforces the new hours immediately.
- **Daily reports:** filter by date and staff member; exact working, idle, outside-office, Asor, Johor and Maghrib namaz, every staff member's total toilet break time, the generated total time, and the daily door-open claim with accept/reject actions; CSV export.
- **Exact time reporting:** durations never lose their seconds and every session shows its start, end and elapsed wall clock time. A session from 08:20:40 to 08:25:00 therefore reads "Elapsed 4m 20s" and "Exact working 4m 18s" instead of a rounded "4m" that looked like a missing minute.
- **Monthly reports:** exact working, idle, outside-office, namaz, toilet and door-open totals for every staff member, daily breakdown, door-open review list, and CSV export.
- **Daily and monthly total-time formula:** the admin can generate either total as exact working only, exact + idle, exact + namaz, or exact + idle + namaz. The chosen formula is shared by both reports and is used on staff reports. Outside-office time is an extra add-on: the admin chooses **Accept and add it to the total** when generating either report, and the decision is saved as the default for staff reports. Accepted door-open bonus time is always added to both totals.
- **Staff management:** create, edit, deactivate, reset password; set a custom office time, custom idle/stop timers and custom Asor/Johor/Maghrib/toilet break allowances per staff member, each with an explicit "use global" or "custom" choice; deactivation revokes the desktop API token. Visible to roles with `staff.view`, editable with `staff.manage`.
- **Manual time entries:** staff can add several manual time blocks per day when an admin or manager allows it. Entries stay **pending** and are excluded from daily and monthly totals until approved. Owners can edit pending entries; approved entries are locked until an admin or manager unapproves them. Managers and admins can create, edit, approve, unapprove or reject entries for any staff member. Every manual entry stays separate from tracked time and is shown in reports and CSV exports.
- **Roles and permissions:** admins can create custom roles and grant module-level permissions (dashboard, own reports, all-staff reports and exports, session/screenshot access, manual time, staff management, settings and role management) to managers and custom roles. The administrator role always keeps every permission and cannot be limited. Role membership also decides whether a user appears in time reports and uses the desktop tracker.
- **Staff dashboard:** personal exact working/idle/outside-office/namaz/toilet/door-open/manual totals, 7-day chart, session history, breaks and screenshots.
- **Staff reports:** each staff member can view their own daily and monthly exact working, idle, outside-office, namaz, toilet, door-open and total time, including whether the admin accepted away time and door-open claims.
- **Session detail page:** minute-by-minute activity and all screenshots.
- All screenshots are private and served only to the owner or a role with screenshot access.
- API tokens are stored as SHA-256 hashes, not plain text.

---

## 2. Quick start on this PC

The project is already installed. Start everything with:

```bat
D:\python_software\scripts\start_demo.bat
```

This starts the local Laravel server at `http://127.0.0.1:8000` and opens the Python tracker.

The web panel stores its data in **MySQL** (database `office_tracker` on `127.0.0.1:3306`; XAMPP's default `root` user with no password). `start_demo.bat` starts MySQL automatically when it is not already running. The connection settings live in `web/.env`.

### Demo accounts

| Role | Email | Password |
|---|---|---|
| Admin | `admin@officetracker.test` | `Admin@12345` |
| Manager | `manager@officetracker.test` | `Manager@12345` |
| Staff | `staff@officetracker.test` | `Staff@12345` |
| Staff 2 | `staff2@officetracker.test` | `Staff@12345` |

**Change these passwords before real use.**

### First-time setup on another PC

```powershell
powershell -ExecutionPolicy Bypass -File D:\python_software\scripts\setup_windows.ps1
```

The setup script installs Python packages and Laravel dependencies, creates the MySQL database, runs the migrations and installs Windows auto-start.

To install auto-start without the local web server (recommended when Laravel is hosted on a central server):

```powershell
powershell -ExecutionPolicy Bypass -File D:\python_software\scripts\install_autostart.ps1
```

To remove auto-start:

```powershell
powershell -ExecutionPolicy Bypass -File D:\python_software\scripts\uninstall_autostart.ps1
```

---

## 3. Office deployment architecture

For a real office, run Laravel on **one central server** and install only the Python tracker on each staff PC.

```
Staff Windows PCs                     Office server / NAS
┌─────────────────────┐               ┌──────────────────────────┐
│ Python tracker      │  HTTPS/API    │ Laravel 11 web panel     │
│ SQLite offline queue│ ────────────► │ MySQL database           │
│ Screenshots + time  │               │ Admin + staff dashboards │
└─────────────────────┘               └──────────────────────────┘
```

### Server setup (recommended)

1. Copy the `web/` folder to the server.
2. Create a MySQL database and update `web/.env`:
   ```env
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://tracker.your-office.com
   APP_TIMEZONE=UTC
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_DATABASE=office_tracker
   DB_USERNAME=...
   DB_PASSWORD=...
   ```
3. Run:
   ```bash
   composer install --no-dev --optimize-autoloader
   php artisan key:generate
   php artisan migrate --force
   php artisan db:seed --force
   php artisan optimize
   ```
4. Point Apache/Nginx at `web/public_html` and enable HTTPS.
5. On each staff PC, sign in to the desktop app with the server URL:
   ```
   https://tracker.your-office.com/api/v1
   ```
6. Install Windows auto-start **without** `-IncludeWebServer`.

For a LAN-only demo, run the server with:

```bat
scripts\run_web.bat
```

This listens on `0.0.0.0:8000`, so staff PCs can use `http://SERVER-IP:8000/api/v1`.

---

## 4. How time is calculated

- The desktop app sends one activity row per minute:
  - keystrokes, clicks
  - active seconds
  - idle seconds
  - away seconds (outside-office time)
  - idle/active classification
- Active and idle are mutually exclusive. A minute can contain both (for example, 30 active seconds then 30 idle seconds). Away seconds are kept separate and are mutually exclusive with both.
- Inactivity works from the last keyboard or mouse input. Two independent timers are configurable globally and per staff member:
  - **Idle time:** after this many minutes, seconds are recorded as idle. `0` disables idle time.
  - **Stop time:** after this many minutes, the session stops automatically. `0` disables the automatic stop.
- The stop timer has priority. When both are enabled and the idle timer is shorter, time between the two is idle and the session stops at the stop timer. When the stop timer is equal to or shorter than the idle timer, the session stops without recording idle time.
- **Away mode** bypasses the stop timer and screenshots. It uses the wall clock, so the time still counts if the PC sleeps, but only inside office windows. Staff should switch it off as soon as they return. Breaks are unavailable while away mode is on.
- Break time is **not** counted as active or idle. Namaz and toilet breaks are stored by type, so daily and monthly reports show each total separately.
- A break ends automatically when the staff member clicks **End break** inside the allowance. If the allowance runs out first, the work session is stopped automatically.
- The Laravel server recalculates session totals from synced minute rows and break rows, so a modified client cannot simply inflate totals.
- Daily reports use Asia/Dhaka day boundaries even though timestamps are stored in UTC.

### Daily and monthly total-time formula

Exact working time is the active keyboard/mouse time. The same formula is used for
daily and monthly totals, in both the admin and staff panels. The admin selects it
while generating either report:

```
total = exact working time
total = exact working time + idle time
total = exact working time + namaz break time
total = exact working time + idle time + namaz break time
```

The selected formula is saved as the default and is used on staff daily and monthly
reports. The admin can change it from either report. Toilet break time is reported
separately and is not part of these total-time formulas.

Outside-office time is not included automatically. Both daily and monthly reports
have an **Accept and add it to the total** checkbox; when ticked, the chosen formula
becomes:

```
total = formula above + outside-office time
```

The decision is saved to office settings, so staff daily and monthly reports show the
same accepted or excluded value.

### Door-open bonus

Only the first staff member to claim the office door on a Dhaka date receives the
5-minute bonus. The claim is stored separately from tracked time and starts as
`pending`. The admin can accept or reject it from the daily report, monthly report or
door-open review list.

Accepted door-open time is always added to daily and monthly totals:

```
total = formula above + outside-office time (if accepted) + accepted door-open time
```

Pending and rejected claims are shown in the reports but never increase the total.

### Manual time

Tracked time is not always enough. Staff can add manual time blocks for meetings,
client visits, power cuts or recovered tracker time. Several entries are allowed on
the same day.

A staff member can add manual time only when:

- their role has the `manual_time.add` permission, or
- an admin or manager with `manual_time.permit` explicitly allows that user.

A per-user block overrides a role permission, so the same control can also stop an
individual from adding entries. New entries start as **pending** and do **not** count
toward any total. The owner can edit or delete a pending entry. Once approved, the
entry becomes read-only until an admin or manager unapproves it, which matches the
"editable until approved" rule.

Only approved manual time is added to totals:

```
total = formula above + outside-office time (if accepted) + accepted door-open time
        + approved manual time
```

Pending and rejected entries are still listed in reports and CSV exports so the review
state is visible, but they never increase a total.

### Roles and permissions

`users.role` stores a role slug, and each role has its own permission list. Admins can
create custom roles and grant or remove permissions from the **Roles** screen.
Permissions cover the dashboard, own reports, all-staff daily/monthly reports and
exports, door-open review, session and screenshot access, manual time, staff
management, office settings and role management.

The seeded roles behave as follows:

- **Administrator** — always has every permission and cannot be limited or deleted.
- **Manager** — can view reports, review door-open claims, view sessions and
  screenshots, manage manual time and add manual time for staff, but cannot change
  office settings, manage roles or create/edit staff unless those permissions are
  granted.
- **Staff** — can use the dashboard and view their own reports. Staff need
  `manual_time.add` or a per-user allow before they can add manual time.

Roles also decide who is tracked: members of a tracked role appear in time reports and
can use the desktop tracker.

---

## 5. Screenshot behaviour

- A random moment is selected inside every 10-minute block while a session is running.
- Screenshots are paused during namaz and toilet breaks, while away mode is on, and outside tracking.
- Images are compressed to JPEG and stored locally first:
  ```
  %LOCALAPPDATA%\OfficeTimeTracker\screenshots\YYYY-MM-DD\
  ```
- They are uploaded to:
  ```
  web/storage/app/screenshots/{user_id}/{date}/{session_uuid}/
  ```
- Only the staff member and roles with screenshot access can open them through the web panel.

**Important:** screenshot monitoring may capture personal or confidential information. Inform staff, obtain consent where required, and publish a clear workplace monitoring policy before enabling it.

---

## 6. Windows auto-start

The auto-start shortcut is placed in the current user's Startup folder:

```
%APPDATA%\Microsoft\Windows\Start Menu\Programs\Startup\Office Time Tracker.lnk
```

- `install_autostart.ps1` starts only the Python tracker.
- `install_autostart.ps1 -IncludeWebServer` also starts the local Laravel demo server.
- The app footer also has an **Enable auto-start with Windows** button.

The app uses a Windows mutex, so a second copy will not open.

---

## 7. Project structure

```
D:\python_software\
├── desktop\
│   ├── main.py              # entry point, logging, single-instance lock
│   ├── ui.py                # Tkinter login + tracker dashboard
│   ├── engine.py            # input counts, idle split, breaks, screenshots
│   ├── sync_service.py      # background offline queue + API sync
│   ├── api_client.py        # dependency-free HTTP client
│   ├── database.py          # local SQLite queue
│   ├── config.py            # Dhaka time, office windows, break rules
│   ├── autostart.py         # Windows Startup shortcut
│   └── requirements.txt
├── web\                     # Laravel 11 admin panel + API
│   ├── app\Http\Controllers\Api\
│   ├── app\Http\Controllers\Admin\
│   ├── app\Services\ReportService.php
│   ├── app\Support\WorkSchedule.php
│   ├── database\migrations\
│   └── resources\views\
├── scripts\
│   ├── setup_windows.ps1
│   ├── install_autostart.ps1
│   ├── uninstall_autostart.ps1
│   ├── start_demo.bat
│   ├── start_demo.vbs
│   ├── run_web.bat
│   └── run_tracker.bat
├── docs\API.md
└── README.md
```

---

## 8. API overview

Base URL: `http://127.0.0.1:8000/api/v1`

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/auth/login` | Desktop login, returns Bearer token |
| GET | `/auth/me` | Validate token, get schedule and current session |
| POST | `/auth/logout` | Revoke desktop token |
| GET | `/sessions/current` | Get the open session |
| POST | `/sessions/start` | Start a session (office-window enforced) |
| POST | `/sessions/{uuid}/sync` | Upload activity minutes and breaks |
| POST | `/sessions/{uuid}/stop` | Stop the session |
| POST | `/breaks/start` | Start an Asor, Johor, Maghrib or toilet break |
| POST | `/breaks/{uuid}/end` | End a break |
| POST | `/screenshots` | Upload a screenshot (multipart) |

Full request/response examples are in [`docs/API.md`](docs/API.md).

---

## 9. Testing

Laravel:

```bat
cd D:\python_software\web
php artisan test
```

Desktop smoke tests (no GUI):

```bat
cd D:\python_software\desktop
python -m compileall -q .
python -c "import config, database, engine, api_client, sync_service, ui, autostart; print('ok')"
```

---

## 10. Security and production checklist

- Change the seeded admin, manager and staff passwords.
- Use HTTPS for the Laravel server.
- Set `APP_DEBUG=false` and `APP_ENV=production`.
- Keep `web/storage/app/screenshots` outside public web access (it already is).
- Back up the database and screenshot storage.
- Restrict the admin panel to trusted networks or add VPN/2FA.
- Add a written employee monitoring policy and obtain consent.
- The desktop API token is stored locally in the SQLite settings table. For higher-security deployments, wrap it with Windows DPAPI.
- The local SQLite database and screenshots are under `%LOCALAPPDATA%\OfficeTimeTracker\`.
- Rate limiting is enabled on desktop login and web login.
- Deactivating a staff account revokes its API token immediately.

---

## 11. Useful commands

Reset demo database and accounts:

```bat
cd D:\python_software\web
php artisan migrate:fresh --seed
```

View the web panel:

```
http://127.0.0.1:8000
```

Desktop logs:

```
%LOCALAPPDATA%\OfficeTimeTracker\tracker.log
```

Web database (MySQL):

```bat
C:\xampp\mysql\bin\mysql.exe -u root office_tracker
```

Back up the web database:

```bat
C:\xampp\mysql\bin\mysqldump.exe -u root office_tracker > office_tracker.sql
```

Local tracker database:

```
%LOCALAPPDATA%\OfficeTimeTracker\tracker.db
```

---

## 12. Notes / next steps

This is a complete working foundation for office time tracking. Natural next additions:

- payroll and hourly-rate calculations
- overtime approvals and leave management
- task/project selection per session
- manager comments on screenshots
- WhatsApp/email daily summaries
- mobile app or PWA
- Windows service deployment for the Laravel API
- Active Directory / single sign-on
- automated backups and retention policy for screenshots
