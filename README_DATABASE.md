# MTU-SIMS Database Reference

MTU-SIMS uses two MySQL/MariaDB databases on the same server:

| Database | Schema file | Used by |
| --- | --- | --- |
| `mtu_sims` | `mtu-sims.sql` | `index.html`, `dashboard.html`, `api/*.php` |
| `edu_portal` | `edu-portal.sql` | `edu-portal.html`, `api/portal/*.php` |

## Connection settings

Defaults live in `includes/config.php`:

- Host `127.0.0.1`, port `3306`, user `root`, empty password
- Databases `mtu_sims` and `edu_portal`, charset `utf8mb4`

Overrides are read in this order (later wins):

1. Defaults in `includes/config.php`
2. Environment variables: `MTU_DB_HOST`, `MTU_DB_PORT`, `MTU_DB_USER`, `MTU_DB_PASS`, `MTU_DB_NAME`, `MTU_PORTAL_DB_NAME`, `MTU_APP_DEBUG`
3. `config/local.php` — return an array using the same keys as `$defaults`

`config/database.php` is a thin legacy shim kept for older scripts; new code uses
`includes/bootstrap.php` and the `db()` / `portal_db()` helpers.

## Installer

`install.php` is the only supported way to create or upgrade the databases. It:

1. Connects to MySQL (fails with a readable message if the server is down)
2. Creates `mtu_sims` and `edu_portal` if they do not exist
3. Applies both schema files — full schema + seed data on a fresh database,
   DDL only when the database already exists (existing rows are preserved)
4. Runs in-place migrations: missing columns and indexes are added to older installs
5. Replays the seed file if departments/dormitories are empty
6. Seeds the four-department College of Computing and Informatics
7. Creates/repairs the demo accounts so the documented passwords always work
8. Writes `config/installed.lock` so the web installer cannot run accidentally again

Run it in a browser (`http://localhost/mtu-sims/install.php`) or from the CLI:

```
C:\xampp\php\php.exe install.php
```

Re-running is safe. To force a re-run in the browser from localhost, append
`?force=1`; otherwise delete `config/installed.lock`.

## `mtu_sims` tables

| Table | Purpose |
| --- | --- |
| `departments` | Academic departments with an optional `college` grouping (`code`, `name`, `college`) |
| `programs` | Degree programmes offered by a department |
| `students` | Student records; `student_number` unique (`MTU/YYYY/NNNN`) |
| `users` | Login accounts: `role` = `student` / `staff` / `admin`, `student_record_id` links a student, plus `failed_attempts`, `locked_until`, `last_login` |
| `student_registrations` | Enrolment per student/year/semester; `status` = `pending` / `approved` / `rejected`; unique on (student, year, semester) |
| `dormitories` | Residence blocks with `capacity`, `is_active` |
| `rooms` | Rooms per dormitory with `capacity`, `current_occupancy`, `is_available`; unique on (dormitory, room number) |
| `room_bookings` | Bookings per student/room; `status` = `pending` / `confirmed` / `cancelled` |
| `library_books` | Library catalogue with `available_copies` |
| `library_loans` | Borrowed/returned loans per book |
| `campus_images` | Campus gallery entries (unique title) |
| `notifications` | In-app notifications per user with `is_read` |
| `audit_log` | Admin actions (user, action, entity, IP, timestamp) |
| `settings` | Key/value application settings |

## `edu_portal` tables

| Table | Purpose |
| --- | --- |
| `portal_users` | EduConnect accounts: `role` = `student` / `instructor` / `admin`; `student_id` is the staff/student identifier |
| `courses` | Catalogue: `course_code`, `credits`, `semester`, `year`, `color_theme`, instructor |
| `enrollments` | Student ↔ course link with `status` and `grade` |
| `assignments` | Per-course work with `due_date`, `max_points`, instructions |
| `submissions` | One row per assignment/student (unique key), `score`, `feedback`, `status` |
| `schedule_events` | Timetable/calendar events: course, type, date, start/end time, room |
| `notifications` | Portal notifications (adds a `link` target) |
| `study_groups` | Groups with creator, `max_members` |
| `study_group_members` | Group membership rows |
| `messages` | Direct messages: `sender_id`, `receiver_id`, `subject`, `message`, `is_read` |

## Relationships

- `programs.department_id` → `departments.id`
- `users.student_record_id` → `students.id`; `users.student_id` mirrors `students.student_number`
- `student_registrations.student_id` → `students.id`; references `departments` and `programs`
- `rooms.dormitory_id` → `dormitories.id`
- `room_bookings` references `students`, `rooms`, `dormitories`
- `library_loans.book_id` → `library_books.id`
- `enrollments.student_id` → `portal_users.id`; `enrollments.course_id` → `courses.id`
- `assignments.course_id` → `courses.id`; `submissions.assignment_id` → `assignments.id`
- `study_group_members.group_id` → `study_groups.id`

## Seed data

Both schema files seed a working demo:

- 10 departments and their programmes, including the four-department **College of
  Computing and Informatics** (Software Engineering `SEN`, Computer Science `CSC`,
  Information Technology `ITE`, Information Systems `INS`), dormitory blocks with
  18 rooms, library books and campus images
- SIMS accounts: `admin@mtu-sims.edu` / `admin123`, `warden@mtu-sims.edu` / `staff123`,
  `student@mtu-sims.edu` / `student123`
- Portal accounts: `student@eduportal.edu` / `student123`,
  `prof.smith@eduportal.edu` / `student123`, `admin@eduportal.edu` / `admin123`
- 4 courses with enrolments, assignments, schedule events, study groups and a welcome message

Passwords are bcrypt hashes (cost 10). The installer re-checks them on every run.

## Manual import (phpMyAdmin)

If you prefer phpMyAdmin over the installer:

1. Create both databases with collation `utf8mb4_unicode_ci`
2. Import `mtu-sims.sql` into `mtu_sims` and `edu-portal.sql` into `edu_portal`
3. Run `install.php` once afterwards so migrations and demo-account checks are applied

## Backup and restore

```
C:\xampp\mysql\bin\mysqldump.exe -u root --databases mtu_sims edu_portal > backup.sql
C:\xampp\mysql\bin\mysql.exe -u root < backup.sql
```

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| `Unknown database 'mtu_sims'` | Run `install.php` |
| `Access denied for user 'root'` | Set the real password in `config/local.php` or `MTU_DB_PASS` |
| `MySQL is not reachable` | Start MySQL in the XAMPP control panel |
| "Installer locked" | Delete `config/installed.lock` or open `install.php?force=1` on localhost |
| Upgrade reports duplicate-key errors on an index | Legacy duplicate rows exist; `install.php` logs the index and continues |
| Want a clean demo again | Drop both databases, delete `config/installed.lock`, run `install.php` |
