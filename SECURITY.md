# Security Policy

Bonumark Stream is a self-hosted PHP/MySQL microblog CMS designed to run across conventional shared hosting and server-managed PHP environments.

## Supported versions

| Version | Supported |
|---|---|
| 0.8.x | Yes |
| 0.7.x | Upgrade source only |
| 0.6.x | Upgrade source only |
| 0.5.x | Upgrade source only |
| 0.4.x | No: upgrade with the manual deployment |
| 0.3.x and earlier development builds | No |

## Reporting a vulnerability

Do not open a public issue for a suspected security vulnerability. Use [GitHub private vulnerability reporting](https://github.com/jimlunsford/bonumarkstream/security/advisories/new) for the Bonumark Stream repository. Include a clear reproduction path, affected version, impact, and any safe mitigation you identified.

## Security model

- Until installation finishes, the installer asks for a one-time setup key from `_bonumark_stream/setup-key.php` before it accepts any settings, connects to a database, or runs server checks. Wrong keys are limited per network, database connection failures show one message whatever the cause, and the key file is deleted when installation finishes.
- Admin routes require login and capability checks. Each Admin screen and action is listed with what it needs, and Admin refuses a file it does not list.
- Mutating admin actions use CSRF protection.
- Public comments use CSRF protection and are rate limited per account and per network. The owner can hold a new commenter's first comment for review.
- Public likes are unauthenticated but rate-limited: 30 a minute per browser and per network. Asking which posts a browser liked names at most 100 posts a request.
- Mobile shares are limited to 30 in five minutes per network, and registration to 8 failed attempts an hour per network, username, or email address.
- Search is rate limited per network. The signed-in owner is not limited.
- With analytics on, the collector records a view only of Home, the Stream and its pages up to the last, and a Stream post or Page while it is published, under its own address. It records at most 60 page views in ten minutes from one network.
- Rate limits keep their hits in one database table, as salted hashes of the addresses, networks, accounts, usernames, and email addresses they count by. The installer's setup key limit, which runs before the database is set up, keeps its wrong attempts in `_bonumark_stream/tmp/setup-key-attempts.json`, under a keyed hash of each network, and the file is removed once the site is installed.
- Password reset requests and verification email resends are each limited per account, however a request names it, and per network: 5 an hour each. A refused password reset request gets the usual answer and sends no email. A verification email that cannot be sent gets the usual answer too, the error goes to the site's error log, and the link sent before keeps working.
- A password reset request or a verification email resend whose text holds an `@` finds an account by its email address only; any other text finds one by its username only.
- Registration creates at most 10 accounts a day from one network, and the site sends at most 50 verification emails a day. Email address changes are limited to 5 a day per account, and a commenter's also to 5 a day per network, counted whether or not the new address is in use. The owner's account has only its own limit.
- Sign-in attempts are throttled per username and network, and per network across usernames, with a delay that doubles after each further failure. A username is never locked by itself, so failures from one network do not block the account elsewhere. Remembered devices are not throttled.
- Each signed-in session is bound to the account's credentials. Changing or resetting a password signs out every other session of that account, and Account offers Sign out all other devices. The session that makes the change stays signed in. Neither changes the Remote API's tokens or the mail settings: after either, check the tokens in Admin → Remote Posting, and the server and From Email in Admin → Mail. While From Email is blank, mail is sent from the Admin email in Admin → General.
- A sign-in ends when it has gone longer than PHP's `session.gc_maxlifetime` without a request (24 minutes unless the host sets another value), as a sign-out does, whether or not the host's session cleanup runs. A remembered device signs its browser back in.
- Each signed-in session is bound to the install that signed it in, by a fingerprint made from the security salt and the table prefix, so two installs that share PHP's session store do not accept each other's sessions. A session gets a new form token whenever it signs in or moves to new credentials.
- A password reset link stops working once the account's password changes, Sign out all other devices is used, the account's status changes, or its email address changes, including when a change is asked for.
- Each email address belongs to one account. Changing your own address needs your current password. On Account and Admin → Account, a new address takes effect only after its confirmation link is opened, and until then the change can be cancelled there. Changing or resetting the account's password in any way, Sign out all other devices, and a change of the account's status cancel it too, and its link stops working. When an account asks to change its own address, and again when its own change or removal takes effect, the site emails the address it had, without the new one; an email that cannot be sent is logged and does not stop the change. In Admin → Comments → Commenter accounts, the owner sets an account's address directly, and it takes effect at once, their own included. A change, or a removal, that is still being checked when a password change, a reset, Sign out all other devices or a status change lands is not stored, and no link or notice is sent; the same holds for the owner's change of their own address in the account editor.
- Changing your password or email address, and resetting your own password in Admin, need your current password. So do creating a Remote API token, turning on the Remote API, direct publishing or remote image uploads, turning off publish confirmation, saving a new transport, host, port, encryption, username or From Email in Admin → Mail, though turning mail off does not, and saving a new Admin email in Admin → General, which mail is sent from while From Email is blank. One account may type 5 wrong current passwords in 15 minutes, and commenters on one network 10; past either, the check is refused until the oldest wrong one is 15 minutes old. The owner's account has only its own limit.
- Verification links work only for accounts that are still waiting for email verification.
- Registration is disabled by default unless enabled in settings.
- An invite code's use is counted in the same step that creates the account, so registrations sent at the same moment never use a code more times than it allows.
- Link previews, the images an import or the Remote API downloads, and ActivityPub's requests go only to public addresses. A URL's host may hold no `%` and no character outside ASCII, every address it resolves to must be public, and the connection goes to the address that was checked, on the checked port, through no proxy. Each redirect is checked the same way before it is followed.
- With ActivityPub on, a remote actor or note is accepted only from the address that is its id, and an activity only when its id is on its actor's host.
- With ActivityPub on, the inbox takes at most 120 activities in 10 minutes from one actor, and 300 in 10 minutes and 20,000 a day from one network, of every type, and checks the network's limits before it fetches anything. One network adds at most 5,000 new remote actors a day. Every identifier the inbox keeps is at most 500 bytes. Of a remote actor's profile the inbox keeps only its name, inboxes and key and the avatar and signature algorithms it uses, at most 16 KiB, and it removes an actor nothing refers to 30 days after its last fetch. One network adds at most 1,000 new remote replies a day, each with at most 64 KiB of HTML once cleaned. A note from an account the owner follows keeps at most 64 KiB of HTML once cleaned too, and the inbox caches at most 200 new notes a day from one followed account and 2,000 from one network. Of each activity the inbox keeps the id, the type and the body hash, and only what it reads later: what a follower's `Accept` or `Reject` quotes, and whether a remote reply is public. It removes receipts after 30 days, except those a follower or a remote reply still uses.
- An image finds a Media Library file only by a whole name. In a Commenter's About text and in content sent through the Remote API, it finds a file only by the file's `/media/` address or the name the library keeps it under, not by the name it was uploaded with; the Remote API refuses content that names a file that way. In the owner's own posts, a file the Remote API stored is found the same way, never by the name it was uploaded with.
- Profile pictures and covers are re-encoded without their metadata, as post photos are, and Strict privacy mode refuses one it cannot clean. Pages show a profile picture, cover or Profile photo only through copies made without metadata, never the stored file.
- An image is refused before anything decodes it when processing it would take more memory than PHP has left: 8 bytes for each pixel.
- With Strict privacy on, restoring an export cleans every image again, whatever privacy status the export gives it.
- SVG uploads are blocked.
- Theme packages are code-free. PHP, JavaScript, HTML files, server configuration files, symlinks, and executable code are rejected during theme ZIP installation.
- Upgrade and theme packages are held to their size limits by the bytes written as they are unpacked, not only by the sizes the ZIP lists.
- `_bonumark_stream/` and `scripts/` are protected by `.htaccess` on Apache and LiteSpeed; the package also ships a maintained Nginx configuration example.
- Remote Posting API tokens are scoped and stored as hashes. Creating one needs the owner's current password. A password change and Sign out all other devices leave tokens working; a token is stopped by revoking it in Admin → Remote Posting.
- The Remote API checks a request's token, and the scope its endpoint always needs, before it reads the request body.
- The Remote API's audit log records only requests whose token matches an active token, and nothing while the API is off. Each new entry removes entries older than 90 days.
- The Remote API's rate limit counts each endpoint once, however its address is spelled.
- Without the `media:read` scope, a Remote API token's media reference fields name only media it uploaded itself.
- Web cron is disabled by default. Its key is stored as a keyed hash made with the security salt, and each network may try 10 wrong keys in 10 minutes.
- The SMTP password is stored encrypted with a key derived from the installation security salt in `config.php`, and no export includes it. Admin → Mail warns when an SMTP transport would send the SMTP username and password without encryption. A blank password field keeps the saved password only while the transport, host, port, encryption and username stay the same; saving a change to any of them needs the password again. Saving a new host, port, encryption, username or From Email, or a new transport other than Disabled, also needs the owner's current password, and so does a new Admin email in Admin → General. Changing or resetting an account's password does not change the SMTP password: change it with the mail provider, then in Admin → Mail.
- System Check warns when the security salt in `config.php` is empty, shorter than the installer writes, or the `config.sample.php` placeholder. Bonumark never changes the salt.
- Public sign-in shows the same message for an unknown, pending, or inactive account and a wrong password, and every attempt counts toward the throttle. Sign-in checks a username no active account has against a fixed hash at the cost PHP gives new passwords, so it does the same work as a wrong password, and a wrong password for a stored hash made at a lower cost does that same work too. A password holding a NUL byte signs in to no account. When PHP's default would hash a password differently than its stored hash, signing in stores a new hash of it. Resetting your own password in Admin needs your current password.
- A new password is at least 12 characters and at most 72 bytes, the part of a password bcrypt reads. A longer password set before this limit still signs in.
- An upgrade interrupted after its database migrations begin resumes only with the exact release ZIP that started it, unless the owner explicitly accepts a different package.
- Web requests turn PHP's `display_errors` off as they start, so a visitor never sees PHP's error messages; the error log keeps them. A public page that fails shows a general notice.
- The service worker caches only static files from `assets/`: stylesheets, scripts, and images, fetched with GET. It never caches pages, uploaded media, or anything under `admin/`, `api/`, or `_bonumark_stream/`, nor `account.php`, `profile.php`, or `install.php`.

Nginx deployments should start with `docs/server/NGINX.md` and the shipped configuration example. Other web servers must provide equivalent deny rules for private folders, `scripts/`, and config files. Release packages hold no test scripts. The tools a package keeps in `scripts/` refuse to run outside the command line and must not be exposed through the web server.

## Account model

Bonumark Stream uses two account types: Admin, the sole publisher and site manager, and Commenter, for comment participation and profile/account features. Commenters cannot publish posts, upload media, or access the admin publishing system.

## Remembered devices

The Remember this device option uses persistent device tokens instead of extending the normal PHP session. Token validators are stored hashed in the database, cookies are HttpOnly and SameSite=Lax, Secure is used on HTTPS, and tokens rotate when reused. Each remembered device is bound to its browser family and platform, without version numbers, so a browser update keeps it and its cookie does not sign in from another browser or platform. Signing out forgets this browser's device. Changing your own password, resetting your own password in the account editor, and Sign out all other devices forget every device of the account and remember this browser again under a new cookie, so a copy of its earlier cookie no longer signs in. A password reset by email, a reset of another account's password, a change of an account's status, and deleting an account forget all of that account's devices.

## Cookies

A visitor who is not signed in gets no cookie and no PHP session from viewing pages. A session starts when someone signs in or registers, and sets the session cookie: `bms_session_root`, or `bms_session_` followed by a hash for a site in a folder. It is HttpOnly and SameSite=Lax, Secure on HTTPS, and ends when the browser closes. The site sends it itself, with these settings, whatever PHP's session cookie settings are and when the host locks them, and removes it by the same name and path at sign-out. A session whose cookie was set before with other settings, such as a sign-in kept from before an upgrade, gets the site's cookie in its place the next time its browser visits. A sign-in also ends when it has gone longer than PHP's `session.gc_maxlifetime` without a request: 24 minutes unless the host sets another value. An open Admin page, the full editor and the Stream composer keep it going, and a remembered device signs its browser back in. A browser that has the session cookie, or the remembered-device cookie, keeps its session on every page except the feeds, the sitemap, and `robots.txt`, which never start one. A browser whose cookies match no session and no remembered device gets no session: the site keeps none for it and asks the browser to delete its session cookie. Every page with a session is sent with headers that keep shared caches and the browser from storing it, whatever PHP's `session.cache_limiter` says. PHP keeps a session's file until the host's session cleanup removes it; see [Installation](docs/INSTALL.md#remember-this-device). The installer uses a session while a site is being installed.

When the host turns PHP's `session.auto_start` on, PHP starts a session of its own on every request before the site runs. The site ends it without saving it, takes back its cookie and the cache headers PHP sent with it, and starts its own session, with the settings above, only when a request needs one. System Check warns while `session.auto_start` is on; see [Installation](docs/INSTALL.md#php-sessions).

The sign-in, registration, and password recovery forms, and Admin sign-in, need no session: each carries a token signed with the site's `security_salt`, accepted for two hours, on that form only, and not from a page on another site. Signed-in visitors' forms use their session's token.

Two other cookies are set only by a visitor's own action: the like cookie, `bms_stream_like_key`, when they like a post, so the site can show which posts that browser liked, and `bms_remember` when they sign in with **Remember this device**. Privacy-First Analytics sets no cookie.

## Locked-down deployment boundary

Bonumark does not require the web/PHP process to own or replace application code. When System Check reports that web-based software upgrades are unavailable, keep the application tree locked and use `php scripts/deploy-update.php /path/to/release.zip` as the application owner when shell access is available. The helper uses Bonumark's normal package validation, backup, rollback, migration-recovery, and verification code but never invokes `sudo`, installs a privileged daemon, uses setuid behavior, or elevates the web runtime. Hosts without shell access can use the application-owner/hosting-layer fallback workflows under `docs/server/` rather than broadening PHP write access.

Manual deployments that introduce database migrations must use the owner-run migration workflow after a verified external database backup. Because MySQL/MariaDB DDL can auto-commit, do not roll application code backward after a migration phase may have begun; resume the same target release instead.
