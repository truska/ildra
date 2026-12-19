# Campaign recipient failures and completion reports — 19 December 2026

Manual campaigns, all scheduled campaign types (including Weekly Ride Notice) and
reviewed onboarding invitation/reminder runs process the remaining valid recipients
when an individual recipient fails. All onboarding batches now use the durable
queue, including a single reviewed batch; the web action queues and redirects to
its run report, without sending from the web request.

## Recipient outcomes and campaign-wide stops

A recipient row records Sent, Skipped/unsubscribed, Failed, Uncertain or Needs
review with a reason and Email history reference. Invalid snapshot email addresses
are retained as problem rows instead of silently discarded. A changed onboarding
account/email is Needs review; a completed/declined account is Skipped. Neither
case discards the rest of the reviewed population. A successful submission means
transport acceptance, not inbox placement. Later SES feedback is separate evidence.

Explicit SMTP recipient rejection before DATA/final acceptance is Failed. A lost
or incomplete final DATA response is Uncertain. Configuration/connection/authentication
and common CC/BCC failures have campaign scope and pause delivery; no provider
fallback is attempted. A disconnect during QUIT after DATA acceptance remains Sent.
PHP mail rejection is a campaign-wide transport failure. Unknown exceptions after
entering a transport are conservatively Uncertain, never automatically retried.

Before each recipient the workers recheck the global switch, campaign approval or
onboarding actor/revision/environment/redirect pins, and sending configuration.
Campaign-wide changes/errors stop pending delivery. Weekly notices retain explicit
approval, active-template, duplicate-occurrence and historical-catch-up guards;
recipient failures no longer prevent later recipients/batches completing. A run
that had already started may finish its remaining pending recipients across midnight.

Claims persist before SMTP. With the source advisory lock held, a worker restart
can recover interrupted attempts from definite mail-log results or leave them
Uncertain; it continues the other pending recipients. Onboarding invitation IDs
are linked to queue items in the same transaction as invitation reservation, before
transport, so an interrupted attempt retains its evidence reference. No uncertain
row is selected automatically for delivery.

When no pending rows remain, a clean ordinary campaign is stored as sent (displayed
Completed), a clean onboarding run as completed, and either path uses
completed_with_errors if there are Failed, Uncertain or Needs review rows. Skips
caused by consent withdrawal or completed onboarding do not themselves make the
campaign an error. A four-total Sent/Skipped/Failed/Uncertain summary and separate
Needs review/Pending counts appear in the completion report.

## Reviewing and retrying

Open **Completion report / reviewed retries** from a campaign or onboarding run.
The report lists affected recipients and their reasons, with links to Email history;
show all and 50-row pagination retain access to the full population. Onboarding
reports remain Developer/Superadmin-only and use the destination migration gate.
Ordinary reports use the existing campaign administration roles. Opening reports
sends nothing. Every mutation uses session CSRF and the same endpoint role checks.

For uncertain results, review Email history/provider evidence and record either
Accepted (never resend) or Definitely not accepted, with an explicit checkbox and
written evidence. Known SMTP receipts, provider IDs or delivery feedback prevent
claiming non-acceptance or queueing a retry. A linked onboarding invitation cannot
be marked unaccepted if it was already sent/used. A rejected fresh invitation is
revoked; reviewed retries cannot reuse an old email's bearer link.

Select only Failed/Needs review rows and choose **Review selected unresolved
recipients for retry**. A 15-minute operator-bound preview shows current addresses;
written evidence and explicit approval create a **separate** campaign/onboarding
run containing only those rows. Successful/skipped/uncertain recipients are refused
server-side, even if posted manually. Source/recipient changes invalidate the
preview. Onboarding retries recheck current account/person eligibility, use the
current account email and create fresh invitation tokens; successful accounts
cannot be silently re-invited. Intentional reminders remain a separate existing
workflow, bound to their original unchanged email/credentials/link/expiry.

Retry audit links commit with the new campaign/run. Locking and persisted links
prevent duplicate retry batches from the same reviewed original rows across
repeated clicks or restarts. The report links to an already queued retry rather
than offering another selection. Immediately before retry transport the workers
also recheck original acceptance evidence, suppressing delivery if it has arrived
since review. Further unresolved attempts are reviewed from that retry's report.

For a campaign-wide pause, fix the configuration first. The ordinary report offers
an explicitly reviewed reapproval/resume of **pending only**. Onboarding run
controls can revalidate a paused/needs-review run before resuming pending rows;
changed revisions, environment or operator authority still block it. Failed and
uncertain rows are not automatically retried by Resume. Existing paused/review
runs are not silently reactivated merely by deployment.

## Durable manager notification

The terminal source state and a frozen completion payload commit together. A unique
(source_kind, source_id) key creates one notification record per campaign/run.
It contains the initial processing totals, affected recipients/reasons/history
references and an absolute report URL. Subsequent manual evidence decisions are
audited; the initial summary remains a historical snapshot. Retrying recipients
creates a separate report and completion, never reopens the successful recipients.

The existing cron calls the independent notification dispatcher after recipient
processing. It claims each pending notification durably before the transport and
records its mail-log ID, attempts, result and reason separately. Restart recovery
reuses definite acceptance evidence or leaves Uncertain; it never automatically
reissues an uncertain notification. A failed summary cannot restart recipient
delivery. Failed/uncertain summaries have separate reviewed retry controls, or an
acceptance-only review if provider evidence confirms delivery acceptance. Known
acceptance prevents a notification retry.

The destination is **Settings → Email → Manager email (campaign completion)**.
If blank, the legacy single Default CC address (formerly prefManagerEmail) is used.
An empty/invalid/multiple-address fallback becomes a notification configuration
failure for review; it does not pause/restart recipients. Summaries use the
campaign_completion delivery type (default routing unless overridden), suppress
normal default CC/BCC copies and retain the site's test redirect safeguards.
They are not sent from report GET requests or from the schema preparer. Ad hoc
limited/template tests remain test sends, separate from approved campaign runs.

## Additive schema and deployment

- `migrations/2026-12-19-campaign-completion.sql`: empty completion outbox and
  append-only delivery review tables, explicitly InnoDB.
- `migrations/2026-12-19-campaign-outcomes.sql`: append completed_with_errors to
  campaign state, uncertain/needs_review recipient states, last_error, widened
  migration run status and migration item mail-log/invitation references.
- Shared preparers apply/check these before processing and require InnoDB for the
  source, recipient, completion and review tables. No historical recipients are
  reset, imported, retried or emailed and no historical manager summaries are
  backfilled. Existing approvals, delivery evidence and private configuration stay.

Make/test/commit/push on development. Before live deployment, read DEPLOYMENT.md
and take a destination database/source/private-config backup. Verify a clean live
checkout and deploy the reviewed commit with **git pull --ff-only**. Stop if the
checkout diverges; reusable fixes belong on development, never directly on live.
All changed source and both SQL files must travel together. New served files should
be mode 664 and readable by PHP. No upload directories or external dependencies.

The CLI-only schema command is read-only by default:

```
php scripts/prepare_campaign_reporting.php
```

After the backup, use the exact root/database reported there:

```
php scripts/prepare_campaign_reporting.php --apply \
  --expect-root='<reported physical root>' --expect-db='<reported database>' \
  --confirm='PREPARE CAMPAIGN REPORTING'
```

Then rerun check-only and inspect the manager email configuration (without changing
private credentials or redirect mode), report routes and worker syntax. This command
never invokes a worker, sends an email, starts a run, enrolls accounts or changes
recipient states. **Do not run cron/email_campaigns.php, send a real campaign/test,
or retry/approve live recipients/notifications as a smoke test.** Keep existing
paused/needs-review runs unchanged until an operator reviews them. Preserve the
existing five-minute cron/Jailkit root mapping; no new cron job is needed.

A source rollback must keep sending paused and preserve the new status/evidence
rows. Do not remove claims, outbox records or review links to make old code send.

## Verification on development

- `php scripts/tests/campaign_resilience.php /tmp/ildra-campaign-resilience.html`:
  temporary tables and simulated recipient/manager transports. Mixed outcomes,
  continuation, interrupted claims, campaign-wide stops and approval withdrawal,
  durable completion/manager claims, notification-only retries, reviewed recipient
  retries, new onboarding email/tokens and later original acceptance suppression.
- `node scripts/tests/campaign_resilience.cjs /tmp/ildra-campaign-resilience.html`:
  actual report markup on desktop/mobile, totals, history links, safe retry selection,
  required evidence/confirmation and overflow. All requests/submissions intercepted.
- `php scripts/tests/weekly_ride_notice.php`,
  `php scripts/tests/migration_mail_queue.php`,
  `php scripts/tests/onboarding_reminders.php`: existing approval, batching,
  environment, reminder identity and migration regressions with simulated delivery.
- `php scripts/test_email_delivery.php` and
  `php scripts/test_email_delivery_status.php --smtp`: offline routing/settings,
  copies/manager suppression, explicit rejection scope and a loopback fake SMTP
  server for accepted/rejected/uncertain DATA outcomes and post-acceptance disconnect.
- `php scripts/tests/campaign_sections.php`,
  `php scripts/tests/campaign_navigation.php`: status grouping and safe navigation.

No live recipient/manager messages are sent by these tests. The application's real
SMTP credentials are never used by the simulated send callbacks.
