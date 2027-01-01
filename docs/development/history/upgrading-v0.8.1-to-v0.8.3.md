# Upgrade notes for v0.8.1 through v0.8.3

Moved word for word from `docs/UPGRADING.md` in Work 96, with only link addresses changed. The steps an upgrade from before these versions still needs are in [Upgrading](../../UPGRADING.md#from-v082-or-earlier).

## v0.8.3 - Timestamp Correction Hotfix

**Publicly released November 4, 2026.** The examples above identify the official release package. Adds no database migration. A healthy public v0.8.2 installation already through migration 0028 has no new migration to run.

Use the existing Admin ZIP or owner-run workflow with a verified backup. Package validation and newer-version enforcement remain mandatory. Preserve configuration, installed lock, posts/Pages, accounts, media/uploads, settings, custom themes, ActivityPub identity and state, and the migration ledger. Pre-migration rollback and forward-only migration recovery are unchanged.

The correction changes interpretation at RSS and sitemap output, not stored timestamps. Retain the existing `stream_published_at_utc_cutover` setting. Do not rewrite historical dates, alter timezone settings, reset scheduled posts, or reset federation state as part of the upgrade. RSS uses the public publication instant, including the scheduled instant when applicable. Sitemap modification dates continue to prioritize `updated_at`; they are not forced to equal RSS publication dates after an edit.

After upgrading, check package integrity and pending migrations, compare RSS dates to public post timestamps, and check sitemap modification dates independently. Publishing and scheduled-post behavior should remain unchanged. See the [v0.8.3 release notes](../../releases/v0.8.3.md).

## v0.8.2 - Core Interaction and Reliability Pass

**Publicly released September 26, 2026.** Adds no database migration. A healthy public v0.8.1 installation already through migration 0028 has no new migration to run.

Back up the database and complete site files, validate the official v0.8.2 ZIP with the Admin or owner-run package precheck, then use the existing upgrade workflow. The upgrade preserves configuration, installed lock, accounts, posts/Pages, media/uploads, settings, custom themes, ActivityPub identity and signing keys, relationships, publication history, and the migration ledger. Do not reset federation state or rotate a healthy key as part of this upgrade.

After upgrading, run the deployment check and Admin > System Check. Confirm zero pending migrations, package integrity, normal publishing/editing/media, and the existing federation identity and queue. Public Comment and Like totals now include eligible current-generation remote interactions; Undo/removal and moderation update those totals. Owner federated replies stay out of the ordinary main Stream while retaining their permalink and conversation context.

Composer failures retain editable input, with selected files retained during asynchronous failures; a full page navigation still requires file reselection. Uncertain saves block blind retry to protect against duplicate posts. Media descriptions have an explicit 255-Unicode-character limit; correct rejected input rather than silently truncating it.

See the [v0.8.2 release notes](../../releases/v0.8.2.md) for the remaining presentation, accessibility, and verification details.

## v0.8.1 - ActivityPub Product Acceptance Corrections

v0.8.1 was publicly released on September 6, 2026 after final ActivityPub product acceptance. The historical v0.8.0 ZIP remains immutable and is not the final candidate. No new migration was introduced by the product/UI corrections or release finalization.

Compared with public v0.7.2, v0.8.1 adds optional, disabled-by-default ActivityPub federation around the existing single-owner Bonumark publishing system. Normal local publishing remains authoritative. Federation adds discovery, follower relationships, generation-aware publication delivery, inbound interactions, owner participation, private Following, moderation, security, and operational lifecycle controls.

### Before upgrading

1. Back up the database.
2. Back up the complete site files, especially `_bonumark_stream/config.php`, `installed.lock`, media/uploads, imports, exports, runtime storage, and custom themes.
3. Confirm the ZIP is named `bonumark-stream-v0.8.1.zip` and passes the Admin or owner-run package precheck.
4. Do not interrupt package replacement or migrations.
5. After the upgrade, run `php scripts/deployment-check.php` and open **Admin > System Check**.

### Database changes

Upgrading from public v0.7.2 applies the eleven sequential migrations already included in the historical v0.8.0 RC. An accepted RC installation already through `0028` has no new migration to apply:

- `0018_activitypub_foundation.php`
- `0019_activitypub_observed_events.php`
- `0020_activitypub_inbox_followers.php`
- `0021_durable_post_identity.php`
- `0022_activitypub_publication_delivery.php`
- `0023_activitypub_permalink_aliases.php`
- `0024_activitypub_publication_generations.php`
- `0025_activitypub_remote_interactions.php`
- `0026_activitypub_owner_participation.php`
- `0027_activitypub_actor_retirement.php`
- `0028_activitypub_remote_actor_lifecycle.php`

These migrations create ActivityPub keys, object and publication history, queued delivery, remote actor cache, follower and Following relationships, inbound and owner interaction state, blocks, actor retirement, and remote lifecycle state. Migration `0021` also formalizes durable local post identity so reversible post transitions keep the same database post ID.

The migrations do not rewrite existing post bodies or replace existing posts, Pages, profiles, comments, local Likes, media, themes, imports, exports, runtime files, accounts, settings, analytics, API state, or other owner data. Package replacement continues to preserve configuration, installed state, media/uploads, backups, imports, content versions, runtime data, and custom themes.

### ActivityPub state after upgrade

ActivityPub remains disabled after a normal upgrade unless it was already explicitly enabled on a prerelease test installation. With ActivityPub disabled, publication transitions do not create federation delivery work and federation routes remain unavailable.

An existing prerelease ActivityPub test installation retains its federation settings and ActivityPub database state through the package upgrade. Before resuming delivery, confirm signing-key health, cron health, the canonical actor URL, queue state, and every ActivityPub item in **Admin > System Check**.

Do not reset or reuse a permanently retired actor identity. Permanent Actor Delete remains irreversible.

### After upgrading

- Confirm `php scripts/run-migrations.php --check` reports zero pending migrations.
- Confirm existing posts, Pages, profiles, comments, Likes, media, custom themes, imports, exports, and settings remain present.
- Verify the public Stream, a single post, the owner Profile, comments, local Likes, media, theme rendering, scheduled tasks, and the Remote Posting API as applicable.
- Leave ActivityPub disabled unless the site satisfies the root-level HTTPS, WebFinger, OpenSSL, cURL, private-storage, header-forwarding, and cron requirements.
- If enabling ActivityPub, provision or verify the signing key before enabling delivery.
- Use pause or delivery suspension for reversible maintenance. Permanent federation deactivation retires the actor URI forever and cannot currently be reversed.

See [ActivityPub in Bonumark Stream](../../ACTIVITYPUB.md) and the [v0.8.1 release notes](../../releases/v0.8.1.md) for the complete owner and operator guidance.
