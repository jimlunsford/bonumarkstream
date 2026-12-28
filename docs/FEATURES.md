# Features

Every feature of Bonumark Stream, by area. The [README](../README.md#what-it-does) sums them up, and each area here links the documents with the details. This list describes `main`; some of it is newer than the latest public release, and the [changelog](../CHANGELOG.md) says what each build added.

## Publishing

- Front-end Stream composer as the primary creation surface
- Post now, schedule, save draft, or continue in the full editor
- Drafts, scheduled posts, published posts, revisions, previews, trash, and restoration
- Pinned posts
- Inline Markdown Quick edit for published Stream Posts
- Stale-content conflict protection
- One-to-four-photo galleries with preview, ordering, responsive layouts, and full-size viewing
- Link previews, which go with their link and can be removed in the full editor
- Local Places check-ins
- Search and indexing controls

Details: the [Markdown reference](MARKDOWN.md), [pinned posts](INSTALL.md#pinned-posts), [scheduled posts](INSTALL.md#scheduled-posts), and the [Page lifecycle](PAGE-LIFECYCLE.md).

## Media

- Media Library with validated uploads
- Randomized public filenames for new uploads
- Best-effort image metadata removal with optional strict privacy mode
- Responsive image derivatives where supported
- Profile cover and gallery delivery optimized independently from normal Stream media

Details: [Media privacy](MEDIA-PRIVACY.md).

## Profiles and Participation

- Public owner Profile with headline, About, Now, location, interests, and flexible links
- Featured Work for published Stream Posts, Pages, and validated external URLs
- Profile cover media and photo gallery
- Canonical Profile URLs plus Open Graph, Twitter, and structured identity metadata
- Optional Commenter accounts
- Public comments with moderation and rate limits
- Public likes with rate limiting. The like cookie, `bms_stream_like_key`, is set only when a visitor likes a post, so the site can show which posts that browser liked. Viewing pages sets no like cookie and, for a visitor who is not signed in, no other cookie; see [Cookies](../SECURITY.md#cookies)
- Password reset and verification flows
- Remember-this-device login persistence
- Profile portability export to JSON, Markdown, and original local Profile media

Details: the [account model](ARCHITECTURE.md#account-model), [Remember this device](INSTALL.md#remember-this-device), and the [security policy](../SECURITY.md#security-model).

## Site and Discovery

- Pages, whose address and description follow a draft's title and text until you write your own
- RSS/feed support
- Sitemap and robots.txt handling
- Site Identity and navigation controls
- Optional Privacy-First Analytics, which counts page views without cookies or browser storage: a visitor who is not signed in gets no cookie from viewing pages, with analytics on or off. See [Cookies](../SECURITY.md#cookies)
- Basic installable PWA metadata and conservative service worker
- Mobile Web Share Target for text and URLs

Details: [Privacy-First Analytics](ANALYTICS.md) and [installing as an app](INSTALL.md#install-as-app-after-setup).

## Themes

- Code-free presentation packages: `theme.json`, CSS, images, fonts, screenshots, settings, documentation, and validated private Layout Schema JSON
- No PHP, JavaScript, HTML templates, SQL, routes, database access, permission logic, or other application code in a theme
- Midnight Ledger, the bundled default and reference theme

Details: [Theming](THEMING.md) and [Declarative Layouts](DECLARATIVE-LAYOUTS.md).

## Automation and Integrations

- Scheduled Tasks runner with server cron, protected web cron, health reporting, and history
- Optional token-scoped Remote Posting API
- Read-only Stream API catalog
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
- Markdown import/export
- Bonumark export and import, to move posts, Pages, revisions, and media between sites (not a backup; the Database and Full exports also hold a private copy of the whole database)
- Optional static export
- Owner-controlled Profile export
- Upgrade backups and recovery boundaries
- Managed and locked-down deployment models
- Admin and owner-run CLI upgrades through one shared upgrade engine
- Read-only System Check and installed-site deployment verification

Details: the [source of truth](ARCHITECTURE.md#source-of-truth), [Importers](IMPORTERS.md), and [Upgrading](UPGRADING.md).
