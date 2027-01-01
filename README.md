# Bonumark Stream

Bonumark Stream is a microblog and short-form publishing platform for people who want their posts, photos, and notes on a site they control, not trapped inside social networks. It is open source and self-hosted, written in PHP for MySQL or MariaDB, and runs on ordinary web hosting. One owner publishes. Readers can like posts and, with an account, comment. Posts, Pages, and media move between sites through its exports, themes change the look without any code, and ActivityPub federation is optional, off until the owner turns it on.

Homepage: [bonumark.org](https://bonumark.org). Demo: [demo.bonumark.org](https://demo.bonumark.org).

## Screenshots

A test site with invented sample content and Midnight Ledger, the bundled theme.

| The public Stream | A post with a photo gallery |
|---|---|
| ![The public Stream at desktop width: the site's name, Juniper Vale, and its tagline in the header, a welcome post pinned at the top with its Like and Comments links, and under it the newest post, a short note with a drawing of a night sky and a crescent moon](docs/images/stream-desktop.png) | ![A single post at desktop width: a short note about a Saturday in the garden over a gallery of three drawings, rows of plants in garden beds across the top and, below, ripe tomatoes and two tools on a workbench](docs/images/post-desktop.png) |
| **Writing in the Stream composer** | **The Admin's Content screen** |
| ![The Stream composer, signed in as the owner: a note about planting the fall beds in the text box, buttons for photos, scheduling, a place, and more options beside the Post button, and two attached photos below it, each with its file name, its place in the gallery, arrows to reorder it, and a Remove button](docs/images/composer-desktop.png) | ![The Admin's Content screen: the side menu with Dashboard, Content, Media, Comments, Settings, and System, tabs for Stream posts, Pages, Places, and Analytics, filters for all, draft, scheduled, published, pinned, and trashed posts with their counts, search and bulk actions, and the list of posts, each with its status, date, and Edit and Actions buttons](docs/images/admin-content.png) |
| **The owner's Profile** | **The Stream on a phone** |
| ![The owner's Profile at desktop width: a cover drawing of hills at sunset, the profile picture, name, username, headline, location, and a one-line bio, and under them the About and Now sections side by side](docs/images/profile-desktop.png) | <img src="docs/images/stream-phone.png" alt="The Stream on a phone 390 pixels wide, in one column: the header, the pinned welcome post, and the newest post with its drawing of a night sky" width="240"> |

## What It Does

This describes `main`. Some of it is newer than the latest public release, and the [changelog](CHANGELOG.md) says what each build added.

**Publishing.** The owner writes in the composer at the top of their own Stream: post now, schedule for later, save a draft, or continue in the full editor, which has a visual mode and a Markdown mode. A post can carry a gallery of up to four photos, a link preview, or a check-in at a place. Pinned posts stay above the timeline, Pages hold what isn't a post, and Stream Posts and Pages keep their revisions to compare and restore. What you type is kept when a save is refused or your sign-in ends, and the composer keeps a text that wasn't posted. Recovery puts back links and blocks that the editors of v0.5.0 to v0.8.7 rewrote. Details: the [Markdown reference](docs/MARKDOWN.md), [what is kept](docs/INSTALL.md#what-you-write-is-kept), [pinned posts](docs/INSTALL.md#pinned-posts), the [Page lifecycle](docs/PAGE-LIFECYCLE.md), and the [feature list](docs/FEATURES.md#publishing).

**Media.** Uploads get random public file names. Where the server can, photos are re-encoded, which drops the camera, date, and location data they carry, and Strict privacy mode refuses an image that can't be cleaned. Profile pictures and covers are cleaned the same way. Details: [Media privacy](docs/MEDIA-PRIVACY.md) and the [feature list](docs/FEATURES.md#media).

**Profiles, comments, and likes.** The owner's public Profile has a headline, About and Now sections, links, a cover, photos, and featured work, with the metadata that link previews and search engines read. Anyone can like a post. Commenting takes an account: registration stays off until the owner opens it, the owner can hold a new commenter's first comment for review, and commenters can never publish. Details: the [account model](docs/ARCHITECTURE.md#account-model), the [security policy](SECURITY.md#account-model), and the [feature list](docs/FEATURES.md#profiles-and-participation).

**Themes.** A theme changes the look and holds no code: no PHP, no JavaScript, no HTML templates. The core renders every page and owns its markup and accessibility, and a theme arranges the supported public pages only through layout files the core validates. Midnight Ledger is the bundled theme. Details: [Theming](docs/THEMING.md) and [Declarative Layouts](docs/DECLARATIVE-LAYOUTS.md).

**Moving content.** Import takes a Bonumark export, Markdown, JSON, a Bluesky or Twitter/X archive, or a WordPress export, and shows a preview before it writes anything. Export writes Markdown, a static copy of the site, or a Full export with the posts, Pages, revisions, and media files, to move them to another Bonumark site. An export is not a backup: Import brings back content, not accounts, comments, or settings. The Database and Full exports also hold a copy of the whole database, accounts included, so keep them private, and keep server backups for full recovery. A site that moves to HTTPS, another domain, or another folder can take its new address in Admin. Details: [Importers](docs/IMPORTERS.md), [moving a site](docs/INSTALL.md#moving-a-site), and the [source of truth](docs/ARCHITECTURE.md#source-of-truth).

**Site and discovery.** Feeds, a sitemap, `robots.txt`, search, and SEO fields are built in. Privacy-First Analytics, off until the owner turns it on, counts page views with no cookies and no visitor IDs, and a visitor who isn't signed in gets no cookie from reading the site. Supported browsers can install the site as an app, and the owner's phone can share text and links straight into the composer. Details: [Privacy-First Analytics](docs/ANALYTICS.md), [cookies](SECURITY.md#cookies), [installing as an app](docs/INSTALL.md#install-as-app-after-setup), and the [feature list](docs/FEATURES.md#site-and-discovery).

**Scheduled tasks and the API.** One task runner publishes scheduled posts and does the background work, from server cron, protected web cron, or a fallback while the site is in use. The Remote Posting API is off by default. With it on, tokens limited to the scopes they're given create drafts, publish or schedule posts, and upload media, and a read-only catalog lists the published posts. It comes with an OpenAPI schema, client examples, and a guide for ChatGPT Actions. Details: [Scheduled Tasks](docs/SCHEDULED-TASKS.md), the [API reference](docs/API.md), [Remote Posting](docs/REMOTE-POSTING.md), and its [clients](docs/REMOTE-POSTING-CLIENTS.md).

**ActivityPub, optional.** It is off by default. Turned on, it sends the owner's new posts, edits, and deletions to followers on Mastodon, GoToSocial, Misskey, and other compatible platforms, signed and retried in the background, apart from saving the post. The owner can follow accounts in a private, chronological Following view, reply with normal posts, like and boost, and block accounts and domains. Remote accounts never become accounts on the site. Details: [ActivityPub](docs/ACTIVITYPUB.md).

**Upgrades.** Admin → System → Upgrade installs a release ZIP when PHP may replace the site's code. On a server where it may not, the owner runs the same upgrade from the command line. Both check the package first, back up the software, and run the database migrations, and the owner's data stays. Sites on v0.5.0 or newer upgrade directly. Details: [Upgrading](docs/UPGRADING.md#upgrade-paths).

**Security.** The installer asks for a one-time setup key from the site's files before it takes any settings. Admin checks the account's rights on every screen and action, Admin changes and public comments carry CSRF tokens, and sign-ins, comments, likes, and search are rate limited. Theme packages are checked for code before they install, and SVG uploads are refused. Details: the [security policy](SECURITY.md#security-model).

## How It Was Built

Jim Lunsford directs the project. He decides what it does and what each change must do, and he approves every merge, build, and release. AI tools write the code and the documents. By the Git history of `main` at commit `a3f0e28` (January 1, 2027), 1,812 commits, dated in Jim's time zone:

- **ChatGPT (OpenAI)**, May 25 to November 25, 2026: 164 commits, written with ChatGPT and committed under Jim's name, and one commit authored by OpenAI's Codex, on November 5.
- **Claude (Anthropic), through Claude Code**, November 25, 2026, to January 1, 2027: 1,474 commits.
- **Merges:** 171 merge commits, 128 of them merged pull requests. The other 2 commits were made by GitHub Actions, on August 26, 2026.

The work is split into numbered Works. Since November 25, Jim plans each one with Claude in a planning chat, which writes its prompt: what to change, the rules, the tests, and the report. A Claude Code session does the work on its own branch, runs the lint and the affected tests, and opens a draft pull request. CI then runs on the pull request: lint on PHP 8.4 and 8.5, and the tests the change needs on three PHP and database setups, from PHP 8.1 with MySQL 8.0 up to PHP 8.5. A branch that prepares a build runs the full test suite on six ([the matrix](docs/COMPATIBILITY.md#continuous-compatibility-matrix)). A pull request merges only when every check passes and Jim says go. A build, a tag, and a release each need their own go, and every delivered build is recorded with its SHA-256 and the commit it was built from in the [build ledger](https://github.com/jimlunsford/bonumarkstream/blob/main/BUILDS.json). The rules each session follows are in [CLAUDE.md](https://github.com/jimlunsford/bonumarkstream/blob/main/CLAUDE.md), and the plan is in the [roadmap](https://github.com/jimlunsford/bonumarkstream/blob/main/docs/development/ROADMAP.md).

## Run It

**Core requirements:**

- PHP 8.1 or newer, with 8.2 or newer recommended, and the PDO MySQL and mbstring extensions
- MySQL 8.0 or newer, or MariaDB 10.6 or newer
- A web server that routes Bonumark's clean URLs and blocks `_bonumark_stream/` and `scripts/` from the web. Apache and LiteSpeed use the included `.htaccess` files. For Nginx, start with the [Nginx guide](docs/server/NGINX.md).
- Storage that PHP can write to, which the installer checks

**Optional:** PHP cURL, built with libcurl 7.49 or later ([Compatibility](docs/COMPATIBILITY.md#documented-floors)), for link previews and remote media import, ZipArchive for Admin ZIP upgrades, theme ZIP installs, and ZIP exports, GD or Imagick for image cleaning and responsive sizes, and Fileinfo for checking upload types. HTTPS and regular backups of the database and files are recommended.

To install:

1. Download the release ZIP from [GitHub Releases](https://github.com/jimlunsford/bonumarkstream/releases).
2. Upload its contents to the web root or a subfolder.
3. Open `install.php`. From v0.8.7 on, the installer asks for a one-time setup key, which it writes to `_bonumark_stream/setup-key.php`: open that file with your file manager or FTP and paste the key. v0.8.3 asks for none.
4. Confirm the server checks, enter the database details, and create the Admin account.
5. Sign in at `/admin/`.

A new site starts empty, with no sample posts or Pages. The [install guide](docs/INSTALL.md) has every step, with Nginx, proxies, and mail. [Upgrading](docs/UPGRADING.md) covers upgrades from Admin and from the command line.

## Status

- **Latest public release:** v0.8.3, published November 4, 2026. [Download it](https://github.com/jimlunsford/bonumarkstream/releases/tag/v0.8.3) and read its [release notes](docs/releases/v0.8.3.md).
- **Current development build:** v0.8.13, Kept Words, the Visual Editor, and Imports. It is not a public release, and v0.8.3 stays the official download. Read the owner actions in its [release notes](docs/releases/v0.8.13.md) before upgrading.
- **Current version:** 0.8.13, the version `main` carries until the next build. A site should run a release, not `main`.
- **Pre-1.0:** Bonumark Stream is under active pre-1.0 development. v0.8.x is the current development line, so APIs, internals, installer behavior, and other pre-1.0 details may still change before 1.0. Back up and test before running it on a site that matters.
- **Not done yet:** what is left before the next public release, and the backlog, are in the [roadmap](https://github.com/jimlunsford/bonumarkstream/blob/main/docs/development/ROADMAP.md).

## Documents

- [Features](docs/FEATURES.md): every feature, by area
- [Install guide](docs/INSTALL.md), [Upgrading](docs/UPGRADING.md), and [Compatibility](docs/COMPATIBILITY.md)
- Server guides: [Nginx](docs/server/NGINX.md), [manual software deployment](docs/server/MANUAL-DEPLOYMENT.md), and [manual theme deployment](docs/server/MANUAL-THEME-DEPLOYMENT.md)
- [Architecture](docs/ARCHITECTURE.md), the [Dashboard state contract](docs/ADMIN-DASHBOARD.md), and the [Page lifecycle contract](docs/PAGE-LIFECYCLE.md)
- [Theming](docs/THEMING.md), [Declarative Layouts](docs/DECLARATIVE-LAYOUTS.md), and the [Admin UI guidelines](docs/ADMIN-UI-GUIDELINES.md)
- [Markdown reference](docs/MARKDOWN.md), [Importers](docs/IMPORTERS.md), [Media privacy](docs/MEDIA-PRIVACY.md), [Privacy-First Analytics](docs/ANALYTICS.md), and [Scheduled Tasks](docs/SCHEDULED-TASKS.md)
- [API reference](docs/API.md), [Remote Posting](docs/REMOTE-POSTING.md), [Remote Posting clients](docs/REMOTE-POSTING-CLIENTS.md), [ChatGPT Actions](docs/CHATGPT-ACTIONS.md), and the [OpenAPI schema](docs/openapi/bonumark-stream-api.json)
- [ActivityPub](docs/ACTIVITYPUB.md)
- [Release notes](docs/releases/) for each build from v0.8.1 on, and the [changelog](CHANGELOG.md), which lists the public releases from v0.5.77 on and the development builds from v0.8.4 on
- [Security policy](SECURITY.md) and [contributing](CONTRIBUTING.md)
- In the repository only: the [roadmap](https://github.com/jimlunsford/bonumarkstream/blob/main/docs/development/ROADMAP.md), the [development history](https://github.com/jimlunsford/bonumarkstream/tree/main/docs/development/history), the [build ledger](https://github.com/jimlunsford/bonumarkstream/blob/main/BUILDS.json), and [CLAUDE.md](https://github.com/jimlunsford/bonumarkstream/blob/main/CLAUDE.md)

## License and Credits

Bonumark Stream is free software, licensed under **AGPL-3.0-or-later**: the GNU Affero General Public License, version 3 or any later version. [LICENSE](LICENSE) holds the license text, and [NOTICE](NOTICE) the copyright notice. Midnight Ledger, the bundled theme, is part of the project. Bonumark Stream bundles no third-party libraries or fonts.

A [Phoenix 2:33 LLC](https://phoenix233.com) Project by [Jim Lunsford](https://jimlunsford.com).

## About the Maintainer

Jim Lunsford builds and maintains web applications, browser games, and publishing software, using AI workflows he built for coding and publishing. He writes the requirements and the build plan, directs the implementation with AI, tests what comes back, and decides what ships.

Featured projects:

- **[Free Country](https://github.com/jimlunsford/freecountry):** A free-to-play browser game for phones. Columbus, Indiana, has fallen to an invasion, and you stayed to fight to take it back. Each day you patrol, fight, and level up, working toward the bosses who hold the town. In development. Launching at [freecountrygame.com](https://freecountrygame.com/). [How it's built](https://jimlunsford.com/free-country-the-game-im-building/).
- **Bonumark Stream:** this project.
- **[Legend of the Green Dragon: Resurrection](https://github.com/jimlunsford/legend-of-the-green-dragon-resurrection):** The preservation and modernization of a classic browser-based role-playing game. Updated for modern PHP and database environments, with substantial security improvements and a redesigned responsive interface. [Live website](https://legendofthegreendragon.com/).
- **[Only Empowerment](https://github.com/jimlunsford/only-empowerment):** A free, privacy-focused interactive educational platform built around four original personal development frameworks. Developed with TypeScript, Preact, and Vite, with an emphasis on accessibility and user privacy. [Live website](https://onlyempowerment.com/).
- **[Proof](https://github.com/jimlunsford/proof):** A custom WordPress theme developed specifically for independent authorship, long-form content, books, and digital publishing. [Live website](https://jimlunsford.com/).

Work with Jim: [Work With Jim](https://jimlunsford.com/work-with-jim/), or his [contact page](https://jimlunsford.com/contact-jim-lunsford/).
