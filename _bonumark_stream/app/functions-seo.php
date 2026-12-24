<?php

/**
 * The titles search engines see, and the search engine data of a public
 * page. functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

function bms_seo_clean_title(string $title): string
{
    $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $title = trim(bms_html_strip_tags(bms_html_block_spaces($title)));
    $title = preg_replace('/\s+/u', ' ', $title) ?? $title;
    return trim($title);
}

function bms_seo_site_title(): string
{
    $siteTitle = bms_seo_clean_title((string)bms_setting_or_config('site_name'));
    return $siteTitle !== '' ? $siteTitle : 'Bonumark Stream';
}

function bms_seo_site_tagline(): string
{
    return bms_seo_clean_title(bms_site_identity_plain_text((string)bms_setting_or_config('site_tagline')));
}

function bms_seo_title_lower(string $title): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($title, 'UTF-8') : strtolower($title);
}

/**
 * $title without the site title before or after it. A $plain title, such as
 * one made from a Stream Post's text, keeps its text as it is: cleaning it
 * would take out tag-like text a code span kept, such as "<div>". Any other
 * title has its tags taken out and its entities decoded.
 */
function bms_seo_strip_site_title(string $title, ?string $siteTitle = null, bool $plain = false): string
{
    $title = $plain ? trim(preg_replace('/\s+/u', ' ', $title) ?? $title) : bms_seo_clean_title($title);
    $siteTitle = bms_seo_clean_title($siteTitle ?? bms_seo_site_title());
    if ($title === '' || $siteTitle === '') {
        return $title;
    }

    $separators = [' | ', ' - ', ' – ', ' — ', ' · ', ' • ', ': '];
    $changed = true;
    while ($changed && $title !== '') {
        $changed = false;
        foreach ($separators as $separator) {
            $suffix = $separator . $siteTitle;
            $prefix = $siteTitle . $separator;
            $titleLower = bms_seo_title_lower($title);
            $suffixLower = bms_seo_title_lower($suffix);
            $prefixLower = bms_seo_title_lower($prefix);

            if (str_ends_with($titleLower, $suffixLower)) {
                $title = trim((string)(function_exists('mb_substr') ? mb_substr($title, 0, -1 * (function_exists('mb_strlen') ? mb_strlen($suffix, 'UTF-8') : strlen($suffix)), 'UTF-8') : substr($title, 0, -1 * strlen($suffix))));
                $changed = true;
                break;
            }
            if (str_starts_with($titleLower, $prefixLower)) {
                $title = trim((string)(function_exists('mb_substr') ? mb_substr($title, (function_exists('mb_strlen') ? mb_strlen($prefix, 'UTF-8') : strlen($prefix)), null, 'UTF-8') : substr($title, strlen($prefix))));
                $changed = true;
                break;
            }
        }
    }

    return bms_seo_title_lower($title) === bms_seo_title_lower($siteTitle) ? '' : $title;
}

function bms_seo_join_title_parts(array $parts, int $limit = 70): string
{
    $clean = [];
    foreach ($parts as $part) {
        $part = bms_seo_clean_title((string)$part);
        if ($part !== '') {
            $clean[] = $part;
        }
    }
    if (!$clean) {
        return '';
    }

    $title = implode(' | ', $clean);
    return bms_stream_limit_text($title, $limit, '…');
}

/** The document title for $primaryTitle; $plain as bms_seo_strip_site_title() reads it. */
function bms_seo_document_title(string $primaryTitle = '', int $limit = 70, bool $plain = false): string
{
    $siteTitle = bms_seo_site_title();
    $primaryTitle = bms_seo_strip_site_title($primaryTitle, $siteTitle, $plain);

    if ($primaryTitle === '') {
        return bms_stream_limit_text($siteTitle, $limit, '…');
    }

    $separator = ' | ';
    $siteLength = function_exists('mb_strlen') ? mb_strlen($siteTitle, 'UTF-8') : strlen($siteTitle);
    $separatorLength = function_exists('mb_strlen') ? mb_strlen($separator, 'UTF-8') : strlen($separator);
    $availableForPrimary = $limit - $siteLength - $separatorLength;

    if ($siteTitle !== '' && $availableForPrimary >= 18) {
        return bms_stream_limit_text($primaryTitle, $availableForPrimary, '…') . $separator . $siteTitle;
    }

    return bms_stream_limit_text($primaryTitle, $limit, '…');
}

function bms_seo_home_title(int $limit = 70): string
{
    $siteTitle = bms_seo_site_title();
    $tagline = bms_seo_strip_site_title(bms_seo_site_tagline(), $siteTitle);

    if ($tagline === '') {
        return bms_stream_limit_text($siteTitle, $limit, '…');
    }

    $separator = ' | ';
    $siteLength = function_exists('mb_strlen') ? mb_strlen($siteTitle, 'UTF-8') : strlen($siteTitle);
    $separatorLength = function_exists('mb_strlen') ? mb_strlen($separator, 'UTF-8') : strlen($separator);
    $availableForTagline = $limit - $siteLength - $separatorLength;

    if ($availableForTagline >= 18) {
        return $siteTitle . $separator . bms_stream_limit_text($tagline, $availableForTagline, '…');
    }

    return bms_stream_limit_text($siteTitle, $limit, '…');
}

function bms_public_seo_view_data(string $template, array $data): array
{
    $template = strtolower(trim($template));

    /*
     * Only complete public documents own document SEO.
     *
     * Fragment templates such as link-preview, card, media, location,
     * composer, comments, pagination, and empty states receive domain data
     * that can legitimately contain a `title` key. Running those fragments
     * through document-title SEO rewrites that domain title and can append
     * the local Bonumark site name. Keep fragment payloads untouched.
     */
    $documentTemplates = ['layout', 'home', 'archive', 'single', 'page', 'profile', 'account', 'search'];
    if (!in_array($template, $documentTemplates, true)) {
        return $data;
    }

    $siteTitle = bms_seo_site_title();
    $primary = '';
    $documentTitle = '';
    $socialTitle = '';

    // seo_title_plain marks a seo_title_primary that is plain text, such as
    // a search title made from a Stream Post's text.
    $plain = !empty($data['seo_title_plain']);
    $providedPrimary = bms_seo_strip_site_title((string)($data['seo_title_primary'] ?? ''), $siteTitle, $plain);

    if ($template === 'home') {
        $documentTitle = bms_seo_home_title();
        $socialTitle = $siteTitle;
        $primary = $siteTitle;
    } elseif ($providedPrimary !== '') {
        $primary = $providedPrimary;
    } elseif ($template === 'archive') {
        $pageNumber = max(1, (int)($data['page_number'] ?? 1));
        $primary = $pageNumber > 1 ? 'Stream, Page ' . $pageNumber : 'Stream';
    } elseif ($template === 'single') {
        $primary = bms_seo_strip_site_title((string)($data['page_title'] ?? $data['title'] ?? 'Stream post'), $siteTitle);
    } elseif ($template === 'page') {
        $primary = bms_seo_strip_site_title((string)($data['page_title'] ?? $data['title'] ?? 'Page'), $siteTitle);
    } elseif ($template === 'search') {
        $query = trim((string)($data['query'] ?? ''));
        $primary = $query !== '' ? 'Search results for ' . $query : 'Search';
    } elseif ($template === 'profile') {
        $primary = bms_seo_strip_site_title((string)($data['display_name'] ?? $data['title'] ?? 'Profile'), $siteTitle);
        if ($primary === '') {
            $primary = 'Profile';
        }
    } elseif ($template === 'account') {
        // The Profile editor, as its heading says; every other account screen.
        $primary = !empty($data['user']) && (string)($data['account_section'] ?? '') === 'profile' ? 'Edit Profile' : 'Account';
    } else {
        $primary = bms_seo_strip_site_title((string)($data['page_title'] ?? $data['title'] ?? ''), $siteTitle);
    }

    if ($documentTitle === '') {
        $documentTitle = bms_seo_document_title($primary, 70, $plain && $primary === $providedPrimary);
    }
    if ($socialTitle === '') {
        $socialTitle = $primary !== '' ? $primary : $documentTitle;
    }

    $data['seo_title_primary'] = $data['seo_title_primary'] ?? $primary;
    $data['seo_document_title'] = $data['seo_document_title'] ?? $documentTitle;
    $data['seo_social_title'] = $data['seo_social_title'] ?? $socialTitle;
    $data['title'] = $data['seo_document_title'];

    return $data;
}
