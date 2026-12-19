# Migration Management — 14 December 2026

Admin → Migration Management is a standalone read-only page near the bottom of
the main Admin section. It uses the existing Admin/Manager/technical-owner view
roles, with matching menu and endpoint checks. Organisers and ordinary users
are excluded; the shared admin boundary also excludes impersonated sessions.

The table shows current account first name, surname and email, migration
progress, invitation status, last successful invitation submission, completion
date and Active/Archived account state. Search/select/date filters sit in the
second header row, with shared sortable headings and pagination. Names are
stored account fields, not guessed by splitting a combined name or selecting
an unrelated Person. If the latest invitation used a different email, that
address appears below the current email.

## Population and statuses

The initial Show selection uses the existing campaign's active-account pool,
plus archived accounts with migration invitation/progress history. Accounts
without history are labelled **No migration record**, not assumed to be imported.
They may include new website signups; the database has no universal imported-user
flag. No CSV/private import receipt is read and no source data is imported.

**Accounts with migration history only** restricts the list to accounts with an
existing `migration_enrolments` or `migration_invitations` row. Unrelated archived
accounts are excluded from both modes. This makes closed/declined migration
accounts visible without mixing in other archived accounts.

Progress and invitation status are independent, so these filters can be combined:

- Migration status **Not started**, Invitation email **Invitation sent (at least
  once)**: successfully submitted an invitation, but no recorded setup start.
- **Not started** with **No successful send recorded**: no recorded start and
  no successful invitation submission. Not started includes No migration record;
  use the history-only population to exclude accounts with no migration evidence.
- **In progress**, **Completed**, **Closed / declined** or **Restart on next
  login**: use the stored enrolment timestamps/state, without advancing it.
- Invitation filters also include no invitation prepared, latest send failed,
  pending/uncertain, cancelled and expired.

Completion is based on `completed_at`; in-progress requires `started_at` and no
completion. Merely viewing a link or logging in is not used to invent progress.
The newest invitation determines current send/link status. Last emailed and
"sent at least once" consider every invitation, so a failed reminder or newer
failed invitation does not erase an earlier successful send. Completed/used/
revoked links are not treated as active expired invitations.

Sent means recorded submission (`sent_at`), **not confirmed inbox delivery**.
Delivery failures and SES feedback remain in Email History / Email Delivery
Issues. This page does not fetch a mailbox or inspect message bodies/tokens.

## Scope, verification and deployment

The helper uses two SELECT queries against the existing `users`,
`migration_enrolments` and `migration_invitations` tables. There is no new schema,
recipient action, enrolment, normalisation, save, send, resend, cancel or reset.
POST is refused with 405; the shared CSRF/admin checks still run first. Normal
admin menu initialisation adds the menu item once, under an existing main Admin
section if present, otherwise at the top level. Later Menu edits remain intact.

Validation:

```
php scripts/tests/migration_management.php
node scripts/tests/migration_management.cjs
php scripts/tests/admin_menu_dividers.php
```

The PHP test uses only in-memory SQLite fixture tables and actual shared table
filter/sort/pagination helpers. It verifies statuses, combined filters, no-history
versus never-started, failed reminders with prior sends, archived history,
completion/expiry, names/email/date search, sort/pagination, role/menu visibility,
escaping and unchanged source records. It generates an offline HTML fixture under
`/tmp/ildra-migration-management.html`. Chromium checks desktop/mobile header
filter payloads, the population selector and surname sort links, intercepting all
submissions. Read-only Dev aggregate queries additionally verified compatibility
with the installed MariaDB schema. No real account or email was changed.

Deploy after the normal backup and Dev commit/push using `git pull --ff-only`,
as required by [DEPLOYMENT.md](DEPLOYMENT.md). Include `admin_menu.php`,
`migration_management.php`, `admin/migration_management.php` and
`views/admin_migration_management.php` together. No SQL migration or private
configuration is needed; the existing migration tables must already be present.
New served PHP files use mode 664; verify readability by the destination PHP user.
If tables are missing, the page shows a warning instead of presenting missing
records as a genuine empty population. No source fixes should be made directly
on the destination. Viewing/filtering the page sends nothing and changes no
migration data; use read-only checks after deployment.


## Password recovery completion — 19 December 2026

Successful password recovery followed by verified login now counts as completed
onboarding. See ONBOARDING_RECOVERY_COMPLETION.md for the new explicit evidence and
reviewed retrospective live reconciliation. This supersedes the older statement
that login is never used for completion: an ordinary login alone still does not
qualify. This management page remains read-only and uses stored completed_at.
