<?php

/**
 * The site's time zone, and dates: stored in UTC, entered and shown in the
 * site's time zone. functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

function bms_site_timezone_name(): string
{
    $timezone = trim((string)bms_setting_or_config('timezone'));
    if ($timezone === '') {
        $timezone = 'UTC';
    }
    try {
        new DateTimeZone($timezone);
        return $timezone;
    } catch (Throwable $e) {
        return 'UTC';
    }
}

/**
 * The time zone the site is set to, when this server's PHP doesn't know it,
 * such as one renamed since on a server with a newer list, or ''. The site
 * runs on UTC then (bms_site_timezone_name()).
 */
function bms_unknown_site_timezone(): string
{
    $timezone = trim((string)bms_setting_or_config('timezone'));
    try {
        new DateTimeZone($timezone !== '' ? $timezone : 'UTC');
        return '';
    } catch (Throwable $e) {
        return $timezone;
    }
}

/** What System Check and General say of the time zone $timezone this server's PHP doesn't know. */
function bms_unknown_timezone_text(string $timezone): string
{
    return 'The site’s time zone is ' . $timezone . ', which this server’s PHP doesn’t know. The site runs on UTC until you choose another.';
}

/**
 * Make PHP's runtime clock match the persisted site timezone.
 *
 * The database remains on UTC for canonical timestamps. This only controls
 * local authoring defaults and legacy date()/strtotime() call sites.
 */
function bms_apply_site_timezone(?string $timezone = null): string
{
    $timezone = trim($timezone ?? bms_site_timezone_name());
    if ($timezone === '') {
        $timezone = 'UTC';
    }
    try {
        new DateTimeZone($timezone);
    } catch (Throwable $e) {
        $timezone = 'UTC';
    }
    date_default_timezone_set($timezone);
    return $timezone;
}

/**
 * Timestamp storage changed in v0.5.23. Earlier published_at values were
 * written as site-local clock values, while v0.5.23+ values are canonical UTC.
 * The one-time migration records the upgrade boundary without rewriting posts.
 */
function bms_stream_published_at_utc_cutover(): string
{
    $value = trim((string)bms_setting_or_config('stream_published_at_utc_cutover', '1970-01-01 00:00:00'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
        return '1970-01-01 00:00:00';
    }
    try {
        return (new DateTimeImmutable($value, bms_utc_timezone()))->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return '1970-01-01 00:00:00';
    }
}

function bms_stream_published_at_is_utc(array $page): bool
{
    $publishedAt = trim((string)($page['published_at'] ?? ''));
    if ($publishedAt === '') {
        return false;
    }
    try {
        $published = new DateTimeImmutable($publishedAt, bms_utc_timezone());
        $cutover = new DateTimeImmutable(bms_stream_published_at_utc_cutover(), bms_utc_timezone());
        return $published->getTimestamp() >= $cutover->getTimestamp();
    } catch (Throwable $e) {
        // Preserve the historical local-time behavior for malformed legacy values.
        return false;
    }
}

function bms_site_timezone(): DateTimeZone
{
    return new DateTimeZone(bms_site_timezone_name());
}

function bms_utc_timezone(): DateTimeZone
{
    return new DateTimeZone('UTC');
}

function bms_scheduled_input_to_utc(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $value = str_replace('T', ' ', $value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?$/', $value)) {
        throw new RuntimeException('Enter a valid schedule date and time.');
    }
    try {
        $local = new DateTimeImmutable($value, bms_site_timezone());
    } catch (Throwable $e) {
        throw new RuntimeException('Enter a valid schedule date and time.');
    }
    $utc = $local->setTimezone(bms_utc_timezone());
    if ($utc->getTimestamp() <= time() + 60) {
        throw new RuntimeException('Scheduled time must be in the future.');
    }
    return $utc->format('Y-m-d H:i:s');
}

/**
 * bms_scheduled_input_to_utc() for a post scheduled for $storedUtc, which
 * the field showed to the minute: when the field names the same minute,
 * the stored time, seconds and all, is kept. A time the Remote API stored
 * with seconds is not moved to the start of its minute by a save that
 * leaves the field as it was. Neither is a time in the hour the clocks
 * repeat when daylight saving time ends, which the field shows as it shows
 * the hour before it: a field left as it showed the stored time keeps it,
 * still only while that minute is in the future.
 */
function bms_scheduled_input_to_utc_keeping(string $value, string $storedUtc): ?string
{
    $storedUtc = trim($storedUtc);
    $stored = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $storedUtc) === 1;
    $shown = $stored ? bms_utc_to_scheduled_input($storedUtc) : '';
    if ($shown !== '' && str_replace(' ', 'T', trim($value)) === $shown) {
        try {
            $kept = (new DateTimeImmutable(substr($storedUtc, 0, 16) . ':00', bms_utc_timezone()))->getTimestamp();
        } catch (Throwable $e) {
            $kept = 0;
        }
        if ($kept <= time() + 60) {
            throw new RuntimeException('Scheduled time must be in the future.');
        }
        return $storedUtc;
    }
    $utc = bms_scheduled_input_to_utc($value);
    if ($utc !== null && $stored && substr($utc, 0, 16) === substr($storedUtc, 0, 16)) {
        return $storedUtc;
    }
    return $utc;
}

function bms_utc_to_scheduled_input(string $utc): string
{
    $utc = trim($utc);
    if ($utc === '' || $utc === '0000-00-00 00:00:00') {
        return '';
    }
    try {
        $date = new DateTimeImmutable($utc, bms_utc_timezone());
        return $date->setTimezone(bms_site_timezone())->format('Y-m-d\TH:i');
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * A stored time, shown in the site's timezone: "Dec 2, 2026 1:30 PM
 * America/Phoenix". Every Admin screen shows stored times through this.
 *
 * The database session is pinned to UTC, so stored times are UTC. A value
 * stored on the site's clock instead, such as an API token's expiry, passes
 * that zone as $storedIn. A value that names its own offset keeps it. An
 * empty or zero time returns ''. A time that cannot be read is returned as
 * stored, followed by the zone it was stored in.
 */
function bms_format_stored_datetime(string $value, ?DateTimeZone $storedIn = null): string
{
    $value = trim($value);
    if ($value === '' || str_starts_with($value, '0000-00-00')) {
        return '';
    }
    $storedIn ??= bms_utc_timezone();
    try {
        $date = new DateTimeImmutable($value, $storedIn);
        return $date->setTimezone(bms_site_timezone())->format('M j, Y g:i A') . ' ' . bms_site_timezone_name();
    } catch (Throwable $e) {
        return $value . ' ' . $storedIn->getName();
    }
}

function bms_format_scheduled_datetime(string $utc): string
{
    return bms_format_stored_datetime($utc);
}
