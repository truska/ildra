# Ideal Postcodes address autocomplete

Added on 7 December 2026 for ride event entry and My Account Add/Edit Person
(including the primary-person contact completion form).

## Behaviour and credit usage

A new address shows **Find address**, where the user can type an address or
postcode. Suggestions appear automatically after three characters and a short
350 ms typing pause. Country selects United Kingdom or Republic of Ireland;
saved Irish Eircodes preselect Ireland. Irish search requires a suitable licence
on the provider key. Search suggestions appear as an open, scrollable list of
buttons. Arrow keys move between buttons without resolving an address. A click
or Enter on a suggestion resolves it and fills the separate address/postcode
fields. Those stored fields retain the existing desktop side-by-side layout
and mobile stacking. Manual entry remains available.

A complete saved address is prefilled with the search panel hidden. **Change
address** opens the empty search box, without requesting anything. Loading,
focusing, switching riders or submitting saved fields makes no provider call.
Suggestions use `/autocomplete/addresses` (no credit); only deliberate selection
uses `/autocomplete/addresses/{id}/gbr` (one lookup, unless cached). No postcode
lookup endpoint is used by this flow.

Successful suggestions and resolved addresses are cached in page memory and for
30 minutes in the signed-in session. Repeating a selected suggestion reuses its
resolved address. In-flight duplicate selections share one request. The backend
only resolves IDs previously offered in that session. Session limits per signed-in
user are 300 suggestion requests and 20 resolution requests per ten minutes;
cached results do not count. Session caches are bounded to 100 queries, 100
resolved addresses and 1,000 offered IDs.

Changing postcode clears the previous address to avoid a mismatched pair.
Selecting another rider resets search/results and restores that rider's visible
saved values. Existing privacy masking for linked riders remains intact.

Ride entries require address and postcode, retained separately as
`contact_address` and `contact_postcode` in entry metadata through existing
basket/purchase persistence. No database columns were added. The existing
Yes/No profile-save prompt includes missing address/postcode alongside missing
phone/emergency details. Yes saves address/postcode together when changed on an owned rider, or when
either field is missing. For linked riders with a complete private saved address,
that address remains protected. Other contact fields still only fill gaps. No
keeps the values only on the entry. The prompt lists both address and postcode
for an address-pair update, alongside any applicable missing contact fields. My Account
Add/Edit Person saves both fields through its existing save handler.

## Configuration

`../private/infox/infox.php` is private labelled text containing the API key.
`idealPostcodesKey()` reads it as text and never executes it. The website PHP
account must be able to traverse `infox` and read this file. Development grants
`web7` directory traversal/read and file read via ACL. The key is not exposed in
browser code, repository files, URLs or diagnostic output.

`address_lookup.php` is a signed-in, CSRF-protected POST endpoint. Provider calls
use HTTPS, an Authorization header and finite connection/request timeouts. The
approved origin from `authEmailOrigin($_SERVER)` is sent in Origin/Referer
headers. Development uses `https://dev-ildra.witecanvas.com:28086`, which the user
added to the key's Allowed URLs. Other environments need their own readable
private key file and corresponding provider restrictions/licences. No browser
CSP changes or third-party JavaScript are needed.

## Verification

- `php scripts/tests/address_lookup.php`: mocked free suggestions vs paid resolve,
  UK/Irish contexts, query/resolve caches, expiry, offered-ID guard, rate limits,
  and provider/network failures. No external requests.
- `node scripts/tests/address_lookup.cjs`: mocked desktop/mobile requests; saved
  address load/focus/Change address make no calls; debounce/minimum query length,
  keyboard browsing, deliberate selection, repeat selection caching, manual
  fallback and rider switch.
- `php scripts/tests/postcodes.php`: formatter and shared HTML asset/CSRF
  injection, including idempotent address-autocomplete asset injection.
- `php scripts/tests/entry_contact.php <private-/tmp-directory>`: temporary-table
  tests for entry address requirement/storage and consent-based gap-only Person
  updates, plus existing identity/privacy checks.
- `node scripts/tests/entry_contact.cjs <directory>` and
  `node scripts/tests/entry_people.cjs <directory>`: intercepted entry/popup flows.

The configured key returned 41 free autocomplete suggestions for **BR8 7RE**.
No live suggestion was resolved, and no paid credit was used. Earlier postcode
lookup testing used the provider's free test postcode. Database tests create no
real people, entries, payments or emails.

References:
- https://docs.ideal-postcodes.co.uk/docs/api/find-address
- https://docs.ideal-postcodes.co.uk/docs/api/resolve-address
- https://docs.ideal-postcodes.co.uk/docs/guides/allowed-urls/
- https://docs.ideal-postcodes.co.uk/docs/guides/api-key-settings
