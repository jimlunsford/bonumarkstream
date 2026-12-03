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
- Do not add upgrade support for pre-v0.4 development builds.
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
- Run the package smoke test, `php scripts/smoke-test.php --source-tree`, from the checkout root, as described in [Package smoke test](#package-smoke-test).
- When changing Nginx support, run `nginx -t` against the shipped example in a disposable test configuration and keep its route/security contract aligned with the bundled Apache/LiteSpeed rules.
- For database, installer, or upgrade changes, test against disposable supported targets (MySQL 8.0+ and/or MariaDB 10.6+) before proposing the change, and record the exact server version used.
- Keep `.github/workflows/compatibility.yml` and `docs/COMPATIBILITY.md` aligned with the documented PHP/database floors and reference targets.
- Keep database compatibility-floor parsing/reporting covered by the package smoke test. Production guidance should still prefer vendor-supported database releases.

## Package smoke test

`scripts/smoke-test.php` checks a source tree or a release package. It is not for an installed site; use Admin > System Check there.

In a repository checkout, run it with `--source-tree` from the checkout root:

```bash
php scripts/smoke-test.php --source-tree
```

With `--source-tree`, the test skips the `.git/` folder. It checks every other file in the checkout, untracked files included, so a local file such as test output or an editor backup can fail it. To check only the tracked files, run it on a copy of them, as CI also does:

```bash
clean="$(mktemp -d)"
git ls-files -z | tar --null -T - -cf - | tar -xf - -C "$clean"
(cd "$clean" && php scripts/smoke-test.php --source-tree)
```

Stage new files with `git add` first so they are copied.

Without `--source-tree`, the test also checks every file against `_bonumark_stream/RELEASE-MANIFEST.json`. The manifest is regenerated only when a release package is built, so in a development checkout that check fails by design.

In an extracted release package, run `php scripts/smoke-test.php` from the package root. Release packages must pass that strict check.

## Pull request notes

Explain the user-visible impact, upgrade impact, migration impact, and verification performed. Call out anything that cannot be verified without a live server or database.

For Admin changes, also name the existing workflow being followed, the stylesheet that owns the change, any new UI component introduced, and the responsive and accessibility checks performed.
