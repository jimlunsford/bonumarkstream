# Bonumark Stream Changelog

This file lists the public releases from v0.5.77 on and the development builds from v0.8.4 on, which are marked as unreleased. Each entry sums up a build in a few lines and links its release notes, which are the build's full write-up.

## 0.8.14 - Writing That Is Kept, a New Admin, and Easier Upgrades

**Publicly released January 1, 2027.** This is the current public release. It has the code of v0.8.13, with the guides and the README brought up to date.

The first public release since v0.8.3, with everything in the development builds from v0.8.4 to v0.8.13: a redesigned Admin, an editor and a composer that keep what you write, larger and more faithful imports and exports, a steadier ActivityPub, and upgrades that can be finished after a stop. Adds no database migration to v0.8.13's. Read the steps in the [upgrade guide](docs/UPGRADING.md#before-you-upgrade) first. See the [v0.8.14 release notes](docs/releases/v0.8.14.md).

## 0.8.13 - Kept Words, the Visual Editor, and Imports Development Build

**Unreleased development build. Not publicly released.** Public v0.8.3 remains unchanged. Includes everything in the unreleased v0.8.12 build.

Covers Work 95: a post open on two devices keeps both texts, and Back to the full editor shows what was typed; the composer keeps a text whose answer was lost or whose save stopped half way, and posts it once; Bold, Italic, Bullets and web addresses in the Visual editor do what they show; comments from before v0.8.0 show again on a post that had moved; an import brings in a post with many large photos and stores a shared photo once. No database migration, and the upgrade changes nothing that is stored. Read the owner actions in the [v0.8.13 development build notes](docs/releases/v0.8.13.md) before upgrading.

## 0.8.12 - Reliable Writing, ActivityPub, and Upgrades Development Build

**Unreleased development build. Not publicly released.** Public v0.8.3 remains unchanged. Includes everything in the unreleased v0.8.11 build.

Packages Works 76 to 94. What you type in the full editor, the composer, Quick edit and Edit Profile is kept when a save is refused, a sign-in ends or another browser saved first, and what the composer keeps stays with your account; titles, descriptions and addresses follow the text while they are the site's own; the Visual editor saves what it shows, and published pages show underscores, brackets and web addresses as typed; with ActivityPub on, a delivery is tried for nearly three days with the post as it is by then, blocks can be lifted, and changes made in a pause are sent after it; WordPress, X, Bluesky and Markdown imports come in whole, and drafts stay drafts; a theme's stylesheets load nothing from another server; a site that moved can take its new address; public pages and Admin say when the database can't be read; and from the next upgrade on, the same package finishes an upgrade that was stopped. Adds one database migration, `0045_generated_text_again`, which makes some titles and descriptions of earlier versions right. Read the owner actions in the [v0.8.12 development build notes](docs/releases/v0.8.12.md) before upgrading.

## 0.8.11 - Accounts and Sessions Development Build

**Unreleased development build. Not publicly released.** Public v0.8.3 remains unchanged. Includes everything in the unreleased v0.8.10 build.

Packages Works 71 to 75. The site sends its own session cookie, with its own name and path, Secure on HTTPS, HttpOnly and SameSite=Lax, whatever PHP's session settings are, and a sign-in made before the upgrade stays signed in and moves to it at its next visit; both sign-in forms offer Sign out every other device; a password change, a reset, Sign out all other devices and a status change also end a waiting email change, a reset or an email change under way, and the session where PHP can't give it a new ID; a new mail server, From Email or Admin email, widening Remote Posting and a new API token ask for the current password; and System Check has new PHP sessions and PHP error messages rows. No database migration. Read the owner actions in the [v0.8.11 development build notes](docs/releases/v0.8.11.md) before upgrading.

## 0.8.10 - ActivityPub Storage Limits Development Build

**Unreleased development build. Not publicly released.** Public v0.8.3 remains unchanged. Includes everything in the unreleased v0.8.9 build.

Packages Works 69 and 70. With ActivityPub on, the inbox keeps only what Bonumark uses of remote profiles and activities; remote replies and the notes of accounts the owner follows keep at most 64 KiB of HTML once cleaned; each network has daily limits on activities, new actors, new replies and new notes; every identifier the inbox keeps is at most 500 bytes, and those stored before keep working; and the scheduled tasks trim what earlier versions kept, a batch at a time. On every site: signing in to a site in a folder whose name has a space, outbound requests that PHP's cURL cannot set up refused with cURL's reason, Markdown Folders leaving out a file whose slug a scheduled post has, City only previews that match the post, and database migration 0044, which removes the unused `version` setting. Read the owner actions in the [v0.8.10 development build notes](docs/releases/v0.8.10.md) before upgrading.

## 0.8.9 - Reliable Scheduling and Themed Not-Found Pages Development Build

**Unreleased development build. Not publicly released.** Public v0.8.3 remains unchanged. Includes everything in the unreleased v0.8.8 build.

Packages Works 67 and 68: scheduled publishing that keeps going when one post cannot publish, with that post named on the Dashboard and in System Check, and publishing and scheduling that refuse a slug another post holds and name it; scheduled times that keep their seconds; missing posts and Pages answered inside the theme's layout; Remote API uploads that never take the place of the owner's files; text sent to ActivityPub followers as written; unsent text kept in the browser for each site; a libcurl row in System Check; read API fixes; Approximate area that never shows a place's name; and the README rewritten, with `LICENSE` holding only the license text and the project notice in a new `NOTICE` file, which finishing the upgrade installs. Adds no database migration. Read the owner actions in the [v0.8.9 development build notes](docs/releases/v0.8.9.md) before upgrading.

## 0.8.8 - Editor Fidelity and Large Archives Development Build

**Unreleased development build. Not publicly released.** Public v0.8.3 remains unchanged. Includes everything in the unreleased v0.8.7 build.

Packages Works 49 through 66H: an editor that keeps a post's Markdown, with Admin → System → Recovery for posts earlier editors rewrote; Markdown rendering fixes; revisions for Pages; archives, search, feeds, the sitemap, and Admin → Content that read only what they show; large imports and exports in steps; changes to accounts, sign-in, sessions, the Remote API, ActivityPub, media, and upgrades; and Midnight Ledger 1.9.11. Adds database migrations `0030` to `0043`. Every session signs in once more after the upgrade. Read the owner actions in the [v0.8.8 development build notes](docs/releases/v0.8.8.md) before upgrading.

## 0.8.7 - Security Hardening and Content Portability Development Build

**Unreleased development build. Not publicly released.** Public v0.8.3 remains unchanged. Supersedes the v0.8.6 development build, which was delivered for review and not shipped, and includes everything in the unreleased v0.8.4, v0.8.5, and v0.8.6 builds.

Packages sign-in throttling, sessions that end when a password changes, unique account email addresses, comment rate limits, an encrypted SMTP password, Import restoring content only (an export is not a backup, and the Database and Full exports hold a private copy of the whole database), a one-time setup key for fresh installs, stricter theme package rules, server rules for media and theme assets, and other hardening. Adds database migration `0029_accounts_sessions_and_limits`. Read the owner actions in the [v0.8.7 development build notes](docs/releases/v0.8.7.md) before upgrading.

## 0.8.6 - Security Hardening and Content Portability Development Build

**Delivered development build. Not shipped and never publicly released; superseded by v0.8.7.** Built for review from `6b14b4a` with Works 42 through 45. Its number is not reused. Its changes ship in v0.8.7, together with the pre-release fixes found while verifying it. See the [v0.8.7 development build notes](docs/releases/v0.8.7.md).

## 0.8.5 - Admin Black-and-White Palette Development Build

**Unreleased development build; never publicly released.** Public v0.8.3 remains unchanged. Supersedes the unaccepted v0.8.4 development build.

Replaces the dark Admin palette with a pure black background, white text, neutral gray surfaces and borders, and white primary buttons; success, danger, and warning are the only hues. Changes no layout or behavior and adds no database migration. See the [v0.8.5 development build notes](https://github.com/jimlunsford/bonumarkstream/blob/main/docs/development/history/releases/v0.8.5.md).

## 0.8.4 - Admin Redesign Development Staging Pass

**Development build only. Never publicly released.** Public v0.8.3 remains unchanged.

Packages the dark-first Admin foundation and the Dashboard, Content, Media, Comments, Settings, Pages, and System interfaces from Works 26 through 34, with Works 35 through 39. Adds no database migration. See the [v0.8.4 development build notes](https://github.com/jimlunsford/bonumarkstream/blob/main/docs/development/history/releases/v0.8.4.md).

## 0.8.3 - Timestamp Correction Hotfix

**Publicly released November 4, 2026.** Superseded by v0.8.14 on January 1, 2027.

Corrects RSS `pubDate` to the public post's publication instant, including scheduled posts, and interprets the sitemap's stored creation and modification times as UTC, without rewriting stored timestamps. Adds no database migration. See the [v0.8.3 release notes](docs/releases/v0.8.3.md) and the [public GitHub release](https://github.com/jimlunsford/bonumarkstream/releases/tag/v0.8.3).

## 0.8.2 - Core Interaction and Reliability Pass

**Publicly released September 26, 2026.** Superseded by v0.8.3 on November 4, 2026.

Gives eligible local and remote comments and Likes consistent public totals, keeps owner federated replies out of the main Stream, reorganizes ActivityPub Admin, and improves composer recovery, media descriptions, and accessibility. Adds no database migration. See the [v0.8.2 release notes](docs/releases/v0.8.2.md).

## 0.8.1 - ActivityPub Product Acceptance Corrections

**Publicly released September 6, 2026.**

Adds optional ActivityPub federation, disabled by default, while keeping Bonumark a self-hosted, single-owner publishing system first. Finalizes the source after product acceptance corrected the historical v0.8.0 release candidate. Upgrades from public v0.7.2 apply migrations `0018` through `0028`. See the [v0.8.1 release notes](docs/releases/v0.8.1.md) and the [ActivityPub guide](docs/ACTIVITYPUB.md).

## 0.7.2 - Hosting Portability & Upgrade Workflow

**Publicly released August 27, 2026.** Consolidates the v0.6.1 through v0.6.8 development line and supersedes the unreleased v0.7.0 and v0.7.1 release candidates.

Supports locked-down application trees, adds the owner-run `scripts/deploy-update.php` upgrade beside Admin ZIP upgrades, routes both through one upgrade engine, and adds deployment verification, Nginx guidance, and a PHP and database compatibility matrix. Adds no database migration compared with v0.6.0. See the [v0.7.2 GitHub release](https://github.com/jimlunsford/bonumarkstream/releases/tag/v0.7.2).

## 0.6.0 - Profiles & Theme Architecture 2.0

**Publicly released August 13, 2026.**

Makes Profiles a first-class public identity, adds Theme Architecture 2.0 with Layout Schema 1 composition for Profile, Stream Card, Site Header, and Home, and makes Midnight Ledger the single bundled theme. Adds migrations `0015` through `0017`. See the [v0.6.0 GitHub release](https://github.com/jimlunsford/bonumarkstream/releases/tag/v0.6.0).

## 0.5.77 - Admin, Composer & Gallery Release

**Publicly released August 6, 2026.**

Adds one-to-four-photo galleries, the consolidated front-end Stream composer, front-end Quick edit and recoverable trash actions, and an Admin rebuilt for desktop and mobile. See the [v0.5.77 GitHub release](https://github.com/jimlunsford/bonumarkstream/releases/tag/v0.5.77).

Earlier public release notes remain available in the repository's [GitHub Releases](https://github.com/jimlunsford/bonumarkstream/releases) history. The fuller entries this file had before Work 63 are kept in the repository, in [Changelog entries, v0.5.77 through v0.8.7](https://github.com/jimlunsford/bonumarkstream/blob/main/docs/development/history/changelog-0.5.77-0.8.7.md).
