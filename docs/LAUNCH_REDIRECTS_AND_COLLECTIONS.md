# Production canonical origin and live website collections

Development release prepared on 9 December 2026, building on live commit
`5b3b1db`. This is source-only: no schema migration, credential change, real
payment/payout or email is required to deploy it. Purchasing remains paused.
Opening-debit checkout changes are explicitly deferred and are not included.

## Canonical origin

The root `.htaccess` redirects only `enduranceridingireland.com` and
`www.enduranceridingireland.com` to `https://enduranceridingireland.com` when
needed. Permanent 308 redirects retain the path, original query string and POST
method/body. Development/staging hostnames and forwarded development ports are
unchanged. The scripts deny stays ahead of these rules. Existing old-page mapping
rules retain their own destination/query behaviour after canonicalisation.

Native Apache HTTPS, or an HTTPS=on environment established by trusted server
configuration, prevents a redirect on the canonical HTTPS host. A raw client
X-Forwarded-Proto header is deliberately not sufficient to bypass HTTPS. If the
live installation terminates TLS at a proxy, verify its trusted server-side HTTPS
indicator before deployment; never trust an arbitrary public forwarded header.
The web server needs both production host aliases, DNS and certificates for
both names so HTTPS www requests can reach the redirect. No vhost, DNS or
certificate change is performed by this source commit.

Login, sign-up and recovery URLs redirect before PHP creates sessions or checks
approved email origins. Recovery/reset query tokens are preserved. The canonical
Stripe and SES callbacks go directly to their existing handlers:

- https://enduranceridingireland.com/stripe_misc_webhook.php
- https://enduranceridingireland.com/email_ses_webhook.php

Register these exact HTTPS/non-www URLs with the providers; do not rely on a
provider following redirects for signed POST callbacks. No provider configuration
or signing secret is changed by this release.

## Collections in live or test mode

All three Stripe Fulfilment collection groups now support matching `sk_live_`,
`rk_live_`, `sk_test_` or `rk_test_` keys with the corresponding publishable key.
There is no test-mode-only collection restriction. A shared key-mode validator
in stripe.php is also used by durable checkout; its pricing/debit calculations
are unchanged. Development keeps its own private test credentials, and live
keeps its own private live credentials.

Existing page roles, finance.create_payout action permission, CSRF protection,
issued request keys, source-card available-balance checks, group limits, missing
fee/duplicate receipt/refund checks and global collection lock remain in place.
The Stripe balance and payout response must explicitly match the configured
mode and currency. New reservation metadata pins the mode, currency, original
amount/parameters and Stripe idempotency key before any POST. The function refuses
an outer database transaction so its reservation cannot remain uncommitted while
Stripe is contacted. Retry/status refresh cannot silently switch payment modes
or currency. Refresh also checks the returned payout identity and valid status.

Live mode displays a real-money warning, an explicit live-money acknowledgement
and Collect Live Funds. Test mode clearly says no real money will move. Both the
form and balance response carry their mode so a stale page fails closed after a
configuration switch. A status-only GET refresh does not create another payout;
an uncertain live POST retry requires the live-money acknowledgement.

Timeouts/5xx/ambiguous responses keep funds reserved. Recent uncertain requests
reuse the exact original Stripe parameters and idempotency key; requests at least
23 hours old are not blindly resent. Known payout IDs are retrieved, not recreated.
Only definite provider rejection or confirmed failed/canceled status releases
funds. A contradictory success response leaves the reservation for review.

New basket and Payment Request receipt metadata records verified Stripe mode.
Older receipts can establish mode from a mode-specific Checkout Session ID or by
verified fee retrieval. Mixed or unverified receipt/payout modes cannot authorise
collection from the currently configured Stripe balance; use Reconciliation to
review those records, without guessing or rewriting payment history. Fee retrieval
supports both secret and restricted keys and preserves unrelated metadata.
Restricted keys still need the actual Stripe permissions for balance/receipt reads
and payout creation; a provider denial is reported, never bypassed in application
code. This release does not alter private key permissions or credentials.

## Deployment and read-only verification

1. Live Codex reviews this source and takes the normal database, private config
   and uploaded-file backups. Keep public purchasing paused and do not click
   Collect or create a payment/payout during deployment verification.
2. Pull from main with `git pull --ff-only`. Deploy the entire commit together;
   no SQL migration or environment data copy is needed. Check `.htaccess` and all
   changed served PHP files are readable (normally 664). Permissions do not travel
   through Git. Verify existing keys privately; never print or copy them.
3. Check DNS, both production TLS names, Apache rewrite overrides and any trusted
   proxy HTTPS indicator. With redirects disabled in the HTTP client, verify
   HTTP and HTTPS www account URLs return one 308 to the canonical origin with
   the same path/query. Verify canonical HTTPS login/recovery URLs return directly.
   For example, read-only checks (no -L):

   ```bash
   curl -sS -D - -o /dev/null 'http://enduranceridingireland.com/account?auth=register&return=%2Fbookings'
   curl -sS -D - -o /dev/null 'https://www.enduranceridingireland.com/account?auth=reset-sent&x=1'
   curl -sS -D - -o /dev/null 'https://enduranceridingireland.com/account?auth=reset'
   curl -sS -I 'https://enduranceridingireland.com/stripe_misc_webhook.php'
   curl -sS -I 'https://enduranceridingireland.com/email_ses_webhook.php'
   ```

   Canonical webhook GET/HEAD requests normally return 405 (POST required), with
   no Location header. Do not send real signed events as a reachability test.
   Confirm development/staging URLs stay on their own hosts.
4. Refresh admin pages/forms. Check the three collection tabs show live mode and
   real-money wording on live, test mode on development. An authorised balance
   lookup is read-only; check the configured restricted key can read it. Check
   users without finance.create_payout cannot request collections. Do not submit
   a collection to test permissions or provider payout configuration.
5. Review the ledger/fee/mode indicators and destination email/payment settings.
   No old pending payout is expected at launch; if any ambiguous history is found,
   reconcile it before creating a new transfer. Leave purchasing paused for
   David's separate controlled launch acceptance. No opening-debit change is
   implied by this deployment.

## Tests

```bash
python3 scripts/tests/canonical_redirects.py
php scripts/test_live_collections.php
php scripts/test_live_collections.php --mysql
node scripts/tests/finance_monthly.cjs
php scripts/tests/durable_checkout.php
php scripts/tests/misc_payment_receipts.php
php scripts/test_auth_email_origins.php
php scripts/test_stripe_webhook_url.php
```

Canonical tests run actual isolated Apache HTTP and TLS vhosts with inert files:
production aliases, login/recovery queries, escaping, GET/HEAD/POST, direct callback
paths, unchanged development ports, trusted proxy TLS indication and spoofed header
rejection. Application PHP is never executed in those fixtures.

Collection tests use SQLite or connection-local MariaDB temporary tables and
mocked Stripe. They cover all four key prefixes across all three groups, permission
controls, balance/group limits, fee/mode reconciliation, persisted reservation,
duplicate requests, timeout after provider acceptance, exact retry parameters,
mode/currency switching, mismatched responses and the old uncertain-payout stop.
Browser fixtures check test/live wording, live acknowledgement, unchanged limits,
read-only users, unavailable balances and stale-mode rejection without submitting
real payouts. Durable checkout, Payment Requests, auth origin and webhook address
regressions preserve their existing coverage. No production changes are made.

Reviewed Stripe sources:
https://docs.stripe.com/api/payouts/create
https://docs.stripe.com/keys
https://docs.stripe.com/api/idempotent_requests
