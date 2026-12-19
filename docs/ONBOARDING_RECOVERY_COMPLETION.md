# Complete onboarding through password recovery — 19 December 2026

An unfinished invited account that successfully uses Forgot password and signs in
is now considered onboarded. Resetting the password already signs the person in,
so a successful reset/sign-in completes onboarding immediately. An ordinary login,
requesting a reset email, an invalid token or a failed password reset does not.
Accounts without an enrolment are not enrolled by this feature.

## Future behaviour

The valid reset transaction records `password_recovered_at` alongside the existing
password setup timestamp. `finishUserLogin()` prepares schema before its transaction,
then records last_login_at and completes matching recovered onboarding together.
A reset committed before an interrupted login can complete at the next verified
password/authenticator login. Completed, closed/declined, archived and deliberately
restarted records are protected; impersonation alone cannot complete onboarding.
A deliberate onboarding reset clears the recovery/completion markers.

Completion stores current_step=complete, completed_at at the verified sign-in and
completion_method=password_recovery_login. It retains Person/horse details and
preferences without pretending their confirmation steps were performed. Pending/
deferred optional stages are marked skipped. Unused onboarding links are revoked,
and pending invitation/reminder queue rows are skipped. Already attempted mail and
historical send outcomes are preserved. No email is sent by completion.

Normal completed_at-based totals and Migration Management immediately recognise
these users as onboarded. Reminder selection already excludes completed accounts.
The onboarding recipient picker now hides completed accounts by default; Show
completed accounts retains access to their history and development reset tools.
The normal invitation-based setup route remains available for other accounts.

## Retrospective live reconciliation

Used password-reset tokens are intentionally deleted during password replacement;
a successful reset cannot be proven from the remaining token table alone. Do not
classify everyone with last_login_at as onboarded. The reconciliation tool selects
unfinished enrolments only and distinguishes:

- Recorded password recovery followed by a successful sign-in; or
- The legacy recovery progress signature: user step, no password setup required,
  nonblank started/password-set timestamps in the right order, no login/person
  confirmation, no setup-invitation usage in that enrolment, and last_login_at on
  or after password setup.

Other histories are reported as REVIEW / SKIP with reasons. In particular an old
login before recovery, an invitation used to start an unfinished setup, no reset/
setup evidence, archived/declined records and deliberately scheduled restarts are
not automatically marked complete. A human may review ambiguous histories as a
separate data task; the script never invents missing proof.

Run this **on live using its own database/private configuration**, after the usual
backup and development commit/push followed by `git pull --ff-only`:

```
php scripts/reconcile_recovered_onboarding.php
```

This defaults to a read-only preview, prints the physical root/database, eligible
user IDs/addresses, evidence/reasons and a preview hash. It also works before the
new nullable columns exist. Optional `--ids=123,456` limits both preview and apply
to those IDs. Review the output; keep excluded/ambiguous accounts unchanged.

Use the exact root, database and hash reported by that preview:

```
php scripts/reconcile_recovered_onboarding.php --apply \
  --expect-root='<reported physical root>' --expect-db='<reported database>' \
  --preview-hash='<reviewed preview hash>' \
  --confirm='COMPLETE RECOVERED ONBOARDING'
```

If --ids was used for preview, repeat the same --ids on apply. Destination pins and
explicit confirmation are mandatory. Apply prepares the additive columns, takes a
database-scoped reconciliation lock, locks candidate users/enrolments and rechecks
the preview. Changed candidates require another preview. Before updates it writes
and syncs a mode-600 JSON before-image under
`../private/onboarding-reconciliation-backups/`. It contains original progress,
unused invitation and pending queue rows, including sensitive hashed invitation
metadata; retain it outside the web root. Transaction failure rolls back all data
changes. No invitation or email is sent and no membership/horse data is changed.

Completion time uses the stored successful login, not an invented earlier time.
Retrospective rows without an explicit new recovery timestamp use
completion_method=legacy_recovery_login, retaining their evidence in the private
before-image. Re-running preview excludes completed rows and does not rewrite
completion timestamps. Login and preview are not reasons to reset old delivery
history or enrol unrelated users.

Read DEPLOYMENT.md first. Deploy reusable source corrections only from development
via commit/push and a live fast-forward pull. Never amend shared PHP on live as
part of the data reconciliation. `migrations/2026-12-19-onboarding-recovery-completion.sql`
is the manual additive schema equivalent; the reset/login/migration preparers and
CLI apply prepare those nullable columns outside transactions. New served PHP uses
mode 664. No upload directories, cron jobs or runtime dependencies are added.

## Validation

- `php scripts/tests/onboarding_recovery.php`: actual reset and login handlers,
  normal/request-only/invalid resets, later login, truthful stage flags, link and
  pending-reminder cancellation, legacy proof/ambiguous cases, actual CLI preview/
  apply against the old schema, hash/pin checks, private before-images and reruns.
- `php scripts/tests/onboarding_reminders.php`: reminder identity/expiry, completed
  exclusion and new automatic recovery completion with synthetic accounts.
- `php scripts/test_session_revocation.php`, `php scripts/test_auth_throttle.php`:
  existing credential/session/token and password/authenticator protections.
- `node scripts/tests/onboarding_reminders.cjs <private fixture directory>` checks
  the actual completed/normal login/recovery guidance with network intercepted.

Database mutations in these tests use temporary tables, CLI backup fixtures use
/tmp, and no emails or real accounts are changed. This development work does not
itself apply the retrospective updates to live.
