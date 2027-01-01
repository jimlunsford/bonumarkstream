# Features

Every feature of Bonumark Stream, by area. The [README](../README.md#what-it-does) sums them up, and each area here links the documents with the details. This list describes `main`; some of it is newer than the latest public release, and the [changelog](../CHANGELOG.md) says what each build added.

## Publishing

- Front-end Stream composer as the primary creation surface
- Post now, schedule, save draft, or continue in the full editor
- A full editor for Stream Posts and Pages with a [Visual and a Markdown pane and a preview](MARKDOWN.md)
- Drafts, scheduled posts, published posts, [revisions](PAGE-LIFECYCLE.md) to compare and restore, previews, Trash, restoration, search and bulk actions in [Admin](ADMIN-DASHBOARD.md)
- [Server autosave](INSTALL.md#what-you-write-is-kept) and recovery prompts, and what you typed is kept when a save is refused, a sign-in ends or another browser saved first, in the editor, the composer, Quick edit and Edit Profile
- [Recovery](INSTALL.md#what-you-write-is-kept) of links and blocks that the editors of v0.5.0 to v0.8.7 rewrote, in Admin → System → Recovery, with its Links and Editor views
- [Pinned posts](INSTALL.md#pinned-posts)
- Inline Markdown Quick edit for published Stream Posts
- A save over a newer version stops instead of replacing it
- One-to-four-photo galleries with preview, ordering, responsive layouts, and full-size viewing
- [Link previews](ARCHITECTURE.md#values-the-site-makes-for-a-post), which go with their link and can be removed in the full editor
- [Local Places](INSTALL.md#local-places) check-ins, from places you save in Admin → Content → Places
- Categories and tags that imports keep, and the Remote API and exports name
- Per-post search title, description, address and indexing settings

Details: the [Markdown reference](MARKDOWN.md), [pinned posts](INSTALL.md#pinned-posts), [scheduled posts](INSTALL.md#scheduled-posts), and the [Page lifecycle](PAGE-LIFECYCLE.md).

## Media

- Media Library with validated uploads, alt text and captions
- Randomized public filenames for new uploads
- Best-effort image metadata removal with optional [strict privacy mode](MEDIA-PRIVACY.md)
- Responsive image sizes where the server supports them, and [Optimize images](INSTALL.md#optimize-images) in Admin → Media for those uploaded before
- A media upload limit, set in Admin → Settings → Writing
- Profile cover and gallery delivery optimized independently from normal Stream media

Details: [Media privacy](MEDIA-PRIVACY.md).

## Profiles and Participation

- Public owner Profile with headline, About, Now, location, interests, and flexible links
- Featured Work for published Stream Posts, Pages, and validated external URLs
- Profile cover media and photo gallery
- Canonical Profile URLs plus Open Graph, Twitter, and structured identity metadata
- Optional Commenter accounts, off until you open registration: open or by [invite code](../SECURITY.md#account-model), with email verification and admin approval if you want them
- Public comments with moderation, rate limits and an option to hold a new commenter's first comment
- Public likes with rate limiting. The like cookie, `bms_stream_like_key`, is set only when a visitor likes a post, so the site can show which posts that browser liked. Viewing pages sets no like cookie and, for a visitor who is not signed in, no other cookie; see [Cookies](../SECURITY.md#cookies)
- [Sign-in throttling](../SECURITY.md#security-model), password reset and verification flows, and email changes confirmed at the new address
- [Remember this device](INSTALL.md#remember-this-device), and [Sign out all other devices](../SECURITY.md#account-model)
- Profile portability export to JSON, Markdown, and original local Profile media

Details: the [account model](ARCHITECTURE.md#account-model), [Remember this device](INSTALL.md#remember-this-device), and the [security policy](../SECURITY.md#security-model).

## Site and Discovery

- Pages, whose address and description follow a draft's title and text until you write your own
- Public search of published Stream Posts
- The Stream archive, RSS feeds, a sitemap and `robots.txt`
- Site identity (name, tagline, footer, favicon and share image), and public navigation menus
- [Mail](INSTALL.md#mail-and-sendmail) by SMTP or Sendmail, with a test email
- Moving a site to [HTTPS](INSTALL.md#moving-a-site-to-https), another domain or another folder, and changing its address in Admin
- Optional [Privacy-First Analytics](ANALYTICS.md), which counts page views without cookies or browser storage: a visitor who is not signed in gets no cookie from viewing pages, with analytics on or off. See [Cookies](../SECURITY.md#cookies)
- Basic installable PWA metadata and conservative service worker
- Mobile Web Share Target for text and URLs

Details: [Privacy-First Analytics](ANALYTICS.md) and [installing as an app](INSTALL.md#install-as-app-after-setup).

## Themes

- Code-free presentation packages: `theme.json`, CSS, images, fonts, screenshots, settings, documentation, and validated private Layout Schema JSON
- Install, update, choose and check themes in Admin → Settings → Themes, with settings for themes that have them
- No PHP, JavaScript, HTML templates, SQL, routes, database access, permission logic, or other application code in a theme
- Midnight Ledger, the bundled default and reference theme

Details: [Theming](THEMING.md) and [Declarative Layouts](DECLARATIVE-LAYOUTS.md).

## Automation and Integrations

- [Scheduled Tasks](SCHEDULED-TASKS.md) runner with server cron, protected web cron, a fallback while the site is used, health reporting, and history
- Optional token-scoped [Remote Posting API](REMOTE-POSTING.md)
- Read-only [Stream API catalog](API.md#read-stream-posts)
- Remote draft, publish, schedule, media upload, media import, and gallery workflows
- OpenAPI schema and client examples

Details: [Scheduled Tasks](SCHEDULED-TASKS.md), the [API reference](API.md), [Remote Posting](REMOTE-POSTING.md), [Remote Posting clients](REMOTE-POSTING-CLIENTS.md), and [ChatGPT Actions](CHATGPT-ACTIONS.md).

## Optional ActivityPub Federation

- Single-owner WebFinger, actor, outbox, and object discovery
- Signed Create, Update, Delete, Follow, Accept, Reject, Undo, Like, and Announce behavior
- Generation-aware republishing that never resurrects deleted object identities
- Multiple-image ActivityStreams attachments with alt text
- Inbound reply moderation plus separate inbound Like and boost state
- Private owner-only Following timeline and conversation views
- Chronological, non-algorithmic remote-post presentation
- Owner Follow, Unfollow, Reply, Like, Unlike, Boost, and Unboost actions
- Actor and domain blocking, with a list of blocks and Unblock
- Encrypted signing keys, key rotation, delivery retries over nearly three days, dead letters, and queue repair
- Reversible pause and delivery suspension; after a pause, followers hear of posts edited or withdrawn meanwhile
- Updates to followers when the owner's name, picture, or About changes
- Irreversible permanent Actor Delete

Details: [ActivityPub](ACTIVITYPUB.md) and the [v0.8.1 release notes](releases/v0.8.1.md), the public release that introduced it.

## Ownership and Portability

- Database-first runtime
- [Import](IMPORTERS.md) a Bonumark export, Markdown, JSON, a Bluesky or Twitter/X archive, or a WordPress export, with a preview first
- [Export](IMPORTERS.md) Markdown, a static copy of the site, a Full export with posts, Pages, revisions and media, or the database (the Database and Full exports hold a private copy of the whole database). An export is not a backup
- Owner-controlled Profile export
- Upgrade backups and recovery boundaries
- Managed and locked-down deployment models
- [Admin and owner-run upgrades](UPGRADING.md#upgrade-paths) through one shared upgrade engine
- Read-only System Check, Help, and installed-site deployment verification

Details: the [source of truth](ARCHITECTURE.md#source-of-truth), [Importers](IMPORTERS.md), and [Upgrading](UPGRADING.md).
