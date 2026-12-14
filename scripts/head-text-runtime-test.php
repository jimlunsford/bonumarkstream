<?php
/**
 * Text in the page head, as written (Work 66C).
 *
 * The public head put each page's title, and its Profile details, in place
 * with preg_replace(), which reads $0, $1, \1 and the like in its
 * replacement as parts of the match. A search for "cats $0 dogs" put the
 * whole <title> element inside the title, a post titled "Save $10" lost
 * "$10", and a backslash in a Profile's details broke its structured data.
 * The text now goes in as it is. In a disposable install, for text with $0,
 * $1, $10, ${1}, \0, \1 and a backslash:
 *
 * - a search: the <title>, og:title and twitter:title;
 * - a published Stream Post's title: the same;
 * - a Profile's name, headline and About text: the <title>, og:title,
 *   description, author, and the structured data, which must still parse;
 * - the site name, as the installed app's name.
 *
 * Each head has one <title> and one </head>. Search results, with a match
 * or none, carry one noindex,follow robots tag; the search page without a
 * query has none (Work 66D).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$text = 'cats $0 dogs $1 and $10, ${1} \\0 \\1 \\ end';
$siteName = 'Head $1 Fixture \\0';
$site = bts_site_start([
    'config' => ['site_name' => $siteName, 'site_tagline' => 'Head text', 'pwa_enabled' => '1'],
]);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');

bts_run($site, <<<'PHP'
$owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
bms_upsert_database_content(['slug' => 'priced-post', 'title' => 'Save $10 today, ${1} \0 \1 \\ off', 'description' => 'A post with $1 in its title.', 'body' => 'Save $10 today, ${1} \0 \1 \\ off', 'date' => '2026-03-01'], 'published', 'priced-post.md', $owner);
$pdo->prepare('UPDATE `' . $prefix . 'users` SET display_name = ? WHERE id = ?')->execute(['Robin $0 \1 ${1}', $owner]);
bms_profile_identity_save($owner, ['headline' => 'Maker of $10 things', 'about_markdown' => 'About $2 and C:\path\to\file.'], ['headline', 'about_markdown']);
bts_out(['owner' => $owner]);
PHP);

/** The head of $html, or '' when it has none. */
$head = static function (string $html): string {
    return preg_match('#<head\b[^>]*>(.*?)</head>#is', $html, $match) === 1 ? (string)$match[1] : '';
};
/** The text of each element or attribute in $head that $pattern's first group matches, decoded. */
$values = static function (string $head, string $pattern): array {
    preg_match_all($pattern, $head, $matches);
    return array_map(static fn(string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches[1] ?? []);
};
$meta = static fn(string $head, string $attribute, string $name): array => $values($head, '#<meta\s+' . $attribute . '="' . preg_quote($name, '#') . '"\s+content="([^"]*)"#i');
/** Check that $html has one head, with one <title>, and return the head. */
$oneHead = static function (string $label, array $response) use ($head): string {
    $html = (string)$response['body'];
    $inside = $head($html);
    bts_check($response['status'] === 200 && $inside !== '' && substr_count(strtolower($html), '</head>') === 1 && preg_match_all('#<title\b#i', $inside) === 1,
        $label . ': HTTP 200, with one </head> and one <title> in the head (HTTP ' . $response['status'] . ', ' . substr_count(strtolower($html), '</head>') . ' </head>, ' . preg_match_all('#<title\b#i', $inside) . ' <title>)');
    return $inside;
};

bts_section('A search shows its words as typed', static function () use ($site, $text, $oneHead, $values, $meta): void {
    $cookies = [];
    $inside = $oneHead('A search', bts_request($site, '/search.php?q=' . rawurlencode($text), $cookies));
    // The document title is shortened to fit; the social titles are not.
    $title = $values($inside, '#<title>(.*?)</title>#is');
    bts_check(count($title) === 1 && str_starts_with($title[0], 'Search results for cats $0 dogs $1 and $10'), 'The <title> holds the search as typed (' . json_encode($title) . ')');
    foreach ([['property', 'og:title'], ['name', 'twitter:title']] as [$attribute, $name]) {
        $found = $meta($inside, $attribute, $name);
        bts_check(count($found) === 1 && str_contains($found[0], $text), $name . ' holds the search as typed (' . json_encode($found) . ')');
    }
});

// Work 66D: search results are not for search engines to index. The search
// page without a query has no robots tag, as before.
bts_section('Search results are not indexed', static function () use ($site, $oneHead, $meta): void {
    $cookies = [];
    foreach (['/search.php?q=Save' => 'A search with a result', '/search.php?q=' . rawurlencode('no such words here') => 'A search with none', '/search.php?q=Save&page=2' => 'A later page of a search'] as $path => $label) {
        $robots = $meta($oneHead($label, bts_request($site, $path, $cookies)), 'name', 'robots');
        bts_check($robots === ['noindex,follow'], $label . ' carries one noindex,follow robots tag (' . json_encode($robots) . ')');
    }
    $robots = $meta($oneHead('The search page', bts_request($site, '/search.php', $cookies)), 'name', 'robots');
    bts_check($robots === [], 'The search page without a query has no robots tag (' . json_encode($robots) . ')');
});

bts_section('A post title keeps its $ and \\ characters', static function () use ($site, $oneHead, $values, $meta): void {
    $cookies = [];
    $expected = 'Save $10 today, ${1} \\0 \\1 \\ off';
    $inside = $oneHead('A published post', bts_request($site, '/stream/priced-post/', $cookies));
    $title = $values($inside, '#<title>(.*?)</title>#is');
    bts_check(count($title) === 1 && str_starts_with($title[0], $expected), 'The <title> holds the post title as written (' . json_encode($title) . ')');
    foreach ([['property', 'og:title'], ['name', 'twitter:title']] as [$attribute, $name]) {
        $found = $meta($inside, $attribute, $name);
        bts_check(count($found) === 1 && str_starts_with($found[0], $expected), $name . ' holds the post title as written (' . json_encode($found) . ')');
    }
});

bts_section('A Profile\'s details keep their $ and \\ characters', static function () use ($site, $oneHead, $values, $meta): void {
    $cookies = [];
    $name = 'Robin $0 \\1 ${1}';
    $inside = $oneHead('The owner\'s Profile', bts_request($site, '/profile/owner', $cookies));
    $title = $values($inside, '#<title>(.*?)</title>#is');
    bts_check(count($title) === 1 && str_starts_with($title[0], $name), 'The <title> holds the Profile name as written (' . json_encode($title) . ')');
    $ogTitle = $meta($inside, 'property', 'og:title');
    bts_check(count($ogTitle) === 1 && str_starts_with($ogTitle[0], $name) && str_contains($ogTitle[0], 'Maker of $10 things'), 'og:title holds the name and headline as written (' . json_encode($ogTitle) . ')');
    $author = $meta($inside, 'name', 'author');
    bts_check($author === [$name], 'The author is the name as written (' . json_encode($author) . ')');
    $description = $meta($inside, 'name', 'description');
    bts_check($description === ['About $2 and C:\\path\\to\\file.'], 'The description is the About text as written (' . json_encode($description) . ')');
    $data = [];
    if (preg_match('#<script type="application/ld\+json" data-bonumark-profile-metadata>(.*?)</script>#is', $inside, $match) === 1) {
        $data = json_decode($match[1], true);
    }
    $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
    bts_check(is_array($data) && $data !== [] && str_contains($encoded, '"' . str_replace('\\', '\\\\', $name) . '"') && str_contains($encoded, 'C:\\\\path\\\\to\\\\file'),
        'The structured data parses and holds the name and About text as written (' . substr($encoded, 0, 300) . ')');
});

bts_section('The site name keeps its $ and \\ characters as the app name', static function () use ($site, $siteName, $oneHead, $meta): void {
    $cookies = [];
    $inside = $oneHead('Home', bts_request($site, '/', $cookies));
    foreach (['application-name', 'apple-mobile-web-app-title'] as $name) {
        $found = $meta($inside, 'name', $name);
        bts_check($found === [$siteName], $name . ' is the site name as written (' . json_encode($found) . ')');
    }
});

bts_finish('Head text test');
