<?php
/**
 * Link recovery test (Work 59D, M16).
 *
 * v0.8.7 wrote mailto:, relative and image addresses as # whenever a post was
 * saved from the full Admin editor. Admin → System → Link Recovery lists the
 * links and images that point at #, with the address an earlier revision had
 * in their place, and puts one back only when the owner asks.
 *
 * In a disposable install, with posts whose current Markdown is what
 * v0.8.7's own editor saved (its conversion, run in Chrome, gave the bodies
 * below) and whose revisions hold the originals, in the format v0.8.7 wrote
 * them:
 *
 * - the screen lists each # link with its original and the revision it came
 *   from: a link whose text changed spacing or emphasis, two links with the
 *   same text, a revision older than one that already had #, a scheduled
 *   post's revision recorded without a post id, a revision kept as a file,
 *   and a Page; it lists a link no revision explains as Original unknown,
 *   and a link that could be either of two earlier links as unsure, without
 *   Restore; links that share a text are told apart by the words around
 *   them, so one whose paragraph moved, or went and gave way to another, is
 *   unsure and not found with another link's address, also where the lines
 *   are the same and only the headings over them tell, and the sentence each
 *   stands in, and stood in, is shown, with the line before it where that is
 *   what tells; a link inside square brackets has its address too, and a link
 *   after a bracket left open in a very long paragraph is listed; # inside
 *   code, and Trash, are not listed;
 * - Restore of one link, and of every link of a post, writes back exactly
 *   those addresses, keeps the version before as a revision, and changes no
 *   other byte of the post or any other field;
 * - a Page's link is restored the same way, and the version before is kept
 *   as a revision of the Page (Work 65E); a Page saved from the Page editor
 *   keeps the version before the save as a revision, so an address the save
 *   turned into # is found there and restored;
 * - a request without a valid token, a form for a post that changed after
 *   the page loaded, and a request for an unsure link change nothing; an
 *   edit saved after Restore's checks, as its write begins, is kept: Restore
 *   writes nothing, keeps no revision, and says the post changed;
 * - a site without # links says so;
 * - with about 15,000 posts that each have a # link and a revision, at
 *   memory_limit=128M, the first, second and last pages answer 200 and stay
 *   well below the limit.
 *
 * BMS_LINK_RECOVERY_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit.
 * BMS_LINK_RECOVERY_LARGE_POSTS sets the size of the large archive (15,000 by
 * default). Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_LINK_RECOVERY_TEST_SOURCE') ?: dirname(__DIR__);
$largeCount = max(2000, (int)(getenv('BMS_LINK_RECOVERY_LARGE_POSTS') ?: 15000));
const LINK_RECOVERY_MEMORY_CEILING = 48 * 1024 * 1024;

/**
 * The items: current Markdown as v0.8.7 saved it, and what its revisions
 * held. 'revisions' are oldest first; null post_id records a revision without
 * a post id, as a scheduled post's save does; 'file' keeps the revision as a
 * file under content/revisions/ instead of in the database. A Page's
 * revision is one a save kept since Pages keep revisions, so it records the
 * Page's post type where the revisions table has that column.
 */
function link_recovery_fixture(): array
{
    return [
        'v087-post' => [
            'title' => 'Mail and archive', 'status' => 'published', 'type' => 'stream',
            // v0.8.7 kept the titled mailto: link as text, wrote the other
            // addresses as #, split the list item at its link, and the owner
            // later changed "Write to" to "Please write to".
            'body' => "\nPlease write to [me](mailto:me@example.test \"Mail me\") or read [the archive](#). See [home](https://example.test/) too.\n\n![Image](#)\n\n- a\n\n[**Contact**](#)\n\nitem\n- [tel](#)\n",
            'revisions' => [
                ['body' => "\nWrite to [me](mailto:me@example.test \"Mail me\") or read [the archive](archive/2024/). See [home](https://example.test/) too.\n\n![](media/pic.png)\n\n- a [__Contact__](contact.html) item\n- [tel](tel:+15550100)\n", 'status' => 'published'],
            ],
            'expect' => [['the archive', 'found', 'archive/2024/'], ['Image', 'found', 'media/pic.png'], ['**Contact**', 'found', 'contact.html'], ['tel', 'found', 'tel:+15550100']],
        ],
        'twice-here' => [
            'title' => 'Twice here', 'status' => 'draft', 'type' => 'stream',
            'body' => "\nSay [here](#) and then say [here](#) again.\n",
            'revisions' => [
                ['body' => "\nSay [here](mailto:first@example.test) and then\nsay [here](notes/second.html) again.\n", 'status' => 'draft'],
                // A later save of the damaged text: this revision has # too.
                ['body' => "\nSay [here](#) and then say [here](#) again.\n", 'status' => 'draft'],
            ],
            'expect' => [['here', 'found', 'mailto:first@example.test'], ['here', 'found', 'notes/second.html']],
        ],
        'two-x' => [
            'title' => 'Two x', 'status' => 'published', 'type' => 'stream',
            'body' => "\nOne [x](#) or [x](#).\n",
            'revisions' => [['body' => "\nOne [x](mailto:a@example.test) or [x](mailto:b@example.test).\n", 'status' => 'published']],
            'expect' => [['x', 'found', 'mailto:a@example.test'], ['x', 'found', 'mailto:b@example.test']],
        ],
        'ambiguous' => [
            'title' => 'Ambiguous', 'status' => 'published', 'type' => 'stream',
            'body' => "\nOnly [x](#) now.\n",
            'revisions' => [['body' => "\nEither [x](mailto:a@example.test) or [x](mailto:b@example.test).\n", 'status' => 'published']],
            'expect' => [['x', 'unsure', 'mailto:a@example.test mailto:b@example.test']],
        ],
        'code-and-real' => [
            'title' => 'Code and real', 'status' => 'published', 'type' => 'stream',
            'body' => "\nCode `[c](mailto:c@example.test)` stays and [real](#) goes.\n",
            'revisions' => [['body' => "\nCode `[c](mailto:c@example.test)` stays and [real](mailto:r@example.test) goes.\n", 'status' => 'published']],
            'expect' => [['real', 'found', 'mailto:r@example.test']],
        ],
        'linked-logo' => [
            'title' => 'Linked logo', 'status' => 'published', 'type' => 'stream',
            // v0.8.7 broke a linked image into this; no revision has it.
            'body' => "\nLinked [!\\[Logo\\](#)](#) image.\n",
            'revisions' => [['body' => "\nLinked [![Logo](media/logo.png)](about/) image.\n", 'status' => 'published']],
            'expect' => [['!\\[Logo\\', 'unknown', '']],
        ],
        'no-revisions' => [
            'title' => 'No revisions', 'status' => 'published', 'type' => 'stream',
            'body' => "\nCreated with [a link](#) from the Link button.\n",
            // A revision of an earlier post with this slug, recorded before
            // this one was created, is not this post's.
            'revisions' => [['body' => "\nCreated with [a link](mailto:old@example.test) long ago.\n", 'status' => 'published', 'post_id' => null, 'created_at' => '2024-01-01 00:00:00']],
            'expect' => [['a link', 'unknown', '']],
        ],
        'scheduled-post' => [
            'title' => 'Scheduled post', 'status' => 'scheduled', 'type' => 'stream',
            'body' => "\nLater [mail](#).\n",
            'revisions' => [['body' => "\nLater [mail](mailto:later@example.test).\n", 'status' => 'draft', 'post_id' => null]],
            'expect' => [['mail', 'found', 'mailto:later@example.test']],
        ],
        'file-revision' => [
            'title' => 'File revision', 'status' => 'published', 'type' => 'stream',
            'body' => "\nOld [page](#).\n",
            'revisions' => [['body' => "\nOld [page](old/page.html).\n", 'status' => 'published', 'file' => true]],
            'expect' => [['page', 'found', 'old/page.html']],
        ],
        'contact-page' => [
            'title' => 'Contact page', 'status' => 'published', 'type' => 'page',
            'body' => "\n[Email](#) us.\n",
            'revisions' => [['body' => "\n[Email](mailto:page@example.test) us.\n", 'status' => 'published']],
            'expect' => [['Email', 'found', 'mailto:page@example.test']],
        ],
        'about-page' => [
            'title' => 'About page', 'status' => 'published', 'type' => 'page',
            'body' => "\nBack [Home](#).\n",
            'revisions' => [],
            'expect' => [['Home', 'unknown', '']],
        ],
        'open-bracket' => [
            'title' => 'Open bracket', 'status' => 'published', 'type' => 'stream',
            // A "[" that is never closed, in a paragraph of about 30 KB.
            'body' => "\nThings to do [never closed " . str_repeat("and some more words in one long line\n", 850) . "\nAsk [Anna](#).\n",
            'revisions' => [['body' => "\nThings to do [never closed " . str_repeat("and some more words in one long line\n", 850) . "\nAsk [Anna](mailto:anna@example.test).\n", 'status' => 'published']],
            'expect' => [['Anna', 'found', 'mailto:anna@example.test']],
        ],
        'inside-brackets' => [
            'title' => 'Inside brackets', 'status' => 'published', 'type' => 'stream',
            // The editor took the first "[" for the link's own and left it out.
            'body' => "\nIt says [see the minutes](#) for more] there.\n",
            'revisions' => [['body' => "\nIt says [see [the minutes](docs/minutes.html) for more] there.\n", 'status' => 'published']],
            'expect' => [['see the minutes', 'found', 'docs/minutes.html']],
        ],
        'code-only' => [
            'title' => 'Code only', 'status' => 'published', 'type' => 'stream',
            'body' => "\nWrite `[c](#)` like this:\n\n```\n[d](#)\n```\n",
            'revisions' => [],
            'expect' => [],
        ],
        'in-trash' => [
            'title' => 'In Trash', 'status' => 'trash', 'type' => 'stream',
            'body' => "\nTrashed [t](#).\n",
            'revisions' => [],
            'expect' => [],
        ],
    ];
}

/**
 * Posts with links that share a text, or that stand among other words than
 * in the revision: as link_recovery_fixture() gives its items.
 */
function link_recovery_shared_texts(): array
{
    return [
        // The owner moved the map's paragraph up: in order, the first
        // [here] would get the mail address and the second the map's.
        'moved-up' => [
            'title' => 'Moved up', 'status' => 'published', 'type' => 'stream',
            'body' => "\nThe map is [here](#).\n\nFor tickets, write to us [here](#).\n\nBye.\n",
            'revisions' => [['body' => "\nFor tickets, write to us [here](mailto:tickets@example.test).\n\nThe map is [here](map/).\n\nBye.\n", 'status' => 'published']],
            'expect' => [['here', 'unsure', 'map/'], ['here', 'unsure', 'mailto:tickets@example.test']],
        ],
        // One paragraph taken out and a new one written.
        'one-out-one-in' => [
            'title' => 'One out, one in', 'status' => 'published', 'type' => 'stream',
            'body' => "\nThe map is [here](#).\n\nNews is [here](https://example.org/news).\n",
            'revisions' => [['body' => "\nFor tickets, write to us [here](mailto:tickets@example.test).\n\nThe map is [here](map/).\n", 'status' => 'published']],
            'expect' => [['here', 'unsure', 'map/']],
        ],
        // The same in the save that wrote #: no revision has the new link's address.
        'another-link' => [
            'title' => 'Another link', 'status' => 'published', 'type' => 'stream',
            'body' => "\nThe map is [here](#).\n",
            'revisions' => [['body' => "\nFor tickets, write to us [here](mailto:tickets@example.test).\n", 'status' => 'published']],
            'expect' => [['here', 'unsure', 'mailto:tickets@example.test']],
        ],
        // A later revision has # for the map too, and another [here] now stands in its place.
        'own-place-had-none' => [
            'title' => 'Its own place had none', 'status' => 'published', 'type' => 'stream',
            'body' => "\nNews is [here](https://example.org/news).\n\nThe map is [here](#).\n",
            'revisions' => [
                ['body' => "\nNews is [here](https://example.org/news).\n\nThe map is [here](map/).\n", 'status' => 'published'],
                ['body' => "\nThe map is [here](#).\n\nNews is [here](https://example.org/news).\n", 'status' => 'published'],
            ],
            'expect' => [['here', 'found', 'map/']],
        ],
        // The same line under two headings, the two parts swapped. Restored
        // by order, each would get the other's address.
        'two-headings' => [
            'title' => 'Two headings', 'status' => 'published', 'type' => 'stream',
            'body' => "\n## Tuesday\n\nThe slides are [here](#).\n\n## Monday\n\nThe slides are [here](#).\n\nBring a coat.\n",
            'revisions' => [['body' => "\n## Monday\n\nThe slides are [here](mon/).\n\n## Tuesday\n\nThe slides are [here](tue/).\n\nBring a coat.\n", 'status' => 'published']],
            'expect' => [['here', 'unsure', 'tue/'], ['here', 'unsure', 'mon/ tue/']],
        ],
        // Monday taken out and Wednesday written, its link stored as # too:
        // Tuesday's address fits Wednesday's line as well, which stands last now.
        'next-week' => [
            'title' => 'Next week', 'status' => 'published', 'type' => 'stream',
            'body' => "\n## Tuesday\n\nThe slides are [here](#).\n\n## Wednesday\n\nThe slides are [here](#).\n",
            'revisions' => [['body' => "\n## Monday\n\nThe slides are [here](mon/).\n\n## Tuesday\n\nThe slides are [here](tue/).\n", 'status' => 'published']],
            'expect' => [['here', 'unsure', 'tue/'], ['here', 'unsure', 'tue/']],
        ],
        // The same lines in the same places, with an edit before and after them.
        'headings-kept' => [
            'title' => 'Headings kept', 'status' => 'published', 'type' => 'stream',
            'body' => "\nThis week, edited.\n\n## Monday\n\nThe slides are [here](#).\n\n## Tuesday\n\nThe slides are [here](#).\n\nBring a coat and a hat.\n",
            'revisions' => [['body' => "\nThis week.\n\n## Monday\n\nThe slides are [here](mon/).\n\n## Tuesday\n\nThe slides are [here](tue/).\n\nBring a coat.\n", 'status' => 'published']],
            'expect' => [['here', 'found', 'mon/'], ['here', 'found', 'tue/']],
        ],
        // A link's text over two lines, after a line that begins with ``` and
        // is no fence; and a table whose lines the editor joined.
        'backticks-first' => [
            'title' => 'Backticks first', 'status' => 'published', 'type' => 'stream',
            'body' => "```npm install``` is all there is, then you [set\nit up](#) once.\n",
            'revisions' => [['body' => "```npm install``` is all there is, then you [set\nit up](docs/setup.html) once.\n", 'status' => 'published']],
            'expect' => [['set it up', 'found', 'docs/setup.html']],
        ],
        'aligned-table' => [
            'title' => 'Aligned table', 'status' => 'published', 'type' => 'stream',
            'body' => "\n| File | Get it | |:--|:-:| | One, `a &amp;amp;lt; b` | [Download](#) | | Two | [Download](#) |\n",
            'revisions' => [['body' => "\n| File | Get it |\n|:--|:-:|\n| One, `a < b` | [Download](a.zip) |\n| Two | [Download](b.zip) |\n", 'status' => 'published']],
            'expect' => [['Download', 'found', 'a.zip'], ['Download', 'found', 'b.zip']],
        ],
        // One of three taken out: the words say which address it had, and the links say more than one could be.
        'one-of-three' => [
            'title' => 'One of three', 'status' => 'published', 'type' => 'stream',
            'body' => "\nMon [pdf](#)\n\nWed [pdf](#)\n",
            'revisions' => [['body' => "\nMon [pdf](mon.pdf)\n\nTue [pdf](tue.pdf)\n\nWed [pdf](wed.pdf)\n", 'status' => 'published']],
            'expect' => [['pdf', 'unsure', 'mon.pdf'], ['pdf', 'unsure', 'wed.pdf']],
        ],
        // Twelve links alone on their lines, one taken out.
        'one-of-twelve' => [
            'title' => 'One of twelve', 'status' => 'published', 'type' => 'stream',
            'body' => "\n" . str_repeat("[Read more](#)\n\n", 11),
            'revisions' => [['body' => "\n" . implode("\n\n", array_map(static fn(int $n): string => '[Read more](' . $n . '/)', range(1, 12))) . "\n", 'status' => 'published']],
            'expect' => array_map(static fn(int $n): array => ['Read more', 'unsure', $n . '/ ' . ($n + 1) . '/'], range(1, 11)),
        ],
        // Two paragraphs swapped: either link could be the one that stayed.
        'swapped' => [
            'title' => 'Swapped', 'status' => 'published', 'type' => 'stream',
            'body' => "\nRead [the minutes](#) first.\n\nThen see [the plan](#) again.\n",
            'revisions' => [['body' => "\nThen see [the plan](plan.html) again.\n\nRead [the minutes](minutes.html) first.\n", 'status' => 'published']],
            'expect' => [['the minutes', 'unsure', 'minutes.html'], ['the plan', 'unsure', 'plan.html']],
        ],
        // Links that share a text, as the editor left them: a wrapped
        // paragraph on one line, a list item split at its link, a list
        // numbered from 1, a quote's lines joined.
        'same-words' => [
            'title' => 'The same words', 'status' => 'published', 'type' => 'stream',
            'body' => "\nThe big map is [here](#) for all.\n\n- Tickets are\n\n[here](#)\n\nfrom noon\n\n1. News is [here](#)\n\n> Said Anna: it is [here](#) too.\n",
            'revisions' => [['body' => "\nThe big\nmap is [here](map/)\nfor all.\n\n- Tickets are [here](tickets/) from noon\n\n4. News is [here](news/)\n\n> Said Anna:\n> it is [here](anna/) too.\n", 'status' => 'published']],
            'expect' => [['here', 'found', 'map/'], ['here', 'found', 'tickets/'], ['here', 'found', 'news/'], ['here', 'found', 'anna/']],
        ],
    ];
}

/** Seed the posts, Pages and revisions of $items, by default the fixture's; returns slug => post id. */
function link_recovery_seed(string $site, ?array $items = null): array
{
    return (array)bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $post = $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, ?, \'\', ?, ?, \'database\', \'database\', ?, ?, ?, NULL, \'2025-01-02\', ?, ?, \'2025-01-02 00:00:00\', \'2025-01-02 00:00:00\', ?)');
        // The columns and values v0.8.7's bms_record_revision_from_page() wrote.
        $revision = $pdo->prepare('INSERT INTO `' . $prefix . 'revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'database\', ?, ?, ?)');
        $typed = (bool)$pdo->query('SHOW COLUMNS FROM `' . $prefix . "revisions` LIKE 'post_type'")->fetch();
        $ids = [];
        $minute = 0;
        foreach ($arguments['items'] as $slug => $item) {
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
        PHP, ['items' => $items ?? link_recovery_fixture()]);
}

/** A posts row, and the revisions of the post, as the database holds them. */
function link_recovery_state(string $site, int $id): array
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

/**
 * What the screen shows: for each section, title => list of
 * [link text, state, addresses] rows, and the restore forms' button labels.
 */
function link_recovery_read_screen(string $html): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $text = static fn(?DOMNode $node): string => $node === null ? '' : trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
    $screen = ['found' => [], 'unknown' => [], 'forms' => []];
    foreach ($xpath->query('//section[@id="links-with-original"]//article[contains(@class, "import-preview-item")]') as $item) {
        $title = $text($xpath->query('.//h3', $item)->item(0));
        $rows = [];
        foreach ($xpath->query('.//article[contains(@class, "settings-history-record")]', $item) as $row) {
            $cells = $xpath->query('./div[contains(@class, "settings-record-cell")]', $row);
            $codes = [];
            foreach ($xpath->query('.//code', $cells->item(1)) as $code) {
                $codes[] = $code->textContent;
            }
            $rows[] = [$text($xpath->query('.//strong', $cells->item(0))->item(0)), strtolower($text($xpath->query('.//span[contains(@class, "static-pill")]', $cells->item(3))->item(0))), implode(' ', $codes),
                $xpath->query('.//form', $cells->item(4))->length > 0];
        }
        $screen['found'][$title] = $rows;
        foreach ($xpath->query('.//form//button', $item) as $button) {
            $screen['forms'][$title][] = $text($button);
        }
    }
    foreach ($xpath->query('//section[@id="links-original-unknown"]//article[contains(@class, "import-preview-item")]') as $item) {
        $rows = [];
        foreach ($xpath->query('.//li/span[contains(@class, "import-problem-name")]', $item) as $name) {
            $rows[] = $name->textContent;
        }
        $screen['unknown'][$text($xpath->query('.//h3', $item)->item(0))] = $rows;
    }
    return $screen;
}

/** The fields of the restore form whose button reads $label (screen-reader text included). */
function link_recovery_form(string $html, string $label): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    foreach ($xpath->query('//form[.//button]') as $form) {
        $button = trim(preg_replace('/\s+/u', ' ', $xpath->query('.//button', $form)->item(0)->textContent) ?? '');
        if ($button !== $label) {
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

/** The posts row without the columns a body save rewrites. */
function link_recovery_other_columns(array $row): array
{
    unset($row['content_body'], $row['content_hash'], $row['updated_at']);
    return $row;
}

/** $body with the # at $marker's address replaced by $address: the only change a restore may make. */
function link_recovery_expected(string $body, string $marker, string $address): string
{
    $at = strpos($body, $marker);
    if ($at === false) {
        throw new RuntimeException('The fixture has no ' . $marker . '.');
    }
    $hash = $at + strlen($marker) - 2;
    return substr($body, 0, $hash) . $address . substr($body, $hash + 1);
}

bts_section('Link recovery screen', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $ids = link_recovery_seed($site);
    $items = link_recovery_fixture();
    $owner = bts_login($site);
    $response = bts_request($site, '/admin/link-recovery.php', $owner);
    bts_check($response['status'] === 200, 'Admin → System → Recovery → Links answers 200 (HTTP ' . $response['status'] . ')');
    $screen = link_recovery_read_screen($response['body']);

    foreach ($items as $slug => $item) {
        $found = array_values(array_filter($item['expect'], static fn(array $link): bool => $link[1] !== 'unknown'));
        $unknown = array_values(array_filter($item['expect'], static fn(array $link): bool => $link[1] === 'unknown'));
        $rows = array_map(static fn(array $row): array => array_slice($row, 0, 3), $screen['found'][$item['title']] ?? []);
        bts_check($rows === $found, $item['title'] . ': links with an original are ' . json_encode($found, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' (' . json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ')');
        $names = $screen['unknown'][$item['title']] ?? [];
        bts_check($names === array_column($unknown, 0), $item['title'] . ': links with no original found are ' . json_encode(array_column($unknown, 0), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' (' . json_encode($names, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ')');
    }
    bts_check(!str_contains($response['body'], 'Code only') && !str_contains($response['body'], 'In Trash'), '# inside code, and a post in Trash, are not listed');
    preg_match('/Posts and Pages with # links<\/dt><dd>(\d+)<\/dd>/', $response['body'], $itemTotal);
    preg_match('/Links pointing at #<\/dt><dd>(\d+)<\/dd>/', $response['body'], $linkTotal);
    $expected = array_column($items, 'expect');
    $listed = count(array_filter($expected));
    $links = array_merge(...array_values($expected));
    bts_check((int)($itemTotal[1] ?? 0) === $listed && (int)($linkTotal[1] ?? 0) === count($links), 'The summary counts ' . $listed . ' posts and Pages and the ' . count($links) . ' links in them that point at # (' . ($itemTotal[1] ?? '?') . ', ' . ($linkTotal[1] ?? '?') . ')');
    $restoreRows = [];
    foreach ($screen['found'] as $title => $rows) {
        foreach ($rows as $row) {
            if ($row[3]) {
                $restoreRows[] = $title . ': ' . $row[0];
            }
        }
    }
    bts_check(count($restoreRows) === count(array_filter($links, static fn(array $link): bool => $link[1] === 'found')) && in_array('Contact page: Email', $restoreRows, true) && !array_filter($restoreRows, static fn(string $row): bool => str_starts_with($row, 'Ambiguous')),
        'Restore is offered for each found link, the Page\'s too, and not for the unsure link (' . count($restoreRows) . ')');
    bts_check(!str_contains($response['body'], 'Restore is not offered here') && str_contains($response['body'], 'a Page has revisions only of the saves made since Pages began keeping them'),
        'The screen no longer says Pages keep no revisions, and says a Page has revisions only of saves made since');
    bts_check(str_contains($response['body'], '/admin/revisions.php?post_id=' . (int)$ids['contact-page'] . '&amp;view='), 'A Page\'s earlier revision opens among the Page\'s revisions');
    bts_check(($screen['forms']['Mail and archive'] ?? [])[0] === 'Restore all 4 links in “Mail and archive”', 'A post with several found links offers Restore all (' . json_encode($screen['forms']['Mail and archive'] ?? []) . ')');
    $tools = bts_request($site, '/admin/tools.php', $owner);
    bts_check(str_contains($tools['body'], '/admin/link-recovery.php'), 'Admin → System lists Recovery, which opens on Links');

    // Restore one link.
    $id = (int)$ids['v087-post'];
    $before = link_recovery_state($site, $id);
    $form = link_recovery_form($response['body'], 'Restore “the archive” in “Mail and archive”');
    $result = bts_request($site, '/admin/link-recovery.php', $owner, $form);
    bts_check($result['status'] === 302, 'Restore answers with a redirect (HTTP ' . $result['status'] . ')');
    $after = link_recovery_state($site, $id);
    $expected = link_recovery_expected($items['v087-post']['body'], '[the archive](#)', 'archive/2024/');
    bts_check($after['row']['content_body'] === $expected, 'Restore writes back exactly that address and changes no other byte of the text');
    bts_check(link_recovery_other_columns($after['row']) === link_recovery_other_columns($before['row']), 'Restore changes no other field of the post');
    bts_check($after['row']['content_hash'] === hash('sha256', $expected . "\n" . (string)$before['row']['content_front_matter']), 'The post\'s content hash describes the restored text');
    $newest = end($after['revisions']);
    bts_check(count($after['revisions']) === count($before['revisions']) + 1 && $newest['content_body'] === $items['v087-post']['body'] && $newest['status'] === 'published',
        'Restore keeps the version before it as a revision of the post');
    $page = bts_request($site, '/admin/link-recovery.php', $owner);
    bts_check(str_contains($page['body'], 'Restored 1 link in “Mail and archive”'), 'The screen says what was restored');
    $screen = link_recovery_read_screen($page['body']);
    bts_check(array_column($screen['found']['Mail and archive'] ?? [], 0) === ['Image', '**Contact**', 'tel'], 'The restored link is no longer listed');

    // Restore every link of a post.
    $form = link_recovery_form($page['body'], 'Restore all 3 links in “Mail and archive”');
    bts_request($site, '/admin/link-recovery.php', $owner, $form);
    $all = link_recovery_state($site, $id);
    $expected = link_recovery_expected(link_recovery_expected(link_recovery_expected($expected, '![Image](#)', 'media/pic.png'), '[**Contact**](#)', 'contact.html'), '[tel](#)', 'tel:+15550100');
    bts_check($all['row']['content_body'] === $expected, 'Restore all writes back each address and nothing else');
    bts_check(count($all['revisions']) === count($after['revisions']) + 1 && end($all['revisions'])['content_body'] === $after['row']['content_body'], 'Restore all keeps one revision of the version before it');
    bts_check(link_recovery_other_columns($all['row']) === link_recovery_other_columns($before['row']), 'Restore all changes no other field of the post');
    $draft = (int)$ids['twice-here'];
    $page = bts_request($site, '/admin/link-recovery.php', $owner);
    bts_request($site, '/admin/link-recovery.php', $owner, link_recovery_form($page['body'], 'Restore all 2 links in “Twice here”'));
    $twice = link_recovery_state($site, $draft);
    bts_check($twice['row']['content_body'] === "\nSay [here](mailto:first@example.test) and then say [here](notes/second.html) again.\n" && $twice['row']['status'] === 'draft',
        'Two links with the same text get their own addresses back, in a draft that stays a draft');
    // A Page's link.
    $pageId = (int)$ids['contact-page'];
    $before = link_recovery_state($site, $pageId);
    $page = bts_request($site, '/admin/link-recovery.php', $owner);
    $result = bts_request($site, '/admin/link-recovery.php', $owner, link_recovery_form($page['body'], 'Restore “Email” in “Contact page”'));
    $after = link_recovery_state($site, $pageId);
    $newest = end($after['revisions']);
    bts_check($result['status'] === 302 && $after['row']['content_body'] === "\n[Email](mailto:page@example.test) us.\n" && link_recovery_other_columns($after['row']) === link_recovery_other_columns($before['row']),
        'Restore writes back a Page\'s address and changes nothing else of the Page');
    bts_check(count($after['revisions']) === count($before['revisions']) + 1 && $newest['content_body'] === "\n[Email](#) us.\n" && $newest['status'] === 'published' && ($newest['post_type'] ?? '') === 'page',
        'Restore keeps the Page as it was as a revision of the Page');
    $public = bts_request($site, '/stream/v087-post/', $owner);
    bts_check(str_contains($public['body'], 'href="archive/2024/"') && str_contains($public['body'], 'href="tel:+15550100"') && str_contains($public['body'], 'href="contact.html"'),
        'The public page links the restored addresses, the phone number too');

    // Requests that must change nothing.
    $page = bts_request($site, '/admin/link-recovery.php', $owner);
    $form = link_recovery_form($page['body'], 'Restore all 2 links in “Two x”');
    $twoX = (int)$ids['two-x'];
    $state = link_recovery_state($site, $twoX);
    $forged = $form;
    $forged['csrf_token'] = 'not-the-token';
    $refused = bts_request($site, '/admin/link-recovery.php', $owner, $forged);
    unset($forged['csrf_token']);
    $missing = bts_request($site, '/admin/link-recovery.php', $owner, $forged);
    bts_check($refused['status'] === 403 && $missing['status'] === 403, 'A request with a wrong or no token is refused (HTTP ' . $refused['status'] . ', ' . $missing['status'] . ')');
    bts_check(link_recovery_state($site, $twoX) === $state, 'A refused request changes nothing');
    bts_run($site, '$pdo->prepare(\'UPDATE `\' . $prefix . \'posts` SET content_body = ? WHERE id = ?\')->execute([$arguments[\'body\'], (int)$arguments[\'id\']]); bts_out(true);', ['body' => "\nOne [x](#) or [x](#). Edited.\n", 'id' => $twoX]);
    $changed = link_recovery_state($site, $twoX);
    bts_request($site, '/admin/link-recovery.php', $owner, $form);
    $page = bts_request($site, '/admin/link-recovery.php', $owner);
    bts_check(link_recovery_state($site, $twoX) === $changed && str_contains($page['body'], 'changed after this page loaded'), 'A form for a post that changed after the page loaded changes nothing, and says so');
    $ambiguous = (int)$ids['ambiguous'];
    $state = link_recovery_state($site, $ambiguous);
    $hash = (string)bts_run($site, 'require_once __DIR__ . "/_bonumark_stream/app/link-recovery.php"; $row = bms_link_recovery_row((int)$arguments["id"]); bts_out(bms_link_recovery_content_hash(bms_database_row_to_content_page($row)));', ['id' => $ambiguous]);
    $fingerprint = hash('sha256', $ambiguous . "\n" . json_encode([0 => 'mailto:a@example.test'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    bts_request($site, '/admin/link-recovery.php', $owner, ['csrf_token' => bts_token($page['body']), 'post_id' => (string)$ambiguous, 'links' => '0', 'content_hash' => $hash, 'plan' => $fingerprint]);
    bts_check(link_recovery_state($site, $ambiguous) === $state, 'A request to restore an unsure link changes nothing');

    // A Page saved from the Page editor keeps the version before the save,
    // so an address the save turned into # is found and restored.
    $aboutId = (int)$ids['about-page'];
    $editor = bts_request($site, '/admin/page-edit.php?id=' . $aboutId, $owner);
    bts_check($editor['status'] === 200 && str_contains($editor['body'], '/admin/revisions.php?post_id=' . $aboutId . '"'), 'The Page editor links the Page\'s revisions');
    $fields = ['csrf_token' => bts_token($editor['body']), 'content_kind' => 'page', 'type' => 'published', 'file' => 'about-page.md', 'stream_submit_action' => 'save',
        'page_title' => 'About page', 'page_slug' => 'about-page', 'page_date' => '2025-01-02', 'page_description' => '', 'page_seo_title' => '', 'page_robots' => 'index,follow'];
    bts_request($site, '/admin/page-edit.php', $owner, $fields + ['body_markdown' => "Back [Home](/) and [write](mailto:about@example.test).\n"]);
    $saved = bts_request($site, '/admin/page-edit.php', $owner, $fields + ['body_markdown' => "Back [Home](/) and [write](#).\n"]);
    $state = link_recovery_state($site, $aboutId);
    bts_check($saved['status'] === 302 && count($state['revisions']) === 2 && array_column($state['revisions'], 'post_type') === ['page', 'page'],
        'Each save from the Page editor keeps the Page as it was as a revision of the Page (' . count($state['revisions']) . ')');
    $page = bts_request($site, '/admin/link-recovery.php', $owner);
    $screen = link_recovery_read_screen($page['body']);
    bts_check(array_map(static fn(array $row): array => array_slice($row, 0, 4), $screen['found']['About page'] ?? []) === [['write', 'found', 'mailto:about@example.test', true]] && !isset($screen['unknown']['About page']),
        'The address the save turned into # is found in the revision it kept, with Restore (' . json_encode($screen['found']['About page'] ?? null, JSON_UNESCAPED_SLASHES) . ')');
    bts_request($site, '/admin/link-recovery.php', $owner, link_recovery_form($page['body'], 'Restore “write” in “About page”'));
    $restored = link_recovery_state($site, $aboutId);
    bts_check($restored['row']['content_body'] === str_replace('[write](#)', '[write](mailto:about@example.test)', (string)$state['row']['content_body']) && count($restored['revisions']) === 3,
        'Restore puts it back in the Page and keeps one more revision (' . json_encode($restored['row']['content_body']) . ', ' . count($restored['revisions']) . ')');
    $guest = [];
    $anonymous = bts_request($site, '/admin/link-recovery.php', $guest);
    bts_check($anonymous['status'] === 302 && str_contains($anonymous['location'], 'login.php'), 'The screen asks a visitor to sign in');

    $empty = bts_site_start(['source' => $source]);
    $owner = bts_login($empty);
    $response = bts_request($empty, '/admin/link-recovery.php', $owner);
    bts_check($response['status'] === 200 && str_contains($response['body'], 'No links point at #.'), 'A site without # links says so');
});

bts_section('Links that share a text', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $items = link_recovery_shared_texts();
    $ids = link_recovery_seed($site, $items);
    $owner = bts_login($site);
    $response = bts_request($site, '/admin/link-recovery.php', $owner);
    $screen = link_recovery_read_screen($response['body']);
    foreach ($items as $item) {
        $rows = $screen['found'][$item['title']] ?? [];
        bts_check(array_map(static fn(array $row): array => array_slice($row, 0, 3), $rows) === $item['expect'] && array_column($rows, 3) === array_map(static fn(array $link): bool => $link[1] === 'found', $item['expect']),
            $item['title'] . ': links with an original are ' . json_encode($item['expect'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', and only those found have Restore (' . json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ')');
    }
    // The words that tell them apart, and why they are not restored.
    $moved = explode('<article class="import-preview-item"', substr($response['body'], (int)strpos($response['body'], 'id="link-recovery-item-' . (int)$ids['moved-up'] . '"')))[0];
    bts_check(substr_count($moved, 'In “The map is here.”') >= 1 && substr_count($moved, 'In “For tickets, write to us here.”') >= 1 && substr_count($moved, 'This link is in another place in that revision, so it is not restored.') === 2,
        'Each of two links with the same text is shown with its sentence, and why it is not restored');
    $headings = explode('<article class="import-preview-item"', substr($response['body'], (int)strpos($response['body'], 'id="link-recovery-item-' . (int)$ids['two-headings'] . '"')))[0];
    bts_check(str_contains($headings, 'In “The slides are here.”, after “Tuesday”') && str_contains($headings, 'In “The slides are here.”, after “Monday”'),
        'Where the sentences are the same, the line before each is shown with it');
    $three = explode('<article class="import-preview-item"', substr($response['body'], (int)strpos($response['body'], 'id="link-recovery-item-' . (int)$ids['one-of-three'] . '"')))[0];
    bts_check(substr_count($three, 'The links with this text do not line up one to one with that revision') === 2 && !str_contains($three, 'in another place in that revision'), 'A link that did not move is not said to be in another place');
    $other = explode('<article class="import-preview-item"', substr($response['body'], (int)strpos($response['body'], 'id="link-recovery-item-' . (int)$ids['another-link'] . '"')))[0];
    bts_check(str_contains($other, 'In “The map is here.”') && str_contains($other, 'In “For tickets, write to us here.”') && str_contains($other, 'Other words are around this link in that revision, so it is not restored.'),
        'A link among other words than the earlier one with its text is shown with both sentences');
    // Restoring what is found puts each address in its own place.
    foreach (['headings-kept' => 2, 'same-words' => 4, 'aligned-table' => 2] as $slug => $count) {
        $page = bts_request($site, '/admin/link-recovery.php', $owner);
        bts_request($site, '/admin/link-recovery.php', $owner, link_recovery_form($page['body'], 'Restore all ' . $count . ' links in “' . $items[$slug]['title'] . '”'));
        $addresses = array_column($items[$slug]['expect'], 2);
        $body = preg_replace_callback('/\]\(#\)/', static function () use (&$addresses): string { return '](' . array_shift($addresses) . ')'; }, $items[$slug]['body']);
        bts_check(link_recovery_state($site, (int)$ids[$slug])['row']['content_body'] === $body, $items[$slug]['title'] . ': Restore puts each address in its own place and changes nothing else');
    }
});

bts_section('An edit saved between Restore\'s checks and its write', static function () use ($source): void {
    $marker = sys_get_temp_dir() . '/bms-edit-before-write-' . bin2hex(random_bytes(4)) . '.json';
    $hook = bts_edit_before_write_hook($marker);
    try {
        $site = bts_site_start(['source' => $source, 'php_ini' => ['auto_prepend_file=' . $hook]]);
        $ids = link_recovery_seed($site);
        $body = link_recovery_fixture()['v087-post']['body'];
        $id = (int)$ids['v087-post'];
        $owner = bts_login($site);
        $page = bts_request($site, '/admin/link-recovery.php', $owner);
        $form = link_recovery_form($page['body'], 'Restore “the archive” in “Mail and archive”');
        $before = link_recovery_state($site, $id);
        // The owner saves the post from another tab as Restore begins its write.
        $edited = $body . "\nA paragraph the owner saved from another tab.\n";
        file_put_contents($marker, json_encode(['id' => $id, 'body' => $edited]));
        $result = bts_request($site, '/admin/link-recovery.php', $owner, $form);
        $after = link_recovery_state($site, $id);
        $page = bts_request($site, '/admin/link-recovery.php', $owner);
        bts_check($result['status'] === 302 && !is_file($marker), 'The edit was saved after Restore\'s checks, as its write began (HTTP ' . $result['status'] . ')');
        bts_check($after['row']['content_body'] === $edited, 'The edit is kept: Restore wrote nothing over it');
        bts_check(count($after['revisions']) === count($before['revisions']) && $after['all_revisions'] === $before['all_revisions'], 'Restore keeps no revision, as it restored nothing');
        bts_check(str_contains($page['body'], '“Mail and archive” changed after this page loaded, so nothing was restored.'), 'The screen says the post changed and nothing was restored');
        bts_request($site, '/admin/link-recovery.php', $owner, link_recovery_form($page['body'], 'Restore “the archive” in “Mail and archive”'));
        bts_check(link_recovery_state($site, $id)['row']['content_body'] === link_recovery_expected($edited, '[the archive](#)', 'archive/2024/'), 'Read again, Restore puts the address back and keeps the edit');
    } finally {
        @unlink($hook);
        @unlink($marker);
    }
});

bts_section('Link recovery with a large archive at memory_limit=128M', static function () use ($source, $largeCount): void {
    $hook = sys_get_temp_dir() . '/bms-link-recovery-hook-' . bin2hex(random_bytes(4)) . '.php';
    $log = $hook . '.log';
    file_put_contents($hook, "<?php\nregister_shutdown_function(static function (): void {\n    file_put_contents(" . var_export($log, true) . ", json_encode(['id' => (string)(\$_SERVER['HTTP_X_BMS_MEASURE_ID'] ?? ''), 'script' => (string)(\$_SERVER['SCRIPT_FILENAME'] ?? ''), 'peak' => memory_get_peak_usage()]) . \"\\n\", FILE_APPEND | LOCK_EX);\n});\n");
    try {
        $site = bts_site_start(['source' => $source, 'php_ini' => ['memory_limit=128M', 'max_execution_time=120', 'auto_prepend_file=' . $hook]]);
        bts_run($site, <<<'PHP'
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
            $sequence = '(SELECT a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 10000 * f.d AS n FROM ' . $digits . ' a CROSS JOIN ' . $digits . ' b CROSS JOIN ' . $digits . ' c CROSS JOIN ' . $digits . ' e CROSS JOIN ' . $digits . ' f) seq';
            $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) '
                . "SELECT ?, CONCAT('Archived post ', seq.n), CONCAT('archived-post-', seq.n), 'published', 'stream', '', "
                . "CONCAT('\nArchived post ', seq.n, ': write to [me](#) or read [the notes](#). ', REPEAT('A sentence that fills out an ordinary archived post. ', 20), '\n'), "
                . "'{}', 'database', 'database', 'Stream', 'stream', CONCAT('content/published/archived-post-', seq.n, '.md'), NULL, '2020-01-01', NULL, SHA2(CONCAT('archived-post-', seq.n), 256), '2020-01-01 00:00:00', '2020-01-01 00:00:00', '2020-01-01 00:00:00' "
                . 'FROM ' . $sequence . ' WHERE seq.n < ?')->execute([$owner, (int)$arguments['count']]);
            $pdo->exec('INSERT INTO `' . $prefix . 'revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) '
                . "SELECT id, slug, title, 'published', CONCAT(slug, '.md'), CONCAT('content/revisions/', slug, '/20250601-000000-published.md'), REPLACE(REPLACE(content_body, '[me](#)', '[me](mailto:me@example.test)'), '[the notes](#)', '[the notes](notes/)'), '{}', 'database', 'x', author_id, '2025-06-01 00:00:00' FROM `" . $prefix . 'posts`');
            bts_out(true);
            PHP, ['count' => $largeCount]);
        $owner = bts_login($site);
        $perPage = 20;
        $last = (int)ceil($largeCount / $perPage);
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
                    if (is_array($entry) && ($entry['id'] ?? '') === $id && str_ends_with((string)($entry['script'] ?? ''), 'link-recovery.php')) {
                        $peak = max($peak, (int)($entry['peak'] ?? 0));
                    }
                }
                if ($peak === 0) {
                    usleep(50000);
                }
            }
            return ['status' => $response['status'], 'peak' => $peak, 'seconds' => $seconds, 'body' => $response['body']];
        };
        $measure('/admin/link-recovery.php');
        foreach (['first page' => '/admin/link-recovery.php', 'page 2' => '/admin/link-recovery.php?page=2', 'last page' => '/admin/link-recovery.php?page=' . $last] as $label => $path) {
            $result = $measure($path);
            $screen = link_recovery_read_screen($result['body']);
            $rows = array_sum(array_map('count', $screen['found']));
            bts_check($result['status'] === 200 && $result['peak'] > 0 && $result['peak'] < LINK_RECOVERY_MEMORY_CEILING,
                'The ' . $label . ' answers 200 with ' . number_format($largeCount) . ' posts below ' . (LINK_RECOVERY_MEMORY_CEILING / 1048576) . ' MB (HTTP ' . $result['status'] . ', peak ' . number_format($result['peak'] / 1048576, 1) . ' MB, ' . number_format($result['seconds'], 2) . ' s)');
            $expectedRows = $label === 'last page' ? 2 * ($largeCount - ($last - 1) * $perPage) : 2 * $perPage;
            bts_check($rows === $expectedRows && str_contains($result['body'], 'Page ' . ($label === 'first page' ? 1 : ($label === 'page 2' ? 2 : $last)) . ' of ' . $last),
                'The ' . $label . ' lists its ' . ($expectedRows / 2) . ' posts with both originals each (' . $rows . ' rows)');
        }
        bts_check(preg_match('/Posts and Pages with # links<\/dt><dd>(\d+)<\/dd>/', $result['body'], $count) === 1 && (int)$count[1] === $largeCount, 'The summary counts all ' . number_format($largeCount) . ' posts');
    } finally {
        @unlink($hook);
        @unlink($log);
    }
});

bts_finish('Link recovery test');
