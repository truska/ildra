# Manual logbook requests

Admin → Horses has **Request Logbooks** on the right of the Registered horses
heading. Developer, Superadmin, Admin and Manager can use the page; direct URLs
and confirmation actions enforce the same access as the Horses page.

## Using the tool

1. Review the unrequested list and select the purchases to include.
2. **Display Report** opens an A4 portrait-width report for screenshots (190mm content width,
   allowing 10mm print margins). Columns size to their contents and longer details
   wrap within that width. Print / Save PDF also uses A4 portrait. This does not
   mark anything Requested or send an email. It captures the selected report in
   the operator's session for two hours (up to ten open reports per session).
3. Screenshot the report or use **Print / Save PDF**, then send your copy manually.
4. Choose **Confirm Requested**, then **Yes, mark Requested** only after you have
   successfully captured, printed or sent the report. Printing/cancelling opens
   the confirmation question where the browser supports `afterprint`; it never
   submits automatically. **Not yet** leaves everything unrequested.
5. Confirmation saves an immutable numbered request. Its purchases disappear
   from subsequent unrequested lists. **Previous requests → View / Reprint** opens
   that same report for copying again, without requeueing or making another request.

A failed/cancelled print or abandoned report therefore loses nothing. If a copy
needs to be sent again, use its saved request rather than resetting its purchases.
The site does not send email or automatically generate/email a PDF in this version;
the browser print dialog can save a PDF. Requested records manual confirmation,
not proof of email delivery, printing or physical logbook despatch.

## Report details

The columns follow the old screenshot with compact headings: Year, Type (New /
Renewal), Horse name, Qualification, Birth Year, Sex (M = Mare, S = Stallion, G = Gelding), Height (cm), Colour, Passport Number, Owner name,
Email. The old Age column contained birth years; the new label makes this explicit.
Owner name shows the horse's recorded owner, with the registered account holder's
name beneath only when different (ignoring case and repeated spaces). If the horse
has no recorded owner name, the account holder is shown once. Email comes from the
registered owner account, not a shared user, rider or guessed Person record. Missing details show a dash. Unclassified older
purchases show Not recorded. New/Renewal remains the purchase-time classification.
The saved report retains the exact details confirmed, even if a horse, lookup or
owner account is changed later.

## Which purchases appear

The queue uses individual `horse_logbook_purchases.id` values, not a last-run date.
All dated purchases with stored status active, pending or expired are eligible,
including earlier years. Archived horses and system horse 1 are excluded.
Imported entitlements with NULL purchased_at are history, not dated purchases,
and are excluded. Unselected purchases stay in the queue. Purchases made after a
report was displayed remain for the next report.

On first use, earlier purchases already handled outside this tool may appear.
Review them manually before confirming; there is no historical despatch backfill.
Dates are displayed for saved requests, but do not decide whether a purchase has
already been requested. No historical purchase records or classification data
are rewritten by this feature.

## Storage and safeguards

`migrations/2026-12-19-logbook-requests.sql` adds InnoDB tables
`horse_logbook_requests` (operator, confirmation time, unique preview key) and
`horse_logbook_request_items` (purchase/horse/owner references and JSON snapshot).
Each purchase ID has a unique constraint in the items table. Schema preparation
runs before the request transaction and checks that participating tables use
InnoDB. No request fields are added to checkout, so existing purchase writes are
unchanged. The purchase-kind migration from the earlier release is also required.

Confirmation uses a session-bound CSRF token and an operator-bound expiring report
key. Selected report IDs come from the saved server-side preview. Current details
and eligibility are rechecked under row locks and compared with the displayed
snapshot. Stale details or an overlapping request reject the whole batch;
transaction failure leaves no partial requests. Concurrent identical clicks reuse
the same batch; another preview cannot request its purchases again. Saved request
views and printing are read-only. There is no reset/delete/resend-email operation.

## Development and rollout

Reusable source changes originate on development and are pulled into the other
environment after commit. Read DEPLOYMENT.md, back up the destination database and
source, then pull the reviewed commit with `git pull --ff-only`. The shared helper
prepares the two new tables automatically on page access; the SQL file is the
manual equivalent. Ensure new public PHP files are readable (normally 664).
Opening the list is safe; do not confirm real purchases as a deployment test.
Historical New/Renewal data fixes remain a separate backed-up live data task.

Validation:

- `php scripts/tests/logbook_requests.php /tmp/ildra-logbook-request-review` uses
  empty temporary tables, actual page POST handlers and synthetic purchases;
  covers roles, selection, displayed details, CSRF, expiry, explicit confirmation,
  rollback, repeated/overlapping requests, stale edits and immutable reports.
- `node scripts/tests/logbook_requests.cjs /tmp/ildra-logbook-request-review` checks
  desktop/mobile selection, print cancellation, screenshot confirmation,
  required columns, saved reprints and print/PDF layout with all network blocked.
  Uses the existing pinned Bootstrap assets in `/tmp`.
- `php scripts/tests/logbook_requests_concurrency.php` uses independent processes
  and disposable synthetic tables to verify simultaneous identical and competing
  confirmations. Fixture tables are removed in finally.
- `php scripts/tests/horse_purchase_kind.php` covers the actual Horses controller,
  including the owner-name and year-dropdown changes carried with this feature.

No real purchases, requests, emails or external provider calls are made by tests.

The Horses admin Owner column uses the same recorded-owner/account-name display.
Its dropdown continues to filter by registered account ID and list account names.

The main Horses table also shows Sex immediately after Colour, with full labels,
sorting and a sex dropdown filter. The screenshot report uses the compact codes.
