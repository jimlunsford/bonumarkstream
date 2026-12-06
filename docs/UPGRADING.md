# Upgrading Bonumark Stream

The current public release is v0.8.3, published November 4, 2026, superseding v0.8.2. Bonumark Stream v0.8.3 continues the maintained v0.4.0+ upgrade line and supports both managed application trees and intentionally locked-down deployments.

## v0.8.7 development build

Bonumark Stream v0.8.7 is an unreleased development build only. It supersedes the v0.8.6 development build, which was delivered for review and not shipped, and includes the unreleased v0.8.4 Admin redesign and v0.8.5 Admin palette. It uses the existing upgrade methods below with `bonumark-stream-v0.8.7.zip`, from public v0.8.3 or from an installed v0.8.4 or v0.8.5 development build. It adds database migration `0029_accounts_sessions_and_limits`; an installation whose ledger is complete through 0028 has exactly that one migration pending. Compare the actual target ledger and package integrity before proceeding. See [development build notes](releases/v0.8.7.md).

Retain Admin ZIP upgrades where currently supported. Before deployment, verify a full files-and-database recovery point, reconcile local application differences, and rehearse the exact ZIP against an isolated copy of the current installation. An installed version label alone does not identify locally modified software.

### Before upgrading to v0.8.7

1. Back up the database and the site files. Export is content-only and is not a backup.
2. If Admin → Settings → Mail shows a Sendmail path other than `/usr/sbin/sendmail`, copy it into `config.php` as `mail_sendmail_path`.
3. Plan to replace SVG files in custom themes. Installed themes keep working; updates of a theme can no longer contain SVG.
4. On Nginx, update the server block from the shipped example.
5. If `config.php` writes a database port as `;port=`, change it to `host:port`. Keep `security_salt` in `config.php` unchanged.

A fresh install, rather than an upgrade, asks for a one-time setup key from `_bonumark_stream/setup-key.php`. See [Install](INSTALL.md#setup-key).

### What changes in v0.8.7

- **Sendmail path moves to `config.php`.** The Sendmail transport now runs only the program named by `mail_sendmail_path` in `_bonumark_stream/config.php`, defaulting to `/usr/sbin/sendmail`. Admin → Settings → Mail shows the path but can no longer change it. If this site uses Sendmail at another path, add `'mail_sendmail_path' => '/absolute/path/to/sendmail',` to `config.php` before upgrading. Migration 0029 removes a path an earlier version saved in Admin, which is no longer used: before upgrading, open Admin → Settings → Mail on the current version and, if it shows a path other than `/usr/sbin/sendmail`, copy that path into `config.php`. Recipient addresses that cannot be passed to Sendmail safely are refused.
- **Sign-in throttling.** Failed sign-ins are counted per username and network, and per network across all usernames, over one hour. After five failures for one username from one network, or twenty from one network in total, each further attempt waits a delay that starts at one second and doubles after each failure, up to fifteen minutes. A username is never locked by itself, so failures from one network do not block the same account from another. Remembered devices are not throttled.
- **Sessions end when credentials change.** Changing or resetting a password, including an Admin reset, signs out every other session of that account on its next request; the session that made the change stays signed in. Account and Admin → Account add **Sign out all other devices**, which also revokes the other remembered devices and keeps this one. Sessions that were signed in before the upgrade stay signed in until the account's next password change.
- **Email addresses.** Each email address can belong to only one account, compared without regard to letter case. Changing your own address on Account or Admin → Account needs your current password, and the new address takes effect only after its confirmation link is opened, so it needs working Mail. Admin → Accounts can still set another account's address directly; changing your own address there needs your current password. Password recovery by an address that earlier versions let several accounts share reaches the oldest active account. The upgrade never changes or deletes an existing address: accounts that already share one keep it, and System Check lists them under **Account email addresses** so you can change all but one.
- **Verification links.** A verification link now works only for an account that is still waiting for email verification. Deactivating an account clears its verification and email-change links.
- **Comment limits.** Each commenter can post five comments in ten minutes and fifty in a day; each network can post ten in ten minutes and a hundred in a day. The site owner is not limited. Admin → Registration adds **Hold a new commenter's first comment for review**, off by default.
- **Stream endpoints.** The public Stream script sends Like, comment, link preview, Local Places, and scheduled-task requests only to this site's own endpoints at their exact paths.
- **Themes can no longer include SVG files.** The theme installer refuses packages that contain or declare an SVG image or screenshot. An installed theme that already uses SVG keeps working and stays active; Theme Health lists each SVG file as a warning. Replace them with PNG, JPEG, GIF, or WebP files before installing an update of that theme. The bundled Midnight Ledger screenshot is now a PNG.
- **New server rules.** The package adds `media/.htaccess` and `assets/themes/.htaccess`, and the root `.htaccess` now allows `/.well-known/` routes such as WebFinger while denying other dot-directories. Every upgrade installs the root and `assets/themes/` files with the other package files. No upgrader writes inside `media/` while it copies package files, so the upgraded code installs `media/.htaccess` itself when the upgrade completes: Admin → Upgrade, the owner-run helper, and `php scripts/run-migrations.php --run` each install it, or replace a changed copy after saving it in the private upgrade backup. They write only `media/.htaccess` and never change uploaded media. If the account running the upgrade cannot write to the `media/` folder, the upgrade still completes and says so, and the deployment check reports the missing file; then copy `media/.htaccess` from the ZIP into the site's `media/` folder by hand, as in [manual deployment](server/MANUAL-DEPLOYMENT.md). The owner-run helper of v0.8.5 or earlier, run from inside the site, does not finish the upgrade this way; its closing deployment check reports `media/.htaccess` as missing. Run `php scripts/run-migrations.php --run` once afterwards, or run the helper from the extracted package with `--site-root` instead, which finishes the upgrade itself. Nginx sites must update their server block from the shipped example, which adds the `/media/` and `/assets/themes/` locations.
- **System Check.** The private folder check now requests the site's own private folder, as the installer does, in root and subfolder installs. Open System Check after upgrading: a server that does not block `_bonumark_stream/` fails this check. Public URL mode checks the right address in a subfolder install. A new **Media folder rules** check reports a missing or changed `media/.htaccess`.
- **API status.** `/api/v1/status` without a token returns only `ok`, `api`, and `authenticated`. The version and API settings are returned only to a valid token while the API is enabled.
- **Release package contents.** Release ZIPs no longer include the repository-only `.github/`, `CLAUDE.md`, `docs/development/`, and `.gitattributes` paths. An upgrade removes the obsolete `docs/development/` file. A site installed fresh from the v0.8.4 or v0.8.5 ZIP also has a root `CLAUDE.md`; when the upgrade completes, the upgraded code removes a root `CLAUDE.md` or `.gitattributes` after saving it in the private upgrade backup. It removes only those two files in the site root, and only when the installed release no longer lists them.
- **SMTP password encrypted.** The SMTP password is stored encrypted with a key derived from the `security_salt` in `config.php`, the same way the ActivityPub signing key is, and Database and Full exports no longer include it. A password an earlier version saved keeps working and is encrypted when the upgrade completes, or when Mail next reads it; no migration is involved. Keep `security_salt` unchanged: with another salt the saved password cannot be decrypted, and Admin → Settings → Mail and System Check ask you to enter it again. A site whose `config.php` has no `security_salt` of at least 32 characters cannot save a new SMTP password until one is added.
- **Upgrade recovery stays with one package.** When an upgrade stops after its database migrations begin, the recovery record now holds the release ZIP's SHA-256, and only that exact ZIP resumes it. Admin → Upgrade can resume with a different package only after you confirm it there; the owner-run helper needs `--accept-different-recovery-package`. A recovery record written by an earlier version, or by the manual migration workflow, holds no SHA-256, so resuming from it needs that confirmation too.
- **Sign-in messages.** Public sign-in shows the same message whether the account is unknown, pending, or inactive, or the password is wrong, and every attempt counts toward the sign-in throttle. Someone whose new account still needs email confirmation can request a new verification link on the same page.
- **Your own password reset.** Resetting your own password in Admin → Comments → Commenter accounts needs your current password. Resetting another account's password does not.
- **Export and Import are content-only.** Exports carry Stream Posts, Pages, and the media library, not comments, commenter accounts, settings, analytics, or Profiles; use server backups for full recovery. A Full export imported with **Use detected status** and **Preserve imported dates when available** now restores publication times, schedules, SEO titles and robots settings, link previews, locations, galleries, pin state, and every media library file with its original file name, including files no post uses. A scheduled post whose time has passed imports as a draft. See [Importers](IMPORTERS.md#bonumark-export-and-import-are-content-only).
- **Admin Mail** no longer shows the notice about a Sendmail path an earlier version saved; migration 0029 removes that setting.
- **Database host and name in `config.php` cannot contain a semicolon.** A semicolon there is now refused with an error that names the setting, and the site does not connect. If `config.php` sets a port as `'host' => '127.0.0.1;port=3307'`, change it to `'host' => '127.0.0.1:3307'` before upgrading. Plain hosts such as `localhost` and `host:port` keep working unchanged.
- **Installer.** A fresh install now asks for a one-time setup key from `_bonumark_stream/setup-key.php` before it accepts any settings, accepts only a plain database host and name, and works in a subfolder: its links, redirects, stylesheets, and session cookie stay inside the subfolder, and the owner is signed in after installing. Installed sites never run the installer. See [Install](INSTALL.md#setup-key).
- **ActivityPub inbox lookups.** When ActivityPub is enabled, inbox requests that would make Bonumark fetch an uncached remote actor are limited per network and per actor host, and a failed actor fetch is not repeated for 10 minutes. Requests from cached actors and requests that authenticate are not limited. See [ActivityPub](ACTIVITYPUB.md#security-model).
- **Import defaults.** For a Bonumark export, Admin → Import preselects **Use detected status** and **Preserve imported dates when available**. Other formats still default to drafts.

### After upgrading to v0.8.7

1. Open Admin → System Check. Confirm zero pending migrations, package integrity, **Private folder exposure**, **Media folder rules**, **Public URL mode**, **SMTP password storage**, and **Account email addresses**.
2. If the upgrade reported that `media/.htaccess` was not installed because the account running the upgrade cannot write to the `media/` folder, copy `media/.htaccess` from the ZIP into the site's `media/` folder by hand.
3. Open Theme Health. A theme that uses SVG shows a warning for each SVG file and stays active.
4. Check the public site, RSS, the sitemap, and, when ActivityPub is enabled, WebFinger.
5. Run `php scripts/deployment-check.php` if you have shell access.

## Changes after v0.8.7 (not yet in a build)

These changes are in the source after v0.8.7 and will ship in the next development build. They add database migrations `0030_imported_posts_federation_withheld`, `0031_posts_published_before_activitypub`, `0032_posts_markdown_path_index`, `0033_posts_stream_order`, `0034_import_previews`, `0035_pwa_default_colors`, and `0036_posts_generated_text`; an installation whose ledger is complete through 0029 has exactly those seven pending. 0030 adds one column to the posts table and changes no existing value. 0031 sets that column on Stream Posts that have been published and never reached ActivityPub followers, and changes nothing else. 0032 adds two keys to the posts table and changes no row. 0033 adds four columns and two keys to the posts table and fills the new columns for every post, changing no existing value; on a test site with 15,000 posts it took 1.3 to 2.4 seconds through the owner-run helper. 0034 creates three new tables for import previews and changes no existing table or value; it took about a tenth of a second. 0035 sets the two installed-app colors to black only where they still hold their old defaults, and changes nothing else. 0036 makes again the titles and descriptions v0.8.7 made from a post's text where it read the text short, and stores again whether the sitemap lists each post, changing no other value; on the 15,000-post test site it took about 2 seconds. None of them sends anything to followers. Back up the database first, as for any migration.

- **Imports never federate by default.** With ActivityPub enabled, an import no longer sends its posts to followers. Admin → Import and Markdown Folders offer **Send imported posts to your fediverse followers**, off by default and shown only while ActivityPub is enabled and not paused. It covers the Stream Posts the import publishes. Without it, those posts never federate: not when imported, and not when they are later edited, unpublished, republished, restored, or trashed. With it, each of them reaches followers as a new post. Imported drafts and scheduled posts federate like native posts when they are published, by you or by the scheduler. Posts imported by earlier versions are not withheld. See [ActivityPub](ACTIVITYPUB.md#imported-content).
- **Scheduled posts federate from cron.** With ActivityPub enabled, a scheduled Stream Post published by server cron, web cron, or the public-traffic fallback was published without being sent to followers, and the PHP error log recorded `Call to undefined function bms_markdown_to_html()`. Such posts are now sent like posts published from Admin. Posts already published that way are not sent afterwards.
- **Folder installs link to the right addresses.** In a site installed in a folder, such as `https://example.com/blog/`, absolute links named the folder twice, as in `https://example.com/blog/blog/feed.xml`. The feeds, the sitemap and `robots.txt`, canonical and Profile links, Remote API responses, and the email verification, email change, and password reset links now name it once. A link emailed before the upgrade still names the folder twice and does not open; request a new one. Sites installed at the domain root are unchanged.
- **Posts published before ActivityPub stay off followers' timelines.** Editing a Stream Post published before ActivityPub was enabled sent it to followers as a new post, and unpublishing or trashing it sent a `Delete` for a post they never received. Such a post now sends nothing when it is edited, unpublished, republished, restored, or trashed. The same holds for posts published while ActivityPub was paused and for any published post that never federated. Migration 0031 marks the existing ones during the upgrade without sending anything; afterwards, the editor marks each one **Not sent to your fediverse followers** and can send it with **Send to Followers as New Post**. Posts followers already have, and drafts and scheduled posts that were never published, federate as before. See [ActivityPub](ACTIVITYPUB.md#posts-followers-never-received).
- **Large exports and imports.** A Full export stores each media file once, in `media/`, instead of a second copy in `static/media/`, so it is about half the size for a site with a large media library, and photos, audio, video, and PDFs are stored without compressing them again, which makes large exports faster. Import reads a Bonumark export's media one file at a time and restores a large library over several short requests (**Continue Import**), so the 128 MB limit on a Bonumark export and on its staged media no longer applies. For a file larger than a browser upload, put it in the private import folder, `_bonumark_stream/imports/`, with FTP or SFTP and choose it in Import. Import shows this server's browser upload limit and explains an upload that is too large instead of failing with a token error. Full exports made by earlier versions still import. See [Importers](IMPORTERS.md#import-folder).
- **`POST /api/v1/media` on Apache.** Apache answered it with a 301 redirect to `/api/v1/media/`, so only `/api/v1/media.php` uploaded. The package adds `api/v1/media/.htaccess`, which turns off that redirect for the folder; every upgrade installs it with the other package files. It needs the same `AllowOverride Indexes` permission as the root `.htaccess`. Nginx is unchanged.
- **Saving without edits keeps a post's Markdown.** Saving a Stream Post or Page from the full editor rewrote its Markdown through the Visual pane even when nothing was edited there, in Visual and Markdown mode alike: nested lists became flat, numbered lists restarted at 1, and link titles, image titles, and code-block languages were dropped. The editor now writes the Visual pane back to the Markdown only after you edit in the Visual pane, and then changes only what you edited (see the next item). A post already rewritten keeps the changed text until you put it back: for a Stream Post, Admin → System → **Recovery** → **Editor** (below) lists each rewritten block with the original from its revisions; Pages keep no revisions.
- **Visual mode is safe to save in.** An edit in the Visual pane of the Stream Post and Page editors rewrote the whole body, so it lost what the pane could not show: nested list items became top-level, a numbered list starting at 3 restarted at 1, link and image titles and code-block languages were dropped, and spacing, list markers, and table alignment were rewritten. Now only what you edit changes. Every paragraph, heading, list, table, quote, and code block you did not edit keeps its Markdown exactly, and so does each list item, table row, and line you did not change inside one you did. Links, images, and audio and video links keep their addresses and titles, lists keep their indentation and numbers, and code blocks keep their language. Imported HTML images (a `<figure>`, `<picture>`, or `<noscript>` block, or WordPress `wp:image` comments) show in a dashed box labelled **Imported HTML. Edit it in Markdown mode.**: the Visual pane keeps them as written and cannot edit them. The text you type in the Visual pane is saved in the Markdown the pane shows, as before: a `*` you type, for example, can still start italic text.
- **Links with underscores or asterisks in their address work.** Bold and italic were applied inside links, so `[docs](https://example.com/a_b_c)`, a bare `https://example.com/a_b_c`, an audio or video link such as `/media/my_episode_1.mp3`, or a link title with `_` or `*` in it rendered a broken address. This affected public pages, feeds, and posts sent to ActivityPub followers. Addresses and titles are now used exactly as written, and bold and italic still work in link text and around links. Existing posts show working links without being edited; posts followers already received keep the copy they have until the post is edited.
- **Nested lists nest, and numbered lists keep their first number.** Public pages, feeds, and posts sent to ActivityPub followers showed every list item at the top level and numbered every list from 1, and so did the editor's Visual and Preview panes. A list item now nests under the item above it when its `-`, `*`, `+`, or number is indented at least as far as that item's text starts: two spaces under `- `, three under `1. `, and four under `10. `. A tab counts as four spaces. Bulleted and numbered lists nest in each other to any depth. A numbered list, at the top level or nested, starts at its first item's number, so items written `3.`, `4.`, `5.` show as 3, 4, 5; only the first number counts. Existing Stream Posts and Pages with indented list items, or with numbered lists that do not start at 1, now display them as written, without being edited, and their Markdown does not change. An item indented less than the text of the item above, such as two spaces under `1. `, stays at the top level, as before. The Visual pane shows each list as the public page does, keeps each item's indentation and number when you save, and keeps an item you edit where it was. Posts followers already received keep the copy they have until the post is edited. A custom theme styles nested lists for the first time, so check how they look in it.
- **Email and relative links keep their addresses in the editor.** In v0.8.7, the Visual and Preview panes of the Stream Post and Page editors showed a link to a `mailto:` address, or to a relative address such as `about/`, as a link to `#`, and saving the post from the editor stored it as `#`, even when you had not edited it. The **Link** button, in Visual and in Markdown mode, also stored such a link as `#`, and a link copied in the Visual pane and pasted back into it could be stored pointing to the editor's own page. The panes now point every link, image, and audio or video link where the public page does, saving keeps each address, and pasted links and links made with **Link** keep theirs. An address the public page does not link to, such as one starting with `javascript:`, `//`, `./`, or `../`, still shows as `#` in the panes and on the public page, and is stored as written. A link already stored as `#` stays that way until you put its address back: if you saved a post with an email or relative link in v0.8.7's editor, use Admin → System → **Recovery** → **Links** (next item).
- **Recovery puts back addresses saved as `#`.** v0.8.7's editor stored an email (`mailto:`) or relative link as `#` whenever a post was saved from the full editor, even if you had not edited it, and the **Link** button has stored such addresses as `#` since v0.5.30. The new screen Admin → System → **Recovery**, in its **Links** view, lists every Stream Post and Page whose Markdown has a link or image pointing to `#`, 20 to a page. Where an earlier revision of the same post had an address in that place, next to the same link text, it shows the address and the revision it came from, and **Restore** puts it back, for one link or for all of a post's links. Restore changes nothing else in the post and keeps the version before it as a revision; like any edit, it reaches ActivityPub followers who already have the post. A link whose earlier address is uncertain is marked **Unsure** and has no Restore, links with no earlier address are listed under **Original unknown**, and Pages, which keep no revisions, are listed without Restore: put those addresses back in the editor. Opening the screen changes nothing. **After upgrading, open Admin → System → Recovery → Links** and restore the links you want back.
- **Recovery puts back blocks v0.8.7's editor rewrote.** Saving a Stream Post from v0.8.7's full editor rewrote its whole Markdown, even when nothing was edited: nested list items became top-level, numbered lists restarted at 1, link and image titles and code-block languages were dropped, hard-wrapped lines were joined, list items were split at their links, `__bold__` became `**bold**`, images were given the alternative text `Image`, and linked images broke. The **Editor** view of Admin → System → **Recovery**, beside its **Links** view, compares each Stream Post with its revisions and lists every block that is exactly what v0.8.7's editor made of a block in an earlier revision, up to 20 posts to a page, with the block as it is now, the original, the revision it came from, and what changed. **Restore** puts the original block back, for one block or for all of a post's blocks. It changes nothing else in the post and keeps the version before it as a revision; like any edit, it reaches ActivityPub followers who already have the post. A block you also edited, or one that cannot be lined up with its revision, is marked **Unsure** and has no Restore: compare the revision with the post and choose. Restoring a block also puts back the addresses of its links that were saved as `#`, and the **Links** view then no longer lists them. Saves made by v0.5.0 to v0.8.5, whose editor also rewrote a post when it was saved, are listed too; saves made by earlier versions are listed only where they rewrote a block exactly as one of those versions did. A post with more revisions than the screen reads for one post (500, or 2 MB of their text) is compared through its newest ones, and the screen says so beside it, with a link to its revisions. Pages keep no revisions and are not covered. Opening the screen changes nothing. **After upgrading, open Admin → System → Recovery → Editor as well as Links** and restore the blocks you want back.
- **Link stores the address you type.** The **Link** button, in Visual and in Markdown mode, stored an address the public page did not link to, such as `./notes/`, `../`, `//example.com/`, or `tel:+15550100`, as `#`, and in Markdown mode a space or a parenthesis in the address ended the link early. It now stores the address as you typed it, without the spaces around it, and writes a space or parenthesis inside it as `%20`, `%28`, or `%29`, so `https://en.wikipedia.org/wiki/Foo_(bar)` is stored as `https://en.wikipedia.org/wiki/Foo_%28bar%29` and still opens the same page. `#` is stored only when you type `#`. The panes show each link where the public page points it, so an address the public page does not link to still shows as `#` there. With no text selected in the Visual pane, the address is put in as a link to itself.
- **Phone links work.** A link to a phone number, such as `[Call us](tel:+15550100)`, pointed to `#` on public pages, in the feeds, in posts sent to ActivityPub followers, and in the editor's Visual and Preview panes. It now points to the number, so a phone can call it, in posts written before the upgrade too; posts followers already received keep the copy they have until the post is edited. A phone link that v0.8.7's editor saved as `#` is listed in Admin → System → **Recovery** → **Links**. Addresses that start with `./`, `../`, or `//` still point to `#`.
- **Blocks pasted into a paragraph stay blocks.** HTML pasted into a paragraph in the Visual pane went inside that paragraph, so a list was saved as lines of the paragraph without its markers, a code block as one line of inline code, and a table as its cells' text in a line. That included an empty paragraph, such as the one Enter makes, so a list pasted on a new line was flattened too. The paragraph, or heading, is now split where you paste: the text before the caret stays above the pasted blocks and the text after it goes below them, and typing continues where the pasted HTML ends. An empty paragraph is replaced by the pasted blocks, and pasting at the start or end of a paragraph adds no empty paragraph. A pasted phrase, such as a few words copied from a web page, now goes in at the caret, in a paragraph or a list item; before, a line break or spaces set it apart, and the public page showed a space before and after it. Blocks pasted into a list item, or into a new post's empty Visual pane, go in as before.
- **Both editor modes count the same words and characters.** Markdown mode counted the words of the Markdown itself, so list markers, heading and quote marks, link addresses, table rules, and HTML tags were words, and `- a` counted as two; the Visual pane counted the **Imported HTML. Edit it in Markdown mode.** label of an imported image as seven words. Both modes now count the words the Visual pane shows, without the label. The character count follows the word count: Markdown mode counted the characters of the Markdown, and the Visual pane each space and line break; both now count the characters of the words the Visual pane shows, with one space between each two, so `- a` is one character. In a post longer than 20,000 characters, Markdown mode updates both counts when typing pauses.
- **Text taken from HTML keeps its blocks apart.** Where Bonumark takes plain text from HTML, it ran the text of paragraphs, headings, list items, table cells, and lines together: a Profile bio written as a list of `Bread` and `Coffee` gave the description `BreadCoffee`. A space now separates them, while bold, italic, and links inside a word still join it. This covers the Profile's meta and og:description, the site name, tagline, and footer where they are used as plain text, such as in page titles, the feeds' description, and the installed app's name, a link preview's title and description, the Dashboard's titles for posts with no title, the import preview's excerpts, the text Generic JSON and WordPress imports take from HTML, the text kept with a remote reply, the excerpts of your comments on the Account page, the editor's word count, and the Markdown made from HTML pasted into the Visual pane. Text stored before the upgrade, such as imported posts and remote replies, keeps what it was stored with.
- **Titles, descriptions, and feeds keep the text after an HTML tag.** Text written as HTML in a post or Page lost everything from its first tag on wherever Bonumark made a title or description from it: `Intro <ul><li>a</li></ul> tail` read `Intro`. Text that began with a tag read as nothing, so such a Stream Post was given a title such as `Media post from Dec 5, 2026` and a description such as `Short-form stream post from` the site and date, and, if it had media, it was marked `noindex`. The text now keeps every word, with blocks, list items, and table cells apart: `Intro a tail`. A `<` that begins no tag stays, with the text after it, so `I <3 this` no longer reads `I`, and a code span keeps its text, so ``Use `<div>` here`` reads `Use <div> here`, in titles and descriptions alike. Saving a Stream Post stores the title, search title, and meta description made from its text when those fields are blank, and saving a Page its meta description; the editor, the public page's `<title>`, meta and og: tags, and each feed item's `<title>` and `<description>` use what is stored. Migration 0036 (below) makes again each one that v0.8.7 made from the post's current text and read short. A title or description you wrote stays as you wrote it, and so does one made from text that was edited after it was made: to have one made again from the text, clear the field and save. A meta description you wrote with a tag in it is read in full at once, and so are Admin → Content's preview text and Admin → Pages' preview of a Page with no description. A post with media whose text begins with a tag loses its `noindex`, and after 0036 the sitemap lists it. New posts without a slug take it from their text in the same way, as do imported posts without one; existing slugs never change. A feed item's `<content:encoded>` is unchanged.
- **The site name, tagline, Dashboard, and import preview keep the text after a `<`.** A `<` before a letter or digit that begins no tag, as in `I <3 this`, still cut the text there in four places: the site name where it is used as plain text, which is the installed app's name and short name; the tagline, which Admin → General settings and Admin → Site Identity saved as `I`, so the header, the home page's title and description, the feeds' description, and the installed app's description showed `I`; the Dashboard's title for a scheduled Stream Post with no title; and the excerpts on the import preview. Each now reads `I <3 this` in full. The Dashboard's title also keeps a code span's text, so ``Use `<div>` here`` reads `Use <div> here`, and the footer text, which Site Identity saves by the same rule as the tagline, keeps the text too. A tagline or footer text saved before this change was cut when it was saved: type it again in Admin → General settings or Admin → Site Identity. The site name is stored as you typed it and needs nothing.
- **Remote replies show their lines in Admin.** Admin → ActivityPub → Reply moderation showed a remote reply's paragraphs and list items run together on one line. Each paragraph, list item, quote, and line now shows on a line of its own, for replies received before the upgrade too. The stored reply and the public page are unchanged.
- **The browser's copy of a post stays until the post is saved.** When autosave fails, the editor keeps a copy of the post in your browser so you can restore it. The copy was deleted the moment you pressed Save, even when the save then failed, and saving one post deleted the copies of every other post edited on the same screen. Signing out left them all in the browser. A copy now stays until the server has saved its post, and saving one post leaves the copies of others. Signing out, from the Admin sidebar, the Logout page, or your account page, deletes every editor copy in that browser once you are signed out. A sign-out that does not go through, for example while offline, leaves them. Screen Controls, other editor preferences, and the installed app's offline files are not touched.
- **Each upgrade backup has a folder of its own.** Upgrade backups in `_bonumark_stream/backups/upgrades/` were named to the second, such as `20261202-063000`, so a second backup made in the same second went into the first one's folder and could replace its files and its record. Each backup is now named to the microsecond, such as `20261202-063000-123456`, in a folder no other backup uses, and the names still sort by time. A folder that finishing an upgrade makes for itself ends in `-finish`. Folders named the earlier way are still counted, the three newest backups are kept as before, and the backup of the upgrade that just finished is always kept.
- **Imports keep each post's publication time.** With **Preserve imported dates**, only a Bonumark export kept the time a post was published. Generic JSON, WordPress, Twitter/X, Bluesky, and Markdown imports gave every post the time of the import, so imported posts were listed as the newest. Each of these importers now stores the item's own time, in UTC. WordPress uses `post_date_gmt`, so a post written in another timezone keeps its moment and is dated on this site's clock. A Markdown file uses its Bonumark `published_at` when it has one. A time that names no offset, such as a Markdown `date`, is read on this site's clock. A WordPress draft that was never published gets no publication time. Posts imported before the upgrade keep the time they were imported.
- **Generic JSON imports keep their text and blocks.** A JSON record's `markdown` and `text` fields lost everything that looked like an HTML tag, and everything after a `<` that began no tag: `Vec<T>` was stored as `Vec`, and `I <3 this` as `I`. Both fields are now stored as written, and the public page shows them as written. An HTML body, in `body`, `content`, `post_content`, or `description_html`, was stored as one paragraph of its text. It now becomes Markdown blocks: its paragraphs stay apart, each line break is kept as a new line, and its lists stay lists, with their nested lists and a numbered list's start number. Its headings, tables, and definition lists are kept too. Links and images in it keep only their text, as before. See [Importers](IMPORTERS.md#generic-json-bodies). Posts imported before the upgrade keep what they were stored with.
- **WordPress imports keep lists, tables, and definition lists.** A list nested in a list item was run into the items around it, a numbered list became a bulleted list, a table became one paragraph of its cells' text, and a definition list ran its terms and definitions together. They now import as Markdown: a nested list stays under its item, a numbered list keeps its numbers from its `start` number, a table stays a table, and a definition list becomes each term in bold followed by its definitions. Where a Markdown table cannot show a table as it was, every word is still kept: a cell spanning columns or rows keeps its text in its first cell and leaves the others empty, paragraphs, lists, and line breaks in a cell become one line, a caption becomes a paragraph above the table, and a table with a `|` in a cell becomes one paragraph a row, its cells between ` | `. See [Importers](IMPORTERS.md#html-in-imports). Posts imported before the upgrade keep what they were stored with.
- **Imported posts no longer share a slug.** When the source gave a post no slug, Import made one from its title, and two posts of one import could get the same one: posts with the same title, and every post whose title has no Latin letters, which all got `stream-post`. With **Skip duplicate slugs**, the default, all but the first were skipped as duplicates. Each post of an import now gets its own slug, with `-2`, `-3`, and so on when titles repeat, and a post whose title has no Latin letter or digit is named for its date, as in `post-2024-03-10`. Slugs the source gives, and duplicates of posts already on the site, are handled as before.
- **WordPress posts with a password import as drafts.** Bonumark Stream has no post passwords. A WordPress post that has one now imports as a draft, whatever status you choose, and stays private until you publish it. The import preview says how many such posts the export holds. A WordPress post that is private, a draft, pending review, or scheduled there also imports as a draft, whatever status you choose, and the preview counts those too.
- **Abandoned temporary files are removed.** An import preview nobody continued, with the files it staged, an upgrade package nobody installed, and what an export leaves when it stops partway stayed in `_bonumark_stream/import-staging/` and `_bonumark_stream/tmp/` until removed by hand. They are now removed once nothing has changed in them for a day, whenever Admin → Import or Admin → Upgrade opens and on every Scheduled Tasks run. An import or upgrade in progress is never touched, and nothing of an upgrade is removed while it waits for recovery. Signing out removes your import preview and its staged files, and an export you have not finished, at once. Upgrade backups and the import folder are never touched, and nothing in `media/` is removed or replaced.
- **The installer never runs over an installed site.** When the database already has a settings or users table with the table prefix entered, `install.php` now stops at the database step and changes nothing, and points to these upgrade steps, to restoring `config.php` from a backup, and to choosing another prefix. Before, it went on, replaced that site's settings, and added a second owner. Installed sites are unaffected. See [Install](INSTALL.md#steps).
- **Changing an account's status signs it out everywhere.** Deactivating an account, marking it pending, or activating it again, from Admin → Comments → Commenter accounts or the account editor, now signs it out of every browser and forgets its remembered devices, as a password change does. The person signs in again with their password. Saving an account without changing its status signs nobody out.
- **Permalinks no longer read the whole archive.** The public header's post count loaded every published Stream Post to count them, on every Stream Post, Page, Profile, search, and account page, and once per page in a static export. The database now counts them. On a test site with 3,000 posts, a permalink used 37 MB of PHP memory before and 6.5 MB after. The count is unchanged. Home, the archive, the feeds, search, the sitemap, and Admin → Content now read only what they show as well; see **Large archives load one page at a time** below.
- **Upgrade and Site Identity say why they refused.** Admin → Upgrade and Admin → Site Identity now show the reason a package or a favicon was refused, such as "This package is not newer than the installed version" or "Favicons must be JPG, PNG, GIF, or WebP images", instead of a general "Please try again". A database error still shows the general message, and the PHP error log keeps the detail. A Site Identity save whose favicon is refused now saves nothing; before, it saved the name, tagline, and footer and then reported a failure.
- **Every Admin page says why it refused an action.** The other Admin pages answered a refused action with a general "… failed. Please try again.", which retrying never fixed. They now show Bonumark's reason, such as "That page is already in the menu.", "A published page already uses this slug.", "Scheduled time must be in the future.", or "ActivityPub cannot be enabled until the canonical HTTPS URL, root WebFinger routing, and public owner Profile are ready." This covers settings, content and Page actions, Trash, uploads and the editor's Media picker, Navigation, accounts, themes, Remote Posting, ActivityPub, Places, imports, exports, and the test email. A bulk action on Admin → Content names the first reason an item could not be changed, and when every selected item fails it says so instead of "Select stream posts first". Validation messages, such as "Alt text must be 255 characters or fewer." or "The latitude is outside the valid range.", are shown the same way on every page; Places showed "The place name and coordinates are required and must be valid." for each of them, and now also keeps what was entered after any refusal. A database or PHP error still shows the page's general message, and the PHP error log keeps the detail. Upload Media and the account pages no longer show a database or PHP error's own text.
- **The error log keeps each cause.** A message the owner can see now names a file by its place in the site, such as `_bonumark_stream/backups/upgrades/20261202-063000`, never by the server folders around it, and Sendmail, SMTP, ActivityPub, and remote image failures no longer show raw program or transport output. The Admin error log entry now lists every error the failure was caused by, with its class, so the detail is still there.
- **The Remote API, public pages, ActivityPub, System Check, and imports follow the same rule.** Outside Admin, a failure's message is now passed on only when Bonumark wrote it; anything else gets a general message, and the PHP error log keeps the detail.
  - `POST /api/v1/media` and `POST /api/v1/media/import` answered a database error with HTTP 422 and the database's own message, such as `SQLSTATE[42S22]: Column not found: 1054 Unknown column …`. A refused file or URL still answers 422 with Bonumark's reason; any other failure now answers the API's general HTTP 500, with the code `server_error` and the message "The API request could not be completed." Refused alt text and `scheduled_at` values follow the same rule. See [Remote API](API.md#error-responses).
  - The account page, the comment form, and Following showed a visitor the message of any error unless it matched a pattern of internal detail, such as `SQLSTATE` or a file path, so a PHP error such as a `ValueError` or a `JsonException` reached the visitor as it was. They now show only Bonumark's own message, still checked against those patterns, and the general notice, such as "The request could not be completed. Try again or contact the site admin.", for anything else.
  - The error ActivityPub stores with a failed delivery, a remote actor that could not be fetched, and a follower response or owner activity that could not be delivered, shown in Admin → ActivityPub, now keeps Bonumark's reason, such as "The remote inbox returned HTTP 500.", or says that an error on this site stopped it. Errors stored before the upgrade keep their text.
  - System Check showed a database failure with the driver's message, which can name the database user, the host, the database, and its tables. It now shows the SQLSTATE code, the server's error number, and a plain reason, as in `Database connection failed: SQLSTATE[HY000] [1045] The database did not accept the user name and password in _bonumark_stream/config.php.`
  - The warning for a media file an import could not copy or restore, the Bluesky and Twitter/X archive preview errors, a bulk action's notice in Admin → Media, and the result for an image in Media → Regenerate now show Bonumark's reason or a general one, never a database error's text.
  - The installer still shows the database's own reason when it cannot connect: the person installing typed those settings and needs it.
- **A refused upgrade package is removed at once.** When Admin → Upgrade refused a ZIP while unpacking it for the check, for an unsafe or overlong path, a symbolic link, or too many files or bytes, the ZIP stayed in `_bonumark_stream/tmp/upgrades/pending/`, and the folder it was checked in stayed in `_bonumark_stream/tmp/upgrades/`, until the cleanup of abandoned temporary files removed them a day later. Both are now removed when the package is refused, as they already were for every other refusal. The owner-run helper, `scripts/deploy-update.php`, likewise left the folder it checks a ZIP in, in the system's temporary directory, when it refused the ZIP this way; it now removes it. The ZIP you gave the helper is not touched.
- **Mail settings save all or nothing.** Admin → Settings → Mail saved the transport, sender, reply-to, and SMTP server settings and only then encrypted a new SMTP password, so a password that could not be encrypted was refused after the other settings had changed. The password is now encrypted first: a refused password leaves every mail setting as it was, and the page says why.
- **Navigation in folder installs.** With navigation on, in a site installed in a folder such as `/blog`, the menu items Bonumark adds named the folder twice, as in `/blog/blog/account.php`, and did not open: Sign in, Create account, Dashboard, My Profile, the owner's Profile, and Following. They now name it once. A menu item that duplicates one of them, such as a custom link to the owner's Profile, again replaces it instead of appearing twice, the Home item is marked current on the home page, and Dashboard links to `/admin/` with its slash, so the web server answers without a redirect. A menu link saved with the folder in it, such as `/blog/about/`, now opens too. Sites at the domain root are unchanged except for the Dashboard slash.
- **Admin confirmations and the Analytics range menu work under the security policy.** The Admin's Content Security Policy blocks inline event handlers, so changing the date range in Admin → Content → Analytics did nothing, and Deactivate Account in Admin → Comments → Commenter accounts deactivated without asking. Delete Account in the account editor and Media → Optimize images did not ask either, because the listener for their question loaded only with the post editor. One listener in `assets/admin.js` now asks on every Admin screen, and the range menu loads the chosen range when it changes.
- **PHP 8.4 and 8.5 deprecations.** The code no longer uses what PHP 8.4 and 8.5 deprecate: the `$http_response_header` variable (the private-folder probe reads response headers from its stream), `curl_close()`, `finfo_close()`, and `imagedestroy()`, which do nothing since PHP 8.0, and `fputcsv()` without its escape argument, now passed explicitly so the Analytics export is unchanged. The test scripts follow suit. The workflow lints every PHP file on PHP 8.4 and 8.5 and runs the tests that need no database there; see [Compatibility](COMPATIBILITY.md). The documented floor stays PHP 8.1.
- **Upgrade history shows finished upgrades as finished.** Admin → Upgrade showed every finished upgrade in its history with the warning pill: the upgrader and the owner-run migration helper record a finished upgrade as `complete`, and the screen looked for `completed`. A finished upgrade now shows the success pill, and an upgrade waiting for recovery keeps the warning pill. The recorded history is unchanged.
- **Comment times in Admin are on the site's clock.** Admin → Comments showed each comment's time in UTC labeled as the site's time, so on a site in Phoenix a comment left at 2:31 PM showed as 9:31 PM. It now converts the stored UTC time to the timezone in Settings. Stored times are unchanged, and public comment times were already right.
- **Every stored time in Admin is on the site's clock.** Other Admin screens also showed stored UTC times as if they were local: Admin → Upgrade's history (**Ran**), Revisions and Compare Revision, the Mail test log, Remote Posting (a token's **Created** and **Last used**, and the audit log), Media details (**Trashed**, **Checked**), the Trash of Media, Stream Posts, and Pages, and ActivityPub's delivery, key, and retirement times. They now show the time in the timezone in Settings, followed by its name, as scheduled posts already did: `Jul 14, 2026 11:45 PM America/Phoenix`. Comments, invite expiry, and Scheduled Tasks' run times now use the same form. On Remote Posting, **Last used** and **Expires** read on the same clock, and an upgrade's **Ran** time is the time its backup folder in `_bonumark_stream/backups/upgrades/` is named with. Stored times are unchanged.
- **The home page menu offers Create account, and the System overview runs every System Check.** With navigation and account links on and registration open, the menu on the home page left out Create account, which every other public page showed, because the home page did not load the registration code. The System Check summary in Admin → System likewise left out the SMTP password check that System Check runs, so the two could report different counts. Both pages now load what they use.
- **Feeds, the sitemap, and robots.txt can be cached.** Every request for `feed.xml`, `stream/feed.xml`, `sitemap.xml`, `sitemap.xsl`, or `robots.txt` started a session: it set a session cookie, left a session file on the server, and told browsers and caches not to keep the response. These responses are the same for every visitor, so they now start no session and set no cookie, and browsers, feed readers, and caches may keep them for five minutes (`Cache-Control: public, max-age=300` with a matching `Expires`, which also keeps Apache's `mod_expires` from adding an expiry of its own). A new post can therefore take up to five minutes to reach a reader whose copy is cached. Signed-in visitors stay signed in, and other pages are unchanged.
- **Import preview warnings are styled.** The importer's warnings on the import preview, such as the password and WordPress status counts, appeared as unstyled text. They now appear in the Admin's warning notice, one message per paragraph.
- **Large archives load one page at a time.** Home, each page of the Stream archive, Load More, `feed.xml`, and `stream/feed.xml` loaded every published Stream Post to show a few of them. On a test site with 15,000 posts, each of these requests used about 208 MB of PHP memory and took about 3 seconds, and with `memory_limit` at 128M each one failed with HTTP 500. They now ask the database for the posts they show, in the order each post stores (see migration 0033 below), and count the rest for the page links. On the same site Home used 2.1 MB in 0.08 seconds, an archive page 0.9 MB in 0.04 seconds, and a feed 0.7 MB in 0.01 seconds, and their memory no longer grows with the archive. The posts and their order are unchanged, including pinned posts, scheduled posts that have been published, and replies to remote posts, and so are the page addresses. Static Site and Full exports now read their posts in batches too; see **Exports run in steps** below.
- **Search returns one page of results at a time.** Search listed every matching Stream Post on one page. It now lists as many as an archive page, the **Stream Posts per page** setting in Admin → Settings → Reading, says how many posts match in all, and ends with the archive's **Load More** link; without JavaScript the link opens the next page, such as `search.php?q=tide&page=2`. Results keep the Stream order. On the 15,000-post test site a search used 0.9 MB of PHP memory, where before it needed more than 128M allows. Search still looks in each post's title, slug, description, and body without regard to letter case, but the database now does the comparing, with its own Unicode case tables, Unicode 9.0 on MySQL and Unicode 5.2 on MariaDB, instead of PHP's. Text copied from a post always finds it, and letters A to Z, accented Latin letters, and the Greek, Cyrillic, and Armenian alphabets match in either case as before. A few letters now match differently when the search and the post use different cases:
  - The Turkish capital İ (dotted I) now matches i: a search for `istanbul` finds `İstanbul`, and the other way round, which it did not before.
  - A Greek word that ends in sigma now finds its post in either case on every PHP version. Before, it did only on PHP 8.3 and later.
  - Georgian capital letters (Mtavruli) and some rare letters added to Unicode in recent years no longer match their other case. On MariaDB, neither do Cherokee, Osage, Adlam, Old Hungarian, and Warang Citi.
- **The sitemap is written as it is read, and becomes an index past 50,000 URLs.** `sitemap.xml` loaded every published Stream Post and Page and built the whole file in memory: on the 15,000-post test site it used 208 MB, and with `memory_limit` at 128M it failed with HTTP 500. It now reads the posts 200 at a time and writes each entry as it reads it: 1.6 MB and about a second on the same site, with the same entries, order, and `lastmod` values. A sitemap file may list at most 50,000 URLs, so for a site with more, `sitemap.xml` becomes a sitemap index that lists `sitemap.xml?page=1`, `sitemap.xml?page=2`, and so on, each with up to 50,000 URLs in the same order. Each of those files starts at its own first post without reading the posts before it. `robots.txt` still names `sitemap.xml`, which search engines read as an index. The shipped Apache rules and Nginx example already pass the `?page=` query string, so no server change is needed. A site with fewer URLs gets the same sitemap as before, and `sitemap.xml?page=1` shows it too.
- **Admin → Content loads one page at a time.** Each tab loaded every Stream Post, and all of Trash, to show 25 posts and count the tabs: on the 15,000-post test site each tab used 208 MB, and with `memory_limit` at 128M each one failed with HTTP 500. Each tab now reads its 25 posts and counts the rest in the database, using under 1 MB and about 0.03 seconds on the same site. The tab counts, search, sorting, and the order of posts are unchanged. Admin → Upgrade likewise counts published posts in the database.
- **Faster lookups by Markdown path (migration 0032).** Bonumark finds a post by its Markdown file path in several places, among them Admin → Content, once for each post it lists. No key of the posts table covered the path, so on the 15,000-post test site each lookup took 20 to 38 ms. Migration 0032 adds two keys, `markdown_path_status` and `slug_status`, and each lookup now takes under a millisecond. Adding the keys took under a tenth of a second on that site. The migration changes no row and works with every row format a posts table can have on MySQL 8.0 and MariaDB 10.6.
- **Each post stores its place in the Stream order (migration 0033).** The order of Home, the archive, the feeds, search, the sitemap, and Admin → Content is still decided by the post's publication, schedule, or creation time, then its file name. Each post now also stores that place in four new columns, `sort_time`, `sort_file`, `sort_tie`, and `in_sitemap`, and two new keys let a list read its page in that order without sorting the archive. Migration 0033 fills the columns for every existing post. On the 15,000-post test site that took 1.3 to 2.4 seconds through the owner-run helper. A posts table that an older database server created in the COMPACT or REDUNDANT row format is first rebuilt in DYNAMIC, the format MySQL 5.7 and MariaDB 10.2 and later use by default, which takes longer on a large site; its rows do not change. Every save, import, schedule, and Trash action stores the post's place again. Saving a new timezone in Admin → Settings → General or a new **Single-post search indexing** choice in Admin → Settings → Reading recomputes every post's place: on the test site that took under 4 seconds. A post written into the database by other means gets its place the next time a list is read. A time in a post's front matter written relative to now, such as `tomorrow`, is read when the post is saved, not at every visit.
- **Feeds are dated by their newest post.** A feed's `lastBuildDate` was the time of the request, so its bytes changed every second. It is now the publication time of the newest post the feed lists, so a feed changes only when its posts do, and feed readers and caches that compare feeds see fewer changes. A feed with no posts has no `lastBuildDate`.
- **Import previews are kept in the database (migration 0034).** A preview was one file that Import read whole on every visit to Admin → Import. With `memory_limit` at 128M, the preview of a 15,000-post Bonumark export failed with HTTP 500 after using 119 MB, and with 20,000 posts Admin → Import itself failed until the preview file was removed by hand. Migration 0034 adds three tables, `import_previews`, `import_preview_items`, and `import_preview_media`. A preview is now written to them a batch of items at a time, shown 50 items a page with **Previous** and **Next**, and confirmed an item at a time. On the 15,000-post test site the preview took one request of about 2 seconds and at most 8.5 MB, as for 1,000 posts; a page of the preview used at most 2 MB; and the import finished in 13 to 22 steps of about 10 seconds and at most 1.1 MB each, with every post imported once. Media a preview stages, and an uploaded export, still wait in `_bonumark_stream/import-staging/` until the import finishes or the preview is removed. See [Importers](IMPORTERS.md#preview-then-import-in-steps).
- **A preview made before the upgrade is discarded.** A preview created by an earlier version and still waiting when the site is upgraded cannot be confirmed. Admin → Import says "Your import preview was made by an earlier version of Bonumark Stream, so it cannot be imported. It was discarded. Create the preview again.", and removes it with the files it staged. Finish or clear an import before upgrading to avoid preparing it twice.
- **Import names what it cannot store, and a stopped import loses nothing.** An item with a title longer than 255 characters stopped every import at that item with "Import failed. Please try again.", a tag longer than 190 characters left its post without tags, and a confirmation stopped by the host's time limit imported its items again when retried, so **Rename duplicate slugs** made copies: on a test site, four stopped tries left 5,143 posts for 1,518 items. The preview now names each item that cannot be stored, with the reason: a title over 255 characters, a slug or tag over 190, a description over 64 KB, a date that is not a calendar date, or an item larger than the database server's `max_allowed_packet`. The import skips those items and imports the rest. Each item is written with its tags in one transaction, so an item the database refuses leaves nothing behind, and progress is saved after every item, so **Continue Import** after a stopped step starts at the next item and imports nothing twice, with either duplicate option. When the import ends, Import names each item it did not import, with the reason.
- **No 5,000-item limit.** Generic JSON, WordPress, and Twitter/X imports prepared only the first 5,000 items of a file, and importing the file again prepared the same 5,000, so the rest could not be imported. Every item is now prepared and imported: a JSON file of 5,001 items imports all 5,001, and importing it again adds none.
- **Exports run in steps.** A Static Site or Full export built the whole static site in one request. On a 5,000-post test site with `max_execution_time` at 30, the Full export stopped after 58 seconds with an empty HTTP 500 and left its folders in `_bonumark_stream/tmp/exports/` and `_bonumark_stream/tmp/static-site-exports/`. Every export now runs in steps of about 10 seconds: Export shows which part it is writing and how far it has come, with **Continue Export** and **Cancel Export**, and the download starts when the last step finishes. A small site's export still downloads at once. The static site reads the posts in the stored Stream order, 50 at a time. On the same site the Full export finished in 8 steps of at most 10.1 seconds and 4.2 MB, and its ZIP holds the same files with the same contents as before. An export that fails, is canceled, or is replaced by a new one leaves nothing behind; so does signing out, an unfinished export is removed when Export opens an hour after its last step, and the cleanup above removes anything an export leaves for a day. See [Importers](IMPORTERS.md#bonumark-export-and-import-are-content-only).
- **Creation times keep their moment between sites.** An export wrote each post's creation time on the site's clock without its timezone, and Import kept the clock value, so a draft written at 23:45 in Phoenix was dated 23:45 on a site in Kolkata, 12.5 hours earlier, and could change places in the Stream. Exports now write the creation time with its UTC offset, such as `2026-01-05T23:45:00-07:00`, and Import dates it at the same moment on this site's clock: 12:15 the next day in Kolkata. Exports made by earlier versions name no offset and import as before, with the clock value kept.
- **An export zipped again imports.** An export unzipped and zipped again, as macOS and Windows do from the file manager, has all its files inside one folder, and Import answered "Unsupported import file". Import now finds the export inside that folder and imports it with its media.
- **Markdown Folders keeps each file's publication time.** Admin → Import → Markdown Folders gave every file it published the time of the import, so those posts were listed as the newest. It now stores each file's own time in UTC, read as an uploaded Markdown file is with **Preserve imported dates**: its Bonumark `published_at`, otherwise its `stream_created_at`, otherwise its `date`, read on this site's clock unless it names an offset. A file that names no time is still published at the time of the import. A `date` that names a time, such as `2024-03-10T08:30:00-05:00` as static site generators write it, stopped the whole folder import with "Markdown import could not be completed."; it is now read like any other date. Posts imported before the upgrade keep the time they were imported until **Force re-import** refreshes them from their files. See [Importers](IMPORTERS.md#markdown-folders).
- **System Check names the folders Markdown Folders reads.** System Check listed `_bonumark_stream/content/import-markdown/` as the Markdown import folder, but Markdown Folders has always read `_bonumark_stream/content/drafts/`, `published/`, `pages/drafts/`, and `pages/published/`, so files placed where System Check pointed were never imported. System Check now names those four folders, warns when Markdown files are left in `import-markdown/`, and no longer reports that folder as runtime storage; the installer and upgrades no longer create it. An existing `import-markdown/` folder is left as it is: move any files in it into one of the four folders. The Markdown Folders screen names the folders too. See [Importers](IMPORTERS.md#markdown-folders).
- **Markdown with a byte order mark or in Latin-1 keeps its front matter.** A Markdown file saved with a UTF-8 byte order mark, as some Windows editors save it, lost its front matter without a word, whether uploaded to Import, placed in Markdown Folders, or inside a Bonumark export: it imported as "Untitled" with the front matter in its body, and in Markdown Folders two such files took the same slug, the second replacing the first. A file in Latin-1 (Windows-1252) lost its front matter the same way, and in Markdown Folders it stopped the whole folder import with "Markdown import could not be completed." The byte order mark is now removed. A file that is not UTF-8 is read as Windows-1252 and converted to UTF-8, and the import names it so you can check its accented letters. A file saved as UTF-16 or UTF-32, which was imported as unreadable text, is now refused with the reason. See [Importers](IMPORTERS.md#markdown-text).
- **Large WordPress, JSON, and Twitter/X files preview.** Import read each of these files whole to make its preview, so its memory grew with the file. With `memory_limit` at 128M, the preview of a 25 MB WordPress export took 85 MB, a 25 MB JSON file 64 MB, and a Twitter/X archive with 25 MB of tweets 104 MB. At 100 MB, the WordPress and JSON previews failed with HTTP 500 at the memory limit, and a Twitter/X archive with more than 32 MB of tweets was refused with "Tweet data files were found, but no tweet records could be read." These files are now read a piece at a time: on the same test the previews of 100 MB files took 12.9 MB (WordPress), 13.5 MB (JSON), and 1.7 MB (Twitter/X), the same as for 25 MB files, and every post imported once, in steps of at most 3.7 MB. A Bonumark export's media library details, `markdown/media.json`, were ignored without a word when they were larger than 8 MB, about 12,000 files or more, so such a library was restored without its original file names, descriptions, and captions. They are now read a piece at a time too. Other differences:
  - A WordPress post of about 1 MB or more stopped the whole WordPress import with "No WordPress export items were found in the XML file." Now only that post is skipped, and the preview names it and says it is too large to read.
  - `<item>` written inside a WordPress post's text no longer splits the post in two, and an export that declares an encoding other than UTF-8, such as ISO-8859-1, is converted to UTF-8.
  - A WordPress export that is not well-formed XML is read as text, item by item, as before.
  - When a JSON file's records are an object whose keys repeat, every record imports; before, only the last record under a repeated key was kept.
- **A stopped import leaves no media file without a record.** An import copies the photos and other media of each item into `media/` before it saves the item, and restores each media library file of a Bonumark export before it saves the file's record. A step stopped in between, by the host's time or memory limit or a crash, left the copied files in `media/` with no record, so Media did not list them and nothing removed them. On a test site, a Twitter/X import stopped after copying the first of a tweet's two photos left that photo in `media/`, and **Continue Import** copied it again, so `media/` held three photos for two; a Bonumark export's restore stopped after its first file left the file and its three responsive sizes. Each copy is now written to a private folder, `_bonumark_stream/import-staging/media-hold/`, and moved into `media/` once its record is saved. A copy whose record was saved before the step stopped is moved into place the next time Admin → Import or Admin → Upgrade opens or Scheduled Tasks runs; the others are removed a day later, with the other abandoned temporary files. On the same test, nothing was left in `media/` without a record, and **Continue Import** imported the tweet once with its two photos and restored each library file once, under its own name. A copy never replaces a file in `media/`.
- **A failed Profile export says why.** Edit Profile → **Download Profile ZIP** answered a failure with a blank page and HTTP 500, for example when `_bonumark_stream/tmp/profile-exports/` could not be created or the ZIP could not be written. The Profile page now opens with the reason, as the account page does for its own actions: Bonumark's own, such as "Could not prepare the Profile export folder.", or, for anything else, "The Profile export could not be completed. Try again or contact the site admin.", with the detail kept in the error log. A failure after the ZIP was started kept the part already written in `_bonumark_stream/tmp/profile-exports/` until the cleanup of abandoned temporary files removed it a day later; a failed export now leaves no file. A Profile export stopped while its ZIP was being written, for example when the server ended the request, left the temporary file the ZIP is written to, named after the ZIP with six more characters, such as `bonumark-profile-owner-20261203-021500.zip.a1b2c3`, until it was removed by hand. It is now removed with the other abandoned temporary files once nothing has changed in it for a day.
- **Changing your password keeps this browser remembered.** Changing your password on Account or Admin → Account, or resetting your own password in the account editor, forgot every remembered device, this browser's included, although each screen says this browser stays signed in. It now forgets the account's other remembered devices and keeps this browser's, as **Sign out all other devices** does. Resetting another account's password, or a password reset by email, still forgets all of that account's remembered devices.
- **Browser updates keep remembered devices.** A remembered device was tied to the browser's whole User-Agent, so every browser update signed it out. It is now tied to the browser family, such as Chrome, Firefox, or Safari, and the platform, such as Windows, macOS, iOS, or Android, without version numbers. Its cookie still does not sign in from another browser or platform. Devices remembered before the upgrade still sign in from the same browser and are tied the new way on their first use, so the upgrade signs nobody out. No migration is needed.
- **Old sign-in and resend attempts are removed.** The records of sign-in attempts and of verification email resends were kept forever. Each new attempt now removes those older than a day, as password reset attempts already were. Throttling is unchanged.
- **Pin and Unpin show their message where you used them.** Pin and Unpin on a post's page or on a search result showed no message there; it appeared later, on the next Admin page. The post's page and the search page now show it to the signed-in owner, as Home does.
- **Signing in returns to the Admin page you opened.** Opening an Admin page while signed out led to sign-in, and signing in always opened the Dashboard. It now opens the page you asked for. A form sent while signed out is not sent again, and signing in opens the Dashboard. Only a page on this site, inside its folder, is opened after sign-in.
- **Only the three newest upgrade backups are kept.** Each upgrade leaves a backup of the files it replaced in `_bonumark_stream/backups/upgrades/`, and none was ever removed. Finishing an upgrade, from Admin → Upgrade, the owner-run helper, or the manual migration workflow, now keeps the three newest backup folders and removes older ones, and says which it removed. The backup of the upgrade that just finished, and a backup that a pending recovery needs, are always kept. Only folders named the way the upgrader names them are counted; anything else in that folder is left alone. Copy any older backup you want to keep out of that folder before upgrading.
- **Exports are not backups.** Admin Help called Database and Full exports private backups, and the SQL file in those exports called itself a private backup. Help and the SQL file now say an export is not a backup: the SQL file is a reference copy of table contents without the table definitions, and Import never runs it. Keep server backups of the database and the site files for full recovery.
- **The Stream Posts API names the methods it serves.** `PUT`, `PATCH`, `DELETE`, and `OPTIONS` requests to `/api/v1/stream/posts` were refused with `Allow: POST`, although the resource also answers `GET` and `HEAD`. They are still refused, now with `Allow: GET, HEAD, POST`.
- **Web cron names the methods it serves.** A request to `/api/v1/cron` with a method other than `GET` or `POST`, such as `HEAD` or `DELETE`, was refused with `405 Method Not Allowed` and no `Allow` header. It is still refused, now with `Allow: GET, POST`.
- **Rate limits behind a reverse proxy.** Sign-in, comments, registration, verification and password reset emails, the Remote API, Likes, and mobile sharing count requests by the visitor's address. They now all read it in one place, from the connection to the web server. Behind a reverse proxy, CDN, or load balancer, that is the proxy's address, so every visitor shares one count. Such a site can give the web server the visitor's address with its real-IP setting (Nginx `real_ip`, Apache `mod_remoteip`), or list its proxies in the new `trusted_proxies` setting in `config.php`, which is empty by default. See [Behind a reverse proxy or load balancer](INSTALL.md#behind-a-reverse-proxy-or-load-balancer). A site that is not behind a proxy needs no change.
- **The like cookie is set only by liking.** Every public page view set the `bms_stream_like_key` cookie, kept for a year, so the site could show which posts that browser had liked. It is now set only when a visitor likes a post, and pages read it when it is there. Likes, like counts, and the posts a browser already liked are unchanged.
- **Pages set no cookie for visitors who are not signed in.** Every page view started a PHP session, set the session cookie (`bms_session_root`, or `bms_session_` and a hash for a site in a folder), and left a session file on the server, for visitors who were not signed in as well. Those visitors now get no session and no cookie on any page, Account and Admin sign-in included. A session starts when someone signs in or registers, and a browser that has the session cookie or a remembered-device cookie keeps its session as before. The sign-in, registration, password recovery, and Admin sign-in forms now carry a token signed with the site's `security_salt` instead of a session's. It is accepted for two hours, on its own form only, and not from a page on another site; a form left open longer is refused with "Invalid request token.", and reloading the page gives it a new token. Signed-in owners and commenters use their session's token on every form, as before. Pages are still sent with no-cache headers. A site whose `config.php` has no `security_salt` of at least 32 characters still starts a session for these forms; the installer writes a 64-character one.
- **X-Forwarded-Proto counts only from listed proxies.** A request counted as HTTPS when it carried `X-Forwarded-Proto: https`, from any address. That header now counts only from an address listed in `trusted_proxies` in `config.php`, and is ignored from any other. The web server's own `HTTPS` setting counts as before, so a site whose web server handles HTTPS itself needs no change. The like cookie now follows the same rule, so behind a listed proxy it is `Secure` as well; it used to be `Secure` only when the web server set `HTTPS`. A site behind a proxy or load balancer that ends HTTPS, where the web server does not set `HTTPS`, should list the proxy in `trusted_proxies`, or have the web server set `HTTPS`, when it upgrades. Until then, the session, remembered-device, and like cookies are not marked `Secure`, Likes and mobile sharing from the site's `https://` pages are refused, and **Admin → System Check** warns that HTTPS was not detected. Signing in still works. See [HTTPS behind a proxy](INSTALL.md#https-behind-a-proxy).
- **The password hash tool asks for the password.** `_bonumark_stream/tools/make-password-hash.php` took the password as a command-line argument. It now asks for it twice without showing it, or reads the first line of standard input, as in `printf '%s\n' "$PASSWORD" | php _bonumark_stream/tools/make-password-hash.php`, and refuses an argument.
- **Admin partials answer 403.** The `admin/_*.php` files that Admin pages include answered a direct request with an empty page. They now answer `403 Forbidden`: each file refuses a direct request itself, a new `admin/.htaccess` denies them, and the Nginx example has a matching `location` block for `/admin/`, which Nginx sites can copy from `docs/server/bonumark-stream-nginx.conf`; a site in a folder prefixes it with the folder, as it does the other deny locations. These rules cover the `admin/` folder only, so a file whose name starts with an underscore elsewhere on the site is not affected.
- **Guides name today's Admin locations.** Several guides named Admin locations from before the current navigation, such as Admin → Tools → Analytics and Admin → Settings → Scheduled Tasks. They now name Admin → Content → Analytics, Admin → System → Scheduled tasks, Admin → Settings → Reading, and Admin → Settings → Themes. [Scheduled Tasks](SCHEDULED-TASKS.md#what-scheduled-tasks-does-today) now lists every task the runner does, including the ActivityPub deliveries, which run only from server cron, web cron, or a manual run.
- **Titles and descriptions made from a post's text are made again (migration 0036).** Through v0.8.7, the title, search title, and meta description a save made from a Stream Post's text, and the meta description it made from a Page's text, lost the text after an HTML tag, the text after a `<` such as the one in `I <3 this`, and tag-like text in a code span (see **Titles, descriptions, and feeds keep the text after an HTML tag** above). Migration 0036 compares each of these stored values with what v0.8.7 makes from the post's current text. Where they are the same and the text now gives something else, it stores what saving the post now stores, so `Intro` becomes `Intro a tail`, and a post whose text began with a tag gets its words in place of a title such as `Media post from Nov 20, 2026`. A value you typed that is exactly what v0.8.7 made is treated the same way. Every other value stays: one you wrote, one an import brought, and one made from text that was edited after it was made. Slugs, dates, and the text do not change, no post is marked updated, and nothing is sent to ActivityPub followers. It then stores again whether the sitemap lists each post, so a post with media whose text begins with a tag is listed. On a test site with 15,000 posts, 1,813 of them affected, it took about 2 seconds through the owner-run helper and used about 10 MB with `memory_limit` at 128M. Posts in Trash and revisions keep what they stored, so a post restored from Trash keeps its title and description.
- **The installed-app colors default to black (migration 0035).** When the site is installed as an app, its theme color, used for the browser and title bar, was blue-gray `#111827`, and its background color, used for the splash screen and behind the icons generated from the Site Identity favicon, was `#0f172a`. Both now default to `#000000`, the Admin background. On an upgraded site, 0035 changes each stored color only while it still holds its old default, compared in any letter case; a color set to anything else stays, and a missing setting is not added. A generated icon's address now includes the background color, so browsers fetch the icons again, drawn on the new color. The bundled Bonumark icons, used when no favicon is set, are drawn on `#000000` too; only their background changed. Their addresses now change with them; see **Theme stylesheets and the bundled icons get a new address when they change** below.
- **The installer uses the Admin colors.** `install.php` drew its screens with the older warm grays and off-white of the legacy stylesheets. It now uses the same black, white, and neutral grays as the sign-in screen, at every step and on its error page.
- **The Visual pane uses the Admin font.** The editor's Visual mode and its Preview pane showed text in Georgia, a serif font. They now use the Admin's font.
- **Previews look like the live post.** An Admin preview of a Stream Post or Page loaded the whole Admin stylesheet into the theme's page, which turned the site header into a row that shrank the masthead and collapsed the footer to its text. A preview now loads only the styles of the Bonumark Preview bar, which looks as before, and the theme draws the page as it does at the post's address. A Stream Post preview also keeps the live page's `context-stream-single` body class, where it used to have `context-stream-preview` instead, so Midnight Ledger centers its masthead in the same 860px reading width. Previews add the `bonumark-preview-mode` and `is-preview-mode` classes to the live page's classes, as before. A custom theme that styled `context-stream-preview` can use `is-preview-mode` instead.
- **Midnight Ledger 1.9.7.** The Profile headline, featured item titles, and a hovered Profile panel link use the color `--ledger-text-strong`, which the theme never defined, so they took the color around them. Midnight Ledger now defines it as its text color, so they look the same, and its version is 1.9.7, so browsers fetch the stylesheet again. A custom theme copied from Midnight Ledger that uses `--ledger-text-strong` can define it the same way.
- **Midnight Ledger 1.9.8.** Its stylesheet and screenshot now exist once, in `assets/themes/default/assets/`, the folder browsers load them from. The second copies in `_bonumark_stream/themes/default/assets/`, which nothing read, are gone. Admin → Upgrade and the owner-run helper remove them and keep a copy in the upgrade backup's `_removed-software/` folder; after a manual upgrade they stay until you delete them, and `scripts/deployment-check.php` lists them as obsolete package files. The stylesheet also drops 12 rules no page can match and 157 declarations a later one always overrides in the browsers `docs/COMPATIBILITY.md` lists, and declares each of its tokens once, so it is 4,325 lines instead of 4,622. Every page looks as before.
- **Midnight Ledger 1.9.9.** A list nested in a list on a Page had a line's space above and below it, as a list between two paragraphs does. It now follows its item's text with the space between two items, as nested lists in Stream Posts already did, and its version is 1.9.9.
- **Editor panels use the Admin colors.** The Markdown text area, the Preview header, the media picker and its upload area, the keyboard shortcuts dialog, Screen Controls, a chosen place and the Add a place dialog in Location, and the autosave recovery banner used dark blue-gray, warm gray, and amber colors outside the Admin palette. They now use its black, white, and grays, and the autosave banner uses the warning color. The upload area's dashed border in the Page editor now matches the Stream Post editor's stronger gray, which stands out at 3:1 or more against the panel.
- **Six warnings are styled, and notes are titled Note.** A media item in trash, an image whose metadata could not be confirmed removed, an unavailable revision, a revision comparison with a missing side, and the two reasons an account cannot be deleted appeared as plain text. They now appear in the Admin's warning notice. Informational messages, such as "Nothing changed. Choose a bulk action first.", were titled "Item" and are now titled "Note".
- **The rest of the editor, media picker, Import, and Analytics use the Admin colors.** Twenty-four colors outside the Admin palette were still drawn. In the Stream Post editor, the save status was green when saved, blue while saving, and light red when an autosave failed; it is now white while saving and once saved, and red when an autosave fails, as in the Page editor. Focus Mode had a blue-black background and now uses the Admin background, as in the Page editor. The Visual pane drew quotation bars in warm gray and code on blue-black; they now use light gray and the panel gray. Videos and captioned media in the Visual pane had a blue-black background and a translucent white outline, and now use the Admin black and border. The warning under a published post's slug, shown once the slug is changed, was amber on an amber tint; it now uses the warning color for its border, the warning surface, and white text, as the autosave banner does. In the media picker, file badges, thumbnails, the line under the search tools, and the outline of a hovered or focused item used blue-black, warm gray, and translucent white; they now use the Admin's surfaces, border, and stronger gray. While a file is dragged over the Stream Post editor's upload area, the area turned blue-black with a warm outline; it now turns the raised gray with a light gray outline. The detail chips of an import preview had a blue-gray tint and now use the raised gray, the lines between Analytics rows use the Admin border, and the border of a warning pill, such as a media item's privacy status, uses the warning color.
- **Theme stylesheets and the bundled icons get a new address when they change.** Browsers keep stylesheets and images for a year under their address, and the service worker keeps them until the next Bonumark Stream version. A theme's stylesheet and screenshot were addressed by the theme's version, as in `theme.css?v=1.9.7`, so a stylesheet edited without a new theme version stayed stale for visitors who already had it. They are now addressed by a fingerprint of the file, as in `theme.css?h=0123456789abcdef`, which changes when the file changes, and only then. This holds for every theme, Midnight Ledger and any theme you install. The bundled Bonumark app icons, which the installed app and the Apple touch icon use when no Site Identity favicon is set, are addressed the same way, so browsers now fetch the icons drawn on black. Each visitor's browser fetches these files once more after the upgrade. Installed themes need no change. Fonts and images that a stylesheet loads itself keep their address; see [Theme asset versioning](THEMING.md#theme-asset-versioning).
- **`assets/stream.css` is removed.** This compatibility stylesheet only imported Midnight Ledger's stylesheet, no page linked it, and the service worker no longer stores it. Admin → Upgrade and the owner-run helper remove it and keep a copy in the upgrade backup's `_removed-software/` folder. After a manual upgrade it stays until you delete it, and `scripts/deployment-check.php` lists it as an obsolete package file. A page or stylesheet of your own that loads `assets/stream.css` should load the theme's stylesheet instead.
- **Visitors' browsers no longer store the Admin's files.** With **Enable installable app metadata** on in Admin → Settings → Reading, the service worker that each visitor's browser installs downloaded and stored the Admin's 12 stylesheets and 3 scripts, about 540 KB before compression, which only the Admin uses. It now stores only the files public pages load: the site stylesheet and the public scripts. In your own browser, an Admin file is stored the first time an Admin screen uses it, as other files already were. A browser that stored the Admin files before the upgrade drops them when it picks up the upgraded version, which replaces its stored files. The Admin's Local Places script likewise loads only on Local Places and the place editor, which use it, instead of on every Admin screen.
- **Large exports and imports run from one click.** Export and Import work through a large export or import in steps of about ten seconds, and each step took a click on **Continue Export** or **Continue Import**: 8 clicks for a 5,000-post export, and up to 24 for an import of 20,000 items. With JavaScript on, one click now runs every step. The status line above the buttons, which screen readers announce, shows how far each step has come. An export then downloads, and an import opens Content, or its preview's list of items that were not imported, with one message for all its steps, such as how many scheduled items were imported as drafts. **Pause** lets the running step finish and sends no other; **Continue Export** or **Continue Import** goes on from there. A step that fails stops the run and shows why, with **Continue Export** or **Continue Import** when the step can be tried again. If you leave Export before the download starts, the finished export waits there for an hour with **Download Export**. An import with a **Batch size** above 0 still takes one click per batch, and without JavaScript each step still takes one click, as before.
- **The media picker takes focus when it opens.** Each **Add Media** button of the Stream Post and Page editors, and **Add Gallery Photo** and **Insert Media in Post**, opened the media picker but left keyboard focus on the button behind it. Focus now moves to the picker's selected tab: **Upload Files**, or **Media Library** when that tab was open last. Tab moves on through the picker, and a screen reader starts there. Escape and **Close** give focus back to the button that opened it, as before.

## Upgrade paths

Bonumark has two first-class ZIP upgrade paths when the environment supports them.

### Admin ZIP upgrade

Use **Admin → Upgrade** when the web/PHP process can safely replace package-managed application files. The package is validated before software replacement begins, owner/runtime data is preserved, a private software backup is created, obsolete package-managed files are handled deliberately, and migrations use Bonumark's migration ledger and recovery model.

A locked-down application tree is not a broken Bonumark installation. Do not make the entire application tree writable merely to enable the Admin updater.

### Owner-run CLI upgrade

On a locked-down server with shell access, run the upgrade as the operating-system account that owns/deploys the Bonumark application tree:

```sh
php scripts/deploy-update.php --check /path/to/bonumark-stream-v0.8.3.zip
php scripts/deploy-update.php /path/to/bonumark-stream-v0.8.3.zip
```

The owner-run helper uses the same core upgrade engine as Admin → Upgrade. It does not invoke `sudo`, install a privileged daemon, use setuid behavior, or give the web/PHP process additional filesystem rights.

### First transition from an older locked-down release

Bonumark v0.6.0 did not yet contain `scripts/deploy-update.php`. To move a locked-down v0.6.0 installation to a later version without performing a full manual overlay first, extract the target package outside the live site and run the helper from that extracted release while targeting the live installation:

```sh
php scripts/deploy-update.php --site-root=/path/to/live/bonumark --check /path/to/bonumark-stream-v0.8.3.zip
php scripts/deploy-update.php --site-root=/path/to/live/bonumark /path/to/bonumark-stream-v0.8.3.zip
```

After the upgrade succeeds, the helper exists inside the live installation for future owner-run upgrades.

### No-shell fallback

When PHP cannot replace the application code and shell access is unavailable, use the documented manual/hosting-layer workflow in [`server/MANUAL-DEPLOYMENT.md`](server/MANUAL-DEPLOYMENT.md). Preserve Bonumark owner/runtime data and complete the documented deployment and migration checks before treating the upgrade as finished.

## v0.8.3 - Timestamp Correction Hotfix

**Publicly released November 4, 2026.** The examples above identify the official release package. Adds no database migration. A healthy public v0.8.2 installation already through migration 0028 has no new migration to run.

Use the existing Admin ZIP or owner-run workflow with a verified backup. Package validation and newer-version enforcement remain mandatory. Preserve configuration, installed lock, posts/Pages, accounts, media/uploads, settings, custom themes, ActivityPub identity and state, and the migration ledger. Pre-migration rollback and forward-only migration recovery are unchanged.

The correction changes interpretation at RSS and sitemap output, not stored timestamps. Retain the existing `stream_published_at_utc_cutover` setting. Do not rewrite historical dates, alter timezone settings, reset scheduled posts, or reset federation state as part of the upgrade. RSS uses the public publication instant, including the scheduled instant when applicable. Sitemap modification dates continue to prioritize `updated_at`; they are not forced to equal RSS publication dates after an edit.

After upgrading, check package integrity and pending migrations, compare RSS dates to public post timestamps, and check sitemap modification dates independently. Publishing and scheduled-post behavior should remain unchanged. See the [v0.8.3 release notes](releases/v0.8.3.md).

## v0.8.2 - Core Interaction and Reliability Pass

**Publicly released September 26, 2026.** Adds no database migration. A healthy public v0.8.1 installation already through migration 0028 has no new migration to run.

Back up the database and complete site files, validate the official v0.8.2 ZIP with the Admin or owner-run package precheck, then use the existing upgrade workflow. The upgrade preserves configuration, installed lock, accounts, posts/Pages, media/uploads, settings, custom themes, ActivityPub identity and signing keys, relationships, publication history, and the migration ledger. Do not reset federation state or rotate a healthy key as part of this upgrade.

After upgrading, run the deployment check and Admin > System Check. Confirm zero pending migrations, package integrity, normal publishing/editing/media, and the existing federation identity and queue. Public Comment and Like totals now include eligible current-generation remote interactions; Undo/removal and moderation update those totals. Owner federated replies stay out of the ordinary main Stream while retaining their permalink and conversation context.

Composer failures retain editable input, with selected files retained during asynchronous failures; a full page navigation still requires file reselection. Uncertain saves block blind retry to protect against duplicate posts. Media descriptions have an explicit 255-Unicode-character limit; correct rejected input rather than silently truncating it.

See the [v0.8.2 release notes](releases/v0.8.2.md) for the remaining presentation, accessibility, and verification details.

## v0.8.1 - ActivityPub Product Acceptance Corrections

v0.8.1 was publicly released on September 6, 2026 after final ActivityPub product acceptance. The historical v0.8.0 ZIP remains immutable and is not the final candidate. No new migration was introduced by the product/UI corrections or release finalization.

Compared with public v0.7.2, v0.8.1 adds optional, disabled-by-default ActivityPub federation around the existing single-owner Bonumark publishing system. Normal local publishing remains authoritative. Federation adds discovery, follower relationships, generation-aware publication delivery, inbound interactions, owner participation, private Following, moderation, security, and operational lifecycle controls.

### Before upgrading

1. Back up the database.
2. Back up the complete site files, especially `_bonumark_stream/config.php`, `installed.lock`, media/uploads, imports, exports, runtime storage, and custom themes.
3. Confirm the ZIP is named `bonumark-stream-v0.8.1.zip` and passes the Admin or owner-run package precheck.
4. Do not interrupt package replacement or migrations.
5. After the upgrade, run `php scripts/deployment-check.php` and open **Admin > System Check**.

### Database changes

Upgrading from public v0.7.2 applies the eleven sequential migrations already included in the historical v0.8.0 RC. An accepted RC installation already through `0028` has no new migration to apply:

- `0018_activitypub_foundation.php`
- `0019_activitypub_observed_events.php`
- `0020_activitypub_inbox_followers.php`
- `0021_durable_post_identity.php`
- `0022_activitypub_publication_delivery.php`
- `0023_activitypub_permalink_aliases.php`
- `0024_activitypub_publication_generations.php`
- `0025_activitypub_remote_interactions.php`
- `0026_activitypub_owner_participation.php`
- `0027_activitypub_actor_retirement.php`
- `0028_activitypub_remote_actor_lifecycle.php`

These migrations create ActivityPub keys, object and publication history, queued delivery, remote actor cache, follower and Following relationships, inbound and owner interaction state, blocks, actor retirement, and remote lifecycle state. Migration `0021` also formalizes durable local post identity so reversible post transitions keep the same database post ID.

The migrations do not rewrite existing post bodies or replace existing posts, Pages, profiles, comments, local Likes, media, themes, imports, exports, runtime files, accounts, settings, analytics, API state, or other owner data. Package replacement continues to preserve configuration, installed state, media/uploads, backups, imports, content versions, runtime data, and custom themes.

### ActivityPub state after upgrade

ActivityPub remains disabled after a normal upgrade unless it was already explicitly enabled on a prerelease test installation. With ActivityPub disabled, publication transitions do not create federation delivery work and federation routes remain unavailable.

An existing prerelease ActivityPub test installation retains its federation settings and ActivityPub database state through the package upgrade. Before resuming delivery, confirm signing-key health, cron health, the canonical actor URL, queue state, and every ActivityPub item in **Admin > System Check**.

Do not reset or reuse a permanently retired actor identity. Permanent Actor Delete remains irreversible.

### After upgrading

- Confirm `php scripts/run-migrations.php --check` reports zero pending migrations.
- Confirm existing posts, Pages, profiles, comments, Likes, media, custom themes, imports, exports, and settings remain present.
- Verify the public Stream, a single post, the owner Profile, comments, local Likes, media, theme rendering, scheduled tasks, and the Remote Posting API as applicable.
- Leave ActivityPub disabled unless the site satisfies the root-level HTTPS, WebFinger, OpenSSL, cURL, private-storage, header-forwarding, and cron requirements.
- If enabling ActivityPub, provision or verify the signing key before enabling delivery.
- Use pause or delivery suspension for reversible maintenance. Permanent federation deactivation retires the actor URI forever and cannot currently be reversed.

See [ActivityPub in Bonumark Stream](ACTIVITYPUB.md) and the [v0.8.1 release notes](releases/v0.8.1.md) for the complete owner and operator guidance.

## v0.7.2 - Hosting Portability & Upgrade Workflow

v0.7.2 is the intended public release after v0.6.0. It supersedes the unreleased v0.7.0 and v0.7.1 candidates while keeping the same runtime milestone: locked-down hosting support, owner-run upgrades, shared upgrade/recovery logic, deployment verification, and explicit database compatibility.

The v0.7.2 candidate also corrects release verification. The compatibility matrix now tests from a clean tracked source tree, keeps the Remote Stream Posts API route aligned with the release manifest, and validates database behavior through two distinct real-database paths: the current fresh-install schema and a historical v0.4.x baseline followed by the migrations that actually come after that baseline.

### Database impact

v0.7.2 adds **no new database migration compared with v0.6.0**. The migration directory still ends at `0017_profile_photos.php`. Installations older than v0.6.0 may still have earlier pending migrations when moving directly to v0.7.2.

### Upgrade path

Use the same Admin ZIP or owner-run CLI upgrade path described above. Back up the database and site files before a production upgrade, confirm the ZIP is the expected v0.7.2 package, review Admin → System Check, and verify the public site plus owner data after the upgrade.

## v0.6.0 - Profiles & Theme Architecture 2.0

v0.6.0 is the next public release after v0.5.77. The built-in upgrader supports v0.4.0 and newer, including a direct upgrade from v0.5.77.

### Before upgrading

1. Back up the database.
2. Back up the complete site files, especially `_bonumark_stream/config.php`, uploads/media, and custom themes.
3. Confirm the Admin > Upgrade screen reports the package as valid before running the upgrade.
4. Do not interrupt the upgrade while package replacement or migrations are running.

### Database changes from v0.5.77

The v0.6.0 package adds three Profile migrations:

- `0015_profile_identity_foundation.php` creates `user_profiles` and seeds existing users with empty Profile records.
- `0016_profile_featured_work.php` adds Featured Work storage.
- `0017_profile_photos.php` adds Profile photo-gallery storage.

Existing Stream Posts, Pages, comments, media records, analytics, API records, scheduled-task history, Local Places, and settings are not rewritten by these migrations.

### Theme compatibility

Theme Architecture 2.0 is additive. Existing CSS-only themes remain valid and continue through the fixed legacy composition for surfaces they do not declare. Layout-aware themes may opt into Layout Schema 1 for Profile, Stream Card, Site Header, and Home.

Custom installed themes remain owner data and are preserved by the upgrader. The package manages only the bundled Midnight Ledger theme and explicitly identified retired bundled proof themes.

### After upgrading

- Open the public stream and a single Stream Post.
- Open the public Profile and Profile editor.
- Open Admin > Appearance and confirm Theme Health for the active theme.
- Confirm comments, likes, media, and the Stream composer work normally.
- If the Remote Posting API is enabled, confirm Admin > Remote Posting and the status endpoint.
- Review Admin > System Check if the host changed PHP extensions or image-processing support.

### Detailed development notes

The sections below preserve internal v0.5.x development-build upgrade notes for maintainers and regression traceability. Normal site owners upgrading to v0.6.0 do not need to work through them individually.

## v0.5.120 - Profile Modern Image Delivery Pass

v0.5.120 makes no database changes and stays scoped to Profile image delivery. Profile cover and gallery images now prefer Profile-only WebP `<picture>` sources when the server can encode WebP, while retaining the v0.5.119 responsive JPEG/PNG/WebP fallback `srcset`. The Profile cover receives an explicit responsive `<link rel="preload" as="image">` in the document head plus eager high fetch priority, and below-fold Profile photos remain lazy with low fetch priority. New uploads generate the modern Profile derivatives at upload time; upgraded installs can create missing modern derivatives from the already-bounded Profile fallback images when supported. Original uploads remain untouched. Stream/Home media rendering, Midnight Ledger layout JSON, Profile composition, Theme Architecture 2.0, publishing, comments, likes, routes, APIs, and database schema are unchanged.

## v0.5.119 - Profile Image Delivery Optimization Pass

v0.5.119 makes no database changes and does not alter Declarative Layout Schema 1 or the finished Midnight Ledger Profile composition. Core Profile media delivery now exposes verified cover derivatives directly even though Profile covers are stored outside the normal Media Library record path, keeps the cover eager with `fetchpriority="high"`, adds 240px and 360px Profile-photo derivatives for smaller gallery slots, and uses `sizes="auto"` for lazy gallery images with safe fallback lengths. Existing Profile covers and photos may generate a small bounded set of missing responsive derivatives the first time they are rendered after upgrade when a server-side image resize engine is available. Original uploads remain untouched.

## v0.5.118 - Midnight Ledger Profile Content Resilience Pass

v0.5.118 makes no database changes and does not alter Declarative Layout Schema 1. Midnight Ledger recomposes only its Profile layout: About and the flexible Now/Interests/Links/Details rail share the upper desktop row, while Featured and Photos begin below whichever upper column is taller and span the full 1040px identity canvas. The mobile order remains predictable as About, Featured, Photos, then supporting information. Link pills continue to wrap naturally, longer Now text grows the rail, and the wider Photos section uses a responsive count-aware desktop grid. Header, Home, Stream Card, publishing, comments, likes, permissions, routes, media behavior, APIs, metadata, and core application behavior are unchanged.


## v0.5.117 - Midnight Ledger Profile Banner Alignment Pass

v0.5.117 makes no database changes and does not alter Declarative Layout Schema 1. Midnight Ledger keeps the same four declarative layouts while explicitly aligning the Profile cover wrapper, panel, and image to the centered 1040px identity canvas. The cover image crop is explicitly centered, and the older 980px Profile shell limit in the theme stylesheet is normalized to the current 1040px canvas. Header, Home, Stream Card, Profile component order, publishing, comments, likes, permissions, routes, media processing, APIs, metadata, and core application behavior are unchanged.

## v0.5.116 - Midnight Ledger Canvas Alignment Pass

v0.5.116 makes no database changes and does not alter any Declarative Layout Schema 1 contract. Midnight Ledger keeps the same Site Header composition but aligns the masthead to the intentional content canvas of the active public surface: Home, single Stream posts, Stream archives, and search use the focused 860px reading canvas, while Profile uses the wider 1040px identity canvas. On small screens both continue to collapse naturally to the viewport. All four Midnight Ledger layout JSON files, core templates, publishing behavior, comments, likes, permissions, routes, media processing, APIs, and metadata remain unchanged.

## v0.5.115 - Midnight Ledger Responsive Polish Pass

v0.5.115 makes no database changes and does not alter the four-surface Layout Schema 1 contract. It keeps Midnight Ledger fully declarative while polishing responsive behavior: the masthead uses a compact one-line title through common medium phone/tablet widths when space permits, single-post body text is restrained in that same range, mobile comment textareas use an explicit compact default height, and the post-to-comments transition is tightened. Profile, Home, Stream Card, and Site Header layout JSON are unchanged. Publishing, comments logic, likes, permissions, routes, media processing, APIs, metadata, and core application behavior are unchanged.


## v0.5.114 - Midnight Ledger Home Composition Pass

v0.5.114 makes no database changes. Midnight Ledger moves `home` onto Layout Schema 1 using the existing core `home.notices`, `home.composer`, `home.pinned-posts`, `home.feed`, and `home.pagination` components. The theme keeps a single-column publish-first workflow, then the normal pinned/feed/pagination timeline. This completes Midnight Ledger declarative adoption across Profile, Stream Card, Site Header, and Home. The pass also refines medium-width masthead title wrapping and tightens the single-post-to-comments transition. Publishing, comments logic, likes, permissions, routes, media processing, APIs, metadata, and core application behavior are unchanged.

## v0.5.113 - Midnight Ledger Stream & Mobile Refinement Pass

v0.5.113 makes no database changes. Midnight Ledger moves `site-header` onto Layout Schema 1 using only the core site identity, Menu toggle, and primary navigation components; the old theme-specific Live microblog and published-post-count controls are removed from Midnight Ledger. The pass also compacts link previews on mobile, reduces per-post action chrome, flattens the comments region into the single-post reading flow, and tightens small-screen typography and spacing. Profile and Stream Card remain declarative, while Home remains on the legacy composition path. Application behavior, publishing, comments logic, likes, permissions, routes, media processing, APIs, and metadata are unchanged.

## v0.5.112 - Midnight Ledger Visual Foundation Pass

v0.5.112 makes no database changes. It begins the intentional redesign of the single bundled Midnight Ledger theme. Profile remains on Layout Schema 1 but now uses a more deliberate cover/identity/content-grid composition, while Stream Card keeps the same core component order with a refined visual system. Header and Home remain on their existing legacy composition paths in this pass. The upgrade changes only presentation/layout JSON, theme CSS, release metadata, and regression coverage; publishing, comments, likes, permissions, routes, media, APIs, metadata, and application behavior remain unchanged.

## v0.5.111 Midnight Ledger Declarative Baseline Pass

v0.5.111 keeps Midnight Ledger as the only bundled/default theme and converts only its `profile` and `stream-card` surfaces to validated Layout Schema 1 composition. `site-header` and `home` remain on the legacy renderer in this release. No database migration or owner-data transformation is required. Existing third-party themes remain unchanged.

## v0.5.110 - Theme Consolidation Pass

v0.5.110 makes no database changes and keeps all four Theme Architecture 2.0 Schema 1 surfaces intact. Midnight Ledger becomes the only bundled/default theme. Editorial Profile and Split Profile are removed from the installable theme collection and retained only as internal regression fixtures. During an upgrade, Bonumark removes old Editorial/Split copies only when their installed `theme.json` explicitly identifies them as Bonumark bundled proof themes; a custom or user-replaced theme with the same slug is preserved. If a removed proof theme had been selected previously, normal active-theme resolution safely falls back to Midnight Ledger. Third-party CSS-only and declarative themes remain supported.

## v0.5.109 - Site Composition Proof & Hardening Pass

v0.5.109 makes no database changes and adds no new declarative surface. It hardens and accepts the existing Schema 1 `profile`, `stream-card`, `site-header`, and `home` stack as one composition system. Editorial Profile and Split Profile advance to theme version 1.3.1 with Header/Home containment rules for narrow widths and long content, while Midnight Ledger remains on the fixed legacy fallback for all four surfaces. The package also adds an integrated nested-composition regression and a dedicated `docs/DECLARATIVE-LAYOUTS.md` theme-author contract.

## v0.5.108 - Declarative Home Composition Pass

v0.5.108 makes no database changes. It enables `home` as the fourth Schema 1 declarative surface using the five core-owned Home components established in v0.5.107: notices, atomic composer, pinned posts, feed/empty state, and pagination. The document shell and `<main>` remain core-owned, each post still renders through `stream-card`, and themes without `layouts.home` continue through the complete fixed legacy Home arrangement unchanged. Editorial Profile and Split Profile now provide different Home compositions and are bumped to theme version 1.3.0.


## v0.5.107 - Home Composition Foundation Pass

v0.5.107 makes no database changes and does not enable declarative Home composition yet. It separates the current Home rendering preparation into notices, composer, pinned posts, normal feed/empty state, and pagination boundaries and registers five core-owned Home components. The existing `home.php` layout remains unchanged and still consumes the reconstructed legacy `items_html` output. Themes that attempt to declare `layouts.home` are rejected in this release. The Stream composer remains atomic, and Home post rendering continues to reuse the existing `stream-card` surface.

## v0.5.106 - Declarative Site Header Composition Pass

v0.5.106 makes no database changes. It enables `site-header` as the third Schema 1 declarative surface while keeping the outer semantic public Header shell, site-title heading choice, navigation data/URLs, account-state decisions, menu behavior, and accessibility in core. Themes may arrange only the four registered Site Header components through private validated JSON. Themes without `layouts.site-header`, including Midnight Ledger, continue through the complete fixed Header composition unchanged. Editorial Profile and Split Profile now provide different Header compositions as bundled proof themes and are bumped to theme version 1.2.0.

## v0.5.105 - Site Header Component Foundation Pass

v0.5.105 makes no database changes and does not enable declarative Site Header composition yet. It extracts the stable public Header concepts into four core-owned components: `site-header.site-identity`, `site-header.primary-navigation`, optional `site-header.menu-toggle`, and optional `site-header.stream-count`. The existing `header.php` composition remains the active renderer for all themes in this release. Core continues to own navigation records, URLs, active state, authenticated account decisions, menu behavior, heading semantics, accessibility, and application logic. Static Site Export now suppresses session-specific account destinations while generating the export artifact so an authenticated admin session is not baked into exported navigation.


## v0.5.104 - Runtime Diagnostic Cleanup Pass

v0.5.104 makes no database changes. It removes the temporary user-facing PHP Runtime Cache diagnostic that was introduced while investigating the link-preview title bug. Bonumark still handles PHP runtime cache reliability automatically during admin ZIP upgrades by invalidating replaced PHP files when supported and requesting an OPcache reset after software replacement completes. The v0.5.102 Fragment SEO Boundary Fix and its regression coverage remain intact.

## v0.5.103 - Link Preview Metadata Integrity Pass

v0.5.103 makes no database changes. It hardens external link-preview metadata when a fetched remote title incorrectly contains the local Bonumark Stream site name as its suffix even though the remote page reports a different site name. The shared preview sanitizer now replaces only that suspicious local suffix with the remote site name, leaves unrelated titles alone, corrects future composer previews before storage, and also normalizes already-saved preview metadata at render time.

## v0.5.96 - Dual Stream Card Layout Proof Pass

v0.5.96 makes no database changes. It extends the bundled Editorial Profile and Split Profile proof themes to the Schema 1 `stream-card` surface. Editorial Profile renders post body/media/link preview first and collects avatar, author/date, location, and actions into a byline footer. Split Profile renders a desktop author/meta/action rail beside the main post body/media/link preview column, then collapses to a safe one-column mobile flow. Both use the same seven core-owned Stream Card components and the same prepared card data. Layout JSON remains private, theme CSS remains presentation-only, and the core article shell, Quick edit, likes, comments, Post Options, pin/trash/editor actions, CSRF, accessibility, routing, and static/dynamic shared rendering remain core-controlled. Midnight Ledger continues on the fixed legacy Stream Card composition.

## v0.5.95 - Declarative Stream Card Composition Pass

v0.5.95 makes no database changes. It enables `stream-card` as the second Schema 1 declarative surface and allows a theme to arrange the seven v0.5.94 core-owned Stream Card components through private `layouts/stream-card.json`. Bonumark Stream still owns the outer article, prepared card data, Quick edit, likes, comments, pin/trash/editor actions, CSRF, accessibility and interaction hooks. Themes that do not declare a Stream Card layout continue through the exact fixed `stream-card-inner` / `stream-card-main` composition, and the three bundled themes remain on that legacy card composition in this pass. Dynamic rendering and Static Site Export continue to share the same card renderer, so a future theme that declares Stream Card composition uses the same composition system in both paths.


## v0.5.94 - Stream Card Component Extraction Pass

v0.5.94 makes no database changes and does not enable declarative Stream Card composition. It extracts the current Stream card interior into seven core-owned component files for avatar, header, body/Quick edit, location, link preview, media, and actions while preserving the existing article/inner/main shell and all prepared renderer data, permissions, interaction hooks, and markup behavior. `stream-card` is registered as a core component family but remains outside the supported declarative surface list, so existing themes and Stream output continue through the fixed legacy card composition unchanged.


## v0.5.93 - Declarative Profile Responsive Hardening Pass

v0.5.93 makes no database changes. It hardens the two bundled Declarative Layout Profile proof themes after real-device desktop/mobile testing exposed horizontal clipping in Editorial Profile. Declarative Profile wrappers now include explicit `min-width: 0` and text-containment rules, Editorial Profile uses viewport-safe calculated widths instead of relying on grid stretch plus side margins, and an additional small-phone breakpoint protects the identity and narrative flow. Editorial Profile and Split Profile both advance to theme version 1.0.1 so the corrected CSS receives a new theme-owned cache revision. Profile data, the Schema 1 layout contract, core Profile component markup, Midnight Ledger, legacy rendering, and Stream cards are unchanged.

## v0.5.92 - Dual Profile Layout Proof Pass

v0.5.92 makes no database changes. It adds two protected bundled Declarative Layout proof themes, Editorial Profile and Split Profile, that render identical prepared Profile data through the same ten core-owned components but materially different Schema 1 compositions. Both include explicit responsive CSS for mobile collapse. Midnight Ledger remains on the Legacy Core Renderer, and existing user-installed themes are not rewritten or migrated.

## v0.5.91 - Declarative Profile Composition Pass

v0.5.91 makes no database changes. It enables validated Schema 1 declarative composition for the public Profile interior when a theme explicitly declares `layouts.profile`, while preserving the complete fixed Profile composition for legacy CSS-only themes. Core continues to render all ten Profile components and own data, semantics, accessibility, behavior, security, routes, and application actions.

## v0.5.90 - Profile Component Extraction Pass

v0.5.90 makes no database changes and does not yet enable declarative Profile composition. It extracts the current Profile interior into ten core-owned component files and maps those components through the Theme Architecture 2.0 registry while preserving the existing Profile order, hero wrapper, markup behavior, renderer path, and legacy theme compatibility.

## v0.5.89 - Declarative Theme Integration Pass

v0.5.89 makes no database changes and leaves public Profile composition on the existing renderer. It integrates the v0.5.88 Declarative Layout Themes foundation with theme installation, activation-time Theme Health validation, Theme Manager reporting, and theme-version asset cache revisions.

Layout-aware theme updates may now include explicitly declared private `layouts/*.json` files. The upgrader does not migrate or rewrite existing themes. Legacy CSS-only themes that omit `layout_schema` and `layouts` remain valid and continue through the Legacy Core Renderer.

## v0.5.88 - Declarative Layout Foundation Pass

v0.5.88 makes no database changes and does not change public rendering. It establishes the first inert Theme Architecture 2.0 layer: optional `layout_schema` and `layouts` manifest fields, a core-owned Profile component registry, private `layouts/*.json` path rules, strict `group` and `component` node validation, node/depth limits, required component cardinality, and rejection of unknown properties or unregistered components.

Existing CSS-only themes remain valid without adding any layout fields and continue through the existing default core renderer. The bundled Midnight Ledger theme remains a legacy CSS-only theme in this pass. Theme installer copying, Theme Manager layout reporting, Profile component extraction, and declarative Profile composition are intentionally deferred to later passes so the new contract can be validated before it affects output.

## v0.5.87 - Profile Gallery Pass

v0.5.87 adds `profile_photos_json` to the existing `user_profiles` table. Existing Profiles begin with no Profile photos, and no posts, Pages, post media, Media Library records, links, Featured Work, metadata, accounts, themes, settings, credentials, or existing Profile media are rewritten.

Profile owners may upload and order up to four JPG, PNG, or WebP photos with optional alt text and captions. The files live under the dedicated `media/profile-photos/{user}/` path, use Bonumark's existing image validation, configured media upload limit, privacy cleaning, and responsive derivative generation, and remain independent from Stream publishing and the Media Library. Removing or replacing a Profile photo cleans up its original file and generated variants. Profile exports now include original Profile photos and their portable metadata.

## v0.5.86 - Profile Portability Pass

v0.5.86 makes no schema changes. It adds an owner-controlled Profile ZIP export to the existing Profile editor and a dedicated CSRF-protected download endpoint. The package contains structured `profile.json`, readable `profile.md`, and original local Profile media when available. It exports identity, links, interests, Featured Work references, visibility, and optional-public-detail preferences while excluding email, credentials, roles, activity counts, security records, post/comment contents, API data, generated image variants, and theme presentation state. Existing Profiles, metadata, featured items, posts, Pages, media, accounts, themes, settings, and credentials are preserved.

## v0.5.85 - Profile Identity Metadata Pass

v0.5.85 makes no schema changes. It keeps the accepted Profile identity, Featured Work, editor, Stream, and theme presentation unchanged while adding Profile-specific search/share metadata, cover/avatar social images, ProfilePage/Person structured data, base-path-safe canonical Profile URLs, sitemap Profile last-modified handling, and public Stream article-author Profile references. Private Profiles remain excluded from public sitemap output and structured identity data, and owner/admin views of private Profiles receive `noindex,nofollow`. Existing Profiles, featured items, posts, Pages, media, accounts, themes, settings, and credentials are preserved.

## v0.5.84 - Profile Featured Polish and Empty Stream Layout Fix

v0.5.84 makes no schema changes. It keeps v0.5.83 Featured Work data and Profile behavior intact while polishing the bundled Midnight Ledger theme and correcting short public-page layout. The outer public flex wrapper now top-aligns the site grid so empty or short pages do not distribute grid rows across the viewport height. Featured cards also handle one-to-four item sets and long text more cleanly. Existing Profiles, featured items, posts, Pages, media, accounts, themes, settings, and credentials are preserved.

## v0.5.83 - Profile Featured Work Pass

v0.5.83 adds `featured_items_json` to the existing `user_profiles` table. The migration does not move or rewrite existing Profile identity, posts, Pages, media, accounts, links, interests, settings, themes, or credentials. Existing Profiles simply begin with no featured work selected.

Featured work is deliberate curation only. A Profile owner may save up to four references to published Stream posts, published Pages, or validated external URLs. No recent posts are added automatically, no per-profile Stream or feed is created, and an internal item disappears from the public Featured section if its referenced content is no longer published.

## v0.5.82 - Profile Foundation Cleanup Pass

v0.5.82 makes no schema changes. It keeps the Profile Identity Foundation data model, routes, and public Profile unchanged while finishing the tested editor cleanup: saved Profiles show only saved link rows, empty Profiles keep one first-link starter row, Add Link does not duplicate an untouched starter row, image-removal actions are visually contained, and the About editor opens at a more practical height. Existing Profile identity data, media, accounts, posts, comments, themes, settings, and credentials are preserved.

## v0.5.81 - Profile Foundation Editor Polish Pass

v0.5.81 makes no schema changes. It keeps the v0.5.80 Profile Identity Foundation data model and routes intact while polishing the Profile editor: compact link rows with Add Link and Remove controls, Profile visibility and optional details grouped under Profile settings, improved image controls, and corrected checkbox alignment. Existing Profile identity data, media, accounts, posts, comments, themes, settings, and credentials are preserved.

## v0.5.80 - Profile Identity Foundation Pass

v0.5.80 adds the `user_profiles` identity table. The migration creates one row for each existing account and carries the existing ordered social-link JSON forward as the starting flexible Profile links. Existing usernames, display names, short bios, websites, visibility, avatars, posts, comments, media, themes, settings, and account credentials remain in place.

The public Profile now uses the unique username as its canonical route. Old numeric `profile.php?id=` links remain readable as a compatibility fallback, but display names are not routing identifiers. No per-profile Stream route, feed, or duplicate publishing surface is added.

Profile presentation remains theme-owned. Core supplies semantic Profile data and markup, while the bundled Midnight Ledger theme styles the new sections. The migration adds no Profile layout or Profile accent setting to core.

## v0.5.79 - Upgrade Protected Data Layout Hotfix

v0.5.79 changes no upgrade behavior or database schema. It corrects the desktop presentation of the Upgrade page's protected-data explanation so its labels and values remain readable inside the narrow operations rail. Existing config, database records, posts, pages, drafts, revisions, comments, users, media, uploads, custom themes, settings, analytics, API tokens, scheduled tasks, cron history, Local Places, and all other owner data are unchanged.


## v0.5.78 - Admin UI Contract

v0.5.78 changes no application behavior or database schema. It adds `docs/ADMIN-UI-GUIDELINES.md` as the repository-level contract for future Admin work, links the standard from `README.md` and `CONTRIBUTING.md`, and adds smoke-test coverage for the documentation boundary. Existing config, database records, posts, pages, drafts, revisions, comments, users, media, uploads, custom themes, settings, analytics, API tokens, scheduled tasks, cron history, Local Places, and all other owner data are unchanged.


## v0.5.77 - GitHub README Cleanup

v0.5.77 changes no application behavior or database schema. It restores the root README as a product-first GitHub landing page, removes embedded release-by-release notes from the README, and directs readers to `CHANGELOG.md` for complete release history. Existing config, database records, posts, pages, drafts, revisions, comments, users, media, uploads, custom themes, settings, analytics, API tokens, scheduled tasks, cron history, Local Places, and all other owner data are unchanged.

## v0.5.76 - Public Release Hardening Pass

v0.5.76 changes no database schema. It prevents the upgrader from duplicating the live `media/` directory into every private upgrade backup when the package contains `media/.gitkeep`, keeps media and uploads preserved in place, completes top-level obsolete-file cleanup coverage for `CHANGELOG.md` and `analytics.php`, and aligns public release documentation. Existing config, database records, posts, pages, drafts, revisions, comments, users, media, uploads, custom themes, settings, analytics, API tokens, scheduled tasks, cron history, Local Places, and all other owner data are preserved.

## v0.5.75 - Legacy Admin CSS Consolidation Pass 3

v0.5.75 removes 104 superseded declarations and 14 empty rule blocks from the legacy Admin stylesheet while preserving the final effective Admin cascade. No database migration runs and no stored data or workflow behavior changes.

## v0.5.74 - Legacy Admin CSS Consolidation Pass 2

v0.5.74 removes 127 superseded declarations and 12 empty rule blocks from the legacy Admin stylesheet while preserving the final Admin selector-property cascade. No database migration runs and no stored data or workflow behavior changes.

## v0.5.73 - Legacy Admin CSS Consolidation Pass 1

v0.5.73 begins controlled legacy Admin CSS removal, restores the omitted v0.5.71 release history, and aligns package metadata without changing the final Admin cascade. No database migration runs and no stored data or workflow behavior changes.

## v0.5.72 - Operations Label Pill Hotfix

v0.5.72 corrects the Administrator tools and Software replacement label fit in the operations interface. No database migration runs and no operational behavior or stored data changes.

## v0.5.71 - Tools and System Polish Hotfix

v0.5.71 contains long diagnostic values, tightens Tools card rhythm, and improves Upgrade history placement and phone scanning. No database migration runs and no import, export, upgrade, analytics, scheduled-task, API, security, permission, or stored-data behavior changes.

## v0.5.70 - Tools and System Operations Pass

v0.5.70 rebuilds Tools, Import, Export, Upgrade, System Check, Analytics, Scheduled Tasks, Remote Posting, Security, and Help around explicit operation risk and recovery boundaries. No database migration runs and existing runtime data and owner content remain preserved.

## v0.5.69 - Local Places Preview Polish Hotfix

v0.5.69 corrects the empty Local Places public-label preview and marker behavior. No database migration runs and saved places, private coordinates, post snapshots, permissions, and stored data remain unchanged.

## v0.5.68 - Local Places Workflow Pass

v0.5.68 rebuilds the Local Places Admin directory, editor, nearby checks, public-label preview, and deletion confirmation without changing the Local Places schema or stored records. No database migration runs.

## v0.5.67 - Settings URL Overflow Hotfix

v0.5.67 keeps long API routes, cron endpoints, paths, and technical values contained inside Settings panels. No database migration runs and settings, credentials, tokens, content, and stored data remain unchanged.

## v0.5.66 - Settings Workflow Pass

v0.5.66 rebuilds General, Reading, Writing, Security, Mail, Remote Posting, and Scheduled Tasks around one responsive Settings system. No database migration runs and existing settings, credentials, tokens, histories, routes, content, and stored data remain unchanged.

## v0.5.65 - Appearance Metadata Polish Hotfix

v0.5.65 corrects active-theme metadata wrapping in Theme Settings. No database migration runs and themes, settings, public rendering, permissions, content, and stored data remain unchanged.

## v0.5.64 - Appearance and Site Design Pass

v0.5.64 rebuilds Themes, Theme Settings, theme details, installation, deletion, Site Identity, and Navigation around one responsive Appearance workflow. No database migration runs and existing themes, identity values, favicons, navigation records, content, and stored data remain unchanged.

## v0.5.63 - Registration State Polish Hotfix

v0.5.63 keeps the Mail readiness warning quiet while public registration is closed and retains the warning when registration and verification require Mail. No database migration runs and registration settings, invite codes, accounts, and stored data remain unchanged.

## v0.5.62 - Registration Workflow Pass

v0.5.62 rebuilds Commenter Registration, verification, approval, invite creation, and invite history without changing the registration schema or stored accounts. No database migration runs.

## v0.5.61 - Comments and Accounts Polish Hotfix

v0.5.61 separates filter labels from counts and corrects the phone account-summary grid. No database migration runs and comments, accounts, permissions, profiles, and stored data remain unchanged.

## v0.5.60 - Comments and Accounts Correction Pass

v0.5.60 fixes the Comments undefined-variable warning, compacts desktop bulk controls, and completes the responsive Accounts workflow. No database migration runs and comments, accounts, permissions, profiles, and stored data remain unchanged.

## v0.5.59 - Comments and Moderation Pass

v0.5.59 changes only the Admin Comments presentation and moderation controls. Comments gain responsive desktop records, phone cards, live status counts, search, scoped selection, bulk moderation, clearer author and Stream Post context, deliberate empty states, and accessible per-comment action menus. Permanent deletion is limited to comments already in Trash. No database migration runs. Existing config, database data, comments, commenter accounts, posts, pages, drafts, scheduled posts, revisions, media, uploads, likes, users, API tokens, themes, analytics, cron history, Local Places, permissions, public comment rendering, and all other site data are preserved.

## v0.5.58 - Pages Workflow Polish Hotfix

v0.5.58 changes only the Admin Pages phone filter presentation and page-specific preview guidance. All four Page status filters remain visible in a two-column phone grid, and the editor note now refers to unsaved page edits. The existing viewport-safe mobile action dock behavior is retained and covered by release smoke checks. No database migration runs. Existing config, database data, page records, slugs, public URLs, navigation, dynamic rendering, posts, drafts, scheduled posts, revisions, media, uploads, comments, likes, users, API tokens, themes, analytics, cron history, Local Places, and all other site data are preserved.

## v0.5.57 - Pages Workflow Pass

v0.5.57 changes only the Admin Pages list and page editor presentation. Pages gain a responsive record list, compact phone cards, action menus, collapsible URL and settings cards, page-aware Screen Controls, and the shared mobile action dock. No database migration runs. Existing config, database data, page records, slugs, public URLs, navigation, dynamic rendering, posts, drafts, scheduled posts, revisions, media, uploads, comments, likes, users, API tokens, themes, analytics, cron history, Local Places, and all other site data are preserved.

## v0.5.56 - Media Library Polish Pass

v0.5.56 changes only the Admin Media Library presentation and details interaction. Cards gain consistent height, larger selection and details targets, a full-width View details footer, and cleaner filename handling. The details dialog gains fixed header and action regions around one internally scrolling body, while phones use a true safe-area-aware bottom sheet with background scroll locking. No database migration runs. Existing config, database data, media records, uploaded files, optimized variants, posts, pages, drafts, scheduled posts, revisions, comments, likes, users, API tokens, themes, analytics, cron history, Local Places, and all other site data are preserved.

## v0.5.55 - Media Library Pass

v0.5.55 changes only the Admin Media Library presentation and interaction structure. Media is now browsed through a compact responsive thumbnail grid, while captions, privacy notes, file details, Markdown, Edit, and Open controls appear on demand in one shared details dialog. Phone widths use a two-column grid and bottom-sheet details view. No database migration runs. Existing config, database data, media records, uploaded files, optimized variants, posts, pages, drafts, scheduled posts, revisions, comments, likes, users, API tokens, themes, analytics, cron history, Local Places, and all other site data are preserved.

## v0.5.54 - Mobile Editor Action Bar Hotfix

v0.5.54 keeps the mobile editor action dock at the true visual-viewport bottom, reserves safe scroll space, and hides the dock when it would cover editor controls, duplicate the visible Publish card, or compete with the on-screen keyboard. No database migration runs. Existing config, database data, posts, pages, drafts, scheduled posts, revisions, media, uploads, comments, likes, users, API tokens, themes, analytics, cron history, Local Places, and all other site data are preserved.

## v0.5.53 - Editor Scroll and Disclosure Correction Pass

v0.5.53 corrects the v0.5.52 editor presentation after real desktop and mobile testing. The full metadata rail returns to normal browser scrolling, only Publish remains sticky on wide layouts, phone and tablet writing surfaces start shorter, and Location now uses the same shared collapsible side-card component as the other editor controls. No database migration runs. Existing config, database data, posts, pages, drafts, scheduled posts, revisions, media, uploads, comments, likes, users, API tokens, themes, analytics, cron history, Local Places, and all other site data are preserved.

## v0.5.52 - Editor Workflow Pass

v0.5.52 changes only the Admin editor presentation and interaction structure. The writing surface now grows from content rather than the viewport or metadata rail, Publish remains immediately available, secondary controls begin collapsed, and mobile gains fixed Save and publishing controls. No database migration runs. Existing config, database data, posts, pages, drafts, scheduled posts, revisions, media, uploads, comments, likes, users, API tokens, themes, analytics, cron history, Local Places, and all other site data are preserved.

## v0.5.51 - Content List Responsive Pass

v0.5.51 replaces the Stream Posts admin table with a responsive record-list component, compact metadata, accessible per-post action menus, and purpose-built mobile cards. Search, filters, sorting, selection, and bulk actions remain available. No database migration runs. Existing config, database data, posts, pages, drafts, scheduled posts, revisions, media, uploads, comments, likes, users, API tokens, themes, analytics, cron history, Local Places, and all other site data are preserved.

## v0.5.50 - Admin Shell Foundation Pass

v0.5.50 replaces the shared Admin shell, navigation hierarchy, responsive layout, and Dashboard presentation. Mobile Admin pages now use an off-canvas drawer instead of placing the full navigation before page content. No database migration runs. Existing config, database data, posts, pages, drafts, scheduled posts, revisions, media, uploads, comments, likes, users, API tokens, themes, analytics, cron history, Local Places, and all other site data are preserved.

## v0.5.49 - Front-End Move to Trash Pass

v0.5.49 adds a recoverable Move to trash action to the authorized front-end Stream Post menu. The action uses the existing Trash records and permissions, never permanently deletes from the front end, and requires confirmation, CSRF validation, post-specific edit access, and a stale-content check. No database migration runs. Existing posts, Trash records, revisions, URLs, media, Local Places, link previews, authorship, pins, likes, comments, config, uploads, themes, settings, and all other site data are preserved.

## v0.5.48 - Front-End Quick Edit Pass

v0.5.48 adds a body-only Quick edit action to the existing front-end post options menu for signed-in users who can edit that post. The old edit-link display toggle is retired from the current Settings screen, while its saved value remains untouched for compatibility. Changed saves create revisions and update only the post body, content hash, and modification time. No database migration runs, and URLs, status, dates, metadata, media, Local Places, link previews, authorship, pins, likes, comments, config, uploads, themes, settings, and all other site data are preserved.

## v0.5.47 - Compact Composer Controls Pass

v0.5.47 changes only the front-end composer presentation and interaction layout. Save draft, Continue in full editor, and Advanced options move into a compact More options menu, while media, scheduling, location, and Post remain visible in the main toolbar. No database migration runs, and the unified save routes introduced in v0.5.46 remain unchanged.

## v0.5.46 - Unified Stream Composer Pass

v0.5.46 changes the Stream Post creation workflow without changing the database schema. New posts begin in the public stream composer, which now supports publish, schedule, save-draft, advanced metadata, and continue-in-full-editor actions. Existing drafts, scheduled posts, published posts, revisions, Pages, API publishing, media, users, settings, and uploads remain in place. The upgrader may safely replace `admin/new.php` because it is now a compatibility redirect only.

## v0.5.45 - Gallery Preview and Viewer Fix Pass

v0.5.45 fixes browser-side gallery presentation without changing stored posts or media. The front-end composer now permits its efficient local `blob:` preview URLs through the core Content Security Policy and manages those temporary URLs until the preview is cleared or rebuilt.

Published image links now use a core full-size viewer with an on-screen close control, click-outside closing, Escape-key support, focus restoration, and previous/next controls for galleries. Older custom themes inherit the viewer because its behavior and fallback styling remain in core. No database migration runs, and all existing site data and user-owned files are preserved.

## v0.5.44 - Four-Photo Gallery Pass

v0.5.44 adds ordered one-to-four-photo galleries to both Stream Post composers. No database migration runs because gallery order is stored inside the existing post front-matter JSON. The first gallery image remains `featured_media`, so existing single-image posts, older custom themes, feeds, Open Graph metadata, exports, and integrations continue to work.

Core provides the gallery markup, responsive image sources, dimensions, loading behavior, accessibility, and fallback CSS. Custom themes may style the documented gallery classes and variables but do not need an update to remain functional. Existing config, database data, posts, pages, drafts, revisions, users, comments, likes, media, uploads, themes, settings, analytics, API tokens, cron history, scheduled posts, Local Places, coordinates, consent records, and post location snapshots are preserved.

## v0.5.43 - Token-Scoped Stream Read API

v0.5.43 adds a general-purpose published-content `GET /api/v1/stream/posts` endpoint protected by the new `stream:read` token scope. Existing `POST` behavior remains unchanged. No database migration runs. Existing API tokens continue to work with their current scopes and do not receive read access unless an Administrator explicitly grants `stream:read` or creates a new read token.

## v0.5.42 - GitHub Release Hardening Pass

v0.5.42 makes the fresh installer set the MySQL/MariaDB session to UTC before schema migrations and initial seed writes. This aligns fresh-install timestamps with the canonical UTC behavior used by normal runtime database connections.

The release also restores the missing v0.5.35 and v0.5.37 upgrade notes and corrects the older v0.5.24 timestamp-section label. No migration runs, and existing config, database data, posts, pages, drafts, revisions, users, comments, likes, media, uploads, themes, settings, analytics, API tokens, cron history, scheduled posts, Local Places, coordinates, consent records, and post location snapshots are preserved.

## v0.5.41 - Local Places Metadata Alignment Hotfix

v0.5.41 removes the floating category badge from Local Places cards and places Category beside Default public display in the labeled metadata row. This is a presentation-only change.

No migration runs. Existing Local Places, coordinates, posts, post location snapshots, settings, media, themes, uploads, and other site data are preserved.

## v0.5.40 - Local Places Admin Polish Pass

v0.5.40 replaces the wide Local Places admin table with a compact responsive directory. It improves place hierarchy, saved-place counts, privacy guidance, display information, action spacing, and mobile behavior without changing Local Places data or functionality.

No migration runs. Existing Local Places, coordinates, posts, post location snapshots, settings, media, themes, uploads, and other site data are preserved.

## v0.5.39 - Local Places Visual Consistency Hotfix

v0.5.39 aligns the Local Places composer panel and add-place dialog with the existing Schedule panel color system in the default theme. This is a presentation-only release with no database migration or Local Places behavior changes.

No migration runs. Existing Local Places, coordinates, posts, post location snapshots, settings, media, themes, uploads, and other site data are preserved.

## v0.5.38 - Local Places Geolocation Hotfix

v0.5.38 restores browser geolocation for Local Places. It changes the Permissions Policy from blocking geolocation to allowing it for the same Bonumark Stream origin, and moves the Admin **Use current location** behavior from blocked inline JavaScript into the existing external admin script.

No migration runs. Existing Local Places, coordinates, posts, post location snapshots, settings, media, themes, uploads, and other site data are preserved.

## v0.5.37 - Local Places Composer Simplification Pass

v0.5.37 reduces Local Places in both Stream Post composers to saved-place selection, nearby lookup, and a compact add-place dialog. Full place-detail editing remains under **Admin → Local Places**, and each saved place's default public display mode is used automatically.

No migration runs. Existing places, coordinates, categories, display settings, post location snapshots, posts, pages, media, comments, analytics, themes, API tokens, cron history, uploads, and settings are preserved.

## v0.5.36 - Local Places Check-In Pass

v0.5.36 adds the private Local Places directory and location check-ins in both Stream Post composers. Migration `0014_local_places.php` creates the places table. The migration does not rewrite existing posts, pages, media, comments, analytics, themes, API tokens, cron history, uploads, or settings.

After upgrading, open **Admin → Local Places** to add or review saved places. Browser location permission is requested only after pressing a location button, and public posts never expose latitude or longitude.

## v0.5.35 - Root RSS Discovery Hotfix

v0.5.35 restores `/feed.xml` as the canonical RSS feed advertised by public pages and keeps `/stream/feed.xml` as a compatibility alias for existing subscriptions and the stream archive route.

No migration runs. Existing posts, pages, users, comments, analytics, themes, API tokens, cron history, uploads, media files, and settings are preserved.

## v0.5.34 - Privacy-Safe Media Uploads Pass

v0.5.34 adds one idempotent media migration. It adds privacy status fields to the media table and a `media_privacy_mode` setting. Existing media files are not renamed, rewritten, or deleted. New uploads use randomized public filenames. Supported image uploads are re-encoded to remove metadata when possible, and best-effort mode warns instead of rejecting when metadata removal cannot be confirmed. Strict privacy mode can be enabled from **Admin → Settings → Writing**.

## v0.5.33 - Analytics Report Card Polish Pass

v0.5.33 improves the visual presentation of **Admin → Tools → Analytics** by replacing sparse table-style report cards with compact label/count summary rows and clearer empty states. No database migration runs, no analytics rows are changed, and no posts, pages, users, media, themes, settings, API tokens, cron history, uploads, or existing configuration are rewritten. Analytics collection, privacy boundaries, CSV export, and theme behavior are unchanged.

## v0.5.32 - Analytics Report Warning Hotfix

v0.5.32 fixes a PHP 8.1+ warning on **Admin → Tools → Analytics** that occurred when report tables used key-only column definitions. The fix changes only the analytics admin-table helper so it safely reads an optional formatter before calling it. No database migration runs, no analytics rows are changed, and no posts, pages, users, media, themes, settings, API tokens, cron history, uploads, or existing configuration are rewritten.

## v0.5.31 - Privacy-First Analytics Pass

v0.5.31 adds one idempotent analytics migration. It creates optional aggregate analytics storage and disabled-by-default settings without rewriting content, timestamps, themes, users, comments, media, API tokens, cron history, uploads, or existing configuration.

## v0.5.29 - PWA Direct Favicon Fallback Fix

v0.5.29 fixes the v0.5.28 PWA icon fallback for shared-hosting PHP builds without GD or Imagick. The app continues to generate square PNG icons when an image extension is available. Without one, the manifest and Apple app metadata now point directly to the selected Site Identity favicon rather than displaying the bundled Bonumark B. The service-worker cache name changes so PWA metadata can refresh. No database migration runs and no posts, users, themes, media records, settings, uploads, or content are rewritten.


## v0.5.27 - MariaDB Upgrade Compatibility Hotfix

v0.5.27 fixes a MariaDB limitation in the timestamp-cutover upgrade safety check. MariaDB does not accept a bound placeholder in `SHOW TABLES LIKE`, so v0.5.25 could fail after copying package files and before it recorded upgrade completion.

The corrected v0.5.27 package uses quoted `SHOW` statements. Because the currently running v0.5.25 upgrader loads its own database helper before it reads an uploaded package, an affected v0.5.25 MariaDB installation needs the one-time database bridge supplied with this release before uploading v0.5.27. The bridge changes only that one compatibility helper and does not modify stored data or public behavior. Once v0.5.27 completes, the package replaces the bridge with the normal corrected application file.

## v0.5.26 - Upgrade Recovery and UTC Consistency Pass

Future upgrades performed by the v0.5.26+ upgrader are forward-only once the database migration phase begins. Before that phase, a failed upgrade restores prior software files. Once migration begins, Bonumark keeps the newer compatible files, writes a private recovery marker, records recovery-required history, and allows the exact same release package to resume safely. If a server interruption leaves a `migration_in_progress` marker instead of a normal caught failure, Bonumark blocks another upgrade rather than guessing. Review the private upgrade backup and server error log before proceeding.

This behavior cannot retroactively change an older upgrader that is already executing. When upgrading an existing v0.5.25 installation, keep a normal database backup and use the v0.5.26 package only after confirming the backup is available.

v0.5.26 also stores remembered-device and invite expiration values in canonical UTC, retains configured site-time display for public Stream posts, blocks browser execution of shipped test scripts, adds server-side PWA share-target throttling, and removes legacy GET logout behavior. It does not rewrite posts, media, users, themes, API tokens, or settings.

## v0.5.25 - Release Audit Remediation Pass

v0.5.25 repairs the legacy timestamp-cutover fallback used by direct upgrades, changes PWA Web Share Target intake to POST, scopes session cookies per installation, makes migration recovery honest for MySQL/MariaDB DDL, and removes obsolete root PWA files during future upgrades. It does not rewrite posts, media, users, themes, API tokens, or settings.


## Supported upgrade path

The built-in upgrade tool supports upgrades from v0.4.0 and newer only.

Pre-v0.4 development builds are not supported by the current upgrader. Install the current public release fresh instead of trying to upgrade an older development build.

## What the upgrader preserves

The upgrader preserves current v0.4.0+ user-owned data and generated files:

- `_bonumark_stream/config.php`
- `_bonumark_stream/installed.lock`
- `_bonumark_stream/data/`
- `_bonumark_stream/backups/`
- `_bonumark_stream/tmp/`
- `media/`
- `uploads/`
- installed code-free theme packages and public theme assets that are not bundled with the release

The upgrader does not preserve old file-runtime content folders. Markdown remains available for import, export, backup, and portability only. Runtime publishing is database-first.

## Scheduled Tasks and Cron Foundation

v0.5.18 adds a reusable Scheduled Tasks runner, a protected web cron endpoint, a CLI-only server cron script, task health, and manual/cron run history. The upgrade adds a small `scheduled_task_runs` table plus task settings. Existing scheduled posts, their UTC schedule times, public hiding, and current traffic/heartbeat behavior are preserved. After upgrading, open **Admin → Settings → Scheduled Tasks** to choose a runner and copy setup instructions.

## Legacy timestamp display compatibility

v0.5.24 keeps the existing-post PDO save corrections and v0.5.23 runtime timezone handling, then restores correct display for legacy published posts with a compatibility boundary recorded from upgrade history. No post rows, bodies, titles, media, date fields, scheduled posts, drafts, pages, or imports are rewritten.

## Post actions menu update

v0.5.17 keeps the front-end three-dot **Post options** menu below its trigger without clipping and aligns published-post **Edit** plus **Pin to Stream** or **Unpin from Stream** as one consistent left-aligned action list. No database migration or API change is required.

## Pinned posts migration

v0.5.13 adds `is_pinned` and `pinned_at` to the posts table through a safe migration. Existing posts remain unpinned after upgrade. The migration preserves existing post content, author, publish date, schedule state, media, revisions, comments, likes, and exports.

## Static export

Static Site Export is optional tooling. It is not the normal publishing mode.

## Scheduled posts migration

Scheduled publishing was introduced in v0.5.5. Current fresh installs include the `scheduled_at` field, and upgrades from older v0.4.0+ builds receive it through the scheduled-post migration. Existing drafts and published posts are preserved.

As of v0.5.13, safe public dynamic traffic is the primary shared-hosting trigger for due scheduled posts. Admin and front-end composer heartbeats remain as backup helpers. Exact-to-the-minute scheduling still requires server cron or an external ping service hitting a public dynamic URL every minute.
