# Verification history

This file preserves the development checkpoints for CICS Laan. Each record describes what the team implemented or observed at the time, including unsuccessful runs, later fixes, browser rehearsals, and outstanding checks. Dates, local paths, demo data, and commands belong to their individual checkpoints.

For current instructions, use the [application README](README.md), [Windows quickstart](QUICKSTART.md), [macOS quickstart](QUICKSTART_MACOS.md), or [testing guide](TESTING.md). Links to the parent SDLC evidence folders resolve in the full classroom workspace.

## Find a record

| Topic | Records |
|---|---|
| Submission | [Full regression on 5 December 2026](#submission-regression-on-5-december-2026) |
| Localhost demo | [Dashboard and requester statuses](#localhost-dashboard-and-requester-statuses) · [Custodian return and closure screens](#custodian-return-and-closure-screens) |
| Room reservations | [Submission and printable letters](#room-booking-increment-a--17-november-2026) · [Approval and rejection](#increment-b-room-approval-and-rejection) |
| Equipment QR lookup | [Storage, lookup and QR image checks](#equipment-qr-lookup-on-5-december-2026) |
| Equipment requests and pickup | [Availability and requests](#equipment-borrowing-for-the-november-27-demo) · [Approval](#equipment-approval-and-rejection-us-12) · [Handover](#equipment-release-at-pickup-us-14) / [Checkout notification (US-19)](#equipment-checkout-notification-us-19) · [Uncollected pickups](#uncollected-equipment-pickups-us-14-ac3) |
| Equipment after pickup | [Return receipts](#physical-equipment-returns-us-15) / [Partial return notification (US-19)](#equipment-partial-return-notification-us-19) / [Final return notification (US-19)](#equipment-final-return-notification-us-19) · [Damage resolution and loan closure](#damage-resolution-and-loan-closure) / [Closed email (US-19)](#equipment-loan-closure-notification-us-19) · [Missing units and recovery](#missing-equipment-and-physical-recovery) · [Overdue list (US-17)](#overdue-equipment-list-us-17) · [Receipt corrections (US-18)](#equipment-receipt-corrections-us-18) · [Shortage review (US-18)](#equipment-shortage-review-us-18) · [Temporary shelf shortages (US-18)](#temporary-equipment-shelf-shortages-us-18) |
| Schema and components | [Identity](#d01-user-identity-migration-verification) · [Permissions](#permission-component-installation-and-preparation) · [Audit history](#d21-audit-history-storage) · [Command receipts](#d23-command-receipt-storage) · [Staff scope](#d05-staff-scope-storage) |
| Accounts and administration | [Eligibility](#c01-eligibility-administration) · [Affiliation catalog](#d02-affiliation-catalog-administration) · [Membership administration](#d03-membership-administration) · [Test mail isolation](#p2-test-mail-isolation) |
| Earlier milestones | [Development checkpoint overview](#earlier-development-checkpoints) |

## Equipment QR lookup on 5 December 2026

On the QR feature branch, the owner ran the focused storage and lookup tests before adding letter issuance and camera controls. The storage test passed with 4 assertions per profile on in-memory SQLite and disposable MySQL. Three HTTP lookup tests passed with 65 assertions per profile. Each run exited 0. They covered group and occurrence matching, expiration, revocation, pool and ownership restrictions, and the typed-reference fallback.

The application composes Endroid QR Code 6.1.3 for server-side SVG generation with html5-qrcode 2.3.8 for browser decoding. An offline check generated two synthetic SVGs with the letter settings and decoded their rasterized images with the decoder bundled with html5-qrcode. Both payloads matched, and the decoder rejected blank images. Physical camera capture and a printed-letter rehearsal require separate verification.

With letter issuance, replacement and the camera forms in place, the owner ran the seven tests matching `qr_(letter|lookup)`. In-memory SQLite passed all seven with 149 assertions in 3.42 s. Disposable MySQL passed all seven with 149 assertions in 6.19 s. Both runs exited 0.

The owner then ran `npm.cmd run build`. Vite 8.3.0 transformed 29 modules in 2.71 s and exited 0. The generated manifest lists html5-qrcode as a dynamic import of the application JavaScript. Its separate bundle measured 369.28 kB (108.74 kB gzip).

## Submission regression on 5 December 2026

On 5 December 2026 the owner supplied the full Pest regression results after merging PR #14. The preceding Git output showed a clean checkout of `main` at `abb3689`. Both terminal excerpts begin partway through the test list and include the final totals, durations and exit codes. The Git output identifies the revision separately.

| Profile | Passed | Skipped | Assertions | Duration | Exit code |
|---|---:|---:|---:|---:|---:|
| In-memory SQLite (`phpunit.xml`) | 832 | 70 | 7,559 | 70.72 s | 0 |
| Disposable MySQL (`phpunit.mysql.xml`) | 902 | 0 | 8,696 | 624.27 s | 0 |

Both profiles selected 902 tests. All 70 cases skipped on SQLite passed on MySQL, matched by test class and name. The [missing-unit return preview regression](#missing-units-on-the-ordinary-return-preview) passed on both profiles.

## Custodian return and closure screens

On 4 December 2026 the owner ran the EquipmentReturnTest, EquipmentMissingTest and EquipmentLoanResolutionTest feature classes against both database profiles.

| Profile | Passed | Assertions | Duration |
|---|---:|---:|---:|
| In-memory SQLite | 45 | 468 | 4.75 s |
| Disposable MySQL | 45 | 468 | 13.82 s |

The return preview showed the current and projected outstanding quantities. Receiving every unit left the loan open. With an unresolved condition issue, the closure page explained the blocker and withheld the preview action. The tests also covered missing-unit recovery, pool-specific access and receipt replay.

A separate Chrome layout check rendered 14 synthetic return, closure and repair scenarios at 1440 × 900 and 390 × 844. All 28 combinations fit the viewport without horizontal scrolling.

### Custodian browser rehearsal on 4 December 2026

On localhost the custodian reviewed a receipt for one of three Rehearsal Laptops in good condition. The preview showed three outstanding and projected two. After confirmation the return screen showed one received in good condition and two outstanding. The next preview showed that receiving the remaining two in good condition would bring the balance to zero.

The closure preview showed **Open** with zero outstanding and zero unresolved condition issues. After the custodian confirmed closure, the page showed **Closed** and a closure time of 27 November 2026 at 10:22:53 Manila on the rehearsal clock.

The borrower saw an **Approved** reservation and a **Closed** loan. All three laptops were returned in good condition, with zero outstanding, damaged or reported missing. The history attributed both receipts to Rehearsal Custodian. The first recorded one laptop at 10:20:57 Manila and the second recorded two at 10:21:29, followed by closure at 10:22:53. The newest email notice was **Loan closed**, marked **Queued for sending**.

### Missing units on the ordinary return preview

On 5 December 2026 the owner reran the three custody feature classes after the missing-unit count was restored to the ordinary return preview. With three units outstanding and one reported missing, previewing a return of two good units displayed one reported missing and one outstanding after the return. The preview left the receipt count at zero.

| Profile | Passed | Assertions | Duration | Exit code |
|---|---:|---:|---:|---:|
| In-memory SQLite | 46 | 474 | 39.62 s | 0 |
| Disposable MySQL | 46 | 474 | 14.87 s | 0 |

## Localhost dashboard and requester statuses

On 4 December 2026 the owner ran six reservation feature test classes covering the dashboard and requester detail page.

| Profile | Passed | Assertions | Duration |
|---|---:|---:|---:|
| In-memory SQLite | 126 | 882 | 9.14 s |
| Disposable MySQL | 126 | 882 | 20.59 s |

The tests checked dashboard links against the signed-in account's current permissions and assignments. They covered the reservation decision, the balance after a closed loan reopens, and the requester's 20 most recent email notices in newest-first order. Staff delivery diagnostics stayed private. [Dashboard coverage](tests/Feature/Reservations/EquipmentReservationTest.php) · [Requester email coverage](tests/Feature/Reservations/RoomReservationTest.php) · [Reopened loan coverage](tests/Feature/Reservations/EquipmentReceiptCorrectionTest.php)

### Borrower and custodian rehearsal on 4 December 2026

The two accounts followed one approved loan for three Rehearsal Laptops on localhost. Times below are in Manila.

| Time | Custodian action | Browser observation |
|---|---|---|
| 16:01:51 | Received one laptop in good condition. | The borrower saw an open loan, one of three received, two outstanding, and **Partial return recorded** queued for sending. |
| 16:04:12 | Received the remaining two laptops in good condition. | Both accounts showed zero outstanding and an open loan. The borrower's reservation remained **Approved**, and **Final return recorded** appeared above the partial-return notice, queued for sending. |
| 16:05:06 | Explicitly closed the loan. | The custodian saw **Closed**, zero outstanding, and zero unresolved condition issues. |

After refreshing the reservation, the borrower saw **Approved** and a **Closed** loan with all three laptops returned in good condition and zero outstanding. The history attributed **Loan closed** to Rehearsal Custodian at 16:05:06 Manila. The newest entry under **Email delivery** was **Loan closed**, marked **Queued for sending**.

## Equipment loan closure notification (US-19)

On 4 December 2026 the owner ran `test_replaying_explicit_loan_closure_queues_one_closed_notice_for_the_borrower`. The test passed on in-memory SQLite in 0.42 s and on disposable MySQL in 3.61 s, with 18 assertions on each profile.

Receiving the last three units left the loan open. Explicit closure queued one **Closed** notice linked to the closure audit. Replaying the same command preserved that notice. Processing the queue twice delivered one message addressed only to the borrower through the test mail transport. [Closure replay test](tests/Feature/Reservations/RoomReservationOutboxTest.php)

The owner then ran the four regression classes covering outbox delivery, loan resolution in the staff workflow and database transactions, and receipt corrections. Both profiles passed all 47 tests with 542 assertions each. SQLite took 6.55 s and MySQL took 83.99 s. The cases included closure replay, retry after rollback, and closing a loan again after a receipt correction reopened it.

## Equipment final return notification (US-19)

On 4 December 2026 the first focused run on each profile reported three passes, one failure, one pending case and 53 assertions. Both final receipt replay cases and the older damaged receipt closure check passed. In the repair-before-final-receipt case, test teardown tried to roll back a migration after a repair had committed an inventory restoration. The ledger guard refused the rollback. Both runs stopped before the repair-after-final-receipt case.

The repair timing test now rebuilds its disposable schema after each scenario, including when an assertion fails, before Laravel runs migration teardown. The owner reran the five focused cases on both profiles. In-memory SQLite passed all five (63 assertions) in 1.16 s. Disposable MySQL passed all five (63 assertions) in 22.04 s.

Replaying either final receipt left one queued notice, and processing the queue twice delivered one message to the borrower through the test mail transport. Repairing earlier damage before the final receipt produced **Returned**. Repairing it after the final receipt but before delivery preserved **Received / review needed** in the email. [Final receipt tests](tests/Feature/Reservations/RoomReservationOutboxTest.php)

The owner then ran the five related test classes covering notifications, equipment returns, missing equipment recovery and loan closure. SQLite passed 54 tests (624 assertions) in 5.97 s and skipped three MySQL-specific cases. MySQL passed all 57 tests (643 assertions) in 112.83 s, including the checks for large receipt IDs, over-returning from an older transaction snapshot, and waiting for the pool lock before changing availability.

## Equipment partial return notification (US-19)

On 4 December 2026 the owner ran `test_replaying_a_partial_return_queues_one_notice_for_the_borrower` on both database profiles.

| Profile | Passed | Assertions | Duration |
|---|---:|---:|---:|
| In-memory SQLite | 1 | 22 | 1.19 s |
| Disposable MySQL | 1 | 22 | 4.28 s |

Receiving one of three units left two outstanding. Replaying the receipt preserved that balance, the single receipt and the original queued notice. The test mail transport received one **Partial receipt** message addressed only to the borrower, with the reservation reference and no condition notes. A second physical return that left the loan partially returned queued no additional notice. [Partial return replay test](tests/Feature/Reservations/RoomReservationOutboxTest.php)

The owner then ran `RoomReservationOutboxTest`, `EquipmentReturnTest`, `EquipmentReturnTransactionTest`, and `EquipmentMissingTransactionTest` together. SQLite passed 43 tests (499 assertions) in 6.64 s and skipped three MySQL-specific cases. MySQL passed all 46 tests (518 assertions) in 95.65 s, including the three cases covering large receipt IDs, an attempted over-return from an older transaction snapshot, and the pool lock required before a return changes availability.

## Equipment checkout notification (US-19)

On 4 December 2026 the owner ran `test_replaying_equipment_release_queues_one_checkout_notice_for_the_borrower` on both database profiles.

| Profile | Passed | Assertions | Duration |
|---|---:|---:|---:|
| In-memory SQLite | 1 | 16 | 1.77 s |
| Disposable MySQL | 1 | 16 | 4.91 s |

Submitting the same release command a second time left one pending checkout notice linked to the borrower, occurrence and release audit event. Across two delivery runs, the test mail transport received one message addressed to the borrower with the reservation reference and the status **Checked out**. [Checkout replay test](tests/Feature/Reservations/RoomReservationOutboxTest.php)

The owner then ran `RoomReservationOutboxTest`, `EquipmentReleaseTest`, and `EquipmentReleaseTransactionTest` together. SQLite passed 37 tests (329 assertions) in 5.16 s and skipped the three InnoDB concurrency cases. MySQL passed all 40 tests (351 assertions) in 76.45 s. Those three cases covered competing custodians releasing the same occurrence, a stock recheck after a competing loan committed, and the exclusive pool lock required for release.

## Temporary equipment shelf shortages (US-18)

On 4 December 2026 the owner ran the `EquipmentShelf` test filter on both database profiles.

| Profile | Passed | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|
| In-memory SQLite | 8 | 1 | 133 | 4.29 s |
| Disposable MySQL | 9 | 0 | 145 | 16.27 s |

The staff workflow tests verified that a lower shelf count restricts bookings and handovers while preserving the catalog total and existing reservations. Verified recoveries restored only previously withheld units and preserved damage and missing-loan records. The InnoDB concurrency test passed on MySQL and was the single SQLite skip. It showed that a shelf confirmation sees a return committed after the count was previewed and rejects the stale count. [Staff workflow tests](tests/Feature/Reservations/EquipmentShelfReconciliationTest.php) · [Transaction tests](tests/Feature/Database/EquipmentShelfTransactionTest.php) · [Concurrency test](tests/Feature/Database/EquipmentShelfConcurrencyTest.php)

The owner then applied the shelf-count migration on the local MySQL connection in 85.07 ms. A separate `migrate:status` check reported `[7] Ran`. [Migration](database/migrations/2026_12_04_000000_create_equipment_shelf_counts_table.php) · [Storage tests](tests/Feature/Database/EquipmentShelfStorageTest.php)

## Equipment shortage review (US-18)

On 4 December 2026 the owner ran the six shortage review tests and 23 equipment reservation cases on both database profiles.

| Profile | Passed | Assertions | Duration |
|---|---:|---:|---:|
| In-memory SQLite | 29 | 221 | 28.92 s |
| Disposable MySQL | 29 | 221 | 7.78 s |

Correcting a return exposed one shortfall shared by two reservations. Receiving the outstanding unit cleared it. The tests also verified which references appeared at a booking handoff, across pages and within the selected week, and that staff needed both review permissions on the same pool. The reservation regression included 1,001 overlapping holds and 1,001 open loans. [Shortage review tests](tests/Feature/Reservations/EquipmentShortageReviewTest.php) · [Equipment reservation tests](tests/Feature/Reservations/EquipmentReservationTest.php)

### Conflicting holds and handovers

On 4 December 2026 the owner ran two focused checks after PR #6 merged at `38b0286`.

- **Handover.** With stock unavailable or committed to another approved booking, the handover returned HTTP 409, preserved the reservations and created no loan. Both cases passed on SQLite (6 assertions, 1.56 s) and MySQL (6 assertions, 4.11 s). [Release tests](tests/Feature/Reservations/EquipmentReleaseTest.php)
- **Borrower submission.** A borrower previewed the last available camera. A custodian then corrected a receipt from three returned cameras to one. Submitting the original preview returned HTTP 409 with the stock conflict message, created no new hold and preserved the two-unit approved and pending bookings. The case passed on SQLite (8 assertions, 1.28 s) and MySQL (8 assertions, 4.17 s). [Shortage review tests](tests/Feature/Reservations/EquipmentShortageReviewTest.php)

## Equipment receipt corrections (US-18)

On 4 December 2026 the owner ran the `EquipmentReceiptCorrection` test filter on in-memory SQLite and disposable MySQL for the first US-18 workflow, correcting a good-unit overcount on an ordinary return.

| Profile | Passed | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|
| SQLite | 9 | 1 | 134 | 39.36 s |
| MySQL | 10 | 0 | 143 | 8.56 s |

The staff workflow tests covered reopening a closed loan, updating its outstanding and overdue balances, and showing the correction in borrower history while keeping the staff evidence reference private. The transaction tests verified that repeated corrections use the receipt's current good-unit count, preserve the original return and damage records, and roll back together if the audit write fails.

The concurrency test uses two independent InnoDB transactions. SQLite skipped this case as designed. MySQL verified that two custodians correcting the same receipt cannot apply the reduction twice. [Staff workflow tests](tests/Feature/Reservations/EquipmentReceiptCorrectionTest.php) · [Transaction tests](tests/Feature/Database/EquipmentReceiptCorrectionTransactionTest.php) · [Concurrency test](tests/Feature/Database/EquipmentReceiptCorrectionConcurrencyTest.php)

The owner then ran all 13 test classes in `tests/Feature/Reservations`. SQLite passed 212 tests (1,649 assertions) in 19.38 s. Disposable MySQL passed 212 tests (1,649 assertions) in 107.51 s. Both runs included the six staff receipt correction cases alongside the existing room and equipment workflows.

### Two-account browser rehearsal on 4 December 2026

On isolated SQLite, the custodian and borrower checked occurrence 1 of reservation `ad5e054a-930e-4921-8f53-7ef4ba36b095` on implementation commit `20e3675`. Three Rehearsal Laptops were released at 12:01 Manila and due at 13:01.

| Time (Manila) | Custodian action | Result shown in the browser |
|---|---|---|
| 12:03:51 | Recorded receipt #1 for three good laptops and zero damaged. | Zero outstanding. The loan was open. |
| 12:04:25 | Closed the loan. | Closed with zero outstanding and zero unresolved condition issues. |
| 12:05:53 | Corrected receipt #1 from three good laptops to two. | The receipt still showed three originally recorded. Both accounts showed an open loan with one outstanding. |

The borrower saw two good, zero damaged and zero reported missing. The reservation showed Approved. Its history retained `equipment.returned` and `equipment.loan-closed`, followed by `equipment.receipt-corrected` with the reason “A desk recount found two returned laptops.” The displayed borrower history contained no staff evidence reference.

## Overdue equipment list (US-17)

On 3 December 2026 the owner ran the [overdue-list feature tests](tests/Feature/Reservations/EquipmentOverdueTest.php) against in-memory SQLite and disposable MySQL. Both initial runs stopped at the first dashboard request with HTTP 500. The overdue permission check omitted the shared helper's required lock argument. Passing `lock: false` selects the read-only check and reloads the actor's permissions.

| Profile after the fix | Tests passed | Assertions | Duration |
|---|---:|---:|---:|
| SQLite | 5 | 95 | 0.87 s |
| MySQL | 5 | 95 | 4.14 s |

The reruns verified the exact due-time boundary, the physical balance after returns and missing-unit recovery, and a linked correction counted once. They also verified that revoking a grant or pool assignment restricts access and that loans with identical due times can be paged in both directions without omissions or duplicates.

The owner then ran all 12 test classes in `tests/Feature/Reservations`, covering both room and equipment workflows. SQLite passed 206 tests (1,564 assertions) in 13.21 s. Disposable MySQL passed the same 206 tests (1,564 assertions) in 93.94 s.

## Equipment borrowing for the November 27 demo

Use **Dashboard → View equipment availability** to choose a pool and week. Check a
pickup and return interval, then select **Request this equipment** and enter a
quantity, confirmed affiliation and purpose. Preview shows how many units are
available throughout the interval. Submission creates one Pending hold with a
printable letter in **My reservations**. The owner can cancel before pickup and release.

For a pool of five available laptops, request three for Friday, November 27, 2026,
from **10:15 to 11:15 Asia/Manila**. Preview leaves five available. After submission
the same interval shows two, and an adjacent interval starting at 11:15 shows five.
A request for three more in the first interval should fail. With the reviewed
holiday-free calendar, file by **Tuesday, November 24 at 17:00 Manila**. The hold
expires at pickup unless a decision has been recorded. See the staff walkthrough
below to approve or reject a request before pickup.

On November 19 the local walkthrough verified the three-laptop Pending hold for
10:15–11:15 Manila on November 27. Two laptops were available during the hold,
and all five were available during the adjacent hour while a second request was
at preview. On the earlier November 24–26 request, an overlapping five-laptop
preview exceeded available stock. After print fix `c881791`, its short letter,
signatures and provisional note fit on one A4 portrait sheet with default
margins. The parent SDLC workspace holds the screenshots, test results and
verification limits. [19 November equipment checkpoint](../DOCUMENTS.md#equipment-borrowing-checkpoint-on-19-november-2026)

### Equipment approval and rejection (US-12)

Sign in as a verified dean’s office reviewer in a separate browser session.
Open **Review assigned equipment requests** on the dashboard. The queue at
`/staff/equipment-decisions` requires the current `reservation.view-assigned`
permission and an active view assignment for the specific pool. Recording a
decision requires `reservation.decide-assigned` and an active decision
assignment for that pool. For Demo Laptops, check the resource ID from setup
(2 in the November 19 walkthrough). Room assignments apply only to their rooms.

The November 20 walkthrough used two three-laptop requests. Both now have a
recorded decision. For a repeat walkthrough, file two new requests for separate
eligible intervals and record availability while each hold is Pending.

1. Before the first request’s pickup, compare its reference, quantity and
   handoff times with the signed paper. Confirm the review and approve.
2. As the requester, open **My reservations** and check the Approved status
   and history. Availability during that interval should match the count
   before approval because the same units were already held.
3. Open the other Pending request before its pickup. For missing or incomplete
   paperwork, reject it with a reason the requester can read. Check the
   Rejected status and reason as the requester. Verify that the pool regained
   the held units during that interval.

The requester cannot decide their own request. Both decisions check current
authority, reviewed versions and saved expiry. Approval also rechecks the saved
handoffs and full quantity against live stock, other reservations and units
still on loan. The equipment pool lock serializes this check with submissions.
The transaction records the decision, audit event, notification and command
receipt together. The staff path reuses Laravel 13.33.0 transactions and Blade,
Spatie 8.3.0 grant tables, D05 assignments and the existing equipment stock
calculation. The equipment processor below delivers committed notices.
Release and return are separate custody steps.

From the application root, use the isolated profiles in [TESTING.md](TESTING.md).
The MySQL suite rebuilds the disposable local `cics_reservation_testing`
database. Run the profiles sequentially.

~~~powershell
$cases = 'EquipmentReservation|RoomReservationDecision|RoomReservationOutbox'; php vendor/bin/pest --configuration=phpunit.xml --filter="$cases" --stop-on-failure; if ($LASTEXITCODE -eq 0) { php vendor/bin/pest --configuration=phpunit.mysql.xml --filter="$cases" --stop-on-failure }; $LASTEXITCODE
~~~

On November 20, 2026 the owner ran this filter. SQLite passed 83 tests
(623 assertions) and skipped the 11 InnoDB-only cases. MySQL passed all 94
tests (715 assertions), including competing approvals and a competing loan
that reduced available stock. The command exited 0.

On November 20, the owner verified both decisions in separate local reviewer
and requester sessions on implementation commit `93cbd5d`. Demo Administrator
approved the November 27 request. Demo Requester saw Approved and two of five
laptops available from 10:15 to 11:15 Manila, with five available on either
side. Rejection of the November 24–26 request restored its interval from two
to five, and the requester saw the missing-signature reason. The first
screenshots showed Pending notices. The owner then ran the equipment
processor with the local log mailer. It accepted four notices, reported zero
failures, suppressions or skips, and expired zero groups (exit 0).
Demo Requester saw both submission notices and both decision notices as Sent.
Inbox delivery remains unverified. [November 20 US-12 checkpoint](../DOCUMENTS.md#equipment-decision-checkpoint-on-20-november-2026)

The owner ran the full suites on `93cbd5d` with only README and CONTRIBUTING
edits reported. SQLite passed 689 tests with 5,847 assertions in 47.45 s and
skipped 56 MySQL-specific cases. MySQL passed all 745 with 6,873 assertions
in 386.14 s. Both profiles exited 0. [Full logs and requester screenshots](../DOCUMENTS.md#us-12-notification-and-regression-results)

### Equipment release at pickup (US-14)

A verified custodian opens **Dashboard → Release assigned equipment** and
selects the approved occurrence. For the browser walkthrough, the custodian
needs current `reservation.view-assigned` and `equipment.release-assigned`
permissions and active assignments for both on Demo Laptops. The borrower
cannot release their own equipment. The November 20 reviewer setup granted
view and decision access. Check the custodian's release assignment separately.

For local request 6 (reference beginning `65a8a6e4`), confirm the borrower,
three approved laptops and due time of **November 27 at 11:15 Manila**. The
handover window opens at **10:15** and closes at **10:45**. When handing over
all three, tick the confirmation and select **Record full handover**. During an active holiday or pool closure, the review page
shows why pickup is unavailable and offers a link to check again. On the
requester's detail page, **Equipment handover** shows the quantity, actual
release time and due time. The decision history also identifies the custodian.

The pool lock protects the stock recheck. One transaction creates the loan,
audit event and retry receipt. The loan replaces this occurrence's unissued
hold in the capacity calculation. Two of five laptops remain available
during the booking. After 11:15 the three units stay on loan until received.
A repeat confirmation cannot create another loan. The uncollected pickup workflow
is described below. For physical receipt, see [equipment returns](#physical-equipment-returns-us-15).

The physical-release tests use the existing SQLite and MySQL profiles. Run the
profiles sequentially from the application root with the disposable setup in
[TESTING.md](TESTING.md). Inspect the SQLite summary before starting MySQL.

~~~powershell
php vendor/bin/pest --configuration=phpunit.xml --filter=EquipmentRelease --stop-on-failure; $LASTEXITCODE
~~~

~~~powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml --filter=EquipmentRelease --stop-on-failure; $LASTEXITCODE
~~~

On November 20 the owner ran this filter on
`feature/equipment-borrowing-release`, based on `279097c`. SQLite passed
20 cases with 131 assertions in 2.58 s and skipped three cases that require
independent InnoDB connections. MySQL passed all 23 with 153 assertions in
24.47 s. Both exited 0. After the run, the pickup queue gained a label for
closed windows. In-memory rendering showed the label at the 10:45 demo
cutoff and, for a late pickup, at 17:00 Manila. It was absent one second
before each cutoff.

On November 23 the owner ran the focused release tests and both full regression
profiles after the pickup page began checking for active holidays and pool
closures. The two new closure scenarios passed on both profiles. During an
active closure the form was hidden, a previously opened form received HTTP 409,
and the loan count stayed at zero. At the end of the closure the form reopened.

| Run | Profile | Passed | Skipped | Assertions | Duration |
|---|---|---:|---:|---:|---:|
| Focused release | SQLite | 21 | 3 | 152 | 31.46 s |
| Focused release | MySQL | 24 | 0 | 174 | 25.33 s |
| Full regression | SQLite | 710 | 59 | 5,999 | 59.67 s |
| Full regression | MySQL | 769 | 0 | 7,047 | 445.07 s |

The focused and full sequences each exited 0. Both full profiles selected
769 cases. The supplied full SQLite transcript begins partway through the run
and includes its summary.

The November 23 browser rehearsal passed for both accounts on isolated SQLite.
Rehearsal Custodian recorded all three laptops during the 14:43–15:13 pickup
window. Rehearsal Borrower saw the Approved decision, three units released at
14:47:45 Manila, due at 15:43, and the custodian’s `equipment.released` history
entry. The local MySQL walkthrough for request 6 remains scheduled for its
November 27 pickup window. [US-14 rehearsal and regression evidence](../DOCUMENTS.md#us-14-equipment-handover-rehearsal-on-23-november-2026)

### Uncollected equipment pickups (US-14 AC3)

A verified custodian opens **Dashboard → Review closed pickup windows** and
selects an approved pickup. Opening the private queue requires both
`reservation.view-assigned` and `equipment.no-show-assigned`, each with an
active assignment for that equipment pool. The borrower cannot record their
own missed pickup. Release and no-show use distinct grants.

The pickup window closes at the earliest of pickup plus 30 minutes, the
scheduled return, or 17:00 Manila on the pickup date. An unresolved pickup
stays in the review queue after its due date. For a 10:15 pickup due at
11:15, the custodian can record non-collection starting at **10:45**.
Enter the reason and select **Record as uncollected**. Use a separate
approved rehearsal request if the original is reserved for the live handover.

The borrower sees **Uncollected**, its recorded time and the reason in
**My reservations**. History identifies the acting custodian. The Approved
decision and original schedule remain visible. Once recorded, the unused
quantity becomes available for the rest of its reserved interval. Time
passing alone creates no observation. A retry with the same command returns
the recorded result. Handover and no-show take the same pool and occurrence
locks so only one can succeed.

The additive migration `2026_11_23_000000_create_equipment_no_shows_table`
stores one record per occurrence with the custodian, time and reason. Apply
it to a verified local demo target before serving the updated equipment pages.
Rolling the migration back drops recorded no-shows. Preserve a backup if the
records are needed. The owner-run focused checks use the isolated profiles
from [TESTING.md](TESTING.md), sequentially. The MySQL profile rebuilds the
disposable `cics_reservation_testing` database.

~~~powershell
php vendor/bin/pest --configuration=phpunit.xml --filter='EquipmentNoShow|EquipmentRelease|EquipmentReservationStorage' --stop-on-error --stop-on-failure; if ($LASTEXITCODE -eq 0) { php vendor/bin/pest --configuration=phpunit.mysql.xml --filter='EquipmentNoShow|EquipmentRelease|EquipmentReservationStorage' --stop-on-error --stop-on-failure }; $LASTEXITCODE
~~~

On November 26 the owner reported 44 failed focused MySQL tests with zero
assertions (exit 2). MySQL rejected the whitespace constraint while creating
`equipment_no_shows` with error 1271. The revised migration compares numeric
character codes. The focused SQLite rerun passed 38 tests with 358 assertions
and skipped six InnoDB cases (4.45 s). MySQL created the table and rejected
an invalid occurrence reference with error 1216. The test helper did not
recognize that foreign-key error, so the run stopped with one failure and
43 pending tests (2 assertions, 4.16 s, exit 1). The helper now accepts both
MySQL foreign-key error variants already covered by the custody storage tests.
The owner reran the focused MySQL profile. All 44 tests passed with 401
assertions in 51.88 s (exit 0), including all six InnoDB cases skipped on
SQLite. The competing handover and no-show tests passed in both orders.
The owner then ran both full regression profiles for US-14 AC3.

| Full profile | Passed | Skipped | Assertions | Duration | Exit |
|---|---:|---:|---:|---:|---:|
| SQLite | 724 | 62 | 6,178 | 59.84 s | 0 |
| MySQL | 786 | 0 | 7,247 | 462.63 s | 0 |

Both profiles selected 786 cases. The supplied SQLite transcript starts
partway through the run and includes its summary and exit code.

On November 26, the owner applied the no-show migration to the local MySQL
demo database in batch 5. The browser rehearsal used request 7 for one Demo
Laptop, reference `53ebbd5b-0bac-4e5e-9984-552c75b7ddb2`. Its simulated
submission and approval preceded the November 25 pickup window, 10:00–10:30
Manila, with return due at 11:00.

Demo Administrator opened the request from **Review closed pickup windows**
and recorded it as **Uncollected** on November 26 at 16:53:52 Manila, with
the reason “Rehearsal: the borrower did not collect the laptop before the
pickup window closed.” Demo Requester saw the **Approved** decision, the same
outcome, time and reason, and an `equipment.no-show` history entry naming
Demo Administrator. The submission and approval notifications showed **Pending**.

Request 7 appeared in the staff queue before recording. When Demo Administrator
reopened **Review closed pickup windows** after recording the no-show, the page
displayed "No closed pickup windows await review." The
[feature test](tests/Feature/Reservations/EquipmentNoShowTest.php) also checks
that the recorded reference disappears from the queue.

### Physical equipment returns (US-15)

On **Dashboard → Receive assigned equipment returns**, select a released
occurrence by its reference and occurrence number. The queue shows loans
with units still outstanding. A custodian needs both `reservation.view-assigned`
and `equipment.receive-assigned`, with active assignments for the same pool,
to open the return review. Another assigned custodian must receive a borrower's
own loan.

Enter the quantities received in good and damaged condition and add condition
notes. Select **Preview return**, check the outstanding quantity after receipt,
then tick the confirmation and select **Record equipment return**. Each receipt
records the acting custodian and the time of confirmation. The borrower sees
the receipt quantities, outstanding balance and history in **My reservations**.

For a separate synthetic three-unit loan, receive two good units first. One
unit remains outstanding and two become usable. Receive the final unit as
damaged. Outstanding reaches zero, a damage issue opens and the damaged unit
stays unavailable. The loan stays open for an explicit closure workflow.
The next custody workflow covers inspection, repair and explicit loan closure.

The return transaction reuses the existing loan, custody receipt, audit and
command receipt tables. It rechecks the acting custodian's receive permission
under lock, checks the reviewed loan, pool and assignment revisions, and
serializes returns with other writers on the pool. The two additive migrations
create `condition_issues` and `inventory_events`. Each damaged receipt links to
one issue and one unavailable-stock increase. A good receipt restores usable
stock through its effect on the outstanding balance. Retrying the same
confirmation from a retained preview reuses the recorded result. The original approval and due time stay visible.

Apply both migrations before using returns in a demo database. Each table has
its own migration so MySQL can record progress after each successful CREATE.
A rollback drops the issue and inventory evidence while older receipts and
pool balances persist. Preserve a pre-migration backup and any subsequent
loan activity before considering a database restore.

Run the focused receipt, schema and pickup regression checks sequentially from
the application root using the disposable profiles in [TESTING.md](TESTING.md).

~~~powershell
$cases = 'EquipmentReturn|EquipmentReservationStorage|EquipmentNoShow|EquipmentRelease'; php vendor/bin/pest --configuration=phpunit.xml --filter="$cases" --stop-on-error --stop-on-failure; if ($LASTEXITCODE -eq 0) { php vendor/bin/pest --configuration=phpunit.mysql.xml --filter="$cases" --stop-on-error --stop-on-failure }; $LASTEXITCODE
~~~

**US-15 test results reported November 26–27, 2026**

| Owner-run check | Passed | Skipped | Assertions | Duration |
|---|---:|---:|---:|---:|
| Focused SQLite | 63 | 9 | 619 | 5.74 s |
| Focused MySQL | 72 | 0 | 681 | 97.86 s |
| Full SQLite | 749 | 65 | 6,439 | 115.13 s |
| Full MySQL | 814 | 0 | 7,527 | 532.06 s |

The focused sequence and both full regression runs exited 0. Each full profile
selected 814 cases. SQLite skipped 65 MySQL-specific checks, including native
storage and InnoDB locking behavior. MySQL passed all 814. Both profiles verified
that receiving two good units and one damaged unit clears all three outstanding
units and restores only the two good units to usable stock.

The November 26 full MySQL transcript begins partway through the run and includes
its summary. The November 27 full SQLite transcript includes the command, test
output, summary and exit code.

**November 27 browser rehearsal on isolated SQLite**

The custodian and borrower verified occurrence 1 of rehearsal request
`64d867c9-ffca-4010-a6ab-98d937f91358`. The loan began with three Rehearsal
Laptops released at 16:09 Manila and due at 17:00. The earlier local MySQL
check found no loan for request 6, so the rehearsal used a fresh loan.

| Receipt time (Manila) | Recorded by | Good | Damaged | Condition notes |
|---|---|---:|---:|---|
| 16:16:07 | Rehearsal Custodian | 2 | 0 | Two laptops powered on and passed inspection. |
| 16:16:45 | Rehearsal Custodian | 0 | 1 | Screen cracked. |

The borrower's two `equipment.returned` history entries account for the
intermediate balance of one outstanding laptop. Both accounts showed the final
balance of two good, one damaged and zero outstanding. The custodian's page
reported that the loan was open. The borrower's reservation showed Approved.

### Damage resolution and loan closure

A damaged return keeps its original condition note and receipt. To put a unit back
in service, open **Dashboard → Resolve damaged equipment**. Select the issue,
choose inspection or repair, and enter the number of units verified fit for use.
Record the findings and the reference for the inspection or repair, then preview
and confirm. Repeating the same confirmation restores each unit once. The borrower
can see the resolution in the reservation history. Staff retain the evidence reference.

From **Dashboard → Review equipment loan closures**, open the loan and preview
closure. The three-laptop example is ready when all three units have been received
and the one damaged unit has been verified fit. An authorized custodian explicitly
confirms closure. The borrower's history then shows when the loan closed and who
closed it. The reservation retains its approved decision.

Private reviews require `reservation.view-assigned` for the pool. Returning
equipment to usable stock requires both `equipment.condition-assigned` and
`equipment.reconcile-assigned` for that same pool. Closure requires its own
`equipment.close-assigned` assignment. A different custodian handles a
borrower's own loan. Changed balances and assignments require a fresh review.

The November 27 migrations create `condition_events` and extend
`inventory_events` in that order. A restoration preserves the original damage
entry and links a new negative unavailable-stock adjustment to the inspection
or repair. Loan closure checks both outstanding units and unresolved issues.
A legacy damaged receipt without a matching issue requires reconciliation.
Receipt corrections are a separate workflow. For units still out on loan, see
[Missing equipment and physical recovery](#missing-equipment-and-physical-recovery).

**Owner verification.** From the application root, run the profiles in order.
The SQLite profile uses a temporary database. The MySQL profile can erase test
data and requires the disposable `cics_reservation_testing` database. Follow the
target checks in [TESTING.md](TESTING.md) before running it.

~~~powershell
$cases = 'EquipmentLoanResolution|EquipmentReturn|EquipmentReservationStorage|EquipmentRelease|EquipmentNoShow'
php vendor/bin/pest --configuration=phpunit.xml --filter="$cases" --stop-on-error --stop-on-failure
if ($LASTEXITCODE -eq 0) {
    php vendor/bin/pest --configuration=phpunit.mysql.xml --filter="$cases" --stop-on-error --stop-on-failure
}
~~~

On December 2, the owner verified the corrected ledger rollback on disposable
MySQL. The populated-ledger regression passed all 12 assertions in 4.16 s.
The focused MySQL suite then passed all 94 tests (904 assertions) in 108.40 s.
The command sequence exited 0. This covers the earlier MySQL error 1832 during
rollback, including preservation of the original receipt link and unique index.

Before the MySQL fix, the focused SQLite run passed 84 tests with 10 skipped
(828 assertions). On December 2, the owner ran the updated populated-ledger
regression twice on SQLite. Both runs passed all 12 assertions (2.30 s and
1.24 s).

**December 2 browser rehearsal on isolated SQLite.** The two-account check
passed for implementation commit `39cf8a5`, occurrence 1 of reservation
`d9c56791-e253-42b2-abcc-83a9b09b2aa6`. The helper used a simulated Manila
clock on November 27, 2026.

| Simulated time | Custodian action | What the browser showed |
|---|---|---|
| 10:19:20 | Recorded one receipt for all three laptops, two good and one damaged, with the note “Screen cracked”. | Zero units outstanding and one unresolved issue. The loan was Open and the closure screen offered no confirmation. |
| 10:22:01 | Recorded a repair for one laptop. | The borrower’s history recorded one unit restored to usable stock. The custodian saw zero unresolved issues and an Open loan. |
| 10:23:05 | Confirmed closure after reviewing the zero balances. | Both accounts showed the loan as Closed at the same time. The borrower’s reservation still showed Approved. |

The borrower’s history listed `equipment.damage-resolved` followed by
`equipment.loan-closed`, both attributed to Rehearsal Custodian. The original
receipt still showed the unit returned damaged. To repeat the check from the
application root, run `php ../tmp/us14-browser-rehearsal/rehearse.php --resolution`.

Before applying either migration to a persistent local database, preserve a
backup. The schema rollback guards stop if removal would discard new inspection
or stock restoration history. Retain any work recorded after the backup when
planning recovery.

### Missing equipment and physical recovery

On the staff dashboard, open **Record missing equipment**, choose the loan and
enter the count, the reason and a staff evidence reference. Preview the observation
and confirm it. The custodian needs view and condition assignments for that pool.
Only outstanding units that have yet to be reported can be flagged. For example,
reporting one of three released laptops leaves three outstanding, including one
missing. The observation adds no receipt or inventory movement.

When the borrower physically returns a flagged unit, open **Recover missing equipment**
and select the original missing issue. Enter the good and damaged quantities,
condition notes and a recovery evidence reference, then preview and confirm.
Recovery requires both receive and condition assignments on the same pool, plus
view access to open the screen. A recovery may cover part of an issue. Each
confirmed recovery creates one physical receipt and links it to that issue.
Each recovered unit reduces both the outstanding and missing counts by one.
A damaged recovery opens a damage issue and keeps the unit unavailable until
inspection or repair restores it to usable stock.

The ordinary return form accepts only the outstanding quantity outside open
missing issues. The borrower sees the counts and history. Evidence references
are for staff. The custodian can explicitly close the loan once every unit has
been received and all condition issues have been resolved.

The additive migration links each recovery to its original missing issue and
physical receipt on the same loan. Existing receipts keep their IDs and quantities.
For a persistent local MySQL demo, check the full ledger first with
`php artisan migrate:status --database=mysql`. A demo last migrated through
November 23 needs five migrations in timestamp order. November 26 creates the
condition issues and inventory events tables. November 27 creates condition
events and extends the inventory ledger. December 3 creates the recovery links.
If the ledger and schema agree and these are the only pending migrations, pause
demo writes, take a fresh backup, run `php artisan migrate --database=mysql`,
then check the full status again. All five should show **Ran**. Rollback stops
once missing observations or linked recoveries exist. Preserve that history when
planning a restore or a follow-up migration.

Run each focused check from the application root. The MySQL profile requires the
disposable test database and its restricted test account described in TESTING.md.

```powershell
php vendor/bin/pest --configuration=phpunit.xml --filter='EquipmentMissing|EquipmentReturn|EquipmentLoanResolution|EquipmentReservationStorage' --stop-on-error --stop-on-failure
php vendor/bin/pest --configuration=phpunit.mysql.xml --filter='EquipmentMissing|EquipmentReturn|EquipmentLoanResolution|EquipmentReservationStorage' --stop-on-error --stop-on-failure
```

On December 3 the owner ran both focused profiles above. SQLite passed 71 cases
with 739 assertions and skipped six InnoDB-specific cases. MySQL passed all
77 cases with 786 assertions, including both competing missing-unit commands.

On the same day the owner backed up the local MySQL demo (299,705-byte SQL
dump) and applied the five custody migrations. The subsequent migration status
listed all five as **Ran** in batch 6.

For the missing-unit browser rehearsal, run
`php ../tmp/us14-browser-rehearsal/rehearse.php --resolution` from the application
root. This helper prepares a separate SQLite loan with three released laptops and
the required staff assignments. Start with **Record missing equipment**. Flag one,
receive the other two as good through ordinary returns, then recover the flagged
unit as good against its issue. Verify the borrower sees zero outstanding and zero
missing and the loan stays open until the custodian confirms closure.

**December 3 browser rehearsal on isolated SQLite.** For occurrence 1 of
`7e9b678b-a7dc-4ae9-9eb9-a054f1e66ff5`, the borrower saw three laptops released
at 14:13:00 Manila. At 14:17:22 the borrower saw `equipment.missing-observed`
and the reason entered by Rehearsal Custodian in the reservation history. The
reservation showed **Approved** and the loan showed **Open**, with three
outstanding and one missing.

At 14:20:36 Rehearsal Custodian received two laptops in good condition. The
return screen showed one outstanding and one missing and linked to **Recover
missing equipment**. At 14:22:33 the custodian recovered the final laptop in
good condition. The recovery screen showed zero outstanding, zero missing and
no open missing issues. At 14:23:10 the custodian explicitly closed the loan.

The two-account browser check passed. The borrower's history showed
`equipment.returned`, `equipment.missing-recovered` and `equipment.loan-closed`
in that order, all recorded by Rehearsal Custodian. The borrower saw three
returned in good condition, zero damaged, zero outstanding and zero missing.
The reservation showed **Approved** and the loan showed **Closed** at 14:23:10 Manila.

**December 3 full regression results.** The owner ran both Pest profiles after
the missing-unit rehearsal. Each profile selected 860 cases. All 68 cases
skipped on SQLite passed on MySQL.

| Full profile | Passed | Skipped | Assertions | Duration | Exit code |
|---|---:|---:|---:|---:|---:|
| SQLite | 792 | 68 | 6,890 | 91.63 s | 0 |
| MySQL | 860 | 0 | 8,006 | 753.05 s | 0 |

### How the pool is counted

Under US-04/06 and WD-01/02/03/07, the service subtracts unavailable on-hand
stock, units still out on loan and the peak simultaneous unissued reservations.
Outstanding units count beyond their due date. Receipts reduce the physical
balance, while damaged returns stay in the unavailable on-hand count. A shortage
displays as zero available with a shortage flag. Handoffs use weekday working
hours, 08:00–17:00, with pickup before closing. The latest return date is the
pickup date plus three calendar days, subject to term and receiving windows.

The equipment service reuses Laravel 13.33.0 transactions, validation and Blade,
the room workflow’s current membership and eligibility checks, and the shared
three-live-Pending-group limit. Submissions lock the requester and pool before
rechecking the interval. Each successful transaction saves the group, occurrence,
audit event, retry receipt and status notification together. Physical release takes the same pool lock and records the
full approved quantity against the occurrence. A damaged return updates the
receipt balance and unavailable on-hand stock in the same transaction.

### Owner-run checks and local setup

From the application repository, use the dedicated profiles in [TESTING.md](TESTING.md).
Run these suites sequentially. The MySQL profile requires the disposable
cics_reservation_testing database and its dedicated test account. Expect exit 0,
with MySQL concurrency cases skipped on SQLite.

~~~powershell
php vendor/bin/pest --configuration=phpunit.xml --filter=EquipmentReservation --stop-on-failure; if ($LASTEXITCODE -eq 0) { php vendor/bin/pest --configuration=phpunit.mysql.xml --filter=EquipmentReservation --stop-on-failure }; $LASTEXITCODE
~~~

The owner ran this filter on November 18, 2026. The first SQLite run reported
28 passed, two MySQL-only skips and one failure while dropping a table containing
a receipt linked to its correction. The migration now checks that self-reference
at statement end. The rerun verified both rejection of an individual referenced
receipt deletion and successful teardown. SQLite reported **29 passed, 2 skipped,
165 assertions**. MySQL reported **31 passed, 182 assertions**. The command
exited 0. The MySQL cases exercised independent sessions contending for stock
and retry after a lock wait. Both profiles also checked 1,001 overlapping holds
and 1,001 open loans in the same pool.

The owner also ran the room request, decision, notification and demo guard
suites together with the equipment privacy test. Each profile passed all
**85 tests (478 assertions)**. This was a focused compatibility run.

Before applying the additive migration locally, confirm the development target
and take a current backup as in [ROOM_BOOKING_DEMO.md](ROOM_BOOKING_DEMO.md#apply-the-additive-schema-manually).
Inspect migration status. On the existing Increment B demo, expect only the new
custody migration to be pending.

~~~powershell
php artisan migrate:status; $LASTEXITCODE
~~~

~~~powershell
php artisan migrate --path=database/migrations/2026_11_18_000000_create_equipment_custody_tables.php; if ($LASTEXITCODE -eq 0) { php artisan migrate:status }; $LASTEXITCODE
~~~

D15 and D16 add two empty tables. Rolling them back after custody data exists
drops loan and receipt history. For an interrupted MySQL migration, inspect
migration status and the two tables before retrying. Use the current backup if
the database needs restoration.

Reuse the configured term, verified Demo Administrator with current catalog
permission, and eligible Demo Requester with a confirmed affiliation. For the
existing local demo administrator (ID 4), initialize the synthetic pool once.

~~~powershell
php artisan laan:configure-equipment-demo --actor=4; $LASTEXITCODE
~~~

The command reports the resource ID and whether it created the pool. Repeating
it finds the original pool and preserves its inventory. In the requester browser,
open the dashboard and follow the walkthrough above. To process committed
equipment status notifications with the reviewed local log mailer, run the
following one-liner. It also expires due Pending equipment holds.

~~~powershell
php artisan laan:process-reservations --equipment --limit=100; $LASTEXITCODE
~~~

## Increment B room approval and rejection

The staff room decision queue is available from the dashboard at
`/staff/room-decisions`. For each room, viewing requests requires
`reservation.view-assigned` and an active view assignment. Recording a decision
requires `reservation.decide-assigned` and an active decision assignment.
An approver using the review screen needs both capabilities. The request owner
cannot decide their own request.

For a single-occurrence Pending request, an independent approver explicitly
confirms review of the signed paper before approving. The approver can reject
missing or incomplete paperwork and must give a reason the requester can read.
The saved expiry is the deadline for a decision. Approval keeps the held slots
as a commitment. Rejection releases them. The requester can see the outcome,
actor, time and reason in **My reservations**. The existing room processor
handles status notifications after the database transaction commits.

This implements the room decision portion of US-12 and its US-10 history
requirement. It reuses the D05 assignments, D12–14 booking records and D21–23
audit, notification and command records. Laravel 13.33.0 supplies transaction,
validation and Blade components. The current permission reader uses the Spatie
8.3.0 grant tables and checks the exact web capability at decision time.
Role and scope provisioning is a separate task. The local demo administrator's
catalog permissions alone do not grant staff review access.

On 18 November 2026 the owner ran the focused Pest filter
`RoomReservation(Decision|Outbox|Test)` with `--stop-on-failure` on both profiles.
SQLite (`phpunit.xml`) reported 85 passed, 7 skipped, 461 assertions in 48.52s,
exit 0. MySQL (`phpunit.mysql.xml`) reported 92 passed, 513 assertions in
86.28s, exit 0. The seven SQLite skips exercised InnoDB locking and snapshot
behavior and passed on MySQL.

The owner's full regression summaries on 18 November reported:

| Profile | Passed | Skipped | Assertions | Duration | Exit |
|---|---:|---:|---:|---:|---:|
| SQLite (`phpunit.xml`) | 642 | 52 | 5,514 | 49.70s | 0 |
| MySQL (`phpunit.mysql.xml`) | 694 | 0 | 6,500 | 380.57s | 0 |

The supplied transcript starts partway through the SQLite run and includes both
profiles' summaries and exit codes. It omits the opening command and does not
identify the exact source revision at execution time.

On 18 November 2026 the owner confirmed clean implementation commit
`0d96b521e9a69ab02a0c5ad9481568ddd42ff96d` on `feature/room-booking-increment-b`.
In the local walkthrough, Demo Administrator reviewed Demo Room A using explicit
view and decision assignments. Demo Requester saw one Approved and two Rejected
requests, including the recorded rejection reasons. Weekly availability showed
the approved 09:00–10:00 commitment on 26 November. The manual processor
accepted six notifications through the log transport and both rejected request
pages showed Sent. The native picker’s minute selection remains open.

The [18 November SDLC checkpoint](../DOCUMENTS.md#room-booking-increment-b-checkpoint-on-18-november-2026)
links the implementation, tests and browser evidence, with their verification
limits. Earlier Increment A evidence follows.

Previous implementation: [Room booking Increment A](#room-booking-increment-a--17-november-2026),
with single-occurrence room requests, owner screens and additive storage.
Owner-run full regressions report 617 passed / 45 skipped on SQLite and 662
passed on MySQL after a focused test-helper correction. The SQLite transcript
omits its opening; evidence and remaining browser checks are recorded below.
The [local demo checkpoint](../DOCUMENTS.md#increment-a-local-demo-and-browser-verification-checkpoint-on-17-november-2026)
records the successful synthetic setup, bounded browser walkthrough and print
fix at owner-confirmed clean commit `16b8545`; broader acceptance remains pending.
See [the manual guide](ROOM_BOOKING_DEMO.md).

Previous verified increment: [D03 membership administration](#d03-membership-administration)
is implemented with screens and owner-supplied passing focused and full
SQLite/MySQL results. The full SQLite transcript omits its opening command and
early results; the evidence limits are recorded below. Browser acceptance is
pending; role/scope administration remains separate. The preceding
[D02 affiliation catalog administration](#d02-affiliation-catalog-administration)
has owner-supplied passing focused and full SQLite/MySQL results, with the
full SQLite transcript limited to its summary and exit code. Browser acceptance
remains pending. [C01 eligibility administration](#c01-eligibility-administration)
is the preceding implementation checkpoint; [C01 AD-06 email lifecycle](#c01-ad-06-email-lifecycle)
records an earlier checkpoint.

[C01/CQ-03 User-Spatie integration](#c01cq-03-user-spatie-integration)
records an earlier implementation checkpoint. [D05 staff scope storage](#d05-staff-scope-storage)
records the preceding verified schema checkpoint.
[D04 resource storage](#d04-resource-storage)
and [D03 membership storage](#d03-membership-storage) record earlier checkpoints.
[D23 command-receipt storage](#d23-command-receipt-storage) records an earlier
checkpoint.
[D21 audit-history storage](#d21-audit-history-storage) records the earlier checkpoint.
[AD-07 self-service deletion restriction](#ad-07-self-service-account-deletion)
records the earlier account-deletion safeguard and its preserved evidence.
Earlier test reports describe behavior at their respective checkpoints.
The later [P2 test mail isolation fix](#p2-test-mail-isolation) has passed static,
synthetic unit and owner-run focused/full SQLite/MySQL checks, with the missing
opening of the full SQLite transcript noted below. The D02 totals below remain
historical results. The fix was reviewed, committed and merged through PR #1;
the [7 November documentation checkpoint](../DOCUMENTS.md#pr-1-merge-and-p2-documentation-checkpoint-on-7-november-2026)
records the evidence and confirmed shared baseline.

## Earlier development checkpoints

The project is in **Development**. The [20 November US-12 checkpoint](../DOCUMENTS.md#equipment-decision-checkpoint-on-20-november-2026) records the two equipment decisions and their effects on stock. The [19 November equipment checkpoint](../DOCUMENTS.md#equipment-borrowing-checkpoint-on-19-november-2026) records pooled stock and Pending equipment requests. The earlier [Increment B checkpoint](../DOCUMENTS.md#room-booking-increment-b-checkpoint-on-18-november-2026)
records independent room decisions, requester history and local notification processing.

For Increment A, the owner confirmed implementation commit `b6de7cc` and later clean print-fix
commit `16b85452bf650e329cbbb1a5a1132b930e4363ea`. The
[implementation checkpoint](../DOCUMENTS.md#room-booking-increment-a-documentation-checkpoint-on-17-november-2026)
retains the full SQLite/MySQL regression results and evidence limits. The
[local demo and browser checkpoint](../DOCUMENTS.md#increment-a-local-demo-and-browser-verification-checkpoint-on-17-november-2026)
advances Development and Verification to v1.11, preserving earlier documents
and test evidence. Local setup, request/cancellation, provisional letter,
reported non-owner denial, released-interval preview and one-page short-letter
preview are recorded. Full browser acceptance, publication and merge remain
unconfirmed; Git and runtime evidence are owner-supplied.
The preceding verified identity foundations include D03 membership
administration, with owner-supplied passing focused and full SQLite/MySQL
results and the full SQLite opening omitted. D02 affiliation catalog
administration and its additive revision migration have owner-run focused and
full-regression results, subject to the evidence limits below. C01 eligibility
administration and D05 record earlier implementation and schema checkpoints.
The local walkthrough verified equipment approval and rejection on November 20. The physical release path passed its focused SQLite and MySQL tests. The local handover walkthrough remains open. For physical receipts, see [US-15](#physical-equipment-returns-us-15). Role/scope administration and deployment readiness remain open.
The leader coordinates the remaining feature work.

For the D03 increment, the owner supplied clean local `main` at
`cb47c9f17583d86b7dc4cf11ea8d0ffd2e55e517` (PR #2 merge), then created
`feature/d03-membership-administration`. The owner confirmed implementation
commit `80703b00f15694eb13aa045a66e7566cf9b05569` and clean status on 14 November.
These are owner-supplied Git results; the assistant did not run Git. D03
publication and merge remain unconfirmed. Earlier publication history follows unchanged.

The owner supplied clean status at `df303423fe6567fdd0d18a655fea7dcb3c8a468f`
before this D02 catalog increment, following the eligibility SDLC checkpoint.
The owner confirmed publishing `feature/database-foundations` to
[GitHub](https://github.com/CambaRalphVincent/cics-reservation/tree/feature/database-foundations)
on 3 November, with local and remote at the same commit and a clean working tree.
The implementation commit is `cf46f57a8751cd11fd58f7401d9d8807a80cb3a9`;
the owner reconfirmed clean status at that commit on 5 November before the SDLC
update. These describe the pre-merge publication history. On 7 November, owner
Git output confirmed [PR #1](https://github.com/CambaRalphVincent/cics-reservation/pull/1)
merged at `81fcb5c7475c71906715fc60455800a0f6261739`, with a successful local
fast-forward, clean `main` and `0 0` tracking comparison. Fix commit
`0d01fae046941f4fbf1d687ac7ffec98c49892c5` is included. Use the leader-confirmed
starting revision for new task branches; this merge does not establish deployment
or complete workflow acceptance.

The [shared Google Drive folder](https://drive.google.com/drive/folders/1hFwAeE_XLbAxbdQfMS6nmk-JuQGSkp0o?usp=sharing)
is the team location supplied by the project leader for SDLC documents.
Request access from the leader if needed. Contents and teammate permissions have
not been verified here. The numbered SDLC folders and `DOCUMENTS.md` in the
leader's enclosing workspace are **outside this repository**. Links below that
start with `../` work in that layout; a standalone clone needs the corresponding
document from Drive. Ask the leader for the current approved version.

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

At installation, `App\Models\User` had no `HasRoles` trait. The later
[User integration preparation](#c01cq-03-user-spatie-integration) adds it, with
focused and full SQLite/MySQL verification recorded below.
The installation added no roles,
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
contents; only disposable data should ever be used here. The next checkpoint
at that time was reviewing and manually committing the cache safeguards, tests
and documentation, then continuing the shared identity and authorization
foundations. The current preparation is linked at the top of this README.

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
Reservation/audit record preservation still needs its own workflow tests.
The later [User integration preparation](#c01cq-03-user-spatie-integration)
adds assigned-grant preservation assertions to these deletion-denial cases;
the owner-run focused SQLite/MySQL results below now cover those assertions.
AD-06 remains pending.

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

## D05 staff scope storage

**Prepared on 24 October 2026; focused and full SQLite/MySQL suites passed
in the owner-supplied results.** The owner
accepted exact action-specific capability names and the lifecycle semantics
below during design review. This records that accepted refinement; it does
not claim the shared design document has already been revised.

[The D05 migration](database/migrations/2026_10_24_000000_create_staff_scopes_table.php)
adds an empty table after D04. It changes no preceding table and creates no
roles, permissions or assignments.

| Column | Storage and responsibility |
|---|---|
| `user_id` | Required reference to `users.id` |
| `resource_id` | Required reference to `resources.id` |
| `capability` | Required exact action name, VARCHAR(32), from the allowlist below |
| `active` | Required stored 0 or 1, default 0 |
| `assigned_at` | Required DATETIME(6) on MySQL, no default; latest activation time under the service contract |
| `revision` | Required BIGINT UNSIGNED on MySQL, default 0; later services advance it without resetting |

The primary key is `(user_id, resource_id, capability)`. Inactive rows reserve
that same key. Both foreign keys restrict parent deletion and ID changes even
after revocation. There is no surrogate ID, automatic timestamp or duplicated
resource kind. The primary key supports user/exact-scope lookups; one additional
`resource_id` index supports reverse resource lookups and its foreign key.

The accepted vocabulary and future service compatibility rules are:

| Resource kind | Capability names |
|---|---|
| Room and equipment | `reservation.decide-assigned`, `reservation.view-assigned`, `utilization.view-assigned`, `utilization.export-assigned`, `audit.view-assigned` |
| Room only | `room.observe-assigned` |
| Equipment only | `equipment.release-assigned`, `equipment.no-show-assigned`, `equipment.receive-assigned`, `equipment.condition-assigned`, `equipment.correct-assigned`, `equipment.close-assigned`, `equipment.reconcile-assigned`, `overdue.view-assigned` |

The database enforces this exact 14-name vocabulary. MySQL uses
`utf8mb4_0900_bin` for case-, accent- and trailing-space-sensitive comparison;
SQLite uses BINARY plus a text-type check. Blank, broad duty categories,
wildcards, own/global/admin names and noncanonical spellings are rejected.
Cross-table resource-kind compatibility remains a service rule at both
assignment and use; a row CHECK does not implement it.

Granting activates a row. Revocation retains its triple and `assigned_at`,
sets `active` to false and advances the revision. Reactivation uses the same
row, advances the revision again and replaces `assigned_at` with the latest
activation time. Earlier activations/revocations belong in D21 history.
These transitions require explicit future service writes: the schema does not
automatically advance revisions, enforce monotonicity or forbid direct child
deletion/key changes. Even an inactive row that was never activated can be
stored with a supplied timestamp; the service owns its semantic truth.

MySQL retains the native unsigned revision range, 0 through
18,446,744,073,709,551,615. SQLite supports 0 through
9,223,372,036,854,775,807 and checks integer storage. Future services must
preserve revision precision, including transport through PHP/JSON/browser
clients, and reject exhaustion before incrementing. Tests compare large values
as decimal strings. SQL conversion is not request-input validation. UTC remains
an application convention; SQLite does not reproduce MySQL datetime validation.

The migration follows D03's connection/SQL pattern because the installed
Blueprint has no CHECK API. MySQL creates the InnoDB table, constraints and
index together. SQLite creates its table and separate index in an explicit
transaction. Unsupported drivers fail before DDL. No trigger, service/model,
dependency, test-profile change or historical migration edit is needed.

[The focused suite](tests/Feature/Database/StaffScopeMigrationTest.php) follows
the standalone `DatabaseMigrations` pattern: build D01-D04, D21, D23 and
package foundations, then apply D05 in its own last batch. Its 15 cases cover
composite-key conflicts, inactive duplicates, allowed/invalid capabilities,
NULL/type/range failures, defaults, both parent restrictions, explicit
lifecycle storage, rename/retirement preservation, upgrade/rollback/reapply
preservation, and rollback of synthetic scope/user-revision/audit/receipt
writes after a duplicate. The synthetic D21 fixture identifies the target user
and carries the full scope key in its snapshot; it does not invent a scope ID.

**Security and regression boundary:** neither a scope row nor a permission
alone grants resource authority. Future server policies must check current
permission, active applicable scope, resource kind, action-specific identity/duty/state,
and the independent-decision/custody rules. Permission removal must deny
continued use of a retained active scope. Restoring that permission can restore
authority unless the assignment was explicitly revoked. Keep policy actions
distinct from raw Spatie permission names so its Gate callback cannot bypass
resource checks. Read/export/audit capabilities remain separate from processing.
Resource retirement blocks new requests under WD09; it must not blanket-block
processing of existing obligations.

Before exposing scope commands, add unauthenticated/wrong-role/wrong-scope/
wrong-kind and self-decision/self-custody denial tests, stale-revision and
permission-revocation tests, replay and simultaneous first-grant/revoke tests,
and limits on command abuse. Follow the accepted deterministic lock order,
including the target-user lock when a scope row does not yet exist; read current
authority after lock waits. Commit state/revisions with D21 and D23 together.
Endpoint authorization, real concurrency, replay, audit history and deployment
readiness are not established by these storage tests.

**Assistant static verification on 24 October 2026: passed.** Both syntax
checks and the explicit-file Pint check passed. The exact commands were:

```powershell
php -l database/migrations/2026_10_24_000000_create_staff_scopes_table.php
php -l tests/Feature/Database/StaffScopeMigrationTest.php
php vendor/bin/pint --test --cache-file=../tmp/d05-staff-scope-pint-20261024.cache database/migrations/2026_10_24_000000_create_staff_scopes_table.php tests/Feature/Database/StaffScopeMigrationTest.php
```

The formatter cache is outside the application repository. Independent source
review corrected the MySQL boolean metadata expectation, added actual excluded
college-wide permission keys, and required the synthetic transaction to reach
the intended duplicate insert before its rollback assertion could pass.

**Not run by the assistant:** database tests, migrations, application bootstrap
and Git commands. D04's historical passing totals do not qualify D05.

**Owner-supplied focused results recorded on 24 October 2026:**

| Profile | Passed | Skipped | Assertions | Duration | Exit code |
|---|---:|---:|---:|---:|---:|
| MySQL | 15 | 0 | 486 | 20.35 s | 0 |
| SQLite | 14 | 1 | 530 | 0.98 s | 0 |

Neither run reported failures. SQLite's WARN heading corresponds to the single
intentional MySQL metadata/unsigned-range skip. SQLite's extra dynamic-type
and BLOB checks account for different assertion totals; these durations are
individual test runs, not performance benchmarks. The supplied commands select
the intended profiles and include the displayed exit codes. The output does
not identify the tested Git revision or include an execution timestamp; the
date above is the recording date. These focused results qualify D05 storage
behavior; full-suite evidence follows below. Endpoint authorization and real
concurrency remain outside this evidence. The assistant did not rerun either suite.

**Owner-supplied full regression results recorded on 24 October 2026:**

| Profile | Passed | Skipped | Assertions | Duration | Exit code |
|---|---:|---:|---:|---:|---:|
| SQLite | 155 | 12 | 1,835 | 29.13 s | 0 |
| MySQL | 167 | 0 | 1,928 | 119.61 s | 0 |

The two pasted full-suite attachments report no failures or unexpected
diagnostics. Their displayed commands and exit codes match the full-profile
one-liners below. SQLite's 12 skips are intentional MySQL-only cases: two each
for affiliations, audit events, command receipts and resources, plus one each
for permissions, staff scopes, user affiliations and user identity. Each of
those 12 named cases passes in the supplied MySQL run. Both outputs contain
167 cases across 18 groups, including authentication, profile/account behavior,
test-environment guards and all preceding database foundations.

Focused cases are included in the full suites; do not add the runs as distinct
coverage. As with the focused evidence, these outputs provide durations and
exit codes but no execution timestamp, tested Git revision or independent
server/account identity report. The date above is the recording date. The
assistant reviewed the supplied output without rerunning tests or issuing
database commands. These results qualify D05 storage and the exercised
regressions; they do not establish complete authorization, concurrent command
behavior, deployment readiness or migration of a development/production database.

Manual verification uses PowerShell in
`C:\src\component-based-software-engineering\cics-reservation`.
Before each database run, follow [TESTING.md](TESTING.md): verify the selected
profile, disposable test data, uncached configuration, and no concurrent runs.
For MySQL, confirm the dedicated local `cics_reservation_testing` database and
restricted `cics_laan_test` account. These suites use `migrate:fresh`, which
can destroy every table in their selected database.

The commands below identify the reported runs. No test rerun is needed for
this documentation-only update; rerun after relevant source changes.
For a later rerun, start with SQLite and inspect its result:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Database/StaffScopeMigrationTest.php; $LASTEXITCODE
```

Expected: 14 passing cases, one MySQL-only metadata/unsigned-range skip, and
exit 0. If that passes, run focused MySQL:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Database/StaffScopeMigrationTest.php; $LASTEXITCODE
```

Expected on a later rerun: all 15 cases pass, no skips, exit 0. Stop and review
any failure before continuing. Both focused and full profiles have passed in
the owner-supplied results. Retain these full-profile commands for later
regression checks and run them separately:

```powershell
php vendor/bin/pest --configuration=phpunit.xml; $LASTEXITCODE
```

Wait for completion and review the result before starting MySQL:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml; $LASTEXITCODE
```

Record sanitized output, exit codes, counts/skips, date and manually identified
tested revision/uncommitted state. No development migration is required for
these isolated tests. A failure or interruption may leave partial test state;
retain its output and use TESTING.md recovery guidance.

Rolling D05 back drops all scope assignments. Reapplying creates an empty table;
it does not restore assignments. Earlier foundations remain, and later dependent
migrations must be rolled back first. Retained data needs a reviewed forward
correction or verified backup/restore. Before application, withdrawing the
source change needs no database rollback.

For manual source review, run `git status --short`, `git diff --stat`,
`git diff --check` and `git diff -- README.md`. These commands do not change
files. Expected scope: this README, CONTRIBUTING.md and the two new PHP files.
Ordinary `git diff` omits untracked files; open both linked sources explicitly and
review the staged diff again before committing. All Git operations remain manual.

For CBSE, this is custom domain storage composed with existing Laravel
13.33.0 migration/connection/transaction facilities (MIT), Pest 5.2.1 (MIT)
and PHPUnit 13.3.4 (BSD-3-Clause). Lockfile and installed versions were inspected.
Spatie Permission 8.3.0 (MIT) remains the permission component; D05 does not
implement its model/policy integration. No package was added or modified.
Static checks and the owner-supplied focused and full runs provide storage
and regression qualification evidence for this increment. Command-service,
authorization and concurrency qualification remain later work. Revisit extra
indexes only when measured queries justify them, and service abstractions when
actual command boundaries require them.

## C01/CQ-03 User-Spatie integration

**Prepared on 29 October 2026; owner-run focused and full SQLite/MySQL
suites passed.** This bounded increment follows Design v0.6
sections 13, 15 (CQ-03), 19 and 23, and supports US-01/02/26 without marking
those stories complete. Earlier SDLC records and test evidence remain historical
evidence; the results below qualify this bounded integration and the exercised
regressions. The [29 October SDLC checkpoint](../DOCUMENTS.md#c01-cq03-documentation-checkpoint-on-29-october-2026)
records Development and Verification v1.4 and preserves the earlier documents
and test evidence.

[User](app/Models/User.php) now uses the installed Spatie Permission 8.3.0
(MIT) HasRoles trait alongside HasFactory and Notifiable. The existing web
session guard, name/email/password fillable allowlist, casts and hidden fields
are preserved. No dependency, migration, configuration, production grant,
administrator account or administrative endpoint is added.

The normal call path is Laravel Gate or User::can() to the package's permission
check, using direct grants or permissions inherited from roles. Trusted code
uses Role/Permission APIs for assignment and revocation. These APIs do not
authorize their caller or create CICS audit events, receipts or revision changes;
future command services must enforce those requirements before exposing writes.

[UserPermissionIntegrationTest](tests/Feature/Auth/UserPermissionIntegrationTest.php)
adds ten package-integration cases: no implicit grants; direct and role-inherited
web permissions; actor/ability isolation; mixed-guard rejection without partial
writes; direct, role and role-permission revocation using refreshed readers;
no implicit admin-role bypass; and a distinct synthetic Gate action whose
denying callback must execute despite a raw permission grant. The synthetic
action is qualification of Gate composition, not an implemented resource policy.

[RegistrationTest](tests/Feature/Auth/RegistrationTest.php) retains normal
registration and checks pending, unverified, unprivileged persisted defaults.
One new forged-input case supplies existing role/permission references and
protected identity values; registration must still create an ordinary account.
[ProfileTest](tests/Feature/ProfileTest.php) extends the existing correct,
wrong and missing-password deletion-denial cases with a role-derived permission
and a separate direct grant. The fresh account, session and both grant types
must survive the 403. This targets the package's Eloquent deleting hooks,
which would otherwise detach grants before the final user deletion.

**Engineering and remaining boundary:** reuse the existing package and tables;
no additional service abstraction or dependency is needed. Permission checks
can load grant relationships, so avoid repeated fresh-model loading in future
loops and measure actual query workloads when policies are introduced. A loaded
User is not current authority after another writer revokes access. These tests
refresh readers and do not prove transaction locking or concurrent revocation.

Keep application policy-action names distinct from raw package permission
names: Spatie's Gate::before callback can short-circuit a same-named policy.
Future resource policies must check current permission, active applicable
scope, kind, owner/state and independent-actor rules. No blanket administrator
allow callback, wildcard permission or role-only fallback is added. AD-06,
MustVerifyEmail activation, eligibility/affiliation administration, D05 command
lifecycle, audited D21/D23 replay and real concurrency remain pending.

For CBSE, this is CQ-03 component reuse through the installed package's public
User/Role/Permission and Laravel Gate APIs. Spatie 8.3.0 and Laravel 13.33.0
versions match the lockfile and installed metadata; both are MIT. Existing
package source and schema are unchanged. Static checks and the owner-run
focused package/HTTP tests provide bounded integration qualification.
The owner-run full suites below provide the exercised regression evidence.
Substantive Breeze registration/verification adaptation remains a later C01
increment; this change does not claim new white-box adaptation of those flows.

**Assistant static verification on 29 October 2026: passed.** The exact commands
were:

~~~powershell
php -l app/Models/User.php
php -l tests/Feature/Auth/UserPermissionIntegrationTest.php
php -l tests/Feature/Auth/RegistrationTest.php
php -l tests/Feature/ProfileTest.php
php vendor/bin/pint --test --cache-file=../tmp/c01-cq03-user-spatie-pint-20261029.cache app/Models/User.php tests/Feature/Auth/UserPermissionIntegrationTest.php tests/Feature/Auth/RegistrationTest.php tests/Feature/ProfileTest.php
~~~

Each exited 0. The explicit-file Pint check writes only its cache outside the
application repository. No Git, application bootstrap, migrations or database
tests were run by the assistant. D05's passing totals do not qualify this change.

**Owner-supplied focused results recorded on 29 October 2026:**

| Profile | Passed | Skipped | Assertions | Duration | Exit code |
|---|---:|---:|---:|---:|---:|
| SQLite | 21 | 0 | 159 | 42.99 s | 0 |
| MySQL | 21 | 0 | 159 | 42.21 s | 0 |

Both supplied outputs list all ten UserPermissionIntegrationTest cases,
three RegistrationTest cases and eight ProfileTest cases. No failure, warning
or skip is shown. These results cover the package grant/deny behavior,
refreshed-state revocation, synthetic Gate composition, forged registration
and role-bearing self-deletion denial described above. They do not establish
resource policies, AD-06, audited commands or real concurrent revocation.

The displayed commands match the focused one-liners below. These are owner-run
results; the assistant did not rerun them. Durations describe individual runs,
not performance benchmarks. The recording date is not an independently
attested execution timestamp, and no tested Git revision was supplied.

**Owner-supplied full regression results recorded on 29 October 2026:**

| Profile | Passed | Skipped | Assertions | Duration | Exit code |
|---|---:|---:|---:|---:|---:|
| SQLite | 166 | 12 | 1,935 | 13.04 s | 0 |
| MySQL | 178 | 0 | 2,028 | 97.73 s | 0 |

Both full outputs list the same 178 cases across 19 groups and retain all
167 case names from D05. Eleven cases are added: ten package-integration cases
and one forged-registration case. Existing registration and profile cases
also gain assertions. Case-name continuity does not establish unchanged source;
the focused cases are included in the full totals, not additional unique coverage.

SQLite's twelve MySQL-only skips are unchanged: two each for affiliations,
audit events, command receipts and resources; one each for permissions, staff
scopes, user affiliations and user identity. Every corresponding case passes
in MySQL. SQLite WARN headings match the groups containing these expected
skips. Neither output shows a failure or unexpected diagnostic.

The two supplied attachments select the full profiles shown below and each
ends with exit code 0. They establish owner-run evidence for this increment,
including authentication, profile, test-environment guards and preceding
database foundations. They do not establish AD-06, resource authorization,
audited command services, concurrent requests, UAT or deployment readiness.
Durations are individual observations; no execution timestamp or tested Git
revision was supplied. The assistant reviewed the output without rerunning tests.

Manual verification runs in PowerShell from
C:\src\component-based-software-engineering\cics-reservation. Follow
[TESTING.md](TESTING.md) first: confirm disposable test data, the intended
profile, uncached configuration and no concurrent runs. MySQL must use the
dedicated local cics_reservation_testing database and cics_laan_test account.
RefreshDatabase can recreate tables; selected test paths do not protect other
data in that database. Never point these commands at retained data.

The focused commands below identify the reported runs and remain available
for relevant later reruns. No focused rerun is needed solely to record these
results. For a later rerun, start with SQLite:

~~~powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Auth/UserPermissionIntegrationTest.php tests/Feature/Auth/RegistrationTest.php tests/Feature/ProfileTest.php; $LASTEXITCODE
~~~

Expected after successful execution: 21 passing cases, no intentional skips,
exit 0. Review the output before focused MySQL:

~~~powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Auth/UserPermissionIntegrationTest.php tests/Feature/Auth/RegistrationTest.php tests/Feature/ProfileTest.php; $LASTEXITCODE
~~~

Both focused and full profiles have now passed in the owner-supplied output.
No rerun is needed solely for this documentation update. The following commands
identify the reported full runs and remain available after relevant changes
to the shared User model or its callers. Run SQLite first and stop on any
failure or unexpected warning:

~~~powershell
php vendor/bin/pest --configuration=phpunit.xml; $LASTEXITCODE
~~~

Review that result before starting:

~~~powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml; $LASTEXITCODE
~~~

Expected: no failures and exit 0; the existing MySQL-only skips remain
intentional on SQLite. Record actual totals, assertions, duration, warnings,
exit code and manually identified tested revision/uncommitted state. The
$LASTEXITCODE expression displays the preceding process result; it is not an
additional test or an automatic stop-on-failure mechanism.

For source review, run this separate read-only one-liner:

~~~powershell
git status --short; git diff --check; git diff --stat; git diff -- app/Models/User.php tests/Feature/Auth/RegistrationTest.php tests/Feature/ProfileTest.php README.md CONTRIBUTING.md
~~~

Expected scope: those five modified files and the new integration test. Open
the new test explicitly because ordinary git diff omits untracked contents.
Review the staged diff after selective staging. All Git work remains manual.

This source-only increment has no schema rollback. If it is withdrawn before
dependent features use it, remove the reviewed model integration, tests and
documentation through a manual change without altering existing tables or
grants. Source restoration cannot recover data erased by a misdirected test
run; retain failed output and follow TESTING.md recovery guidance.

## C01 AD-06 email lifecycle

Prepared on 30 October 2026 against Requirements v1.7 sections 6/10g and
Design v0.6 sections 6, 8, 13, 15 and 19. **Owner-run focused SQLite and MySQL
reruns and full regression suites passed; browser checks remain pending.**
Earlier results above remain evidence for their recorded revisions, not this change.
Eligibility administration, D23 replay and reservation submission remain
separate work.

User now implements Laravel's MustVerifyEmail contract. Registration creates
an unverified, pending, unprivileged account and redirects to the verification
notice. Authenticated unverified users can still correct their profile, resend
verification and log out. The dashboard displays the current eligibility
state after email verification; status text grants no reservation authority.

Requests enter the existing registration/profile/verification controllers.
Validated input reaches [IdentityService](app/Services/IdentityService.php),
which locks and reloads the current user for profile and verification changes.
It writes identity state and a D21 audit event in the same transaction. There
is no new migration, dependency, privileged endpoint or D23 receipt engine.

| Transition | State and revision behavior |
|---|---|
| Registration | Pending/unverified defaults, zero revisions and no grants. Account and `user.registered` audit commit together. |
| Changed email | Clear verification and confirmation actor/time; confirmed becomes pending, pending stays pending, withdrawn stays withdrawn. Advance email_revision and identity_revision once. |
| Name-only edit | Preserve verification, eligibility and email_revision; advance identity_revision so an older profile form cannot overwrite the edit. |
| Entirely unchanged profile | No state, revision, audit or notification change. |
| Current verification | Check signed email_revision and current email hash under the lock; set verification, advance identity_revision and append one audit event. Eligibility is unchanged. |
| Current verified-link replay | Check link freshness first, then return without another event or revision. |

Profile forms carry expected_identity_revision as a decimal string, retaining
it alongside old editable input after validation errors. A stale form receives 409 and must be reloaded; protected identity/grant fields are
not accepted as writable input. Existing trimming and lowercase validation
remain consistent between registration and profile editing. No domain
allowlist, bulk email backfill or new eligibility-evidence policy is introduced.

The public VerifyEmail::createUrlUsing extension adds email_revision to the
framework's temporary signed URL. Authentication, signature expiry and resend
throttling remain. Missing/malformed/stale revisions, wrong users/hashes,
tampered/expired links and old A-address links after A -> B -> A are rejected.
Links do not use identity_revision: a fresh independent eligibility decision
may advance identity_revision without invalidating the current email's link.
Earlier links without email_revision must be replaced using resend.

Revision arithmetic uses exact decimal strings, including MySQL unsigned
BIGINT values above PHP_INT_MAX; exhaustion rejects the whole change. SQLite
uses its smaller signed integer ceiling. Unknown/incoherent stored eligibility
requires review instead of silent repair. D01 storage alone does not enforce
these service invariants.

Memberships, active/revoked staff scopes, grants and previous audit records
are preserved. Reservation tables and submission consumers are not yet
implemented, so preservation of real reservation workflows and both complete
verification/administration orders remain integration obligations. Fixtures
representing a prior eligibility decision do not implement administration.

D21 snapshots include only relevant identity values and string revisions;
passwords, tokens, signed links and request payloads are excluded. Event names
are user.registered, user.profile_updated, user.email_changed and
user.email_verified. The newly created account is both subject and actor for
self-registration; this records an unverified account action, not a verified
person, administrator decision or system event. This is the implementation
choice under the design's general identity-audit requirement.

Registered and verification notifications run after commit; Verified also
fires after the verification transaction commits. [VerificationDelivery](app/Services/VerificationDelivery.php)
reloads one recipient snapshot and handles only mail transport exceptions.
A sanitized warning and visible resend message distinguish delivery failure
from account-save failure. Other programming/database errors propagate.
No transport exception payload, address, credential or signed link is logged
by that handler. Registration is limited to six attempts per minute per IP;
profile writes to six per minute per authenticated account. Existing verification
and resend limits remain six per minute. These are local application controls,
not proof of distributed abuse protection or durable/inbox delivery.

Reuse evidence is CQ-01 Laravel transactions/authentication, CQ-02 substantive
adaptation of Breeze-generated registration/profile/verification source, and
the existing verification notification/public URL hook. Vendor source is
unchanged. [The before-change source manifest](../archive/implementation-baseline-c01-ad06-2026-10-30/manifest.json)
identifies exact application files, prior tests, Breeze 2.4.2 stubs and license.
The owner supplied clean baseline commit
538257d9025f2318be56280ea820e9e49eb542e2 before edits. Earlier SDLC documents and
test evidence are unchanged. The focused and full results below qualify this
bounded implementation and its exercised regressions. The
[30 October SDLC checkpoint](../DOCUMENTS.md#c01-ad06-documentation-checkpoint-on-30-october-2026)
records Development and Verification v1.5, preserving earlier documents, the
source baseline and both failed and passing test evidence.

### Focused and full verification and limits

Recorded on 30 October 2026 from owner-supplied output; the assistant did not
execute these tests. Both latest runs list the same 101 cases in the same order.
SQLite skips exactly the unsigned revision and MySQL row-lock cases described
below; both pass on MySQL. No unexpected diagnostic appears in the passing
output. WARN headings identify the two groups with intentional SQLite skips.

| Latest focused run | Passed | Skipped | Assertions | Duration | Exit code |
|---|---:|---:|---:|---:|---:|
| SQLite rerun | 99 | 2 | 700 | 4.43 s | 0 |
| MySQL rerun | 101 | 0 | 724 | 17.95 s | 0 |

**Owner-supplied full regression results recorded on 30 October 2026:**

| Full run | Passed | Skipped | Assertions | Duration | Exit code |
|---|---:|---:|---:|---:|---:|
| SQLite | 228 | 14 | 2,442 | 8.23 s | 0 |
| MySQL | 242 | 0 | 2,559 | 107.21 s | 0 |

Both full outputs list the same 242 cases in the same order across 21 groups.
They retain all 178 C01/CQ-03 case labels and add 64. All 101 focused cases
appear in the full suites and are not additional passes to sum with them.
The earlier 12 SQLite skips remain, with the two AD-06 MySQL-only cases added.
All 14 skipped cases pass on MySQL; SQLite WARN headings correspond exactly
to groups containing skips. No failure or unexpected diagnostic appears in
the full outputs, and the earlier view-cache errors did not recur.

The SQLite attachment includes the earlier focused MySQL result before the
full SQLite command; that prefix is not another full run. Neither full output
independently attests a tested revision, execution timestamp or live database
account/server identity. Results are owner-run evidence, not assistant execution.

Earlier failed output remains relevant: the first supplied excerpt (its command
and opening header were absent) reports 97 passes, 2 skips, 2 failures and 673
assertions in 54.34 s, exit 1. Its failures occur while compiling verification
mail templates during registration. The earlier complete MySQL output reports
100 passes, 1 failure and 721 assertions in 63.84 s, exit 1; the failure occurs
while rendering the profile view. All reported failures show Windows error 5,
access denied, during replacement of a compiled Blade view file.

The owner reports sequential runs with no other PHP process. Read-only inspection
found no read-only file attribute or obvious deny ACL, and each failed temporary
file matched its eventual compiled target byte-for-byte. No application source,
test, cache or permission change was made by the assistant between those failed
runs and the passing reruns. The intermittent filesystem failure's underlying
cause is unconfirmed; do not erase the failures or claim a verified environment
fix. If it recurs, retain the output and investigate the file lock before
changing application behavior or weakening checks.

These outputs contain exit codes but no execution timestamps or attested tested
revision. The clean commit above identifies the before-change baseline, not
the tested uncommitted implementation. Durations are observations, not benchmarks.

[EmailVerificationTest](tests/Feature/Auth/EmailVerificationTest.php) exercises
actual notification URLs, route enforcement, link rejection, replay and
verification rollback. [EmailLifecycleTest](tests/Feature/Auth/EmailLifecycleTest.php)
covers state transitions, stale forms, forged input, preserved relationships,
exact/exhausted revisions, audit failure, notification timing and throttles.
Registration/profile tests retain prior case names and add lifecycle assertions.

[EmailLifecycleTransactionTest](tests/Feature/Database/EmailLifecycleTransactionTest.php)
uses DatabaseMigrations, without the feature suite's wrapping transaction, to
check physical commit/rollback and notification/event timing. Its MySQL case
holds a user-row lock in a second connection to the same guarded test target,
checks bounded writer timeout/rollback and recovery, and restores session
settings. SQLite deliberately skips the row-lock case and the separate MySQL revision
case crossing PHP_INT_MAX. This does not establish
all successful concurrent interleavings or future administrator revocation races.

The focused commands below identify the passing reruns; another focused rerun
is not needed solely for this evidence update. For any later run, complete the
[TESTING.md](TESTING.md) disposable-target checks. These
commands can recreate all tables in the selected test database; use synthetic
data only, the dedicated MySQL account, uncached configuration and one suite
at a time. Do not use --parallel. From the application root, start with:

~~~powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Auth tests/Feature/ProfileTest.php tests/Feature/Database/EmailLifecycleTransactionTest.php; $LASTEXITCODE
~~~

Review its output before running the MySQL profile:

~~~powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Auth tests/Feature/ProfileTest.php tests/Feature/Database/EmailLifecycleTransactionTest.php; $LASTEXITCODE
~~~

Expected: no failures and exit 0; the two new MySQL-only cases are skipped on
SQLite. Both focused and full profiles have now passed. The full commands below
identify the reported runs and remain available for relevant later changes;
no rerun is needed solely for this documentation update. Run them separately,
reviewing SQLite before MySQL and stopping on an unexpected failure or warning:

~~~powershell
php vendor/bin/pest --configuration=phpunit.xml; $LASTEXITCODE
~~~

~~~powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml; $LASTEXITCODE
~~~

Record exact commands, timestamps, totals/assertions, skips/warnings, exit codes
and the manually identified revision/uncommitted state. $LASTEXITCODE reports
the preceding process result; it is not an extra test or a stop-on-failure guard.
Manually check registration, pending/withdrawn status, profile correction,
verification/resend and logout using synthetic identities and the approved
local mail preview. Fakes do not establish browser behavior or inbox delivery.

No schema rollback is needed. Restoring old handlers after this increment has
been used would reintroduce the identity gaps and would not undo recorded
identity/audit changes. Prefer a reviewed forward fix; do not decrement revisions,
restore old verification/confirmation or delete audit history as recovery.
Eligibility administration, affiliation validation, owner reservation rights,
full concurrency, deployment and institutional policy confirmation remain open.

## C01 eligibility administration

Prepared on 3 November 2026 against the owner-supplied clean baseline
`19cf61ce8d287e23ea596c9d9f76f759eacf19bf`
(`Link C01 AD-06 SDLC documentation checkpoint`). This is a bounded C01
implementation for US-01 AC2/AC3, US-02 AC1, NFR-01/02/05 and Design v0.6
sections 6, 8, 13 and 19. It does not complete those stories. Earlier SDLC
documents, source baselines and test evidence retain their historical status.
The [3 November SDLC checkpoint](../DOCUMENTS.md#c01-eligibility-documentation-checkpoint-on-3-november-2026)
records Development and Verification v1.6, preserving earlier documents and
test evidence.

The owner accepted three prototype refinements: require a short synthetic
evidence/decision reason; reject a new command requesting the existing state;
and require another authorized actor for withdrawal as well as confirmation.
Institutional evidence requirements, accepted domains and periodic rechecks
remain unresolved. No evidence upload or automatic eligibility decision is added.

### Entry point and behavior

An authorized account can open **Requester eligibility** from the dashboard.
`GET /admin/eligibility` lists 20 accounts per cursor page, filtered by pending,
confirmed or withdrawn state. A selected account has a review form at
`GET /admin/eligibility/{user}`; `POST` to that path records the decision.
The screen shows only the identity fields needed for that review.

The actor must be authenticated, email-verified and currently hold the exact
`eligibility.manage` permission through a direct grant or a web-guard role.
The actor's own requester eligibility is separate. An administrator-named role
or global read permission is insufficient. Both self-confirmation and
self-withdrawal are denied. Reads are limited to 60 and decisions to 6 per
minute per account. Existing web-session and CSRF protection remain in place.
No privileged user, permission catalogue or default credential is provisioned;
controlled setup remains a separate manual task before browser acceptance.

| Decision | Accepted current states | Stored result |
|---|---|---|
| Confirm | pending, withdrawn | confirmed, with the acting administrator and UTC confirmation time |
| Withdraw | pending, confirmed | withdrawn, with current confirmation actor/time cleared |
| New-key same-state decision | confirmed for confirm; withdrawn for withdraw | 409; no state, audit or receipt change |

The reason is trimmed and required, with a maximum of 1,000 characters. Only
synthetic evidence belongs in this demonstration. The server controls the actor,
timestamps and revisions. Each effective decision advances identity_revision
exactly once and preserves email_revision and email verification. Confirmation
and verification may finish in either order; a later email change still clears
prior confirmation under AD-06. Stale forms return 409 rather than approving an
identity the administrator has not reviewed. Incoherent stored identity and
revision exhaustion also fail without changing records.

### Current authority, atomicity and retries

[EligibilityController](app/Http/Controllers/EligibilityController.php) and
[EligibilityDecisionRequest](app/Http/Requests/EligibilityDecisionRequest.php)
validate and authorize the HTTP boundary. The command in
[IdentityService](app/Services/IdentityService.php) independently validates its
input, locks actor/target users in ascending ID order, and rechecks current
permission with [EligibilityAccess](app/Services/EligibilityAccess.php).
The latter reads package-owned permission, role and assignment tables directly;
it does not trust loaded relations, the permission cache or a Gate allow result.
Canonical permission names, guard and User morph type are checked exactly even
under MySQL's case-insensitive default collation. Shared locking reads of
authority rows follow the user locks; identity-only commands do not need D08.

Future assignment writers must lock the affected user first. Role definitions
remain fixed during normal operation. Arbitrary package/database mutations
outside this protocol and a future runtime role editor require separate review.
Teams and wildcard permission configurations are not supported by this reader.
The installed Laravel 13.33.0 and Spatie Permission 8.3.0 remain unchanged.
This is custom C01 logic composed with CQ-01 and CQ-03; the existing Breeze
adaptation/source evidence is preserved. No generic command framework is added.

D23 uses operation `eligibility.decide`, the authenticated actor and a canonical
lowercase UUID v4 key. A fixed-order payload hash binds the target, decision,
expected identity revision and normalized reason. Current authorization is
required before replay. Matching replay is checked before stale revision and
adds no effect; changed input with the same key conflicts. A receipt describes
a past decision, not the account's current eligibility. The screen reloads and
labels current details separately. Validation redirects retain the original
revision/key with that target's input; an explicit reload starts a new decision.

Identity, one D21 event (`user.eligibility_confirmed` or
`user.eligibility_withdrawn`) and one D23 receipt commit together. The audit
records the administrator as actor and the affected user as subject, with
allowlisted before/after identity values and the reason. The receipt stores only
target ID, resulting state/revision and audit event key. Credentials, signed
links and arbitrary submitted fields are excluded. Deadlock retries are bounded
and reuse the same command input. Correct a mistaken decision through another
authorized audited action; do not delete earlier audit/receipt history.

No schema, dependency, affiliation, role/scope administration or mail workflow
changes are included. Existing memberships, grants, scope rows and history are
preserved. WD-04 owner access/cancellation remains a required later reservation
integration: these routes and tables do not yet exist, so this checkpoint cannot
claim that workflow passed. No blanket eligibility middleware is introduced.

### Verification status and manual commands

**Passed:** PHP syntax checks for all eight changed PHP files and explicit-file
Pint verification (exit 0). Local review also checked task-file whitespace,
conflict markers and the new section's seven local links. The exact final static
command, run from the application root, was:

```powershell
$laanPhpFiles = @('app/Services/IdentityService.php', 'app/Services/EligibilityAccess.php', 'app/Http/Controllers/EligibilityController.php', 'app/Http/Requests/EligibilityDecisionRequest.php', 'app/Providers/AppServiceProvider.php', 'routes/web.php', 'tests/Feature/Auth/EligibilityAdministrationTest.php', 'tests/Feature/Database/EligibilityAdministrationTransactionTest.php'); foreach ($laanPhpFile in $laanPhpFiles) { php -l $laanPhpFile; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE } }; php vendor/bin/pint --test @laanPhpFiles; $LASTEXITCODE
```

**Passed (owner-run focused tests):**

| Profile | Passed | Skipped | Failed | Assertions | Duration | Exit |
|---|---:|---:|---:|---:|---:|---:|
| SQLite | 78 | 6 | 0 | 622 | 41.06 s | 0 |
| MySQL | 84 | 0 | 0 | 733 | 41.34 s | 0 |

The supplied output lists the same 84 cases in both profiles. SQLite's WARN
heading corresponds to six explicit MySQL-only skips: unsigned revision
boundaries, required user-lock waits, same-key replay from an older snapshot,
a competing decision, a competing email change and current authority after
revocation. All six passed on MySQL. These observations qualify the exercised
behavior; durations are not performance benchmarks. Execution timestamps and
an execution-time tested-revision attestation were not supplied. The clean
commit above identifies the before-change baseline, not a tested implementation
commit. The original supplied output remains preserved as attachment
`78aa6ea5-83a2-4e46-b7ab-6071857afa57`.

The owner also supplied task-scoped Git status and a diff check with no reported
whitespace errors. Its six-file diff statistic covers tracked changes only;
new controller, request, permission reader, views and tests remain untracked
and need content review before staging.

**Passed (owner-run full regression suites):**

| Profile | Passed | Skipped | Failed | Assertions | Duration | Exit |
|---|---:|---:|---:|---:|---:|---:|
| SQLite | 306 | 20 | 0 | 3,064 | 24.40 s | 0 |
| MySQL | 326 | 0 | 0 | 3,292 | 135.05 s | 0 |

The full output preserves the same 326 displayed cases in both profiles. Its
20 SQLite skips comprise the 14 earlier MySQL-only cases and six added for
eligibility administration; all 20 passed on MySQL. The 84 focused cases are
included in these full totals, so the counts must not be added together.
No failing cases or unexpected warning are reported. The original full output
remains preserved as attachment `45cf97b2-a031-4578-80bb-736ad5330f57`.
As with the focused evidence, execution timestamps and an execution-time
tested-revision attestation were not supplied. These runs qualify this bounded
implementation and the exercised regressions, not a complete user story or
institutional policy acceptance.

**Not run/reported for this checkpoint:** browser/CSRF acceptance and workload
measurements. The assistant ran static checks only; Git and all application/
database execution remain owner-run. No source change was needed after the
passing focused and full outputs. The separate
[SDLC checkpoint](../DOCUMENTS.md#c01-eligibility-documentation-checkpoint-on-3-november-2026)
records these owner-run results and their limits.

The focused suites are
[EligibilityAdministrationTest](tests/Feature/Auth/EligibilityAdministrationTest.php)
and [EligibilityAdministrationTransactionTest](tests/Feature/Database/EligibilityAdministrationTransactionTest.php).
They cover access denials/current grants, coherent transitions, input and stale
revision boundaries, authorized replay, AD-06 interaction, retained data, and
atomic audit/receipt rollback. MySQL cases cover unsigned revision boundaries,
held actor/target lock timeouts and successful committed interleavings against
an older transaction snapshot. These are bounded two-session checks, not a
simulation of simultaneous blocked workers or proof of every scheduling order.

Follow [TESTING.md](TESTING.md), confirm disposable synthetic test data and the
selected guarded profile, and run each command manually and sequentially from
`C:\src\component-based-software-engineering\cics-reservation`. The tests may
recreate all tables in the selected test database. Do not run another suite
against it concurrently. Preserve sanitized failures as well as passing results.

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Auth/EligibilityAdministrationTest.php tests/Feature/Database/EligibilityAdministrationTransactionTest.php; $LASTEXITCODE
```

After reviewing that result, run MySQL:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Auth/EligibilityAdministrationTest.php tests/Feature/Database/EligibilityAdministrationTransactionTest.php; $LASTEXITCODE
```

The focused commands above and full regression commands below have passed in
the owner-supplied runs. They are retained for reproducibility; no routine rerun
is needed for recording these results. Run future regression checks sequentially:

```powershell
php vendor/bin/pest --configuration=phpunit.xml; $LASTEXITCODE
```

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml; $LASTEXITCODE
```

The supplied runs have no failures, exit 0, and explicit SQLite skips only for
MySQL-specific behavior. Preserve actual counts, warnings, skips, profile and
tested-revision information with future results. Browser acceptance must separately check
navigation, validation/reload behavior, changed-state conflicts and real CSRF
rejection. Initial privileged account provisioning remains separately authorized.

## D02 affiliation catalog administration

Prepared on 3 November 2026 against owner-supplied clean baseline
`df303423fe6567fdd0d18a655fea7dcb3c8a468f`
(`Link C01 eligibility SDLC documentation checkpoint`). This is the catalog
part of C01/US-26 AC1 under Requirements v1.7 and Design v0.6 sections 6, 8,
13 and 19. D03 membership commands and role/scope administration remain
separate. Full US-26, T26 letter snapshots and reservation consumers are not
completed by this increment. Earlier records and test evidence are preserved;
the [5 November SDLC checkpoint](../DOCUMENTS.md#d02-catalog-documentation-checkpoint-on-5-november-2026)
records Development and Verification v1.7 and the dated requirement/design
addenda, preserving earlier documents and test evidence.

The owner accepted four refinements after the design review: dedicated exact
`affiliation.manage` authority; an additive catalog revision; a limited catalog
lifecycle with immutable kind, retained identity, reasons and changed-state
commands; and retained memberships on deactivation/reactivation, with an
independent administrator required when activation would restore the actor's
own confirmed membership. These are new accepted prototype choices, not rules
silently inherited from D04 or eligibility administration. Institutional labels,
signatories, evidence, domains and periodic rechecks remain unresolved.

### Catalog and migration boundary

[The additive revision migration](database/migrations/2026_11_03_000000_add_revision_to_affiliations_table.php)
adds only `affiliations.revision`, with default zero for new and existing rows.
MySQL uses unsigned BIGINT; SQLite uses INTEGER with a named nonnegative integer
storage check. Existing D02 columns, indexes and D03 references are retained.
The original D02 migration is unchanged. The new migration passed the supplied
disposable-profile migration tests; no application to a development or
retained-data database is claimed.

The catalog supports `organization` and `department`. Names and adviser/head
text are trimmed, required and limited to 160 characters; the lowercase trimmed
normalized name is derived by the service and checked for length independently.
Internal whitespace is not collapsed. Existing `(kind, normalized_name)`
uniqueness applies to active and inactive entries. MySQL's inherited
`utf8mb4_unicode_ci` comparison and SQLite's differing binary comparison remain;
this increment does not change collation or normalize historical rows silently.
Renaming releases the old current key; there is no historical-name alias table.

| Action | Result |
|---|---|
| Create | Inactive affiliation, server-assigned ID and revision 0; kind fixed thereafter |
| Edit details | Change name and/or adviser/head, retaining kind, ID and activation state; revision advances once |
| Activate or deactivate | Change only activation state plus revision; preserve memberships and identity state |
| New-key unchanged command | 409, without state, audit or receipt changes |
| Matching authorized retry | Return the historical saved result without another effect |

No delete, merge, membership-confirmation or grant endpoint is exposed. An
inactive affiliation remains reserved under its current name. Reactivation uses
the same ID and retains earlier confirmations; an owned, confirmed, unwithdrawn
membership can satisfy the active-parent condition again, subject to future
submission checks. The actor cannot activate or replay activation while holding
such a membership. An unconfirmed or withdrawn membership does not trigger that
restriction. Another authorized administrator may act. Deactivation and detail
editing do not withdraw memberships or alter requester eligibility.

### Entry points and transaction behavior

The dashboard links authorized actors to **Affiliation catalog**. The
[controller](app/Http/Controllers/AffiliationController.php) exposes
`GET /admin/affiliations`, `GET /admin/affiliations/create`, `POST /admin/affiliations`,
and `GET`/`POST /admin/affiliations/{affiliation}`. Lists use 20-row cursor pages
and active/inactive filters. Authentication, verified email, CSRF and per-actor
limits apply: 60 reads and 6 writes per minute, including retries. Privileged
account and permission provisioning remain separate manual work; no default
account, credential or grant is created.

[AffiliationAccess](app/Services/AffiliationAccess.php) requires exact current
`affiliation.manage` authority through a direct grant or web role. The actor's
requester eligibility is independent. An admin-named role, eligibility.manage
or college-wide read permission is insufficient. The small
[CurrentAdministrativeAccess](app/Services/CurrentAdministrativeAccess.php)
reader extracts the previously implemented current-grant checks; EligibilityAccess
retains its original public contract and dedicated ability. Callers choose fixed
server-side abilities, never a permission name from request input. Exact name,
guard and morph-type checks, cache bypass and fail-closed teams/wildcard behavior
are preserved. Runtime role definitions remain fixed; future assignment writers
must lock the affected user first.

[AffiliationCatalogRequest](app/Http/Requests/AffiliationCatalogRequest.php)
and [AffiliationService](app/Services/AffiliationService.php) validate separately.
Client-supplied IDs, normalized names, active flags and revisions cannot replace
server-controlled fields. Change commands accept a canonical exact expected
revision and lowercase UUID v4 key. The service independently trims text and
requires a reason of at most 1,000 characters. Synthetic-only content is a usage
rule, not an automated classifier of institutional evidence.

Changes lock the actor, affiliation and, for activation, the actor's applicable
membership in that order. Current permission reads follow the business-record
locks. There is no D08 lock or member-wide identity update. Current authority
and activation independence precede receipt replay; matching replay precedes
stale-revision rejection. D23 operation `affiliation.catalog` scopes the key to
the actor, with a fixed-order payload hash binding action, target, reviewed
revision, permitted text and reason. A key reused for different input conflicts.
A receipt describes the past command, not the catalog's current state.

The catalog row, exact revision, one D21 event and one D23 receipt commit
atomically with bounded transaction retries. Audit events are
`affiliation.created`, `affiliation.updated`, `affiliation.activated` and
`affiliation.deactivated`, with the administrator as actor and affiliation as
subject. Snapshots contain only catalog fields; receipts contain ID, state,
revision and event key. Credentials, arbitrary submitted fields and member
identity details are excluded. Duplicate catalog names receive a specific
validation error; unrelated storage errors propagate and roll back.

Validation redirects retain the original key/revision with input scoped to the
creation form or target affiliation, including errors raised by the service.
A stale form requires explicit reload. Separate detail and activation forms
avoid sending fields forbidden for the selected action. Blade escapes catalog
text. The view explains reactivation consequences and distinguishes historical
replay from current details; server enforcement remains authoritative.

### Verification and engineering limits

**Passed (owner-run focused verification, supplied 3 November 2026):** both
commands below exercised the three new catalog suites and the existing
eligibility feature/transaction and User-Spatie suites.

| Profile | Result | Assertions | Duration | Exit |
|---|---|---|---|---|
| SQLite (`phpunit.xml`) | 198 passed, 16 skipped | 1,480 | 45.82s | 0 |
| MySQL (`phpunit.mysql.xml`) | 214 passed, no skips | 1,792 | 68.34s | 0 |

Neither run reports a failure. SQLite's three WARN suite headings correspond
to intentional MySQL-only skips: one affiliation revision-range case, nine
catalog transaction cases and six existing eligibility transaction cases.
The MySQL run passed all of those cases. These results qualify the exercised
behavior, including the shared permission reader's adjacent regressions; they
do not replace full regression or browser acceptance.

Source: owner-supplied pasted attachment
`3fd323f6-dbb5-43c2-85fe-844c96188e0e/Pasted text.txt`, retained unchanged.
SHA-256: `8c9c75c6b6910411b8eccade87f87bed32b60f1b55e8d5f490321a1f393eb864`.
The transcript names both profiles and the six test paths and reports both exit
codes; it does not identify a committed implementation revision. The clean
pre-change baseline above remains the baseline, not a claim that it contains
the tested implementation. No source/test change was needed after these runs.

**Passed (owner-run full-regression results, supplied 3 November 2026):**

| Profile | Result | Assertions | Duration | Exit |
|---|---|---|---|---|
| SQLite (owner-reported summary) | 416 passed, 30 skipped | 3,865 | 25.70s | 0 |
| MySQL (`phpunit.mysql.xml`) | 446 passed, no skips | 4,294 | 167.42s | 0 |

Source: owner-supplied pasted attachment
`c7a40fad-a95b-4818-801a-1b560045cb1c/Pasted text.txt`, retained unchanged.
SHA-256: `3f17ecfa161f24cf77c1ef9a801c4ce5bea60daf8aa67ad32eca75786e83783b`.
The SQLite portion contains only its result summary, duration and exit code;
its profile attribution follows the requested sequential full-suite run, and
its command and individual pass/skip lines are not present. The supplied MySQL
portion includes the full command, all 446 passing cases and exit code. Neither
summary reports a failure; no warning or skipped case appears in the MySQL run.
The full SQLite individual skip reasons cannot be audited from this attachment.
Both summaries account for 446 cases. The earlier focused transcript independently
records all 16 skips within the selected six-file scope.

These owner-supplied results do not identify an execution-time source revision;
test durations are observations, not performance benchmarks. No source/test
change was needed after either focused or full results. The assistant did not
execute these suites or independently inspect the live database.

**Not run/reported for this increment:** browser/CSRF acceptance, migration
application outside disposable tests and workload measurements. Earlier passing
eligibility and AD-06 evidence retains its historical status.

**Passed (assistant-run static checks):** PHP syntax for all 12 affected PHP
files and explicit-file Pint validation, exit 0. The exact final command was:

```powershell
$laanD02PhpFiles = @('app/Services/CurrentAdministrativeAccess.php', 'app/Services/EligibilityAccess.php', 'app/Services/AffiliationAccess.php', 'app/Services/AffiliationService.php', 'app/Http/Controllers/AffiliationController.php', 'app/Http/Requests/AffiliationCatalogRequest.php', 'app/Providers/AppServiceProvider.php', 'routes/web.php', 'database/migrations/2026_11_03_000000_add_revision_to_affiliations_table.php', 'tests/Feature/Affiliations/AffiliationCatalogAdministrationTest.php', 'tests/Feature/Database/AffiliationRevisionMigrationTest.php', 'tests/Feature/Database/AffiliationCatalogTransactionTest.php'); foreach ($laanD02PhpFile in $laanD02PhpFiles) { php -l $laanD02PhpFile; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE } }; php vendor/bin/pint --test @laanD02PhpFiles; exit $LASTEXITCODE
```

Read-only source inspection found no conflict markers or missing new-section
links. Hash comparison against the preceding checkpoint preserved all 153
protected earlier files and all three source evidence files. Among its 122
application files, only the five planned existing integration/documentation
files changed; README is recorded separately. This is file-preservation evidence,
not a substitute for the owner's Git diff or runtime checks.

The focused files are
[AffiliationRevisionMigrationTest](tests/Feature/Database/AffiliationRevisionMigrationTest.php),
[AffiliationCatalogAdministrationTest](tests/Feature/Affiliations/AffiliationCatalogAdministrationTest.php)
and [AffiliationCatalogTransactionTest](tests/Feature/Database/AffiliationCatalogTransactionTest.php).
The supplied runs exercise additive preservation, validation and authority,
independent activation, exact/stale revisions, replay and payload conflicts,
retained memberships, atomic failures, and bounded MySQL contention. Adjacent
eligibility and User-Spatie tests passed in the same commands because the
current-permission reader is now shared. Physical tests use DatabaseMigrations outside the feature
transaction wrapper. Two-session scenarios are bounded evidence, not every
schedule or a throughput benchmark.

This is custom C01 logic composed with CQ-01 Laravel 13.33.0 and CQ-03 Spatie
Permission 8.3.0, classified as Component Reuse. Their locked and installed
versions are unchanged. No new package or vendor edit is added; earlier Breeze
white-box evidence remains historical. Short transactions, existing unique/indexed lookups and cursor pages
fit the classroom scope. Add indexes or more infrastructure only after measured
workload or a new consumer demonstrates the need.

Before any later database execution, confirm the disposable guarded target in
[TESTING.md](TESTING.md). The test traits can recreate every table; run commands
manually and sequentially from the application root. These owner-run passing
focused commands are retained for reproducibility; no routine repeat is needed
without a source change or new concern:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Affiliations/AffiliationCatalogAdministrationTest.php tests/Feature/Database/AffiliationRevisionMigrationTest.php tests/Feature/Database/AffiliationCatalogTransactionTest.php tests/Feature/Auth/EligibilityAdministrationTest.php tests/Feature/Database/EligibilityAdministrationTransactionTest.php tests/Feature/Auth/UserPermissionIntegrationTest.php; $LASTEXITCODE
```

The same focused scope passed on MySQL:

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Affiliations/AffiliationCatalogAdministrationTest.php tests/Feature/Database/AffiliationRevisionMigrationTest.php tests/Feature/Database/AffiliationCatalogTransactionTest.php tests/Feature/Auth/EligibilityAdministrationTest.php tests/Feature/Database/EligibilityAdministrationTransactionTest.php tests/Feature/Auth/UserPermissionIntegrationTest.php; $LASTEXITCODE
```

The full-regression commands requested after focused verification are retained
below. The supplied results above cover that follow-up; no routine rerun is
needed for this documentation update. Future runs remain manual and sequential:

```powershell
php vendor/bin/pest --configuration=phpunit.xml; $LASTEXITCODE
```

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml; $LASTEXITCODE
```

The supplied full summaries report no failures and exit 0. Preserve complete
commands, counts and diagnostics, including any failure, with future evidence;
stop and diagnose before the next dependent step if a run fails. Browser
acceptance must separately check navigation, error recovery, reactivation
warnings and actual CSRF rejection.

The migration's down method removes only revision, retaining catalog and
membership rows, but loses revision lineage. Reapply starts counters at zero;
it is not safe recovery for retained command receipts or stale forms. Prefer a
reviewed forward fix for retained data, preserve audit/receipt history, and
coordinate application/schema compatibility. No rollback or destructive
application-database command is proposed here. D03 membership administration,
role/scope work, reservation consumers, UAT and deployment remain separate.

## P2 test mail isolation

Prepared on 5 November 2026 after reviewing branch commit
`885bfe8ff48da90362dc981433aff4e074b504ca`. The review found that an inherited
mailer could survive the test profiles and reach verification delivery from
the profile-update test.

Both profiles now force the array mailer in environment and PHP server values.
The pre-provider test guard rejects a non-array default or transport. Synthetic
unit regressions exercise both actual profiles in isolated PHP processes,
including Laravel's server-variable precedence, without loading private
environment files, booting the application or opening a database/mail transport. Profile tests fake
notifications and check one send for an email change and none for unchanged
email or a rejected stale update.

Only test profiles, test support, focused tests and documentation change.
Application mail behavior, migrations and dependencies are unchanged.
Earlier results and SDLC evidence remain historical; they do not verify this fix.
**Passed (assistant, 5 November):** PHP syntax for the three changed PHP files,
explicit-file Pint (exit 0), both XML profiles against the installed PHPUnit
schema, and the synthetic guard suite: **68 passed, 112 assertions, exit 0**.
The first restricted-runner attempt stopped before tests because PHP could not
read the bootstrap file; the same unit command passed with normal file access.
No application bootstrap, database access or mail transport was used.

The executed PHP checks were:

```powershell
$laanP2PhpFiles = @('tests/Support/TestEnvironment.php', 'tests/Unit/TestEnvironmentTest.php', 'tests/Feature/ProfileTest.php'); foreach ($laanP2PhpFile in $laanP2PhpFiles) { php -l $laanP2PhpFile; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE } }
```

```powershell
php vendor/bin/pint --test tests/Support/TestEnvironment.php tests/Unit/TestEnvironmentTest.php tests/Feature/ProfileTest.php
```

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Unit/TestEnvironmentTest.php --do-not-record-test-run-history
```

**Passed (owner-run focused results, supplied 5 November 2026):**

| Profile | Result | Assertions | Duration | Exit |
|---|---|---|---|---|
| SQLite (`phpunit.xml`) | 76 passed, 2 skipped | 619 | 48.08s | 0 |
| MySQL (`phpunit.mysql.xml`) | 78 passed, no skips | 643 | 16.53s | 0 |

Both commands cover the same five files. SQLite's two WARN groups reflect the
expected skips for revisions above its signed INTEGER range and MySQL row-lock
waiting/timeouts. Both cases pass on MySQL. No failed test or unexpected
diagnostic appears in either supplied run.

Source: owner-supplied pasted attachment
`a94cab8a-9834-4f30-b895-1b641677a574/Pasted text.txt`, retained unchanged.
SHA-256: `67158f0ef5d5c8ecc6e0a17acf3c6cae7e05541c4f3817c6aee8b48f8ffd8f81`.
The transcript includes both complete commands, individual results, durations
and exit codes. It does not identify an execution-time source revision; the
reviewed commit above remains the pre-fix baseline. No source/test change was
needed after these results. The assistant did not execute these application/
database suites or independently inspect the live database.

The owner-run focused commands are retained for reproducibility. They include
profile notification expectations and adjacent AD-06 delivery/transaction
regressions; no focused rerun is needed for this documentation update:

```powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/ProfileTest.php tests/Feature/Auth/EmailLifecycleTest.php tests/Feature/Auth/EmailVerificationTest.php tests/Feature/Auth/RegistrationTest.php tests/Feature/Database/EmailLifecycleTransactionTest.php; $LASTEXITCODE
```

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/ProfileTest.php tests/Feature/Auth/EmailLifecycleTest.php tests/Feature/Auth/EmailVerificationTest.php tests/Feature/Auth/RegistrationTest.php tests/Feature/Database/EmailLifecycleTransactionTest.php; $LASTEXITCODE
```

**Passed (owner-run full-regression results, supplied 5 November 2026):**

| Profile | Result | Assertions | Duration | Exit |
|---|---|---|---|---|
| SQLite (opening transcript omitted) | 432 passed, 30 skipped | 3,897 | 20.47s | 0 |
| MySQL (`phpunit.mysql.xml`) | 462 passed, no skips | 4,326 | 175.31s | 0 |

Source: owner-supplied pasted attachment
`5cd74ea2-1198-4397-bd5e-3f1d5eb38934/Pasted text.txt`, retained unchanged.
SHA-256: `3cdd738f5c917bfad03e3123e72f4aea2e69aa61dfbc2c4e6d23c338896b9434`.
The SQLite portion starts partway through the unit suite: its command and first
35 passing case lines are absent. Its attribution follows the requested
sequential full-suite run; 397 passing lines, all 30 skipped cases, the summary,
duration and exit code remain visible. The MySQL portion includes its complete
command and all 462 passing cases. Neither run identifies an execution-time
source revision. Durations are observations, not performance benchmarks.

All 30 SQLite skips match passing suite/test entries in MySQL. The 13 SQLite
WARN groups reflect those skips; some displayed reasons are shortened by the
terminal. No unexpected diagnostic appears in the supplied output, and MySQL
has no warning or skip. Both summaries account for 462 cases. Earlier D02
results remain historical evidence; these results cover the mail-isolation fix
and the exercised regressions. No source/test change was needed afterward.

The shared profiles and pre-provider guard affect all application tests, which
justified these full runs after focused success. The requested full-suite
commands below are retained for reproducibility; no routine rerun is needed
for this documentation update. Future database execution remains manual and
sequential against the disposable targets described in [TESTING.md](TESTING.md);
the test traits can recreate tables.

```powershell
php vendor/bin/pest --configuration=phpunit.xml; $LASTEXITCODE
```

```powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml; $LASTEXITCODE
```

**Review and publication confirmed:** the reviewed and staged seven-file diff
exports are byte-identical. The owner committed and pushed the fix as
`0d01fae046941f4fbf1d687ac7ffec98c49892c5`. Owner output on 7 November confirms
PR #1 merged at `81fcb5c7475c71906715fc60455800a0f6261739`, the fix is an ancestor,
and local `main` is clean and synchronized with `origin/main` (`0 0`).

**Not run/reported for this fix:** browser/CSRF acceptance and real inbox
delivery. The assistant did not execute the application/database suites or
inspect the live database. The captured GitHub `Checks: 0` is not CI success,
and the merge does not attest reviewer approval. Git and database execution
remain owner-run. Earlier evidence and its limits remain unchanged.

## PR 1 merge and P2 documentation checkpoint

The [7 November SDLC checkpoint](../DOCUMENTS.md#pr-1-merge-and-p2-documentation-checkpoint-on-7-november-2026)
records Development and Verification v1.8, the merged source baseline and the
P2 fix. It preserves both prior v1.7 reports, the previous index/integration
notes and application README/CONTRIBUTING, along with all earlier test evidence.
The [new evidence manifest](<../5 Testing & QA/evidence/pr1-p2-20261107/evidence-manifest.json>)
links original focused/full and local synchronization attachments, identical
reviewed/staged diffs, screenshots and separately labeled chat/check records.

The baseline for this documentation update is the owner-supplied clean `main`
at `81fcb5c7475c71906715fc60455800a0f6261739`. Confirmation on 7 November does
not establish a merge execution timestamp or the revision at test execution.
No application, database or Git commands ran for this documentation update.
The SDLC files remain outside the application repository. D03 membership
administration is the next design review; role/scope work remains separate.

## D03 membership administration

**Implemented with owner-supplied passing focused and full SQLite/MySQL results
received on 14 November 2026, subject to the evidence limits below.**
This increment adds independent membership administration and three
Blade screens against US-26, Requirements v1.7 section 6b, and Design v0.6
sections 8, 13 and 19, including the D02 locking contract in section 25.
It does not complete US-26, T26 letter snapshots, reservation-time membership
checks, WD-04 owner rights, role/scope administration or deployment acceptance.
No migration, dependency, permission provisioning or privileged account is added.
The existing D03 storage and D02 catalog revision are reused.

The owner accepted four refinements in the design review:

- Use the exact `membership.manage` web permission, independently of
  `affiliation.manage` and `eligibility.manage`. All self membership mutations
  are denied. Another authorized administrator may create and confirm a target's
  membership; a separate creator-versus-confirmer rule is not introduced.
- Create pending memberships, confirm pending memberships, and withdraw open
  pending or confirmed memberships. Creation/confirmation require an active
  catalog entry; withdrawal remains possible after catalog deactivation.
  Withdrawal preserves confirmation provenance. Rejoining creates a new pending
  row with a new ID; withdrawn rows are never reopened or deleted.
- Bind every command to the reviewed account and catalog revisions, and changes
  to the exact membership ID. Advance the target's identity revision with each
  actual mutation, and commit membership, D21 audit and D23 receipt together.
  Matching retries require current authority and independence, then return
  historical success without repeating the mutation.
- Supply a pending/confirmed/withdrawn list, a bounded account/catalog selector,
  and a detail/decision/history screen. Preserve failed validation input for its
  exact review context, with an explicit fresh-review action. Require a short
  synthetic decision reason; no evidence uploads or real personal records.

The baseline is the owner-supplied clean `main` at
`cb47c9f17583d86b7dc4cf11ea8d0ffd2e55e517`, followed by owner-created task branch
`feature/d03-membership-administration`. Earlier SDLC reports, requirements,
designs and test transcripts are preserved. The
[14 November SDLC checkpoint](../DOCUMENTS.md#d03-membership-documentation-checkpoint-on-14-november-2026)
records Development and Verification v1.9 and dated Requirements v1.7/Design v0.6
addenda, preserving the earlier documents and test evidence.

### Execution flow and review boundaries

The [membership routes](routes/web.php) require authenticated, verified actors
and limit reads to 60/minute and writes to 6/minute per actor.
[MembershipController](app/Http/Controllers/MembershipController.php) authorizes
before reading accounts or membership details. The
[request](app/Http/Requests/MembershipDecisionRequest.php) validates the command;
[MembershipService](app/Services/MembershipService.php) repeats validation and
authorization for direct callers. The dashboard link is convenience only.

[MembershipAccess](app/Services/MembershipAccess.php) composes the existing
[current permission reader](app/Services/CurrentAdministrativeAccess.php).
Fresh reads check exact permission, guard and model identity through a direct
grant or a web role. Loaded relations, cached grants, an admin-named role and
blanket Gate callbacks do not bypass this boundary. Teams/wildcard modes fail
closed. The actor must remain email-verified, but requester eligibility is
independent. Targets may be unverified or have any coherent eligibility state;
membership commands preserve email verification/revision, eligibility and its
provenance, permissions, roles, scopes and catalog data.

The service locks actor and target users in ascending decimal-ID order, then
the affiliation and membership. A preliminary unlocked membership lookup only
discovers immutable parent IDs; the locked row must still match the reviewed
pair. Current authorization follows business-record lock waits. Future grant
writers must lock affected users, and membership writers must use this same
user/affiliation protocol. Runtime role-definition administration stays separate.
This also preserves D02's independent catalog-activation check for an actor's
own confirmed membership.

Commands carry `expected_identity_revision`, `expected_affiliation_revision`
and a canonical UUID-v4 idempotency key. Revisions and IDs remain decimal
strings. A fresh key with stale revisions, unchanged state, an inactive parent
for create/confirm, or an existing open pair conflicts with HTTP 409. Malformed
input is a validation failure; missing authorized targets return 404; denied
authority/self decisions return 403. Controlled membership fields cannot be
submitted directly. The database's generated open marker and unique pair
constraint remain a final duplicate guard.

For a matching receipt, authorization/independence precede replay and replay
precedes current revision/state checks. A different payload using the same key
conflicts. The receipt records historical success; the redirect reloads current
state. Actual writes increment the target identity revision exactly once and
record `membership.created`, `membership.confirmed` or `membership.withdrawn`
under D21 subject `user_affiliation` and D23 operation `membership.lifecycle`.
An audit or receipt failure rolls back all writes. Unexpected storage exceptions
propagate; only the known open-pair uniqueness conflict is translated.

The [screens](resources/views/memberships) escape displayed values and use CSRF
forms, explicit decisions and paginated history. Selectors/list/history use
20-row cursor pages. There is no unbounded account dropdown. Failed validation
retains reviewed IDs, revisions, reason and command key only for the matching
context; stale reviews disable the decision until an explicit fresh review.
The detail screen shows confirmation provenance and withdrawal time, without
inventing creation timestamps or a withdrawn-by column absent from D03.

**Efficiency and remaining risks:** indexed ID/pair reads and small paginated
responses bound ordinary work and memory. State filters can still scan existing
membership rows; measure representative data before adding filter indexes or
search infrastructure. Transactions are short with at most three attempts;
same-user or same-affiliation changes serialize. Identity revisions deliberately
conflict with concurrent profile, eligibility or membership changes. Throughput
has not been measured. Rollback of application code leaves retained D03/D21/D23
history intact; do not use a destructive migration rollback to undo a decision.

**Component reuse:** this composes installed Laravel 13.33.0 validation,
transactions, routing, throttling and Blade with the existing Spatie Permission
8.3.0 tables/current reader and the D03/D21/D23 foundations (MIT framework/package
licenses). The domain service is application code. No vendor source, lockfile or
package API is changed. Record this increment as Component Reuse in its commit.

### Verification status and manual commands

**Passed:** PHP syntax checks and explicit-file Pint checks for all nine changed
PHP files (controller, request, service, access adapter, current reader, provider,
routes and both new test files). The controller's initial Pint check reported
import/operator formatting; formatting that file and repeating the check passed.
The ten local links in this section resolve. Static peer review found and fixed
failed-review expiry on ordinary refresh and Eloquent unsigned-ID hydration;
regression assertions cover both. These checks do not establish runtime behavior.

The executed static-check command, from the application root, was:

```powershell
$laanPhpFiles = @('app/Http/Controllers/MembershipController.php','app/Http/Requests/MembershipDecisionRequest.php','app/Services/MembershipService.php','app/Services/MembershipAccess.php','app/Services/CurrentAdministrativeAccess.php','app/Providers/AppServiceProvider.php','routes/web.php','tests/Feature/Affiliations/MembershipAdministrationTest.php','tests/Feature/Database/MembershipAdministrationTransactionTest.php'); foreach ($laanPhpFile in $laanPhpFiles) { php -l $laanPhpFile; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE } }; php vendor/bin/pint --test @laanPhpFiles
```

**Passed (owner-run results supplied on 14 November 2026):**

| Scope | Profile | Passed | Skipped | Assertions | Duration | Exit |
|---|---|---:|---:|---:|---:|---:|
| Focused membership and adjacent regressions | SQLite | 283 | 18 | 2,216 | 58.92s | 0 |
| Focused membership and adjacent regressions | MySQL | 301 | 0 | 2,906 | 99.42s | 0 |
| Full regression, opening omitted | SQLite | 524 | 39 | 4,780 | 31.49s | 0 |
| Full regression | MySQL | 563 | 0 | 5,667 | 209.71s | 0 |

Focused evidence: owner-supplied attachment
`1b3ebe11-4196-4d2c-8b2f-31a3d5a44a26/Pasted text.txt`, retained unchanged.
SHA-256: `74413ecab689c92b9a0a41f74a852224bb003b5af2bfc904f142b65b8e0b1079`.
Both complete commands, all individual cases, summaries and exit codes are
present. The selection contains 101 new D03 cases (84 HTTP and 17 transaction)
and 200 adjacent catalog, eligibility and permission cases. All 18 SQLite skips
match passing MySQL cases: nine D03 and nine existing D02 transaction cases.
The two SQLite WARN groups reflect those expected skips.

Full evidence: owner-supplied attachment
`703d5541-9026-41e2-a40c-5ede798e0b37/Pasted text.txt`, retained unchanged.
SHA-256: `e0757423defa1123ec8028425fa593ecc72358a5e7970ad5d950ae783b0d5826`.
The SQLite portion starts partway through MembershipAdministrationTest: its
command, opening and 236 reported passing case lines are absent. Attribution
to the requested SQLite full run follows the sequential test request; 288
passing lines, all 39 skipped cases, summary, duration and exit code are visible.
The MySQL portion includes its complete command and all 563 passing cases.
All 39 SQLite skips match passing MySQL cases. The 14 SQLite WARN groups reflect
those skips; terminal output shortens some skip reasons. MySQL reports no skip
or warning. No failure or unexpected diagnostic appears in the supplied output.

The transcripts do not identify an execution-time commit or timestamp. These
are owner-run checkpoint results, not an attestation of an identified final
commit. Focused and full totals overlap; durations are observations, not workload
benchmarks. No source/test fix was needed after these outputs. This follow-up
updates README/CONTRIBUTING only; the assistant did not execute application/
database tests or Git. Earlier documents and test evidence remain unchanged.

**Not run/reported:** browser/real-CSRF acceptance, workload measurements and
deployment checks. The separate
[SDLC checkpoint](../DOCUMENTS.md#d03-membership-documentation-checkpoint-on-14-november-2026)
records these owner-run results and their limits; no application/database tests
were rerun for the documentation update.
The new [HTTP suite](tests/Feature/Affiliations/MembershipAdministrationTest.php)
exercises lifecycle/history, independent authority, stale forms, validation,
replay, protected fields, screens and throttling. The
[transaction suite](tests/Feature/Database/MembershipAdministrationTransactionTest.php)
exercises physical commit/rollback, audit/receipt faults, exact integer handling,
lock waits, older transaction snapshots and D02 activation interleaving. Bounded
interleavings do not prove every possible race or performance characteristics.

The focused commands below are retained for reproducibility; no rerun is needed
solely for this documentation update. Future runs remain **one at a time**, in
PowerShell, after confirming the guarded disposable targets in
[TESTING.md](TESTING.md). MySQL tests use
`cics_reservation_testing` with the dedicated `cics_laan_test` account. Test
traits can recreate all tables there. Do not use a live application database or
run another suite concurrently. Keep the complete command, result and immediate
exit code; `$LASTEXITCODE` reports the preceding test process's status.

```powershell
Set-Location 'C:\src\component-based-software-engineering\cics-reservation'; php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Affiliations/MembershipAdministrationTest.php tests/Feature/Database/MembershipAdministrationTransactionTest.php tests/Feature/Affiliations/AffiliationCatalogAdministrationTest.php tests/Feature/Database/AffiliationCatalogTransactionTest.php tests/Feature/Auth/EligibilityAdministrationTest.php tests/Feature/Auth/UserPermissionIntegrationTest.php; $LASTEXITCODE
```

```powershell
Set-Location 'C:\src\component-based-software-engineering\cics-reservation'; php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Affiliations/MembershipAdministrationTest.php tests/Feature/Database/MembershipAdministrationTransactionTest.php tests/Feature/Affiliations/AffiliationCatalogAdministrationTest.php tests/Feature/Database/AffiliationCatalogTransactionTest.php tests/Feature/Auth/EligibilityAdministrationTest.php tests/Feature/Auth/UserPermissionIntegrationTest.php; $LASTEXITCODE
```

After focused success, the shared permission reader, routes, dashboard and
identity-revision changes justified the full runs. The requested full commands
are retained below. The SQLite command is reproduction guidance, not a recovered
command from the incomplete transcript.

```powershell
Set-Location 'C:\src\component-based-software-engineering\cics-reservation'; php vendor/bin/pest --configuration=phpunit.xml; $LASTEXITCODE
```

```powershell
Set-Location 'C:\src\component-based-software-engineering\cics-reservation'; php vendor/bin/pest --configuration=phpunit.mysql.xml; $LASTEXITCODE
```

Expected: exit 0, with explicit MySQL-only skips on SQLite. If a future run fails
or is interrupted, preserve its output and confirm the disposable target before
rerunning; do not bypass guards or reset an uncertain database. Browser acceptance
still needs the authorized synthetic administrator setup and checks for keyboard/
mobile use, validation redisplay, stale conflict recovery, confirmation/withdrawal/
rejoin and CSRF rejection.

## Room booking Increment A — 17 November 2026

The owner accepted the room-first delivery plan on 17 November, with the
6 December 2026 deadline. The owner supplied clean baseline
adb487f12f864ba12f9677eb274ad95109481f18 and created
feature/room-booking-increment-a. This implementation adds the first room
request path. Owner-run full SQLite/MySQL regressions pass after the test-helper
correction recorded below. The owner confirmed implementation commit
`b6de7cc76c06e349e8994ccc89e7fe01cdb469c9` and clean status on 17 November.
The [17 November SDLC checkpoint](../DOCUMENTS.md#room-booking-increment-a-documentation-checkpoint-on-17-november-2026)
records Development and Verification v1.10 and dated Requirements v1.7/Design
v0.6 addenda. Browser acceptance remains pending; publication and merge are
unconfirmed. Earlier checkpoints and their test evidence retain their historical status.

### Observable behavior and scope

The room catalog supports create, rename, retire and reactivate through current
exact web resource.manage authority, reviewed versions, D21 audit and D23 replay.
Resource kind/identity remain stable. The existing D04 version is reused;
equipment inventory editing and role/scope administration stay separate.

A verified requester can inspect a privacy-safe weekly availability list and
preview one room occurrence. Submission rechecks current email verification,
independent eligibility, confirmed requester-owned membership, active affiliation,
room retirement, configuration revisions, accepted timing and capacity. It saves
Pending state, half-hour room claims, immutable letter snapshots, audit, receipt
and logical status notification together. A previous preview never authorizes a
stale submission. The shared three-live-Pending-group quota includes other
resource kinds; it is not a separate allowance for each workflow.

Owner list/detail/history, provisional letter and eligible cancellation remain
accessible after email/eligibility/membership changes. Printing does not approve.
Cancellation and expiry release only the relevant pending/approved commitments
under their rules, preserving history. Logical expiry is checked during reads
and relevant submission cleanup so a stopped scheduler cannot prolong a hold.

The next room increment still needs independent assigned approval/rejection,
room observations, reminders and lookup/QR integration. Recurrence is staged
after single-occurrence submission, not removed from approved scope. Full
calendar/spreadsheet component qualification, policy/import administration,
equipment borrowing/custody and broader acceptance remain pending.

### Persistence and execution flow

Two additive migrations introduce D06–D14 and D22. They preserve the applied
D01–D05/D21/D23 migrations. MySQL 8 and SQLite have explicit constraints for
intervals, states, JSON, source references and half-hour room claims.
The active-import composite reference binds an import to its own term.
D10 additionally stores reviewed_room_ids: a reviewed empty timetable covers
only those explicit room IDs, never omitted or subsequently created rooms.
This makes the accepted fail-closed synthetic-baseline choice concrete.

Requests enter RoomReservationController, then RoomReservationService and
RoomBookingPolicy. Booking locks configuration and term before user, affiliation,
membership and resource locks. Current locking reads check conflicts/quota,
including when a caller already has a MySQL repeatable-read snapshot.
Sorted resource/group processing and unique room/slot claims complement those
checks. User serialization protects the cross-workflow quota. Three bounded
transaction attempts re-evaluate state; retries do not grant new authority.

The current immutable policy is WD-2026-10-06+AD-01-05. Filing is at 17:00 Manila
on the third preceding working date; rooms use Monday–Saturday 07:00–19:00,
at most eight hours on one date, aligned to :00/:30 without rounding.
Intervals are start-inclusive/end-exclusive. Configuration/calendar revisions,
identity/affiliation revisions, resource version and active policy/import IDs
bind submission to its reviewed context. Unexpected command fields are rejected.

RoomReservationOutbox sends only after an outer commit. Its manual processor
uses bounded delivery batches, current verified recipient/context checks,
five-minute leases and at most five attempts. Mail failures preserve saved
business state and leave sanitized delivery records. Logical deduplication does
not guarantee exactly-once physical email after a process crash.
Transport acceptance and log mail do not establish inbox delivery.
Pending reminder timestamps are saved but reminder sending is not implemented here.

### Verification results and remaining checks

Focused tests cover schema constraints/rollback, request boundaries,
permissions and ownership, current revisions, privacy/snapshots, cancellation,
delayed expiry, physical MySQL locks and stale snapshots, fault-injected atomic
writes, outbox delivery/recovery, room catalog behavior and local setup guards.

Owner-supplied results recorded on 17 November 2026:

| Run | Passed | Skipped | Failed | Assertions | Duration | Exit |
|---|---:|---:|---:|---:|---:|---:|
| Focused SQLite | 93 | 6 | 0 | 557 | 27.70s | 0 |
| Initial focused MySQL | 96 | 0 | 3 | 569 | 90.88s | 1 |
| MySQL migration-test rerun | 10 | 0 | 0 | 128 | 22.97s | 0 |
| Full SQLite, partial transcript | 617 | 45 | 0 | 5,337 | 32.65s | 0 |
| Full MySQL | 662 | 0 | 0 | 6,271 | 310.28s | 0 |

The focused selection contains 99 expanded cases. Its six SQLite skips cover
one native unsigned-revision case and five physical MySQL transaction cases;
all six pass in the initial focused and full MySQL runs. Focused, rerun and
full totals overlap.

The initial MySQL failures were in
[RoomReservationMigrationTest](tests/Feature/Database/RoomReservationMigrationTest.php).
MySQL rejected the cross-term active import, mismatched outbox occurrence/group
and referenced-parent deletion with foreign-key codes 1216/1217. The helper
allowed 1451/1452 but omitted those valid variants. The correction adds only
1216/1217 and an explanatory comment to the finite allowlist; unrelated SQL
errors still fail. Application code, constraints and database privileges were
unchanged. The ten-case rerun reached the remaining assertions in the three
previously aborted tests. The later full MySQL run passes all 99 focused cases;
a separate complete focused rerun after the correction is not claimed.

The following original owner attachments are retained unchanged:

- Focused SQLite: `eb337ff6-7b70-49ea-a5df-e2295fc0c688/Pasted text.txt`.
  SHA-256: `3573a88cf67809287f7aa405f1582e125de817a13ca74144017443a349366334`.
- Initial focused MySQL, including the failures:
  `177a52ec-0b8e-426a-9b13-a6786cbdd735/Pasted text.txt`.
  SHA-256: `5a17b59d4ef0ecc8480d41619435d16066e47235b22563b1707b41248f694ce2`.
- Full regressions: `4cc578d3-c1b0-4c68-93e9-6991710a4d3f/Pasted text.txt`.
  SHA-256: `40679577a106cff008d869ad79828c62dc07fc1cd9707a43050eaef39fa90532`.

Both focused attachments include commands, individual cases, summaries and exit
codes. The ten-case MySQL rerun was supplied directly in the conversation with
its command, all cases, summary and exit; no separate attachment is claimed.
The attachments are conversation evidence outside this repository.

The full SQLite portion starts with the final two skipped cases of
AffiliationCatalogTransactionTest. Its command, opening, 427 reported passing
case lines and eight reported skip lines are absent. There are 190 passing and
37 skipped lines, 14 WARN group headers, the complete summary and exit 0 visible.
All 37 visible skips match passing MySQL cases; the missing eight cannot be
individually matched from this transcript. Attribution to SQLite follows the
requested sequential runs and explicit SQLite skip reasons. The full MySQL
portion includes its complete command and all 662 passing case lines, with no
skips or WARN groups. No failure or unexpected diagnostic appears in the
full-run attachment.

The transcripts do not identify an execution-time commit or timestamp. These
are owner-run checkpoint results, not verification of an identified final
commit. Durations are observations, not workload measurements. Earlier failing
and passing records retain their historical status.

PHP syntax checks passed for all 20 task-scoped PHP files; explicit-file Pint
checks passed. The helper correction also passed
`php -l tests/Feature/Database/RoomReservationMigrationTest.php` and
`php vendor/bin/pint --test tests/Feature/Database/RoomReservationMigrationTest.php`
after Pint corrected an inserted line ending. Initial style issues in the new
policy, reservation and outbox files were corrected. The assistant's in-memory
Blade parsing passed for ten new and two modified views, excluding component-tag
compilation and full rendering; owner-run HTTP tests subsequently exercised
rendering. Local documentation links resolve. The assistant ran static checks
only, with no Pest/database suite, migration, application/bootstrap command,
mail processor, browser acceptance or Git execution.

**Not run/reported at the earlier implementation checkpoint:** browser/real-CSRF acceptance, keyboard/mobile
checks, successful local initializer acceptance, application of the new migrations
to the development database, workload measurements, deployment or real inbox
delivery. The setup guard tests do not establish a successful local initialization.
Implementation review and the owner-confirmed commit are recorded in the
[17 November SDLC checkpoint](../DOCUMENTS.md#room-booking-increment-a-documentation-checkpoint-on-17-november-2026), which preserves the
failed and passing outputs and their limits. No application/database tests were
rerun for this documentation update.

Use [ROOM_BOOKING_DEMO.md](ROOM_BOOKING_DEMO.md) for the reproduction commands,
guarded owner-run local setup, room grant/bootstrap, expected results and
recovery boundaries. The full SQLite command is reproduction guidance, not a
recovered command from its partial transcript. No further full run is needed
solely for this evidence/documentation update. Any future database runs remain
sequential against TESTING.md's disposable targets, never development data.

Efficiency is bounded by 20-row screen pagination, a seven-day availability
window, limited configuration/availability result sets and indexed claim/quota
queries. Expiry removes matching expired pending groups under the resource lock;
large historical datasets still need workload measurement. No throughput claim
is made. The small classroom bootstrap limits rooms/classes/file size and refuses
replacement; it is not a general timetable import or a production seed.

Security boundaries remain server-side. No approval, role/scope grant API,
override or equipment custody authority is introduced. Owner routes deliberately
avoid a blanket verified/eligible gate. The local setup refuses any environment,
database/account or demo identity outside its explicit contract. No dependency,
default privileged password, CI or deployment change is included.

Rollback of these new tables deletes booking configuration and history; existing
references prevent unsafe partial rollback. MySQL DDL may leave a partial schema
on failure. Preserve errors/backups and prefer a reviewed forward fix for retained
data. The separate SDLC checkpoint follows the owner-run evidence and
implementation review; exact prior Word records and test transcripts are preserved.

### Local demo and browser verification follow-up

The [17 November local demo SDLC checkpoint](../DOCUMENTS.md#increment-a-local-demo-and-browser-verification-checkpoint-on-17-november-2026)
records the later owner-run development migrations, synthetic initializer and
browser walkthrough in Development/Verification v1.11. Requirements v1.7 and
Design v0.6 remain unchanged. Original screenshots and attachments are retained
in the [new evidence manifest](<../5 Testing & QA/evidence/room-increment-a-local-demo-20261117/evidence-manifest.json>);
earlier failing and passing test evidence is preserved independently.

Reservation 1 was submitted Pending for 25 November 2026, 10:00–11:00 Manila,
then cancelled with its history and letter retained. Reported non-owner browser
contexts returned 404 for detail and letter. A later preview of the same interval
succeeded; no replacement submission was reported. The processor reported 0 expired groups and
2 transport-accepted notifications with no failures, suppressions or skips,
exit 0. Mail used the confirmed local log transport; inbox delivery and a positive
expiry case were not demonstrated.

The initial short-letter print preview used two pages. After the scoped print
spacing fix, the owner showed one page with all three signature areas and the
closing note. The owner committed the fix and guide at
`16b85452bf650e329cbbb1a5a1132b930e4363ea`, with exit 0 and clean status.
Explicit paper size/scale/margins, long letters, normal-screen comparison and
full browser/security acceptance remain unreported as detailed in the guide.
No application/database tests were rerun for this documentation checkpoint.
Staff decisions, role/scope administration and wider workflows remain separate;
publication and merge are unconfirmed.
