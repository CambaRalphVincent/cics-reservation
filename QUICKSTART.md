# Run CICS Laan on Windows

Open PowerShell in the `cics-reservation` folder that contains `artisan` and `composer.json`. Use the submission copy supplied by the team, or follow the [checkout instructions](README.md#1-obtain-the-agreed-starting-revision) to get the agreed version.

Already set up on this machine? Skip to [Start the app](#start-the-app).

## First time on this machine

Use PHP 8.5 with `pdo_mysql`, Composer 2, Node.js 22.13 or later in the 22.x series with npm, and MySQL Server 8. [Full requirements](README.md#requirements)

**1. Install dependencies and build the screens.** Run one line at a time. Continue after each command succeeds.

```powershell
composer install
composer check-platform-reqs
npm.cmd ci
npm.cmd run build
```

**2. Create private settings.** Follow the [privacy checks for `.env`](README.md#3-create-private-development-settings-once) if using a Git checkout. Create your settings file if it is missing.

```powershell
if (-not (Test-Path -LiteralPath .env)) { Copy-Item -LiteralPath .env.example -Destination .env }
```

Open `.env` in your editor. Generate a key **only for a new `.env` with a blank `APP_KEY`**.

```powershell
php artisan key:generate
```

**3. Connect to local MySQL.** Start your MySQL service. Follow the [database and account setup](README.md#4-provision-or-verify-your-local-development-database) to create or verify the database and its account. In `.env`, confirm these values and set `DB_PASSWORD` privately to the password for your local `cics_app` account.

```dotenv
APP_ENV=local
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=cics_reservation
DB_USERNAME=cics_app
```

**4. Create the tables.** Once you have verified the empty local database above, run the migrations. If you already have demo data, follow the [existing database instructions](README.md#upgrading-an-existing-demo-database) before applying pending migrations.

```powershell
php artisan migrate --database=mysql
```

Expect `DONE` for each new migration. If one fails, stop and keep the error for review.

## Start the app

With MySQL running, start the web server from the same folder.

```powershell
php artisan serve --host=127.0.0.1
```

Open the address Artisan prints and add `/login` (usually [the local login page](http://127.0.0.1:8000/login)). A styled form with email and password fields confirms the app is running. Leave PowerShell open while using the app. Press **Ctrl+C** there to stop it.

## Check a booking

The migrations create tables. For a booking demo, the team also needs to prepare a room with bookable dates, a verified and eligible requester with an active affiliation, and a separate reviewer assigned to that room. [Room demo setup and walkthrough](ROOM_BOOKING_DEMO.md)

With those in place, submit a room request as the requester and note its reference. Approve it in a separate browser session as the reviewer, then refresh **My reservations** as the requester. The same reference should show **Approved**.
