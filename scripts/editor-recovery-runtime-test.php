<?php
/**
 * Editor recovery test (Work 59E, M17).
 *
 * v0.8.7's full Admin editor rewrote a post's whole Markdown on every save:
 * nested lists made flat, ordered lists numbered from 1, titles and code
 * languages dropped, hard-wrapped lines joined, list items split at their
 * links, and more. Admin → System → Editor Recovery lists the blocks of a
 * Stream Post or Page that are v0.8.7's rewrite of a block in an earlier
 * revision, with that block, and puts one back only when the owner asks.
 *
 * In a disposable install, with Stream Posts whose current Markdown is what
 * v0.8.7 stored (scripts/fixtures/editor-recovery-v087.json, written by
 * scripts/editor-recovery-differential-test.php from v0.8.7's own editor and
 * save, run in Chrome) and whose revisions hold the text before each save,
 * as v0.8.7 recorded it:
 *
 * - every kind of rewrite in the corpus is listed as found, with the block as
 *   it is now and as the revision had it, the revision, and what changed; so
 *   is a post saved from Markdown mode, saved twice, saved again unchanged, a
 *   draft, a scheduled post whose revision has no post id, and a revision
 *   kept as a file, and a Page, from a revision it kept since Pages keep
 *   revisions (Work 65E); a post the owner only edited (also one whose figure
 *   was deleted with the paragraph next to it edited), a post without
 *   revisions and a post in Trash are not listed, and the screen says a Page
 *   edited before Pages kept revisions has none; what v0.8.7 would have made
 *   of a text is the owner's own edit in a save made after the upgrade, and
 *   not listed, while a block it rewrote before is still found through one;
 * - a block the owner also edited, after v0.8.7 rewrote it or in the save
 *   that rewrote it, is unsure, with Compare Revision and no Restore, also
 *   when it is the only one in its post, and, when another save rewrote it
 *   again, with the text before the first save as its original; so is a
 *   block that cannot be lined up with one earlier block: one that two
 *   different earlier blocks could be, and one the owner moved, also where a
 *   longer block moved past several of them, with new or edited text among
 *   them (Work 93), which leaves the others found; and so is a
 *   block whose Restore could undo the owner's own change: a # link the
 *   owner later gave another address, and an imported figure deleted in a
 *   save that shows no other sign of v0.8.7;
 * - Restore of one block, and of every block of a post, writes back exactly
 *   those blocks, keeps the version before as a revision, and changes no
 *   other byte or field; restoring every found block of each post gives back
 *   the text v0.8.7 was given, and nothing restored is listed again, also
 *   where the blocks were rewritten in two saves, or the first goes in where
 *   the next one begins; a numbered list with bullets under its items comes
 *   back nested; a block edited after it was restored is not listed either,
 *   and one whose restore was taken back is offered again;
 * - a Page's block is restored the same way, and the version before is kept
 *   as a revision of the Page;
 * - a request without a valid token, a form for a post that changed after
 *   the page loaded, and a request for an unsure block change nothing; an
 *   edit saved after Restore's checks, as its write begins, is kept: Restore
 *   writes nothing, keeps no revision, and says the post changed;
 * - posts saved by the editor of v0.5.0 to v0.8.5
 *   (scripts/fixtures/editor-recovery-v085.json, written the same way from
 *   v0.8.5's own editor and save, which v0.5.0 and v0.5.42 store too), from
 *   Visual mode, from Markdown mode and twice, are listed as found, from the
 *   revision before the first of those saves, and restoring each gives back
 *   the text that editor was given;
 * - Link Recovery and Editor Recovery agree after a restore on either: a
 *   block restored here gets its links' addresses back and neither screen
 *   lists those links; an address Link Recovery put back is kept, and the
 *   block is still found;
 * - a restore of a post followers have sends them an Update;
 * - a post with 500 revisions is read back to the oldest; one with more
 *   revisions, or more revision text, than are read for one post is listed
 *   with a note that its older revisions were not compared and a link to
 *   them, found blocks or not, as is a post with a revision the port cannot
 *   read; a post of about 4,000 lines, too long to line up line by line, has
 *   its rewritten block found, and Restore puts back exactly that block;
 * - a site without rewritten blocks says so, with no Restore label, as Link
 *   Recovery does when no link points at #;
 * - the screen's opening sentence, its explanation of Rewritten blocks, and
 *   the Recovery entry of Admin → System name the editor of v0.5.0 to v0.8.7
 *   (Work 59F, L59); so do the reasons an edited or a deleted block is not
 *   restored, the notes beside a post whose older revisions were not
 *   compared, what the screen says when it finds nothing, and Recovery →
 *   Links' note on the Editor view, and the note under the opening sentence
 *   no longer repeats which saves are listed (L59, follow-up);
 * - with about 15,000 posts at memory_limit=128M, the first, next and last
 *   pages, and a page of 400 posts without results, answer 200 and stay well
 *   below the limit.
 *
 * BMS_EDITOR_RECOVERY_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit.
 * BMS_EDITOR_RECOVERY_LARGE_POSTS sets the size of the large archive (15,000
 * by default). Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/editor-recovery-documents.php';
bts_require_database();

$source = (string)getenv('BMS_EDITOR_RECOVERY_TEST_SOURCE') ?: dirname(__DIR__);
$largeCount = max(2000, (int)(getenv('BMS_EDITOR_RECOVERY_LARGE_POSTS') ?: 15000));
const EDITOR_RECOVERY_MEMORY_CEILING = 48 * 1024 * 1024;
const EDITOR_RECOVERY_FIXTURE = __DIR__ . '/fixtures/editor-recovery-v087.json';
const EDITOR_RECOVERY_FIXTURE_V085 = __DIR__ . '/fixtures/editor-recovery-v085.json';

/** What a build stored for each document of a fixture, for the site at $base: name => original, markdown, visual, visual-twice. */
function editor_recovery_fixture(string $file, string $base): array
{
    $fixture = json_decode((string)file_get_contents($file), true);
    $items = [];
    foreach ((array)($fixture['items'] ?? []) as $name => $texts) {
        $items[$name] = array_map(static fn(string $text): string => str_replace('{base}', $base, $text), $texts);
    }
    return $items;
}

/** What v0.8.7 stored for each corpus document, for the site at $base. */
function editor_recovery_v087(string $base): array
{
    return editor_recovery_fixture(EDITOR_RECOVERY_FIXTURE, $base);
}

/** What v0.8.5 stored, as v0.5.0 to v0.8.5 all do, for each document of edr_corpus_v085(), for the site at $base. */
function editor_recovery_v085(string $base): array
{
    return editor_recovery_fixture(EDITOR_RECOVERY_FIXTURE_V085, $base);
}

/** The title of a corpus document's post. */
function editor_recovery_title(string $name): string
{
    return ucfirst(str_replace('-', ' ', $name));
}

/** $text with $from replaced by $to, which must occur exactly once. */
function editor_recovery_replace(string $text, string $from, string $to): string
{
    if (substr_count($text, $from) !== 1) {
        throw new RuntimeException('The fixture holds ' . substr_count($text, $from) . ' copies of ' . json_encode($from) . '.');
    }
    return str_replace($from, $to, $text);
}

/**
 * For each corpus document saved from Visual mode, the blocks the screen
 * finds, each as the words What changed must include; [] when nothing is
 * listed.
 */
function editor_recovery_expected(): array
{
    return [
        'nested-list' => [['Nesting']],
        'ordered-start' => [['Numbering']],
        'link-title' => [['Titles']],
        'image-title' => [['Titles']],
        'code-language' => [['Code language']],
        'hard-wrap' => [['Line breaks']],
        'list-links' => [['List items split']],
        'strong-underscore' => [['Emphasis']],
        'image-alt' => [['Alt text']],
        'linked-image' => [['Linked image']],
        'hash-links' => [['Link addresses']],
        'hash-and-title' => [['Nesting', 'Titles', 'Link addresses', 'List items split']],
        'nested-and-title' => [['Nesting'], ['Titles']],
        'figure-dropped' => [['Image removed']],
        'two-same-lists' => [['Nesting'], ['Nesting', 'Bullets and rules']],
        'list-above-paragraphs' => [['Nesting']],
        'code-indent' => [['Code indentation']],
        'table' => [['Table alignment']],
        'blockquote' => [['Line breaks']],
        'autolink' => [['Web addresses linked']],
        'html-image' => [['HTML image']],
        'emphasis-leak' => [['Emphasis']],
        'emphasis-stray' => [['Emphasis']],
        'entities' => [['Spaces and characters']],
        'escaped' => [],
        'hr' => [['Bullets and rules']],
        'headings' => [],
        'audio-video' => [['Link text']],
        'code-dollar' => [['Code']],
        'nbsp' => [['Spaces and characters']],
        'unicode' => [],
        'figure' => [['HTML image']],
        'ampersand-url' => [['Link addresses']],
        'line-break' => [['Line breaks']],
        'bullets' => [['Bullets and rules']],
        'hashtag' => [],
        'missing-image' => [],
        'external-image' => [],
        'old-upload' => [['Image addresses']],
        'relative-image' => [['Image addresses']],
        'site-image' => [['Image addresses']],
        'unclosed-fence' => [['Code language']],
        // Blank lines added between blocks only: the post reads the same.
        'tight-blocks' => [],
    ];
}

/**
 * The posts: slug => title, status, type, body (the current Markdown as
 * v0.8.7 left it), and revisions, oldest first, each with a body and status,
 * post_id null for a revision recorded without a post id, file for one kept
 * as a file, and created_at. 'restored' is the body once every found block
 * is restored: what v0.8.7 was given. A Page's revisions are ones it kept
 * since Pages keep revisions, so they record the Page's post type where the
 * revisions table has that column.
 */
function editor_recovery_posts(array $v087): array
{
    $posts = [];
    $post = static fn(string $title, string $body, array $revisions, ?string $restored, string $status = 'published', string $type = 'stream'): array =>
        ['title' => $title, 'status' => $status, 'type' => $type, 'body' => $body, 'revisions' => $revisions, 'restored' => $restored];
    $revision = static fn(string $body, string $status = 'published'): array => ['body' => $body, 'status' => $status];
    // A revision kept by a save made on this site, which left v0.8.7 as it was installed.
    $since = static fn(string $body): array => ['body' => $body, 'status' => 'published', 'created_at' => gmdate('Y-m-d H:i:s', time() + 60)];
    // Each corpus document, as a save from Visual mode stored it.
    foreach ($v087 as $name => $texts) {
        $posts['visual-' . $name] = $post(editor_recovery_title($name), $texts['visual'], [$revision($texts['original'])], $texts['original']) + ['kind' => $name];
    }
    // From Markdown mode, where that stored something else, and rewrote the post.
    foreach ($v087 as $name => $texts) {
        if ($texts['markdown'] !== $texts['visual'] && $texts['markdown'] !== $texts['original']) {
            $posts['markdown-' . $name] = $post(editor_recovery_title($name) . ', saved from Markdown mode', $texts['markdown'], [$revision($texts['original'])], $texts['original']);
        }
    }
    // Saved twice from Visual mode: the second save rewrote the first's text again.
    foreach (['nested-list', 'linked-image', 'emphasis-leak', 'emphasis-stray', 'ampersand-url'] as $name) {
        $posts['twice-' . $name] = $post(editor_recovery_title($name) . ', saved twice', $v087[$name]['visual-twice'], [$revision($v087[$name]['original']), $revision($v087[$name]['visual'])], $v087[$name]['original']);
    }
    $both = $v087['nested-and-title'];
    // The owner changed the flat list after v0.8.7 made it.
    $posts['edited-after'] = $post('Edited after', editor_recovery_replace($both['visual'], "- One C\n", "- One C, written later\n"), [$revision($both['original']), $revision($both['visual'])], null);
    // The owner added "One C" in the editor and saved: v0.8.7 rewrote the list with the edit.
    $posts['edited-in-save'] = $post('Edited in the save', $both['visual'], [$revision(editor_recovery_replace($both['original'], "  - One C\n", ''))], null);
    // The only block v0.8.7 rewrote, which the owner edited in that save: a
    // list, a link that lost its title, and an address that lost its underscore.
    $posts['only-list-edited'] = $post('Only list, edited', editor_recovery_replace($v087['nested-list']['visual'], '- One B', '- One B, twice'), [$revision($v087['nested-list']['original'])], null);
    $posts['only-link-edited'] = $post('Only link, edited', editor_recovery_replace($v087['link-title']['visual'], ' for more.', ' for more of it.'), [$revision($v087['link-title']['original'])], null);
    $posts['only-address-edited'] = $post('Only address, edited', editor_recovery_replace($v087['emphasis-stray']['visual'], ' text.', ' text and more.'), [$revision($v087['emphasis-stray']['original'])], null);
    // The same, saved again: v0.8.7 rewrote the address once more, so the
    // text between the two saves is damaged as well.
    $posts['edited-then-saved'] = $post('Edited, then saved again', editor_recovery_replace($v087['emphasis-stray']['visual-twice'], ' text.', ' text and more.'), [$revision($v087['emphasis-stray']['original']), $revision($posts['only-address-edited']['body'])], null);
    $posts['steps-edited'] = $post('Steps with notes, edited', "\nHow to move:\n\n1. Stop\n\n- the web server\n- the queue\n\n1. Copy it all\n2. Start\n", [$revision("\nHow to move:\n\n1. Stop\n   - the web server\n   - the queue\n2. Copy\n3. Start\n"),
        $revision("\nHow to move:\n\n1. Stop\n\n- the web server\n- the queue\n\n1. Copy\n2. Start\n")], null);
    // Blocks that cannot be lined up with one earlier block. The owner later
    // deleted the text and one of two lists v0.8.7 made the same: the list
    // left lines up with either.
    $two = $v087['two-same-lists'];
    $posts['lines-up-twice'] = $post('Lines up twice', editor_recovery_replace($two['visual'], "\n\nText.\n\n- One\n- One A", ''), [$revision($two['original']), $revision($two['visual'])], null);
    // The owner later moved the flat list below the paragraphs.
    $above = $v087['list-above-paragraphs'];
    $posts['moved-later'] = $post('Moved later', editor_recovery_replace($above['visual'], "- One\n- One A\n\n", '') . "\n- One\n- One A\n", [$revision($above['original']), $revision($above['visual'])], null);
    // The owner later moved a longer block below two that v0.8.7 rewrote:
    // the list, which stays in line, below two paragraphs. Then with a new
    // paragraph between those, and with the paragraph above edited as well.
    $long = "- Hull\n  - scrape\n  - paint\n- Sails";
    $flat = "- Hull\n- scrape\n- paint\n- Sails";
    $written = "\nJobs for\nthe boat:\n\n{$long}\n\nThe dock at six,\nstill empty.\n\nCoffee\nafter.\n\nThe end.\n";
    $saved = "\nJobs for the boat:\n\n{$flat}\n\nThe dock at six, still empty.\n\nCoffee after.\n\nThe end.\n";
    $past = "\nJobs for the boat:\n\nThe dock at six, still empty.\n\nCoffee after.\n\n{$flat}\n\nThe end.\n";
    $posts['moved-past-two'] = $post('Moved past two', $past, [$revision($written), $revision($saved)], null);
    $posts['moved-past-new'] = $post('Moved past two and a new one', editor_recovery_replace($past, "empty.\n\nCoffee", "empty.\n\nRain at seven.\n\nCoffee"), [$revision($written), $revision($saved)], null);
    $posts['moved-past-edited'] = $post('Moved past two, beside an edit', editor_recovery_replace($past, 'the boat:', 'the old boat:'), [$revision($written), $revision($saved)], null);
    // Blocks whose Restore could undo a change of the owner's. The owner
    // later typed another address into the link v0.8.7 saved as #.
    $typed = $v087['hash-and-title'];
    $posts['address-typed'] = $post('Address typed later', editor_recovery_replace($typed['visual'], '[the owner](#)', '[the owner](mailto:new@example.test)'), [$revision($typed['original']), $revision($typed['visual'])], null);
    // The owner deleted an imported figure and edited the last paragraph in
    // one save, which shows no other sign of v0.8.7.
    $figure = $v087['figure-dropped'];
    $posts['figure-deleted'] = $post('Figure deleted', $figure['visual'] . "\nA closing paragraph, edited.\n", [$revision($figure['original'] . "\nA closing paragraph.\n")], null);
    // Link Recovery and Editor Recovery on the same links.
    $posts['agree-editor-first'] = $post('Agree, Editor Recovery first', $v087['hash-and-title']['visual'], [$revision($v087['hash-and-title']['original'])], $v087['hash-and-title']['original']);
    $posts['agree-links-first'] = $post('Agree, Link Recovery first', $v087['hash-links']['visual'], [$revision($v087['hash-links']['original'])], $v087['hash-links']['original']);
    $posts['agree-title-links-first'] = $post('Agree, title after Link Recovery', $v087['hash-and-title']['visual'], [$revision($v087['hash-and-title']['original'])], $v087['hash-and-title']['original']);
    // The owner changes it after the page loads.
    $posts['changed-later'] = $post('Changed after loading', $v087['link-title']['visual'], [$revision($v087['link-title']['original'])], null);
    $posts['scheduled-post'] = $post('Scheduled post', $v087['ordered-start']['visual'], [['body' => $v087['ordered-start']['original'], 'status' => 'draft', 'post_id' => null]], $v087['ordered-start']['original'], 'scheduled');
    $posts['draft-post'] = $post('Draft post', $v087['code-language']['visual'], [$revision($v087['code-language']['original'], 'draft')], $v087['code-language']['original'], 'draft');
    $posts['file-revision'] = $post('File revision', $v087['image-title']['visual'], [['body' => $v087['image-title']['original'], 'status' => 'published', 'file' => true]], $v087['image-title']['original']);
    $posts['saved-again'] = $post('Saved again unchanged', $v087['nested-list']['visual'], [$revision($v087['nested-list']['original']), $revision($v087['nested-list']['visual']), $revision($v087['nested-list']['visual'])], $v087['nested-list']['original']);
    $posts['about-page'] = $post('About page', $v087['nested-list']['visual'], [$revision($v087['nested-list']['original'])], $v087['nested-list']['original'], 'published', 'page');
    // The owner added a paragraph after the upgrade: the list v0.8.7 made flat is still found.
    $posts['added-since'] = $post('Added to since', $v087['nested-list']['visual'] . "\nA new paragraph.\n", [$revision($v087['nested-list']['original']), $since($v087['nested-list']['visual'])], $v087['nested-list']['original'] . "\nA new paragraph.\n");
    // A picture at the start of the post that v0.8.7 removed, and the
    // paragraph after it that it rewrote: one goes in where the other begins.
    $posts['picture-first'] = $post('Picture first', "\nThe dock at six, still empty.\n\nCoffee after.\n", [$revision("\n![Dock](../images/dock.jpg)\n\nThe dock at six,\nstill empty.\n\nCoffee after.\n")], "\n![Dock](../images/dock.jpg)\n\nThe dock at six,\nstill empty.\n\nCoffee after.\n");
    // Saved twice, with a numbered list added in between: the three blocks
    // that come back were rewritten in two saves.
    $list = "- Hull\n  - scrape\n  - paint\n- Sails";
    $link = 'Read [the guide](https://example.com/ "By Anna").';
    $posts['two-saves'] = $post('Rewritten in two saves', "\n- Hull\n- scrape\n- paint\n- Sails\n\n1. Rope\n2. Tar\n\nRead [the guide](https://example.com/).\n", [$revision("\n" . $list . "\n\n" . $link . "\n"),
        $revision("\n- Hull\n- scrape\n- paint\n- Sails\n\n7. Rope\n8. Tar\n\nRead [the guide](https://example.com/).\n")], "\n" . $list . "\n\n7. Rope\n8. Tar\n\n" . $link . "\n");
    // Lists of two kinds, one under the other's items: v0.8.7 made a list of
    // each run of one kind, with a blank line between.
    $steps = "\nHow to move:\n\n1. Stop\n   - the web server\n   - the queue\n2. Copy\n3. Start\n";
    $parts = "\nHow to move:\n\n1. Stop\n\n- the web server\n- the queue\n\n1. Copy\n2. Start\n";
    $posts['steps-with-notes'] = $post('Steps with notes', $parts, [$revision($steps)], $steps);
    $posts['notes-with-steps'] = $post('Notes with steps', "\n- Tools\n\n1. saw\n2. hammer\n\n- Wood\n", [$revision("\n- Tools\n  1. saw\n  2. hammer\n- Wood\n")], "\n- Tools\n  1. saw\n  2. hammer\n- Wood\n");
    // One restored part by part, as Restore did through v0.8.11: its blank lines still keep the parts from hanging together.
    $posts['steps-in-parts'] = $post('Steps restored in parts', "\nHow to move:\n\n1. Stop\n\n   - the web server\n   - the queue\n\n2. Copy\n3. Start\n", [$revision($steps), $since($parts)], $steps);
    // A list right under a line of text, with that line edited since: the list is still found.
    $posts['list-under-text'] = $post('List under text', "\nJobs for the boat:\n\n- Hull\n- paint\n- Sails\n", [$revision("\nBoat jobs:\n- Hull\n  - paint\n- Sails\n"), $revision("\nBoat jobs:\n\n- Hull\n- paint\n- Sails\n")], "\nJobs for the boat:\n\n- Hull\n  - paint\n- Sails\n");
    // Restored since, and that taken back with Restore Over Current: offered again.
    $posts['restore-taken-back'] = $post('Restore taken back', $parts, [$revision($steps), $since($parts), $since($steps)], $steps);
    $posts['picture-taken-back'] = $post('Picture taken back', "\nThe dock at six.\n\nCoffee after.\n", [$revision("\nThe dock at six.\n\n![Dock](../images/dock.jpg)\n\nCoffee after.\n"), $since("\nThe dock at six.\n\nCoffee after.\n"), $since("\nThe dock at six.\n\n![Dock](../images/dock.jpg)\n\nCoffee after.\n")], "\nThe dock at six.\n\n![Dock](../images/dock.jpg)\n\nCoffee after.\n");
    // And with an edit after that, beside it.
    $posts['taken-back-then-edited'] = $post('Taken back, then edited', editor_recovery_replace($parts, 'How to move:', 'How we move:'), [$revision($steps), $since($parts), $since($steps), $since($parts)], editor_recovery_replace($steps, 'How to move:', 'How we move:'));
    // A block each save damaged further, restored and taken back.
    $grown = $v087['emphasis-stray'];
    $posts['grown-taken-back'] = $post('Grown, then taken back', $grown['visual-twice'], [$revision($grown['original']), $revision($grown['visual']), $since($grown['visual-twice']), $since($grown['original'])], $grown['original']);
    // Not listed.
    // Restored since, and numbered again from 1 by the owner, with a line added.
    $posts['restored-then-renumbered'] = $post('Restored, then numbered again', $v087['ordered-start']['visual'] . "\nA new line.\n", [$revision($v087['ordered-start']['original']), $since($v087['ordered-start']['visual']), $since($v087['ordered-start']['original'])], null);
    // Blocks that moved, put back by hand where they stand now, and then edited.
    $back = "\nJobs for\nthe boat:\n\nThe dock at six,\nstill empty.\n\nCoffee\nafter.\n\n{$long}\n\nThe end.\n";
    $posts['moved-put-back'] = $post('Moved, then put back by hand', $back, [$revision($written), $revision($saved), $since($past)], null);
    $posts['moved-put-back-edited'] = $post('Moved, put back and edited', editor_recovery_replace($back, 'after.', 'after, and cake.'), [$revision($written), $revision($saved), $since($past), $since($back)], null);
    // Restored since, and then edited, or taken out with another edit.
    $posts['restored-then-edited'] = $post('Restored, then edited', editor_recovery_replace($steps, 'Copy', 'Copy it all'), [$revision($steps), $since($parts), $since($steps)], null);
    $posts['restored-then-out'] = $post('Restored, then taken out', "\nThe dock at six.\n\nCoffee after, and cake.\n", [$revision("\nThe dock at six.\n\n![Dock](../images/dock.jpg)\n\nCoffee after.\n"), $since("\nThe dock at six.\n\nCoffee after.\n"), $since("\nThe dock at six.\n\n![Dock](../images/dock.jpg)\n\nCoffee after.\n")], null);
    // What v0.8.7 would have made of the text, in a save made since: the owner's own edit.
    $posts['numbered-since'] = $post('Numbered again since', $v087['ordered-start']['visual'], [$since($v087['ordered-start']['original'])], null);
    $posts['title-out-since'] = $post('Title taken out since', $v087['link-title']['visual'], [$since($v087['link-title']['original'])], null);
    $posts['flat-since'] = $post('Made flat since', $v087['nested-list']['visual'], [$revision($v087['nested-list']['original'] . "\nMore.\n"), $since($v087['nested-list']['original'])], null);
    $posts['page-since'] = $post('Page numbered since', $v087['ordered-start']['visual'], [$since($v087['ordered-start']['original'])], null, 'published', 'page');
    // A list numbered from 3 that the owner added another list to, by Quick edit: no sign of v0.8.7.
    $posts['list-added'] = $post('List added', editor_recovery_replace($v087['ordered-start']['original'], "7. Seventh\n", "7. Seventh\n1. Another list\n"), [$revision($v087['ordered-start']['original'])], null);
    // As above, with the edit in the paragraph next to the figure: one edit of the owner's.
    $posts['figure-beside-edit'] = $post('Figure deleted beside an edit', editor_recovery_replace($figure['visual'], 'Before the figure.', 'Before the figure, edited.'), [$revision($figure['original'])], null);
    $posts['owner-edit'] = $post('Owner edit only', editor_recovery_replace($v087['hard-wrap']['original'], 'line breaks.', 'line breaks, edited.'), [$revision($v087['hard-wrap']['original'])], null);
    $posts['in-trash'] = $post('In Trash', $v087['nested-list']['visual'], [$revision($v087['nested-list']['original'])], null, 'trash');
    // A revision of an earlier post with this slug, recorded before this one was created, is not this post's.
    $posts['no-revisions'] = $post('No revisions', $v087['nested-list']['visual'], [['body' => $v087['nested-list']['original'], 'status' => 'published', 'post_id' => null, 'created_at' => '2024-01-01 00:00:00']], null);
    return $posts;
}

/** Seed the posts and their revisions; returns slug => post id. */
function editor_recovery_seed(string $site, array $posts): array
{
    $file = bts_site($site)['root'] . '/editor-recovery-posts.json';
    file_put_contents($file, json_encode($posts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    try {
        return (array)bts_run($site, <<<'PHP'
            $items = json_decode((string)file_get_contents($arguments['file']), true);
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $post = $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, ?, \'\', ?, ?, \'database\', \'database\', ?, ?, ?, NULL, \'2025-01-02\', ?, ?, \'2025-01-02 00:00:00\', \'2025-01-02 00:00:00\', ?)');
            // The columns and values v0.8.7's bms_record_revision_from_page() wrote.
            $revision = $pdo->prepare('INSERT INTO `' . $prefix . 'revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'database\', ?, ?, ?)');
            $typed = (bool)$pdo->query('SHOW COLUMNS FROM `' . $prefix . "revisions` LIKE 'post_type'")->fetch();
            $ids = [];
            $minute = 0;
            foreach ($items as $slug => $item) {
                $page = $item['type'] === 'page';
                $front = ['stream_created_at' => '2025-01-02 00:00:00'] + ($item['status'] === 'scheduled' ? ['scheduled_at' => '2031-01-01 00:00:00'] : []);
                $folder = $page ? ($item['status'] === 'published' ? 'pages/published' : 'pages/drafts') : ($item['status'] === 'published' ? 'published' : ($item['status'] === 'scheduled' ? 'scheduled' : ($item['status'] === 'trash' ? 'trash' : 'drafts')));
                $post->execute([$owner, $item['title'], $slug, $item['status'], $item['type'], $item['body'], json_encode($front, JSON_UNESCAPED_SLASHES), $page ? 'Page' : 'Stream', $page ? 'page' : 'stream',
                    'content/' . $folder . '/' . $slug . '.md', $item['status'] === 'scheduled' ? '2031-01-01 00:00:00' : null, hash('sha256', $item['body']), $item['status'] === 'published' ? '2025-01-02 00:00:00' : null]);
                $id = (int)$pdo->lastInsertId();
                $ids[$slug] = $id;
                foreach ($item['revisions'] as $earlier) {
                    $minute++;
                    $created = $earlier['created_at'] ?? gmdate('Y-m-d H:i:s', strtotime('2025-06-01 00:00:00 UTC') + $minute * 60);
                    $path = 'content/revisions/' . $slug . '/' . gmdate('Ymd-His', strtotime($created . ' UTC')) . '-' . $earlier['status'] . '.md';
                    $body = $earlier['body'];
                    if (!empty($earlier['file'])) {
                        // A revision kept as a file, with the database holding no text.
                        @mkdir(bms_root_path('content/revisions/' . $slug), 0700, true);
                        file_put_contents(bms_root_path($path), "---\ntitle: \"" . $item['title'] . "\"\nslug: \"" . $slug . "\"\nstatus: \"published\"\n---\n" . $body);
                        $body = null;
                    }
                    $revision->execute([array_key_exists('post_id', $earlier) ? $earlier['post_id'] : $id, $slug, $item['title'], $earlier['status'], $slug . '.md', $path, $body, json_encode($front, JSON_UNESCAPED_SLASHES), hash('sha256', (string)$earlier['body']), $owner, $created]);
                    if ($page && $typed) {
                        $pdo->prepare('UPDATE `' . $prefix . "revisions` SET post_type = 'page' WHERE id = ?")->execute([(int)$pdo->lastInsertId()]);
                    }
                }
            }
            // As on a real site, where migration 0031 or the publish itself
            // marked them: published Stream Posts that never reached followers
            // are withheld from federation, so a save sends nothing.
            $pdo->exec('UPDATE `' . $prefix . "posts` SET federation_withheld = 1 WHERE post_type = 'stream' AND status = 'published'");
            if (function_exists('bms_stream_sort_keys_fill')) {
                bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
            }
            bts_out($ids);
            PHP, ['file' => $file]);
    } finally {
        @unlink($file);
    }
}

/** A posts row, and the revisions of the post, as the database holds them. */
function editor_recovery_state(string $site, int $id): array
{
    return (array)bts_run($site, <<<'PHP'
        $row = $pdo->prepare('SELECT * FROM `' . $prefix . 'posts` WHERE id = ?');
        $row->execute([(int)$arguments['id']]);
        $typed = (bool)$pdo->query('SHOW COLUMNS FROM `' . $prefix . "revisions` LIKE 'post_type'")->fetch();
        $revisions = $pdo->prepare('SELECT id, post_id, ' . ($typed ? 'post_type, ' : '') . 'status, content_body FROM `' . $prefix . 'revisions` WHERE post_id = ? ORDER BY id ASC');
        $revisions->execute([(int)$arguments['id']]);
        bts_out(['row' => $row->fetch(PDO::FETCH_ASSOC), 'revisions' => $revisions->fetchAll(PDO::FETCH_ASSOC), 'all_revisions' => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'revisions`')->fetchColumn()]);
        PHP, ['id' => $id]);
}

/** The posts row without the columns a body save rewrites. */
function editor_recovery_other_columns(array $row): array
{
    unset($row['content_body'], $row['content_hash'], $row['updated_at']);
    return $row;
}

/** An HTML page as a DOM document and XPath. */
function editor_recovery_dom(string $html): DOMXPath
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    return new DOMXPath($document);
}

/** A node's text with white space joined, as a reader hears it. */
function editor_recovery_text(?DOMNode $node): string
{
    return $node === null ? '' : trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
}

/**
 * What one page of Editor Recovery shows: the summary (term => value); for
 * each post, by title, its blocks, each with state, what changed, now and
 * original (the text as shown, now null when the block is not in the post),
 * the revision it names, the revision Compare Revision opens, whether
 * Restore is offered and why not; the labels of the post's restore buttons;
 * the post's own notes and the addresses they link to; the empty state's
 * heading; and the address of the next page.
 */
function editor_recovery_read_screen(string $html): array
{
    $xpath = editor_recovery_dom($html);
    $screen = ['summary' => [], 'items' => [], 'empty' => '', 'risk' => false, 'next' => '', 'pager' => ''];
    foreach ($xpath->query('//dl[contains(@class, "system-summary")]/div') as $row) {
        $screen['summary'][editor_recovery_text($xpath->query('./dt', $row)->item(0))] = editor_recovery_text($xpath->query('./dd', $row)->item(0));
    }
    foreach ($xpath->query('//section[@id="rewritten-blocks"]//article[contains(@class, "import-preview-item")]') as $item) {
        $title = editor_recovery_text($xpath->query('./h3', $item)->item(0));
        $blocks = [];
        foreach ($xpath->query('.//div[contains(@class, "system-check-row")]', $item) as $row) {
            $facts = [];
            $revision = 0;
            foreach ($xpath->query('.//dl[contains(@class, "system-facts")]/div', $row) as $fact) {
                $term = editor_recovery_text($xpath->query('./dt', $fact)->item(0));
                $value = $xpath->query('./dd', $fact)->item(0);
                $pre = $xpath->query('.//pre', $value)->item(0);
                $facts[$term] = $pre !== null ? $pre->textContent : ($term === 'Now' ? null : editor_recovery_text($value));
                if ($term === 'Earlier revision' && preg_match('/[?&]view=(\d+)/', (string)$xpath->query('.//a', $value)->item(0)?->getAttribute('href'), $match)) {
                    $revision = (int)$match[1];
                }
            }
            $compare = 0;
            foreach ($xpath->query('.//a[contains(@href, "compare-revision.php")]', $row) as $link) {
                if (preg_match('/[?&]id=(\d+)/', $link->getAttribute('href'), $match)) {
                    $compare = (int)$match[1];
                }
            }
            $blocks[] = [
                'state' => strtolower(editor_recovery_text($xpath->query('.//span[contains(@class, "static-pill")]', $row)->item(0))),
                'changes' => (string)($facts['What changed'] ?? ''),
                'now' => array_key_exists('Now', $facts) && $facts['Now'] !== 'Not in the post' ? $facts['Now'] : null,
                'original' => (string)($facts['Original'] ?? ''),
                'revision' => $revision,
                'compare' => $compare,
                'restore' => $xpath->query('.//form//button', $row)->length > 0,
                'reason' => editor_recovery_text($xpath->query('./div/p[contains(@class, "meta")]', $row)->item(0)),
            ];
        }
        $buttons = [];
        foreach ($xpath->query('.//form//button', $item) as $button) {
            $buttons[] = editor_recovery_text($button);
        }
        $notes = [];
        $links = [];
        foreach ($xpath->query('./p[contains(@class, "system-note")]', $item) as $note) {
            $notes[] = editor_recovery_text($note);
            foreach ($xpath->query('.//a', $note) as $link) {
                $links[] = html_entity_decode($link->getAttribute('href'), ENT_QUOTES, 'UTF-8');
            }
        }
        $screen['items'][$title] = ['blocks' => $blocks, 'buttons' => $buttons, 'notes' => $notes, 'links' => $links];
    }
    $screen['empty'] = editor_recovery_text($xpath->query('//section[@id="rewritten-blocks"]//div[contains(@class, "settings-empty-state")]/*[self::h2 or self::h3]')->item(0));
    $screen['risk'] = $xpath->query('//section[@id="rewritten-blocks"]//span[contains(@class, "operation-risk-label")]')->length > 0;
    $next = $xpath->query('//nav[contains(@class, "import-pagination")]//a[@rel="next"]')->item(0);
    $screen['next'] = $next === null ? '' : (string)$next->getAttribute('href');
    $screen['pager'] = editor_recovery_text($xpath->query('//nav[contains(@class, "import-pagination")]/span')->item(0));
    return $screen;
}

/** Every page of the screen, from the newest posts, following Older posts: pages, and each listed post by title with the page it is on. */
function editor_recovery_all_pages(string $site, array &$owner): array
{
    $pages = [];
    $items = [];
    $path = '/admin/editor-recovery.php';
    while ($path !== '' && count($pages) < 50) {
        $response = bts_request($site, $path, $owner);
        $screen = editor_recovery_read_screen($response['body']);
        $pages[] = ['path' => $path, 'status' => $response['status'], 'body' => $response['body'], 'screen' => $screen];
        foreach ($screen['items'] as $title => $item) {
            $items[$title] = $item + ['page' => count($pages) - 1];
        }
        $path = $screen['next'];
    }
    return ['pages' => $pages, 'items' => $items];
}

/** The fields of the restore form whose button reads $label (screen-reader text included). */
function editor_recovery_form(string $html, string $label): array
{
    $xpath = editor_recovery_dom($html);
    foreach ($xpath->query('//form[.//button]') as $form) {
        if (editor_recovery_text($xpath->query('.//button', $form)->item(0)) !== $label) {
            continue;
        }
        $fields = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        return $fields;
    }
    throw new RuntimeException('No restore form has the button ' . $label . '.');
}

/** The restore form of one post: Restore all when it has several found blocks, else Restore of its one found block. */
function editor_recovery_post_form(array $all, string $title): array
{
    $item = $all['items'][$title] ?? null;
    if ($item === null) {
        throw new RuntimeException($title . ' is not listed.');
    }
    $label = $item['buttons'][0] ?? '';
    return editor_recovery_form($all['pages'][$item['page']]['body'], $label);
}

/** What Link Recovery lists: title => link texts, for links with an original and links without. */
function editor_recovery_link_screen(string $html): array
{
    $xpath = editor_recovery_dom($html);
    $screen = ['found' => [], 'unknown' => []];
    foreach ($xpath->query('//section[@id="links-with-original"]//article[contains(@class, "import-preview-item")]') as $item) {
        $texts = [];
        foreach ($xpath->query('.//article[contains(@class, "settings-history-record")]/div[contains(@class, "settings-record-cell")][1]//strong', $item) as $strong) {
            $texts[] = editor_recovery_text($strong);
        }
        $screen['found'][editor_recovery_text($xpath->query('.//h3', $item)->item(0))] = $texts;
    }
    foreach ($xpath->query('//section[@id="links-original-unknown"]//article[contains(@class, "import-preview-item")]') as $item) {
        $texts = [];
        foreach ($xpath->query('.//span[contains(@class, "import-problem-name")]', $item) as $name) {
            $texts[] = editor_recovery_text($name);
        }
        $screen['unknown'][editor_recovery_text($xpath->query('.//h3', $item)->item(0))] = $texts;
    }
    return $screen;
}

/** A JSON value for a check's label. */
function editor_recovery_show(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'null';
}

bts_section('Editor recovery screen', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $base = bts_site($site)['base'];
    bts_run($site, edr_media_code(), ['media' => edr_media()]);
    $v087 = editor_recovery_v087($base);
    $corpus = edr_corpus($base);
    $originals = array_map(static fn(array $texts): string => $texts['original'], $v087);
    bts_check($originals === $corpus, 'The fixture holds what v0.8.7 stored for each document of the corpus (' . count($v087) . ' documents)');
    $posts = editor_recovery_posts($v087);
    $ids = editor_recovery_seed($site, $posts);
    $owner = bts_login($site);
    $all = editor_recovery_all_pages($site, $owner);
    $first = $all['pages'][0];
    bts_check($first['status'] === 200 && array_filter($all['pages'], static fn(array $page): bool => $page['status'] !== 200) === [],
        'Admin → System → Recovery → Editor answers 200 on each of its ' . count($all['pages']) . ' pages (HTTP ' . $first['status'] . ')');
    $candidates = count(array_filter($posts, static fn(array $post): bool => $post['status'] !== 'trash' && $post['title'] !== 'No revisions'));
    bts_check(($first['screen']['summary']['Posts and Pages with revisions'] ?? '') === (string)$candidates,
        'The summary counts the ' . $candidates . ' Stream Posts and Pages with revisions (' . ($first['screen']['summary']['Posts and Pages with revisions'] ?? '?') . ')');
    bts_check(!str_contains($first['body'], 'Pages are not covered') && str_contains($first['body'], 'A Page has revisions only of the saves made since Pages began keeping them, so a Page edited before has no earlier version to compare.'),
        'The screen no longer says Pages are not covered, and says a Page edited before has no earlier version');
    // The opening sentence names the editor of v0.5.0 to v0.8.7, so the note
    // under it no longer repeats which saves are listed (Work 59F, L59).
    bts_check(!str_contains($first['body'], 'Saves made by v0.5.0 to v0.8.5') && str_contains($first['body'], 'so a Page edited before has no earlier version to compare. Links written as'),
        'The note under the opening sentence no longer repeats which saves are listed, and keeps what it says of Pages and Links');
    // The editor of every version whose saves are listed (Work 59F, L59).
    foreach ([
        'Blocks of your Stream Posts and Pages that the editor of v0.5.0 to v0.8.7 rewrote when a post was saved from the full editor,' => 'The screen\'s opening sentence',
        'A block is found when the post holds exactly what the editor of v0.5.0 to v0.8.7 made of the earlier block;' => 'The explanation of Rewritten blocks',
    ] as $needle => $what) {
        bts_check(str_contains($first['body'], $needle), $what . ' names the editor of v0.5.0 to v0.8.7: ' . editor_recovery_show($needle));
    }
    bts_check(count($all['pages']) > 1 && str_contains($all['pages'][1]['screen']['summary']['Checked on this page'] ?? '', 'newest first'), 'Posts are listed newest first, a page at a time');
    $listedOnce = [];
    foreach ($all['pages'] as $page) {
        foreach (array_keys($page['screen']['items']) as $title) {
            $listedOnce[$title] = ($listedOnce[$title] ?? 0) + 1;
        }
    }
    bts_check(array_filter($listedOnce, static fn(int $count): bool => $count !== 1) === [], 'Each post is listed on one page only');

    // Each kind of rewrite, saved from Visual mode.
    foreach (editor_recovery_expected() as $name => $expected) {
        $title = editor_recovery_title($name);
        $item = $all['items'][$title] ?? null;
        $blocks = $item['blocks'] ?? [];
        if ($expected === []) {
            bts_check($item === null, $title . ': not listed (' . editor_recovery_show(array_column($blocks, 'changes')) . ')');
            continue;
        }
        $current = $posts['visual-' . $name]['body'];
        $original = $posts['visual-' . $name]['restored'];
        $states = array_column($blocks, 'state');
        $labelsOk = count($blocks) === count($expected);
        foreach ($expected as $index => $words) {
            foreach ($words as $word) {
                $labelsOk = $labelsOk && str_contains($blocks[$index]['changes'] ?? '', $word);
            }
        }
        $textsOk = $blocks !== [];
        foreach ($blocks as $block) {
            $textsOk = $textsOk && $block['original'] !== '' && str_contains($original, $block['original']) && !str_contains($current, "\n" . $block['original'] . "\n")
                && ($block['now'] === null ? $name === 'figure-dropped' : str_contains($current, $block['now']))
                && $block['restore'] && $block['revision'] > 0 && $block['compare'] === $block['revision'];
        }
        bts_check($states === array_fill(0, count($expected), 'found') && $labelsOk && $textsOk,
            $title . ': ' . count($expected) . ' found block' . (count($expected) === 1 ? '' : 's') . ' with Restore, each as it is now and as the revision had it, What changed ' . editor_recovery_show(array_map(static fn(array $words): string => implode(', ', $words), $expected)) . ' (' . editor_recovery_show(array_map(static fn(array $block): string => $block['state'] . ': ' . $block['changes'], $blocks)) . ')');
    }
    $nested = $all['items']['Nested list']['blocks'][0] ?? [];
    bts_check(($nested['now'] ?? '') === "- One\n- One A\n- One B\n- Two\n- Two A, deeper" && ($nested['original'] ?? '') === "- One\n  - One A\n  - One B\n- Two\n    - Two A, deeper",
        'The flattened list is shown as it is now and with its nesting');
    $figure = $all['items']['Figure dropped']['blocks'][0] ?? [];
    bts_check(array_key_exists('now', $figure) && $figure['now'] === null && str_starts_with($figure['original'] ?? '', '<figure>') && str_contains($all['pages'][$all['items']['Figure dropped']['page'] ?? 0]['body'] ?? '', 'Removed from the post'),
        'A block v0.8.7 removed is shown as removed from the post, with the block it was');

    // Saved from Markdown mode, saved twice, saved again unchanged, a draft, a scheduled post and a revision kept as a file.
    foreach ($posts as $slug => $post) {
        if (isset($post['kind']) || $post['restored'] === null || str_starts_with($slug, 'agree-')) {
            continue;
        }
        $blocks = $all['items'][$post['title']]['blocks'] ?? [];
        $revisionIds = array_unique(array_column($blocks, 'revision'));
        bts_check($blocks !== [] && array_unique(array_column($blocks, 'state')) === ['found'] && count($revisionIds) === ($slug === 'two-saves' ? 2 : 1),
            $post['title'] . ': found, from ' . ($slug === 'two-saves' ? 'the two revisions' : 'one revision') . ' (' . editor_recovery_show(array_map(static fn(array $block): string => $block['state'] . ': ' . $block['changes'], $blocks)) . ')');
    }
    $twice = editor_recovery_state($site, (int)$ids['twice-linked-image']);
    $saved = editor_recovery_state($site, (int)$ids['saved-again']);
    bts_check(($all['items']['Linked image, saved twice']['blocks'][0]['revision'] ?? 0) === (int)$twice['revisions'][0]['id']
        && ($all['items']['Saved again unchanged']['blocks'][0]['revision'] ?? 0) === (int)$saved['revisions'][0]['id'],
        'A post v0.8.7 saved more than once names the revision before the first of those saves');
    $aboutPage = $all['pages'][$all['items']['About page']['page'] ?? 0]['body'] ?? '';
    bts_check(isset($all['items']['About page']) && preg_match('#<article class="import-preview-item" id="editor-recovery-item-' . (int)$ids['about-page'] . '">\s*<div class="import-preview-meta"><span>Page</span>#', $aboutPage) === 1
        && str_contains($aboutPage, '/admin/page-edit.php?id=' . (int)$ids['about-page'] . '"') && str_contains($aboutPage, '/admin/revisions.php?post_id=' . (int)$ids['about-page'] . '&amp;view=' . (int)($all['items']['About page']['blocks'][0]['revision'] ?? 0) . '"'),
        'A Page is listed as a Page, opens in the Page editor, and names its revision among the Page\'s revisions');
    $scheduled = $all['items']['Scheduled post']['blocks'][0] ?? [];
    bts_check(($scheduled['original'] ?? '') === "3. Third\n4. Fourth\n7. Seventh", 'A scheduled post\'s revision recorded without a post id is read');

    // Blocks the owner also edited.
    foreach (['Edited after' => 'edited after v0.8.7 rewrote it', 'Edited in the save' => 'edited in the save that rewrote it'] as $title => $how) {
        $blocks = $all['items'][$title]['blocks'] ?? [];
        bts_check(array_column($blocks, 'state') === ['unsure', 'found'] && !$blocks[0]['restore'] && $blocks[0]['compare'] > 0 && $blocks[0]['compare'] === $blocks[0]['revision']
            && str_contains($blocks[0]['reason'], 'so it is not restored') && str_contains($blocks[0]['original'], '  - One A') && $blocks[1]['restore'] && str_contains($blocks[1]['changes'], 'Titles'),
            'A list ' . $how . ' is unsure, with Compare Revision and no Restore; the other rewritten block of the post is found (' . editor_recovery_show(array_map(static fn(array $block): string => $block['state'] . ($block['restore'] ? ' with Restore' : '') . ': ' . $block['reason'], $blocks)) . ')');
    }
    // A list of two kinds is one block, so an edit in one of its parts makes it unsure as a whole.
    $notes = $all['items']['Steps with notes']['blocks'] ?? [];
    bts_check(count($notes) === 1 && $notes[0]['original'] === "1. Stop\n   - the web server\n   - the queue\n2. Copy\n3. Start" && str_contains($notes[0]['changes'], 'Nesting'),
        'A numbered list with bullets under its items is one block, with its nesting (' . editor_recovery_show($notes) . ')');
    $notes = $all['items']['Steps with notes, edited']['blocks'] ?? [];
    bts_check(array_column($notes, 'state') === ['unsure'] && $notes[0]['original'] === "1. Stop\n   - the web server\n   - the queue\n2. Copy\n3. Start" && str_starts_with($notes[0]['now'] ?? '', '1. Stop') && str_ends_with($notes[0]['now'] ?? '', '2. Start'),
        'With one of its items edited since, it is unsure as a whole, and no part of it is found (' . editor_recovery_show($notes) . ')');
    // The only rewritten block of its post, edited in that save.
    foreach (['Only list, edited' => ['nested-list', 'a list'], 'Only link, edited' => ['link-title', 'a link that lost its title'], 'Only address, edited' => ['emphasis-stray', 'an address that lost its underscore']] as $title => [$name, $what]) {
        $blocks = $all['items'][$title]['blocks'] ?? [];
        bts_check(array_column($blocks, 'state') === ['unsure'] && !$blocks[0]['restore'] && $blocks[0]['compare'] === $blocks[0]['revision'] && $blocks[0]['original'] !== ''
            && str_contains($v087[$name]['original'], $blocks[0]['original']) && str_starts_with($blocks[0]['reason'], 'This block was also edited in the save that rewrote it,'),
            ucfirst($what) . ' the owner edited in the save that rewrote it is unsure, also as the only one in its post (' . editor_recovery_show($blocks) . ')');
    }
    $blocks = $all['items']['Edited, then saved again']['blocks'] ?? [];
    bts_check(array_column($blocks, 'state') === ['unsure'] && !$blocks[0]['restore'] && $blocks[0]['original'] === trim($v087['emphasis-stray']['original'])
        && $blocks[0]['revision'] < (int)(editor_recovery_state($site, (int)$ids['edited-then-saved'])['revisions'][1]['id'] ?? 0),
        'A block edited in the first of two saves is unsure, with the text before the first as its original, and not found with the one between them (' . editor_recovery_show($blocks) . ')');
    $edited = (string)($all['items']['Edited after']['blocks'][0]['reason'] ?? '');
    bts_check(str_starts_with($edited, 'This block was also edited after the editor of v0.5.0 to v0.8.7 rewrote it,'), 'The reason an edited block is not restored names the editor of v0.5.0 to v0.8.7: ' . editor_recovery_show($edited));
    // Blocks that cannot be lined up with one earlier block.
    foreach (['Lines up twice' => ['lines up with more than one earlier block', 'a list two different earlier lists could be'], 'Moved later' => ['is in another place than in the revision', 'a list the owner moved after v0.8.7 rewrote it']] as $title => [$reason, $how]) {
        $blocks = $all['items'][$title]['blocks'] ?? [];
        bts_check(array_column($blocks, 'state') === ['unsure'] && !$blocks[0]['restore'] && $blocks[0]['compare'] > 0 && $blocks[0]['compare'] === $blocks[0]['revision']
            && str_contains($blocks[0]['reason'], $reason) && in_array($blocks[0]['original'], ["- One\n  - One A", "* One\n  * One A"], true) && $blocks[0]['now'] === "- One\n- One A",
            'A block that cannot be lined up, ' . $how . ', is unsure, with Compare Revision and no Restore (' . editor_recovery_show(array_map(static fn(array $block): string => $block['state'] . ($block['restore'] ? ' with Restore' : '') . ': ' . $block['reason'], $blocks)) . ')');
    }
    foreach (['Moved past two' => ['The dock at six, still empty.', 'Coffee after.'], 'Moved past two and a new one' => ['The dock at six, still empty.', 'Coffee after.'], 'Moved past two, beside an edit' => ['Jobs for the old boat:', 'The dock at six, still empty.', 'Coffee after.']] as $title => $unsure) {
        $blocks = $all['items'][$title]['blocks'] ?? [];
        $shown = array_map(static fn(array $block): array => [$block['state'], $block['now'], $block['original'], $block['restore'], str_contains($block['reason'], 'is in another place than in the revision')], $blocks);
        $expected = array_map(static fn(string $now): array => ['unsure', $now, ['The dock at six, still empty.' => "The dock at six,\nstill empty.", 'Coffee after.' => "Coffee\nafter.", 'Jobs for the old boat:' => "Jobs for\nthe boat:"][$now], false, $now !== 'Jobs for the old boat:'], $unsure);
        $expected[] = ['found', "- Hull\n- scrape\n- paint\n- Sails", "- Hull\n  - scrape\n  - paint\n- Sails", true, false];
        if ($title !== 'Moved past two, beside an edit') {
            array_unshift($expected, ['found', 'Jobs for the boat:', "Jobs for\nthe boat:", true, false]);
        }
        bts_check_same($shown, $expected, $title . ': each of the two paragraphs is unsure, with its own original, and the rest is as it was:');
    }
    // Blocks whose Restore could undo a change of the owner's.
    $typed = $all['items']['Address typed later']['blocks'] ?? [];
    bts_check(array_column($typed, 'state') === ['unsure'] && !$typed[0]['restore'] && $typed[0]['compare'] > 0 && $typed[0]['compare'] === $typed[0]['revision']
        && str_contains($typed[0]['reason'], 'was given an address that this revision does not have') && str_contains($typed[0]['original'], 'mailto:owner@example.test') && str_contains((string)$typed[0]['now'], 'mailto:new@example.test'),
        'A block whose # link the owner later gave another address is unsure, with Compare Revision and no Restore (' . editor_recovery_show(array_map(static fn(array $block): string => $block['state'] . ($block['restore'] ? ' with Restore' : '') . ': ' . $block['reason'], $typed)) . ')');
    $deleted = $all['items']['Figure deleted']['blocks'] ?? [];
    bts_check(array_column($deleted, 'state') === ['unsure'] && !$deleted[0]['restore'] && $deleted[0]['compare'] > 0 && $deleted[0]['compare'] === $deleted[0]['revision']
        && str_contains($deleted[0]['reason'], 'deleted on purpose') && $deleted[0]['now'] === null && str_starts_with($deleted[0]['original'], '<figure>'),
        'An imported figure deleted in a save that shows no other sign of v0.8.7 is unsure, with Compare Revision and no Restore (' . editor_recovery_show(array_map(static fn(array $block): string => $block['state'] . ($block['restore'] ? ' with Restore' : '') . ': ' . $block['reason'], $deleted)) . ')');
    $removed = (string)($deleted[0]['reason'] ?? '');
    bts_check(str_starts_with($removed, 'The editor of v0.5.0 to v0.8.7 removed blocks like this one,'), 'The reason a deleted block is not put back names the editor of v0.5.0 to v0.8.7: ' . editor_recovery_show($removed));
    $compareId = (int)($all['items']['Edited after']['blocks'][0]['compare'] ?? 0);
    $compare = bts_request($site, '/admin/compare-revision.php?id=' . $compareId, $owner);
    bts_check($compare['status'] === 200 && str_contains($compare['body'], 'One A'), 'Compare Revision opens the revision of an unsure block (HTTP ' . $compare['status'] . ')');

    // Not listed.
    foreach (['Owner edit only' => 'A post the owner only edited', 'Figure deleted beside an edit' => 'A post whose figure the owner deleted with the paragraph next to it edited, in a save that shows no other sign of v0.8.7,', 'No revisions' => 'A post without revisions', 'In Trash' => 'A post in Trash',
        'Restored, then numbered again' => 'A list the owner numbered from 1 after it was restored',
        'Moved, then put back by hand' => 'A post whose moved blocks were put back by hand where they stand', 'Moved, put back and edited' => 'One of them, edited after that,',
        'Restored, then edited' => 'A list the owner edited after it was restored', 'Restored, then taken out' => 'A picture the owner took out after it was restored',
        'List added' => 'A list the owner added another one to, with no sign of v0.8.7,', 'Numbered again since' => 'A list the owner numbered from 1 after the upgrade', 'Title taken out since' => 'A link whose title the owner took out after the upgrade',
        'Made flat since' => 'A list the owner made flat after the upgrade', 'Page numbered since' => 'A Page\'s list the owner numbered from 1 after the upgrade'] as $title => $label) {
        bts_check(!isset($all['items'][$title]), $label . ' is not listed');
    }
    $tools = bts_request($site, '/admin/tools.php', $owner);
    bts_check(str_contains($tools['body'], '/admin/link-recovery.php'), 'Admin → System lists Recovery, which opens on Links');
    $entry = 'Find links an earlier editor wrote as # and blocks the editor of v0.5.0 to v0.8.7 rewrote, such as flattened lists, and put back what an earlier revision had.';
    bts_check(str_contains($tools['body'], $entry), 'Admin → System\'s Recovery entry names the editor of v0.5.0 to v0.8.7: ' . editor_recovery_show($entry));
    $links = bts_request($site, '/admin/link-recovery.php', $owner);
    bts_check(str_contains($links['body'], 'href="/admin/editor-recovery.php"'), 'Recovery → Links links to the Editor view');
    $note = 'Other changes the editor of v0.5.0 to v0.8.7 made to a post, such as flattened lists or dropped titles, are listed under';
    bts_check(str_contains($links['body'], $note), 'Recovery → Links\' note on the Editor view names the editor of v0.5.0 to v0.8.7: ' . editor_recovery_show($note));

    // Restore one block of a post with two.
    $id = (int)$ids['visual-nested-and-title'];
    $before = editor_recovery_state($site, $id);
    $page = $all['pages'][$all['items']['Nested and title']['page']]['body'];
    bts_check(($all['items']['Nested and title']['buttons'] ?? []) === ['Restore all 2 blocks in “Nested and title”', 'Restore block 1 of “Nested and title”', 'Restore block 2 of “Nested and title”'],
        'A post with two found blocks offers Restore for each and Restore all (' . editor_recovery_show($all['items']['Nested and title']['buttons'] ?? []) . ')');
    $result = bts_request($site, '/admin/editor-recovery.php', $owner, editor_recovery_form($page, 'Restore block 2 of “Nested and title”'));
    bts_check($result['status'] === 302, 'Restore answers with a redirect (HTTP ' . $result['status'] . ')');
    $after = editor_recovery_state($site, $id);
    $expected = editor_recovery_replace($posts['visual-nested-and-title']['body'], 'See [the docs](https://example.com/docs) for more.', 'See [the docs](https://example.com/docs "Read the docs") for more.');
    bts_check($after['row']['content_body'] === $expected, 'Restore writes back exactly that block and changes no other byte of the text');
    bts_check(editor_recovery_other_columns($after['row']) === editor_recovery_other_columns($before['row']), 'Restore changes no other field of the post');
    bts_check($after['row']['content_hash'] === hash('sha256', $expected . "\n" . (string)$before['row']['content_front_matter']), 'The post\'s content hash describes the restored text');
    $newest = end($after['revisions']);
    bts_check(count($after['revisions']) === count($before['revisions']) + 1 && $newest['content_body'] === $posts['visual-nested-and-title']['body'] && $newest['status'] === 'published'
        && $after['all_revisions'] === $before['all_revisions'] + 1, 'Restore keeps the version before it as one revision of the post');
    $screen = bts_request($site, '/admin/editor-recovery.php', $owner);
    bts_check(str_contains($screen['body'], 'Restored 1 block in “Nested and title”'), 'The screen says what was restored');
    $all = editor_recovery_all_pages($site, $owner);
    $remaining = $all['items']['Nested and title']['blocks'] ?? [];
    bts_check(count($remaining) === 1 && str_contains($remaining[0]['changes'], 'Nesting') && $remaining[0]['state'] === 'found', 'The restored block is no longer listed; the other one still is');

    // Requests that must change nothing.
    $changedId = (int)$ids['changed-later'];
    $form = editor_recovery_post_form($all, 'Changed after loading');
    $state = editor_recovery_state($site, $changedId);
    $forged = $form;
    $forged['csrf_token'] = 'not-the-token';
    $refused = bts_request($site, '/admin/editor-recovery.php', $owner, $forged);
    unset($forged['csrf_token']);
    $missing = bts_request($site, '/admin/editor-recovery.php', $owner, $forged);
    bts_check($refused['status'] === 403 && $missing['status'] === 403, 'A request with a wrong or no token is refused (HTTP ' . $refused['status'] . ', ' . $missing['status'] . ')');
    bts_check(editor_recovery_state($site, $changedId) === $state, 'A refused request changes nothing');
    $added = $posts['changed-later']['body'] . "\nA paragraph the owner added.\n";
    bts_run($site, '$pdo->prepare(\'UPDATE `\' . $prefix . \'posts` SET content_body = ? WHERE id = ?\')->execute([$arguments[\'body\'], (int)$arguments[\'id\']]); bts_out(true);', ['body' => $added, 'id' => $changedId]);
    $changed = editor_recovery_state($site, $changedId);
    bts_request($site, '/admin/editor-recovery.php', $owner, $form);
    $screen = bts_request($site, '/admin/editor-recovery.php', $owner);
    bts_check(editor_recovery_state($site, $changedId) === $changed && str_contains($screen['body'], '“Changed after loading” changed after this page loaded, so nothing was restored.'),
        'A form for a post that changed after the page loaded changes nothing, and says so');
    $all = editor_recovery_all_pages($site, $owner);
    bts_request($site, '/admin/editor-recovery.php', $owner, editor_recovery_post_form($all, 'Changed after loading'));
    bts_check(editor_recovery_state($site, $changedId)['row']['content_body'] === $posts['changed-later']['revisions'][0]['body'] . "\nA paragraph the owner added.\n",
        'Read again, the block is restored and the paragraph added since is kept');
    $editedId = (int)$ids['edited-after'];
    $state = editor_recovery_state($site, $editedId);
    $forgery = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/editor-recovery.php';
        $row = bms_editor_recovery_row((int)$arguments['id']);
        $analysis = bms_editor_recovery_analyze($row);
        $unsure = array_values(array_filter($analysis['blocks'], static fn(array $block): bool => $block['state'] === 'unsure'))[0];
        // The plan the screen would show if the block were found.
        $plan = [(int)$unsure['ordinal'] => ['from' => $unsure['from'], 'to' => $unsure['to'], 'insert' => $unsure['insert'], 'original' => hash('sha256', (string)$unsure['original'])]];
        bts_out(['ordinal' => (int)$unsure['ordinal'], 'hash' => bms_link_recovery_content_hash(bms_database_row_to_content_page($row)), 'plan' => bms_editor_recovery_plan_fingerprint((int)$arguments['id'], $plan)]);
        PHP, ['id' => $editedId]);
    bts_request($site, '/admin/editor-recovery.php', $owner, ['csrf_token' => bts_token($screen['body']), 'post_id' => (string)$editedId, 'blocks' => (string)$forgery['ordinal'], 'content_hash' => $forgery['hash'], 'plan' => $forgery['plan']]);
    bts_check(editor_recovery_state($site, $editedId) === $state, 'A request to restore an unsure block changes nothing');
    $guest = [];
    $anonymous = bts_request($site, '/admin/editor-recovery.php', $guest);
    bts_check($anonymous['status'] === 302 && str_contains($anonymous['location'], 'login.php'), 'The screen asks a visitor to sign in');

    // Link Recovery and Editor Recovery agree.
    $linkScreen = editor_recovery_link_screen(bts_request($site, '/admin/link-recovery.php', $owner)['body']);
    bts_check(($linkScreen['found']['Agree, Editor Recovery first'] ?? []) === ['the owner'] && ($linkScreen['found']['Agree, Link Recovery first'] ?? []) === ['me', 'notes', 'up'],
        'Link Recovery lists the # links of the posts (' . editor_recovery_show([$linkScreen['found']['Agree, Editor Recovery first'] ?? null, $linkScreen['found']['Agree, Link Recovery first'] ?? null]) . ')');
    $all = editor_recovery_all_pages($site, $owner);
    bts_request($site, '/admin/editor-recovery.php', $owner, editor_recovery_post_form($all, 'Agree, Editor Recovery first'));
    $agreeId = (int)$ids['agree-editor-first'];
    bts_check(editor_recovery_state($site, $agreeId)['row']['content_body'] === $posts['agree-editor-first']['restored'], 'Restoring a block with # links here puts back its links\' addresses with it');
    $linkScreen = editor_recovery_link_screen(bts_request($site, '/admin/link-recovery.php', $owner)['body']);
    $all = editor_recovery_all_pages($site, $owner);
    bts_check(!isset($linkScreen['found']['Agree, Editor Recovery first']) && !isset($linkScreen['unknown']['Agree, Editor Recovery first']) && !isset($all['items']['Agree, Editor Recovery first']),
        'Then neither Link Recovery nor Editor Recovery lists them');
    foreach (['agree-links-first' => ['Agree, Link Recovery first', 'Restore “me” in “Agree, Link Recovery first”', 'me'], 'agree-title-links-first' => ['Agree, title after Link Recovery', 'Restore “the owner” in “Agree, title after Link Recovery”', 'the owner']] as $slug => [$title, $label, $link]) {
        $linksPage = bts_request($site, '/admin/link-recovery.php', $owner);
        bts_request($site, '/admin/link-recovery.php', $owner, editor_recovery_form($linksPage['body'], $label));
        $restoredLink = editor_recovery_state($site, (int)$ids[$slug])['row']['content_body'];
        $all = editor_recovery_all_pages($site, $owner);
        $blocks = $all['items'][$title]['blocks'] ?? [];
        bts_check(str_contains($restoredLink, '(mailto:owner@example.test)') && count($blocks) === 1 && $blocks[0]['state'] === 'found' && str_contains((string)$blocks[0]['now'], '(mailto:owner@example.test)'),
            $title . ': after Link Recovery puts back “' . $link . '”, the block is still found, shown with that address (' . editor_recovery_show($blocks) . ')');
        bts_request($site, '/admin/editor-recovery.php', $owner, editor_recovery_post_form($all, $title));
        $linkScreen = editor_recovery_link_screen(bts_request($site, '/admin/link-recovery.php', $owner)['body']);
        $all = editor_recovery_all_pages($site, $owner);
        bts_check(editor_recovery_state($site, (int)$ids[$slug])['row']['content_body'] === $posts[$slug]['restored'] && !isset($linkScreen['found'][$title]) && !isset($linkScreen['unknown'][$title]) && !isset($all['items'][$title]),
            $title . ': restoring the block keeps that address and puts back the rest; then neither screen lists it');
    }

    // Restore every found block of every post.
    $all = editor_recovery_all_pages($site, $owner);
    $pageBefore = editor_recovery_state($site, (int)$ids['about-page']);
    $restored = [];
    foreach ($posts as $slug => $post) {
        $item = $all['items'][$post['title']] ?? null;
        if ($item === null || $item['buttons'] === []) {
            continue;
        }
        $result = bts_request($site, '/admin/editor-recovery.php', $owner, editor_recovery_post_form($all, $post['title']));
        if ($post['restored'] !== null) {
            $restored[$slug] = $result['status'] === 302 && editor_recovery_state($site, (int)$ids[$slug])['row']['content_body'] === $post['restored'];
        }
    }
    $expectedPosts = array_keys(array_filter($posts, static fn(array $post): bool => $post['restored'] !== null && (!isset($post['kind']) || editor_recovery_expected()[$post['kind']] !== []) && !str_starts_with($post['title'], 'Agree')));
    $missed = array_values(array_diff($expectedPosts, array_keys(array_filter($restored))));
    bts_check($missed === [] && count($restored) === count($expectedPosts), 'Restoring every found block of each of ' . count($expectedPosts) . ' posts gives back exactly the text v0.8.7 was given (' . editor_recovery_show($missed) . ' differ)');
    $draft = editor_recovery_state($site, (int)$ids['draft-post'])['row'];
    $scheduledRow = editor_recovery_state($site, (int)$ids['scheduled-post'])['row'];
    bts_check($draft['status'] === 'draft' && $scheduledRow['status'] === 'scheduled' && (string)$scheduledRow['scheduled_at'] === '2031-01-01 00:00:00', 'A draft stays a draft and a scheduled post stays scheduled');
    $pageAfter = editor_recovery_state($site, (int)$ids['about-page']);
    $pageNewest = end($pageAfter['revisions']);
    bts_check(count($pageAfter['revisions']) === count($pageBefore['revisions']) + 1 && $pageNewest['content_body'] === $posts['about-page']['body'] && ($pageNewest['post_type'] ?? '') === 'page'
        && editor_recovery_other_columns($pageAfter['row']) === editor_recovery_other_columns($pageBefore['row']),
        'Restoring a Page\'s block keeps the Page as it was as a revision of the Page and changes no other field');
    $all = editor_recovery_all_pages($site, $owner);
    $left = [];
    foreach ($all['items'] as $title => $item) {
        $left[$title] = array_column($item['blocks'], 'state');
    }
    ksort($left);
    bts_check($left === ['Address typed later' => ['unsure'], 'Edited after' => ['unsure'], 'Edited in the save' => ['unsure'], 'Edited, then saved again' => ['unsure'], 'Figure deleted' => ['unsure'], 'Lines up twice' => ['unsure'], 'Moved later' => ['unsure'], 'Moved past two' => ['unsure', 'unsure'], 'Moved past two and a new one' => ['unsure', 'unsure'], 'Moved past two, beside an edit' => ['unsure', 'unsure', 'unsure'], 'Only address, edited' => ['unsure'], 'Only link, edited' => ['unsure'], 'Only list, edited' => ['unsure'], 'Steps with notes, edited' => ['unsure']], 'Nothing restored is listed again; the unsure blocks still are (' . editor_recovery_show($left) . ')');
    $edited = editor_recovery_state($site, $editedId)['row']['content_body'];
    bts_check(str_contains($edited, '- One C, written later') && str_contains($edited, '"Read the docs"'), 'Restoring the found block of a post with an unsure one leaves the unsure block as it is');
    $public = bts_request($site, '/stream/steps-in-parts/', $owner);
    bts_check($public['status'] === 200 && str_contains((string)preg_replace('/>\s+</', '><', $public['body']), '<ol><li>Stop<ul><li>the web server</li><li>the queue</li></ul></li><li>Copy</li><li>Start</li></ol>'), 'The public page shows a restored list of two kinds nested, as one list');
    $public = bts_request($site, '/stream/visual-link-title/', $owner);
    bts_check($public['status'] === 200 && str_contains($public['body'], 'title="Read the docs"'), 'The public page shows the restored link title');

    $empty = bts_site_start(['source' => $source]);
    $owner = bts_login($empty);
    $response = bts_request($empty, '/admin/editor-recovery.php', $owner);
    $screen = editor_recovery_read_screen($response['body']);
    bts_check($response['status'] === 200 && $screen['empty'] === 'No rewritten blocks were found.' && str_contains($response['body'], 'No Stream Post or Page has a revision') && !$screen['risk'],
        'A site without revisions says no rewritten blocks were found, with no Restore label');
    editor_recovery_seed($empty, ['owner-edit' => ['title' => 'Only edited', 'status' => 'published', 'type' => 'stream', 'body' => "One paragraph, edited.\n\n- One\n  - One A\n", 'revisions' => [['body' => "One paragraph.\n\n- One\n  - One A\n", 'status' => 'published']], 'restored' => null]]);
    $response = bts_request($empty, '/admin/editor-recovery.php', $owner);
    $screen = editor_recovery_read_screen($response['body']);
    bts_check($response['status'] === 200 && $screen['items'] === [] && $screen['empty'] === 'No rewritten blocks were found.' && str_contains($response['body'], 'No Stream Post or Page holds a block that the editor of v0.5.0 to v0.8.7 made')
        && ($screen['summary']['Posts and Pages with revisions'] ?? '') === '1' && !$screen['risk'] && $screen['next'] === '',
        'A site whose posts the owner only edited says no rewritten blocks were found, with no Restore label (' . editor_recovery_show($screen['summary']) . ')');
});

bts_section('Saves made by v0.5.0 to v0.8.5', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $base = bts_site($site)['base'];
    bts_run($site, edr_media_code(), ['media' => edr_media()]);
    $v085 = editor_recovery_v085($base);
    $originals = array_map(static fn(array $texts): string => $texts['original'], $v085);
    bts_check($originals === edr_corpus_v085($base), 'The fixture holds what v0.8.5 stored for each document of its corpus (' . count($v085) . ' documents)');
    $post = static fn(string $title, string $body, array $revisions): array => ['title' => $title, 'status' => 'published', 'type' => 'stream', 'body' => $body,
        'revisions' => array_map(static fn(string $text): array => ['body' => $text, 'status' => 'published'], $revisions), 'restored' => $revisions[0]];
    // Each document v0.8.5's editor rewrote: saved from Visual mode; from
    // Markdown mode, where that stored something else; and twice from Visual
    // mode, where the second save rewrote the first's text again.
    $posts = [];
    foreach ($v085 as $name => $texts) {
        $title = editor_recovery_title($name);
        if ($texts['visual'] !== $texts['original']) {
            $posts['visual-' . $name] = $post($title . ', saved by v0.8.5', $texts['visual'], [$texts['original']]);
        }
        if ($texts['markdown'] !== $texts['original'] && $texts['markdown'] !== $texts['visual']) {
            $posts['markdown-' . $name] = $post($title . ', saved by v0.8.5 from Markdown mode', $texts['markdown'], [$texts['original']]);
        }
        if ($texts['visual-twice'] !== $texts['visual']) {
            $posts['twice-' . $name] = $post($title . ', saved twice by v0.8.5', $texts['visual-twice'], [$texts['original'], $texts['visual']]);
        }
    }
    $ids = editor_recovery_seed($site, $posts);
    $owner = bts_login($site);
    $all = editor_recovery_all_pages($site, $owner);
    foreach ($posts as $slug => $item) {
        $blocks = $all['items'][$item['title']]['blocks'] ?? [];
        $first = (int)(editor_recovery_state($site, (int)$ids[$slug])['revisions'][0]['id'] ?? 0);
        bts_check($blocks !== [] && array_unique(array_column($blocks, 'state')) === ['found'] && !in_array(false, array_column($blocks, 'restore'), true) && array_unique(array_column($blocks, 'revision')) === [$first],
            $item['title'] . ': found, with Restore, from the revision before the first of its saves (' . editor_recovery_show(array_map(static fn(array $block): string => $block['state'] . ': ' . $block['changes'], $blocks)) . ')');
    }
    $restored = [];
    foreach ($posts as $slug => $item) {
        if (($all['items'][$item['title']]['buttons'] ?? []) === []) {
            continue;
        }
        $result = bts_request($site, '/admin/editor-recovery.php', $owner, editor_recovery_post_form($all, $item['title']));
        $restored[$slug] = $result['status'] === 302 && editor_recovery_state($site, (int)$ids[$slug])['row']['content_body'] === $item['restored'];
    }
    $missed = array_values(array_diff(array_keys($posts), array_keys(array_filter($restored))));
    bts_check($missed === [], 'Restoring each of the ' . count($posts) . ' posts gives back exactly the text v0.8.5 was given (' . editor_recovery_show($missed) . ' differ)');
    $all = editor_recovery_all_pages($site, $owner);
    bts_check($all['items'] === [], 'Nothing restored is listed again (' . editor_recovery_show(array_keys($all['items'])) . ')');
});

bts_section('An edit saved between Restore\'s checks and its write', static function () use ($source): void {
    $marker = sys_get_temp_dir() . '/bms-edit-before-write-' . bin2hex(random_bytes(4)) . '.json';
    $hook = bts_edit_before_write_hook($marker);
    try {
        $site = bts_site_start(['source' => $source, 'php_ini' => ['auto_prepend_file=' . $hook]]);
        $texts = editor_recovery_v087(bts_site($site)['base'])['link-title'];
        $ids = editor_recovery_seed($site, ['edited-meanwhile' => ['title' => 'Edited meanwhile', 'status' => 'published', 'type' => 'stream', 'body' => $texts['visual'],
            'revisions' => [['body' => $texts['original'], 'status' => 'published']], 'restored' => $texts['original']]]);
        $id = (int)$ids['edited-meanwhile'];
        $owner = bts_login($site);
        $form = editor_recovery_post_form(editor_recovery_all_pages($site, $owner), 'Edited meanwhile');
        $before = editor_recovery_state($site, $id);
        // The owner saves the post from another tab as Restore begins its write.
        $added = "\nA paragraph the owner saved from another tab.\n";
        file_put_contents($marker, json_encode(['id' => $id, 'body' => $texts['visual'] . $added]));
        $result = bts_request($site, '/admin/editor-recovery.php', $owner, $form);
        $after = editor_recovery_state($site, $id);
        $screen = bts_request($site, '/admin/editor-recovery.php', $owner);
        bts_check($result['status'] === 302 && !is_file($marker), 'The edit was saved after Restore\'s checks, as its write began (HTTP ' . $result['status'] . ')');
        bts_check($after['row']['content_body'] === $texts['visual'] . $added, 'The edit is kept: Restore wrote nothing over it');
        bts_check(count($after['revisions']) === count($before['revisions']) && $after['all_revisions'] === $before['all_revisions'], 'Restore keeps no revision, as it restored nothing');
        bts_check(str_contains($screen['body'], '“Edited meanwhile” changed after this page loaded, so nothing was restored.'), 'The screen says the post changed and nothing was restored');
        bts_request($site, '/admin/editor-recovery.php', $owner, editor_recovery_post_form(editor_recovery_all_pages($site, $owner), 'Edited meanwhile'));
        bts_check(editor_recovery_state($site, $id)['row']['content_body'] === $texts['original'] . $added, 'Read again, Restore puts the block back and keeps the edit');
    } finally {
        @unlink($hook);
        @unlink($marker);
    }
});

bts_section('A restore sends followers an Update', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'config' => ['activitypub_enabled' => '1']]);
    $base = bts_site($site)['base'];
    $v087 = editor_recovery_v087($base);
    $id = (int)bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Federated post', 'federated-post', 'published', 'stream', '', ?, '{}', 'database', 'database', 'Stream', 'stream', 'content/published/federated-post.md', NULL, '2026-02-01', NULL, ?, '2026-02-01 08:00:00', '2026-02-02 08:00:00', '2026-02-01 08:00:00')")
            ->execute([$owner, $arguments['body'], hash('sha256', $arguments['body'])]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, 'federated-post', 'Federated post', 'published', 'federated-post.md', 'content/revisions/federated-post/20260202-080000-published.md', ?, '{}', 'database', ?, ?, '2026-02-02 08:00:00')")
            ->execute([$id, $arguments['original'], hash('sha256', $arguments['original']), $owner]);
        // Followers have it: a live publication generation and one accepted follower.
        $object = $arguments['base'] . '/activitypub/objects/' . $id;
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_local_objects` (post_id, object_uri, object_type, content_hash, last_object_json, last_human_url, publication_generation, transition_sequence, published_at, updated_at, deleted_at, created_at) VALUES (?, ?, 'Note', ?, ?, ?, 1, 1, '2026-02-01 08:00:00', '2026-02-01 08:00:00', NULL, '2026-02-01 08:00:00')")
            ->execute([$id, $object, hash('sha256', $arguments['original']), json_encode(['id' => $object, 'type' => 'Note']), $arguments['base'] . '/stream/federated-post/']);
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_publication_events` (post_id, publication_generation, object_uri, event_type, activity_uri, source, content_hash, state_json, payload_json, transition_fingerprint, status, created_at, processed_at) VALUES (?, 1, ?, 'published', ?, 'database_upsert', '', '{}', ?, ?, 'completed', '2026-02-01 08:00:00', '2026-02-01 08:00:01')")
            ->execute([$id, $object, $arguments['base'] . '/activitypub/activities/create/' . $id, json_encode(['type' => 'Create', 'object' => ['id' => $object]]), hash('sha256', 'federated-post')]);
        $pdo->exec('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES ('https://follower.fixture.test/users/fay', 'Person', 'fay', 'Fay', 'https://follower.fixture.test/users/fay/inbox', NULL, 'https://follower.fixture.test/users/fay#main-key', 'fixture', 'https://follower.fixture.test/users/fay', '{}', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, 'https://follower.fixture.test/users/fay', 'https://follower.fixture.test/follows/1', 0, 'accepted', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([(int)$pdo->lastInsertId()]);
        if (function_exists('bms_stream_sort_keys_fill')) {
            bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
        }
        bts_out($id);
        PHP, ['body' => $v087['nested-list']['visual'], 'original' => $v087['nested-list']['original'], 'base' => $base]);
    $owner = bts_login($site);
    $deliveries = static fn(): int => (int)bts_run($site, 'bts_out((int)$pdo->query("SELECT COUNT(*) FROM `" . $prefix . "activitypub_deliveries` WHERE delivery_type = \'publication\'")->fetchColumn());');
    $before = $deliveries();
    $page = bts_request($site, '/admin/editor-recovery.php', $owner);
    $result = bts_request($site, '/admin/editor-recovery.php', $owner, editor_recovery_form($page['body'], 'Restore block 1 of “Federated post”'));
    $event = (array)bts_run($site, '$statement = $pdo->prepare("SELECT e.event_type, e.payload_json, p.content_body FROM `" . $prefix . "activitypub_publication_events` e JOIN `" . $prefix . "posts` p ON p.id = e.post_id WHERE e.post_id = ? AND e.status <> \'observed\' ORDER BY e.id DESC LIMIT 1"); $statement->execute([(int)$arguments["id"]]); bts_out($statement->fetch(PDO::FETCH_ASSOC) ?: []);', ['id' => $id]);
    $payload = json_decode((string)($event['payload_json'] ?? ''), true);
    bts_check($result['status'] === 302 && ($event['content_body'] ?? '') === $v087['nested-list']['original'], 'The restore puts the nested list back');
    bts_check(($event['event_type'] ?? '') === 'updated' && ($payload['type'] ?? '') === 'Update' && $deliveries() === $before + 1,
        'Restoring a block of a post followers have records an Update for its follower (' . ($event['event_type'] ?? 'no event') . ', ' . ($deliveries() - $before) . ' delivery)');
    $content = (string)($payload['object']['content'] ?? '');
    bts_check(substr_count($content, '<ul') === 3, 'The Update carries the restored text, its nested lists included (' . substr_count($content, '<ul') . ' lists)');
});

bts_section('Long histories, very long posts, and revisions the port cannot read', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $base = bts_site($site)['base'];
    $nested = editor_recovery_v087($base)['nested-list'];
    // Blocks joined as v0.8.7 saved them: one blank line apart, framed with line breaks.
    $join = static fn(string ...$parts): string => "\n" . implode("\n\n", array_map(static fn(string $part): string => trim($part, "\n"), $parts)) . "\n";
    $post = static fn(string $title, string $body, array $revisions): array =>
        ['title' => $title, 'status' => 'published', 'type' => 'stream', 'body' => $body, 'revisions' => $revisions, 'restored' => null];
    // A post's revisions, oldest first: the first save rewrote its nested
    // list, and each later save changed only the note below it.
    $history = static function (int $saves, string $above = '') use ($nested, $join): array {
        $parts = static fn(string $list, string $note): array => array_values(array_filter([$above, $list, $note], static fn(string $part): bool => $part !== ''));
        $revisions = [['body' => $join(...$parts($nested['original'], 'Note 0.')), 'status' => 'published']];
        for ($k = 1; $k < $saves; $k++) {
            $revisions[] = ['body' => $join(...$parts($nested['visual'], 'Note ' . $k . '.')), 'status' => 'published'];
        }
        return $revisions;
    };
    $essay = '';
    for ($i = 0; $i < 300; $i++) {
        $essay .= ($i > 0 ? "\n\n" : '') . 'Paragraph ' . $i . ' of a long essay, with enough words in it to make it about three hundred and fifty bytes long, as an ordinary paragraph of an essay is when it is written out in full sentences by its author. It goes on for a second sentence, so that thirty revisions of the essay hold more text than is read for one post.';
    }
    $long = static function (string $where): string {
        $text = [];
        for ($i = 0; $i < 1000; $i++) {
            $text[] = 'Paragraph ' . $i . ' ' . $where . ' the list.';
        }
        return implode("\n\n", $text);
    };
    $longOriginal = $join($long('before'), $nested['original'], $long('after'));
    $posts = [
        // Exactly as many revisions as are read: the oldest, before the rewrite, is read too.
        'all-read' => $post('Five hundred revisions', $join($nested['visual'], 'Note 500.'), $history(500)),
        // One more: the oldest is not read.
        'too-many-revisions' => $post('Five hundred and one revisions', $join($nested['visual'], 'Note 501.'), $history(501)),
        // 30 revisions of about 95 KB: more text than is read for one post.
        'too-much-text' => $post('Long revisions', $join($essay, $nested['visual'], 'Note 30.'), $history(30, $essay)),
        // About 4,000 lines: more than are lined up line by line.
        'very-long' => $post('A very long post', $join($long('before'), $nested['visual'], $long('after')), [['body' => $longOriginal, 'status' => 'published']]),
        // The newest revision holds a NUL character, which the port does not read.
        'unreadable' => $post('A revision the port cannot read', $join($nested['visual'], 'Note 2.'), [['body' => $join($nested['original'], 'Note 0.'), 'status' => 'published'], ['body' => $join($nested['visual'], "Note\0 1."), 'status' => 'published']]),
    ];
    $ids = editor_recovery_seed($site, $posts);
    bts_check(strlen($essay) > 90000 && array_sum(array_map(static fn(array $revision): int => strlen($revision['body']), $posts['too-much-text']['revisions'])) > 2 * 1048576 && substr_count($longOriginal, "\n") > 4000,
        'The fixture has posts of 500 and 501 revisions, 30 revisions of more than 2 MB in all, and a post of more than 4,000 lines');
    $owner = bts_login($site);
    $all = editor_recovery_all_pages($site, $owner);
    $items = $all['items'];
    bts_check(array_filter($all['pages'], static fn(array $page): bool => $page['status'] !== 200) === [], 'Every page answers 200 (' . count($all['pages']) . ' pages)');
    $unread = 'Only this post’s newest revisions were compared';
    $hasNote = static fn(array $item, string $start): bool => array_filter($item['notes'], static fn(string $note): bool => str_starts_with($note, $start)) !== [];
    $describe = static fn(?array $item): string => $item === null ? 'not listed' : editor_recovery_show(['blocks' => array_map(static fn(array $block): string => $block['state'] . ': ' . $block['changes'], $item['blocks']), 'buttons' => $item['buttons'], 'notes' => $item['notes']]);

    $item = $items['Five hundred revisions'] ?? null;
    bts_check($item !== null && count($item['blocks']) === 1 && $item['blocks'][0]['state'] === 'found' && str_contains($item['blocks'][0]['changes'], 'Nesting')
        && $item['blocks'][0]['restore'] && str_contains($item['blocks'][0]['original'], "\n  - One A\n") && $item['notes'] === [],
        'A post with 500 revisions is read back to the oldest: its flattened list is found, with Restore and no note (' . $describe($item) . ')');
    foreach (['Five hundred and one revisions' => 'too-many-revisions', 'Long revisions' => 'too-much-text'] as $title => $slug) {
        $item = $items[$title] ?? null;
        bts_check($item !== null && $item['blocks'] === [] && $item['buttons'] === [] && $hasNote($item, $unread)
            && in_array('/admin/revisions.php?post_id=' . (int)$ids[$slug], array_map(static fn(string $href): string => (string)preg_replace('#^https?://[^/]+#', '', $href), $item['links']), true),
            ($slug === 'too-many-revisions' ? 'A post with more revisions than are read' : 'A post with more revision text than is read') . ' is listed with no blocks and no Restore, saying its older revisions were not compared, with a link to its revisions (' . $describe($item) . ')');
    }
    $named = static fn(?array $item, string $text): bool => $item !== null && array_filter($item['notes'], static fn(string $note): bool => str_contains($note, $text)) !== [];
    bts_check($named($items['Five hundred and one revisions'] ?? null, 'A block the editor of v0.5.0 to v0.8.7 rewrote in an older save is not listed here;'),
        'The note beside a post whose older revisions were not compared names the editor of v0.5.0 to v0.8.7');
    bts_check($named($items['A revision the port cannot read'] ?? null, 'cannot convert as the editor of v0.5.0 to v0.8.7 did,'),
        'The note beside a post with a revision the port cannot read names the editor of v0.5.0 to v0.8.7');
    $item = $items['A revision the port cannot read'] ?? null;
    bts_check($item !== null && $item['blocks'] === [] && $item['buttons'] === [] && $hasNote($item, 'One of this post’s revisions holds text this check cannot convert'),
        'A post with a revision the port cannot read is listed with no blocks and no Restore, saying revisions older than it were not compared (' . $describe($item) . ')');
    $item = $items['A very long post'] ?? null;
    bts_check($item !== null && count($item['blocks']) === 1 && $item['blocks'][0]['state'] === 'found' && str_contains($item['blocks'][0]['changes'], 'Nesting') && $item['blocks'][0]['restore'] && $item['notes'] === [],
        'A post of more than 4,000 lines has its flattened list found, with Restore (' . $describe($item) . ')');

    if ($item !== null && $item['buttons'] !== []) {
        $id = (int)$ids['very-long'];
        $before = editor_recovery_state($site, $id);
        $result = bts_request($site, '/admin/editor-recovery.php', $owner, editor_recovery_form($all['pages'][$item['page']]['body'], 'Restore block 1 of “A very long post”'));
        $after = editor_recovery_state($site, $id);
        bts_check($result['status'] === 302 && $after['row']['content_body'] === $longOriginal && count($after['revisions']) === count($before['revisions']) + 1
            && end($after['revisions'])['content_body'] === $before['row']['content_body'] && editor_recovery_other_columns($after['row']) === editor_recovery_other_columns($before['row']),
            'Restore in the very long post puts back exactly the list, keeps the version before as a revision, and changes no other field');
    }
});

bts_section('Editor recovery with a large archive at memory_limit=128M', static function () use ($source, $largeCount): void {
    $hook = sys_get_temp_dir() . '/bms-editor-recovery-hook-' . bin2hex(random_bytes(4)) . '.php';
    $log = $hook . '.log';
    file_put_contents($hook, "<?php\nregister_shutdown_function(static function (): void {\n    file_put_contents(" . var_export($log, true) . ", json_encode(['id' => (string)(\$_SERVER['HTTP_X_BMS_MEASURE_ID'] ?? ''), 'script' => (string)(\$_SERVER['SCRIPT_FILENAME'] ?? ''), 'peak' => memory_get_peak_usage()]) . \"\\n\", FILE_APPEND | LOCK_EX);\n});\n");
    try {
        // Without the opcode cache, so that the peak counts the compiled code
        // too, as on a host that has no cache.
        $site = bts_site_start(['source' => $source, 'php_ini' => ['memory_limit=128M', 'max_execution_time=120', 'opcache.enable=0', 'auto_prepend_file=' . $hook]]);
        // Posts numbered 0 to count - 1, each with one revision. A run of
        // 1,000 posts in the middle has revisions the owner changed by hand:
        // nothing to find. Every other post holds what v0.8.7 made of its
        // revision: a flat list and a link without its title.
        $cleanFrom = intdiv($largeCount, 3);
        $cleanTo = $cleanFrom + 1000;
        $filler = str_repeat('A sentence that fills out an ordinary archived post. ', 19) . 'A sentence that fills out an ordinary archived post.';
        $marks = (array)bts_run($site, <<<'PHP'
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
            $sequence = '(SELECT a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 10000 * f.d AS n FROM ' . $digits . ' a CROSS JOIN ' . $digits . ' b CROSS JOIN ' . $digits . ' c CROSS JOIN ' . $digits . ' e CROSS JOIN ' . $digits . ' f) seq';
            $clean = ".\n\n- One\n  - One A\n- Two\n\nSee [the docs](https://example.com/docs \"Read the docs\") for more.\n\n" . $arguments['filler'] . "\n";
            $rewritten = ".\n\n- One\n- One A\n- Two\n\nSee [the docs](https://example.com/docs) for more.\n\n" . $arguments['filler'] . "\n";
            $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) '
                . "SELECT ?, CONCAT('Archived post ', seq.n), CONCAT('archived-post-', seq.n), 'published', 'stream', '', CONCAT(?, seq.n, IF(seq.n >= ? AND seq.n < ?, ?, ?)), "
                . "'{}', 'database', 'database', 'Stream', 'stream', CONCAT('content/published/archived-post-', seq.n, '.md'), NULL, '2020-01-01', NULL, SHA2(CONCAT('archived-post-', seq.n), 256), '2020-01-01 00:00:00', '2020-01-01 00:00:00', '2020-01-01 00:00:00' "
                . 'FROM ' . $sequence . ' WHERE seq.n < ? ORDER BY seq.n')->execute([$owner, "\nArchived post ", (int)$arguments['clean_from'], (int)$arguments['clean_to'], $clean, $rewritten, (int)$arguments['count']]);
            $pdo->prepare('INSERT INTO `' . $prefix . 'revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) '
                . "SELECT id, slug, title, 'published', CONCAT(slug, '.md'), CONCAT('content/revisions/', slug, '/20250601-000000-published.md'), "
                . "IF(LOCATE(?, content_body) > 0, REPLACE(content_body, CONCAT(title, '.'), CONCAT(title, ', first draft.')), REPLACE(REPLACE(content_body, ?, ?), ?, ?)), "
                . "'{}', 'database', 'x', author_id, '2025-06-01 00:00:00' FROM `" . $prefix . 'posts` ORDER BY id')
                ->execute(['Read the docs', "- One\n- One A", "- One\n  - One A", 'docs) for more', 'docs "Read the docs") for more']);
            $first = $pdo->prepare('SELECT id FROM `' . $prefix . 'posts` WHERE slug = ?');
            $first->execute(['archived-post-' . (int)$arguments['clean_to']]);
            $cleanStart = (int)$first->fetchColumn();
            $oldest = (int)$pdo->query('SELECT id FROM `' . $prefix . 'posts` ORDER BY id ASC LIMIT 1 OFFSET 20')->fetchColumn();
            bts_out(['clean_start' => $cleanStart, 'oldest' => $oldest]);
            PHP, ['count' => $largeCount, 'clean_from' => $cleanFrom, 'clean_to' => $cleanTo, 'filler' => $filler]);
        $owner = bts_login($site);
        $measure = static function (string $path) use ($site, $log, &$owner): array {
            $id = bin2hex(random_bytes(8));
            $started = microtime(true);
            $response = bts_request($site, $path, $owner, null, ['headers' => ['X-Bms-Measure-Id: ' . $id], 'timeout' => 180]);
            $seconds = microtime(true) - $started;
            $peak = 0;
            for ($attempt = 0; $attempt < 100 && $peak === 0; $attempt++) {
                clearstatcache();
                foreach (is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $line) {
                    $entry = json_decode($line, true);
                    if (is_array($entry) && ($entry['id'] ?? '') === $id && str_ends_with((string)($entry['script'] ?? ''), 'editor-recovery.php')) {
                        $peak = max($peak, (int)($entry['peak'] ?? 0));
                    }
                }
                if ($peak === 0) {
                    usleep(50000);
                }
            }
            return ['status' => $response['status'], 'peak' => $peak, 'seconds' => $seconds, 'body' => $response['body'], 'screen' => editor_recovery_read_screen($response['body'])];
        };
        $measure('/admin/editor-recovery.php');
        $results = [];
        $results['first page'] = $measure('/admin/editor-recovery.php');
        $results['next page'] = $measure($results['first page']['screen']['next'] !== '' ? html_entity_decode($results['first page']['screen']['next'], ENT_QUOTES, 'UTF-8') : '/admin/editor-recovery.php?before=1');
        $results['page of posts without results'] = $measure('/admin/editor-recovery.php?before=' . (int)$marks['clean_start']);
        $results['last page'] = $measure('/admin/editor-recovery.php?before=' . (int)$marks['oldest']);
        foreach ($results as $label => $result) {
            bts_check($result['status'] === 200 && $result['peak'] > 0 && $result['peak'] < EDITOR_RECOVERY_MEMORY_CEILING,
                'The ' . $label . ' answers 200 with ' . number_format($largeCount) . ' posts below ' . (EDITOR_RECOVERY_MEMORY_CEILING / 1048576) . ' MB (HTTP ' . $result['status'] . ', peak ' . number_format($result['peak'] / 1048576, 1) . ' MB, ' . number_format($result['seconds'], 2) . ' s)');
        }
        $blocks = static fn(array $result): int => array_sum(array_map(static fn(array $item): int => count($item['blocks']), $result['screen']['items']));
        foreach (['first page', 'next page', 'last page'] as $label) {
            $result = $results[$label];
            bts_check(count($result['screen']['items']) === 20 && $blocks($result) === 40 && ($result['screen']['summary']['Rewritten blocks on this page'] ?? '') === '40 found, 0 unsure',
                'The ' . $label . ' lists 20 posts with their 2 found blocks each (' . count($result['screen']['items']) . ' posts, ' . $blocks($result) . ' blocks)');
        }
        bts_check(($results['first page']['screen']['summary']['Posts and Pages with revisions'] ?? '') === (string)$largeCount, 'The summary counts all ' . number_format($largeCount) . ' posts');
        bts_check(array_key_first($results['first page']['screen']['items']) === 'Archived post ' . ($largeCount - 1) && array_key_first($results['next page']['screen']['items']) === 'Archived post ' . ($largeCount - 21),
            'Older posts continues where the first page ended (' . array_key_first($results['next page']['screen']['items']) . ')');
        $quiet = $results['page of posts without results'];
        bts_check($quiet['screen']['items'] === [] && $quiet['screen']['empty'] === 'None in these posts.' && $quiet['screen']['next'] !== '' && $quiet['screen']['pager'] === '400 of ' . $largeCount . ' posts checked on this page',
            'A page of posts without results stops after 400 posts, says none were found there, and links to older posts (' . $quiet['screen']['pager'] . ')');
        bts_check(str_contains((string)$quiet['body'], 'No post checked on this page holds a block that the editor of v0.5.0 to v0.8.7 rewrote.'), 'That page names the editor of v0.5.0 to v0.8.7');
        bts_check($results['last page']['screen']['next'] === '' && array_key_last($results['last page']['screen']['items']) === 'Archived post 0', 'The last page ends with the oldest post and offers no older posts');
    } finally {
        @unlink($hook);
        @unlink($log);
    }
});

bts_finish('Editor recovery test');
