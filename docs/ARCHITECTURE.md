# Bonumark Stream Architecture

Bonumark Stream is a dynamic, database-first microblog CMS designed for normal shared hosting.

## Design priorities

Bonumark Stream is designed around a simple idea: short-form publishing should be as easy as posting to a social platform while the site owner keeps control of the domain, database, media, presentation, and archive.

That means the project favors:

- Self-hosting and content ownership
- Fast short-form publishing
- A single owner/publisher model
- Shared-hosting and VPS compatibility
- Portable data and media
- Privacy-conscious defaults
- Code-free themes with a strict application boundary
- Upgrade paths that preserve owner data

## Source of truth

The database is the runtime source of truth for posts, pages, accounts, Profiles, comments, media records, settings, likes, drafts, trash, revisions, scheduled work, Local Places, analytics, and registration data.

Markdown is used for import, export, and portability. Runtime rendering does not depend on Markdown files as fallback storage. Import is content-only: it restores Stream Posts, Pages, their revisions, and the media library, never comments, accounts, settings, or analytics, so an export is not a backup. The Database and Full exports hold a copy of the whole database, accounts and their password hashes included, and must be kept private.

## Durable post identity

A Bonumark post's database ID is immutable for the lifetime of that logical post and survives every reversible lifecycle transition. Slug changes, draft, scheduled, and published status changes, unpublish, trash, restore, and republish update the existing `posts` row. Permanent deletion is the only normal lifecycle operation that removes that row. Admin addresses each Stream Post and Page by this ID, as in `admin/edit.php?id=42`; an older Admin address by section and file still opens the post, by redirecting to its ID.

Trash records retain a nullable reference to the durable post ID. The nullable form preserves compatibility with historical trash records created before durable row identity was enforced. New code must not implement a lifecycle transition by deleting and reinserting an existing logical post.

A Stream Post in Trash keeps its row and leaves its address to others. The row's slug gets a mark that no slug can hold (`bms_slug_in_trash()`), and the Trash record keeps the real one, which Restore gives back. Code that reads a trashed row's slug goes through `bms_slug_before_trash()`, as `bms_database_row_to_content_page()` does, and code that asks whether a slug is free also asks `bms_trashed_post_with_slug()`. A row that an earlier version moved to Trash still holds its slug, until another post with that slug goes to Trash.

Restore gives a Stream Post back its status too, except a scheduled one whose time has passed by the database's clock: that one comes back as a draft (`bms_restore_trash_item()`), since the next run of the scheduled tasks would publish it.

Restore, Delete for good, the bulk delete and Empty Trash each hold a post's Trash record and its row in one transaction (`bms_hold_trash_item()`), and a Page's record in the same way. So a post is restored or deleted for good, never both: the one that comes second finds it gone, and throws `BmsNotInTrash`.

What two browsers can change at once is written the same way elsewhere: `bms_content_transaction()` runs one transaction, which holds a row, reads it again once it is held, and writes. The menu's items are added so (`bms_add_navigation_item()`), and Edit Profile is saved so, its picture, cover and photos included, under the account's row, as a Profile can have none of its own (`bms_save_current_user_profile()`). With MariaDB's `innodb_snapshot_isolation` on, such a transaction fails when another one has changed a row it writes since it began, so `bms_db()` turns that off for the site's connection where the server has it on by default.

Pages are the one exception to keeping the row through Trash. Moving a Page to Trash removes its `posts` row, and its trash record keeps the Page's ID. Restoring the Page gives it back that ID when no row holds it. When a row does, or when the trash record holds no ID (a Page trashed by an earlier version), the restored Page gets a new ID.

## Values the site makes for a post

A Stream Post saved with its title, search title, description or slug blank gets each from its text, its media or, for a check-in, its place as the post shows it (`bms_stream_prepare_metadata_fields()` in `_bonumark_stream/app/functions-content.php`). A later save in the full editor or in either quick edit makes each of them again, in the save's own write, while it is still what the site made: while it equals what the site makes from the post as it is stored just before the save, or, for a check-in, from the same place in another display mode (`bms_stream_prepare_saved_post_fields()`, and `bms_stream_quick_edit_post()` for the Stream's Quick edit). A title or a description as a version through v0.8.5 stored it, with a backslash before each quote and without one at either end (`bms_stream_value_through_v085()`), counts too in a post made before the site left that version (`bms_left_v085_at()`), and in one whose three values are all in that form, as an export of such a site brings them. Any other value is the owner's and is never changed. The two forms also send what the site had made as they opened (`stream_as_made`), so a field the owner left alone goes on from the post as it is stored now, also when it was saved in another window since; the editor's autosave copies leave such a field out, and are kept under the post's id, so they stay the draft's when its slug changes.

The slug follows only while the post was never public. `bms_post_was_public()` says so from what is stored: the time a post was published at, which it keeps in Drafts, a revision of it kept as published, which moving it to Drafts leaves, and what ActivityPub keeps of it. When that can't be read, the slug stays. A post an import brought without any of these counts as never public. A number at the end of a slug whose words are what the site makes from the text or the place counts as the site's, whether or not another post holds the ones before it. At the end of a slug made from the title it counts only while other posts hold, or held, them (`bms_stream_slugs_were_held()`). Restore Over Current makes such a slug again from the text it puts back. Everything else that writes a post, such as a new post, an import, the Remote API, Editor Recovery or Link Recovery, leaves these values as it is given them. `scripts/post-values-follow-runtime-test.php` checks each screen.

A Page's Meta Description and Slug follow it in the same way, from its text and its title (`bms_page_prepare_saved_fields()`; see the [Page lifecycle](PAGE-LIFECYCLE.md#saving-a-page)).

A link card is part of the post it was made in: a save in the full editor, and its preview, read the card and the place that stay from the post being edited, never from its address. The card goes when a save takes its address out of the text (`bms_link_preview_stays()` in `_bonumark_stream/app/link-preview.php`): in the full editor and in the Stream's Quick edit. The addresses of both texts are compared as the card's own is cleaned, those the page links and those written out alike. A card whose address the stored text doesn't have stays, as the composer, an import or the Remote API can store one, until **Remove this link card** in the full editor. Writes of the exact text, as Link Recovery makes them, leave the card, and no save fetches anything. `scripts/post-card-place-runtime-test.php` checks each way.

The form of the full editor, for a Stream Post or a Page, sends the hash of the version it was opened on (`bms_editor_content_hash()` in `_bonumark_stream/app/editor.php`), over the post's content and its status, as the Stream's Quick edit does. A save where the stored post has another one, checked again on the held row, writes nothing. A form sent again after its own save, as by a second press, is no newer version (`bms_editor_note_saved()`). A form without a hash, from before an upgrade, is saved as it always was. A save that is refused, for this or for any other reason, keeps the form it was sent in the session and leads back to the editor, whose address names it (`bms_editor_refuse()`): a reload shows it again and sends nothing. The session keeps the newest of them, up to 8 MB, and the save that goes through forgets its own. `scripts/editor-writing-runtime-test.php` checks this and what the editor, the composer and Quick edit do with what is typed.

A paste or Add Media in the Visual pane changes a copy of the pane, and the blocks that differ then take the place of the pane's in one editing command of the browser's (`editPane()` in `assets/editor.js`), so the browser's undo knows it. `tidyPaneHistory()` puts the selection back, and takes out what an undo or a redo brings back from before the pane was last put in whole, as when Visual mode is opened.

Where a page names a post to a member or a visitor outside the post itself, as My comments and Featured work do, it uses the title of the post's own page (`bms_stream_public_title()`), and only while the post is published. The Internal title is the owner's.

No Stream Post gets the slug `page` or `stream`: `/stream/page/` and `/stream/stream/` show the Stream archive (`bms_stream_slug_is_reserved()`). A slug the site makes, or one an import or the Remote API brings, is numbered past them, as past another post's; one the owner types is refused (`bms_stream_typed_slug_problem()`); a post that has one keeps it. A Page's slug is not affected.

## Account model

Bonumark Stream has two account types:

- **Admin**: sole publisher and site manager. The Admin publishes posts, creates Pages, manages media and comments, configures the site, manages themes, runs imports and exports, manages integrations, and runs supported upgrades.
- **Commenter**: participation account for comments and Profile/account features when enabled. A Commenter can manage their basic account and Profile details and comment. A Commenter cannot publish Stream Posts, create Pages, upload media, manage themes, or reach publishing or system administration.

The publishing model is intentionally owner-controlled rather than multi-author: Bonumark Stream is not a social network and not a multi-author publishing platform.

## Request flow

- `/` renders the Stream home.
- `/stream/` remains a supported alias.
- Clean public routes are handled by `index.php`.
- `bms_answer_public_route()` (`_bonumark_stream/app/functions-errors.php`) answers every public route. It holds the page back until it is finished. When a read the page was made with failed, the general notice takes the page's place, with HTTP 503; any other error gives the notice with HTTP 500. The account page changes sign-ins, so it is not held back: it sends its page in one piece at its end, or the notice when a read failed, the sign-in's included. Its answer to a form, or to a verification or email confirmation link, says what became of it instead (`bms_public_route_answers()`): lookups in it go on with a default, and when that page can't be made at all, the notice in its place says it too. `profile-export.php` is answered the same way, and its finished ZIP goes out as it is read. Code that changes or exports a stored Profile reads it with `bms_profile_identity_to_use()`, which refuses while it can't be read, so nothing blank is written over it. A lookup that goes on with a default after a database error reports it through `bms_log_lookup_failure()`, so a page never passes off a failed read as an empty list or a missing post.
- `bms_answer_failures()`, in the same file, answers what nothing else catches, at every other address: each Admin screen, the installer, the manifest, the app icon, the analytics collector, likes, the Remote API, web cron and ActivityPub. `functions.php` calls it once, as each web request starts. `bms_answer_failure()` sends HTTP 503 with `Retry-After` when the database can't be read and HTTP 500 for anything else, in the shape the address's other failures have (`bms_failure_shape()`), and writes one line to the error log. It needs no database, session, theme or `config.php`. A page that has begun to go out ends with the notice. An Admin screen begins after its header and menu, which `bms_admin_header()` sends in one piece. A new address that answers JSON, or anything else that is not a page, goes in `bms_failure_shape()` and in the lists of `scripts/plain-failures-runtime-test.php`.
- Every address but a public page reads the database first as `database.php` loads (`bms_require_readable_database()`), so none goes on with the defaults of settings it can't read. An ActivityPub address never answers 404 or 410 after a failed read: another server would take the account or the post for gone.
- `bms_config()` (`functions.php`) loads `config.php` once in a request. On an installed site, a file that can't be read is a `BmsConfigUnreadable` for every caller, never an empty configuration. What the file prints is dropped (`bms_hold_config_output()`), but for the text of an answer of its own: an HTTP status, the text, and an `exit`. Nothing on the way to a failure's answer needs the file.
- Admin routes live under `/admin/`.
- Public rendering is dynamic by default.
- Static Site Export reuses the normal core rendering path as optional tooling.

## Lists of posts

Home, the Stream archive and Load More, the feeds, search, the sitemap, and Admin → Content read only the posts they show, so their memory does not grow with the archive. `_bonumark_stream/app/stream-order.php` returns one page of a list, with `COUNT(*)` for the page links.

The Stream order has one definition, in PHP: `bms_sort_stream_posts()` orders posts by `bms_stream_sort_timestamp()`, newest first, then by file name, then in the order the database listed them. Each post stores its place in that order on its row (`sort_time`, `sort_file`, `sort_tie`), with `in_sitemap`, all computed by `bms_stream_sort_key()` in `_bonumark_stream/app/stream-sort-key.php`. Lists order by those columns, and the keys `stream_order` and `stream_order_all` serve each list's `ORDER BY … LIMIT` without sorting the archive. The sitemap reads its posts in batches on the stored order and becomes a sitemap index past 50,000 URLs; a file of the index finds its first post through `stream_order`.

A finished sitemap document, `sitemap.xml` or a file of its index, is kept in `_bonumark_stream/tmp/sitemap/` for five minutes (`bms_sitemap_document()`). One request at a time makes one, under a database lock. The others get the one kept before, when nothing has changed since, or wait for it. A document's name includes the sitemap's edition, the setting `sitemap_edition` (`_bonumark_stream/app/sitemap-edition.php`): code that changes what the sitemap lists calls `bms_sitemap_changed()`, which stores a new edition, so an earlier document is not given out again. A change to an account asks `bms_sitemap_listed_profile()` first, which holds its row, and then calls `bms_sitemap_profile_changed()`: only a change that takes the Profile's address out of the sitemap stores a new edition, so a member's saves don't have it made each time. A change to whether Profiles are listed stores a new edition before the setting is stored. Where none can be kept, a network has 30 made in a minute at most.

Code that writes a posts row calls `bms_stream_sort_key_refresh()` for it, which also notes the change for the sitemap. A change to a setting the key reads (the timezone, the published-time cutover, or the single-post indexing policy) recomputes every post. Static Site Export reads its posts on the stored order as well, with `bms_stream_query_each()`, a batch at a time. `bms_sort_stream_posts()` still orders the sitemap of a site whose posts migration 0033 has not keyed yet. A Profile lists no posts; it shows only their count. `scripts/stream-sort-key-runtime-test.php` checks that each path that writes a post stores what PHP computes, and `scripts/stream-order-equivalence-runtime-test.php` that every list matches the order before the keys were stored.

## Imports and exports in steps

Neither an import nor an export holds the whole archive in one request, and each works in steps of about ten seconds, so a site of any size stays inside ordinary PHP memory and time limits.

- **Import previews** live in the database (migration 0034): one `import_previews` row per preview, bound to the owner's session by its token, with one `import_preview_items` row per prepared item and one `import_preview_media` row per media library file of a Bonumark export. `BMS_ImportPreviewWriter` in `_bonumark_stream/app/import-preview.php` writes the rows while an importer reads the file, a batch at a time within the server's `max_allowed_packet`, and checks each item against the columns that store it. The preview screen reads one page of rows.
- **Confirming** writes each item, with its tags, in its own transaction, locks the item's row while it does, and records the item's result and the preview's `next_position` in the same transaction, so a step stopped at any point resumes at the next item and imports nothing twice. A named lock (`GET_LOCK`) lets one step of a preview run at a time. An item the database refuses is rolled back, marked failed with the reason, and the import goes on. See `bms_import_commit_step()` in `_bonumark_stream/app/importers.php`. The media files an item copies, and each media library file a restore writes, are held in `_bonumark_stream/import-staging/media-hold/<token>/` while they are written and moved into `media/` once their records are saved (`bms_media_hold()` in `_bonumark_stream/app/media-uploads.php`), so a stopped step leaves no file in `media/` without a record.
- **Exports** are jobs in `_bonumark_stream/tmp/exports/export-<token>/`, owned by the session that started them (`_bonumark_stream/app/export-builder.php`). `BMS_ZipWriter` appends entries to the ZIP and records the committed size of the archive and its central directory in the job's state after every step; a step that stops part way leaves at most a partial entry, which the next step cuts off and writes again. The static site is rendered a batch of posts at a time through the stored Stream order, and the archive gets ZIP64 records when its size or number of entries needs them. The contents are those of the single-request export this replaced.
- **Abandoned work** is removed by `bms_sweep_stale_temporary_files()` (`_bonumark_stream/app/temporary-files.php`): previews and export jobs untouched for a day, with the files they staged. A hold folder a stopped step left is moved into `media/` at once when a record has its file's path and SHA-256, and removed after a day otherwise; nothing in `media/` is removed or replaced. Signing out removes the owner's preview and export job at once.

`scripts/import-steps-runtime-test.php`, `scripts/export-steps-runtime-test.php`, and `scripts/export-import-sites-runtime-test.php` check these at `memory_limit=128M` and `max_execution_time=30`, with steps stopped part way, and between sites in different timezones and folders. `scripts/import-media-hold-runtime-test.php` stops an import with SIGKILL after it has copied a media file and before the file's record is saved.

## How long a sign-in lasts

Every request that resumes a session records its time in the session (`bms_active_at`), and `bms_end_idle_sign_in()` in `_bonumark_stream/app/auth.php`, which `bms_resume_session()` runs, ends a sign-in that has gone longer than `bms_sign_in_idle_seconds()` without one: PHP's `session.gc_maxlifetime`, read on each request. Without a remembered device the session ends as `bms_logout()` ends it, though no device is forgotten. With one, the request goes on under a new session id, where `bms_restore_remembered_login()` signs the browser back in, and the old session keeps only the time it was handed over (`bms_handed_to_device_at`): a request sent on it in the same moment, within a minute, is not signed in and does not use the device cookie it carried, so two requests that arrive together do not forget the browser's device. Text being written is kept across the end of a sign-in. The full editor (`assets/editor.js`) asks `admin/autosave.php` (action `check`) whether the browser is still signed in before a save leaves the page, and, signed in again, reads the new sign-in's form token from the editor page as it opens now (`adminPageToken()` in `assets/shared.js`); the composer (`assets/stream-owner.js`) reads it from `admin/stream-composer.php`, Quick edit (`assets/stream-owner.js`) from the post's Admin page, `admin/quick-edit.php`, and a comment form (`assets/stream.js`) from the comments panel. Edit Profile (`assets/profile-editor.js`) asks before it leaves the page, by reading itself as it opens now: signed in again to the same account it saves with the new token, and otherwise the form stays, a chosen picture included. Where its form is sent all the same, as without JavaScript, `bms_profile_form_after_sign_in_ended()` answers it: signed in again as the account whose page it was, which the form names with a signature, the page shows what was typed; signed out, the session keeps it as `bms_profile_kept`, and Edit Profile shows it once that account signs in, until it is saved. While the browser is signed out, the composer and Quick edit keep the text in the browser under `bonumark-autosave:` keys, and put it back the next time they open signed in. Their keys carry the install's base path (`bonumark-autosave:/blog/:composer`, `bonumark-autosave:/blog/:quick-edit:<id>`), as the editors' carry the path of their Admin page (`bonumark-autosave:/blog/admin/edit.php:post:<id>`, and `bonumark-autosave:/blog/admin/page-edit.php:file:<name>` for a Page), so two installs at one address keep their own. Signing out deletes the copies of the install signed out of, and those whose key carries no path, from earlier versions (`assets/sign-out.js`). Before a sign-out deletes it, a copy with no path is taken over by the first install at the address whose composer, or Quick edit of that post, opens with no copy of its own: it puts the text back and keeps it under its own key (`adoptEarlierCopy()`). Where the web server runs the install from another folder than its base path names, as it does when the base path was changed by hand or a page is opened through a second folder name for the install, such as a symbolic link to its folder, the editor's keys carry the server's path. The pages that load `assets/sign-out.js` say so (`data-every-copy`, `bms_request_at_base_path()`) and note it in the browser (`bonumark-sign-out-every-copy:<base path>`), so the next sign-out from that install deletes every copy, as earlier versions did, even on a page at the base path. Left open in another tab, such a page notes it again after a sign-out (a `storage` event), so each sign-out while it stays open does the same. Sign-out compares paths in either letter case, as a server whose files ignore it runs an Admin page from an address written in another. `scripts/browser-copies-installs-runtime-test.php` checks two installs at one address in Chrome. `scripts/sign-in-lifetime-runtime-test.php` checks the server's side, and `scripts/sign-in-lifetime-text-runtime-test.php` the editor, the composer, a comment form, Edit Profile and Quick edit in Chrome.

## Rate limits and salted hashes

Every rate limit keeps its hits in one table, `throttle_hits` (migration 0039), through `_bonumark_stream/app/throttle.php`: sign-in, registration and the accounts it creates, verification email resends and the verification emails the site sends, password reset requests, email address changes, comments, likes, the pictures a member stores on their Profile, Profile exports, search, sitemaps made, mobile sharing, analytics page views, the Remote API, and ActivityPub actor lookups and inbound activities. A hit names its limit and holds up to three keys, each in a fixed place, such as the network, the username, and the email address for registration; whether it was settled as a success; when it was made; and when no limit reads it any more. Limits count over sliding windows. `bms_throttle_take()` records the request's hit in a statement of its own, which commits at once, and only then counts the hits in the window, its own included; a refused hit is removed again unless the limit counts refused requests, which password reset requests count against the network only, not the account they name, and registration against the network only, not the username or email address it names, and the refused request learns the whole seconds until enough hits have left the window for a request to be taken, which likes, search, and the Remote API send as `Retry-After`. No hit is counted inside a database transaction, and no limit starts a session. Recording a hit removes up to 100 expired ones, so the table holds about a day of hits at most, and the temporary file sweep removes the files earlier versions kept limits in under `_bonumark_stream/tmp/`. Two counters stay where they are: the installer's setup key limit, which works before the database exists, keeps its file in `_bonumark_stream/tmp/`, and Scheduled Tasks skips a run that comes within 30 seconds of the last one, which limits no client.

Limits count a client by `bms_client_address()`, which reads `X-Forwarded-For` only from a proxy listed in `trusted_proxies`, and those that count by network use `bms_client_network_key()`, which counts an IPv6 /64 as one address. Before migration 0039 has created the table, the store throws `BmsThrottleUnavailableException`, and each limit decides what happens: sign-in, likes, verification email resends, Profile exports, and search go on without counting, so the owner can sign in and finish the upgrade, and the others refuse. `scripts/throttle-runtime-test.php` checks each limit's answers, requests made at once, pruning, sessions, and a site before 0039 has run. Password reset requests, verification email resends, and email address changes count per account and per network, each in its own place of one bucket, so a request is limited by its network and by the account it finds, however it names the account. Likes, mobile shares, and registration's failed attempts count by network too: an IPv6 /64 is one network for each, and `scripts/network-limits-runtime-test.php` checks them. Registration counts the accounts it creates per network, taking a place just before it creates one and giving it back when it does not, and every verification email the site sends takes a place under one cap for the whole site. `scripts/account-mail-limits-runtime-test.php` checks them.

Every salted hash, of a client address or network, a browser's User-Agent, a like key, an API token, a password reset request's address, a remembered device's browser, or a rate limit key, is made by `bms_salted_hash()` in `_bonumark_stream/app/functions-security.php`, from the `security_salt` in `config.php` that `bms_security_salt()` reads. Each purpose keeps the construction it has always had, so a hash stored by an earlier version still matches; `scripts/salted-hash-test.php` checks each against the hashes earlier versions made. Bonumark never changes the salt. System Check's **Security salt** row warns when it is empty, shorter than the 64 characters the installer writes, or the `config.sample.php` placeholder.

## Shared request, ZIP, and secret code

Outbound requests, ZIP checks, and secret handling each have one helper, which every caller uses with its own limits.

- **Outbound requests.** `bms_outbound_request()` in `_bonumark_stream/app/outbound-request.php` sends every request to an address that a post, an import, or a remote server names: link previews, the remote images an import copies, and ActivityPub requests. It takes only the schemes and ports its caller allows, resolves the host with `bms_network_resolve_public_host()` in `network-guard.php`, connects only to the public address it resolved, however the URL writes the host's name, checks every redirect the same way, and stops at its caller's time, size, and redirect limits. Link previews follow no redirect and keep the first 256 KiB of a page; an imported image follows up to 3 redirects and is refused above 8 MiB; an ActivityPub `GET` follows up to 2 and a `POST` none. System Check's request to the site's own address and Mail's connection to the SMTP server set in Admin use their own code. `scripts/outbound-request-test.php` drives every check through each caller.
- **ZIP entries.** `_bonumark_stream/app/zip-entries.php` checks the entries of every ZIP that Bonumark reads: upgrade packages, theme packages, and Bonumark exports and Bluesky and Twitter/X archives. `bms_zip_entry_name()` accepts a relative name that stays inside the archive, `bms_zip_safe_extract()` extracts a package within its caller's limits on the number of entries, the size of each and of all, and the length and depth of names, without symbolic links, and `bms_zip_read_entry()` and `bms_zip_copy_entry()` read one entry within a size limit. The file needs no other Bonumark file, because an upgrade loads it beside the code of the version it replaces. `scripts/zip-entries-runtime-test.php` drives every check through each caller.
- **Secrets.** `_bonumark_stream/app/secrets.php` makes the keys that `security_salt` gives the SMTP password, the ActivityPub signing key, and the form tokens of the sign-in, registration, and password recovery forms, and seals and opens the stored secrets. Each keeps the key and stored format it has always had, so a secret stored by an earlier version opens unchanged and a form token issued before an upgrade is accepted for its two hours. `scripts/secrets-test.php` checks each against the values earlier versions made.

## Mobile shares

`admin/share-target.php` receives a Web Share Target POST and sends what was shared to the Stream composer; it never publishes. It takes a POST from the site itself, one without an `Origin` that the browser doesn't mark as another site's, and one with `Origin: null` only when the browser says that no website started it (`Sec-Fetch-Site: none`). A signed-in owner's share waits in their session, after any that wait already (`bms_share_target_store_pending()`): at most `bms_share_target_pending_limit()`, 20, and the same words once, waiting from the last time they were shared. The composer takes the oldest (`bms_share_target_take_pending_payload()`) and the next composer the one after it, and it says how many more wait. Where what it took is shown to no one, `bms_put_back_notices()` gives the share back before the others, with its time, and the notices with it: a page that fails, a page no one sees (`bms_page_is_shown_to_no_one()`: a `HEAD`, or a request a script of the site's sends with `X-Requested-With`, as Load More and `adminPageToken()` do) of a public page (`bms_finish_public_route()`) or an Admin screen (`bms_admin_header()`), and `admin/stream-composer.php` asked with `renew=1` or by `HEAD`, as the composer asks `renew=1` when it renews its form token and reads only that and the request key (`renewComposer()` in `assets/stream-owner.js`). A composer a page loads into place asks without it, and takes and shows them. While the composer holds a text that was not posted (`bms_composer_recovery()`), it leaves the shares waiting and says so, and a reply's composer never takes one. A share that the composer has said comes next waits for it however long that takes (`bms_share_target_promise_pending()`); the others wait their 15 minutes. The share target starts no session for a sender who is signed out, so their share waits in `pending_shares` (migration 0040) under a one-time token: `bms_share_target_hold()` in `_bonumark_stream/app/pwa.php` stores the cleaned share with the SHA-256 hash of its token, the sign-in page returns to `share-target.php?pending=<token>`, and after sign-in `bms_share_target_take_held()` deletes the row as it reads it, so a share is taken once. A share opens only in a session that signed in after it was sent: `bms_bind_login_session()` in `_bonumark_stream/app/auth.php` records when the session signed in, and a remembered device signs back in with the time it was remembered. A share sent after the session signed in is deleted unopened, and the Stream says to share it again. A share that opens fills the composer under a notice that says it came from a share sent while signed out. A share held for sign-in, or one the composer hasn't promised, waits `bms_share_target_wait_seconds()`, 15 minutes, and each share that waits or is taken deletes up to 100 that waited longer. At most `bms_share_target_wait_limit()`, 200, shares wait at once, not counting shares that have expired; a share sent while signed out when that many wait is not kept, and answers with HTTP 503 and the page that says to sign in first. A refused share answers a signed-out sender with a page that gives the reason, from `bms_share_target_refuse()`, and a signed-in sender with a notice on the Stream. A signed-in return to a held share while 20 wait leaves it held. The texts of refused Posts are kept in the session by request key, at most ten (`bms_composer_preserve_request()`), and the composer shows the oldest that has words, one whose save was never confirmed after those that can be sent again, and one such gives way to a text refused after it; a completed request key answers "already saved" only for what it saved (`bms_composer_begin_request()`). `scripts/share-target-pending-runtime-test.php` checks these.

## Core boundary

Core owns:

- Routing and request handling
- Database access and migrations
- Authentication and permissions
- Forms and CSRF protection
- Publishing, drafts, scheduling, revisions, and trash
- Media processing and validation
- Comments and likes
- Profiles and Profile metadata
- Local Places
- Feeds, sitemap, search, and SEO
- Remote Posting API and Scheduled Tasks
- Public component markup and accessibility semantics
- Theme validation and rendering execution
- Install, upgrade, backup, and recovery behavior

Core's shared code is in `_bonumark_stream/app/`. Six of its files are split by topic: `functions.php`, `database.php`, `media.php`, `profiles.php`, `auth.php` and `importers.php` each load their own `functions-*.php`, `database-*.php`, `media-*.php`, `profiles-*.php`, `auth-*.php` or `importers-*.php` files before anything else, so every function of the group is defined before any of its code runs. Other files require only a group's main file, and each part requires its main file, so loading any file of a group loads all of it.

## Theme boundary

Theme packages are presentation-only.

A theme may provide metadata, settings, screenshots, CSS, images, fonts, documentation, and validated private declarative layout JSON.

A theme may not provide PHP, JavaScript, HTML templates, SQL, routes, database writes, permission logic, callbacks, expressions, server configuration, or application behavior.

## Theme Architecture 2.0

Layout Schema 1 supports declarative composition for four public surfaces:

- `profile`
- `stream-card`
- `site-header`
- `home`

Layout files contain only validated `group` and registered `component` nodes. Core renders every component and owns the outer semantic/application boundaries.

A theme may adopt any supported subset. Undeclared surfaces continue through the fixed legacy composition, so CSS-only themes remain compatible.

Midnight Ledger is the single bundled/default reference theme and uses all four current declarative surfaces. Materially different proof compositions remain under `scripts/fixtures/declarative-themes/` for regression testing only.

See [DECLARATIVE-LAYOUTS.md](DECLARATIVE-LAYOUTS.md) for the public Layout Schema contract.

## Public template SEO boundary

Document SEO processing applies only to complete public documents such as Home, archives, single Stream Posts, Pages, Profiles, accounts, and search.

Reusable fragments such as link previews, cards, media, comments, pagination, and composer output must preserve the domain data supplied by their owning renderer. In particular, a remote link-preview title must not be converted into a local Bonumark document title or receive the local site-name suffix.

## Media boundary

Upload validation, privacy handling, gallery ordering, responsive derivative generation, media dimensions, loading behavior, viewer behavior, and accessibility labels are core responsibilities.

Themes style stable media contracts but do not implement media behavior.

Profile covers and Profile photos use dedicated responsive candidate sets because their rendered slots differ from normal Stream media. Original uploads remain the source of truth.

## ActivityPub boundary

The complete operator and lifecycle contract is documented in [ACTIVITYPUB.md](ACTIVITYPUB.md).

ActivityPub is an optional core protocol capability. The Bonumark database remains the source of truth, human-facing Profile and Stream Post URLs remain canonical presentation URLs, and themes do not own federation routes or behavior.

The signed inbox accepts two explicitly separated authentication formats:

- The widely deployed draft-cavage RSA-SHA256 format, including the `hs2019` algorithm identifier when the discovered actor key is an acceptable RSA key.
- RFC 9421 HTTP Message Signatures using `Signature-Input`, `Signature`, and a covered SHA-256 `Content-Digest`. The Stage 3 verification profile requires a creation time, an actor-owned 2048-bit or larger RSA key, coverage of the method and body digest, and coverage of the full target URI or an equivalent authority/path/query set. It supports `rsa-v1_5-sha256`, whether selected from the RSA key or declared consistently by the signature.

Both formats use the same actor/key ownership checks, five-minute replay window, durable replay fingerprint, activity deduplication per actor and id, and transaction boundary. RFC 9421 verification is an inbound Stage 3 responsibility. Format discovery and adaptive RFC 9421 outbound signing belong to Stage 4 delivery work; Stage 3 follower responses continue to use the legacy RSA format for current fediverse interoperability.

Publication observations and delivery work are separate states. Stage 1 and Stage 2 publication events are completed `observed` records. Stage 3 workers select only `follower_response` deliveries with a null publication event ID and cannot reactivate those observations.

Stage 4 records a durable activity only for a newly committed local transition while ActivityPub is enabled. It never scans historical posts into delivery work. An import's transitions are recorded only when the owner chose to send that import to followers; a Stream Post an import writes already published, without that choice, is stored with `federation_withheld` and never receives a publication generation, while imported drafts and scheduled posts federate when they are published (see [ACTIVITYPUB.md](ACTIVITYPUB.md#imported-content)). A Stream Post that is public while ActivityPub is not recording, or that is unpublished or deleted without ever having a publication generation and isn't published again by the time that is recorded, is stored with `federation_withheld` as well. It records nothing, and neither does an edit of a post without a generation; only the owner's explicit Send to Followers as New Post gives it one (see [ACTIVITYPUB.md](ACTIVITYPUB.md#posts-followers-never-received)). The publication worker selects only `publication` deliveries with a non-null event ID, runs only from a durable manual or cron runner, and cannot claim follower responses or historical `observed` events. Local publication commits before remote delivery is attempted, and delivery retries always reuse the same activity ID. A `Create` or an `Update` is sent only while its generation of the post is live, and as its own address serves it at that moment, at a later try too (`bms_activitypub_activity_to_send()`); what is stored for it does not change.

Bonumark post identity and federated publication identity are deliberately separate. Each publication generation has one immutable ActivityPub object URI derived from the database post ID and generation. The human-facing slug may change without changing either identity. Publication lifecycle behavior is centralized:

- The first publication emits `Create`.
- An identical published save emits nothing.
- A material published edit or slug change emits `Update`.
- Unpublish or trash emits `Delete` and retains a durable tombstone snapshot.
- Unpublish or trash, and publish again before the first is recorded, emits `Update` when the post differs from what followers were sent, and nothing otherwise.
- Restore to draft emits nothing.
- Republish or direct restore to published emits `Create` for a new publication generation and a new generation-specific object ID.
- Permanent deletion after an earlier `Delete` emits nothing further and retains the local object/tombstone row after the post row is removed.
- A scheduled post emits nothing before its due publication and emits `Create` when it becomes published.

Every deleted generation retains a permanent local tombstone. A later publication does not reuse or resurrect that identity, and federation interactions do not migrate between generations.

Outbound publication delivery supports both the deployed legacy RSA HTTP Signature format and RFC 9421 using RSA PKCS#1 v1.5 with SHA-256. A remote actor must explicitly advertise RFC 9421 capability before it is selected. A shared inbox uses RFC 9421 only when every grouped recipient advertises it. Authentication-related rejection of an RFC 9421 attempt receives one bounded legacy fallback for the same activity; subsequent retries retain the compatible format. Every remote destination is revalidated through the SSRF-safe pinned-address transport immediately before connection, and POST redirects are disabled.

Stage 5 keeps inbound remote replies, Likes, and Announces in federation-owned tables linked to the existing remote actor cache and the exact local publication generation. Remote replies default to moderation and retain protocol identity, sanitized content, ownership, update, and tombstone state. Approved replies enter a core-owned comment presentation model without becoming local comments or Commenter accounts. Federated Likes and Announces remain separate from anonymous local likes. Their activity ledger permits Undo only for the exact authenticated actor and exact activity URI, while the aggregate state prevents changed activity IDs from creating duplicate visible interactions.

Stage 5 processing remains behind the Stage 3 authenticated inbox and its legacy and RFC 9421 signature verification, digest validation, replay protection, actor/key consistency, SSRF-safe discovery, bounded request size, and bounded JSON depth. Actor and domain blocks apply before visible interaction state is created. Type-specific authenticated-actor rate limits bound reply mutations and lightweight social interactions.

Stage 6 adds owner participation without creating a second publishing system or a public remote timeline. Owner Follow input may be a normal fediverse handle, a conventional `/@name` profile URL, or a canonical actor URI. Handles and profile URLs resolve through bounded, HTTPS-only, SSRF-validated WebFinger before the canonical actor document is validated through the existing federation transport. Following relationships and their immutable Follow/Undo activity history remain federation-owned records. Sanitized remote Notes are cached only for accepted Following relationships and are exposed only to the authenticated owner. Remote actors never become local users, and cached remote objects never become Bonumark archive entries.

An owner reply is a normal Bonumark Stream Post with one core-owned remote reply-target record. Publication serialization adds `inReplyTo`, while Create, Update, Delete, and republish continue through the existing generation-aware publication lifecycle. The remote target may remain stable across republication, but each local publication generation keeps its own immutable object identity and does not inherit federation interactions from a retired generation.

Owner Likes and Announces use separate durable aggregate and activity-ledger records. Repeated active actions are idempotent, each Undo references the exact prior activity, and a later action after Undo receives a new immutable activity URI. Owner actions use the existing signed, queued, SSRF-safe delivery transport and never alter anonymous local likes or inbound Stage 5 interaction state. A cached remote object tombstone is permanent locally, so a changed activity URI, stale Update, or forced refetch cannot resurrect deleted remote content.

Stage 6.5 presents that existing owner-participation state through a private `/following/` frontend surface. The route exists only while ActivityPub is enabled, requires the active Admin owner, sends private no-store and noindex response controls, is excluded from public analytics and static export, and never appears in logged-out or Commenter navigation. Core maps cached remote records into a bounded sanitized presentation model containing only display identity, safe content and media metadata, lifecycle state, conversation links, and owner action state. Themes style that model through the normal public shell but never receive raw ActivityStreams JSON, actor documents, delivery payloads, or protocol decision-making authority. Reply, Like, Unlike, Boost, and Unboost forms remain authenticated, CSRF-protected calls into the existing Stage 6 services. Admin remains the management, moderation, delivery, and diagnostics surface.

## Upgrade boundary

The upgrader treats configuration, the database, media/uploads, backups, data, and custom themes as protected owner data. Package-managed application files and the bundled theme can be replaced by a validated release package.

Supported upgrades begin at v0.5.0. A v0.4.x site upgrades with the manual deployment, which installs every file. Earlier v0.1.x, v0.2.x, and v0.3.x development builds require a fresh install.

An upgrade runs the new release's migrations with the runner of the version it replaces: the upgrading process has loaded that version's code, and the new release's code cannot be loaded beside it. So each migration is either an SQL migration, a list of statements that the runner of every supported version can run, or a PHP step in `_bonumark_stream/migrations/php/`, which runs only in a process that runs the new release: the first Admin page the owner opens, the deployment check at the end of an owner-run upgrade, or `scripts/run-migrations.php`. The site works before a step has run. See `_bonumark_stream/migrations/README.md`.

Each `.htaccess` file of a release has a byte-identical copy in `_bonumark_stream/app/server-rules/`, listed in `server-rules.php`. When the owner opens an Admin page, any of them that is missing from the site is installed from its copy, as finishing an upgrade does, and System Check reports one that could not be installed. The upgraders of v0.6.0 and later have PHP's opcode cache read the files they replace again; migration 0038 does the same when an earlier version's runner loads it, so the first request after an upgrade from Admin → Upgrade runs the new release's code only. A command-line or manual upgrade replaces the files outside the web server's PHP, which needs a reload where it does not check file times; see [Upgrading](UPGRADING.md#after-a-command-line-or-manual-upgrade).
