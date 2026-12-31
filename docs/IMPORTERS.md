# Importers

Bonumark Stream includes importer tools for bringing owned content into the database-first publishing platform.

Supported importer families:

- Bonumark export import
- Markdown import
- JSON import
- Bluesky archive import
- Twitter/X archive import
- WordPress WXR import

Importers create database-first content records. Markdown import remains an ownership and portability path, not runtime fallback storage. Historical importer development notes are kept in the repository, in [`docs/development/history/HISTORY.md`](https://github.com/jimlunsford/bonumarkstream/blob/main/docs/development/history/HISTORY.md).

## Preview, then import in steps

Import first creates a private preview of every item in the file and writes nothing until you confirm it.

- **The preview is kept in the database**, one row per item, written a batch at a time, so the preview itself is never held in memory. The preview lists 50 items a page; **Previous** and **Next** page through the rest.
- **WordPress, JSON, and Twitter/X files are read a piece at a time**, so the memory a preview takes does not grow with the file. Each file is read twice: once to check all of it and count its items, then again to prepare them. With `memory_limit` at 128M, the preview of a 100 MB file took 12.9 MB of PHP memory for WordPress, 13.5 MB for JSON, and 1.7 MB for Twitter/X, the same as a 25 MB file. A JSON file, or a Twitter/X archive's tweet data, that is not valid JSON is refused before anything is prepared. A WordPress export that is not well-formed XML, or any WordPress export on a server without PHP's XMLReader or DOM extension, is read as text, item by item, as earlier versions read every export. Markdown and Bluesky files are read in one piece.
- **Items that cannot be stored are named before anything is written**, each with the reason: a title longer than 255 characters, a slug or tag longer than 190, a description larger than 64 KB, a date that is not a calendar date, or an item larger than the database server accepts in one statement (its `max_allowed_packet`). **Show every item that cannot be imported** lists them all. The import skips them and imports the rest.
- **Every item is prepared and imported.** There is no limit on the number of items; JSON, WordPress, and Twitter/X files no longer stop at 5,000.
- **Each item is written whole or not at all**, with its tags, in its own database transaction. An item the database refuses while it is written leaves nothing behind, and the import goes on with the next one. 
- **The result says what happened.** It counts, over every step and batch, the items imported and skipped, those that got another address, those that hold nothing to show, and the photos and other media that weren't copied, a WordPress post's featured image that the file doesn't hold included. A skipped item is counted as skipped only. When any item was not imported, or not as the file has it, the preview stays with a list of each, and the reason beside each item, until you select **Clear Preview**. An import that is over lets go of the archive it kept, an X archive or a Bonumark export, whatever became of its items: with its last step, or, when that step was stopped right behind the last item, when Import is next opened. To import what failed or was passed over, create the preview again; with **Skip duplicate slugs**, the items already imported are not repeated. An import that isn't over keeps its archive, and **Continue Import** goes on with it.
- **What isn't public in the file stays private.** An item its file marks as a draft, private, scheduled or not published imports as a draft with every choice of **Import status**, from every format, and the preview and the result count them: a `status` other than published, `draft: true`, `private: true`, `published: false`, a `visibility` other than public, or its folder in a Bonumark export. Only a scheduled Stream Post whose file names its time stays scheduled, with **Use detected status**. An item that names no status follows your choice. One whose date is still to come is a draft too, with **Publish immediately**, and also with **Use detected status** where its file marks it as published, and the result names it. Only a post that a Bonumark export holds as published keeps that status, with **Use detected status**.
- **An import makes no text up.** A post that is left without a text, a photo, a place and a link card, such as a post of one photo that can't be copied, is a draft without a text, and the result names it.
- **A large import runs in steps** of about ten seconds, each well inside ordinary PHP time limits. With JavaScript on, **Confirm Import** runs every step and shows how far it has come; **Pause** stops after the step that is running, and **Continue Import** goes on. Without JavaScript, select **Continue Import** after each step; with a **Batch size** above 0, select **Import Next Batch** after each batch. Progress is saved after every item, so a step stopped by the host's time limit, a crash, or a closed browser loses nothing: the next step starts at the first item not yet done. The media files an item copies wait in a private folder, `_bonumark_stream/import-staging/media-hold/`, until the item is saved, and then move into `media/`, so a stopped step leaves no file in `media/` without a record. What a stopped step held is moved into place when its record was saved, and removed a day later when it was not. No item is imported twice, whichever duplicate option you choose, **Rename duplicate slugs** included, and only one step of an import runs at a time. The rest of Admin doesn't wait for it.
- **One preview at a time.** A new preview, **Clear Preview**, and signing out remove the current one with the files it staged. A preview unused for an hour expires, and one nobody has touched for a day is removed, with its staged files, when Import or Upgrade opens or Scheduled Tasks run. The source file in the [import folder](#import-folder) is never removed.
- **Previews from an earlier version.** A preview created before an upgrade to a version that changes the preview format cannot be confirmed. Import discards it with the files it staged and asks you to create the preview again.

## Imports and ActivityPub followers

An import sends nothing to ActivityPub followers when it runs. When ActivityPub is enabled, Import and Markdown Folders offer **Send imported posts to your fediverse followers**, off by default, for the Stream Posts the import publishes. Without it, those posts never federate, even when they are later edited, unpublished, or deleted; the editor can still send one later with **Send to Followers as New Post**. With it, each of them reaches followers as a new post. Imported drafts and scheduled posts federate when they are published, like any other post. See [ActivityPub](ACTIVITYPUB.md#imported-content).

## Images inside links

An image inside a link, as in `[![A harbor](https://example.com/harbor.jpg)](https://example.com/)`, is an image, and the link around it a link, as the public page reads them, each within its paragraph. Every import handles the image as it handles any image, and the link keeps its address and title:

- **Import media into Media** copies the image into Media and points it at the copy. The images of a post are fetched and read before the post is written, over as many steps as they take, and are kept in `_bonumark_stream/import-staging/` until then. The post is written once, with all of them. An image that several posts of the import use is fetched and stored once, and they all show that one. An image whose server doesn't answer within 20 seconds stays at its own address, and the result says so. A server that kept the import waiting three times in a row without an answer isn't asked again in that import. One that refuses at once, as while it starts again, is.
- **Remove remote media references** removes the image. A link it leaves without a label takes the image's alt text as its label, or its own address when the image has none: `[A harbor](https://example.com/)`.
- **Leave remote media URLs** keeps both as written.
- **In code**, each choice leaves an image as it is, in a code block and in a code span alike: it is text there, so it is neither counted nor copied.
- **A Bonumark export** counts the image and the file the link points at as used by the post, keeps the image's alt text for the file, and points both at the files the restore put back, under a new name when it gave one. Where a file is left out, the image or link that used it is removed; a link that goes keeps the images in its label. A photo whose file can't be restored, such as one that is broken, is left out as well, unless this site has a file at its address, and the result names the file and the posts: a post that was only that photo is a draft. A link to such a file stays, and so does a photo the export lists without its file, as a Markdown export does.

Every import reads an image's or a link's address as the public page does: whole when it holds parentheses in pairs, as in `![Chart](https://example.com/chart_(2024).png)`, without its brackets when it is in angle brackets on one line, as in `![A harbor](<https://example.com/a harbor.jpg>)`, and with its spaces when it is an image's, as in `![A harbor](https://example.com/a harbor.jpg)`. Such an image is copied from the address the public page shows, with each space written as `%20`, and the import preview counts it with the other remote images.

Posts imported before the upgrade keep what they were stored with.

## Photo gallery preservation

Markdown, JSON, and Bonumark export imports preserve an ordered `media_gallery` list of up to four images. The first gallery item is also restored as `featured_media`. Media import policy is applied to each gallery item, and existing single-featured-image imports remain unchanged.

## Bonumark export and import are content-only

**Admin → System → Export** and **Import** move content between Bonumark Stream sites. They are not a backup. The **Database** and **Full** exports also hold a copy of the whole database, accounts with their email addresses and password hashes included, so keep them private. For full recovery, keep server backups of the database and the site files, including `_bonumark_stream/config.php` and `media/`, and restore those.

When Import detects a Bonumark export, it preselects **Use detected status** and **Preserve imported dates when available**. Other formats keep **Import as drafts** preselected. You can change either option before confirming the import.

A **Full** export, imported into another site with **Use detected status** and **Preserve imported dates when available**, restores:

- Stream Posts and Pages, published, draft, and scheduled, with their slugs, titles, descriptions, tags, and bodies.
- Dates and publication times. Each published post keeps the instant it shows publicly, including a post published from a schedule.
- The SEO title and robots setting, link previews, Local Places locations, photo galleries, and pin state with its pin time.
- Every media library file in the export, including files no post uses and trashed items, at its original path with its original file name, description, caption, and responsive image sizes.
- The revisions of Stream Posts and Pages, each with its title, status, text, and the time it was kept, listed with the post or Page the import wrote. Link Recovery and Editor Recovery read them as on the site exported.

A **Full** export stores each media file once, in `media/`; its static copy in `static/` uses that folder, so copy `media/` to `static/media/` before publishing the static copy on its own. The static copy is for a host that only serves files, at the top of its address. Load More opens the older pages there, `stream/page/2/` and so on. Likes, comments and Profiles need the site itself, so the copy has none and links to none. Full exports made by earlier versions also carried a second copy in `static/media/`. Import still reads them and restores each file once, from `media/`.

A **Markdown** export carries the same posts and Pages and the media library details, but not the media files or revisions. Use a Full export to move media and revisions. A draft's revisions also say that it was public before, so its address stays when its text is changed: see [Dates from other formats](#dates-from-other-formats) for a draft that comes without them.

Every export runs in steps of about ten seconds. A small site's export downloads at once. For a larger one, Export shows the part it is writing and how much of it is done, such as "Writing the static copy of each published Stream Post (part 9 of 15): 2,000 of 5,000 done"; with JavaScript on, the steps run one after another until the download starts, and **Pause** stops after the step that is running; without JavaScript, select **Continue Export** until the download starts. A step that stops part way, at PHP's time limit say, is continued from where the last step saved, and the export holds each file, row, and post once. **Cancel Export** stops the export. Posts are read one at a time, so memory doesn't grow with their text. A post that goes out, or moves to Drafts, while the export is built is in it once: as Markdown under the status it had when its turn came, and in the static site when it was out by then. A media file that can't be read is left out, and the export goes on: Export names it before the download, and so does `EXPORT.txt` in the ZIP. An export that fails, is canceled, or is replaced by a new one leaves no files behind, and so do signing out and a download that breaks off. One nobody continues for an hour is removed when Export opens, and anything an export leaves for a day is removed with the other [temporary files](UPGRADING.md#what-changes-in-v088).

Import does not restore comments, commenter accounts, settings, analytics, Profiles, the Local Places directory, or ActivityPub state. Database and Full exports include a private SQL copy of every table of the site, and of no other site in the same database: accounts with their email addresses and password hashes, comments, settings, analytics, API token hashes, revisions, and the rest. Import never runs it. Only the SMTP password is left out. Keep these exports private: store them where only you can read them, and never share them.

Details that matter when restoring:

- **Creation times.** Each post's creation time, which places drafts and posts without a publication time in the Stream, is exported with its UTC offset, such as `2026-01-05T23:45:00-07:00`, and imported as the same moment on this site's clock: a draft written at 23:45 in Phoenix is dated 12:15 the next day on a site in Kolkata. A post that was edited in the full editor once it was out, or that its schedule published, is exported with the time its page shows. Exports made by earlier versions name no offset; their creation times are kept as written, as before.
- **An export zipped again.** Unzipping an export and zipping it again, as macOS and Windows do from the file manager, puts everything inside one folder. Import finds the export inside that folder, ignoring the `__MACOSX` folder macOS adds, and imports it with its media.
- **Scheduled posts.** A scheduled post whose time is still ahead stays scheduled. One whose time is missing or has already passed imports as a draft, and the import result names it.
- **Publication times.** Sites upgraded from before v0.5.23 read older stored times as site-local clock values, and a fresh install records its install time as the start of UTC storage. Import moves that start back to the earliest imported time when no stored time would change meaning, so every imported time reads correctly. When it cannot, it stores the local clock value that reads back as the same instant, and names any time it could not store exactly.
- **Media.** A file whose original path holds a different file on this site gets a new name, and the posts that use it follow. An image the export does not mark as privacy-cleaned is cleaned again under this site's media privacy mode. With Strict privacy on, every image is cleaned again, whatever the export marks: one already at its path without a record is cleaned where it is, and one put back under this site's own record is cleaned unless it holds the bytes that record names. An image this site cannot clean is skipped with a warning. Profile and account media is not restored. Files larger than this site's upload limit are skipped with a warning.
- **A check-in's own Markdown file.** Uploaded by itself, or placed in the [Markdown Folders](#markdown-folders), it keeps its place, and shows of it what the file says: a file that hides the place's name keeps it off the public page. `location_display_mode` is `exact` for the place's name and city, `area` for its area, or `city` for the city alone. Any other word there counts as `city`, and none as `exact`.
- **Posts the Remote API created.** Such a post holds `remote_api: "1"` in its front matter. Every export writes it, and Import keeps it, from a Bonumark export, an uploaded Markdown file, or the [Markdown Folders](#markdown-folders). The post's images then find Media Library files only by their `/media/` address or the name the library keeps them under, on this site as on the one exported. See [the API guide](API.md).
- **Local Places.** Posts keep their location text and place reference; the place directory itself, with its private coordinates, is not exported. A post that shows only its city or area still carries the place's real name in a Markdown or Full export, since an import needs it, so treat these exports as private. Bonumark keeps a new place from ever taking an imported place's id, also that of a Markdown file uploaded by itself or placed in the [Markdown Folders](#markdown-folders). An id above 4,000,000,000 becomes a new one of this site's, and so does one that is another place here, but for a file in Markdown Folders, which keeps its own.
- **Size.** A Bonumark export can be any size: its media is read from the export one file at a time, never the whole archive at once. Other formats can be up to 128 MB. A browser upload must also fit this server's upload limit, which Import shows: the smaller of PHP's `upload_max_filesize` and `post_max_size`. The web server can set a lower limit that PHP cannot see, such as Nginx's `client_max_body_size`. Use the [import folder](#import-folder) for anything larger. Each media file must fit this site's media upload limit, as before; a larger one is skipped with a warning.
- **Revisions.** A Full export carries each revision as a document in `revisions/`, and any files an earlier version kept in `_bonumark_stream/content/revisions/` as they are; a revision whose text was in such a file carries that text, which Import then keeps in the database. Revisions are restored once every item is written, about ten seconds at a time, like the media library: Import shows how many are read, and Continue Import goes on. Each goes to the post or Page its item became, under the new slug when the import renamed it, with the importing owner as its author. The time a revision gives for its post says which clock it is on, in `stream_created_at_clock`: `utc`, or `site` for this site's own. A time on the site's clock is exported with that site's UTC offset, as a post's own time is, so on a site in another time zone it is the same moment. An export made by v0.8.12 or earlier doesn't say the offset, and such a time keeps its clock value. A revision without `stream_created_at_clock` is read as its post's times are. A revision of a post the export does not carry, such as one in Trash or one deleted, is restored without a post, under its own slug; importing the same export again does not add it twice. The revisions of an item that was skipped or not imported are left out. A revision that uses a media file the import restored under another name follows it, as the posts do. A Full export made by an earlier version carries no revisions and imports as before.
- **Large media libraries.** Confirming the import restores the media library first, about ten seconds at a time, so each request stays well inside ordinary PHP time limits. Until it finishes, Import shows how many files are done; with JavaScript on, it goes on by itself, and without it, select **Continue Import** to go on. Stopping and continuing later is safe: a file already restored is kept, not copied again. A file is held in the same private folder until its record is saved, so a file being restored when a step stops never reaches `media/` without its record. The media choice made when the restore started is kept until it finishes. The library's details, `markdown/media.json`, are read a piece at a time, so every file keeps its original file name, description, caption, and dates however large the library is.
- **The Stream archive's own addresses.** No Stream Post gets the slug `page` or `stream`, as `/stream/page/` and `/stream/stream/` show the archive. A post an import brings with one gets the next free one, such as `page-2`, and the import's result says so, as for a slug another post has.
- **Titles from v0.8.7 and earlier.** Those versions cut the title, search title and description they made of a text at a `<`: “I <3 this town” was called “I”. An export of such a site gets them made again as it is imported, for published posts and drafts, as the upgrade of that site would. What you typed yourself stays, and so does each address. A file in the [Markdown Folders](#markdown-folders), or uploaded by itself, names no version, so its title is taken as it is.
- **Repeating an import** with **Skip duplicate slugs** adds no duplicate posts or media. An item whose file names no address gets the one its title or text makes. It is known again by its time, title, text and photos. When you changed its title or its text since, its time and the other are enough, where most of the words count as the same text, since a later version can read them another way, unless the file names only a day or another item of it has the same title and time: then the changed post's item comes in again. A draft, which has no publication time, is known again by its title, the second its file says it was made, and most of its words, so also when a later version reads its text another way. Items of one file are never taken for each other. Another post that has the same title comes in under the next free number. The address of a Markdown file is what its title makes, and a post that has it makes the file a duplicate. With **Rename duplicate slugs**, a new post whose slug is taken gets the next free number: a draft at `about-2`, whose title makes `about`, becomes `about-3`. Its address then still follows its title or its text, as in a draft written here. So do the titles and descriptions that v0.8.7 or earlier made of a draft's text: the import stores them as a save makes them now. A post that got such a numbered slug is recognised by its text, its title or, with **Preserve imported dates**, its time.
- **Older exports.** An export made before publication times were exported, such as one of v0.8.3, has no publication times, pin state, or media library details. Its published posts take their time from the saved creation time, and its media files are restored under their file names. It holds no tags of posts that were imported into that site, and the preview says so. To bring those tags along, upgrade the old site first, then export it again.
- **A damaged export.** The preview names every post and Page of the export that can't be read, one whose bytes aren't those it was made with too, before you import. The rest can be imported. Download or copy the export again to bring them all.

## Dates from other formats

With **Preserve imported dates when available**, Generic JSON, WordPress, Twitter/X, Bluesky, and Markdown imports keep each item's own publication time and store it in UTC:

- **Generic JSON** reads the first of `date`, `date_published`, `published_at`, `created_at`, `post_date`, and `timestamp`. A Unix timestamp is read as one, in seconds or in milliseconds. A record whose date can't be read gets the time of the import, and the preview names it.
- **WordPress** reads `post_date_gmt`, the moment in UTC, not `post_date`, which is the WordPress site's clock, unless a published or private post has no `post_date_gmt`. A draft that was never published has no publication time. See [Private, scheduled, and draft WordPress posts](#private-scheduled-and-draft-wordpress-posts).
- **Twitter/X** and **Bluesky** read each post's creation time.
- **Markdown** reads a Bonumark `published_at` when the file has one, otherwise its `stream_created_at`, otherwise its `date`. A draft whose file says it is one keeps none of the last two: see below.
- **Markdown Folders** reads each file the same way. It has no **Preserve imported dates when available** option: it always keeps each file's time. See [Markdown Folders](#markdown-folders).

A time that names its offset, as most of these formats do, is the same moment on every site. A time that names none, such as a Markdown `date`, is read on this site's clock. The post is dated on this site's clock. Without **Preserve imported dates when available**, an imported post is published at the time of the import, but for one whose own date is still to come, which is a draft either way.

A draft keeps no time that is still to come, whatever the format, Markdown Folders included. Its time is left out, a date or a creation time its source gave it with that time becomes the time of the import, and the post is dated the day it is published here.

A draft that its source says was never public keeps no publication time either: a Markdown file with `status: draft` or `draft: true`, uploaded or in a Markdown Folder's `drafts/`, or a Generic JSON item with `status` `draft`, when it names no publication time (`published_at`, or `date_published` in JSON). Its creation time and its date stay as they are. A file that only has a date, or says it is published, keeps its date as the publication time, also when it is imported as a draft. WordPress and Full imports are not changed.

A draft or a scheduled post that comes with neither its publication time nor a revision from when it was public counts as never public on this site. An address the site would make from its text then follows that text when it is changed, as any such draft's does. To keep the address it had elsewhere, type it in Slug once the text is changed.

## Private, scheduled, and draft WordPress posts

WordPress shows everyone only a published post. A private, scheduled, pending, or draft post, and one with a password, imports as a draft, whatever status you choose, and stays private until you publish it. The preview counts them and says so. With **Preserve imported dates when available**:

- **A private post** keeps its WordPress date and its address, so it isn't dated the day you publish it here. WordPress made that address, usually from the post's title when it was first saved, and it stays when you change the title and the text. So check **Slug** before you publish the post. The preview and the import's result say so too.
- **A scheduled post** whose time is still to come keeps no time, so it counts as never public on this site. Published here, it is dated that day.
- **A draft that was out in WordPress** keeps its time and its address.

## Tags

An import keeps each tag by its name, in any script: `C++` and `C#` are two tags, and so are `東京` and `大阪`, or two emoji. Upper and lower case count as the same, so `News` and `news` are one tag, with the name that was stored first. WordPress categories and tags, and the hashtags of Twitter/X and Bluesky posts, become tags.

## Generic JSON bodies

A JSON record's body is the first of `body`, `content`, `markdown`, `text`, `post_content`, and `description_html` that it has.

- **`markdown`** is Markdown and **`text`** is plain text. Both are stored as written: nothing in them is taken out as a tag, so `Vec<T>` and `I <3 this` stay, and the public page shows `<`, `>`, and `&` in them as written. The public page reads `text` as Markdown too, so a `*`, `_`, or backtick in it can make emphasis or code, a line that begins with `#`, `-`, `1.`, or `>` can make a heading, list, or quote, and a single line break shows as a space.
- **The other fields may be HTML.** One with a block element, such as `<p>`, `<div>`, `<ul>`, or `<table>`, becomes Markdown blocks, as [HTML in imports](#html-in-imports) describes. Otherwise bold, italics, and code are kept as they are there, its other tags are taken out, each `<br>` is a line break, and its entities are decoded. In these fields anything that begins with `<` and a letter is read as a tag, so `Vec<T>` loses `<T>`: put such text in `markdown` or `text`.
- **Links and images in an HTML body become Markdown links and images**, with their titles, and a linked image stays linked. Each address is kept as the public page reads it: a space, parenthesis, or `|` in it is percent-encoded, as the editor's **Link** button writes a space or parenthesis. A link keeps only its text when the public page does not link its address, such as `javascript:` or `../`, or when its text has a `]`, which would end a Markdown link's text. An image is left out when the public page cannot show it, such as a `data:` image, or when its alt text has a `]`. A title with a double quote is left out. A link to an audio or video file shows as a player, as any Markdown link to one does. Images follow the import's media choice, an image inside a link too, and the link keeps its address (see [Images inside links](#images-inside-links)).

## HTML in imports

A Generic JSON body written in HTML, and a WordPress post, become Markdown blocks that the public page shows the way the HTML showed them. Both are read the same way, but for what [WordPress posts](#wordpress-posts) add. Its HTML is read as the export holds it, and every word of its text is kept: a `<` that begins no tag, as in `I <3 this`, is text in a heading, a link's text, an image's alt text, and the excerpt as in a paragraph, and `Vec&lt;T&gt;` is stored as `Vec<T>`.

- **Paragraphs** and other blocks are separated by a blank line. A line break (`<br>`) stays a line break in its paragraph: it is written as two spaces at the end of its line, as the editor writes one (see [Markdown](MARKDOWN.md#paragraphs)). A new line right after a `<br>` makes no second break, and two `<br>` in a row end the paragraph. A post imported by an earlier version keeps what it was stored with: a `<br>` stored there as a plain new line still shows as a space.
- **Headings** keep their level.
- **Bold, italics, and code** (`<strong>`, `<b>`, `<em>`, `<i>`, `<code>`) become `**bold**`, `*italics*`, and `` `code` ``. Spaces at either end of them, hard spaces (`&nbsp;`) too, go outside the marks. Where Markdown can't show them, as when the text has a `*` of its own, the text is kept without them.
- **Square brackets** in the text stay, around a link too. Where a `!` stands right before a link, or before brackets that hold one, Markdown would read a picture, so a space goes after the `!`.
- **Lists** keep their nesting and kind: a nested list is indented under its item, and a numbered list starts at its `start` number. An item is one line, so a line break or paragraph inside it becomes a space, and a table or definition list inside it becomes its text on that line. Text after a nested list joins the item's text before the nested list. An item with no text of its own puts its nested list under the item before it. Letters, Roman numerals, and lists counting down show as numbers counting up.
- **Tables** become Markdown tables, with the first row as the header row, so a table with no header row shows its first row as one. A cell is one line: a line break, paragraph, list, or table inside it becomes its text on that line. A cell that spans columns or rows keeps its text in its first column and row and leaves the others empty, and spans no further than the table's longest row has cells. A table that is mostly empty cells becomes one paragraph a row. A caption, and any text outside the cells, becomes a paragraph above the table. A table with a `|` in a cell, which a Markdown table reads as two cells, becomes one paragraph a row instead, with its cells between ` | `.
- **Definition lists** become each term in bold, in a paragraph of its own, followed by its definitions as paragraphs, lists, or tables. Definitions nested in a definition follow it the same way, without indentation.
- **Quotes, code blocks, and horizontal rules** become a Markdown quote, a fenced code block, and a rule (`---`). A quote keeps its blocks, nested quotes included. A code block keeps every space, tab, and line, but for blank lines at its start and end, and takes its language from a `language-*` class on its `<code>` or `<pre>` when the name has only letters, digits, `-`, and `_`. The renderer ends a code block at a line of just ` ``` `, so the code after such a line goes in a new code block, and that line does not show. A rule before anything else in the body is left out. In a list item, table cell, heading, or term, which is one line, a quote's or code block's text joins that line.
- **Every word of text is kept.** Entities are decoded, and spaces and new lines inside the HTML become one space, as a browser shows them. A `<` that begins no tag, as in `I <3 this`, is text. Scripts, styles, and comments are left out.

## WordPress posts

Besides what [HTML in imports](#html-in-imports) says, a WordPress post is read as WordPress shows it:

- **New lines.** In a post that wasn't written in blocks, a new line is a line break and a blank line ends a paragraph.
- **Pictures and links** are Markdown pictures and links, whatever quotes their attributes use, or none, and keep their titles. A picture that is a link comes in as a picture inside a link, and is copied and counted as any other (see [Images inside links](#images-inside-links)). Square brackets in a link's text or a picture's alt text, which would end it, become parentheses, so a footnote's linked `[1]` shows as a linked `(1)`. Square brackets around a link stay: a `[source]` whose word is the link shows as `[source]`. A picture the page loads late is read from its `data-src`.
- **Verse and preformatted text.** A verse, and preformatted text that holds links or pictures and isn't code, keep them as lines of text, since a code block would show neither. A code block with links or pictures in it has them listed after it.
- **`[caption]`** goes, and its words stay as the picture's caption.
- **`[gallery]`** becomes its pictures, with their captions, from the export's own attachments: those it names, or without ids those attached to the post, in their order.
- **A video, a sound file, and an embedded player** (`<video>`, `<audio>`, `<iframe>`, `<embed>`, `<object>`, and `[video]`, `[audio]`, `[playlist]`, `[embed]`) become a link to their address. The public page plays a file of the site's own.
- Shortcode names are read as WordPress reads them, so `[Video]` in a sentence stays as written.
- **What the file doesn't hold**, such as a gallery picture in an export of posts alone, is counted in the preview and the result, and each post says which. A post left with nothing else is a draft.
- **Other shortcodes**, and any shortcode in a code block or code span, stay as written.
- **A published post without a GMT date** keeps its own date, read on this site's clock.
- **A title in another script** gives an address that WordPress writes percent-encoded, such as `%e6%9d%b1…`. The post gets an address by its date instead, such as `post-2024-03-10`, and the preview says so. A post an earlier import stored under the percent-encoded form keeps it.

## X (Twitter) archives

Import reads the archive ZIP X gives you, also when you unzipped it and zipped it again, so that it sits in one folder.

- **Your posts and your own threads** come in, each post as one of its own. Retweets and replies to other people stay out, and the preview counts the replies.
- **New lines** stay new lines.
- **Photos and videos** are read from the archive as each post is written, so there is no limit on how many. A video comes in as a link that plays. A photo can be up to 8 MB, and a video up to this site's upload limit. A video the archive doesn't hold, or a larger one, leaves the post with its still picture from X, and the preview counts it.
- **A long post** that X cut short in the archive ends with a link back to X, and the preview counts these.
- **The archive is kept**, as private as the other staged files, until the import ends or the preview is cleared or removed. The archive file can be up to 128 MB.

## Bluesky archives

Import reads a repository CAR file, or a ZIP that holds one.

- **Your posts and your own threads** come in, each post as one of its own. Replies to other people stay out, and the preview counts them, with the posts that quote another and the videos a CAR file doesn't hold.
- **New lines** stay new lines.
- **A file that was cut short** says so in the preview.
- **A post is known again** by its text and its time, whatever date your site's time zone gave it, so importing the file again adds nothing.

## Markdown Folders

**Admin → System → Import → Markdown Folders** imports Markdown files placed in the site's private content folders, without a preview. It reads the `.md` files directly inside these folders:

- `_bonumark_stream/content/drafts/` and `_bonumark_stream/content/published/`, as Stream Posts
- `_bonumark_stream/content/pages/drafts/` and `_bonumark_stream/content/pages/published/`, as Pages

A file in a `drafts/` folder imports as a draft, and one in a `published/` folder is published. One in `published/` that says it isn't public, as `draft: true`, `published: false` or `status: private` do, or whose date is still to come, comes in as a draft, and the result names it with the reason. So does one that holds nothing to show. A Stream Post file whose slug is `page` or `stream`, addresses the Stream archive keeps, is imported under a numbered one such as `page-2`, and then moved into a `set-aside/` folder beside it, which Markdown Folders does not read: the result says where it is. Create a folder with FTP or SFTP if it is not there yet. **Admin → System Check** names the same folders. Earlier versions of System Check named `_bonumark_stream/content/import-markdown/`, which Markdown Folders has never read; System Check now warns when Markdown files are left there.

You can import as often as you like. Each time:

- **A new file** is imported.
- **A file whose post holds the same** is passed over.
- **A file whose address a post or a Page has with something else** is left out, and the result names both. That post can be one you wrote here, or one you changed since it was imported.
- **A file whose slug a post has in another status**, such as one in `drafts/` whose post is published, or one in `published/` whose slug a scheduled post has, is left out too. Change one of the two slugs, then import again.
- **A file that was imported before and whose post is gone**, because you deleted it or gave it another address, is left out and named. So is one whose post is in Trash. To import such a file again, change it, or use Force.
- **A file the site can't store**, such as one with a title of more than 255 characters or a date that isn't a calendar date, is left out with the reason, and the others come in.

**Force re-import** lets the files win: each replaces what the post at its address holds, your later edits included. What the post held is kept as a revision first, and where that can't be done, the post isn't changed. The result names every post a file replaced: choose **Revisions** beside it in its list to compare it or put it back. A file in `drafts/` whose post is published or scheduled stays out with Force too, so no post gets a second draft, and so does one in `published/` whose text a draft holds, such as a post you moved back to Drafts. One in `published/` whose address a draft has with something else comes in as a post of its own: the draft stays as it was, and the result names both.

A file without a title or a heading has its name as its title. Its address is its `slug`, or what its title makes. Where another file of the import has that address, the file's name makes it, or the next free number does, and the result says so. Later imports find each file's post again.

Each file keeps its own publication time (but see [Dates from other formats](#dates-from-other-formats) for a draft that says it is one), stored in UTC and read as for an uploaded Markdown file with **Preserve imported dates when available**: its Bonumark `published_at`, otherwise its `stream_created_at`, otherwise its `date`, read on this site's clock unless it names an offset. A `date` that names a time, such as `2024-03-10T08:30:00-05:00`, gives the post's date by its day. A file that names no time is published at the time of the import. A file in a `drafts/` folder keeps no time that is still to come: see [Dates from other formats](#dates-from-other-formats). **Force re-import** keeps each file's time.

Saving a Stream Post or a Page in its Admin editor also settles the file at its place in these folders, such as `published/my-post.md`, so that **Force re-import** cannot bring older text back over the edit. So do both quick edits, scheduling, **Publish** and **Move to Drafts**, alone or in bulk, a scheduled post that goes out, and **Restore Over Current**. A file that holds exactly what the post or Page held before the save, such as the file it was imported from, unchanged since, is removed. Any other file, such as a newer one waiting to be imported, is never deleted: it is moved into a `set-aside/` folder beside it, such as `published/set-aside/my-post.md`, which Markdown Folders does not read, with `-2`, `-3` and so on added to its name when that name is taken there. Admin says which it did; the scheduled tasks write it to the server's error log. The file of a draft whose date was still to come when it was imported is set aside too, since the draft doesn't keep that date. To import a file that was set aside, move it back and select **Force re-import**. When PHP cannot change the folder, the file stays where it is and Admin says so.

Deleting a Stream Post or a Page for good from Trash, one at a time, with **Empty Trash**, or from Page Trash, leaves the file at its place in these folders as it is: a file waiting there keeps its bytes, and **Force re-import** imports it.

## Markdown text

Markdown files are read as UTF-8, whether uploaded to Import, placed in the [Markdown Folders](#markdown-folders), or inside a Bonumark export:

- **A UTF-8 byte order mark**, which some Windows editors add, is removed, and the file keeps its front matter.
- **A file that is not UTF-8** is read as Windows-1252, which includes Latin-1, and converted to UTF-8. The import names each file it converted: check its accented letters and punctuation.
- **A file saved as UTF-16 or UTF-32**, or one with NUL bytes, is not imported. The import names it with the reason; save it as UTF-8 and import it again.

A file's settings block, between two lines of `---`, is read as other programs write it too:

- **A list on one line**, `tags: [travel, "photos, old"]`, and one with an item a line.
- **A value on the lines below its key**, after `>` or `|`, which is kept as one line.
- **Quotation marks** around a whole value are left out. Any others are part of it, so a tag can be `He said "hi"`.
- **A date at the start of the file's name**, as Jekyll writes it in `2024-03-10-a-walk.md`, when the file names no date.
- **Hugo's `+++` block**: its simple lines, a key with a text, a date, a number, true or false, or a list, and the tags of `[taxonomies]`. When it holds another line, the file imports as a draft and is named.

The block is never part of the text: a file with nothing after it has no text. Other documents, such as posts stored on the site and a Bonumark export, are read as before.

## Import folder

For a file larger than a browser upload, such as a Full export of a large media library:

1. With FTP or SFTP, create the folder `_bonumark_stream/imports/` in the site, if it is not there yet. Creating it with your FTP or SFTP account lets that account write to it; Bonumark Stream only needs to read it.
2. Put the export in that folder.
3. Open **Admin → System → Import**, choose the file under **From the import folder**, and select **Create Preview**. Then confirm the import as usual.

Import reads only files directly inside that folder, with a supported file type. It never lists or reads a subfolder, a symbolic link, a hidden file, or a path outside the folder, and it never changes or removes the files. If a file changes after its preview was created, Import stops and asks for a new preview. The folder is private like the rest of `_bonumark_stream/`, and upgrades leave it alone. Remove the file when the import is finished: a Full export includes a private copy of the database.

