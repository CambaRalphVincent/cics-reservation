# CICS Laan

CICS Room and Equipment Reservation System. A CS 413 Advanced Software Engineering
project, Batangas State University Alangilan, 1st Semester AY 2026-2027.

Laravel 13 on MySQL 8, with Blade views. The project follows the
Component-Based Software Engineering process: each reused component is
qualified, adapted, composed, and verified, and its reuse type is recorded in
the commit that adds it.

Current increment: [D04 resource storage](#d04-resource-storage) is implemented;
focused and full regression suites passed in the owner-supplied SQLite and
MySQL runs. [D03 membership storage](#d03-membership-storage) is the preceding
verified schema checkpoint.
[D23 command-receipt storage](#d23-command-receipt-storage) records an earlier
checkpoint.
[D21 audit-history storage](#d21-audit-history-storage) records the earlier checkpoint.
[AD-07 self-service deletion restriction](#ad-07-self-service-account-deletion)
remains the latest account-behavior change. Earlier test reports describe
the behavior at their respective checkpoints.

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

The default test profile uses an in-memory SQLite database. An explicit MySQL
profile is also available for checking MySQL-specific behavior.

## Separate test configuration

Run the commands in this section from the application folder:
`C:\src\component-based-software-engineering\cics-reservation` on this laptop.

| File | Purpose |
|---|---|
| `phpunit.xml` | Default SQLite `:memory:` tests |
| `phpunit.mysql.xml` | Opt-in tests using `127.0.0.1:3306`, database `cics_reservation_testing`, account `cics_laan_test` |
| `.env.testing.example` | Shareable template with a password placeholder |
| `.env.testing` | Ignored local test settings, test encryption key, and test password |
| `tests/Support/TestEnvironment.php` | Rejects unsafe effective test settings without connecting to a database |

On this laptop, `.env.testing` has been prepared with a fresh local test key and
a password placeholder. On another checkout, copy `.env.testing.example` to
`.env.testing` (only if the local file does not already exist), then generate a
test key with `php artisan key:generate --env=testing`. That command changes the
local test settings file. Never copy production credentials into test settings.

In `.env.testing`, replace only `REPLACE_WITH_YOUR_LOCAL_TEST_PASSWORD` with the
password already saved for the dedicated test account. Keep it private. Keep the
surrounding single quotes if the password contains no single quote. Otherwise,
use double quotes and escape backslashes as `\\`, double quotes as `\"`, and
dollar signs as `\$`; a single quote stays literal inside double quotes. Do not
put a password in either XML profile or in `.env.testing.example`. If dotenv
reports a parsing error, do not share its full output: it may include the value.

Keep `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:` in `.env.testing`.
The MySQL XML profile supplies its own nonsecret target values when selected.
The SQLite profile works while the MySQL password placeholder is still present.
Application tests require `.env.testing`; they do not fall back to `.env`.

Verify the local file is excluded before entering credentials. Run these Git
commands yourself from the application folder:

```powershell
git check-ignore -v -- .env.testing
git ls-files -- .env.testing
```

These are read-only. The first should identify the `/.env.testing` ignore rule;
the second should print nothing. If the file is tracked, stop before entering a
password and review its tracking separately. An ignore rule is not encryption
and does not remove a file that Git already tracks.

**Configuration-only verification (no database access):**

```powershell
php -l tests/TestCase.php
php -l tests/Support/TestEnvironment.php
php -l tests/Unit/TestEnvironmentTest.php
php vendor/bin/pint --test tests/TestCase.php tests/Support/TestEnvironment.php tests/Unit/TestEnvironmentTest.php
php vendor/bin/pest tests/Unit/TestEnvironmentTest.php --do-not-record-test-run-history
```

The unit checks use synthetic configuration and mock applications. They do not
boot Laravel, connect to MySQL or SQLite, or run migrations.

**Database test commands for a later, explicitly approved step:**

```powershell
# Default SQLite profile:
php vendor/bin/pest --configuration=phpunit.xml
# Dedicated MySQL profile:
php vendor/bin/pest --configuration=phpunit.mysql.xml
```

Do not run these full-suite commands during configuration setup. Feature tests
use `RefreshDatabase`, which can rebuild the selected database. Only disposable
test data belongs in `cics_reservation_testing`. Keep the test account restricted
to that exact database; the PHP guard complements the MySQL grants.

`Tests\TestCase::createApplication()` installs checks before providers boot and
before `RefreshDatabase` runs. It rejects cached configuration, unexpected
environment files, driver/profile mismatches, connection URLs, read/write
overrides, disk-backed SQLite, unexpected MySQL targets/accounts/sockets, and
missing or placeholder MySQL passwords. Both PHPUnit profiles force
`CACHE_STORE=array`. The guard also requires the effective default store and
the named array store's driver to be `array`, and the permission cache store to
be either `default` or `array`. Persistent, missing or unresolved permission
cache settings are rejected before providers boot, including on SQLite.
This prevents the permission migration's cache invalidation from reaching a
shared file, database or network cache. Inherited shell variables can cause a
safe refusal: review them instead of bypassing the check. After reviewing any
configuration-cache error, `php artisan config:clear` removes the cache file;
it is a separate manual step, not part of this setup.

This setup supports one local test database, sequential runs, and the existing
default-connection tests. Parallel databases, explicit additional connections,
and tests using cached configuration need a separate design review. Recheck the
`createApplication()` override against Laravel's parent method after a framework
upgrade. The guard is not a restriction on arbitrary Artisan commands or tests
that deliberately change configuration later.

To undo the test setup, restore only the reviewed test-profile, test-bootstrap,
and README changes. Keep `.env.testing` ignored while it contains local values.
No database deletion is needed to reverse these file changes.

For manual review, run `git status --short`, `git diff --check`, and
`git diff -- .gitignore phpunit.xml tests/TestCase.php README.md` from the same
application folder. These read-only commands show changes and whitespace issues;
an empty `git diff --check` result means no whitespace errors were found. Git's
ordinary diff omits untracked new files, so also inspect `phpunit.mysql.xml`,
`.env.testing.example`, `tests/Support/TestEnvironment.php`, and
`tests/Unit/TestEnvironmentTest.php` in the editor. Keep the local `.env.testing`
out of shared output and staging.

## D01 user identity migration verification

`database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php`
adds the first five CICS identity fields to the existing `users` table. The
original authentication migration, existing columns and unique email remain
unchanged. Creating this file does not apply it to a database.

| Added field | Storage and default |
|---|---|
| `eligibility_state` | `VARCHAR(16)`, required, default `pending` |
| `eligibility_confirmed_by` | Nullable unsigned BIGINT; references `users.id`, with restricted deletion |
| `eligibility_confirmed_at` | Nullable `DATETIME(6)`; planned application convention: UTC |
| `identity_revision` | Unsigned BIGINT, required, default `0` |
| `email_revision` | Unsigned BIGINT, required, default `0` |

An index on `(eligibility_state, id)` supports reviewing accounts by state and
ID. Existing and new users receive pending eligibility; a verified email alone
does not set it to confirmed. The confirmation foreign key preserves a
referenced actor rather than deleting or clearing that relationship.

This migration adds storage only. It does not implement eligibility approval,
email-change handling, automatic revision increments, protected booking routes,
or AD-07's ban on self-service deletion. The User model's fillable fields are
unchanged. Later server-side services must restrict eligibility to `pending`,
`confirmed` or `withdrawn`; require an authorized, independent confirmer and
timestamp for confirmed state; clear both for other states; and control revision
increments. These state/provenance rules are not yet database CHECK constraints.
The foreign key proves actor existence, not administrator authority.

The migration uses Laravel's existing schema builder for both profiles.
SQLite does not enforce MySQL VARCHAR lengths or unsigned integers, and does
not supply MySQL's `DATETIME(6)` semantics. MySQL storage checks therefore have
their own case in `tests/Feature/Database/UserIdentityMigrationTest.php`.

The seven D01 tests cover pending defaults regardless of verification,
upgrade and rollback with existing authentication data, confirmation references
and microseconds, missing actors, restricted actor deletion, index order, and
MySQL types/negative revisions. The standalone PHPUnit class uses
`DatabaseMigrations` rather than the Pest closure tests' `RefreshDatabase`
transactions: MySQL DDL may commit implicitly. Its fixture runs only the original
users migration and D01, so later domain migrations cannot change this fixture.
It still inherits the guarded `Tests\TestCase` and both existing test profiles.

**Status: verified in the SQLite and dedicated MySQL test environments.**
The project owner supplied these full-suite results, recorded on 8 October 2026:

| Recorded command | Passed | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|
| `php vendor/bin/pest --configuration=phpunit.xml` | 54 | 1 | 131 | 3.52 s |
| `php vendor/bin/pest --configuration=phpunit.mysql.xml` | 55 | 0 | 142 | 8.99 s |

All 48 baseline cases remain present, with seven D01 cases added. SQLite's one
skip is the MySQL-only storage check; its `WARN` label is expected. MySQL passes
all seven D01 cases. These runs verify the tested schema behavior and existing
regressions; they do not establish deployment to the development database or
completion of eligibility workflows. At that checkpoint, the account-deletion
test expected success and AD-07 was unimplemented; see the later AD-07 section.

The [D01 test report](<../5 Testing & QA/laan-d01-test-report.docx>) and its
[evidence manifest](<../5 Testing & QA/evidence/d01-v1.0/evidence-manifest.json>)
record scope, limitations and unchanged output copies. The original 48-test
baseline report is retained. The transcripts contain no execution timestamp,
explicit exit code or Git revision; the recording date is not an execution
timestamp. Individual durations are not a database benchmark. No tests were
rerun to prepare the documentation.

If later changes warrant a separately authorized focused rerun, start with
SQLite from `C:\src\component-based-software-engineering\cics-reservation`:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Database/UserIdentityMigrationTest.php
```

After reviewing that result, the focused dedicated MySQL command is:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Database/UserIdentityMigrationTest.php
```

**These are destructive database integration tests.** They run `migrate:fresh`
and rollback operations. Use only SQLite `:memory:` or the confirmed disposable
`cics_reservation_testing` database. Do not run them against data to retain.
The MySQL-only case is intentionally skipped on SQLite. A future full-suite run
also discovers the new migration and these tests; recheck the target before it.

Rollback removes the five identity fields and the added constraints/index while
retaining the original authentication columns. It discards any stored eligibility
and revision values; migrating again restores defaults, not that history. Once
that history matters, prefer a reviewed forward fix or verified backup/restore.
MySQL DDL may partly apply before a failure; inspect the schema and migration
ledger before retrying. Execution, rollback and any recovery remain separate
authorized steps. Before application, the file changes alone can be withdrawn
without changing database data.

## D02 affiliations migration verification

`database/migrations/2026_10_08_000100_create_affiliations_table.php` prepares
the affiliation catalogue from Design v0.6. The migration creates one new table;
the existing users table and D01 migration are preserved.

| Field | Storage and purpose |
|---|---|
| `id` | Unsigned BIGINT primary key generated by the database |
| `kind` | Required `VARCHAR(16)`; intended values are `organization` and `department` |
| `name` | Required `VARCHAR(160)` display name |
| `normalized_name` | Required `VARCHAR(160)` duplicate-checking key |
| `adviser_or_head_name` | Required `VARCHAR(160)` signatory display name |
| `active` | Required boolean column, default `false` |

Inactive by default is a conservative implementation choice: a later authorized
administrative action must deliberately activate the entry. The unique index
on `(kind, normalized_name)` reserves a name even while its row is inactive.
The same key may exist once in each kind. Deactivation updates the flag and
retains the row and ID. This increment adds no timestamps, seed data, user
links or user-facing affiliation administration. D03 will add memberships and
their reference-retention foreign keys; D21 will supply business audit history.

**Storage and service responsibilities:** this migration stores a supplied
normalized name; it does not compute or verify one. Later services must trim
display names, derive lowercase trimmed keys consistently, validate lengths
and nonempty values, allow only the two kinds, require actual booleans, and
authorize changes. Plain `VARCHAR` and boolean/tinyint columns do not enforce
those value rules. There are no kind or boolean CHECK constraints in this
increment. The design's controlled-kind checkpoint remains pending. Preserve
the approved `VARCHAR(16)` design rather than silently changing it to native
MySQL ENUM. Approval, activation, audit and reference retention are not complete
application workflows yet; no administration endpoint is exposed here.

The table inherits the existing MySQL `utf8mb4_unicode_ci` configuration. Its
unique key treats case/accent equivalents and trailing spaces as equal.
SQLite's default binary comparison differs, so it cannot establish these MySQL
semantics. Shared tests use identical already-normalized keys, while dedicated
MySQL tests qualify the inherited comparison and storage widths. A future
change to name-comparison policy needs a reviewed collation/data migration.

`tests/Feature/Database/AffiliationMigrationTest.php` covers eight cases:
both kinds sharing a name with inactive defaults; duplicate-name rejection;
deactivation with the name retained; required fields rejecting null; a failed
conflicting rename preserving the record; D02 upgrade/rollback/reapply preserving
D01 user data and its FK/index; MySQL types/collation/160-character boundaries;
and MySQL case/accent/trailing-space collisions. Fixtures use fictional labels.
The two MySQL-only cases are intentionally skipped on SQLite. As with D01, a
standalone PHPUnit class uses `DatabaseMigrations` outside transaction-based
test setup, with only the original users, D01 and D02 migrations in its fixture.
Both existing profiles and the test-environment guard remain in use.

**Status: verified within the tested storage scope.** The project owner supplied
these results; no application tests were rerun to prepare the documentation:

| Run | Passed | Skipped | Assertions | Duration |
|---|---|---|---|---|
| Focused D02 SQLite | 6 | 2 | 34 | 73.77 s |
| Focused D02 MySQL | 8 | 0 | 57 | 6.55 s |
| Full SQLite suite | 60 | 3 | 165 | 16.25 s |
| Full MySQL suite | 63 | 0 | 199 | 13.72 s |

Each full suite lists the same 63 cases across 12 test files, retaining all 48
baseline and seven D01 cases. SQLite skips two D02 MySQL-specific cases and one
D01 storage case; all three pass on MySQL. Durations are observations, not
database performance comparisons. These results do not establish that the
development database is migrated or that pending services and authorization
are complete. At that checkpoint, AD-06 and AD-07 were pending and the existing
test permitting self-service account deletion passed; see the later AD-07 section.

The [D02 Affiliations Test Report v1.0](<../5 Testing & QA/laan-d02-test-report.docx>)
and [evidence manifest](<../5 Testing & QA/evidence/d02-v1.0/evidence-manifest.json>)
record scope, limitations and provenance. Two attachment transcripts are copied
unchanged; focused SQLite is a separately labeled chat transcription. No
execution timestamp, explicit process exit code or Git revision was supplied.
Preparation-time source hashes identify inspected files, not an independently
attested execution snapshot. The baseline and D01 records remain unchanged.

When a later change warrants an authorized rerun, start with the focused
SQLite command from
`C:\src\component-based-software-engineering\cics-reservation`:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Database/AffiliationMigrationTest.php
```

After reviewing the SQLite result, the dedicated MySQL command is:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Database/AffiliationMigrationTest.php
```

These tests run `migrate:fresh` and rollback/reapply operations. Use only SQLite
`:memory:` or the confirmed disposable `cics_reservation_testing` database.
Full-suite runs also discover D02. Do not run tests against data to keep.
Rollback drops `affiliations` and all its rows; recreation produces an empty
table. Once D03 or other referencing tables exist, review reverse dependency
order before rollback. Retained data needs a reviewed forward fix or verified
backup/restore. No package installation or database execution was part of this
documentation update. The permission-package review and preparation follow
below. Design v0.6 places the package permission migration and D21/D23
foundations before D03 memberships.

## Permission component installation and preparation

**Status recorded on 9 October 2026: dependencies installed; permission schema,
test-cache safeguards and regression suites verified in the disposable SQLite
and MySQL test environments. User-role integration and application authorization
remain pending.**

The owner-selected `spatie/laravel-permission` version **8.3.0** is an application
dependency. Composer also installed `spatie/laravel-package-tools` **1.93.3**.
Both declare the MIT license. The lockfile retains all 133 pre-existing package
records unchanged; no existing dependency was updated or removed. Permission
8.3.0 resolves to source reference
`60e8ed5b2fbf043c2264433fc2680c76b8b66aa6`, matching Design v0.6.

The exact `8.3.0` requirement is intentional for this qualification milestone.
`composer validate --strict` reports a valid manifest but exits 1 for its general
warning against exact semantic-version constraints. Keep that warning visible;
review the version constraint and security updates at the next dependency
review. Do not bypass platform or advisory checks to install a replacement.

### Prepared files and package boundaries

- `config/permission.php` is copied from the installed package configuration.
  Its only customization is an explicit `testing => false` setting and comment.
  Teams, wildcard permissions and role/permission names in exception messages
  remain disabled. Package models and the default permission cache store remain
  unchanged. The future single `web` guard is a User/role integration rule, not
  an invented setting in this configuration file.
- `database/migrations/2026_10_08_000050_create_permission_tables.php` is a
  byte-identical copy of the installed package migration stub. Its filename
  places it after D01 and before D02 in a fresh migration sequence. The existing
  migration names and contents were preserved. The sequence number is ordering
  metadata, not a claim that this file ran on 8 October.
- The migration defines the standard `permissions`, `roles`,
  `model_has_permissions`, `model_has_roles` and `role_has_permissions` tables.
  Keep their upstream keys and cascades. Polymorphic model links have no users
  foreign key; later administrative services must resolve an allowed existing
  User and validate their targets.
- Laravel's package-discovery manifest was rebuilt through its
  `PackageManifest::build()` API without loading dotenv or booting the
  application/providers. The published files were prepared directly from the
  package sources; no Artisan command was run. Generated/vendor files were
  handled by Composer or the framework, not hand-edited.

`App\Models\User` still has no `HasRoles` trait. The installation added no roles,
grants, seed data, new routes, policy callbacks or administrative accounts. At
installation, AD-06 and AD-07 were pending. The later AD-07 section records the
deletion restriction; installation alone does not implement CICS authorization.

### Installation verification and remaining integration

The dependency preview and installation both proposed exactly two additions.
Composer ran with scripts and plugins disabled, using PHP ZIP extraction and
per-process subprocess restrictions so no Git process could run. The root
version used for this operation was temporary metadata, not a Git revision.
The broad Composer setup/post-update scripts did not run; Laravel assets and
Boost instructions were not regenerated.

Passed: Composer platform requirements against the lockfile; the final
`composer audit --locked --format=json` reported no known advisories and no
abandoned packages; PHP syntax checks passed for both prepared PHP files;
dependency preservation and source-copy checks passed. Strict Composer
validation has the exact-version warning described above. During that installation
step, no application tests, migrations, database queries or role assignments were
run. The earlier baseline, D01 and D02 results predate this package addition;
the subsequent permission verification is recorded below.

Array-cache enforcement and focused package schema/configuration tests have
passed in the owner-supplied runs below. The package
migration clears the configured permission cache during `up()`; using a database
cache requires its tables to exist first. Existing D01/D02 fixtures remain
scoped to their own migrations. A future full-suite run will discover the new
permission migration, so it is a database-changing action and requires a
confirmed disposable target.

Later User integration needs grant/deny, guard mismatch, cache/revocation,
registration-injection and authentication/profile regression tests. Enforce
AD-07 before assigning real administrative grants: upstream Eloquent deletion
hooks detach grants before the user deletion, whereas D01 can reject deletion
of a referenced confirmer. Denial must preserve both the account and grants.
Keep contextual policy-action names distinct from package permission names;
ownership, resource scope and AD-02/03 checks must still execute. Do not add a
blanket administrator bypass. D21/D23 must precede exposed administrative
mutations, followed by D03 in the approved sequence.

### Permission schema verification

**Status recorded on 9 October 2026: verified within the tested configuration
and storage scope.** Test preparation changed only the two test profiles, the
existing safety guard and its unit tests, this README, and the new
`tests/Feature/Database/PermissionMigrationTest.php`. The package configuration,
upstream migration, dependencies, User model and earlier D01/D02 tests were
preserved. The project owner subsequently supplied the results below; no tests
were rerun for this documentation update.

The guard's synthetic unit cases cover both database profiles, default and
explicit array permission caching, rejection of persistent or missing settings,
and an array store name incorrectly mapped to a persistent driver. They also
check that both XML profiles force array caching and that errors do not expose
the rejected cache-store value. These unit tests do not boot Laravel or open a
database/cache connection.

The focused migration fixture uses the existing standalone `DatabaseMigrations`
pattern, outside transaction-wrapped tests. It prepares the original users,
D01 identity and D02 affiliation migrations, then applies the permission
migration as its own final batch. Laravel chooses rollback candidates before
filtering by path: a separate final batch makes a one-step permission rollback
target the intended migration even though D02 has a later filename.

Verified coverage includes the five-table non-team schema, unique names within
each guard, duplicate pivot rejection, polymorphic model distinctions, missing
role/permission references, scoped deletion cascades, and rollback/reapply with
existing identity and affiliation data. One MySQL-only case checks unsigned
key types, text widths, the 255/256-character name boundary and inherited
`utf8mb4_unicode_ci` name comparison; SQLite intentionally skips this case.
The configuration case checks that Laravel and Spatie resolve the same array
cache instance. Cache checks use only the array store:
`up()` must clear the permission key while retaining an unrelated key. Upstream
`down()` does not clear cache; that limitation is kept visible. Query Builder
fixtures qualify storage behavior, not grant/deny decisions or real role
assignments. Polymorphic model links have no users foreign key, and schema
constraints do not enforce matching guards across a role-permission link.
Those checks remain responsibilities of the later package/service integration.

| Owner-supplied run | Passed | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|
| Synthetic test-environment unit tests | 52 | 0 | 84 | 0.42 s |
| Focused permission SQLite | 7 | 1 | 169 | 1.49 s |
| Focused permission MySQL | 8 | 0 | 203 | 9.11 s |
| Full SQLite suite | 96 | 4 | 391 | 3.35 s |
| Full MySQL suite | 100 | 0 | 459 | 21.98 s |

The full-suite transcripts list the same 100 cases across 13 groups. SQLite's
four intentional skips are the two D02 affiliation storage/collation cases,
one permission storage/collation case and one D01 identity storage case; all
four pass on MySQL. The unit run also reports a deprecated CLI-option warning:
it used `--do-not-cache-result`. The commands below use the installed PHPUnit's
replacement, `--do-not-record-test-run-history`; that revised command has not
been rerun, and the original transcript remains unchanged.

The [Permission Component Test Report v1.0](<../5 Testing & QA/laan-permission-test-report.docx>)
and [evidence manifest](<../5 Testing & QA/evidence/permission-v1.0/evidence-manifest.json>)
record the results, preserved attachment outputs, separately labeled focused
chat records, and limitations. These are owner-supplied results, not independently
rerun checks. The recording date is not an execution timestamp; the transcripts
provide no execution timestamp, explicit process exit code or tested Git revision.
Individual durations are observations, not performance comparisons.

In those recorded runs, the self-service account-deletion success test still
passed. `HasRoles`, AD-06 email lifecycle rules, AD-07 self-deletion denial,
service authorization, resource scope, independent approval/custody and full
business workflows were pending. The later AD-07 section records the new deletion
restriction and its separate verification status. Passing the earlier tests does
not establish development deployment, UAT, production readiness or complete CICS
business acceptance.

If later changes warrant an authorized rerun, use this order from the application
folder and review each result before continuing:

```powershell
# Synthetic safety checks; no application boot or database access:
php vendor/bin/pest --configuration=phpunit.xml tests/Unit/TestEnvironmentTest.php --do-not-record-test-run-history

# Rebuilds only the disposable SQLite in-memory database:
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Database/PermissionMigrationTest.php

# Rebuilds the confirmed disposable cics_reservation_testing database:
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Database/PermissionMigrationTest.php
```

The feature tests run `migrate:fresh`, insert synthetic rows, delete fixture
rows, and rollback/reapply the package schema. The MySQL run erases the existing
contents of the test database even though its fixture uses selected migration
paths. Confirm the dedicated target remains disposable; keep the existing test
account's database restriction. A guard failure means review the configuration,
not bypass it. Run sequentially; use a later reviewed rerun after a failure.
Teardown rolls back the final permission batch; foundation tables and synthetic
foundation rows may remain until the next fresh run. An empty test database is
not a promised postcondition.
Full-suite regression runs follow successful focused checks in a separate step.
The reported full suites have already passed; this documentation update does not
require rerunning them. No production/development database needs migration for
this record.

To withdraw the test preparation, review only the profile, guard, unit-test and
README edits and the new permission test file. The package migration itself
stays unchanged. File restoration after a test run cannot restore erased database
contents; only disposable data should ever be used here. The next checkpoint is
reviewing and manually committing the cache safeguards, tests and documentation,
then continuing the shared identity and authorization foundations.

### CBSE evidence and recovery

This is component installation, configuration and tested schema evidence for
CQ-03/C01: reuse of the package's standard schema with its storage contracts
checked against both database profiles. Public role/permission APIs, User
integration and CICS authorization rules still need qualification. This is
not completed white-box source adaptation or complete CBSE qualification.
Retain the resolved versions, original migration stub and configuration
comparison when explaining the reuse to the professor.

Preparation snapshots and the verification record are retained in the
workspace's `tmp/permission-preparation-20261009` folder. Before any database
execution, recovery can restore the captured Composer manifest/lockfile pair,
restore dependencies from that lockfile with controlled scripts, withdraw only
these new configuration/migration files, and rebuild discovery. Preserve all
unrelated work; recovery itself remains a reviewed action. After migration or
grant creation, this file-only recovery is insufficient: package rollback drops
all five tables and grant data, and its standard `down()` does not clear the
permission cache. Review backup/restore, dependent tables and cache invalidation
before any later rollback.

## AD-07 self-service account deletion

**Status recorded on 10 October 2026: implemented; focused and full regression
suites passed in the owner-supplied SQLite and dedicated MySQL test runs.**
PHP syntax checks and scoped Pint checks passed. The notice partial compiled
and parsed in memory without application bootstrap or a database connection;
interactive browser inspection remains pending. The supplied profile tests also
verify the rendered HTML notice and absence of the old deletion controls.

The accepted classroom-demonstration rule disables self-service deletion while
account-closure and retention rules remain deferred. The prior permission report
and its 100-case results describe the earlier source and are not verification of
this change.

The authenticated `DELETE /profile` route still calls
`ProfileController::destroy()`. It now immediately returns HTTP 403 through
Laravel's `abort()` helper, before password validation, logout, model deletion,
or session invalidation. A valid password cannot override this restriction.
The controller adds no database queries or writes. Existing authentication and
CSRF middleware remain in place; the request is not authorized by hiding a button.

The existing `profile/partials/delete-user-form.blade.php` partial now displays
an account-retention notice, with no deletion form, button or modal. Its filename
and the parent view's include are retained to keep the change small. Profile
name/email editing and password updates keep their existing paths.

`tests/Feature/ProfileTest.php` now contains eight expanded cases: the three
existing profile/read-update cases, three denied-deletion password variants,
one referenced-confirmer case, and one guest case. The checks cover the notice
and absence of the old deletion controls; 403 with correct, wrong and missing
passwords; unchanged stored account fields, authentication and session data;
preserved confirmation references; and guest redirection to login. These checks
passed in both supplied focused runs and both full suites. Framework feature
tests bypass CSRF validation by default, so these tests do not independently
qualify CSRF.

| Owner-supplied run | Passed | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|
| Focused profile SQLite | 8 | 0 | 55 | 33.50 s |
| Focused profile MySQL | 8 | 0 | 55 | 2.62 s |
| Full SQLite suite | 99 | 4 | 425 | 10.50 s |
| Full MySQL suite | 103 | 0 | 493 | 22.75 s |

The full transcripts list the same 103 expanded cases in the same order across
13 test-file groups. SQLite's four expected skips cover two affiliation cases,
one permission case and one identity case with MySQL-specific storage behavior;
all four pass on MySQL. There are no reported failures. Compared with the earlier
100-case permission checkpoint, 98 case names are retained and two old deletion
cases are replaced by five denial/preservation cases, giving 103 cases overall.
Retained case names do not imply unchanged assertions: the profile-page test
also gained notice/control checks. Focused runs are subsets of the full suites.

Evidence was supplied in this project conversation as two inline focused results
and two full-suite text attachments. No application tests, database commands or
Git commands were rerun to record these results. The recording date is not an
execution timestamp; the outputs provide no execution timestamp, explicit
process exit code or tested Git revision. Durations are individual observations,
not performance comparisons. The earlier reports and raw evidence remain unchanged.

This is **white-box source adaptation** of Breeze-generated application code:
the generic deletion handler and form are adapted to AD-07, while Laravel's
routing, authentication, response handling and testing APIs are reused. No
dependencies, migrations, User traits, roles or administrative workflows are
added. Denial happens before Eloquent deletion callbacks, avoiding logout on a
restricted-delete failure and future permission-detachment side effects.
This endpoint restriction is not a global prohibition on programmatic deletion.
Reservation/audit record preservation and assigned-role integration need their
own tests when those workflows are implemented. AD-06 remains pending.

For a later authorized rerun after code changes, use the commands below from
`C:\src\component-based-software-engineering\cics-reservation`, reviewing each
result before moving to the next. No rerun is needed for this documentation
update. Start with SQLite:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/ProfileTest.php
```

Expected: eight passing profile cases, with no skipped cases. After reviewing
that result, confirm the MySQL test target is still disposable before running:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/ProfileTest.php
```

Feature tests use `RefreshDatabase`; the MySQL command can erase all contents of
`cics_reservation_testing` before creating synthetic fixtures. Keep the existing
test guard and restricted `cics_laan_test` account. No development database
migration is needed for AD-07. Do not use these commands on data to retain.

After focused checks pass, run each full suite sequentially to cover the existing
profile, password, authentication and database regressions:

```powershell
php vendor/bin/pest --configuration=phpunit.xml
php vendor/bin/pest --configuration=phpunit.mysql.xml
```

Review this four-file change before committing: the controller, existing partial,
profile tests and README. No database rollback is needed for the code change.
Restoring the old controller would re-enable self-service deletion, so keep the
server restriction until a later account-closure policy explicitly replaces it.

## D21 audit-history storage

**Status recorded on 10 October 2026: migration and focused tests implemented;
focused and full regression suites passed in the owner's SQLite and MySQL runs.**
This verifies the audit-storage prerequisite for AD-06 in Design v0.6 within
the tested scope. It does not establish application to a development database
or implementation of the audited services. The assistant did not run database
commands. The previous AD-07 results remain a record of the earlier source.

`database/migrations/2026_10_10_000000_create_audit_events_table.php` creates one
new table using Laravel's Schema Builder. It does not change existing tables,
routes, account behavior, package configuration or dependencies.
MySQL explicitly uses InnoDB for foreign-key and transaction support; SQLite
ignores this MySQL engine setting.

| Column | Storage and responsibility |
|---|---|
| `id` | Unsigned BIGINT primary key, generated by the database |
| `event_key` | Required VARCHAR(64), globally unique across actors and subjects |
| `actor_id` | Optional unsigned BIGINT FK to `users.id`; restrict actor deletion |
| `subject_type`, `subject_id` | Required VARCHAR(80) and unsigned BIGINT; subject resolution belongs to the future service |
| `event_type` | Required VARCHAR(80) |
| `before`, `after` | Required JSON values; JSON literal `null` represents an absent snapshot, while SQL `NULL` is rejected |
| `reason` | Optional TEXT |
| `recorded_at` | Required DATETIME(6); application convention is UTC |

The ordered `(subject_type, subject_id, recorded_at, id)` index supports a
subject's history with a stable ID tie-breaker. It adds index-maintenance cost
on writes; no workload or query-plan benchmark has been performed. There are
no automatic `created_at` or `updated_at` columns. The event-key unique index
inherits the database comparison rules: this MySQL profile uses
`utf8mb4_unicode_ci`, including case/accent/trailing-space equivalence. SQLite's
default comparison differs. Future services must generate canonical event keys;
D23's separately specified case-sensitive command keys are not implemented here.

This schema permits an actorless row but cannot prove it is a system event.
Restricting null actors to system events, resolving allowlisted subject types,
authorizing reads/writes, excluding passwords/tokens/links and unnecessary
personal data, and enforcing append-only writes remain audited-service work.
The migration does not install triggers or a model-level deletion prohibition.
A database user with direct write privileges can still change audit rows.
D23 receipts, administrative commands and AD-06 account transitions remain pending.

`tests/Feature/Database/AuditEventMigrationTest.php` follows the existing
standalone `DatabaseMigrations` pattern, outside Pest's feature-wide transaction
wrapper. It prepares the original users, D01 identity, permission and D02
affiliation migrations, then applies D21 in its own final batch. Scoped rollback
checks the latest migration and the actual table removal, avoiding a silent
no-op caused by Laravel selecting rollback candidates before filtering paths.

The ten focused cases cover fields/indexes, attributed and system-style fixtures,
JSON round trips, required values, global event-key uniqueness, actor constraints,
stable subject-history ordering, foundation preservation through upgrade and
rollback/reapply, and transaction rollback on an audit-key conflict. The last
check verifies storage rollback using synthetic operations, not an implemented
AD-06 service. The two MySQL-only cases cover InnoDB, native storage/JSON validation,
length and unsigned limits, microseconds and inherited event-key comparison.
SQLite stores these JSON columns as text and does not reproduce those MySQL
constraints. The MySQL expectations follow its [JSON reference](https://dev.mysql.com/doc/refman/8.0/en/json.html)
and [error reference](https://dev.mysql.com/doc/mysql-errors/8.0/en/server-error-reference.html).

**Assistant checks on 10 October 2026: passed.** These syntax and formatting
checks do not apply migrations or verify database behavior:

```powershell
php -l database/migrations/2026_10_10_000000_create_audit_events_table.php
php -l tests/Feature/Database/AuditEventMigrationTest.php
php vendor/bin/pint --test database/migrations/2026_10_10_000000_create_audit_events_table.php tests/Feature/Database/AuditEventMigrationTest.php
```

**Owner-supplied verification results recorded on 10 October 2026:**

| Run | Passed | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|
| Focused D21 / SQLite | 8 | 2 | 83 | 1.11 s |
| Focused D21 / MySQL | 10 | 0 | 120 | 10.58 s |
| Full suite / SQLite | 107 | 6 | 508 | 3.75 s |
| Full suite / MySQL | 113 | 0 | 613 | 31.98 s |

No failures were reported. SQLite's six skips are intentional MySQL-only cases:
two affiliation, two audit-event, one permission and one identity check. The
full runs include the authentication, profile and earlier foundation regressions.
Focused runs are subsets of the full suites; these counts should not be summed
as independent coverage.

Evidence was supplied in this conversation as two inline focused results and
two full-suite text attachments. The recording date is not an execution
timestamp; the outputs supply no execution timestamp, explicit process exit
code or tested Git revision. Durations describe those individual runs and are
not performance benchmarks. No tests or database commands were rerun to record
these results, and earlier evidence was preserved.

**Manual commands for a later rerun after code changes:** run from
`C:\src\component-based-software-engineering\cics-reservation`. No rerun is needed
for this documentation update. Keep the existing test guard, profiles and
private `.env.testing` configuration. Start with:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Database/AuditEventMigrationTest.php
```

Expected: eight passing cases and two intentional MySQL-only skips. Review the
result before the next step. After confirming that the dedicated MySQL target
still contains only disposable test data, run:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Database/AuditEventMigrationTest.php
```

Expected: ten passing cases with no skips, matching the recorded run above.
The fixture runs `migrate:fresh`, inserts synthetic rows and performs
rollback/reapply. The MySQL command can erase all existing contents of
`cics_reservation_testing`, even though its migration list is scoped. Teardown
rolls back the final D21 batch; foundation tables and fixture rows may remain
until the next fresh run. Keep these operations limited to disposable targets.
After both focused runs pass, check the full SQLite and MySQL suites separately:

```powershell
php vendor/bin/pest --configuration=phpunit.xml
php vendor/bin/pest --configuration=phpunit.mysql.xml
```

Full-suite runs automatically discover the new migration and tests. Review each
result before the next command; the recorded full-suite counts above describe
this checkpoint rather than a fixed target for future changes.

Rollback drops `audit_events` and all its history; reapplying creates an empty
table and does not restore those rows. Once applied to retained data, use a
reviewed forward correction or verified backup/restore instead of treating
rollback as data recovery. Before application, withdrawing the two new files
and this documentation requires no database rollback. Existing migrations are
unchanged. No development-database migration is needed for this test-preparation
step. This increment demonstrates custom audit-schema construction using reused
Laravel migration/testing APIs; it does not install an audit package or complete
the audited-service component.

## D23 command-receipt storage

**Status recorded on 10 October 2026: migration and focused tests implemented;
focused and full regression suites passed in the owner's SQLite and MySQL runs.**
This verifies receipt storage within the tested scope; it does not establish
application to a development database or implementation of the command service.
The assistant did not run database commands. Design v0.6 places D21 and D23
before D03 memberships and before exposing authenticated administrative mutations.
The earlier D21 results remain a record of that preceding checkpoint.

`database/migrations/2026_10_10_000100_create_command_receipts_table.php` adds one
table using Laravel's Schema Builder. Existing tables and migrations are
unchanged. MySQL explicitly uses InnoDB for foreign-key and transaction support;
SQLite ignores that engine setting. There are no automatic timestamps.

| Column | Storage and responsibility |
|---|---|
| `id` | Unsigned BIGINT primary key, generated by the database |
| `actor_id` | Required unsigned BIGINT FK to `users.id`; restrict actor deletion |
| `operation` | Required VARCHAR(80); the future service supplies a canonical operation name |
| `idempotency_key` | Required VARCHAR(128), with case-sensitive comparison |
| `payload_hash` | Required CHAR(64); canonical payload hashing and digest validation belong to the future service |
| `result` | Required JSON; the future service stores a minimal authorized result |
| `committed_at` | Required DATETIME(6); application convention is UTC |

The unique `(actor_id, operation, idempotency_key)` index both supports the
planned receipt lookup and rejects a second row for the same combination,
even if its hash or result differs. Another actor or operation can use the
same key. This focused index avoids a separate global-key restriction and adds
normal index-maintenance cost on writes. No workload benchmark has been run.

The key column uses MySQL `utf8mb4_0900_bin`, available from MySQL 8.0.17 and
compatible with the locally confirmed 8.0.41 server. Its `NO PAD` comparison
distinguishes case, accents and trailing spaces. SQLite uses its default
`BINARY` comparison. This collation is an implementation choice for the approved
case-sensitive key rule, rather than a change to the database-wide collation.
See the [MySQL Unicode reference](https://dev.mysql.com/doc/refman/8.0/en/charset-unicode-sets.html).
Other columns inherit their database comparison rules, including MySQL's
`utf8mb4_unicode_ci` operation comparison. Future services must supply canonical
operation names and hashes, and validate opaque keys before storing them;
comparison fixtures do not define accepted user input. Other database engines
and earlier MySQL versions are not qualified by this increment.

All columns are required. SQL `NULL` rejection and MySQL JSON syntax validation
do not establish a valid result shape or a canonical 64-character digest.
The table has no guest/system actor exception: public registration uses its
separate transaction and unique-email handling. D21 continues to store business
audit history; D23 stores command receipts rather than a competing audit log.

Receipt storage alone does not execute or safely replay a command. The later
service must authenticate and reauthorize the actor, validate the operation,
key and input, lock current state, compare a canonical payload hash, reject
changed input under an existing key, and return a saved result only with current
authorization. Business changes, revisions, D21 audit and D23 receipt must commit
together. Keys are not authorization credentials. Store neither passwords,
tokens nor unnecessary personal data in receipt results. No endpoints, models,
permissions, retry service, retention/purge rules or dependencies are added here.

`tests/Feature/Database/CommandReceiptMigrationTest.php` uses the established
standalone `DatabaseMigrations` pattern outside Pest's feature transaction
wrapper. Its fresh migration list includes the original users, D01 identity,
permission, D02 affiliation and D21 audit foundations. D23 is applied in its
own last batch; rollback checks both the selected migration and table removal.

The ten focused cases cover schema/indexes, result/hash/time persistence,
actor/operation key scope, distinct key comparison, required fields, actor
retention, upgrade/rollback/reapply preservation and transaction rollback on a
duplicate receipt. The transaction case uses synthetic identity and audit writes;
it is storage evidence, not proof of service replay or concurrent requests.
Two MySQL-only cases cover InnoDB, native types, widths, unsigned IDs, JSON
validation and collation metadata/comparison. SQLite cannot reproduce those
MySQL storage limits or native JSON validation. Test guards and profiles remain
unchanged.

**Assistant checks on 10 October 2026: passed.** PHP syntax and explicit-file
Pint checks were run for the two new PHP files; source review found no
actionable issues. These checks do not verify database behavior:

```powershell
php -l database/migrations/2026_10_10_000100_create_command_receipts_table.php
php vendor/bin/pint --test database/migrations/2026_10_10_000100_create_command_receipts_table.php
php -l tests/Feature/Database/CommandReceiptMigrationTest.php
php vendor/bin/pint --test tests/Feature/Database/CommandReceiptMigrationTest.php
```

**Owner-supplied verification results recorded on 10 October 2026:**

| Run | Passed | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|
| Focused D23 / SQLite | 8 | 2 | 87 | 1.28 s |
| Focused D23 / MySQL | 10 | 0 | 118 | 15.24 s |
| Full suite / SQLite | 115 | 8 | 595 | 5.41 s |
| Full suite / MySQL | 123 | 0 | 731 | 54.24 s |

No failures were reported. SQLite's eight skips are intentional MySQL-only
cases: two affiliation, two audit-event, two command-receipt, one permission
and one identity check. The full runs include authentication, profile and
earlier foundation regressions. Focused runs are subsets of the full suites;
these counts should not be summed as independent coverage.

Evidence was supplied in this conversation as two inline focused results and
two full-suite text attachments. The recording date is not an execution
timestamp; the outputs supply no execution timestamp, explicit process exit
code or tested Git revision. Durations describe individual runs and are not
performance benchmarks. No tests or database commands were rerun to record
these results, and earlier evidence was preserved.

**Manual commands for a later rerun after code changes:** run from
`C:\src\component-based-software-engineering\cics-reservation`. No rerun is needed
for this documentation update. Start with:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Database/CommandReceiptMigrationTest.php
```

Expected: eight passing cases and two intentional MySQL-only skips. Review the
output before continuing. Confirm the dedicated MySQL database still contains
only disposable test data, then run:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Database/CommandReceiptMigrationTest.php
```

Expected: ten passing cases with no skips, matching the recorded run above.
`DatabaseMigrations` runs `migrate:fresh`, which can erase all contents
of `cics_reservation_testing` even with the scoped migration list. Tests insert
synthetic rows and exercise rollback/reapply. Teardown removes the last D23
batch; earlier foundation tables and fixtures may remain until the next fresh
run. Preserve the dedicated account, private `.env.testing` and safety guards.

After both focused runs pass, check the full SQLite and MySQL suites separately:

```powershell
php vendor/bin/pest --configuration=phpunit.xml
php vendor/bin/pest --configuration=phpunit.mysql.xml
```

Full suites discover the new migration and tests. Review each result before
the next command; the recorded full-suite counts describe this checkpoint
rather than a fixed target for future changes. D21's earlier results cannot
replace D23 regressions. No development-database migration is needed to prepare
or run the isolated tests.

Rollback drops all D23 receipts; reapplying creates an empty table. Once commands
use retained receipts, losing them can also remove replay protection. Use a
reviewed forward correction or verified backup/restore for retained data;
schema rollback is not data recovery. Withdrawing the new migration/test and
this documentation before applying the migration needs no database rollback.

For CBSE, this is custom command-receipt schema built with reused Laravel
migration, transaction and testing APIs. The recorded manual runs provide
storage qualification evidence for the selected database profiles. Complete
command-service qualification also requires
authorization, payload validation, replay and concurrency tests in a later increment.

## D03 membership storage

**Status recorded on 12 October 2026: migration and focused tests implemented;
focused and full regression suites passed in the owner's SQLite and MySQL runs.**
This verifies membership storage within the tested scope; it does not establish
application to a development database or implementation of membership services.
No migration, database test or application bootstrap was executed by the
assistant for this increment. Previous D23 results and folder documentation
remain records of the verified checkpoint through D23. The results below
provide the new D03 evidence.

`database/migrations/2026_10_12_000000_create_user_affiliations_table.php` adds
the D03 table from design v0.6. It follows D01, permission tables, D02, D21 and
D23 without changing their migrations or data. It creates no memberships.

| Column | Storage and responsibility |
|---|---|
| `id` | Database-generated unsigned BIGINT primary key on MySQL; INTEGER primary key on SQLite |
| `user_id` | Required FK to the member's `users.id` |
| `affiliation_id` | Required FK to `affiliations.id` |
| `confirmed_by` | Nullable FK to `users.id`; must be paired with `confirmed_at` |
| `confirmed_at` | Nullable DATETIME(6) on MySQL; UTC is the application convention |
| `withdrawn_at` | Nullable DATETIME(6) on MySQL; when both times exist, cannot precede confirmation |
| `open_marker` | Stored generated value: `1` when `withdrawn_at` is NULL, otherwise NULL; callers omit it |

There are no automatic `created_at`/`updated_at` columns. SQLite preserves the
canonical timestamp strings used in the tests, including microseconds, but
does not enforce MySQL's datetime types or unsigned ranges. All three FKs use
`RESTRICT` on deletion and key updates, preserving references in both open and
withdrawn rows. Parent records must exist. The pair CHECK requires confirmation
actor/time to be either both absent or both present. The ordering CHECK allows
withdrawal at the exact confirmation instant and withdrawal of an unconfirmed
row; it does not validate user-supplied date formats or future workflow states.

The unique `(user_id, affiliation_id, open_marker)` key rejects a second open
row for the same pair, including an unconfirmed one. Both engines allow several
NULLs in a unique key, so multiple withdrawn rows remain possible. A user may
join several affiliations, and an affiliation may have several members.
Withdrawal changes the generated marker to NULL; a later rejoin should insert
a new row, retaining the former ID and provenance as history. Using only
`withdrawn_at` in this unique key would allow duplicate open rows.

The unique key also indexes membership lookup by user. Separate affiliation
and confirmer indexes support parent-reference checks without redundant
user-only indexing. Each write maintains these indexes; no workload benchmark
or simultaneous-request test has been run. The database unique constraint is
the final duplicate-open safeguard; later services must handle conflicts and
lock the relevant current records within their transaction.

The migration uses Laravel's migration lifecycle and connection APIs with one
explicit CREATE TABLE definition. The installed Schema Builder has no CHECK
constraint method, and SQLite requires these checks inside CREATE TABLE.
Only the engine-specific types, index placement and InnoDB suffix vary.
SQLite creates its two supporting indexes separately; an explicit transaction
keeps its table and indexes together because Laravel's SQLite grammar does not
automatically transact migrations. Unknown drivers are rejected before DDL. MySQL 8.0.16+
enforces CHECK constraints; the selected local server is 8.0.41. SQLite 3.31+
supports generated columns. RESTRICT does not rewrite child values, so it can
coexist with the confirmation CHECK. See the
[MySQL CHECK reference](https://dev.mysql.com/doc/refman/8.0/en/create-table-check-constraints.html),
[MySQL FK/CHECK implementation](https://github.com/mysql/mysql-server/blob/mysql-8.0.41/sql/sql_table.cc),
and [SQLite generated-column reference](https://www.sqlite.org/gencol.html).

An open row alone never proves reservation eligibility. Future membership and
submission services must enforce authorized independent confirmation, membership
ownership, active affiliation, email verification and requester eligibility.
They must validate input, preserve closed history, require a new row on rejoin,
and commit identity revisions, membership changes, D21 audits and D23 receipts
together where required. The schema does not prevent deleting or rewriting a
membership directly, enforce no-self-confirmation, or expose an endpoint.
Database parent protection is not a replacement for service authorization.

`tests/Feature/Database/UserAffiliationMigrationTest.php` uses the established
standalone `DatabaseMigrations` pattern. The earlier foundations are created
first; D03 is applied in its own last batch. Focused cases cover open and
withdrawn history, uniqueness on insert/update, generated-marker protection,
required fields, parent references and retention, paired confirmation, date
ordering, rollback/reapply preservation and atomic rollback of synthetic
identity/audit/receipt writes on a duplicate membership. MySQL-specific checks
cover storage types and unsigned limits. These are storage checks; their passing
results do not establish completed services, authorization or concurrency.

**Assistant static verification on 12 October 2026: passed.** Both PHP syntax
checks and the explicit-file Pint check below passed. Source review found no
material issues. These results do not verify SQL execution or database behavior.

```powershell
php -l database/migrations/2026_10_12_000000_create_user_affiliations_table.php
php -l tests/Feature/Database/UserAffiliationMigrationTest.php
php vendor/bin/pint --test database/migrations/2026_10_12_000000_create_user_affiliations_table.php tests/Feature/Database/UserAffiliationMigrationTest.php
```

**Owner-supplied verification results recorded on 12 October 2026:**

| Run | Passed | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|
| Focused D03 / SQLite | 13 | 1 | 185 | 24.77 s |
| Focused D03 / MySQL | 14 | 0 | 211 | 16.88 s |
| Full suite / SQLite | 128 | 9 | 780 | 19.37 s |
| Full suite / MySQL | 137 | 0 | 942 | 59.10 s |

No failures were reported. SQLite's nine skips are intentional MySQL-only
cases: two affiliation, two audit-event, two command-receipt, one permission,
one user-affiliation and one identity check. The full suites include
authentication, profile, test-environment guards and earlier foundations.
Focused runs are subsets of the full suites; do not sum them as independent
coverage. The observed durations are individual run times, not performance
benchmarks.

Evidence was supplied in this conversation as two inline focused outputs and
two full-suite text attachments. The recording date is not an execution
timestamp; the outputs supply no execution timestamp, explicit process exit
code or tested Git revision. No database commands were rerun to record these
results. Earlier checkpoint evidence is preserved.

**Manual commands for a later rerun after code changes:** use PowerShell in
`C:\src\component-based-software-engineering\cics-reservation`. No rerun is
needed for this documentation update. Preserve the existing profiles, test
guards and private `.env.testing`. Start with:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Database/UserAffiliationMigrationTest.php
```

Expected: 13 cases pass, with one intentional MySQL-only skip. Stop and review
any failure before continuing. Confirm `cics_reservation_testing` contains only
disposable data, then run the focused MySQL profile:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Database/UserAffiliationMigrationTest.php
```

Expected: all 14 focused cases pass without skips. `migrate:fresh` can erase all
contents of this test database, even with the scoped migration list. The tests
insert fictional fixtures and exercise rollback/reapply; teardown drops the
last D03 batch, while earlier tables and fixtures may remain until the next
fresh run. The dedicated test account must remain restricted to this target.
After both focused runs pass, run and review each full suite separately:

```powershell
php vendor/bin/pest --configuration=phpunit.xml
php vendor/bin/pest --configuration=phpunit.mysql.xml
```

The recorded full-suite counts describe this checkpoint rather than a fixed
target for future changes. No development database migration is needed for
these isolated tests. Rolling D03 back drops
all membership history; reapplying creates an empty table. For retained data,
prefer a reviewed forward correction or verified backup/restore. Before the
migration has been applied, withdrawing this increment requires no database
rollback. Tests intentionally destroy fixtures only in the isolated profiles.

For CBSE, D03 is custom membership storage for the identity/eligibility component,
composed with the existing user and affiliation foundations through foreign
keys. It reuses Laravel migration, connection and testing facilities; it adds
no membership package or dependency. The recorded manual runs qualify the
tested storage behavior on both selected database profiles. Membership-service
authorization, lifecycle, concurrency and integration verification remain work
for later increments.

## D04 resource storage

**Status recorded on 17 October 2026: migration and focused tests implemented;
focused and full regression suites passed in the owner's SQLite and MySQL runs.**
This qualifies resource storage within the tested scope; it does not establish
application to a development database or implementation of catalog services.
No migration, database test or application bootstrap was executed by the
assistant for this increment. Earlier checkpoint evidence remains unchanged.

`database/migrations/2026_10_17_000000_create_resources_table.php` adds the
shared resource catalog from design v0.6 and accepted AD-08 (1A and 2A). A row
represents one room or one pooled equipment type, not an individual equipment
asset. It inserts no catalog data and changes no preceding table.

| Column | Storage and responsibility |
|---|---|
| `id` | Generated unsigned BIGINT primary key on MySQL; INTEGER primary key on SQLite |
| `kind` | Required exact lowercase `room` or `equipment` |
| `label` | Required readable label, 1–120 characters, with canonical spacing |
| `total_qty` | NULL for rooms; explicitly supplied nonnegative INT for equipment |
| `unavailable_on_hand` | NULL for rooms; explicitly supplied nonnegative INT for equipment |
| `retired_at` | Nullable DATETIME(6) on MySQL; UTC is the application convention |
| `version` | Required nonnegative INT, default 0; later services manage increments |

There are exactly these seven fields, no automatic timestamps, normalized-name
column, alias registry or foreign key. The unique `(kind, label)` key includes
retired rows. It also supports lookups by kind without an additional kind-only
index. Room and equipment rows may share a label. Retirement reserves the current
label; reactivation uses the same ID. Renaming releases the former label for reuse.

MySQL uses a column-specific `utf8mb4_0900_as_ci` label collation: Unicode
case-insensitive, accent-sensitive and NO PAD. Thus case variants conflict,
while an accented name can differ from its unaccented spelling. This avoids
introducing an accent-folding rule. The exact-kind column uses
`utf8mb4_0900_bin`. The database default and existing table collations stay
unchanged. SQLite uses `NOCASE` for labels, which folds only ASCII letters;
the MySQL-only Unicode comparison case is deliberately skipped on SQLite.
See the [MySQL collation reference](https://dev.mysql.com/doc/refman/8.0/en/charset-mysql.html)
and [SQLite collation reference](https://www.sqlite.org/datatype3.html#collation).

The later service must trim surrounding whitespace and collapse whitespace
runs to a single ASCII space before writing. The database rejects noncanonical
stored labels rather than silently changing them: empty labels, outer spaces,
doubled ASCII spaces, NUL, tabs/newlines and the remaining Unicode White_Space
characters are rejected. Ordinary single spaces inside a label are allowed.
SQLite additionally rejects BLOB labels so binary storage cannot bypass text
uniqueness. This is storage validation; there is no user-input normalizer or
catalog endpoint in this increment.

CHECK constraints distinguish room and equipment shapes. Equipment must supply
both counters, including explicit zero when appropriate. Counts and version
range from 0 through 2,147,483,647; SQLite checks integer storage as well. MySQL
INT conversion is not a substitute for validating an integer request value.
There is intentionally no `unavailable_on_hand <= total_qty` constraint:
truthful inventory corrections must remain recordable when they reveal a
shortage. Commitment floors and operation-specific inventory rules require the
later ledger and command services.

The migration follows D03's Laravel connection/SQL pattern because the installed
Schema Builder has no CHECK method. One CREATE TABLE statement includes all
constraints and the unique key. It uses InnoDB on MySQL and rejects unsupported
drivers before DDL. The existing MySQL 8.0.41 target supports these collations
and enforced CHECK constraints. SQLite keeps the tested timestamp strings,
but does not enforce MySQL datetime or unsigned-ID types.

`tests/Feature/Database/ResourceMigrationTest.php` follows the established
standalone `DatabaseMigrations` pattern. It builds the prior foundations
through D03, then applies D04 in its own last batch. Focused coverage includes
room/equipment shapes, defaults, label comparison and invalid spacing,
retirement/reactivation, rename conflicts and former-label reuse, invalid
counters and revisions, rollback/reapply preservation, and a duplicate-resource
failure rolling back synthetic resource/audit/receipt writes together. Two
MySQL-only cases cover storage metadata/limits and Unicode label comparisons.
These are sequential storage tests, not simultaneous-request or endpoint tests.

The schema does not enforce immutable kind/ID, prevent direct hard deletion,
authorize catalog changes, automatically increment revisions or emit audit
events. Later services must enforce these rules, independently authorize the
actor, preserve saved request-name snapshots and staff assignments, and commit
resource changes with the required D21 audit and D23 receipt in one transaction.
The rollback test preserves existing foundation fixtures; it does not establish
these future service guarantees.

**Assistant static verification on 17 October 2026: passed.** Both PHP syntax
checks passed. Pint initially reported only line endings in the new test file;
after normalization, the explicit-file check passed. Independent source review
also prompted a test correction: invalid kinds can violate both the enum and
quantity-shape checks, so the test accepts either named CHECK failure without
depending on engine evaluation order.

```powershell
php -l database/migrations/2026_10_17_000000_create_resources_table.php
php -l tests/Feature/Database/ResourceMigrationTest.php
php vendor/bin/pint --test --cache-file=../tmp/d04-resource-preparation-20261017/pint.cache database/migrations/2026_10_17_000000_create_resources_table.php tests/Feature/Database/ResourceMigrationTest.php
```

The formatter cache is outside the application repository. Hash comparison
confirmed 27 existing files unchanged, including both test profiles, their
example environment file, test guards, dependency files and earlier
migrations/database tests. Private environment files were not opened or edited.

**Owner-supplied verification results recorded on 17 October 2026:**

| Run | Passed | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|
| Focused D04 / SQLite | 13 | 2 | 525 | 29.93 s |
| Focused D04 / MySQL | 15 | 0 | 500 | 19.45 s |
| Full suite / SQLite | 141 | 11 | 1,305 | 20.37 s |
| Full suite / MySQL | 152 | 0 | 1,442 | 76.87 s |

No failures were reported. SQLite's 11 skips are intentional MySQL-only cases:
two each for affiliations, audit events, command receipts and resources, plus
one each for permissions, user affiliations and user identity. The full suites
include authentication, profile behavior, test-environment guards and earlier
foundation regressions. Driver-specific branches account for the differing
focused assertion totals; SQLite tests additional dynamic-type and BLOB guards.
Focused runs are subsets of the full suites; do not add them as independent
coverage. Durations describe individual runs, not performance benchmarks.

Evidence was supplied in this conversation as two inline focused results and
two full-suite text attachments. The recording date is not an execution
timestamp. The outputs contain durations but no execution timestamp, tested
Git revision, explicit process exit code or independent server/database identity
report. The commands identify the selected test profiles. The assistant reviewed
these outputs without rerunning tests or issuing database commands.

The recorded runs qualify the tested storage behavior and existing regressions.
Catalog endpoints, authorization, audited command services, simultaneous-request
behavior and deployment readiness are outside this evidence. No development or
production database application is established by the isolated test results.

**Manual commands for a later rerun after code changes:** use PowerShell in
`C:\src\component-based-software-engineering\cics-reservation`.
No rerun is needed for this documentation-only update. Start with:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Database/ResourceMigrationTest.php
```

Expected: 13 passing cases and two intentional MySQL-only skips. Stop and review
any failure before continuing. Confirm the dedicated
`cics_reservation_testing` database contains only disposable test data,
then run:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Database/ResourceMigrationTest.php
```

Expected: all 15 focused cases pass without skips. These tests use
`migrate:fresh`, which can erase every table in the dedicated test database
even with a scoped migration list. They create synthetic rows and exercise a
D04 rollback/reapply. Teardown drops the last D04 batch; earlier foundation
tables and fixtures may remain until the next fresh run. Preserve the existing
restricted test account, private `.env.testing` and test guards.

After both focused results pass, run and review each full suite separately:

```powershell
php vendor/bin/pest --configuration=phpunit.xml
php vendor/bin/pest --configuration=phpunit.mysql.xml
```

The full suites discover the new migration and tests. The recorded totals
describe this D04 checkpoint rather than fixed targets for future changes.
No development-database migration is required for these isolated tests. Later
schema or behavior changes need their own focused and regression evidence.

Rolling D04 back drops every resource row; reapplying creates an empty catalog.
Later dependent foreign keys will require rollback in reverse dependency order.
For retained data, use a reviewed forward correction or verified backup/restore;
a schema rollback does not recover deleted catalog data. Before application,
withdrawing this increment requires no database rollback.

For CBSE, D04 is custom domain storage using reused Laravel migration,
connection, transaction and testing facilities. No package was added. The
recorded owner-supplied runs provide storage qualification evidence for both
selected database profiles. Catalog-service authorization, lifecycle,
concurrency and integration qualification remain later work.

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
