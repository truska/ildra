# Email Delivery Issues — 14 December 2026

Standalone Admin → Email Delivery Issues (`admin/email_delivery_issues.php`).
Available to the existing Email/People administration roles: Developer,
Superadmin, Admin and Manager. Organisers, ordinary users and impersonated
sessions cannot use it. No new permission or database schema is added.
The built-in menu item is initially placed under the existing main Admin section
when that section exists, otherwise at the top level. Later Menu edits persist.

## Evidence checked on Dev

Read-only inspection on 14 December found three SES submission logs, three
transport receipts with provider message IDs, four SES acceptance events and
four delivery events (latest feedback received 9 December). The selected Dev
private email configuration has both an SNS topic allowlist and an SES
configuration set. This confirms feedback has reached Dev; there were **no
recorded failed/bounced submissions or adverse SES events** in those logs.
Neither missing confirmation nor old feedback is evidence that delivery failed.
No live database, mailbox or AWS configuration was inspected or changed.

The shared sender records explicit failed submissions in `email_log`; the
existing mailbox bounce processor records matched notifications there with
status `bounced`. Signed SES feedback uses `email_delivery_events`, including
feedback not yet correlated to a log. This page reads both sources. It never
fetches a mailbox, invokes a sender, resends mail or invents historical outcomes.

If the destination has failures only in mailbox notifications, confirm whether
its existing `scripts/process_bounces.php` is configured/scheduled and matching
its site/bounce tokens. Do not run it as a deployment check: processing mutates
logs/mailbox folders. Unmatched mailbox notifications are not website evidence.
For SES, the exact missing connection to check is:

SES identity/configuration set → regional SNS event destination → confirmed
HTTPS subscription to that environment's `/email_ses_webhook.php` → matching
private `ses_feedback.topic_arns` allowlist. A configuration-set route also
requires the existing sender's `ses.configuration_set` header setting.

See [EMAIL_DELIVERY_STATUS.md](EMAIL_DELIVERY_STATUS.md#aws-connection-still-required)
for the complete setup, supported events, signature/topic verification, public
TLS/reachability and recipient/correlation rules. Preserve destination-specific
configuration. No AWS resource/configuration or private setting was changed for
this release. Any later controlled delivery test needs separate authorisation;
no real emails were sent here.

## Reading the page

The page groups recorded adverse evidence by lowercased, trimmed **actual
envelope recipient**, not an original address in redirected-test metadata.
Related mailing links open existing Email History records. Unmatched SES events
remain visible, explicitly labelled as not yet linked to a mailing.

- Nonexistent: explicit SMTP 5.1.1 or SES NoEmail evidence.
- Other permanent: other explicit 5.x enhanced status codes, Permanent SES
  bounces, rejection/complaint/rendering failures, or explicit invalid syntax.
- Temporary: delivery delays, Transient bounces, 4.x enhanced status codes,
  mailbox-full or temporary diagnostics.
- Unclear: insufficient/ambiguous diagnostics, including a submission failure
  involving several envelope recipients or uncertain transport acceptance.

A bare 550 does not prove a nonexistent mailbox. Recipient feedback takes
precedence over a submission error at the same timestamp. Multiple outcomes
for one log/recipient count as one failed mailing attempt; unmatched feedback
uses the provider message ID. Historical failures remain visible even if later
mail succeeded or preferences were turned off. A delivery event alone, a pending
message or no feedback never creates an issue.

Search covers address, linked record name/type/ID, reason and related mailing.
Failure-type, inclusive UK date range and mailing-subject filters apply **before
grouping**: latest reason/date and failure counts refer to matching evidence.
Mailing options are subject strings; separate sends with identical subjects share
that filter, with individual log links in each row. Pagination is 25 addresses.
Queries load narrow failure fields and matching records in address chunks; they
do not read email bodies or scan successful messages. This uses the project's
existing in-memory admin filtering approach; revisit SQL aggregation if failure
history grows large enough to make it slow.

## Manual action and boundaries

Individual selection and select-all affect only the displayed page. The first
POST validates the CSRF token and a session/actor-bound page selection, then
shows the selected addresses and every affected Account/Person. The confirmation
is session-held, actor-bound, expires after 30 minutes and is consumed after
success. Confirmation requires an audit reason. GET/preview/cancel do not save.

Matching is by exact normalised stored email in `users` and `people`, including
archived records (labelled). It never follows ownership to turn off a different
address. Blank/nonmatching records are not modified. Before saving, records,
email addresses and flags are re-read under database locks; a changed match or
preference requires a fresh review. Only `general_email_opt_in`,
`ride_notice_opt_in`, `renewal_reminder_opt_in` and their normal `updated_at`
timestamp are saved, using the same linked-flag behaviour as account/Person
saving and unsubscribe. Already-off records add no misleading change audit.

Each changed record gets an `email_delivery_issues.preferences_off` audit event
in the existing `admin_audit_log`, retaining operator ID/name/email/role, time,
address, record type/ID/name, before/after flags and the operator's reason. The
shared `adminAuditLog` now supports an optional required-write mode: the table
is prepared before the transaction, and audit failure throws so **all** preference
changes and audits roll back. Existing callers keep their best-effort behaviour.
The existing Tech → Audit Log role restriction is unchanged.

Temporary and unclear failures are never selected or disabled automatically.
Changing preferences does not remove an issue. No automatic suppression,
archive/delete, address edits, onboarding changes, retry/resend or transport
settings changes are introduced. Pending campaign rows are not rewritten:
existing pre-send consent checks respect the new flags. Receipts, membership
confirmations, password resets and all other operational messages remain outside
campaign opt-ins and continue using their existing transport/logging behaviour.

## Validation

```
php scripts/tests/email_delivery_issues.php
php scripts/tests/email_delivery_issues.php --mysql
node scripts/tests/email_delivery_issues.cjs
php scripts/tests/email_preferences.php
php scripts/test_email_delivery.php
php scripts/test_email_delivery_status.php
php scripts/tests/admin_menu_dividers.php
```

The first uses an in-memory SQLite database. `--mysql` shadows every accessed
table with verified connection-local temporary tables. Both render synthetic
list/confirmation HTML under `/tmp/ildra-email-issues/` for the Chromium check.
The browser check uses desktop/mobile viewports and intercepted submissions.
Fixtures cover failure evidence/classification, redirects, unmatched SES events,
mailbox bounces, no inferred failures, deduplicated counts, filters/search/paging,
selection/confirmation, role/CSRF/impersonation, exact account/People matches,
changed-address guards, preference/audit atomicity and rollback, replay/no-op,
menu visibility and operational-versus-campaign consent. No real accounts,
preferences, onboarding data, audit records or emails are changed.

## Deployment and handover

1. Read [DEPLOYMENT.md](DEPLOYMENT.md). Back up the destination database,
   including email history/events, accounts/People, menu and audits, plus its
   usual source/private configuration. Keep all onboarding delivery evidence.
2. Commit and push reviewed reusable source on Dev. On the destination use
   `git pull --ff-only`; do not patch reusable PHP there. Deploy the helper,
   page/view and shared `admin_actions.php`/`admin_menu.php` together.
3. No new SQL migration is needed. Existing email logging/feedback and audit
   tables must be installed; older destinations without delivery tables need
   the already-documented `2026-11-17-email-delivery-status.sql` setup first.
4. Verify the PHP user can read new served files (normally `chmod 664`):
   `email_delivery_issues.php`, `admin/email_delivery_issues.php` and
   `views/admin_email_delivery_issues.php`. No upload folders are introduced.
5. Open the new menu page as an authorised operator. Inspect failure grouping,
   links/filters and current flags **without confirming any real bulk action**.
   No failures is a valid result. Check unauthorised access returns 403 and
   the menu is hidden. Confirm menu placement under the main Admin section;
   if the destination previously deleted/moved the item, review Menu explicitly.
6. Check aggregate event counts/types and feedback configuration presence on
   the destination without exposing private credentials. Acceptance/delivery on
   Dev does not establish the destination's current feedback connection. If
   mailbox-only bounces exist, report that gap and configure the existing route
   separately; do not disable anyone based on absent confirmation.

Rollback reverts source through the normal deployment workflow. No data/schema
rollback is needed for merely viewing the page. Any deliberate preference
changes persist and are traceable in audits; do not bulk re-enable them during
rollback. Live deployment and any real preference changes remain operator tasks.
