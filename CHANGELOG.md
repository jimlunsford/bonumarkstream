# Bonumark Stream Changelog

This file tracks public GitHub release milestones. Detailed package-by-package development history is retained in [`_bonumark_stream/CHANGELOG.md`](_bonumark_stream/CHANGELOG.md).

## 0.8.7 - Security Hardening and Content Portability

**Publicly released November 30, 2026.** This is the current public release, superseding v0.8.3. Supersedes the v0.8.6 development build, which was delivered for review and not shipped, and includes everything in the unreleased v0.8.4, v0.8.5, and v0.8.6 builds. The [public GitHub release](https://github.com/jimlunsford/bonumarkstream/releases/tag/v0.8.7) records the exact package checksum.

- Sign-in: failed sign-ins are throttled per username and network, and public sign-in shows one message for every failure. Resetting your own password in Admin → Accounts needs your current password.
- Sessions: changing or resetting a password signs out the account's other sessions. Account and Admin → Account add **Sign out all other devices**.
- Email addresses: each address belongs to one account. Changing your own address needs your current password and takes effect after the new address is confirmed. Verification links work only for accounts still waiting for verification.
- Comments: per-commenter and per-network comment limits, and an optional hold for a new commenter's first comment, off by default.
- Mail: the Sendmail path is read only from `config.php`. The SMTP password is stored encrypted and is left out of exports.
- Installer: a fresh install asks for a one-time setup key from `_bonumark_stream/setup-key.php`, accepts only plain database hosts and names, and works in a subfolder.
- Themes and media: theme packages can no longer contain SVG files. An installed theme that uses SVG keeps working, with a Theme Health warning. Theme assets and media get their own server rules. Midnight Ledger 1.9.6 ships a PNG screenshot.
- Export and Import are content-only. Posts, Pages, and the media library carry their publication times, schedules, pin state, and original file names. An export is not a backup.
- Hardened Markdown link and image rendering, outbound address checks for remote fetches, Stream endpoint handling, the public API status response, and ActivityPub inbox actor lookups.
- Upgrades: when an upgrade completes, the upgraded code installs `media/.htaccess` and removes a root `CLAUDE.md` or `.gitattributes` left by an earlier package, keeping copies in the private upgrade backup. An interrupted upgrade resumes only with the package that started it, unless the owner confirms a different one.
- System Check: the private folder and Public URL mode checks request the right addresses in root and subfolder installs, and a new **Media folder rules** check reports a missing or changed `media/.htaccess`.
- Release ZIPs no longer contain repository-only files.
- Adds database migration `0029_accounts_sessions_and_limits`. Read the owner actions in the [v0.8.7 release notes](docs/releases/v0.8.7.md) before upgrading.

## 0.8.6 - Security Hardening and Content Portability Development Build

**Delivered development build. Not shipped and never publicly released; superseded by v0.8.7.** Built for review from `6b14b4a` with Works 42 through 45. Its number is not reused. Its changes ship in v0.8.7, together with the pre-release fixes found while verifying it.

## 0.8.5 - Admin Black-and-White Palette Development Build

**Unreleased development build. Installed only on the owner's development install; never publicly released.** Public v0.8.3 remains unchanged. Supersedes the unaccepted v0.8.4 development build.

- Replaces the dark Admin palette tokens with a pure black background, white text, neutral gray surfaces and borders, and white primary buttons with black text. Success, danger, and warning are the only hues.
- Routes every hardcoded color observed rendering on an Admin screen (including hover, focus, empty, warning, error, and destructive states) through the `--admin-*` tokens, removing green, teal, blue-gray, cream, and amber tints. Adds neutral `--admin-overlay` and `--admin-shadow-color` tokens.
- Extends the tokens to the sign-in screen and the Admin preview bar (color only).
- Underlines in-content text links and link-style buttons so they stay distinguishable from white body text. Focus rings are white on black.
- Changes no layout, spacing, typography, or behavior. Adds no database migration; the migration set still ends at 0028. The dormant `admin-appearance-light` palette, public themes, and public-site CSS are unchanged.

## 0.8.4 - Admin Redesign Development Staging Pass

**Development build only. Installed only on the development install, on November 25, 2026. Never publicly released.** Public v0.8.3 remains unchanged.

- Packages the accepted dark-first Admin foundation and Dashboard, Content, Media, Comments, Settings, Pages, and System interfaces from Works 26 through 34.
- Includes the accepted timestamp and export corrections, blocked-actor cache protection (Work 35), revocation confirmation safety (Work 36), Page restoration and creation safety (Works 37 and 38), and collision-safe Remote API test startup with negative controls (Work 39).
- Preserves the supported Admin ZIP and owner-run upgrade engines and owner/runtime data boundaries. Adds no database migration; the migration set still ends at 0028.
- Preparation changes version identity, metadata, documentation, and the release manifest only. Deployment readiness additionally requires an isolated rehearsal from the actual target installation and verified recovery material.

## 0.8.3 - Timestamp Correction Hotfix

**Publicly released November 4, 2026.** Superseded by v0.8.7 on November 30, 2026. Its approved source, tag, and ZIP remain immutable.

- Corrects RSS `pubDate` to represent the same publication instant as the public post, including scheduled posts, instead of interpreting UTC storage as local time and shifting the result by the local offset.
- Interprets sitemap database creation/modification fields as UTC, preserves explicit offsets and authored local fallbacks, and retains modification-date precedence for individual content plus existing collection aggregation behavior.
- Preserves the historical `stream_published_at_utc_cutover` policy, including the distinction between pre-cutover local values and later UTC values. No stored timestamps or owner content are rewritten.
- Includes permanent coverage for EST/EDT, both daylight-saving transitions, explicit offsets, legacy/cutover values, scheduled publication, and independent RSS versus sitemap semantics.
- Aligns version/package/cache metadata and corrects stale documentation that described public v0.8.2 as unreleased.

Adds no database migration. A healthy v0.8.2 installation through migration 0028 has no new migration to run. Existing upgrade validation, owner-data preservation, and rollback/recovery rules remain unchanged. See the [v0.8.3 release notes](docs/releases/v0.8.3.md) and [upgrade guide](docs/UPGRADING.md). The [public GitHub release](https://github.com/jimlunsford/bonumarkstream/releases/tag/v0.8.3) records the exact approved package checksum and verification.

## 0.8.2 - Core Interaction and Reliability Pass

**Publicly released September 26, 2026.** Superseded by v0.8.3 on November 4, 2026.

- Corrects federation interaction presentation: eligible public local and remote comments and Likes share consistent totals, including moderation, Undo/removal, and live synchronization. Owner federated replies stay in their conversation context and out of the ordinary main Stream.
- Reorganizes ActivityPub Admin around profile, Following, Followers, moderation, settings, and diagnostics, with bounded history pagination and a separate Danger Zone.
- Preserves Unicode in generated metadata and improves composer failure recovery, editable rejected input, and duplicate-save protection.
- Makes Stream cards safe for text selection; improves untitled-document landmarks, asynchronous comment feedback/focus, comment metadata, and visible Like/Liked wording.
- Validates media descriptions explicitly, preserves authored or empty alt text, and corrects gallery usage reporting with clear limits on what references it covers.
- Fingerprints core assets and strengthens interaction, publishing, accessibility, Admin, database, and compatibility regression coverage.

Adds no database migration. Upgrades from public v0.8.1 retain the existing schema/migration ledger and owner/runtime data. See the [release notes](docs/releases/v0.8.2.md) and [upgrade guide](docs/UPGRADING.md).

## 0.8.1 - ActivityPub Product Acceptance Corrections

**Publicly released September 6, 2026.**

v0.8.1 finalizes the accepted ActivityPub source after product acceptance corrected the original v0.8.0 RC. The previously delivered v0.8.0 ZIP remains immutable historical evidence.

Compared with public v0.7.2, Bonumark Stream v0.8.1 adds optional ActivityPub federation while preserving Bonumark as a self-hosted, single-owner personal publishing system first.

### Highlights

- Publishes normal Bonumark Stream Posts to followers on Mastodon, GoToSocial, Misskey, and compatible ActivityPub platforms.
- Adds stable single-owner WebFinger and actor discovery plus read-only outbox and object routes.
- Supports follower requests, approval or rejection, Follow and Unfollow, inbound replies, Likes, boosts, and exact Undo behavior.
- Adds a private, chronological, non-algorithmic frontend Following timeline with private conversation views and owner Reply, Like, Unlike, Boost, and Unboost actions.
- Keeps replies inside the native frontend Stream composer, removes redundant conversation self-links, uses plain-language empty and deleted states, and enlarges Following actions for dependable touch use.
- Adds visible active Like and Boost states, Reply and Replying... composer states, and plain-language interaction notices.
- Accepts media-only Notes and preserves full-frame single images and galleries, distinct alt text, and content-warning containment of text and media.
- Shows incoming remote Likes and boosts privately to the owner with the correct prepared post identity and publication-generation boundaries.
- Keeps remote actors separate from local accounts and remote content separate from Bonumark's public Stream and archive.
- Preserves durable local post identity while assigning each federated publication lifetime its own immutable object generation.
- Permanently Tombstones a deleted generation and gives a republished post a new ActivityPub object identity.
- Delivers multiple images and alt text through generation-aware Create and Update activities.
- Adds encrypted signing-key storage and rotation, legacy RSA and RFC 9421 signature support, digest and replay protection, SSRF-safe fetching, and bounded remote data handling.
- Adds asynchronous delivery, retries, dead letters, queue inspection and repair, actor/domain blocking, remote cache lifecycle controls, federation pause, and delivery suspension.
- Adds irreversible permanent Actor Delete with explicit confirmation and permanent non-resurrection of the retired actor URI.
- Keeps ActivityPub optional and disabled by default.

### Database changes

Adds no migration compared with the historical v0.8.0 RC. Upgrades from public v0.7.2 apply migrations `0018` through `0028` for ActivityPub identity, keys, publications, delivery, followers, Following, interactions, blocks, actor retirement, and remote-actor lifecycle state.

The migrations do not rewrite existing post bodies or replace existing posts, profiles, media, comments, Likes, themes, imports, exports, runtime state, or other owner data.

### Hosting and compatibility

ActivityPub requires a canonical root-level HTTPS site, domain-root WebFinger routing, OpenSSL, cURL with outbound HTTPS access, protected private storage, and dependable server cron or protected web cron. Subdirectory installs need explicit hosting-level domain-root WebFinger routing.

The required final-package compatibility matrix covers PHP 8.1 and 8.3 with MySQL 8.0/8.4 and MariaDB 10.6/11.4; its v0.8.1 result is recorded separately in the finalization report. Live interoperability testing covered Mastodon, GoToSocial, and Misskey.io. Misskey.io accepted Update activities but did not apply changed Note text during testing; no Bonumark payload defect was identified.

See the [v0.8.1 release notes](docs/releases/v0.8.1.md) and [ActivityPub guide](docs/ACTIVITYPUB.md) for the complete owner and operator summary.

## 0.7.2 - Hosting Portability & Upgrade Workflow

Bonumark Stream v0.7.2 is the next intended public GitHub release after v0.6.0. It consolidates the completed v0.6.1 through v0.6.8 development line and supersedes the unreleased v0.7.0 and v0.7.1 release candidates.

### Highlights

- Formalizes locked-down application trees as a supported operating model where PHP can write required runtime storage without owning package-managed application code.
- Adds the owner-run `scripts/deploy-update.php` workflow for shell-access deployments while keeping Admin ZIP upgrades for hosts where PHP can safely replace application files.
- Routes both upgrade paths through the same core engine for package validation, owner-data preservation, private software backups, selective pre-migration rollback, obsolete-file cleanup, migration recovery, and upgrade-history recording.
- Adds read-only deployment verification, pending-migration and obsolete-file checks, safer private-path probing, real clean-route testing, and CLI-only protection for shipped scripts.
- Adds maintained Nginx guidance and explicit PHP 8.1+, MySQL 8.0+, and MariaDB 10.6+ compatibility targets.
- Adds a GitHub Actions matrix covering PHP 8.1/8.3 with MySQL 8.0/8.4 and MariaDB 10.6/11.4.
- Corrects release-candidate verification so CI tests a clean tracked source tree, includes the Remote Stream Posts API route in repository source, and validates current fresh installs separately from historical v0.4.x migration replay.
- Keeps the supported upgrade floor at v0.4.0 and the existing owner-data preservation boundary.
- Adds no new database migration compared with v0.6.0.

Detailed v0.6.1 through v0.6.8 development history and the unreleased v0.7.0/v0.7.1 candidate notes remain in [`_bonumark_stream/CHANGELOG.md`](_bonumark_stream/CHANGELOG.md).

## 0.6.0 - Profiles & Theme Architecture 2.0

Bonumark Stream v0.6.0 brings together the work completed since the last public release, v0.5.77.

### Highlights

- Promotes Profiles into a first-class public identity surface with headline, About, Now, location, interests, flexible links, Featured Work, cover media, Profile photos, structured identity metadata, and owner-controlled Profile export.
- Introduces Theme Architecture 2.0 with validated Layout Schema 1 composition for Profile, Stream Card, Site Header, and Home while keeping application behavior and component rendering in core.
- Preserves CSS-only theme compatibility through fixed legacy composition fallback.
- Consolidates the bundled theme set to a single default/reference theme, Midnight Ledger, and rebuilds it across the complete four-surface declarative stack.
- Hardens external link-preview metadata so remote document titles remain isolated from local document SEO and site-name suffixing.
- Strengthens package/upgrade protection around owner data and custom themes.
- Improves Profile image delivery with responsive candidates, bounded fallbacks, cover preload/high fetch priority, lazy gallery delivery, and optional WebP picture sources when supported by the host.
- Fixes Midnight Ledger's fresh/empty Profile layout so the identity card does not overlap the Site Header when no Profile cover has been added.
- Adds and expands regression coverage for declarative theme validation, component contracts, Profile metadata, link previews, Midnight Ledger composition, upgrade cleanup, and media delivery.

### Database changes

Upgrading from v0.5.77 adds three migrations:

- `0015_profile_identity_foundation.php` creates the Profile identity table and seeds existing accounts with empty Profile records.
- `0016_profile_featured_work.php` adds Featured Work storage.
- `0017_profile_photos.php` adds Profile photo-gallery storage.

The upgrade does not rewrite existing Stream Post or Page content.

### Upgrade notes

The built-in upgrader continues to support v0.4.0 and newer. It preserves configuration, database records, posts, pages, drafts, scheduled posts, revisions, comments, accounts, media, uploads, settings, analytics, API tokens, scheduled-task history, Local Places, custom themes, and other owner data.

Back up site files and the database before upgrading a production installation.

## 0.5.77 - Admin, Composer & Gallery Release

v0.5.77 was the previous public GitHub release. It added one-to-four-photo galleries, consolidated the front-end Stream composer, added front-end Quick edit and recoverable trash actions, rebuilt the Admin experience across desktop and mobile, improved media/page/comment/account/Local Places workflows, consolidated legacy Admin CSS, and hardened upgrade/package handling.

Earlier public release notes remain available in the repository's GitHub Releases history.
