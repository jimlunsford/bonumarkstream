<?php

/**
 * Edit Profile: what its form sends, saving it, and the form as the page
 * shows it, with the stored Profile or, when a save was refused, with what
 * was typed. profiles.php loads this file.
 */

require_once __DIR__ . '/profiles.php';
require_once __DIR__ . '/throttle.php';

/** The interests a Profile has at most. */
const BMS_PROFILE_INTEREST_LIMIT = 12;

/** What a refused save says when a picture came with it: no page can put a chosen file back. */
const BMS_PROFILE_CHOOSE_AGAIN = ' Nothing was saved, and a picture has to be chosen again.';

/** The photos a Profile has at most. */
const BMS_PROFILE_PHOTO_LIMIT = 4;

/** How many pictures an account other than the owner's can store on its Profile in an hour. */
const BMS_PROFILE_PICTURES_AN_HOUR = 20;

/**
 * A save that stored the Profile but not its photos: with one added in
 * another browser meanwhile, they are more than a Profile has.
 */
final class BmsProfilePhotosFull extends RuntimeException
{
}

/**
 * A save that wrote nothing, since the Profile changed after its form was
 * opened. form() is the form to show: what was sent, with the marks of the
 * Profile as it is now, so that the next save is stored.
 */
final class BmsProfileChangedElsewhere extends RuntimeException
{
    public function __construct(string $message, private array $form)
    {
        parent::__construct($message);
    }

    public function form(): array
    {
        return $this->form;
    }
}

/**
 * What Edit Profile writes of a Profile, by the names its page has for it,
 * from the columns of the account's own row in $account and from $identity
 * (bms_profile_identity_for_user()). The pictures are left out: the form
 * changes only those it names.
 */
function bms_profile_form_state(array $account, array $identity): array
{
    $text = static fn(mixed $value): string => str_replace(["\r\n", "\r"], "\n", trim((string)$value));
    $rows = static fn(mixed $list, array $columns): string => (string)json_encode(array_map(
        static fn(mixed $row): array => array_map(static fn(string $column): string => is_array($row) ? $text($row[$column] ?? '') : '', $columns),
        is_array($list) ? array_values($list) : []
    ), JSON_INVALID_UTF8_SUBSTITUTE);
    return [
        'Display name' => $text($account['display_name'] ?? ''),
        'Headline' => $text($identity['headline'] ?? ''),
        'Location' => $text($identity['location'] ?? ''),
        'Short bio' => $text($account['bio'] ?? ''),
        'Website' => $text($account['website'] ?? ''),
        'About' => $text($identity['about_markdown'] ?? ''),
        'Featured work' => $rows($identity['featured_items'] ?? [], ['type', 'target', 'title', 'description']),
        'Now' => $text($identity['now_text'] ?? ''),
        'Interests' => implode("\n", array_map($text, is_array($identity['interests'] ?? null) ? array_values($identity['interests']) : [])),
        'Links' => $rows($identity['links'] ?? [], ['label', 'url']),
        'Profile visibility' => (string)($account['profile_visibility'] ?? 'public') === 'private' ? 'private' : 'public',
        'Optional details' => implode(' ', array_map(static fn(string $name): string => empty($identity[$name]) ? '0' : '1', ['show_post_count', 'show_comment_count', 'show_member_since'])),
    ];
}

/** The mark of the Profile $state is of (bms_profile_form_state()), which a form carries from when it is opened. */
function bms_profile_form_mark(array $state): string
{
    return hash('sha256', (string)json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE));
}

/** The mark of a stored photo's text, which its row in the form carries. */
function bms_profile_photo_mark(array $photo): string
{
    return substr(hash('sha256', (string)($photo['alt'] ?? '') . "\0" . (string)($photo['caption'] ?? '')), 0, 16);
}

/**
 * Throw BmsProfileChangedElsewhere when saving $values, from $form, would
 * put something back that changed since the form was opened: the Profile,
 * now $account and $identity, isn't the one the form's mark is of, and
 * differs from what the form would write, or a photo's text does. A photo
 * added or removed meanwhile is no such change: both stay
 * (bms_profile_photos_with_rows()). A form without marks, from a page of an
 * earlier version, is saved as it is.
 */
function bms_profile_form_check_marks(array $form, array $values, array $account, array $identity): void
{
    $state = bms_profile_form_state($account, $identity);
    $mark = bms_profile_form_mark($state);
    $differs = $form['mark'] !== '' && $form['mark'] !== $mark
        ? array_keys(array_diff_assoc($state, bms_profile_form_state($values['account'], $values['identity'])))
        : [];
    $photos = array_column(bms_profile_safe_photos($identity['profile_photos'], (int)($account['id'] ?? 0)), null, 'path');
    foreach ($values['photos'] as $row) {
        $photo = $photos[$row['path']] ?? null;
        if ($photo !== null && !$row['remove'] && $row['mark'] !== '' && $row['mark'] !== bms_profile_photo_mark($photo) && [$row['alt'], $row['caption']] !== [$photo['alt'], $photo['caption']]) {
            $differs[] = 'the text of a photo';
        }
    }
    if ($differs !== []) {
        throw new BmsProfileChangedElsewhere('Your Profile was changed after this page was opened, so nothing was saved. What you typed is still here. Press Save Profile again to put it over the newer Profile, which differs in: ' . implode(', ', array_unique($differs)) . '.', bms_profile_form_marked_now($form, $account, $identity));
    }
}

/** $form with the marks of the Profile as it is now, $account and $identity. */
function bms_profile_form_marked_now(array $form, array $account, array $identity): array
{
    $form['mark'] = bms_profile_form_mark(bms_profile_form_state($account, $identity));
    $photos = array_column(bms_profile_safe_photos($identity['profile_photos'], (int)($account['id'] ?? 0)), null, 'path');
    foreach ($form['photos'] as $slot => $photo) {
        $form['photos'][$slot]['mark'] = isset($photos[$photo['path']]) ? bms_profile_photo_mark($photos[$photo['path']]) : '';
    }
    return $form;
}

/**
 * What the Edit Profile form sent, as typed: each field and each item of
 * its lists is text, blank when it came in another shape. At most eight
 * links, four rows of Featured work and four photos are read, as many as the
 * form has. 'file' says that a picture came with the form, which a page
 * can't show again, 'mark' which Profile the form was opened with, and
 * 'account' whose it is.
 */
function bms_profile_form_from_request(array $post, array $files): array
{
    $form = ['mark' => bms_request_text($post, 'profile_mark'), 'account' => bms_request_text($post, 'profile_account')];
    foreach (['display_name', 'bio', 'website', 'headline', 'location', 'about_markdown', 'now_text', 'interests'] as $name) {
        $form[$name] = bms_request_text($post, $name);
    }
    $form['profile_visibility'] = bms_request_text($post, 'profile_visibility', 'public') === 'private' ? 'private' : 'public';
    foreach (['show_post_count', 'show_comment_count', 'show_member_since', 'remove_avatar', 'remove_cover_image'] as $name) {
        $form[$name] = !empty($post[$name]);
    }
    $form['links'] = bms_profile_form_list($post['profile_links'] ?? null, ['label', 'url'], 8);
    $form['featured_items'] = bms_profile_form_list($post['featured_items'] ?? null, ['type', 'target', 'title', 'description'], 4);

    $sent = is_array($post['profile_photos'] ?? null) ? $post['profile_photos'] : [];
    $order = is_array($post['profile_photo_order'] ?? null) ? $post['profile_photo_order'] : array_map('strval', array_keys($sent));
    $form['photos'] = [];
    foreach (array_keys($order) as $index) {
        $slot = bms_request_text($order, (string)$index);
        if (preg_match('/^[0-3]$/D', $slot) !== 1 || isset($form['photos'][$slot]) || !is_array($sent[$slot] ?? null)) {
            continue;
        }
        $row = $sent[$slot];
        $form['photos'][$slot] = [
            'path' => bms_request_text($row, 'existing_path'),
            'alt' => bms_request_text($row, 'alt'),
            'caption' => bms_request_text($row, 'caption'),
            'mark' => bms_request_text($row, 'mark'),
            'remove' => !empty($row['remove']),
            'file' => bms_profile_file_was_sent(bms_profile_photo_file_for_slot($files, (int)$slot)),
        ];
    }
    $removed = is_array($post['profile_photo_remove_paths'] ?? null) ? $post['profile_photo_remove_paths'] : [];
    $form['photo_removals'] = array_values(array_filter(array_map(static fn(int|string $index): string => bms_request_text($removed, (string)$index), array_keys($removed)), static fn(string $path): bool => $path !== ''));
    foreach (['avatar', 'cover_image'] as $name) {
        $form[$name . '_file'] = bms_profile_file_was_sent($files[$name] ?? null);
    }
    return $form;
}

/** The first $limit rows of a list the form sends as one list for each of $columns, each item as text. */
function bms_profile_form_list(mixed $sent, array $columns, int $limit): array
{
    $lists = [];
    foreach ($columns as $column) {
        $lists[$column] = is_array($sent) && is_array($sent[$column] ?? null) ? array_values($sent[$column]) : [];
    }
    $rows = [];
    for ($index = 0; $index < min($limit, max(array_map('count', $lists))); $index++) {
        foreach ($columns as $column) {
            $rows[$index][$column] = bms_request_text($lists[$column], (string)$index);
        }
    }
    return $rows;
}

/** Whether $file, an entry of $_FILES, says that the browser sent a file, also one that didn't arrive whole. */
function bms_profile_file_was_sent(mixed $file): bool
{
    return is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
}

/** Whether a picture came with $form (bms_profile_form_from_request()). */
function bms_profile_form_sent_files(array $form): bool
{
    return $form['avatar_file'] || $form['cover_image_file'] || in_array(true, array_column($form['photos'], 'file'), true);
}

/**
 * What a save of $form writes: 'account', the columns of the account's own
 * row; 'identity', as bms_profile_identity_for_user() returns it, without
 * the pictures; and 'photos', its rows of photos. 'left_out' says what it
 * doesn't write of what was typed. $stored is the Profile as it is stored.
 * Throws, with the reason to show, when a field isn't as it must be.
 */
function bms_profile_values_from_form(array $form, array $files, int $userId, array $stored): array
{
    $interests = [];
    $account = [
        'display_name' => bms_display_name_from_input($form['display_name']),
        'bio' => bms_profile_text_with_limit($form['bio'], 1000, 'Profile bio'),
        // As long as its column takes.
        'website' => bms_profile_normalize_public_url($form['website'], 'website URL', 255),
        'profile_visibility' => $form['profile_visibility'],
    ];
    $identity = [
        'headline' => bms_profile_text_with_limit($form['headline'], 180, 'Headline'),
        'location' => bms_profile_text_with_limit($form['location'], 190, 'Location'),
        'about_markdown' => bms_profile_text_with_limit($form['about_markdown'], 12000, 'About section'),
        'now_text' => bms_profile_text_with_limit($form['now_text'], 800, 'Now section'),
        'links' => bms_profile_normalize_links_input($form['links']),
        'interests' => bms_profile_normalize_interests($form['interests'], $interests),
        'featured_items' => bms_profile_normalize_featured_input($form['featured_items'], is_array($stored['featured_items'] ?? null) ? $stored['featured_items'] : []),
        'show_post_count' => $form['show_post_count'],
        'show_comment_count' => $form['show_comment_count'],
        'show_member_since' => $form['show_member_since'],
    ];
    $photos = bms_profile_photo_rows_from_form($form, $files, $userId);

    $leftOut = [];
    if ($interests !== []) {
        $named = array_map(static fn(string $interest): string => bms_stream_limit_text($interest, 60, '…'), array_slice($interests, 0, 20));
        $more = count($interests) - count($named);
        $leftOut[] = 'A Profile has up to ' . BMS_PROFILE_INTEREST_LIMIT . ' interests, so these were left out: ' . implode(', ', $named) . ($more > 0 ? ' and ' . $more . ' more' : '') . '.';
    }
    foreach ($photos as $photo) {
        $text = array_filter([$photo['alt'], $photo['caption']], static fn(string $text): bool => $text !== '');
        if ($photo['path'] === '' && $photo['file'] === [] && $text !== []) {
            $leftOut[] = 'No photo was chosen for this text, so it was left out: “' . implode('”, “', $text) . '”.';
        }
    }
    return ['account' => $account, 'identity' => $identity, 'photos' => $photos, 'left_out' => $leftOut];
}

/**
 * Save the Edit Profile form $form, with the pictures $files came with, for
 * the signed-in account.
 *
 * Everything is checked first, and the pictures are processed and stored,
 * before anything is written. Then the account's row is held, as a Profile
 * can have none of its own yet, the stored Profile is read again, and all of
 * it is written in one transaction: a save that is refused changes nothing,
 * as one from a page opened before a newer save is, the first time
 * (BmsProfileChangedElsewhere).
 * The exception is a photo another browser added since the form was opened:
 * it stays, and when the two together are more than four, the rest is saved
 * and no photo changes (BmsProfilePhotosFull). A picture, cover or photo the
 * save replaces is the one stored once the row is held, and goes when the
 * save is stored. A new file goes when it isn't.
 *
 * @return list<string> What was typed and not saved, each said in a sentence.
 */
function bms_save_current_user_profile(array $form, array $files): array
{
    $current = bms_current_user();
    $userId = (int)($current['id'] ?? 0);
    if ($userId < 1) {
        throw new RuntimeException('You must be signed in to edit a profile.');
    }

    $stored = bms_profile_identity_to_use($current, 'nothing was changed');
    $values = bms_profile_values_from_form($form, $files, $userId, $stored);
    bms_profile_form_check_marks($form, $values, $current, $stored);
    $uploads = [];
    foreach (['avatar' => 'remove_avatar', 'cover' => 'remove_cover_image'] as $kind => $remove) {
        $file = $files[bms_profile_image_kind($kind)['field']] ?? null;
        if (!$form[$remove] && bms_profile_file_was_sent($file)) {
            $uploads[$kind] = bms_profile_image_validate_upload($file, $kind);
        }
    }
    foreach ($values['photos'] as $index => $row) {
        if ($row['file'] !== []) {
            $uploads['photo ' . $index] = bms_profile_photo_validate_upload($row['file']);
        }
    }

    bms_profile_take_picture_places($current, count($uploads));

    $new = [];
    $written = false;
    try {
        foreach ($uploads as $name => $valid) {
            $kind = explode(' ', $name)[0];
            $new[$name] = $kind === 'photo' ? bms_profile_photo_store_upload($valid, $userId) : bms_profile_image_store_upload($valid, $kind, $userId);
        }
        foreach (array_keys($values['photos']) as $index) {
            $values['photos'][$index]['upload'] = $new['photo ' . $index] ?? '';
        }
        $before = bms_content_transaction(static function () use ($form, $values, $userId, $new, &$written): array {
            return bms_write_held_profile($form, $values, $userId, $new, $written);
        }, 'Check your Profile before you try again.');
    } catch (Throwable $e) {
        // Where the database didn't confirm what was written, a new file the
        // stored Profile names, or may name, stays.
        $named = [];
        if ($written) {
            try {
                $named = bms_profile_stored_pictures(bms_find_user_by_id($userId) ?? $current, bms_stored_profile_identity($userId));
            } catch (Throwable $unread) {
                $named = $new;
            }
        }
        bms_profile_delete_pictures(array_diff($new, $named), $userId);
        throw $e;
    }

    // What the Profile named before and doesn't now, and an added photo it has no room for.
    bms_profile_delete_pictures(array_diff(array_merge($before['pictures'], array_values($new)), $before['now']), $userId);
    if (!$before['photos_saved']) {
        throw new BmsProfilePhotosFull('Your Profile was saved, but not its photos. A photo was added in another browser meanwhile, and a Profile has up to four. Check the photos here, then make your change again.');
    }
    return $values['left_out'];
}

/**
 * Take a place for each of $count pictures $user is about to store, of the
 * BMS_PROFILE_PICTURES_AN_HOUR an account other than the owner's has, or
 * refuse them all. They are taken before a picture is processed, which is
 * what the limit is for, and stay taken when the save is refused after it.
 */
function bms_profile_take_picture_places(array $user, int $count): void
{
    if ($count < 1 || bms_normalize_role((string)($user['role'] ?? 'commenter')) === 'admin') {
        return;
    }
    $taken = [];
    try {
        for ($picture = 0; $picture < $count; $picture++) {
            $take = bms_throttle_take('profile_picture', [(string)(int)$user['id']], BMS_PROFILE_PICTURES_AN_HOUR, 3600);
            if (!$take['allowed']) {
                array_map('bms_throttle_release_quietly', $taken);
                throw new RuntimeException('A Profile takes up to ' . BMS_PROFILE_PICTURES_AN_HOUR . ' pictures in an hour. Try again in about ' . bms_profile_wait_label($take['retry_after']) . ', or save the rest without a picture now.');
            }
            $taken[] = $take['id'];
        }
    } catch (BmsThrottleUnavailableException $e) {
        array_map('bms_throttle_release_quietly', $taken);
        bms_log_sanitized_exception('profile-pictures', $e);
        throw new RuntimeException('Pictures can\'t be saved right now. Try again in a few minutes, or save the rest without a picture now.');
    }
}

/**
 * The write of bms_save_current_user_profile(), inside its transaction: hold
 * the account's row, read the stored Profile, and store $values and the new
 * pictures $new ('avatar', 'cover', and the photos' in $values). Returns the
 * pictures the Profile named before ('pictures') and names now ('now'), and
 * whether its photos were saved ('photos_saved').
 */
function bms_write_held_profile(array $form, array $values, int $userId, array $new, bool &$written): array
{
    $held = bms_db()->prepare('SELECT id, username, display_name, role, status, bio, website, social_links, profile_visibility, avatar_path FROM ' . bms_table('users') . ' WHERE id = ? FOR UPDATE');
    $held->execute([$userId]);
    $user = $held->fetch();
    if (!is_array($user)) {
        throw new RuntimeException('You must be signed in to edit a profile.');
    }
    $identity = bms_profile_identity_to_use($user, 'nothing was changed');
    bms_profile_form_check_marks($form, $values, $user, $identity);
    $pictures = bms_profile_stored_pictures($user, $identity);

    $account = $values['account'];
    if (isset($new['avatar']) || $form['remove_avatar']) {
        $account['avatar_path'] = $new['avatar'] ?? '';
    }
    $written = true;
    $listed = bms_sitemap_listed_profile($userId);
    bms_db()->prepare('UPDATE ' . bms_table('users') . ' SET ' . implode(' = ?, ', array_keys($account)) . ' = ?, updated_at = NOW() WHERE id = ?')->execute([...array_values($account), $userId]);
    bms_sitemap_profile_changed($userId, $listed);

    $saved = array_replace($identity, $values['identity']);
    $columns = ['headline', 'about_markdown', 'location', 'now_text', 'links_json', 'interests_json', 'featured_items_json', 'show_post_count', 'show_comment_count', 'show_member_since'];
    if (isset($new['cover']) || $form['remove_cover_image']) {
        $saved['cover_image_path'] = $new['cover'] ?? '';
        $columns[] = 'cover_image_path';
    }
    $photos = bms_profile_photos_with_rows(bms_profile_safe_photos($identity['profile_photos'], $userId), $values['photos']);
    $fit = count($photos) <= BMS_PROFILE_PHOTO_LIMIT;
    if ($fit) {
        $saved['profile_photos'] = $photos;
        $columns[] = 'profile_photos_json';
    }
    bms_profile_identity_save($userId, $saved, $columns);
    if (bms_normalize_role((string)($user['role'] ?? 'commenter')) === 'admin') {
        bms_set_setting('author_name', $account['display_name']);
    }
    return ['pictures' => $pictures, 'now' => bms_profile_stored_pictures(array_replace($user, $account), $saved), 'photos_saved' => $fit];
}

/** The stored paths of the picture, the cover and the photos that $user and $identity name. */
function bms_profile_stored_pictures(array $user, array $identity): array
{
    $paths = [(string)($user['avatar_path'] ?? ''), (string)($identity['cover_image_path'] ?? '')];
    foreach (is_array($identity['profile_photos'] ?? null) ? $identity['profile_photos'] : [] as $photo) {
        $paths[] = is_array($photo) ? (string)($photo['path'] ?? '') : '';
    }
    return array_values(array_filter($paths, static fn(string $path): bool => $path !== ''));
}

/** Delete the stored files at $paths, each a picture, cover or photo of the account $userId, with their sizes. */
function bms_profile_delete_pictures(array $paths, int $userId): void
{
    foreach ($paths as $path) {
        foreach (['avatar', 'cover', 'photo'] as $kind) {
            if (bms_profile_image_stored_path($path, $kind) !== '') {
                bms_profile_image_delete_file($path, $kind, $kind === 'photo' ? $userId : 0);
            }
        }
    }
}

/**
 * The Edit Profile form as the page shows it: the fields and rows of $form,
 * what a refused save sent, or, without it, of the stored Profile.
 */
function bms_profile_form_to_show(array $user, array $identity, ?array $form = null): array
{
    $userId = (int)($user['id'] ?? 0);
    if ($form === null) {
        $form = bms_profile_form_marked_now(array_replace($identity, [
            'display_name' => (string)($user['display_name'] ?? ''),
            'bio' => (string)($user['bio'] ?? ''),
            'website' => (string)($user['website'] ?? ''),
            'profile_visibility' => (string)($user['profile_visibility'] ?? 'public') === 'private' ? 'private' : 'public',
            'interests' => bms_profile_interests_form_value($identity),
            'photos' => bms_profile_safe_photos($identity['profile_photos'], $userId),
            'photo_removals' => [],
        ]), $user, $identity);
        $form['account'] = bms_profile_form_account_token($userId);
    } else {
        // A photo marked for removal is no row any more: the form names it
        // again beside the rows.
        $rows = [];
        foreach ($form['photos'] as $photo) {
            if ($photo['remove'] && $photo['path'] !== '') {
                $form['photo_removals'][] = $photo['path'];
                continue;
            }
            // One removed in another browser meanwhile leaves its text.
            $photo['path'] = bms_profile_image_stored($photo['path'], 'photo', $userId) ? $photo['path'] : '';
            if (trim($photo['path'] . $photo['alt'] . $photo['caption']) !== '' || $photo['file']) {
                $rows[] = $photo;
            }
        }
        $form['photos'] = $rows;
    }
    $form['max_bytes'] = ['avatar' => bms_profile_image_max_bytes('avatar'), 'cover' => bms_profile_image_max_bytes('cover'), 'photo' => bms_profile_image_max_bytes('photo'), 'form' => max(0, (int)bms_php_ini_bytes((string)ini_get('post_max_size')))];
    $form['link_rows'] = bms_profile_link_form_rows($form['links']);
    $form['featured_rows'] = bms_profile_featured_form_rows($form['featured_items']);
    $form['photo_rows'] = bms_profile_photo_form_rows($form['photos'], $userId);
    $form['photo_removals'] = array_values(array_unique(array_filter(array_map(static fn(string $path): string => bms_profile_image_stored_path($path, 'photo', $userId), $form['photo_removals']), static fn(string $path): bool => $path !== '')));
    return $form;
}

/**
 * $form with the photos to check after BmsProfilePhotosFull: the stored ones
 * its rows name, with the text typed for them, then those added meanwhile,
 * then its new rows while there is room. The text of a row there is no room
 * for comes second, in quotation marks.
 *
 * @return array{0:array,1:string}
 */
function bms_profile_form_with_stored_photos(array $form): array
{
    $user = bms_current_user();
    $userId = (int)($user['id'] ?? 0);
    $identity = bms_profile_identity_for_user($userId, $user);
    $stored = array_column(bms_profile_safe_photos($identity['profile_photos'], $userId), null, 'path');
    $rows = [];
    $new = [];
    foreach ($form['photos'] as $photo) {
        if (isset($stored[$photo['path']])) {
            $rows[] = $photo;
            unset($stored[$photo['path']]);
        } else {
            $new[] = ['path' => ''] + $photo;
        }
    }
    foreach ($stored as $path => $photo) {
        if (!in_array($path, $form['photo_removals'], true)) {
            $rows[] = $photo + ['remove' => false, 'file' => false];
        }
    }
    $kept = count(array_filter($rows, static fn(array $photo): bool => !$photo['remove']));
    $left = [];
    foreach ($new as $photo) {
        if ($kept < BMS_PROFILE_PHOTO_LIMIT) {
            $rows[] = $photo;
            $kept++;
            continue;
        }
        foreach ([$photo['alt'], $photo['caption']] as $text) {
            if (trim($text) !== '') {
                $left[] = '“' . trim($text) . '”';
            }
        }
    }
    return [bms_profile_form_marked_now(array_replace($form, ['photos' => $rows]), $user, $identity), implode(', ', $left)];
}

/**
 * Answer the Edit Profile form when this request sent it, or null when it
 * sent another. A save that went through goes on to the page as it is now;
 * otherwise what is returned is the notice to show, its type, and the form
 * to show it with. One that says it comes from another site is refused, as
 * every form is.
 *
 * @return array{notice:string,type:string,form:?array}|null
 */
function bms_answer_profile_form(): ?array
{
    if (bms_request_text($_GET, 'section') === 'profile' && bms_profile_form_was_too_large()) {
        http_response_code(413);
        return ['notice' => 'This form was too large for this server, so nothing was saved: it was ' . bms_format_bytes((int)$_SERVER['CONTENT_LENGTH'], 'tenths') . ' with its pictures, and the server takes ' . bms_format_bytes((int)bms_php_ini_bytes((string)ini_get('post_max_size')), 'tenths') . ' at once. Choose smaller pictures, or save them one at a time. Your browser\'s Back button may still have what you typed.', 'type' => 'error', 'form' => null];
    }
    if (bms_request_text($_POST, 'action') !== 'profile') {
        return null;
    }
    $form = bms_profile_form_from_request($_POST, $_FILES);
    if (!bms_csrf_token_is_valid() || !bms_is_logged_in()) {
        if (bms_request_is_cross_site()) {
            bms_abort_request('Invalid request token.', 403);
        }
        return bms_profile_form_after_sign_in_ended($form);
    }
    try {
        $leftOut = bms_save_current_user_profile($form, $_FILES);
    } catch (Throwable $e) {
        $notice = bms_public_safe_exception_notice($e);
        if ($e instanceof BmsProfilePhotosFull) {
            [$form, $left] = bms_profile_form_with_stored_photos($form);
            $notice .= $left !== '' ? ' The text of the photo it has no room for: ' . $left . '.' : '';
        } elseif ($e instanceof BmsProfileChangedElsewhere) {
            $notice .= bms_profile_form_sent_files($form) ? ' A picture has to be chosen again.' : '';
            $form = $e->form();
        } elseif (bms_profile_form_sent_files($form)) {
            $notice .= BMS_PROFILE_CHOOSE_AGAIN;
        }
        return ['notice' => $notice, 'type' => 'error', 'form' => $form];
    }
    unset($_SESSION['bms_profile_kept']);
    $_SESSION['bms_account_notice'] = ['message' => implode(' ', ['Profile saved.', ...$leftOut]), 'type' => $leftOut === [] ? 'success' : 'warning'];
    bms_redirect(bms_url_path('account.php?section=profile'));
}

/** $seconds as a wait to name in a notice: "5 minutes". */
function bms_profile_wait_label(int $seconds): string
{
    $minutes = max(1, (int)ceil($seconds / 60));
    return $minutes . ($minutes === 1 ? ' minute' : ' minutes');
}

/** Whether this request's form was larger than PHP's post_max_size, so that PHP dropped it whole. */
function bms_profile_form_was_too_large(): bool
{
    $limit = bms_php_ini_bytes((string)ini_get('post_max_size'));
    return $_POST === [] && $_FILES === [] && $limit !== null && $limit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit;
}

/**
 * What an Edit Profile page says of the account it is for: its id, and a
 * signature no one else can make (bms_form_token_key()), or '' without a
 * usable security_salt.
 */
function bms_profile_form_account_token(int $userId): string
{
    $key = bms_form_token_key();
    return $key !== '' && $userId > 0 ? $userId . '.' . bms_form_token_signature('edit-profile', $userId, $key) : '';
}

/** The account whose Edit Profile page $form came from, or 0 when the form doesn't say, as one from an earlier version. */
function bms_profile_form_account(array $form): int
{
    // Only the digits before the dot: "3.8e2…" read as a number is 380.
    $userId = (int)explode('.', $form['account'])[0];
    $token = bms_profile_form_account_token($userId);
    return $token !== '' && hash_equals($token, $form['account']) ? $userId : 0;
}

/**
 * The answer to an Edit Profile form whose sign-in had ended. Nothing is
 * saved, and what was typed goes only to the account that wrote it. Signed
 * in as that account again, as by a remembered device, the page shows it,
 * to be sent again. Signed out, the session keeps it, and Edit Profile shows
 * it once that account has signed in (bms_profile_kept_form()).
 */
function bms_profile_form_after_sign_in_ended(array $form): array
{
    http_response_code(403);
    $account = bms_profile_form_account($form);
    $choose = bms_profile_form_sent_files($form) ? ' A picture has to be chosen again.' : '';
    if (bms_is_logged_in()) {
        if ($account === (int)(bms_current_user()['id'] ?? 0)) {
            return ['notice' => 'Your sign-in had ended, so nothing was saved. You are signed in again, and what you typed is still here: press Save Profile again.' . $choose, 'type' => 'warning', 'form' => $form];
        }
        return ['notice' => 'Nothing was saved: this browser has been signed in again since that page was opened, or is signed in to another account. Your browser\'s Back button may still have what was typed.', 'type' => 'error', 'form' => null];
    }
    // As much as a Profile holds, and some more: a session is no place for a larger one.
    if ($account > 0 && strlen(serialize($form)) <= 262144) {
        bms_start_secure_session();
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['bms_profile_kept'] = ['account' => $account, 'form' => $form];
            return ['notice' => 'You are signed out, so your Profile was not saved. What you typed is kept: sign in again here, and Edit Profile shows it.' . $choose, 'type' => 'warning', 'form' => null];
        }
    }
    return ['notice' => 'You are signed out, so your Profile was not saved. Your browser\'s Back button may still have what you typed. Sign in again before you save it.', 'type' => 'error', 'form' => null];
}

/** What the account $userId typed in Edit Profile before its sign-in ended, which this session keeps until it is saved, or null. */
function bms_profile_kept_form(int $userId): ?array
{
    $kept = $_SESSION['bms_profile_kept'] ?? null;
    return is_array($kept) && $userId > 0 && ($kept['account'] ?? null) === $userId && is_array($kept['form'] ?? null) ? $kept['form'] : null;
}
