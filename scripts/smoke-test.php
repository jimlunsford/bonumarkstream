<?php
/**
 * Bonumark Stream package smoke test.
 *
 * This script validates package metadata, migrations, release manifest hashes,
 * theme manifests, CSS brace balance, and common release hygiene rules.
 *
 * Database-backed smoke tests are intentionally separate because they require
 * real BMS_DB_* environment variables and BMS_DB_DANGER_RESET=1. That keeps
 * the package smoke test from touching a live database by accident.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

$root = dirname(__DIR__);
$checkReleaseManifest = !in_array('--source-tree', $argv ?? [], true);

if (is_file($root . '/_bonumark_stream/installed.lock') || is_file($root . '/_bonumark_stream/config.php')) {
    fwrite(STDERR, "Bonumark package smoke test is for a clean source/release tree, not an installed site. Use Admin > System Check for live installation diagnostics.\n");
    exit(2);
}

$failures = [];

function bm_smoke_fail(array &$failures, string $message): void
{
    $failures[] = $message;
}

function bm_smoke_relative(string $root, string $path): string
{
    return str_replace('\\', '/', substr($path, strlen($root) + 1));
}

require_once __DIR__ . '/fixtures/export-ignore.php';

/**
 * Repository-only paths: the paths this tree's .gitattributes export-ignores,
 * the one list of them, as scripts/fixtures/export-ignore.php reads it. They
 * stay in the repository and are never part of a release ZIP or its
 * manifest. A folder ends with a slash. A release package has no
 * .gitattributes, since the file export-ignores itself, and so no such
 * paths; there the release manifest check finds any file it should not hold.
 */
function bm_smoke_repository_only_paths(): array
{
    static $paths = null;
    if ($paths === null) {
        try {
            $paths = bm_export_ignored_paths(dirname(__DIR__)) ?? [];
        } catch (RuntimeException) {
            // The .gitattributes check below reports the line.
            $paths = [];
        }
    }
    return $paths;
}

function bm_smoke_is_repository_only(string $relative): bool
{
    return bm_export_ignored($relative, bm_smoke_repository_only_paths());
}

/**
 * Every file in the tree, sorted. With $skipGitFolder, used for a source tree
 * (--source-tree), .git at the root is left out: Git's folder in a checkout,
 * or in a worktree the file that names it. It holds Git's own data, not
 * package files, so the test can run in a repository checkout. A release
 * package is checked without it, since a package must not have one.
 */
function bm_smoke_files(string $root, bool $skipGitFolder): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static fn(SplFileInfo $item): bool => !($skipGitFolder && $item->getFilename() === '.git' && $item->getPath() === $root)
        ),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($iterator as $item) {
        if ($item->isFile()) {
            $files[] = $item->getPathname();
        }
    }

    sort($files);
    return $files;
}

function bm_smoke_render_layout_fixture(string $fixtureRoot, string $surface, array $data, array $theme): ?string
{
    $surface = strtolower(trim($surface));
    $schema = (int)($theme['layout_schema'] ?? 0);
    $layouts = is_array($theme['layouts'] ?? null) ? $theme['layouts'] : [];
    $reference = bms_theme_layout_reference((string)($layouts[$surface] ?? ''));
    if ($surface === '' || $schema < 1 || $reference === '') {
        return null;
    }

    $path = rtrim($fixtureRoot, '/\\') . '/' . $reference;
    if (!is_file($path)) {
        return null;
    }
    $document = json_decode((string)file_get_contents($path), true);
    if (!is_array($document) || bms_theme_layout_document_errors($document, $surface, $schema) !== []) {
        return null;
    }
    $root = $document['root'] ?? null;
    if (!is_array($root)) {
        return null;
    }
    return bms_render_public_theme_layout_node($root, $surface, $schema, $data, true);
}

$rootVersion = trim((string)@file_get_contents($root . '/VERSION'));
$privateVersion = trim((string)@file_get_contents($root . '/_bonumark_stream/VERSION'));
$packagePath = $root . '/_bonumark_stream/PACKAGE.json';
$package = is_file($packagePath) ? json_decode((string)file_get_contents($packagePath), true) : null;

if ($rootVersion === '') {
    bm_smoke_fail($failures, 'Root VERSION is missing or empty.');
}
if ($privateVersion === '') {
    bm_smoke_fail($failures, 'Private VERSION is missing or empty.');
}
if ($rootVersion !== '' && $privateVersion !== '' && $rootVersion !== $privateVersion) {
    bm_smoke_fail($failures, 'Root VERSION and private VERSION do not match.');
}
if (!is_array($package)) {
    bm_smoke_fail($failures, 'PACKAGE.json is missing or invalid.');
} elseif (($package['version'] ?? '') !== $rootVersion) {
    bm_smoke_fail($failures, 'PACKAGE.json version does not match VERSION.');
}
if (is_array($package) && (($package['license'] ?? '') !== 'AGPL-3.0-or-later')) {
    bm_smoke_fail($failures, 'PACKAGE.json license must be AGPL-3.0-or-later.');
}

if (is_array($package) && (($package['package_type'] ?? '') !== 'self-hosted')) {
    bm_smoke_fail($failures, 'PACKAGE.json package_type must describe Bonumark as self-hosted rather than a single hosting environment.');
}
if (is_array($package)) {
    $databaseMinimums = is_array($package['database_minimums'] ?? null) ? $package['database_minimums'] : [];
    if (($databaseMinimums['mysql'] ?? '') !== '8.0.0' || ($databaseMinimums['mariadb'] ?? '') !== '10.6.0') {
        bm_smoke_fail($failures, 'PACKAGE.json database_minimums must match the documented MySQL/MariaDB compatibility floors.');
    }
}

// LICENSE holds the AGPLv3 text and nothing before it, so tools that detect
// a license from the file, such as GitHub's, find it. The project's notice,
// its copyright, SPDX and services lines, is in NOTICE.
$license = @file_get_contents($root . '/LICENSE') ?: '';
if (preg_match('/\A\s*GNU AFFERO GENERAL PUBLIC LICENSE\s+Version 3, 19 November 2007\s/', $license) !== 1) {
    bm_smoke_fail($failures, 'LICENSE must start with the AGPLv3 license text; the project notice belongs in NOTICE.');
}
if (!str_contains($license, 'END OF TERMS AND CONDITIONS')) {
    bm_smoke_fail($failures, 'LICENSE does not contain the whole AGPLv3 license text.');
}
$notice = @file_get_contents($root . '/NOTICE') ?: '';
foreach ([
    'Copyright (C) 2026 Jim Lunsford' => 'the copyright line',
    'SPDX-License-Identifier: AGPL-3.0-or-later' => 'the project SPDX notice',
    'either version 3 of the License, or (at your option) any later version' => 'the license grant',
    'Commercial installation, support, training, and custom development services may be offered separately.' => 'the services note',
] as $noticeText => $noticeLine) {
    if (!str_contains($notice, $noticeText)) {
        bm_smoke_fail($failures, 'NOTICE does not contain ' . $noticeLine . '.');
    }
}

$configSample = @file_get_contents($root . '/_bonumark_stream/config.sample.php') ?: '';
if ($rootVersion !== '' && !str_contains($configSample, "'version' => '" . $rootVersion . "'")) {
    bm_smoke_fail($failures, 'config.sample.php does not contain the current version.');
}

$functionDefaults = @file_get_contents($root . '/_bonumark_stream/app/functions.php') ?: '';
if ($rootVersion !== '' && !str_contains($functionDefaults, "'version' => '" . $rootVersion . "'")) {
    bm_smoke_fail($failures, 'functions.php default config does not contain the current version.');
}

$changelog = @file_get_contents($root . '/_bonumark_stream/CHANGELOG.md') ?: '';
if ($rootVersion !== '' && !str_contains($changelog, '## ' . $rootVersion . ' - ')) {
    bm_smoke_fail($failures, 'CHANGELOG.md does not include the current version heading.');
}

$publicChangelog = @file_get_contents($root . '/CHANGELOG.md') ?: '';
$releaseNotesPath = $root . '/docs/releases/v' . $rootVersion . '.md';
$releaseNotes = is_file($releaseNotesPath) ? (string)file_get_contents($releaseNotesPath) : '';
$serviceWorkerSource = @file_get_contents($root . '/sw.js') ?: '';
if ($rootVersion !== '' && !str_contains($publicChangelog, '## ' . $rootVersion . ' - ')) {
    bm_smoke_fail($failures, 'Public CHANGELOG.md does not include the current version heading.');
}
if ($rootVersion !== '' && ($releaseNotes === '' || !str_contains($releaseNotes, '# Bonumark Stream v' . $rootVersion . ':'))) {
    bm_smoke_fail($failures, 'Current-version GitHub release notes are missing or stale.');
}
if ($rootVersion !== '' && !str_contains($serviceWorkerSource, "bonumark-stream-static-v{$rootVersion}")) {
    bm_smoke_fail($failures, 'Service-worker cache identity does not contain the current version.');
}

$upgradeSourceEarly = @file_get_contents($root . '/admin/upgrade.php') ?: '';
$upgraderSource = @file_get_contents($root . '/_bonumark_stream/app/upgrader.php') ?: '';

if (!str_contains($upgradeSourceEarly, "require_once __DIR__ . '/../_bonumark_stream/app/upgrader.php';")
    || str_contains($upgradeSourceEarly, 'function bms_upgrade_safe_extract(')
    || !str_contains($upgraderSource, 'function bms_upgrade_safe_extract(')
    || !str_contains($upgraderSource, 'function bms_upgrade_install(')) {
    bm_smoke_fail($failures, 'Admin and CLI upgrade paths are not using one shared core upgrade engine.');
}

$nginxDocsPath = $root . '/docs/server/NGINX.md';
$nginxConfigPath = $root . '/docs/server/bonumark-stream-nginx.conf';
$nginxDocs = @file_get_contents($nginxDocsPath) ?: '';
if (!is_file($nginxDocsPath) || !is_file($nginxConfigPath)) {
    bm_smoke_fail($failures, 'Nginx deployment documentation/configuration is missing.');
} else {
    if (!str_contains($nginxDocs, 'Admin → System → System Check') || !str_contains($nginxDocs, 'HTTP `403`')) {
        bm_smoke_fail($failures, 'Nginx documentation is missing live validation guidance.');
    }
}

$readmeSource = @file_get_contents($root . '/README.md') ?: '';
$installDocsEarly = @file_get_contents($root . '/docs/INSTALL.md') ?: '';
$upgradeDocsEarly = @file_get_contents($root . '/docs/UPGRADING.md') ?: '';
// The README states the requirements in its "## Run It" section.
$readmeRunIt = preg_match('/^## Run It\R(.*?)(?=^## |\z)/ms', $readmeSource, $readmeSection) === 1 ? $readmeSection[1] : '';
foreach ([$readmeRunIt, $installDocsEarly] as $requirementsSource) {
    if (!str_contains($requirementsSource, 'PHP cURL')
        || !str_contains($requirementsSource, 'ZipArchive')
        || !str_contains($requirementsSource, 'mbstring')
        || !str_contains($requirementsSource, 'Core requirements')) {
        bm_smoke_fail($failures, 'Hosting requirements do not distinguish core requirements from optional feature capabilities, including mbstring fallbacks.');
        break;
    }
}
$manualDeployDocs = @file_get_contents($root . '/docs/server/MANUAL-DEPLOYMENT.md') ?: '';
$manualThemeDocs = @file_get_contents($root . '/docs/server/MANUAL-THEME-DEPLOYMENT.md') ?: '';
if (!str_contains($upgradeDocsEarly, 'Owner-run CLI upgrade')
    || !str_contains($upgradeDocsEarly, 'php scripts/deploy-update.php')
    || !str_contains($upgradeDocsEarly, '--site-root=/path/to/live/bonumark')
    || !str_contains($manualDeployDocs, 'rsync -avnc')
    || !str_contains($manualDeployDocs, 'Do **not** add `--delete`')
    || !str_contains($manualDeployDocs, 'php scripts/deployment-check.php')
    || !str_contains($manualDeployDocs, 'no privileged deployment helper')) {
    bm_smoke_fail($failures, 'Owner-run and manual locked-tree software deployment documentation is incomplete.');
}
if (!str_contains($manualThemeDocs, '_bonumark_stream/themes/<slug>/')
    || !str_contains($manualThemeDocs, 'assets/themes/<slug>/')
    || !str_contains($manualThemeDocs, 'Theme Health')
    || !str_contains($manualThemeDocs, 'An SVG file it doesn\'t declare gets no warning')) {
    bm_smoke_fail($failures, 'Manual locked-tree theme deployment documentation is incomplete.');
}

if (!str_contains($manualDeployDocs, "--exclude='/.github/'")
    || !str_contains($manualDeployDocs, 'repository-only `.github/` directory')) {
    bm_smoke_fail($failures, 'Manual deployment documentation does not preserve the repository-only .github boundary.');
}
// rsync matches an exclusion without a leading / at any depth: media/ would
// also leave out api/v1/media/, which is package code.
if (substr_count($manualDeployDocs, "--exclude='/media/'") !== 2
    || preg_match("~--exclude='(?!/)~", $manualDeployDocs) === 1) {
    bm_smoke_fail($failures, 'Manual deployment documentation must anchor every rsync exclusion at the release root, so it leaves out only the site\'s own media/ folder.');
}

$publicUrlProbeCode = 'require ' . var_export($root . '/_bonumark_stream/app/functions.php', true) . '; '
    . '$values=['
    . 'bms_public_url_probe_response(200,json_encode(["ok"=>true,"api"=>"bonumark-stream"])), '
    . 'bms_public_url_probe_response(200,"not bonumark"), '
    . 'bms_public_url_probe_response(404,"")]; '
    . 'echo json_encode($values);';
$publicUrlProbeCommand = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($publicUrlProbeCode) . ' 2>/dev/null';
$publicUrlProbe = json_decode(trim((string)shell_exec($publicUrlProbeCommand)), true);
if (!is_array($publicUrlProbe)
    || ($publicUrlProbe[0]['status'] ?? '') !== 'pass'
    || ($publicUrlProbe[1]['status'] ?? '') !== 'fail'
    || ($publicUrlProbe[2]['status'] ?? '') !== 'fail') {
    bm_smoke_fail($failures, 'Public URL probe response classifier failed expected pass/fail cases.');
}

// Admin partials (admin/_*.php) are refused by a rule in the admin folder, so
// a file named _*.php elsewhere on the site is not affected.

// A repository tree carries .gitattributes, the one list of repository-only
// paths. A release package built with git archive leaves out every one of
// them, .gitattributes included; there the release manifest check below
// fails any file the package holds that its manifest does not list.
$isRepositoryTree = is_file($root . '/.gitattributes');
if ($isRepositoryTree) {
    try {
        $repositoryOnlyPaths = bm_export_ignored_paths($root) ?? [];
        if (!in_array('.gitattributes', $repositoryOnlyPaths, true)) {
            bm_smoke_fail($failures, '.gitattributes must export-ignore itself, or every release package would carry it.');
        }
        foreach ($repositoryOnlyPaths as $repositoryOnlyPath) {
            if (!bm_export_ignored_present($root, $repositoryOnlyPath)) {
                bm_smoke_fail($failures, '.gitattributes export-ignores /' . $repositoryOnlyPath . ', which ' . (str_contains($repositoryOnlyPath, '*') ? 'matches nothing in this tree' : 'this tree does not have') . ': a misspelled line would leave the real path in every package.');
            }
        }
    } catch (RuntimeException $e) {
        bm_smoke_fail($failures, '.gitattributes is not in the form the release tools read: ' . $e->getMessage());
    }
}

// The tools an owner runs are in every release package. In scripts/ a
// package holds nothing else: the tests and their fixtures, which
// .gitattributes export-ignores, stay in the repository.
$ownerTools = [
    // The password tool, which prints a hash to repair an account by hand.
    '_bonumark_stream/tools/make-password-hash.php',
    // The web server rule that refuses requests for scripts/.
    'scripts/.htaccess',
    // The owner-run upgrade, docs/UPGRADING.md.
    'scripts/deploy-update.php',
    // The deployment check of a manual deployment, which the upgrade runs too.
    'scripts/deployment-check.php',
    // Migrations, checked and run, docs/server/MANUAL-DEPLOYMENT.md.
    'scripts/run-migrations.php',
    // The cron entry of scheduled tasks, docs/SCHEDULED-TASKS.md.
    'scripts/run-scheduled-tasks.php',
];
foreach ($ownerTools as $ownerTool) {
    if (!is_file($root . '/' . $ownerTool)) {
        bm_smoke_fail($failures, 'Owner tool ' . $ownerTool . ' is missing; every release package must hold it.');
    } elseif (bm_smoke_is_repository_only($ownerTool)) {
        bm_smoke_fail($failures, 'Owner tool ' . $ownerTool . ' is export-ignored by .gitattributes, so release packages would leave it out.');
    }
}
if (is_dir($root . '/scripts')) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/scripts', FilesystemIterator::SKIP_DOTS)) as $scriptsItem) {
        $scriptsFile = bm_smoke_relative($root, $scriptsItem->getPathname());
        if ($scriptsItem->isFile() && !in_array($scriptsFile, $ownerTools, true) && !bm_smoke_is_repository_only($scriptsFile)) {
            bm_smoke_fail($failures, $scriptsFile . ' would be in the release package, whose scripts/ holds only the tools an owner runs: make a test or its fixture repository-only in .gitattributes, or name a new owner tool in this test.');
        }
    }
}

$compatibilityDocs = @file_get_contents($root . '/docs/COMPATIBILITY.md') ?: '';
if (!str_contains($compatibilityDocs, 'PHP 8.1')
    || !str_contains($compatibilityDocs, 'MySQL 8.0')
    || !str_contains($compatibilityDocs, 'MariaDB 10.6')) {
    bm_smoke_fail($failures, 'Compatibility documentation is missing the documented floor targets.');
}
// SECURITY.md lists the release line of this version as supported.
$securityPolicy = @file_get_contents($root . '/SECURITY.md') ?: '';
$supportedVersions = [];
if (preg_match('/^## Supported versions\R+((?:\|[^\n]*\R?)+)/m', $securityPolicy, $supportedTable) === 1) {
    foreach (preg_split('/\R/', trim($supportedTable[1])) ?: [] as $supportedRow) {
        $cells = array_map('trim', explode('|', trim($supportedRow, " \t|")));
        if (count($cells) >= 2 && $cells[0] !== 'Version' && preg_match('/^-+$/', $cells[0]) !== 1) {
            $supportedVersions[$cells[0]] = $cells[1];
        }
    }
}
$releaseLine = implode('.', array_slice(explode('.', $rootVersion), 0, 2)) . '.x';
if (($supportedVersions[$releaseLine] ?? '') !== 'Yes') {
    bm_smoke_fail($failures, 'SECURITY.md does not list the current ' . $releaseLine . ' release line as supported.');
}
// The CI workflow is repository-only, so it is checked only in a repository tree.
if ($isRepositoryTree) {
    $compatibilityWorkflow = @file_get_contents($root . '/.github/workflows/compatibility.yml') ?: '';
    // Its database parts are the setups scripts/release/ci-tests.json names,
    // and run the tests it lists.
    $compatibilityTests = @file_get_contents($root . '/scripts/release/ci-tests.json') ?: '';
    $floorServers = array_column(array_filter((array)(json_decode($compatibilityTests, true)['setups'] ?? []), static fn(mixed $setup): bool => is_array($setup) && ($setup['php'] ?? '') === '8.1'), 'database_image');
    if (array_diff(['mysql:8.0', 'mariadb:10.6'], $floorServers) !== []
        || !str_contains($compatibilityWorkflow, 'image: ${{ matrix.database_image }}')
        || !str_contains($compatibilityWorkflow, 'php scripts/release/ci-tests.php run')
        || !str_contains($compatibilityTests, 'php scripts/database-smoke-test.php')
        || !str_contains($compatibilityTests, 'php scripts/migration-recovery-smoke-test.php')
        || !str_contains($compatibilityTests, 'php scripts/api-database-smoke-test.php')
        || !str_contains($compatibilityTests, 'php scripts/security-hardening-test.php')
        || !str_contains($compatibilityTests, 'php scripts/security-hardening-runtime-test.php')
        || !str_contains($compatibilityWorkflow, 'php scripts/release/test-tree.php')) {
        bm_smoke_fail($failures, 'Compatibility CI matrix is missing the documented floor targets, database smoke, recovery, or security regression tests, or the release package build its tests run in.');
    }
    // Every browser test needs the playwright-core this step installs, and
    // runs after an earlier failure; so must this step, in each part whose
    // tests use Chrome.
    if (preg_match('/^      - name: Prepare Chrome acceptance\n(?:        #.*\n)*        if: always\(\)(?: && [^\n]*)?\n/m', $compatibilityWorkflow) !== 1) {
        bm_smoke_fail($failures, 'Compatibility CI does not run Prepare Chrome acceptance after an earlier failure (if: always()), so one failure fails every browser test after it.');
    }
}
// What the docs say about these behaviours (Work 66H). Each entry names a
// document, a sentence it must hold, and earlier wording it must no longer
// hold, then the test and the check of it that show the sentence holds.
// The tests are repository-only, so the last is looked for only in a
// repository tree.
$docsClaimTexts = [];
$docsClaimText = static function (string $path) use ($root, &$docsClaimTexts): string {
    return $docsClaimTexts[$path] ??= (string)(@file_get_contents($root . '/' . $path) ?: '');
};
$activeThemeCheck = ['scripts/script-names-runtime-test.php', 'An active theme that holds notes.pl.txt is not used: public pages use Midnight Ledger'];
// The notes of the development builds' upgrades, kept in the repository.
$buildNotes = 'docs/development/history/upgrading-v0.8.7-to-v0.8.13.md';
$svgWarningCheck = ['scripts/security-hardening-test.php', 'Theme Health warns about an SVG file only when theme.json declares it'];
$contentNamesCheck = ['scripts/api-request-handling-runtime-test.php', 'content names an item uploaded in Admin by its /media/ address and by its stored file name'];
$referenceFieldsCheck = ['scripts/api-request-handling-runtime-test.php', 'A token without media:read names in its reference fields only media it uploaded itself'];
$requestIdKeyCheck = ['scripts/api-request-handling-runtime-test.php', 'A body request_id is the idempotency key: the same request gets the stored answer, other content gets 409 idempotency_key_conflict'];
$requestIdShownCheck = ['scripts/api-request-handling-runtime-test.php', 'A client_request_id is stored with its audit log entry, and Recent API activity, whose columns are Time, Event, Token, Status, Route and Message, does not show it'];
$auditAgeCheck = ['scripts/api-request-handling-runtime-test.php', 'Until an entry is recorded, rows older than 90 days stay'];
$docsClaims = [
    // An active theme that holds a file a theme cannot hold.
    ['docs/THEMING.md', 'An active theme that holds such a file is not used while it does: public pages use Midnight Ledger, and Admin → Settings → Themes shows Midnight Ledger as the active theme and lists the file under the theme.', ['a theme that is already active keeps working'], $activeThemeCheck],
    ['docs/THEMING.md', 'The site keeps the theme as its choice, so once the file is renamed or removed, public pages use the theme again without activating it again.', [], ['scripts/script-names-runtime-test.php', 'Once the file is removed, public pages use the theme again, without activating it again']],
    ['docs/UPGRADING.md', 'An active theme that holds such a file is not used while it does: after the upgrade, public pages use Midnight Ledger until the file is renamed or removed, and then use the theme again, without activating it again.', ['a theme that is already active keeps working'], $activeThemeCheck],
    // The files a theme may hold.
    ['docs/THEMING.md', 'A package that holds any other file is refused whole, and nothing is installed:', ['; it leaves out any other file of the package.'], ['scripts/script-names-runtime-test.php', 'Install Theme refuses a package that holds a .ttf, .otf, .map, .scss, .avif or .html file, a name that starts with a dot, or a file in a vendor folder, names the file, and installs nothing']],
    ['docs/THEMING.md', 'and leaves out any other file of the package that a theme may hold.', [], ['scripts/script-names-runtime-test.php', 'Install Theme installs a package with undeclared files of types a theme may hold, and leaves those files out']],
    // Theme Health's SVG warnings.
    ['docs/THEMING.md', "Theme Health warns about each SVG image and screenshot the theme's `theme.json` declares; an SVG file it does not declare gets no warning.", ['Theme Health lists each SVG file as a warning'], $svgWarningCheck],
    ['docs/THEMING.md', 'and an SVG image or screenshot its `theme.json` declares.', ['and an installed SVG image.'], $svgWarningCheck],
    [$buildNotes, 'Theme Health warns about each SVG image and screenshot its `theme.json` declares.', ['Theme Health lists each SVG file as a warning'], $svgWarningCheck],
    ['docs/UPGRADING.md', 'A theme that uses SVG shows a warning for each SVG image and screenshot its `theme.json` declares, and stays active.', ['shows a warning for each SVG file and stays active'], $svgWarningCheck],
    // An <img> tag whose address has no quotation marks.
    [$buildNotes, 'The panes now read a value without quotation marks as empty too, and show such a tag as written, as they show an image whose address the public page refuses.', [], ['scripts/markdown-renderer-corpus-test.php', 'An <img> tag whose address has no quotation marks is left out of the editor']],
    // A first line that is a level-1 heading.
    [$buildNotes, 'A first line that is a level-1 heading, `#` and a space or a tab before its text as in `# Title`, is still left out, after blank lines too, and so is a first line of just `#` with the next line of text. A first line such as `## Title` or `#tag` is not a level-1 heading, and shows.', ['A first line that starts with `#`, after blank lines too, is still left out.'], ['scripts/markdown-reference-test.php', 'ref_public("#tag\n\nBody", "<p>#tag</p>\n<p>Body</p>")']],
    // media:read: what the reference fields name, and what content can name.
    ['docs/API.md', "| `media:read` | Allows a post's media reference fields, `media_id`, `media_ids`, `media_url`, `media_urls`, and `media_items`, to name any media library item. Without it, those fields name only media the token uploaded itself. An image in `content` or in a caption can name any library file by its `/media/` address or stored file name, with or without this scope. |", ['Allows a post to embed any media library item by its ID or address.'], $contentNamesCheck],
    ['docs/API.md', '| Post whose `media_id`, `media_ids`, `media_url`, `media_urls`, or `media_items` names library media the token did not upload | Post scopes above plus `media:read` |', ['| Post that embeds library media the token did not upload |'], $referenceFieldsCheck],
    ['docs/API.md', 'It can name any file of the library this way, whoever uploaded it, with or without `media:read`.', [], $contentNamesCheck],
    ['docs/API.md', 'The rule is for the reference fields only: an image in `content` or in a caption can name any library file by its `/media/` address or stored file name, whoever uploaded it.', ['A token without `media:read` can reference only media it uploaded itself'], $contentNamesCheck],
    ['docs/REMOTE-POSTING.md', '- `media:read` token scope, for media reference fields that name media library items the token did not upload', ['to embed media library items the token did not upload'], $referenceFieldsCheck],
    ['docs/REMOTE-POSTING.md', "An image in a post's text or a caption can still name any media library file by its `/media/` address or stored file name.", ['A token without the `media:read` scope can embed only media it uploaded itself.'], $contentNamesCheck],
    ['docs/REMOTE-POSTING-CLIENTS.md', '| Name media library items the token did not upload in `media_id`, `media_ids`, `media_url`, `media_urls`, or `media_items` |', ['| Embed media library items the token did not upload |'], $referenceFieldsCheck],
    ['docs/UPGRADING.md', "An image in a post's `content` or a caption is not limited this way: it can name any library file by its `/media/` address or stored file name, as before.", ['A token can now embed only media it uploaded itself'], $contentNamesCheck],
    ['SECURITY.md', "Without the `media:read` scope, a Remote API token's media reference fields name only media it uploaded itself.", ['A Remote API token without the `media:read` scope can embed only media it uploaded itself.'], $referenceFieldsCheck],
    ['_bonumark_stream/migrations/README.md', "so, without `media:read`, a token's media reference fields name only media it uploaded itself.", ['so a token without `media:read` can embed only media it uploaded itself'], $referenceFieldsCheck],
    ['_bonumark_stream/app/api.php', "Without it, a client can embed that way only media it uploaded itself, but an image in a post\\'s text can still name any library file by its /media/ address or stored file name.", [], ['scripts/api-request-handling-runtime-test.php', 'media:read text says the scope is for IDs and addresses']],
    ['docs/openapi/bonumark-stream-api.json', 'The rule is for the reference fields only: an image in content can name any library file by its /media/ address or stored file name.', ['A token without media:read can embed only media it uploaded itself'], $contentNamesCheck],
    // An image that names a library file by its upload name.
    ['docs/API.md', "wherever the image's address points: with a library file uploaded as `harbor.jpg`, `https://cdn.example.net/photos/harbor.jpg` is refused too.", ['An image whose address names no library file, such as one on another site, is kept as written.'], ['scripts/media-library-names-runtime-test.php', 'whose image names a library file by its upload name, with HTTP 422 media_name_not_allowed']],
    // The audit log.
    ['docs/API.md', "is recorded as `idempotency_replay`, with the stored answer's status, and is shown as a success or a failure as that answer was: a stored `500 server_error` is a failure.", ['and is shown as a success even when that answer was a failure'], ['scripts/api-request-handling-runtime-test.php', 'The same request sent again gets the stored 500, recorded as idempotency_replay with status 500 and shown as a failure']],
    ['docs/API.md', 'A status check with a token, `GET /api/v1/status`, is recorded as `status_check` once its answer is built.', [], ['scripts/api-request-handling-runtime-test.php', 'A status check whose answer ends in 500 server_error is recorded once, as status_check_error with code server_error, and not as a success']],
    ['docs/API.md', 'Each new entry removes up to 100 entries older than 90 days, the oldest first; nothing else removes them. While no entry is recorded, as while the API is off or no client uses it, older entries stay, and Recent API activity still lists the latest of them.', ['Entries are kept for 90 days, then removed.'], $auditAgeCheck],
    ['SECURITY.md', 'Each new entry removes entries older than 90 days.', ['and removes entries after 90 days.'], $auditAgeCheck],
    // Request IDs and idempotency keys.
    ['docs/API.md', 'The header is used when it is sent; otherwise `idempotency_key`, then `client_request_id`, then `request_id`.', [], $requestIdKeyCheck],
    ['docs/openapi/bonumark-stream-api.json', 'Without either, client_request_id is the key, and then request_id.', [], $requestIdKeyCheck],
    ['docs/API.md', "| `client_request_id` | No | Request ID, stored with the request's audit log entry, up to 80 characters. Recent API activity does not show it. |", ['| `client_request_id` | No | Request ID shown in the audit log. |'], $requestIdShownCheck],
    ['docs/openapi/bonumark-stream-api.json', "Client request ID, stored with the request's audit log entry, up to 80 characters; Recent API activity does not show it.", ['Client request ID, shown in the audit log'], $requestIdShownCheck],
    // A post's time and hash in the read API.
    ['docs/openapi/bonumark-stream-api.json', "On a site whose timezone is not UTC, a post published before the site's upgrade to v0.5.23 stored its time on the site's clock, and is read on that clock, as its page reads it.", ["and gives that clock time marked as UTC."], ['scripts/api-request-handling-runtime-test.php', 'gives the moment its page shows, in UTC']],
    ['docs/openapi/bonumark-stream-api.json', "HMAC-SHA-256, in hexadecimal, of the hash Bonumark Stream stores for the post, keyed with a key made from the site's security salt. The stored hash is made from the post's Markdown body and its front matter, so this changes when either changes; a post with no stored hash uses the hash of its body.", ["SHA-256, in hexadecimal, of the post's content.", 'SHA-256, in hexadecimal, that Bonumark Stream stores for the post'], ['scripts/api-request-handling-runtime-test.php', 'content_hash is HMAC-SHA-256 of the hash stored for the post, keyed from the security salt, and not the stored hash']],
    ['docs/API.md', "It is an HMAC-SHA-256, in hexadecimal, of the hash the site stores for the post, keyed with a key made from the site's `security_salt`: compare it only with an earlier `content_hash` from the same site.", ["so it says nothing else about the post: compare it only"], ['scripts/api-request-handling-runtime-test.php', 'content_hash changes when the post changes, and is the HMAC of its new stored hash']],
    // Without a usable salt, the read API leaves content_hash out.
    ['docs/API.md', "A `security_salt` that is empty, still the placeholder from `config.sample.php`, or shorter than 32 characters makes no key, so the read API leaves `content_hash` out of each post", ["so the HMAC's key is empty"], ['scripts/api-request-handling-runtime-test.php', 'the read API leaves content_hash out, in a single read and in the list']],
    ['docs/openapi/bonumark-stream-api.json', 'Left out when the site has no usable security salt: one that is empty, the config.sample.php placeholder, or shorter than 32 characters.', ["and the HMAC's key is then empty"], ['scripts/api-request-handling-runtime-test.php', 'the read API leaves content_hash out, in a single read and in the list']],
    [$buildNotes, 'Such a site now leaves `content_hash` out of each post.', [], ['scripts/api-request-handling-runtime-test.php', 'the read API leaves content_hash out, in a single read and in the list']],
    // The recipes' keys: one made from the text, or from the event, never
    // a fixed key or a time, which two requests with other text share.
    ['docs/REMOTE-POSTING-CLIENTS.md', 'client_request_id: shortcuts-, then the Hash from step 2', ['client_request_id: shortcuts-draft-001'], $requestIdKeyCheck],
    ['docs/REMOTE-POSTING-CLIENTS.md', 'Idempotency-Key: shortcuts-, then the Hash from step 2', ['Idempotency-Key: shortcuts-draft-001'], $requestIdKeyCheck],
    ['docs/REMOTE-POSTING-CLIENTS.md', '"client_request_id": "UNIQUE_ID_FROM_THE_TRIGGER"', ['"client_request_id": "ifttt-{{OccurredAt}}"'], $requestIdKeyCheck],
    // A build starts by rebuilding the last delivered build.
    ['CONTRIBUTING.md', 'Before it builds, `build.sh` rebuilds the last delivered build, the last entry in `BUILDS.json` with a build commit, from that commit, and refuses to build unless that ZIP has the SHA-256 and size the ledger records.',
        ["with the build commit of the ledger's last entry, rebuilds the last delivered build. Its SHA-256 must be the ledger's."], ['scripts/release/release-tools-test.php', 'build.sh with that git refuses to build, makes no ZIP and no output folder']],
];
foreach ($docsClaims as [$claimDoc, $claimSays, $claimOld, $claimSee]) {
    $claimText = $docsClaimText($claimDoc);
    if (!str_contains($claimText, $claimSays)) {
        bm_smoke_fail($failures, $claimDoc . ' must say: ' . $claimSays);
    }
    foreach ($claimOld as $old) {
        if (str_contains($claimText, $old)) {
            bm_smoke_fail($failures, $claimDoc . ' still holds earlier wording the code does not match: ' . $old);
        }
    }
    if ($isRepositoryTree && !str_contains($docsClaimText($claimSee[0]), $claimSee[1])) {
        bm_smoke_fail($failures, $claimSee[0] . ' no longer holds the check that shows ' . $claimDoc . ' is right ("' . $claimSee[1] . '"): ' . $claimSays);
    }
}

// The status endpoint answers without a token, as with one.
$openApiObjects = json_decode($docsClaimText('docs/openapi/bonumark-stream-api.json'));
$statusSecurity = $openApiObjects->paths->{'/api/v1/status'}->get->security ?? null;
if (!is_array($statusSecurity) || count($statusSecurity) !== 2
    || !($statusSecurity[0] instanceof stdClass) || get_object_vars($statusSecurity[0]) !== []
    || !($statusSecurity[1] instanceof stdClass) || array_keys(get_object_vars($statusSecurity[1])) !== ['bearerAuth'] || $statusSecurity[1]->bearerAuth !== []) {
    bm_smoke_fail($failures, 'The OpenAPI file must give GET /api/v1/status the security [{}, {"bearerAuth": []}]: it answers without a token, and with one.');
}
if ($isRepositoryTree && !str_contains($docsClaimText('scripts/api-database-smoke-test.php'), "'api' => 'bonumark-stream', 'authenticated' => false]")) {
    bm_smoke_fail($failures, 'scripts/api-database-smoke-test.php no longer checks that the status endpoint answers without a token, as the OpenAPI file says.');
}

// A scheduled_at example the API refuses as past teaches a client to send
// 422 invalid_scheduled_at.
$scheduledExamples = 0;
foreach (['docs/API.md', 'docs/REMOTE-POSTING.md', 'docs/REMOTE-POSTING-CLIENTS.md', 'docs/openapi/bonumark-stream-api.json'] as $scheduledDoc) {
    preg_match_all('/(?:"scheduled_at":\s*"|Example: )(\d{4}-\d{2}-\d{2})[T ]\d{2}:\d{2}/', $docsClaimText($scheduledDoc), $scheduledMatches);
    foreach ($scheduledMatches[1] as $scheduledDate) {
        $scheduledExamples++;
        if ($scheduledDate <= gmdate('Y-m-d')) {
            bm_smoke_fail($failures, $scheduledDoc . ' gives the scheduled_at example ' . $scheduledDate . ', which is not ahead of today, so the API would refuse it with invalid_scheduled_at: move the example later.');
        }
    }
}
if ($scheduledExamples < 4) {
    bm_smoke_fail($failures, 'The docs give fewer scheduled_at examples than the four this test reads (' . $scheduledExamples . '): update this test with them.');
}

// COMPATIBILITY.md names every browser test and every ActivityPub test of
// scripts/release/ci-tests.json, on the line that lists its kind. A new
// test of either kind needs its phrase here and on that line.
if ($isRepositoryTree) {
    $compatibilityLines = [
        'activitypub' => '- every ActivityPub suite: ',
        'http' => '- HTTP regression tests, ',
        'browser' => '- browser tests in Chrome of ',
    ];
    $compatibilityPhrases = [
        'Run export files HTTP regression test, with Chrome' => ['browser', 'the static copy an export holds'],
        'Run revocation confirmation browser regression' => ['browser', 'revocation confirmation'],
        'Run System interface HTTP regression test, with Chrome acceptance' => ['browser', "System's Chrome acceptance runs in the two PHP 8.3 setups"],
        'Run System interface HTTP regression test; Chrome acceptance runs in the PHP 8.3 jobs' => ['browser', "System's Chrome acceptance runs in the two PHP 8.3 setups"],
        'Run Admin navigation HTTP and browser regression test' => ['browser', 'Admin navigation'],
        'Run atomic Page creation runtime and browser regression' => ['browser', 'Page creation'],
        'Run Admin inline handler HTTP and browser regression' => ['browser', 'inline handlers'],
        'Run script loading regression' => ['browser', 'script loading'],
        'Run editor places and media browser regression test' => ['browser', "the editor's Location card, Add Media tiles and Publish card"],
        'Run public drawing browser regression' => ['browser', 'public drawing'],
        'Run stepped export and import browser regression' => ['browser', 'stepped export and import'],
        'Run editor round-trip browser regression' => ['browser', 'the editor (round trip'],
        'Run editor Markdown corpus browser regression' => ['browser', 'the Markdown corpus'],
        'Run editor browser copies regression' => ['browser', 'browser copies'],
        'Run Page values follow the Page HTTP regression test' => ['browser', "a Page's address following its title"],
        'Run editor server autosave browser regression' => ['browser', 'server autosave'],
        'Run editor recovery differential browser test' => ['browser', 'Editor Recovery against earlier editors'],
        'Run editor fidelity browser regression' => ['browser', 'fidelity'],
        'Run editor writing HTTP and browser regression' => ['browser', 'what is typed and pasted'],
        'Run texts the editor keeps browser regression' => ['browser', 'the texts it keeps'],
        'Run texts the composer keeps browser regression' => ['browser', 'the composer and Quick edit with the texts they keep'],
        'Run plain text from HTML regression test' => ['browser', 'plain text from HTML'],
        'Run sign-in lifetime text browser regression' => ['browser', 'sign-in lifetime text'],
        'Run browser copies of two installs regression' => ['browser', 'browser copies of two installs at one address'],
        'Run install folder with a space browser regression' => ['browser', 'signing in to an install in a folder whose name has a space'],
        'Run refused comment and another account browser regression' => ['browser', 'a refused comment sent again after another account signs in'],
        'Run pages over HTTPS browser regression' => ['browser', 'pages over HTTPS on a site that moved to it'],
        'Run character set browser regression' => ['browser', 'pages on a host with another character set'],
        'Run Analytics screen HTTP regression test' => ['browser', "the Analytics screen's cards"],
        'Run palette consistency browser regression' => ['browser', 'palette consistency'],
        'Run service worker browser regression' => ['browser', 'the service worker'],
        'Run dead Admin CSS browser regression' => ['browser', 'dead Admin CSS'],
        'Run Theme Settings test' => ['browser', "what Midnight Ledger's settings change on each kind of page"],
        'Run dead theme CSS browser regression' => ['browser', 'dead theme CSS'],
        'Run theme focus browser regression' => ['browser', 'theme focus regressions in the PHP 8.3/MySQL 8.4 setup'],
        'Run ActivityPub foundation test' => ['activitypub', 'foundation'],
        'Run ActivityPub read-only identity test' => ['activitypub', 'read-only identity'],
        'Run ActivityPub security test' => ['activitypub', 'security'],
        'Run ActivityPub Stage 5 interaction test' => ['activitypub', 'Stage 5 interactions'],
        'Run ActivityPub Stage 6 owner participation test' => ['activitypub', 'Stage 6 owner participation'],
        'Run ActivityPub Stage 6.5 frontend federation test' => ['activitypub', 'Stage 6.5 frontend federation'],
        'Run ActivityPub cache cleanup regression and negative controls' => ['activitypub', 'remote cache cleanup with its two negative controls'],
        'Run ActivityPub inbox lookup limits test' => ['activitypub', 'inbox lookup limits'],
        'Run ActivityPub inbox growth test' => ['activitypub', 'inbox growth'],
        'Run ActivityPub remote actors test' => ['activitypub', 'remote actors'],
        'Run ActivityPub stored identifiers test' => ['activitypub', 'stored identifiers'],
        'Run ActivityPub inbox receipts test' => ['activitypub', 'inbox receipts'],
        'Run ActivityPub addresses and ids test' => ['activitypub', 'addresses and ids'],
        'Run ActivityPub followed notes test' => ['activitypub', 'followed notes'],
        'Run ActivityPub deliveries test' => ['activitypub', 'deliveries'],
        'Run ActivityPub blocks test' => ['activitypub', 'blocks'],
        'Run ActivityPub pause test' => ['activitypub', 'posts changed during a pause'],
        'Run ActivityPub content test' => ['activitypub', 'the content of posts, replies and notes'],
        'Run ActivityPub content over HTTP test' => ['http', 'account and collections'],
        'Run ActivityPub folder addresses HTTP regression test' => ['http', "ActivityPub's folder addresses"],
        'Run ActivityPub stored activities HTTP regression test' => ['http', 'stored activities'],
        'Run ActivityPub withdrawn post HTTP regression test' => ['http', 'withdrawn posts'],
        'Run remote reply text HTTP regression test' => ['http', 'remote reply text'],
    ];
    $compatibilityDoc = $docsClaimText('docs/COMPATIBILITY.md');
    $compatibilityLineText = [];
    foreach ($compatibilityLines as $kind => $start) {
        $compatibilityLineText[$kind] = preg_match('/^' . preg_quote($start, '/') . '.*$/m', $compatibilityDoc, $lineMatch) === 1 ? $lineMatch[0] : '';
        if ($compatibilityLineText[$kind] === '') {
            bm_smoke_fail($failures, 'docs/COMPATIBILITY.md has no line starting "' . $start . '"; this test reads that line.');
        }
    }
    $listedTests = json_decode($docsClaimText('scripts/release/ci-tests.json'), true);
    $listedNames = [];
    foreach ((array)($listedTests['tests'] ?? []) as $listedTest) {
        $listedName = (string)($listedTest['name'] ?? '');
        $listedNames[$listedName] = true;
        $listedCommands = implode("\n", array_map('strval', (array)($listedTest['run'] ?? [])));
        $isBrowserTest = in_array('chrome', (array)($listedTest['needs'] ?? []), true);
        $isActivityPubTest = str_starts_with($listedName, 'Run ') && preg_match('/^php scripts\/activitypub-[a-z0-9-]+\.php/m', $listedCommands) === 1;
        if (($isBrowserTest || $isActivityPubTest) && !isset($compatibilityPhrases[$listedName])) {
            bm_smoke_fail($failures, 'scripts/release/ci-tests.json runs "' . $listedName . '", which docs/COMPATIBILITY.md must name: add its phrase there and here.');
        }
    }
    foreach ($compatibilityPhrases as $phraseTest => [$phraseKind, $phrase]) {
        if (!isset($listedNames[$phraseTest])) {
            bm_smoke_fail($failures, 'This test names "' . $phraseTest . '", which scripts/release/ci-tests.json no longer runs: remove it here, and its phrase from docs/COMPATIBILITY.md.');
        } elseif (!str_contains($compatibilityLineText[$phraseKind] ?? '', $phrase)) {
            bm_smoke_fail($failures, 'docs/COMPATIBILITY.md does not name "' . $phrase . '" on its line "' . $compatibilityLines[$phraseKind] . '…", which "' . $phraseTest . '" runs.');
        }
    }
}

if (!str_contains($installDocsEarly, 'Fresh install on a locked-down application tree')
    || !str_contains($manualDeployDocs, 'php scripts/run-migrations.php --check')
    || !str_contains($manualDeployDocs, '--confirm-backup --from-version="$CURRENT_VERSION"')) {
    bm_smoke_fail($failures, 'Locked-down fresh-install or generic manual migration documentation is incomplete.');
}

$unguardedMbPatterns = [
    '$excerpt = mb_substr(',
    'return mb_strlen($source)',
    '$titleText = mb_substr(',
    'return mb_substr($text, 0, 156)',
    '$label = mb_substr(',
    '$safeError = mb_substr(',
    'if (mb_strlen($value',
];
foreach (bm_smoke_files($root, !$checkReleaseManifest) as $phpPath) {
    if (strtolower(pathinfo($phpPath, PATHINFO_EXTENSION)) !== 'php') {
        continue;
    }
    if (bm_smoke_relative($root, $phpPath) === 'scripts/smoke-test.php') {
        continue;
    }
    $phpSource = @file_get_contents($phpPath) ?: '';
    foreach ($unguardedMbPatterns as $pattern) {
        if (str_contains($phpSource, $pattern)) {
            bm_smoke_fail($failures, 'Potential unguarded mbstring dependency remains: ' . bm_smoke_relative($root, $phpPath) . ' (' . $pattern . ')');
        }
    }
}

$noMbProbeCode = 'require ' . var_export($root . '/_bonumark_stream/app/functions.php', true) . '; '
    . 'echo (function_exists("mb_strlen")?"mb-on":"mb-off") . "|" . bms_text_length("abc") . "|" . bms_text_substr("abcdef",0,3);';
$noMbProbeCommand = escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($noMbProbeCode) . ' 2>/dev/null';
$noMbProbe = trim((string)shell_exec($noMbProbeCommand));
if ($noMbProbe !== 'mb-off|3|abc') {
    bm_smoke_fail($failures, 'Core multibyte fallbacks did not work with php -n / mbstring unavailable. Got: ' . $noMbProbe);
}

$hostingProbeCode = 'require ' . var_export($root . '/_bonumark_stream/app/functions.php', true) . '; '
    . '$_SERVER["SERVER_SOFTWARE"]="nginx/1.24.0"; '
    . '$web=bms_web_server_capability(); '
    . '$sizes=[bms_php_ini_bytes("2M"),bms_php_ini_bytes("1G")]; '
    . 'echo json_encode(["family"=>$web["family"]??"","sizes"=>$sizes]);';
$hostingProbeCommand = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($hostingProbeCode) . ' 2>/dev/null';
$hostingProbe = json_decode(trim((string)shell_exec($hostingProbeCommand)), true);
if (!is_array($hostingProbe)
    || ($hostingProbe['family'] ?? '') !== 'nginx'
    || ($hostingProbe['sizes'][0] ?? 0) !== 2097152
    || ($hostingProbe['sizes'][1] ?? 0) !== 1073741824) {
    bm_smoke_fail($failures, 'Hosting capability helper probe failed for Nginx detection or PHP ini byte parsing.');
}

$databaseCompatibilityProbeCode = 'require ' . var_export($root . '/_bonumark_stream/app/database.php', true) . '; '
    . '$values=['
    . 'bms_database_server_info_from_version("8.0.36-0ubuntu0.22.04.1"),'
    . 'bms_database_server_info_from_version("5.5.5-10.11.8-MariaDB-0+deb12u1"),'
    . 'bms_database_server_info_from_version("5.7.44-log"),'
    . 'bms_database_server_info_from_version("10.5.27-MariaDB")];'
    . 'echo json_encode($values);';
$databaseCompatibilityProbeCommand = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($databaseCompatibilityProbeCode) . ' 2>/dev/null';
$databaseCompatibilityProbe = json_decode(trim((string)shell_exec($databaseCompatibilityProbeCommand)), true);
if (!is_array($databaseCompatibilityProbe)
    || ($databaseCompatibilityProbe[0]['family'] ?? '') !== 'mysql'
    || empty($databaseCompatibilityProbe[0]['supported'])
    || ($databaseCompatibilityProbe[1]['family'] ?? '') !== 'mariadb'
    || ($databaseCompatibilityProbe[1]['version'] ?? '') !== '10.11.8'
    || empty($databaseCompatibilityProbe[1]['supported'])
    || !empty($databaseCompatibilityProbe[2]['supported'])
    || !empty($databaseCompatibilityProbe[3]['supported'])) {
    bm_smoke_fail($failures, 'Database compatibility parser failed MySQL/MariaDB supported/unsupported version probes.');
}

$cardTemplate = @file_get_contents($root . '/_bonumark_stream/app/views/default/templates/card.php') ?: '';
$streamCardComponentDir = $root . '/_bonumark_stream/app/views/default/components/stream-card';
$streamCardComponentFiles = glob($streamCardComponentDir . '/*.php') ?: [];
sort($streamCardComponentFiles);
$streamCardComponentsSource = '';
foreach ($streamCardComponentFiles as $streamCardComponentFile) {
    $streamCardComponentsSource .= "
" . (@file_get_contents($streamCardComponentFile) ?: '');
}
$profileTemplate = @file_get_contents($root . '/_bonumark_stream/app/views/default/templates/profile.php') ?: '';
$profileComponentDir = $root . '/_bonumark_stream/app/views/default/components/profile';
$profileComponentFiles = glob($profileComponentDir . '/*.php') ?: [];
sort($profileComponentFiles);
$profileComponentsSource = '';
foreach ($profileComponentFiles as $profileComponentFile) {
    $profileComponentsSource .= "
" . (@file_get_contents($profileComponentFile) ?: '');
}
$defaultThemeManifest = @file_get_contents($root . '/_bonumark_stream/themes/default/theme.json') ?: '';

if (str_contains($defaultThemeManifest, '"profile_layouts"')) {
    bm_smoke_fail($failures, 'Bundled theme must not advertise a universal Profile layout selector.');
}

$readme = @file_get_contents($root . '/README.md') ?: '';
$upgradeDocs = @file_get_contents($root . '/docs/UPGRADING.md') ?: '';

// The "Current version" line under the README's "## Status", which
// scripts/release/bump.php moves with every build.
if ($rootVersion !== '' && preg_match('/^- \*\*Current version:\*\* ' . preg_quote($rootVersion, '/') . '(?![0-9]|\.[0-9])/m', $readme) !== 1) {
    bm_smoke_fail($failures, 'README.md current version is stale.');
}

$adminUiGuidelines = @file_get_contents($root . '/docs/ADMIN-UI-GUIDELINES.md') ?: '';
$contributing = @file_get_contents($root . '/CONTRIBUTING.md') ?: '';
foreach ([
    '# Bonumark Stream Admin UI Guidelines',
    '## Use the closest established workflow',
    '## CSS ownership',
    '## Responsive behavior',
    '## Accessibility',
    '## Acceptance checklist',
] as $requiredAdminUiGuideline) {
    if (!str_contains($adminUiGuidelines, $requiredAdminUiGuideline)) {
        bm_smoke_fail($failures, 'Admin UI contract is missing required guidance: ' . $requiredAdminUiGuideline);
    }
}
if (!str_contains($adminUiGuidelines, 'Do not add new authenticated Admin workflow styling to `admin.css` by default.')) {
    bm_smoke_fail($failures, 'Admin UI contract does not protect the legacy admin.css compatibility boundary.');
}
if (!str_contains($contributing, 'docs/ADMIN-UI-GUIDELINES.md') || !str_contains($contributing, 'closest existing workflow')) {
    bm_smoke_fail($failures, 'CONTRIBUTING.md does not enforce the Admin UI contract or workflow-reference requirement.');
}

$installDocs = @file_get_contents($root . '/docs/INSTALL.md') ?: '';
$remotePostingDocs = @file_get_contents($root . '/docs/REMOTE-POSTING.md') ?: '';
if ($rootVersion !== '' && !str_contains($installDocs, 'Bonumark Stream v' . $rootVersion)) {
    bm_smoke_fail($failures, 'Install guide current version is stale.');
}
if ($rootVersion !== '' && !str_contains($upgradeDocs, 'Bonumark Stream v' . $rootVersion)) {
    bm_smoke_fail($failures, 'Upgrade guide current version is stale.');
}
if ($rootVersion !== '' && !str_contains($remotePostingDocs, 'Current status in v' . $rootVersion)) {
    bm_smoke_fail($failures, 'Remote Posting guide current version is stale.');
}

$quickPostSource = @file_get_contents($root . '/admin/quick-post.php') ?: '';

$apiDocs = @file_get_contents($root . '/docs/API.md') ?: '';
if ($rootVersion !== '' && !str_contains($apiDocs, '"version": "' . $rootVersion . '"')) {
    bm_smoke_fail($failures, 'API documentation response examples do not use the current version.');
}
if (!is_file($root . '/api/v1/stream/posts.php')) {
    bm_smoke_fail($failures, 'Remote stream posts API endpoint is missing.');
}
if (!is_file($root . '/api/v1/media.php')) {
    bm_smoke_fail($failures, 'Remote media API endpoint is missing.');
}
if (!is_file($root . '/api/v1/media/import.php')) {
    bm_smoke_fail($failures, 'Remote media import API endpoint is missing.');
}
if (!str_contains($apiDocs, 'POST /api/v1/stream/posts')) {
    bm_smoke_fail($failures, 'docs/API.md does not document the remote stream posts endpoint.');
}
if (!str_contains($apiDocs, 'GET /api/v1/stream/posts')) {
    bm_smoke_fail($failures, 'docs/API.md does not document the read-only stream posts endpoint.');
}
if (!str_contains($apiDocs, 'POST /api/v1/media')) {
    bm_smoke_fail($failures, 'docs/API.md does not document the remote media endpoint.');
}
if (!str_contains($apiDocs, 'POST /api/v1/media/import')) {
    bm_smoke_fail($failures, 'docs/API.md does not document the remote media import endpoint.');
}
if (!str_contains($apiDocs, 'placeholder_media_rejected')) {
    bm_smoke_fail($failures, 'docs/API.md does not document placeholder media rejection.');
}
if (!str_contains($apiDocs, 'media_uploads')) {
    bm_smoke_fail($failures, 'docs/API.md does not document embedded media upload fields for remote stream posts.');
}
if (!str_contains($apiDocs, 'embedded_media')) {
    bm_smoke_fail($failures, 'docs/API.md does not document embedded media in the remote post response.');
}
if (!str_contains($apiDocs, 'stream:publish')) {
    bm_smoke_fail($failures, 'docs/API.md does not document the stream:publish scope.');
}
if (!str_contains($apiDocs, 'Idempotency-Key')) {
    bm_smoke_fail($failures, 'docs/API.md does not document idempotency.');
}
if (!str_contains($apiDocs, 'media:upload')) {
    bm_smoke_fail($failures, 'docs/API.md does not document the media:upload scope.');
}
$openApiPath = $root . '/docs/openapi/bonumark-stream-api.json';
if (!is_file($openApiPath)) {
    bm_smoke_fail($failures, 'OpenAPI schema is missing.');
} else {
    $openApi = json_decode((string)file_get_contents($openApiPath), true);
    if (!is_array($openApi) || ($openApi['openapi'] ?? '') === '' || empty($openApi['paths']['/api/v1/stream/posts']) || empty($openApi['paths']['/api/v1/media']) || empty($openApi['paths']['/api/v1/media/import'])) {
        bm_smoke_fail($failures, 'OpenAPI schema is invalid or missing required API paths.');
    } else {
        if ($rootVersion !== '' && (string)($openApi['info']['version'] ?? '') !== $rootVersion) {
            bm_smoke_fail($failures, 'OpenAPI info.version does not match VERSION.');
        }
        foreach (($openApi['paths'] ?? []) as $path => $methods) {
            if (is_array($methods) && array_key_exists('head', $methods)) {
                bm_smoke_fail($failures, 'OpenAPI Action schema must not include HEAD operations: ' . $path);
            }
            if (is_array($methods)) {
                foreach ($methods as $method => $operation) {
                    if (is_array($operation) && strlen((string)($operation['description'] ?? '')) > 300) {
                        bm_smoke_fail($failures, 'OpenAPI operation description is over 300 characters: ' . $path . ' ' . $method);
                    }
                }
            }
        }
    }
}
if (!is_file($root . '/docs/CHATGPT-ACTIONS.md')) {
    bm_smoke_fail($failures, 'ChatGPT Actions documentation is missing.');
}
$clientDocsPath = $root . '/docs/REMOTE-POSTING-CLIENTS.md';
$clientDocs = @file_get_contents($clientDocsPath) ?: '';
if (!is_file($clientDocsPath)) {
    bm_smoke_fail($failures, 'Remote Posting client examples documentation is missing.');
} else {
    foreach (['GET /api/v1/stream/posts', 'POST /api/v1/stream/posts', 'POST /api/v1/media', 'media_import_url', 'Idempotency-Key', 'Authorization: Bearer YOUR_API_TOKEN_HERE'] as $requiredClientText) {
        if (!str_contains($clientDocs, $requiredClientText)) {
            bm_smoke_fail($failures, 'Remote Posting client examples are missing required text: ' . $requiredClientText);
        }
    }
}

$remotePostingDocs = @file_get_contents($root . '/docs/REMOTE-POSTING.md') ?: '';
$apiDatabaseSmoke = @file_get_contents($root . '/scripts/api-database-smoke-test.php') ?: '';
$apiRouteFiles = [
    'api/v1/status.php' => 'bms_api_handle_status_endpoint();',
    'api/v1/stream/posts.php' => 'bms_api_handle_stream_posts_endpoint();',
    'api/v1/media.php' => 'bms_api_handle_media_endpoint();',
    'api/v1/media/import.php' => 'bms_api_handle_media_import_endpoint();',
];
foreach ($apiRouteFiles as $relative => $handlerCall) {
    $path = $root . '/' . $relative;
    $contents = @file_get_contents($path) ?: '';
    if (!is_file($path)) {
        bm_smoke_fail($failures, 'Required API route file is missing: ' . $relative);
        continue;
    }
}
foreach (['status:read', 'stream:read', 'stream:draft', 'stream:publish', 'media:upload', 'media:read'] as $requiredScope) {
    if (!str_contains($apiDocs, $requiredScope) || !str_contains($remotePostingDocs, $requiredScope)) {
        bm_smoke_fail($failures, 'Remote API documentation is missing required scope: ' . $requiredScope);
    }
}
if (!str_contains($apiDocs, '`status`: `published` only')) {
    bm_smoke_fail($failures, 'docs/API.md must say the stream:read scope reads published Stream posts only.');
}
foreach (['Idempotency-Key', 'idempotency_key', 'client_request_id', 'idempotency_key_conflict'] as $requiredIdempotencyText) {
    if (!str_contains($apiDocs, $requiredIdempotencyText) || !str_contains($remotePostingDocs, $requiredIdempotencyText)) {
        bm_smoke_fail($failures, 'Remote API idempotency documentation is missing required text: ' . $requiredIdempotencyText);
    }
}
foreach (['POST /api/v1/media', 'POST /api/v1/media/import', 'media_uploads', 'media_imports', 'media_import_url', 'embedded_media', 'source_url'] as $requiredMediaText) {
    if (!str_contains($apiDocs, $requiredMediaText)) {
        bm_smoke_fail($failures, 'Remote API media upload/import documentation is missing required text: ' . $requiredMediaText);
    }
}
if (!str_contains($remotePostingDocs, 'POST /api/v1/media') || !str_contains($remotePostingDocs, 'POST /api/v1/media/import') || !str_contains($remotePostingDocs, 'media:upload')) {
    bm_smoke_fail($failures, 'Remote Posting documentation does not cover media upload/import behavior.');
}
if (!is_file($root . '/scripts/api-database-smoke-test.php')) {
    bm_smoke_fail($failures, 'Optional Remote API database smoke test script is missing.');
} else {
    foreach (['disabled_api', 'missing_token', 'invalid_token', 'stream_read', 'draft_create', 'publish_scope', 'publish_confirmation', 'media_scope', 'idempotency_replay', 'idempotency_conflict'] as $requiredScenario) {
        if (!str_contains($apiDatabaseSmoke, "'" . $requiredScenario . "'")) {
            bm_smoke_fail($failures, 'Optional Remote API database smoke test is missing scenario: ' . $requiredScenario);
        }
    }
    if (!str_contains($apiDatabaseSmoke, 'BMS_DB_DANGER_RESET=1') || !str_contains($apiDatabaseSmoke, 'bms_api_ci_')) {
        bm_smoke_fail($failures, 'Optional Remote API database smoke test must require explicit DB reset permission and use a temporary API table prefix.');
    }
}

$cardTemplate = @file_get_contents($root . '/_bonumark_stream/app/views/default/templates/card.php') ?: '';
$homeComponentDir = $root . '/_bonumark_stream/app/views/default/components/home';
$homeComponentFiles = glob($homeComponentDir . '/*.php') ?: [];
sort($homeComponentFiles);
$homeComponentsSource = '';
foreach ($homeComponentFiles as $homeComponentFile) {
    $homeComponentsSource .= "\n" . (@file_get_contents($homeComponentFile) ?: '');
}
$siteHeaderComponentDir = $root . '/_bonumark_stream/app/views/default/components/site-header';
$siteHeaderComponentFiles = glob($siteHeaderComponentDir . '/*.php') ?: [];
sort($siteHeaderComponentFiles);
$siteHeaderComponentsSource = '';
foreach ($siteHeaderComponentFiles as $siteHeaderComponentFile) {
    $siteHeaderComponentsSource .= "
" . (@file_get_contents($siteHeaderComponentFile) ?: '');
}
$adminCss = @file_get_contents($root . '/assets/admin.css') ?: '';
$editorApp = @file_get_contents($root . '/_bonumark_stream/app/editor.php') ?: '';

$adminCssLineCount = substr_count($adminCss, "\n");
if ($adminCssLineCount >= 7258) {
    bm_smoke_fail($failures, 'Legacy Admin CSS consolidation pass 3 did not reduce assets/admin.css below its 7,258-line starting point.');
}

// Component coverage remains a source check; actual responsive layout is
// browser-verified without prescribing the retired two-column bottom sheet.

// Which capability the editor asks for before publishing can't be seen at
// runtime while the Admin role holds every capability, so it stays pinned.
if (!str_contains($editorApp, "\$canPublishThis = bms_current_user_can(\$isPageContent ? 'manage_pages' : 'publish_content')")) {
    bm_smoke_fail($failures, 'The editor must ask for manage_pages before publishing a Page and publish_content before publishing a Stream post.');
}

if (!is_file($root . '/scripts/admin-comments-helpers-test.php')) {
    bm_smoke_fail($failures, 'Comments helper test is missing.');
}
// Exact widths from the retired table toolbar are no longer contractual.
// Real form execution and responsive layout are covered by HTTP/browser tests.

if (count($siteHeaderComponentFiles) !== 4) {
    bm_smoke_fail($failures, 'Site Header foundation must contain exactly four core-owned component files.');
}
foreach (['bms_db(', 'bms_table(', 'bms_setting_or_config(', '$_POST', '$_GET', '$_FILES'] as $forbiddenSiteHeaderFetch) {
    if (str_contains($siteHeaderComponentsSource, $forbiddenSiteHeaderFetch)) {
        bm_smoke_fail($failures, 'Site Header components must render prepared data instead of reading application/request state: ' . $forbiddenSiteHeaderFetch);
    }
}
// api/v1/media/ is a real folder, so Apache's mod_dir would redirect
// /api/v1/media to /api/v1/media/ with a 301 before the route answers (#58).
$mediaFolderRules = @file_get_contents($root . '/api/v1/media/.htaccess') ?: '';
if (preg_match('/<IfModule mod_dir\.c>\s*DirectorySlash Off\s*<\/IfModule>/', $mediaFolderRules) !== 1
    || preg_match('/^\s*(?:RewriteEngine|RewriteRule|RewriteCond|RewriteOptions)\b/mi', $mediaFolderRules) === 1) {
    bm_smoke_fail($failures, 'api/v1/media/.htaccess must turn DirectorySlash off for that folder only, without rewrite directives that would replace the root routes.');
}

// Migrations: SQL migrations in migrations/, which the runner of every
// earlier version runs, and PHP steps in migrations/php/, which only this
// release's code runs (see bms_migration_files()). The ledger records both
// by name, so a name is used once. A step may share its migration's number;
// together the numbers run from 0001 without a gap.
$migrationDir = $root . '/_bonumark_stream/migrations';
$migrationNumbers = [];
$migrationNamesSeen = [];
foreach (['' => 'SQL migration', '/php' => 'PHP step'] as $folder => $kind) {
    $migrationFiles = glob($migrationDir . $folder . '/*.php') ?: [];
    sort($migrationFiles);
    foreach ($migrationFiles as $file) {
        $base = basename($file);
        if (!preg_match('/^(\d{4})_[a-z0-9_]+\.php$/', $base, $match)) {
            bm_smoke_fail($failures, $kind . ' filename is invalid: ' . $base);
            continue;
        }
        $migrationNumbers[(int)$match[1]] = true;
        if (isset($migrationNamesSeen[$base])) {
            bm_smoke_fail($failures, 'Migration name is used in both migrations/ and migrations/php/: ' . $base);
        }
        $migrationNamesSeen[$base] = true;

        $migration = require $file;
        if ($folder === '/php') {
            if (!$migration instanceof Closure) {
                bm_smoke_fail($failures, 'PHP step must return a closure: ' . $base);
            }
            continue;
        }
        if (!is_array($migration) || array_values($migration) !== $migration || $migration === []) {
            bm_smoke_fail($failures, 'SQL migration must return a numeric list: ' . $base);
            continue;
        }
        foreach ($migration as $statement) {
            if (!is_string($statement) || trim($statement) === '') {
                bm_smoke_fail($failures, 'SQL migration holds something other than an SQL statement, which the runners of earlier versions refuse; PHP work belongs in migrations/php/: ' . $base);
            }
        }
    }
}
ksort($migrationNumbers);
if (array_keys($migrationNumbers) !== range(1, max(1, count($migrationNumbers)))) {
    bm_smoke_fail($failures, 'Migration numbers must run from 0001 without a gap across migrations/ and migrations/php/: ' . implode(', ', array_keys($migrationNumbers)));
}

// PWA and mobile share-target checks.
$pwaRequiredFiles = [
    'manifest.php',
    'pwa-icon.php',
    'sw.js',
    'assets/pwa.js',
    'assets/icons/bonumark-icon-192.png',
    'assets/icons/bonumark-icon-512.png',
    '_bonumark_stream/app/pwa.php',
    'admin/share-target.php',
];
foreach ($pwaRequiredFiles as $relative) {
    if (!is_file($root . '/' . $relative)) {
        bm_smoke_fail($failures, 'PWA/share-target file is missing: ' . $relative);
    }
}

$manifestOutput = trim((string)shell_exec('cd ' . escapeshellarg($root) . ' && php manifest.php 2>/dev/null'));
$manifestData = $manifestOutput !== '' ? json_decode($manifestOutput, true) : null;
if (!is_array($manifestData)) {
    bm_smoke_fail($failures, 'PWA manifest did not produce valid JSON.');
} else {
    foreach (['name', 'short_name', 'description', 'start_url', 'display', 'theme_color', 'background_color', 'scope', 'icons'] as $field) {
        if (!array_key_exists($field, $manifestData)) {
            bm_smoke_fail($failures, 'PWA manifest missing required field: ' . $field);
        }
    }
    if (($manifestData['display'] ?? '') !== 'standalone') {
        bm_smoke_fail($failures, 'PWA manifest display mode must be standalone.');
    }
    if (empty($manifestData['icons']) || !is_array($manifestData['icons'])) {
        bm_smoke_fail($failures, 'PWA manifest icons must be present.');
    } else {
        $iconSources = array_column($manifestData['icons'], 'src');
        foreach ([192, 512] as $fallbackIconSize) {
            $fallbackIconPath = 'assets/icons/bonumark-icon-' . $fallbackIconSize . '.png';
            if (!in_array('/' . $fallbackIconPath . '?h=' . substr((string)hash_file('sha256', $root . '/' . $fallbackIconPath), 0, 16), $iconSources, true)) {
                bm_smoke_fail($failures, 'PWA manifest must use the bundled fallback icons, at addresses that carry a fingerprint of each file, when no Site Identity favicon is configured.');
            }
        }
    }
    $shareTarget = $manifestData['share_target'] ?? null;
    if (!is_array($shareTarget) || ($shareTarget['action'] ?? '') === '' || ($shareTarget['method'] ?? '') !== 'POST' || ($shareTarget['params']['text'] ?? '') !== 'text' || ($shareTarget['params']['url'] ?? '') !== 'url') {
        bm_smoke_fail($failures, 'PWA manifest share_target must use POST and support shared text and URLs.');
    }
}

$pwaIconOutput = (string)shell_exec('cd ' . escapeshellarg($root) . ' && php pwa-icon.php 2>/dev/null');
if (!str_starts_with($pwaIconOutput, "\x89PNG\r\n\x1a\n")) {
    bm_smoke_fail($failures, 'PWA icon endpoint must return a PNG fallback when no Site Identity favicon is configured.');
}

// Remember-me app login checks.
$adminFiles = glob($root . '/admin/*.php') ?: [];
foreach ($adminFiles as $adminFile) {
    $adminSource = (string)file_get_contents($adminFile);
    if (preg_match('/bms_flash\([^\n;]*\$e->getMessage\(/', $adminSource) === 1) {
        bm_smoke_fail($failures, 'Admin UI must not flash raw exception details: ' . basename($adminFile));
    }
}

$databaseSmokeSource = @file_get_contents($root . '/scripts/database-smoke-test.php') ?: '';
$databaseSmokeFixturePath = $root . '/scripts/fixtures/v0.4.x-initial-schema.php';
if (!is_file($databaseSmokeFixturePath)) {
    bm_smoke_fail($failures, 'Historical v0.4.x database smoke fixture is missing.');
} else {
    $databaseSmokeFixtureSource = (string)file_get_contents($databaseSmokeFixturePath);
    $databaseSmokeFixtureGitSha = sha1('blob ' . strlen($databaseSmokeFixtureSource) . "\0" . $databaseSmokeFixtureSource);
    if ($databaseSmokeFixtureGitSha !== '3e7e70385dcaa2fb621809430e1e660bdce9459b') {
        bm_smoke_fail($failures, 'Historical v0.4.x database smoke fixture no longer matches the verified public baseline.');
    }
}
if (!str_contains($databaseSmokeSource, 'bms_install_schema($pdo, $freshPrefix)')
    || !str_contains($databaseSmokeSource, "/scripts/fixtures/v0.4.x-initial-schema.php")
    || !str_contains($databaseSmokeSource, 'Supported-upgrade schema smoke test passed')) {
    bm_smoke_fail($failures, 'Database smoke test must verify fresh-install and historical supported-upgrade paths separately.');
}
foreach (['SHOW COLUMNS FROM `{$prefix}posts` LIKE :column_name', 'SHOW INDEX FROM `{$prefix}posts` WHERE Key_name = :index_name', 'SHOW TABLES LIKE :table_name'] as $unsupportedShowStatement) {
    if (str_contains($databaseSmokeSource, $unsupportedShowStatement)) {
        bm_smoke_fail($failures, 'Database smoke test contains a MariaDB-incompatible parameterized SHOW statement: ' . $unsupportedShowStatement);
    }
}
$themeInstaller = @file_get_contents($root . '/_bonumark_stream/app/theme-installer.php') ?: '';
if (substr_count($themeInstaller, 'bms_read_theme_manifest_file((string)$candidate[\'manifest\'])') !== 1) {
    bm_smoke_fail($failures, 'Theme installer must read a candidate manifest once.');
}

$activityPubDelivery = @file_get_contents($root . '/_bonumark_stream/app/activitypub-delivery.php') ?: '';
$activityPubDeliveryMigration = @file_get_contents($root . '/_bonumark_stream/migrations/0022_activitypub_publication_delivery.php') ?: '';
$activityPubPermalinkMigration = @file_get_contents($root . '/_bonumark_stream/migrations/0023_activitypub_permalink_aliases.php') ?: '';
$activityPubGenerationMigration = @file_get_contents($root . '/_bonumark_stream/migrations/0024_activitypub_publication_generations.php') ?: '';
$publicRoutesSource = @file_get_contents($root . '/_bonumark_stream/app/routes.php') ?: '';
if (!str_contains($activityPubDelivery, "delivery_type = 'publication'")
    || !str_contains($activityPubDelivery, 'event_id IS NOT NULL')
    || !str_contains($activityPubDelivery, 'bms_activitypub_queue_publication_fanout')
    || !str_contains($activityPubDeliveryMigration, 'transition_fingerprint')
    || !str_contains($activityPubPermalinkMigration, 'activitypub_permalink_aliases')
    || !str_contains($activityPubGenerationMigration, 'post_generation')
    || !str_contains($activityPubDelivery, 'bms_activitypub_highest_publication_generation')
    || !str_contains($activityPubDelivery, 'function bms_activitypub_permalink_alias_target')
    || !str_contains($publicRoutesSource, 'bms_activitypub_permalink_alias_target')) {
    $failures[] = 'Stage 4 durable publication activity and delivery isolation are incomplete.';
}
$activityPubRoutes = @file_get_contents($root . '/_bonumark_stream/app/activitypub-routes.php') ?: '';
$activityPubSecurity = @file_get_contents($root . '/_bonumark_stream/app/activitypub-security.php') ?: '';
$activityPubInbox = @file_get_contents($root . '/_bonumark_stream/app/activitypub-inbox.php') ?: '';
// Federation requests through the shared outbound-request.php (Work 64B).
$outboundRequestSource = @file_get_contents($root . '/_bonumark_stream/app/outbound-request.php') ?: '';
if (str_contains($activityPubRoutes, 'curl_')
    || str_contains($activityPubSecurity, 'curl_init')
    || !str_contains($activityPubSecurity, "require_once __DIR__ . '/outbound-request.php';")
    || !str_contains($outboundRequestSource, 'CURLOPT_CONNECT_TO => $connectTo')
    || !str_contains($outboundRequestSource, "CURLOPT_PROXY => ''")
    || !str_contains($outboundRequestSource, 'CURLOPT_FOLLOWLOCATION => false')
    || !str_contains($activityPubSecurity, 'function bms_activitypub_prepare_rfc9421_http_signature')
    || !str_contains($activityPubSecurity, "'format' => 'rfc9421'")
    || !str_contains($activityPubInbox, "bms_activitypub_run_deliveries('follower_response'")
    || !str_contains($activityPubInbox, "\$delivery['event_id'] !== null")
    || !str_contains($activityPubDelivery, "d.event_id IS \" . (\$type === 'publication' ? 'NOT NULL' : 'NULL')")) {
    bm_smoke_fail($failures, 'The Stage 3 inbox and response-delivery security boundary is incomplete.');
}

$manifestPath = $root . '/_bonumark_stream/RELEASE-MANIFEST.json';
$manifest = is_file($manifestPath) ? json_decode((string)file_get_contents($manifestPath), true) : null;
if ($checkReleaseManifest && (!is_array($manifest) || !isset($manifest['files']) || !is_array($manifest['files']))) {
    bm_smoke_fail($failures, 'Release manifest is missing or invalid.');
} elseif ($checkReleaseManifest) {
    if (($manifest['name'] ?? '') !== 'bonumark-stream') {
        bm_smoke_fail($failures, 'Release manifest package name is invalid.');
    }
    if (($manifest['version'] ?? '') !== $rootVersion) {
        bm_smoke_fail($failures, 'Release manifest version does not match VERSION.');
    }
    if (trim((string)($manifest['generated_at'] ?? '')) === '') {
        bm_smoke_fail($failures, 'Release manifest generated_at is missing.');
    }
    $manifestFiles = [];
    foreach ($manifest['files'] as $entry) {
        $relative = str_replace('\\', '/', (string)($entry['path'] ?? ''));
        $hash = strtolower((string)($entry['sha256'] ?? ''));
        if ($relative === ''
            || $relative === '_bonumark_stream/RELEASE-MANIFEST.json'
            || str_starts_with($relative, '/')
            || preg_match('#(^|/)\.\.(/|$)#', $relative) === 1
            || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
            bm_smoke_fail($failures, 'Release manifest contains an invalid entry.');
            continue;
        }
        if (isset($manifestFiles[$relative])) {
            bm_smoke_fail($failures, 'Release manifest contains a duplicate path: ' . $relative);
            continue;
        }
        if (bm_smoke_is_repository_only($relative)) {
            // Release ZIPs leave these out, so listing one would make every
            // upgrade refuse the package for a missing file.
            bm_smoke_fail($failures, 'Release manifest lists a repository-only path that release packages exclude: ' . $relative);
            continue;
        }
        $path = $root . '/' . $relative;
        if (!is_file($path)) {
            bm_smoke_fail($failures, 'Release manifest references a missing file: ' . $relative);
            continue;
        }
        if (!hash_equals($hash, hash_file('sha256', $path))) {
            bm_smoke_fail($failures, 'Release manifest hash mismatch: ' . $relative);
        }
        $manifestFiles[$relative] = true;
    }

    foreach (bm_smoke_files($root, !$checkReleaseManifest) as $path) {
        $relative = bm_smoke_relative($root, $path);
        if ($relative === '_bonumark_stream/RELEASE-MANIFEST.json' || bm_smoke_is_repository_only($relative)) {
            continue;
        }
        if (!isset($manifestFiles[$relative])) {
            bm_smoke_fail($failures, 'Package file is not listed in release manifest: ' . $relative);
        }
    }
}

$linkPreviewSource = @file_get_contents($root . '/_bonumark_stream/app/link-preview.php') ?: '';

require_once $root . '/_bonumark_stream/app/link-preview.php';
$linkPreviewFixtureHtml = '<html><head>'
    . '<title>Remote Article | Remote Site</title>'
    . '<meta property="og:title" content="Remote Article | Wrong Local Name">'
    . '<meta property="og:site_name" content="Remote Site">'
    . '<meta name="description" content="Remote description">'
    . '</head><body></body></html>';
$linkPreviewFixture = bms_link_preview_from_html('https://remote.example/article', $linkPreviewFixtureHtml);
if (($linkPreviewFixture['title'] ?? '') !== 'Remote Article | Remote Site') {
    bm_smoke_fail($failures, 'Link preview must prefer the remote HTML document title over conflicting social metadata.');
}
if (($linkPreviewFixture['site_name'] ?? '') !== 'Remote Site') {
    bm_smoke_fail($failures, 'Link preview must preserve the remote site-name metadata separately from the title.');
}

$linkPreviewContaminated = bms_link_preview_sanitize_payload([
    'url' => 'https://remote.example/article',
    'title' => 'Remote Article | Remote Site | Bonumark Stream',
    'description' => 'Remote description',
    'image' => '',
    'site_name' => 'Remote Site',
]);
if (($linkPreviewContaminated['title'] ?? '') !== 'Remote Article | Remote Site') {
    bm_smoke_fail($failures, 'External link preview titles must remove a trailing local Bonumark site-name contamination.');
}

$linkPreviewLegitimateLocalName = bms_link_preview_sanitize_payload([
    'url' => 'https://bonumark.example/article',
    'title' => 'Remote Article | Bonumark Stream',
    'description' => '',
    'image' => '',
    'site_name' => 'Bonumark Stream',
]);
if (($linkPreviewLegitimateLocalName['title'] ?? '') !== 'Remote Article | Bonumark Stream') {
    bm_smoke_fail($failures, 'A remote site legitimately using the same site name must not have its title altered.');
}

$linkPreviewEndpointSource = @file_get_contents($root . '/admin/link-preview.php') ?: '';
$quickPostSource = @file_get_contents($root . '/admin/quick-post.php') ?: '';
$toolsSource = @file_get_contents($root . '/admin/tools.php') ?: '';
if (is_file($root . '/admin/link-preview-pipeline.php')) {
    bm_smoke_fail($failures, 'Temporary link-preview pipeline diagnostic must not ship after the cleanup pass.');
}
if (str_contains($linkPreviewSource, 'bms_link_preview_pipeline_trace_')
    || str_contains($linkPreviewSource, 'bms_link_preview_raw_metadata_from_html')
    || str_contains($linkPreviewEndpointSource, 'bms_link_preview_pipeline_last_fetch')
    || str_contains($quickPostSource, 'bms_link_preview_pipeline_last_submit')
    || str_contains($toolsSource, 'link-preview-pipeline.php')) {
    bm_smoke_fail($failures, 'Temporary link-preview pipeline trace instrumentation remains in a production path.');
}

if (is_file($root . '/admin/runtime-cache.php')) {
    bm_smoke_fail($failures, 'Manual PHP Runtime Cache admin diagnostic must not ship after the v0.5.104 cleanup pass.');
}
if (str_contains($toolsSource, 'runtime-cache.php')
    || str_contains($linkPreviewSource, 'bms_link_preview_runtime_revision')) {
    bm_smoke_fail($failures, 'Manual PHP runtime diagnostic hooks were reintroduced.');
}

$fragmentTitle = 'Builder Receipt: Reworking Bonumark Stream | Jim Lunsford';
$fragmentSeoData = bms_public_seo_view_data('link-preview', [
    'title' => $fragmentTitle,
    'site_name' => 'Bonumark Stream',
]);
if (($fragmentSeoData['title'] ?? '') !== $fragmentTitle) {
    bm_smoke_fail($failures, 'Fragment-template SEO processing must not rewrite a link-preview title.');
}
if (array_key_exists('seo_document_title', $fragmentSeoData)) {
    bm_smoke_fail($failures, 'Fragment-template SEO processing must not inject document SEO fields.');
}

$cardFragmentData = bms_public_seo_view_data('card', [
    'title' => 'Remote card title',
    'site_name' => 'Bonumark Stream',
]);
if (($cardFragmentData['title'] ?? '') !== 'Remote card title') {
    bm_smoke_fail($failures, 'Fragment-template SEO processing must not rewrite card domain data.');
}

$documentSeoData = bms_public_seo_view_data('page', [
    'title' => 'Documentation',
    'site_name' => 'Bonumark Stream',
]);
if (!isset($documentSeoData['seo_document_title']) || trim((string)$documentSeoData['seo_document_title']) === '') {
    bm_smoke_fail($failures, 'Document templates must continue receiving document SEO data.');
}
// Only the full-page public templates get document SEO; every fragment's
// data, which can hold its own title, passes through unchanged.
foreach (['layout', 'home', 'archive', 'single', 'page', 'profile', 'account', 'search'] as $documentTemplate) {
    $documentTemplateData = bms_public_seo_view_data($documentTemplate, ['title' => 'Documentation', 'site_name' => 'Bonumark Stream']);
    if (trim((string)($documentTemplateData['seo_document_title'] ?? '')) === '') {
        bm_smoke_fail($failures, 'A full-page public template must receive document SEO data: ' . $documentTemplate);
    }
}
foreach (['link-preview', 'card', 'media', 'location', 'composer', 'comments', 'pagination', 'empty', 'header', 'footer'] as $fragmentTemplate) {
    $fragmentTemplateData = ['title' => 'Remote card title | Remote Site', 'site_name' => 'Bonumark Stream'];
    if (bms_public_seo_view_data($fragmentTemplate, $fragmentTemplateData) !== $fragmentTemplateData) {
        bm_smoke_fail($failures, 'Document SEO processing must leave the data of a fragment template unchanged: ' . $fragmentTemplate);
    }
}

$themeLayoutsPath = $root . '/_bonumark_stream/app/theme-layouts.php';
if (!is_file($themeLayoutsPath)) {
    bm_smoke_fail($failures, 'Declarative layout foundation file is missing.');
} else {
    require_once $themeLayoutsPath;

    $legacyThemeProbe = [
        'name' => 'Legacy Probe',
        'slug' => 'legacy-probe',
        'version' => '1.0.0',
    ];
    if (bms_theme_layout_manifest_errors($legacyThemeProbe) !== []) {
        bm_smoke_fail($failures, 'Legacy CSS-only themes must not require declarative layout fields.');
    }

    $layoutThemeProbe = [
        'name' => 'Layout Probe',
        'slug' => 'layout-probe',
        'version' => '1.0.0',
        'layout_schema' => 1,
        'layouts' => ['profile' => 'layouts/profile.json'],
    ];
    if (bms_theme_layout_manifest_errors($layoutThemeProbe) !== []) {
        bm_smoke_fail($failures, 'Valid declarative Profile manifest contract was rejected.');
    }

    $normalizedLayoutTheme = bms_normalize_theme_layout_manifest($layoutThemeProbe);
    if (empty($normalizedLayoutTheme['layout_aware'])
        || ($normalizedLayoutTheme['layout_schema'] ?? null) !== 1
        || (($normalizedLayoutTheme['layouts']['profile'] ?? '') !== 'layouts/profile.json')) {
        bm_smoke_fail($failures, 'Declarative layout manifest normalization is incorrect.');
    }

    $validProfileLayout = [
        'surface' => 'profile',
        'root' => [
            'type' => 'group',
            'name' => 'profile-root',
            'children' => [
                ['type' => 'component', 'name' => 'profile.cover'],
                [
                    'type' => 'group',
                    'name' => 'identity-row',
                    'children' => [
                        ['type' => 'component', 'name' => 'profile.avatar'],
                        ['type' => 'component', 'name' => 'profile.identity'],
                    ],
                ],
                ['type' => 'component', 'name' => 'profile.about'],
                ['type' => 'component', 'name' => 'profile.featured'],
                ['type' => 'component', 'name' => 'profile.photos'],
                ['type' => 'component', 'name' => 'profile.now'],
                ['type' => 'component', 'name' => 'profile.interests'],
                ['type' => 'component', 'name' => 'profile.links'],
                ['type' => 'component', 'name' => 'profile.details'],
            ],
        ],
    ];
    if (bms_theme_layout_document_errors($validProfileLayout, 'profile', 1) !== []) {
        bm_smoke_fail($failures, 'Valid declarative Profile layout was rejected.');
    }

    $streamLayoutThemeProbe = [
        'name' => 'Stream Layout Probe',
        'slug' => 'stream-layout-probe',
        'version' => '1.0.0',
        'layout_schema' => 1,
        'layouts' => ['stream-card' => 'layouts/stream-card.json'],
    ];
    if (bms_theme_layout_manifest_errors($streamLayoutThemeProbe) !== []) {
        bm_smoke_fail($failures, 'Valid declarative Stream Card manifest contract was rejected.');
    }
    $normalizedStreamLayoutTheme = bms_normalize_theme_layout_manifest($streamLayoutThemeProbe);
    if (empty($normalizedStreamLayoutTheme['layout_aware'])
        || ($normalizedStreamLayoutTheme['layout_schema'] ?? null) !== 1
        || (($normalizedStreamLayoutTheme['layouts']['stream-card'] ?? '') !== 'layouts/stream-card.json')) {
        bm_smoke_fail($failures, 'Declarative Stream Card manifest normalization is incorrect.');
    }

    $validStreamCardLayout = [
        'surface' => 'stream-card',
        'root' => [
            'type' => 'group',
            'name' => 'stream-card-root',
            'children' => [
                [
                    'type' => 'group',
                    'name' => 'stream-card-identity',
                    'children' => [
                        ['type' => 'component', 'name' => 'stream-card.avatar'],
                        ['type' => 'component', 'name' => 'stream-card.header'],
                    ],
                ],
                ['type' => 'component', 'name' => 'stream-card.body'],
                ['type' => 'component', 'name' => 'stream-card.location'],
                ['type' => 'component', 'name' => 'stream-card.link-preview'],
                ['type' => 'component', 'name' => 'stream-card.media'],
                ['type' => 'component', 'name' => 'stream-card.actions'],
            ],
        ],
    ];
    if (bms_theme_layout_document_errors($validStreamCardLayout, 'stream-card', 1) !== []) {
        bm_smoke_fail($failures, 'Valid declarative Stream Card layout was rejected.');
    }

    if (!in_array('site-header', bms_theme_layout_supported_surfaces(), true)
        || bms_theme_layout_surface_label('site-header') !== 'Site Header') {
        bm_smoke_fail($failures, 'Site Header must remain a supported Schema 1 declarative surface.');
    }

    $siteHeaderLayoutThemeProbe = [
        'name' => 'Site Header Composition Probe',
        'slug' => 'site-header-composition-probe',
        'version' => '1.0.0',
        'layout_schema' => 1,
        'layouts' => ['site-header' => 'layouts/site-header.json'],
    ];
    if (bms_theme_layout_manifest_errors($siteHeaderLayoutThemeProbe) !== []) {
        bm_smoke_fail($failures, 'Valid Site Header declarative manifest contract was rejected.');
    }

    $validSiteHeaderLayout = [
        'surface' => 'site-header',
        'root' => [
            'type' => 'group',
            'name' => 'site-header-root',
            'children' => [
                ['type' => 'component', 'name' => 'site-header.site-identity'],
                ['type' => 'component', 'name' => 'site-header.primary-navigation'],
                ['type' => 'component', 'name' => 'site-header.stream-count'],
            ],
        ],
    ];
    if (bms_theme_layout_document_errors($validSiteHeaderLayout, 'site-header', 1) !== []) {
        bm_smoke_fail($failures, 'Valid declarative Site Header layout was rejected.');
    }

    $invalidSiteHeaderLayout = $validSiteHeaderLayout;
    $invalidSiteHeaderLayout['root']['children'][] = ['type' => 'component', 'name' => 'site-header.search'];
    if (bms_theme_layout_document_errors($invalidSiteHeaderLayout, 'site-header', 1) === []) {
        bm_smoke_fail($failures, 'Site Header validation must reject unsupported or invented application components.');
    }

    $siteHeaderExpectedComponents = [
        'site-header.site-identity' => ['required' => true, 'template' => 'site-header/site-identity.php'],
        'site-header.primary-navigation' => ['required' => true, 'template' => 'site-header/primary-navigation.php'],
        'site-header.menu-toggle' => ['required' => false, 'template' => 'site-header/menu-toggle.php'],
        'site-header.stream-count' => ['required' => false, 'template' => 'site-header/stream-count.php'],
    ];
    foreach ($siteHeaderExpectedComponents as $componentName => $expectation) {
        $definition = bms_theme_layout_component_definition($componentName);
        if (!is_array($definition)
            || ($definition['surface'] ?? '') !== 'site-header'
            || ($definition['required'] ?? null) !== $expectation['required']
            || ($definition['max'] ?? null) !== 1
            || ($definition['template'] ?? '') !== $expectation['template']) {
            bm_smoke_fail($failures, 'Site Header component registry definition is incorrect: ' . $componentName);
        }
    }

    $siteHeaderComponentData = [
        'site_name' => 'Foundation Site',
        'tagline' => 'Core-owned identity',
        'tagline_html' => 'Core-owned identity',
        'home_url' => '/home/',
        'title_tag' => 'h1',
        'preview_mode' => false,
        'show_public_menu' => true,
        'navigation_html' => '<nav id="site-primary-nav" aria-label="Primary menu"><a href="/">Home</a></nav>',
        'menu_label' => 'Menu',
        'show_count_chip' => true,
        'count_label' => '12 posts',
    ];
    $siteIdentityProbe = bms_render_core_public_component('site-header.site-identity', $siteHeaderComponentData);
    $siteNavigationProbe = bms_render_core_public_component('site-header.primary-navigation', $siteHeaderComponentData);
    $siteMenuProbe = bms_render_core_public_component('site-header.menu-toggle', $siteHeaderComponentData);
    $siteCountProbe = bms_render_core_public_component('site-header.stream-count', $siteHeaderComponentData);
    if (!str_contains($siteIdentityProbe, '<h1 class="site-title">')
        || !str_contains($siteIdentityProbe, 'Foundation Site')
        || !str_contains($siteIdentityProbe, 'Core-owned identity')) {
        bm_smoke_fail($failures, 'Site Header identity component does not render prepared identity data.');
    }
    if ($siteNavigationProbe !== $siteHeaderComponentData['navigation_html']) {
        bm_smoke_fail($failures, 'Site Header primary-navigation component must render core-prepared navigation unchanged.');
    }
    if (!str_contains($siteMenuProbe, 'data-stream-menu-toggle')
        || !str_contains($siteMenuProbe, 'aria-controls="site-primary-nav"')) {
        bm_smoke_fail($failures, 'Site Header menu-toggle component does not preserve core navigation behavior hooks.');
    }
    if (!str_contains($siteCountProbe, '12 posts')) {
        bm_smoke_fail($failures, 'Site Header stream-count component does not render the prepared count label.');
    }

    $alternateStreamCardLayout = $validStreamCardLayout;
    $alternateStreamCardLayout['root']['name'] = 'stream-card-body-first';
    $alternateStreamCardLayout['root']['children'] = [
        ['type' => 'component', 'name' => 'stream-card.body'],
        ['type' => 'component', 'name' => 'stream-card.media'],
        [
            'type' => 'group',
            'name' => 'stream-card-identity',
            'children' => [
                ['type' => 'component', 'name' => 'stream-card.avatar'],
                ['type' => 'component', 'name' => 'stream-card.header'],
            ],
        ],
        ['type' => 'component', 'name' => 'stream-card.location'],
        ['type' => 'component', 'name' => 'stream-card.link-preview'],
        ['type' => 'component', 'name' => 'stream-card.actions'],
    ];
    if (bms_theme_layout_document_errors($alternateStreamCardLayout, 'stream-card', 1) !== []) {
        bm_smoke_fail($failures, 'Alternate declarative Stream Card layout was rejected.');
    }

    require_once $root . '/_bonumark_stream/app/themes.php';

    $layoutRenderData = [
        'cover_markup' => '<img src="cover.jpg" alt="">',
        'avatar_markup' => '<img src="avatar.jpg" alt="">',
        'display_name' => 'Layout Probe',
        'username' => 'layout-probe',
        'headline' => 'Declarative profile proof',
        'location' => 'Indiana',
        'bio' => 'Prepared profile data.',
        'about_html' => '<p>About component</p>',
        'featured_items' => [['type' => 'external', 'url' => 'https://example.com/work', 'title' => 'Work', 'description' => 'Featured', 'external' => true]],
        'profile_photos' => [['url' => '/photo.jpg', 'image_attributes' => 'src="/photo.jpg" alt="Photo"', 'caption' => 'Photo caption']],
        'now_text' => 'Building Theme Architecture 2.0',
        'interests' => ['Publishing'],
        'website' => 'https://example.com',
        'profile_links' => [['url' => 'https://example.org', 'label' => 'Example']],
        'show_post_count' => true,
        'post_count' => 3,
        'show_comment_count' => true,
        'comment_count' => 2,
        'show_member_since' => true,
        'member_since' => '2026',
        'is_profile_owner' => false,
    ];
    $layoutRenderTheme = array_merge($layoutThemeProbe, $normalizedLayoutTheme);
    $layoutThemePath = $root . '/_bonumark_stream/themes/layout-probe';
    @mkdir($layoutThemePath . '/layouts', 0755, true);
    file_put_contents($layoutThemePath . '/layouts/profile.json', json_encode($validProfileLayout, JSON_UNESCAPED_SLASHES));
    $renderedProfileLayout = bms_render_public_theme_layout_surface('profile', $layoutRenderData, $layoutRenderTheme);
    if (!is_string($renderedProfileLayout)
        || !str_contains($renderedProfileLayout, 'data-bms-layout="profile"')
        || !str_contains($renderedProfileLayout, 'data-bms-layout-schema="1"')
        || !str_contains($renderedProfileLayout, 'data-bms-layout-group="identity-row"')
        || substr_count($renderedProfileLayout, 'data-bms-component=') !== 10
        || !str_contains($renderedProfileLayout, 'data-bms-component="profile.identity"')) {
        bm_smoke_fail($failures, 'Declarative Profile renderer did not produce the validated root/group/component hook contract.');
    }
    $legacyLayoutResult = bms_render_public_theme_layout_surface('profile', $layoutRenderData, $legacyThemeProbe);
    if ($legacyLayoutResult !== null) {
        bm_smoke_fail($failures, 'Legacy CSS-only themes must remain on the fixed Profile composition path.');
    }
    @unlink($layoutThemePath . '/layouts/profile.json');
    @rmdir($layoutThemePath . '/layouts');
    @rmdir($layoutThemePath);

    $streamLayoutRenderData = [
        'single' => false,
        'page_url' => '/post/layout-probe',
        'preview_mode' => false,
        'avatar_html' => '<img src="avatar.jpg" alt="Layout Probe">',
        'author_profile_url' => '/profile/layout-probe',
        'author_name' => 'Layout Probe',
        'show_dates' => true,
        'date_label' => 'Aug 10, 2026 10:00 PM',
        'date_iso' => '2026-08-10T22:00:00-04:00',
        'body_html' => '<p>Prepared Stream Card body.</p>',
        'location_html' => '<div class="stream-card-location">Indiana</div>',
        'link_preview_html' => '<a class="stream-link-preview" href="https://example.com">Preview</a>',
        'media_html' => '<div class="stream-card-media"><img src="photo.jpg" alt="Photo"></div>',
        'like' => [
            'enabled' => true,
            'slug' => 'layout-probe',
            'count' => 1,
            'label' => '1 like',
            'liked' => false,
            'endpoint' => '/stream-like.php',
            'endpoint_alt' => '/admin/stream-like.php',
            'action_label' => 'Like this post.',
        ],
        'comments' => [
            'enabled' => true,
            'count' => 2,
            'label' => '2 Comments',
            'url' => '/post/layout-probe#comments',
        ],
        'quick_edit' => [
            'enabled' => true,
            'endpoint' => '/admin/stream-quick-edit.php',
            'csrf_token' => 'probe-token',
            'post_id' => 7,
            'body' => 'Prepared Stream Card body.',
            'content_hash' => 'probe-hash',
        ],
        'edit_url' => '/admin/edit.php?id=7',
        'trash_action' => [
            'enabled' => true,
            'endpoint' => '/admin/stream-trash.php',
            'csrf_token' => 'probe-token',
            'post_id' => 7,
            'content_hash' => 'probe-hash',
            'return_to' => '/',
            'single' => false,
        ],
        'pin_action' => 'pin',
        'pin_action_url' => '/admin/pin.php',
        'pin_csrf' => 'probe-token',
        'pin_return_to' => '/',
        'pin_post_id' => 7,
    ];
    $streamLayoutRenderTheme = array_merge($streamLayoutThemeProbe, $normalizedStreamLayoutTheme);
    $streamLayoutThemePath = $root . '/_bonumark_stream/themes/stream-layout-probe';
    @mkdir($streamLayoutThemePath . '/layouts', 0755, true);
    file_put_contents($streamLayoutThemePath . '/layouts/stream-card.json', json_encode($validStreamCardLayout, JSON_UNESCAPED_SLASHES));
    $renderedStreamLayout = bms_render_public_theme_layout_surface('stream-card', $streamLayoutRenderData, $streamLayoutRenderTheme);
    if (!is_string($renderedStreamLayout)
        || !str_contains($renderedStreamLayout, 'data-bms-layout="stream-card"')
        || !str_contains($renderedStreamLayout, 'data-bms-layout-schema="1"')
        || !str_contains($renderedStreamLayout, 'data-bms-layout-group="stream-card-identity"')
        || substr_count($renderedStreamLayout, 'data-bms-component=') !== 7
        || !str_contains($renderedStreamLayout, 'data-bms-component="stream-card.body"')
        || !str_contains($renderedStreamLayout, 'data-stream-quick-edit-form')
        || !str_contains($renderedStreamLayout, 'data-stream-like')
        || !str_contains($renderedStreamLayout, 'data-stream-actions-menu')) {
        bm_smoke_fail($failures, 'Declarative Stream Card renderer did not preserve the validated component and core behavior-hook contract.');
    }
    foreach (array_keys(bms_theme_layout_component_registry()['stream-card'] ?? []) as $streamComponentName) {
        $componentHtml = bms_render_core_public_component($streamComponentName, $streamLayoutRenderData);
        if (trim($componentHtml) !== '' && !str_contains((string)$renderedStreamLayout, $componentHtml)) {
            bm_smoke_fail($failures, 'Declarative Stream Card composition changed core component output: ' . $streamComponentName);
        }
    }
    $renderCoreTemplate = static function (string $templatePath, array $viewData): string {
        $bms_theme_data = $viewData;
        ob_start();
        include $templatePath;
        return (string)ob_get_clean();
    };
    $streamCardTemplateData = $streamLayoutRenderData;
    $streamCardTemplateData['theme'] = $streamLayoutRenderTheme;
    $streamCardTemplateData['classes'] = 'stream-card stream-card-clickable';
    $renderedDeclarativeCardTemplate = $renderCoreTemplate($root . '/_bonumark_stream/app/views/default/templates/card.php', $streamCardTemplateData);
    if (!str_contains($renderedDeclarativeCardTemplate, '<article class="stream-card stream-card-clickable ledger-stream-card" data-stream-card')
        || !str_contains($renderedDeclarativeCardTemplate, 'data-bms-layout="stream-card"')
        || str_contains($renderedDeclarativeCardTemplate, '<div class="stream-card-inner">')
        || str_contains($renderedDeclarativeCardTemplate, '<div class="stream-card-main">')) {
        bm_smoke_fail($failures, 'Declarative Stream Card template must keep the core article shell while replacing only the legacy inner/main composition.');
    }
    $legacyStreamLayoutResult = bms_render_public_theme_layout_surface('stream-card', $streamLayoutRenderData, $legacyThemeProbe);
    if ($legacyStreamLayoutResult !== null) {
        bm_smoke_fail($failures, 'Legacy CSS-only themes must remain on the fixed Stream Card composition path.');
    }

    file_put_contents($streamLayoutThemePath . '/layouts/stream-card.json', json_encode($alternateStreamCardLayout, JSON_UNESCAPED_SLASHES));
    $renderedAlternateStreamLayout = bms_render_public_theme_layout_surface('stream-card', $streamLayoutRenderData, $streamLayoutRenderTheme);
    $standardHeaderPos = strpos((string)$renderedStreamLayout, 'data-bms-component="stream-card.header"');
    $standardBodyPos = strpos((string)$renderedStreamLayout, 'data-bms-component="stream-card.body"');
    $alternateHeaderPos = strpos((string)$renderedAlternateStreamLayout, 'data-bms-component="stream-card.header"');
    $alternateBodyPos = strpos((string)$renderedAlternateStreamLayout, 'data-bms-component="stream-card.body"');
    if (!is_string($renderedAlternateStreamLayout)
        || $renderedAlternateStreamLayout === $renderedStreamLayout
        || $standardHeaderPos === false || $standardBodyPos === false || $standardHeaderPos > $standardBodyPos
        || $alternateHeaderPos === false || $alternateBodyPos === false || $alternateBodyPos > $alternateHeaderPos) {
        bm_smoke_fail($failures, 'Declarative Stream Card layouts must be able to produce materially different component composition from identical prepared data.');
    }
    @unlink($streamLayoutThemePath . '/layouts/stream-card.json');
    @rmdir($streamLayoutThemePath . '/layouts');
    @rmdir($streamLayoutThemePath);

    $unsafeProfileLayout = $validProfileLayout;
    $unsafeProfileLayout['root']['children'][0]['when'] = 'profile.has_cover';
    $unsafeErrors = bms_theme_layout_document_errors($unsafeProfileLayout, 'profile', 1);
    if (!$unsafeErrors || !str_contains(implode(' ', $unsafeErrors), 'unsupported property')) {
        bm_smoke_fail($failures, 'Declarative layout validation must reject expression-like or unknown node properties.');
    }

    $unknownComponentLayout = $validProfileLayout;
    $unknownComponentLayout['root']['children'][0]['name'] = 'profile.unknown';
    $unknownComponentErrors = bms_theme_layout_document_errors($unknownComponentLayout, 'profile', 1);
    if (!$unknownComponentErrors || !str_contains(implode(' ', $unknownComponentErrors), 'unknown component')) {
        bm_smoke_fail($failures, 'Declarative layout validation must reject unregistered components.');
    }

    if (bms_theme_layout_reference('../profile.json') !== ''
        || bms_theme_layout_reference('profile.json') !== ''
        || bms_theme_layout_reference('layouts/profile.php') !== ''
        || bms_theme_layout_reference('layouts/profile.json') !== 'layouts/profile.json') {
        bm_smoke_fail($failures, 'Declarative layout path validation does not enforce private layouts/*.json references.');
    }

    $layoutPrivateProbe = sys_get_temp_dir() . '/bms-layout-private-' . bin2hex(random_bytes(4));
    $layoutPublicProbe = sys_get_temp_dir() . '/bms-layout-public-' . bin2hex(random_bytes(4));
    @mkdir($layoutPrivateProbe . '/layouts', 0755, true);
    @mkdir($layoutPublicProbe, 0755, true);
    file_put_contents($layoutPrivateProbe . '/layouts/profile.json', json_encode($validProfileLayout, JSON_UNESCAPED_SLASHES));
    $layoutHealthTheme = array_merge($layoutThemeProbe, $normalizedLayoutTheme, [
        'author' => 'Bonumark',
        'description' => 'Declarative layout health probe.',
        'manifest_errors' => [],
        'assets' => ['css' => [], 'images' => [], 'fonts' => []],
        'screenshot' => '',
        'settings' => [],
    ]);

    require_once $root . '/_bonumark_stream/app/themes.php';
    $validLayoutHealth = bms_public_theme_package_health_at_paths($layoutHealthTheme, $layoutPrivateProbe, $layoutPublicProbe);
    if (empty($validLayoutHealth['valid'])
        || ($validLayoutHealth['renderer'] ?? '') !== 'Declarative Layouts'
        || (($validLayoutHealth['layout_schema'] ?? null) !== 1)
        || (($validLayoutHealth['layout_surfaces'] ?? []) !== ['profile'])) {
        bm_smoke_fail($failures, 'Theme Health does not accept and report a valid declarative Profile layout.');
    }

    @unlink($layoutPrivateProbe . '/layouts/profile.json');
    $missingLayoutHealth = bms_public_theme_package_health_at_paths($layoutHealthTheme, $layoutPrivateProbe, $layoutPublicProbe);
    if (!empty($missingLayoutHealth['valid']) || !str_contains(implode(' ', (array)($missingLayoutHealth['errors'] ?? [])), 'Missing declared layout file')) {
        bm_smoke_fail($failures, 'Theme Health must reject a missing declared layout file before activation.');
    }
    @rmdir($layoutPrivateProbe . '/layouts');
    @rmdir($layoutPrivateProbe);
    @rmdir($layoutPublicProbe);

    $streamHealthPrivateProbe = sys_get_temp_dir() . '/bms-stream-layout-private-' . bin2hex(random_bytes(4));
    $streamHealthPublicProbe = sys_get_temp_dir() . '/bms-stream-layout-public-' . bin2hex(random_bytes(4));
    @mkdir($streamHealthPrivateProbe . '/layouts', 0755, true);
    @mkdir($streamHealthPublicProbe, 0755, true);
    file_put_contents($streamHealthPrivateProbe . '/layouts/stream-card.json', json_encode($validStreamCardLayout, JSON_UNESCAPED_SLASHES));
    $streamHealthTheme = array_merge($streamLayoutThemeProbe, $normalizedStreamLayoutTheme, [
        'author' => 'Bonumark',
        'description' => 'Declarative Stream Card health probe.',
        'manifest_errors' => [],
        'assets' => ['css' => [], 'images' => [], 'fonts' => []],
        'screenshot' => '',
        'settings' => [],
    ]);
    $validStreamLayoutHealth = bms_public_theme_package_health_at_paths($streamHealthTheme, $streamHealthPrivateProbe, $streamHealthPublicProbe);
    if (empty($validStreamLayoutHealth['valid'])
        || ($validStreamLayoutHealth['renderer'] ?? '') !== 'Declarative Layouts'
        || (($validStreamLayoutHealth['layout_schema'] ?? null) !== 1)
        || (($validStreamLayoutHealth['layout_surfaces'] ?? []) !== ['stream-card'])) {
        bm_smoke_fail($failures, 'Theme Health does not accept and report a valid declarative Stream Card layout.');
    }
    @unlink($streamHealthPrivateProbe . '/layouts/stream-card.json');
    @rmdir($streamHealthPrivateProbe . '/layouts');
    @rmdir($streamHealthPrivateProbe);
    @rmdir($streamHealthPublicProbe);

    $defaultThemeProbe = bms_read_theme_manifest('default');
    $defaultThemeAssetUrl = bms_public_theme_asset_url('assets/css/theme.css', 'default');
    $defaultThemeCssFingerprint = substr((string)hash_file('sha256', $root . '/assets/themes/default/assets/css/theme.css'), 0, 16);
    if (!is_array($defaultThemeProbe)
        || trim((string)($defaultThemeProbe['version'] ?? '')) === ''
        || !str_ends_with($defaultThemeAssetUrl, '/assets/themes/default/assets/css/theme.css?h=' . $defaultThemeCssFingerprint)) {
        bm_smoke_fail($failures, 'Public theme asset URLs must carry a fingerprint of the file, so an edited stylesheet gets a new address.');
    }

    // The theme manifest reader reports invalid layout declarations with the
    // theme's other manifest errors, and such a theme is not layout-aware.
    $layoutManifestProbe = sys_get_temp_dir() . '/bms-layout-manifest-' . bin2hex(random_bytes(4));
    @mkdir($layoutManifestProbe, 0755, true);
    file_put_contents($layoutManifestProbe . '/theme.json', json_encode(['slug' => 'layout-manifest-probe', 'name' => 'Layout manifest probe', 'version' => '1.0.0', 'layout_schema' => 1, 'layouts' => ['profile' => '../profile.json']], JSON_UNESCAPED_SLASHES));
    $invalidLayoutManifest = bms_read_theme_manifest_file($layoutManifestProbe . '/theme.json');
    @unlink($layoutManifestProbe . '/theme.json');
    @rmdir($layoutManifestProbe);
    if (!is_array($invalidLayoutManifest)
        || !in_array('Invalid declarative layout path for surface profile. Layout files must be private JSON files inside layouts/.', (array)($invalidLayoutManifest['manifest_errors'] ?? []), true)
        || !empty($invalidLayoutManifest['layout_aware'])) {
        bm_smoke_fail($failures, 'The theme manifest reader must report an invalid declarative layout path and must not treat that theme as layout-aware.');
    }

    // v0.5.119 keeps the two materially different declarative proof designs
    // as internal regression fixtures instead of bundled/user-selectable themes.
    // The fixtures continue to validate all four Schema 1 surfaces without
    // appearing in Theme Manager or public theme assets.
    $proofFixtureBase = $root . '/scripts/fixtures/declarative-themes';
    $proofThemes = [
        'profile-editorial' => [
            'root_group' => 'editorial-profile',
            'stream_root_group' => 'editorial-stream-card',
            'theme_version' => '1.3.1',
            'header_root_group' => 'editorial-site-header',
            'header_toggle' => false,
            'home_root_group' => 'editorial-home',
        ],
        'profile-split' => [
            'root_group' => 'split-profile',
            'stream_root_group' => 'split-stream-card',
            'theme_version' => '1.3.1',
            'header_root_group' => 'split-site-header',
            'header_toggle' => true,
            'home_root_group' => 'split-home',
        ],
    ];

    if (bms_public_theme_bundled_slugs() !== ['default']) {
        bm_smoke_fail($failures, 'Midnight Ledger must be the only bundled/protected theme after consolidation.');
    }
    if (!bms_public_theme_is_retired_bundled_manifest(['slug' => 'profile-editorial', 'package' => 'bundled-declarative-proof-theme'])
        || bms_public_theme_is_retired_bundled_manifest(['slug' => 'profile-editorial', 'package' => 'third-party-theme'])
        || bms_public_theme_is_retired_bundled_manifest(['slug' => 'custom-editorial', 'package' => 'bundled-declarative-proof-theme'])) {
        bm_smoke_fail($failures, 'Retired proof-theme detection must require both a former proof slug and the exact Bonumark bundled marker.');
    }
    $discoveredThemePackages = bms_public_theme_packages();
    if (array_diff(['profile-editorial', 'profile-split'], array_keys($discoveredThemePackages)) !== ['profile-editorial', 'profile-split']) {
        bm_smoke_fail($failures, 'Internal declarative regression fixtures must not be discovered as installed themes.');
    }
    foreach (['profile-editorial', 'profile-split'] as $retiredProofSlug) {
        if (is_dir($root . '/_bonumark_stream/themes/' . $retiredProofSlug)
            || is_dir($root . '/assets/themes/' . $retiredProofSlug)
            || bms_public_theme_is_bundled($retiredProofSlug)) {
            bm_smoke_fail($failures, 'Retired proof themes must not remain bundled or publicly mirrored: ' . $retiredProofSlug);
        }
    }

    $proofRenderedProfiles = [];
    $proofRenderedStreamCards = [];
    $proofRenderedSiteHeaders = [];
    $proofRenderedHomes = [];
    $proofFixtureThemes = [];
    foreach ($proofThemes as $proofSlug => $proofExpectation) {
        $fixtureRoot = $proofFixtureBase . '/' . $proofSlug;
        $proofTheme = bms_read_theme_manifest_file($fixtureRoot . '/theme.json', $proofSlug);
        if (!is_array($proofTheme)) {
            bm_smoke_fail($failures, 'Internal declarative regression fixture manifest is missing: ' . $proofSlug);
            continue;
        }
        $proofFixtureThemes[$proofSlug] = $proofTheme;
        $proofHealth = bms_public_theme_package_health_at_paths($proofTheme, $fixtureRoot, $fixtureRoot);
        if (($proofTheme['version'] ?? '') !== $proofExpectation['theme_version']) {
            bm_smoke_fail($failures, 'Internal declarative regression fixture revision is stale: ' . $proofSlug);
        }
        if (empty($proofHealth['valid'])
            || ($proofHealth['renderer'] ?? '') !== 'Declarative Layouts'
            || ($proofHealth['layout_schema'] ?? null) !== 1
            || ($proofHealth['layout_surfaces'] ?? []) !== ['home', 'profile', 'site-header', 'stream-card']) {
            bm_smoke_fail($failures, 'Internal declarative regression fixture does not pass Theme Health: ' . $proofSlug);
        }

        foreach (['profile', 'stream-card', 'site-header', 'home'] as $surface) {
            $layoutPath = $fixtureRoot . '/' . (string)(($proofTheme['layouts'] ?? [])[$surface] ?? '');
            $layout = json_decode((string)@file_get_contents($layoutPath), true);
            if (!is_array($layout) || bms_theme_layout_document_errors($layout, $surface, 1) !== []) {
                bm_smoke_fail($failures, 'Internal declarative regression fixture layout is invalid: ' . $proofSlug . ' / ' . $surface);
            }
        }

        $renderedProof = bm_smoke_render_layout_fixture($fixtureRoot, 'profile', $layoutRenderData, $proofTheme);
        $proofRenderedProfiles[$proofSlug] = is_string($renderedProof) ? $renderedProof : '';
        if (!is_string($renderedProof)
            || substr_count($renderedProof, 'data-bms-component=') !== 10
            || substr_count($renderedProof, '<h1 id="profile-name">') !== 1
            || substr_count($renderedProof, 'data-stream-media-viewer') !== 1
            || !str_contains($renderedProof, 'data-bms-layout-group="' . $proofExpectation['root_group'] . '"')) {
            bm_smoke_fail($failures, 'Internal declarative fixture did not render the complete Profile component/accessibility contract: ' . $proofSlug);
        }
        foreach (array_keys(bms_theme_layout_component_registry()['profile'] ?? []) as $componentName) {
            $componentHtml = bms_render_core_public_component($componentName, $layoutRenderData);
            if (trim($componentHtml) !== '' && !str_contains((string)$renderedProof, $componentHtml)) {
                bm_smoke_fail($failures, 'Internal Profile fixture changed core component output instead of composition: ' . $proofSlug . ' / ' . $componentName);
            }
        }

        $renderedStreamProof = bm_smoke_render_layout_fixture($fixtureRoot, 'stream-card', $streamLayoutRenderData, $proofTheme);
        $proofRenderedStreamCards[$proofSlug] = is_string($renderedStreamProof) ? $renderedStreamProof : '';
        if (!is_string($renderedStreamProof)
            || substr_count($renderedStreamProof, 'data-bms-component=') !== 7
            || !str_contains($renderedStreamProof, 'data-bms-layout="stream-card"')
            || !str_contains($renderedStreamProof, 'data-bms-layout-group="' . $proofExpectation['stream_root_group'] . '"')
            || !str_contains($renderedStreamProof, 'data-stream-quick-edit-form')
            || !str_contains($renderedStreamProof, 'data-stream-like')
            || !str_contains($renderedStreamProof, 'data-stream-actions-menu')) {
            bm_smoke_fail($failures, 'Internal declarative fixture did not render the complete Stream Card component/behavior contract: ' . $proofSlug);
        }
        foreach (array_keys(bms_theme_layout_component_registry()['stream-card'] ?? []) as $componentName) {
            $componentHtml = bms_render_core_public_component($componentName, $streamLayoutRenderData);
            if (trim($componentHtml) !== '' && !str_contains((string)$renderedStreamProof, $componentHtml)) {
                bm_smoke_fail($failures, 'Internal Stream Card fixture changed core component output instead of composition: ' . $proofSlug . ' / ' . $componentName);
            }
        }

        $siteHeaderProofData = [
            'site_name' => 'Header Proof',
            'tagline' => 'Same core identity and navigation',
            'tagline_html' => 'Same core identity and navigation',
            'home_url' => '/',
            'title_tag' => 'h1',
            'preview_mode' => false,
            'show_public_menu' => true,
            'navigation_html' => '<nav class="site-nav stream-site-nav" id="site-primary-nav" aria-label="Primary navigation"><ul class="site-nav-list"><li><a href="/" aria-current="page">Home</a></li><li><a href="/profile/jim">Profile</a></li></ul></nav>',
            'menu_label' => 'Menu',
            'show_count_chip' => true,
            'count_label' => '12 posts',
        ];
        $renderedHeaderProof = bm_smoke_render_layout_fixture($fixtureRoot, 'site-header', $siteHeaderProofData, $proofTheme);
        $proofRenderedSiteHeaders[$proofSlug] = is_string($renderedHeaderProof) ? $renderedHeaderProof : '';
        if (!is_string($renderedHeaderProof)
            || !str_contains($renderedHeaderProof, 'data-bms-layout="site-header"')
            || !str_contains($renderedHeaderProof, 'data-bms-layout-group="' . $proofExpectation['header_root_group'] . '"')
            || substr_count($renderedHeaderProof, '<h1 class="site-title">') !== 1
            || !str_contains($renderedHeaderProof, 'id="site-primary-nav"')
            || !str_contains($renderedHeaderProof, 'aria-current="page"')
            || !str_contains($renderedHeaderProof, '12 posts')) {
            bm_smoke_fail($failures, 'Internal declarative fixture did not preserve the Site Header contract: ' . $proofSlug);
        }
        $hasHeaderToggle = str_contains((string)$renderedHeaderProof, 'data-stream-menu-toggle');
        if ($hasHeaderToggle !== $proofExpectation['header_toggle']) {
            bm_smoke_fail($failures, 'Internal Site Header fixture does not match its intended optional menu-toggle composition: ' . $proofSlug);
        }

        $homeProofData = [
            'notices_html' => '<div class="stream-public-notices" role="status">Saved.</div>',
            'composer_html' => '<section class="stream-compose" data-stream-composer><form><input type="hidden" name="_token" value="csrf-proof"><textarea name="body"></textarea></form></section>',
            'pinned_posts_html' => '<section class="stream-pinned-posts"><article data-stream-card data-proof-post="pinned">Pinned card</article></section>',
            'feed_html' => '<article data-stream-card data-proof-post="feed">Feed card</article>',
            'pagination_html' => '<nav class="stream-pagination" data-stream-pagination><a href="/stream/page/2/">Load more</a></nav>',
        ];
        $renderedHomeProof = bm_smoke_render_layout_fixture($fixtureRoot, 'home', $homeProofData, $proofTheme);
        $proofRenderedHomes[$proofSlug] = is_string($renderedHomeProof) ? $renderedHomeProof : '';
        if (!is_string($renderedHomeProof)
            || substr_count($renderedHomeProof, 'data-bms-component=') !== 5
            || !str_contains($renderedHomeProof, 'data-bms-layout="home"')
            || !str_contains($renderedHomeProof, 'data-bms-layout-group="' . $proofExpectation['home_root_group'] . '"')
            || !str_contains($renderedHomeProof, 'data-stream-composer')
            || !str_contains($renderedHomeProof, 'csrf-proof')
            || !str_contains($renderedHomeProof, 'data-proof-post="pinned"')
            || !str_contains($renderedHomeProof, 'data-proof-post="feed"')
            || !str_contains($renderedHomeProof, 'data-stream-pagination')) {
            bm_smoke_fail($failures, 'Internal declarative fixture did not preserve the complete Home contract: ' . $proofSlug);
        }
        foreach (array_keys(bms_theme_layout_component_registry()['home'] ?? []) as $componentName) {
            $componentHtml = bms_render_core_public_component($componentName, $homeProofData);
            if (trim($componentHtml) !== '' && !str_contains((string)$renderedHomeProof, $componentHtml)) {
                bm_smoke_fail($failures, 'Internal Home fixture changed core component output instead of composition: ' . $proofSlug . ' / ' . $componentName);
            }
        }

        $cssSource = (string)@file_get_contents($fixtureRoot . '/assets/css/theme.css');
        $fixtureScreenshot = $fixtureRoot . '/assets/images/screenshot.png';
        if ($cssSource === '' || !is_file($fixtureScreenshot)) {
            bm_smoke_fail($failures, 'Internal declarative regression fixture assets are incomplete: ' . $proofSlug);
        }
    }

    if (isset($proofRenderedProfiles['profile-editorial'], $proofRenderedProfiles['profile-split'])) {
        $editorial = $proofRenderedProfiles['profile-editorial'];
        $split = $proofRenderedProfiles['profile-split'];
        $editorialAbout = strpos($editorial, 'data-bms-component="profile.about"');
        $editorialDetails = strpos($editorial, 'data-bms-component="profile.details"');
        $splitAbout = strpos($split, 'data-bms-component="profile.about"');
        $splitDetails = strpos($split, 'data-bms-component="profile.details"');
        if ($editorial === $split
            || $editorialAbout === false || $editorialDetails === false || $editorialAbout > $editorialDetails
            || $splitAbout === false || $splitDetails === false || $splitDetails > $splitAbout) {
            bm_smoke_fail($failures, 'Internal dual Profile fixtures must preserve materially different validated composition.');
        }
    }

    if (isset($proofRenderedStreamCards['profile-editorial'], $proofRenderedStreamCards['profile-split'])) {
        $editorialStream = $proofRenderedStreamCards['profile-editorial'];
        $splitStream = $proofRenderedStreamCards['profile-split'];
        $editorialBody = strpos($editorialStream, 'data-bms-component="stream-card.body"');
        $editorialHeader = strpos($editorialStream, 'data-bms-component="stream-card.header"');
        $splitBody = strpos($splitStream, 'data-bms-component="stream-card.body"');
        $splitHeader = strpos($splitStream, 'data-bms-component="stream-card.header"');
        if ($editorialStream === $splitStream
            || $editorialBody === false || $editorialHeader === false || $editorialBody > $editorialHeader
            || $splitBody === false || $splitHeader === false || $splitHeader > $splitBody) {
            bm_smoke_fail($failures, 'Internal dual Stream Card fixtures must preserve materially different validated composition.');
        }
    }

    if (isset($proofRenderedSiteHeaders['profile-editorial'], $proofRenderedSiteHeaders['profile-split'])) {
        $editorialHeaderProof = $proofRenderedSiteHeaders['profile-editorial'];
        $splitHeaderProof = $proofRenderedSiteHeaders['profile-split'];
        $editorialNavigation = strpos($editorialHeaderProof, 'data-bms-component="site-header.primary-navigation"');
        $editorialCount = strpos($editorialHeaderProof, 'data-bms-component="site-header.stream-count"');
        $splitNavigation = strpos($splitHeaderProof, 'data-bms-component="site-header.primary-navigation"');
        $splitCount = strpos($splitHeaderProof, 'data-bms-component="site-header.stream-count"');
        if ($editorialHeaderProof === $splitHeaderProof
            || $editorialNavigation === false || $editorialCount === false || $editorialNavigation > $editorialCount
            || $splitNavigation === false || $splitCount === false || $splitCount > $splitNavigation
            || str_contains($editorialHeaderProof, 'data-stream-menu-toggle')
            || !str_contains($splitHeaderProof, 'data-stream-menu-toggle')) {
            bm_smoke_fail($failures, 'Internal dual Site Header fixtures must preserve materially different validated composition.');
        }
    }

    if (isset($proofRenderedHomes['profile-editorial'], $proofRenderedHomes['profile-split'])) {
        $editorialHomeProof = $proofRenderedHomes['profile-editorial'];
        $splitHomeProof = $proofRenderedHomes['profile-split'];
        $editorialFeed = strpos($editorialHomeProof, 'data-bms-component="home.feed"');
        $editorialComposer = strpos($editorialHomeProof, 'data-bms-component="home.composer"');
        $splitFeed = strpos($splitHomeProof, 'data-bms-component="home.feed"');
        $splitComposer = strpos($splitHomeProof, 'data-bms-component="home.composer"');
        if ($editorialHomeProof === $splitHomeProof
            || $editorialFeed === false || $editorialComposer === false || $editorialFeed > $editorialComposer
            || $splitFeed === false || $splitComposer === false || $splitComposer > $splitFeed) {
            bm_smoke_fail($failures, 'Internal dual Home fixtures must preserve materially different validated composition.');
        }
    }

    // Integrated Site Composition proof using internal fixtures. The nested
    // Stream Card HTML is still the exact output of the core components.
    foreach (['profile-editorial', 'profile-split'] as $proofSlug) {
        $proofTheme = $proofFixtureThemes[$proofSlug] ?? null;
        $fixtureRoot = $proofFixtureBase . '/' . $proofSlug;
        $headerHtml = $proofRenderedSiteHeaders[$proofSlug] ?? '';
        $cardHtml = $proofRenderedStreamCards[$proofSlug] ?? '';
        if (!is_array($proofTheme) || $headerHtml === '' || $cardHtml === '') {
            bm_smoke_fail($failures, 'Integrated Site Composition fixture is missing a required surface: ' . $proofSlug);
            continue;
        }

        $nestedHomeData = [
            'notices_html' => '<div class="stream-public-notices" role="status">Integrated proof notice.</div>',
            'composer_html' => '<section class="stream-compose" data-stream-composer><form><input type="hidden" name="csrf_token" value="integrated-csrf"><textarea name="body"></textarea></form></section>',
            'pinned_posts_html' => '<section class="stream-pinned-posts"><h2>Pinned</h2>' . $cardHtml . '</section>',
            'feed_html' => $cardHtml . $cardHtml,
            'pagination_html' => '<nav class="stream-pagination" data-stream-pagination><a href="/stream/page/2/">Load more</a></nav>',
        ];
        $nestedHomeHtml = bm_smoke_render_layout_fixture($fixtureRoot, 'home', $nestedHomeData, $proofTheme);
        $combinedHtml = $headerHtml . (string)$nestedHomeHtml;
        if (!is_string($nestedHomeHtml)
            || substr_count($nestedHomeHtml, 'data-bms-layout="stream-card"') !== 3
            || !str_contains($nestedHomeHtml, 'integrated-csrf')
            || !str_contains($nestedHomeHtml, 'data-stream-quick-edit-form')
            || !str_contains($nestedHomeHtml, 'data-stream-like')
            || !str_contains($nestedHomeHtml, 'data-stream-actions-menu')
            || !str_contains($nestedHomeHtml, 'data-stream-pagination')
            || substr_count($combinedHtml, '<h1') !== 1
            || substr_count($combinedHtml, 'id="site-primary-nav"') !== 1) {
            bm_smoke_fail($failures, 'Integrated Site Composition fixture failed to preserve nested application contracts: ' . $proofSlug);
        }
    }

    $legacyDefaultTheme = bms_read_theme_manifest('default');
    $midnightProfileHtml = is_array($legacyDefaultTheme)
        ? bms_render_public_theme_layout_surface('profile', $layoutRenderData, $legacyDefaultTheme)
        : null;
    $midnightStreamHtml = is_array($legacyDefaultTheme)
        ? bms_render_public_theme_layout_surface('stream-card', $streamLayoutRenderData, $legacyDefaultTheme)
        : null;
    $midnightHeaderHtml = is_array($legacyDefaultTheme)
        ? bms_render_public_theme_layout_surface('site-header', $siteHeaderProofData, $legacyDefaultTheme)
        : null;
    $midnightHomeHtml = is_array($legacyDefaultTheme)
        ? bms_render_public_theme_layout_surface('home', $homeProofData, $legacyDefaultTheme)
        : null;
    if (!is_array($legacyDefaultTheme)
        || ($legacyDefaultTheme['layout_schema'] ?? null) !== 1
        || ($legacyDefaultTheme['layouts']['profile'] ?? '') !== 'layouts/profile.json'
        || ($legacyDefaultTheme['layouts']['stream-card'] ?? '') !== 'layouts/stream-card.json'
        || ($legacyDefaultTheme['layouts']['site-header'] ?? '') !== 'layouts/site-header.json'
        || ($legacyDefaultTheme['layouts']['home'] ?? '') !== 'layouts/home.json'
        || isset(($legacyDefaultTheme['settings'] ?? [])['show_status_chip'])
        || isset(($legacyDefaultTheme['settings'] ?? [])['status_label'])
        || isset(($legacyDefaultTheme['settings'] ?? [])['show_post_count'])
        || !is_string($midnightHomeHtml)
        || !str_contains($midnightHomeHtml, 'data-bms-layout-group="midnight-home"')
        || !str_contains($midnightHomeHtml, 'data-bms-layout-group="midnight-home-publish"')
        || !str_contains($midnightHomeHtml, 'data-bms-layout-group="midnight-home-timeline"')
        || substr_count($midnightHomeHtml, 'data-bms-component=') !== 5
        || strpos($midnightHomeHtml, 'data-bms-component="home.composer"') > strpos($midnightHomeHtml, 'data-bms-component="home.feed"')
        || !is_string($midnightProfileHtml)
        || !str_contains($midnightProfileHtml, 'data-bms-layout-group="midnight-profile"')
        || !str_contains($midnightProfileHtml, 'data-bms-layout-group="midnight-profile-content"')
        || !str_contains($midnightProfileHtml, 'data-bms-layout-group="midnight-profile-rail"')
        || str_contains($midnightProfileHtml, 'data-bms-layout-group="midnight-profile-primary"')
        || substr_count($midnightProfileHtml, 'data-bms-component=') !== 10
        || strpos($midnightProfileHtml, 'data-bms-component="profile.about"') > strpos($midnightProfileHtml, 'data-bms-component="profile.featured"')
        || strpos($midnightProfileHtml, 'data-bms-component="profile.featured"') > strpos($midnightProfileHtml, 'data-bms-component="profile.photos"')
        || strpos($midnightProfileHtml, 'data-bms-component="profile.photos"') > strpos($midnightProfileHtml, 'data-bms-layout-group="midnight-profile-rail"')
        || !is_string($midnightStreamHtml)
        || !str_contains($midnightStreamHtml, 'data-bms-layout-group="midnight-stream-card-inner"')
        || substr_count($midnightStreamHtml, 'data-bms-component=') !== 7
        || !is_string($midnightHeaderHtml)
        || !str_contains($midnightHeaderHtml, 'data-bms-layout-group="midnight-site-header"')
        || !str_contains($midnightHeaderHtml, 'data-bms-component="site-header.site-identity"')
        || !str_contains($midnightHeaderHtml, 'data-bms-component="site-header.menu-toggle"')
        || !str_contains($midnightHeaderHtml, 'data-bms-component="site-header.primary-navigation"')
        || str_contains($midnightHeaderHtml, 'data-bms-component="site-header.stream-count"')
        || !str_contains($midnightHeaderHtml, 'data-stream-menu-toggle')
        || substr_count($midnightHeaderHtml, 'id="site-primary-nav"') !== 1) {
        bm_smoke_fail($failures, 'Midnight Ledger must use declarative Profile/Stream Card/Site Header/Home composition while omitting status/count Header chrome and preserving publish-first Home order.');
    }
    // The Profile template composes the page with the active theme's
    // declarative Profile layout.
    $profileTemplateData = array_merge($layoutRenderData, ['theme' => $legacyDefaultTheme, 'user' => ['id' => 1, 'username' => 'layout-probe', 'display_name' => 'Layout Probe']]);
    $renderedProfileTemplate = is_array($legacyDefaultTheme) ? $renderCoreTemplate($root . '/_bonumark_stream/app/views/default/templates/profile.php', $profileTemplateData) : '';
    if (!is_string($midnightProfileHtml) || !str_contains($midnightProfileHtml, 'data-bms-layout="profile"') || !str_contains($renderedProfileTemplate, $midnightProfileHtml)) {
        bm_smoke_fail($failures, "The Profile template must compose the page with the active theme's declarative Profile layout.");
    }
    foreach (array_keys(bms_theme_layout_component_registry()['profile'] ?? []) as $componentName) {
        $componentHtml = bms_render_core_public_component($componentName, $layoutRenderData);
        if (trim($componentHtml) !== '' && !str_contains((string)$midnightProfileHtml, $componentHtml)) {
            bm_smoke_fail($failures, 'Midnight Ledger Profile baseline changed core component output: ' . $componentName);
        }
    }
    foreach (array_keys(bms_theme_layout_component_registry()['stream-card'] ?? []) as $componentName) {
        $componentHtml = bms_render_core_public_component($componentName, $streamLayoutRenderData);
        if (trim($componentHtml) !== '' && !str_contains((string)$midnightStreamHtml, $componentHtml)) {
            bm_smoke_fail($failures, 'Midnight Ledger Stream Card baseline changed core component output: ' . $componentName);
        }
    }
    foreach (array_keys(bms_theme_layout_component_registry()['home'] ?? []) as $componentName) {
        $componentHtml = bms_render_core_public_component($componentName, $homeProofData);
        if (trim($componentHtml) !== '' && !str_contains((string)$midnightHomeHtml, $componentHtml)) {
            bm_smoke_fail($failures, 'Midnight Ledger Home composition changed core component output: ' . $componentName);
        }
    }
    $declarativeLayoutDocs = (string)@file_get_contents($root . '/docs/DECLARATIVE-LAYOUTS.md');
    $documentedLayoutApis = array_merge(
        bms_theme_layout_supported_surfaces(),
        array_keys(bms_theme_layout_component_registry()['profile'] ?? []),
        array_keys(bms_theme_layout_component_registry()['stream-card'] ?? []),
        array_keys(bms_theme_layout_component_registry()['site-header'] ?? []),
        array_keys(bms_theme_layout_component_registry()['home'] ?? [])
    );
    if ($declarativeLayoutDocs === '') {
        bm_smoke_fail($failures, 'Stable Declarative Layouts theme-author documentation is missing.');
    } else {
        foreach ($documentedLayoutApis as $layoutApi) {
            if (!str_contains($declarativeLayoutDocs, '`' . $layoutApi . '`')) {
                bm_smoke_fail($failures, 'Stable Declarative Layouts documentation is missing public API identifier: ' . $layoutApi);
            }
        }
        foreach (['no expression language', 'Legacy fallback', 'Theme Health', 'Theme versioning'] as $requiredDocBoundary) {
            if (stripos($declarativeLayoutDocs, $requiredDocBoundary) === false) {
                bm_smoke_fail($failures, 'Stable Declarative Layouts documentation is missing compatibility/safety boundary: ' . $requiredDocBoundary);
            }
        }
    }

}

$expectedProfileComponents = [
    'profile.cover' => 'profile/cover.php',
    'profile.avatar' => 'profile/avatar.php',
    'profile.identity' => 'profile/identity.php',
    'profile.about' => 'profile/about.php',
    'profile.featured' => 'profile/featured.php',
    'profile.photos' => 'profile/photos.php',
    'profile.now' => 'profile/now.php',
    'profile.interests' => 'profile/interests.php',
    'profile.links' => 'profile/links.php',
    'profile.details' => 'profile/details.php',
];
foreach ($expectedProfileComponents as $componentName => $componentReference) {
    $definition = function_exists('bms_theme_layout_component_definition') ? bms_theme_layout_component_definition($componentName) : null;
    $componentPath = $root . '/_bonumark_stream/app/views/default/components/' . $componentReference;
    if (!is_array($definition)
        || ($definition['template'] ?? '') !== $componentReference
        || !is_file($componentPath)
        || !str_contains($profileTemplate, "bms_render_core_public_component('" . $componentName . "', \$data)")) {
        bm_smoke_fail($failures, 'Profile core component extraction is incomplete for: ' . $componentName);
    }
}
if (count($profileComponentFiles) !== 10) {
    bm_smoke_fail($failures, 'Profile component extraction must contain exactly ten registered core component files.');
}
foreach (['bms_db(', 'bms_table(', 'bms_setting_or_config(', '$_POST', '$_GET', '$_FILES'] as $forbiddenComponentFetch) {
    if (str_contains($profileComponentsSource, $forbiddenComponentFetch)) {
        bm_smoke_fail($failures, 'Profile core components must render prepared data only and must not fetch application state: ' . $forbiddenComponentFetch);
    }
}

$expectedStreamCardComponents = [
    'stream-card.avatar' => 'stream-card/avatar.php',
    'stream-card.header' => 'stream-card/header.php',
    'stream-card.body' => 'stream-card/body.php',
    'stream-card.location' => 'stream-card/location.php',
    'stream-card.link-preview' => 'stream-card/link-preview.php',
    'stream-card.media' => 'stream-card/media.php',
    'stream-card.actions' => 'stream-card/actions.php',
];
foreach ($expectedStreamCardComponents as $componentName => $componentReference) {
    $definition = function_exists('bms_theme_layout_component_definition') ? bms_theme_layout_component_definition($componentName) : null;
    $componentPath = $root . '/_bonumark_stream/app/views/default/components/' . $componentReference;
    if (!is_array($definition)
        || ($definition['template'] ?? '') !== $componentReference
        || ($definition['surface'] ?? '') !== 'stream-card'
        || !is_file($componentPath)
        || !str_contains($cardTemplate, "bms_render_core_public_component('" . $componentName . "', \$data)")) {
        bm_smoke_fail($failures, 'Stream Card core component extraction is incomplete for: ' . $componentName);
    }
}
if (count($streamCardComponentFiles) !== 7) {
    bm_smoke_fail($failures, 'Stream Card component extraction must contain exactly seven registered core component files.');
}
if (!in_array('stream-card', bms_theme_layout_supported_surfaces(), true)
    || !str_contains($cardTemplate, "bms_render_public_theme_layout_surface('stream-card', \$data, \$cardTheme)")) {
    bm_smoke_fail($failures, 'Stream Card template is not wired to the validated Schema 1 declarative composition surface.');
}
foreach (['bms_db(', 'bms_table(', 'bms_setting_or_config(', '$_POST', '$_GET', '$_FILES'] as $forbiddenStreamComponentFetch) {
    if (str_contains($streamCardComponentsSource, $forbiddenStreamComponentFetch)) {
        bm_smoke_fail($failures, 'Stream Card core components must render prepared data only and must not fetch application state: ' . $forbiddenStreamComponentFetch);
    }
}

foreach (glob($root . '/_bonumark_stream/themes/*/theme.json') ?: [] as $themeManifest) {
    $theme = json_decode((string)file_get_contents($themeManifest), true);
    $themeName = basename(dirname($themeManifest));
    if (!is_array($theme)) {
        bm_smoke_fail($failures, 'Theme manifest is invalid: ' . $themeName);
        continue;
    }
    foreach (['name', 'version', 'assets'] as $required) {
        if (empty($theme[$required])) {
            bm_smoke_fail($failures, 'Theme manifest missing ' . $required . ': ' . $themeName);
        }
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname($themeManifest), FilesystemIterator::SKIP_DOTS)) as $themeFile) {
        if ($themeFile instanceof SplFileInfo && strtolower($themeFile->getExtension()) === 'php') {
            bm_smoke_fail($failures, 'Theme package contains PHP code: ' . $themeName . '/' . $themeFile->getFilename());
        }
    }
    foreach (['templates', 'view_slots', 'required_templates'] as $legacyThemeKey) {
        if (array_key_exists($legacyThemeKey, $theme)) {
            bm_smoke_fail($failures, 'Theme manifest contains a legacy layout key: ' . $themeName);
        }
    }
}

foreach (bm_smoke_files($root, !$checkReleaseManifest) as $path) {
    $relative = bm_smoke_relative($root, $path);
    $contents = (string)file_get_contents($path);

    $conflictPattern = '/<' . '<<<<<<|=' . '======|>' . '>>>>>>/';
    if ($relative !== 'scripts/smoke-test.php' && preg_match($conflictPattern, $contents)) {
        bm_smoke_fail($failures, 'Merge conflict marker found: ' . $relative);
    }

    $markerPattern = '/\b(' . 'TODO' . '|' . 'FIXME' . ')\b/';
    if ($relative !== 'scripts/smoke-test.php' && preg_match($markerPattern, $contents)) {
        bm_smoke_fail($failures, 'Unresolved development marker found: ' . $relative);
    }

    if (preg_match('/\b(var_dump|print_r)\s*\(/', $contents)) {
        bm_smoke_fail($failures, 'Debug output call found: ' . $relative);
    }

    if (str_ends_with($relative, '.css')) {
        $open = substr_count($contents, '{');
        $close = substr_count($contents, '}');
        if ($open !== $close) {
            bm_smoke_fail($failures, 'CSS brace mismatch: ' . $relative);
        }
    }
}

$forbiddenPaths = [
    '_bonumark_stream/config.php',
    '_bonumark_stream/installed.lock',
    '_bonumark_stream/setup-key.php',
    'index.html',
    'feed.xml',
];
foreach ($forbiddenPaths as $relative) {
    if (file_exists($root . '/' . $relative)) {
        bm_smoke_fail($failures, 'Runtime file should not be packaged: ' . $relative);
    }
}

$runtimeDataPattern = '#^(?:media/(?!\.gitkeep$|\.htaccess$)|uploads/|exports/|_bonumark_stream/(?:tmp|import-staging|imports|content)/|_bonumark_stream/data/(?!\.gitkeep$)|_bonumark_stream/backups/(?!\.gitkeep$|upgrades/\.gitkeep$))#i';
$sensitiveNamePattern = '#(^|/)(?:\.env(?:\..*)?|id_(?:rsa|ed25519)|[^/]+\.(?:sql|sqlite|sqlite3|db|log|pem|key))$#i';
$privateKeyPattern = '/-----BEGIN (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----\s+[A-Za-z0-9+\/=\r\n]{80,}-----END (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----/';
foreach (bm_smoke_files($root, !$checkReleaseManifest) as $path) {
    $relative = bm_smoke_relative($root, $path);
    if (is_link($path)) {
        bm_smoke_fail($failures, 'Package must not contain symbolic links: ' . $relative);
        continue;
    }
    if (preg_match($runtimeDataPattern, $relative) === 1) {
        bm_smoke_fail($failures, 'Package contains runtime or owner data: ' . $relative);
    }
    if (preg_match($sensitiveNamePattern, $relative) === 1) {
        bm_smoke_fail($failures, 'Package contains a sensitive file type or name: ' . $relative);
    }
    $contents = (string)file_get_contents($path);
    if (str_contains($contents, 'activitypub-test' . '.bonumark.org')) {
        bm_smoke_fail($failures, 'Package contains the permanently retired ActivityPub test identity: ' . $relative);
    }
    if (preg_match($privateKeyPattern, $contents) === 1) {
        bm_smoke_fail($failures, 'Package contains private key material: ' . $relative);
    }
}

// Pinned-post release checks. These protect the core-owned pin boundary
// without requiring a live database during package smoke testing.

// v0.5.108 Declarative Home Composition: expose the prepared Home component
// family through Schema 1 while preserving the complete legacy fallback.
if (!in_array('home', bms_theme_layout_supported_surfaces(), true)) {
    bm_smoke_fail($failures, 'v0.5.108 must enable Home as a Schema 1 declarative surface.');
}
$homeExpectedComponents = [
    'home.notices' => 'home/notices.php',
    'home.composer' => 'home/composer.php',
    'home.pinned-posts' => 'home/pinned-posts.php',
    'home.feed' => 'home/feed.php',
    'home.pagination' => 'home/pagination.php',
];
foreach ($homeExpectedComponents as $componentName => $templatePath) {
    $definition = bms_theme_layout_component_definition($componentName);
    if (!is_array($definition)
        || ($definition['surface'] ?? '') !== 'home'
        || empty($definition['required'])
        || (int)($definition['max'] ?? 0) !== 1
        || ($definition['template'] ?? '') !== $templatePath) {
        bm_smoke_fail($failures, 'Home component registry contract is incorrect for ' . $componentName . '.');
    }
}
if (count($homeComponentFiles) !== 5) {
    bm_smoke_fail($failures, 'Declarative Home composition must keep exactly five core-owned Home component files.');
}
foreach (['bms_db(', 'bms_table(', 'bms_setting_or_config(', '$_POST', '$_GET', '$_FILES', '$_SERVER'] as $forbiddenHomeComponentText) {
    if (str_contains($homeComponentsSource, $forbiddenHomeComponentText)) {
        bm_smoke_fail($failures, 'Home components must render prepared data only and may not fetch application/request state: ' . $forbiddenHomeComponentText);
    }
}
$homeComponentProbeData = [
    'notices_html' => '<div class="stream-public-notices" role="status">Saved.</div>',
    'composer_html' => '<section data-stream-composer>Composer</section>',
    'pinned_posts_html' => '<section class="stream-pinned-posts">Pinned</section>',
    'feed_html' => '<article data-stream-card>Post</article>',
    'pagination_html' => '<nav class="stream-pagination">More</nav>',
];
$homeNoticesProbe = bms_render_core_public_component('home.notices', $homeComponentProbeData);
$homeComposerProbe = bms_render_core_public_component('home.composer', $homeComponentProbeData);
$homePinnedProbe = bms_render_core_public_component('home.pinned-posts', $homeComponentProbeData);
$homeFeedProbe = bms_render_core_public_component('home.feed', $homeComponentProbeData);
$homePaginationProbe = bms_render_core_public_component('home.pagination', $homeComponentProbeData);
if ($homeNoticesProbe !== $homeComponentProbeData['notices_html']
    || $homeComposerProbe !== $homeComponentProbeData['composer_html']
    || $homePinnedProbe !== $homeComponentProbeData['pinned_posts_html']
    || $homePaginationProbe !== $homeComponentProbeData['pagination_html']) {
    bm_smoke_fail($failures, 'Home atomic components do not preserve prepared core HTML.');
}
if (!str_contains($homeFeedProbe, '<section class="stream-feed ledger-stream-feed" aria-label="Stream posts">')
    || !str_contains($homeFeedProbe, $homeComponentProbeData['feed_html'])) {
    bm_smoke_fail($failures, 'home.feed must own the core semantic Stream region around prepared feed/empty-state HTML.');
}
$homeManifestProbe = [
    'name' => 'Home Composition Probe',
    'slug' => 'home-composition-probe',
    'version' => '1.0.0',
    'layout_schema' => 1,
    'layouts' => ['home' => 'layouts/home.json'],
];
if (bms_theme_layout_manifest_errors($homeManifestProbe) !== []) {
    bm_smoke_fail($failures, 'v0.5.108 must accept themes that opt into the supported Home surface.');
}
$validHomeLayoutProbe = [
    'surface' => 'home',
    'root' => [
        'type' => 'group',
        'name' => 'home-probe',
        'children' => [
            ['type' => 'component', 'name' => 'home.notices'],
            ['type' => 'component', 'name' => 'home.composer'],
            ['type' => 'component', 'name' => 'home.pinned-posts'],
            ['type' => 'component', 'name' => 'home.feed'],
            ['type' => 'component', 'name' => 'home.pagination'],
        ],
    ],
];
if (bms_theme_layout_document_errors($validHomeLayoutProbe, 'home', 1) !== []) {
    bm_smoke_fail($failures, 'Schema 1 Home layout validation rejected the complete required component contract.');
}
$invalidHomeLayoutProbe = $validHomeLayoutProbe;
$invalidHomeLayoutProbe['root']['children'][3]['name'] = 'home.search';
if (!str_contains(implode(' ', bms_theme_layout_document_errors($invalidHomeLayoutProbe, 'home', 1)), 'unknown component')) {
    bm_smoke_fail($failures, 'Schema 1 Home validation must reject unsupported/invented Home components.');
}

$pinnedMigrationPath = $root . '/_bonumark_stream/migrations/0008_pinned_posts.php';
if (!is_file($pinnedMigrationPath)) {
    bm_smoke_fail($failures, 'Pinned-post migration is missing.');
} else {
    $pinnedMigration = require $pinnedMigrationPath;
    if (!is_array($pinnedMigration) || count($pinnedMigration) < 3) {
        bm_smoke_fail($failures, 'Pinned-post migration is invalid.');
    }
}

$pinEndpoint = @file_get_contents($root . '/admin/pin.php') ?: '';
$cardTemplate = @file_get_contents($root . '/_bonumark_stream/app/views/default/templates/card.php') ?: '';

// The pin endpoint's content-file access check can't be seen at runtime: the
// route's own capability gate (publish_content) refuses everyone it would, so
// it stays pinned.
if (!str_contains($pinEndpoint, "bms_require_content_file_access('published'")) {
    bm_smoke_fail($failures, 'Pinned-post endpoint must check access to the published post it pins.');
}

// Four-photo gallery checks.
$quickPostSource = @file_get_contents($root . '/admin/quick-post.php') ?: '';
$themingDocs = @file_get_contents($root . '/docs/THEMING.md') ?: '';
if (!str_contains($themingDocs, '## Photo gallery presentation') || !str_contains($themingDocs, 'Older themes remain compatible')) {
    bm_smoke_fail($failures, 'Theme documentation must define the gallery contract and older-theme fallback.');
}
if (!str_contains($themingDocs, 'Core also owns the full-size photo viewer')) {
    bm_smoke_fail($failures, 'Theme documentation does not define the core photo viewer boundary.');
}
if (!str_contains($apiDocs, 'media_display')) {
    bm_smoke_fail($failures, 'docs/API.md must document the Remote API media_display gallery mode.');
}

$galleryProbeCode = 'require ' . var_export($root . '/_bonumark_stream/app/functions.php', true) . '; '
    . '$raw=bms_build_markdown_document(["title"=>"Gallery","slug"=>"gallery","status"=>"draft","date"=>"2026-08-04","featured_media"=>"media/a.jpg","media_gallery"=>["media/a.jpg","media/b.jpg","media/c.jpg","media/d.jpg","media/e.jpg"]],""); '
    . '$page=bms_parse_markdown_string($raw); echo json_encode([$page["featured_media"],$page["media_gallery"]]);';
$galleryProbeCommand = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($galleryProbeCode) . ' 2>/dev/null';
$galleryProbe = json_decode(trim((string)shell_exec($galleryProbeCommand)), true);
if (!is_array($galleryProbe) || ($galleryProbe[0] ?? '') !== 'media/a.jpg' || count((array)($galleryProbe[1] ?? [])) !== 4 || (($galleryProbe[1][3] ?? '') !== 'media/d.jpg')) {
    bm_smoke_fail($failures, 'Gallery front matter must preserve order, keep the first image featured, and cap galleries at four.');
}

foreach (['assets/stream.js', 'assets/style.css'] as $assetPath) {
    parse_str((string)parse_url(bms_asset_url($assetPath), PHP_URL_QUERY), $assetQuery);
    if (($assetQuery['v'] ?? '') !== bms_version()
        || ($assetQuery['h'] ?? '') !== substr(hash_file('sha256', $root . '/' . $assetPath), 0, 16)) {
        bm_smoke_fail($failures, 'Core asset URLs must distinguish exact content without changing release identity.');
    }
}
parse_str((string)parse_url(bms_asset_url('assets/not-present.js'), PHP_URL_QUERY), $missingAssetQuery);
if (isset($missingAssetQuery['h'])) {
    bm_smoke_fail($failures, 'Missing assets must not receive a fabricated fingerprint.');
}

// The upgrader installs and updates only package-managed files. Outside the
// managed folders, bms_package_managed_files() names them: each file at the
// root and directly in _bonumark_stream/ that a package holds must be on it,
// or upgrades would leave the file out, and each file on it must be one the
// package holds. An upgrade decides with the list of the version it starts
// from, so scripts/release/upgrade-from.php checks a new root file reaches
// an upgraded site.
require_once $root . '/_bonumark_stream/app/functions.php';
$packagedFiles = [];
foreach (bm_smoke_files($root, true) as $packagedPath) {
    $packagedRelative = bm_smoke_relative($root, $packagedPath);
    if (!bm_smoke_is_repository_only($packagedRelative)) {
        $packagedFiles[$packagedRelative] = true;
    }
}
foreach (array_keys($packagedFiles) as $packagedRelative) {
    $packagedRelative = (string)$packagedRelative;
    $atRoot = !str_contains($packagedRelative, '/') || (str_starts_with($packagedRelative, '_bonumark_stream/') && substr_count($packagedRelative, '/') === 1);
    if ($atRoot && !bms_package_managed_software_path($packagedRelative)) {
        bm_smoke_fail($failures, 'A release package holds ' . $packagedRelative . ', which bms_package_managed_files() does not name, so upgrades would not install it.');
    }
}
foreach (array_keys(bms_package_managed_files()) as $managedRelative) {
    if (!isset($packagedFiles[$managedRelative])) {
        bm_smoke_fail($failures, 'bms_package_managed_files() names ' . $managedRelative . ', which this tree does not hold.');
    }
}

// A server rules file missing from a site is installed from the release's
// copy in _bonumark_stream/app/server-rules/, so bms_server_rules_files()
// names every .htaccess file a package holds, and each copy is byte-identical.
require_once $root . '/_bonumark_stream/app/server-rules.php';
$serverRules = bms_server_rules_files();
$packagedRules = array_values(array_filter(array_map('strval', array_keys($packagedFiles)), static fn(string $relative): bool => basename($relative) === '.htaccess'));
sort($packagedRules);
$listedRules = array_keys($serverRules);
sort($listedRules);
if ($packagedRules !== $listedRules) {
    bm_smoke_fail($failures, 'bms_server_rules_files() must name exactly the .htaccess files a release package holds. Package: ' . implode(', ', $packagedRules) . '. Listed: ' . implode(', ', $listedRules) . '.');
}
foreach ($serverRules as $rulesRelative => $rulesCopy) {
    $copyPath = $root . '/_bonumark_stream/app/server-rules/' . $rulesCopy;
    if (!is_file($root . '/' . $rulesRelative) || !is_file($copyPath) || !hash_equals((string)hash_file('sha256', $root . '/' . $rulesRelative), (string)hash_file('sha256', $copyPath))) {
        bm_smoke_fail($failures, '_bonumark_stream/app/server-rules/' . $rulesCopy . ' must be a byte-identical copy of ' . $rulesRelative . '.');
    }
}
$rulesCopies = array_map('basename', array_filter(glob($root . '/_bonumark_stream/app/server-rules/*') ?: [], 'is_file'));
sort($rulesCopies);
$namedCopies = array_values($serverRules);
sort($namedCopies);
if ($rulesCopies !== $namedCopies) {
    bm_smoke_fail($failures, '_bonumark_stream/app/server-rules/ must hold only the copies bms_server_rules_files() names.');
}
// The main .htaccess of each earlier release tells an owner's own lines from
// the rules, so each copy is one a release shipped, by its SHA-256, and this
// release's is not among them.
$earlierRootRules = [
    '0.5.0' => 'e5efd8402756d464195a5c554fa7331e08082cd49efd5ec17d9d2922a8fa3ee1',
    '0.5.30' => '4bee5e25872b9f991e0ac99f07b7063ac27f650d4243becb569d50c6e621cd47',
    '0.7.2' => 'ed6dddb01096699e09af5adb76fc8495c5697f66fe6b635f2ef9dab69d5fd57c',
    '0.8.0' => 'bd0fde8860ea4680964de207975b7da825a5ae92657868bdea77eee612a98a4e',
    '0.8.6' => 'ca6a8b3e2d2061ab8833bd308fdd6ac26c07bb256f15a393406505d79a09fe82',
];
if (array_map(static fn(string $copy): string => hash('sha256', $copy), bms_server_rules_earlier_root_copies()) !== $earlierRootRules) {
    bm_smoke_fail($failures, '_bonumark_stream/app/server-rules/earlier/ must hold the main .htaccess of each earlier release, byte for byte, and nothing else.');
}
// A file this release ships is not on the list of those it dropped, which an
// upgrade removes, and each file on that list is where upgrades may remove one.
require_once $root . '/_bonumark_stream/app/release-files.php';
$retiredFiles = bms_release_retired_files();
$wronglyRetired = array_values(array_filter($retiredFiles, static fn(string $relative): bool => isset($packagedFiles[$relative]) || !bms_release_software_path($relative)));
if ($wronglyRetired !== [] || $retiredFiles !== array_values(array_unique($retiredFiles))) {
    bm_smoke_fail($failures, 'bms_release_retired_files() names a file a release package holds, or one no upgrade may remove: ' . implode(', ', $wronglyRetired));
}
// Until the next build makes it again, the manifest is the last build's: a
// file it lists and a package no longer holds was dropped since, and where
// the main .htaccess has changed since, that build's is an earlier copy.
$lastBuild = bms_release_manifest_files($root . '/_bonumark_stream/RELEASE-MANIFEST.json');
if (isset($lastBuild['.htaccess']) && !in_array($lastBuild['.htaccess'], [...array_values($earlierRootRules), (string)hash_file('sha256', $root . '/.htaccess')], true)) {
    bm_smoke_fail($failures, 'The main .htaccess changed since the last build, so that build\'s copy goes into _bonumark_stream/app/server-rules/earlier/.');
}
$dropped = array_values(array_filter(array_keys($lastBuild), static fn(string $relative): bool => !isset($packagedFiles[$relative]) && bms_release_software_path($relative) && !in_array($relative, $retiredFiles, true)));
if ($dropped !== []) {
    bm_smoke_fail($failures, 'bms_release_retired_files() must name each file the last build shipped and a release package no longer holds, so upgrades remove it: ' . implode(', ', $dropped));
}
$notUpgraded = array_values(array_filter(array_map('strval', array_keys($packagedFiles)), static fn(string $relative): bool => bms_package_managed_software_path($relative) && $relative !== 'media/.htaccess' && !bms_release_software_path($relative)));
if ($notUpgraded !== []) {
    bm_smoke_fail($failures, 'bms_release_software_path() leaves out files a release package holds, so upgrades would not install them: ' . implode(', ', $notUpgraded));
}

// A root file the upgrader of an earlier version does not install, such as
// NOTICE, is installed when the upgrade finishes, from the release's copy in
// _bonumark_stream/app/root-files/: each one bms_upgrade_late_root_files()
// names is a package-managed root file with a byte-identical copy there,
// and the folder holds only those copies.
require_once $root . '/_bonumark_stream/app/upgrader.php';
$lateRootFiles = bms_upgrade_late_root_files();
foreach ($lateRootFiles as $lateRelative => $lateCopy) {
    $copyPath = $root . '/_bonumark_stream/app/root-files/' . $lateCopy;
    if (str_contains($lateRelative, '/') || !isset($packagedFiles[$lateRelative]) || !isset(bms_package_managed_files()[$lateRelative])) {
        bm_smoke_fail($failures, 'bms_upgrade_late_root_files() names ' . $lateRelative . ', which is not a package-managed file at the root of a release package.');
    } elseif (!is_file($copyPath) || !hash_equals((string)hash_file('sha256', $root . '/' . $lateRelative), (string)hash_file('sha256', $copyPath))) {
        bm_smoke_fail($failures, '_bonumark_stream/app/root-files/' . $lateCopy . ' must be a byte-identical copy of ' . $lateRelative . '.');
    }
}
$lateCopies = array_map('basename', glob($root . '/_bonumark_stream/app/root-files/*') ?: []);
sort($lateCopies);
$namedLateCopies = array_values($lateRootFiles);
sort($namedLateCopies);
if ($lateCopies !== $namedLateCopies) {
    bm_smoke_fail($failures, '_bonumark_stream/app/root-files/ must hold only the copies bms_upgrade_late_root_files() names.');
}

if ($failures !== []) {
    fwrite(STDERR, "Bonumark smoke test failed:\n");
    foreach ($failures as $failure) {
        fwrite(STDERR, '- ' . $failure . "\n");
    }
    exit(1);
}

echo 'Bonumark smoke test passed for version ' . $rootVersion . PHP_EOL;
