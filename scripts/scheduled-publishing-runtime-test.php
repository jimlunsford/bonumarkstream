<?php
/**
 * Scheduled publishing that one post cannot stop (Work 68), against a
 * disposable install (scripts/fixtures/disposable-site.php).
 *
 * - Restore as Draft of a scheduled post's revision gives the draft a slug
 *   no post has in any status. Publishing that draft leaves the scheduled
 *   post free to publish, and at its time it is published with the
 *   unrelated post due behind it.
 * - Publishing refuses a slug a scheduled post has, and scheduling refuses
 *   one a published post has: from Publish, Bulk Publish, the editor, Quick
 *   Edit and Trash, each with a message that names the post that has it.
 * - A due post that cannot be published, such as one whose slug a published
 *   post has, is skipped: it stays scheduled, the posts due after it are
 *   published, and the Dashboard and System Check name it and say why until
 *   it is published. However many due posts a published post's slug blocks,
 *   they are tried after the others. A run that stops at its limit before
 *   it reaches them names them all the same, and keeps naming a post it
 *   named for another reason until a run tries it again. A post moved to a
 *   later time is no longer named, nor one whose slug no published post has
 *   any more. The list keeps 20 posts, those named for another reason
 *   first, and a read that fails part way through a run does not drop the
 *   others from it.
 * - Quick Edit and the editor show a scheduled time to the minute. Saving
 *   either without changing that minute keeps the stored time's seconds,
 *   as the Remote API stores them, so the post is not published early. In
 *   the hour the clocks repeat when daylight saving time ends, which the
 *   field shows as it shows the hour before it, saving keeps the time and
 *   does not move it an hour earlier.
 * - A scheduled post restored from Trash after its time comes back as a
 *   draft, from Restore and from the bulk action, and Admin says so, with
 *   the time that has passed: no visit publishes it. One whose time is
 *   still to come is scheduled again, and goes out then (Work 77A).
 *
 * BMS_SCHEDULED_PUBLISHING_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit. Requires
 * BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_SCHEDULED_PUBLISHING_TEST_SOURCE') ?: dirname(__DIR__), '/');

$site = bts_site_start([
    'source' => $source,
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Scheduled Publishing Fixture', 'site_tagline' => 'Posts at their time'],
]);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
$owner = bts_login($site);
$token = static fn(): string => bts_token(bts_request($site, '/admin/content.php', $owner)['body']);

/**
 * Save posts straight to the database, each as [slug, title, status, minutes
 * from now it is scheduled for]: the pairs the actions below refuse to make
 * are made this way. Returns each post's id by its key.
 */
$seed = static function (array $posts) use ($site): array {
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        $ids = [];
        foreach ($arguments['posts'] as $key => [$slug, $title, $status, $minutes]) {
            $page = ['slug' => $slug, 'title' => $title, 'body' => 'The text of ' . $title . '.', 'date' => date('Y-m-d'), 'category' => 'Stream'];
            $filename = $slug . '.md';
            if ($status === 'scheduled') {
                $id = bms_schedule_post_page($page, 'scheduled', $filename, $owner, gmdate('Y-m-d H:i:s', time() + 60 * (int)$minutes));
            } else {
                $id = bms_upsert_database_content($page, $status === 'published' ? 'published' : 'drafts', $filename, $owner);
            }
            $ids[$key] = (int)$id;
        }
        bts_out($ids);
        PHP, ['posts' => $posts]);
};

/** One post's status, slug and title. */
$post = static function (int $id) use ($site): array {
    $row = bts_row($site, 'posts', 'id = ?', [$id]);
    return ['status' => (string)($row['status'] ?? 'missing'), 'slug' => (string)($row['slug'] ?? ''), 'title' => (string)($row['title'] ?? '')];
};

/** The notices of an Admin page, as text. */
$notice = static function (string $html): string {
    preg_match_all('#<div class="flash notice[^"]*"[^>]*>.*?</div></div>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $matches[0])), ENT_QUOTES, 'UTF-8')) ?? '');
};

/** Send an Admin form, follow its redirect, and return the notice there. */
$send = static function (string $path, array $form) use ($site, &$owner, $notice): string {
    $response = bts_request($site, $path, $owner, $form);
    $location = (string)preg_replace('#^https?://[^/]+#', '', (string)$response['location']);
    if ($response['status'] !== 302 || $location === '') {
        return 'HTTP ' . $response['status'];
    }
    return $notice(bts_request($site, $location, $owner)['body']);
};

/** The editor's or Quick Edit's form for $id, as a browser submits it. */
$form = static function (string $screen, int $id) use ($site, &$owner): array {
    $page = bts_request($site, '/admin/' . $screen . '?id=' . $id, $owner);
    return bts_form_fields($page['body'], $screen === 'edit.php' ? 'name="body_markdown"' : 'name="stream_title"');
};

/** A scheduled time a day from now, as the site's time zone shows it in a form. */
$tomorrow = (string)bts_run($site, <<<'PHP'
    require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
    bts_out(bms_utc_to_scheduled_input(gmdate('Y-m-d H:i:s', time() + 86400)));
    PHP);

/**
 * Run the scheduled tasks as Admin -> Scheduled Tasks -> Run Now does, and
 * return its notice. Every Admin page runs them too, at most every 30
 * seconds: the run is marked as just made first, so the page that gives
 * Run Now's form does not run them before Run Now does.
 */
$runNow = static function () use ($site, &$owner, $notice): string {
    bts_pdo()->exec('INSERT INTO `' . bts_site($site)['prefix'] . "settings` (setting_key, setting_value, updated_at) VALUES ('scheduled_tasks_last_run_at', UNIX_TIMESTAMP(), NOW()) ON DUPLICATE KEY UPDATE setting_value = UNIX_TIMESTAMP(), updated_at = NOW()");
    $tasks = bts_request($site, '/admin/scheduled-tasks.php', $owner);
    $response = bts_request($site, '/admin/scheduled-tasks.php', $owner, ['csrf_token' => bts_token($tasks['body']), 'scheduled_tasks_action' => 'run_now']);
    return $response['status'] === 302 ? $notice(bts_request($site, '/admin/scheduled-tasks.php', $owner)['body']) : 'HTTP ' . $response['status'];
};

bts_section('Restore as Draft, Publish, then the posts due behind it', static function () use ($site, &$owner, $token, $seed, $post, $send, $runNow): void {
    $ids = $seed(['harbor' => ['harbor-notes', 'Harbor notes', 'scheduled', 24 * 60]]);
    $revision = (int)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $page = bms_find_database_content_by_id((int)$arguments['id'], ['scheduled']);
        bms_record_revision_from_page($page, 'draft', (string)$page['filename'], (int)$page['author_id']);
        bts_out((int)$pdo->query("SELECT MAX(id) FROM `{$prefix}revisions` WHERE post_id = " . (int)$arguments['id'])->fetchColumn());
        PHP, ['id' => $ids['harbor']]);

    $restored = bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => $token(), 'revision_id' => (string)$revision, 'restore_mode' => 'draft']);
    $draftId = preg_match('#/admin/edit\.php\?id=(\d+)#', (string)$restored['location'], $match) === 1 ? (int)$match[1] : 0;
    $draft = $post($draftId);
    bts_check($draftId > 0 && $draftId !== $ids['harbor'] && $draft['status'] === 'draft' && str_starts_with($draft['slug'], 'harbor-notes-revision-'),
        'Restore as Draft of the scheduled post\'s revision gives the draft a slug no post has (' . bts_show($draft) . ')');

    $published = $send('/admin/publish.php', ['csrf_token' => $token(), 'post_id' => (string)$draftId, 'type' => 'draft', 'return' => 'content']);
    bts_check($post($draftId)['status'] === 'published', 'The restored draft is published (' . $published . ')');

    // The scheduled post comes due, and an unrelated post is due behind it.
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 3 MINUTE WHERE id = ' . $ids['harbor']);
    $ids += $seed(['tide' => ['tide-table', 'Tide table', 'scheduled', -1]]);
    $run = $runNow();
    bts_check($post($ids['harbor'])['status'] === 'published' && $post($ids['tide'])['status'] === 'published' && str_contains($run, 'Published 2 due scheduled posts.'),
        'At their time, the scheduled post and the post due behind it are both published (' . $run . '; ' . bts_show([$post($ids['harbor']), $post($ids['tide'])]) . ')');
});

bts_section('Publishing refuses a slug a scheduled post has', static function () use ($site, &$owner, $token, $seed, $post, $send, $form): void {
    $ids = $seed([
        'scheduled' => ['pier-notes', 'Pier notes, scheduled', 'scheduled', 24 * 60],
        'draft' => ['pier-notes', 'Pier notes, draft', 'draft', 0],
    ]);
    $refusal = 'The scheduled post “Pier notes, scheduled” already uses this slug. Change its slug or this post\'s slug first.';
    $answers = [
        'Publish' => $send('/admin/publish.php', ['csrf_token' => $token(), 'post_id' => (string)$ids['draft'], 'type' => 'draft', 'return' => 'content']),
        'Bulk Publish' => $send('/admin/content.php', ['csrf_token' => $token(), 'bulk_action' => 'publish', 'selected' => ['draft|' . $ids['draft']]]),
        'the editor\'s Publish' => $send('/admin/edit.php?id=' . $ids['draft'], ['stream_submit_action' => 'publish'] + $form('edit.php', $ids['draft'])),
        'Quick Edit' => $send('/admin/quick-edit.php?id=' . $ids['draft'], ['stream_status' => 'published'] + $form('quick-edit.php', $ids['draft'])),
    ];
    foreach ($answers as $way => $answer) {
        bts_check(str_contains($answer, $refusal), $way . ' refuses the draft, naming the scheduled post (' . $answer . ')');
    }
    bts_check($post($ids['draft'])['status'] === 'draft' && $post($ids['scheduled'])['status'] === 'scheduled', 'The draft stays a draft, and the scheduled post stays scheduled');

    // The scheduled post itself can still be published now.
    $answer = $send('/admin/publish.php', ['csrf_token' => $token(), 'post_id' => (string)$ids['scheduled'], 'type' => 'scheduled', 'return' => 'content']);
    bts_check($post($ids['scheduled'])['status'] === 'published', 'Publish now still publishes the scheduled post itself (' . $answer . ')');
});

bts_section('Scheduling refuses a slug a published post has', static function () use ($site, &$owner, $token, $seed, $post, $send, $form, $tomorrow): void {
    $ids = $seed([
        'published' => ['dock-notes', 'Dock notes, published', 'published', 0],
        'draft' => ['dock-notes', 'Dock notes, draft', 'draft', 0],
    ]);
    $refusal = 'The published post “Dock notes, published” already uses this slug. Change its slug or this post\'s slug first.';
    $answers = [
        'the editor\'s Schedule' => $send('/admin/edit.php?id=' . $ids['draft'], ['stream_submit_action' => 'schedule', 'stream_scheduled_at' => $tomorrow] + $form('edit.php', $ids['draft'])),
        'Quick Edit' => $send('/admin/quick-edit.php?id=' . $ids['draft'], ['stream_status' => 'scheduled', 'stream_scheduled_at' => $tomorrow] + $form('quick-edit.php', $ids['draft'])),
    ];
    foreach ($answers as $way => $answer) {
        bts_check(str_contains($answer, $refusal), $way . ' refuses the draft, naming the published post (' . $answer . ')');
    }
    bts_check($post($ids['draft'])['status'] === 'draft', 'The draft stays a draft');

    // A post in Trash is restored to its status only when that status is free of the other.
    foreach (['scheduled' => ['ferry-notes', 'published', 'The published post “Ferry notes, kept” already uses this slug.'], 'published' => ['quay-notes', 'scheduled', 'The scheduled post “Quay notes, kept” already uses this slug.']] as $trashed => [$slug, $kept, $expected]) {
        $trash = $seed(['trashed' => [$slug, ucfirst(str_replace('-', ' ', $slug)) . ', trashed', $trashed, 24 * 60]]);
        $moved = $send('/admin/delete.php', ['csrf_token' => $token(), 'post_id' => (string)$trash['trashed'], 'type' => $trashed]);
        $trash += $seed(['kept' => [$slug, ucfirst(str_replace('-', ' ', $slug)) . ', kept', $kept, 24 * 60]]);
        $trashId = (int)(bts_row($site, 'trash', 'post_id = ?', [$trash['trashed']])['id'] ?? 0);
        $answer = $send('/admin/restore.php', ['csrf_token' => $token(), 'trash_id' => (string)$trashId]);
        bts_check($trashId > 0 && str_contains($answer, $expected) && $post($trash['trashed'])['status'] === 'trash',
            'Restoring a ' . $trashed . ' post from Trash is refused while a ' . $kept . ' post has its slug, naming that post (' . $moved . ' / ' . $answer . ')');
    }
});

bts_section('A due post that cannot be published is skipped', static function () use ($site, &$owner, $seed, $post, $runNow): void {
    $ids = $seed([
        'published' => ['lantern-notes', 'Lantern notes, published', 'published', 0],
        'stuck' => ['lantern-notes', 'Lantern notes, scheduled', 'scheduled', -3],
        'behind' => ['lantern-tide', 'Tide after the lantern', 'scheduled', -2],
        'later' => ['lantern-later', 'Lantern later', 'scheduled', 24 * 60],
    ]);
    $run = $runNow();
    bts_check($post($ids['behind'])['status'] === 'published' && $post($ids['stuck'])['status'] === 'scheduled' && $post($ids['later'])['status'] === 'scheduled',
        'The post due behind the one that cannot be published is published; that one and the later post stay scheduled (' . bts_show([$post($ids['stuck']), $post($ids['behind']), $post($ids['later'])]) . ')');
    bts_check(str_contains($run, 'Published 1 due scheduled post. Skipped 1 due scheduled post that could not be published. The Dashboard and System Check name it.') && !str_contains($run, 'Lantern'),
        'Run Now says what it published and that it skipped a post, without naming it (' . $run . ')');
    $history = bts_row($site, 'scheduled_task_runs', '1 = 1', [], 'id DESC');
    bts_check(str_contains((string)($history['details'] ?? ''), 'Skipped 1 due scheduled post') && !str_contains((string)($history['details'] ?? ''), 'Lantern notes'),
        'Scheduled Tasks history keeps the run\'s message (' . (string)($history['details'] ?? '') . ')');

    $reason = 'The published post “Lantern notes, published” already uses its slug. Change the slug of one of them.';
    $dashboard = bts_request($site, '/admin/index.php', $owner)['body'];
    $row = preg_match('#<div class="dashboard-review-row" data-dashboard-source="scheduled-skipped">(.*?)</div>#s', $dashboard, $match) === 1 ? $match[1] : '';
    $text = trim(preg_replace('/\s+/', ' ', html_entity_decode((string)preg_replace('/<[^>]+>/', ' ', $row), ENT_QUOTES, 'UTF-8')) ?? '');
    bts_check($text === 'Scheduled post not published Lantern notes, scheduled ' . $reason . ' It stays scheduled, and each scheduled-task run tries it again. Edit this post'
        && str_contains($row, 'href="' . bts_site($site)['path'] . '/admin/edit.php?id=' . $ids['stuck'] . '"'),
        'The Dashboard names the skipped post, says why, and links to its editor (' . $text . ')');

    $systemCheck = static function () use ($site, &$owner): array {
        $html = bts_request($site, '/admin/system-check.php', $owner)['body'];
        $found = preg_match('#<article class="system-check-row">\s*<span class="operation-risk-label [^"]*">([A-Z]+)</span>\s*<div><h3>Scheduled posts</h3><p>(.*?)</p></div>\s*</article>#s', $html, $match) === 1;
        return $found ? [$match[1], html_entity_decode($match[2], ENT_QUOTES, 'UTF-8')] : ['missing', ''];
    };
    [$status, $message] = $systemCheck();
    bts_check($status === 'WARN' && $message === '“Lantern notes, scheduled” was not published at its scheduled time. ' . $reason . ' It stays scheduled, and each scheduled-task run tries it again.',
        'System Check names the skipped post and says why (' . $status . ': ' . $message . ')');

    // Once the published post's slug changes, the next run publishes it.
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET slug = 'lantern-notes-first' WHERE id = " . $ids['published']);
    $run = $runNow();
    bts_check($post($ids['stuck'])['status'] === 'published' && str_contains($run, 'Published 1 due scheduled post.') && !str_contains($run, 'Skipped'), 'The next run publishes it (' . $run . ')');
    $dashboard = bts_request($site, '/admin/index.php', $owner)['body'];
    [$status, $message] = $systemCheck();
    bts_check(!str_contains($dashboard, 'scheduled-skipped') && $status === 'PASS' && $message === 'The last scheduled-task run skipped no due scheduled post.',
        'The Dashboard and System Check no longer name it (' . $status . ': ' . $message . ')');

    // A run publishes up to its limit after the posts it skips.
    $ids = $seed([
        'published' => ['buoy-notes', 'Buoy notes, published', 'published', 0],
        'stuck' => ['buoy-notes', 'Buoy notes, scheduled', 'scheduled', -5],
        'first' => ['buoy-first', 'Buoy first', 'scheduled', -4],
        'second' => ['buoy-second', 'Buoy second', 'scheduled', -3],
    ]);
    $count = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
        // Earlier versions, run with BMS_SCHEDULED_PUBLISHING_TEST_SOURCE, had only bms_publish_due_scheduled_posts().
        bts_out(function_exists('bms_run_due_scheduled_posts') ? bms_run_due_scheduled_posts(2)['published'] : bms_publish_due_scheduled_posts(2));
        PHP);
    bts_check($count === 2 && $post($ids['first'])['status'] === 'published' && $post($ids['second'])['status'] === 'published' && $post($ids['stuck'])['status'] === 'scheduled',
        'A run with a limit of two skips the post it cannot publish and publishes the two behind it (' . bts_show($count) . ')');

    // However many due posts cannot be published because a published post
    // has their slug, the post due after them is published.
    $run = static function (int $limit) use ($site): array {
        return (array)bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
            $limit = (int)$arguments['limit'];
            $published = function_exists('bms_run_due_scheduled_posts') ? bms_run_due_scheduled_posts($limit)['published'] : bms_publish_due_scheduled_posts($limit);
            $named = function_exists('bms_scheduled_posts_skipped') ? array_map(static fn(array $skipped): int => (int)$skipped['id'], (array)bms_scheduled_posts_skipped()) : [];
            sort($named);
            bts_out(['published' => $published, 'named' => $named]);
            PHP, ['limit' => $limit]);
    };
    $posts = ['behind' => ['reef-behind', 'Reef behind', 'scheduled', -1]];
    foreach ([1, 2, 3, 4, 5] as $n) {
        $posts['published-' . $n] = ['reef-' . $n, 'Reef ' . $n . ', published', 'published', 0];
        $posts['stuck-' . $n] = ['reef-' . $n, 'Reef ' . $n . ', scheduled', 'scheduled', -10 - $n];
    }
    $reef = $seed($posts);
    $first = $run(2);
    $stuck = array_map(static fn(int $n): string => $post($reef['stuck-' . $n])['status'], [1, 2, 3, 4, 5]);
    bts_check(($first['published'] ?? null) === 1 && $post($reef['behind'])['status'] === 'published' && array_unique($stuck) === ['scheduled'],
        'Six due posts a published post\'s slug blocks, due before another, do not keep a run with a limit of two from publishing that one (' . bts_show($first) . ')');
    $named = $first['named'] ?? [];
    $six = array_values(array_map(static fn(int $n): int => $reef['stuck-' . $n], [1, 2, 3, 4, 5]));
    $six[] = $ids['stuck'];
    sort($six);
    bts_check($named === $six, 'The Dashboard names all six: the three posts that run tried and skipped, the earliest due, and the three it stopped before, whose slug a published post has too (' . bts_show($named) . ')');

    // A run that stops at its limit before it reaches them still names them.
    $more = $seed(['next' => ['reef-next', 'Reef next', 'scheduled', -1], 'last' => ['reef-last', 'Reef last', 'scheduled', -1]]);
    $second = $run(1);
    bts_check(($second['published'] ?? null) === 1 && (($second['named'] ?? null) === $six),
        'A run with a limit of one publishes one of the two posts due behind them, and the Dashboard still names all six (' . bts_show($second) . ')');
    $third = $run(50);
    bts_check(($third['published'] ?? null) === 1 && $post($more['next'])['status'] === 'published' && $post($more['last'])['status'] === 'published' && (($third['named'] ?? null) === $six),
        'The next run publishes the other, then reaches every post it cannot publish and names all six (' . bts_show($third) . ')');

    // A named post moved to a time still to come is no longer named, though
    // a run that stops at its limit does not reach the list's other posts.
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET scheduled_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE id = ' . $reef['stuck-1']);
    $five = array_values(array_diff($six, [$reef['stuck-1']]));
    $seed(['after' => ['reef-after', 'Reef after', 'scheduled', -1]]);
    $fourth = $run(1);
    bts_check(($fourth['published'] ?? null) === 1 && (($fourth['named'] ?? null) === $five),
        'Once one of them is moved to tomorrow, the Dashboard no longer names it, and a run with a limit of one names the other five (' . bts_show($fourth) . ')');

    // A post that could not be published for another reason stays named
    // until a run tries it again, though the run that stops at its limit
    // before it gets there skips a post due before it. A file name too long
    // for the published folder makes these two fail where they are saved.
    $failing = static function (int $id) use ($site): void {
        bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET markdown_path = 'x/" . str_repeat('f', 250) . "' WHERE id = " . $id);
    };
    $odd = $seed(['odd' => ['reef-odd', 'Reef odd', 'scheduled', -2]])['odd'];
    $failing($odd);
    $fifth = $run(50);
    $withOdd = array_merge($five, [$odd]);
    sort($withOdd);
    bts_check($post($odd)['status'] === 'scheduled' && (($fifth['named'] ?? null) === $withOdd),
        'A post that cannot be published for another reason is skipped and named with the five (' . bts_show($fifth) . ')');
    $before = $seed(['odd-first' => ['reef-odd-first', 'Reef odd first', 'scheduled', -30], 'early' => ['reef-early', 'Reef early', 'scheduled', -20]]);
    $failing($before['odd-first']);
    $sixth = $run(1);
    $all = array_merge($withOdd, [$before['odd-first']]);
    sort($all);
    bts_check(($sixth['published'] ?? null) === 1 && $post($before['early'])['status'] === 'published' && (($sixth['named'] ?? null) === $all),
        'A run with a limit of one that skips a post due before it, then publishes another, still names it with the others (' . bts_show($sixth) . ')');

    // Once no published post has a named post's slug, the Dashboard no
    // longer names it, though a run that stops at its limit does not get to
    // it. One published post's slug is changed, and another goes back to
    // the drafts.
    $prefix = bts_site($site)['prefix'];
    bts_pdo()->exec('UPDATE `' . $prefix . "posts` SET slug = 'reef-2-changed' WHERE id = " . $reef['published-2']);
    bts_pdo()->exec('UPDATE `' . $prefix . "posts` SET status = 'draft' WHERE id = " . $reef['published-3']);
    $seed(['earliest' => ['reef-earliest', 'Reef earliest', 'scheduled', -40]]);
    $seventh = $run(1);
    $stillNamed = [$reef['stuck-4'], $reef['stuck-5'], $ids['stuck'], $odd, $before['odd-first']];
    sort($stillNamed);
    bts_check(($seventh['published'] ?? null) === 1 && $post($reef['stuck-2'])['status'] === 'scheduled' && $post($reef['stuck-3'])['status'] === 'scheduled' && (($seventh['named'] ?? null) === $stillNamed),
        'Once a published post\'s slug is changed and another goes back to the drafts, a run with a limit of one that does not get to the two posts they held no longer names them, and names the five others (' . bts_show($seventh) . ')');

    // With 20 or more due posts a published post's slug holds, the list of
    // 20 still names the posts named for another reason.
    $many = [];
    for ($n = 1; $n <= 20; $n++) {
        $many['published-' . $n] = ['shoal-' . $n, 'Shoal ' . $n . ', published', 'published', 0];
        $many['stuck-' . $n] = ['shoal-' . $n, 'Shoal ' . $n . ', scheduled', 'scheduled', -60 - $n];
    }
    $seed($many + ['first' => ['shoal-first', 'Shoal first', 'scheduled', -90]]);
    $eighth = $run(1);
    $listed = $eighth['named'] ?? [];
    bts_check(($eighth['published'] ?? null) === 1 && count($listed) === 20 && in_array($odd, $listed, true) && in_array($before['odd-first'], $listed, true),
        'With 23 such posts due, a run with a limit of one names 20 posts, the two named for another reason among them (' . bts_show($eighth) . ')');

    // A read that fails part way through a run does not drop the posts a
    // published post's slug holds from the list. From the run's publish on,
    // the database answers only reads of the posts under the names the
    // run's lookup gives them (LOCK TABLES), so any other read of them fails.
    $next = $seed(['next' => ['shoal-next', 'Shoal next', 'scheduled', -120]])['next'];
    $ninth = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
        $lock = 'LOCK TABLES `' . $prefix . 'posts` AS due READ, `' . $prefix . 'posts` AS holder READ, `' . $prefix . 'settings` WRITE';
        bms_register_publication_transition_handler('scheduled-publishing-test-lock', static function () use ($pdo, $lock): void {
            $pdo->exec($lock);
        });
        $published = function_exists('bms_run_due_scheduled_posts') ? bms_run_due_scheduled_posts(1)['published'] : bms_publish_due_scheduled_posts(1);
        $pdo->exec('UNLOCK TABLES');
        $named = function_exists('bms_scheduled_posts_skipped') ? array_map(static fn(array $skipped): int => (int)$skipped['id'], (array)bms_scheduled_posts_skipped()) : [];
        sort($named);
        bts_out(['published' => $published, 'named' => $named]);
        PHP);
    bts_check(($ninth['published'] ?? null) === 1 && $post($next)['status'] === 'published' && count($listed) === 20 && (($ninth['named'] ?? null) === $listed),
        'A run with a limit of one in which the database turns away other reads of the posts after its publish still names the same 20 posts (' . bts_show($ninth) . ')');
});

bts_section('Quick Edit and the editor keep a scheduled time\'s seconds', static function () use ($site, &$owner, $post, $send, $form): void {
    $stored = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        $at = gmdate('Y-m-d H:i', time() + 2 * 86400) . ':39';
        $id = bms_schedule_post_page(['slug' => 'beacon-notes', 'title' => 'Beacon notes', 'body' => 'The text of Beacon notes.', 'date' => date('Y-m-d'), 'category' => 'Stream'], 'scheduled', 'beacon-notes.md', $owner, $at);
        bts_out($id . '|' . $at);
        PHP);
    [$id, $at] = explode('|', $stored);
    $id = (int)$id;
    $scheduledAt = static fn(): string => (string)(bts_row($site, 'posts', 'id = ?', [$id])['scheduled_at'] ?? '');

    $quick = $form('quick-edit.php', $id);
    $answer = $send('/admin/quick-edit.php?id=' . $id, ['stream_title' => 'Beacon notes, retitled'] + $quick);
    bts_check($post($id)['title'] === 'Beacon notes, retitled' && $scheduledAt() === $at,
        'Saving a new title in Quick Edit keeps the scheduled time\'s seconds (' . $at . ' -> ' . $scheduledAt() . '; ' . $answer . ')');

    $editor = $form('edit.php', $id);
    $answer = $send('/admin/edit.php?id=' . $id, ['body_markdown' => 'The text of Beacon notes, edited.', 'stream_submit_action' => 'save'] + $editor);
    bts_check(str_contains((string)(bts_row($site, 'posts', 'id = ?', [$id])['content_body'] ?? ''), 'edited') && $scheduledAt() === $at,
        'Saving the post in the editor keeps the scheduled time\'s seconds (' . $at . ' -> ' . $scheduledAt() . '; ' . $answer . ')');

    // A different minute is the time chosen, from the start of that minute.
    $quick = $form('quick-edit.php', $id);
    $later = (new DateTimeImmutable(str_replace('T', ' ', $quick['stream_scheduled_at'])))->modify('+1 minute')->format('Y-m-d\\TH:i');
    $answer = $send('/admin/quick-edit.php?id=' . $id, ['stream_scheduled_at' => $later] + $quick);
    $expected = gmdate('Y-m-d H:i:00', strtotime(substr($at, 0, 16) . ':00 UTC') + 60);
    bts_check($scheduledAt() === $expected, 'Choosing the next minute in Quick Edit schedules the post for the start of that minute (' . $scheduledAt() . '; ' . $answer . ')');
});

bts_section('A scheduled time in the hour the clocks repeat keeps its hour', static function () use ($site, &$owner, $post, $send, $form): void {
    // When daylight saving time ends, the site's clocks show the hour before
    // the change twice. A post scheduled for half past, the second time,
    // at least a year from now: the field shows it as it shows the first.
    $stored = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        $from = time() + 366 * 86400;
        $back = 0;
        $offset = null;
        foreach (bms_site_timezone()->getTransitions($from, $from + 2 * 366 * 86400) as $transition) {
            if ($back === 0 && $offset !== null && (int)$transition['offset'] < $offset) {
                $back = (int)$transition['ts'];
            }
            $offset = (int)$transition['offset'];
        }
        if ($back > 0) {
            $at = gmdate('Y-m-d H:i', $back + 1800) . ':39';
            $id = bms_schedule_post_page(['slug' => 'harbor-hour', 'title' => 'Harbor hour', 'body' => 'The text of Harbor hour.', 'date' => date('Y-m-d'), 'category' => 'Stream'], 'scheduled', 'harbor-hour.md', $owner, $at);
            bts_out($id . '|' . $at . '|' . bms_utc_to_scheduled_input($at) . '|' . bms_utc_to_scheduled_input(gmdate('Y-m-d H:i:s', $back - 1800)));
        } else {
            bts_out('');
        }
        PHP);
    [$id, $at, $shown, $hourBefore] = explode('|', $stored) + ['0', '', '', ''];
    $id = (int)$id;
    if (!bts_check($id > 0 && $shown !== '' && $shown === $hourBefore, 'The site\'s time zone repeats an hour: ' . $at . ' shows as ' . $shown . ', as the hour before it does (' . $hourBefore . ')')) {
        return;
    }
    $scheduledAt = static fn(): string => (string)(bts_row($site, 'posts', 'id = ?', [$id])['scheduled_at'] ?? '');

    $quick = $form('quick-edit.php', $id);
    $answer = $send('/admin/quick-edit.php?id=' . $id, ['stream_title' => 'Harbor hour, retitled'] + $quick);
    bts_check(($quick['stream_scheduled_at'] ?? '') === $shown && $post($id)['title'] === 'Harbor hour, retitled' && $scheduledAt() === $at,
        'Saving a new title in Quick Edit keeps the time, not the hour before it that the field also shows (' . $at . ' -> ' . $scheduledAt() . '; ' . $answer . ')');

    $editor = $form('edit.php', $id);
    $answer = $send('/admin/edit.php?id=' . $id, ['body_markdown' => 'The text of Harbor hour, edited.', 'stream_submit_action' => 'save'] + $editor);
    bts_check(str_contains((string)(bts_row($site, 'posts', 'id = ?', [$id])['content_body'] ?? ''), 'edited') && $scheduledAt() === $at,
        'Saving the post in the editor keeps it too (' . $at . ' -> ' . $scheduledAt() . '; ' . $answer . ')');
});

bts_section('A post restored from Trash after its scheduled time', static function () use ($site, &$owner, $token, $seed, $post, $send): void {
    $table = static fn(string $name): string => '`' . bts_site($site)['prefix'] . $name . '`';
    $setting = static function (string $key, string $value) use ($table): void {
        bts_pdo()->prepare('INSERT INTO ' . $table('settings') . ' (setting_key, setting_value, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
    };
    /** A visitor opens Home, and the visit runs the due posts. */
    $visit = static function () use ($site, $setting): string {
        $setting('scheduled_tasks_public_traffic_enabled', '1');
        $setting('scheduled_tasks_last_run_at', '0');
        $visitor = [];
        $home = bts_request($site, '/', $visitor);
        $setting('scheduled_tasks_public_traffic_enabled', '0');
        return $home['status'] === 200 ? $home['body'] : 'HTTP ' . $home['status'];
    };
    $public = static function (string $slug) use ($site): int {
        $visitor = [];
        return bts_request($site, '/stream/' . $slug . '/', $visitor)['status'];
    };
    /**
     * Scheduled posts moved to Trash in Admin, each as its slug and the
     * minutes from now its time is once it is there: a time that has passed
     * went by while the post was in Trash. Returns [post ids, Trash ids,
     * times], by slug.
     */
    $trashed = static function (array $minutes) use ($site, $token, $seed, $send, $table): array {
        $posts = [];
        foreach (array_keys($minutes) as $slug) {
            $posts[$slug] = [$slug, ucfirst(str_replace('-', ' ', $slug)), 'scheduled', 24 * 60];
        }
        $ids = $seed($posts);
        $trash = $times = [];
        foreach ($minutes as $slug => $from) {
            $send('/admin/delete.php', ['csrf_token' => $token(), 'post_id' => (string)$ids[$slug], 'type' => 'scheduled']);
            $trash[$slug] = (int)(bts_row($site, 'trash', 'post_id = ?', [$ids[$slug]])['id'] ?? 0);
            $times[$slug] = gmdate('Y-m-d H:i:s', time() + (int)round(60 * $from));
            bts_pdo()->prepare('UPDATE ' . $table('trash') . " SET content_front_matter = JSON_SET(content_front_matter, '$.scheduled_at', ?) WHERE id = ?")->execute([$times[$slug], $trash[$slug]]);
        }
        return [$ids, $trash, $times];
    };
    /** A notice's own words, after its icon and its heading. */
    $says = static fn(string $notice): string => (string)preg_replace('/^(?:✓Done|!Warning|!Needs attention)/u', '', $notice);
    /** The time as Admin shows it. */
    $shown = static fn(string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Indiana/Indianapolis'))->format('M j, Y g:i A') . ' America/Indiana/Indianapolis';
    $state = static function (int $id) use ($site): array {
        $row = bts_row($site, 'posts', 'id = ?', [$id]);
        $front = json_decode((string)($row['content_front_matter'] ?? ''), true);
        return [(string)($row['status'] ?? 'missing'), (string)($row['slug'] ?? ''), (string)($row['scheduled_at'] ?? ''), (string)($front['scheduled_at'] ?? '')];
    };

    [$ids, $trash, $times] = $trashed(['mooring-past' => -3 * 24 * 60, 'mooring-ahead' => 2 * 24 * 60]);
    $answer = $send('/admin/restore.php', ['csrf_token' => $token(), 'trash_id' => (string)$trash['mooring-past']]);
    bts_check_same($says($answer), 'Restored. “Mooring past” came back as a draft because its scheduled time, ' . $shown($times['mooring-past']) . ', has passed. Publish it, or schedule it for a new time.', 'Restore, for the post whose time has passed, says:');
    bts_check_same($state($ids['mooring-past']), ['draft', 'mooring-past', '', ''], 'Its status, its slug, and the time its row and its front matter hold');
    $home = $visit();
    bts_check($post($ids['mooring-past'])['status'] === 'draft' && $public('mooring-past') === 404 && !str_contains($home, 'Mooring past') && str_contains($home, '</html>'),
        'After a visit to Home it is still a draft, and no visitor can open it (' . bts_show($post($ids['mooring-past'])) . ')');

    $answer = $send('/admin/restore.php', ['csrf_token' => $token(), 'trash_id' => (string)$trash['mooring-ahead']]);
    bts_check_same($says($answer), 'Restored “Mooring ahead” as scheduled stream post.', 'Restore, for the post whose time is still to come, says:');
    bts_check_same($state($ids['mooring-ahead']), ['scheduled', 'mooring-ahead', $times['mooring-ahead'], $times['mooring-ahead']], 'Its status, its slug, and the time its row and its front matter hold');
    $visit();
    bts_check($post($ids['mooring-ahead'])['status'] === 'scheduled' && $public('mooring-ahead') === 404, 'After a visit to Home it still waits for its time (' . bts_show($post($ids['mooring-ahead'])) . ')');
    bts_pdo()->exec('UPDATE ' . $table('posts') . ' SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 5 SECOND WHERE id = ' . $ids['mooring-ahead']);
    $visit();
    bts_check($post($ids['mooring-ahead'])['status'] === 'published' && $public('mooring-ahead') === 200, 'Once its time comes, a visit to Home publishes it (' . bts_show($post($ids['mooring-ahead'])) . ')');

    // The bulk action, for two whose time has passed, the second by a
    // second, and one whose time is to come.
    [$ids, $trash, $times] = $trashed(['anchor-first' => -40 * 24 * 60, 'anchor-second' => -1 / 60, 'anchor-third' => 60]);
    $answer = $send('/admin/content.php?status=trash', ['csrf_token' => $token(), 'bulk_action' => 'restore', 'selected' => array_map(static fn(int $id): string => 'trash|' . $id, array_values($trash))]);
    bts_check_same($says($answer), 'Bulk action complete. 3 posts restored. 2 came back as drafts because their scheduled times have passed: “Anchor first”, ' . $shown($times['anchor-first']) . '; “Anchor second”, ' . $shown($times['anchor-second']) . '. Publish them, or schedule them for new times.', 'The bulk action says:');
    $visit();
    bts_check_same(array_map(static fn(int $id): string => $post($id)['status'], $ids), ['anchor-first' => 'draft', 'anchor-second' => 'draft', 'anchor-third' => 'scheduled'], 'The three after a visit to Home');
    [$ids, $trash, $times] = $trashed(['anchor-alone' => -60]);
    $answer = $send('/admin/content.php?status=trash', ['csrf_token' => $token(), 'bulk_action' => 'restore', 'selected' => ['trash|' . $trash['anchor-alone']]]);
    bts_check_same($says($answer), 'Bulk action complete. 1 post restored. “Anchor alone” came back as a draft because its scheduled time, ' . $shown($times['anchor-alone']) . ', has passed. Publish it, or schedule it for a new time.', 'The bulk action, for one, says:');

    // It comes back under the rules of a draft: refused while another draft
    // has its slug, and not while a published post has it.
    [$ids, $trash, $times] = $trashed(['capstan-notes' => -60]);
    $kept = $seed(['draft' => ['capstan-notes', 'Capstan notes, kept', 'draft', 0]]);
    $answer = $send('/admin/restore.php', ['csrf_token' => $token(), 'trash_id' => (string)$trash['capstan-notes']]);
    bts_check($says($answer) === 'A draft already uses this slug. Rename or remove it first.' && $post($ids['capstan-notes'])['status'] === 'trash' && (bts_row($site, 'trash', 'post_id = ?', [$ids['capstan-notes']])['original_status'] ?? '') === 'scheduled',
        'While another draft has its slug it stays in Trash (' . $answer . ')');
    $send('/admin/publish.php', ['csrf_token' => $token(), 'post_id' => (string)$kept['draft'], 'type' => 'draft', 'return' => 'content']);
    $answer = $send('/admin/restore.php', ['csrf_token' => $token(), 'trash_id' => (string)$trash['capstan-notes']]);
    $visit();
    bts_check(str_contains($answer, 'came back as a draft') && $post($kept['draft'])['status'] === 'published' && $state($ids['capstan-notes']) === ['draft', 'capstan-notes', '', ''],
        'Once that one is published, it comes back as a draft, and stays one (' . $answer . ')');
});

bts_section('A run that can\'t read the posts says so', static function () use ($site, &$owner, $seed, $post, $runNow, $token): void {
    $prefix = bts_site($site)['prefix'];
    $root = bts_site($site)['root'];
    $ids = $seed(['due' => ['halyard-due', 'Halyard due', 'scheduled', -60]]);
    $key = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
        bms_set_setting('scheduled_tasks_web_cron_enabled', '1');
        bts_out(bms_scheduled_tasks_generate_web_cron_key());
        PHP);
    $cron = static function () use ($site, $key): array {
        $jar = [];
        $answer = bts_request($site, '/api/v1/cron', $jar, null, ['headers' => ['X-Bonumark-Cron-Key: ' . $key]]);
        return [$answer['status'], json_decode($answer['body'], true)['ok'] ?? null, bts_header($answer, 'Retry-After') !== ''];
    };
    /** The command line run as a host's cron job makes it: its exit code, ok, and message. */
    $command = static function () use ($root): array {
        $run = bts_capture([PHP_BINARY, $root . '/scripts/run-scheduled-tasks.php'], null, 60, null, $root);
        $said = (array)json_decode(trim($run['stdout']), true);
        return [$run['status'], $said['ok'] ?? null, (string)($said['message'] ?? '')];
    };
    bts_pdo()->exec("RENAME TABLE `{$prefix}posts` TO `{$prefix}posts_away`");
    try {
        [$web, $line, $screen] = [$cron(), $command(), $runNow()];
    } finally {
        bts_pdo()->exec("RENAME TABLE `{$prefix}posts_away` TO `{$prefix}posts`");
    }
    bts_check_same($web, [503, false, true], 'Web cron answers that it failed, and to try again:');
    bts_check($line[0] === 1 && $line[1] === false && str_contains($line[2], 'could not be read'), 'The command says so, and ends with 1 (' . bts_show($line) . ')');
    bts_check(str_contains($screen, 'could not be read') && !str_contains($screen, 'No due scheduled posts were waiting.'), 'So does Run Now (' . $screen . ')');
    // The whole database can't be reached.
    $config = (string)file_get_contents($root . '/_bonumark_stream/config.php');
    file_put_contents($root . '/_bonumark_stream/config.php', str_replace("'host' => '" . getenv('BMS_DB_HOST') . "'", "'host' => '127.0.0.1:1'", $config));
    try {
        $line = $command();
    } finally {
        file_put_contents($root . '/_bonumark_stream/config.php', $config);
    }
    bts_check($line[0] === 1 && $line[1] === false && $line[2] === 'The site’s database could not be read, so no scheduled task ran. The server error log has the detail.', 'The command says so too when the database is gone (' . bts_show($line) . ')');
    // One that isn't set up yet answers as before.
    rename($root . '/_bonumark_stream/installed.lock', $root . '/_bonumark_stream/installed.lock.away');
    try {
        $line = $command();
    } finally {
        rename($root . '/_bonumark_stream/installed.lock.away', $root . '/_bonumark_stream/installed.lock');
    }
    bts_check_same($line, [0, true, 'Scheduled tasks are unavailable until Bonumark Stream is installed and ready.'], 'A site that isn\'t set up yet says that it isn\'t:');
    [$web, $line] = [$cron(), $command()];
    bts_check($web === [200, true, false] && $line[0] === 0 && $line[1] === true && $post($ids['due'])['status'] === 'published', 'With the posts back, a run publishes the one that was due (' . bts_show([$web, $line]) . ')');
});

bts_finish('Scheduled publishing runtime regression');
