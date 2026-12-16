# Sebo Call Tracking

Sends GoHighLevel number-pool calls to GA4 as a `phone_call` event, attached to
the caller's website session, so GA4 reports the call under the right source
and, with a key from the Sebo Client Hub, [straight to Google
Ads](#google-ads-directly) as a conversion. Each site chooses
[which calls count](#which-calls-count): all of them, calls over a certain
length, first-time callers, or only qualified leads.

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
   `tracking_number` and `gclid`, all from the same visit, plus `call_length`
   and `call_status` when the workflow sends them (below).

**Conversion value.** Settings > Call Tracking has a *Conversion value* and
currency (blank: none). Each call or lead that counts then carries GA4's `value`
and `currency`, which the key event and a Google Ads import ("use the value from Google Analytics")
pick up. A GHL workflow can set it per call instead, with Custom Data items
`value` (e.g. `250`) and `currency` (e.g. `USD`); those win over the setting.

**Call length and status** (1.4.1). GHL's standard webhook data has neither, so
the workflow adds them as Custom Data items, `call_duration` (Phone Call
Duration, in seconds) and `call_status` (Phone Call Status). GA4 gets:

- `call_length`, a range: `Under 30 sec`, `30-59 sec`, `1-2 min`, `2-5 min`,
  `5-10 min`, `Over 10 min`. The exact seconds stay in the plugin's log.
- `call_status`: `answered`, `missed` (no answer, busy, canceled, failed) or
  `voicemail`. `answered` means GHL's call connected: if the client's own phone
  sends a forwarded call to its voicemail, GHL still reports it as completed.

The event is dated to the start of the call (arrival less its length).

A caller with no recorded website visit (they found the number elsewhere) is
logged but not sent: GA4 needs a client ID, and a made-up one would invent a
visitor. (A caller who blocked Analytics but clicked an ad can still be sent to
Google Ads, below.)

## Google Ads, directly

Since 1.5.0. Instead of importing conversions from GA4, a site can add them to
Google Ads itself: **GHL → this plugin → Sebo Client Hub → Google Ads**. The
plugin still decides what counts; the Hub holds the Google sign-in and uploads
each one, then checks that Google credited it. GA4 gets its events as before.

- **On with a key**: Settings > Call Tracking > Google Ads. Each key adds to one
  conversion in one account and can do nothing else. It comes from the Hub: Data
  setup > Ads conversions.
- **Only what counts is sent**, and only when the caller came from an ad: the
  click ID (`gclid`, or `gbraid`/`wbraid` for some iPhone clicks) from the
  contact's latest visit, else their first.
- **Nothing about the person is sent**, hashed or not: the click ID, the time,
  the value, and an ID that can't be traced back. Google doesn't allow customer
  details for people in sensitive situations, such as a bankruptcy firm's callers.
- **Better than the import** for two kinds of lead: callers who blocked Analytics,
  and leads marked qualified more than 72 hours after the call. A late lead still
  goes in at the time of the call, up to 90 days after.
- **Nothing is lost if the Hub is down**: the site tries again over about two days,
  and the log's Google Ads column says how each went. A repeat is never counted twice.
- Conversions appear in Google Ads 6 hours or more after the call.

**Only one primary conversion should count a call or form.** When this is on, make
any other conversion that counts the same ones secondary, such as a GA4 import of
`phone_call` or `qualify_lead`.

## Which calls count

**Settings > Call Tracking > Which calls should count as conversions?**, per
site. The page then shows only the fields and setup steps for that choice.

| Choice | Counts | Calls that don't count |
|---|---|---|
| **All calls** (default) | every call: `phone_call` | |
| **Calls over a certain length** | answered calls at least the minimum long (60 seconds unless set): `phone_call` | `phone_call_short` |
| **First-time callers** | each person's first answered call (with an optional minimum length): `phone_call` | `phone_call_repeat`, `phone_call_short` |
| **Qualified leads** | leads GHL marks as qualified: `qualify_lead` | every call: `phone_call` |

- **Also send the calls that don't count** (on by default) sends them under the
  name in the last column, with no value. Off, they are only logged; with
  qualified leads, each call is held until its lead qualifies.
- **GA4's lead reports** (Advanced, off by default) sends `generate_lead` beside
  each `phone_call`, with no value and `lead_type` = `call`. GA4's Lead
  acquisition report counts only Google's names: `generate_lead`, and
  `qualify_lead` (the default; before 1.6.1 it was `qualified_lead`, which a
  site that saved its settings keeps). A GA4 "create
  event" rule can't do this for calls, since rules skip events sent from a
  server; use one for the form's event. Don't make `generate_lead` a key event
  too, or each lead counts twice.
- The first three choices all count as `phone_call`, so switching between them
  changes nothing in GA4 or Google Ads.
- **Unknown means it counts.** A call without a length, status or contact ID is
  never demoted: a missing field shouldn't cost a conversion.
- **Who has called before** is kept per site in its own table (GHL contact IDs
  only, not pruned), whichever choice is on, so the history is there when a
  site switches. A missed call, or one under the minimum, doesn't use up
  someone's first call. A contact created in GHL before the plugin started
  recording calls (`date_created` in the webhook) isn't a first-time caller,
  even if they were only a form lead until now.
- Sites from before 1.4.1 keep what they had: *Every call* is All calls, *Only
  qualified leads* is Qualified leads with other calls off, *Both* is Qualified
  leads with other calls on.

## Qualified leads

Whether a call was a real lead is known only after someone (or the lead
labeler) has heard it, by when the caller's visit is over. So with **Qualified
leads**, the plugin keeps each call with the visit it came from, and sends
`qualify_lead` when GHL marks the contact qualified.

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
- **A form lead** (1.5.0) is sent the same way, dated to the form, with
  `lead_type` `form`. See [Website forms](#website-forms).
- **Someone who did both is one lead**, credited to whichever came first. If that
  was too long ago for GA4, GA4 gets their first contact from the last 3 days
  instead. Google Ads, sent directly, gets the first one that came from an ad.
- **A contact with neither on record** is sent from their latest visit on GHL's
  record, now, with `lead_type` `form`.
- **Each contact is sent once per site**, however often they call or the tag is
  added: only a lead's first qualification counts, matching per-lead billing.
- Only `qualify_lead` carries the conversion value. Custom Data items `value`,
  `currency` and `lead_type` on the qualified workflow override.

### Website forms

Two other Sebo plugins do most of this; both must be active on the site.

1. **Sebo Attribution** saves the ad click and GA client ID with every Gravity
   Forms entry.
2. **GHL Connector** sends the entry to GoHighLevel and saves the contact's ID on
   the entry.
3. This plugin then notes the form in its log as *Form held until it qualifies*:
   the contact ID, the visit and the time, nothing the person typed.
4. The same `qualified-lead` tag and workflow as for calls sends it.

To set up: Forms > Settings > GHL, enter the client's **own** token and Location
ID, then give each form a GHL feed that maps name, email and phone. Phone fields
are sent to GHL as `+18015551234` (US numbers only), the way it stores callers, so
a person's call and form land on one contact. If a person uses a different phone
and email each time, GHL has two contacts and they can count twice.

Forms are noted only while the site counts qualified leads, and only from when
this is set up.

### In GA4 and Google Ads

In GA4 add `qualify_lead` as a key event and `lead_type` as a custom
dimension (Lead type). In Google Ads make the conversion for qualified leads the
**primary** one; if `phone_call` is imported too, make it secondary, so
bidding optimizes for leads that qualify.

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
   Custom Data items (values from the merge-field menu's *Phone Call* group):

     | Key | Value |
     |---|---|
     | `call_duration` | Phone Call Duration |
     | `call_status` | Phone Call Status |
     | `call_start_time` | Phone Call Start Time (tells a quick call back from a duplicate delivery) |
     | `tracking_number` | the pool's name, or Phone Call To |

   A workflow test run sends the call fields blank; only a real call fills them
   in. Don't add the caller's number: it isn't used.
4. **GA4**, in each property that receives calls. Make these changes yourself
   (about 5 minutes), or ask Claude to make them for you with the Sebo Google MCP
   (the "Sebo Google Ads, GA4 and Tag Manager" connector):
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
     | Call length | `call_length` |
     | Call status | `call_status` |
     | Lead type (qualified leads) | `lead_type` |
5. **Google Ads** ([directly](#google-ads-directly)):
   - In Google Ads, create a new conversion action: Goals > Create conversion
     action. Tick only *Conversions offline*, then Edit data sources > *Skip this
     step and set up a data source later*. Confirm the data policy statement, then
     Done and Save and continue.
   - Choose the category *Qualified lead* (calls and forms) or *Phone call lead*,
     after what the site counts, then Edit settings. Name it *Qualified Lead* or
     *Phone Call*, and set Count to *Every*, or some iPhone clicks are refused; the
     plugin already leaves out duplicates. Then Done, Save and continue, Finish.
   - Google makes it primary. On the Goals page, choose Edit goal > Conversion
     action optimization and set it to *Secondary* until it has data. The goal may
     say Misconfigured meanwhile.
   - In the Sebo Client Hub, Data setup > Ads conversions, choose the account and
     the new conversion, and copy the key into Settings > Call Tracking > Google Ads.
   - Once it is receiving conversions, make it primary, and any other conversion
     that counts the same calls or forms secondary.

   Without the Hub, import from GA4 instead: Goals > Conversions > New conversion
   action > Import > Google Analytics 4 properties > Web > `phone_call` (or
   `qualify_lead`). The GA4 property must be linked to the Ads account.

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
result, call length and status, source, and whether a session was matched for
each property.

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

Three network-wide tables: `{prefix}sebo_ct_sessions` (client ID, stream,
session ID, last seen; kept 30 days) and `{prefix}sebo_ct_log` (one row per
call or qualified lead, with its length and status and the visit it was credited to: source, landing page
without its query string, ad click ID, session IDs; no personal details beyond the
GHL contact ID; kept 90 days), and `{prefix}sebo_ct_callers` (the GHL contact
IDs that have called each site, and when first; kept). A daily cron prunes the
first two.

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
