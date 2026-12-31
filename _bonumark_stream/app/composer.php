<?php
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/pwa.php';
require_once __DIR__ . '/places.php';

/** The most texts that weren't posted, and beside them the most shares, that the composer keeps for an account. */
const BMS_COMPOSER_KEPT = 10;

/** The draft_key of the autosaves row that holds what the composer keeps for an account. The editor's keys are hashes. */
const BMS_COMPOSER_RECORD = 'composer';

/** A form that was sent for a text that was saved or discarded since it was opened (bms_composer_begin_request()). */
final class BmsComposerTextGone extends InvalidArgumentException
{
    /** $key is the key those words go by from here on. $unchanged says that they are ones that were saved or discarded, and that no composer needs to keep them. */
    public function __construct(string $message, public readonly string $key, public readonly bool $unchanged)
    {
        parent::__construct($message);
    }
}

/**
 * The key of a new composer form, or $key for one that goes on from another
 * (bms_composer_key_beside()). The session knows the forms it gave out, and
 * what became of each: receipts of this browser's, never a second content
 * store. A text the composer keeps goes by its form's key in every browser
 * (bms_composer_kept()).
 */
function bms_composer_request_key(string $key = ''): string
{
    $key = $key !== '' ? $key : bin2hex(random_bytes(16));
    $_SESSION['bms_composer_requests'][$key] = ['state' => 'ready', 'user_id' => bms_current_user_id(), 'created' => time()];
    // A form that nothing was saved from is forgotten after a day: a kept
    // text's is known by the account's record too. What a form saved is known
    // for as long as the session lasts, the newest 100 of them, so that the
    // same form sent again days later isn't saved again. An uncertain request
    // remains blocked.
    $complete = [];
    foreach ($_SESSION['bms_composer_requests'] as $id => $entry) {
        $state = $entry['state'] ?? '';
        if ($state === 'complete') {
            $complete[] = $id;
        } elseif ($state !== 'working' && (int)($entry['created'] ?? 0) < time() - 86400) {
            unset($_SESSION['bms_composer_requests'][$id]);
        }
    }
    foreach (array_slice($complete, 0, -100) as $id) {
        unset($_SESSION['bms_composer_requests'][$id]);
    }
    return $key;
}

/** What this session knows of the form $key, or null when it isn't one of the signed-in account's. */
function bms_composer_request(string $key): ?array
{
    $entry = $_SESSION['bms_composer_requests'][$key] ?? null;
    return is_array($entry) && ($entry['user_id'] ?? null) === bms_current_user_id() ? $entry : null;
}

/** Have this session know the key of a kept text that a composer of its shows, as that of a form it can send. */
function bms_composer_know_key(string $key): void
{
    $_SESSION['bms_composer_requests'][$key] = ['kept' => true, 'created' => time()] + (bms_composer_request($key) ?? ['state' => 'ready', 'user_id' => bms_current_user_id()]);
}

/**
 * The key for a form that renews its token, as when its sign-in has ended
 * (renewComposer(), assets/stream-owner.js): $asked, the one it has, while this
 * session knows it, or when it is of a text the composer keeps, or kept until
 * it, or one made beside it, was saved or discarded, so that the form is still
 * known as that text's.
 * Any other form gets a new one, and so does one that names none, as one
 * opened before an upgrade.
 */
function bms_composer_renewed_key(string $asked): string
{
    if (bms_composer_request($asked) !== null) {
        return $asked;
    }
    if (preg_match('/^[0-9a-f]{32}$/D', $asked) === 1) {
        $kept = bms_composer_kept();
        // Where the database can't say, its next save asks again.
        if ($kept === null || isset($kept['gone'][$asked]) || bms_composer_find($kept, $asked) !== null || bms_composer_gone_beside($kept, $asked) !== []) {
            bms_composer_know_key($asked);
            return $asked;
        }
    }
    return bms_composer_request_key();
}

/** The largest request PHP takes, in bytes (post_max_size), or 0 without a limit. */
function bms_composer_upload_limit(): int
{
    return max(0, (int)bms_php_ini_bytes(trim((string)ini_get('post_max_size'))));
}

/** Whether PHP dropped this request's fields and files because it was larger than that. */
function bms_composer_request_too_large(): bool
{
    $limit = bms_composer_upload_limit();
    return $_POST === [] && $_FILES === [] && $limit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit;
}

/**
 * What the owner wrote and attached in a composer, so that a form sent twice
 * is told from another text under the same key. What the page fills in by
 * itself, such as a link card, is no part of it.
 */
function bms_composer_sent(array $input, array $files): string
{
    $written = [];
    foreach (['stream_body', 'stream_title', 'stream_slug', 'stream_description', 'stream_seo_title', 'location_place_id', 'activitypub_reply_object_uri'] as $field) {
        $written[] = is_string($input[$field] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $input[$field])) : '';
    }
    $attached = array_map(static fn(array $file): array => [$file['name'] ?? '', $file['size'] ?? 0], array_filter($files, 'is_array'));
    return hash('sha256', (string)json_encode([$written, $attached], JSON_INVALID_UTF8_SUBSTITUTE));
}

/** What tells the words of a text from another's, whatever title, address or place stands beside them. */
function bms_composer_words(array $input): string
{
    return hash('sha256', trim(str_replace(["\r\n", "\r"], "\n", bms_request_text($input, 'stream_body'))));
}

/**
 * Which page a composer's form is on, as it says: its name (composer_page), and
 * the words of the text that it has ('from', bms_composer_words()), '' for none:
 * those it sent last and that weren't saved, or else those of the kept text
 * that it was opened with (composer_from; the script changes it as the page
 * sends others). A page from before an upgrade says neither: its session stands
 * for it. 'told_of' has the keys that bms_composer_saved_beside() gave when it
 * was told, and whether it was told that the words were saved.
 *
 * @return array{page: string, from: string, told_of: array<string, bool>}
 */
function bms_composer_page(array $input): array
{
    $page = bms_request_text($input, 'composer_page');
    $page = preg_match('/^[0-9a-f]{32}$/D', $page) === 1 ? $page : bms_composer_session_page();
    $known = $_SESSION['bms_composer_pages'][$page] ?? [];
    $from = $known['from'] ?? bms_request_text($input, 'composer_from');
    return ['page' => $page, 'from' => preg_match('/^[0-9a-f]{64}$/D', $from) === 1 ? $from : '', 'told_of' => $known['told_of'] ?? []];
}

/** Note in the session that the page $page sent something, and $what of it: 'from' or 'told_of' (bms_composer_page()). The newest 100 pages are known. */
function bms_composer_note_page(string $page, array $what): void
{
    if ($page !== '') {
        $pages = $_SESSION['bms_composer_pages'] ?? [];
        $_SESSION['bms_composer_pages'] = array_slice(array_diff_key($pages, [$page => 1]) + [$page => $what + ($pages[$page] ?? [])], -100, null, true);
    }
}

/** What stands for the pages of this session that have no name of their own. */
function bms_composer_session_page(): string
{
    return session_status() === PHP_SESSION_ACTIVE ? 'session ' . ($_SESSION['bms_composer_page'] ??= bin2hex(random_bytes(16))) : '';
}

/**
 * The key that the words $words of the form $key go by, which is on the page
 * $page (bms_composer_page()). The same words, made of the same text, are one,
 * whichever page sends them. What the page sent before, and wasn't saved, its
 * next words take the place of, by whatever key that goes. Otherwise it is
 * $key: a kept text goes by one key on every page that shows it. But when it
 * says something else now than what this page had last, another page has changed
 * it, or put its own there: a text of its own, which this page never showed. It
 * keeps the key, and this page's words go by one made of the key and the words.
 * So do other words than those of a text whose save was begun and not
 * confirmed: that one stays as it is.
 */
function bms_composer_own_key(array $kept, string $key, array $page, string $words): string
{
    $first = static function (callable $is) use ($kept): string {
        return (string)(array_values(array_filter($kept['texts'], $is))[0]['composer_request_key'] ?? '');
    };
    $says = static fn(array $text): bool => bms_composer_words($text) === $words;
    $same = $words === bms_composer_words([]) ? '' : $first(static fn(array $other): bool => $says($other) && bms_composer_keys_are_akin($key, $other['composer_request_key']));
    if ($same !== '') {
        return $same;
    }
    $sent = static fn(array $text): bool => $page['page'] !== '' && in_array($page['page'], $text['pages'] ?? [], true);
    $own = preg_match('/^[0-9a-f]{32}$/D', $page['page']) !== 1 ? '' : $first(static fn(array $text): bool => $sent($text) && empty($text['unconfirmed']));
    if ($own !== '') {
        return $own;
    }
    // The page that made a text by such a key can have written on in it.
    while (($text = bms_composer_find($kept, $key)) !== null && !$says($text) && (!empty($text['unconfirmed']) || (!$sent($text) && !in_array(bms_composer_words($text), [$page['from'], bms_composer_words([])], true)))) {
        $key = bms_composer_key_beside($key, $words);
    }
    return $key;
}

/**
 * The key of a text that a page made beside the one that goes by $key: of the
 * words $words, or a new one. The first half of both is the same, so all that
 * was made of one text is known by it (bms_composer_keys_are_akin()).
 */
function bms_composer_key_beside(string $key, string $words = ''): string
{
    return substr($key, 0, 16) . substr(hash('sha256', $key . ($words !== '' ? $words : random_bytes(16))), 0, 16);
}

/** Whether what goes by $key and by $other was made of the same text. */
function bms_composer_keys_are_akin(string $key, string $other): bool
{
    return strlen($key) === 32 && substr($key, 0, 16) === substr($other, 0, 16);
}

/** What $kept says is gone, saved or discarded, by the other keys that were made beside $key, or $key beside them. */
function bms_composer_gone_beside(array $kept, string $key): array
{
    return array_filter($kept['gone'] ?? [], static fn(string $other): bool => $other !== $key && bms_composer_keys_are_akin($key, $other), ARRAY_FILTER_USE_KEY);
}

/** Those of them that say that the words $words were saved, as when a page emptied its box, typed them again and posted them, or may have been. */
function bms_composer_saved_beside(array $kept, string $key, string $words): array
{
    return $words === bms_composer_words([]) ? [] : array_filter(bms_composer_gone_beside($kept, $key), static fn(array $gone): bool => !empty($gone['saved'])
        ? ($gone['words'][0] ?? '') === $words
        : !empty($gone['unconfirmed']) && in_array($words, $gone['words'] ?? [], true));
}

/** Whether the words $words were saved by the form $key, or by one made beside it. */
function bms_composer_was_saved(string $key, string $words): bool
{
    $gone = bms_composer_kept()['gone'] ?? [];
    $gone = array_filter($gone, static fn(string $other): bool => $other === $key || bms_composer_keys_are_akin($key, $other), ARRAY_FILTER_USE_KEY);
    return array_filter($gone, static fn(array $one): bool => !empty($one['saved']) && ($one['words'][0] ?? '') === $words) !== [];
}

/**
 * Hold the save that the form $key asks for, so that it is made once: in the
 * session, and, for a text the composer keeps, in the account's record, for
 * every browser that shows it. Null to save now. When what was sent ($sent,
 * bms_composer_sent()) was saved already, where that led ('to'), and whether
 * from another tab or browser ('elsewhere').
 *
 * A text that was saved or discarded since the form was opened isn't saved
 * again by it: what was sent then is thrown back (BmsComposerTextGone), with a
 * key of its own. The page takes that one, and sent again it is saved. A page
 * that doesn't take it, as one opened before an upgrade, sends the same words
 * under the old key: $key becomes the new one then.
 *
 * $words tells the words among it (bms_composer_words()), and $page the page
 * that sends it (bms_composer_page()): where another one changed the kept text
 * since, $key becomes that of a text of its own (bms_composer_own_key()). Of the
 * texts the composer keeps, what one page sends twice, as when the first answer
 * was lost, is saved once, whatever key it went by. And words that another page
 * made of the same text, and saved by a key of their own, aren't saved again
 * untold. $input, what was sent, stands in the record while it is saved: where
 * that is never confirmed, it is what has to be looked for. What a page sends
 * then is refused once, and other words than those can be sent after that.
 */
function bms_composer_begin_request(string &$key, string $sent = '', string $words = '', array $page = ['page' => '', 'from' => ''], array $input = []): ?array
{
    $entry = bms_composer_request($key);
    if (isset($entry['told']) && $entry['told']['sent'] === $sent && $entry['told']['page'] === $page['page']) {
        $key = $entry['told']['key'];
        $entry = bms_composer_request($key);
    }
    $kept = bms_composer_kept();
    if ($kept === null && ($entry === null || !empty($entry['kept']))) {
        throw new RuntimeException('It can\'t be told right now whether this text was posted already, so it was not posted. It is still here. Try again in a moment.');
    }
    foreach ($sent !== '' && preg_match('/^[0-9a-f]{32}$/D', $page['page']) === 1 ? $kept['gone'] ?? [] : [] as $saved) {
        if (!empty($saved['saved']) && ($saved['page'] ?? '') === $page['page'] && ($saved['sent'] ?? '') === $sent) {
            return ['to' => (string)$saved['to'], 'elsewhere' => false];
        }
    }
    $unconfirmed = 'The previous save could not be confirmed. Check your Stream and Drafts before starting another post. Your text is still here.';
    $own = $kept === null ? $key : bms_composer_own_key($kept, $key, $page, $words);
    if ($kept !== null && !empty(bms_composer_find($kept, $own)['unconfirmed'])) {
        // These words may be posted already. Others can go on by the form's own key.
        throw new InvalidArgumentException($unconfirmed);
    }
    if ($own !== $key && (empty(bms_composer_find($kept, $key)['unconfirmed']) || bms_composer_find($kept, $own) !== null)) {
        $key = $own;
        bms_composer_know_key($key);
        $entry = bms_composer_request($key);
    }
    $gone = $kept['gone'][$key] ?? null;
    $here = ($entry['state'] ?? '') === 'complete';
    if ($gone === null && $here) {
        $gone = ['saved' => true, 'sent' => $entry['sent'] ?? '', 'to' => $entry['return_to'], 'words' => []];
    }
    $beside = $kept['gone'][bms_composer_key_beside($key, $words)] ?? [];
    if ($gone !== null && $sent !== '' && ($beside['sent'] ?? '') === $sent) {
        // This form was sent already, beside a kept text that is gone since.
        $gone = $beside;
    }
    // That they may have been saved, as this page was told, isn't that they were.
    $untold = array_filter(bms_composer_saved_beside($kept ?? [], $key, $words), static fn(array $other, string $by): bool => ($page['told_of'][$by] ?? null) !== !empty($other['saved']), ARRAY_FILTER_USE_BOTH);
    $saved = array_filter($untold, static fn(array $other): bool => !empty($other['saved']));
    // Another page has posted these very words: that is what is said, also
    // where this form saved others before.
    if ($untold !== [] && ($gone === null || ($saved !== [] && (empty($gone['saved']) || !in_array($words, $gone['words'] ?? [], true))))) {
        $gone = ['sent' => 'by another key', 'words' => [$words]] + array_values($saved ?: $untold)[0];
        $here = false;
    }
    if ($gone !== null) {
        if (!empty($gone['saved']) && ($sent === '' || in_array($gone['sent'] ?? '', ['', $sent], true))) {
            return ['to' => (string)$gone['to'], 'elsewhere' => !$here];
        }
        // What is saved by the new key is known to every page with this text too, and this one is told of what was saved so far.
        $new = bms_composer_request_key(bms_composer_key_beside($key));
        $_SESSION['bms_composer_requests'][$new]['kept'] = true;
        bms_composer_note_page($page['page'], ['told_of' => array_map(static fn(array $other): bool => !empty($other['saved']), bms_composer_saved_beside($kept ?? [], $new, $words)) + ($page['told_of'] ?? [])]);
        $_SESSION['bms_composer_requests'][$key] = ['told' => ['sent' => $sent, 'key' => $new, 'page' => $page['page']]] + ($entry ?? ['state' => isset($kept['gone'][$key]) ? 'gone' : 'ready', 'user_id' => bms_current_user_id(), 'created' => time()]);
        throw new BmsComposerTextGone(match (true) {
            !empty($gone['unconfirmed']) && in_array($words, $gone['words'] ?? [], true) => 'The previous save could not be confirmed. Check your Stream and Drafts. Your text is still here. If it isn\'t there, send it again to post it.',
            $here => 'Another text was already saved from this form, and this one was not. It is still here. Send it again to save it too.',
            // Also when its page emptied the box, and posted a photo.
            empty($gone['saved']) || (($gone['words'][0] ?? '') === bms_composer_words([]) && $words !== bms_composer_words([])) => 'This text was discarded in another tab or browser, so it was not posted. It is still here. Send it again to post it.',
            default => 'This text was saved already, from another tab or browser. What you sent now was not. It is still here. Send it again to save it too.',
        // Words that this page itself posted others in place of weren't saved,
        // as it is told, and are kept like any other refused text.
        }, $new, in_array($words, $gone['words'] ?? [], true) && !(!empty($gone['saved']) && ($gone['page'] ?? '') === $page['page'] && ($gone['words'][0] ?? '') !== $words));
    }
    $held = $kept === null ? null : bms_composer_find($kept, $key);
    if ($entry === null && $held === null) {
        throw new InvalidArgumentException('This composer has expired. Copy your text, reload the page, and try again.');
    }
    if (($entry['state'] ?? 'ready') !== 'ready' || !empty($held['unconfirmed'])) {
        throw new InvalidArgumentException($unconfirmed);
    }
    $noted = $held !== null || !empty($entry['kept']);
    if ($noted) {
        // From here on no other browser can send it. Until its save is done,
        // or refused, every composer says that it was not confirmed. This
        // session knows the save by its number, and when it is over, or never
        // began, the mark is void (bms_composer_with_held()).
        bms_composer_know_key($key);
        bms_composer_note_page($page['page'], []);
        $save = $_SESSION['bms_composer_requests'][$key]['save'] = bin2hex(random_bytes(8));
        $mine = bms_composer_change(static function (array &$kept) use ($key, $page, $words, $input, $held, $save): bool {
            $text = bms_composer_find($kept, $key);
            if (($text === null) !== ($held === null) || isset($kept['gone'][$key]) || !empty($text['unconfirmed']) || bms_composer_own_key($kept, $key, $page, $words) !== $key) {
                return false;
            }
            $sent = ($input === [] ? $text : bms_composer_text_in_place($input, $key, $page, $text ?? [])) ?? [];
            if (bms_composer_has_words($sent) || bms_composer_filled_in($sent)) {
                bms_composer_page_has($kept, $sent, $key);
                bms_composer_put($kept, ['unconfirmed' => true, 'was' => $text === null ? '' : bms_composer_words($text), 'save' => $save] + $sent);
            } else {
                // Its box was emptied: that text is given up, and a photo isn't kept.
                $kept['texts'] = array_values(array_filter($kept['texts'], static fn(array $other): bool => $other['composer_request_key'] !== $key));
            }
            return true;
        });
        if (!$mine) {
            // Another browser was first. This one is told how that went.
            return bms_composer_begin_request($key, $sent, $words, $page, $input);
        }
    }
    try {
        bms_composer_guard_request($key, $sent, $words);
    } catch (Throwable $e) {
        // Nothing was begun.
        $_SESSION['bms_composer_requests'][$key]['state'] = 'ready';
        if ($noted) {
            try {
                bms_composer_change(static fn(): bool => true);
            } catch (Throwable $failure) {
                bms_log_admin_exception('composer', $failure);
            }
        }
        throw $e;
    }
    return null;
}

/** Note in the session that the save of the form $key begins, and store that before the database is written. A worker failure must not enable a blind retry. */
function bms_composer_guard_request(string $key, string $sent, string $words): void
{
    $_SESSION['bms_composer_requests'][$key] = ['state' => 'working', 'sent' => $sent, 'words' => $words] + ($_SESSION['bms_composer_requests'][$key] ?? []);
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $account = bms_current_user_id();
    if (!session_write_close()) {
        throw new RuntimeException('The save guard could not be stored. Your post has not been submitted.');
    }
    // The session goes on, or the save stops: without it the post would
    // have no author, and its save could not be noted.
    for ($try = 0; $try < 3 && session_status() !== PHP_SESSION_ACTIVE; $try++) {
        usleep($try * 100000);
        bms_start_secure_session();
    }
    if (session_status() !== PHP_SESSION_ACTIVE || ($_SESSION['bms_composer_requests'][$key]['state'] ?? '') !== 'working' || bms_current_user_id() !== $account) {
        throw new RuntimeException('Your sign-in could not be read again. Your post has not been submitted.');
    }
}

/**
 * Rolls back the save of a post that failed. Returns whether the database did
 * so: where its connection is gone, what it hadn't confirmed went with it, and
 * the text is kept all the same.
 */
function bms_composer_roll_back(): bool
{
    try {
        return bms_db()->inTransaction() && bms_db()->rollBack();
    } catch (Throwable $e) {
        bms_log_admin_exception('quick-post', $e);
        return false;
    }
}

/**
 * The form $key is saved: the account's record knows it from here on, in the
 * save's own transaction, so that every browser sees both or neither, and a
 * form whose answer was lost isn't saved again once its browser has another
 * sign-in. A text the composer keeps goes with it. $returnTo is where the save
 * leads, and $page the name of the page that asked for it.
 */
function bms_composer_settle_request(string $key, string $sent, string $words, string $returnTo, string $page = ''): void
{
    $settle = static fn(): mixed => bms_composer_change(static function (array &$kept) use ($key, $sent, $words, $returnTo, $page): void {
        bms_composer_let_go($kept, $key, ['saved' => true, 'sent' => $sent, 'to' => $returnTo, 'page' => $page], $words);
    });
    if (!empty(bms_composer_request($key)['kept'])) {
        $settle();
        return;
    }
    // A new text is saved also where the record can't be written.
    bms_db()->exec('SAVEPOINT bms_composer_record');
    try {
        $settle();
    } catch (Throwable $e) {
        // Where the save's transaction went with it, this fails, and the save.
        bms_db()->exec('ROLLBACK TO SAVEPOINT bms_composer_record');
        bms_log_admin_exception('composer', $e);
    }
}

function bms_composer_complete_request(string $key, string $returnTo): void
{
    $entry = ['state' => 'complete', 'return_to' => $returnTo] + (array)($_SESSION['bms_composer_requests'][$key] ?? []);
    // The last one saved is the last one forgotten (bms_composer_request_key()).
    unset($_SESSION['bms_composer_requests'][$key]);
    $_SESSION['bms_composer_requests'][$key] = $entry;
    // What the form had while it had no words went with the post.
    $held = bms_composer_session_held(bms_composer_account());
    if ($held !== []) {
        $held['texts'] = array_filter($held['texts'], static fn(array $text): bool => $text['composer_request_key'] !== $key);
        bms_composer_hold_in_session($held, bms_composer_account());
    }
}

/**
 * Forget the text kept under $key, and only that one, in every browser. False
 * when none is, as after it was posted, unless the box of the page that asks,
 * $page (bms_composer_page()), was emptied: that let go of its text. Null when
 * another page has changed the text since that one was opened: then it stays.
 */
function bms_composer_discard(string $key, array $page = ['page' => '', 'from' => '']): ?bool
{
    $working = (bms_composer_request($key)['state'] ?? '') === 'working';
    return bms_composer_change(static function (array &$kept) use ($key, $page, $working): ?bool {
        $text = bms_composer_find($kept, $key);
        if ($text === null) {
            return $page['from'] === bms_composer_words([]);
        }
        if ($page['from'] !== '' && bms_composer_own_key($kept, $key, $page, $page['from']) !== $key) {
            return null;
        }
        bms_composer_let_go($kept, $key, ['saved' => false, 'unconfirmed' => $working || !empty($text['unconfirmed'])]);
        return true;
    });
}

/**
 * Keep what the form $key sent, which was not saved, until it is posted or
 * discarded. $safeToRetry says that nothing of it was stored. Where the
 * database can't be written, the session keeps it until it can. False when it
 * isn't kept, as the same words were saved after all, or discarded meanwhile.
 * A form whose words were taken out lets go of the text it had, and with
 * nothing else in it there is nothing to keep.
 * $key becomes the key the form goes by from here on: another one when the text
 * of $key was saved or discarded, or holds what another page made of it, and
 * when the form let go of that text.
 */
function bms_composer_preserve_request(string &$key, array $input, bool $safeToRetry): bool
{
    if (bms_composer_request($key) !== null) {
        $_SESSION['bms_composer_requests'][$key] = ['kept' => true] + ($safeToRetry ? ['state' => 'ready'] : []) + $_SESSION['bms_composer_requests'][$key];
    }
    $page = bms_composer_page($input);
    $recovery = bms_composer_text_in_place($input, preg_match('/^[0-9a-f]{32}$/D', $key) === 1 ? $key : bin2hex(random_bytes(16)), $page);
    $entry = bms_composer_request($key);
    $working = ($entry['state'] ?? '') === 'working';
    // The words of a save that this session began and that never ended, when these are others.
    $unsure = $working && ($entry['words'] ?? bms_composer_words($input)) !== bms_composer_words($input) ? $entry['words'] : '';
    if ($page['page'] === bms_request_text($input, 'composer_page')) {
        bms_composer_note_page($page['page'], ['from' => bms_composer_words($input)]);
    }
    return bms_composer_change_or_hold(static function (array &$kept) use (&$key, $recovery, $safeToRetry, $working, $unsure): bool {
        if ($unsure !== '' && bms_composer_find($kept, $recovery['composer_request_key']) === null) {
            // Only this session knows of that save: the page is told when it sends those words again, and these go by a key of their own.
            $kept['gone'] += [$recovery['composer_request_key'] => ['unconfirmed' => true, 'words' => [$unsure], 'at' => time()]];
            $recovery['composer_request_key'] = $key = bms_composer_key_beside($recovery['composer_request_key']);
            bms_composer_know_key($key);
            $working = false;
        }
        if (!bms_composer_has_words($recovery)) {
            $own = bms_composer_own_key($kept, $recovery['composer_request_key'], bms_composer_text_page($recovery), bms_composer_words([]));
            $had = [bms_composer_find($kept, $own) ?? [], bms_composer_find($kept, $recovery['composer_request_key']) ?? []];
            $kept['texts'] = array_values(array_filter($kept['texts'], static fn(array $text): bool => $text['composer_request_key'] !== $own || !empty($text['unconfirmed'])));
            bms_composer_page_has($kept, $recovery, '');
            if (array_filter($had, 'bms_composer_has_words') !== [] || !in_array($recovery['from'], ['', bms_composer_words([])], true)) {
                // Another page can still have that text, by its key. A save of it says nothing of this form, and what is written in it next is a text of its own.
                $recovery['composer_request_key'] = $key = bms_composer_key_beside($recovery['composer_request_key']);
                bms_composer_know_key($key);
                $working = false;
            }
            if (!bms_composer_filled_in($recovery)) {
                return true;
            }
        }
        $at = bms_composer_keep_text($kept, $recovery, $safeToRetry, $working);
        $text = bms_composer_find($kept, $at);
        // Where another page's save of the same words was never confirmed, this form goes on by its own key.
        $key = empty($text['unconfirmed']) ? $at : $recovery['composer_request_key'];
        if ($text !== null) {
            bms_composer_know_key($key);
        }
        return $text !== null;
    });
}

/**
 * What the page $page (bms_composer_page()) sent by the key $key, $input, as the
 * composer keeps it, in the place of $before, the text kept there so far: it
 * goes on saying of which share it came, and while its words are the same, the
 * name of each page that sent them.
 */
function bms_composer_text_in_place(array $input, string $key, array $page, array $before = []): array
{
    $text = ['composer_request_key' => $key, 'at' => time(), 'pages' => [$page['page']], 'from' => $page['from']];
    foreach (['stream_body', 'stream_title', 'stream_slug', 'stream_description', 'stream_seo_title',
        'stream_robots', 'stream_scheduled_at', 'stream_submit_action', 'stream_schedule_enabled',
        'activitypub_reply_object_uri', 'location_place_id', 'location_display_mode',
        'link_preview_enabled', 'link_preview_url', 'link_preview_title', 'link_preview_description',
        'link_preview_image', 'link_preview_site_name', 'return_to'] as $field) {
        if (is_string($input[$field] ?? null) && strlen($input[$field]) <= 2 * 1024 * 1024) {
            $text[$field] = $input[$field];
        }
    }
    return bms_composer_with_marks_of($text, $before);
}

/** The text $text with what stays of $before, in whose place it comes: the share it came from, and, of the same words, their pages. */
function bms_composer_with_marks_of(array $text, array $before): array
{
    if ($before !== [] && bms_composer_words($before) === bms_composer_words($text)) {
        $text['pages'] = array_slice(array_values(array_unique([...$text['pages'] ?? [], ...$before['pages'] ?? []])), 0, BMS_COMPOSER_KEPT);
    }
    return $text + array_intersect_key($before, ['share' => 1]);
}

/**
 * Keep $text among the texts of $kept. One that was refused again keeps its
 * place, and what it says of the share it came from; a new one waits after the
 * others. $safeToRetry says that no save of it can have been stored, and
 * $working that one of this session's never ended. The same text is kept once
 * for each address, with the name of each page that sent it: a new one that says
 * all that one kept there already says takes its place. What a form without
 * words had goes by its own key, never in the place of a text. Returns the key
 * it goes by.
 */
function bms_composer_keep_text(array &$kept, array $text, bool $safeToRetry, bool $working): string
{
    $asked = $text['composer_request_key'];
    $words = bms_composer_has_words($text);
    $key = $words ? bms_composer_own_key($kept, $asked, bms_composer_text_page($text), bms_composer_words($text)) : $asked;
    // A save of what another page made of it says nothing of this one.
    $working = $working && $key === $asked;
    if (isset($kept['gone'][$key])) {
        // Its save was stored after all, or it was discarded meanwhile.
        if (in_array(bms_composer_words($text), $kept['gone'][$key]['words'] ?? [], true)) {
            return $key;
        }
        $key = bms_composer_key_beside($key);
        $working = false;
    }
    $before = bms_composer_find($kept, $key) ?? [];
    foreach ($words && empty($before['unconfirmed']) ? $kept['texts'] : [] as $other) {
        if ($other['composer_request_key'] !== $key && empty($other['unconfirmed']) && bms_composer_is_of_address($other, (string)($text['return_to'] ?? '')) && bms_composer_says($other) === bms_composer_says($text)) {
            $kept['texts'] = array_values(array_filter($kept['texts'], static fn(array $one): bool => $one['composer_request_key'] !== $key));
            $before = $other;
            $key = $other['composer_request_key'];
            break;
        }
    }
    bms_composer_page_has($kept, $text, $key);
    if ($words && !empty($before['unconfirmed'])) {
        // It stays as it is until that is known.
        return $key;
    }
    unset($text['unconfirmed'], $text['was'], $text['save']);
    $text = bms_composer_with_marks_of(['composer_request_key' => $key] + $text, $before);
    if (!$safeToRetry && ($working || !empty($before['unconfirmed']))) {
        $text['unconfirmed'] = true;
    }
    bms_composer_put($kept, $text);
    return $key;
}

/** The page that sent $text has the text $key of $kept now, and no other: its name goes from the rest, and what only it had sent goes with it. */
function bms_composer_page_has(array &$kept, array $text, string $key): void
{
    $page = bms_composer_text_page($text)['page'];
    if (preg_match('/^[0-9a-f]{32}$/D', $page) !== 1) {
        return;
    }
    $kept['texts'] = array_values(array_filter($kept['texts'], static fn(array $other): bool => $other['composer_request_key'] === $key || !empty($other['unconfirmed']) || ($other['pages'] ?? []) !== [$page]));
    foreach ($kept['texts'] as $index => $other) {
        if ($other['composer_request_key'] !== $key && in_array($page, $other['pages'] ?? [], true)) {
            $kept['texts'][$index]['pages'] = array_values(array_diff($other['pages'], [$page]));
        }
    }
}

/** The page that sent the kept text $text last, and what it had before, as bms_composer_page() says it. The others that sent the same words come after it among its pages. */
function bms_composer_text_page(array $text): array
{
    return ['page' => (string)($text['pages'][0] ?? ''), 'from' => (string)($text['from'] ?? '')];
}

/** The text of $kept that goes by $key, one that was shared and waits to be shown included, or null. */
function bms_composer_find(array $kept, string $key): ?array
{
    foreach ([...$kept['texts'], ...array_map('bms_composer_share_text', $kept['shares'])] as $text) {
        if (($text['composer_request_key'] ?? '') === $key) {
            return $text;
        }
    }
    return null;
}

/** Whether the text $text has words. A form without any was refused for what else it had. */
function bms_composer_has_words(array $text): bool
{
    return trim((string)($text['stream_body'] ?? '')) !== '';
}

/** All that the text $text says and was given: two that say the same are one. */
function bms_composer_says(array $text): array
{
    return [bms_composer_sent($text, []), trim((string)($text['stream_robots'] ?? '')), trim((string)($text['stream_scheduled_at'] ?? '')), (int)($text['location_place_id'] ?? 0) > 0 ? trim((string)($text['location_display_mode'] ?? '')) : ''];
}

/** Put $text in the place of the one with its key among the texts of $kept, or after them: the newest ten that weren't posted stay, beside them the newest ten shares, what forms without words had, and those whose save was begun: one that is being posted takes no other's place. */
function bms_composer_put(array &$kept, array $text): void
{
    $key = $text['composer_request_key'];
    $kept['shares'] = array_values(array_filter($kept['shares'], static fn(array $share): bool => $share['key'] !== $key));
    $place = array_search($key, array_column($kept['texts'], 'composer_request_key'), true);
    $kept['texts'][$place === false ? count($kept['texts']) : $place] = $text;
    $left = array_fill(0, 4, BMS_COMPOSER_KEPT);
    $kept['texts'] = array_values(array_reverse(array_filter(array_reverse($kept['texts']), static function (array $text) use (&$left): bool {
        return $left[isset($text['share']) ? 1 : (!bms_composer_has_words($text) ? 2 : (empty($text['unconfirmed']) ? 0 : 3))]-- > 0;
    })));
}

/**
 * The text $key of $kept is saved or discarded, as $how says: from here on an
 * older page that sends it is told (bms_composer_begin_request()). The newest
 * 100 are known. $words are those that were saved: what stands there with the
 * mark of their save (bms_composer_begin_request()). Without it, other words are
 * another page's, and stay.
 */
function bms_composer_let_go(array &$kept, string $key, array $how, string $words = ''): void
{
    $text = bms_composer_find($kept, $key);
    $kept['texts'] = array_values(array_filter($kept['texts'], static fn(array $other): bool => $other['composer_request_key'] !== $key));
    $kept['shares'] = array_values(array_filter($kept['shares'], static fn(array $share): bool => $share['key'] !== $key));
    $there = $text === null ? '' : bms_composer_words($text);
    $others = !empty($how['saved']) && empty($text['unconfirmed']) && !in_array($there, ['', $words], true);
    unset($kept['gone'][$key]);
    // Older pages can show what stood there before a save. Discarded, it is only the words of that save that may be posted.
    $was = !empty($how['saved']) ? $text['was'] ?? '' : '';
    $kept['gone'] = array_slice($kept['gone'] + [$key => array_filter($how) + ['words' => array_values(array_unique(array_filter([$words, ...($others ? [] : [$was, $there])]))), 'at' => time()]], -100, null, true);
    if ($others) {
        bms_composer_put($kept, ['composer_request_key' => bms_composer_key_beside($key)] + $text);
    }
}

/**
 * What the composer keeps for the signed-in account, in each of its browsers:
 *
 * - 'texts', which weren't posted, the oldest first, by their form's key
 *   (composer_request_key), with what stood in the form. One that was shared
 *   says so (share). One whose save was never confirmed (unconfirmed) can't be
 *   sent again.
 * - 'shares', which wait to be shown (bms_share_target_store_pending()).
 * - 'gone', by their keys, those that were saved or discarded.
 *
 * They are one record beside the editor's autosaves, whatever Autosave is set
 * to, which goes with the account. Null when the database can't be asked: the
 * composer opens without them then, and nothing changes. What a session holds
 * is taken over (bms_composer_session_held()), but for what a refused form
 * without words had, such as a title or a place: that is no text. It stays in
 * its browser, among the texts here, comes after those, and only at the address
 * where it was refused.
 */
function bms_composer_kept(): ?array
{
    try {
        $held = bms_composer_session_held(bms_composer_account());
        if (($held['shares'] ?? []) !== [] || array_filter($held['texts'] ?? [], 'bms_composer_has_words') !== []) {
            bms_composer_take_over_session();
        }
        $record = bms_db()->prepare('SELECT fields_json FROM ' . bms_table('autosaves') . ' WHERE user_id = ? AND draft_key = ?');
        $record->execute([bms_composer_account(), BMS_COMPOSER_RECORD]);
        // What could not be taken over is shown all the same.
        return bms_composer_with_held(bms_composer_record($record->fetchColumn()), bms_composer_session_held(bms_composer_account()));
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_composer_kept', $e, true);
        return null;
    }
}

/**
 * Change what the composer keeps for $account, the signed-in one, and return
 * what $change returns, which gets it by reference (bms_composer_kept()). Its
 * record is held meanwhile, so two browsers never change it at once. Inside a
 * transaction that is open already, it is part of that one.
 */
function bms_composer_change(callable $change, int $account = 0): mixed
{
    $account = $account > 0 ? $account : bms_composer_account();
    if ($account < 1) {
        throw new RuntimeException('What the composer keeps needs a signed-in account.');
    }
    $pdo = bms_db();
    $inside = $pdo->inTransaction();
    $held = $inside ? [] : bms_composer_session_held($account);
    $wordless = [];
    $work = static function () use ($pdo, $change, $account, $held, &$wordless): mixed {
        $record = $pdo->prepare('SELECT fields_json FROM ' . bms_table('autosaves') . ' WHERE user_id = ? AND draft_key = ? FOR UPDATE');
        $record->execute([$account, BMS_COMPOSER_RECORD]);
        $stored = $record->fetchColumn();
        $kept = bms_composer_with_held(bms_composer_record($stored), $held);
        $result = $change($kept);
        $wordless = array_values(array_filter($kept['texts'], static fn(array $text): bool => !bms_composer_has_words($text)));
        $kept['texts'] = array_values(array_filter($kept['texts'], 'bms_composer_has_words'));
        $json = bms_composer_record_json($kept);
        if ($json !== $stored) {
            $pdo->prepare('INSERT INTO ' . bms_table('autosaves') . " (user_id, draft_key, title, section, markdown, fields_json, created_at, updated_at) VALUES (?, ?, 'What the composer keeps', 'composer', '', ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE fields_json = VALUES(fields_json), updated_at = NOW()")
                ->execute([$account, BMS_COMPOSER_RECORD, $json]);
        }
        return $result;
    };
    $result = $inside ? $work() : bms_retry_after_deadlock(static fn(): mixed => bms_content_transaction($work, 'Look at the composer before you try again.'));
    if (!$inside && ($held !== [] || $wordless !== [])) {
        bms_composer_hold_in_session(['texts' => $wordless], $account);
    }
    return $result;
}

/** As bms_composer_change(), and where the database can't be written, the same in the session, until it can. */
function bms_composer_change_or_hold(callable $change): mixed
{
    try {
        return bms_composer_change($change);
    } catch (Throwable $e) {
        bms_log_admin_exception('composer', $e);
        $kept = bms_composer_with_held(bms_composer_record(''), bms_composer_session_held(bms_composer_account()));
        $result = $change($kept);
        bms_composer_hold_in_session($kept, bms_composer_account());
        return $result;
    }
}

/** The account whose texts these are: the signed-in one, also once this request has lost its session. */
function bms_composer_account(): int
{
    static $account = 0;
    return $account = (int)bms_current_user_id() ?: $account;
}

/** The record $json, as bms_composer_kept() gives it. Throws when it can't be read, so that nothing is written over it. */
function bms_composer_record(mixed $json): array
{
    $record = is_string($json) && $json !== '' ? json_decode($json, true, 32, JSON_THROW_ON_ERROR) : [];
    $list = static fn(mixed $of, string $key): array => array_values(array_filter(is_array($of) ? $of : [], static fn(mixed $one): bool => is_array($one) && is_string($one[$key] ?? null)));
    return [
        'texts' => $list($record['texts'] ?? null, 'composer_request_key'),
        'shares' => $list($record['shares'] ?? null, 'key'),
        'gone' => array_filter(is_array($record['gone'] ?? null) ? $record['gone'] : [], 'is_array'),
    ];
}

/**
 * $kept as it is stored: without the shares that waited past their time, and of
 * very large texts the newest, up to 8 MB. Throws when the database takes no
 * statement as large as that: it would end the connection.
 */
function bms_composer_record_json(array $kept): string
{
    $kept['shares'] = bms_share_target_waiting($kept);
    $encode = static fn(array $kept): string => json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    $json = $encode($kept);
    if (strlen($json) > 512 * 1024) {
        $most = min(8 * 1024 * 1024, (int)bms_db()->query('SELECT @@max_allowed_packet')->fetchColumn() - 64 * 1024);
        while (strlen($json) > $most) {
            if (count($kept['texts']) < 2) {
                throw new RuntimeException('This text is larger than the database takes in one statement.');
            }
            array_shift($kept['texts']);
            $json = $encode($kept);
        }
    }
    return $json;
}

/**
 * What this session holds of $account's that belongs in its record, or []: from
 * before an upgrade, when the session kept it all, or from a moment when the
 * database couldn't be written. One text or one share stood there without a
 * list in v0.8.11 and earlier.
 */
function bms_composer_session_held(int $account): array
{
    $list = static function (mixed $of, string $one) use ($account): array {
        $of = is_array($of) ? $of : [];
        $of = isset($of[$one]) ? [$of] : $of;
        return array_values(array_filter($of, static fn(mixed $each): bool => is_array($each) && isset($each[$one]) && in_array((int)($each['user_id'] ?? $account), [0, $account], true)));
    };
    $held = ['texts' => $list($_SESSION['bms_composer_recovery'] ?? null, 'composer_request_key'), 'shares' => $list($_SESSION['bms_share_target_pending'] ?? null, 'created_at')];
    return $account > 0 && ($held['texts'] !== [] || $held['shares'] !== []) ? $held : [];
}

/** Have this session hold $kept's texts and shares for $account, or nothing of it any more. Another account's stay. */
function bms_composer_hold_in_session(array $kept, int $account): void
{
    foreach (['texts' => 'bms_composer_recovery', 'shares' => 'bms_share_target_pending'] as $list => $name) {
        $others = array_filter(is_array($_SESSION[$name] ?? null) ? $_SESSION[$name] : [], static fn(mixed $each): bool => is_array($each) && !in_array((int)($each['user_id'] ?? $account), [0, $account], true));
        unset($_SESSION[$name]);
        $all = [...array_values($others), ...array_map(static fn(array $each): array => ['user_id' => $account] + $each, $kept[$list] ?? [])];
        if ($all !== []) {
            $_SESSION[$name] = $all;
        }
    }
}

/**
 * $kept with what the session held ($held) after it. What is there by its key
 * already stays, unless the session's is as new, or one of its own
 * (bms_composer_own_key()). The mark of a save that this session began, and
 * knows to be over, goes: it couldn't be taken away then.
 */
function bms_composer_with_held(array $kept, array $held): array
{
    $known = static function (array $text): array {
        $entry = isset($text['save']) ? bms_composer_request((string)$text['composer_request_key']) : null;
        $over = $entry !== null && ($entry['save'] ?? '') === $text['save'] && ($entry['state'] ?? '') !== 'working';
        return $over ? array_diff_key($text, ['unconfirmed' => 1, 'was' => 1, 'save' => 1]) : $text;
    };
    $kept['texts'] = array_map($known, $kept['texts']);
    foreach (array_map($known, $held['texts'] ?? []) as $text) {
        unset($text['user_id']);
        // One from before an upgrade doesn't say its page, and was of this session's.
        $text += ['pages' => [bms_composer_session_page()]];
        $key = (string)$text['composer_request_key'];
        if (!bms_composer_has_words($text) && (isset($kept['gone'][$key]) || bms_composer_has_words(bms_composer_find($kept, $key) ?? []))) {
            continue; // What that form had went with the post that was made of it, or is a text again.
        }
        $working = ($_SESSION['bms_composer_requests'][$key]['state'] ?? '') === 'working';
        $before = bms_composer_find($kept, $key);
        if ($before === null || (int)($text['at'] ?? 0) >= (int)($before['at'] ?? 0) || bms_composer_own_key($kept, $key, bms_composer_text_page($text), bms_composer_words($text)) !== $key) {
            bms_composer_keep_text($kept, $text, !$working && empty($text['unconfirmed']), $working || !empty($text['unconfirmed']));
        }
    }
    foreach ($held['shares'] ?? [] as $share) {
        $sentSignedOut = ($share['sent_signed_out'] ?? false) === true;
        if (isset($kept['gone'][$share['key'] ?? '']) || bms_share_target_place_again($kept, $share, $sentSignedOut)) {
            continue;
        }
        $kept['shares'][] = ['key' => $share['key'] ?? bin2hex(random_bytes(16)), 'sent_signed_out' => $sentSignedOut, 'created_at' => (int)$share['created_at']]
            + array_map('strval', array_intersect_key($share, ['title' => 1, 'text' => 1, 'url' => 1])) + (isset($share['promised']) ? ['promised' => true] : []);
    }
    return $kept;
}

/** Take what the session holds of $account's, the signed-in one, over into its record, as before the session ends. Where that fails, the session goes on holding it. */
function bms_composer_take_over_session(int $account = 0): void
{
    try {
        bms_composer_change(static fn(): bool => true, $account);
    } catch (Throwable $e) {
        bms_log_admin_exception('composer', $e);
    }
}

/** The waiting share $share as the text a composer shows, by its key. */
function bms_composer_share_text(array $share): array
{
    return ['composer_request_key' => $share['key'], 'stream_body' => bms_share_target_body_from_payload(bms_share_target_payload_from_array($share)), 'share' => ['sent_signed_out' => ($share['sent_signed_out'] ?? false) === true]];
}

/**
 * Bring the oldest share that waits, or the one that goes by $key, to the
 * Stream's composer: among the texts of $kept, as one that wasn't posted, so
 * it comes back until it is posted or discarded. What a refused form without
 * words had stays, and comes after it: nothing goes out with a share that
 * wasn't shared. The text is returned, or [] when none waits.
 */
function bms_composer_bring_share(array &$kept, string $key = ''): array
{
    foreach (bms_share_target_waiting($kept) as $share) {
        if ($key !== '' && $share['key'] !== $key) {
            continue;
        }
        $text = bms_composer_share_text($share) + ['at' => time()];
        bms_composer_put($kept, $text);
        return $text;
    }
    return [];
}

/**
 * The Stream's composer was shown (bms_when_page_is_shown()), with the share
 * $key when it brought one, which it keeps from here on. It said that the
 * others come next, so they wait for that, however long it takes.
 */
function bms_composer_note_shown(string $key): void
{
    bms_composer_change(static function (array &$kept) use ($key): void {
        if ($key !== '') {
            bms_composer_bring_share($kept, $key);
        }
        $kept['shares'] = array_map(static fn(array $share): array => ['promised' => true] + $share, bms_share_target_waiting($kept));
    });
}

/** The place the kept text $kept is to be posted with, as a post holds one, or [] when it has none, or the place is no longer there. */
function bms_composer_kept_place(array $kept): array
{
    require_once __DIR__ . '/places.php';
    $place = bms_place_get((int)($kept['location_place_id'] ?? 0));
    return $place !== null ? bms_place_snapshot_fields($place, (string)($kept['location_display_mode'] ?? '')) : [];
}

/** Whether the kept text $text is of the composer at the address $returnTo: it was refused there, or it was shared, which is of each of the Stream's. */
function bms_composer_is_of_address(array $text, string $returnTo): bool
{
    return isset($text['share']) || ($text['return_to'] ?? '') === $returnTo;
}

/** Whether a page of this session sent the kept text $text last (bms_composer_note_page()). */
function bms_composer_is_of_this_session(array $text): bool
{
    $page = bms_composer_text_page($text)['page'];
    return isset($_SESSION['bms_composer_pages'][$page]) || $page === 'session ' . ($_SESSION['bms_composer_page'] ?? '');
}

/**
 * The texts of $kept (bms_composer_kept()) for the composer at the address
 * $returnTo, the Stream's or that of the reply to $replyUri, in the order they
 * come up. First those of its own address, the oldest first, and one whose save
 * was never confirmed after those that can be sent. Then, on Home, and wherever
 * that reply is written, those of other addresses that this session didn't
 * send: so a text is found again in another browser, and after signing out and
 * in, and a composer that is opened for a new post is empty. What a form
 * without words had is last, and only where it was refused.
 */
function bms_composer_recoveries_here(array $kept, string $replyUri, string $returnTo): array
{
    $here = [[], [], [], [], []];
    $others = $replyUri !== '' || $returnTo === bms_url_path();
    foreach ($kept['texts'] as $text) {
        $own = bms_composer_is_of_address($text, $returnTo);
        if (($text['activitypub_reply_object_uri'] ?? '') !== $replyUri || (!$own && (!$others || !bms_composer_has_words($text) || bms_composer_is_of_this_session($text)))) {
            continue;
        }
        $here[!bms_composer_has_words($text) ? 4 : ($own ? 0 : 2) + (bms_composer_unconfirmed($text) ? 1 : 0)][] = $text;
    }
    return array_merge(...$here);
}

/** Whether what was shared waits in the Stream's composer at $returnTo: $kept has a text of that address, or an older share, with words. One of another address comes after it. */
function bms_composer_shares_wait(array $kept, string $returnTo): bool
{
    return array_filter(bms_composer_recoveries_here($kept, '', $returnTo), static fn(array $text): bool => bms_composer_has_words($text) && bms_composer_is_of_address($text, $returnTo)) !== [];
}

/** Whether the save of the kept text $kept was never confirmed, here or in another browser, so that it can't be sent again. */
function bms_composer_unconfirmed(array $kept): bool
{
    return !empty($kept['unconfirmed']) || ($_SESSION['bms_composer_requests'][(string)($kept['composer_request_key'] ?? '')]['state'] ?? '') === 'working';
}

/** The text of $kept (bms_composer_kept()) that this composer shows (bms_composer_recoveries_here()), or, when none has words, what the oldest form without any had, or []. */
function bms_composer_recovery(array $kept, string $replyUri, string $returnTo): array
{
    return bms_composer_recoveries_here($kept, $replyUri, $returnTo)[0] ?? [];
}

/** Whether the kept text $text has anything beside its words that was filled in: a title, an address, a description, a time or a place. */
function bms_composer_filled_in(array $text): bool
{
    foreach (['stream_title', 'stream_slug', 'stream_description', 'stream_seo_title', 'stream_robots', 'stream_scheduled_at'] as $field) {
        if (trim((string)($text[$field] ?? '')) !== '') {
            return true;
        }
    }
    return (int)($text['location_place_id'] ?? 0) > 0;
}

/**
 * What was filled in beside the words of the kept text $text, as the composer
 * names it: its title, place and time as they are, and the rest by name.
 *
 * @return list<string>
 */
function bms_composer_filled_in_names(array $text): array
{
    $has = static fn(string $field): string => trim((string)($text[$field] ?? ''));
    $title = $has('stream_title');
    $place = bms_place_from_page(['front_matter' => bms_composer_kept_place($text)]) ?? [];
    $time = $has('stream_scheduled_at');
    if ($time !== '') {
        try {
            $at = new DateTimeImmutable($time, bms_site_timezone());
            $time = bms_format_scheduled_datetime($at->setTimezone(bms_utc_timezone())->format('Y-m-d H:i:s')) . ($at->getTimestamp() <= time() ? ', which has passed' : '');
        } catch (Throwable) {
            // As it was typed.
        }
    }
    return array_values(array_filter([
        $title !== '' ? 'the title “' . (bms_text_length($title) > 80 ? rtrim(bms_text_substr($title, 0, 80)) . '…' : $title) . '”' : '',
        $place !== [] ? 'the place ' . ((string)$place['name'] !== '' ? $place['name'] : (string)current(array_filter([$place['area_label'] ?? '', bms_place_location_line($place), 'you chose']))) : '',
        $time !== '' ? 'the time ' . $time : '',
        $has('stream_slug') !== '' ? 'a slug' : '',
        $has('stream_description') !== '' ? 'a description' : '',
        $has('stream_seo_title') !== '' ? 'a search title' : '',
        $has('stream_robots') !== '' ? 'a choice for search indexing' : '',
    ]));
}

/**
 * What the composer says beside the text it brings back, $recovery, one of
 * $kept, where its Discard button is, and how: a message and a type. [] when
 * there is none. $justShared says that this is the first time a share is shown.
 */
function bms_composer_kept_notice(array $kept, array $recovery, string $replyUri, string $returnTo, bool $justShared): array
{
    $shares = $replyUri === '' ? count(bms_share_target_waiting($kept)) : 0;
    $words = bms_composer_has_words($recovery);
    if (!$words && !bms_composer_filled_in($recovery)) {
        return [];
    }
    if ($justShared) {
        return ['type' => 'success', 'message' => 'Shared content is ready. Edit it, then hit Post.'
            . ($shares > 0 ? ' ' . ($shares === 1 ? 'Another share is' : $shares . ' more shares are') . ' waiting, and ' . ($shares === 1 ? 'comes' : 'come') . ' next.' : '')];
    }
    // Other texts that weren't posted come before what was shared, but for those of another address.
    $others = array_filter(bms_composer_recoveries_here($kept, $replyUri, $returnTo), static fn(array $text): bool => bms_composer_has_words($text)
        && ($text['composer_request_key'] ?? '') !== ($recovery['composer_request_key'] ?? '') && ($shares === 0 || bms_composer_is_of_address($text, $returnTo)));
    if (bms_composer_unconfirmed($recovery)) {
        // It can't be sent again from here: it may be posted.
        return ['type' => 'warning', 'message' => 'This text may not have been posted. Check your Stream and Drafts first. If it isn\'t there, copy it before you discard it.'
            . ($shares > 0 ? ($others === [] ? ' What you just shared comes next.' : ' What you just shared is still waiting.') : ($others !== [] ? ' Another text comes next.' : ''))];
    }
    $what = match (true) {
        !$words => 'What you filled in',
        $replyUri !== '' => 'This reply',
        isset($recovery['share']) => 'What you shared earlier',
        default => 'This text',
    };
    $next = match (true) {
        $shares > 0 && array_filter($others, 'bms_composer_unconfirmed') !== [] => '. What you just shared is still waiting.',
        $shares > 0 && $others !== [] => ', and the next one comes up. What you just shared comes after them.',
        $shares > 0 => ', and what you just shared comes next.',
        $others !== [] => ', and the next one comes up.',
        default => '.',
    };
    // It is in the form, some of it out of sight, and the next words are posted with it.
    $names = $words ? [] : bms_composer_filled_in_names($recovery);
    $last = array_pop($names);
    $names = $last === null ? '' : ': ' . implode(', ', $names) . (count($names) > 1 ? ',' : '') . ($names !== [] ? ' and ' : '') . $last . '. It goes out with what you post here next';
    return ['type' => 'warning', 'message' => $what . ' was not posted yet' . $names . '. Post it or discard it' . $next];
}

/**
 * Answer the composer: with JSON for its script, and otherwise with the page at
 * $returnTo, under $message. For a text that was not saved, $key is the one it
 * goes by from here on, and $kept says whether the composer keeps it: where it
 * doesn't, no page brings it back, so the answer has it to copy.
 */
function bms_composer_response(bool $ok, string $returnTo, string $message = '', int $status = 422, string $key = '', bool $kept = true): never
{
    if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        http_response_code($ok ? 200 : $status);
        bms_json_headers('no-store', false, 'UTF-8');
        echo json_encode(['ok' => $ok, 'redirect' => $ok ? $returnTo : null, 'message' => $message] + ($key !== '' ? ['request_key' => $key, 'kept' => $kept, 'from' => bms_composer_words($_POST)] : []), JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if (!$ok && (!$kept || session_status() !== PHP_SESSION_ACTIVE)) {
        bms_abort_request(trim($message . "\n\nYour text, to copy:\n\n" . bms_request_text($_POST, 'stream_body')), session_status() === PHP_SESSION_ACTIVE ? 409 : 503);
    }
    if ($message !== '') {
        bms_flash($message, $ok ? 'success' : 'error');
    }
    bms_redirect($returnTo);
}
