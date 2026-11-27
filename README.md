# MTU-SIMS + EduConnect

A full-stack campus management system for MTU: a public campus site, a
role-aware student/staff portal, and a separate EduConnect learning portal.
The stack is plain PHP 8 + MySQL (MariaDB from XAMPP) with no build step and no
framework — open the folder in `htdocs` and run the installer.

## What is included

### Public site (`index.html`)
- Interactive campus map with live dormitory capacity
- Hero statistics pulled from the database
- Department showcase led by the **College of Computing and Informatics**
  (Software Engineering, Computer Science, Information Technology, Information Systems)
- Student registration (account, student record, academic registration and
  optional room booking created in a single transaction)
- Login that redirects to the SIMS dashboard

### SIMS portal (`dashboard.html`)
- **Students:** overview, profile, academic registrations, room bookings,
  library loans and catalogue, notifications, password change
- **Staff and admins:** campus statistics, student records, registration
  approvals, booking approvals, room management, dormitory occupancy, user
  accounts

### EduConnect portal (`edu-portal.html`)
- Sign-in gate backed by `api/portal/login.php`
- Dashboard overview with live stats, courses, deadlines and today's timetable
- Course list and self-enrolment catalogue
- Assignments: submit or re-submit work, review marks and feedback
- Instructors: create assignments, open the marker sheet, record scores
- Fortnight timetable with event creation/removal for staff
- Transcript with GPA, letter grades, credits and the grading scale
- Internal messaging (inbox, sent, threads) and study groups
- Notification centre with mark-as-read

## Requirements

- PHP 8.0 or newer with `mysqli`, `mbstring` and `session`
- MySQL 5.7+ / MariaDB 10.4+
- A modern browser

XAMPP 8.x on Windows satisfies all of these.

## Setup

1. Copy the project folder to `C:\xampp\htdocs\mtu-sims`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Open `http://localhost/mtu-sims/install.php`.
4. The installer creates both databases (`mtu_sims`, `edu_portal`), applies the
   schema, runs in-place upgrades on older installs and guarantees the demo
   accounts exist. It writes `config/installed.lock` when finished.
5. Open `http://localhost/mtu-sims/index.html`.

The installer can also be run from the CLI:

```bash
php install.php
```

To run it again, delete `config/installed.lock` (or open
`install.php?force=1` from localhost).

`test_connection.php` is a small diagnostic page if the installer reports a
database problem.

## Demo accounts

| Portal | Role | Email | Password |
| --- | --- | --- | --- |
| SIMS | Admin | `admin@mtu-sims.edu` | `admin123` |
| SIMS | Staff | `warden@mtu-sims.edu` | `staff123` |
| SIMS | Student | `student@mtu-sims.edu` | `student123` |
| EduConnect | Student | `student@eduportal.edu` | `student123` |
| EduConnect | Instructor | `prof.smith@eduportal.edu` | `student123` |
| EduConnect | Admin | `admin@eduportal.edu` | `admin123` |

## Main URLs

| Page | URL |
| --- | --- |
| Portal chooser | `/index-portal.html` |
| MTU-SIMS public site | `/index.html` |
| SIMS dashboard | `/dashboard.html` |
| EduConnect | `/edu-portal.html` |
| Installer | `/install.php` |
| Connection check | `/test_connection.php` |

## Architecture

```
includes/
  bootstrap.php    session start, error handling, CSRF enforcement
  config.php       credentials, constants, role names
  db.php           thin mysqli wrapper (all/one/value/insert/exec/transaction)
  http.php         JSON envelope, request parsing, HttpException
  validation.php   declarative validator (required|email|min:|in:…)
  auth.php         SIMS and EduConnect sessions, RBAC, lockout, CSRF helpers
  services.php     registration, bookings, library, grades, notification helpers

api/               SIMS endpoints (auth, student, admin/)
api/portal/        EduConnect endpoints
config/database.php  legacy shim, kept for test_connection.php
mtu-sims.sql       SIMS schema + demo seed
edu-portal.sql     EduConnect schema + demo seed
install.php        idempotent installer for both databases
images/mtu-logo.png  MTU crest (headers, sign-in cards, favicon)
```

## API surface

All endpoints return JSON. Successful calls use
`{ "success": true, "message"?: string, "data"?: mixed }`; failures return
`{ "success": false, "message": string, "errors"?: object }` with a proper HTTP
status. Authenticated writes require the `X-CSRF-Token` header (or `_csrf` in
the body) and receive `419` when it is missing or stale.

### SIMS

| Endpoint | Methods | Purpose |
| --- | --- | --- |
| `api/login.php` | POST | Sign in |
| `api/logout.php` | POST | Sign out |
| `api/check_session.php` | GET | Session probe |
| `api/registration.php` (`register.php`) | POST | Public registration |
| `api/profile.php` | GET, PATCH | Own profile |
| `api/change_password.php` | POST | Change password |
| `api/notifications.php` | GET, POST | Notifications |
| `api/my_registrations.php` | GET, POST | Academic registrations |
| `api/my_bookings.php` | GET, PATCH | Room bookings |
| `api/library.php` | GET, POST, PATCH | Catalogue, borrow, return |
| `api/booking.php` | POST | Standalone room booking |
| `api/get_data.php` | GET | Public departments, programmes, dormitories, books, stats |

Admin endpoints live under `api/admin/`: `stats`, `students`, `registrations`,
`bookings`, `rooms`, `dormitories`, `users`, `settings`.

### EduConnect

| Endpoint | Methods | Purpose |
| --- | --- | --- |
| `api/portal/login.php` | POST | Sign in |
| `api/portal/logout.php` | POST | Sign out |
| `api/portal/check_session.php` | GET | Session probe |
| `api/portal/overview.php` | GET | Dashboard payload |
| `api/portal/courses.php` | GET, POST, PATCH | Courses, enrolment, progress |
| `api/portal/assignments.php` | GET, POST, PATCH | Assignments |
| `api/portal/submissions.php` | GET, POST, PATCH | Submissions and grading |
| `api/portal/schedule.php` | GET, POST, DELETE | Timetable |
| `api/portal/grades.php` | GET | Transcript / class summary |
| `api/portal/notifications.php` | GET, POST | Notifications |
| `api/portal/groups.php` | GET, POST | Study groups |
| `api/portal/messages.php` | GET, POST, PATCH | Inbox, sent, threads |
| `api/portal/profile.php` | GET, PATCH | Account and password |

## Security

- Passwords hashed with `password_hash()` (bcrypt) and rehashed on login when
  the cost changes
- Session ID regenerated on login; separate session keys for SIMS and
  EduConnect so one sign-in does not grant the other
- Login throttling: five failed attempts lock the account for 15 minutes
- CSRF token required for authenticated state-changing requests
- Role checks on every protected endpoint (`student`, `staff`, `admin`, and the
  portal's `student`, `instructor`, `admin`)
- Prepared statements throughout; every write is wrapped where it matters in a
  transaction
- `audit_log` table records privileged actions

## Notes

- `config/database.php` is a compatibility shim over `includes/db.php`. New code
  should use `db()` instead.
- `api/register.php` is an alias of `api/registration.php`.
- Both SQL files are seeded with demo data so every screen has something to
  show on a fresh install.
