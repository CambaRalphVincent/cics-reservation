# CICS Laan

CICS Laan handles room reservations and shared equipment borrowing for the College of Informatics and Computing Sciences (CICS) at Batangas State University Alangilan. The CICS building has five floors. The local demonstration uses its room names with synthetic schedules and equipment inventory. CICS Laan was developed for CS 413 Advanced Software Engineering (1st semester, AY 2026–2027). Requesters can check availability, submit a request, print a letter, and follow its status. Assigned staff review requests and record what happens to equipment from pickup through loan closure. The app uses Laravel 13, Blade, and MySQL 8.

## Start here

| I want to… | Guide |
|---|---|
| Start the app on my machine | [Windows quickstart](QUICKSTART.md) · [macOS quickstart](QUICKSTART_MACOS.md) |
| Demonstrate a room booking | [Prepare the room and demo accounts](ROOM_BOOKING_DEMO.md) · [Walk through a booking](#room-booking) |
| Demonstrate an equipment loan | [Request, approve, and receive equipment](#equipment-borrowing) |
| Run the tests | [Prepare the test databases](TESTING.md) · [Run the checks](TESTING.md#run-checks-manually) |
| Review results from a past checkpoint | [Verification history](VERIFICATION_HISTORY.md) |

**Already set up?** Start MySQL and run this from the folder containing `artisan` and `composer.json`.

```sh
php artisan serve --host=127.0.0.1
```

Open the address Artisan prints to start the demo on the CICS Laan homepage. Choose **Check room availability** or **Equipment availability** to continue after sign-in. The homepage counts active rooms and equipment types for signed-in users. Choose a room to view its timetable or enter equipment pickup and return dates to check quantities. Signed-in users can also open **Dashboard**. Keep the terminal open during the demo and press **Ctrl+C** to stop it.

The signed-in header links to **Room availability** and **Equipment availability**. Requesters also see **My reservations**. For accounts with staff tools, this link appears when they can make a personal request or have saved reservations of their own. Assigned staff can open their queues from **Staff** on any signed-in app page. On the dashboard, approvers see **Requests to review** with a card for each assigned room or equipment queue. When both kinds of request are clear, the dashboard shows **No requests awaiting review**. Staff with eligibility reviews or pickups due see their queue cards under **Needs attention**. Select a card to open the filtered list. **Staff tools** lists additional actions, and the **Staff** menu provides access to the full queues. **Your reservations** shows up to three current or upcoming personal bookings in Manila time. On staff dashboards, this section appears only when there is a booking to show. Staff permissions and approval to make personal bookings are independent. **My reservations** shows **New room request** and **New equipment request** when the account has a verified email, independently confirmed requester eligibility, and a current confirmed membership in an active department or organization. The same requirements apply to **Request this room** and **Request this equipment** on the availability pages. Open a request in **My reservations** to see its **Reservation status**, **Loan status** for equipment, and **Email delivery**. An approved request can still have an email queued for sending.

On **Requester eligibility**, search by name or email. **Ready for review** shows verified accounts awaiting a decision. Use **All statuses** to find an account when its eligibility status is unknown. Paste the full email address to find an exact match.

On **Affiliation catalog**, choose **Inactive** or **Active** and enter part of an affiliation name, organization adviser’s name, or department head’s name. **Back to affiliations** returns to the same search and page.

On **Memberships**, search the **Pending**, **Confirmed**, or **Withdrawn** tab by part of an account name or affiliation name. Switching tabs keeps the search term. **Back to memberships** returns to the filtered page after a review.

## CICS demonstration catalog

| Floor | Rooms available for demonstration |
| --- | --- |
| 1 | RM 101–RM 106 |
| 2 | RM 201–RM 203 |
| 3 | Lab 1–Lab 6 |
| 4 | RM 401–RM 403, EDL, Smart Room, ITL Room |
| 5 | RM 501–RM 506 |

The local catalog includes 27 rooms. The Faculty Room, Student Affairs office and Dean’s Office are outside the borrowing catalog. The equipment walkthrough starts with five Demo Laptops. The expanded catalog adds 3 projectors, 6 wireless microphones, 4 portable speakers and 8 HDMI adapters. These are sample stock counts.

From the application root, use the following PowerShell command on the configured local `cics_reservation` demo database. The documented verified Demo Administrator is user 4 and needs room catalog access. The room command uses the saved private timetable source and its checksum. [Initial demo setup](ROOM_BOOKING_DEMO.md#initialize-an-explicitly-reviewed-timetable)

```powershell
php artisan laan:configure-room-demo --catalog --actor=4; if ($LASTEXITCODE -eq 0) { php artisan laan:configure-equipment-demo --catalog --actor=4 }; $LASTEXITCODE
```

Newly covered rooms start with an empty synthetic class schedule in the active demo term. Existing classes, calendar restrictions and reservations still apply. Open **Room availability** and search for **Lab 6** to view its timetable. Open **Equipment availability** and search for **HDMI** to check the adapters. New pools and rooms use the existing assignment rules for staff review and equipment handover.

In the administrator’s **Room catalog**, search the active or retired list by part of a room name or number. Select **Create room** to add a room. The saved room page shows its name and status. Open **Manage room** to rename, retire, or reactivate it. **Back to catalog** returns to the same search and page.

Both steps can be run again. The room command reports whether the catalog was already applied to the term. The equipment command reports which pools it created or found. Staff edits to quantities, names and retirement status are preserved. If a step fails, correct the reported issue and rerun the command.

## Room booking

Use a verified, eligible requester with a confirmed membership in an active affiliation. Use a second browser session for the staff reviewer assigned to the room.

1. From the requester dashboard, open **Room availability**. Browse the list or search by part of the room name or number, then choose **View timetable**. **Choose another room** returns to the same results page. The timetable uses Manila time. Use **Previous week** or **Next week** to review your dates. Select **Request this room** to open the form with that room selected. You can search by room name or number and browse your confirmed affiliations while filling out the form. Your schedule and purpose stay in place as you change your selection. Review the Manila schedule and purpose, then choose **Preview room request**. Submit from the preview to file the request. **My reservations** shows the reference. Open the request to see **Pending approval** and the printable letter.
2. As the reviewer, open **Room requests**. Search by room, requester, or the full reference on the signed paper. Choose **All statuses** if the decision status is unknown. Match the reference and requested schedule before approving. If rejecting, enter the reason for the requester.
3. Refresh **My reservations** as the requester. Check the decision and the reviewer in the history. Open **View printable letter** to see the submitted room and schedule.

The room guide covers the timetable, filing cutoff, and processing status notifications. [Room demo walkthrough](ROOM_BOOKING_DEMO.md#browser-walkthrough-and-status-processing)

## Equipment borrowing

Use a configured equipment pool, an eligible requester, and separate staff with the assignments needed for each action. The equipment demo command describes how to initialize the synthetic pool. Run `php artisan help laan:configure-equipment-demo` to see its options.

1. Open **Equipment availability** on the requester dashboard. Browse the list or search by part of an equipment name, then choose **Check availability**. Enter pickup and return dates and times and select **Check available quantity**. **Choose other equipment** returns to the same search results page. The result shows how many units are available for the entire loan. Select **Request this equipment** to carry the equipment and checked dates into the request. On the form, search by part of an equipment name or browse your confirmed affiliations. Your quantity, pickup and return times, and purpose stay in place as you change your selection. Select **Preview equipment request** to check stock for the whole loan, then submit from the preview. The Pending request holds that quantity for the interval.
2. As the assigned reviewer, open **Equipment requests**, search by equipment, requester, or the full reference, and compare the pickup and return dates with the signed paper before recording the decision. The requester can see the decision in **My reservations**.
3. On **Equipment pickups**, choose **Due now** to see assigned pickups due at the desk. Each row shows the approved quantity and pickup window in Manila time. Select the equipment name to check the borrower, approved quantity, and Manila return deadline. For an early arrival, use **Refresh pickup status** when the window opens. After handing over all approved units, confirm the quantity and select **Record full handover**. The borrower can now see the released quantity and due time. Handover queues one **Checked out** email for the borrower. The equipment notification processor sends it after the handover commits. Units on loan continue to count as outstanding past the due time.

On the equipment request letter, the verified requester can select **Add QR code to letter**, then **Print letter**. The code expires seven days after the last scheduled return, at the time shown on the letter. **Replace QR code** invalidates the previous group code. The printed reservation reference works on older copies.

On **Equipment pickups** or **Equipment returns**, select **Start camera** and scan the letter. Allow camera access on localhost or HTTPS. You can also enter the full printed reference, including when camera access is unavailable or the code has expired. Both methods search your assigned pools. Open the matching occurrence to review it. Handover and receipt each require a separate confirmation. After a partial return, the same reference still finds the outstanding loan.

### Uncollected equipment pickups (US-14 AC3)

If an approved pickup window closes before handover, open **Missed pickups**, enter the reason, and confirm non-collection. The borrower can see the outcome in the reservation history. [Pickup verification](VERIFICATION_HISTORY.md#uncollected-equipment-pickups-us-14-ac3)

### Physical equipment returns (US-15)

In **Equipment returns**, enter the full reference from the request letter, scan its QR code, or choose an item from **Outstanding returns**. Each row shows the occurrence, the units still due out of the quantity released, and the due date and time in Manila. Select the equipment name to see its outstanding balance. In **This receipt**, enter the units received in good condition and damaged, add condition notes, and select **Preview return**. Check **Outstanding after this return**, then confirm and select **Record equipment return** to save the receipt. When the first units come back and others are still outstanding, the borrower gets one **Partial receipt** status email through the equipment notification processor. Further receipts reduce the outstanding count. A damaged unit opens a condition issue and stays unavailable for borrowing. [Return verification](VERIFICATION_HISTORY.md#physical-equipment-returns-us-15)

When the last outstanding unit is received, the app queues one **Returned** notice if all damage is resolved, or **Received / review needed** if any damage still needs attention. The email reflects the whole loan at the time of that receipt. The custodian closes the loan separately.

### Correcting a good-return overcount (US-18)

Under **Receipt corrections**, select the original return and enter how many units were actually received in good condition. Include a reason the borrower can read and a staff evidence reference. For example, correcting three good units to two adds one unit to the outstanding balance and reopens a closed loan. The borrower’s history shows both the original return and the correction. This workflow covers the good units on ordinary returns, including returns that also recorded damage.

### Reconciling a physical shelf count (US-18)

Open **Shelf counts** for an assigned pool. Count all usable units physically on the shelf, including units reserved for pickup. Enter the count, reason and staff evidence reference, then review and confirm the difference. For example, a pool of ten with two units on loan and one damaged should have seven usable units on the shelf. Counting six temporarily withholds one unit from bookings and handovers. The catalog total stays at ten.

When withheld units turn up, count the shelf again and confirm that the recovered units were located and are usable. The increase can restore up to the number currently withheld. Use **Equipment shortages** to see which existing reservations overlap a shortfall.

### Reviewing equipment shortages (US-18)

Open **Equipment shortages** to see which pending or approved reservations overlap a shortage in an assigned pool. Choose a pool and a Manila week. For the current week, the report shows only current and upcoming intervals. Each interval shows how many units the pool is short and lists the affected reservations with their pickup times and requested quantities. For example, two reservations requesting five units between them when four are usable share a one-unit shortfall. The screen requires both `reservation.view-assigned` and `equipment.reconcile-assigned` on the pool.

### Overdue equipment (US-17)

Open **Overdue equipment** on the dashboard to see overdue loans for pools where you have the `overdue.view-assigned` permission and an active matching assignment. A loan first appears after its due time in Manila if any released units are still outstanding. The oldest due loans appear first. A missing unit stays in that count until received. Once every unit has been received, the loan leaves the list even if a damaged unit still needs repair.

### Missing equipment and physical recovery

Use **Missing equipment** to enter the newly missing quantity, a reason the borrower can read, and a staff evidence reference. Reporting one of three outstanding laptops leaves three outstanding, including one missing. When that laptop comes back, select its issue under **Recovered equipment** and record its condition. Its recovery reduces both counts by one. Use ordinary returns for the other laptops. [Recovery verification](VERIFICATION_HISTORY.md#missing-equipment-and-physical-recovery)

### Damage resolution and loan closure

Under **Damaged equipment**, record inspection or repair findings and the quantity verified fit to return to stock. Once every unit has been received and every condition issue resolved, a custodian can explicitly close the loan under **Loan closures**. Closing the loan queues one **Closed** email for the borrower. Replaying the same closure keeps the original notice. The borrower sees the closure time alongside the original reservation decision. [Closure verification](VERIFICATION_HISTORY.md#damage-resolution-and-loan-closure)

## Requirements

| Tool | Local development requirement |
|---|---|
| PHP and Composer | PHP 8.5.x recommended, Composer 2.x, and `pdo_mysql`. The lockfile also supports PHP 8.4.x from 8.4.1. Enable `pdo_sqlite` for the default test profile. |
| Node.js and npm | Node 22.x from 22.13.0, with npm. Use the committed `package-lock.json`. |
| Database | MySQL Server 8 with enforced `CHECK` constraints. The reference version is 8.0.41. MySQL Workbench is optional. |

## Setup

Follow the [Windows quickstart](QUICKSTART.md) or [macOS quickstart](QUICKSTART_MACOS.md) for first-time installation. Use the details below when obtaining the app, checking private settings, or provisioning MySQL.

### 1. Obtain the agreed starting revision

Use the team’s submission copy or manually clone the [application repository](https://github.com/CambaRalphVincent/cics-reservation) and confirm the agreed revision with the team. Run commands from the application folder containing `artisan` and `composer.json`. [Branch and review workflow](CONTRIBUTING.md)

### 2. Install the locked dependencies

Run each command after the previous one succeeds. Composer checks the installed PHP extensions. The npm commands install the locked frontend dependencies and build the assets used by the demo.

```sh
composer install
composer check-platform-reqs
npm ci
npm run build
```

### 3. Create private development settings once

In a Git checkout, run these checks manually before entering credentials. The first should show the `.env` ignore rule. The second should produce no output.

```sh
git check-ignore -v -- .env
git ls-files -- .env
```

If `.env` is tracked, resolve that with the team first. For a new installation, follow your platform quickstart to copy `.env.example` and generate a key for the blank `APP_KEY`. On an existing installation, preserve the current `.env` and key so encrypted data and sessions remain readable.

### 4. Provision or verify your local development database

<details>
<summary>MySQL provisioning SQL and expected results</summary>

For an existing setup, verify the connection and grants with the leader and skip
the creation statements. For a **new empty local setup**, use an administrative
Workbench connection only for provisioning. First run this read-only preflight:

```sql
SELECT CURRENT_USER() AS authenticated_account,
       VERSION() AS mysql_version,
       @@port AS port,
       @@global.partial_revokes AS partial_revokes,
       @@global.mandatory_roles AS mandatory_roles;

SELECT SCHEMA_NAME
FROM information_schema.SCHEMATA
WHERE SCHEMA_NAME = 'cics_reservation';

SELECT User, Host
FROM mysql.user
WHERE User = 'cics_app';
```

Continue with the following recipe only on the intended local MySQL server,
with port 3306, `partial_revokes = 0`, empty `mandatory_roles`, and no matching
schema or account. If anything differs, review it with the leader; do not change
global server settings or delete existing objects to fit this recipe.

```sql
CREATE DATABASE `cics_reservation`
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER 'cics_app'@'127.0.0.1' IDENTIFIED BY RANDOM PASSWORD;

GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES
ON `cics\_reservation`.*
TO 'cics_app'@'127.0.0.1';

SHOW GRANTS FOR 'cics_app'@'127.0.0.1';
```

These statements create a database/account and grant rights for local development
and migrations. Save the generated password privately before closing its result
tab; do not share screenshots of that result. Expected grants: `USAGE` and the
listed privileges on only the escaped development schema, with no roles or
`GRANT OPTION`. With `partial_revokes = 0`, escaped underscores prevent the
database grant from matching other schema names. See the
[MySQL GRANT reference](https://dev.mysql.com/doc/refman/8.0/en/grant.html).
This is a local development account, not a production privilege design.

Enter its password privately in `.env`. Follow the dotenv quoting guidance in
[TESTING.md](TESTING.md) if needed; it also applies to development settings.
Never use root as the app user. Create a separate Workbench connection using
Standard TCP/IP, `127.0.0.1`, port `3306`, user `cics_app`, and default schema
`cics_reservation`. Verify in that connection:

```sql
SELECT CURRENT_USER() AS authenticated_account,
       DATABASE() AS selected_database;
SHOW GRANTS;
SHOW TABLES FROM `cics_reservation`;
```

Expected on this new setup: `cics_app@127.0.0.1`, the development schema, only
the scoped privileges above, and zero tables. A mismatch or nonempty database
needs review before migration. If creation stops partway, inspect what succeeded;
do not rerun blindly, drop anything, or rotate an existing account's password.

</details>

### 5. Apply reviewed development migrations manually

After confirming a new, empty local development database and checking the private `.env` target, run the migration. Check its status before starting the server. Migrations create the schema. Follow the demo guide to prepare the accounts and bookable resources.

```sh
php artisan migrate --database=mysql
php artisan migrate:status --database=mysql
```

## Upgrading an existing demo database

1. Check the local development connection and run `php artisan migrate:status --database=mysql`. Compare the migration list with the actual tables. If an earlier run failed or the ledger and schema disagree, inspect the discrepancy before retrying.
2. Pause demo writes and take a fresh backup of `cics_reservation`. Review all pending migrations in timestamp order. Missing-unit recovery depends on the earlier condition and inventory tables.
3. Run `php artisan migrate --database=mysql`, then run `php artisan migrate:status --database=mysql` again. Each reviewed migration should show **Ran**. If the upgrade fails, keep the error and backup for a targeted recovery. Rollback guards protect recorded condition, recovery and shelf-count history.

## Testing and troubleshooting

The default test profile uses in-memory SQLite. MySQL checks use a separate, disposable `cics_reservation_testing` database and a dedicated account. Prepare the selected profile before running database tests, which can rebuild its tables. [Testing guide](TESTING.md)

### Troubleshooting

| Symptom | What to check |
|---|---|
| `Could not open input file: artisan` | Open the terminal in the application folder that contains `artisan`. |
| Missing PHP extension or platform requirement | Run `composer check-platform-reqs` and check the active PHP installation. |
| MySQL connection refused or access denied | Verify the local service, host, port, account, and schema in your quickstart. Keep credentials private. |
| Vite manifest missing or page renders without styling | From the application folder, run `npm run build` and reload. |
| Login works but no bookable rooms or staff queue appears | Check the demo timetable, requester eligibility and affiliation, or the reviewer’s assignment. [Room demo setup](ROOM_BOOKING_DEMO.md) |

## Project records

Use the [contributing guide](CONTRIBUTING.md) for the team workflow and component-reuse records. The [verification history](VERIFICATION_HISTORY.md) holds dated test results, browser rehearsals, and checkpoint limitations.

<a name="permission-component-installation-and-preparation"></a>
<a name="room-booking-increment-a--17-november-2026"></a>

Earlier checkpoint links lead to the [permission component record](VERIFICATION_HISTORY.md#permission-component-installation-and-preparation) and the [first room-booking verification](VERIFICATION_HISTORY.md#room-booking-increment-a--17-november-2026).
