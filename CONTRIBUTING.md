# Contributing

Bonumark Stream is a database-first, self-hosted microblog CMS designed for portable PHP hosting. Contributions should protect the product boundaries that keep installs portable, upgrades safe, and themes presentation-only.

## Project rules

- Database is the source of truth.
- Markdown is import, export, and portability only. Export is content-only and is not a backup.
- Core owns application logic.
- Themes are presentation-only and code-free.
- Shared-hosting compatibility matters.
- The Admin account is the sole publisher.
- Commenter accounts are for participation, not publishing.
- Do not add upgrade support for versions before v0.5.0: a v0.4.x site upgrades with the manual deployment, and pre-v0.4 development builds need a fresh install.
- Use the `bms_` internal function prefix.
- Keep API, admin, public, and theme behavior separated.
- Treat `docs/ADMIN-UI-GUIDELINES.md` as the contract for new or changed Admin interfaces.

## Before opening a pull request

- Work from the current package baseline.
- For Admin work, identify the closest existing workflow and component stylesheet before implementation.
- For Admin work, verify desktop, tablet, phone, empty, warning, error, and destructive states as applicable.
- Keep changes focused on one confirmed issue or feature.
- Do not commit `_bonumark_stream/config.php`, `installed.lock`, uploads, exports, backups, logs, database dumps, API tokens, or local test data.
- Update public documentation only when the source actually supports the documented behavior.
- Run PHP lint across changed PHP files, JavaScript syntax checks across changed JavaScript files, and JSON validation for changed JSON files.
- Run `node scripts/markdown-link-test.js` after changing a Markdown file: it checks that every relative link leads to a file that is there. CI's lint jobs run it for every change, a change to documents alone included.
- Run the package smoke test, `php scripts/smoke-test.php --source-tree`, from the checkout root, as described in [Package smoke test](#package-smoke-test).
- A packaged `.htaccess` file has a byte-identical copy in `_bonumark_stream/app/server-rules/`, which Admin installs where the site is missing the file. Change both together, and give a new `.htaccess` file a copy and an entry in `bms_server_rules_files()`; the package smoke test fails until they match.
- When changing Nginx support, run `nginx -t` against the shipped example in a disposable test configuration and keep its route/security contract aligned with the bundled Apache/LiteSpeed rules.
- Never change a migration a build delivered: make the change in a new migration. `php scripts/release/delivered-migrations.php` checks the migrations of the newest build in `BUILDS.json` that names a build commit, and CI runs it.
- For database, installer, or upgrade changes, test against disposable supported targets (MySQL 8.0+ and/or MariaDB 10.6+) before proposing the change, and record the exact server version used.
- Keep `.github/workflows/compatibility.yml` and `docs/COMPATIBILITY.md` aligned with the documented PHP/database floors and reference targets.
- A new test that CI's database setups run goes in `scripts/release/ci-tests.json`, as described in [Running CI's database tests](#running-cis-database-tests).
- Keep database compatibility-floor parsing/reporting covered by the package smoke test. Production guidance should still prefer vendor-supported database releases.

## README

`README.md` follows the project README standard. Its sections stay in this order: the title and an opening paragraph, then Screenshots, What It Does, How It Was Built, Run It, Status, Documents, License and Credits, and About the Maintainer. Headings are in title case, the README uses no em or en dashes, and Bonumark Stream is a "publishing platform", never a "publishing system".

A pull request that changes anything the README states, such as a feature, a requirement, a link, or a version line, updates the README in the same pull request. Each claim in the README links the document that backs it, so a fact no document holds goes into the right document first.

`php scripts/readme-test.php` checks the sections, the headings, the version lines against `VERSION` and the latest public release in `BUILDS.json`, and every link and image. CI's lint jobs run it for every change.

## Package smoke test

`scripts/smoke-test.php` checks a source tree or a release package. It is not for an installed site; use Admin → System → System Check there. A release package holds no tests, so the test checks one in its test tree, below.

In a repository checkout, run it with `--source-tree` from the checkout root:

```bash
php scripts/smoke-test.php --source-tree
```

With `--source-tree`, the test skips the `.git/` folder. It checks every other file in the checkout, untracked files included, so a local file such as test output or an editor backup can fail it. To check only the tracked files, run it on a copy of them:

```bash
clean="$(mktemp -d)"
git ls-files -z | tar --null -T - -cf - | tar -xf - -C "$clean"
(cd "$clean" && php scripts/smoke-test.php --source-tree)
```

Stage new files with `git add` first so they are copied.

Without `--source-tree`, the test also checks every file against `_bonumark_stream/RELEASE-MANIFEST.json`. The manifest is written only for a build, by `scripts/release/bump.php` and `scripts/release/manifest.php` (see [Building a release](#building-a-release)), so in a development checkout that check fails by design. `php scripts/release/manifest.php --check` says whether the manifest still matches the tracked files.

A release package holds no tests: `.gitattributes` export-ignores them, with their fixtures and the release tools, and in `scripts/` a package keeps only the tools an owner runs. To check the package of a commit, build its test tree outside the repository:

```bash
php scripts/release/test-tree.php --commit <commit> <package folder> <test tree>
```

It builds the ZIP with `scripts/release/build.sh`, extracts it in the package folder, and copies the extracted package with the commit's repository-only files added into the test tree, a folder that must be new or empty. `build.sh` first rebuilds the last delivered build (see [Building a release](#building-a-release)); in a shallow clone, add `--fetch` to fetch that build's commit from `origin`. Run `php scripts/smoke-test.php`, without the flag, from the test tree's root, and `php scripts/release/manifest.php --check <extracted package root>`. Release packages must pass that strict check. CI runs every suite in such a test tree.

## Runtime tests

A test that runs Bonumark itself, over HTTP, on the command line, or against a database, uses the shared harness in `scripts/fixtures/disposable-site.php`. The harness installs a disposable copy of the checkout with a random table prefix and serves it on a loopback port, with PHP's built-in server and a router that follows the shipped Apache rules: a missing static file, such as `/favicon.ico` or an image under `/media/`, answers 404 on every PHP version, as it does with the shipped Apache rules and Nginx example. It sends requests with cookies and form tokens as a browser does, runs browser scripts with a time limit, and records each check. Everything a test starts or creates is removed when it ends: when it passes, when it fails, and when it is stopped. Temporary files go in a folder of the run's own: `sys_get_temp_dir()` names it in the test, and `TMPDIR` in every process the test starts. When a site's server doesn't start, the site is tried once more on another port, and the end of the server's log is printed. Use the harness for a new runtime test instead of another installer, HTTP client, or cleanup. A part a test cannot run is reported with `bts_skip()`, which prints `SKIP` and the reason; never leave it out silently.

The database tests need `BMS_DB_HOST`, `BMS_DB_NAME`, `BMS_DB_USER`, `BMS_DB_PASS`, and `BMS_DB_DANGER_RESET=1`, with a disposable database only. The browser tests need Chrome and the `playwright-core` module (`NODE_PATH`).

### Running CI's database tests

`scripts/release/ci-tests.json` is the one list of CI's database setups, such as `php81-mysql`, PHP 8.1 with MySQL 8.0, and of the tests each runs: each test's name, its commands, whether it runs in the test tree or the checkout, what it needs prepared, and how long it took in each setup. CI cuts each setup's list into parts by those times and runs the parts side by side. A pull request runs three of the six setups; a release branch, and a run started by hand, run all six. A test with `when` is only for some files, such as Editor Recovery's: a pull request runs it when it changes one of them, and every other run has it. See [Compatibility](docs/COMPATIBILITY.md#continuous-compatibility-matrix). A new database test goes in the list, next to the tests it belongs with, with its time in each setup: an estimate until a CI run shows the real time. `php scripts/release/ci-tests.php check` checks the list, that every setup's parts hold each of its tests exactly once in each kind of run, and that a pull request which changes the files a test is for runs it.

To run one test the way CI runs it, for example only the tests a change affects before a push, commit the change, build a test tree of the commit outside the repository, set the `BMS_DB_*` variables of a disposable database, and name the test:

```bash
php scripts/release/test-tree.php /tmp/bms-package /tmp/bms-test-tree
php scripts/release/ci-tests.php run --setup php83-mysql --tree /tmp/bms-test-tree --test import-memory-runtime-test.php
```

`--test` takes a test's name, or a part of its name or of its commands, such as its script, that matches one test only; give it more than once for more tests. The test runs with the list's commands and variables, in the test tree or the checkout as the list says, and its output ends with its result. `php scripts/release/ci-tests.php list --setup php83-mysql --parts 7` lists a setup's tests and the part each runs in, and `php scripts/release/ci-tests.php run --setup php83-mysql --part 2 --parts 7 --tree /tmp/bms-test-tree` runs one part. For a pull request's run, name one of its setups and the word the path filter prints for your change: `php scripts/release/ci-tests.php list --setup php83-mariadb --run pull-request+pages --parts 6`. A test the list marks as needing Chrome needs Chrome and `playwright-core` in `NODE_PATH`, as above; one that needs earlier sources needs the folders, and the variables that name them, that the workflow's **Prepare earlier sources** step makes.

## Building a release

A build is the release ZIP of one exact commit. This is the one checklist for making one. The scripts in `scripts/release/` do the mechanical steps; the steps marked **Manual** are the write-ups, the owner's approvals, and the delivery.

`BUILDS.json` is the ledger of delivered builds: one entry for each ZIP delivered anywhere, with its version, build commit, SHA-256, size, date, and the GitHub releases that carry it. Where a build is installed is private and stays out of the repository. A delivered version keeps its bytes forever, so each build takes a version greater than the ledger's last. The ledger and `scripts/release/` are repository-only: `.gitattributes` export-ignores them, so no package carries them and adding an entry never changes a package's bytes.

To see the strict release steps pass before a packaging branch exists, run the Compatibility workflow by hand with **rehearse_strict** on, on any branch: each database part commits a test version in its runner and runs its strict steps, and each setup's check fails unless every part ran them. Nothing is pushed, and no package or browser evidence is uploaded. See [Compatibility](docs/COMPATIBILITY.md#continuous-compatibility-matrix).

Prepare the build commit on a packaging branch, `release/v<version>-<purpose>`, from `main`:

1. **Manual:** the owner's go to prepare the build.
2. `php scripts/release/bump.php --dry-run <version>` prints every version marker it would change and writes nothing. It refuses a version that is not greater than the last one in `BUILDS.json`.
3. `php scripts/release/bump.php <version>` moves every marker together and writes `_bonumark_stream/RELEASE-MANIFEST.json`. It lists the write-ups still to do. For a build that is to be the public release, use `php scripts/release/bump.php --public <YYYY-MM-DD> <version>` instead, with the day it will be published (the same options work with `--dry-run`). The packaged files then say what is true once it is out: `README.md`'s "Latest public release" line names it and its "Current development build" line goes, `docs/INSTALL.md` opens with it as the public release, and its heading in `docs/UPGRADING.md` reads "public release". Use it only with the owner's go for a public release, since the ZIP people download says so about itself. If the release does not happen, the next bump puts the earlier public release's lines back and names the notes' "Publicly released" line to remove.
4. **Manual:** the write-ups, each marked as an unreleased development build unless the build was prepared with `--public`, when each says what is true once it is released. `docs/releases/v<version>.md` of such a build has the line "**Publicly released <Month D, YYYY>.**", which `scripts/readme-test.php` accepts before the ledger records the GitHub release:
   - `docs/releases/v<version>.md`, staged with `git add`: the build's one full write-up;
   - the entry in the root `CHANGELOG.md` and the entry in `_bonumark_stream/CHANGELOG.md`: a few lines each, with a link to the release notes;
   - for a development build, the "Current development build" line under `README.md`'s "## Status", with a link to the release notes. For any build, `release_name` and `description` in `_bonumark_stream/PACKAGE.json`. The bump moves the "Current version" line itself, and the development line ("v0.8.x is the current development line") when a build starts a new line. A build that starts a new major version also rewrites the "Pre-1.0" line;
   - the text under the new heading in `docs/UPGRADING.md`, with the "Changes after" section moved into it.
5. `php scripts/release/manifest.php` writes the manifest again, since the write-ups changed packaged files. Then `php scripts/release/manifest.php --check` passes.
6. Commit: this is the build commit. Push the branch and open a draft pull request. Each push runs every job, on all six setups, and stops the branch's older run; its checks are the ones that count, and the pull request's own run holds the path filter and the lint jobs only. In CI, `scripts/release/strict-path.php` decides that the strict release steps run, since `VERSION` changed, and `scripts/release/ledger.php --check --strict` passes, since no delivered build has the version.
7. Run the full `scripts/` suite locally, and the browser tests one at a time: the database tests with `php scripts/release/ci-tests.php run`, which runs a part, or a setup's whole list with `--part 1 --parts 1`, as CI does (see [Running CI's database tests](#running-cis-database-tests)), and the lint jobs' commands in `.github/workflows/compatibility.yml`. Running a whole list on one machine needs two variables that CI sets in earlier steps: `BMS_BASE`, the commit the change is compared with, such as `origin/main`'s full id, for the ledger check, and `BMS_PACKAGE_ROOT`, the extracted package folder, for the manifest check and the entry point test. `test-tree.php --github-env <file>` writes `BMS_PACKAGE_ROOT` to the file it names.

Build and check the ZIP, in a folder outside the repository. No ZIP is ever committed:

8. `scripts/release/build.sh <build commit> <folder>` builds the ZIP from the commit with `git archive`, twice, fails if the two differ, and prints its SHA-256 and size. It runs `git` without your system or global Git configuration (global needs Git 2.32 or later) and without a personal or system attributes file, and the first rule of `.gitattributes`, `* -text -filter -ident`, archives every file as committed, so your Git settings cannot change the ZIP's bytes. It runs `git` in UTC, since a ZIP holds each file's time as the clock of the machine that makes it shows it: your computer's time zone doesn't change the bytes either. It refuses to build while the repository has `.git/info/attributes`, which would override `.gitattributes`: move that file out first.
9. Before it builds, `build.sh` rebuilds the last delivered build, the last entry in `BUILDS.json` with a build commit, from that commit, and refuses to build unless that ZIP has the SHA-256 and size the ledger records. The bytes also depend on the zlib library `git` was built with: `git` compresses each file of a ZIP itself, and another library, such as zlib-ng, makes other bytes from the same files, which no Git setting changes. A ZIP built with such a `git` could not be rebuilt anywhere else, and its ledger entry would fail CI's ledger check, which rebuilds every new entry, after the ZIP was delivered. So a machine whose `git` compresses differently stops before it makes a ZIP: build on one whose `git` rebuilds the last delivered build, as CI's does. On such a machine the tools that build with `build.sh` stop too: `test-tree.php`, and with it the test trees, `upgrade-from.php`, `ledger.php --add`, `ledger.php --check` when it rebuilds a new entry, and the build checks in `scripts/release/release-tools-test.php`. `build.sh` reads the ledger at the repository's `HEAD`, with PHP, and the last line it prints names the build it rebuilt. In a shallow clone that does not hold the last delivered build's commit, `scripts/release/build.sh --fetch <build commit> <folder>` fetches it from `origin` first.
10. `php scripts/release/upgrade-from.php --path=both --to <new ZIP> --supported --last` takes every public release in the supported upgrade range and the ledger's last build before the new one, each with the SHA-256 and size the ledger records, and installs each in a disposable site with its own installer. These are the only earlier versions the upgrade check tests: `--supported` takes each ledger entry from v0.5.0 on that a GitHub release carries, today v0.5.0, v0.5.30, v0.5.42, v0.5.77, v0.6.0, v0.7.2, v0.8.1, v0.8.2, and v0.8.3, and `--last` the newest delivered build before the new one. No other build is tested: not the ledger's other builds, such as v0.8.0 and v0.8.6, which were never public releases, nor v0.8.4 and v0.8.5, which the ledger does not hold. It gives each site posts and other records through its own Admin, upgrades it to the new ZIP with its own owner-run helper and, in another site, with its own Admin → System → Upgrade, and checks that the upgrade completes on the first attempt with no error shown, that no migration is pending, and that every entry point answers without a PHP error. It checks that the records survive: the posts, Pages, and copies in Trash with their text; the media item and every file in the media folders, the commenter, the comment, and the Local Place, each column as it was; every setting, except those a migration changes on purpose; `config.php`; and the files of a custom theme installed and made active through the release's own Admin → Settings → Themes → Install Theme. A release whose installer needs a newer PHP than the one running the tool is skipped, and the output says which and why. Any other source it cannot obtain stops the run with an error: a build commit it cannot fetch or rebuild, a GitHub release ZIP it cannot download, or a ZIP whose SHA-256 or size differs from the ledger's. It needs the `BMS_DB_*` settings the database tests use, and network access to fetch a build commit or a release ZIP that is not at hand. The strict release steps in CI run the same command on the package they build.
11. `php scripts/release/test-tree.php --commit <build commit> <folder> <test tree>` builds the ZIP again, extracts it, and adds the tests beside it. `php scripts/smoke-test.php` passes from the test tree's root, and so does `php scripts/release/manifest.php --check <extracted package root>`.

Deliver and record it:

12. **Manual:** the report: what passed, what failed, and what was not verified, with the build commit, the ZIP's SHA-256, and its size.
13. **Manual:** the owner's go to deliver, and the delivery.
14. `php scripts/release/ledger.php --add <build commit> --zip <delivered ZIP>` checks that the commit rebuilds the delivered bytes and adds the entry. Commit `BUILDS.json` to the packaging branch.
15. **Manual:** the owner's go to merge the pull request, then a check that CI passes on `main`. Merge it before any other change reaches `main`: the merge then has exactly the files the branch's last run passed with, and `main` runs the path filter and the lint jobs only. With another change in between, `main` runs every job, the strict steps too, since the merge brings the new `VERSION`, and the ledger check fails if `main` would package other files than the delivered build.
16. **Manual:** a tag, a GitHub release, and the Latest marker, each only on the owner's explicit go. The release carries the delivered ZIP: `php scripts/release/ledger.php --add-place <version> "GitHub release v<version>"` adds the release to the build's entry. Commit the ledger. A build prepared with `--public` already has the release notes' "**Publicly released <Month D, YYYY>.**" line and `README.md`'s lines, so the ledger is the only change. For a development build that is released as it is, commit them too: the line, and `README.md`'s "Latest public release" and "Current development build" lines, rewritten for the release. The README test fails until they agree with the ledger. Record the release before the next build: the next `bump.php` reads the ledger to tell whether a version was released, and keeps a released version's section of `docs/UPGRADING.md`.

The ledger check runs in every CI database setup. It fails when an entry changes or disappears, when a new entry does not rebuild exactly from its build commit, when `VERSION` changes to a version the ledger holds or to one not greater than its last, and, when the strict steps run, when `VERSION` names a delivered build that the commit would package differently.

## Pull request notes

Explain the user-visible impact, upgrade impact, migration impact, and verification performed. Call out anything that cannot be verified without a live server or database.

For Admin changes, also name the existing workflow being followed, the stylesheet that owns the change, any new UI component introduced, and the responsive and accessibility checks performed.
