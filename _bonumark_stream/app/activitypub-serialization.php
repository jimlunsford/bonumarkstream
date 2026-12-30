<?php

/**
 * ActivityStreams 2.0 serialization for Bonumark's read-only federation view.
 *
 * These functions transform existing Bonumark database records into protocol
 * documents. They do not write state, contact remote servers, or render themes.
 */

require_once __DIR__ . '/database.php';

function bms_activitypub_context(bool $includeSecurity = false): array|string
{
    if (!$includeSecurity) {
        return 'https://www.w3.org/ns/activitystreams';
    }
    return [
        'https://www.w3.org/ns/activitystreams',
        'https://w3id.org/security/v1',
        ['manuallyApprovesFollowers' => 'as:manuallyApprovesFollowers'],
    ];
}

/** The context of $object, or of an activity that carries it: a hashtag's type is no word of the plain one. */
function bms_activitypub_object_context(array $object): array|string
{
    return in_array('Hashtag', array_column((array)($object['tag'] ?? []), 'type'), true)
        ? [bms_activitypub_context(), ['Hashtag' => 'as:Hashtag']]
        : bms_activitypub_context();
}

function bms_activitypub_absolute_url(string $path = '', ?string $baseUrl = null): string
{
    $path = trim($path);
    if (preg_match('#^https?://#i', $path) === 1) {
        return $path;
    }

    $baseUrl = rtrim(trim($baseUrl ?? (string)bms_setting_or_config('base_url')), '/');
    if ($path === '' || $path === '/') {
        return $baseUrl !== '' ? $baseUrl . '/' : '/';
    }

    $path = '/' . ltrim($path, '/');
    return $baseUrl !== '' ? $baseUrl . $path : $path;
}

function bms_activitypub_actor_url(?string $baseUrl = null): string
{
    return bms_activitypub_absolute_url('/activitypub/actor', $baseUrl);
}

function bms_activitypub_outbox_url(?string $baseUrl = null): string
{
    return bms_activitypub_absolute_url('/activitypub/outbox', $baseUrl);
}

function bms_activitypub_inbox_url(?string $baseUrl = null): string
{
    return bms_activitypub_absolute_url('/activitypub/inbox', $baseUrl);
}

function bms_activitypub_followers_url(?string $baseUrl = null): string
{
    return bms_activitypub_absolute_url('/activitypub/followers', $baseUrl);
}

function bms_activitypub_following_url(?string $baseUrl = null): string
{
    return bms_activitypub_absolute_url('/activitypub/following', $baseUrl);
}

function bms_activitypub_object_url(int $postId, ?string $baseUrl = null): string
{
    return bms_activitypub_absolute_url('/activitypub/objects/' . max(0, $postId), $baseUrl);
}

function bms_activitypub_generation_object_url(int $postId, int $generation, ?string $baseUrl = null): string
{
    $postId = max(0, $postId);
    $generation = max(1, $generation);
    if ($generation === 1) {
        return bms_activitypub_object_url($postId, $baseUrl);
    }
    return bms_activitypub_absolute_url('/activitypub/objects/' . $postId . '/generations/' . $generation, $baseUrl);
}

function bms_activitypub_create_activity_url(int $postId, ?string $baseUrl = null): string
{
    return bms_activitypub_absolute_url('/activitypub/activities/create/' . max(0, $postId), $baseUrl);
}

function bms_activitypub_event_activity_url(int $eventId, ?string $baseUrl = null): string
{
    return bms_activitypub_absolute_url('/activitypub/activities/events/' . max(0, $eventId), $baseUrl);
}

function bms_activitypub_owner_profile_url(array $owner, ?string $baseUrl = null): string
{
    $username = bms_normalize_username((string)($owner['username'] ?? ''));
    $path = $username !== ''
        ? '/profile/' . rawurlencode($username)
        : '/profile.php?id=' . max(0, (int)($owner['id'] ?? 0));
    return bms_activitypub_absolute_url($path, $baseUrl);
}

function bms_activitypub_post_public_url(array $page, ?string $baseUrl = null): string
{
    $slug = bms_slugify((string)($page['slug'] ?? ''));
    return bms_activitypub_absolute_url('/stream/' . rawurlencode($slug) . '/', $baseUrl);
}

function bms_activitypub_datetime(string $value): string
{
    $value = trim($value);
    if ($value === '' || $value === '0000-00-00 00:00:00') {
        return '';
    }
    try {
        $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    } catch (Throwable $e) {
        return '';
    }
}

function bms_activitypub_account_host(?string $baseUrl = null): string
{
    $baseUrl = trim($baseUrl ?? (string)bms_setting_or_config('base_url'));
    $host = strtolower(rtrim((string)(parse_url($baseUrl, PHP_URL_HOST) ?? ''), '.'));
    $port = (int)(parse_url($baseUrl, PHP_URL_PORT) ?? 0);
    return $port > 0 && $port !== 443 ? $host . ':' . $port : $host;
}

function bms_activitypub_account_subject(array $owner, ?string $baseUrl = null): string
{
    $username = bms_normalize_username((string)($owner['username'] ?? ''));
    return 'acct:' . $username . '@' . bms_activitypub_account_host($baseUrl);
}

function bms_activitypub_profile_media_url(string $value, ?string $baseUrl = null): string
{
    $value = trim(str_replace('\\', '/', $value));
    if ($value === '' || str_contains($value, "\0") || preg_match('/[\r\n]/', $value) === 1) {
        return '';
    }
    if (preg_match('#^https?://#i', $value) === 1) {
        // One of this site stored with http, before its address said https,
        // is given with https.
        return filter_var($value, FILTER_VALIDATE_URL) ? bms_site_address_over_https($value) : '';
    }
    $value = ltrim($value, '/');
    if (!str_starts_with($value, 'media/') || preg_match('#(^|/)\.\.(/|$)#', $value) === 1) {
        return '';
    }
    // An import's media is held until its post is saved, and counts as there.
    $exists = function_exists('bms_media_file_exists')
        ? bms_media_file_exists($value)
        : is_file(bms_public_path($value));
    if (!$exists) {
        return '';
    }
    return bms_activitypub_absolute_url('/' . $value, $baseUrl);
}

/**
 * The address of the owner's profile picture or cover ($kind 'avatar' or
 * 'cover'): a full address as stored, or for a stored path that
 * bms_profile_image_path() finds inside its folder, the copy pages show at
 * its own size (bms_profile_image_full_copy()), never the stored file.
 */
function bms_activitypub_profile_image_url(string $value, string $kind, ?string $baseUrl = null): string
{
    if (preg_match('#^https?://#i', trim($value)) !== 1) {
        // profiles.php, which the actor's route loads, checks the stored path.
        $relative = function_exists('bms_profile_image_path') ? bms_profile_image_path($value, $kind) : '';
        $value = $relative !== '' && function_exists('bms_profile_image_full_copy') ? bms_profile_image_full_copy($relative) : '';
    }
    return bms_activitypub_profile_media_url($value, $baseUrl);
}

function bms_activitypub_media_type(string $url): string
{
    $extension = strtolower(pathinfo((string)(parse_url($url, PHP_URL_PATH) ?? ''), PATHINFO_EXTENSION));
    return match ($extension) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'wav' => 'audio/wav',
        'ogg' => 'audio/ogg',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        default => 'application/octet-stream',
    };
}

/** How the site's own addresses begin, below its folder, in a regular expression. */
const BMS_SITE_PATHS = 'pages|stream|media|profile|search|assets|(?:account|page|profile|search)\\.php|(?:feed|sitemap)\\.xml';

/**
 * The HTML of a post or a Profile's text with each local address made
 * absolute, for remote readers and the feeds: an address within the site is
 * joined to the site URL. The site URL of a site in a folder ends with the
 * folder, such as https://example.com/blog, and the renderer writes a library
 * image's address with the folder, as a link within the site may be written
 * (/blog/pages/about/): such an address has the folder once. A path that names
 * nothing of that site's (BMS_SITE_PATHS), such as /shop/, stays the domain's,
 * as it is on the post's page.
 *
 * With $feed, as the feeds ask for it, the addresses of a picture's smaller
 * sizes are made absolute as well, which remote servers don't read.
 */
function bms_activitypub_absolutize_html(string $html, ?string $baseUrl = null, bool $feed = false): string
{
    // The site's folder, the path of its URL: /blog, or '' at the domain's root.
    $folder = rtrim((string)(parse_url(rtrim(trim($baseUrl ?? (string)bms_setting_or_config('base_url')), '/'), PHP_URL_PATH) ?? ''), '/');
    $full = static function (string $value) use ($baseUrl, $folder): string {
        if ($value === ''
            || str_starts_with($value, '#')
            || preg_match('#^(?:https?|mailto|tel|data):#i', $value) === 1
            || str_starts_with($value, '//')) {
            return $value;
        }
        $path = '/' . ltrim($value, '/');
        if ($folder !== '' && preg_match('#^' . preg_quote($folder, '#') . '(?=[/?\#]|$)#', $path) === 1) {
            $path = substr($path, strlen($folder));
        } elseif ($folder !== '' && $value[0] === '/' && preg_match('~^/(?:' . BMS_SITE_PATHS . ')(?:[/?#]|$)~', $path) !== 1) {
            return preg_replace('#^(https?://[^/]+).*$#is', '$1', trim($baseUrl ?? (string)bms_setting_or_config('base_url'))) . $path;
        }
        return bms_activitypub_absolute_url($path, $baseUrl);
    };
    $attribute = static function (array $match) use ($full, $feed): string {
        // An address attribute, written as before: href, src or poster, or
        // a name that ends in one after a dash or colon, as data-src does,
        // with its value in quotation marks.
        $quoted = (string)($match[4] ?? '');
        $srcset = $feed && strtolower((string)$match[2]) === 'srcset';
        if ((!$srcset && preg_match('/(?:^|\W)(?:href|src|poster)$/i', (string)$match[2]) !== 1) || strlen($quoted) < 2 || !in_array($quoted[0], ['"', "'"], true)) {
            return (string)$match[0];
        }
        $value = html_entity_decode(substr($quoted, 1, -1), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // A srcset is addresses with their widths: "/media/a.jpg 320w, /media/b.jpg 640w".
        $absolute = $srcset ? (string)preg_replace_callback('/(^|,\s+)([^\s,]\S*)/', static fn(array $one): string => $one[1] . $full($one[2]), $value) : $full($value);
        if ($absolute === $value) {
            return (string)$match[0];
        }
        return (string)$match[1] . (string)$match[2] . (string)$match[3] . $quoted[0] . htmlspecialchars($absolute, ENT_QUOTES, 'UTF-8') . $quoted[0];
    };

    // Only the attributes of real start tags are rewritten. Text, code and
    // comments stay as written, even where they read like an attribute, as
    // in "Set src="image.png"": the rendered HTML writes every < of its text
    // as &lt;, so each < that starts a tag here is a tag. A tag's attributes
    // are read one after another, so a value that reads like another
    // attribute is not taken for one.
    return preg_replace_callback(
        '~<!--.*?-->|<[A-Za-z][A-Za-z0-9-]*\K((?:\s+[^\s"\'>/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)(?=\s*/?>)~s',
        static function (array $tag) use ($attribute): string {
            if (str_starts_with((string)$tag[0], '<!--')) {
                return (string)$tag[0];
            }
            return preg_replace_callback(
                '~(\s+)([^\s"\'>/=]+)(?:(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?~',
                static fn(array $match): string => $attribute(array_pad($match, 5, '')),
                (string)$tag[1]
            ) ?? (string)$tag[1];
        },
        $html
    ) ?? $html;
}

function bms_activitypub_actor_document(array $owner, array $identity = [], ?array $signingKey = null, ?string $baseUrl = null): array
{
    $actorUrl = bms_activitypub_actor_url($baseUrl);
    $username = bms_normalize_username((string)($owner['username'] ?? ''));
    $displayName = trim((string)($owner['display_name'] ?? ''));
    $summarySource = trim((string)($identity['about_markdown'] ?? ''));
    if ($summarySource === '') {
        $summarySource = trim((string)($owner['bio'] ?? ''));
    }
    bms_activitypub_load_post_renderers();

    $actor = [
        '@context' => bms_activitypub_context($signingKey !== null),
        'id' => $actorUrl,
        'type' => 'Person',
        'preferredUsername' => $username,
        'name' => $displayName !== '' ? $displayName : $username,
        'summary' => $summarySource !== '' ? bms_activitypub_absolutize_html(bms_markdown_to_html($summarySource, false), $baseUrl) : '',
        'url' => bms_activitypub_owner_profile_url($owner, $baseUrl),
        'inbox' => bms_activitypub_inbox_url($baseUrl),
        'outbox' => bms_activitypub_outbox_url($baseUrl),
        'followers' => bms_activitypub_followers_url($baseUrl),
        'following' => bms_activitypub_following_url($baseUrl),
        // Whether a follow waits for the owner: other servers say so.
        'manuallyApprovesFollowers' => bms_activitypub_follow_policy() === 'manual',
    ];

    $avatar = bms_activitypub_profile_image_url((string)($owner['avatar_path'] ?? ''), 'avatar', $baseUrl);
    if ($avatar !== '') {
        $actor['icon'] = [
            'type' => 'Image',
            'mediaType' => bms_activitypub_media_type($avatar),
            'url' => $avatar,
        ];
    }
    $cover = bms_activitypub_profile_image_url((string)($identity['cover_image_path'] ?? ''), 'cover', $baseUrl);
    if ($cover !== '') {
        $actor['image'] = [
            'type' => 'Image',
            'mediaType' => bms_activitypub_media_type($cover),
            'url' => $cover,
        ];
    }
    if (is_array($signingKey) && trim((string)($signingKey['public_key_pem'] ?? '')) !== '') {
        $actor['publicKey'] = [
            'id' => $actorUrl . '#main-key',
            'owner' => $actorUrl,
            'publicKeyPem' => trim((string)$signingKey['public_key_pem']) . "\n",
        ];
    }

    return $actor;
}

function bms_activitypub_actor_tombstone_document(array $retirement, ?string $baseUrl = null): array
{
    return [
        '@context' => bms_activitypub_context(),
        'id' => bms_activitypub_actor_url($baseUrl),
        'type' => 'Tombstone',
        'formerType' => 'Person',
        'deleted' => bms_activitypub_datetime((string)($retirement['retired_at'] ?? '')),
    ];
}

/**
 * The post's pictures and files as attachments: the gallery's, then the
 * pictures in its text, which $contentHtml, its content as it is sent, has.
 * Servers such as Mastodon show no picture of the text itself. Together they
 * are at most four, as a gallery is. An attachment has a name only when the
 * owner described it: a file's own name says what the owner never published.
 */
function bms_activitypub_post_attachments(array $page, ?string $baseUrl = null, string $contentHtml = ''): array
{
    $featured = (string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? '');
    $gallery = bms_normalize_media_gallery(
        $page['media_gallery'] ?? $page['front_matter']['media_gallery'] ?? [],
        $featured
    );
    $attachments = [];
    $items = array_map(static fn(string $item): array => ['address' => $item, 'alt' => ''], array_map('strval', $gallery));
    foreach (array_merge($items, bms_activitypub_content_images($contentHtml)) as ['address' => $item, 'alt' => $writtenAlt]) {
        $url = bms_activitypub_profile_media_url((string)$item, $baseUrl);
        if ($url === '' && preg_match('#^https?://#i', (string)$item) === 1) {
            $url = filter_var((string)$item, FILTER_VALIDATE_URL) ? (string)$item : '';
        }
        if ($url === '' || isset($attachments[$url]) || count($attachments) >= 4) {
            continue;
        }
        $media = null;
        $relative = trim(str_replace('\\', '/', (string)(parse_url($url, PHP_URL_PATH) ?? '')), '/');
        $basePath = trim((string)(parse_url(trim($baseUrl ?? (string)bms_setting_or_config('base_url')), PHP_URL_PATH) ?? ''), '/');
        if ($basePath !== '' && str_starts_with($relative, $basePath . '/')) {
            $relative = substr($relative, strlen($basePath) + 1);
        }
        if (str_starts_with($relative, 'media/') && bms_is_installed()) {
            try {
                $mediaStmt = bms_db()->prepare('SELECT mime_type, width, height, alt_text FROM ' . bms_table('media') . ' WHERE public_path = :public_path LIMIT 1');
                $mediaStmt->execute(['public_path' => $relative]);
                $mediaRow = $mediaStmt->fetch();
                $media = is_array($mediaRow) ? $mediaRow : null;
            } catch (Throwable $e) {
                bms_log_lookup_failure('bms_activitypub_post_attachments', $e);
                $media = null;
            }
        }
        $mediaType = trim((string)($media['mime_type'] ?? '')) ?: bms_activitypub_media_type($url);
        $attachment = [
            'type' => str_starts_with($mediaType, 'image/') ? 'Image' : 'Document',
            'mediaType' => $mediaType,
            'url' => $url,
        ];
        $name = bms_activitypub_image_description($writtenAlt) ?: bms_activitypub_image_description((string)($media['alt_text'] ?? ''));
        if ($name !== '') {
            $attachment['name'] = $name;
        }
        if ((int)($media['width'] ?? 0) > 0 && (int)($media['height'] ?? 0) > 0) {
            $attachment['width'] = (int)$media['width'];
            $attachment['height'] = (int)$media['height'];
        }
        $attachments[$url] = $attachment;
    }
    return array_values($attachments);
}

/** The description the owner gave a picture, or '' for the words an upload or an import without one gets. */
function bms_activitypub_image_description(string $alt): string
{
    $alt = trim($alt);
    return in_array(strtolower($alt), ['uploaded image', 'uploaded media', 'imported image', 'imported media'], true) ? '' : $alt;
}

/**
 * The pictures in a post's HTML, in order: each address, and the description
 * written with it. One whose address doesn't say that it is a picture is left
 * out, since another server would have to be told what it is.
 *
 * @return list<array{address:string,alt:string}>
 */
function bms_activitypub_content_images(string $html): array
{
    $images = [];
    preg_match_all('~<img\s((?:[^>"\']++|"[^"]*"|\'[^\']*\')*+)>~i', $html, $tags);
    foreach ($tags[1] ?? [] as $attributes) {
        $value = static fn(string $name): string => preg_match('~(?:^|\s)' . $name . '="([^"]*)"~i', $attributes, $match) === 1
            ? trim(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
        $address = $value('src');
        if (preg_match('#^https?://#i', $address) === 1 && str_starts_with(bms_activitypub_media_type($address), 'image/')) {
            $images[] = ['address' => $address, 'alt' => $value('alt')];
        }
    }
    return $images;
}

/**
 * The hashtags of the post $postId: the ones typed in its text, which
 * $contentHtml, its content as it is sent, has, and those of its tags whose
 * words are in that text. The site shows a post's tags nowhere, so another
 * one is not sent: nobody would know that it went out. A name has no spaces,
 * dashes or apostrophes there, so the tag "snow day" is #snowday; a tag with
 * any other mark, such as C++, would mean something else and is not sent.
 * Each links the search for it here, which finds the post by its text.
 *
 * @return list<array{type:string,href:string,name:string}>
 */
function bms_activitypub_post_hashtags(int $postId, string $contentHtml, ?string $baseUrl = null): array
{
    // Code and links are no place for a hashtag: #include, or .../page#part.
    $html = preg_replace('~<(pre|code|a)\b[^>]*>.*?</\1>~is', ' ', $contentHtml) ?? '';
    $text = static fn(string $html): string => html_entity_decode(bms_html_strip_tags(bms_html_block_spaces($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    preg_match_all('/(?<![\p{L}\p{M}\p{N}_&\/#])#([\p{L}\p{M}\p{N}_]+)/u', $text($html), $typed);
    $names = array_combine($typed[1] ?? [], $typed[1] ?? []);
    if ($postId > 0 && bms_is_installed()) {
        $stmt = bms_db()->prepare('SELECT t.name FROM ' . bms_table('post_terms') . ' pt INNER JOIN ' . bms_table('terms') . " t ON t.id = pt.term_id WHERE pt.post_id = :post_id AND t.term_type = 'tag' ORDER BY pt.term_id ASC");
        $stmt->execute(['post_id' => $postId]);
        $shown = $text($contentHtml);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $tag) {
            $tag = ltrim(trim((string)$tag), '#');
            if ($tag !== '' && preg_match('/(?<![\p{L}\p{M}\p{N}_])' . preg_quote($tag, '/') . '(?![\p{L}\p{M}\p{N}_])/iu', $shown) === 1) {
                $names[$tag] = preg_replace('/[\s\p{Zs}\p{Pd}\'’]+/u', '', $tag) ?? '';
            }
        }
    }
    $tags = [];
    foreach ($names as $words => $name) {
        if (preg_match('/^[\p{L}\p{M}\p{N}_]+$/u', (string)$name) === 1 && preg_match('/\p{L}/u', (string)$name) === 1) {
            $tags[bms_text_lower((string)$name)] ??= ['type' => 'Hashtag', 'href' => bms_activitypub_absolute_url('/search.php?q=' . rawurlencode((string)$words), $baseUrl), 'name' => '#' . $name];
        }
    }
    return array_values($tags);
}

/**
 * What the content of a check-in without words says: where, as the post's
 * page does, by the post's own "Show as". '' for a post whose text has words,
 * and for one whose page shows no place.
 */
function bms_activitypub_check_in_html(array $page, string $contentHtml): string
{
    require_once __DIR__ . '/places.php';
    $label = trim(html_entity_decode(strip_tags($contentHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '' ? bms_place_shown_label($page) : '';
    return $label !== '' ? '<p>' . htmlspecialchars(bms_place_check_in_line($label), ENT_QUOTES, 'UTF-8') . '</p>' : '';
}

/**
 * Whom the owner's answer is for: the author of the note it answers, unless
 * the owner blocked them since. Their server tells them of a post that has
 * their address in its cc and in a Mention.
 *
 * @return array{type:string,href:string,name:string}|null
 */
function bms_activitypub_reply_mention(array $replyTarget): ?array
{
    $actorUri = trim((string)($replyTarget['actor_uri'] ?? ''));
    if ($actorUri === '' || bms_activitypub_actor_is_blocked($actorUri)) {
        return null;
    }
    $handle = bms_activitypub_actor_handle($replyTarget);
    return ['type' => 'Mention', 'href' => $actorUri, 'name' => $handle !== '' ? $handle : $actorUri];
}

/**
 * Load what a post object needs to render its content: the Markdown renderer
 * and the media helpers it uses for images. A publication can be recorded by
 * any entry point that publishes a post, including server cron, web cron, and
 * a public request, which load neither, so the serializer loads them itself.
 */
function bms_activitypub_load_post_renderers(): void
{
    require_once __DIR__ . '/markdown.php';
    require_once __DIR__ . '/media.php';
}

function bms_activitypub_post_object(array $page, ?string $baseUrl = null, bool $includeContext = true): array
{
    bms_activitypub_load_post_renderers();
    $postId = (int)($page['post_id'] ?? $page['id'] ?? 0);
    $objectUri = trim((string)($page['activitypub_object_uri'] ?? ''));
    if ($objectUri === '') {
        $generation = max(1, (int)($page['activitypub_publication_generation'] ?? 1));
        $objectUri = bms_activitypub_generation_object_url($postId, $generation, $baseUrl);
    }
    $published = bms_activitypub_datetime((string)($page['published_at'] ?? $page['stream_created_at'] ?? $page['created_at'] ?? ''));
    $updated = bms_activitypub_datetime((string)($page['updated_at'] ?? ''));
    // The post finds library files by its own rule for names
    // (bms_content_with_media_names()).
    $content = (string)bms_content_with_media_names($page, static fn(): string => bms_activitypub_absolutize_html(bms_markdown_to_html((string)($page['body'] ?? ''), true), $baseUrl));
    $content = bms_activitypub_check_in_html($page, $content) . $content;
    $followers = bms_activitypub_followers_url($baseUrl);
    $replyTarget = bms_activitypub_reply_target_for_post($postId);
    $mention = is_array($replyTarget) ? bms_activitypub_reply_mention($replyTarget) : null;

    $object = [
        'id' => $objectUri,
        'type' => 'Note',
        'attributedTo' => bms_activitypub_actor_url($baseUrl),
        'content' => $content,
        'mediaType' => 'text/html',
        'url' => bms_activitypub_post_public_url($page, $baseUrl),
        'to' => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc' => $mention !== null ? [$followers, $mention['href']] : [$followers],
    ];
    if ($published !== '') {
        $object['published'] = $published;
    }
    if ($updated !== '' && $updated !== $published) {
        $object['updated'] = $updated;
    }
    if (is_array($replyTarget) && trim((string)($replyTarget['in_reply_to_uri'] ?? '')) !== '') {
        $object['inReplyTo'] = (string)$replyTarget['in_reply_to_uri'];
    }
    $attachments = (array)bms_content_with_media_names($page, static fn(): array => bms_activitypub_post_attachments($page, $baseUrl, $content));
    if ($attachments !== []) {
        $object['attachment'] = $attachments;
    }
    $tags = array_merge($mention !== null ? [$mention] : [], bms_activitypub_post_hashtags($postId, $content, $baseUrl));
    if ($tags !== []) {
        $object['tag'] = $tags;
    }
    return $includeContext ? ['@context' => bms_activitypub_object_context($object)] + $object : $object;
}

function bms_activitypub_create_activity(array $page, ?string $baseUrl = null, bool $includeContext = true): array
{
    $postId = (int)($page['post_id'] ?? $page['id'] ?? 0);
    $activityUri = trim((string)($page['activitypub_create_activity_uri'] ?? ''));
    if ($activityUri === '') {
        $activityUri = bms_activitypub_create_activity_url($postId, $baseUrl);
    }
    $published = bms_activitypub_datetime((string)($page['published_at'] ?? $page['stream_created_at'] ?? $page['created_at'] ?? ''));
    $object = bms_activitypub_post_object($page, $baseUrl, false);
    $activity = [
        'id' => $activityUri,
        'type' => 'Create',
        'actor' => bms_activitypub_actor_url($baseUrl),
        'to' => $object['to'],
        'cc' => $object['cc'],
        'object' => $object,
    ];
    if ($includeContext) {
        $activity = ['@context' => bms_activitypub_object_context($object)] + $activity;
    }
    if ($published !== '') {
        $activity['published'] = $published;
    }
    return $activity;
}

function bms_activitypub_publication_activity(string $type, array $object, string $activityUri, ?string $baseUrl = null, bool $includeContext = true): array
{
    $type = ucfirst(strtolower(trim($type)));
    if (!in_array($type, ['Create', 'Update', 'Delete'], true)) {
        throw new InvalidArgumentException('Unsupported local publication activity type.');
    }
    $objectId = trim((string)($object['id'] ?? ''));
    if ($objectId === '') {
        throw new RuntimeException('The local publication object has no durable identity.');
    }
    $activity = [
        'id' => $activityUri,
        'type' => $type,
        'actor' => bms_activitypub_actor_url($baseUrl),
        'to' => ['https://www.w3.org/ns/activitystreams#Public'],
        // Whoever the post is for hears of each change to it.
        'cc' => array_values(array_filter((array)($object['cc'] ?? []), 'is_string')) ?: [bms_activitypub_followers_url($baseUrl)],
        'object' => $type === 'Delete'
            ? ['id' => $objectId, 'type' => 'Tombstone', 'formerType' => (string)($object['type'] ?? 'Note'), 'deleted' => gmdate('Y-m-d\TH:i:s\Z')]
            : array_diff_key($object, ['@context' => true]),
        'published' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    return $includeContext ? ['@context' => $type === 'Delete' ? bms_activitypub_context() : bms_activitypub_object_context($object)] + $activity : $activity;
}

/**
 * How many accounts the owner follows, as other servers are told it, and not
 * which: the list is the owner's own.
 */
function bms_activitypub_following_count_document(int $count, ?string $baseUrl = null): array
{
    return [
        '@context' => bms_activitypub_context(),
        'id' => bms_activitypub_following_url($baseUrl),
        'type' => 'OrderedCollection',
        'totalItems' => max(0, $count),
    ];
}

function bms_activitypub_relationship_collection_document(string $collectionUrl, array $actorUris): array
{
    $actorUris = array_values(array_unique(array_filter(array_map('strval', $actorUris))));
    return [
        '@context' => bms_activitypub_context(),
        'id' => $collectionUrl,
        'type' => 'OrderedCollection',
        'totalItems' => count($actorUris),
        'orderedItems' => $actorUris,
    ];
}

function bms_activitypub_outbox_document(array $posts, int $total, ?int $page = null, int $perPage = 20, ?string $baseUrl = null): array
{
    $outboxUrl = bms_activitypub_outbox_url($baseUrl);
    $total = max(0, $total);
    $perPage = max(1, min(100, $perPage));
    $lastPage = max(1, (int)ceil($total / $perPage));
    if ($page === null) {
        $collection = [
            '@context' => bms_activitypub_context(),
            'id' => $outboxUrl,
            'type' => 'OrderedCollection',
            'totalItems' => $total,
        ];
        if ($total > 0) {
            $collection['first'] = $outboxUrl . '?page=1';
            $collection['last'] = $outboxUrl . '?page=' . $lastPage;
        }
        return $collection;
    }

    $page = max(1, $page);
    $items = array_values(array_map(
        static fn(array $post): array => bms_activitypub_create_activity($post, $baseUrl, false),
        $posts
    ));
    $document = [
        '@context' => bms_activitypub_object_context(['tag' => array_merge(...array_map(static fn(array $item): array => $item['object']['tag'] ?? [], $items))]),
        'id' => $outboxUrl . '?page=' . $page,
        'type' => 'OrderedCollectionPage',
        'partOf' => $outboxUrl,
        'totalItems' => $total,
        'orderedItems' => $items,
    ];
    if ($page > 1) {
        $document['prev'] = $outboxUrl . '?page=' . ($page - 1);
    }
    if ($page < $lastPage) {
        $document['next'] = $outboxUrl . '?page=' . ($page + 1);
    }
    return $document;
}

function bms_activitypub_webfinger_document(array $owner, ?string $baseUrl = null): array
{
    $actorUrl = bms_activitypub_actor_url($baseUrl);
    return [
        'subject' => bms_activitypub_account_subject($owner, $baseUrl),
        'aliases' => [
            $actorUrl,
            bms_activitypub_owner_profile_url($owner, $baseUrl),
        ],
        'links' => [
            [
                'rel' => 'self',
                'type' => 'application/activity+json',
                'href' => $actorUrl,
            ],
            [
                'rel' => 'http://webfinger.net/rel/profile-page',
                'type' => 'text/html',
                'href' => bms_activitypub_owner_profile_url($owner, $baseUrl),
            ],
        ],
    ];
}
