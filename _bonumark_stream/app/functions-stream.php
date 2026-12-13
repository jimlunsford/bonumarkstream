<?php

/**
 * The Stream's settings, which posts it shows and in what order, and the
 * editor's settings. functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

function bms_normalize_content_type(string $type): string
{
    $type = strtolower(trim($type));
    if ($type === 'page') {
        return 'page';
    }
    // Legacy content-type values are tolerated and treated as stream posts.
    return 'stream';
}

function bms_homepage_mode(): string
{
    return 'stream';
}

function bms_stream_show_dates(): bool
{
    return (string)bms_setting_or_config('stream_show_dates') === '1';
}

function bms_stream_index_policy(): string
{
    $policy = (string)bms_setting_or_config('stream_index_policy');
    return in_array($policy, ['all', 'smart', 'noindex'], true) ? $policy : 'smart';
}

function bms_stream_posts_per_page(): int
{
    $count = (int)bms_setting_or_config('stream_posts_per_page');
    if ($count < 1) {
        return 1;
    }
    if ($count > 100) {
        return 100;
    }
    return $count;
}

function bms_is_stream_post(array $page): bool
{
    return bms_normalize_content_type((string)($page['content_type'] ?? $page['post_type'] ?? 'stream')) === 'stream';
}

function bms_filter_stream_posts(array $pages): array
{
    return array_values(array_filter($pages, 'bms_is_stream_post'));
}

/** Reply placement is independent of publication/federation eligibility. */
function bms_filter_main_stream_posts(array $pages): array
{
    $pages = bms_filter_stream_posts($pages);
    if (!$pages || !bms_is_installed() || !function_exists('bms_db')
        || !bms_database_table_exists(bms_db(), bms_table('activitypub_reply_targets'))) {
        return $pages;
    }
    $replyIds = array_fill_keys(array_map('intval', bms_db()->query('SELECT post_id FROM ' . bms_table('activitypub_reply_targets'))->fetchAll(PDO::FETCH_COLUMN)), true);
    return array_values(array_filter($pages, static fn(array $page): bool => !isset($replyIds[(int)($page['post_id'] ?? $page['id'] ?? 0)])));
}

/**
 * $value as a Unix time, read in $timezone (PHP's default zone when null)
 * unless it names its own offset; null when $value is '' or not a date.
 */
function bms_parse_timestamp(string $value, ?DateTimeZone $timezone = null): ?int
{
    if ($value === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($value, $timezone))->getTimestamp();
    } catch (Throwable $e) {
        return null;
    }
}

function bms_datetime_sort_timestamp(string $raw, ?DateTimeZone $timezone = null): int
{
    $raw = trim($raw);
    return bms_parse_timestamp($raw, $timezone) ?? (int)strtotime($raw);
}

function bms_stream_sort_timestamp(array $page): int
{
    $status = (string)($page['content_status'] ?? $page['status'] ?? '');
    $scheduledAt = trim((string)($page['scheduled_at'] ?? ($page['front_matter']['scheduled_at'] ?? '')));
    $publishedAt = trim((string)($page['published_at'] ?? ''));

    if (($status === 'scheduled' || $status === 'published') && $scheduledAt !== '') {
        return bms_datetime_sort_timestamp($scheduledAt, bms_utc_timezone());
    }

    if ($status === 'published' && $publishedAt !== '') {
        return bms_datetime_sort_timestamp(
            $publishedAt,
            bms_stream_published_at_is_utc($page) ? bms_utc_timezone() : bms_site_timezone()
        );
    }

    $raw = trim((string)($page['stream_created_at'] ?? $page['front_matter']['stream_created_at'] ?? ''));
    if ($raw === '') {
        $raw = $publishedAt !== '' ? $publishedAt : (string)($page['date'] ?? '');
    }
    return bms_datetime_sort_timestamp($raw);
}

function bms_sort_stream_posts(array $pages): array
{
    usort($pages, function (array $a, array $b): int {
        $aTime = bms_stream_sort_timestamp($a);
        $bTime = bms_stream_sort_timestamp($b);
        if ($aTime !== $bTime) {
            return $bTime <=> $aTime;
        }
        return strcmp((string)($b['filename'] ?? ''), (string)($a['filename'] ?? ''));
    });
    return $pages;
}

function bms_stream_preview_text(array $page, int $limit = 90): string
{
    $body = bms_stream_clean_text_for_seo((string)($page['body'] ?? ''));
    if ($body === '') {
        return trim((string)($page['description'] ?? '')) ?: 'Media post';
    }
    return bms_stream_limit_text($body, $limit, '…');
}

function bms_stream_admin_title_from_body(string $body, string $createdAt = '', string $featuredMedia = '', array $media = []): string
{
    return bms_stream_generated_post_title($body, $createdAt, $featuredMedia, $media, 70);
}

function bms_autosave_enabled(): bool
{
    return (string)bms_setting_or_config('autosave_enabled', '1') === '1';
}

function bms_default_editor_mode(): string
{
    $mode = (string)bms_setting_or_config('default_editor_mode', 'visual');
    return in_array($mode, ['visual', 'markdown'], true) ? $mode : 'visual';
}
