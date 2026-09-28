# CICS Laan

CICS Room and Equipment Reservation System. A CS 413 Advanced Software Engineering
project, Batangas State University Alangilan, 1st Semester AY 2026-2027.

Laravel 13 on MySQL 8, with Blade views. The project follows the
Component-Based Software Engineering process: each reused component is
qualified, adapted, composed, and verified, and its reuse type is recorded in
the commit that adds it.

## Requirements

| Tool | Version | Notes |
|---|---|---|
| PHP | 8.3 or newer, with `pdo_mysql` | The quickest Windows install is [php.new](https://php.new). Its build lacks the `intl` extension, which is fine for now. |
| Composer | 2.x | Installed by php.new |
| Node.js and npm | Node 22 LTS or newer | For building the CSS and JavaScript |
| MySQL | 8.0 | MySQL Workbench is the easiest way to run the SQL below |
| Git | any recent | |

Check what you have:

```powershell
php --version
composer --version
node --version
```

## Setup

Run these in PowerShell, from the folder where you keep projects. Steps 1 to 8
are done once per laptop.

**1. Clone the repository and enter it.**

```powershell
git clone https://github.com/CambaRalphVincent/cics-reservation.git
cd cics-reservation
```

**2. Install the PHP packages.** This creates the `vendor` folder. It takes a few minutes.

```powershell
composer install
```

**3. Install the frontend packages and build the assets.**

```powershell
npm install
npm run build
```

**4. Create your private settings file.** `.env` is ignored by Git and never
committed. Each teammate has their own copy.

```powershell
Copy-Item .env.example .env
php artisan key:generate
```

**5. Create the database and the app's MySQL account.** Open MySQL Workbench,
connect as root, and run the lines below. Replace the placeholder with a
password you invent, using letters, digits, `-`, `_`, or `.` only, and keep
the single quotes.

```sql
CREATE DATABASE IF NOT EXISTS cics_reservation CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'cics_app'@'localhost' IDENTIFIED BY 'your-invented-password';
GRANT ALL PRIVILEGES ON cics_reservation.* TO 'cics_app'@'localhost';
```

The app logs in as `cics_app`, which can only reach this one database.
Never put the root password in the project.

**6. Put your password in `.env`.** Open `.env` and set this line. No quotes
are needed unless the password contains spaces.

```ini
DB_PASSWORD=your-invented-password
```

The other database lines are already correct in `.env.example`.

**7. Create the tables.**

```powershell
php artisan migrate
```

Expected: a list of migrations, each ending in `DONE`.

**8. Run the app.**

```powershell
php artisan serve
```

Open http://127.0.0.1:8000, register a test account with made-up details, and
confirm the dashboard loads. Press Ctrl+C to stop.

Use only synthetic data. The project stores no real personal data.

**Shortcut.** After steps 1, 4, 5, and 6, this one command does steps 2, 3,
and 7 together:

```powershell
composer run setup
```

## Day-to-day commands

| Task | Command |
|---|---|
| Start server, queue worker, log viewer, and Vite together | `composer run dev` |
| Start only the web server | `php artisan serve` |
| Rebuild CSS and JS after changing views | `npm run build` |
| Run all tests | `php artisan test` |
| Run one test file | `php artisan test tests/Feature/Auth/AuthenticationTest.php` |
| Apply new migrations after pulling | `php artisan migrate` |
| Rebuild your local database from scratch | `php artisan migrate:fresh --seed` |
| Format PHP code before committing | `vendor/bin/pint --dirty` |

Tests use an in-memory SQLite database, so they never touch your MySQL data.

## Team workflow

**Commit identity.** GitHub blocks pushes that expose a private email. Before
your first commit, set the no-reply address once per clone. Find your numeric
ID and the exact address on GitHub under Settings, then Emails.

```powershell
git config user.email "YOUR-ID+YOUR-USERNAME@users.noreply.github.com"
```

**Branches.** `main` must always run. Work on a branch named after the
feature, for example `feature/approval-routing`, and open a pull request into
`main`. One coherent change per commit, with an imperative summary line. When a
commit adds a reused component, name its reuse type in the message, for
example `Add Spatie laravel-permission roles (Component Reuse)`.

**Database changes.** Never change a table by hand in Workbench. Write a
migration, and never edit a migration that a teammate may already have run.
Shared starting data goes in seeders.

**Rules.**

- Never commit `.env`. If one is pushed by mistake, treat its password as leaked and change it.
- Do not add or upgrade Composer or npm packages without agreeing as a team. Every dependency is a component decision.
- Run `php artisan test` before opening a pull request.

## Troubleshooting

| Message | Cause | Fix |
|---|---|---|
| `Could not open input file: artisan` | You are not inside the `cics-reservation` folder | `cd cics-reservation` |
| `Access denied for user 'cics_app'@'localhost'` | Password in `.env` differs from the one in `CREATE USER` | Fix `.env`, or run `ALTER USER 'cics_app'@'localhost' IDENTIFIED BY '...'` in Workbench |
| `Failed to parse dotenv file. Encountered unexpected whitespace` | A `.env` value with a space is not quoted | Wrap the value in double quotes, for example `APP_NAME="CICS Laan"` |
| `Connection refused` on port 3306 | MySQL is not running | Start the `MySQL80` service. Do not run XAMPP's MySQL at the same time. |
| `The "intl" PHP extension is required` | php.new builds have no `intl`. Only affects `php artisan db:show` and number formatting for now. | Ignore until the team moves to the official PHP build |
| `Unable to locate file in Vite manifest` | Assets not built | `npm run build` |
| `GH007: Your push would publish a private email address` | Commit made with your real email | Set the no-reply address above, then `git commit --amend --reset-author --no-edit` |
| Registration page shows no styling | Assets not built, or Vite dev server not running | `npm run build`, or use `composer run dev` |
