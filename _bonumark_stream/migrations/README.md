# Bonumark Stream migrations

Bonumark Stream v0.4 starts from a clean fresh-install baseline schema in `0001_initial_schema.php`. Older development migrations were intentionally collapsed for the public foundation reset. Future runtime migrations should start at `0002_...` and support v0.4.0 or newer installs only.

## Recovery behavior

MySQL and MariaDB implicitly commit DDL statements. Bonumark Stream therefore treats DDL migrations as resumable, not transactional. A migration is recorded only after all statements complete; a failed run can be retried because duplicate columns, indexes, and tables are handled as idempotent outcomes.

- `0013_privacy_safe_media_uploads.php` adds media privacy status fields and the best-effort media privacy mode setting.
- `0014_local_places.php` creates the private Local Places directory used for nearby matching and post check-ins.
- `0016_profile_featured_work.php` adds ordered semantic featured-work JSON to Profile identity records for deliberate Stream post, Page, or external-link curation.
- `0017_profile_photos.php` adds ordered Profile-owned photo JSON for up to four identity photos with alt text and captions.
- `0023_activitypub_permalink_aliases.php` preserves prior federated Stream slugs as durable redirects to the current published permalink.
- `0024_activitypub_publication_generations.php` separates immutable Bonumark post identity from generation-specific ActivityPub object identities and permanently retains retired generation tombstones.
- `0025_activitypub_remote_interactions.php` adds generation-bound remote replies, federated Like and Announce state with exact activity ledgers, and actor/domain blocks without changing local comments or anonymous likes.
- `0026_activitypub_owner_participation.php` adds durable owner Following history, a private cache of followed-actor Notes, owner Like and Announce ledgers, and one-to-one remote reply targets for normal Bonumark Stream Posts.
- `0027_activitypub_actor_retirement.php` records an irreversible local actor retirement, its immutable Actor Delete activity, and completion of its final follower delivery without modifying non-federation content.
- `0028_activitypub_remote_actor_lifecycle.php` retains remote actor deletion and fetch-failure state without erasing relationship, interaction, receipt, or tombstone history.
- `0029_accounts_sessions_and_limits.php` adds each account's credential generation for session binding, a uniquely indexed normalized email claim, and pending email-change fields; indexes sign-in attempts and comments for throttling; adds the first-comment hold setting (off); and removes the unused `mail_sendmail_path` setting. It never rewrites an existing value. Accounts that already share an address keep it unchanged and unclaimed, and System Check lists them for the owner to resolve.
- `0030_imported_posts_federation_withheld.php` adds `posts.federation_withheld`, off for every existing post. An import that the owner did not choose to send to ActivityPub followers sets it on the Stream Posts it writes already published, so those posts never federate: not when imported, and not when they are later edited, unpublished, republished, or trashed. Imported drafts and scheduled posts are not withheld. It changes no existing value.
- `0031_posts_published_before_activitypub.php` sets `posts.federation_withheld` on every Stream Post that has been published and never federated: it is published, keeps a publication time in drafts or Trash, or sits in Trash from the published state, and has no local ActivityPub object and no publication activity recorded for delivery. Editing, unpublishing, republishing, restoring, or trashing such a post then sends nothing to followers. Posts that have federated, drafts and scheduled posts that were never published, and Pages are unchanged. It sends nothing and changes no other value, and repeating it after an interrupted attempt changes nothing more.
