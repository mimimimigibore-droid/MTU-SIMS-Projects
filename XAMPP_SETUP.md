# Running MTU-SIMS on XAMPP

## 1. Start XAMPP

Open the **XAMPP Control Panel** and start:

- Apache (web server)
- MySQL (database)

Both should show green. If Apache reports port 80 in use, either stop the other
service or change Apache to port 8080 and use `http://localhost:8080/...` below.

## 2. Copy the project

Put the project folder inside the XAMPP web root, e.g.:

```
C:\xampp\htdocs\mtu-sims\
```

## 3. Run the installer

Open:

```
http://localhost/mtu-sims/install.php
```

The installer creates the `mtu_sims` and `edu_portal` databases, applies the
schemas, seeds the demo data, applies upgrades and verifies the demo logins.
It finishes by writing `config/installed.lock` so it cannot run again by accident.

You can also run it from a terminal:

```
C:\xampp\php\php.exe install.php
```

Nothing else needs to be imported by hand. To re-run later, delete
`config/installed.lock` (or open `install.php?force=1` from localhost).

## 4. Open the applications

| App | URL | Sign in with |
| --- | --- | --- |
| Public website + registration | `http://localhost/mtu-sims/index.html` | — |
| Student portal / admin console | `http://localhost/mtu-sims/dashboard.html` | `student@mtu-sims.edu` / `student123` (student), `admin@mtu-sims.edu` / `admin123` (admin), `warden@mtu-sims.edu` / `staff123` (staff) |
| EduConnect learning portal | `http://localhost/mtu-sims/edu-portal.html` | `student@eduportal.edu` / `student123`, `prof.smith@eduportal.edu` / `student123`, `admin@eduportal.edu` / `admin123` |

New students can register from `index.html`; the account is created immediately
and can sign in to `dashboard.html` right away.

## 5. Check the installation

- `http://localhost/mtu-sims/test_connection.php` — database connectivity and
  table summary with links to the installer.
- `http://localhost/mtu-sims/install.php` — shows "Installer locked" once setup
  has completed, which is the expected state.

## 6. Alternative: PHP built-in server

From the project folder:

```
C:\xampp\php\php.exe -S 127.0.0.1:8080
```

Then open `http://127.0.0.1:8080/index.html`. MySQL still needs to be running
from the XAMPP control panel.

## 7. Configuration

Defaults work with a stock XAMPP install (user `root`, empty password).
To change them, create `config/local.php`:

```php
<?php
return [
    'db_host' => '127.0.0.1',
    'db_user' => 'root',
    'db_pass' => 'your_mysql_password',
];
```

Environment variables (`MTU_DB_HOST`, `MTU_DB_USER`, `MTU_DB_PASS`, ...) work too.
See `README_DATABASE.md` for the full list and the schema reference.

## 8. Troubleshooting

| Problem | Fix |
| --- | --- |
| "MySQL is not reachable" | Start MySQL in the XAMPP control panel |
| `Access denied for user 'root'` | Put the real MySQL password in `config/local.php` |
| "Unknown database" or missing tables | Run `install.php` |
| "Installer locked" after changing machines | Delete `config/installed.lock`, run again |
| 404 Not Found | Project is not under `C:\xampp\htdocs\mtu-sims\` or Apache uses a different port |
| Login fails for demo accounts | Run `install.php` again — it repairs the demo passwords |
| Blank page instead of JSON | Check `C:\xampp\apache\logs\error.log` and PHP errors |

## 9. Reset the demo data

1. In phpMyAdmin, drop `mtu_sims` and `edu_portal`
2. Delete `config/installed.lock`
3. Open `install.php` again

The full API reference and project structure are in `README.md`.
