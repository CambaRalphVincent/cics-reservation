# Contributing to CICS Laan

This guide is for teammates working on the classroom demonstration. Start with
[README.md](README.md) for project status and setup, then use
[TESTING.md](TESTING.md) for the test environments and manual checks.
For custodian screens, use the [localhost demo UI design guide](UI_DESIGN.md).
[AGENTS.md](AGENTS.md) governs coding-agent work. Git operations and database
tests remain human-run; an assistant may prepare changes and explain commands.

## Current missing-equipment work

Review one loan through an observation, a partial recovery and final receipt.
Check the independent pool assignments, the receipt linked to each recovery,
and the closure block while a unit or damage issue remains outstanding.
[Missing equipment and physical recovery](VERIFICATION_HISTORY.md#missing-equipment-and-physical-recovery)

## Equipment damage and closure checkpoint

The November 27 return checkpoint is `700eba8`. Review a damaged receipt
through inspection or repair, one restoration to usable stock, and explicit
closure after all units and issues are accounted for. The two migrations retain
existing receipt history. Run the focused SQLite and disposable MySQL checks
before rehearsing the two-account browser flow.
[Walkthrough, permissions and verification](VERIFICATION_HISTORY.md#damage-resolution-and-loan-closure)

## Equipment return checkpoint

The owner created `feature/equipment-borrowing-returns` at the US-14 no-show
checkpoint `0fcafed`. Review the two-good, one-damaged receipt scenario,
the independent receive permission, the loan balance, and the links between a
damaged receipt, its condition issue and the inventory event. Run the focused
SQLite and MySQL profiles sequentially on disposable data before the local demo.
[US-15 walkthrough and focused checks](VERIFICATION_HISTORY.md#physical-equipment-returns-us-15)

## Equipment no-show checkpoint

The owner started `feature/equipment-borrowing-no-show` from the clean
handover checkpoint `2f850fd`. Review the exact cutoff, the custodian’s
independent pool assignment, and the shared locks that make release and
no-show mutually exclusive. Recording a no-show releases any remaining hold
at that instant. The owner committed AC3 at `f413b5f` and verified the staff
and borrower views on local MySQL on November 26. US-15 covers full and
partial returns. [US-14 AC3 walkthrough and checks](VERIFICATION_HISTORY.md#uncollected-equipment-pickups-us-14-ac3)

## Equipment release checkpoint

The owner created `feature/equipment-borrowing-release` at the clean US-12
documentation commit `279097c`. This batch adds physical release for a single
approved occurrence on the existing D15 loan schema. Review the separation of
view and release assignments, the exclusive pickup cutoff, and the loan,
audit and retry receipt committed under the pool lock. The requester retains
the approved decision and can see the actual handover. See the
[release walkthrough and focused checks](VERIFICATION_HISTORY.md#equipment-release-at-pickup-us-14).

The owner committed physical release locally at `d6e81c0`. On November 23 the
custodian and borrower verified the three-unit release in an isolated SQLite
browser rehearsal. The remaining US-14 criterion at that checkpoint was an explicit, reasoned no-show
for an approved occurrence that remained uncollected at the cutoff. US-15
covers full and partial returns. [SDLC checkpoint and evidence](../DOCUMENTS.md#us-14-equipment-handover-rehearsal-on-23-november-2026)

## Equipment decision checkpoint

The owner created `feature/equipment-borrowing-decisions` from the clean
November 19 checkpoint `20b3701e8d545b61bfa6f5942886865bebf4f463`.
US-12 adds the staff decision path for a single equipment occurrence. Review
the assignment checks, the stock recheck under the pool lock and the transaction
that writes the outcome, history, notification and command receipt. The next
batches cover physical release and return. See the
[staff demo and focused checks](VERIFICATION_HISTORY.md#equipment-approval-and-rejection-us-12).

The owner committed the reviewed implementation locally at `93cbd5d`.
The November 20 walkthrough verified approval and rejection using separate
reviewer and requester accounts. The SDLC record includes the stock comparison,
focused tests and first Pending notices. The follow-up records four notices
accepted by the local log mailer, both decisions visible as Sent to the
requester, and passing full SQLite and MySQL runs. The next equipment batch
is US-14 physical release. [November 20 US-12 checkpoint](../DOCUMENTS.md#equipment-decision-checkpoint-on-20-november-2026) · [Notification and regression results](../DOCUMENTS.md#us-12-notification-and-regression-results)

## Earlier equipment request batch

The equipment request branch starts at the room decision checkpoint
`2631440ef348bb0eeb6b1b76bc0310d3722f6b93`. It adds pooled availability,
single-occurrence Pending submission and the D15/D16 storage used to account for
outstanding units. Follow the [equipment walkthrough](VERIFICATION_HISTORY.md#equipment-borrowing-for-the-november-27-demo)
for the owner-run tests, local setup and November 24 filing cutoff.

The owner confirmed equipment implementation `aee9281` and the clean A4 print
fix `c881791` on `feature/equipment-borrowing-requests`. The checkpoint links
the initial test failure, passing focused runs and browser evidence. Equipment
approval, release and return were still open at that checkpoint. [19 November equipment checkpoint](../DOCUMENTS.md#equipment-borrowing-checkpoint-on-19-november-2026)

## Earlier room decision workflow

Single-occurrence room approval and rejection was implemented on
`feature/room-booking-increment-b`, branched from the owner-confirmed clean
Increment A checkpoint `e8e804c1636c6cd83979bfca5d2e4c9c1dfd43ef`.
See the [decision workflow](VERIFICATION_HISTORY.md#increment-b-room-approval-and-rejection)
for the agreed paper rule, independent room assignments and owner-run verification.
The owner confirmed clean implementation commit `0d96b521e9a69ab02a0c5ad9481568ddd42ff96d`.
The focused and full SQLite/MySQL results and the separate-account local
walkthrough are recorded in the [18 November SDLC checkpoint](../DOCUMENTS.md#room-booking-increment-b-checkpoint-on-18-november-2026).
It links the test transcripts and browser evidence for approval, rejection,
requester-visible reasons and local log transport. Formal UAT, role/scope
administration, publication and merge remain open.

## Earlier Increment A checkpoint

Room booking Increment A is implemented on the owner-created
`feature/room-booking-increment-a`, from clean baseline
`adb487f12f864ba12f9677eb274ad95109481f18`. It includes additive booking storage,
single-occurrence requester screens and focused tests. Owner-supplied full
regressions report 617 passed / 45 skipped on SQLite and 662 passed on MySQL,
both exit 0. The [verification history](VERIFICATION_HISTORY.md#room-booking-increment-a--17-november-2026) preserves the initial MySQL test-helper failure, passing
rerun and the incomplete full SQLite transcript. The owner confirmed reviewed
implementation commit `b6de7cc76c06e349e8994ccc89e7fe01cdb469c9` and clean status.
The [17 November SDLC checkpoint](../DOCUMENTS.md#room-booking-increment-a-documentation-checkpoint-on-17-november-2026)
records the earlier Development and Verification v1.10 evidence. The later
[local demo and browser checkpoint](../DOCUMENTS.md#increment-a-local-demo-and-browser-verification-checkpoint-on-17-november-2026)
advances those records to v1.11 and preserves all earlier documents and test
evidence. It records successful local synthetic setup, bounded browser checks
and the short-letter print correction. The owner confirmed clean print-fix
commit `16b85452bf650e329cbbb1a5a1132b930e4363ea`. Full browser acceptance,
publication and merge remain unconfirmed.
The deadline is 6 December 2026. Use [ROOM_BOOKING_DEMO.md](ROOM_BOOKING_DEMO.md)
for reproduction commands and local synthetic setup; no rerun is needed solely
for this documentation update. Role/scope administration remains separate.
Preserve existing D03 records and evidence; the dated history below is unchanged.

## Before taking a task

The leader is completing the shared foundation before distributing application
work. D02 affiliation catalog administration and its additive revision migration
have historical owner-supplied passing focused and full SQLite/MySQL results.
The later P2 test-mail isolation fix also passed focused/full runs. The
[verification history](VERIFICATION_HISTORY.md#p2-test-mail-isolation) records both checkpoints and their distinct SQLite transcript limits. C01
eligibility administration and D05 staff scope storage record earlier
implementation and schema checkpoints. D03 membership administration,
including its screens and focused tests, is implemented on
`feature/d03-membership-administration` from owner-confirmed clean baseline
`cb47c9f17583d86b7dc4cf11ea8d0ffd2e55e517`. Its owner-supplied focused and full
SQLite/MySQL results pass. The [membership checkpoint](VERIFICATION_HISTORY.md#d03-membership-administration) records the omitted SQLite full-run opening
and the absence of execution-time source identification. The owner confirmed
implementation commit `80703b00f15694eb13aa045a66e7566cf9b05569` and clean status
after the staged review. The
[14 November SDLC checkpoint](../DOCUMENTS.md#d03-membership-documentation-checkpoint-on-14-november-2026)
records Development and Verification v1.9 and preserves earlier documents and
test evidence. D03 publication and merge remain unconfirmed.
At that checkpoint, role/scope administration, reservation integration and browser acceptance
were pending. The [verification history](VERIFICATION_HISTORY.md) records the Windows view-cache failures.
Reservation, approval, custody and authorization each require their own verification.
Use the [README](README.md) for current workflows before planning against a component.

Agree on a small task with the leader before editing. Record the following in
the team's task discussion or pull request:

- One owner and reviewer; do not invent ownership for someone else.
- The requirement, policy, or design identifier and observable acceptance criteria.
- The starting branch/revision and intended pull-request target.
- Expected files and component interfaces, plus dependencies on another task.
- Checks needed, including negative cases, and documentation to update.

The owner confirmed publishing `feature/database-foundations` to GitHub on
3 November at `cf46f57a8751cd11fd58f7401d9d8807a80cb3a9`, with local and
remote synchronized. Clean status at that implementation commit was reconfirmed
on 5 November before the SDLC update. On 7 November, owner output confirmed
[PR #1](https://github.com/CambaRalphVincent/cics-reservation/pull/1) merged at
`81fcb5c7475c71906715fc60455800a0f6261739`, including P2 fix `0d01fae`, and local
`main` fast-forwarded cleanly to `origin/main` with a `0 0` comparison. The
[7 November SDLC checkpoint](../DOCUMENTS.md#pr-1-merge-and-p2-documentation-checkpoint-on-7-november-2026)
records the preserved evidence. The leader must identify the starting revision
for teammates; existing clones need synchronization. Keep `main` runnable; use
task branches and reviewed pull requests.
If another task changes your interface or schema, resolve that dependency
before proceeding.

## Access to design and SDLC documents

The user-supplied [shared project folder on Google Drive](https://drive.google.com/drive/folders/1hFwAeE_XLbAxbdQfMS6nmk-JuQGSkp0o?usp=sharing)
is the team access point for the project documents. Its contents and access
permissions have not been verified by this documentation change. If you cannot
open it, request access from the project leader using your intended school
account; do not change sharing to public to work around access problems.

The leader's workspace also contains `DOCUMENTS.md` and numbered SDLC folders
beside the application directory. They are outside this application repository
and are not included when cloning it. Links in [verification history](VERIFICATION_HISTORY.md) beginning with
`../` refer to that enclosing workspace. A missing sibling file in a teammate's
clone is an access/layout issue, not evidence that the design was removed.
Ask the leader for the current document or the matching item in the shared
folder. Use its current version; archived versions are reference history.

Keep code changes traceable to the accepted requirements and design. If a task
needs a policy change, record the decision with the leader before implementing
it, then update the appropriate shared document as part of the authorized task.
Do not maintain a second, conflicting requirements document in this repository.

## Working in a branch

Run commands yourself in PowerShell from your local `cics-reservation` folder.
On the leader's laptop that is:

```powershell
Set-Location 'C:\src\component-based-software-engineering\cics-reservation'
```

Use your own clone path on another laptop. Before switching branches or editing:

```powershell
git status --short
git branch --show-current
```

These commands only report local state. A blank first result means no tracked
changes or visible untracked files; the second prints the branch name. Preserve
any existing changes. If they overlap with the task, coordinate with their owner
before changing them. Do not reset, clean, discard, or force checkout to get a
clean state.

Once the leader has confirmed a locally available starting branch or commit,
replace both placeholders below and run:

```powershell
git switch -c feature/YOUR-TASK LEADER-CONFIRMED-BASE
```

This creates a local task branch and switches to it. Expected: Git reports the
new branch. Verify with `git branch --show-current`. If the base is unavailable
or Git reports conflicting local changes, stop and resolve the starting state
with the leader; do not substitute `main` automatically. Any fetch, pull,
checkout, rebase, merge, or conflict resolution is also a manual Git operation.

Before a first commit, check your repository author identity yourself. If you
use a private GitHub email, copy the exact no-reply address from your GitHub
email settings rather than guessing it:

```powershell
git config user.name
git config user.email
```

To change it for this clone only, replace the placeholders:

```powershell
git config user.name "YOUR DISPLAY NAME"
git config user.email "YOUR EXACT GITHUB NO-REPLY ADDRESS"
```

The setters change local repository configuration, not existing commits. Rerun
the two read commands to verify. Do not paste personal addresses into chat if
you intend to keep them private. A rejected push does not authorize rewriting
shared commits; consult the leader before changing existing history.

## Boundaries and shared changes

Follow the current Laravel structure: routes enter controllers and request
validation; views present the interface; migrations define database storage.
The accepted component design guides future service boundaries. A table or
installed package alone does not implement its business workflow.

- Coordinate edits to shared routes, configuration, migrations, test support,
  and component contracts before two tasks change them simultaneously.
- Do not edit a migration that has been shared or applied. Propose an additive
  follow-up migration with data preservation, compatibility, and rollback
  considerations. The leader approves schema changes before they are created.
- Do not manually alter application tables in Workbench to bypass migration
  history. Local database/account provisioning follows the setup guides.
- Agree on new or upgraded dependencies first. Use the package manager after
  approval; never hand-edit a lockfile or modify `vendor` or `node_modules`.
- Enforce authorization, ownership, and input rules on the server. Disabling a
  button is not an access check. Include the relevant denial and invalid-input
  cases when behavior changes.
- Keep credentials in ignored local settings. Share placeholders and synthetic
  examples. Never commit `.env`, `.env.testing`, secrets, or confidential records.
- Preserve SQLite coverage and the separate MySQL profile. Do not weaken the
  test guard to make a failing environment or test pass.

## Showing component reuse (CBSE)

For a task that introduces or adapts a reused component, make its evidence easy
to follow in the pull request and the relevant shared design/reuse record:

1. **Qualification:** component and locked version, license, purpose, suitability,
   compatibility, and known limits.
2. **Adaptation:** project configuration or adapter changes, with reasons.
3. **Composition:** the interface/call site and how project code uses the
   component without bypassing CICS Laan policy.
4. **Verification:** focused checks, integration/negative cases where relevant,
   actual results, and what remains unverified.

Use the reuse classification agreed in the project documentation. A commit
that adds component reuse should identify it, for example
`Add Spatie permission component (Component Reuse)`. Do not claim that package
installation proves authorization, concurrency, or an end-to-end workflow.
For ordinary application logic, explain the component boundary it belongs to;
do not label every new class as third-party reuse.

## Review, commit, and hand off

Use [TESTING.md](TESTING.md) to choose and run the required checks manually.
State **Passed**, **Failed**, or **Not run** truthfully. Include the exact command,
profile, result totals, and the tested revision when available. Each result in the
[verification history](VERIFICATION_HISTORY.md) applies to its recorded checkpoint.
Documentation-only changes need link/content review; they do not require
rerunning database suites unless they change executable behavior or expose a
specific unresolved concern.

Before staging, run these read-only checks:

```powershell
git status --short
git diff --check
git diff --stat
git diff
```

Expected: only intended paths, no whitespace errors, and a diff that matches the
task. `git diff` does not show the contents of new untracked files; inspect each
new file in the editor as well. Review output locally for secrets before sharing.

Stage only the task's files. Replace the path placeholders with actual paths:

```powershell
git add -- 'PATH-TO-CHANGED-FILE' 'PATH-TO-NEW-FILE'
git diff --staged --check
git diff --staged --stat
git diff --staged
```

`git add` changes the staging area. The remaining commands report staged
content, including new files. Expected: exactly the reviewed files and no
whitespace errors or secrets. If unrelated work is staged, do not commit;
ask for a scoped correction that preserves its content. Avoid `git add .`.

After review, replace the message and branch placeholders:

```powershell
git commit -m "Describe the single completed change"
git status --short
git push -u origin YOUR-TASK-BRANCH
```

The commit records the staged snapshot locally; a blank status afterward is
expected only if no other work remains. Push publishes the branch to the
configured remote, so confirm the destination and reviewed content first.
Use the team's pull-request interface and the leader-confirmed target branch;
do not merge your own change without the agreed review. Do not force-push.

A pull-request description or handoff should contain:

- The problem and observable result, linked to its requirement/design identifiers.
- Files/components changed and the entry point or data flow a reviewer should inspect.
- Actual verification results, unrun checks, and relevant security/regression risks.
- Schema/dependency changes, setup steps, and recovery limits where applicable.
- CBSE evidence for reuse work and any shared-document changes or pending access.

A task is ready for review when its acceptance criteria are met, existing work
is preserved, the diff contains only related changes, relevant checks have
passed or their gaps are explicit, documentation is current, and the author can
explain how the change works. The reviewer should be able to reproduce the
reported checks using the repository guides without obtaining anyone else's
private settings.
