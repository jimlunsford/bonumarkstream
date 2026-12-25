# Privacy-First Analytics

Bonumark Stream includes an optional, self-hosted Privacy-First Analytics mode for basic publishing insight without identifying or following visitors.

Analytics is disabled by default on new installs and upgrades. An administrator must enable it from **Admin → Content → Analytics**.

## What it reports

- Aggregate page views
- Page views by day
- Top Stream posts and pages
- Top addresses: the public paths with the most views, of any kind
- Referrer domains only, such as `google.com`, `x.com`, `facebook.com`, or `Direct`
- Broad device categories: desktop, mobile, tablet, or other
- Broad browser families: Chrome, Safari, Firefox, Edge, or Other
- Sanitized `utm_source`, `utm_medium`, and `utm_campaign` totals

**Pages Reached** is how many different public addresses were viewed in the range, and **Referrer Domains** how many different domains visitors came from, without `Direct`. The site's own address, which is the referrer when a visitor goes from one of its pages to another, is left out of the count and the list. The stored rows and the CSV keep it.

An Android device whose browser does not call itself mobile counts as a tablet, and Edge counts as Edge on a phone too. A view is sorted when it is recorded, so views an earlier version recorded keep the category they were given.

A page reload counts as a page view. Bonumark Stream intentionally does not estimate unique visitors, returning visitors, sessions, or time spent on a page.

## What it does not collect

Privacy-First Analytics does not use or store:

- Cookies, local storage, or session storage
- Visitor IDs, persistent identifiers, or browser fingerprints
- Unique-visitor or returning-visitor estimates
- Sessions, individual behavior trails, click tracking, scroll tracking, or time-on-page tracking
- Raw IP addresses, raw user-agent strings, or user-agent hashes
- Hashed IP addresses in the analytics data. The per-network limit below keeps one, for ten minutes, in the rate-limit table.
- Full referrer URLs, referrer paths, query strings, fragments, usernames, or ports
- Arbitrary request parameters or search queries
- Private content, drafts, scheduled content, admin activity, account activity, login activity, APIs, feeds, sitemaps, cron, installer, or upgrader activity

Only eligible public reading routes load the collector. The collector is same-origin, accepts no read requests, and writes aggregate counters only.

## What it counts

The collector records a view only of something the site shows: Home, the Stream and its archive pages up to the last one, and a Stream post or Page while it is published. A post or Page is recorded under its own address, `/stream/<slug>/` or `/pages/<slug>/`, however the visitor's address spelled it. A view of a draft, a missing post or Page, or an archive page past the last is not recorded.

The collector records at most 60 page views in ten minutes from one network; more are not counted. A network is an IPv4 address or an IPv6 /64. To count the views, each recorded view keeps a hit in `throttle_hits`, the table every rate limit shares. The hit holds a salted hash of the network, never the address itself, and is removed once its ten minutes have passed, as new hits are recorded. The analytics counters hold no address or hash.

## Data design

Analytics does not keep a per-view event log. It stores a daily aggregate counter keyed by the reporting date, clean public path, content type and slug, referrer domain, broad device category, broad browser family, and approved UTM fields. No time of day is kept: the row's `updated_at` column holds its reporting date at midnight. Rows an earlier version stored held the time of their last view, and the daily cleanup sets it to the date. This supports useful aggregate reporting while avoiding visitor-level browsing records.

Query strings are stripped before a page path is stored. Referrers are reduced to the hostname only. UTM values are lowercased, length-limited, and restricted to safe campaign characters before storage.

## Retention, export, and deletion

The default retention period is 90 days. Administrators can select 30, 90, 180, 365, or 730 days. Cleanup removes expired rows from the analytics aggregate table only. Rows older than the period go at once when the period is saved, with analytics on or off. They also go once a day from [Scheduled Tasks](SCHEDULED-TASKS.md), on or off, and as a view is recorded.

The Analytics screen can export the selected range as CSV. The CSV contains aggregate rows only and does not include IP addresses, raw user agents, cookies, session data, identifiers, or visitor-level records.

The clear-data action requires an explicit confirmation phrase and deletes only the analytics aggregate table.

## Themes

Analytics is core functionality. Bonumark Stream injects the optional collector from core only on eligible public reading routes. Themes do not need analytics JavaScript, templates, settings, custom hooks, or tracking code.
