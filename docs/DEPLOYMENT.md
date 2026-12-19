# Deployment checklist

## Ride Notice advertising link (16 November 2026)

Deploy the account preference destination from development before updating the
advertising link. After a destination database backup, preview and apply
`migrations/2026-11-16-ride-notice-advert-link.sql`. It targets only adverts
named/titled Rider Email Notifications, replaces their Mailchimp destination
with `/account?view=people&email_preferences=ride_notice`, and opens the account
in the same tab. No opt-in data is changed. Development has no matching advert;
check the preview on the destination rather than assuming an affected row.

Verify signed-out sign-in and signed-in access. A unique active, owned person
matching the account's first/last name opens for editing with focus on the Ride
Notice checkbox. Ambiguous/unmatched records show the People list with guidance;
linked/shared people are never auto-selected. Saving remains an explicit action.

## Legacy opening balances (credits and debits)

After an environment database backup, deploy the development commits with `git pull --ff-only`. Apply `migrations/2026-10-23-legacy-opening-balances.sql` to that environment's website database, or open **Legacy Opening Balances** as a finance administrator: the page applies that same idempotent table setup. The schema adds a pending-balance register, import batches and email-ownership confirmations. It does not modify user accounts or balances. Keep source-code fixes on development; destination environments receive only deployment and environment-specific data operations.

Copy the approved CSV privately to `../private/source-data/ildra-credits.csv` on the destination. It must have semicolon-delimited `id;email;name;balance` columns. Review the complete preview on **Legacy Opening Balances**, confirm the sign convention, and use **Import reviewed opening balances** only after the backup and review. Original negative balances become positive GBP credit; original positive balances become debit. The supplied development sample has 41 rows: £803 credit, £51 debit, net £752 credit. Do not treat this sample as a production cutover snapshot without obtaining a final approved export. Keep the original unchanged; use separate synthetic fixtures for tests.

Check readability as the destination PHP user: it needs read access to this one CSV and the migration SQL file, and traversal of their parent folders. Preserve the private source folder's restrictions; do not grant directory listing or inherited access to other uploads. Development uses a named ACL for web7 granting traversal only on `private/source-data` and `web/migrations`, and read-only access to the specific CSV and new SQL file. ACLs are environment-specific and are not preserved by Git. New PHP/view files use mode 664. Development's HTTP check confirmed the CSV is readable but not writable by PHP and the source directory cannot be listed.

Importing creates pending records only. Source system plus source ID identify each balance; repeat imports are unchanged and changed values for an existing source record are rejected without a partial import. Duplicate emails/IDs or malformed money values reject the file. The reviewed file hash is checked again when submitting the import. The original addresses and names remain private and are not committed to Git.

The check runs at normal password/authenticator/magic-link login, and is repeated before checkout calculates amounts. Signup itself does not send a migration email or allocate balances. For a matching pending balance, the account page requests email ownership confirmation using a one-time, account-and-email-bound link valid for 24 hours. The user must sign in to the same account; changing the email, using another account, expired links and replayed tokens cannot claim balances. Approved link origins cover development, staging and the live ILDRA domain (plus localhost for tests). Account impersonation cannot claim a user's balance. Existing signed-in accounts imported later are caught by the checkout fallback, with their basket retained.

After confirmation, each balance is allocated once, atomically with its `manual_credit` or `manual_debit` ledger transaction and the account-balance update. A debit reduces existing credit and is carried into the normal checkout amount due. Missing confirmation blocks checkout when there is a matching pending balance. Pending verification and allocation failures leave the balance for retry or administrator review. No Stripe payout or new Stripe receipt is created by an opening balance.

The admin register shows every pending/allocated balance, its original email/name, credit/debit amount, recipient, allocating administrator or verified-email method, date and finance transaction. Admin/Superadmin/Developer roles may view it; imports and manual allocations also require `finance.adjust_balance`. Manual allocation can select a different active account after ownership has been checked. Already allocated balances cannot be assigned again or moved to another account through this page. If a correction is needed, preserve the audit trail and use the normal controlled finance adjustment process.

The recipient sees a popup listing the transferred credit/debit on their next account visit. Acknowledgement is recorded for that recipient and those rows only; unacknowledged notices persist. Test-data reset includes these migration records and confirmations alongside finance records, so a reset requires reimporting the pending register; the private CSV is retained. Do not use the reset tool on real balances.

Verify in the destination with synthetic/test data: mixed-case email matching, a credit, a debit, an already registered account, a changed email, manual allocation to a different active account, replayed imports/claims, popup acknowledgement and checkout totals. Perform cutover before opening checkout so no pre-migration Stripe Checkout sessions remain outstanding. No production source CSV or real account balance is imported by automated tests:

```bash
php scripts/test_legacy_balances.php
node scripts/tests/legacy_balances.cjs
```

The PHP test redirects table setup into session-only MariaDB temporary tables, uses synthetic addresses, and sends no email. Browser checks use fixture HTML only. A signed-in confirmation email and checkout smoke test remains a destination verification step.

## Stripe Fulfilment

All collection tools now live at **Stripe Fulfilment** (`admin/stripe_fulfilment.php`), with its own admin menu entry. Its three collection tabs are **Events**, **Memberships & Logbooks**, and **Miscellaneous**; **Reconciliation** contains missing fees, unallocated receipts and a read-only recent Stripe activity comparison. Finance retains the transaction ledger, entry revenue report, account credits/balances and Payment Request creation/tracking. Old Finance Events/Memberships links redirect to the new page, and existing open collection forms are handled there.

No new schema migration or upload folders are required. After backing up the destination, pull the development commits with `git pull --ff-only`. Menu defaults insert the new system link on the next normal admin load without overwriting existing menu customizations. Default page access is Admin/Superadmin/Developer; collection and fee reconciliation use the existing `finance.create_payout` action permission. Collections support matching live/test secret or restricted keys across all three groups; follow [the live collections release](LAUNCH_REDIRECTS_AND_COLLECTIONS.md) for mode verification and real-money confirmation.

Paid Payment Requests with an event/entry link increase that event's collectible receipts; requests without an event link go into Miscellaneous by payment transaction month in Europe/London. They are never also placed in Memberships & Logbooks. Mixed checkout receipts and fees are split in pennies across every event and product group, conserving the total exactly. Missing fees, duplicate receipt references and ambiguous refunds block affected collections. Existing event payouts continue to reduce their event balance; Refresh status can check these payouts without creating a new payout.

New Payment Request completions retrieve fee metadata when available. A browser return and webhook arriving together lock the request and atomically save one ledger receipt plus its paid state. Amount and currency must match the request. When fees are unavailable, the receipt is still recorded with an unknown fee and can be completed later using **Reconciliation → Retrieve Stripe fee**. Existing paid requests can use the same fee-retrieval action; do not assume their missing fees are zero. A failed receipt save returns a webhook error so Stripe can retry.

Reconciliation's activity check reads the latest 100 Stripe balance transactions and compares charge/payout/refund references with the local ledger. Unmatched entries, Dashboard payouts, disputes and other adjustments require review; this comparison does not automatically import them or constitute a full historical reconciliation. It does not move money. Fees must match the original receipt's amount, currency and Stripe mode before they are saved. Stripe references: [expanded responses](https://docs.stripe.com/api/expanding_objects), [balance transactions](https://docs.stripe.com/api/balance_transactions/list), [idempotent requests](https://docs.stripe.com/api/idempotent_requests).

Verify all three collection tabs, the menu link and role restrictions, a linked and an unlinked Payment Request, fee retrieval for an older paid request, partial collections, failure/status refresh, prior collection history and the old Finance redirects. Check event entry detail still opens and includes Payment Request receipts. Read-only signed-in verification remains required on the destination; development's automated tests mock Stripe and make no payouts. Do not create a live payout merely to verify deployment.

```bash
php scripts/test_stripe_fulfilment.php
php scripts/test_stripe_fulfilment.php --mysql
php scripts/tests/misc_payment_receipts.php
node scripts/tests/finance_monthly.cjs
```

MariaDB tests use session-only temporary tables; no persistent test receipts or payouts are created.

## Monthly Memberships & Logbooks collections

Stripe Fulfilment has a **Memberships & Logbooks** tab. Months follow the original `payment_stripe` transaction timestamp converted to Europe/London, never the membership/logbook product year. Membership and logbook receipts share one monthly balance, with separate subtotals. Booking items allocated to events remain in the Events report. Mixed-basket payments and Stripe fees are allocated proportionally in pennies. Internal checkout debits, simulated payments and credit-only purchases do not create collectible Stripe funds.

No migration or new upload directories are required. After the normal environment backup, pull the committed source with `git pull --ff-only`. Existing `finance_transactions` store monthly payouts with `metadata.collection_scope=memberships_logbooks` and `metadata.collection_month=YYYY-MM`. These payouts appear with their month in the main Finance transaction list and are not event payouts. Collection uses the existing `finance.create_payout` permission and remains restricted to Stripe test keys; no live-money collection has been enabled.

Verify a December payment for a following-year product appears under December. Check a mixed membership/logbook/event booking, fees, a partial collection, its remaining balance, a second collection, and the month detail's transaction and collection history. Fully collected months are hidden by default; **Include fully collected months** restores them. Older months can still be collected. Later linked refunds/credits reduce the original payment month, and a negative balance remains visible as a shortfall. Refunds must identify a booking item or an unambiguous original booking; refunds involving multiple possible payments block collection pending reconciliation. Unallocated standalone account adjustments are not guessed into a month. Missing Stripe fees also block collection rather than assuming zero.

The Collect dialog checks Stripe's available card balance; the POST checks it and the monthly remaining balance again under a database advisory lock. Each request reserves its amount in the ledger before calling Stripe. Pending/paid payouts count as collected; a failed/cancelled payout releases its balance when **Refresh status** confirms that result. For a timeout or uncertain result, the amount stays reserved: use **Confirm collection** in that month's history to retry with the persisted Stripe idempotency key and original parameters. Unconfirmed requests older than 23 hours require reconciliation against Stripe before any manual correction; do not resend them with a new key or delete their reservation without checking Stripe. This avoids duplicate payouts after Stripe's documented idempotency retention period. See [Stripe's idempotency guidance](https://docs.stripe.com/api/idempotent_requests).

Development verification (mocked Stripe responses; no external payouts):

```bash
php scripts/test_finance_monthly.php
php scripts/test_finance_monthly.php --mysql
node scripts/tests/finance_monthly.cjs
```

The default PHP test uses PDO SQLite; `--mysql` uses session-only temporary tables in the configured development CLI database. The browser test requires Playwright/Chromium and uses generated fixture HTML and mocked balance responses. A signed-in end-to-end Stripe test collection remains a deployment verification step.

## Event-linked account adjustments

The event finance detail and summary include both `manual_credit` and `manual_debit` adjustments linked by `metadata.event_id`. The signed amount controls their effect: a positive account credit reduces event revenue; a negative credit reversal restores it. Existing records with contradictory type labels, including T-77 (positive £2, `manual_debit`, event 36), require no database correction. Refund transactions retain their existing absolute-value treatment. New adjustments normalize manual type labels to the selected direction.

Pull the committed source with `git pull --ff-only` using the usual environment backup procedure; no migration or Stripe operation is required. Clear finance page filters and verify T-77 appears under event 36 with a -£2 event movement, zero Stripe fee, and the account holder's name. Confirm the event list and detail agree on refunds/credits and revenue. Run `php scripts/test_finance_event_adjustments.php` on development (requires PDO SQLite).

## Retire the test-data reset tool at launch

After the final agreed pre-launch cleanup, remove the test-data reset tool from production before accepting real memberships or payments. Remove `admin/testing_reset.php`, its shared `testing_reset.php` implementation, and its admin navigation entry through a source change made and committed on development, then deploy that change. Keep private reset backups outside the web root. Verify that the production reset URL is no longer accessible.

## Ride Report gallery storage

Git carries the gallery directory skeleton, but Git does not preserve the writable directory permissions required by PHP. Before enabling Ride Report galleries, resolve and verify the live web root, then create `filestore/images/news/{original,lg,md,sm,xs}` and apply the live server's shared-write policy.

```bash
ILDRA_WEB_ROOT=/absolute/path/to/live/web
mkdir -p "$ILDRA_WEB_ROOT/filestore/images/news/"{original,lg,md,sm,xs}
chmod 2777 "$ILDRA_WEB_ROOT/filestore/images/news" "$ILDRA_WEB_ROOT/filestore/images/news/"{original,lg,md,sm,xs}
ls -ld "$ILDRA_WEB_ROOT/filestore/images/news" "$ILDRA_WEB_ROOT/filestore/images/news/"{original,lg,md,sm,xs}
for size in original lg md sm xs; do
  test -w "$ILDRA_WEB_ROOT/filestore/images/news/$size" || exit 1
done
```

If the live server uses a more restrictive web-user ACL policy, apply that equivalent ACL instead. Finally, upload multiple images through a Ride Report's **Ride Gallery** screen and confirm every generated size is created.

## Multiple Manual and Super announcements

After backing up the live database and pulling the development source with `git pull --ff-only`, run from the live web root:

```bash
php scripts/migrate_announcements.php
```

This creates the shared `announcements` table and copies the existing Manual and Super notices from `site_settings`. It is safe to rerun: previously imported notices are not overwritten. Use this PHP command rather than applying only the table SQL, which does not import existing content. The management page also runs this idempotent setup when first opened. No new image upload directories are required; announcements continue to use the asset library.

Verify both tabs under Announcements, the imported HTML/images/colours/dates, and the public Manual bar and Super dialog. Enabled notices with inclusive Europe/London dates qualify; within each type, lowest display order wins, then latest start date, then newest ID. Manual and Super may display together. Automatic event notices retain their existing rules. Super dismissals are independent for new records; existing imported notices retain their previous dismissal token.


## Horse registration, logbooks and receipt/header updates (22 October 2026)

Deploy the committed development source with `git pull --ff-only` after backing up the live database. Before accepting registrations, run these migrations against that environment's database, in this order:

1. `migrations/2026-10-22-horse-registration.sql`
2. `migrations/2026-10-22-third-party-events.sql`

Both migrations are safe to rerun on this deployment's MariaDB database. They add nullable `horses.owner_name VARCHAR(255)` and `events.external_entry_url VARCHAR(2048)` columns, and insert the **None** and **Other** horse qualification choices without changing existing IDs. There are no column removals or destructive updates. Existing date-of-birth, passport-issuer and vaccination values remain stored even though those inputs are no longer displayed in the new horse forms. Existing horses with no owner name need that value entered when their full details are next saved; do not infer horse ownership from the account holder.

Verify the schema and qualification choices after applying the migrations:

```sql
SHOW COLUMNS FROM horses LIKE 'owner_name';
SHOW COLUMNS FROM events LIKE 'external_entry_url';
SELECT id, name FROM horse_qualifications WHERE name IN ('None', 'Other');
```

The application also performs these additive upgrades on first use, but explicitly applying and checking the migrations makes the live rollout predictable. No database changes are needed for the receipt labels or yellow Membership/Logbooks heading buttons. These migrations do not copy development accounts, purchases, horses, events or images to live.

Check Add Horse with name only, the Yes/No logbook choice, full mandatory logbook/Edit Horse details, owner-name persistence, and the normal basket route. Check the new total wording in both HTML and plain-text receipt previews without sending test messages to real users. Confirm heading buttons use the shared yellow style and remain absent when the title banner is hidden.

## 3rd Party Events

Pull the development source before enabling the new Events tab. The event loader adds the nullable `events.external_entry_url` column on first use; `migrations/2026-10-22-third-party-events.sql` provides the equivalent explicit migration. Back up the database before applying schema changes in another environment.

Third-party event images reuse `filestore/images/events/{original,lg,sm,xs}`. Verify these live directories exist, follow the environment's shared-write policy, and accept an image upload from **Events → 3rd Party Events**. Check that a published item appears in calendar date order, its entry button opens the external organiser's website in a new tab, and no ILDRA entry form is displayed. Draft items must remain hidden from visitors.

## Stripe webhook addresses for development, staging and live

Checkout return URLs already follow the hostname used for that environment. **Finance → Payment requests → Stripe webhook setup for this site** also generates the webhook address from the current hostname, using its public standard HTTPS address rather than a local forwarded browser port.

Register the corresponding explicit URL in Stripe; Stripe does not discover a changed hostname from deployed PHP:

| Environment | Webhook URL | Stripe mode |
| --- | --- | --- |
| Development | `https://dev-ildra.witecanvas.com/stripe_misc_webhook.php` | Test |
| Staging | `https://ildra.witecanvas.com/stripe_misc_webhook.php` | Test |
| Live | `https://enduranceridingireland.com/stripe_misc_webhook.php` | Live |

Use `checkout.session.completed` snapshot events. Each environment must have the appropriate Stripe API keys and that endpoint's matching `webhook_secret` in its private Stripe configuration. Keep secrets out of Git. The endpoint handler itself contains no hard-coded hostname. Registering an additional endpoint produces a different signing secret; changing only an existing endpoint's URL preserves its existing secret.

On 22 October 2026, the existing ILDRA test endpoint's incorrect `ildra-witecanvas.com` URL was corrected to `ildra.witecanvas.com`. Its subscription and enabled status were retained; live-mode configuration was not changed. In Stripe's test Dashboard, resend a failed delivery and verify a `2xx` response and that the corresponding miscellaneous payment request is recorded once. An unsigned browser or HEAD request returning `400 Invalid signature` is expected and establishes reachability only, not successful signature verification or payment processing.

When launching the final domain, configure and verify the live-mode endpoint separately. Do not resend live-mode payments into development or staging, or route test payments to the live database. No database migration is needed for these URL changes.

## Screen Guidance (extended Account Help editor)

The existing `/admin/account_intros.php` page is now labelled **Screen Guidance**. It keeps the same permissions, menu identity and `account_intro_modals` records. The first phase groups existing popups into Accounts, Horses & Logbooks, and Email Consent, and adds editable Add/Edit Horse introductions, the saved-horse confirmation, the full logbook form introduction, and the About logbooks panel. Other audited guidance can be added to this same editor later.

No schema change or separate SQL migration is required. After backing up and pulling the development source with `git pull --ff-only`, open this signed-in admin page in the destination environment. Missing defaults are inserted without overwriting any existing guidance. This browser route uses the environment's normal web database configuration, avoiding the older CLI/local-database configuration issue.

Check that the existing People/Horses/Shares/My Account and consent popups retain their previous text and visibility. Under **Horses & Logbooks**, edit About logbooks and confirm it appears beside the choice after creating a horse. Check Add/Edit Horse and the full logbook form too. Each expanded item has its own Save button. Saving an item must not change any other item's text or visibility, and should return to the same tab with that item expanded. Turning off About logbooks hides its panel and lets the left-hand content use the full width. Prices, form validation, eligibility and the purchase flow are unchanged. Product descriptions remain managed under Memberships; they are not duplicated in Screen Guidance.

## Purchasing maintenance switch

Deploy the committed development source using the normal database backup and `git pull --ff-only` procedure. No schema migration or upload folders are required. Purchasing remains enabled by default; deploying this change does not activate maintenance.

Under **Settings → Purchasing**, Admin, Superadmin or Developer can enable **Pause Purchasing** and edit its plain-text public announcement. The announcement displays across public pages while paused. Users below Admin (including Manager and Organiser) and guests cannot start basket checkout or follow the website's miscellaneous payment-request links. Credit-only and zero-cost basket checkouts are blocked too. Admin, Superadmin and Developer retain checkout access; impersonation uses the impersonated user's role.

Basket expiry uses an active-time clock which excludes maintenance intervals. Existing saved baskets, new baskets added during a pause and offline baskets retain their remaining active time. Timers pause for administrators too. Refresh an already open basket after maintenance to resume its countdown. Older browser countdowns cannot expire a basket before the server's active-time deadline. Pausing does not restore baskets that expired before maintenance. Basket preservation is not a capacity reservation or a guarantee that event conditions or prices remain unchanged; the existing checkout validations continue to apply.

New and reminder payment-request emails link through `misc_payment.php`, which checks the switch before redirecting to Stripe. Already emailed direct Stripe URLs and Stripe sessions already open remain usable until Stripe expires them. This switch does not revoke hosted Stripe sessions, stop existing payments being recorded, suspend webhooks, freeze automatic opening-balance allocation, or disable administrator finance operations. Before changing Stripe keys/mode, review and expire or wait for outstanding sessions in the original Stripe mode, and reconcile completed payments. Do not use the pause switch as evidence that no payments are in flight.

Check as User, Manager, Organiser and Admin: direct GET/POST checkout, credit/free checkout, payment-request links, announcement escaping, and pause/resume of an existing basket across logout/revisit and repeated pauses. Check that already-paid completion callbacks still record receipts. No automated test sends email or calls Stripe:

```bash
php scripts/test_purchasing_pause.php
php scripts/test_purchasing_pause.php --mysql
```

The MySQL test shadows the settings and basket tables with session-only temporary tables; it changes no persistent settings or baskets. Basket timestamps now exclude the cumulative paused seconds in `site_settings`. If rolling back this implementation after maintenance has been used, first resume purchasing and translate saved basket timestamps back by adding `purchasing_paused_seconds`; otherwise older expiry code may immediately remove them. Do not reset the cumulative setting independently of stored baskets.

## Master ride classes and scheme selections (10 November 2026)

Read [MASTER_RIDE_PRICING.md](MASTER_RIDE_PRICING.md). Back up the destination database and pause purchasing/admin event editing for the rollout. Deploy the tested development commit using `git pull --ff-only`. Do **not** copy development's database or replay its development-only pricing refresh on live. The live scheme rows are the migration input.

Identify the authoritative all-classes Ride scheme (the supplied live export uses ID 1, **Ride Pricing All Classes**). From the destination web root, first run a read-only preview:

```bash
php scripts/migrate_ride_pricing.php --scheme-id=1
```

Review the 17 master classes, all mapped schemes, reported price changes and the printed preview SHA. The supplied live configuration gives 2 ride schemes and 21 selections. The PR-only Junior Member price becomes the master £15 instead of £13. Confirm the current live data still has the expected classes and rates; fresh live edits may change the preview. An ambiguous class stops the migration for review rather than creating a guessed mapping. Source-code corrections must be made and committed on development first.

After confirming the backup and preview, apply using **that destination's printed SHA**:

```bash
php scripts/migrate_ride_pricing.php --scheme-id=1 --apply --expect-sha=PASTE_DESTINATION_PREVIEW_SHA
```

This creates four tables and seeds the master and scheme selections atomically. Pricing protection is calculated from current entry windows and recorded booking items; the legacy lock table is retained only for compatibility. It preserves existing event price rows, event records, bookings and payments. Schema DDL is outside the data transaction; a failed apply may leave empty new tables, but no partial master data is committed. Running only the SQL file does not seed or activate master pricing. Re-running the PHP migration after success does not overwrite later price edits. No upload folders or private source CSVs are needed on the destination for this migration.

Verify **Pricing Schemes → Master Ride Classes & Prices**, both Ride scheme selections, the PR Junior Member standard rate, the **Ride prices** content element, and non-ride schemes. Test a draft's explicit template reapply and an opened event's locked prices and unchanged row IDs. Changes to master prices must not alter any existing event automatically. New and copied rides must use the master rates and eligibility; unmatched historic classes should require a current scheme rather than copy obsolete prices. Resume purchasing only when destination checks are complete. Applying the migration does not itself toggle the purchasing switch.

New served PHP files use mode 664 and must be readable by the destination PHP user. Confirm `ride_pricing.php`, `ride_pricing_migration.php`, `admin/ride_classes.php`, `admin/ride_scheme_form.php`, and the CLI migration/SQL file can be read in their intended contexts. Rollback requires restoring the backed-up pricing configuration and deploying the previous source together; do not remove the activation marker while leaving new master edits in place, because old scheme-local prices are retained as a historical snapshot and may be stale.

### Revised event pricing protection

Deploy the revised source normally; no additional database migration is required for an installation where master pricing is already active. Old `event_pricing_locks` rows are ignored and can be left in place. Verify: an open event is protected; a closed event with no received entries can explicitly reapply a scheme; future opening dates or Draft status restore editing only without recorded entries; any received entry, including a withdrawn/cancelled one, keeps pricing protected. Late entries protect rates only during their actual window, not before normal opening. Save schedule/status changes and reload before reapplying. No event rates change automatically.

## Announcement device hiding

Run `php scripts/migrate_announcements.php` for the independent `allow_hide` column before serving updated announcement code. Existing Manual notices default to Force Show; existing Super notices retain Allow Hide. Enable and inclusive dates still determine eligibility. Each notice editor and list uses Force Show / Allow Hide independently of Enable. Settings → Global configures Allow Hide durations (1–365 days), defaulting to 7 days for Announcement and 14 days for Super Announcement.

Verify both types with Force Show after previously hiding the notice: saved browser choices must be ignored and no Hide button offered. With Allow Hide, the expanded manual notice and Super dialog offer the configured Hide for N days button. Hiding affects only that browser/device and notice, including other open tabs, and expires after the chosen duration. Super Close dismisses the current dialog only; it appears again on the next page. Changing dates or resetting dismissals invalidates the saved choice. New notices have independent storage keys. No upload directories are needed.

Development checks: `php scripts/test_announcements.php` and `node scripts/tests/announcement_hiding.cjs` (executes the public dismissal scripts with browser storage fixtures).

## Pages Delete archives records

Pages → Delete now sets `pages.is_archived=1`, retaining the original page, sections, image associations and destination references for future recovery. The Pages list button, confirmation and success message say Archive. Archived pages are absent from normal admin lists, destination selectors, direct editors and public/admin-preview lookups. The home page is protected server-side. A stale page editor cannot save an archived page. The Archives admin tool now provides page-specific draft recovery and guarded purging; other data types remain future work. Archived slugs remain reserved until their page is permanently purged.

After the usual database backup and development-source deployment, the additive `is_archived` column is created automatically on the first page list/lookup. No records are archived by the schema upgrade itself. Empty published-page queries no longer re-seed default content; initial defaults are created only when the entire pages table is empty. Verify Delete with a disposable page, its disappearance from the list and menus, direct editor/preview rejection, and preservation of the database row and related content. Do not test by deleting a real page. Development regression command: `php scripts/tests/page_archiving.php`; it uses session-only temporary tables and does not alter persistent pages. Live/development behavioural differences still require a separate source/schema comparison in the destination environment.

## Archives administration — Pages

The new **Archives** menu item is appended to the admin menu, with a **Pages** tab initially. Admin, Superadmin and Developer can view and act on this screen; direct URL access is checked independently of the menu. Existing menu customization is preserved. Future data types need their own handlers and tabs; there is no request-driven generic table deletion. Bulk actions are deferred.

Restore as Draft clears the page archive flag and sets it unpublished, preserving content, image associations, menu placement and slug. Invalid/unavailable alias destinations block restoration until reviewed. Permanently Delete requires the shared confirmation modal and rechecks archive state and dependencies in a database transaction. Active pages and the home page cannot be purged. Any incoming page-destination reference (including from an archived page) blocks purge. Uploaded page, banner or section images also block purge: restore as draft, review/remove the images through their existing editors, then archive again. Library assets and files are never implicitly removed by this tool. Eligible purge removes the archived page, its content sections and empty owned media containers. Failure rolls back database changes.

No new upload directory or schema migration is required beyond the existing Pages archive column. The archive route performs existing additive table setup before transactions. Verify new files `archives.php` and `admin/archives.php` are readable by PHP (mode 664), the menu and role restrictions, empty list/filtering, cancellation of both confirmation modals, restore returning an unpublished page to Pages, and permanently deleting a disposable image-free/unreferenced archived page. Repeated or stale requests must fail safely. Regression test: `php scripts/tests/page_archiving.php` uses temporary tables and never purges real pages.

Browser fixture check: `node scripts/tests/archives_confirmation.cjs` verifies the actual Archives form markup with the shared confirmation handler; cancellation submits nothing and confirmation submits once with the page ID, action and CSRF token retained. It does not contact the application or alter records.

## Archives administration — Announcements

Archives now appends an **Announcements** tab after Pages, combining Manual and Super notices with a type filter. Normal Manual/Super lists offer **Archive**; archived records are absent from those lists, direct editors and public selection. Disabled/expired/device-hidden notices are not automatically archived. Automatic event notices are generated from events and are outside this archive tab.

Restore as Draft clears the archive flag and disables the notice while preserving its content, dates, library image, dismissal revision and display behaviour. Permanently Delete requires confirmation, checks the archived state under a transaction/row lock and removes only that announcement. Shared library assets are retained. Purging an imported legacy notice records a per-type `announcement_legacy_purged_*` setting so old site settings cannot re-import it; do not remove those markers as routine settings cleanup.

The announcement management screen, Archives announcement tab and `php scripts/migrate_announcements.php` perform the additive `announcements.is_archived` setup before actions. After the usual destination database backup and committed-source deployment, run that migration or visit the management screen. No existing notice is automatically archived. Verify both types with disposable notices, including old direct editor URLs after archiving, disabled restoration, retained library assets, cancellation and repeated/stale requests. Regression checks: `php scripts/tests/page_archiving.php`, `php scripts/test_announcements.php`, `node scripts/tests/archives_confirmation.cjs`, and `node scripts/tests/archives_confirmation.cjs --announcements`. The tests use temporary database fixtures and browser fixture HTML; no real notices are archived/purged. The new served partial `admin/archive_announcements.php` must be mode 664 and readable by PHP; direct requests to this partial return 404.

## Delayed late-entry reopening

Settings → Events adds **Reopen late entries after** (1–8760 hours, default 6). The event editor adds editable **Reopen late entries date/time**, initialised from normal closing plus the configured elapsed hours and stored as `events.late_entry_open_at`. Saved reopening dates remain unchanged when defaults change. New-event automatic dates track normal closing until manually overridden; existing stored reopening dates are preserved. The editor uses Europe/London even on devices configured for another timezone.

The nullable column is added by the established `ensureEntryWindowColumns()` setup when saving/copying an event. No manual SQL is required. Deploy committed development source normally after the destination backup; no bulk event rewrite or scheduled task is needed. Existing records without a stored value use normal closing plus six hours at runtime until reviewed/saved. Review existing enabled late-entry events: if late closing falls before the new reopening time, they have no late window and require an explicit schedule correction before saving with late entries enabled. A global default edit never shifts already stored reopening dates.

Normal entries close exactly at normal closing. During the gap the public entry form is unavailable and shows the reopening date/time. Late entry is offered at reopening only when enabled, published and not full, and ends exactly at late closing. Both public entry GET/POST use the common late-window rule. Calendar/footer labels reflect the late window. Pricing protection reflects the closed gap for events without entries; recorded entries retain protection. Existing basket checkout/payment-completion and administrator preview/manual entry policies are unchanged.

Verify a disposable event before closing, exactly at closing, during the gap, at reopening and at late closing; disabled/full events; a manually overridden reopening; and create/copy/save with changed global defaults. No new upload directories are needed. New served asset `admin/event_late_entries.js` must be mode 664 and readable by PHP/web. Regression commands: `php scripts/test_late_entry_reopening.php`, `php scripts/test_master_ride_pricing.php` (temporary tables only), and `node scripts/tests/late_entry_reopening.cjs` (browser fixture only).

### Five-minute event time controls

Settings → Events and Event Edit time inputs now use hour/minute selectors, with minute choices 00,05,…55. `admin/five_minute_times.js` retains the original named inputs for saving and synchronises generated schedule values and manual reopening overrides. Existing non-five-minute values are preserved as an explicitly labelled existing option until edited, rather than silently rounded. Without JavaScript the native inputs retain a five-minute step. No schema change is needed. Verify new script readability (mode 664). Browser fixture check: `node scripts/tests/five_minute_times.cjs` covers posted values, blank optional fields, historic values and reopening calculation/override integration. A saved reopening override applies during the closed gap, subject to the existing enabled/capacity/date-window checks.

## Persistent authentication and email-request throttling (12 November 2026)

Deploy the development commit after the destination database backup using `git pull --ff-only`; do not amend reusable source on staging/live. Run from that environment's web root:

```bash
php scripts/migrate_auth_throttle.php
```

Equivalent additive SQL: `migrations/2026-11-12-auth-throttle.sql`. It creates only the InnoDB `auth_throttle` table, with an expiry index and a composite scope/subject key. No existing user, password, authenticator secret or login token is changed. The login/request handlers also perform idempotent table setup before transactions, but running the CLI first confirms permissions and makes deployment predictable. New served PHP source `auth_throttle.php` and the CLI script use mode 664 and must be readable in their intended contexts. The unused `scripts/backfill_non_member_entry_open.php` has been removed after a repository reference search; deployment must remove the tracked file, not leave an obsolete copy in the web root.

Limits are defined centrally in `authThrottlePolicy()` in `auth_throttle.php`, ready for a future Settings adapter:

| Operation | Email/identity budget | IP budget | Recovery |
| --- | --- | --- | --- |
| Password and authenticator-code login, combined | 5 failures in 15 minutes | 5 failures in 15 minutes | 15-minute cooldown after the fifth failure |
| Password-reset email requests | 1 request per minute | 5 requests in 15 minutes | 1-minute recipient cooldown; 15-minute IP cooldown |
| Magic-link email requests | 1 request per minute | 5 requests in 15 minutes | Independent from reset requests, with the same durations |

The fifth login attempt is checked normally: a correct credential can succeed, while the fifth failure immediately starts cooldown and displays retry guidance. Blocked attempts cannot verify credentials or extend the cooldown. A successful credential resets the email counter but does not erase that IP's failures against other identities. Successful authentication remains blocked during an active cooldown; normal login resumes automatically at expiry. No permanent account lock or user-status change is introduced. Password and authenticator login share one failure budget, so switching methods, sessions, browsers or IPs cannot bypass the email limit; rotating emails cannot bypass the IP limit. Database row locks cover credential verification and counter updates; email budgets are reserved atomically before account lookup, token creation or sending, including unknown/archived identities. A storage failure rejects the operation with generic temporary-unavailability guidance.

Only normalized email/IP SHA-256 identifiers, counters and Unix timestamps are stored in this table; no passwords, codes or tokens. Expired rows are removed in bounded batches during throttle requests. IP identification uses canonical `REMOTE_ADDR`, never untrusted forwarding headers. If the destination is behind a reverse proxy, verify the web server's trusted-proxy/real-IP configuration supplies the genuine client address in `REMOTE_ADDR`; do not enable arbitrary client-controlled `X-Forwarded-For` processing in PHP. All email-request feedback and public sign-in method choices are independent of account existence/enrolment. Account lookup no longer advertises whether an email is registered. Existing signups, remember-me and one-time-token consumption retain their established policies.

Regression command:

```bash
php scripts/test_auth_throttle.php
```

This test creates a uniquely named `auth_throttle_test_<random>` fixture table so independent connections/workers share real persistent state, plus connection-local temporary user/role tables. The fixture table is dropped in `finally`; it sends no emails and changes no real users or tokens. Tests cover failed fifth and successful fifth attempts, fixed cooldown and exact expiry, successful password/TOTP login, mixed login methods, normalized emails, different sessions/connections/IPs, separate reset/magic budgets, anonymous feedback, spoofed forwarding headers, storage failure and ten parallel workers. If the test process is forcibly killed, remove only its identified `auth_throttle_test_*` fixture table after confirming no test is still running; never truncate the production limiter as routine cleanup.

After deployment, verify the sign-in chooser offers the same methods for known/unknown emails, a disposable account signs in correctly using password and authenticator, and repeat anonymous email requests show temporary retry guidance. Do not use a real administrator account to generate deliberate failures. Recovery is automatic after cooldown; an environment rollback may leave the additive table in place. Reference: [OWASP Authentication Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html).

## Approved password-reset and magic-login email origins

Deploy the development commit normally with `git pull --ff-only` after the destination backup. This change needs **no additional database migration or per-environment origin configuration**; the persistent authentication-throttle migration remains required if that earlier release has not yet been deployed.

The central `authEmailOrigins()` map in `auth.php` ships with these exact host/origin pairs: Development proxy authorities `dev-ildra.witecanvas.com:28085` and `dev-ildra.witecanvas.com:28086` are explicit aliases to the same fixed development HTTPS origin; staging/live port acceptance is unchanged.

| Incoming hostname | Fixed email origin |
| --- | --- |
| `ildra.witecanvas.com` | `https://ildra.witecanvas.com` |
| `enduranceridingireland.com` | `https://enduranceridingireland.com` |
| `dev-ildra.witecanvas.com` (also exact `:28085` / `:28086` authorities) | `https://dev-ildra.witecanvas.com:28086` |

Both password-reset and magic-login request handlers call the shared `authEmailOrigin()` helper **before** throttling, account lookup, token generation or sending. The incoming Host value is used only for an exact, case-insensitive allowlist lookup; generated email URLs use the map's fixed HTTPS origin and fixed `/account` route. Missing/unknown Host values, suffix lookalikes, userinfo, unlisted ports (including `:443`), trailing dots, whitespace, schemes, paths and encoded/deceptive hostnames are rejected. There is no fallback to `SERVER_NAME`, the supplied hostname or any forwarded-host header. An approved Host remains safe even when forwarded-host/protocol headers contain hostile values. Host rejection gives the same website-related error regardless of account existence and issues no token/email.

Staging and live origins are approved together in the same source. When the live domain points to this server at launch, authentication email links automatically use its already-approved HTTPS origin: **no launch-day application code or origin configuration change is needed**. Remove the staging pair from the single map later when staging is retired; do not introduce a raw-header fallback. These installations are rooted at `/`, so email routes intentionally do not inherit an incoming script path.

Existing reset expiry (one hour), magic-link expiry (15 minutes), token validation/single-use semantics, per-flow throttling and generic account-privacy responses are preserved. There are no new upload directories or runtime dependencies. The new CLI test uses mode 664.

Verification:

```bash
php scripts/test_auth_email_origins.php
php scripts/test_auth_throttle.php
```

The first test executes the real request-handler bodies in an isolated offline namespace with token/transport/throttle doubles and no production mail subsystem; it checks all three approved domains in HTML/plain-text links, forced HTTPS, encoded tokens, unknown/deceptive/missing hosts, forwarded-header isolation, privacy and throttled requests. No email can be sent by this fixture. The second uses the existing uniquely named disposable limiter table plus connection-local temporary users/roles/token tables to verify actual token expiry/single-use and all persistent throttle boundaries. No real users, login tokens or messages are changed. After deployment verify both approved destination hostnames resolve to their own fixed origins through the helper; do not send deliberate reset/link requests to real accounts for testing.

## Event and news holding images

Event detail pages (including third-party events), news article lead images and news listing cards now use a shared pale-grey ILDRA logo placeholder when no active image is available. Uploaded images retain their existing rendering/lightbox behaviour. Event descriptions stay in the text column when a placeholder occupies the image column. Text-only news sections remain text-only.

No database migration or upload folders are required. Deploy the packaged `assets/ildra-placeholder-logo.png` with the source; it does not depend on an environment's uploaded logo. The public `assets` directory must allow PHP/web traversal (normally 755/775), and the new image uses mode 664. Verify both photo/no-photo examples on desktop/mobile. The decorative logo is greyscale, low-opacity, uncropped, and omitted from the accessibility tree; list cards keep their 210px image height.

## Password replacement revokes sessions and remembered logins (security priority 1)

After the usual destination backup, deploy committed development source with `git pull --ff-only`. No database migration or new column is required. Deploy `auth_sessions.php` alongside `auth.php` and `bootstrap.php`; the new served PHP helper uses mode 664 and must be readable by PHP. This implementation binds each authenticated session privately to a SHA-256 fingerprint of the password hash it actually authenticated against. It does not expose password hashes in the public/session user array. Bootstrap validates the binding against the database before authenticated page handlers or automatic cookie restoration; failed database validation fails closed.

**One-time rollout effect:** existing authenticated sessions do not have a binding and must log in again. Do not silently stamp old sessions using the current database password, as that would preserve potentially compromised sessions. No real account credential/token is changed merely by deploying the code. Once a password is replaced, other sessions are rejected on their next request, including protected POSTs. Requests already executing before the replacement cannot be recalled.

Self-service change, password recovery and administrative password reset all update the password and delete that user's remembered-login tokens, outstanding magic links and password-reset tokens in one transaction. Wrong current passwords and failed token revocation do not partially change the password; recovery-token consumption is also rolled back on failure. The browser completing a self-service change/recovery receives a fresh session ID and credential binding and keeps its signed-in state; other accounts' sessions and tokens remain intact. An administrative reset invalidates the target's sessions without silently preserving a target session.

Password, authenticator, registration, magic-link and remembered-login authentication establish bindings. Remembered token issuance checks the verified credential under a user-row lock, preventing an old verification from minting a remembered login after a reset. Remember/magic token consumption locks the token and credential together and binds the resulting session to that exact credential snapshot. While acting-as, validation follows the original administrator's binding; resetting that administrator's password invalidates the impersonation too. Pending authenticator setup state and stale remembered cookies are cleared when sessions are invalidated. Authenticator fresh-authentication/replay checks and the remaining security findings are separate work.

Checks (no real emails/accounts/tokens changed):

```bash
php scripts/test_session_revocation.php
php scripts/test_auth_throttle.php
php scripts/test_auth_email_origins.php
```

The revocation test checks that its account/token tables are connection-local temporary tables before running. It covers current/other/unrelated browsers, self-service change, recovery, admin reset, old remembered/magic/reset links, missing bindings, impersonation, storage failure, transaction rollback, stale remembered-token issuance and fresh magic/remember login. Also verify with a disposable account in two signed-in browsers after deployment: change/recover the password in one; a refresh/protected action in the other must require a fresh login, and its old remembered cookie must not restore access.

## Fresh authentication for authenticator changes (security priority 2)

After the normal destination backup, deploy the committed development source using `git pull --ff-only`. No database migration is required. Deploy `auth_app_security.php` with `auth.php`, `auth_sessions.php` and `account.php`; the new helper is mode 664 and must be readable by PHP. Account → My Account → Authenticator app now asks for the current password, or a code from an existing enabled authenticator, before starting setup/replacement or disabling authenticator access. A session alone, an unconfirmed new code alone, a previous setup, and impersonation do not authorize these changes. If neither current credential is available, recover the account through Forgot Password, then use the newly set password for fresh verification.

Successful setup verification rotates the session ID and grants only a pending setup approval, bound to the user, current session ID, password credential and existing authenticator state. Its lifetime is centrally defined by `authAppSecurityPolicy()` (initially ten minutes). Setup still requires a code from the new authenticator before enabling. Replacement keeps the old authenticator enabled until successful confirmation, and an intervening password/authenticator change invalidates the old approval. Expired/missing/mismatched approvals clear pending setup and require fresh verification again. Successful confirmation consumes the approval. Disable requires newly supplied proof on each action, rather than reusing a general recent-login grant.

Fresh proof and new-code guesses use the existing persistent email/IP login throttle (five failures followed by a temporary cooldown). Identity, credential state and changes are checked under database row locks in the limiter transaction; storage/mutation failures fail closed and roll back. Password change/recovery and fresh sign-ins clear pending authenticator approvals. The existing shared CSRF boundary remains in force. This change does not yet implement the separate authenticator time-step replay finding (priority 5).

Regression checks:

```bash
php scripts/test_auth_app_security.php
node scripts/tests/auth_app_security.cjs
php scripts/test_session_revocation.php
php scripts/test_auth_throttle.php
php scripts/test_auth_email_origins.php
```

The PHP authenticator test explicitly checks its tables are temporary and tests missing/wrong proofs, password/current-code paths, confirmation of the new secret, ten-minute/session/account/state binding, protected replacement/removal, failure rollback, throttling, password-change invalidation and impersonation rejection. The browser fixture renders the actual account controls and verifies proof fields, setup/replace/remove action parameters, confirmation guidance and CSRF preservation. No real account or authenticator is modified and no emails are sent. After deployment use only a disposable account to verify initial setup, replacement with the old app staying active until confirmation, removal, and expiry/restart of pending setup. A setup already pending before this release must restart with fresh verification.

## CLI-only operational/test scripts (security priority 3)

A repository reference audit found no public application links, callbacks or browser assets requiring HTTP access to `scripts/`. The documented bounce processor is invoked by PHP from cron, not by a web URL. Keep its CLI/cron access: `php scripts/process_bounces.php` remains supported, as do the existing CLI migration/test commands. The executable shebang/mode of the bounce processor is preserved. Its mailbox/TLS behaviour is unchanged in this priority; certificate validation is separate priority 6 work.

After the normal destination backup, deploy the development commit with `git pull --ff-only`. No database migration is required. Deploy **both** the root `.htaccess` change and the new `scripts/.htaccess` (mode 664): the root rewrite denies `/scripts` before the existing-file pass-through, and the directory authorization denies HTTP access to all descendant files, including static test fixtures. Ensure Apache permits these existing-style `.htaccess` overrides. If a front proxy/static server serves this path without passing through Apache, configure the equivalent deny there as well; verify the public URL rather than assuming Apache controls that path.

Every PHP file in `scripts/`, including nested tests, now checks `PHP_SAPI === 'cli'` before dependencies or work; non-CLI execution returns 404. This is independent of the Apache deny and prevents web execution even if rewrite/directory rules are unavailable. All newly added scripts must keep this early guard. HTTP denial does not prevent filesystem includes or command-line execution.

Regression check:

```bash
php scripts/test_scripts_access.php
```

The test audits every PHP guard, runs each guard prefix in CLI without executing operational bodies, and invokes the actual guarded files through PHP-CGI with configuration/extensions disabled to check rejection before output/dependencies. It also starts an isolated loopback Apache instance with the actual `.htaccess` files and **inert canary files**, checking directory, PHP/static, nested, path-info, encoded/case variants and GET/HEAD/POST denials, plus an ordinary public-file control. It does not connect to the mailbox, run migrations, send mail or change database data. It requires local PHP-CGI and Apache binaries/modules; they are already available on development, not runtime application dependencies.

After deployment, GET/HEAD/POST requests to `/scripts/`, `/scripts/process_bounces.php`, a migration script and a static file under `/scripts/tests/` must return 403/404 without script output. Normal public/account/event pages must still load. Confirm the existing cron command still points to the PHP CLI executable and script file; do not invoke mailbox processing merely to verify the HTTP guard.

## Onboarding production-readiness release (20 November 2026)

Follow [ONBOARDING_LIVE_ROLLOUT.md](ONBOARDING_LIVE_ROLLOUT.md) and
[LIVE_SETUP_CHECKLIST.md](LIVE_SETUP_CHECKLIST.md). Production migration admin
and invitations use a separate private destination opt-in and active
Developer/Superadmin access. CLI imports have an independent opt-in and do not
enroll or email users. The development reset/import tools retain their development-only guard. The
legacy Test Data Reset endpoint separately supports the agreed pre-launch
cleanup on `ildra.witecanvas.com` via the private opt-in described in
[PRELAUNCH_TESTING_RESET.md](PRELAUNCH_TESTING_RESET.md). Never copy the
development workspace opt-in into live. Retire the separate pre-launch facility
before accepting real memberships or payments.

The destination schema preparer is CLI-only and defaults to check-only. Back up
the destination before --apply. It prepares additive dependencies and initial
draft rows without importing/enrolling users or sending email. Exact root,
database and approved origin must match the destination private configuration.


## Pre-launch Test Data Reset opt-in (25 November 2026)

Deploy the committed development source normally with `git pull --ff-only`
after the destination backup. No database migration is required. The separate
private `prelaunch-testing-reset.php` opt-in is disabled by default, pins the
exact physical root/database/`ildra.witecanvas.com` host and only permits
Superadmin/Developer. The development import-workspace guard is unchanged.
Follow [the exact configuration/deployment instructions](PRELAUNCH_TESTING_RESET.md)
to generate literal destination pins, check PHP backup-directory access, verify
preview only and permanently retire with the private disable marker before real
memberships/payments. Do not perform a real reset to test deployment.

## Ticket-specific attendee menus — 7 December 2026

See [TICKET_MENU_COMPONENTS.md](TICKET_MENU_COMPONENTS.md) for configuration,
verification and the AGM/Awards Dinner 2027 staging checklist. Deploy the committed
development source through the normal push / `git pull --ff-only` workflow after
backups. No database migration is required: applicability uses existing event
form JSON. Deploy `attendee_booking.php`, `assets/attendee_booking.js` and
`assets/attendee_ticket_admin.js` alongside all changed PHP/templates. The dinner
configuration is staging-only data and must be configured there through admin;
do not copy development fixture prices or menus. Child’s Dinner is now confirmed
at £11.90; the child menu and any age limit remain pending. Existing booking snapshots are retained; rollback requires closing
attendee entries before using older source that ignores ticket restrictions.


### Adding tickets after attendee bookings exist

Deploy the insert-only ticket correction with `admin/event_edit.php`,
`attendee_booking.php` and `views/admin_add_attendee_ticket.php`. No SQL migration
is needed. The existing pricing table stays disabled: use **Add a new ticket**
below the main event form, then configure that ticket’s menu after reload. For
AGM and Awards Dinner 2027, use the confirmed Child’s Dinner price **£11.90**;
retain the existing Adult Awards Dinner price **£25**. Configure while entries
are not accepting new attendees, then restore publication when menus are ready.
This does not modify existing ticket IDs/prices, booking snapshots or ride locks.
See [the full deployment/configuration guide](TICKET_MENU_COMPONENTS.md).


## Flexible event pricing — 7 December 2026

Source-only update; no schema/data migration. Take the usual backup and pull the
approved development commit with `git pull --ff-only`. Pricing rows now retain
their IDs across edits, and withdrawal disables them for future sales. All
withdrawn rows must leave no public entry options. Existing baskets/bookings
retain saved labels and amounts. No real catalogue records are changed by tests.

Before release, verify an authorised test event can add, reprice, withdraw and
restore a distance after opening/bookings; check its original booking still
shows the original class and total. The event-type identity guard is retained.
Checks: `php scripts/tests/attendee_ticket_additions.php`,
`php scripts/test_master_ride_pricing.php --render-fixture`,
`node scripts/tests/master_ride_pricing.cjs`, and attendee-menu/ride-entry regressions.

## Single private database configuration — 9 December 2026

All database entry points now use `app_config.php` → `../private/config.php`.
The public-root fallback has been removed. Before deploying, verify the destination
private file exists and defines one database array, with no hostname/HTTP-header
or `PHP_SAPI` selection. Back up that private file before a local configuration
correction; preserve the destination website's actual settings, never development
credentials. An old root config may be kept only as a credential-free forwarding
shim. The repository example now contains a single database template.

Development's private file was normalized to its existing website database
settings after a successful CLI connection check; a mode-600 private before-image
was retained. No database rows were changed by that configuration edit. Live's
private file is independent and must be inspected there. Pull reusable source
with `git pull --ff-only`; do not modify shared PHP source on live.

Check credentials privately without printing them. Verify the web and CLI select
the same database and that destination pins match before proceeding. Run
`php scripts/tests/app_config.php` for isolated missing/invalid-config and
connection-failure tests. Run `php scripts/launch_cleanup.php` only in preview
mode, then stop for review as required by GO_LIVE_RUNBOOK.md. Never use a real
import, cleanup, bounce fetch or webhook event as a deployment smoke test.


## Dev task archives — 9 December 2026

Deploy the development source normally after destination backups. Task and archive
pages perform the additive status enum/archived_from_status setup before actions;
manual equivalent: migrations/2026-12-09-dev-task-archives.sql. No data is archived
or deleted merely by deployment. Keep the new archive template and served PHP
files readable (664). No new upload section or size directory is introduced.
Check the actual PHP user's ability to rename/delete in existing
filestore/images/dev-tasks/{original,lg,sm} and to create private temporary files;
permanent deletion stages attachments there before the database commit. Use a
disposable fixture for archive/restore/purge acceptance, never an existing task.
See WORKFLOW.md for retention, confirmation and interrupted-operation recovery.


## Durable Stripe basket fulfilment — 9 December 2026

Read [DURABLE_CHECKOUT.md](DURABLE_CHECKOUT.md) for the migration, paused rollout,
webhook events, receipt queue and isolated tests. Apply the additive
`migrations/2026-12-09-durable-basket-checkouts.sql` after a destination backup,
then deploy all changed source together. `checkout_fulfilment.php` and other
served PHP files must be readable (664). No upload directories are added.
David confirmed purchasing is paused and there are no outstanding checkouts;
no historical backfill is needed. No production changes or real payments/emails
were performed during development. The live endpoint/keys/signing secret were
prepared separately; this release does not alter them or unpause purchasing.


## Production HTTPS/non-www and live website collections — 9 December 2026

Read [LAUNCH_REDIRECTS_AND_COLLECTIONS.md](LAUNCH_REDIRECTS_AND_COLLECTIONS.md).
After backups, pull the entire source commit with git pull --ff-only. No SQL or
credential change is needed. Check actual file readability (especially .htaccess,
normally 664), production host aliases/certificates and trusted TLS indication.
Development hosts/ports remain unchanged. Canonical HTTPS Stripe and SES endpoints
must respond directly, with no redirect. Collections support matching sk_/rk_
live/test credentials while retaining balance, fee, ledger/idempotency and recovery
checks. Refresh old admin forms. Purchasing remains paused and opening-debit
checkout changes remain deferred. No real payments/payouts were made in testing.


## Standalone Legacy Credit Import — 9 December 2026

Deploy the development source normally after destination backups; no SQL/schema
migration is required. Finance hides opening ledger rows using their import
metadata/reference, and legacy_balances.php lists them alongside its existing
register/import preview. No financial data is moved, deleted or recalculated.
The old default Legacy Opening Balances menu item is renamed and placed after
Bookings under the same parent on the next normal admin menu setup; other entries
and permissions remain. If the destination intentionally renamed/deleted this item
already, review its Menu configuration rather than overriding that choice blindly.
Verify the standalone link, complementary transaction lists and unchanged account
balances. Opening-debit checkout remains deferred; this is display/menu work only.


## Weekly Ride Notice recovery — 11 December 2026

See [WEEKLY_RIDE_NOTICE.md](WEEKLY_RIDE_NOTICE.md) for the full deployment and
single-occurrence recovery checklist. No SQL/schema migration is required.
After normal destination backups, deploy the pushed development commit with
`git pull --ff-only`; verify served readability for email_campaigns.php,
admin/campaigns.php and views/admin_weekly_ride_notice_status.php (normally 664).
Back up/recheck the future 14 December 2026 09:30 Europe/London occurrence by
type/time, not just ID #7, then use the Admin recovery action only if no previous
recipient/delivery activity exists. Confirm Scheduled/approved, active template
and enabled global automatic sending without changing those settings. Do not
run a sending worker or send early as verification. Do not combine this with
historical cleanup or remove onboarding Email history.


## Migration-only automatic batches — 11 December 2026

See [the migration batching notes](ACCOUNT_MIGRATION_PILOT.md#migration-only-batch-delivery--11-december-2026).
After backups, deploy with `git pull --ff-only` and apply the additive
`migrations/2026-12-11-migration-mail-queue.sql` (two empty queue tables, no email or
account changes). Account migration also prepares them idempotently. Include
migration_mail_queue.php, account_migration.php, migration_rollout.php,
admin/migration_campaign.php, views/admin_migration_mail_run.php and the updated
cron/email_campaigns.php together; confirm served readability (664). The existing
five-minute cron handles one site-sized migration batch per pass with a minimum
one-minute pause. No new schedule, default batch-size value or private config
change is required, and other campaign delivery is unchanged. Viewing the queue
sends nothing. Starting a run requires a reviewed/confirmed list. Do not run the
sending cron or start a real queue for verification; preserve onboarding logs.


## Migration cron Jailkit root mapping — 11 December 2026

Follow [the exact host/jail verification steps](ONBOARDING_LIVE_ROLLOUT.md#jailed-cron-installation-paths--11-december-2026).
Source-only correction; no SQL/schema migration. Back up and deploy the approved
development commit with `git pull --ff-only`. In the existing destination private
account-migration.php, preserve the host web_root pin and add the explicit
cli_root_mappings entry from `/web` to `/var/www/clients/client1/web4/web` for this
installation only. All database, host/origin, operator and delivery-mode checks
remain. No private file, service, jail permission or credential is changed by the
source commit. Do not copy development private config to live.

Use scripts/validate_migration_mail_run.php --run-id=<reviewed ID> from the host
and as web4 through /usr/sbin/jk_chrootsh. This is a read-only validation command,
not a worker; it neither sends email nor changes the run. Keep existing
needs-review/paused state and delivery evidence unchanged during verification.
Do not run cron/email_campaigns.php as a smoke test or automatically reset the
failed run. Served new scripts normally use mode 664 and retain the CLI guard.


## Email Delivery Issues — 14 December 2026

See [EMAIL_DELIVERY_ISSUES.md](EMAIL_DELIVERY_ISSUES.md) for evidence checks,
manual confirmation/audit boundaries and deployment. No new schema is required.
After backups, pull reviewed Dev source with `git pull --ff-only`; deploy the
page/helper/view and shared admin menu/audit changes together. New served PHP
files use mode 664. Inspect only; do not confirm real preference changes or run
a sender/bounce processor as a smoke test. SES feedback must be verified for the
destination separately; missing delivery confirmation is never failure evidence.


## Campaign completion and recipient failure isolation — 19 December 2026

Follow CAMPAIGN_COMPLETION.md. Back up the destination database, private config
and source before `git pull --ff-only`. Deploy the common reporting helper, both
workers, shared email transport/outcome changes, all admin/report/settings views,
cron and both 2026-12-19 campaign SQL files together. Use the CLI-only
`scripts/prepare_campaign_reporting.php` check/apply/check flow with exact root/DB
pins. This prepares additive schema only and sends nothing. Verify new served PHP
readability (normally 664), existing cron path/Jailkit mapping and manager email
configuration. Do not run a sender or real campaign/manager test as a smoke test;
keep existing paused/needs-review runs unchanged pending operator review. All
reusable corrections originate on development, then commit/push and ff-only pull.


## Password recovery counts as onboarding — 19 December 2026

See ONBOARDING_RECOVERY_COMPLETION.md. Pull the reviewed development commit with
`git pull --ff-only` after destination backups. Deploy auth.php, onboarding_recovery.php,
account_migration.php, updated login/setup guidance and the onboarding picker
alongside the additive migration. New login/reset helpers prepare nullable recovery/
completion markers before transactions. Verify served readability (664).

Retrospective live updates are separate: run
`php scripts/reconcile_recovered_onboarding.php` for preview, then use its exact
root/database/hash and `COMPLETE RECOVERED ONBOARDING` confirmation on --apply.
It saves private before-images and changes only supported candidates; ambiguous
histories remain untouched. Do not run an invitation worker or send live email as
verification. Reusable corrections belong on development, never directly on live.
