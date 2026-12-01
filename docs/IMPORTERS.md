# Importers

Bonumark Stream includes importer tools for bringing owned content into the database-first publishing system.

Supported importer families:

- Bonumark export import
- Markdown import
- JSON import
- Bluesky archive import
- Twitter/X archive import
- WordPress WXR import

Importers create database-first content records. Markdown import remains an ownership and portability path, not runtime fallback storage. Historical importer development notes belong in `docs/HISTORY.md`.

## Imports and ActivityPub followers

An import sends nothing to ActivityPub followers when it runs. When ActivityPub is enabled, Import and Markdown Folders offer **Send imported posts to your fediverse followers**, off by default, for the Stream Posts the import publishes. Without it, those posts never federate, even when they are later edited, unpublished, or deleted; the editor can still send one later with **Send to Followers as New Post**. With it, each of them reaches followers as a new post. Imported drafts and scheduled posts federate when they are published, like any other post. See [ActivityPub](ACTIVITYPUB.md#imported-content).

## Photo gallery preservation

Markdown, JSON, and Bonumark export imports preserve an ordered `media_gallery` list of up to four images. The first gallery item is also restored as `featured_media`. Media import policy is applied to each gallery item, and existing single-featured-image imports remain unchanged.

## Bonumark export and import are content-only

**Admin → System → Export** and **Import** move content between Bonumark Stream sites. They are not a backup. For full recovery, keep server backups of the database and the site files, including `_bonumark_stream/config.php` and `media/`, and restore those.

When Import detects a Bonumark export, it preselects **Use detected status** and **Preserve imported dates when available**. Other formats keep **Import as drafts** preselected. You can change either option before confirming the import.

A **Full** export, imported into another site with **Use detected status** and **Preserve imported dates when available**, restores:

- Stream Posts and Pages, published, draft, and scheduled, with their slugs, titles, descriptions, tags, and bodies.
- Dates and publication times. Each published post keeps the instant it shows publicly, including a post published from a schedule.
- The SEO title and robots setting, link previews, Local Places locations, photo galleries, and pin state with its pin time.
- Every media library file in the export, including files no post uses and trashed items, at its original path with its original file name, description, caption, and responsive image sizes.

A **Full** export stores each media file once, in `media/`; its static copy in `static/` uses that folder, so copy `media/` to `static/media/` before publishing the static copy on its own. Full exports made by earlier versions also carried a second copy in `static/media/`. Import still reads them and restores each file once, from `media/`.

A **Markdown** export carries the same posts and Pages and the media library details, but not the media files. Use a Full export to move media.

Import does not restore comments, commenter accounts, settings, analytics, Profiles, the Local Places directory, or ActivityPub state. Database and Full exports include a private SQL copy of database records for reference; Import never runs it, and it never includes the SMTP password.

Details that matter when restoring:

- **Scheduled posts.** A scheduled post whose time is still ahead stays scheduled. One whose time is missing or has already passed imports as a draft, and the import result names it.
- **Publication times.** Sites upgraded from before v0.5.23 read older stored times as site-local clock values, and a fresh install records its install time as the start of UTC storage. Import moves that start back to the earliest imported time when no stored time would change meaning, so every imported time reads correctly. When it cannot, it stores the local clock value that reads back as the same instant, and names any time it could not store exactly.
- **Media.** A file whose original path holds a different file on this site gets a new name, and the posts that use it follow. An image the export does not mark as privacy-cleaned is cleaned again under this site's media privacy mode. Profile and account media is not restored. Files larger than this site's upload limit are skipped with a warning.
- **Local Places.** Posts keep their location text and place reference; the place directory itself, with its private coordinates, is not exported. Bonumark keeps a new place from ever taking an imported place's id.
- **Size.** A Bonumark export can be any size: its media is read from the export one file at a time, never the whole archive at once. Other formats can be up to 128 MB. A browser upload must also fit this server's upload limit, which Import shows: the smaller of PHP's `upload_max_filesize` and `post_max_size`. The web server can set a lower limit that PHP cannot see, such as Nginx's `client_max_body_size`. Use the [import folder](#import-folder) for anything larger. Each media file must fit this site's media upload limit, as before; a larger one is skipped with a warning.
- **Large media libraries.** Confirming the import restores the media library first, about ten seconds at a time, so each request stays well inside ordinary PHP time limits. Until it finishes, Import shows how many files are done; select **Continue Import** to go on. Stopping and continuing later is safe: a file already restored is kept, not copied again. The media choice made when the restore started is kept until it finishes.
- **Repeating an import** with **Skip duplicate slugs** adds no duplicate posts or media.
- **Older exports.** An export made before this change has no publication times, pin state, or media library details. Its published posts take their time from the saved creation time, and its media files are restored under their file names.

## Dates from other formats

With **Preserve imported dates when available**, Generic JSON, WordPress, Twitter/X, Bluesky, and Markdown imports keep each item's own publication time and store it in UTC:

- **Generic JSON** reads the first of `date`, `date_published`, `published_at`, `created_at`, `post_date`, and `timestamp`. A Unix timestamp is read as one.
- **WordPress** reads `post_date_gmt`, the moment in UTC, not `post_date`, which is the WordPress site's clock. A draft that was never published has no publication time.
- **Twitter/X** and **Bluesky** read each post's creation time.
- **Markdown** reads a Bonumark `published_at` when the file has one, otherwise its `stream_created_at`, otherwise its `date`.

A time that names its offset, as most of these formats do, is the same moment on every site. A time that names none, such as a Markdown `date`, is read on this site's clock. The post is dated on this site's clock. Without **Preserve imported dates when available**, an imported post is published at the time of the import.

## Import folder

For a file larger than a browser upload, such as a Full export of a large media library:

1. With FTP or SFTP, create the folder `_bonumark_stream/imports/` in the site, if it is not there yet. Creating it with your FTP or SFTP account lets that account write to it; Bonumark Stream only needs to read it.
2. Put the export in that folder.
3. Open **Admin → System → Import**, choose the file under **From the import folder**, and select **Create Preview**. Then confirm the import as usual.

Import reads only files directly inside that folder, with a supported file type. It never lists or reads a subfolder, a symbolic link, a hidden file, or a path outside the folder, and it never changes or removes the files. If a file changes after its preview was created, Import stops and asks for a new preview. The folder is private like the rest of `_bonumark_stream/`, and upgrades leave it alone. Remove the file when the import is finished: a Full export includes a private copy of the database.

