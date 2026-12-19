# Weekly Ride Notice scheduling and recovery

Implemented on development on 11 December 2026. Development and live use the
same code and workflow; no environment-specific restriction is added. Existing
email transport/routing, testing redirect, consent/unsubscribe preferences and
global automatic sending settings remain authoritative.

## Normal automatic operation

`cron/email_campaigns.php` runs every five minutes. An active Weekly Ride Notice
template supplies content for the next **future Monday at 09:30 Europe/London**.
New occurrences are Scheduled and approved automatically; there is no weekly
operator approval. Calendar calculations use Europe/London, so the local time
remains 09:30 across GMT/BST changes. Events/content and consent-checked recipients
are refreshed/prepared when delivery starts. Viewing Admin does not create or
send an occurrence.

The global `campaign_live_sending_enabled` switch must be enabled. The linked
Weekly Ride Notice template must still be active when each batch runs. Turning
either off prevents sending, without changing the occurrence's saved approval.
The existing testing redirect and transport-specific routing still apply.

The scheduler only creates future occurrences, never a backfill. Weekly delivery
refuses unstarted occurrences scheduled on an earlier UK calendar date. Those
historical rows are excluded from the due queue and are not changed or deleted.
As of 19 December, an already-started Sending occurrence continues its frozen
pending batches across midnight; no already-attempted recipient is automatically
resent. See CAMPAIGN_COMPLETION.md for the shared recipient-error/reporting rules.

## Admin campaign sections

Automatic campaigns has three sections: **Pending sends** (Draft, Scheduled,
Sending and Paused, including items needing attention), **Completed sends**
(Completed, Completed with errors, Cancelled and Failed, 25 per page, newest first), and **Automation setup**.
Pending occurrences are ordered by scheduled time, earliest first. Opening an
occurrence preserves its section and completed-history page for Back navigation;
template editing from setup returns to setup. These are display filters only:
no campaign status, delivery evidence, scheduling or recipients are changed.
Offline coverage: `php scripts/tests/campaign_sections.php` uses an in-memory
synthetic SQLite database to check grouping, pagination, setup isolation and
return navigation, without mail or private configuration.

## Existing future Draft or unapproved occurrence

A Draft record does not distinguish cleanup from an intentional decision. The
scheduler therefore preserves it, and Admin calls it **Needs attention** with
an explanation rather than silently reapproving it. Open it under Email →
Automatic campaigns. Admin, Superadmin or Developer may use **Recover future
occurrence** after explicitly checking the date/time and confirming no previous
activity. Recovery is protected by the campaign CSRF token, database locks and
a transaction; the date/time and eligibility are rechecked when submitted.

Recovery accepts only a single future Monday 09:30 occurrence whose linked
template is active, with Draft status or Scheduled status without approval.
Every campaign delivery counter must be zero; started/completed timestamps,
all recipient rows and linked production Email history must be absent. Known
campaign test/limited-test logs do not count as production delivery. The
administrator's approval ID/time are saved. It sets Scheduled/approved only:
no sending worker, recipient preparation or email delivery runs in this action.
The global sending switch is unchanged and remains visible in Admin.

Paused/cancelled/sent/failed occurrences are never recovered by this action.
Explicit Pause/Cancel controls preserve recipients, logs and counters and apply
to this occurrence only; subsequent weeks remain automatic. A changed date,
existing duplicate or any delivery activity requires review rather than guessing.
There is no automatic reconstruction of cleared counters. Cleared historical
counters do **not** prove no email was sent; verify backups and Email history.
Do not delete onboarding Email history: outstanding invitation reminders use it.

## Overlap and uncertain delivery

The cron file lock is retained. Database advisory locks, scoped to the database,
serialize occurrence creation across connections/hosts and serialize processing
and recovery of each campaign. All supported weekly-creation paths use the same
creation lock; existing occurrences of any status reserve their scheduled time.
Existing duplicates are detected and all delivery/recovery for that time is
blocked without deleting either record. No unique-index migration or automatic
deduplication of historical data is performed.

Each pending recipient is atomically claimed as `sending` and its attempt count
incremented **before** transport. A crash or ambiguous exception leaves that
claim as evidence. As of 19 December, individual failed/uncertain recipients remain
for Email history review while later valid pending recipients continue. The
campaign finishes Completed with errors where needed. Attempted recipients are
never reset or the audience resnapshotted as recovery. Configuration/approval
failures still pause delivery. Consent is checked again before sending.
Recipient-to-log matching uses an
exact JSON recipient ID, preventing ID-prefix matches under concurrent sends.

## Validation on development

```bash
mkdir -p /tmp/ildra-weekly-notice-review
php scripts/tests/weekly_ride_notice.php /tmp/ildra-weekly-notice-review
node scripts/tests/weekly_ride_notice.cjs /tmp/ildra-weekly-notice-review
php scripts/test_email_delivery.php
php scripts/test_email_delivery_status.php
php scripts/test_campaign_urls.php
php scripts/tests/email_preferences.php
php scripts/tests/campaign_navigation.php
```

The PHP weekly test shadows all accessed application tables with verified,
empty connection-local temporary tables, uses synthetic recipients, simulates
mail transport and tests advisory locks against a second database connection.
It covers automatic approval/sending, explicit Draft/unapproved recovery,
permission/CSRF/confirmation, inactive/global switches, pauses/cancellations,
retained recipient/log evidence, partial batches and consent withdrawal,
failed/uncertain outcomes, old missed occurrences, repeated/overlapping execution,
pre-existing duplicates and the UK DST transitions. Browser checks use synthetic
HTML and intercepted submissions on desktop/mobile. No worker is run against
real campaign records and no real emails are sent.

## Deployment and the 14 December 2026 occurrence

For the current 19 December reporting release, use CAMPAIGN_COMPLETION.md and its
additive schema checklist. The following is the earlier 11 December release and
historical occurrence procedure; do not recover a now-past occurrence.


This release requires **no SQL/schema migration** or settings changes. Back up
the destination database and usual source/private configuration, then deploy the
pushed development commit using `git pull --ff-only`. Deploy `email_campaigns.php`,
`admin/campaigns.php` and `views/admin_weekly_ride_notice_status.php` together.
Verify served PHP readability (normally 664). Do not patch shared source on live.

After deployment, back up/recheck the target again before recovery. Identify it
by type and scheduled time, **not just live ID #7**. A read-only identification
query (in the destination website database) is:

```sql
SELECT id, campaign_type, scheduled_at, status, live_send_approved,
       recipient_count, sent_count, failed_count, opened_count,
       started_at, completed_at, template_id
FROM email_campaigns
WHERE campaign_type = 'weekly_ride_notice'
  AND scheduled_at = '2026-12-14 09:30:00';
```

Require exactly one matching future row. Save a private before-image of that
row, its recipient rows and linked Email history; verify the full destination
backup also preserves onboarding history. Open that occurrence in Admin and
check the recovery explanation/evidence, linked template activity and global
automatic sending. If it has no prior recipient/delivery activity, use the
confirmed **Recover future occurrence** workflow for this one time only.
Recheck Scheduled, approved, template active and global sending enabled. Check
zero recipients and unchanged delivery counters: they are prepared at send time.
Do not change the global switch or template merely to make these checks pass.
If the occurrence is no longer future, do not recover it or reschedule it as a
catch-up. Any conflicting evidence, duplicate or changed state needs review.

Do **not** run `cron/email_campaigns.php`, `processDueEmailCampaigns()` or a batch
worker as deployment verification, and do not send the notice early. Viewing
status or recovering a future occurrence sends no email. Historical campaign
cleanup remains a separate task.
