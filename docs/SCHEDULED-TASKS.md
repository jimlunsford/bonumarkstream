# Scheduled Tasks

Bonumark Stream uses one server-side Scheduled Tasks runner for work that must happen after a chosen time or in the background: it publishes scheduled posts, removes abandoned temporary files and old analytics rows, and, when ActivityPub is on, delivers to the fediverse. [What Scheduled Tasks does today](#what-scheduled-tasks-does-today) lists each task. Future core features can use the same runner without creating separate cron systems.

## Choose a runner

Open **Admin → System → Scheduled tasks**.

Bonumark Stream supports these execution paths:

- **Server cron, recommended:** Your host runs the local PHP script on a schedule. This is the most dependable option because it works even when nobody visits the site.
- **Web cron:** A hosting panel or external scheduler calls the protected `/api/v1/cron` endpoint using a generated cron key.
- **Public traffic fallback:** Safe public GET and HEAD requests may check for due work before rendering. Useful for active sites, but not dependable for quiet sites.
- **Browser heartbeat fallback:** A signed-in admin or front-end composer checks for due work every 30 seconds while the page is open. Useful while you are working, but not dependable on its own.
- **Manual run:** Admins can run tasks immediately for testing or troubleshooting.

All paths call the same task runner and share one lock, so the same due task cannot be processed twice just because two execution paths run close together. The ActivityPub deliveries come last and have a lock of their own: while one run waits for a slow server, the next does its other tasks. ActivityPub deliveries run only from server cron, web cron, or a manual run, never from the two fallbacks, so a site with ActivityPub on needs server cron or web cron.

## Run-history layout

The Run history table uses its own five-column layout for **When**, **Source**, **Result**, **Published**, and **Details**. It does not share the Stream Posts list layout, so task history remains aligned as more task types are added.

## Server cron

Use the schedule and command shown in **Admin → System → Scheduled tasks**. A five-minute example looks like this:

```cron
*/5 * * * * php /absolute/path/to/bonumark-stream/scripts/run-scheduled-tasks.php >/dev/null 2>&1
```

Use a one-minute interval when scheduled posts need to publish as close as possible to their selected time. Five minutes is a practical default. Fifteen minutes is often enough for future continuity or reminder-style features.

Run the command as the account the site's PHP runs as, such as the account a hosting panel gives the site; **Admin → System → Scheduled tasks** names it where PHP can tell. The command throws its output away, so when another account can't read `config.php`, it fails without a word and nothing reaches the history. A lock file another account made is only read, so a run by `root` doesn't stop the site's own runs. A run that can't start says so on the Scheduled Tasks screen when it can reach the database.

The script is CLI-only. A browser request to `scripts/run-scheduled-tasks.php` is refused, and the scripts folder is protected by its own server rules.

Some hosts require a full PHP binary path, such as `/usr/local/bin/php` or `/opt/cpanel/ea-php82/root/usr/bin/php`. Use the PHP path shown by your host if `php` alone does not work.

## Web cron

Web cron is intended for shared hosting or external services that cannot run a local PHP command.

1. Open **Admin → System → Scheduled tasks**.
2. Choose **Enable Web Cron and Generate Key**.
3. Copy the key immediately. Bonumark Stream stores only a hash and cannot display the key again.
4. Configure your host or external service to call the endpoint at the interval you selected.

Preferred authentication uses a request header:

```bash
curl -fsS -H 'X-Bonumark-Cron-Key: YOUR_KEY' 'https://example.com/api/v1/cron'
```

Bearer authentication also works:

```bash
curl -fsS -H 'Authorization: Bearer YOUR_KEY' 'https://example.com/api/v1/cron'
```

A `?key=YOUR_KEY` query parameter is accepted only for limited third-party services that cannot send headers. Header authentication is safer because query parameters can be retained in logs.

Regenerating the web cron key immediately invalidates the old one. Disabling web cron removes the stored key hash.

## Health and history

The Scheduled Tasks screen records:

- last task run time
- last execution source
- last result
- expected interval
- whether public traffic and browser heartbeat fallbacks are active
- retained manual, server-cron, and web-cron run history

Traffic and heartbeat checks update health without filling the history table with constant background entries.

A runner is **Healthy** only when its last run succeeded within three expected intervals, with a minimum 15-minute threshold. It is marked as needing attention when the last run did not succeed, and as stale when none is that recent. A run stored with a time ahead of the server's clock counts as none, so tasks don't wait for that time to come. This is a health signal, not proof that host cron is configured. Confirm the execution source shown on the page.

## Security

- Server cron runs locally and does not use a public key.
- Web cron is disabled by default.
- While the site's database can't be read, web cron answers `503 Service Unavailable` with `Retry-After` and runs nothing.
- Web cron accepts only GET or POST requests. Any other method is refused with `405 Method Not Allowed` and `Allow: GET, POST`.
- The web cron key is generated randomly, stored only as a keyed hash made with the security salt, and shown only once after creation. A key generated by an earlier version, stored as a password hash, keeps working, and is stored as a keyed hash the first time it is used. Changing the security salt in `config.php` means generating a new key.
- Each network may try 10 wrong keys in 10 minutes. Past that, a request gets the same `404 Not Found` answer as a wrong key, and its key is not checked, until the oldest wrong try is 10 minutes old. Requests with the right key do not count.
- The cron endpoint returns only task-run status. It does not expose site settings, task configuration, or private content.
- The task runner uses a lock to prevent overlapping runs.

## What Scheduled Tasks does today

Each run does these tasks:

- **Scheduled posts:** publishes stream posts whose scheduled time has passed, the earliest first. A post that cannot be published, such as one whose slug a published post already has, is skipped: it stays scheduled, the other due posts are still published, and each run tries it again. Posts whose slug a published post already has are tried after the others, so however many there are, they do not hold the others back. Until a run publishes it, or it is moved to a later time, the Dashboard and System Check name it and say why. A run that stops at its limit before it gets to such a post still names it while a published post has its slug, and keeps naming the posts named for another reason that it does not try. They name up to 20 posts, those that could not be published for another reason first. The run's own result only counts them, because the web cron's answer carries that result.
- **Temporary files:** removes abandoned temporary files: import previews and the files they staged, media an import copied for an item it never saved, upgrade packages nobody installed, exports that stopped partway, kept sitemaps nobody asked for again, and app icons of a favicon or background color the site no longer has, once nothing has changed in them for a day, and the rate limit files earlier versions kept in `_bonumark_stream/tmp/`.
- **Analytics retention:** once a day, removes analytics rows older than the retention period, with analytics on or off. See [Privacy-First Analytics](ANALYTICS.md#retention-export-and-deletion).
- **ActivityPub changes during a pause:** after ActivityPub is resumed, tells followers of the posts they have that were edited or withdrawn meanwhile, 50 looked at in a run. See [ActivityPub](ACTIVITYPUB.md#operational-states).
- **ActivityPub profile changes:** tells followers of a new name, picture, or About.
- **ActivityPub follower responses, owner actions, and publications:** answer follow requests, deliver the owner's follows, likes, and boosts and the undoing of them, and send new, changed, and removed posts to followers. A run starts none after 25 seconds.
- **ActivityPub follower profiles:** fetches followers' profiles that are a day old again, up to five in a run, after the deliveries.
- **ActivityPub delivery records:** removes the records of deliveries that were sent or superseded 30 days ago, up to 1,000 a run. Failed ones stay.
- **ActivityPub inbox receipts:** removes the inbox's receipts of activities older than 30 days, up to 1,000 a run, except a follower's `Follow` and the `Create` or `Update` of a remote reply. It also trims receipts that earlier versions stored whole down to what the site reads later, up to 1,000 a run. See [ActivityPub](ACTIVITYPUB.md#security-model).
- **ActivityPub remote actors:** removes a remote actor nothing refers to, 30 days after it was last fetched, and trims profiles earlier versions stored whole, or larger than 16 KiB, to what Bonumark keeps, up to 200 of each a run. It also keeps each stored key as OpenSSL exports it and cuts each stored name to its limit in bytes, 200 rows a run. A deleted actor, and one blocked by name, keeps its row, with its profile cleared. See [ActivityPub](ACTIVITYPUB.md#remote-actors).

The ActivityPub tasks run only while ActivityPub is enabled, or after its actor has been permanently deactivated so that the actor's Delete still reaches followers, and only from server cron, web cron, or a manual run. See [ActivityPub](ACTIVITYPUB.md#delivery-and-recovery).

The runner is intentionally a reusable core system, so future features can add their own due-task logic without relying on theme code, site traffic, or a separate scheduler.
