# Room booking Increment A — local demonstration

This guide accompanies the 17 November 2026 implementation.
The [room booking checkpoint](VERIFICATION_HISTORY.md#room-booking-increment-a--17-november-2026) records the
owner-supplied passing full SQLite/MySQL regressions, the earlier test-helper
failure and rerun, and the partial SQLite transcript. The later local demo
checkpoint below records successful synthetic initialization and bounded browser
observations; full browser acceptance remains pending. Git, application/database tests,
migration application and local data setup are owner-run. Use only synthetic
demonstration records.

## What is available

- Room catalog creation, rename, retirement and reactivation with exact
  current web resource.manage authority, versions, audit and retry receipts.
- Private weekly room availability using the reviewed active timetable,
  reservations and calendar exceptions.
- Single-occurrence request preview, atomic Pending submission, owner history,
  saved provisional letter and cancellation. A request is not an approval.
- Atomic expiry cleanup and a manually invoked durable status-mail processor.

Recurring submission, approval/rejection, QR/scanner integration, room observations,
equipment workflow, full spreadsheet import/policy administration and role/scope
administration remain outside this increment. Exam markers do not by themselves
exclude a single occurrence; holidays and closures block it. Existing WD/AD policy
rules remain unchanged. Pending reminder times are saved; reminder delivery belongs
to the next room lifecycle increment.

## Verify the code before local setup

Working directory in PowerShell:

~~~powershell
Set-Location 'C:\src\component-based-software-engineering\cics-reservation'
~~~

The commands below are retained for reproduction. No rerun is needed solely
for the evidence/documentation update. Use the existing private test settings
and disposable targets in [TESTING.md](TESTING.md). Run sequentially, never
against cics_reservation:

~~~powershell
php vendor/bin/pest --configuration=phpunit.xml tests/Feature/Reservations tests/Feature/Database/RoomReservationMigrationTest.php tests/Feature/Database/RoomReservationTransactionTest.php tests/Unit/RoomDemoConfigurationGuardTest.php; $LASTEXITCODE
~~~

~~~powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml tests/Feature/Reservations tests/Feature/Database/RoomReservationMigrationTest.php tests/Feature/Database/RoomReservationTransactionTest.php tests/Unit/RoomDemoConfigurationGuardTest.php; $LASTEXITCODE
~~~

Expected after successful execution: zero failed tests and exit 0. Six focused
MySQL-only cases skip on SQLite. Preserve complete commands, outputs, skips and
failures. The supplied full runs cover integration with identity, membership,
resources, routes and notification delivery. The full SQLite command below is
reproduction guidance; its original command is absent from the supplied transcript:

~~~powershell
php vendor/bin/pest --configuration=phpunit.xml; $LASTEXITCODE
~~~

~~~powershell
php vendor/bin/pest --configuration=phpunit.mysql.xml; $LASTEXITCODE
~~~

## Apply the additive schema manually

Keep the development cics_reservation database separate from
cics_reservation_testing. First inspect the current target privately and back up
development data using your normal MySQL procedure. In Tinker, the following
read-only query reports identity without credentials:

~~~powershell
php artisan tinker
~~~

~~~php
dump(app()->environment(), DB::connection()->getDriverName(), DB::connection()->getConfig('host'), DB::selectOne('SELECT DATABASE() AS database_name, CURRENT_USER() AS database_account'));
~~~

The reviewed local setup is local / mysql / 127.0.0.1 /
cics_reservation / cics_app@localhost. Stop if it differs. Exit Tinker, then:

~~~powershell
php artisan migrate:status; $LASTEXITCODE
~~~

Expected: only the two new 2026_11_17 booking migrations are Pending; preserve and
investigate unexpected differences. Once the target and backup are confirmed:

~~~powershell
php artisan migrate; $LASTEXITCODE
php artisan migrate:status; $LASTEXITCODE
~~~

This adds booking context and reservation/outbox tables. It creates no users,
permissions, rooms, terms or schedules. Expected: both new migrations Ran, exit 0.
Never use migrate:fresh on the development database. Rolling these migrations
back deletes booking configuration/history; prefer a reviewed forward fix.
MySQL DDL is not fully transactional: preserve the exact error and inspect a
partial failure before retrying or dropping anything.

## Give the existing separate demo administrator room-catalog access

The already reviewed local demo administrator is user 4,
laan-demo-admin@example.test, verified independently. This optional owner-run
bootstrap adds only resource.manage; it does not change roles, scope, requester
eligibility or membership. Do not use it for another environment/account.

Open Tinker from the application directory and execute this complete block:

~~~php
(function () {
    throw_unless(app()->environment('local') && DB::getDriverName() === 'mysql' && DB::connection()->getConfig('host') === '127.0.0.1', RuntimeException::class, 'Unexpected environment');
    $db = DB::selectOne('SELECT DATABASE() AS database_name, CURRENT_USER() AS database_account');
    throw_unless($db->database_name === 'cics_reservation' && $db->database_account === 'cics_app@localhost', RuntimeException::class, 'Unexpected database/account');
    $result = DB::transaction(function () {
        $u = App\Models\User::query()->whereKey('4')->lockForUpdate()->firstOrFail();
        throw_unless($u->name === 'Demo Administrator' && $u->email === 'laan-demo-admin@example.test' && $u->hasVerifiedEmail(), RuntimeException::class, 'Unexpected demo identity');
        throw_if(config('permission.teams') || config('permission.enable_wildcard_permission'), RuntimeException::class, 'Unsupported permission mode');
        if (app(App\Services\CurrentAdministrativeAccess::class)->allows($u, 'resource.manage', true)) {
            return ['user_id' => '4', 'changed' => false];
        }
        $before = $u->permissions()->orderBy('name')->pluck('name')->all();
        $permission = Spatie\Permission\Models\Permission::findOrCreate('resource.manage', 'web');
        throw_unless($permission->name === 'resource.manage' && $permission->guard_name === 'web', RuntimeException::class, 'Noncanonical permission');
        $u->givePermissionTo($permission);
        throw_unless(app(App\Services\CurrentAdministrativeAccess::class)->allows($u, 'resource.manage', true), RuntimeException::class, 'Grant verification failed');
        $key = (string) Illuminate\Support\Str::uuid();
        DB::table('audit_events')->insert(['event_key' => $key, 'actor_id' => null, 'subject_type' => 'user', 'subject_id' => '4', 'event_type' => 'user.demo_resource_permission_granted', 'before' => json_encode(['direct_permissions' => $before], JSON_THROW_ON_ERROR), 'after' => json_encode(['direct_permissions' => $u->permissions()->orderBy('name')->pluck('name')->all()], JSON_THROW_ON_ERROR), 'reason' => 'Owner-authorized local synthetic bootstrap via Tinker; runtime grant administration is separate.', 'recorded_at' => now()->utc()->format('Y-m-d H:i:s.u')]);
        return ['user_id' => '4', 'changed' => true, 'audit_event_key' => $key];
    }, 3);
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    dump($result);
})();
~~~

Expected: user_id 4, changed true and an audit key (or changed false on a safe
repeat). Refresh the demo administrator dashboard and open Manage rooms.
Create all synthetic rooms needed for this baseline with short reasons; note their displayed IDs.
Permission recovery means revoking only this direct grant under the same identity
lock with a corresponding audit record. Preserve other grants, users and history.

## Initialize an explicitly reviewed timetable

Create a local JSON file outside version control, for example
storage/app/private/room-demo.json. Use this complete synthetic example, replacing
the room ID with the actual room you just created:

~~~json
{
  "synthetic": true,
  "name": "Synthetic classroom term",
  "start_date": "2026-11-01",
  "end_date_exclusive": "2026-12-20",
  "review_reason": "Owner-reviewed synthetic empty timetable for the local classroom demonstration.",
  "reviewed_empty_timetable": true,
  "room_ids": ["REPLACE_WITH_ROOM_ID"],
  "classes": [],
  "holidays": [],
  "exam_dates": [],
  "closures": []
}
~~~

These are demonstration dates, not the official college timetable. Missing
configuration blocks booking. An empty timetable is accepted only through the
explicit reviewed_empty_timetable declaration. The reviewed room IDs are saved with
the import. Omitted or subsequently created rooms remain unavailable for booking
until covered by a later reviewed timetable; an empty class list never covers
unreviewed rooms automatically. To supply synthetic classes, set
that flag false and add rows shaped as follows (no comments in JSON):

~~~json
{"resource_id":"ROOM_ID","date":"2026-11-25","start_time":"09:00","end_time":"10:00"}
~~~

The initializer checks room identities, aligned positive intervals, term bounds
and overlaps; it creates class claims atomically. Holidays/closures/exam_dates
accept YYYY-MM-DD strings. Review the entire file before executing:

~~~powershell
php artisan laan:configure-room-demo storage/app/private/room-demo.json --actor=4; $LASTEXITCODE
~~~

This command is deliberately restricted to the reviewed local MySQL account and
verified demo identity. It preserves an immutable checksum-named source copy on
the private local disk, then creates the term, accepted immutable policy,
active timetable, exceptions, class claims, settings and audit event. It never
replaces existing settings, terms, policies or bookings, creates no roles/grants,
and is not a production seed or full spreadsheet-import feature.

Expected: initialized message, term/import IDs, audit key, exit 0. A repeated run
refuses replacement. A failure rolls back database writes, but may retain a
private source copy; inspect it rather than deleting history automatically.
To add the CICS building to an initialized demo, use the [CICS demonstration catalog](README.md#cics-demonstration-catalog). Its `--catalog` option extends the active synthetic timetable from the preserved source and carries forward existing classes. Other timetable changes require a separate reviewed import.

## Browser walkthrough and status processing

Keep php artisan serve and npm run dev running in separate terminals.
Use the existing independent administrator screens to confirm a synthetic
requester's eligibility and a membership in an active affiliation. The requester
also needs current email verification. Demo administrator privileges alone do
not satisfy requester eligibility.

As the requester, open Room availability, select the reviewed room/week, then
preview a single request. Select a date that still satisfies the third preceding
working-day 17:00 Manila filing cutoff. Confirm it and expect Pending, a stable
reference, saved details, letter and cancellation controls. Printing never
approves a request. Cross-owner detail/letter/cancellation must remain denied.

As a separate explicit owner-run action:

~~~powershell
php artisan laan:process-room-reservations --limit=100; $LASTEXITCODE
~~~

This expires eligible pending room groups and processes committed status outbox
records. It changes database state and may send email through the configured
development mailer. With MAIL_MAILER=log, messages appear in the private Laravel
log, not an inbox. No scheduler was enabled automatically. Run the command again
as needed; submissions also perform relevant synchronous expiry cleanup.

Delivery uses a five-minute lease and bounded retries, rechecks the current
verified recipient, and preserves committed reservations after mail failures.
A transport-accepted message does not prove inbox delivery. A crash after sending
can cause a repeated physical email; logical outbox identity is deduplicated.
Failed or suppressed records remain visible for review, never silently deleted.

Browser testing must still cover mobile/keyboard use, genuine CSRF rejection,
validation redisplay, stale-preview recovery, owner access after eligibility/email
changes, cancellation and saved snapshots. Screenshots of navigation alone are
not evidence that all these paths pass.

### Letter print verification

The owner's 17 November preview placed the short letter's closing note alone on
a second page. The print-only spacing adjustment removes wrapper padding, card
decoration and the title gap left by the hidden toolbar. Typography, signature
spacing and normal screen styles are retained. Browser verification of this
adjustment remains owner-run; earlier test evidence does not establish its result.

The owner's follow-up preview on 17 November shows the short cancelled letter
for reservation 1 on one page, with all three signature areas and the closing
note visible. Portrait orientation and browser headers/footers are visible;
paper size, margins and scale are hidden under More settings.

An offline Chromium print-to-PDF check of the updated letter used portrait A4
and US Letter at 100% scale with 0.4-inch margins and background graphics off.
Each paper size was tested with browser headers and footers both on and off.
The short cancelled room letter fit on one page. A 68-line purpose flowed
across three pages with every line present. All three signature lines stayed
with their labels, and the closing note remained visible. Back to request and
Print letter appeared only on screen.

Use these steps to check local browser and printer settings.

1. Refresh the saved short synthetic letter and select Print letter. At 100%
   scale, check portrait A4 and Letter with default margins. Record the paper
   size, margins, scale and browser header/footer setting with the result.
   Expect the short example's details, all signature areas and closing note to
   fit together on one page without clipping.
2. Check a saved synthetic request with a long, multiline purpose. Multiple
   pages are valid; all text, signatures and the closing note must remain visible.
   Do not shrink or clip long letters merely to force a single page.
3. Close print preview and confirm the screen layout, saved details and letter
   controls are unchanged. Preserve any failing preview for review.

### Recorded local walkthrough checkpoint

The [17 November local demo and browser verification checkpoint](../DOCUMENTS.md#increment-a-local-demo-and-browser-verification-checkpoint-on-17-november-2026)
records the owner-run setup and observations in Development and Verification
v1.11. The [evidence manifest](<../5 Testing & QA/evidence/room-increment-a-local-demo-20261117/evidence-manifest.json>)
preserves original screenshots and Git-review attachments, with inline command
results separately labeled as a selected chat transcription. The prior test
transcripts and the initial two-page print defect remain preserved.

The confirmed local development target used the log mailer. A completed backup
was reported before both additive migrations ran as batch 3. The synthetic
initializer covered room 1 only, for the term ending 20 December exclusively,
with an explicitly reviewed empty timetable. Reservation 1 progressed from
Pending to Cancelled with history and letter retained. Reported non-owner detail
and letter requests returned 404; a later preview of the released 25 November
10:00–11:00 Manila interval succeeded; no replacement submission was reported. The processor
reported 2 transport-accepted messages and 0 expired groups, exit 0.

The owner confirmed the print fix in clean commit
`16b85452bf650e329cbbb1a5a1132b930e4363ea`. The screenshot limits and remaining
print/browser checks above still apply. No positive expiry, inbox delivery,
backup restore or full acceptance result is inferred. This record does not
require repeating setup or resetting existing demonstration history.
