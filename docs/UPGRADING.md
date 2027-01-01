# Upgrading Bonumark Stream

An upgrade installs a release ZIP over your site. It keeps your settings, posts, accounts, media and custom themes, saves a copy of the old software, and brings the database up to date. It does not back up the database: do that first. Sites on v0.5.0 or newer upgrade directly. Download release ZIPs from [GitHub Releases](https://github.com/jimlunsford/bonumarkstream/releases).

Where to go:

- **From v0.8.3, the public release before this one:** [the section below](#before-you-upgrade).
- **From a development build, v0.8.4 to v0.8.13:** [Upgrading From a Development Build](#upgrading-from-a-development-build).
- **From v0.8.2 or earlier:** [From v0.8.2 or Earlier](#from-v082-or-earlier).
- **How to run it,** and what to do if it stops: [Upgrade paths](#upgrade-paths).

## v0.8.14 public release

Bonumark Stream v0.8.14 is the current public release. This section is for an owner who comes from v0.8.3, the public release before it, and covers everything since, so you don't need the builds in between. The package is `bonumark-stream-v0.8.14.zip`. See the [release notes](releases/v0.8.14.md).

### Before You Upgrade

Every site:

1. **Back up the database and the site files.** The upgrader saves a copy of the software only. An export is not a backup: Import brings back content, not accounts, comments or settings. A Database or Full export holds every account's email address and password hash, so keep it private, ones you made before too.
2. **Copy out any text in an open editor or composer, then close those tabs** in every browser: the full editor, a Page's too, the Stream composer, Quick edit and Edit Profile. Close Admin's Settings pages too. The upgrade signs you out, and a tab opened before it can't save afterwards.
3. **Finish or clear an import, and finish and download any export you need.** A preview made before the upgrade has to be made again, and an unfinished export is removed.
4. **Copy older upgrade backups you want to keep** out of `_bonumark_stream/backups/upgrades/`. Finishing an upgrade keeps the three newest and removes the rest.
5. **Take away symbolic links of your own** in `admin/`, `api/`, `assets/`, `docs/`, `scripts/` and the software's other folders, for the time of the upgrade. v0.8.3 copies everything such a link leads to into its backup, which can need far more disk space than the upgrade. Put them back when the upgrade is done.
6. **Check the free disk space.** An upgrade needs some 20 MB for a moment, and your hosting account's limit counts too.
7. **Check that PHP's mbstring extension is on.** It is required now, and most hosts have it. Ask your host if you don't know.
8. **Look at `_bonumark_stream/config.php`.** If a database port is written as `;port=`, change it to `host:port`, as in `'host' => '127.0.0.1:3307'`. A semicolon in the database host or name is refused. Keep `security_salt` unchanged.

If you use a custom theme:

9. **Look in its stylesheets for `url(` and `@import` with `http`, or with a `/` at the start,** such as a font from a font service or a picture in `/media/`. A stylesheet may load only the theme's own files and `data:` addresses. After the upgrade a theme that names anything else is not loaded, and Midnight Ledger stands in for it until you change the file.
10. **Look for a script extension anywhere in its file names,** as in `style.php.css`: `php`, `php3` to `php8`, `phtml`, `pht`, `phps`, `phar`, `cgi` or `pl`. Rename or remove such a file, and change its name in the theme's `theme.json` if it is listed there. An active theme that holds such a file is not used while it does: after the upgrade, public pages use Midnight Ledger until the file is renamed or removed, and then use the theme again, without activating it again.
11. **Plan to replace SVG files.** An installed theme keeps working, but a later update of a theme can't contain SVG images. Use PNG, JPEG, GIF or WebP.

If you use Nginx:

12. **Update your server block** from the example in the ZIP, [`docs/server/bonumark-stream-nginx.conf`](server/bonumark-stream-nginx.conf). It adds rules that refuse Admin's partial files and script names in `/media/` and `/assets/themes/`. An upgrade never changes your server block. See [Nginx](server/NGINX.md).

If a proxy, CDN or load balancer is in front of your site:

13. **Tell the site about it.** If it ends HTTPS and your web server doesn't set `HTTPS`, list it in `trusted_proxies` in `config.php`, or have the web server set `HTTPS`. Until then, cookies are not marked secure. Sign-in, comment and other limits count the address the request comes from, so have the web server pass on the visitor's address, or list the proxy. See [Behind a reverse proxy or load balancer](INSTALL.md#behind-a-reverse-proxy-or-load-balancer).

If you send mail through Sendmail at a path other than `/usr/sbin/sendmail` (Admin → Settings → Mail shows it):

14. **Copy that path into `config.php`** as `'mail_sendmail_path' => '/absolute/path/to/sendmail',`. Admin can no longer set it, and the upgrade removes the saved one.

If you keep a PHP file of your own in `admin/` that uses Bonumark Stream's sign-in:

15. **Move it out of `admin/`.** Admin opens only its own files.

Then run the upgrade. Where PHP may not change the site's files, use the [owner-run script](#owner-run-cli-upgrade): it finishes everything itself, and you sign in again afterwards. Otherwise, in Admin → System → Upgrade:

- Upload the ZIP, press **Upload and Check Package**, then **Run Upgrade** once, and wait.
- You are signed out. **Sign in again on that same page, in that same tab, straight away.** The page that follows finishes the upgrade and says **Upgrade complete**. If you closed the tab, open Admin again in the same browser: it goes to Upgrade and finishes. Until then the site runs the new version, but your own `.htaccess` lines and your own files in the software's folders are not back. Lines that keep visitors out, such as a password, don't work in that time. See step 9 of [After You Upgrade](#after-you-upgrade).
- If v0.8.3 only says the upload failed, or "Invalid request token.", your server takes smaller files than the ZIP: see [Admin ZIP upgrade](#admin-zip-upgrade).
- If an upgrade from v0.8.3 stops part way through copying files, finish it with the [manual deployment](server/MANUAL-DEPLOYMENT.md). See [An upgrade that was stopped](#an-upgrade-that-was-stopped).

### What Changes

The larger changes you will notice since v0.8.3. The release notes of each build and the [development history](https://github.com/jimlunsford/bonumarkstream/blob/main/docs/development/history/upgrading-v0.8.7-to-v0.8.13.md) list the rest.

**Admin.** A new dark design, with the menu as Dashboard, Content, Media, Comments, Settings and System.

**Writing.**
- The Visual and Markdown editor keeps your Markdown as you wrote it, including lists inside lists, links and code.
- What you type is kept when a save is refused, your sign-in ends, or another browser saved first. The composer keeps a text that wasn't posted.
- Admin → System → Recovery puts back links and blocks that the old editor rewrote.

**Posts and Pages.**
- A title, description and address that the site made follow the text you change. What you typed yourself stays.
- Pages keep revisions, and a check-in is named only after what its post shows.
- Public pages nest lists and number them from the first number. Comments written before v0.8.0 show again on posts that had moved.

**Media and Profile.**
- Profile pictures and covers are stored without location and camera data.
- Edit Profile keeps what you typed when a save is refused.

**Accounts and sign-in.**
- Repeated wrong passwords make sign-in wait. A password change signs out other browsers, and there is a **Sign out all other devices** button.
- Each email address belongs to one account. Commenters have limits on how often they post, and you can hold a new commenter's first comment for review.
- A sign-in ends after about 24 minutes without a request. A remembered device signs you back in.
- Several account and API settings ask for your current password.

**Themes.** A theme's stylesheets load only its own files, SVG images can't be installed, and one broken theme no longer takes the site down.

**ActivityPub,** if you use it.
- Delivery is tried for nearly three days, with the post as it is by then. A slow server no longer holds up your site.
- Blocks can be lifted, changes made while paused are sent afterwards, and pictures, polls and articles come in.
- Posts published before ActivityPub was turned on are not sent when you edit them, and imports send nothing unless you ask.

**Import and export.**
- Large imports and exports run in steps, with no 5,000-item limit.
- WordPress, X, Bluesky and Markdown imports come in more complete, and drafts stay drafts.
- A Database or Full export holds private account data, and Export says so.

**Remote API.** Tokens can't use library media they didn't upload unless they have the `media:read` scope, and limits answer `429` with `Retry-After`.

**Site and hosting.**
- A site that moved to HTTPS, another domain or another folder can take its new address in Admin.
- Upgrades keep the lines you added to `.htaccess` and your own files, and from the next upgrade on, the same package finishes an upgrade that was stopped.
- Admin and public pages say when the database can't be read. A fresh install asks for a one-time setup key.

### After You Upgrade

Every site:

1. **Sign in again.** Every session is signed out once, and a remembered device signs you back in. In the browser that ran the upgrade, sign in as the run steps above say.
2. **Open Admin → System → System Check.** Confirm zero pending migrations and **Package integrity**, and that your theme is the one in use. If migrations are still pending, open an Admin page: they run then. If the site looks as it did before the upgrade, restart PHP or ask your host. Act on any row that warns or fails:
   - **HTTPS:** if your site was installed at an `http://` address and has HTTPS now, open Admin once at its `https://` address. From then on the links the site emails say `https`, and General offers to change the site's address. See [Moving a site to HTTPS](INSTALL.md#moving-a-site-to-https).
   - **Package integrity:** a file is missing or changed. Copy it from the release ZIP, as the row says.
   - **Private folder exposure:** your web server gives out Bonumark Stream's private folder. Fix the server rules, and on Nginx use the example.
   - **Server rules files**, **Media folder rules** or **Theme folder rules:** a rules file is missing or changed. Copy it from the release ZIP. Do the same for any file Upgrade says it could not write.
   - **PHP sessions:** turn `session.auto_start` and `session.upload_progress.enabled` off. **PHP error messages:** turn `display_errors` off. Ask your host if you can't. See [PHP sessions](INSTALL.md#php-sessions).
   - **Security salt:** set one as the row says. Changing it signs everyone out and needs new API tokens and web cron keys.
   - **libcurl version:** below 7.49, link previews, remote media imports and ActivityPub are refused until your host updates it.
   - **Scheduled posts:** a post that could not be published because another post has its address. Change one address, and the next run publishes it.
   - **Account email addresses:** accounts that share an address. Change all but one.
3. **Upload your profile picture and cover again, or remove them,** so that the files from before, with their location and camera data, are deleted.
4. **Open Admin → System → Recovery,** its **Links** and **Editor** views, and restore the links and blocks you want back.
5. **Check old titles and addresses.** If your tagline or footer text stops short at a `<`, such as `I` for `I <3 this`, type it again in Admin → Settings → General or Site identity. Search Admin → Content, and Pages, for `\`, and correct a title or description that still has one; look at the Search title too. Look at the Meta Description and Slug of each Page, most of all drafts and Pages that were in Trash, and of drafts whose text you changed much, for words of an earlier text. Clear such a field and save to have it made again; a new Slug changes a published Page's address. Before you publish or rename a Page that is a draft now and was public once, check its Slug: its address may follow its title, so type the old Slug in the same save to keep it. Then look at the scheduled posts in Admin → Content: one without a time never goes out, so give it one.
6. **Check your check-ins.** Search Admin → Content for `Checked in at`. Fix each one whose place shows as City only or Approximate area, or whose place you hid after its first save: change Title, Search title and Meta description, and the Slug if it names the place. A new Slug gives the post a new address, and old links to it stop working. Look too at check-ins and photo posts you imported from a single Markdown file: one without text could show the file's settings as its text.
7. **Open posts whose link you once took out.** Where the full editor shows a **Link Card** that stayed behind, tick **Remove this link card** and save. Look too at imported posts that had tags and that you saved in the full editor since: that save could take the tags away. To get them back, open the post's revisions, use **Restore Over Current** on one from before that save, then put your newer text back and save.
8. **Open Admin → Settings → Navigation.** An item marked **Not shown** points to a Page that isn't published, or to an address that no Page has.
9. **If you added your own lines to the main `.htaccess`, or files of your own in `assets/`, `docs/`, `admin/`, `api/` or `scripts/`,** check they are there. If not, the upgrade's last step didn't run. The lines are in the `.htaccess` in the newest folder of `_bonumark_stream/backups/upgrades/`, and the files in its `_removed-software/` folder. With shell access, `php scripts/run-migrations.php --finish --upgrade-backup=/full/path/to/that/folder` puts them back. A line you changed inside Bonumark Stream's own rules is never put back: copy it from that backup if you still need it. If your server runs no PHP at all without your lines, or one older than 8.1, put them back by FTP straight after the upgrade. See [Your own lines in .htaccess](INSTALL.md#your-own-lines-in-htaccess).
10. **Check the public site, RSS, the sitemap** and, with ActivityPub on, WebFinger. With shell access, run `php scripts/deployment-check.php`.

When you are done with this whole list, clear out what older versions left behind. A Database or Full export made by v0.8.3 or earlier holds the SMTP password as you typed it: delete it, or keep it where only you can read it. Each folder in `_bonumark_stream/backups/upgrades/` holds a copy of `config.php`, and other accounts on the same server may be able to read those that v0.8.7 or earlier made, this upgrade's from v0.8.3 too: delete the folders you don't need, and give `_bonumark_stream/config.php` in the others the same permissions as your site's own.

If you use a custom theme:

11. **Open Admin → Settings → Themes, then your theme's details, and read Theme health.** A file with a script extension in its name is an error, and a theme with no stylesheet gets a warning. A theme that uses SVG shows a warning for each SVG image and screenshot its `theme.json` declares, and stays active. Check how your theme shows lists inside lists: it styles them for the first time.

If you use ActivityPub:

12. **Open Admin → Settings → ActivityPub** and press **Retry All Failed** if it is there. It sends what was given up on, and only what is still right to send. If ActivityPub is paused, resume it when you are ready.
13. **Let the scheduled tasks run** a few times, from cron or **Run Tasks Now** in Admin → System → Scheduled tasks. They trim old data from other servers. Then check your followers, the Following page and the replies to your posts.

If you use the Remote API:

14. **A client that embeds media uploaded in Admin, or uploaded before the upgrade, needs a new token** with the `media:read` scope. An image in a post's `content` or a caption is not limited this way: it can name any library file by its `/media/` address or stored file name, as before. A client that stores `content_hash` finds every post changed once, and `metadata.location` no longer has a `category`. Then test each client: the API now refuses a field of the wrong type (`invalid_field`), more than four media items in one post (`media_limit`), and an image named by the name it was uploaded with (`media_name_not_allowed`). See [Error responses](API.md#error-responses).
15. **If a post shows a file the API sent where you meant your own,** name your file by its `/media/` address, or delete the API's file permanently in Admin → Media.

If you think someone else may still be signed in to your account:

16. **Use Sign out all other devices** on your account page, then check the tokens in Admin → Settings → Remote posting and the server and From Email in Admin → Settings → Mail.

## Upgrading From a Development Build

For a site on v0.8.7 to v0.8.13. Run the upgrade as [Upgrade paths](#upgrade-paths) describes. A v0.8.4, v0.8.5 or v0.8.6 build follows [the section for v0.8.3](#before-you-upgrade). Always do steps 1 to 4 of [Before You Upgrade](#before-you-upgrade), and steps 2 and 10 of [After You Upgrade](#after-you-upgrade). Then, by the version you have:

| Your version | Also do |
| --- | --- |
| v0.8.12 or v0.8.13 | Nothing else. A stopped upgrade is finished by running the same package again. |
| v0.8.10 or v0.8.11 | Before: 5 and 9. After: 5, 6, 7, 8 and 12. A stopped upgrade needs the [manual deployment](server/MANUAL-DEPLOYMENT.md). If you restored links in Admin → System → Recovery before, check posts where several links share a text. If you use the Remote API, test each client as step 14 says. |
| v0.8.8 or v0.8.9 | Everything for v0.8.10, and After: 13 and 15. |
| v0.8.7 | Every step of the two lists for v0.8.3, except Before 8, 11 and 14, which v0.8.7 already asked for. |

The upgrade from v0.8.7 signs everyone out once. An upgrade from v0.8.8 or later signs nobody out.

## Upgrade paths

### Before any upgrade

1. Save and close every open editor, in every browser: the full editor, the Stream composer, Quick edit and Edit Profile. What you typed since the last autosave can be lost with a form that was open across an upgrade. Close Admin's Settings pages too: one opened before the upgrade and saved after it can store what the older version showed, such as another time zone.
2. Back up the database and the site files. The upgrader backs up the software, not the database.
3. Look at the free disk space: an upgrade needs some 20 MB for a moment. A hosting account's own limit counts too, and PHP can't see it.
4. Press **Run Upgrade** once, and wait.

There are two ZIP upgrade paths, where the server supports them.

### Admin ZIP upgrade

Use **Admin → System → Upgrade** when the web/PHP process can safely replace package-managed application files. The package is validated before software replacement begins, owner/runtime data is preserved, a private software backup is created, obsolete package-managed files are handled deliberately, and migrations use Bonumark's migration ledger and recovery model.

PHP takes uploads of up to 2 MB unless the host allows more, and a release ZIP can be larger than that. Upgrade then says "The ZIP was not uploaded. It is larger than this server takes", with the size it takes; a version before v0.8.12, such as v0.8.3, says only that the upload failed. Ask your host to raise `upload_max_filesize` and `post_max_size` in PHP's settings, or upgrade with the [owner-run helper](#owner-run-cli-upgrade), `php scripts/deploy-update.php /path/to/release.zip`, or by the [manual deployment](server/MANUAL-DEPLOYMENT.md).

A locked-down application tree is not a broken Bonumark installation. Do not make the entire application tree writable merely to enable the Admin updater.

### Owner-run CLI upgrade

On a locked-down server with shell access, run the upgrade as the operating-system account that owns/deploys the Bonumark application tree:

```sh
php scripts/deploy-update.php --check /path/to/bonumark-stream-vX.Y.Z.zip
php scripts/deploy-update.php /path/to/bonumark-stream-vX.Y.Z.zip
```

`--check` changes nothing. It checks the package, and tries every folder, file and lock the upgrade needs: the software's files and folders, `_bonumark_stream/data/`, `tmp/upgrades/` and `backups/upgrades/`, the lock `_bonumark_stream/tmp/migration.lock`, and the free disk space. It names everything in the way. The account needs to read `_bonumark_stream/config.php` too. Where the web server's PHP runs as another account, both need some of the same folders: [Fresh install on a locked-down application tree](INSTALL.md#fresh-install-on-a-locked-down-application-tree) has a worked example, a group the two accounts share.

The owner-run helper uses the same core upgrade engine as Admin → System → Upgrade. It does not invoke `sudo`, install a privileged daemon, use setuid behavior, or give the web/PHP process additional filesystem rights.

Like Admin → System → Upgrade, it validates the package, creates the private software backup, applies the same preservation and rollback rules, runs the migrations, and removes obsolete package-managed files. It then runs the installed-site deployment check, `scripts/deployment-check.php`, by itself.

The helper shows its plan and asks you to type `UPGRADE`. When the release has database migrations to run, it also asks you to confirm that a current database backup exists: type `BACKUP CONFIRMED`. Run without a terminal, as from a script, it refuses instead. Once you have read the plan and backed up the database, run it with `--yes` and `--confirm-db-backup`.

### First transition from an older locked-down release

Bonumark v0.6.0 did not yet contain `scripts/deploy-update.php`. To move a locked-down v0.6.0 installation to a later version without performing a full manual overlay first, extract the target package outside the live site and run the helper from that extracted release while targeting the live installation:

```sh
php scripts/deploy-update.php --site-root=/path/to/live/bonumark --check /path/to/bonumark-stream-vX.Y.Z.zip
php scripts/deploy-update.php --site-root=/path/to/live/bonumark /path/to/bonumark-stream-vX.Y.Z.zip
```

Run them from the folder the new package was extracted to. The same works from outside a site of any later version, such as v0.8.3. After the upgrade succeeds, the helper exists inside the live installation for future owner-run upgrades.

### No-shell fallback

When PHP cannot replace the application code and shell access is unavailable, use the documented manual/hosting-layer workflow in [`server/MANUAL-DEPLOYMENT.md`](server/MANUAL-DEPLOYMENT.md). Preserve Bonumark owner/runtime data and complete the documented deployment and migration checks before treating the upgrade as finished.

### After a command-line or manual upgrade

PHP keeps the code it has compiled in its opcode cache (OPcache). Admin → System → Upgrade runs in the web server's PHP and has that cache read the new files. Where PHP does not check file times and the host lets no site tell it (`opcache.restrict_api`), Admin → System → Upgrade says to restart PHP. Where PHP checks them only every so often (`opcache.revalidate_freq`), it says for how long the old code can run on. The owner-run helper, `scripts/deploy-update.php`, the migration helper, `scripts/run-migrations.php`, and a manual file copy run outside the web server's PHP and cannot reach its cache. If the server's PHP does not check file times (`opcache.validate_timestamps=0`), reload or restart PHP (PHP-FPM) after a command-line or manual upgrade, so it runs the new code; until then, pages can run the earlier release's code, or fail where they mix the two. With PHP's default, `opcache.validate_timestamps=1`, PHP reads changed files again by itself within `opcache.revalidate_freq` seconds, 2 by default.

### An upgrade that was stopped

A host that ends long requests, a server that restarts, or a full disk can stop an upgrade part way. **Run the same package again**, from Admin → System → Upgrade or with the owner-run script, whichever you like: it goes on from where the first one stopped. Where the disk is full, the message says so: free some space first. Until then another package is refused.

- **Among the files:** the database was not changed. For up to ten minutes the pages say that the site is being updated. Open Admin → System → Upgrade: it puts the rest of the files in place, so that Admin runs one version, says that the upgrade was stopped, and takes the same package again. The owner-run script puts them in place too, and then asks you to run the same command a second time.
- **While it changed the database:** the new files stay, and no older software is put back over a database that may have changed. The changes that finished are kept, and the same package goes on with the rest. If it stops there again, the reason is in PHP's error log. The usual one is that the database user in `_bonumark_stream/config.php` lacks a right: it needs `CREATE`, `ALTER`, `INDEX` and `DROP` on the site's database.
- **When Admin can't be opened:** copy the release's files over the site's with FTP or your host's file manager, as in [Manual deployment](server/MANUAL-DEPLOYMENT.md), then open Admin → System → Upgrade and run the same package.

This is how the upgrader works from v0.8.12 on. An upgrade is run by the version the site has, so an upgrade *from* v0.8.11 or earlier, such as v0.8.3, that is stopped among the files needs the [manual deployment](server/MANUAL-DEPLOYMENT.md).

## Supported upgrade path

Admin → System → Upgrade and the owner-run helper support upgrades from v0.5.0 and newer only. A site on v0.4.x uses the manual deployment in [`server/MANUAL-DEPLOYMENT.md`](server/MANUAL-DEPLOYMENT.md), which installs every file and then runs the migrations with the new release's own helper.

Before each release, its package is tested by upgrading to it from every public release from v0.5.0 on, which today are v0.5.0, v0.5.30, v0.5.42, v0.5.77, v0.6.0, v0.7.2, v0.8.1, v0.8.2, and v0.8.3, and from the last build delivered before it. Each version is installed in a disposable site and upgraded with its own Admin → System → Upgrade and, from v0.7.2 on, with its own owner-run helper as well. An upgrade from any other version in the range, such as a development build that was never a public release, is supported, but the tests do not upgrade from it.

Pre-v0.4 development builds are not supported by the current upgrader. Install the current public release fresh instead of trying to upgrade an older development build.

## From v0.8.2 or Earlier

Follow the [section for v0.8.3](#before-you-upgrade). A site on v0.8.1 or v0.8.2 has no other step. The notes for v0.8.1 to v0.8.3 are kept in the repository, in [Upgrade notes for v0.8.1 through v0.8.3](https://github.com/jimlunsford/bonumarkstream/blob/main/docs/development/history/upgrading-v0.8.1-to-v0.8.3.md).

A site on v0.7.2 or earlier also gets ActivityPub's database changes, and ActivityPub stays off. If you turn it on, check the signing key, cron and every ActivityPub row in System Check first. See [ActivityPub](ACTIVITYPUB.md) and the next section.

## From v0.5.0 through v0.7.2

The notes for each version from v0.5.0 through v0.7.2 are kept in the repository, in [Upgrade notes for v0.5.0 through v0.7.2](https://github.com/jimlunsford/bonumarkstream/blob/main/docs/development/history/upgrading-v0.5-v0.7.md). An upgrade from one of those versions needs these owner actions, together with the sections above for v0.8.1 and later:

- **Before upgrading.** Back up the database and the complete site files, especially `_bonumark_stream/config.php`, media and uploads, and custom themes. Confirm that Admin → System → Upgrade reports the package as valid, and do not interrupt package replacement or migrations.
- **v0.5.25 on MariaDB.** The Admin → System → Upgrade of v0.5.25 can fail on MariaDB after it copies the package files and before it records the upgrade. Such a site needs the one-time database bridge supplied with v0.5.27 before it uploads a newer package.
- **An upgrade that did not report completion.** If an upgrade by one of these versions is interrupted after its database migrations begin, without reporting a failure, that version refuses to start another upgrade rather than restore older software over a possibly migrated database. Finish it with `php scripts/run-migrations.php --run --confirm-backup`, after a look at the server error log. See [An upgrade that was stopped](#an-upgrade-that-was-stopped) for later versions.
- **From before v0.5.18.** Open Admin → System → Scheduled tasks and choose how scheduled tasks run. See [Scheduled Tasks](SCHEDULED-TASKS.md#choose-a-runner).
- **From before v0.5.110.** The upgrade removes the bundled Editorial Profile and Split Profile themes. A site that used one of them falls back to Midnight Ledger; check Admin → Settings → Themes. A custom theme with the same slug is kept.
- **After upgrading from before v0.6.0.** Open the public Stream, a single post, the public Profile, and the Profile editor. Check Theme Health for the active theme in Admin → Settings → Themes, and confirm that comments, Likes, media, and the Stream composer work. If the Remote Posting API is enabled, check Admin → Settings → Remote posting and the status endpoint. Review Admin → System → System Check if the host changed its PHP extensions or image support.
- **Optional features.** Privacy-First Analytics and strict media privacy stay off until you turn them on, in Admin → Content → Analytics and Admin → Settings → Writing. Local Places, in Admin → Content → Places, starts with no saved places. Existing API tokens keep their scopes; to read published posts through the API, create a token with the `stream:read` scope in Admin → Settings → Remote posting.

## What the upgrader preserves

The upgrader preserves user-owned data and generated files:

- `_bonumark_stream/config.php`
- `_bonumark_stream/installed.lock`
- `_bonumark_stream/data/`
- `_bonumark_stream/backups/`
- `_bonumark_stream/tmp/`
- `_bonumark_stream/imports/`
- `media/`
- `uploads/`
- installed code-free theme packages and public theme assets that are not bundled with the release
- `_bonumark_stream/content/`
- lines you or your host added to the main `.htaccess`, above or below Bonumark Stream's own rules
- files of your own in `assets/`, `docs/`, `admin/`, `api/` and `scripts/`, which System Check names

Earlier versions, before posts moved into the database, kept each post as a Markdown file in `_bonumark_stream/content/`. Bonumark now publishes from the database, and the upgrader leaves that folder in place. Markdown Folders still imports the files waiting in `content/drafts/`, `content/published/`, `content/pages/drafts/`, and `content/pages/published/`; Markdown and Full exports carry any files left in `content/versions/`; and Admin → System → Recovery reads `content/revisions/`, which a Full export carries with the revisions. See [Importers](IMPORTERS.md#markdown-folders).
