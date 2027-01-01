# Hosting and database compatibility

Bonumark Stream is designed for standard self-hosted PHP environments rather than one control panel, Linux distribution, or web server.

## Documented floors

Core compatibility targets:

- PHP 8.1+
- MySQL 8.0+
- MariaDB 10.6+
- PDO MySQL
- mbstring

For production, use PHP and database releases that still receive vendor security updates. Optional capabilities such as cURL, ZipArchive, GD/Imagick, and Fileinfo are reported separately by **Admin → System → System Check**. mbstring is required: the installer refuses to install without it, and **Admin → System → System Check** reports it.

MariaDB 11.6.2 and later turn `innodb_snapshot_isolation` on by default. Bonumark Stream turns it off for its own connections there, so two saves at the same moment are both stored, and the server's setting can stay as it is. On an earlier MariaDB, leave it off, as it is by default.

Bonumark Stream works with PHP's session settings as the host sets them. Keep `session.auto_start` and `session.upload_progress.enabled` off, as PHP's current releases have them by default; see [PHP sessions](INSTALL.md#php-sessions). **Admin → System → System Check** warns while either is on.

Link previews, remote media imports, the Remote API's included, and ActivityPub's requests need PHP's cURL built with libcurl 7.49 or later, the first with the option that holds a request to the address its host was checked at. With an older libcurl each such request is refused with a message that says so, and the rest of Bonumark Stream works. **Admin → System → System Check** names the version in its **libcurl version** row, which warns below 7.49, and ActivityPub's outbound HTTP row then fails; the installer's requirements and a WordPress import with remote images say so too. A PHP built with libcurl 7.49 or later that runs with an older one can refuse that option: each request then checks that cURL took every option it sets, and is refused, with cURL's reason, when it did not.

Some builds of PHP 8.1 end their process as soon as a script uses up PHP's memory, before PHP runs its shutdown functions. This is PHP's own doing: a script of a few lines ends the same way. The PHP 8.1.34 that CI runs is such a build; Ubuntu 22.04's PHP 8.1.2 is not. A page that runs out of memory there, public or in Admin, is answered by the web server, with its own error page, instead of with the site's notice.

On PHP 8.4 and 8.5, opcache's JIT can compute some loops wrongly; this is a PHP bug. It showed in Editor Recovery's alignment, in function mode (`opcache.jit=function`, or a numeric setting such as `1235`) and in tracing mode (`opcache.jit=tracing`), on every release tested: 8.4.11, 8.4.28, 8.5.4, 8.5.9 and 8.5.13. With the JIT off, PHP's default from 8.4, it does not occur, and PHP 8.3 gave the right result in every mode. The alignment is now written so that it gives the same result in every mode, and CI checks it on PHP 8.4 and 8.5; see [Continuous compatibility matrix](#continuous-compatibility-matrix). It showed again in Compare, with `opcache.jit=function` on 8.4.28 and 8.5.13: a loop that counted down over the lines both versions end with matched the wrong lines. That loop now counts up, as the alignment's loops do, and the PHP 8.5 setup runs Compare's test with `opcache.jit=function`. The other loops that counted down, in Link Recovery's line matching, Editor Recovery's handling of the blank lines a block ends with, front matter values, and the JSON, HTML, WordPress and Bluesky importers, gave the right result in every mode tested on 8.4.28 and 8.5.13; they now count up too, so none of them depends on how the JIT compiles such a loop. The safe setting is the JIT off: `opcache.jit=disable`, or `opcache.jit_buffer_size=0`.

PHP 8.1, 8.2 and 8.3 have another fault of this kind, with `opcache.jit` at 1233, 1234 or 1235. PHP then compiles a function once it has run for a while, also in the middle of a loop, and a loop could run one pass with its counter at 0. It showed in the step of an upgrade that puts the owner's own lines back around the rules of the main `.htaccess`: once in CI, on 8.1.34, and again in tries on 8.1.34, 8.2.37, 8.3.6 and 8.3.38 with 1235, where up to 3 of 100 answers were wrong. The same tries gave the right answers with `opcache.jit=function` and `opcache.jit=tracing`, and on 8.4.29 and 8.5.14 in all three modes. That step is now written so that it doesn't depend on it, and what it finds is checked against the file before it is written. PHP itself has the JIT off on these versions unless a host gives it a buffer; the tool that installs PHP in CI turns it on with 1235 for the PHP 8.1 and 8.3 setups, which is how it was found.

## Browsers

The shipped stylesheets need these browser versions or later:

| Browser | Oldest version | Set by |
| --- | --- | --- |
| Chrome | 111 | `color-mix()` |
| Edge | 111 | `color-mix()` |
| Firefox | 121 | `:has()` |
| Safari, macOS and iOS | 16.2 | `color-mix()` |

The stylesheets are Midnight Ledger's `assets/themes/default/assets/css/theme.css`, the public `assets/style.css` and `assets/following.css`, and the Admin's `assets/admin*.css`. They use the features below without a fallback, so an older browser drops the rules and declarations that use them, and pages lose colors or layout. The newest of them sets each version above.

| Feature | Used in | Chrome | Edge | Firefox | Safari |
| --- | --- | --- | --- | --- | --- |
| `color-mix()` | public pages: 17 declarations | **111** | **111** | 113 | **16.2** |
| `:has()` | public pages and Admin: 13 rules | 105 | 105 | **121** | 15.4 |
| `@container` size queries | Admin content lists: 25 rules | 105 | 105 | 110 | 16 |
| `dvh` unit | Admin media details dialog | 108 | 108 | 101 | 15.4 |
| `:focus-visible` | public pages and Admin: 71 rules | 86 | 86 | 85 | 15.4 |
| `overflow-wrap: anywhere` | public pages and Admin | 80 | 80 | 65 | 15.4 |
| `aspect-ratio` | public pages and Admin | 88 | 88 | 89 | 15 |
| `:is()` | Admin: 108 rules | 88 | 88 | 78 | 14 |
| `inset` and other logical properties | public pages and Admin | 87 | 87 | 66 | 14.1 |
| `gap` in flex layouts | public pages and Admin | 84 | 84 | 63 | 14.1 |
| `clamp()`, `min()`, `max()` | public pages and Admin | 79 | 79 | 75 | 13.1 |

Public pages alone need Chrome and Edge 111, Firefox 121 and Safari 16.2. The Admin alone needs Chrome and Edge 108, Firefox 121 and Safari 16.

The fallbacks left are all in the Admin: the `@supports (height: 100dvh)` blocks of `assets/admin-shell.css`, for the sidebar's height; `-webkit-overflow-scrolling: touch` on wide tables in `assets/admin-shell.css`; and the `:-webkit-autofill` rules with `-webkit-box-shadow` in `assets/admin-shell.css` and `assets/admin.css`, which keep fields a browser fills in dark, the older ones in `admin.css` overridden by those in `admin-shell.css`. Midnight Ledger keeps none: `scripts/theme-css-test.php` checks that no declaration of its stylesheet is kept only for browsers without a newer feature.

A few newer features are enhancements. A browser at the versions above that lacks one skips it and keeps the content and layout, so they do not set the versions: `text-wrap: balance` on headlines, `scrollbar-gutter`, `scrollbar-width` and `scrollbar-color`, `overscroll-behavior`, `accent-color`, `backdrop-filter`, `::marker` and `:autofill` styling, and outlines that follow rounded corners.

The versions are from MDN's browser compatibility data, release 8.1.12 (3 December 2026).

## Continuous compatibility matrix

The repository workflow under `.github/workflows/compatibility.yml` exercises the documented floors and newer reference targets:

| PHP | Database | Purpose | Runs in |
| --- | --- | --- | --- |
| 8.1 | MySQL 8.0 | Documented PHP/database floor | Each pull request, release branches, and by hand |
| 8.1 | MariaDB 10.6 | Documented PHP/database floor | Release branches, and by hand |
| 8.3 | MySQL 8.4 | Newer MySQL LTS reference; also System's Chrome acceptance and the dead CSS browser regressions | Release branches, and by hand |
| 8.3 | MariaDB 12.3 | Current MariaDB LTS, with `innodb_snapshot_isolation` on, its default; also System's Chrome acceptance, and in a pull request the dead CSS browser regressions | Each pull request, release branches, and by hand |
| 8.4 | MariaDB 11.4 | Newer PHP, with opcache's JIT in tracing mode, and the last MariaDB LTS with `innodb_snapshot_isolation` off by default, on a server whose own time zone is UTC+05:45 | Release branches, and by hand |
| 8.5 | MySQL 8.4 | Newest PHP, with opcache's JIT in function mode, and the MySQL LTS reference | Each pull request, release branches, and by hand |

What a run holds depends on what started it:

- **A pull request** runs three setups, with the oldest and the newest PHP, both database servers, and the JIT. A few tests are only for some files, and it runs them when it changes one of those, or what the list of CI's tests says of them: the Editor Recovery differential browser test and the two JIT checks below for Editor Recovery, its tests, their fixtures and the workflow; the dead Admin CSS, dead theme CSS and theme focus regressions for the files the site's pages are made from. `scripts/release/ci-tests.json` names the files. One that changes `VERSION` or the release manifest prepares a package, and runs what a release branch runs.
- **A push to a release branch,** and a run started by hand, run all six setups with every test, and the two JIT checks. A build is made from a release branch, so each build has had them all. The pull request of a release branch runs the path filter and the lint jobs only: the push runs the rest on the commit itself, where a pull request's run has GitHub's test merge.
- **A push to `main`** repeats nothing: when it is a merge with exactly the files of its pull request's head, the runs on that head passed and tested those files, and so did the run before it on `main`, it runs the path filter and the lint jobs only. When any of that doesn't hold, or can't be told, it runs all six setups, and says why. So does a run on `main` that is started again. To run everything on `main`, start the workflow there by hand.

Each setup runs its tests in parts, side by side, each a job with its own database server, named after its setup, such as **PHP 8.1 / MySQL 8.0 floor / part 1 of 6**. `scripts/release/ci-tests.json` is the one list of the setups, how many parts each has, and the tests each runs: each test's name, its commands, where it runs, what its part must prepare, and how long it took in each setup. `scripts/release/ci-tests.php` cuts a setup's list into parts of about equal time, by those times, none over about 20 minutes, though a slow runner can take a few more; and a part runs its tests one at a time; a test that fails does not stop the others. Each setup then has one check with the setup's name, such as **PHP 8.1 / MySQL 8.0 floor**. It reads the results every part uploaded, and passes only when every part passed and every test of the setup's list in this run ran in exactly one part; a part that was skipped left no results, so the check fails. The release tools test checks that every setup's parts hold each of its tests once in each kind of run, and that the workflow runs the setups and parts the path filter gives it.

Two more checks run the Editor Recovery tests on PHP 8.4 and 8.5 with opcache's JIT in function mode (`opcache.jit=function`) and a JIT buffer: **PHP 8.4 / Editor Recovery with the JIT in function mode** and **PHP 8.5 / Editor Recovery with the JIT in function mode**. Each runs the Editor Recovery HTTP regression test and the differential browser test as `scripts/release/ci-tests.json` gives them for the setup of its PHP version, with that setup's database server. The PHP 8.4 and 8.5 setups themselves run every test of their lists with the JIT on and a JIT buffer, PHP 8.4 in tracing mode and PHP 8.5 in function mode. The PHP 8.1 and 8.3 setups have the JIT on too, with `opcache.jit=1235`: the tool that installs PHP sets it, though PHP itself doesn't. The notes on the JIT under [Documented floors](#documented-floors) say why each of these matters.

A newer push of a pull request, or to a release branch, stops the older run of the same. A push to `main` and a run started by hand are never stopped.

A failed test is easy to find. Its part fails, and so does its setup's check, which names the part and the test. In the part's log, each test's output is a group of its own, a failed test is named in an error annotation, and the run step ends with every test, its result and its time, and then the last lines of each failed test's output. The run's summary page shows the same table, failed tests first. To run one test the way CI runs it, see [Running CI's database tests](../CONTRIBUTING.md#running-cis-database-tests).

Each database part and each lint job, described below, first builds the release ZIP of the commit with `scripts/release/test-tree.php`, which runs `scripts/release/build.sh` and extracts the ZIP into a clean folder, and then makes a test tree: the extracted package with the commit's repository-only files added. `build.sh` first rebuilds the last delivered build in `BUILDS.json` from its build commit, which it fetches into the shallow checkout, and builds nothing unless that ZIP has the bytes the ledger records. Every test runs in the test tree unless the list says it runs in the checkout, so every suite tests the package's own files. `.gitattributes` is the one list of the repository-only paths: the paths it marks `export-ignore`, `.gitattributes` itself included. Release ZIPs are built with `git archive`, which leaves those paths out. The release manifest never lists them, and the strict package smoke test fails if a release package holds a file its manifest does not list.

A release package holds no tests: `.gitattributes` export-ignores the tests, their fixtures, and the release tools. In `scripts/` the package keeps only the tools an owner runs: `deploy-update.php`, the owner-run upgrade; `deployment-check.php`, the check after a manual deployment, which the upgrade runs too; `run-migrations.php`, which checks and runs migrations; `run-scheduled-tasks.php`, the cron entry for scheduled tasks; and `.htaccess`, which refuses web requests for the folder. The password tool, `_bonumark_stream/tools/make-password-hash.php`, stays too. The package smoke test fails if any of them would leave the package, or if anything else in `scripts/` would be in it. An upgrade removes the tests an earlier package installed, as it removes any package file the new release no longer has; see [Upgrading](UPGRADING.md).

Each database setup runs, across its parts:

- the checks of the ledger and of the newest delivered build's migrations, described below
- PHP syntax checks, JavaScript syntax checks, and JSON validation
- the Node tests of public interactions, the composer mount, and the Stream endpoint
- the tests that need no database, which the PHP 8.4 and 8.5 lint jobs run too (listed below), apart from the password hash tool test
- the package smoke test, in the test tree and in the repository checkout; on the strict path, the strict smoke test and the release manifest check instead
- every ActivityPub suite: foundation, read-only identity, security, Stage 5 interactions, Stage 6 owner participation, Stage 6.5 frontend federation, remote cache cleanup with its two negative controls, inbox lookup limits, inbox growth, inbox receipts, followed notes, remote actors, stored identifiers, deliveries, blocks, posts changed during a pause, the content of posts, replies and notes, and addresses and ids
- the disposable database smoke test, covering both current fresh-install schema creation and historical supported-upgrade migration replay, and the migration-recovery smoke test
- the upgrade tests of the accounts migration and of migrations 0030 through 0037
- HTTP regression tests, each against a disposable site, of security hardening; sign-in, accounts, sessions, remembered devices, and their limits; the rate limits' shared store and search; trusted proxies and forwarded HTTPS; the installer; finishing an upgrade and its backups; upgrades that are stopped, and what of the owner's they keep; the Admin areas; export and import; the importers; the federation of scheduled, imported, and earlier posts; ActivityPub's folder addresses, stored activities, withdrawn posts, account and collections, and remote reply text; public pages, feeds, and notices; routing on the built-in PHP server, Apache, and Nginx; Links and Editor Recovery; abandoned temporary files; the content folders; the default settings of a fresh install; and the Remote Posting API, including its database smoke test
- browser tests in Chrome of the static copy an export holds, revocation confirmation, Admin navigation, Page creation, a Page's address following its title, inline handlers, script loading, public drawing, stepped export and import, the editor (round trip, the Markdown corpus, browser copies, server autosave, Editor Recovery against earlier editors, fidelity, what is typed and pasted, the texts it keeps, and plain text from HTML), the composer and Quick edit with the texts they keep, sign-in lifetime text, browser copies of two installs at one address, a refused comment sent again after another account signs in, signing in to an install in a folder whose name has a space, pages over HTTPS on a site that moved to it, pages on a host with another character set, the Analytics screen's cards, palette consistency, the editor's Location card, Add Media tiles and Publish card, what Midnight Ledger's settings change on each kind of page, and the service worker. System's Chrome acceptance runs in the two PHP 8.3 setups, and the dead Admin CSS, dead theme CSS, and theme focus regressions in the PHP 8.3/MySQL 8.4 setup, or in a pull request in the one with MariaDB
- the entry points test, on a fresh site and on a site upgraded from v0.8.7
- the upgrades from v0.8.3 and v0.8.9 to a test package of the commit; on the strict path, the upgrades from every public release in the supported range, and from the last delivered build, to the release package instead

`scripts/release/ci-tests.json` names every test of each setup.

The first job, the path filter, runs `scripts/release/path-filter.php`, which decides what the run holds. It compares the change with its base, prints each path it touches, the decision and its reason, and names every test it leaves out; the decision is in the run's summary too. When every path is a repository-only document, a Markdown file that `.gitattributes` export-ignores such as the roadmap, the path filter and the PHP 8.4 and 8.5 lint jobs run alone; on `main`, only when the run before it passed. A change the script cannot compare with its base runs every job. GitHub shows a job that was skipped as skipped and doesn't fail the run for it, but it has not passed, and nothing here counts it so: a push to `main` that asks what its pull request's run passed looks at each setup's check by name, and takes only one that ran and succeeded. For that the path filter reads the runs of this workflow, with a token that can read them and nothing else.

Two more jobs run on PHP 8.4 and PHP 8.5 without a database and answer in about two minutes. They check the links in every Markdown file: each relative link must name a file or folder of the repository. They run in every run, so a change to documents alone is checked too, and so is each merge to `main`. Every PHP file must lint without a deprecation notice, and the tests that need no database must pass without printing one: ActivityPub Admin UI, public semantics, timestamp (RSS/sitemap), Unicode metadata including the no-mbstring fallback, security hardening including the table-driven outbound address guard test, the Markdown renderer corpus, the Markdown reference test, which checks each sentence of `docs/MARKDOWN.md` against the renderer, account security, the salted hashes, secrets made from the security salt, outbound requests, content portability, Admin flash exceptions, Admin error messages, the clean-package smoke test, every ActivityPub suite that needs no database, the Admin comments helper test, the Stream order test, which checks that ordering posts by their stored keys gives the order `bms_sort_stream_posts()` gives, the shared helpers test, which checks byte sizes, slugs, and timestamps against what each caller got before they were shared, the Editor Recovery alignment test, which checks that the alignment gives the same result with opcache's JIT in each mode as with the JIT off, palette consistency, Admin CSS, theme CSS, JavaScript cleanup, include closure, unreferenced functions, `function_exists` guards, code structure, default settings, the release tools test, the README test, which checks `README.md`'s sections, headings, version lines, and links, and the password hash tool test, whose terminal check must run there rather than be skipped. The database setups on PHP 8.4 and 8.5 run the full suite as well.

Tests that need an earlier version's source get it from a commit that each database part with such a test fetches: the upgrade tests of migrations 0036 and 0037, the export between sites test, which imports a Full export made before exported creation times carried their UTC offset, the Editor Recovery differential browser test, which runs the editors of earlier builds, the entry points test, which installs a site with v0.8.7 and upgrades it, the likes table test, which runs the installers of earlier builds, and the mail relay upgrade test, which upgrades sites v0.8.7 installed. None of them skips a section for want of its source. A setup that does not run System's Chrome acceptance names the setups that do. A part whose tests use Chrome installs `playwright-core`, with npm's cache kept between runs for each version of it.

The PHP 8.4 setup's database server keeps its clock in UTC+05:45, a time zone no test site uses, and its parts set `BMS_TEST_DATABASE_OFF_UTC=1`. There, `scripts/installer-setup-key-runtime-test.php` checks that every time the installer takes from the database's clock is written in UTC, so an installer that left its database session in the server's time zone fails, and the test fails if that server is on UTC after all. On a server on UTC the check cannot tell the two apart, and the test prints a note that says so.

Each database part runs `scripts/release/strict-path.php` after building the test tree. It decides whether the strict release steps run and prints the decision and its reason. They run on `release/**` branches, and on any branch whenever `VERSION` or `_bonumark_stream/RELEASE-MANIFEST.json` differs from the base, since a change to either prepares a package. The base is the pull request's base; for a push to `main`, its previous head; and for a release branch or a manual run, `main`. A release branch is compared with `main` at each push, so its last run, the one that counts, sees everything the branch changes.

The strict steps hold the commit to the package boundary, without the source-branch manifest exemption. In the test tree, the package smoke test runs without `--source-tree`, so it checks every packaged file against the final release manifest, and `scripts/release/manifest.php --check` checks the extracted package as an owner unpacks it. `scripts/release/upgrade-from.php` then upgrades every public release in the supported upgrade range, and the last delivered build, to the package, each with its own upgrader. The release ZIPs that no build commit reproduces come from a cache kept for each version of `BUILDS.json`: `scripts/release/ci-tests.php release-zips` checks each against the SHA-256 and size the ledger records, and downloads one from its GitHub release only where the cache lacks it. Once every part of the PHP 8.3/MySQL 8.4 setup has passed, its check builds the ZIP again, checks that it has the bytes the parts tested, and retains it as a short-lived workflow artifact for release-candidate inspection. Otherwise the two development smoke tests run in their place, and v0.8.3 and v0.8.9 are upgraded to a test package of the commit.

A manual run of the workflow with its `rehearse_strict` input rehearses the strict path. Each database part first runs `scripts/release/rehearse.php`, which commits, in the runner only, the next patch version after the ledger's last build, with stand-in write-ups that say it is a rehearsal. The strict path decision compares that commit with the commit the rehearsal started from, so a rehearsal of any branch, `main` included, decides strict, and every strict step runs on that commit, as on a packaging branch. Each setup's check fails unless every one of its parts decided strict. Nothing is pushed: the workflow's token can only read the repository. A rehearsal uploads no package and no browser evidence, only each part's test results, which its setup's check reads, and the version number stays free.

Each database setup also checks `BUILDS.json`, the ledger of delivered builds, with `scripts/release/ledger.php` against the base. It fails when an entry changes or disappears, when a new entry does not rebuild exactly from its build commit, when `VERSION` changes to a version the ledger holds or to one not greater than its last, and when the base cannot be fetched. On the strict path it also fails when `VERSION` names a delivered build and the commit would package other files. Each setup also runs `scripts/release/delivered-migrations.php`, which fails when a migration of the newest build in the ledger with a build commit is missing or has other bytes than that build delivered. See [Building a release](../CONTRIBUTING.md#building-a-release).

The database smoke tests create only randomly prefixed temporary tables inside the CI database and remove them afterward. The schema test deliberately keeps two paths separate: it runs the current fresh-install path through `bms_install_schema()`, then independently starts from a verified historical v0.4.x baseline and applies only the migrations that follow that baseline. This prevents the cumulative current `0001_initial_schema.php` from being misused as an old installation state. The upgrade fixture retains representative owner, migrated Profile, post, media, comment, local Like, and setting records. It also checks the normal default-off ActivityPub state and preservation of a deliberately enabled prerelease ActivityPub state through the later federation migrations.

The Remote Posting API database suite builds a disposable installed site for each scenario. Its release path also runs the read-only installed-site deployment check and requires matching version markers, package hashes, zero obsolete managed files, zero pending migrations, supported database status, and clear migration-recovery state.

## Web servers

Apache and LiteSpeed use the shipped `.htaccess` routing and deny rules. Nginx has a maintained configuration example under `docs/server/`. Other servers are supported when they provide equivalent clean-route handling, Authorization forwarding where needed, PHP execution, and direct HTTP denial for `_bonumark_stream/` and `scripts/`.

System Check verifies the live deployment separately. In particular, **Public URL mode** performs a read-only request to Bonumark's clean `/api/v1/status` route, and **Private folder exposure** performs a read-only request against the private VERSION marker.

## Locked-down application trees

Bonumark supports deployments where PHP can write runtime storage but cannot replace application code or themes. On hosts with shell access, software upgrades should normally run as the application owner through the first-class owner-run workflow:

```sh
php scripts/deploy-update.php --check /path/to/bonumark-stream-vX.Y.Z.zip
php scripts/deploy-update.php /path/to/bonumark-stream-vX.Y.Z.zip
```

The helper uses the same core upgrade engine as Admin → System → Upgrade, does not elevate privileges, and automatically runs the installed-site deployment check after success. The lower-level `scripts/run-migrations.php` and `scripts/deployment-check.php` helpers remain available for manual/hosting-layer deployments and recovery work.

When a manual deployment introduces database migrations, back up the database and use the explicit owner-run migration command documented in `docs/server/MANUAL-DEPLOYMENT.md` before considering the deployment complete.

### Remote API HTTP fixture startup

The two Remote API HTTP launchers use `scripts/api-test-server.php`. Readiness
requires HTTP 200 with the exact per-launch random nonce and child PID, plus a
live child before and after the probe. A temporary router handles only the
random readiness path; existing application requests and assertions are unchanged.
The publishing fixture still serves ordinary PHP files, and the ActivityPub
fixture still routes application requests through its original index.php.

There are at most four launch attempts, a two-second readiness deadline per
attempt, and a twelve-second overall startup deadline. Reads have absolute
150 ms deadlines. Only an exited child whose own log confirms an address-in-use
bind failure permits another launch. Incorrect identities, other child exits,
configuration errors, router errors and timeouts fail. Application assertions
are outside the startup loop and are never retried. The helper disables inherited
PHP CLI workers, closes stdin, terminates and reaps only its direct child, and
removes its private router/log directory. Failed startup logs and application
failure logs are emitted before removal. Error reporting and the private log
destination are explicit so inherited PHP logging settings cannot conceal router
errors. For a non-collision identity mismatch, a bounded one-second
`php -n -l` diagnostic captures syntax errors in the owned wrapper because older
PHP CLI servers can omit them from the HTTP server log. That diagnostic never
executes application code and its child is reaped. It does not terminate port owners.

Each database setup runs:

- `php scripts/api-test-server-test.php`, deterministic collision, ownership,
  exhaustion, invalid launch, router failure, silent responder, assertion-failure
  and repeated cleanup coverage.
- `php scripts/api-test-server-negative-test.php`, an instrumented baseline
  launcher reproduction and an HTTP-only-readiness mutation rejected by the same
  regression suite.
- `php scripts/api-database-smoke-test.php`, the unchanged application scenarios.
- `php scripts/api-test-server-integration-test.php`, the complete suite in a
  disposable source copy with the first port forced to a controlled HTTP listener
  for both launchers. It requires exactly two confirmed collisions and verifies
  that no application requests reached the foreign listener.

The baseline fixture is extracted from commit
`358871f48a5940cf804f6039e900716482607599`. Its disclosed instrumentation replaces
the random port with a supplied port, replaces application assertions with a
callback, and captures the log before deletion. It preserves the old readiness
loop and process handling. The integration test edits only port selection and
diagnostic capture in its temporary copy. Neither test adds a production endpoint,
application fault switch or database bypass. The earlier connection-refused
reports are not assigned this cause without separate evidence.
