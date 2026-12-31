<?php
require_once __DIR__ . '/composer.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/markdown.php';
require_once __DIR__ . '/appearance.php';
require_once __DIR__ . '/interactions.php';
require_once __DIR__ . '/profiles.php';
require_once __DIR__ . '/comments.php';
require_once __DIR__ . '/following.php';
require_once __DIR__ . '/link-preview.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/places.php';






function bms_static_site_export_rendering(): bool
{
    return !empty($GLOBALS['bms_static_site_export_rendering']);
}

function bms_set_static_site_export_rendering(bool $enabled): void
{
    $GLOBALS['bms_static_site_export_rendering'] = $enabled;
}

/**
 * Home or a page of the Stream archive, reading from the database only the
 * posts that page shows and COUNT(*) for the page links, in the stored
 * Stream order; see stream-order.php.
 */
function bms_render_stream_index_from_database(bool $includeComposer = false, int $pageNumber = 1, string $context = 'home', ?array $after = null): string
{
    $list = bms_stream_query_paged(['statuses' => ['published'], 'main_stream' => true], bms_stream_posts_per_page(), $pageNumber, $after);
    return bms_render_stream_index_view($list['pages'], $list['total'], $includeComposer, $list['page'], $list['total_pages'], $context);
}

/**
 * The Home or archive document for one page of posts, already sorted and
 * sliced, of $totalPosts main-stream posts.
 */
function bms_render_stream_index_view(array $streamPosts, int $totalPosts, bool $includeComposer, int $pageNumber, int $totalPages, string $context): string
{
    $siteNameRaw = (string)bms_setting_or_config('site_name');
    $taglineRaw = (string)bms_setting_or_config('site_tagline');
    $isArchive = $context === 'archive';
    // Of the page as the list has it, a pinned post included.
    $after = bms_stream_after_text($streamPosts);
    $pinnedPosts = (!$isArchive && $pageNumber === 1) ? bms_filter_main_stream_posts(bms_list_pinned_stream_posts()) : [];
    $pinnedSlugs = [];
    foreach ($pinnedPosts as $pinnedPost) {
        $pinnedSlugs[bms_slugify((string)($pinnedPost['slug'] ?? ''))] = true;
    }
    if ($pinnedSlugs) {
        $streamPosts = array_values(array_filter($streamPosts, static function (array $page) use ($pinnedSlugs): bool {
            return !isset($pinnedSlugs[bms_slugify((string)($page['slug'] ?? ''))]);
        }));
    }

    $streamItems = bms_render_stream_cards($streamPosts);
    if ($streamItems === '' && !$pinnedPosts) {
        $streamItems = bms_render_public_theme_template('empty', [
            'include_composer' => $includeComposer,
            'context' => $context,
            'title' => 'No stream posts yet.',
            'message' => $includeComposer ? 'Write your first stream post above.' : 'No stream posts have been published yet.',
        ]);
    }

    // Prepare Home composition boundaries independently while retaining the
    // complete legacy items_html concatenation used by legacy home.php and archive.php.
    // Schema 1 declarative Home themes consume the granular boundaries in home.php.
    $notices = bms_render_public_flash_notices();
    $pinnedItems = bms_render_pinned_stream_posts($pinnedPosts);
    $feedItems = $streamItems;
    $items = $notices . $pinnedItems . $feedItems;

    $composer = '';
    if (!$isArchive && $pageNumber === 1) {
        $composer = $includeComposer ? bms_render_stream_composer() : bms_render_stream_composer_mount();
    }
    $pagination = bms_render_stream_pagination($pageNumber, $totalPages, $context, $after);
    $titleText = $isArchive ? 'Stream | ' . $siteNameRaw : $siteNameRaw;
    if ($isArchive && $pageNumber > 1) {
        $titleText = 'Stream, Page ' . $pageNumber . ' | ' . $siteNameRaw;
    }
    $descriptionText = bms_site_identity_plain_text($taglineRaw) !== '' ? bms_site_identity_plain_text($taglineRaw) : 'Short-form updates from ' . $siteNameRaw . '.';
    $canonicalPath = $isArchive ? ($pageNumber > 1 ? 'stream/page/' . $pageNumber . '/' : 'stream/') : '';
    $bodyContext = $isArchive ? 'stream-archive' : 'home stream-home';
    $navCurrentPath = $isArchive ? ($pageNumber > 1 ? 'stream/page/' . $pageNumber . '/' : 'stream/') : '/';

    $view = [
        'title' => $titleText,
        'description' => $descriptionText,
        'canonical' => bms_site_url($canonicalPath),
        'image_meta' => bms_public_share_image_tags(),
        'feed_title' => $siteNameRaw . ' Stream Feed',
        'feed_url' => bms_site_url('feed.xml'),
        'style_url' => bms_asset_url('assets/style.css'),
        'script_url' => bms_asset_url('assets/stream.js'),
        'theme_stylesheet_links' => bms_public_theme_stylesheet_links(),
        'favicon_tags' => bms_site_favicon_tags(),
        'theme_script_tags' => bms_public_theme_script_tags(),
        'body_class' => bms_public_theme_class($bodyContext),
        'header_html' => bms_render_public_header($isArchive ? 'stream' : 'home', $totalPosts, $navCurrentPath),
        'footer_html' => bms_render_public_footer($navCurrentPath),
        'notices_html' => $notices,
        'composer_html' => $composer,
        'pinned_posts_html' => $pinnedItems,
        'feed_html' => $feedItems,
        'items_html' => $items,
        'pagination_html' => $pagination,
        'total_posts' => $totalPosts,
        'page_number' => $pageNumber,
        'total_pages' => $totalPages,
        'context' => $context,
    ];

    return bms_render_public_theme_template($isArchive ? 'archive' : 'home', $view);
}

/**
 * What the pagination under a page of posts shows. older_url is the next
 * page's address. Load More asks for older_ajax_url, which also names the
 * page's last post, $after (bms_stream_after_text()), so it gets what follows
 * that post, whatever was published or removed since.
 */
function bms_stream_pagination_view_data(int $pageNumber, int $totalPages, string $context = 'archive', string $after = ''): array
{
    $pageNumber = max(1, $pageNumber);
    $totalPages = max(1, $totalPages);
    $hasOlder = $pageNumber < $totalPages;
    $nextPage = $pageNumber + 1;
    $olderCanonicalPath = $hasOlder ? 'stream/page/' . $nextPage . '/' : '';
    // The static copy has no index.php: its older pages are files at their
    // own addresses.
    $olderPath = !$hasOlder ? '' : (bms_static_site_export_rendering() ? $olderCanonicalPath : 'index.php?__bonumark_route=stream&stream_page=' . $nextPage);
    $olderAjaxPath = $olderPath . ($after !== '' && !bms_static_site_export_rendering() ? '&after=' . $after : '');

    return [
        'page_number' => $pageNumber,
        'total_pages' => $totalPages,
        'context' => $context,
        'has_older' => $hasOlder,
        'older_url' => $hasOlder ? bms_url_path($olderPath) : '',
        'older_ajax_url' => $hasOlder ? bms_url_path($olderAjaxPath) : '',
        'older_canonical_url' => $hasOlder ? bms_url_path($olderCanonicalPath) : '',
        'navigation_label' => 'Stream pagination',
        'older_label' => 'Load More',
        'complete_label' => 'No more posts',
        'back_to_top_url' => '#site-main',
        'back_to_top_label' => 'Back to top',
        'status_id' => 'stream-load-status',
    ];
}

function bms_render_stream_pagination(int $pageNumber, int $totalPages, string $context = 'archive', string $after = ''): string
{
    if ($totalPages <= 1) {
        return '';
    }

    return bms_render_public_theme_template('pagination', bms_stream_pagination_view_data($pageNumber, $totalPages, $context, $after));
}

function bms_render_stream_composer_mount(): string
{
    if (bms_static_site_export_rendering()) {
        return '';
    }
    $endpoint = htmlspecialchars(bms_admin_url('stream-composer.php'), ENT_QUOTES, 'UTF-8');
    return '<section class="stream-composer-mount" data-stream-composer-mount data-stream-composer-endpoint="' . $endpoint . '" aria-live="polite"></section>';
}


function bms_stream_composer_view_data(?string $returnToOverride = null, array $overrides = []): ?array
{
    if (bms_static_site_export_rendering()) {
        return null;
    }
    $canEdit = bms_current_user_can('edit_content');
    $canPublish = bms_current_user_can('publish_content');
    if (!bms_is_logged_in() || !$canEdit) {
        return null;
    }

    $flashes = [];
    foreach (bms_get_flash() as $flash) {
        $type = preg_replace('/[^a-z0-9_-]+/i', '', (string)($flash['type'] ?? 'info')) ?: 'info';
        $message = trim((string)($flash['message'] ?? ''));
        if ($message !== '') {
            $flashes[] = [
                'type' => $type,
                'message' => $message,
                'class' => $type === 'success' ? 'is-success' : ($type === 'error' ? 'is-error' : 'is-warning'),
            ];
        }
    }

    $returnTo = bms_stream_safe_return_url($returnToOverride !== null ? $returnToOverride : (string)($_SERVER['REQUEST_URI'] ?? bms_url_path()));
    $replyUri = (string)($overrides['reply_object_uri'] ?? '');
    // Asked for a form token and a key alone, for a form that has a text of
    // its own (admin/stream-composer.php), it brings no text back. When what
    // the composer keeps can't be read, it opens without that.
    $renews = isset($overrides['renews']);
    $kept = $renews ? null : bms_composer_kept();
    $recovery = $kept === null ? [] : bms_composer_recovery($kept, $replyUri, $returnTo);

    // A share waits while this composer holds a text that wasn't posted, so
    // neither takes the other's place. It comes before one that was refused at
    // another address, which Home can have. A reply's composer never takes one.
    $justShared = false;
    if ($replyUri === '' && $kept !== null) {
        if (!bms_composer_shares_wait($kept, $returnTo)) {
            $share = bms_composer_bring_share($kept);
            $justShared = $share !== [];
            $recovery = $justShared ? $share : $recovery;
        }
        if ($justShared || array_filter(bms_share_target_waiting($kept), static fn(array $share): bool => !isset($share['promised'])) !== []) {
            $shown = $justShared ? (string)$recovery['composer_request_key'] : '';
            bms_when_page_is_shown(static fn() => bms_composer_note_shown($shown));
        }
    }
    $keptNotice = $recovery === [] ? [] : bms_composer_kept_notice($kept, $recovery, $replyUri, $returnTo, $justShared);

    // A kept text goes by one key in every browser, so that it is posted once.
    $requestKey = (string)($recovery['composer_request_key'] ?? '');
    if ($requestKey !== '') {
        bms_composer_know_key($requestKey);
    } else {
        $requestKey = $renews ? bms_composer_renewed_key((string)$overrides['renews']) : bms_composer_request_key();
    }
    // A share sent while signed out says so above the text it fills in.
    $sharedNotice = !empty($recovery['share']['sent_signed_out']) && trim((string)($recovery['stream_body'] ?? '')) !== ''
        ? 'This text came from a share sent while signed out. Check it before you post.'
        : '';

    $place = bms_composer_kept_place($recovery);
    $view = [
        'action_url' => bms_admin_url('quick-post.php'),
        'csrf' => bms_csrf_token(),
        'account_input' => bms_form_account_input(),
        'return_to' => $returnTo,
        'accept' => bms_allowed_media_accept_attribute(),
        'textarea_id' => 'stream_body',
        'file_id' => 'stream_media',
        'help_id' => 'stream-compose-help',
        'preview_id' => 'stream-compose-preview',
        'link_preview_id' => 'stream-link-preview',
        'link_preview_endpoint' => bms_admin_url('link-preview.php'),
        'location_picker_html' => bms_place_picker_markup($place, 'front'),
        // One that came back is seen: it goes out with what is posted next.
        'location_chosen' => $place !== [],
        'scheduled_runner_url' => bms_admin_url('scheduled-runner.php'),
        // The composer as it opens now: assets/stream-owner.js asks it for the
        // form token after the browser has been signed in again.
        'composer_endpoint' => bms_admin_url('stream-composer.php'),
        'placeholder' => 'What is happening?',
        'body_value' => trim((string)($recovery['stream_body'] ?? '')) !== '' ? $recovery['stream_body'] : '',
        'shared_notice' => $sharedNotice,
        // What stands beside the Discard button of a text that came back.
        'kept_notice' => $keptNotice,
        'request_key' => $requestKey,
        // The page's name, and the words of the text that came back, as its forms
        // say them: where another page changes that text meanwhile, both stay
        // (bms_composer_own_key()). The pages that sent that text are named too,
        // for a later one of theirs that this browser keeps.
        'page_name' => bin2hex(random_bytes(16)),
        'kept_words' => $recovery === [] ? '' : bms_composer_words($recovery),
        'kept_pages' => implode(' ', $recovery['pages'] ?? []),
        'recovery' => $recovery,
        'can_publish' => $canPublish,
        'submit_label' => $canPublish ? 'Post' : 'Save draft',
        'busy_label' => $canPublish ? 'Posting...' : 'Saving...',
        'draft_label' => 'Save draft',
        'draft_busy_label' => 'Saving...',
        'continue_label' => 'Continue in full editor',
        'continue_busy_label' => 'Opening editor...',
        'attach_label' => 'Attach media',
        'max_files' => 4,
        'max_bytes' => bms_composer_upload_limit(),
        'help_text' => 'Attach up to four photos, or one audio, video, or document file. Use Advanced only when you need manual URL or search controls.',
        'timezone_label' => bms_site_timezone_name(),
        'flashes' => $flashes,
    ];

    $allowedOverrides = [
        'section_label', 'textarea_label', 'placeholder', 'submit_label', 'busy_label',
        'draft_label', 'draft_busy_label', 'continue_label',
        'continue_busy_label', 'help_text', 'reply_object_uri',
    ];
    foreach ($allowedOverrides as $key) {
        if (array_key_exists($key, $overrides)) {
            $view[$key] = (string)$overrides[$key];
        }
    }

    return $view;
}

function bms_render_stream_composer(?string $returnToOverride = null, array $overrides = []): string
{
    $view = bms_stream_composer_view_data($returnToOverride, $overrides);
    if ($view === null) {
        return '';
    }

    return bms_render_public_theme_template('composer', $view);
}

function bms_render_public_flash_notices(): string
{
    if (bms_static_site_export_rendering() || !bms_is_logged_in()) {
        return '';
    }

    $items = [];
    foreach (bms_get_flash() as $flash) {
        $message = trim((string)($flash['message'] ?? ''));
        if ($message === '') {
            continue;
        }
        $type = preg_replace('/[^a-z0-9_-]+/i', '', (string)($flash['type'] ?? 'info')) ?: 'info';
        $items[] = '<p class="stream-public-notice is-' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    return $items ? '<div class="stream-public-notices" role="status" aria-live="polite">' . implode('', $items) . '</div>' : '';
}

function bms_render_pinned_stream_posts(array $pages): string
{
    if (!$pages) {
        return '';
    }

    $items = bms_render_stream_cards($pages, true);
    if ($items === '') {
        return '';
    }

    return '<section class="stream-pinned-posts" aria-labelledby="stream-pinned-heading">'
        . '<div class="stream-pinned-heading"><span id="stream-pinned-heading" class="stream-pinned-label">Pinned</span></div>'
        . '<div class="stream-pinned-feed">' . $items . '</div>'
        . '</section>';
}

function bms_render_stream_cards(array $pages, bool $pinned = false): string
{
    $counts = bms_public_preview_mode() ? [] : bms_public_interaction_counts_for_slugs(array_column($pages, 'slug'));
    // The first image of the list loads at once, with high priority.
    $items = bms_with_first_image_priority(static function () use ($pages, $counts, $pinned): string {
        $items = '';
        foreach ($pages as $index => $page) {
            $page['_public_interaction_counts'] = $counts[(string)($page['slug'] ?? '')] ?? ['likes' => 0, 'comments' => 0];
            $items .= bms_render_stream_card($page, false, (int)$index, $pinned);
        }
        return $items;
    });

    return $items;
}

function bms_stream_public_datetime(array $page): array
{
    $status = (string)($page['status'] ?? $page['content_status'] ?? '');
    $scheduledAt = trim((string)($page['scheduled_at'] ?? ($page['front_matter']['scheduled_at'] ?? '')));
    $publishedAt = trim((string)($page['published_at'] ?? ''));
    if (($status === 'published' || $status === 'scheduled') && $scheduledAt !== '') {
        return ['value' => $scheduledAt, 'timezone' => 'utc'];
    }
    if ($status === 'published' && $publishedAt !== '') {
        $isUtc = bms_stream_published_at_is_utc($page);
        return ['value' => $publishedAt, 'timezone' => $isUtc ? 'utc' : 'local'];
    }
    $createdAt = trim((string)($page['stream_created_at'] ?? $page['front_matter']['stream_created_at'] ?? $page['date'] ?? ''));
    return ['value' => $createdAt, 'timezone' => 'local'];
}

function bms_stream_public_datetime_value(array $page): string
{
    $date = bms_stream_public_datetime($page);
    return (string)($date['value'] ?? '');
}

function bms_stream_public_datetime_timestamp(array $page): ?int
{
    $date = bms_stream_public_datetime($page);
    $raw = trim((string)($date['value'] ?? ''));
    if ($raw === '') {
        return null;
    }
    try {
        $timezone = (string)($date['timezone'] ?? '') === 'utc'
            ? bms_utc_timezone()
            : bms_site_timezone();
        $dt = $timezone instanceof DateTimeZone ? new DateTimeImmutable($raw, $timezone) : new DateTimeImmutable($raw);
        return $dt->getTimestamp();
    } catch (Throwable $e) {
        $time = strtotime($raw);
        return $time === false ? null : (int)$time;
    }
}

/** The same time on the site's clock, as a post made from it is dated: Y-m-d H:i:s. */
function bms_stream_public_datetime_on_site_clock(array $page): string
{
    $timestamp = bms_stream_public_datetime_timestamp($page);
    return $timestamp === null ? '' : (new DateTimeImmutable('@' . $timestamp))->setTimezone(bms_site_timezone())->format('Y-m-d H:i:s');
}

function bms_stream_public_datetime_iso(array $page): string
{
    $timestamp = bms_stream_public_datetime_timestamp($page);
    if ($timestamp === null) {
        return bms_stream_public_datetime_value($page);
    }
    try {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(bms_site_timezone())->format('c');
    } catch (Throwable $e) {
        return bms_stream_public_datetime_value($page);
    }
}

function bms_stream_display_date(array $page): string
{
    $raw = bms_stream_public_datetime_value($page);
    if ($raw === '') {
        return '';
    }
    $timestamp = bms_stream_public_datetime_timestamp($page);
    if ($timestamp === null) {
        return $raw;
    }
    try {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(bms_site_timezone())->format('M j, Y g:i A');
    } catch (Throwable $e) {
        return $raw;
    }
}

function bms_stream_media_url_from_value(string $media): string
{
    $media = trim($media);
    if ($media === '') {
        return '';
    }

    $media = html_entity_decode(str_replace('\\', '/', $media), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $resolved = bms_media_resolve_existing_public_relative_from_url($media);
    if ($resolved !== '') {
        return bms_url_path($resolved);
    }

    $relative = bms_media_public_relative_from_url($media);
    if ($relative !== '' && is_file(bms_public_path($relative))) {
        return bms_url_path($relative);
    }

    if (preg_match('#^https?://#i', $media) === 1) {
        $clean = bms_clean_url($media);
        return $clean !== '#' ? $clean : '';
    }

    $media = ltrim($media, '/');
    if (!str_starts_with($media, 'media/')) {
        return '';
    }
    if (!is_file(bms_public_path($media))) {
        return '';
    }
    return bms_url_path($media);
}

function bms_stream_media_url(array $page): string
{
    return bms_stream_media_url_from_value((string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? ''));
}

function bms_stream_media_gallery_paths(array $page): array
{
    $featured = trim((string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? ''));
    $raw = $page['media_gallery'] ?? $page['front_matter']['media_gallery'] ?? [];
    $paths = bms_normalize_media_gallery($raw, $featured);

    $images = [];
    foreach ($paths as $path) {
        $url = bms_stream_media_url_from_value((string)$path);
        if ($url === '' || !str_starts_with(bms_stream_media_mime_from_url($url), 'image/')) {
            continue;
        }
        $images[] = [
            'path' => (string)$path,
            'url' => $url,
        ];
        if (count($images) >= 4) {
            break;
        }
    }
    return $images;
}


function bms_stream_media_mime_from_url(string $mediaUrl): string
{
    $path = parse_url($mediaUrl, PHP_URL_PATH);
    $extension = strtolower(pathinfo((string)$path, PATHINFO_EXTENSION));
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
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'txt' => 'text/plain',
        default => 'application/octet-stream',
    };
}

function bms_stream_media_label_from_url(string $mediaUrl): string
{
    $path = parse_url($mediaUrl, PHP_URL_PATH);
    $name = basename((string)$path);
    $name = rawurldecode($name);
    return $name !== '' ? $name : 'Attached media';
}


function bms_stream_media_item_alt(array $page, string $path, int $position = 1, int $count = 1): string
{
    $alt = '';
    $media = bms_media_find_by_public_path($path);
    $candidate = trim((string)($media['alt_text'] ?? ''));
    if ($candidate !== '' && !in_array(strtolower($candidate), ['uploaded image', 'uploaded media'], true)) {
        $alt = $candidate;
    }
    // Missing metadata is not an image description. Empty alt remains empty.
    return $alt;
}

function bms_stream_gallery_image_sizes(int $count, int $position): string
{
    if ($count === 3 && $position === 1) {
        return '(max-width: 720px) calc(100vw - 2rem), min(100vw - 4rem, 900px)';
    }
    return '(max-width: 720px) calc((100vw - 2.5rem) / 2), min((100vw - 5rem) / 2, 440px)';
}

function bms_stream_media_view_data(array $page, array $options = []): ?array
{
    $gallery = bms_stream_media_gallery_paths($page);
    if (count($gallery) > 1) {
        $count = count($gallery);
        $items = [];
        foreach ($gallery as $index => $galleryItem) {
            $position = $index + 1;
            $url = (string)$galleryItem['url'];
            $path = (string)$galleryItem['path'];
            $alt = bms_stream_media_item_alt($page, $path, $position, $count);
            $imageAttributes = bms_media_image_attributes($url, $alt, [
                'loading' => 'lazy',
                'decoding' => 'async',
                'fetchpriority' => '',
                'sizes' => bms_stream_gallery_image_sizes($count, $position),
                'widths' => [320, 480, 640, 768, 960, 1200],
                'class' => 'stream-media-gallery-image',
            ]);
            $items[] = [
                'position' => $position,
                'url' => $url,
                'path' => $path,
                'mime' => bms_stream_media_mime_from_url($url),
                'alt' => $alt,
                'label' => bms_stream_media_label_from_url($url),
                'image_attributes' => $imageAttributes,
            ];
        }

        return [
            'url' => (string)$items[0]['url'],
            'mime' => (string)$items[0]['mime'],
            'type' => 'gallery',
            'alt' => (string)$items[0]['alt'],
            'label' => 'Photo gallery',
            'image_attributes' => '',
            'count' => $count,
            'layout' => match ($count) {
                2 => 'pair',
                3 => 'trio',
                default => 'grid',
            },
            'items' => $items,
            'page' => $page,
        ];
    }

    $mediaUrl = bms_stream_media_url($page);
    if ($mediaUrl === '') {
        return null;
    }

    $mime = bms_stream_media_mime_from_url($mediaUrl);
    $type = 'file';
    if (str_starts_with($mime, 'image/')) {
        $type = 'image';
    } elseif (str_starts_with($mime, 'audio/')) {
        $type = 'audio';
    } elseif (str_starts_with($mime, 'video/')) {
        $type = 'video';
    }
    // A player plays only what the site holds (bms_markdown_media_on_site()):
    // audio or video on another site is a link to the file, as other files are.
    if ($type === 'audio' || $type === 'video') {
        if (bms_markdown_media_on_site($mediaUrl)) {
            $mediaUrl = bms_markdown_player_url($mediaUrl);
        } else {
            $type = 'file';
        }
    }

    $alt = bms_stream_media_item_alt($page, (string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? ''), 1, 1);
    $imageAttributes = '';
    if ($type === 'image') {
        $imageAttributes = bms_media_image_attributes($mediaUrl, $alt, [
            'loading' => (string)($options['loading'] ?? 'lazy'),
            'decoding' => 'async',
            'fetchpriority' => (string)($options['fetchpriority'] ?? ''),
            'sizes' => '(max-width: 720px) calc(100vw - 2rem), min(100vw - 4rem, 900px)',
            'widths' => [320, 480, 640, 768, 960, 1280, 1600],
        ]);
    }

    return [
        'url' => $mediaUrl,
        'mime' => $mime,
        'type' => $type,
        'alt' => $alt,
        'label' => bms_stream_media_label_from_url($mediaUrl),
        'image_attributes' => $imageAttributes,
        'count' => 1,
        'layout' => 'single',
        'items' => [],
        'page' => $page,
    ];
}

function bms_render_stream_media_attachment(array $page, array $options = []): string
{
    $view = bms_stream_media_view_data($page, $options);
    if ($view === null) {
        return '';
    }

    return bms_render_public_theme_template('media', $view);
}

function bms_stream_link_preview_view_data(array $page): ?array
{
    $payload = bms_link_preview_from_page($page);
    if (($payload['url'] ?? '') === '') {
        return null;
    }
    if (($payload['title'] ?? '') === '') {
        $payload['title'] = (string)(parse_url((string)$payload['url'], PHP_URL_HOST) ?: $payload['url']);
    }
    $payload['page'] = $page;
    // The first image of a list or post loads at once, with high priority.
    $priority = trim((string)($payload['image'] ?? '')) !== '' && bms_image_priority_take();
    $payload['image_loading'] = $priority ? 'eager' : 'lazy';
    $payload['image_fetchpriority'] = $priority ? 'high' : '';
    return $payload;
}

function bms_render_stream_link_preview(array $page): string
{
    $view = bms_stream_link_preview_view_data($page);
    if ($view === null) {
        return '';
    }
    return bms_render_public_theme_template('link-preview', $view);
}

/** The full editor of a Stream Post, by its id (Work 65F); '' without one. */
function bms_stream_edit_url(array $page): string
{
    $postId = (int)($page['post_id'] ?? 0);
    return $postId > 0 ? bms_admin_url('edit.php?id=' . $postId) : '';
}

function bms_stream_card_view_data(array $page, bool $single = false, int $index = 0, bool $pinned = false): array
{
    $title = trim((string)($page['title'] ?? ''));
    $dateRaw = bms_stream_public_datetime_value($page);
    $dateLabel = bms_stream_display_date($page);
    $dateIso = bms_stream_public_datetime_iso($page);
    $authorUser = bms_author_for_stream_page($page);
    $authorName = (string)($authorUser['display_name'] ?? bms_setting_or_config('author_name'));
    $avatarMarkup = bms_user_avatar_markup($authorUser, '', 96, 96, false);
    // The static copy holds no Profile, and nothing there answers a like or a comment.
    $static = bms_static_site_export_rendering();
    $authorProfileUrl = (!$static && (int)($authorUser['id'] ?? 0) > 0 && (string)($authorUser['profile_visibility'] ?? 'public') === 'public') ? bms_public_profile_url_for_user($authorUser) : '';
    $previewMode = bms_public_preview_mode();
    $pageUrl = $previewMode ? '#preview' : bms_stream_url_for_post($page);
    $body = trim((string)($page['body'] ?? ''));
    // A first line with spaces or a tab before its "#" keeps them: that line
    // is text, which bms_markdown_render() does not leave out, and trimming
    // would make it the "#" line it leaves out (Work 65D). Any other first
    // line is trimmed, as before.
    if (preg_match('/\A(?:[ \t]*\r?\n)*([ \t]+)#(?=\s|\z)/', (string)($page['body'] ?? ''), $indent) === 1) {
        $body = $indent[1] . $body;
    }
    $bodyHtml = $body !== '' ? bms_markdown_to_html($body) : '';
    // The parts are made in the order the card shows them, so the first
    // image made is the first shown (bms_with_first_image_priority()).
    $locationHtml = bms_render_stream_location($page);
    $linkPreviewHtml = bms_render_stream_link_preview($page);
    $mediaOptions = [
        'loading' => 'lazy',
        'fetchpriority' => '',
    ];
    $mediaHtml = bms_render_stream_media_attachment($page, $mediaOptions);
    $slug = (string)($page['slug'] ?? '');
    $publicCounts = $previewMode ? ['likes' => 0, 'comments' => 0] : ($page['_public_interaction_counts'] ?? bms_public_interaction_counts_for_slug($slug));
    $likeCount = $publicCounts['likes'];
    $liked = !$static && !$previewMode ? bms_stream_visitor_liked_slug($slug) : false;
    $likeLabel = bms_stream_like_label($likeCount);
    $commentCount = $publicCounts['comments'];
    $commentLabel = bms_comment_label($commentCount);
    $editUrl = '';
    $quickEdit = [];
    $trashAction = [];
    $pinAction = '';
    $pinActionUrl = '';
    $pinCsrf = '';
    $pinReturnTo = '';
    if (!$static && bms_is_logged_in()) {
        $subject = $page;
        $filename = basename((string)($page['filename'] ?? ''));
        if ($filename !== '') {
            $section = ((string)($page['section'] ?? 'published')) === 'drafts' ? 'drafts' : 'published';
            $subject = bms_content_subject_for_file($section, $filename, $page);
        }
        if (bms_current_user_can('edit_content', $subject)) {
            $editUrl = bms_stream_edit_url($page);
            if (!$previewMode && (string)($page['section'] ?? 'published') === 'published' && bms_is_stream_post($page)) {
                $csrfToken = bms_csrf_token();
                $contentHash = hash('sha256', (string)($page['raw'] ?? ''));
                $quickEdit = [
                    'enabled' => true,
                    'endpoint' => bms_admin_url('stream-quick-edit.php'),
                    'csrf_token' => $csrfToken,
                    'account_input' => bms_form_account_input(),
                    'post_id' => (int)($page['post_id'] ?? 0),
                    'body' => (string)($page['body'] ?? ''),
                    'content_hash' => $contentHash,
                ];
                $trashReturnSource = $single
                    ? bms_stream_home_url()
                    : (string)($_SERVER['REQUEST_URI'] ?? bms_stream_home_url());
                $trashAction = [
                    'enabled' => true,
                    'endpoint' => bms_admin_url('stream-trash.php'),
                    'csrf_token' => $csrfToken,
                    'post_id' => (int)($page['post_id'] ?? 0),
                    'content_hash' => $contentHash,
                    'return_to' => bms_stream_safe_return_url($trashReturnSource),
                    'single' => $single,
                ];
            }
        }
        if (!$previewMode && bms_current_user_can('publish_content', $subject) && bms_is_stream_post($page)) {
            $pinAction = bms_is_pinned_stream_post($page) ? 'unpin' : 'pin';
            $pinActionUrl = bms_admin_url('pin.php');
            $pinCsrf = bms_csrf_token();
            $pinReturnTo = bms_stream_safe_return_url((string)($_SERVER['REQUEST_URI'] ?? bms_stream_home_url()));
        }
    }

    $classes = ['stream-card'];
    $classes[] = $single ? 'stream-single-card' : 'stream-card-clickable';
    if ($mediaHtml !== '') {
        $classes[] = 'has-stream-media';
    }
    if ($bodyHtml === '') {
        $classes[] = 'has-no-text';
    }
    if ($previewMode) {
        $classes[] = 'is-preview-mode';
    }
    if ($pinned) {
        $classes[] = 'stream-card-pinned';
    }

    $previewEditUrl = $previewMode ? bms_stream_edit_url($page) : '';

    return [
        'page' => $page,
        'single' => $single,
        'classes' => implode(' ', $classes),
        'title' => $title,
        'show_title' => false,
        'page_url' => $pageUrl,
        'preview_mode' => $previewMode,
        'body_html' => $bodyHtml,
        // On its own page, an answer to a post elsewhere says which.
        'reply_context' => $single ? bms_activitypub_post_reply_context((int)($page['post_id'] ?? 0)) : null,
        'media_html' => $mediaHtml,
        'link_preview_html' => $linkPreviewHtml,
        'location_html' => $locationHtml,
        'author' => $authorUser,
        'author_name' => $authorName,
        'author_profile_url' => $authorProfileUrl,
        'author_handle' => '',
        'avatar_html' => $avatarMarkup,
        'date_label' => $dateLabel,
        'date_iso' => $dateIso,
        'show_dates' => bms_stream_show_dates(),
        'like' => [
            'enabled' => !$previewMode && !$static,
            'slug' => $slug,
            'count' => $likeCount,
            'label' => $likeLabel,
            'liked' => $liked,
            'endpoint' => bms_url_path('stream-like.php'),
            'endpoint_alt' => bms_admin_url('stream-like.php'),
            'action_label' => $liked ? 'Post liked.' : 'Like this post.',
        ],
        'comments' => [
            'slug' => $slug,
            'count' => $commentCount,
            'label' => $commentLabel,
            'url' => $single ? '#comments' : $pageUrl . '#comments',
            'enabled' => !$previewMode && !$static,
        ],
        'back_url' => $single ? ($previewMode && $previewEditUrl !== '' ? $previewEditUrl : bms_stream_home_url()) : '',
        'back_label' => $previewMode ? 'Back to editor' : 'Back to stream',
        'edit_url' => $previewMode ? '' : $editUrl,
        'quick_edit' => $previewMode ? [] : $quickEdit,
        'trash_action' => $previewMode ? [] : $trashAction,
        'pin_action' => $previewMode ? '' : $pinAction,
        'pin_action_url' => $previewMode ? '' : $pinActionUrl,
        'pin_csrf' => $previewMode ? '' : $pinCsrf,
        'pin_return_to' => $previewMode ? '' : $pinReturnTo,
        'pin_post_id' => $previewMode ? 0 : (int)($page['post_id'] ?? 0),
    ];
}

function bms_render_stream_card(array $page, bool $single = false, int $index = 0, bool $pinned = false): string
{
    // The card finds library files by the post's own rule for names
    // (bms_content_with_media_names()).
    $render = static fn(): string => (string)bms_content_with_media_names($page, static fn(): string => (string)bms_render_public_theme_template('card', bms_stream_card_view_data($page, $single, $index, $pinned)));
    // A single post's first image loads at once, with high priority.
    return $single ? bms_with_first_image_priority($render) : $render();
}

/**
 * The search title the Stream Post $page is stored with, or '' when it has
 * none. The name the site gave the post's own first file, which versions
 * through v0.8.11 stored for a post without text, counts as none
 * (bms_stream_stored_name_words()). The name of another file is the owner's.
 */
function bms_stream_stored_seo_title(array $page): string
{
    $seoTitle = trim((string)($page['seo_title'] ?? $page['front_matter']['seo_title'] ?? ''));
    return $seoTitle !== '' && $seoTitle === bms_stream_stored_name_words(bms_stream_first_media($page)) ? '' : $seoTitle;
}

/** The search title a save makes from the Stream Post $page, by the day the post is shown with. */
function bms_stream_made_seo_title(array $page): string
{
    return bms_stream_generated_seo_title((string)($page['body'] ?? ''), bms_stream_public_datetime_on_site_clock($page), bms_stream_first_media($page));
}

function bms_stream_seo_title(array $page): string
{
    $seoTitle = bms_stream_stored_seo_title($page);
    return $seoTitle !== '' ? bms_stream_limit_text($seoTitle, 65, '…') : bms_stream_made_seo_title($page);
}

/**
 * Whether a Stream Post's search title is the one its save makes from its
 * text, or it has none and bms_stream_seo_title() makes that one: such a
 * title is plain text.
 */
function bms_stream_seo_title_is_plain(array $page): bool
{
    $seoTitle = bms_stream_stored_seo_title($page);
    return $seoTitle === '' || bms_stream_text_is_generated($seoTitle, static fn(): string => bms_stream_made_seo_title($page));
}

/**
 * What names the Stream Post $page to visitors: the title its own page has,
 * without the site's name. Its Internal title is the owner's alone.
 */
function bms_stream_public_title(array $page): string
{
    $title = trim(bms_seo_strip_site_title(bms_stream_seo_title($page), (string)bms_setting_or_config('site_name'), bms_stream_seo_title_is_plain($page)));
    return $title !== '' ? $title : 'Stream Post';
}

function bms_stream_seo_description(array $page, int $limit = 160): string
{
    $description = trim((string)($page['description'] ?? ''));
    if ($description !== '') {
        // A description the save made from the post's text is plain text
        // and is used as it is: cleaning it again would take out tag-like
        // text a code span kept, such as "<div>". Any other description is
        // cleaned of tags and Markdown.
        if (bms_stream_text_is_generated($description, static fn(): string => bms_stream_text_description((string)($page['body'] ?? '')))) {
            return bms_stream_limit_text($description, $limit, '…');
        }
        return bms_plain_excerpt($description, $limit);
    }

    return bms_stream_generated_description(
        (string)($page['body'] ?? ''),
        bms_stream_public_datetime_value($page),
        (string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? ''),
        $limit
    );
}

function bms_plain_excerpt(string $text, int $limit = 160): string
{
    $text = bms_stream_clean_text_for_seo($text);
    if ($text === '') {
        return '';
    }
    return bms_stream_limit_text($text, $limit, '…');
}

function bms_stream_robots_directive(array $page): string
{
    $explicit = strtolower(trim((string)($page['robots'] ?? $page['front_matter']['robots'] ?? '')));
    if ($explicit !== '') {
        return preg_replace('/[^a-z,\s-]+/', '', $explicit) ?? $explicit;
    }

    $policy = bms_stream_index_policy();
    if ($policy === 'all') {
        return '';
    }
    if ($policy === 'noindex') {
        return 'noindex,follow';
    }

    $bodyText = bms_stream_clean_text_for_seo((string)($page['body'] ?? ''));
    $hasMedia = trim((string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? '')) !== '';
    if ($hasMedia && $bodyText === '') {
        return 'noindex,follow';
    }

    return '';
}

function bms_stream_media_absolute_url(array $page): string
{
    return bms_site_absolute_url(bms_stream_media_url($page));
}

function bms_render_stream_single(array $page): string
{
    $remoteReactions = bms_activitypub_post_reactions_view_data($page);
    if ($remoteReactions && headers_sent() && PHP_SAPI !== 'cli') {
        $remoteReactions = [];
    }
    if ($remoteReactions && !headers_sent()) {
        header('Cache-Control: no-store, private, max-age=0');
        header('Pragma: no-cache');
        header('Vary: Cookie', false);
    }

    $siteNameRaw = (string)bms_setting_or_config('site_name');
    $titleRaw = bms_stream_seo_title($page);
    $titlePlain = bms_stream_seo_title_is_plain($page);
    $descriptionRaw = bms_stream_seo_description($page);
    $canonical = bms_site_url('stream/' . bms_slugify((string)($page['slug'] ?? '')) . '/');
    $publishedRaw = bms_stream_public_datetime_value($page);
    $publishedIso = bms_stream_public_datetime_iso($page);
    $publishedMeta = '';
    if ($publishedRaw !== '') {
        $publishedMeta = '<meta property="article:published_time" content="' . htmlspecialchars($publishedIso, ENT_QUOTES, 'UTF-8') . '">';
    }
    $authorUser = bms_author_for_stream_page($page);
    if (!bms_static_site_export_rendering()
        && (int)($authorUser['id'] ?? 0) > 0
        && (string)($authorUser['profile_visibility'] ?? 'public') === 'public') {
        $authorProfileUrl = bms_public_profile_url_for_user($authorUser);
        $authorProfileAbsolute = bms_site_absolute_url($authorProfileUrl);
        if ($authorProfileAbsolute !== '') {
            $publishedMeta .= '<meta property="article:author" content="' . htmlspecialchars($authorProfileAbsolute, ENT_QUOTES, 'UTF-8') . '">';
        }
    }
    $imageUrl = (string)bms_content_with_media_names($page, static fn(): string => bms_stream_media_absolute_url($page));
    $imageMime = $imageUrl !== '' ? bms_stream_media_mime_from_url((string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? '')) : '';
    // A post without a featured image shows the Site identity share image.
    $imageMeta = bms_public_share_image_tags($imageUrl !== '' && str_starts_with($imageMime, 'image/') ? ['url' => $imageUrl] : []);
    $robotsDirective = bms_stream_robots_directive($page);
    $robotsMeta = $robotsDirective !== '' ? '<meta name="robots" content="' . htmlspecialchars($robotsDirective, ENT_QUOTES, 'UTF-8') . '">' : '';

    $previewMode = bms_public_preview_mode();
    // The message of an action taken on this page, such as Pin, shows here.
    $notices = $previewMode ? '' : bms_render_public_flash_notices();

    $view = [
        'site_name' => $siteNameRaw,
        'title' => $titleRaw,
        'seo_title_primary' => bms_seo_strip_site_title($titleRaw, $siteNameRaw, $titlePlain),
        'seo_title_plain' => $titlePlain,
        'description' => $descriptionRaw,
        'canonical' => $canonical,
        'published_meta' => $publishedMeta,
        'image_meta' => $imageMeta,
        'robots_meta' => $robotsMeta,
        'style_url' => bms_asset_url('assets/style.css'),
        'script_url' => bms_asset_url('assets/stream.js'),
        'theme_stylesheet_links' => bms_public_theme_stylesheet_links(),
        'favicon_tags' => bms_site_favicon_tags(),
        'theme_script_tags' => bms_public_theme_script_tags(),
        // A preview keeps the live page's classes; bms_public_theme_class()
        // adds the preview classes to them.
        'body_class' => bms_public_theme_class('stream-single'),
        'preview_mode' => $previewMode,
        'header_html' => bms_render_public_header($previewMode ? 'preview' : 'stream-single', null, $previewMode ? null : bms_stream_relative_directory_for_post($page) . '/'),
        'footer_html' => bms_render_public_footer($previewMode ? null : bms_stream_relative_directory_for_post($page) . '/'),
        'notices_html' => $notices,
        'card_html' => bms_render_stream_card($page, true),
        'remote_reactions' => $remoteReactions,
        'comments_html' => bms_static_site_export_rendering() ? '' : bms_render_comments_mount($page),
        'page' => $page,
    ];

    return bms_render_public_theme_template('single', $view);
}

function bms_render_public_content_page(array $page): string
{
    if (bms_normalize_content_type((string)($page['content_type'] ?? $page['post_type'] ?? 'stream')) === 'page') {
        require_once __DIR__ . '/pages.php';
        return bms_render_page($page);
    }
    return bms_render_stream_single($page);
}




/**
 * One page of public search results. The database matches the text and
 * returns only the posts of the page, with COUNT(*) for the total; see
 * bms_stream_search_sql(). Results keep the Stream order and page with the
 * archive's posts-per-page setting and Load More.
 */
/**
 * The search page, with the results for $query when it is not empty. With
 * $limited, the search does not run: the page asks the visitor to wait a
 * moment and search again, with $query still in the search field.
 */
function bms_render_stream_search(string $query = '', int $pageNumber = 1, bool $limited = false): string
{
    $siteNameRaw = (string)bms_setting_or_config('site_name');
    $query = trim($query);
    $limited = $limited && $query !== '';
    $searching = $query !== '' && !$limited;
    $results = ['total' => 0, 'page' => 1, 'total_pages' => 1, 'pages' => []];
    if ($searching) {
        $results = bms_stream_query_paged(['statuses' => ['published'], 'search' => $query], bms_stream_posts_per_page(), $pageNumber, bms_stream_request_after());
    }
    $matches = $results['pages'];
    $pageNumber = $results['page'];
    $items = $searching ? bms_render_stream_cards($matches) : '';
    if ($limited) {
        $items = bms_render_public_theme_template('empty', [
            'include_composer' => false,
            'context' => 'search_limited',
            'title' => 'Too many searches right now.',
            'message' => 'Wait a moment, then search again.',
        ]);
    } elseif ($searching && $items === '') {
        $items = bms_render_public_theme_template('empty', [
            'include_composer' => false,
            'context' => 'search',
            'title' => 'No matching stream posts.',
            'message' => 'Try a different search term.',
        ]);
    }
    $pagination = $searching && $results['total_pages'] > 1
        ? bms_render_public_theme_template('pagination', bms_search_pagination_view_data($query, $pageNumber, $results['total_pages'], bms_stream_after_text($matches)))
        : '';

    $titleText = $searching ? 'Search results for ' . $query . ($pageNumber > 1 ? ', Page ' . $pageNumber : '') . ' | ' . $siteNameRaw : 'Search | ' . $siteNameRaw;
    $view = [
        'site_name' => $siteNameRaw,
        'title' => $titleText,
        'description' => 'Search stream posts from ' . $siteNameRaw . '.',
        'canonical' => bms_site_url('search.php' . ($query !== '' ? '?q=' . rawurlencode($query) . ($pageNumber > 1 ? '&page=' . $pageNumber : '') : '')),
        'image_meta' => bms_public_share_image_tags(),
        'style_url' => bms_asset_url('assets/style.css'),
        'script_url' => bms_asset_url('assets/stream.js'),
        'theme_stylesheet_links' => bms_public_theme_stylesheet_links(),
        'favicon_tags' => bms_site_favicon_tags(),
        'theme_script_tags' => bms_public_theme_script_tags(),
        'body_class' => bms_public_theme_class('search-page'),
        'header_html' => bms_render_public_header('search', null, 'search.php'),
        'footer_html' => bms_render_public_footer('search.php'),
        // The message of an action taken on a result, such as Pin, shows here.
        'notices_html' => bms_render_public_flash_notices(),
        'query' => $query,
        // True when the search did not run because of the search rate limit:
        // items_html then asks the visitor to wait a moment.
        'search_limited' => $limited,
        'items_html' => $items,
        // The results on this page; result_count counts every match.
        'results' => $matches,
        'result_count' => $results['total'],
        'page_number' => $pageNumber,
        'total_pages' => $results['total_pages'],
        'pagination_html' => $pagination,
        'search_url' => bms_url_path('search.php'),
    ];
    if ($query !== '') {
        // Search results are not for search engines to index; their links
        // may still be followed. The search page without a query is left
        // as it was.
        $view['robots_meta'] = '<meta name="robots" content="noindex,follow">';
    }
    if ($limited) {
        // The page's title names the search page, not results it has none of.
        $view['seo_title_primary'] = 'Search';
    }

    return bms_render_public_theme_template('search', $view);
}

/**
 * The page a visitor sees for a Stream post or Page that is not published:
 * the theme's layout, with the site's header, menu and footer, around the
 * not-found notice, as a missing Profile has. The notice's heading is the
 * page's main heading. The caller answers with HTTP 404.
 */
function bms_render_public_not_found(string $context, string $title, string $message): string
{
    return bms_render_public_notice_page('not-found', $title, $message, [
        'robots_meta' => '<meta name="robots" content="noindex,nofollow">',
    ], $context);
}

/**
 * A page that is one notice, inside the theme's layout with the site's
 * header, menu and footer: for a missing post ('not-found'), or a page that
 * can't be made ('unavailable', bms_answer_public_route()), whose header
 * names no number of posts. $noticeContext is the context the theme's
 * notice gets, when it is another than the page's.
 */
function bms_render_public_notice_page(string $context, string $title, string $message, array $extra = [], string $noticeContext = ''): string
{
    $siteNameRaw = (string)bms_setting_or_config('site_name');
    $pageTitle = rtrim($title, '.');
    $view = $extra + [
        'site_name' => $siteNameRaw,
        'title' => $pageTitle,
        'page_title' => $pageTitle,
        'style_url' => bms_asset_url('assets/style.css'),
        'script_url' => bms_asset_url('assets/stream.js'),
        'theme_stylesheet_links' => bms_public_theme_stylesheet_links(),
        'favicon_tags' => bms_site_favicon_tags(),
        'theme_script_tags' => bms_public_theme_script_tags(),
        'body_class' => bms_public_theme_class($context),
        'header_html' => bms_render_public_header($context),
        'footer_html' => bms_render_public_footer(),
        'home_url' => bms_url_path(),
        'content_html' => (string)bms_render_public_theme_template('empty', [
            'context' => $noticeContext !== '' ? $noticeContext : $context,
            'title' => $title,
            'message' => $message,
            'heading_level' => 1,
        ]),
    ];

    return (string)bms_render_public_theme_template('layout', $view);
}

/**
 * The archive's pagination for page $pageNumber of the results for $query:
 * Load More fetches search.php?q=...&page=N, with the page's last post
 * ($after), and without JavaScript the link opens that page.
 */
function bms_search_pagination_view_data(string $query, int $pageNumber, int $totalPages, string $after = ''): array
{
    $data = bms_stream_pagination_view_data($pageNumber, $totalPages, 'search');
    $olderUrl = $data['has_older'] ? bms_url_path('search.php?q=' . rawurlencode($query) . '&page=' . ($data['page_number'] + 1)) : '';
    return array_replace($data, [
        'older_url' => $olderUrl,
        'older_ajax_url' => $olderUrl . ($olderUrl !== '' && $after !== '' ? '&after=' . $after : ''),
        'older_canonical_url' => $olderUrl,
        'navigation_label' => 'Search results pagination',
    ]);
}

/** The results page a search request asks for, from ?page=N. */
function bms_search_request_page_number(): int
{
    $page = $_GET['page'] ?? '1';
    return is_string($page) && preg_match('/^[0-9]{1,9}$/D', $page) === 1 ? max(1, (int)$page) : 1;
}

function bms_xml_escape(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8');
}

/**
 * $xml without the characters XML 1.0 does not allow: the control
 * characters other than tab, line feed and carriage return, and U+FFFE and
 * U+FFFF. A feed reader refuses a whole feed that holds one, even inside
 * CDATA. A byte that is not UTF-8 is replaced first.
 */
function bms_xml_allowed_text(string $xml): string
{
    if (!mb_check_encoding($xml, 'UTF-8')) {
        $xml = mb_scrub($xml, 'UTF-8');
    }
    return (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]+/u', '', $xml);
}

function bms_rss_date(string|int $raw): string
{
    $time = is_int($raw) ? $raw : strtotime($raw);
    return date(DATE_RSS, $time !== false ? $time : time());
}

/**
 * $value as a CDATA section. Characters XML 1.0 does not allow are left out
 * of the value first (bms_xml_allowed_text()), so none that is left out can
 * join a "]]" and a ">" into an end of the section; then each "]]>" in the
 * value is split across two sections.
 */
function bms_cdata(string $value): string
{
    return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', bms_xml_allowed_text($value)) . ']]>';
}

/** How many posts a feed lists: the posts-per-page setting, from 20 to 50. */
function bms_rss_feed_item_count(): int
{
    return max(20, min(50, bms_stream_posts_per_page()));
}

/**
 * A feed of the latest published Stream Posts, read from the database in
 * the stored Stream order.
 */
function bms_render_rss_feed_from_database(string $feedType = 'stream'): string
{
    $items = bms_stream_query_page(['statuses' => ['published']], bms_rss_feed_item_count())['pages'];
    return bms_render_rss_feed_items($items, $feedType);
}

/**
 * The photos of the Stream Post $page as its feed item has them after the
 * text, with their descriptions, as the post's page shows them
 * (bms_stream_media_view_data()). A video, a sound or a file is a link, by
 * its description, by the name a person gave it, or by what it is.
 */
function bms_rss_item_media_html(array $page): string
{
    $view = bms_stream_media_view_data($page);
    if ($view === null) {
        return '';
    }
    // The library writes a file's path as it is, a space as a space.
    $spaces = static fn(string $html): string => preg_replace_callback('/(?<= )(?:src|href)="[^"]*"/', static fn(array $match): string => str_replace(' ', '%20', $match[0]), $html, 1) ?? $html;
    if ($view['type'] === 'gallery' || $view['type'] === 'image') {
        return implode('', array_map(static fn(array $photo): string => "\n<p>" . $spaces('<img ' . $photo['image_attributes'] . '>') . '</p>', $view['items'] ?: [$view]));
    }
    $name = $view['alt'] ?: $view['label'];
    if ($view['alt'] === '' && bms_stream_stored_name_words((string)$view['label']) !== '') {
        $kind = ['video' => 'Video', 'audio' => 'Audio'][strstr((string)$view['mime'], '/', true)] ?? 'File';
        $name = $kind . ' (' . strtoupper(pathinfo((string)$view['label'], PATHINFO_EXTENSION)) . ')';
    }
    return "\n<p>" . $spaces('<a href="' . htmlspecialchars((string)$view['url'], ENT_QUOTES, 'UTF-8') . '">') . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</a></p>';
}

/** The feed document for $items, already sorted and limited. */
function bms_render_rss_feed_items(array $items, string $feedType = 'stream'): string
{
    $siteName = (string)bms_setting_or_config('site_name');
    $tagline = (string)bms_setting_or_config('site_tagline');
    $feedTitle = $siteName . ' Stream';
    $feedDescription = bms_site_identity_plain_text($tagline) !== '' ? bms_site_identity_plain_text($tagline) : 'Short-form updates from ' . $siteName . '.';
    $feedLink = $feedType === 'root' ? bms_site_url() : bms_site_url('stream/');
    $selfLink = $feedType === 'root' ? bms_site_url('feed.xml') : bms_site_url('stream/feed.xml');

    $xmlItems = '';
    $newest = null;
    foreach ($items as $page) {
        $title = bms_stream_seo_title($page);
        if ($title === '') {
            $title = 'Stream Post';
        }
        $link = bms_site_url(trim(bms_stream_relative_directory_for_post($page), '/') . '/');
        $publishedTime = bms_stream_public_datetime_timestamp($page) ?? time();
        $newest = max($newest ?? $publishedTime, $publishedTime);
        $description = bms_stream_seo_description($page);
        $bodyHtml = (string)bms_content_with_media_names($page, static function () use ($page, $description): string {
            $text = bms_markdown_to_html((string)($page['body'] ?? '')) ?: '<p>' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '</p>';
            return $text . bms_rss_item_media_html($page);
        });
        // A reader opens the item away from the site, so each address is a full one.
        $bodyHtml = bms_activitypub_absolutize_html($bodyHtml, rtrim(bms_site_url(), '/'), true);

        $xmlItems .= '    <item>' . "\n"
            . '      <title>' . bms_xml_escape($title) . '</title>' . "\n"
            . '      <link>' . bms_xml_escape($link) . '</link>' . "\n"
            . '      <guid isPermaLink="true">' . bms_xml_escape($link) . '</guid>' . "\n"
            . '      <pubDate>' . bms_rss_date($publishedTime) . '</pubDate>' . "\n"
            // Feed readers read a description as HTML, and it is plain text,
            // so it is escaped, as the body made from it above is.
            . '      <description>' . bms_cdata(htmlspecialchars($description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</description>' . "\n"
            . '      <content:encoded>' . bms_cdata($bodyHtml) . '</content:encoded>' . "\n"
            . '    </item>' . "\n";
    }

    // Characters XML 1.0 does not allow, such as a pasted control
    // character, are left out (bms_xml_allowed_text()).
    return bms_xml_allowed_text('<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:atom="http://www.w3.org/2005/Atom">' . "\n"
        . '  <channel>' . "\n"
        . '    <title>' . bms_xml_escape($feedTitle) . '</title>' . "\n"
        . '    <link>' . bms_xml_escape($feedLink) . '</link>' . "\n"
        . '    <description>' . bms_xml_escape($feedDescription) . '</description>' . "\n"
        . '    <language>en-us</language>' . "\n"
        // The newest listed item's time, so the feed changes only with its content.
        . ($newest !== null ? '    <lastBuildDate>' . bms_rss_date($newest) . '</lastBuildDate>' . "\n" : '')
        . '    <atom:link href="' . bms_xml_escape($selfLink) . '" rel="self" type="application/rss+xml" />' . "\n"
        . $xmlItems
        . '  </channel>' . "\n"
        . '</rss>' . "\n");
}


/**
 * Move a published Stream Post back to Drafts: the post $page names when it
 * is given (found by its id, Work 65F), or the one with $publishedFilename.
 * The post as it was is kept as a revision.
 */
function bms_unpublish_file(string $publishedFilename, ?array $page = null): array
{
    $page ??= bms_find_database_content_by_markdown_path('published', basename($publishedFilename));
    if (!$page) {
        throw new RuntimeException('Published stream post not found.');
    }
    return bms_move_stream_post($page, 'draft', 'A draft with this slug already exists. Delete or rename the draft first.', true);
}

/**
 * The Stream Post $page was read from, moved to $status ('published' or
 * 'draft') from its held row (bms_change_held_post()): its revision, when
 * $keepRevision is true, its row and its tags are stored together or not at
 * all. $taken is the message when another post has its slug in $status.
 */
function bms_move_stream_post(array $page, string $status, string $taken, bool $keepRevision): array
{
    return bms_change_held_post($page, static function (array $page) use ($status, $taken, $keepRevision): array {
        if ($status === 'published' && bms_document_holds_nothing($page)) {
            throw new RuntimeException('Stream post cannot be empty.');
        }
        $authorId = (int)($page['author_id'] ?? 0) > 0 ? (int)$page['author_id'] : null;
        if ($keepRevision) {
            bms_record_revision_from_page($page, 'published', (string)$page['filename'], $authorId, true);
        }
        return bms_move_post_to_status($page, $status, 'stream', $taken,
            static fn(array $moved, string $filename) => bms_sync_stream_metadata($moved, $status === 'published' ? 'published' : 'drafts', $filename, $authorId));
    });
}

/**
 * $page moved to $status ('published' or 'draft'), with its new filename,
 * after $write($moved, $filename) saved it. $type is 'stream' or 'page'. A
 * post of $type that already has the slug in $status stops the move with
 * the message $taken, before anything is written. A Stream Post moving to
 * published also stops when a scheduled post has its slug, with a message
 * that names that post (bms_stream_slug_blocker()).
 */
function bms_move_post_to_status(array $page, string $status, string $type, string $taken, Closure $write): array
{
    $moved = bms_database_content_page_for_status($page, $status, $type);
    $filename = bms_database_content_filename_for_page($moved);
    if (bms_find_database_content_by_slug_status((string)($moved['slug'] ?? ''), $status, $type)) {
        throw new RuntimeException($taken);
    }
    $holder = $type === 'stream' ? bms_stream_slug_blocker((string)($moved['slug'] ?? ''), $status, (int)($page['post_id'] ?? $page['id'] ?? 0)) : null;
    if ($holder !== null) {
        throw new RuntimeException(bms_stream_slug_blocker_message($holder));
    }
    $write($moved, $filename);
    return $moved + ['filename' => $filename];
}

/**
 * Move a Stream Post to Trash: the post $page names when it is given (found
 * by its id, Work 65F), or the one with $filename in the section of $type.
 * Its Trash record and its row are written from the held row
 * (bms_change_held_post()), together or not at all. The row gives up the
 * post's address, and the Trash record keeps it (bms_slug_in_trash()). With
 * $expectedHash, the hash of the post's document a page was opened with, a
 * post that has changed since is not moved (BmsStreamPostChanged).
 */
function bms_delete_content_file(string $type, string $filename, ?array $page = null, string $expectedHash = ''): array
{
    if ($page !== null) {
        $type = (string)($page['status'] ?? 'draft');
    }
    $section = $type === 'published' ? 'published' : ($type === 'scheduled' ? 'scheduled' : 'drafts');
    $page ??= bms_find_database_content_by_markdown_path($section, basename($filename));
    if (!$page) {
        throw new RuntimeException('Content record not found.');
    }
    if ((int)($page['post_id'] ?? $page['id'] ?? 0) < 1) {
        throw new RuntimeException('The post identity could not be preserved in Trash.');
    }
    return bms_content_transaction(static function () use ($page, $expectedHash): array {
        $before = bms_hold_post($page);
        $page = bms_database_row_to_content_page($before);
        if ($expectedHash !== '' && !hash_equals(hash('sha256', (string)$page['raw']), $expectedHash)) {
            throw new BmsStreamPostChanged('This post changed after the page loaded. Reload the stream before moving it to Trash.');
        }
        $postId = (int)$page['post_id'];
        $originalStatus = (string)$page['status'];
        $trashFilename = date('Ymd-His') . '-' . $originalStatus . '-' . $page['filename'];
        $pdo = bms_db();
        bms_record_trashed_content($page, $originalStatus, (string)$page['filename'], $trashFilename);
        // A post moved to Trash before rows gave up their address can still
        // hold this one. It gives it up now.
        $holder = $pdo->prepare('SELECT id, slug FROM ' . bms_table('posts') . " WHERE post_type = 'stream' AND status = 'trash' AND slug = :slug FOR UPDATE");
        $holder->execute(['slug' => (string)$before['slug']]);
        $setAside = $pdo->prepare('UPDATE ' . bms_table('posts') . ' SET slug = :slug WHERE id = :id');
        foreach ($holder->fetchAll() as $held) {
            $setAside->execute(['slug' => bms_slug_in_trash((string)$held['slug'], (int)$held['id']), 'id' => (int)$held['id']]);
        }
        $update = $pdo->prepare("UPDATE " . bms_table('posts') . " SET status = 'trash', slug = :slug, markdown_path = :markdown_path, html_path = NULL, scheduled_at = NULL, is_pinned = 0, pinned_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id AND post_type = 'stream'");
        $update->execute(['slug' => bms_slug_in_trash((string)$before['slug'], $postId), 'markdown_path' => 'content/trash/' . $trashFilename, 'id' => $postId]);
        if ($update->rowCount() < 1) {
            throw new RuntimeException('The post could not be moved to Trash without changing its identity.');
        }
        bms_stream_sort_key_refresh($postId);
        $select = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $select->execute(['id' => $postId]);
        $after = $select->fetch();
        bms_dispatch_publication_transition($before, is_array($after) ? $after : null, ['source' => 'trash']);
        return $page;
    });
}

/**
 * Publish a draft or scheduled Stream Post: the post $page names when it is
 * given (found by its id, Work 65F), or the one with $draftFilename.
 */
function bms_publish_file(string $draftFilename, ?array $page = null): array
{
    $filename = basename($draftFilename);
    $page ??= bms_find_database_content_by_markdown_path('drafts', $filename) ?? bms_find_database_content_by_markdown_path('scheduled', $filename);
    if (!$page) {
        throw new RuntimeException('Draft or scheduled post not found.');
    }
    return bms_move_stream_post($page, 'published', 'A published stream post already uses this slug.', false);
}
