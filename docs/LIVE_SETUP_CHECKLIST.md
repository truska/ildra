# Go-live to-do and setup checklist

First prepared 20 November 2026; updated 7 December 2026. This is the saved,
working launch checklist. Unchecked items are outstanding or require destination
verification; they are not confirmation of work already performed. Updating this
list does not run imports, remove data, enable live payments or approve deployment.
Follow [DEPLOYMENT.md](DEPLOYMENT.md) for the full deployment baseline.

## Final staging data cleanup and imports

Use [GO_LIVE_RUNBOOK.md](GO_LIVE_RUNBOOK.md) for the agreed CLI clear-out and
manual inspection gates. The 8 December development clear-out and users/People
import are complete; imported-data inspection is pending. Staging is unchanged.

- [ ] **Clear all old staging financial transactions.** Back up the destination
  database, private configuration and files; review the exact cleanup preview
  before executing it. Establish a clean baseline with **zero rows in
  `finance_transactions`**, no old staging bookings/booking items or Payment
  Requests, and no residual test credits/debits/balances, redemptions or pending
  basket/payment records that could recreate old transactions. Verify counts and
  balances afterwards and retain the backup and cleanup result.
- [ ] Agree the cleanup's retention scope for logins, People, Horses, real
  membership/logbook entitlements, sharing, calendar and content. The existing
  [pre-launch Test Data Reset](PRELAUNCH_TESTING_RESET.md) is **broader than a
  financial-only cleanup**: it can remove Horses, memberships, shares and other
  records and reset membership numbering. Do not treat it as a ledger-only
  delete. Perform any approved broad reset **before final People/Horse imports**;
  if those records must remain, prepare an appropriately scoped cleanup instead.
- [ ] Pause purchasing and relevant workers/senders for the cleanup window.
  Reconcile, expire or wait out existing Stripe test sessions so delayed returns
  or webhooks cannot recreate test receipts. Pausing purchasing alone does not
  cancel hosted Stripe sessions. This cleanup does not delete/refund Stripe-side
  records or authorise processing any real payment.
- [ ] **Import People.** Obtain the final approved source, confirm mappings,
  duplicate handling, user/Person ownership and membership identifiers, then
  preview and approve the destination import. Use
  `scripts/import_user_people.php` and the agreed account-migration workflow;
  retain import counts, warnings and reconciliation results. See
  [SOURCE_DATA.md](SOURCE_DATA.md) and
  [ONBOARDING_LIVE_ROLLOUT.md](ONBOARDING_LIVE_ROLLOUT.md).
- [ ] **Import Horses.** Obtain the final approved source, confirm name/ID,
  ownership/email matching, duplicates and required logbook/qualification data,
  then preview and approve `scripts/import_horses.php` on the destination.
  Reconcile imported Horses against their intended People/accounts. Do not
  assume the horse importer supplies every historical/logbook field.
- [ ] Confirm the final imported People/Horses and relationships are retained,
  then permanently retire the pre-launch reset using its private disable marker
  and config removal. Verify the Tech card is absent and reset requests return
  404 **before any real memberships or payments**. Do not reset/replace this
  database once genuine transactions begin. The zero-transaction check above is
  the cleanup baseline, before any separately approved genuine opening-balance
  allocation or live receipts.

## Stripe readiness and domain cutover — findings from 7 December 2026

- [ ] **Fix normal basket payment fulfilment before opening live payments.**
  The inspected development `stripe_misc_webhook.php` only completes
  miscellaneous Payment Requests. Normal basket bookings still depend on the
  customer returning to `checkout_complete.php` with their pending checkout in
  the PHP session. Add durable, idempotent webhook completion for basket orders;
  verify a paid order is recorded once even if the browser closes, the session
  is lost, or webhook and browser return arrive together. Make/test/commit the
  reusable fix on development, then deploy the approved source to staging.
- [ ] Agree whether to enable live payments at `ildra.witecanvas.com` a day or so
  before the final-domain launch. If chosen, that installation/database becomes
  the production transaction store immediately and must carry through cutover.
  Development remains in Stripe test mode. This item records the proposed
  sequence; it does not enable live mode.
- [ ] Set the matching live publishable key, live secret key and live webhook
  signing secret in destination private configuration. Reconcile outstanding
  test checkouts before changing modes; test-mode objects/sessions do not become
  live objects by changing keys. Check Stripe account activation and currency.
- [ ] Register and verify a publicly accessible live-mode endpoint for
  `checkout.session.completed` **snapshot** events. At present the handler
  accepts one `webhook_secret`; separately registering both domain URLs produces
  two different secrets, so both cannot simply share the current single-secret
  configuration. Either explicitly implement/test dual-endpoint support, or use
  one live endpoint and update that endpoint's URL at cutover.
- [ ] For the one-endpoint route: initially use
  `https://ildra.witecanvas.com/stripe_misc_webhook.php`; at DNS/TLS cutover update
  the same endpoint to
  `https://enduranceridingireland.com/stripe_misc_webhook.php`, retaining its
  signing secret unless deliberately rotated. Verify signature handling,
  successful deliveries, retries and duplicate protection. Webhooks must respond
  directly: Stripe treats redirect responses as failures. See
  [Stripe webhooks](https://docs.stripe.com/webhooks) and the existing
  [deployment webhook notes](DEPLOYMENT.md#stripe-webhook-addresses-for-development-staging-and-live).
- [ ] Keep the staging hostname available for browser returns from Stripe
  sessions created there until they have settled/expired. Return URLs are fixed
  when sessions are created, and the current basket flow also depends on that
  hostname's PHP session. Check both domain certificates/routing and preserve
  transaction records through cutover.
- [ ] **Decide the live payout/collection process.** The inspected admin Stripe
  Fulfilment Collect functions are test-mode only; live API keys do not enable
  them. Agree whether Stripe Dashboard/automatic payouts are used for launch or
  separately implement and approve live application collection support. Verify
  the chosen process before relying on it operationally.
- [ ] Verify end-to-end recording, entitlements, receipts and reconciliation
  through the approved payment acceptance procedure, including a customer who
  does not return from Checkout. Confirm live webhook deliveries succeed; an
  unsigned request receiving Invalid signature only demonstrates reachability.

## Before deployment

- [ ] Confirm the destination hostname, database and release commit. Back up the
  live database, private configuration and uploaded files.
- [ ] Push the approved development commits and deploy using `git pull --ff-only`.
  Do not copy the development database over live or apply reusable source fixes
  directly on live/staging.
- [ ] Include the follow-up receipt change when it has been reviewed and committed;
  it is supplied with this readiness release in `checkout_complete.php`.

## Onboarding rollout: required decision before live invitations

- [ ] Follow [ONBOARDING_LIVE_ROLLOUT.md](ONBOARDING_LIVE_ROLLOUT.md) for the
  agreed populate-first, DNS-cutover, then-invite sequence. Production rollout
  support now uses the destination's private `account-migration.php` opt-in;
  it remains disabled until explicitly configured and enabled.
- [ ] Keep Import workspace, destructive onboarding resets and the per-user
  testing reset restricted to development. Do not copy
  `../private/import-workspace.php` or enable its development reset opt-in on live.
- [ ] If the agreed pre-launch Test Data Reset is needed at `ildra.witecanvas.com`,
  use only its separate [private opt-in](PRELAUNCH_TESTING_RESET.md). Retire it
  with the disable marker and remove its config before accepting real
  memberships/payments; verify the Tech card is hidden and endpoint returns 404.
- [ ] For the approved production release, initialize the onboarding schema and
  initial campaign/page-copy rows in the destination after backup. The additive
  schema files are:
  - `migrations/2026-11-17-account-migration-pilot.sql`
  - `migrations/2026-11-17-internal-record-notes.sql`
  - `migrations/2026-11-17-migration-horse-reviews.sql`
  - `migrations/2026-11-17-migration-horse-choices.sql`
  Current development initializes these through `ensureMigrationTables()`;
  use `php scripts/prepare_account_migration.php --check`, then `--apply` after the destination backup. SQL table
  creation alone neither imports accounts nor sends invitations.
- [ ] Agree the final source exports, import mappings, duplicates and user/Person/
  Horse ownership. Store sources outside the public web root; preview and approve
  data operations separately. See [SOURCE_DATA.md](SOURCE_DATA.md). The standalone
  user/horse import scripts are supplied by the later production-readiness release,
  not by `18737f2`; their private CLI opt-in is separate from invitation sending.

## Settings and editable content to enter or transfer deliberately

These values are database content; Git does not transfer development edits.

- [ ] **Admin → Onboarding:** review Welcome heading/message, Password & user
  settings, Person, Horses, Shares, Finish and Thank you. Review the separate
  account-closure explanation and invitation subject/body in Account Migration
  after enabling the production editor for Developer/Superadmin.
- [ ] **Onboarding → Settings:** choose Enable Horses, Enable Shares and the shared
  Show Blank Pages setting. Code defaults are Yes / Yes / No respectively.
- [ ] **Admin → Memberships:** review names, descriptions, costs, publication state,
  eligibility and admin-only status. Descriptions supply Membership Information.
  Set order to Adult 10, Adult 66+ 20, Youth 30, Child 40, Supporter 50.
  Check the Youth name: development currently says **Youth 18 - 22**.
- [ ] Confirm membership purchase/renewal year and the published Horse Logbook
  product's year and price in the destination's settings/catalogue.
- [ ] **Pricing Schemes → Master Ride Classes → Calendar descriptions:** transfer
  PR = Pleasure Ride (PR), VPR = Vetted Pleasure Ride (VPR),
  CTR = Competitive Trail Ride (CTR), ER = Endurance Ride (ER).
- [ ] Review destination admin menu visibility/role permissions for Onboarding and
  the account migration area. Local menu customizations remain destination data.

## Email and payment environment

- [ ] Review the live sender, transport choice, per-email-type routing and private
  SMTP/SES credentials. Check the existing SES setup and delivery using an
  explicitly approved recipient; see [EMAIL_DELIVERY.md](EMAIL_DELIVERY.md).
- [ ] Set **Settings → Campaign Email → Public base URL** to the intended live
  HTTPS origin so scheduled email links are absolute and correct.
- [ ] Explicitly agree when to remove the global test redirect. Development's
  `clients@truska.com` test destination must not unintentionally receive live
  customer mail. Use the private rollout delivery mode and the agreed DNS cutover first.
- [ ] Verify destination campaign sending switches and CLI cron jobs before
  enabling automatic sends. Check authentication/recovery links use the intended
  live domain. Approved auth origins already include enduranceridingireland.com;
  no origin code change is needed for that listed hostname.
- [ ] Verify live Stripe configuration, webhook signing secret/endpoints and
  payment mode using the existing deployment/payment procedure. The receipt
  layout change itself needs no Stripe setting or database migration.
- [ ] The separately committed SES delivery-report/webhook enhancement needs its
  additive tables and private AWS/SNS configuration. Follow
  [EMAIL_DELIVERY_STATUS.md](EMAIL_DELIVERY_STATUS.md); verify the destination
  subscription/event destination before expecting delivery/bounce updates.

## Filesystem and automatic setup

- [ ] Verify newly deployed PHP/assets are readable by the actual PHP/web user.
  Served files normally use mode 664 on this project; ACLs do not travel in Git.
- [ ] Verify existing image-upload directories are writable by PHP. For Ride
  Report galleries specifically create/check
  `filestore/images/news/{original,lg,md,sm,xs}` and perform the real PHP-user
  write checks in [DEPLOYMENT.md](DEPLOYMENT.md#ride-report-gallery-storage).
- [ ] Verify `/scripts/` remains denied over HTTP; operational jobs use PHP CLI.
- [ ] Open **Admin → Memberships** after deployment. Its shared setup automatically
  creates `membership_types.display_order` and initializes the requested order
  once, provided the database account has the existing schema-change privileges.
  **No separate manual membership-order SQL migration is required.** Later admin
  order edits are retained.
- [ ] No extra manual schema migration is introduced by the unified preference,
  receipt labels, Committee organiser, quarter-hour controls, image-delete buttons
  or sticky sidebar changes. They still depend on the site's existing baseline.

## Final live acceptance

- [ ] Use an approved test account to check invitation → combined password/name →
  People → enabled Horse/Share stages → Finish. Verify resume after sign-out.
- [ ] Check the one Ride Reminders and Updates choice: initially On for first
  onboarding/new registration; an explicit Off choice stays Off and saving sets
  all three existing category flags together. Existing records are not bulk opted in.
- [ ] Check membership order on `/pages/membership`, `/memberships` and dropdowns;
  check Membership Information shows names/descriptions in that same order.
- [ ] Check Buy a Logbook, Logbook not Required, Remove Horse and name-change popup;
  check ownership, basket contents and Next. Completion Close must reach My Account
  without a second Close.
- [ ] Verify basket → checkout → receipt shows the correct member/horse names,
  membership type and prices. Confirm payment/entitlements once through the
  approved payment test procedure; this checklist does not authorize a real charge.
- [ ] Check a test unsubscribe link clears the three optional categories while
  essential entry messages remain separate. Confirm actual email receipt/logs.
- [ ] Retain the release reference, backup locations and acceptance results before
  inviting the real user population.

Receipt verification: `php scripts/tests/checkout_receipt_labels.php` renders the
actual receipt item template with synthetic basket/stored-metadata items; it
does not connect to the database or payment provider.
