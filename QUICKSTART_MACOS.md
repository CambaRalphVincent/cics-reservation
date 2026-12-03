# Run CICS Laan on macOS

Use the team’s submission copy. In Terminal, type `cd` followed by a space, drag the `cics-reservation` folder from Finder into Terminal, then press Return. The folder should contain `artisan` and `composer.json`.

Already set up on this Mac? Skip to [Start the app](#start-the-app).

## First time on this Mac

**1. Check your tools.** Use PHP 8.5 with `pdo_mysql`, Composer 2, Node.js 22.x (22.13 or later) with npm, and MySQL Server 8. [Project requirements](README.md#requirements)

```sh
php --version
php --ri pdo_mysql
composer --version
node --version
npm --version
```

If you need PHP, Composer and Node on a fresh Mac with Homebrew, run the two lines below, then repeat the checks. The `export` selects the versioned tools in this Terminal window. Reuse that line in a new window if it picks up a different version. [Homebrew setup](https://brew.sh/) · [PHP 8.5](https://formulae.brew.sh/formula/php@8.5) · [Node 22](https://formulae.brew.sh/formula/node@22)

```sh
brew install php@8.5 composer node@22
export PATH="$(brew --prefix php@8.5)/bin:$(brew --prefix node@22)/bin:$PATH"
```

**2. Install the app dependencies and build the screens.** Run each line on the Mac and continue after it succeeds.

```sh
composer install
composer check-platform-reqs
npm ci
npm run build
```

**3. Create private settings.** For a Git checkout, complete the [two `.env` privacy checks](README.md#3-create-private-development-settings-once). This command creates `.env` only if it is missing.

```sh
cp -n .env.example .env
```

Open `.env` in your editor. Run the next command **only for a new `.env` with a blank `APP_KEY`**.

```sh
php artisan key:generate
```

**4. Connect to MySQL.** Start your existing local MySQL 8 server. If you need to install one, Oracle’s Mac package includes a MySQL settings pane with a **Start MySQL Server** button. [Mac installer](https://dev.mysql.com/doc/refman/8.4/en/macos-installation-pkg.html) · [MySQL settings pane](https://dev.mysql.com/doc/refman/8.4/en/macos-installation-prefpane.html)

Use the [database and account setup](README.md#4-provision-or-verify-your-local-development-database) to create or verify the database and account on this Mac. The SQL works in MySQL Workbench or the MySQL command-line client. Set `DB_PASSWORD` privately in `.env` and confirm the other settings match these values.

```dotenv
APP_ENV=local
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=cics_reservation
DB_USERNAME=cics_app
```

For the verified **new, empty** local database, create the tables. Each new migration should show `DONE`. If you have existing demo data, [check migration status and back up first](README.md#upgrading-an-existing-demo-database).

```sh
php artisan migrate --database=mysql
```

## Start the app

With MySQL running, start the web server from the `cics-reservation` folder.

```sh
php artisan serve --host=127.0.0.1
```

Open the address Artisan prints and add `/login`, usually [the local login page](http://127.0.0.1:8000/login). You should see a styled email and password form. Leave Terminal open while using the app. Press **Control-C** there to stop the server.

## Check a booking

A fresh database needs a bookable room, a verified and eligible requester with an active affiliation, and a separate reviewer assigned to the room. [Room demo setup and walkthrough](ROOM_BOOKING_DEMO.md)

Once those are ready, submit a request as the requester and note its reference. Approve it as the reviewer in a private browser window. Refresh **My reservations** in the requester’s window and confirm the same reference shows **Approved**.
