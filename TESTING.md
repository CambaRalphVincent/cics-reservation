# Testing CICS Laan

This is the current test runbook. The [verification history](VERIFICATION_HISTORY.md) records past results
and their limitations. See the [contributing guide](CONTRIBUTING.md) for team review and evidence requirements.

All commands and SQL below are **manual developer steps**. Agents must not run
Git, migrations or database tests under the current project agreement. Run
PowerShell commands from your own application root: the directory containing
`artisan`, `composer.json` and this file.

## What each profile does

| Profile | Database | Use |
|---|---|---|
| `phpunit.xml` | SQLite `:memory:` | Default functional and schema checks |
| `phpunit.mysql.xml` | MySQL at `127.0.0.1:3306`, database `cics_reservation_testing`, account `cics_laan_test` | MySQL storage, collation, JSON and constraint behavior |
| `tests/Unit/TestEnvironmentTest.php` | None | Synthetic configuration, isolated profile-loading and mock-application checks |

Both application-test profiles require the private `.env.testing` file.
They do not fall back to the development `.env`. SQLite stays the default;
choosing the MySQL XML file supplies the nonsecret MySQL target values.

**Database tests may destroy every table in their selected database.**
Feature tests generally use Laravel's `RefreshDatabase`. The schema suites
use `DatabaseMigrations`, which runs `migrate:fresh` before tests and
a rollback during teardown. Selecting migration paths limits what is recreated,
not what the fresh operation can drop. A failed or interrupted run may leave
partial schema or synthetic data. The test database is disposable; it must never
contain development work, real records or a teammate's shared dataset.

Run tests sequentially. Do not use `--parallel`, start another suite against the
same MySQL database, or use the test database for the running application.

## Prepare local test settings once

Complete the runtime and dependency steps in [README.md](README.md) first.
Use the checked-in lockfiles and PHP with both `pdo_sqlite` and
`pdo_mysql`. MySQL 8.0.41 is the recorded reference environment; another
version needs compatibility verification. SQLite checks do not replace MySQL
checks for database changes.

1. Confirm you are in the application root and create the local file only if
   it does not already exist:

```powershell
Test-Path -LiteralPath artisan
if (-not (Test-Path -LiteralPath .env.testing)) {
    Copy-Item -LiteralPath .env.testing.example -Destination .env.testing
}
```

Expected: the path check is `True`; `.env.testing` exists afterward.
This changes only a missing local settings file and preserves an existing one.

2. Before entering a secret, run these read-only Git checks yourself:

```powershell
git check-ignore -v -- .env.testing
git ls-files -- .env.testing
```

The first must identify the `/.env.testing` ignore rule. The second must
print nothing. If either result differs, stop and review tracking with the leader.
An ignore rule does not remove an already-tracked file or encrypt its contents.

3. Review inherited shell settings privately. An inherited `APP_KEY`,
`APP_CONFIG_CACHE`, database or cache setting can override dotenv values.
Check the default configuration-cache location:

```powershell
Test-Path -LiteralPath bootstrap/cache/config.php
```

Expected: `False`. If configuration is cached, use the recovery guidance
below before generating a key. Also review a custom cache path if one is configured.

4. Open `.env.testing` privately. If its `APP_KEY` is blank, generate
a test key once:

```powershell
php artisan key:generate --env=testing
```

This boots the application and changes the local test settings file; it does
not run migrations. Expected: "Application key set successfully." Verify
privately that only the intended test file was updated. Do not regenerate an
existing key routinely or use `--show` when collecting shared output.

5. Keep `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:` in
`.env.testing`. SQLite can run with the MySQL password placeholder.
After provisioning MySQL, replace only
`REPLACE_WITH_YOUR_LOCAL_TEST_PASSWORD` with your own test-account password.

Keep surrounding single quotes if the password has no single quote. Otherwise,
use double quotes, escaping backslashes as `\\`, double quotes as `\"`
and dollar signs as `\$`. A single quote stays literal inside double quotes.
Never put passwords or keys in either XML profile, the example file, commits,
chat, screenshots or test reports. Dotenv errors can echo a value; redact them
before sharing.

## Provision the separate MySQL database

An existing verified setup can skip creation. Check its connection identity,
grants and disposable-data status instead. If you are unsure who owns an
existing database or account, ask the leader before changing it.

For a **new local setup**, open MySQL Workbench and connect to your local
administrator account. Using an administrator for provisioning does not make it
the application/test account. Execute one block at a time and inspect the result.

First run these read-only checks:

```sql
SELECT CURRENT_USER() AS authenticated_account,
       VERSION() AS mysql_version,
       @@port AS port,
       @@global.partial_revokes AS partial_revokes,
       @@global.mandatory_roles AS mandatory_roles;

SELECT SCHEMA_NAME
FROM information_schema.SCHEMATA
WHERE SCHEMA_NAME = 'cics_reservation_testing';

SELECT User, Host
FROM mysql.user
WHERE User = 'cics_laan_test';
```

This recipe assumes the reviewed MySQL 8.0 setup on port 3306,
`partial_revokes = 0`, empty `mandatory_roles`, and no matching schema
or account. If settings differ or either object exists, stop the creation path
and have the leader review it. Do not change global server settings to make this
recipe fit.

Create the empty schema:

```sql
CREATE DATABASE `cics_reservation_testing`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
```

Create a dedicated local account:

```sql
CREATE USER 'cics_laan_test'@'127.0.0.1' IDENTIFIED BY RANDOM PASSWORD;
```

MySQL returns the generated password in the result grid. Save it privately
before closing that result, and do not include the result in screenshots.
See [MySQL random password generation](https://dev.mysql.com/doc/refman/8.0/en/password-management.html).

Grant only the permissions used by the test migrations and data operations:

```sql
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES
ON `cics\_reservation\_testing`.*
TO 'cics_laan_test'@'127.0.0.1';

SHOW GRANTS FOR 'cics_laan_test'@'127.0.0.1';
```

Keep the backslashes in this grant. With this server setting, unescaped
underscores are database-name wildcards; backticks alone do not prevent that.
Do not add global privileges, roles or `GRANT OPTION`. The expected output
has `USAGE ON *.*` (no global privileges) and the listed permissions on
the exact escaped test schema. Unexpected grants require review.
See [MySQL GRANT rules](https://dev.mysql.com/doc/refman/8.0/en/grant.html).
The preflight checks mandatory roles because they can supply additional
permissions to users; see
[MySQL mandatory roles](https://dev.mysql.com/doc/refman/8.0/en/server-system-variables.html#sysvar_mandatory_roles).

Create a Workbench connection with these values:

| Setting | Value |
|---|---|
| Connection name | CICS Laan Testing |
| Connection method | Standard (TCP/IP) |
| Hostname | 127.0.0.1 |
| Port | 3306 |
| Username | cics_laan_test |
| Password | Your privately saved generated password |
| Default schema | cics_reservation_testing |

In that new connection, verify:

```sql
SELECT CURRENT_USER() AS authenticated_account,
       DATABASE() AS selected_database;
SHOW GRANTS;
SHOW TABLES FROM `cics_reservation_testing`;
SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME
FROM information_schema.SCHEMATA
WHERE SCHEMA_NAME = 'cics_reservation_testing';
```

Expected identity: `cics_laan_test@127.0.0.1`; selected database:
`cics_reservation_testing`; charset/collation:
`utf8mb4` / `utf8mb4_unicode_ci`. A newly created database has no
tables. Existing test tables are acceptable only when all their data is disposable.

If your development database `cics_reservation` exists, separately try:

```sql
USE `cics_reservation`;
```

Expected: error 1044, access denied. If it succeeds, stop before running tests
and review the grants. This check changes only the connection's selected schema
if it succeeds; it changes no stored data. Failure alone does not prove all
permissions are correct, so retain the grant review above.

If provisioning fails partway, note which statements succeeded and ask the
leader to review them. Do not rerun creation blindly, reset a shared account,
or drop a database to clear an error.

## Run checks manually

Start with the smallest check relevant to your change. For the test-environment
guard itself, these checks do not connect to a database:

```powershell
php -l tests/TestCase.php
php -l tests/Support/TestEnvironment.php
php -l tests/Unit/TestEnvironmentTest.php
php vendor/bin/pint --test tests/TestCase.php tests/Support/TestEnvironment.php tests/Unit/TestEnvironmentTest.php
php vendor/bin/pest --configuration=phpunit.xml tests/Unit/TestEnvironmentTest.php --do-not-record-test-run-history
```

Expected: no PHP syntax errors, Pint passes, and the synthetic unit tests pass.
The unit tests use mock applications rather than booting Laravel. Mail-profile
regressions also use isolated PHP processes to load each real PHPUnit profile
with a synthetic inherited mailer and resolve the mail configuration. They do
not load private environment files, boot Laravel or open a database/mail transport.
These checks exercise the installed PHPUnit configuration loader; review them
after a runner upgrade. The runner may write local cache files. For other
changes, select their actual files; do not use Git-dependent Pint flags such as
`--dirty` or `--diff`.

**Before each database run**, confirm the selected profile, the dedicated local
MySQL account if applicable, disposable test data, uncached configuration,
and that no other test process is using this database.

D04 is an example of a focused schema run. Replace its path with the affected
test file when working on another increment:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Database/ResourceMigrationTest.php
$LASTEXITCODE
```

Then, after the SQLite result is understood:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Database/ResourceMigrationTest.php
$LASTEXITCODE
```

After focused checks pass, run the relevant full regression profiles before
a schema checkpoint is marked verified:

```powershell
php vendor/bin/pest --configuration=phpunit.xml
$LASTEXITCODE
```

Wait for completion before starting MySQL:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml
$LASTEXITCODE
```

Expected: no failed tests and exit code `0`. SQLite deliberately skips
tests of MySQL-only storage behavior; record each skip and reason. A `WARN`
heading may reflect those skips, but inspect the output rather than assuming
every warning is expected. MySQL-only coverage must pass on MySQL. Different
profiles may have different assertion totals.

Do not substitute `composer test` or `composer run setup` for these
steps: the former clears configuration before testing, and the latter also
changes setup state and applies migrations. Do not perform a separate manual
database reset as routine test preparation.

## What the guard protects, and what it does not

[tests/TestCase.php](tests/TestCase.php) loads
[tests/Support/TestEnvironment.php](tests/Support/TestEnvironment.php) before
providers boot and before the test traits migrate. The guard rejects cached
configuration, a missing/wrong test environment file, profile/driver mismatch,
disk-backed SQLite, connection URLs, read/write overrides, an unexpected MySQL
target/account/socket, and blank or placeholder MySQL passwords.

Laravel's default cache and its named array store must use the array driver.
Spatie's permission cache must select `default` or `array`. Both XML
profiles force `CACHE_STORE=array`. These checks prevent permission
migration cache invalidation from reaching a persistent shared cache during
normal test bootstrap.

Both profiles force `MAIL_MAILER=array` and set the matching PHP server variable,
because Laravel checks `$_SERVER` before `$_ENV`. The guard also requires
`mail.default=array` and `mail.mailers.array.transport=array` before providers
boot, rejecting missing settings or an array name mapped to another transport.
Profile tests fake notifications and assert expected sends; mail-delivery tests
retain their explicit fakes. Do not test this safeguard using real SMTP settings
or credentials: the isolated regression uses a synthetic mailer name.

The guard complements restricted MySQL grants. It does not constrain arbitrary
Artisan commands, later configuration changes, deliberate additional database
connections, or tests that bypass this base class. Parallel test databases and
cached-configuration tests need a separate design review. Recheck the bootstrap
override against Laravel's parent method after framework upgrades.

## Recover and report

| Symptom | Manual response |
|---|---|
| Missing PHP driver | Check your active PHP installation and enable the appropriate extension; do not change the selected database just to pass. |
| Missing `.env.testing` | Follow the guarded copy and private-key steps above. |
| Cached configuration rejected | Review the cache path and intended local application first. Then manually run `php artisan config:clear`, which boots the application and deletes its configuration-cache file. Verify the reviewed cache file is gone before retrying. |
| Profile, target, cache or mail guard rejected | Compare the public templates and your inherited/local settings privately. Preserve the guard and correct the configuration. |
| MySQL access denied | Verify the Workbench test connection and its grants. Do not use root in the test profile or widen grants to all databases. |
| Dotenv parsing error | Fix quoting privately; redact values from any shared error. |
| Interrupted or failed migration test | Preserve sanitized failure output and inspect the disposable database state before rerunning. Do not assume teardown restored it. |
| Existing local settings need correction | Edit only the intended setting after review; do not overwrite the whole file or copy another person's credentials. |

Record the exact command, profile, date/time, exit code, pass/fail/skip counts,
assertions, relevant warnings and sanitized failure details. Identify the tested
revision with a manual Git command and note any uncommitted changes; see
[CONTRIBUTING.md](CONTRIBUTING.md). Distinguish your own execution from results
reported by someone else. Keep historical verification in
[VERIFICATION_HISTORY.md](VERIFICATION_HISTORY.md) and formal reports in the shared SDLC documents, with
private settings and real personal data excluded.

A passing migration suite proves the tested storage behavior. It does not prove
that business services, permissions, concurrency workflows, UAT or deployment
are complete.
