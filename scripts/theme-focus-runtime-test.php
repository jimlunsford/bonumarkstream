<?php
/**
 * Theme focus test (Work 66D): Midnight Ledger's keyboard focus outline.
 *
 * The public tour (scripts/fixtures/public-tour.php, and
 * scripts/public-tour-browser.cjs in its focus mode) opens the public pages
 * of a disposable install in each of its configurations, at 1440 x 900 and
 * 390 x 844, signed out, as a commenter and as the owner, with the phone
 * menu, the composer's panels, a post's menu and quick edit open, and
 * focuses every control Tab can reach, as the keyboard does. With Midnight
 * Ledger active:
 *
 * - every control matches :focus-visible and draws a 2px solid outline in
 *   the accent of its configuration: Copper in public, closed and
 *   following, Indigo and Forest in theirs;
 * - a control that is hidden shows its focus on its label, as the
 *   composer's file field does on its Attach button;
 * - the composer's textarea is among them;
 * - once for each kind of control at each size, the outline is measured in
 *   a screenshot (scripts/public-tour-browser.cjs, measureFocus): it is
 *   drawn at nine in ten or more of the points measured along it, so no
 *   other element covers it and nothing clips it, and at the median drawn
 *   point it reaches 3:1 or more against the pixels just outside and just
 *   inside it.
 *
 * BMS_THEME_FOCUS_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. BMS_THEME_FOCUS_REPORT
 * optionally names a directory to keep the browser logs, the results, and
 * focus.json, which lists each kind of control with its contrasts. Requires
 * Chrome and the playwright-core module (NODE_PATH), and BMS_DB_* with
 * BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/public-tour.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_THEME_FOCUS_TEST_SOURCE') ?: dirname(__DIR__), '/');
$keepReport = (string)getenv('BMS_THEME_FOCUS_REPORT') !== '';
$report = rtrim($keepReport ? (string)getenv('BMS_THEME_FOCUS_REPORT') : sys_get_temp_dir() . '/bms-theme-focus-' . bin2hex(random_bytes(4)), '/');
@mkdir($report, 0700, true);

if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
    bts_finish('Theme focus test');
}

// Midnight Ledger's accents (theme.css): Copper is the default.
$accents = ['copper' => 'rgb(208, 138, 82)', 'indigo' => 'rgb(141, 162, 255)', 'forest' => 'rgb(116, 181, 138)'];
$accentOf = static fn(string $configuration): string => in_array($configuration, ['indigo', 'forest'], true) ? $configuration : 'copper';

$summary = [];
foreach (bpt_tour_all($source, $report, ['focus' => true]) as $configuration => $result) {
    $accent = $accentOf($configuration);
    $color = $accents[$accent];
    if (!bts_check(is_array($result) && $result['missing'] === [], 'Chrome toured the ' . $configuration . ' configuration'
        . (is_array($result) ? ' (' . count($result['states']) . ' states' . ($result['missing'] === [] ? '' : ', missing ' . implode(', ', $result['missing'])) . ')' : ''))) {
        continue;
    }

    $controls = 0;
    $unfocused = [];
    $notVisible = [];
    $wrong = [];
    $composer = false;
    foreach ((array)$result['focus'] as $state => $list) {
        foreach ((array)$list as $control) {
            $controls++;
            $where = $state . ': ' . (string)($control['label'] ?? '');
            if (empty($control['focused'])) {
                $unfocused[] = $where;
                continue;
            }
            if (empty($control['visible'])) {
                $notVisible[] = $where;
            }
            if (($control['shown'] ?? '') === 'hidden') {
                $wrong[] = $where . ' (hidden, and no label shows its focus)';
            }
            $outline = (array)($control['outline'] ?? []);
            if (($outline['style'] ?? '') !== 'solid' || ($outline['width'] ?? '') !== '2px' || ($outline['color'] ?? '') !== $color) {
                $wrong[] = $where . ' (' . ($outline['style'] ?? '?') . ' ' . ($outline['width'] ?? '?') . ' ' . ($outline['color'] ?? '?') . ')';
            }
            if (str_starts_with((string)($control['key'] ?? ''), 'textarea.stream-compose-textarea')
                && ($outline['style'] ?? '') === 'solid' && ($outline['color'] ?? '') === $color) {
                $composer = true;
            }
        }
    }
    bts_check($controls > 0 && $unfocused === [], 'Midnight Ledger, ' . $configuration . ': every control Tab reaches takes focus (' . $controls . ' controls in '
        . count((array)$result['focus']) . ' states' . ($unfocused === [] ? '' : '; not focused: ' . implode('; ', array_slice($unfocused, 0, 5))) . ')');
    bts_check($controls > 0 && $notVisible === [], 'Midnight Ledger, ' . $configuration . ': every control focused from the keyboard matches :focus-visible ('
        . count($notVisible) . ($notVisible === [] ? '' : ': ' . implode('; ', array_slice($notVisible, 0, 5))) . ')');
    bts_check($controls > 0 && $wrong === [], 'Midnight Ledger, ' . $configuration . ': every focused control draws a 2px solid outline in the ' . ucfirst($accent) . ' accent, ' . $color . ' ('
        . count($wrong) . ' do not' . ($wrong === [] ? '' : ', such as ' . implode('; ', array_slice($wrong, 0, 6))) . ')');
    if (in_array($configuration, ['public', 'indigo', 'forest'], true)) {
        bts_check($composer, 'Midnight Ledger, ' . $configuration . ': the composer\'s textarea draws the outline');
    }

    $measured = (array)$result['focusPixels'];
    $faint = [];
    $lowest = null;
    foreach ($measured as $kind => $pixels) {
        $samples = (int)($pixels['samples'] ?? 0);
        $drawn = (int)($pixels['drawn'] ?? 0);
        $ratio = (float)($pixels['contrast'] ?? 0);
        if ($samples < 1 || $drawn * 10 < $samples * 9 || $ratio < 3.0) {
            $faint[] = $kind . ' in ' . ($pixels['state'] ?? '?') . ' (drawn at ' . $drawn . ' of ' . $samples . ' points, ' . ($pixels['contrast'] ?? '?') . ':1)';
        }
        if ($drawn > 0 && ($lowest === null || $ratio < $lowest['contrast'])) {
            $lowest = ['contrast' => $ratio, 'kind' => $kind, 'state' => $pixels['state'] ?? '', 'outside' => $pixels['outside'] ?? '', 'inside' => $pixels['inside'] ?? ''];
        }
    }
    bts_check(count($measured) > 0 && $faint === [], 'Midnight Ledger, ' . $configuration . ': measured in screenshots, the outline is drawn and reaches 3:1 against the pixels beside it ('
        . count($measured) . ' kinds of control' . ($lowest === null ? '' : ', lowest ' . number_format($lowest['contrast'], 2) . ':1, ' . $lowest['kind']) . ($faint === [] ? '' : '; failing: ' . implode('; ', array_slice($faint, 0, 6))) . ')');
    $summary[$configuration] = ['accent' => $accent, 'color' => $color, 'controls' => $controls, 'kinds' => count($measured), 'lowest' => $lowest, 'measured' => $measured];
}
file_put_contents($report . '/focus.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Theme focus test');
