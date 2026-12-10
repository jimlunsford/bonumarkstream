# Package changelog, 0.8.0 through 0.8.7

Moved from `_bonumark_stream/CHANGELOG.md` in Work 63, when each changelog entry became a few lines with a link to the build's release notes. The entries are as they were then; links point to the same documents from here. Earlier entries are in [Package changelog, 0.5.x through 0.7.x](package-changelog-0.5-0.7.md).

## 0.8.7 - Security Hardening and Content Portability Development Build

**Unreleased development build. Not publicly released.** Public v0.8.3 remains unchanged. Supersedes the v0.8.6 development build, which was delivered for review and not shipped. Packages `main` at `a24adaf105f77535f3fa28723a65feb8ebbbbbb3` with Works 42 through 47; preparation changes only version identity, metadata, documentation, service-worker cache identity, and the release manifest.

- Accounts and sign-in: failed sign-ins are counted per username and network and per network, with a delay that doubles up to fifteen minutes; a username is never locked by itself, and remembered devices are not throttled. Public sign-in shows one message for unknown, pending, and inactive accounts and wrong passwords. Resetting your own password in Admin → Comments → Commenter accounts needs your current password.
- Sessions: each account has a credential generation. Changing or resetting a password, including an Admin reset, signs out the account's other sessions; the session that made the change stays signed in. Account and Admin → Account add **Sign out all other devices**, which also revokes the other remembered devices. Sessions from before the upgrade stay signed in until the account's next password change.
- Email addresses: each address belongs to one account, compared without regard to letter case. Changing your own address needs your current password and takes effect only after the confirmation link sent to the new address is opened. Accounts that already share an address keep it, and System Check lists them. Verification emails carry an absolute link, verification links work only for accounts still waiting for verification, and deactivating an account clears its verification and email-change links.
- Comments: five comments in ten minutes and fifty a day per commenter, ten in ten minutes and a hundred a day per network; the owner is not limited. Admin → Registration adds **Hold a new commenter's first comment for review**, off by default.
- Mail: the Sendmail transport runs only the program named by `mail_sendmail_path` in `config.php`, defaulting to `/usr/sbin/sendmail`, without a shell. The SMTP password is stored encrypted with a key derived from `security_salt`; a password an earlier version saved is encrypted when an upgrade completes or when Mail next reads it. Database and Full exports leave it out.
- Installer: a fresh install first asks for a one-time setup key that it writes to `_bonumark_stream/setup-key.php`, and deletes the file when it finishes. Wrong keys are limited per network. The installer accepts only a plain database host and name, shows one message for every database connection failure, and keeps its links, redirects, and session cookie inside a subfolder install. The configured database host and name cannot contain a semicolon.
- Themes and media: the theme installer refuses packages that contain or declare an SVG file and names the file. An installed theme that already uses SVG stays active, and Theme Health lists each SVG file as a warning. New `assets/themes/.htaccess` and `media/.htaccess` files and matching Nginx example locations serve theme assets and media with restrictive headers. Midnight Ledger 1.9.6 and the declarative fixture themes ship PNG screenshots.
- Export and Import are content-only portability, not a backup. Exports carry each record's publication time, pin state, stored creation time, and tags, plus a media library list. Import restores scheduled and publication times, SEO titles and robots settings, link previews, locations, galleries, pin state, and every media library file at its original path. A scheduled item whose time is missing or past imports as a draft. Admin → Import preselects **Use detected status** and **Preserve imported dates when available** for a Bonumark export. Front matter values with quotes or backslashes read back exactly as written.
- Hardening: inline Markdown links, images, autolinks, and code spans; one outbound address guard for link previews, remote media import, and ActivityPub; Stream script endpoints limited to this site's own core endpoints; `/api/v1/status` without a token returns only `ok`, `api`, and `authenticated`; the root `.htaccess` allows `/.well-known/` and denies other dot-directories; ActivityPub inbox lookups of uncached remote actors are limited per network and per actor host.
- Upgrade finish: no upgrader writes inside `media/` while it copies package files. When an upgrade completes, the upgraded code installs or repairs `media/.htaccess` from the release's managed copy at `_bonumark_stream/app/server-rules/media.htaccess`, and removes a root `CLAUDE.md` or `.gitattributes` that the installed release does not list, copying each replaced or removed file into the private upgrade backup first. Admin → Upgrade, the owner-run helper, and `php scripts/run-migrations.php --run` run this step; `--run` also runs it when no migration is pending. It writes only `media/.htaccess` and never changes uploaded media. A media folder the upgrading account cannot write no longer stops an upgrade: the upgrade completes and reports the folder. `scripts/deployment-check.php` always checks `media/.htaccess` and names the repair.
- System Check: the private folder check requests the site's own `_bonumark_stream/VERSION`, as the installer does, in root and subfolder installs. Public URL mode probes `api/v1/status` under the configured base URL without repeating a subfolder. A new **Media folder rules** check fails when `media/.htaccess` is missing or differs from the release's copy, and warns on Nginx, which does not read it.
- Upgrades: when an upgrade stops after its migrations begin, only the same ZIP, identified by SHA-256, resumes it unless the owner confirms a different package. Release ZIPs leave out the repository-only `.github/`, `CLAUDE.md`, `docs/development/`, and `.gitattributes` paths, and the release package checks pass on an extracted ZIP without `.gitattributes`.
- `SECURITY.md` lists the 0.8.x line as supported and 0.7.x through 0.4.x as upgrade sources only.
- Adds database migration `0029_accounts_sessions_and_limits`. An installation whose ledger is complete through 0028 has exactly that one migration pending. See the [v0.8.7 development build notes](../../releases/v0.8.7.md) and [upgrade guide](../../UPGRADING.md).

## 0.8.6 - Security Hardening and Content Portability Development Build

**Delivered development build. Not shipped and never publicly released; superseded by v0.8.7.** Built for review from `6b14b4a86233d44f3de0acaf0a617afca218b273`, which packaged `main` at `ea54079f875d8c2a2831607f78f08e5b2a70666b` with Works 42 through 45, as `bonumark-stream-v0.8.6.zip` (SHA-256 `ca77d59e82b1b6bc6f439b2502c2f9fef5feb43fcc5227ceba2b9f584ad89ff0`). Its number and bytes are not reused. Every change it contained ships in v0.8.7, together with the Work 47 pre-release fixes found while verifying it: the release package check that read `.gitattributes`, `media/.htaccess` on upgrade, the System Check private folder, Public URL mode, and Media folder rules checks, and root repository files left by earlier packages.

## 0.8.5 - Admin Black-and-White Palette Development Build

**Unreleased development build; never publicly released.** Public v0.8.3 remains unchanged. Supersedes the unaccepted v0.8.4 development build.

- Replaces the dark Admin palette tokens with a pure black background, white text, neutral gray surfaces and borders, and white primary buttons with black text. Success, danger, and warning are the only hues.
- Routes every hardcoded color observed rendering on an Admin screen (including hover, focus, empty, warning, error, and destructive states) through the `--admin-*` tokens, removing green, teal, blue-gray, cream, and amber tints. Adds neutral `--admin-overlay` and `--admin-shadow-color` tokens.
- Extends the tokens to the sign-in screen and the Admin preview bar (color only).
- Underlines in-content text links and link-style buttons so they stay distinguishable from white body text. Focus rings are white on black.
- Changes no layout, spacing, typography, or behavior. Adds no database migration; the migration set still ends at 0028. The dormant `admin-appearance-light` palette, public themes, and public-site CSS are unchanged.

## 0.8.4 - Admin Redesign Development Staging Pass

**Development build only. Never publicly released.** Public v0.8.3 remains unchanged.

- Packages the accepted dark-first Admin foundation and Dashboard, Content, Media, Comments, Settings, Pages, and System interfaces from Works 26 through 34.
- Includes the accepted timestamp and export corrections, blocked-actor cache protection (Work 35), revocation confirmation safety (Work 36), Page restoration and creation safety (Works 37 and 38), and collision-safe Remote API test startup with negative controls (Work 39).
- Preserves the supported Admin ZIP and owner-run upgrade engines and owner/runtime data boundaries. Adds no database migration; the migration set still ends at 0028.
- Preparation changes version identity, metadata, documentation, and the release manifest only. Deployment readiness additionally requires an isolated rehearsal from the actual target installation and verified recovery material.

## 0.8.3 - Timestamp Correction Hotfix

**Publicly released November 4, 2026.** The approved v0.8.3 tag and ZIP are preserved; any later repository documentation maintenance does not modify that published artifact.

- Corrects RSS `pubDate` to represent the same publication instant as the public post, including scheduled posts, instead of interpreting UTC storage as local time and shifting the result by the local offset.
- Interprets sitemap database creation/modification fields as UTC, preserves explicit offsets and authored local fallbacks, and retains modification-date precedence for individual content plus existing collection aggregation behavior.
- Preserves the historical `stream_published_at_utc_cutover` policy, including the distinction between pre-cutover local values and later UTC values. No stored timestamps or owner content are rewritten.
- Includes permanent coverage for EST/EDT, both daylight-saving transitions, explicit offsets, legacy/cutover values, scheduled publication, and independent RSS versus sitemap semantics.
- Aligns version/package/cache metadata and corrects stale documentation that described public v0.8.2 as unreleased.

Adds no database migration. A healthy v0.8.2 installation through migration 0028 has no new migration to run. Existing upgrade validation, owner-data preservation, and rollback/recovery rules remain unchanged. See the [v0.8.3 release notes](../../releases/v0.8.3.md) and [upgrade guide](../../UPGRADING.md). The [public GitHub release](https://github.com/jimlunsford/bonumarkstream/releases/tag/v0.8.3) records the exact approved package checksum and verification.

## 0.8.2 - Core Interaction and Reliability Pass

- Publicly released September 26, 2026. Originally prepared from the accepted historical develop baseline 8b29f8c627616ac090573c5c5a09943d80f0d6f1. The preparation and development evidence below is retained as history; the public release record documents final acceptance.
- Unifies approved publicly visible local comments and eligible active remote replies for the current publication generation. Pending, private, deleted, blocked/ineligible, and stale-generation remote replies are excluded.
- Unifies eligible local and active current-generation remote Like totals without disclosing private reaction identities. Undo/removal, moderation, initial rendering, asynchronous updates, and reloads share the eligibility contract.
- Keeps published owner federated replies out of ordinary main Stream, pinned, and archive output while preserving local post identity, permalink access, and conversation context.
- Reuses full local/remote comment identity metadata, readable site-local dates, and ISO datetime values.
- Reorganizes ActivityPub Admin around owner workflows, ten-row stable pagination, global queue/check summaries, failure-aware disclosures, and an isolated collapsed Danger Zone. Existing authorization, CSRF, mutations, key and actor lifecycle remain unchanged.
- Corrects UTF-8 front-matter newline parsing and generated-metadata truncation, including the core fallback without mbstring.
- Retains composer fields and selected files after asynchronous rejection or network failure. Session-backed text/metadata recovery handles full navigation, which still requires native file reselection. Per-form receipts and atomic content creation protect retries; uncertain outcomes block blind replay.
- Explicitly validates the existing 255-Unicode-code-point media alt contract and retains rejected Admin alt/caption input. Authored descriptions remain authoritative; missing descriptions no longer inherit titles/excerpts, and empty values do not imply decorative intent.
- Corrects gallery usage queries using distinct native PDO placeholders. Reports current post/Page and legacy import references, explicitly excluding Profile and revisions; unknown usage is not treated as zero. Trash preserves files, and permanent deletion retains its existing explicit-confirmation boundary.
- Makes card convenience navigation selection-, drag-, cancellation-, modifier-, and child-control-aware. Improves main landmarks and skip destinations without inventing visible post headlines.
- Adds stable polite comment status, busy/error semantics, conditional focus restoration, draft-preserving updates, and visible Like/Liked action wording. Actual screen-reader listening remains unverified.
- Fingerprints core CSS/JavaScript and service-worker identity to prevent stale assets during same-version development.
- Retains development acceptance at 390 x 844 and 360 x 800 plus genuine phone/touch selection, confirmed by Jim. Final v0.8.2 acceptance subsequently passed at both viewport sizes, as recorded in the public release.
- Final candidate application and federation acceptance was subsequently recorded in the public release.
- Adds no database migration. Migration files remain unchanged through 0028. Upgrades from public v0.8.1 preserve owner data, configuration, lock, custom themes, signing identity, relationships, and the healthy migration ledger.
- Aligns release identity, current-version documentation, changelogs, and package metadata while correcting the stale v0.8.1 public-release wording.

## 0.8.1 - ActivityPub Product Acceptance Corrections

- Prepares the corrected ActivityPub release candidate from accepted functional freeze `fcdb793353bf12c3416a45f07386b0f94c785193`; public release remains v0.7.2 pending separate authorization.
- Preserves the historical v0.8.0 ZIP as immutable RC evidence. It was built, delivered, installed, and used for live interoperability testing before the product corrections below.
- Uses plain-language deleted-post, empty-state, Like, Boost, Unlike, and Unboost notices; removes redundant Conversation self-links.
- Keeps replies inside the native frontend composer, with Reply and Replying... states and normal Bonumark post identity.
- Shows active Like and Boost states and preserves the accepted 44px Following interaction targets and phone-width containment of long text, handles, and links.
- Accepts media-only remote Notes and presents single images and multi-image galleries in full frame, preserving alt text, image activation, and content-warning containment of both text and media.
- Presents incoming remote Likes and boosts privately to the owner, uses the prepared Stream `post_id`, and keeps Undo and publication-generation interaction state correctly scoped.
- Includes the stronger real-database publication-generation regression coverage completed during acceptance.
- Retains all accepted core behavior and theme-owned appearance from the functional freeze. Finalization changes only release identity, package metadata, cache identity, and documentation.
- Adds no database migration compared with the historical v0.8.0 RC. Migrations remain sequential through `0028_activitypub_remote_actor_lifecycle.php`; upgrades from public v0.7.2 apply `0018` through `0028`.

## 0.8.0 - ActivityPub Federation

- Integrates the completed ActivityPub Stages 1 through 7 and Stage 6.5 subsystem as the v0.8.0 release candidate.
- Keeps ActivityPub optional, default-off, single-owner, and subordinate to Bonumark's existing personal publishing model.
- Adds WebFinger, stable actor/outbox/object discovery, encrypted signing keys, key rotation, legacy RSA and RFC 9421 signatures, digest validation, replay protection, SSRF-safe remote access, and actor/key/activity consistency checks.
- Adds authenticated follower handling, moderation, owner Follow and Unfollow, inbound replies, Likes, Announces and Undo, owner Reply, Like, Unlike, Boost and Unboost, actor/domain blocking, and remote identity lifecycle handling.
- Adds generation-aware Create, Update, and Delete delivery with media, alt text, shared-inbox deduplication, asynchronous retries, dead letters, immutable payload reuse, queue repair, pause, delivery suspension, and irreversible Actor Delete.
- Adds the private frontend Following timeline and conversation views while keeping ordinary participation controls out of Admin and preserving the core/theme responsibility boundary.
- Adds migrations `0018_activitypub_foundation.php` through `0028_activitypub_remote_actor_lifecycle.php` without renumbering or rewriting historical migrations.
- Preserves existing posts, Pages, profiles, comments, local Likes, media, themes, imports, exports, runtime data, configuration, accounts, settings, API state, and other owner data.
- Updates all current version surfaces, user/operator documentation, package metadata, OpenAPI metadata, service-worker cache identity, and release notes for v0.8.0.
- Expands release-candidate verification so release-branch compatibility jobs enforce the final manifest and validate a freshly built and extracted distributable package.
