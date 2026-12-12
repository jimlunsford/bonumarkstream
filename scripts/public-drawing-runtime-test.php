<?php
/**
 * What the public pages draw: regression test (Work 65C).
 *
 * On a public-tour site (scripts/fixtures/public-tour.php), signed out, in
 * Chrome at 1440 x 900 and 390 x 844 (scripts/public-drawing-browser-test.cjs):
 *
 * - A code block in a Stream Post, on Home and on the post's own page, draws
 *   its lines with no box around each one, as a code block in a Page does,
 *   while inline code keeps its box.
 * - Home's pinned card draws its border in the theme's accent line color,
 *   and the card after it in the line color: each side's color, and the
 *   pixel Chrome drew on the top border, which is that color laid over what
 *   Chrome draws there without the border.
 *
 * BMS_PUBLIC_DRAWING_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Needs Chrome and the
 * playwright-core module (NODE_PATH). Requires BMS_DB_HOST, BMS_DB_NAME,
 * BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only random bms_t*
 * tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/public-tour.php';
bts_require_database();

$source = (string)getenv('BMS_PUBLIC_DRAWING_TEST_SOURCE') ?: dirname(__DIR__);

/** A CSS rgb() or rgba() color as [red, green, blue, alpha]; null for any other value. */
function drawing_color(string $css): ?array
{
    if (preg_match('/^rgba?\((\d+), (\d+), (\d+)(?:, ([\d.]+))?\)$/', $css, $match) !== 1) {
        return null;
    }
    return [(int)$match[1], (int)$match[2], (int)$match[3], isset($match[4]) ? (float)$match[4] : 1.0];
}

/**
 * Whether the pixel Chrome drew on a card's top border, $card['drawn'], is
 * the border's color laid over the pixel drawn there without the border,
 * $card['under'], within 3 in each channel.
 */
function drawing_border_drawn(array $card): bool
{
    $color = drawing_color((string)($card['colors'][0] ?? ''));
    $drawn = $card['drawn'] ?? null;
    $under = $card['under'] ?? null;
    if ($color === null || !is_array($drawn) || !is_array($under) || count($drawn) !== 3 || count($under) !== 3) {
        return false;
    }
    foreach ([0, 1, 2] as $channel) {
        if (abs($drawn[$channel] - ($color[3] * $color[$channel] + (1 - $color[3]) * $under[$channel])) > 3) {
            return false;
        }
    }
    return true;
}

bts_section('Public pages in Chrome', static function () use ($source): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core for the public pages (set NODE_PATH)')) {
        return;
    }
    $site = bpt_site('public', $source);
    $report = sys_get_temp_dir() . '/bms-public-drawing-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $status = bts_command(['node', __DIR__ . '/public-drawing-browser-test.cjs', bts_site($site)['base'], $report], $report . '/browser.log')['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [], 'Chrome drew the public pages')) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }

    $unboxed = ['border' => ['0px', '0px', '0px', '0px'], 'padding' => ['0px', '0px', '0px', '0px'], 'background' => 'rgba(0, 0, 0, 0)'];
    foreach (['desktop' => '1440 x 900', 'phone' => '390 x 844'] as $size => $label) {
        $code = (array)($result[$size]['code'] ?? []);
        foreach (['home' => 'on Home', 'post' => 'on its own page'] as $where => $place) {
            $block = $code[$where]['block'] ?? null;
            $inline = (array)($code[$where]['inline'] ?? []);
            bts_check($block === $unboxed && ($code['page']['block'] ?? null) === $unboxed,
                'At ' . $label . ', a code block in a Stream Post ' . $place . ' draws no box around each line, as a code block in a Page does (' . bts_show([$block, $code['page']['block'] ?? null]) . ')');
            bts_check(($inline['border'] ?? null) === ['1px', '1px', '1px', '1px'] && ($inline['background'] ?? $unboxed['background']) !== $unboxed['background'],
                'At ' . $label . ', inline code in a Stream Post ' . $place . ' keeps its box (' . bts_show($inline) . ')');
        }

        $tokens = (array)($result[$size]['tokens'] ?? []);
        $accent = (string)($tokens['--ledger-accent-line'] ?? '');
        $line = (string)($tokens['--ledger-line'] ?? '');
        $pinned = (array)($result[$size]['pinned']['pinned'] ?? []);
        $next = (array)($result[$size]['pinned']['next'] ?? []);
        bts_check(drawing_color($accent) !== null && $accent !== $line && ($pinned['colors'] ?? null) === array_fill(0, 4, $accent) && ($next['colors'] ?? null) === array_fill(0, 4, $line),
            'At ' . $label . ", Home's pinned card has a border in the accent line color on every side, and the card after it in the line color (" . bts_show(['accent line' => $accent, 'line' => $line, 'pinned' => $pinned['colors'] ?? null, 'next' => $next['colors'] ?? null]) . ')');
        bts_check(drawing_border_drawn($pinned) && drawing_border_drawn($next) && ($pinned['colors'][0] ?? '') === $accent,
            'At ' . $label . ", Chrome draws the pinned card's top border in the accent line color, and the next card's in the line color (drawn " . bts_show($pinned['drawn'] ?? null) . ' over ' . bts_show($pinned['under'] ?? null) . ', and ' . bts_show($next['drawn'] ?? null) . ' over ' . bts_show($next['under'] ?? null) . ')');
    }

    $errors = (array)($result['errors'] ?? []);
    bts_check($errors === [], 'Chrome reports no script error or failed step on the public pages' . ($errors === [] ? '' : ': ' . implode(' | ', array_slice($errors, 0, 5))));
    bts_remove_tree($report);
    bts_site_stop($site);
});

bts_finish('Public drawing test');
