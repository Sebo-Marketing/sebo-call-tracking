# Sebo Call Tracking

Sends GoHighLevel number-pool calls to GA4 as a `phone_call` event, attached to
the caller's website session, so GA4 reports the call under the right source
and Google Ads can credit it through a GA4 conversion import. For clients
billed per qualified lead, it can instead send only the leads that qualify, as
`qualified_lead` (see [Qualified leads](#qualified-leads)).

For clients whose calls come through GHL number pools. Clients on CallRail
don't need it: CallRail has its own GA4 and Google Ads integrations.

## Why the session matters

GHL's number-pool script stores the visitor's GA client ID (the `_ga` cookie)
on the contact. It doesn't store the GA4 **session ID**, which lives in a
second cookie (`_ga_<STREAM>`). An event sent without the real session ID can't
be tied to the visit, so GA4 shows the call with no proper source, and Google
Ads can't credit the ad click. (The old Make scenario used part of the client
ID as the session ID, which is why calls were under-credited.)

This plugin fills the gap:

1. **`assets/sessions.js`** (about 1 KB, deferred) reads GA's own cookies on
   every page and, only when the session changes, posts
   `{client ID, stream, session ID}` to `POST /wp-json/sebo-call-tracking/v1/session`.
   It sets no cookies; it only waits for GA's (so it respects whatever consent
   gates GA).
2. **GHL** fires a standard Webhook on each incoming call to
   `POST /wp-json/sebo-call-tracking/v1/call?key=…`.
3. The plugin matches the caller's client ID to their latest session for each
   GA4 property, and sends `phone_call` with the Measurement Protocol:
   `session_id`, `engagement_time_msec`, and the custom parameters
   `call_source`, `call_medium`, `call_campaign`, `call_landing_page`,
   `tracking_number` and `gclid`, all from the same visit.

**Call value.** Settings > Call Tracking has a *Call value* and currency
(blank: none). Every call then carries GA4's `value` and `currency`, which the
key event and a Google Ads import ("use the value from Google Analytics")
pick up. A GHL workflow can set it per call instead, with Custom Data items
`value` (e.g. `250`) and `currency` (e.g. `USD`); those win over the setting.

A caller with no recorded website visit (they found the number elsewhere) is
logged but not sent: GA4 needs a client ID, and a made-up one would invent a
visitor.

## Qualified leads

Whether a call was a real lead is known only after someone (or the lead
labeler) has heard it, by when the caller's visit is over. **Settings > Call
Tracking > Send to GA4** chooses, per site:

| Setting | On each call | When GHL marks the contact qualified |
|---|---|---|
| **Every call** (default; as before 1.4.0) | `phone_call` sent | nothing |
| **Only qualified leads** | held: logged with the visit it came from | `qualified_lead` sent |
| **Both** | `phone_call` sent (no value) | `qualified_lead` sent |

The qualified step is a second GHL workflow: trigger **Contact Tag**, Tag Added
`qualified-lead` (whoever adds it: a person reviewing calls, or the lead
labeler), action **Webhook**, POST, to the *qualified* URL shown on the
settings page (`/wp-json/sebo-call-tracking/v1/qualified?key=…`, the site's
same key).

- **A caller** is sent with the client ID, session, source, landing page and
  gclid recorded when the call came in, and **dated back to the call**
  (`timestamp_micros`), so GA4 puts it in that visit and Google Ads credits that
  click, even if the caller has come back to the site since. GA4 accepts events
  up to 72 hours old, so the tag must be added **within 3 days of the call**.
  Later than that, the lead is sent with the current time and the latest
  session, and the log marks it as late; it may then go uncredited.
- **A contact with no call on record** (a form lead) is sent from the
  contact's latest visit on GHL's record, now, with `lead_type` `form`.
- **Each contact is sent once per site**, however often the tag is added: only
  a lead's first qualification counts, matching per-lead billing.
- The **call value** goes with the event that counts: with qualified leads on,
  only `qualified_lead` carries it. Custom Data items `value`, `currency` and
  `lead_type` on the qualified workflow override.

In GA4 add `qualified_lead` as a key event and `lead_type` as a custom
dimension (Lead type). In Google Ads import `qualified_lead` and make it the
**primary** conversion; with **Both**, set `phone_call` to secondary, so bidding
optimizes for leads that qualify.

`wp sebo-call-tracking qualify` checks a made-up form lead against GA4's
debug endpoint; `--contact=<GHL contact ID>` runs a logged call through it, and
`--send` records it for real.

## Setup

### One website (most clients)

1. Install and activate the plugin.
2. **Settings > Call Tracking**: add the GA4 Measurement ID and a Measurement
   Protocol API secret (GA4 Admin > Data streams > web stream > Measurement
   Protocol API secrets > Create). Add more rows to send to more properties.
3. **GHL**: Automation > Workflows > new workflow. Trigger **Call Details**,
   Call Direction is Incoming (filter by number pool if the location has
   several). Action **Webhook**, POST, to the URL shown on the settings page.
   Optional Custom Data item `tracking_number` (the pool's name) is passed to
   GA4.
4. **GA4** (about 5 minutes, in each property that receives calls):
   - Admin > Key events > New key event: `phone_call` (it can be created
     before the first call arrives).
   - Admin > Custom definitions > Create custom dimension, scope **Event**:

     | Dimension name | Event parameter |
     |---|---|
     | Call source | `call_source` |
     | Call medium | `call_medium` |
     | Call campaign | `call_campaign` |
     | Call landing page | `call_landing_page` |
     | Tracking number | `tracking_number` |
     | Lead type (qualified leads) | `lead_type` |
5. **Google Ads**: Goals > Conversions > New conversion action > Import >
   Google Analytics 4 properties > Web > `phone_call`. The GA4 property must be
   linked to the Ads account.

### Multisite

**Every site has its own webhook URL and key** (on its Settings > Call
Tracking). Calls posted there always belong to that site. Use this when the
sites are different clients: each client's GHL workflow can only post to its
own site.

**One business with several sites** (like Utah Family Lodges) can also use the
**network URL** (Network Admin > Settings > Call Tracking) for a single GHL
workflow covering every site. Calls are routed to the site whose address
matches the page the caller last visited (`domain/path` for subdirectory
sites, plus each site's "Other domains"). A `site` Custom Data item (site ID,
path or domain) overrides that. A call that matches no site goes to the network
properties only.

**Network properties** (same page) receive every site's calls, whichever URL
they arrive at: a roll-up. Leave them empty on a network of unrelated clients.
Every site is ticked under them by default; untick a site that belongs to an
unrelated client and its calls go to its own properties only. Each site's
Call Tracking page says whether it uses the network properties and links
network admins to that list. Code can decide too, with the
`sebo_ct_use_network_destinations` filter (`$use`, `$blog_id`).

### One number pool shared by several websites

When two sites (separate installs, or different clients' sites) draw numbers
from the same GHL pool, the workflow posts every call to **both** sites'
webhook URLs. On each site, tick **Settings > Call Tracking > Shared number
pool: Only count calls from visitors to this site's domains**. Each site then
keeps only callers whose last visited page (`contact.lastAttributionSource.url`)
was on its own address or one of its **Other domains**; the rest are logged as
"Visitor of another site" and not sent. Every call is counted once, in the
right property. Matching is exact (`www.` ignored), so list subdomains and
landing-page domains that belong to the site. Off by default.

## Settings page

Shows the webhook URL (it contains the key, so keep it out of screenshots),
the GA4 properties (saved API secrets show as dots), and the last 30 calls:
result, source, and whether a session was matched for each property.

## WP-CLI

```bash
wp sebo-call-tracking status
wp sebo-call-tracking test                      # validate only: GA4's debug endpoint, nothing recorded
wp sebo-call-tracking test --landing=https://example.com/page/ --client-id=GA1.1.123.456
wp sebo-call-tracking test --send               # record a real event
wp sebo-call-tracking qualify                   # a made-up qualified form lead, validate only
wp sebo-call-tracking qualify --contact=<id> --send   # qualify a logged call for real
```

The webhook also accepts `&validate=1` to check against GA4's debug endpoint.

## Data

Two network-wide tables: `{prefix}sebo_ct_sessions` (client ID, stream,
session ID, last seen; kept 30 days) and `{prefix}sebo_ct_log` (one row per
call or qualified lead, with the visit it was credited to: source, landing page
without its query string, gclid, session IDs; no personal details beyond the
GHL contact ID; kept 90 days). A daily
cron prunes both.

## Updates

Sites update from this repository's GitHub releases, like any plugin. No token
or setup is needed (the repository is public).

To release: bump `Version:` and `SEBO_CT_VERSION` in `sebo-call-tracking.php`,
push to `main`, then publish a GitHub release tagged `vX.Y.Z` with
`sebo-call-tracking.zip` attached (`bash bin/build-zip.sh`).

## Tests

```bash
node tests/sessions.test.js
php tests/domains.test.php
php tests/qualified.test.php
php tests/flow.test.php      # a call, then its qualification, with WordPress stubbed
```

Cookie parsing (`GA1.1`/`GA1.2` client IDs, `GS1`/`GS2` session cookies) and
when the script reports. The PHP side was verified on the Utah Family Lodges
network (WordPress multisite, PHP 8.3): session capture from a real browser,
routing to a subdirectory site, session matching, GA4 debug-endpoint
validation, and webhook key checks.
