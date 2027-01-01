# Install Bonumark Stream


Bonumark Stream v0.8.13 is a separate, unreleased development build, not the current public release. Its package and upgrade requirements are described in [the development notes](releases/v0.8.13.md).
Bonumark Stream v0.8.3 is the current public release, published November 4, 2026. Download the official, checksum-verified ZIP from [GitHub Releases](https://github.com/jimlunsford/bonumarkstream/releases/tag/v0.8.3).

## Runtime storage contract

During installation, Bonumark Stream prepares the runtime directories it needs and verifies that the PHP process can write them. The same directory definition is used by Admin → System → System Check, so installation and diagnostics report the same hosting contract. System Check is read-only and does not create missing directories.

This includes private data and temporary storage, exports, upgrade staging/backups, private import staging/previews, and the public `media/` directory. The optional import folder, `_bonumark_stream/imports/`, is different: the owner creates it with FTP or SFTP when an import file is too large to upload in a browser, and PHP only reads it. See [Importers](IMPORTERS.md#import-folder). So are the folders Markdown Folders imports, such as `_bonumark_stream/content/published/`: the owner creates them, and PHP needs only to read them. Where PHP can also change them, saving a post in Admin removes or sets aside the file at its place there. See [Markdown Folders](IMPORTERS.md#markdown-folders). A hosting provider does not need to use any specific Unix user or ownership model; the requirement is simply that the PHP process can write the reported runtime paths while private paths remain blocked from public HTTP access.

## Requirements

Core requirements:

- PHP 8.1 minimum.
- PHP 8.2 or newer recommended.
- MySQL 8.0+ or MariaDB 10.6+.
- PDO MySQL extension.
- mbstring extension. The installer refuses to install without it.
- For production, use a database release that is still receiving vendor security updates.
- Writable runtime storage as reported by the installer/System Check.
- Web-server routing for Bonumark clean URLs.
- Web-server protection that blocks `_bonumark_stream/` and `scripts/` from public HTTP access.

Recommended: HTTPS, and regular backups of the database and the site files.

Optional feature capabilities:

- PHP cURL, built with libcurl 7.49 or later: safe link previews, remote media import, and the preferred HTTP diagnostic transport. See [Compatibility](COMPATIBILITY.md#documented-floors).
- ZipArchive: Admin ZIP upgrades, Admin theme ZIP installation, and ZIP-based export features.
- GD or Imagick: stronger image privacy processing, responsive derivatives, and generated PWA icons.
- Fileinfo: preferred MIME validation for uploads. Without it, an uploaded image is still checked by reading it as an image.

Apache and LiteSpeed use the included `.htaccess` files. Nginx users should start with [`server/NGINX.md`](server/NGINX.md) and the shipped `server/bonumark-stream-nginx.conf` example. Other servers need equivalent routing and deny rules. The database step identifies the connected MySQL/MariaDB family and version and refuses fresh installation below the documented compatibility floor.
See [`COMPATIBILITY.md`](COMPATIBILITY.md) for the maintained PHP/database matrix and CI coverage.

## Steps

1. Upload the package contents to the target web root or subdirectory. A [folder's name](#a-folders-name) has letters, digits, dashes and underscores, such as `my-blog`.
2. Visit `install.php` in that folder, for example `https://example.com/install.php`, or `https://example.com/blog/install.php` for a site in the `blog` subfolder. The installer writes a one-time setup key to a new file, `_bonumark_stream/setup-key.php`, and asks for it.
3. Open `_bonumark_stream/setup-key.php` in your hosting file manager or FTP program, copy the setup key, and paste it into the installer.
4. Confirm the server checks.
5. Enter the database connection details. The installer tries whether the database user may create, change and drop tables, on a test table it removes, and says which right is missing.
6. Create the sole Admin account. Give it an email address if you can: a forgotten password can be reset only through it, once the site [can send mail](#mail-and-sendmail).
7. Finish installation. The installer deletes the setup key file.
8. Log in at `/admin/` in the same folder.

The installer creates an empty site. It does not publish sample posts or pages. On a PHP older than 8.1 it shows only which version it needs.

The installer keeps its progress in a session. If it says that it has lost its place, allow cookies for the site in your browser. If they are allowed, PHP can't keep sessions: the folder that `session.save_path` names in PHP's settings has to be one that PHP can write to.

The installer never runs over an installed site. When the database already has a settings or users table with the table prefix you enter, such as `bms_settings` or `bms_users`, it stops at the database step and changes nothing. To update an installed site, keep its `_bonumark_stream/config.php` and follow [Upgrading](UPGRADING.md). To bring back a site whose files were lost, restore `_bonumark_stream/config.php` and `_bonumark_stream/installed.lock` from your backup; [Manual deployment](server/MANUAL-DEPLOYMENT.md) lists the files a site keeps. To install a separate site in the same database, choose another table prefix. If an earlier install stopped before it finished, delete its tables first. While `_bonumark_stream/installed.lock` is there and `config.php` [can't be read](#editing-configphp), the installer says so, offers no setup and writes no setup key.

### A folder's name

With a comma or a semicolon in the folder's name, nobody can sign in. With a space, as in `my blog`, the site works in a browser, but the feeds, the sitemap, the links in the site's mail and ActivityPub name its address with the space as it is, and a feed reader, a mail program or another server may not follow that. Analytics counts nothing there, and the installer and System Check can't try whether the private folder is blocked, so [check that yourself](#private-storage-verification-during-install).

What helps a site that already has a space in its folder is to [move it](#moving-a-site) to a folder without one. On Apache with PHP-FPM, each page in such a folder can answer `File not found.`, because Apache names the folder to PHP as `my%20blog`. This line, for Apache 2.4.26 or later, puts that right. It goes in the site's server block, or [above Bonumark Stream's rules](#your-own-lines-in-htaccess) in the main `.htaccess`:

```apache
ProxyFCGISetEnvIf "true" SCRIPT_FILENAME "%{unescape:%{reqenv:SCRIPT_FILENAME}}"
```

## Database connection details

Enter the database host the way your host gives it to you:

- a host name, such as `localhost` or `db.example.com`;
- an IPv4 address, such as `127.0.0.1`;
- an IPv6 address in square brackets, such as `[::1]`.

Add a port after a colon only if your host gives you one, for example `127.0.0.1:3307` or `[::1]:3307`. On shared hosting the host is usually `localhost` with no port. The database name can contain letters, numbers, underscores, hyphens, and dollar signs. The table prefix can contain letters, numbers and underscores, 24 at most. The installer refuses anything else, including a semicolon, with a message that says what to change, and does not connect.

The installer saves the host and name in `_bonumark_stream/config.php` exactly as entered. If you edit them there later, keep the same forms. Bonumark Stream does not connect with a host or database name that contains a semicolon. It stops with an error that names the setting, which the PHP error log and `php scripts/deployment-check.php` show.

## Editing `config.php`

`_bonumark_stream/config.php` is a PHP file. Its first line is `<?php`: keep it, and put nothing above it. The installer writes each value in single quotes: keep them when you change one, and write a single quote inside a value as `\'`. Save the file as UTF-8 text.

- **When PHP can't read the file,** as after a missing quote or comma, or without its first line, when it names no database, or when the file is gone from an installed site (`_bonumark_stream/installed.lock` is there), every address says that it can't be shown. Admin and the installer name the file: `_bonumark_stream/config.php can't be read`. So do the command-line scripts, which exit with a failure. Nothing is changed, and the site is back once the file is right.
- **When PHP only warns,** or there is text outside the PHP code, the site goes on with what the file gives, and leaves that text out.

Either way the PHP error log names the file and what is wrong with it, with the line where PHP gives one, and never repeats a value from it. A file that `config.php` loads is treated the same; for text in it outside PHP code, the log names `config.php`.

## Setup key

The installer asks for a setup key from v0.8.7 on. Earlier releases, such as public v0.8.3, ask for none.

The setup key proves that the person in the browser can open files on the server. Until the key is entered, the installer shows only the setup key screen: it accepts no settings, connects to no database, and runs no server checks. You only need the same file access you used to upload Bonumark Stream. No shell, SSH, or command line is needed.

- **Where it is:** `_bonumark_stream/setup-key.php`, inside the folder you uploaded. The file is plain text. Open it in your file manager's editor or download it with FTP. The key is the line that starts with `Setup key:`, six groups of four letters and numbers such as `XXXX-XXXX-XXXX-XXXX-XXXX-XXXX`. Dashes, spaces, and letter case do not matter when you paste it.
- **It is never shown in the browser.** The `_bonumark_stream` folder is blocked from the web, and the key file itself shows nothing if it is opened over HTTP.
- **Wrong keys are limited.** After five wrong keys from one network within 15 minutes, the installer refuses further keys from that network until 15 minutes have passed.
- **To get a new key,** delete `_bonumark_stream/setup-key.php` and reload the installer. It writes a new key. This also clears the wrong-key limit, and a browser that entered the old key has to enter the new one.
- **After installation** the installer deletes the key file. The installer never runs again on an installed site.

If the installer cannot create the key file, give the PHP process write access to the `_bonumark_stream` folder. The installer needs the same access to save `config.php` there.

When the database connection fails, the installer shows one message for every cause: a wrong password, an unknown host, and an unreachable server look the same in the browser. The exact reason is written to the PHP error log, which most hosting control panels let you read.

## Private-storage verification during install

Bonumark performs a read-only HTTP request against the private `_bonumark_stream/VERSION` marker before creating the site. A deliberate `403`, protected `404`, `401`, or `410` is treated as protected. Exact retrieval of the private VERSION marker blocks installation.

If the HTTP probe is inconclusive because the host blocks loopback requests, redirects unexpectedly, or does not provide an available HTTP probe transport, Bonumark **does not silently assume the private directory is safe**. The Site Setup step requires an explicit confirmation that the administrator independently verified `/_bonumark_stream/` cannot be read over HTTP. Apache/LiteSpeed should process the shipped `.htaccess`; Nginx should use the maintained configuration under `docs/server/`; other servers need equivalent deny rules.

## Fresh install on a locked-down application tree

On a server of your own, the account PHP runs as doesn't have to own the software, and is safer without the right to change it: one account owns the application files and runs the upgrades, and the web server's account runs the site. Both need some of the same files:

| What | The account that owns the files | The account PHP runs as |
| --- | --- | --- |
| The software: everything the package holds | Writes | Only reads |
| `_bonumark_stream/config.php`, which the installer writes readable by its owner and group only | Reads: every script needs the database | Writes it once, in the installer, and reads |
| `_bonumark_stream/data/`, `_bonumark_stream/tmp/` and the folders in it, `_bonumark_stream/backups/upgrades/` | Writes: an upgrade unpacks, backs up and keeps its lock there | Writes |
| `media/`, `_bonumark_stream/import-staging/` | Writes, for `media/.htaccess` | Writes |

A group that both accounts are in gives them that. The example below was run as it is written. The files' owner is `deploy`, PHP runs as `www-data`, the group is `bonumark`, and the site is in `/var/www/example.com`: put your own names in their place.

1. As root, make the group, and restart PHP, which reads its groups when it starts:

   ```sh
   groupadd bonumark
   usermod -aG bonumark deploy
   usermod -aG bonumark www-data
   systemctl restart php8.3-fpm
   ```

2. Unpack the package in the site's folder. Then, as root, give the files to `deploy`, and the runtime folders to both. The `2` at the front of a folder's mode gives what is made in it the folder's group, whoever makes it:

   ```sh
   cd /var/www/example.com
   mkdir -p media _bonumark_stream/data _bonumark_stream/tmp/exports _bonumark_stream/tmp/upgrades _bonumark_stream/backups/upgrades _bonumark_stream/import-staging
   chown -R deploy:bonumark .
   find . -type d -exec chmod 2755 {} +
   find . -type f -exec chmod 0644 {} +
   find media _bonumark_stream/data _bonumark_stream/tmp _bonumark_stream/backups _bonumark_stream/import-staging -type d -exec chmod 2775 {} +
   ```

3. Configure the web server so `_bonumark_stream/` and `scripts/` are blocked before visiting `install.php`.
4. For the installer only, let PHP write in `_bonumark_stream/`, where it makes `setup-key.php`, `config.php` and `installed.lock`:

   ```sh
   chmod 2775 _bonumark_stream
   ```

5. Run `install.php`, enter the setup key from `_bonumark_stream/setup-key.php`, and complete database/site setup.
6. Take that right back:

   ```sh
   chmod 2755 _bonumark_stream
   ```

7. As `deploy`, from the site's folder, check the installation:

   ```sh
   php scripts/deployment-check.php
   ```

8. Open **Admin → System → System Check** and resolve core failures. A warning for web-based software upgrades is intentional on such a server: upgrades run as the files' owner, with `php scripts/deploy-update.php /path/to/release.zip`. See [Owner-run CLI upgrade](UPGRADING.md#owner-run-cli-upgrade). Theme ZIP installation may still require the manual theme workflow.

Other ways to give both accounts these rights work too. `php scripts/deploy-update.php --check /path/to/release.zip`, run as the files' owner, tries every folder, file and lock an upgrade needs, and names each one that is in the way.

The web/PHP identity never needs sudo, a privileged helper, or permanent ownership of the application code.

## Media privacy

Bonumark Stream randomizes public filenames for newly uploaded media. Supported image uploads are re-encoded to remove metadata when the server has the needed PHP image support. Best-effort mode is the default and warns when metadata removal cannot be confirmed. Strict privacy mode is available after install under **Admin → Settings → Writing**. No shell tools, SSH, Composer, npm, or server packages are required.

## Private files

The `_bonumark_stream/` directory and `scripts/` directory are protected by `.htaccess` on Apache and LiteSpeed. Nginx deployments should use the maintained example under `docs/server/`; other non-Apache servers must add equivalent deny rules. Do not expose shipped CLI test scripts through the web server. After installation, **Admin → System → System Check** should report both **Private folder exposure** and **Public URL mode** as passing.

The package also ships `media/.htaccess` and `assets/themes/.htaccess`. On Apache and LiteSpeed they serve every file in `media/` and `assets/themes/` as a file and never run one as a script: they remove any handler or type a server setting gives a script extension in those folders, refuse a name that holds one anywhere, such as `report.php.pdf`, and turn PHP off there where Apache runs it as a module. They also serve uploaded media and theme assets with a restrictive Content-Security-Policy and `X-Content-Type-Options: nosniff`. The Nginx example applies the same rules in its `/media/` and `/assets/themes/` locations. Admin → System → System Check reports each file under **Media folder rules** and **Theme folder rules**.

On Apache, `api/v1/media/.htaccess` turns off the trailing-slash redirect for that folder only, so `POST /api/v1/media` reaches the Remote API instead of being redirected to `/api/v1/media/`. Like the `DirectoryIndex` line in the root `.htaccess`, `DirectorySlash` needs `AllowOverride Indexes` (or `All`) for the site's folder, so it adds no requirement: without that permission the root `.htaccess` already fails with HTTP 500. Nginx does not need it.

### Your own lines in `.htaccess`

On Apache and LiteSpeed, you and your hosting panel can add lines to the main `.htaccess`, in the site's folder: a redirect to `https`, the PHP version cPanel sets, an old address that moved. Put them above Bonumark Stream's rules, which begin with `Options -Indexes`, or below them, after the last `</IfModule>`. An upgrade replaces the rules between with the new release's and keeps your lines where they are, and says so. A redirect goes above the rules, so that it comes before Bonumark Stream takes the address:

```apache
RewriteEngine On
RewriteCond %{HTTPS} off
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
```

A line changed or added inside Bonumark Stream's rules is not kept: Admin names it after the upgrade, and the file as it was is in the upgrade's backup, in `_bonumark_stream/backups/upgrades/`. After an upgrade changed the file, it asks the site's own address whether it still answers. Where it doesn't, the release's file goes in without your lines, and Admin says so.

A [manual deployment](server/MANUAL-DEPLOYMENT.md) copies the release's file over yours: keep a copy of your lines, and add them again after it.

## Mail and Sendmail

Mail delivery is configured in **Admin → Settings → Mail**. When the Sendmail transport is selected, Bonumark runs the program named by `mail_sendmail_path` in `_bonumark_stream/config.php`. The installer writes the default:

```php
'mail_sendmail_path' => '/usr/sbin/sendmail',
```

Change it in `config.php` if the host's Sendmail-compatible program lives elsewhere. Use an absolute path. Admin shows this path but cannot change it, so only someone with file access to the installation can choose which program runs.

The SMTP password is saved encrypted and never shown again. Leaving its field blank keeps the saved password only while the transport, host, port, encryption and username stay the same. To save a change to any of them, enter the password again, or select **Clear the saved SMTP password**; with the field blank, the change is refused and nothing is saved. **Send test email** sends with the settings already saved. Changing or resetting an account's password does not change the SMTP password. To change it, change it with the mail provider first, then here.

Saving a new transport, host, port, encryption or username also needs your current password, the one you sign in with, not the SMTP password, as changing your email address does, and under the same limit on wrong passwords. That holds while mail is off too. So does saving a new From Email, the address mail is sent from, and saving a new Admin email in **Admin → Settings → General**, which mail is sent from while From Email is blank. Clearing From Email needs it too when the Admin email, which then stands in, is another address. Saving either page with these unchanged, turning mail off, the sender's name, Reply-To and **Send test email** need no password.

## Behind a reverse proxy or load balancer

Rate limits for sign-in, comments, registration, verification e-mails, password reset, search, the Remote API, Likes, mobile sharing, analytics page views, the setup key, and the ActivityPub inbox count requests by the visitor's address. Behind a reverse proxy, CDN, or load balancer, every request reaches the web server from the proxy, so unless the visitor's address is restored, all visitors share the proxy's limits.

**Preferred: let the web server restore the visitor's address.** PHP then sees each visitor's own address, and Bonumark needs no setting. List every proxy in front of the server, and use the header your proxy sets; most send `X-Forwarded-For`.

Nginx, with the standard `ngx_http_realip_module`, in the site's `server` block:

```nginx
# Each proxy or load balancer in front of this server.
set_real_ip_from 192.0.2.10;
set_real_ip_from 10.0.0.0/8;
real_ip_header X-Forwarded-For;
real_ip_recursive on;
```

Apache 2.4, with `mod_remoteip` enabled, in the server or virtual host configuration (these directives are not allowed in `.htaccess`):

```apache
RemoteIPHeader X-Forwarded-For
# A proxy on a public address, such as a CDN:
RemoteIPTrustedProxy 192.0.2.10
# A load balancer on the private network:
RemoteIPInternalProxy 10.0.0.0/8
```

**When the server configuration cannot be changed**, list the proxies in `_bonumark_stream/config.php` instead:

```php
'trusted_proxies' => ['192.0.2.10', '10.0.0.0/8'],
```

- The list is empty by default, and `X-Forwarded-For` is then ignored.
- Entries are IPv4 or IPv6 addresses or CIDR ranges. Entries that are neither are ignored.
- Only for a request that arrives from a listed address does Bonumark read `X-Forwarded-For`. It reads the entries from right to left, skips listed proxies, and counts the first address that is not listed as the visitor. Entries to the left of it are not used. When the header is missing, or an entry is not an IP address, the last listed proxy reached is counted instead.
- List only proxies you run, or the published ranges of your proxy provider: a listed address can send any `X-Forwarded-For` value.
- Leave the list empty when the web server already restores the visitor's address.

### HTTPS behind a proxy

When a proxy or load balancer ends HTTPS and passes requests to the web server over plain HTTP, Bonumark still needs to know that the visitor used HTTPS. Only then does it mark the session, remembered-device, and like cookies `Secure`. The installer also records the site's URL with the scheme it sees. Signing in, Likes, and mobile sharing work either way: they compare the host of the page a request came from with the site's, not its scheme.

Bonumark treats a request as HTTPS when:

- the web server says so: PHP's `HTTPS` server variable is set and is not `off`; or
- the request arrives from an address listed in `trusted_proxies`, and the first protocol in its `X-Forwarded-Proto` header is `https`.

`X-Forwarded-Proto` from any other address is ignored, so a visitor cannot claim HTTPS by sending it. With the list empty, as it is by default, only the web server's word counts.

If the proxy sends `X-Forwarded-Proto`, listing it in `trusted_proxies` is enough. If every visitor reaches the site over HTTPS through the proxy, and the web server takes connections only from the proxy, the web server can instead say HTTPS for every request.

Nginx with PHP-FPM, in the PHP `location` block, after `include fastcgi_params;`:

```nginx
fastcgi_param HTTPS on;
```

Apache 2.4, in the server or virtual host configuration:

```apache
SetEnv HTTPS on
```

The installer runs before `config.php` exists, so it cannot use `trusted_proxies`. Behind such a proxy, have the web server say HTTPS before you run the installer, or the installer records an `http://` site URL. After installation, **Admin → System → System Check** shows **HTTPS** as passing when Bonumark sees HTTPS and the site's address says `https`.

## Moving a site to HTTPS

The installer stores the site's address with the scheme it was opened with, so a site installed at an `http://` address keeps that address when it gets HTTPS later. Once your web server answers the same host over HTTPS:

1. Behind a proxy that ends HTTPS, make sure Bonumark sees it: see [HTTPS behind a proxy](#https-behind-a-proxy).
2. Sign in to Admin over HTTPS at the site's own host, such as `https://example.com/admin/`. From then on, every account link the site emails says `https`, whatever scheme the request that asked for it used: password resets, verification, email changes, and the account address in the email about a change. Keep HTTPS working at that host from then on.
3. In **Admin → Settings → General**, change the site's address to `https`, with your current password. Only its scheme changes. Canonical and share addresses, the feeds, the sitemap and `robots.txt` then say `https`. Feed readers may show existing posts as new once, because the feeds use a post's full address as its ID. ActivityPub, which needs an `https` address, can be turned on after.
4. Have the web server send visitors from `http://` to `https://`, so the addresses people already have keep working. In the site's main `.htaccess`, put the lines for it above Bonumark Stream's own rules or below them, as described in [Your own lines in `.htaccess`](#your-own-lines-in-htaccess).

Until step 3, General and System Check's **HTTPS** row say that the site's address still says `http`. After it, an `http://` address of the site in a post or its media still counts as the site's own.

Changing only the scheme works where neither the address nor the one Admin is open at names a port. Where one does, General says so, and the mailed links and the address stay as they are. A site that also moved to another host or folder changes its whole address instead: see [Moving a site](#moving-a-site).

## Moving a site

The installer stores the site's address, with its folder. Pages, the feeds, the sitemap, `robots.txt` and the links in the site's mail use the stored address, never the one a request names, so they go on naming the old one after a move until you change it.

1. Take a backup of the database and the site's files. With ActivityPub on, first take down or change the posts you want gone or changed on other servers, and wait until that is sent: after step 5 it can't be done any more.
2. Move the site: to another domain on the same server, into or out of a folder, or to another server. On another server, copy all of its files, `_bonumark_stream/config.php`, `_bonumark_stream/installed.lock` and `media/` included, and the database. Then put the new database's name, user, password and host in `_bonumark_stream/config.php` ([Editing `config.php`](#editing-configphp)). Keep its `security_salt`: saved passwords, such as the one for SMTP, can't be read without it.
3. On Nginx, change the folder in the site's server block too: see [Nginx](server/NGINX.md). Apache and LiteSpeed read the `.htaccess` files that move with the site.
4. Open Admin at the new address, over HTTPS where the site has it, such as `https://new.example/admin/` or `https://example.com/blog/admin/`, and sign in. Admin works there before the address is changed. The site's public pages may show without their styles until then.
5. In **Admin → Settings → General**, check the two addresses it names, and select **Use this address** with your current password. **System Check**'s **Site address** row then passes.
6. Have the old address lead to the new one with a redirect, if you still have it, so that links people have go on working. Keep the old domain while you can: whoever has it next gets the visits, and the links in mail the site sent before.

What the move doesn't change:

- Links you wrote in posts and Pages with the old address in full, or with its folder, stay as you wrote them. Images in the text still show.
- Feed readers may show existing posts as new once, because the feeds use a post's full address as its ID.
- With ActivityPub on, followers on other servers follow the site at its old address, and keep it. They don't move with the site, and have to follow it again at the new one. Once the address is changed, nothing on the site can take down or change what the old followers' servers hold, and new posts reach only those who follow the new address. ActivityPub needs an `https` address at the top of its domain, not in a folder.
- An app installed on a phone or computer keeps the old address. Install it again from the new one.

General makes the same offer when Admin is only open at a second name of the site, such as `www.example.com`. If the site didn't move, leave the address as it is.


## Install as app after setup

After installation, open **Admin → Settings → Reading** to confirm the installable app and mobile share settings.

When PWA support is enabled, Bonumark Stream exposes `manifest.php`, a conservative service worker, and install icons. A favicon selected in Admin → Settings → Site identity becomes the installed-app icon source. Servers with GD or Imagick receive generated versioned 192 × 192 and 512 × 512 PNG icons. Each is drawn once, when a browser first asks for it after the favicon or the background color changed, and kept in `_bonumark_stream/tmp/app-icons/`, not in Media. Servers without those extensions use the selected favicon directly with its real image type and dimensions. Use a square 512 × 512 PNG for best results. The bundled Bonumark B stands in only when no usable favicon is selected, when the favicon is too large for PHP's memory to make into an icon (Site identity says so), or while the site can't make its icon, as while the database can't be read; browsers don't keep it, so the site's own icon takes its place as soon as it can be made. Supported browsers may show an install option from the browser menu.

When mobile share target support is enabled, supported browsers can share text and URLs into Bonumark Stream. Shared content enters through the secure share-target route, requires login, then redirects to the public stream with the composer prefilled so the user can review it and choose Post, Schedule, Save draft, or Continue in full editor. Shares wait their turn, at most 20: the composer takes the oldest, keeps it until you post it or press **Discard**, and then takes the next. While the composer holds a text that was not posted, what was shared waits, and comes once that text is posted. One that was refused on another page of the Stream, such as Home, doesn't hold up the page a share opens: the share comes first there. What the composer keeps stays with your account: it is there after you sign out and in again, and in each browser you sign in with. A share the composer has not shown or announced yet waits 15 minutes. A share sent while signed out waits on the server for up to 15 minutes while you sign in, then opens in the composer, under a notice that says it came from a share sent while signed out. It opens only after a sign-in made after it was sent. When a remembered browser is signed back in just as something is shared from it, that sign-in opens it. At most 200 shares wait at once.

Sharing images or files to the site through Web Share Target is not supported. Once shared text or URLs reach the stream composer, the Admin can post, schedule, save a draft, or continue in the full editor.

## Remember this device

A sign-in lasts until it goes longer than PHP's `session.gc_maxlifetime` without a request: 1440 seconds, 24 minutes, unless the host sets another value. Every request counts, so an open Admin page, the full editor and the Stream composer keep it going, and text being written in the editor, the composer, a comment form, Edit Profile or Quick edit is kept when it ends. Bonumark Stream supports app-friendly login persistence through a Remember this device checkbox on login forms: a remembered device signs its browser back in on the next request after a sign-in ends. When the browser opens several pages at once then, one of them is signed in, and the others once they are opened again. The feature stores a rotating device token in the database, keeps the cookie HttpOnly, uses SameSite=Lax, and uses Secure on HTTPS. A remembered device is tied to its browser family and platform, so a browser update does not sign it out. Signing out forgets this browser's device. Changing your password, or choosing Sign out all other devices, forgets every device of the account and remembers this browser again under a new cookie; a password reset by email forgets them all. Both sign-in forms also offer **Sign out every other device**, not ticked by default: a sign-in with it signs out every other browser and remembered device of the account, and stops its unused password reset links, as Sign out all other devices does, before this browser is signed in, so another browser that keeps using Sign out all other devices can't keep you out. A remembered device stays signed in for 30 days after it was last used, and each use starts the days again; the number of days can be adjusted in **Admin → Settings → Reading**.

Changing your password and Sign out all other devices end sign-ins and forget remembered devices. They leave the Remote API's tokens and the mail settings as they are. After either, check the tokens in **Admin → Settings → Remote posting**, and the server and From Email in **Admin → Settings → Mail**, and revoke a token or change a setting you do not recognize. While From Email is blank, mail is sent from the Admin email in **Admin → Settings → General**: check it too. Creating a token, turning on the Remote API, direct publishing or remote image uploads, turning off publish confirmation, saving a new mail server, From Email or Admin email, and changing the site's address to `https` each need your current password.

PHP keeps each session in a file in its session folder, `session.save_path`, until the host's session cleanup removes it, so the file of a sign-in that has ended stays until then. A browser whose cookie matches no session and no remembered device leaves no file. While PHP's upload progress is on, PHP itself can write a file for an upload that asks for its progress, which the site never uses: see [PHP sessions](#php-sessions). PHP's own cleanup runs on a share of requests when `session.gc_probability` is above 0. Some systems set it to 0 and clear their default session folder with a scheduled job of their own, which does not reach a folder set elsewhere. To check, look at `session.gc_probability` and `session.save_path` in the PHP settings the site runs with: when `session.gc_probability` is 0, make sure the system's own cleanup clears that folder, or ask the host.

## PHP sessions

Bonumark Stream starts a session of its own only when a request needs one, such as a sign-in, with its own cookie name and settings ([Cookies](../SECURITY.md#cookies) lists them). Keep PHP's `session.auto_start` off, as it is by PHP's default.

Keep PHP's upload progress, `session.upload_progress.enabled`, off too, as PHP's current releases have it by default. While it is on, PHP can write a session file for a request to the site that uploads a file and asks for its progress, under a session ID the request names, or one PHP makes and sends back in a cookie of its own, before Bonumark Stream runs. Bonumark Stream never uses these files, and they stay until the host's session cleanup removes them. While it is on, PHP's current releases also refuse every change to a session setting as a page runs. Bonumark Stream changes none of PHP's session settings while it is on, so signing in, a remembered device's return, every page and the installer work either way. **Admin → System → System Check** shows **PHP sessions**, a warning while it is on, and the installer's server check says so too.

Bonumark Stream resumes only a session it made itself, whatever PHP's `session.use_strict_mode` is and whether the session store checks the IDs it is given. A cookie that names any other session is treated as one that names none: nothing of that session carries over, and a session another application keeps is left as it was. The exception is a session another Bonumark Stream site made, where the two sites share PHP's session folder: the site takes any such session as its own, whatever cookie name and path the other site uses, but without that site's sign-in. A sign-in kept from before the upgrade gets a new session ID, as signing in does, the first time its cookie comes back: the browser that sent it stays signed in, and after that the earlier cookie no longer signs in. Where PHP can't change the ID then, as once a page has begun its output, the sign-in keeps the ID it had. Sign out all other devices, used after the upgrade, ends every other sign-in.

Signing in, a remembered device's return, a password change and Sign out all other devices each give the session a new ID, so a copy of the browser's earlier session cookie signs nobody in. Where PHP can't give a session a new ID, as once a page has begun its output, each of them keeps nothing under the ID the browser had: the session ends, and the browser signs in again, or its remembered device signs it back in on its next request. A password change or Sign out all other devices still applies.

Bonumark Stream sends its session cookie itself, with its own name and path, Secure on HTTPS, HttpOnly and SameSite=Lax, whatever PHP's `session.name`, `session.use_cookies`, `session.cookie_lifetime`, `session.cookie_path`, `session.cookie_secure`, `session.cookie_httponly` and `session.cookie_samesite` say, in `php.ini`, with `php_value`, or locked by the host with `php_admin_value` or `php_admin_flag`. The cookie's domain follows PHP's `session.cookie_domain`, which is empty unless the host sets it, so the cookie goes to the site's own address alone. Signing out removes the cookie by its name and path. A cookie of the site's name that an earlier version left to PHP, at the path `session.cookie_path` names when that is another, as in a site in a folder, is removed there when the site sends its own cookie in its place, and when it names no session. **Admin → System → System Check** shows under **PHP sessions** which of these settings the host locks, and that the site sends its own cookie anyway.

When a host turns `session.auto_start` on, PHP starts a session with its own settings on every request, before Bonumark Stream runs. Bonumark Stream ends that session without saving it, takes back its cookie and the cache headers PHP sent with it, and starts its own session only when the request needs one, as with `session.auto_start` off. That holds when the host sets it with `php_admin_value` too. A session another application on the same address keeps under PHP's own cookie is left as it was. A sign-in made in PHP's own session before the upgrade ends the next time its browser visits the site: sign in again. Where the host gives PHP's sessions Bonumark Stream's own cookie name, a sign-in made before the upgrade stays, and gets a new session ID and the site's session cookie, with the site's settings, the first time its cookie comes back. Either way, Sign out all other devices, used after the upgrade, ends every other sign-in.

PHP still opens a session on every request while `session.auto_start` is on, so turn it off unless other software on the site needs it. **Admin → System → System Check** shows **PHP sessions**, a warning while `session.auto_start` is on.

## Email address changes

Changing your own email address or username, on Account or in Admin → Account, needs your current password. A new username applies at once: sign in with it from then on. The new address takes effect only once the confirmation link sent to it is opened, within 24 hours. Until then the account keeps its current address, and the page shows the address waiting for confirmation, with a **Cancel email change** button that ends the change and stops its link. The account editor, in Admin → Comments → Commenter accounts, shows a waiting change too.

A waiting change is also cancelled, and its link stops working, when the account's password is changed, or reset by email or in the account editor, when Sign out all other devices is used, and when the account's status changes. A status change also stops the account's unused password reset links. A change that is still being checked when one of these lands, after its current password was accepted, is not stored either: it answers that the account could not be updated, and no link or notice is sent. The same holds for removing the address.

When a change is asked for, and again when the address changes or is removed, the site emails the account's current address. The email says what happened and when, and what to do if it was not you, and does not show the new address. While mail is off, no email is sent. An email that cannot be sent goes to the site's error log and does not stop the change, since an address that no longer works is a common reason to change it.

In the account editor the owner sets an account's username and address directly, and they take effect at once. Changing the owner's own there needs their current password too. When the address is the owner's own address, the address it replaces gets the email; when it is a commenter's, no email is sent. When a password change, a reset or Sign out all other devices lands while the owner's change of their own username or address is being checked, both stay as they were and no email is sent.

## Pinned posts

After publishing a stream post, open the front-end three-dot **Post options** menu and choose **Pin to Stream**. The same compact, left-aligned menu holds the front-end Edit action. Pinning is also available from the back-end editor Publish card and **Admin → Content → Stream posts**. Use the same action to unpin it. Multiple pinned posts are ordered by their most recent pin time and appear above the normal homepage timeline.

Pins do not change a post’s URL, its original publish date, or its place in RSS, sitemap, search, archives, or static exports. The Remote Posting API's read catalog lists a pinned post in its usual order and reports its pin state and pin time. Scheduled posts cannot be pinned until they publish. Moving a pinned post to draft, scheduled, or trash unpins it, so it leaves the public pinned area.

## Scheduled posts

The stream composer schedules new Stream Posts. The full editor reschedules saved posts, publishes drafts immediately, or cancels scheduled posts back to drafts. Schedule fields display the configured site timezone, while Bonumark stores the canonical scheduled time in UTC.

Open **Admin → System → Scheduled tasks** after install. Server cron is the recommended runner. Shared-hosting and external services can use the protected web cron endpoint. Public traffic and signed-in browser heartbeat checks remain optional fallback paths. The same shared task runner handles every path and records health plus manual/cron history.

## What you write is kept

The Stream composer, the full editor, Quick edit and Edit Profile keep what you typed when a save is refused, your sign-in ends or the same text was saved first from somewhere else. The composer keeps a text that wasn't posted with your account, and offers it back. With **Enable server autosave and recovery prompts** on in Admin → Settings → Writing, the full editor also saves a copy while you type and offers it after a closed tab.

Admin → System → Recovery finds links that point at `#` and blocks that the editors of v0.5.0 to v0.8.7 rewrote, in its **Links** and **Editor** views, and restores the ones you choose from an earlier revision.

## Local Places

Save the places you check in at in Admin → Content → Places, or from the composer when you are there. A post shows a place by name, as an approximate area or by city only, and saved coordinates stay private.

## Optimize images

Admin → Media → Optimize images makes the smaller sizes for images uploaded before your server could make them. It works in small batches and keeps the originals.

## Optional ActivityPub hosting

ActivityPub is disabled by default. Before enabling it, confirm **Admin → System → System Check** reports a canonical root-level HTTPS URL, domain-root WebFinger routing, OpenSSL, cURL, a protected signing-key secret, and dependable server cron or protected web cron. Reverse proxies must forward the signed federation and digest headers listed in [ACTIVITYPUB.md](ACTIVITYPUB.md). Subdirectory installs require hosting-level domain-root WebFinger mapping and are not automatically accepted. Keep package-managed application code read-only to PHP and grant write access only to the normal Bonumark runtime paths.

After every requirement passes, open **Admin → Settings → ActivityPub**, provision the signing key, verify key health, and then enable federation. WebFinger advertises the single owner actor. Normal publishing can then send Create, Update, and Delete activities after local commits, and accepted remote relationships can appear in the private chronological Following experience.

Pause and delivery suspension are reversible maintenance controls. Permanent federation deactivation is not reversible: it sends Actor Delete, permanently retires the current actor URI, removes it from WebFinger, and prevents it from being enabled again. Bonumark does not create a replacement actor identity.

## Locked-down deployments

If System Check later reports that PHP cannot replace application files, keep the code tree locked and use the owner-run `php scripts/deploy-update.php /path/to/release.zip` workflow when shell access is available. Use the supported [manual software deployment](server/MANUAL-DEPLOYMENT.md) fallback when shell access is unavailable. If PHP cannot install theme ZIPs, use the [manual theme deployment](server/MANUAL-THEME-DEPLOYMENT.md) workflow. The read-only `php scripts/deployment-check.php` helper remains available for independent installed-site verification.
