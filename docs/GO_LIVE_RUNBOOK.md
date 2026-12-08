# Go-live runbook: clear, inspect, import, inspect, launch

Working operator instructions, started 8 December 2026. Amend this document as
rehearsals reveal omissions. This runbook starts with the approved fresh-data
clear-out. Each STOP is a manual inspection gate, not an automatic next step.
No cleanup/import command sends invitations or authorizes payments.

## 1. Choose the installation and stop activity

Start on development. Later use the same committed CLI source on staging:
make/test/commit/push reusable corrections on development, then deploy on staging
with `git pull --ff-only`. Follow DEPLOYMENT.md, including destination backups,
public-file readability and actual gallery upload-directory writability checks.
Never fix shared cleanup/import source directly on staging.

Confirm the physical checkout and database. `php scripts/launch_cleanup.php`
prints both and makes no changes. It does not run application bootstrap or DDL.
Do not copy the development database, private config or opt-ins onto staging.

Stop test bookings, checkouts, imports and email jobs for the whole window.
Resolve/wait out outstanding hosted Stripe checkouts and delayed returns/webhooks.
Database locks only cover the command's execution; they cannot stop a later
browser return, external worker or Stripe session. No Stripe-side transactions,
payouts, refunds or customers are changed by this routine. If old checkouts exist,
do not claim a clean baseline until they can no longer recreate history.
Close old basket/checkout tabs; a normal Account tab can be refreshed afterwards.
Do not change site content/settings as part of cleanup.

## 2. Preview the clear-out

From the chosen web checkout:

```bash
php scripts/launch_cleanup.php
```

Review `root`, `database`, each retained user and its reasons, retained Person IDs,
and every deletion count. Save the preview SHA for the reviewed snapshot.

The CLI routine removes operational finance/credits/debits/opening balances,
Payment Requests, redemptions, bookings/items/results, memberships, logbook
purchases, horses other than system horse ID 1, and unretained people/users.
It also removes their operational history: baskets, shares, migration progress,
invitations, horse reviews/choices, recognition/award applications, record notes,
email logs/delivery records, loyalty cards and local Stripe customer mappings.
Authentication tokens belonging to deleted users are removed.

Retain protected logins and accounts referenced by preserved records, including
event organisers, content authors and task/campaign authors. The preview explains
each reason. Retain each such account's uniquely name-matching Person (needed for
organiser contact details), plus explicitly linked People in preserved data.
Unrelated household People are removed even when owned by a retained account.
Ambiguous matching People or unreviewed active references stop the routine.
Retained account credentials and Person details stay unchanged, except that old
Person membership numbers are cleared along with membership entitlements.

Preserve events and organiser links, venues, pricing/locks/rows/schemes, ride
classes, component definitions/links, all website/help content, media/files,
products/types/qualifications, campaign definitions and other settings.
Historical audit evidence, historical `_backup_` tables and `x-source-` tables
remain; these are not active membership, booking or account-balance history.
Existing coupon definitions remain; review any populated coupon configuration
and its usage counters separately before launch (development had no coupons).
No primary keys are reset. The only changed setting is `next_member_number=1001`:
the next new membership receives 1001. Preserve the horse-number counter to avoid
reusing permanent logbook numbers. Imported horses receive no number until their
first successful purchase/renewal.

## 3. Apply this exact reviewed preview

Use the literal root/database/SHA from the preview, not the example development
values on another installation. `--quiet-confirmed` records the operator's actual
confirmation from step 1; it does not stop activity itself.

```bash
php scripts/launch_cleanup.php --apply \
  --expect-root='<root from preview>' \
  --expect-db='<database from preview>' \
  --preview-sha='<preview_sha from preview>' \
  --quiet-confirmed --confirm='CLEAR PRELAUNCH DATA'
```

The command takes the shared import/reset advisory lock, locks all database
rows/gaps, rechecks the preview, and writes a full schema/data JSONL backup to
`../private/launch-cleanup-backups/` (file mode 600). It flushes the complete backup
to disk before deletion. It refuses nontransactional tables and changed previews.
Deletes, membership-number clearing and counter update happen in one transaction.
Before commit it checks deletion counts, retained identities, preserved table
hashes and every other setting. Errors roll back the database.
Only `COMMITTED` confirms success; a backup file alone is not evidence of commit.
Keep the private backup securely. Recovery requires deliberate schema/data
restoration while the site is quiet; there is no web restore tool.

## 4. STOP — inspect the clean site

Refresh the Account and admin pages. Confirm:

- Protected login and necessary organisers remain usable; organiser contact
  details and event links still work.
- No transactions, credit/debit balances, Payment Requests, entries/bookings,
  memberships, logbook purchases or operational horse records remain.
- Only the previewed retained People/accounts and system horse remain.
- Events, dates, venues, pricing, components, pages, help and settings are intact.
- Next membership number is 1001. No new membership has been purchased merely
  to test the counter.

Run the preview again: all proposed deletion counts should be zero. Retain the
command output/backup reference. **Wait for the user's inspection and approval
before preparing/applying the next import.** Do not automatically reimport.

## 5. Preview and import fresh accounts/People, then horses

After the inspection gate, follow SOURCE_DATA.md, IMPORT_WORKSPACE.md and
ONBOARDING_LIVE_ROLLOUT.md. Upload unchanged originals privately under a dated
`../private/source-data/` delivery folder. Review mappings, duplicates, conflicts
and ownership. Preview users/People first, then horses; apply only the reviewed,
authorized batches. Importing does not allocate membership/logbook numbers,
renew anything, send invitations or import financial history. The explicitly
approved 2026 entitlement mapping below is separate from a paid renewal.

### Agreed user/People delivery mapping — 8 December 2026

Delivery: `../private/source-data/validated-user-person-import (2).csv`.
733 rows, unique valid normalized emails; one exact protected account match
(user 2), leaving 732 possible new accounts. Seven rows have missing names
(CSV lines 29, 41, 199, 281, 655, 663, 680). The authorized test includes them
with missing values preserved; collect their names during guided onboarding.

The optional Membership Year column is meaningful: 65 rows marked 2026 must
receive imported 2026 membership entitlements so Account offers renewal for
2027 under the configured rollover rule. Blank years (668 rows) create no
membership entitlement. All imported People keep `member_number=NULL` until
an actual purchase/renewal; importing historical entitlement must not call the
normal number-allocating purchase helper. Keep `next_member_number=1001`.
Do not recreate historical payments, financial ledger movements or bookings.
Membership type is absent from this CSV and must remain unknown: do not assign
Adult/Child/Supporter or infer a category. The user chooses an available current
type during renewal. This also applies in future years when the previous type
has been removed, unpublished or made unavailable online. The CLI importer now accepts this optional year column. It uses category ID 0
as an explicit unknown-category marker, supported by existing LEFT JOIN and
renewal-choice behaviour. Membership amount is zero, purchase date is NULL
(unknown), and category-specific ride/voting privileges are not inferred.
`--allow-incomplete-names` explicitly permits the seven incomplete rows; the
default remains strict. Source originals remain unchanged.

Keep import backup/receipt files. After a clear-out, old horse receipts can point
to deleted IDs: reconcile those mappings before a repeat import. Never silently
reuse/delete old receipts or assume file presence means its prior import committed.
Review retained protected/organiser accounts as existing matches rather than
replacing them. Import opening balances only through their separate reviewed
process if expressly requested; their upload is not authorization to import.

STOP again to inspect counts, matching, People, horse ownership and account
screens. Repeat cleanup/import only while this remains pre-launch test data,
with a fresh preview, backup and inspection gate on each pass.

## 6. Complete destination launch acceptance

Continue LIVE_SETUP_CHECKLIST.md and ONBOARDING_LIVE_ROLLOUT.md: product prices,
rollover dates, onboarding wording, email routing, payment fulfilment, DNS/TLS,
redirect/direct-delivery review and explicitly approved invitations/payments.
Resolve the outstanding payment/webhook acceptance items in the existing notes.
Retire the existing admin test-reset tools per PRELAUNCH_TESTING_RESET.md before
real memberships/payments. This CLI cleanup is also pre-launch only: never rerun
it once the installation holds real customer data or real transactions.

## Development execution record — 8 December 2026

User authorized clearing horses and confirmed they were the only active tester,
with no transaction in progress. CLI cleanup committed on development `c3ildra`
at physical root `/var/www/clients/client3/web7/web`.

Backup (private):
`../private/launch-cleanup-backups/cleanup-20261208-125911-2ad758850c1b.jsonl`

Backup complete marker and mode 600 verified; SHA256:
`fdb191ea838a181e7894093174d26dd60990d6d07e7a2ee51f03538a226ce081`.

Removed 5 users, 9 People, 9 horses, 7 bookings, 10 booking items, 14 finance
transactions, 1 balance row, 2 memberships and 12 logbook purchases, along with
operational history listed in the preview. Retained protected user 2, matching
Person 30 and system horse 1. Fresh post-commit checks: users/People/horses each
1; financial transactions/balances/bookings/items/memberships/logbook purchases
all 0. Next membership number 2001; horse counter unchanged at 1001.

All preserved tables were hash-checked before commit, including the unchanged
5 events, 38 event pricing rows, 7 component definitions, 23 pages and 27 help
articles. Other settings and retained user rows were compared unchanged.
Temporary-table regression checks passed for scoped deletion, protected/organiser
retention, matching contact preservation, untouched settings/content, 2001,
repeat runs, rollback, stale preview and unknown-reference refusal.

**Clear-out inspection approved by the user before the subsequent import below.
No staging cleanup/deployment has been performed.**

## Development users/People import — 8 December 2026

The user authorized applying the supplied delivery while away and inspecting the
results afterwards. The seven incomplete-name records were retained for this
rehearsal; missing names remain empty, with no fabricated names.

Preview (read-only):

```bash
php scripts/import_user_people.php '../private/source-data/validated-user-person-import (2).csv' --allow-incomplete-names
```

Authorized apply command (development only for this execution):

```bash
php scripts/import_user_people.php '../private/source-data/validated-user-person-import (2).csv' --allow-incomplete-names --apply
```

Source SHA256:
`fca719320654ca299c390609bba5df42467ae750508a952b5d2306f97ba6566b`.
The transaction created 732 ordinary User accounts, 732 People and 65 unknown-type
2026 memberships, preserving protected user 2 and Person 30 exactly. Total users
and People are 733 each. All member numbers remain NULL; next number is 2001.
All 65 entitlements offer Renew for 2027 and require a current category choice.
No category-specific ride/voting rights were invented from the year-only source.
Rows without 2026 have no entitlement. All 733 rows match on a read-only rerun
without proposing new users, People or imported entitlements.

Full pre-import backup and receipt, private mode 600:
`../private/import-workspace-backups/accounts-20261208-131325-d1bbd274958fbd8f.jsonl`
and the same path plus `.receipt.json`. The per-row apply output is in private
`validated-users-20261208-apply.log`, with a private comparison baseline alongside.
A final correction set the initially assumed historical purchase dates to NULL
because the source supplies no purchase date. Its private before-images are in
`accounts-20261208-import-date-correction.json`; the reusable importer and test
now require NULL for unknown dates.

Post-import checks verified every source row, all entitlements, blank numbers,
exact protected-user/Person preservation, complete private backup/receipt and
unchanged hashes for every other table, including finance, content and settings.
Parser/writer tests used temporary tables only and cover missing-name opt-in,
optional years, unknown category, NULL purchase dates, protected identities,
number preservation, safe repeats, rollback and ownership conflicts. Actual
Account renewal logic tests cover absent/retired types and future-year rollover.

**Current gate: STOP for user inspection of the imported users/People and 2026
renewal prompts. No horses, opening balances, invitations, payments or staging
operations were performed as part of this users/People import.**

## Historical horse delivery preparation — 8 December 2026

The horse CLI importer supports separate historical year columns and the
`Registrant email` header; see IMPORT_WORKSPACE.md. Test cases for 2024/2025/2026
history, stable horse/logbook receipt mappings, rollback, no allocated numbers
and December Renew/Buy behaviour pass using temporary tables.

Candidate delivery `../private/source-data/horse-logbooks-full (1).csv` contains
62 horses and 81 supplied annual entitlements (38 for 2025, 43 for 2026). It has
no 2024 column. The user initially pasted the unchanged user/People delivery
path; confirmation of using the horse file with only its supplied years is
pending. Source row 50 contains two registrant emails; rows 37–38 refer to an
account missing from the users delivery. Do not guess ownership or create an
account without the reviewed identity. Hold the import until these decisions
are resolved. Keep originals unchanged and document any corrected delivery
privately alongside its source; retain the mapping/backup receipts after apply.

No horse import has been applied at this preparation stage.

## Development horse import completed — 8 December 2026

The user confirmed there is no 2024 history in this delivery, authorized bypassing
Roxy (ambiguous managing account) and ignoring the two horses with a missing
account so they can be added manually, and explicitly requested the import.

A private derived delivery preserves every unexcluded value:
`../private/source-data/horse-logbooks-full-test-approved-20261208.csv`.
Its mode-600 `.notes.json` sibling records original and approved hashes, original
CSV row numbers 37, 38 and 50, excluded values and the user's decision. The
original `horse-logbooks-full (1).csv` remains unchanged. Future reruns must use
this approved copy and its immutable receipt; do not inadvertently reintroduce
excluded rows or reuse a receipt after a destructive reset.

Applied on development only:

```bash
php scripts/import_horses.php ../private/source-data/horse-logbooks-full-test-approved-20261208.csv --apply
```

Committed 59 horses across 45 existing managing accounts and 78 historical
entitlements: 36 for 2025 and 42 for 2026. Both years are retained for the 19
horses marked in both columns. Total horses are 60 including the unchanged
system horse. All 59 imported horses offer Renew Logbook for 2027 under the
configured 1 November rollover. Permanent horse logbook numbers remain NULL;
next number stays 1001 until an actual purchase/renewal allocates it.
Historical entitlements have zero amount, unknown product ID 0 and NULL purchase
date, with no financial transactions or invented dates.

Full private backup:
`../private/import-workspace-backups/horses-20261208-142637-96a6f74026507c45.jsonl`.
The source-hash-keyed `horse-source-<sha256>.json` receipt in the same directory
maps every horse and supplied year to target IDs. Private preview baseline and
apply log are `horses-approved-20261208-baseline.json` and
`horses-approved-20261208-apply.log`. Backup completion and mode 600 were checked.

Post-commit checks verified every source horse/year, Renew state, blank permanent
numbers, safe rerun mapping and unchanged hashes for every table except horses
and their annual logbook entitlements. Users, People, membership entitlements,
finance/balances, counters/settings, events, components/pricing and content all
remain unchanged. Existing/system horse rows were compared exactly. Regression
checks used temporary tables only and passed before apply.

**Current gate: STOP for user inspection of imported horses/logbook history.
Roxy and the two missing-account horses remain unimported. No legacy opening
balances, invitations, payments or staging operations were run.**

## Import preference correction — 8 December 2026

The user confirmed the supplied users had Ride Reminders and Updates enabled on
the old site and requested that choice be enabled for all imported records.
Future account/People inserts now set all three underlying optional email flags
to 1; normal reruns preserve existing choices and subsequent opt-outs.

Applied the explicit one-off correction to all 733 imported users and 733 People
using the account-import receipt IDs, with private before-images in
`../private/import-workspace-backups/ride-updates-on-20261208-144005-2e4657f0c0.json`.
All flags were verified enabled before commit. Other identity fields (apart from
updated timestamps) and every other table were verified unchanged. No email was
sent. Temporary-table import tests also verify preservation of a later opt-out.

## Membership starting-number correction — 8 December 2026

Final user instruction: the first membership number after the next fresh
clear-out/import must be **1001**, superseding earlier 2001 and 1000 instructions.
The CLI cleanup and its regression test now reset `next_member_number` to 1001.
The import itself allocates no numbers; the first actual purchase/renewal after
that clear-out receives 1001. Historical execution records above retain their
original counter values. Do not rerun cleanup merely to change this counter.

At the user's request, the already allocated test number and current development
counter were left unchanged. No database correction was applied.

## Development onboarding test links — HTTPS proxy correction

For browser rehearsal through the development proxy, use
`https://dev-ildra.witecanvas.com:28086/migrate.php?invite=<token>`.
Port 28085 is HTTP; 28086 requires HTTPS. An earlier manually supplied HTTP link
could lose its invitation session when an existing Secure PHPSESSID cookie
prevented an insecure replacement. This failure was reproduced in an isolated
browser context; the same invitation reached the password form over HTTPS on
28086 with a Secure session cookie. No invitation reset, password change or
onboarding submission was needed for diagnosis. Canonical email origins remain
controlled by the existing environment configuration; this is the local proxy
address for the user's development test, not a production-domain change.
