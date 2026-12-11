# Onboarding rollout: populate first, change DNS, then invite

Agreed sequence, 20 November 2026: populate the destination installation while it
is reached as `ildra.witecanvas.com`, then switch to
`enduranceridingireland.com` before sending real migration invitations.
No live database, DNS, email routing or credentials were changed while preparing
this release. Source preparation is separate from actually deploying it.

## 1. Prepare the destination without enabling invitations

Back up the destination database, private configuration and filestore. Deploy the
approved development commits using `git pull --ff-only`; follow DEPLOYMENT.md,
including the gallery storage checks if those features are being deployed.

Copy `config.account-migration.example.php` to
`../private/account-migration.php` **on the destination**. Fill in:

- Actual canonical `web_root` (the result of `realpath()` for that installation).
- Actual `database` name and an existing active Developer/Superadmin's
  `operator_user_id` for command-line imports.
- `host`: `enduranceridingireland.com` and
  `public_origin`: `https://enduranceridingireland.com` for the final rollout.
- `enabled`: **false**. `allow_imports`: **false** initially.
- `delivery_mode`: `redirect` until rehearsal and DNS/TLS checks are complete.

Keep this private file readable by the destination PHP/CLI account, outside the
web root, with local private-file permissions. Do not copy the development
`import-workspace.php` opt-in. Do not copy the development database over live.

Run the additive schema check from the destination web directory:

```bash
php scripts/prepare_account_migration.php --check
```

Confirm its destination/database output. After the destination backup, prepare
schema and initial draft rows:

```bash
php scripts/prepare_account_migration.php --apply
```

This prepares authentication and onboarding dependencies, campaign/record-note/
horse-review tables and initial draft rows. It does not import or enroll accounts,
change passwords, send email or enable the migration admin screen. Existing
baseline site schema is still required.

## 2. Populate and review imports

Put the final approved exports in the destination's `../private/source-data/`.
Read SOURCE_DATA.md and IMPORT_WORKSPACE.md first. The account importer expects
email/first-name/surname CSV columns; the horse importer expects Horse name and
Email address. These scripts are not a general importer for every old-system
field or financial history. Opening balances use their separate reviewed process.

Set `allow_imports` to **true** temporarily. `enabled` remains **false**. Create
`../private/import-workspace-backups/` with private permissions and verify that
the command-line operator can write there. Actual imports create full private
backups and receipt/mapping files. Preserve these with the source exports.

Preview, review conflicts/ownership and obtain approval of the proposed data
operations before using --apply:

```bash
php scripts/import_user_people.php ../private/source-data/approved-users.csv
php scripts/import_horses.php ../private/source-data/approved-horses.csv
```

Apply the approved users/People import before horses, then preview again to check
stable matching. File receipt/mapping checks protect horse reruns; existing
accounts are preserved rather than overwritten. Imported accounts are not emailed
or forced into onboarding merely by importing them. Set `allow_imports` back to
**false** after the final validated import. Do not use development reset tools on
production data. Development import/onboarding reset tools stay blocked outside
development. The agreed pre-launch Test Data Reset has its own narrowly pinned
[private opt-in and mandatory retirement](PRELAUNCH_TESTING_RESET.md).

## 3. Review destination settings and content

Complete LIVE_SETUP_CHECKLIST.md. In particular review:

- Membership names, descriptions, order, prices, eligibility and purchase year;
  published Horse Logbook year/price.
- Admin → Onboarding wording, Welcome heading/message, optional-page switches.
- Private SMTP/SES credentials, sender, per-type email routing, Stripe settings,
  and the email/booking acceptance checks.
- Invitation draft and closure explanation once the migration admin screen is
  enabled. No invitations are sent by saving a draft or opening the screen.

A rehearsal on `ildra.witecanvas.com` is supported if needed: change both private
`host` and `public_origin` to that exact hostname/HTTPS origin, use
`delivery_mode=redirect`, enable the global email test redirect to an approved
address, and then explicitly set `enabled=true`. Migration admin and sending
require an active Developer or Superadmin; ordinary Admin/Manager cannot send.
Test only the approved accounts. Disable the rollout again before changing host.
Do not send real-user batches until the final domain is verified.

## 4. DNS cutover and final invitation enablement

Before enabling direct sending:

1. Confirm final DNS and a valid HTTPS certificate for
   `enduranceridingireland.com`; verify public/account/password-recovery URLs.
2. Set private `host`/`public_origin` to the final values above. The exact installed
   root/database must still match. Do not enable development workspace resets.
3. Set Campaign Email Public base URL to `https://enduranceridingireland.com`.
   Confirm sender identity/DKIM and destination delivery settings. Review cron
   sending switches before enabling automated mail.
4. Explicitly disable the global email test redirect, and set private
   `delivery_mode` to **direct**, only when ready to deliver to intended users.
   The application blocks a mismatch: it never silently converts a direct batch
   into a redirected batch or a redirected rehearsal into direct delivery.
5. Set private `enabled` to **true**. Keep `allow_imports=false`.
6. As Developer/Superadmin open Emails → Account migration, save/review draft and
   wording, select approved accounts and Preview. The UI explicitly states direct
   delivery and lists intended recipients. Check personal links use the final
   domain. Then use the explicit Send button for the reviewed batch.

A send preview expires after 15 minutes and pins the operator, campaign revision,
recipient snapshots and delivery target/mode. Changing redirect settings requires
a new preview. The email sender rechecks the target/mode immediately before
transport. New invite links remain single-use and account-bound, expiring 90 days after
their original send. Reminders reuse the original email/link without extending
that expiry; keep the original hostname and Email history available for that
window. Expired links direct people to Login and Reset password. Saving/importing/configuring never sends mail on its own.

## Separate email reporting enhancement

Core SES sending is already committed (`a4ff24a`). The separately committed
`email_delivery_status.php`, `email_ses_feedback.php`, `email_ses_webhook.php`,
admin panels and associated migration/tests add acceptance/delivery/bounce status
and signed SNS feedback. They are not required for onboarding invitation delivery
and were committed separately from the production-readiness change. Review
EMAIL_DELIVERY_STATUS.md separately before their AWS/SNS rollout.

## Verification performed on development

Offline destination/role/redirect-policy tests, send-time mode checks, receipt
rendering, and temporary-table invitation/onboarding/import regression checks.
No real import, payment, email delivery or destination configuration change was
performed. Destination acceptance, DNS/TLS and an explicitly approved delivery
check remain manual cutover steps.

## Reminder rounds and cancellation

After the initial sends, use **Resend emails to anyone who has not onboarded**
on Account migration. Choose the minimum days since the last email (for example
5, 10, 20 or 30), preview the oldest eligible batch of up to 100, then explicitly
Send. Continue with further batches as needed; recently reminded users are
excluded by the minimum-days filter. Completed/closed, cancelled, expired and
uncertain deliveries are excluded. This is manual batch work, not a cron job.
Cancel invitation stops a specific account's setup links/reminders without
removing its data. See ACCOUNT_MIGRATION_PILOT.md for the current 90-day policy
and password-recovery path. No database migration is needed for this update.

## Opt-out sentence in the invitation

Insert `{{leave_ildra}}` into the campaign before the first send. It renders the
whole requested sentence with a unique “click here” link. Opening is read-only;
confirmation archives the account and imported Person, records the onboarding
rejection and stops reminders. Manual user archives also revoke onboarding.
Existing saved campaign text is not overwritten during deployment. Reminders
reuse the originally sent message, including its original links.

## Jailed cron installation paths — 11 December 2026

The automatic migration worker validates each run through
`processMigrationMailQueue()` → `migrationMailValidateRun()` →
`migrationAuthorizeAdmin()` → `migrationEnvironment()` →
`migrationProductionEnvironmentAllowed()`. Normal HTTP/host CLI execution sees
`realpath(__DIR__)` as the host installation root. Jailkit cron can see the same
installation as `/web`, so a strict comparison against the pinned host root
previously rejected it with “Account migration is disabled in this environment.”

The destination may now explicitly map a **CLI-only** root alias in its existing
`../private/account-migration.php`. Keep the host `web_root` pin unchanged. Add
only this credential-free fragment to that private array on the affected live
installation, preserving all other entries:

```php
'web_root' => '/var/www/clients/client1/web4/web',
'cli_root_mappings' => [
    '/web' => '/var/www/clients/client1/web4/web',
],
```

An alias is accepted only when PHP's real SAPI is `cli`, the observed real root
exactly matches a mapping key, and its target exactly equals the pinned
`web_root`. Paths must be absolute and contain no empty, dot or parent components.
No prefix, wildcard or universal `/web` exception exists. Database name, enabled
opt-in, approved host/HTTPS origin, operator's current active role, delivery mode,
reviewed campaign revision and redirect destination still have to match. HTTP
requests cannot use the alias. Import authorisation/preparation keeps its existing
exact-root check; this mapping is used by the migration runtime validation path,
not as a general import, database or server configuration override.

Do not replace the pinned root with `/web`, copy another site's private config,
or change database/SMTP credentials. The private mapping is destination-local
and must not be committed. `config.account-migration.example.php` documents the
optional key and leaves its mapping empty by default.

### Deploy and verify without sending

1. Back up the destination source/private rollout config and database according
   to DEPLOYMENT.md. Pull the approved development commit with
   `git pull --ff-only` in `/var/www/clients/client1/web4/web`. No SQL/schema
   migration is needed. Deploy account_migration.php and migration_rollout.php
   together with scripts/validate_migration_mail_run.php; verify file readability
   (normally 664). Do not patch shared source on live.
2. Identify the existing affected run by its recorded error and ID with read-only
   queries or Admin. Leave its paused/needs-review status unchanged. Add the
   exact private mapping above after backing up that private file. Preserve
   enabled, host, database, origin, delivery mode and all other existing values.
3. Set the actual reviewed run ID in the following commands (123 is only an
   example). From a privileged host shell, first check the host execution path,
   then the actual `web4` Jailkit shell context used by cron:

   ```bash
   cd /var/www/clients/client1/web4/web
   MIGRATION_RUN_ID=123
   /usr/bin/php8.4 scripts/validate_migration_mail_run.php --run-id="$MIGRATION_RUN_ID"
   su -s /usr/sbin/jk_chrootsh -c "/usr/bin/php8.4 /web/scripts/validate_migration_mail_run.php --run-id=$MIGRATION_RUN_ID" web4
   ```

   The second command must run as `web4` through `/usr/sbin/jk_chrootsh`; running
   host PHP against the host path alone does not verify the jail. It should
   report execution root `/web`, the unchanged host pin, PASS and exit code 0.
   The host command should report the exact canonical host root and PASS.
4. Recheck that the run status/counters have not changed as a result of validation.
   A PASS checks the same validator as the worker; it does not approve/resume a
   run or establish that the global sending switch is enabled. A run already
   marked Needs review stays that way. After verification, any restart remains
   the existing reviewed cancellation/new-preview workflow; do not reset claims,
   requeue already-delivered/uncertain recipients or alter historical evidence
   as part of this fix.

The new script requires PHP CLI and an explicit existing run ID. It loads the
installation's existing private database configuration through loadAppConfig(),
without bootstrap, session startup, schema helpers, transport or queue processing.
It starts a read-only database transaction and always rolls it back. Migration
redirect validation now reads just its two existing site settings, with the same
defaults/normalisation as getEmailSettings(), avoiding that general loader's schema
preparation. It prints no credentials or recipient list. It must not send email,
process a queue, change a run or change any records. Missing/mismatched config or
operator/campaign/delivery state returns a nonzero exit code.

Do not invoke `/web/cron/email_campaigns.php` as a verification command. No service,
jail permission, cron schedule or database credential changes are needed.
Development does not have live jail/data access; actual Jailkit verification is a
live Codex step. Synthetic coverage is
`php scripts/tests/migration_cron_environment.php` and
`php scripts/tests/migration_rollout.php`; the former includes a SELECT-only
fixture execution of the real validation-only script. The temporary-table
migration queue regression and offline email-delivery tests also pass, with all
mail simulated.
