# Bonumark Stream Roadmap

The project-level plan: where the code stands, what the next release holds, what comes after it, and the decisions that shape more than one piece of work. Last updated 2026-12-24.

## How To Use This File

- **Read it first** when starting a Work item, after `CLAUDE.md`.
- **Each Work's merge updates it:** the Current State and Backlog sections, in the same PR.
- **A decision that spans more than one Work, or sets direction,** goes in the Decision Log with its date and reason. A decision that only affects one Work stays in that Work's PR description.
- **This file is public.** It never says which build runs on which site, never names a server, and never describes a security finding. Security findings are tracked privately by the owner.

Other records:

| What | Where |
|---|---|
| Standing rules | [`CLAUDE.md`](../../CLAUDE.md) |
| What each Work changed and why | Its pull request description |
| Release notes | [`docs/releases/`](../releases/) |
| Every delivered build, by version, commit and SHA-256 | [`BUILDS.json`](../../BUILDS.json) |
| The build checklist | [`CONTRIBUTING.md`, Building a release](../../CONTRIBUTING.md#building-a-release) |
| Supported platforms and browsers | [`docs/COMPATIBILITY.md`](../COMPATIBILITY.md) |

## Current State

As of 2026-12-24:

- **Latest public release:** [v0.8.3](https://github.com/jimlunsford/bonumarkstream/releases/tag/v0.8.3), published 2026-11-04.
- **Latest delivered build:** v0.8.11 (`7e065e4`), a development build, delivered 2026-12-20. Not a public release. It packages Works 71 to 75.
- **`main`:** `VERSION` reads 0.8.11.
- **Next build number:** 0.8.12.
- **Active Work:** none. The first area, Accounts and Sessions, is done. The second area, Public Pages, Feeds and Search, is reviewed, and Works 76, 77A and 77B made its first fixes. Next: Works 78 and 79, then that area is checked again, by a fresh review, until it comes back clean. When to build 0.8.12, and a public release, are the owner's call.
- **Upgrades:** supported from v0.5.0 and newer. Older sites use the manual deployment.

## Next Release

**Version:** 0.8.12, not built yet. When to build it is the owner's call. v0.8.11 was delivered as a development build on 2026-12-20 (see [`BUILDS.json`](../../BUILDS.json)); whether a build becomes a public release is the owner's decision.

**Scope:** Works 76, 77A and 77B, merged since v0.8.11 (see Done Since v0.8.11), and the Works that follow them.

### Done Since v0.8.11

These ship in v0.8.12.

| Work | PR | What |
|---|---|---|
| 76 | [#132](https://github.com/jimlunsford/bonumarkstream/pull/132) | Public Pages, Feeds and Search, the second area, its first fixes: once the owner opens Admin over HTTPS on a site whose address says `http`, every account link the site mails says `https`, and Admin → General and System Check say so and offer to change the site's address to `https`, with the current password; Publish, Move to Drafts, Move to Trash, both quick edits, the full editor's save and a scheduled post going out hold a post while they write it, so two changes at the same moment no longer undo each other, and a post's row and its tags are stored together or not at all; a public page that can't be made, because the database can't be read or for any other reason, answers with a notice that no cache keeps, never an empty site or a missing post; a finished sitemap is kept for five minutes and made by one request at a time, and any change to what it lists ends that at once; a post in Trash leaves its address to others, and Restore gives it back; Admin → Analytics counts every page and domain, shows a domain as it is, leaves the site's own address out of the referrers, and sorts Android tablets and Edge on phones as what they are; every page names UTF-8 itself, whatever character set the host gives PHP; the mobile share target takes a share the browser says no website started |
| 77A | [#133](https://github.com/jimlunsford/bonumarkstream/pull/133) | Public Pages, Feeds and Search, its second fixes: a Stream Post's Internal title, search title and description are made again from the post at each save in the full editor and both quick edits, while they are still what the site made, and so is the address of a post that was never public, and what the owner wrote stays letter for letter; the full editor says at Slug when a public address names a place the post no longer shows, and keeps unsaved text with a draft whose address changes; a scheduled post restored from Trash after its time comes back as a draft, and Admin says so; the public menu, and the Static Site Export's, show only published Pages, and Navigation says which items visitors don't see, and why; the composer, the full editor and Quick Edit say that a blank Slug takes the Internal title's words; with ActivityPub on, an edit or a Publish whose turn comes after the post moved to Drafts or Trash records nothing for followers; five of CI's checks no longer fail by chance |
| 77B | [#134](https://github.com/jimlunsford/bonumarkstream/pull/134) | Public Pages, Feeds and Search, its third fixes: with ActivityPub on, each try to send a post sends the text it has by then, and none is made once the post is withdrawn, a post moved to Drafts and published again at the same moment stays with followers as it is stored, and two posts published at the same moment are both sent; the address of a post that was never public follows its text or its place also when it ends in a number; a menu link to one of the site's Pages counts at the site's address in any spelling, and the Static Site Export links to the owner's Profile only when a visitor would see it; a draft an import brings keeps no time that is still to come, and Import says that a private WordPress post's address comes from WordPress; a menu label is cut between letters, and a menu that can't be written is refused; an imported tag is told apart by its name, in any script; the account page, opened on its own, says that it can't be shown when anything it shows can't be read, its answer to a form or a mailed link says what became of it either way, and nothing is written over a stored Profile that can't be read; Restore, Delete for good, Empty Trash and the bulk delete each hold the post they work on, and say when it has left Trash; avatar initials show in every script; a save clears autosave's copies on a site in a folder with a space in its name |

### Done Since v0.8.10

These ship in v0.8.11, delivered as a development build on 2026-12-20.

| Work | PR | What |
|---|---|---|
| 75 | [#130](https://github.com/jimlunsford/bonumarkstream/pull/130) | Accounts and Sessions, its fifth fixes: where PHP can't give a session a new ID, as once a page has begun its output, a sign-in, a remembered device's return, a password change and Sign out all other devices keep nothing under the ID the browser had, and the browser signs in again; when two changes to an account's password or devices meet, the first to be stored applies, and the other asks to sign in again; a resent verification link is kept only while its account is still the one it was mailed to; both sign-in forms offer Sign out every other device, off by default; the sign-in, account and Admin account pages read their fields only as text; a status change and a reset or an email change wait for each other; an email change stops the account's reset links before its mail goes out, and again as it is confirmed; the docs say the site takes any session another Bonumark Stream site made in a shared session folder, without that site's sign-in. |
| 74 | [#129](https://github.com/jimlunsford/bonumarkstream/pull/129) | Accounts and Sessions, its fourth fixes: signing in, a remembered device's return, every page and the installer work where the host turns PHP's `session.upload_progress.enabled` on, and System Check's PHP sessions row and the installer warn while it is on; the site resumes only a session it made itself, whatever PHP's `session.use_strict_mode` is; a sign-in kept from before the upgrade gets a new session ID at its next visit and stays signed in; the install guide says PHP's upload progress writes session files the site never uses, and advises turning it off; the site reads its session and remembered-device cookies only as text, and System Check's new PHP error messages row warns while PHP's `display_errors` is on; a password reset stops as soon as a remedy is used, even while its form is being sent, and a reset that can't store its password says so. |
| 73 | [#128](https://github.com/jimlunsford/bonumarkstream/pull/128) | Accounts and Sessions, its third fixes: the site sends its session cookie itself, in place of PHP's, with its own name and path, Secure on HTTPS, HttpOnly and SameSite=Lax, whatever PHP's session cookie settings are and whether the host locks them; a session whose cookie the site didn't send, or sent with other settings, gets the site's cookie the next time its browser visits; signing out removes the cookie by the same name and path; System Check's PHP sessions row says when the host locks a session cookie setting; saving a new From Email in Admin → Mail, or a new Admin email in Admin → General, asks for the owner's current password. |
| 72 | [#127](https://github.com/jimlunsford/bonumarkstream/pull/127) | Accounts and Sessions, its second fixes: with PHP's `session.auto_start` on, the site ends the session PHP starts before the site runs without saving it, takes back its cookie and cache headers, and uses its own session, with its own cookie settings, only when a request needs one, and System Check warns while it is on; creating a Remote API token, turning on the Remote API, direct publishing or remote image uploads, turning off publish confirmation, and saving a new transport, host, port, encryption or username in Admin → Mail ask for the owner's current password; an email change, a removal of the address and the owner's change of their own address in the account editor are not stored when a password change, a reset, Sign out all other devices or a status change lands while they are checked; the docs say to check the tokens and the mail settings after a password change or Sign out all other devices. |
| 71 | [#126](https://github.com/jimlunsford/bonumarkstream/pull/126) | Accounts and Sessions, the first area reviewed: every page that starts or resumes a session is sent with no-cache headers, whatever PHP's `session.cache_limiter` says; every password change and reset, Sign out all other devices and every status change cancel an email change waiting for confirmation, and a status change also stops the account's unused password reset links; Account and Admin → Account can cancel a waiting change, and the account editor shows it; the site emails an account's current address when a change of it is asked for and when it takes effect, without the new address; Admin → Mail asks for the SMTP password again before it saves a new transport, host, port, encryption or username; a verification email that cannot be sent gets the usual answer, and the link sent before keeps working; commenters on the owner's network no longer count toward the owner's current-password and email-change limits; a wrong password for a stored hash made at a lower cost does the same work as any other; a cookie that matches no session and no remembered device leaves no session behind; the sign-in forms and Settings → Reading say a remembered device lasts its days after it was last used, and the install guide says how to check that the host's session cleanup reaches the session folder |

### Done Since v0.8.9

These ship in v0.8.10, delivered as a development build on 2026-12-18.

| Work | PR | What |
|---|---|---|
| 70 | [#124](https://github.com/jimlunsford/bonumarkstream/pull/124) | Notes from the accounts the owner follows: with ActivityPub on, such a note keeps at most 64 KiB of HTML once cleaned, as a remote reply does, wherever the site caches it, the owner's like, boost or reply of a note included; the inbox caches at most 200 new notes a day from one followed account and 2,000 from one network, its followed accounts together, and answers past either with HTTP 429 before it fetches or stores anything; updates and deletions of notes the site keeps are not counted; a note whose link is longer than 500 bytes is kept, and links to its id |
| 69 | [#123](https://github.com/jimlunsford/bonumarkstream/pull/123) | The backlog decided for 0.8.10: with ActivityPub on, the inbox keeps of a remote actor's profile only what the site uses, at most 16 KiB, and of each activity only what it reads later; every identifier it keeps is at most 500 bytes, and identifiers stored before keep working; a reply keeps at most 64 KiB of HTML once cleaned; it checks the limit of 300 activities in 10 minutes from one network before it fetches or stores anything, and takes at most 20,000 activities, 5,000 new actors and 1,000 new replies a day from one network; a new scheduled task removes a remote actor nothing refers to, 30 days after it was last fetched, and the scheduled tasks bring what earlier versions kept down to the same rules; a site in a folder whose name has a space can be signed in to, as its cookies now have the folder's path as a browser sends it; a request PHP's cURL cannot set up is not made, and the installer and the WordPress importer say when PHP's cURL is too old; Markdown Folders leaves out a file whose slug a scheduled post has, and names that post; the place previews show a City only place as the post does; the installer no longer stores the unused setting `version`, and migration 0044 removes it; every pull request's upgrade test upgrades from v0.8.3 and v0.8.9; a test tree whose build fails leaves no folder behind; two tests that failed now and then no longer do |

### Done Since v0.8.8

These ship in v0.8.9, delivered as a development build on 2026-12-17.

| Work | PR | What |
|---|---|---|
| 68 | [#121](https://github.com/jimlunsford/bonumarkstream/pull/121) | The backlog decided for 0.8.9: in the owner's posts and imports, an upload name finds only a Media Library file no Remote API token stored, and a token's file is still found by its stored name and its `/media/` address; scheduled publishing keeps going when one post cannot publish: the scheduler skips that post, publishes the rest, and the Dashboard and System Check name it, publishing and scheduling refuse a slug another post holds and name that post, and Restore as Draft takes a slug free in every status; saving a scheduled post without changing its minute keeps its seconds; a missing Stream Post or Page answers 404 inside the theme's layout; ActivityPub makes addresses absolute only in real tags, so text that looks like an attribute stays as written; Recent API activity records a status check once its answer is built, and a repeated request as its stored answer ended; the read API gives a post from before v0.5.23 the time its page shows; the composer's and Quick edit's browser copies belong to their install, and signing out deletes only that install's; link previews, remote media imports and ActivityPub's requests need libcurl 7.49 or later and say so, and System Check shows libcurl's version; the editor's panes leave out an `<img>` whose address has no quotation marks, as the page does; the read API leaves `content_hash` out on a site without a usable security salt; Approximate area shows a place's region or country, never its name, and a check-in's generated text follows; a build first rebuilds the last delivered build and stops if this machine's `git` makes other bytes; the ActivityPub and importer docs call Bonumark Stream a publishing platform |
| 67 | [#120](https://github.com/jimlunsford/bonumarkstream/pull/120) | The README follows the project README standard: screenshots, what Bonumark Stream does with a link to the document behind each part, how it was built, how to run it, its status, its documents, the license and credits, and the maintainer; the feature lists move to `docs/FEATURES.md`, and what only the README said moves to the documents it belongs in; `LICENSE` holds only the license text, so GitHub recognizes AGPL-3.0, and the project's notice is in `NOTICE`, which finishing an upgrade installs where an earlier upgrader left none; a README check in CI keeps the sections, headings, version lines and links right |

### Done Since v0.8.7

| Work | PR | What |
|---|---|---|
| 49 | [#72](https://github.com/jimlunsford/bonumarkstream/pull/72) | Import federation safety, scheduled-post federation, subfolder URLs, Apache media endpoint |
| 50 | [#75](https://github.com/jimlunsford/bonumarkstream/pull/75) | Large export and import; posts published before ActivityPub |
| 51 | [#76](https://github.com/jimlunsford/bonumarkstream/pull/76) | Pre-build fixes from the code-health audit |
| 52 | [#77](https://github.com/jimlunsford/bonumarkstream/pull/77) | Large archives, public side: each page loads only what it shows |
| 53 | [#78](https://github.com/jimlunsford/bonumarkstream/pull/78) | Large archives, import and export |
| 54 | [#79](https://github.com/jimlunsford/bonumarkstream/pull/79) | Admin errors and times |
| 55A–C | [#81](https://github.com/jimlunsford/bonumarkstream/pull/81), [#80](https://github.com/jimlunsford/bonumarkstream/pull/80), [#82](https://github.com/jimlunsford/bonumarkstream/pull/82) | Import fixes; accounts, throttles and smaller fixes; sessions and the forwarded HTTPS header |
| 56 | [#83](https://github.com/jimlunsford/bonumarkstream/pull/83) | Palette consistency |
| 57 | [#84](https://github.com/jimlunsford/bonumarkstream/pull/84) | Dead Admin CSS |
| 58 | [#85](https://github.com/jimlunsford/bonumarkstream/pull/85) | One source for the bundled theme CSS |
| 59A–F | [#86](https://github.com/jimlunsford/bonumarkstream/pull/86)–[#91](https://github.com/jimlunsford/bonumarkstream/pull/91) | The editor's Markdown round trip; JavaScript cleanup; nested lists; Link Recovery; Editor Recovery; import fidelity |
| 60 | [#92](https://github.com/jimlunsford/bonumarkstream/pull/92) | Dead PHP and load order |
| 61 | [#93](https://github.com/jimlunsford/bonumarkstream/pull/93) | Release tooling and the build ledger |
| 62A | [#94](https://github.com/jimlunsford/bonumarkstream/pull/94) | Upgrades from every supported public release finish in one pass |
| 62B | [#95](https://github.com/jimlunsford/bonumarkstream/pull/95) | One shared test harness; tests that check behaviour, not attributes |
| 62C | [#97](https://github.com/jimlunsford/bonumarkstream/pull/97) | Test coverage; behaviour tests in place of the smoke test's source-text checks |
| 62D | [#98](https://github.com/jimlunsford/bonumarkstream/pull/98) | CI and the release package: every suite runs in the extracted package; PHP 8.4 and 8.5 database jobs; the tests leave the release ZIP |
| 63 | [#99](https://github.com/jimlunsford/bonumarkstream/pull/99) | Docs: stale statements fixed; statements about specific installs removed; a PHP reload note for command-line and manual upgrades; history archived; one write-up per build; the API's capabilities, 405 and 500 responses; a Markdown reference linked from Admin Help; the installer's default tagline |
| 64A | [#100](https://github.com/jimlunsford/bonumarkstream/pull/100) | Rate limits share one database store (migration 0039); search has a rate limit; likes and the Remote API answer HTTP 429 with Retry-After; for password reset and registration, requests a limit refuses count against the network only; one hashing helper; System Check reports the security salt |
| 64B | [#101](https://github.com/jimlunsford/bonumarkstream/pull/101) | One helper each for outbound requests, ZIP checks, and secrets; the API's media upload removes its temporary file; a media upload without a file answers `media_file_required`; a retried API request creates one post; a share sent while signed out reaches the composer after a later sign-in, under a notice, with at most 200 waiting (migration 0040); pending account counts on MySQL; likes use the table from the migrations; Theme Settings saves the theme it shows |
| 65A | [#102](https://github.com/jimlunsford/bonumarkstream/pull/102) | Markdown rendering: line breaks show, and imports keep `<br>` as one; alt text and titles show `&` as `&`; imports treat an image inside a link as an image; links with parentheses keep their address; addresses in angle brackets are read, on one line, with each space written as `%20`; a bare address ends before a quotation mark or an angle bracket; heading ids unchanged; a test checks each sentence of the Markdown reference against the renderer |
| 65B | [#103](https://github.com/jimlunsford/bonumarkstream/pull/103) | CI runs each database setup in parallel parts: one list of each setup's tests, cut into three parts by their measured times; each setup keeps its check, which passes only when every part passed and every test ran in exactly one part; npm and the earlier release ZIPs are cached; one test runs locally the way CI runs it |
| 65C | [#104](https://github.com/jimlunsford/bonumarkstream/pull/104) | Display and small fixes: saving a post keeps a waiting Markdown Folders file; Midnight Ledger 1.9.10 draws a Stream Post's code block as one block, shows a pinned post's border, fills each gallery tile with its photo, and keeps the like row's layout while the like message shows; pinning a post that is not published says so; the place editor shows its pin only with a label; the page stays still behind the photo viewer in any theme; Edit Profile is titled Edit Profile; Quick edit gives focus back; the live URL warning waits for a slug change; the Profile editor's Add buttons hide at their limits; pages without a favicon name an empty icon, so the browser asks for no missing `/favicon.ico`; the service worker test waits on the icon request |
| 65D | [#105](https://github.com/jimlunsford/bonumarkstream/pull/105) | Markdown follow-ups: a generated description leaves no stray `)` from a link address with parentheses; single-quoted images show; a first line with spaces before its `#` shows as text, as it does further down; the editor keeps up with long runs of spaces, and shows an image address that goes on over the next line and a line join between `(` and `<` as the public page does; an address in angle brackets is an address, even when it starts with `img`; an image named by its upload name shows the library file, and a lookup that fails is logged; image addresses with spaces work without angle brackets, and imports copy those images; a tab in an address is written as `%09`; a test shows that permanently deleting a trashed post or Page keeps a waiting Markdown Folders file; the sign-in page names the site's icon; the test server answers a missing static file with 404, as the shipped rules do |
| 65E | [#106](https://github.com/jimlunsford/bonumarkstream/pull/106) | Revisions: Pages keep revisions (migration 0041), listed, compared and restored on the Stream Post screens, and Link Recovery and Editor Recovery read them; the Full export carries every revision and the files earlier versions kept in `content/revisions/`, and Import restores them; restoring a revision saved by v0.8.7 makes its short title, search title and description again; Editor Recovery gives the same result with PHP's JIT on, a check runs its tests on PHP 8.4 and 8.5 with the JIT in function mode, and the PHP 8.4 and 8.5 setups run with the JIT on; image sizes write a space in a file's name as `%20` |
| 65F | [#107](https://github.com/jimlunsford/bonumarkstream/pull/107) | Admin addresses content by its id: the editors, Quick edit, Preview, Revisions, and every action and bulk action on a Stream Post or a Page name it by its id; an older address by section and file still works, a page opened by it redirects to the new address, and a form sent from it is still accepted; public URLs, feeds, the API, exports and imports are unchanged; restoring a revision whose text is only in its file under `content/revisions/` restores that text |
| 65G | [#108](https://github.com/jimlunsford/bonumarkstream/pull/108) | Duplicated logic and the script split: one implementation each for profile images, Stream and Page sync, publishing and unpublishing, slugs, byte sizes, JSON response headers and timestamps, with every page and stored value as before; signed-out visitors download no composer or editor code, 45.6 KB of script on Home, a Stream Post or a Page instead of 106.6 KB on Home, and the composer loads the Local Places picker when it opens; unused code and CSS removed; the installer and the sitemap's styled view name the site's icon; a heading whose id joined words across a tag or held a link's address gets a clean id and keeps the old one as a second anchor; Revisions and Compare read a revision's file as Restore does; publishing an unknown post says it was not found; restoring a Page from Trash gives back its old id when no row holds it; the Stream's Quick edit and Move to trash check the edit permission before looking up the post |
| 65H | [#109](https://github.com/jimlunsford/bonumarkstream/pull/109) | Share images: a Share image in Site identity, chosen from the Media Library, for every public page without an image of its own; every public page names its Twitter card, and a Stream Post's featured image is also its `twitter:image`; a featured image with a full address, as WordPress imports keep, is named once; Profile pictures, covers and photos are shown, exported and deleted only from inside their own folders, and replacing a picture or cover deletes the old file only after the new one is saved |
| 65I | [#110](https://github.com/jimlunsford/bonumarkstream/pull/110) | File splits: `functions.php`, `database.php`, `media.php`, `profiles.php`, `auth.php` and `importers.php` split into files by topic, as pure moves, each still loading its parts so no other file's `require` changes; with ActivityPub on, a site in a folder gives addresses with the folder once; the Settings index names Site identity's share image; the service worker test holds the manifest until the worker controls the page, so its app icon check no longer depends on timing |
| 66A | [#111](https://github.com/jimlunsford/bonumarkstream/pull/111) | Content fixes from the closing audit: a Remote API request always creates a new post, and stores a line separator in a value as a space; a value holding `Å---` stays whole; Publish, Move to Drafts, restoring and Quick Edit keep what they do not change, such as a post's Local Place, tags and link preview; comments go to the Stream Post when a Page has the same slug; revisions follow their post after its slug changes, and Restore Over Current restores over that post; Restore needs a revision with text; Install Theme and Import refuse file names that hold a script extension anywhere, Theme Health reports them, and upgrades bring the media and theme folders' server rules up to date, keeping a copy edited on the site and reporting it in System Check; the Nginx example refuses such names in those folders; an export continued after a stopped step holds each row and post once; a strict release rehearsal is compared with the commit it started from, and its check fails unless every part decided strict |
| 66B | [#112](https://github.com/jimlunsford/bonumarkstream/pull/112) | Accounts, sign-in and mail fixes from the closing audit: a password change, Sign out all other devices and resetting your own password forget every remembered device of the account and remember this browser under a new cookie, and deleting an account forgets its remembered devices; password reset and verification email requests are limited per account, however a request names it, and per network; registration creates at most 10 accounts a day per network, the site sends at most 50 verification emails a day, and email changes are limited per account and per network; a password change, Sign out all other devices and an email change stop unused password reset links; sign-in checks every username the same way, refuses a password holding a NUL byte, and stores a new hash when PHP's default changes, and a new password is at most 72 bytes; a session gets a new form token whenever it signs in, and is tied to the install that signed it in; web cron checks its key with a keyed hash, with a limit on wrong keys per network; an upgrade backup's copy of `config.php` has mode 0640; visitors never see PHP's error messages, and a profile page that fails shows the general notice; wrong current passwords are limited per account and per network; a single-use invite code creates one account, however many registrations send it at once; Admin opens only the files it lists; Admin → Mail warns when the SMTP login is sent unencrypted |
| 66C | [#113](https://github.com/jimlunsford/bonumarkstream/pull/113) | Network, ActivityPub, media and Remote API fixes from the closing audit: link previews, downloaded images and ActivityPub requests connect to the address they checked, through no proxy, and refuse a host holding `%` or a character outside ASCII; likes, mobile shares and registration attempts count by network; with ActivityPub on, a stored activity is served only while its post is published in its generation, the inbox counts every activity type and keeps receipts for 30 days, and a remote document or activity is accepted only from where its id says (migration 0042); images find Media Library files only by whole names; profile pictures and covers are stored without their metadata, and pages show only cleaned copies; an image too large for PHP's memory is refused before it is decoded; upgrade and theme packages are held to their size limits as they unpack; restoring an export in Strict privacy mode cleans every image again; the Remote API checks the token before it reads the request, keeps only requests with a valid token in its audit log, and removes entries older than 90 days as it records new ones, counts each endpoint once however it is spelled, lets a token's media reference fields name only media it uploaded unless it has `media:read` (migration 0043), frees an idempotency key left processing past its expiry, checks a post whole before it stores its media, with at most four items, and writes brackets in alt text as parentheses; page text with `$` or `\` shows as written in the page head; the first image of the Stream keeps its alt text and title; asking which posts a browser liked names at most 100 posts; analytics records only what the site shows, at most 60 views in ten minutes from one network; password reset and verification resend read an email address as an address |
| 66D | [#114](https://github.com/jimlunsford/bonumarkstream/pull/114) | Code health, the bundled theme, docs and release tooling from the closing audit: the media picker uploads a file once and inserts it once; Midnight Ledger 1.9.11 draws a 2px outline in its accent around every control reached with Tab, its current-page links follow the accent, and selectors for markup core never emits are gone; every Admin color comes from its tokens, and core's error text reads at 4.5:1 or more; Find nearby works again after a location failure, a refused Like is sent once, the Profile photo Move buttons keep keyboard focus, and the autosave label shows the right time; Trash names the site's time zone; moving a Page to Trash is one step and keeps its text; Compare opens long posts, with a plainer view past 1,000,000 line pairs; code spans and fenced code stay as typed; audio and video on other sites show as links; with ActivityPub on, an edit withdraws the text it replaced; feeds leave out characters XML does not allow, and search results are not indexed; mbstring is required, and the installer and System Check say so; likes and mobile sharing check the site's host as sign-in does, so they work behind a proxy; imports download an item's images before writing it; the Markdown link check runs in the lint jobs; a build no longer depends on the builder's git settings; the upgrade check also compares the media, commenter, comment and place it creates, the settings, `config.php` and a custom theme, and the docs name the versions it tests; the docs, code comments and help text say what the code does, among them that the Database and Full exports hold a copy of the whole database, accounts and password hashes included; Theme Health warns about a theme with no stylesheet |
| 66E | [#115](https://github.com/jimlunsford/bonumarkstream/pull/115) | Follow-ups to the closing audit: the Following page shows audio and video on other sites as links, as posts do; a Remote API post that was saved before its request failed keeps the request's idempotency key, so a retry with that key gets the same answer and creates no second post; the loops that counted down, in link recovery, Editor Recovery, front matter and the importers, now count up, as PHP's JIT can compute such loops wrongly |
| 66F | [#116](https://github.com/jimlunsford/bonumarkstream/pull/116) | Follow-ups to the closing audit: a sign-in, the owner's or a commenter's, ends when it has gone longer than PHP's `session.gc_maxlifetime` without a request (24 minutes unless the host sets another value), whether or not the host's session cleanup runs, and a remembered device signs the browser back in; the full editor, the Stream composer and a comment form keep the text being written when a sign-in ends; an upgrade backup's copy of `config.php` is never easier to read than `config.php`; a post's featured audio and video on other sites show as links; Recent API activity lists post requests that end in the general 500 |
| 66G | [#117](https://github.com/jimlunsford/bonumarkstream/pull/117) | Follow-ups to the closing audit: Recent API activity also lists reads of the Stream, media uploads and media imports that end in the general 500; Quick edit keeps an edit across the end of a sign-in: signed in again by a remembered device, it saves; signed out, it stays open with the edit and says so, the browser keeps the edit until it is saved or cancelled, and Quick edit opens with it the next time the post shows while the owner is signed in; signing out deletes the browser's copy |
| 66H | [#118](https://github.com/jimlunsford/bonumarkstream/pull/118) | Fixes from the closing audit's rerun: a Remote API post's captions name library files by the same rule as its content, before anything is stored; a password change, a reset, Sign out all other devices or a change of an account's status also ends what was under way: a sign-in still checking the earlier password remembers no device, and a remembered device signing back in at that moment signs nobody in; a reset link or a status change that cannot forget the remembered devices changes nothing and says so; a comment refused because the browser signed in again after its form opened is sent again on its own only when the same account is signed in, and otherwise its text goes back in the form, which says the browser is now signed in to another account; feed descriptions are escaped as HTML, and characters XML does not allow are left out of each value; turning Remember this device off forgets every remembered device, as a line by the checkbox says; `config.php` and the upgrade backup's copy of it are never easier to read than their mode, even while they are written; the read API leaves out a place's category; display names are one line of at most 120 characters, and the verification, new address and password reset emails greet without the name; the docs say what the code does, among them what happens to an active theme that holds a file a theme cannot hold, which files Install Theme refuses, and what `media:read` limits. The closing gate's last fixes: a post the Remote API creates is marked `remote_api: "1"` in its front matter, and shows its images as they were sent for as long as it exists, so a file uploaded later never shows in it; the read API's `content_hash` is keyed with the site's security salt and still changes whenever the post changes; a check-in with no text and no media is named after its place as the post shows it: the city for City only, the area for Approximate area, and the place's name only for Place name and city |

### Left Before A Public Release

Details are in the Backlog.

1. The owner's call on a public release, its notes, its tag and the "Latest" marker

### Gates

- **The closing audit:** it ran, and ran again. Works 66A to 66H fixed what both runs found, or it is explicitly decided, and Work 66H made the gate's last fixes. The gate is closed.
- **The strict release path passes on the packaging branch.** That includes upgrades from every supported public release, run with each release's own upgrader.
- **All eleven CI checks pass:** the path filter, the PHP 8.4 and 8.5 lint jobs, the six database setups, each of which passes only when all its parts pass, and the two JIT checks, which run the Editor Recovery tests on PHP 8.4 and 8.5 with opcache's JIT in function mode.
- **The owner gives a separate go for each of these:** the build, each delivery, and any public release, tag or "Latest" marker.

## Backlog

In priority order. Status: **decided** (the owner approved it), **proposed** (planned, awaiting the owner), **idea** (not planned). Everything below is decided today.

1. **The closing audit's fixes.** Decided, in Works 66A to 66D (see the Decision Log), and the follow-ups, in Works 66E to 66H. All eight are done.
2. **The final strict rehearsal and the closing audit's rerun.** Done: Work 66H fixed what the rerun found, and ran the rehearsal on its head.
3. **The closing gate's last fixes.** Done, in Work 66H, as the owner decided them. The gate is closed.
4. **The build, 0.8.8.** Done: delivered on 2026-12-15 as a development build. A public release, its tag and the "Latest" marker each need the owner's go.
5. **The backlog decided for 0.8.9.** Done, in Work 68.
6. **The build, 0.8.9.** Done: delivered on 2026-12-17 as a development build. A public release, its tag and the "Latest" marker each need the owner's go.
7. **The backlog decided for 0.8.10.** Done, in Works 69 and 70.
8. **The build, 0.8.10.** Done: delivered on 2026-12-18 as a development build. A public release, its tag and the "Latest" marker each need the owner's go.
9. **The area-by-area reviews.** Decided, after the 0.8.9 build: one area of the code at a time, each reviewed, fixed and checked again until it comes back clean, then marked done. Accounts and Sessions first: reviewed, its fixes made in Works 71 to 75, Works 74 and 75 after its first and second rechecks, and its third recheck came back clean, so its reviews are done. Public Pages, Feeds and Search second: reviewed, and its first fixes made in Works 76, 77A and 77B; Works 78 and 79 come next, and then its recheck.
10. **The build, 0.8.11.** Done: delivered on 2026-12-20 as a development build. A public release, its tag and the "Latest" marker each need the owner's go.

The order of the 65+ block was decided on 2026-12-07, and its numbering, 65C to 65H, on 2026-12-12. On 2026-12-13 share images joined it as 65H, before the file splits, which became 65I (see the Decision Log); 65I closed the block. In the 65+ block, a fix that changes how Markdown renders updates the [Markdown reference](../MARKDOWN.md) in the same PR; the reference describes today's rules.

## Decision Log

Each entry spans more than one Work or sets direction. A superseded entry stays, marked as superseded.

### 2026-11-25: The Admin Is Black And White
- **Decision:** pure black background, white text, neutral grays, white primary buttons. Hue only for status. Recorded in `CLAUDE.md`.
- **Reason:** the v0.8.4 Admin redesign's tinted dark palette read as greenish.
- **Rejected:** keeping or retuning the tinted palette.

### 2026-11-26: Audit Before Any Public Release
- **Decision:** a security audit and a code-health audit of all earlier work, before any public release.
- **Reason:** review everything built so far before shipping more.

### 2026-11-26: Security Audit Calls
- **Decision:** themes may not ship SVG files; Export is labeled content-only, not a backup, and its round-trip losses are fixed; no release signing for now; the Sendmail path moves to `config.php`; sign-in throttling is per IP address plus username, with delays.
- **Reason:** not recoverable.
- **Rejected:** a hard lock on the username alone (reason not recoverable).

### 2026-11-30: v0.8.7 Stays A Development Build
- **Decision:** no public release of v0.8.7. On 2026-12-06 the draft PR that would have recorded it as public ([#71](https://github.com/jimlunsford/bonumarkstream/pull/71)) was closed. The next public release follows the code-health audit.

### 2026-12-01: Every Audit Item Before The Build
- **Decision:** every code-health audit item, and every finding added while working them, is worked before a new build, any site upgrade or any release.
- **Reason:** one clean release.
- **Reconfirmed:** 2026-12-06, when the whole later block (now 65+) stayed before the build; and 2026-12-07.
- **Rejected:**
  - 2026-12-06: moving the refactors after the release while keeping the display fixes before it.
  - 2026-12-07: a shorter path that would move the test, CI and refactor work after the release. That path was about two days faster; the owner chose one clean release instead.

### 2026-12-06: Works 64 And 65 Combined
- **Decision:** security hardening, rate limiting and the related invariants are one Work.
- **Reason:** they change the same code.
- **Supersedes:** separate Works 64 and 65 in the original audit plan.

### 2026-12-06: Conditional Merge In Work Prompts
- **Decision:** each Work prompt carries the owner's merge go on one condition. Merge when every check passes, every CI job passes on the PR head (six jobs then; nine since Work 62D, and a change to repository-only documents runs three), and nothing in the report needs the owner's decision. Otherwise, stop at the draft PR.
- **Reason:** saves a full round trip on Works with nothing to decide.
- **Rejected:** the owner reads every report before any merge (slower).

### 2026-12-06: Every Public Install Is In Scope
- **Decision:** design, testing and upgrade support cover anyone who installs a public release.
- **Supersedes:** an earlier working assumption that the owner's own sites were the only installs (date not recoverable).

### 2026-12-06: Install Places Are Private
- **Decision:** where a build is installed stays out of the repository. `BUILDS.json` holds only public facts, and the ledger tool refuses anything else. Recorded in `CLAUDE.md`.
- **Rejected:** recording install places in the ledger. Briefly done in Work 61, removed before its merge.

### 2026-12-06: The Next Build Is 0.8.8
- **Decision:** the next build is 0.8.8. Test packages built in disposable local sites, never pushed or delivered, don't use up a number. Recorded in `CLAUDE.md`.
- **Reconsidered 2026-12-07:** the owner weighed making the next build 1.0.0-rc1 and kept 0.8.8.
  - Every supported release's upgrader would have accepted 1.0.0-rc1.
  - It would have meant release-tool changes, and a stability promise for the Remote Posting API, the theme contract, the export format and the upgrade path.
  - 1.0.0 stays open for a later build.

### 2026-12-13: Share Images Join The 65+ Block
- **Decision:** share images and the Profile image fixes join the 65+ block as 65H, before the file splits, which become 65I.
- **Reason:** the file splits stay last: they are pure moves, so nothing else conflicts with them.

### 2026-12-13: The Closing Audit's Findings Before The Build
- **Decision:** the closing audit's findings are worked before build 0.8.8, in Works 66A to 66D.

### Earlier Audit Approvals (Exact Dates Not Recoverable)
- The test suite leaves the release ZIP once CI tests the extracted package from the repository.
- The release notes are the single write-up of a build; changelogs get a few lines and a link.
- CI gets full PHP 8.4 and 8.5 database jobs.

## Gaps

What this file can't state with certainty, because the record of the early project discussion is incomplete:

- **Reasons not recoverable** for the 2026-11-26 security audit calls, and for the earlier audit approvals listed above.
- **Exact dates not recoverable** for the earlier audit approvals, and for the "owner's sites only" assumption the 2026-12-06 entry supersedes.
- **The [v0.8.6 milestone](https://github.com/jimlunsford/bonumarkstream/milestone/1)** holds 10 closed issues from 2026-11-26. Whether GitHub Issues still track work alongside the owner's private tracker is unconfirmed.
