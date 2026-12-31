# Bonumark Stream — instructions for Claude

Bonumark Stream is a self-hosted, single-owner PHP/MySQL microblog CMS. Owner: Jim Lunsford (Phoenix 2:33 LLC). Claude develops it; Jim approves every merge, release, and deployment.

## Authority

- The current source in this repository is authoritative. Chat history, old ZIPs, mockups, and stale docs never override it.
- When docs and source disagree, verify actual behavior before changing either.
- Read the closest existing docs before changing an area: `docs/ARCHITECTURE.md`, `docs/THEMING.md`, `docs/ADMIN-UI-GUIDELINES.md`, `docs/UPGRADING.md`, `docs/ACTIVITYPUB.md`, `CONTRIBUTING.md`.
  - `docs/development/ROADMAP.md`: the plan. Each Work's merge updates its Current State and Backlog.

## Product invariants — do not change without Jim's explicit approval

- Owner-controlled publishing: one publishing administrator, optional commenter accounts.
- The database is the runtime source of truth.
- Core owns behavior, state, markup, accessibility, and Admin. Themes are presentation-only and code-free.
- Owner data and the supported upgrade history must survive every upgrade.
- Runs on ordinary web hosting (Apache or Nginx, PHP-FPM, MySQL or MariaDB). Respect the compatibility floors in `docs/COMPATIBILITY.md`.
- ActivityPub stays optional and disabled by default.
- Keep the restrictive Content Security Policy. No inline scripts or inline event handlers.

## Versioning and releases

- Sequential MAJOR.MINOR.PATCH. Never reuse a version number for different bytes. A ZIP that was delivered or installed anywhere keeps its number forever; the next change gets the next number. Test packages built in disposable local sites are never pushed or delivered, are deleted afterward, and don't use up a version number.
- A built ZIP is not a public release. Tags, GitHub releases, and the "Latest" marker require Jim's explicit go.
- Development builds are marked unreleased in `_bonumark_stream/CHANGELOG.md` and `docs/releases/vX.Y.Z.md`. Every build also gets an entry in the root `CHANGELOG.md`, marked as an unreleased development build until Jim approves public release.
- Version markers and the manifest are written by `scripts/release/bump.php` and `scripts/release/manifest.php`. A bump moves every marker together: `VERSION`, `_bonumark_stream/VERSION`, `_bonumark_stream/PACKAGE.json`, `_bonumark_stream/RELEASE-MANIFEST.json`, cache/asset version metadata, and the docs that state the current version.
- `RELEASE-MANIFEST.json` lists every file in the release package with its SHA-256. Repository-only paths are export-ignored and not listed; the one list of them is the `export-ignore` entries in `.gitattributes`. Any added, removed, or changed packaged file needs the manifest regenerated, or the strict package checks fail. The strict release steps run on `release/*` branches and whenever `VERSION` or the manifest changes.
- A ZIP must be built from an exact commit. Every delivered build goes into `BUILDS.json` with `scripts/release/ledger.php --add` (commit, SHA-256, size, date). Where a build is installed is private and stays out of the repository. The ledger is append-only.

## Work cycle

- Work is numbered: Work 41, Work 42, ... PR numbers are independent of Work numbers.
- Branches: `work/<number>-<short-description>`. Packaging branches: `release/v<version>-<purpose>`.
- Open draft PRs against `main`. Jim reviews and approves. Merge only on his explicit go, then confirm CI on `main`. Merge a packaging PR before any other change to packaged files reaches `main`.
- Approval to implement is not approval to merge, tag, release, deploy, or change infrastructure. Each needs its own go.
- Never delete branches, rewrite published history, or resurrect the retired `develop` branch.

## README

- `README.md` follows the project README standard. Its sections stay in this order: the title and an opening paragraph, Screenshots, What It Does, How It Was Built, Run It, Status, Documents, License and Credits, About the Maintainer. Headings in title case, no em or en dashes, and Bonumark Stream is a "publishing platform", never a "publishing system".
- A Work that changes anything the README states updates it in the same PR. Each claim links the doc that backs it, so a fact no doc holds goes into the right doc first.
- About the Maintainer changes only on Jim's go.
- `php scripts/readme-test.php` checks the sections, headings, version lines and links. CI's lint jobs run it on every PR.

## Verification before delivering

- Run the relevant `scripts/` tests, and the full suite for any build. The database tests are listed in `scripts/release/ci-tests.json`, and `php scripts/release/ci-tests.php run --setup <setup> --tree <test tree> --test <test>` runs one the way CI does (`CONTRIBUTING.md`, Running CI's database tests). The lint jobs' commands are in `.github/workflows/compatibility.yml`.
- Every CI job that runs must pass on the PR head, and none that should run may be missing. The path filter's log and the run's summary say what a run holds and what it left out. A job that was skipped has not passed.
  - **A pull request** has six named checks: the path filter, two PHP-next lint jobs (8.4 and 8.5), and three database setups, PHP 8.1 × MySQL 8.0, PHP 8.3 × the current MariaDB LTS, and PHP 8.5 × MySQL 8.4 with the JIT in function mode. Each setup runs its tests in six parallel parts (`<setup> / part N of 6`), and its check passes only when all its parts pass. When it changes a file of Editor Recovery, its tests, their fixtures or the workflow, each setup also runs the Editor Recovery browser test, and there are two more checks, which run the Editor Recovery tests on PHP 8.4 and 8.5 with opcache's JIT in function mode. One that changes `VERSION` or the manifest has the eleven below.
  - **A push to a `release/*` branch,** and a run started by hand, have eleven: those eight, and the other three setups, PHP 8.1 × MariaDB 10.6, PHP 8.3 × MySQL 8.4, and PHP 8.4 × MariaDB 11.4. The pull request of a release branch runs the path filter and the lint jobs only: the push's checks on the same commit are the ones that count.
  - **A push to `main`** runs the path filter and the lint jobs only when it is a merge with exactly the files of the PR's head, the runs on that head passed and tested those files, and the run before it on `main` passed. Otherwise it runs all eleven, and says why.
  - A PR that changes only repository-only documents (Markdown files `.gitattributes` export-ignores, such as the roadmap) runs the path filter and the lint jobs only.
- For builds, check version markers, PHP syntax, JSON validity, the release manifest, package integrity, migrations, and the upgrade from the previous build in a disposable install.
- For UI changes, check desktop (1440×900) and phone (390×844) with screenshots. Contrast meets WCAG AA.
- Report what passed, what failed, and anything you could not verify, marked NOT VERIFIED. Never claim acceptance you didn't test.

## Environments

- Use disposable local installs for development and testing.
- dev.bonumark.org is the owner's staging install. Jim deploys builds there himself through the Admin updater. Don't access it unless he asks.
- jimlunsford.net is Jim's live production site. Never use it for development or testing.
- No credentials, keys, tokens, or server paths go in the repository.

## Admin design

- The Admin is dark: pure black background, white text, neutral grays, white primary buttons. No green, teal, or blue-gray tint. Hue is for status only (success, danger, warning).
- Every color comes from the `--admin-*` tokens in `assets/admin-shell.css`. No hardcoded colors in new Admin work.
- Follow `docs/ADMIN-UI-GUIDELINES.md`: reuse the closest existing workflow and components.

## Related repositories

- `jimlunsford/microblog-stream-theme`: the custom theme that runs on jimlunsford.net. Check it for compatibility before any production upgrade.
- Midnight Ledger is the only bundled theme.

## Communication

- Direct and short. Lead with the result, then the evidence.
- Surface every decision that belongs to Jim. Don't make it for him.
