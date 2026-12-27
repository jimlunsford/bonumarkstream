<?php

/**
 * The public profile page: its search engine and structured data, and its
 * HTML. profiles.php loads this file.
 */

require_once __DIR__ . '/profiles.php';

function bms_profile_metadata_plain_text(string $text, int $limit = 160): string
{
    $text = trim($text);
    if ($text === '') {
        return '';
    }

    return bms_profile_metadata_text_of_html((string)bms_markdown_to_html($text, false), $limit);
}

/** The text of $html on one line, cut to $limit characters. */
function bms_profile_metadata_text_of_html(string $html, int $limit = 160): string
{
    $text = bms_html_strip_tags(bms_html_block_spaces($html));
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if ($text === '') {
        return '';
    }

    return bms_stream_limit_text($text, $limit, '…');
}

/** How many of the file names in a Profile's text its page looks up in the Media Library. */
const BMS_PROFILE_NAME_LOOKUPS = 50;

/**
 * What $render returns for text the account $user wrote on its profile. Text
 * of an account other than the owner's, a Commenter's, finds a Media Library
 * file only by the file's stored name or its /media/ address
 * (bms_media_name_rule()). Of the names in it, each is looked up once, and
 * BMS_PROFILE_NAME_LOOKUPS in all (bms_media_with_lookup_limit()).
 */
function bms_profile_render_text(?array $user, callable $render): mixed
{
    return bms_media_with_lookup_limit(BMS_PROFILE_NAME_LOOKUPS, static function () use ($user, $render): mixed {
        if ($user === null || bms_normalize_role((string)($user['role'] ?? 'commenter')) === 'admin') {
            return $render();
        }
        return bms_media_with_stored_names($render);
    });
}

/** The description of a Profile in its head tags. $aboutHtml is its About as the page shows it, when it has been made. */
function bms_profile_metadata_description(array $user, array $identity, ?string $aboutHtml = null): string
{
    return (string)bms_profile_render_text($user, static fn(): string => bms_profile_metadata_text_description($user, $identity, $aboutHtml));
}

function bms_profile_metadata_text_description(array $user, array $identity, ?string $aboutHtml = null): string
{
    $bio = bms_profile_metadata_plain_text((string)($user['bio'] ?? ''), 160);
    if ($bio !== '') {
        return $bio;
    }

    $about = $aboutHtml !== null ? bms_profile_metadata_text_of_html($aboutHtml, 160) : bms_profile_metadata_plain_text((string)($identity['about_markdown'] ?? ''), 160);
    if ($about !== '') {
        return $about;
    }

    $headline = bms_profile_metadata_plain_text((string)($identity['headline'] ?? ''), 160);
    if ($headline !== '') {
        return $headline;
    }

    $name = trim((string)($user['display_name'] ?? $user['username'] ?? ''));
    return $name !== '' ? 'Public profile for ' . $name . '.' : '';
}

function bms_profile_metadata_same_as(array $user, array $links): array
{
    $urls = [];
    $candidates = [(string)($user['website'] ?? '')];
    foreach ($links as $link) {
        if (is_array($link)) {
            $candidates[] = (string)($link['url'] ?? '');
        }
    }

    foreach ($candidates as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === '' || preg_match('#^https?://#i', $candidate) !== 1) {
            continue;
        }
        $key = strtolower($candidate);
        if (!isset($urls[$key])) {
            $urls[$key] = $candidate;
        }
    }
    return array_values($urls);
}

function bms_profile_structured_metadata(array $user, array $identity, array $links, array $interests, string $canonical, string $description, string $avatarUrl): array
{
    $name = trim((string)($user['display_name'] ?? $user['username'] ?? ''));
    $username = trim((string)($user['username'] ?? ''));
    if ($name === '' || $canonical === '') {
        return [];
    }

    $person = [
        '@type' => 'Person',
        '@id' => $canonical . '#person',
        'name' => $name,
        'url' => $canonical,
    ];
    if ($username !== '') {
        $person['alternateName'] = '@' . $username;
    }
    if ($description !== '') {
        $person['description'] = $description;
    }
    if ($avatarUrl !== '') {
        $person['image'] = $avatarUrl;
    }

    $sameAs = bms_profile_metadata_same_as($user, $links);
    if ($sameAs) {
        $person['sameAs'] = $sameAs;
    }
    if ($interests) {
        $person['knowsAbout'] = array_values($interests);
    }

    return [
        '@context' => 'https://schema.org',
        '@type' => 'ProfilePage',
        '@id' => $canonical,
        'url' => $canonical,
        'name' => $name,
        'description' => $description,
        'mainEntity' => $person,
    ];
}

/**
 * The head tags' data of a Profile. Its link preview image is its cover;
 * without one, the Site identity share image ($shareImage, as
 * bms_site_share_image() gives it); without that, its picture. $description
 * is bms_profile_metadata_description()'s.
 */
function bms_profile_metadata_payload(?array $user, array $identity, array $links, array $interests, string $canonical, string $description, string $coverUrl = '', array $shareImage = []): array
{
    if (!$user) {
        return [
            'og_type' => 'website',
            'robots' => 'noindex,nofollow',
            'structured_data' => [],
        ];
    }

    $name = trim((string)($user['display_name'] ?? $user['username'] ?? ''));
    $username = trim((string)($user['username'] ?? ''));
    $visibility = (string)($user['profile_visibility'] ?? 'public') === 'private' ? 'private' : 'public';
    $avatarUrl = bms_site_absolute_url(bms_user_avatar_url($user, 192, true));
    $coverAbsolute = bms_site_absolute_url($coverUrl);
    $shareUrl = trim((string)($shareImage['url'] ?? ''));
    if ($coverAbsolute !== '') {
        [$imageUrl, $imageAlt, $twitterCard] = [$coverAbsolute, $name . ' profile cover', 'summary_large_image'];
    } elseif ($shareUrl !== '') {
        [$imageUrl, $imageAlt, $twitterCard] = [$shareUrl, trim((string)($shareImage['alt'] ?? '')), 'summary_large_image'];
    } else {
        [$imageUrl, $imageAlt, $twitterCard] = [$avatarUrl, $avatarUrl !== '' ? $name . ' profile picture' : '', 'summary'];
    }

    return [
        'og_type' => 'profile',
        'username' => $username,
        'author_name' => $name,
        'description' => $description,
        'canonical' => $canonical,
        'image_url' => $imageUrl,
        'image_alt' => $imageAlt,
        'twitter_card' => $twitterCard,
        'robots' => $visibility === 'private' ? 'noindex,nofollow' : '',
        'structured_data' => $visibility === 'public'
            ? bms_profile_structured_metadata($user, $identity, $links, $interests, $canonical, $description, $avatarUrl)
            : [],
    ];
}

function bms_profile_page_html(?array $user): string
{
    require_once __DIR__ . '/appearance.php';
    $siteNameRaw = (string)bms_setting_or_config('site_name');
    $titleRaw = $user ? (string)($user['display_name'] ?? $user['username']) : 'Profile not found';
    $canonicalPath = $user ? bms_public_profile_url_for_user($user) : bms_url_path('profile');

    $identity = $user ? bms_profile_identity_for_user((int)$user['id'], $user) : bms_profile_identity_defaults();
    $aboutMarkdown = trim((string)($identity['about_markdown'] ?? ''));
    // About is made once, for the page and for its description.
    [$aboutHtml, $metadataDescription] = bms_profile_render_text($user, static function () use ($user, $identity, $aboutMarkdown): array {
        $aboutHtml = $aboutMarkdown !== '' ? (string)bms_markdown_to_html($aboutMarkdown, false) : '';
        return [$aboutHtml, $user ? bms_profile_metadata_description($user, $identity, $aboutHtml) : ''];
    });
    $links = $user ? bms_profile_safe_links(is_array($identity['links'] ?? null) ? $identity['links'] : []) : [];
    $featuredItems = $user ? bms_profile_resolved_featured_items(is_array($identity['featured_items'] ?? null) ? $identity['featured_items'] : []) : [];
    $profilePhotos = $user ? bms_profile_public_photos($identity, (int)$user['id']) : [];
    $interests = [];
    foreach (($identity['interests'] ?? []) as $interest) {
        $interest = trim((string)$interest);
        if ($interest !== '') {
            $interests[] = $interest;
        }
        if (count($interests) >= 12) {
            break;
        }
    }

    $showPostCount = $user && !empty($identity['show_post_count']);
    $showCommentCount = $user && !empty($identity['show_comment_count']);
    $showMemberSince = $user && !empty($identity['show_member_since']);
    $current = bms_current_user();
    $isOwner = $user && (int)($current['id'] ?? 0) > 0 && (int)($current['id'] ?? 0) === (int)($user['id'] ?? 0);
    $coverUrl = $user ? bms_profile_image_url((string)($identity['cover_image_path'] ?? ''), 'cover') : '';
    $canonicalAbsolute = bms_site_absolute_url($canonicalPath);
    $socialTitle = $titleRaw;
    $headlineForMetadata = trim((string)($identity['headline'] ?? ''));
    if ($user && $headlineForMetadata !== '') {
        $socialTitle = bms_seo_join_title_parts([$titleRaw, $headlineForMetadata], 100);
    }
    $profileMetadata = bms_profile_metadata_payload($user, $identity, $links, $interests, $canonicalAbsolute, $metadataDescription, $coverUrl, bms_site_share_image());
    $coverMarkup = '';
    $coverPreloadMarkup = '';
    if ($coverUrl !== '') {
        $coverPath = (string)($identity['cover_image_path'] ?? '');
        $coverMarkup = bms_profile_image_picture_markup($coverPath, 'cover', '');
        $coverPreloadMarkup = bms_profile_cover_preload_markup($coverPath);
    }

    $view = [
        'site_name' => $siteNameRaw,
        'title' => $titleRaw,
        'seo_title_primary' => $titleRaw,
        'seo_social_title' => $socialTitle,
        'description' => $metadataDescription,
        'canonical' => $canonicalAbsolute,
        'profile_metadata' => $profileMetadata,
        'style_url' => bms_asset_url('assets/style.css'),
        'script_url' => bms_asset_url('assets/stream.js'),
        'theme_stylesheet_links' => bms_public_theme_stylesheet_links(),
        'favicon_tags' => bms_site_favicon_tags(),
        'head_preload_html' => $coverPreloadMarkup,
        'theme_script_tags' => bms_public_theme_script_tags(),
        'body_class' => bms_public_theme_class('profile-page'),
        'header_html' => bms_render_public_header('profile', null, $canonicalPath),
        'footer_html' => bms_render_public_footer($canonicalPath),
        'home_url' => bms_url_path(),
        'user' => $user,
        'display_name' => $user ? (string)($user['display_name'] ?? $user['username']) : '',
        'username' => $user ? (string)($user['username'] ?? '') : '',
        'headline' => trim((string)($identity['headline'] ?? '')),
        'bio' => $user ? trim((string)($user['bio'] ?? '')) : '',
        'location' => trim((string)($identity['location'] ?? '')),
        'about_html' => $aboutHtml,
        'now_text' => trim((string)($identity['now_text'] ?? '')),
        'website' => $user ? trim((string)($user['website'] ?? '')) : '',
        'profile_links' => $links,
        'featured_items' => $featuredItems,
        'profile_photos' => $profilePhotos,
        'interests' => $interests,
        'avatar_markup' => $user ? bms_user_avatar_markup($user, '', 192, 192) : '',
        'cover_markup' => $coverMarkup,
        'cover_url' => $coverUrl,
        'show_post_count' => $showPostCount,
        'show_comment_count' => $showCommentCount,
        'show_member_since' => $showMemberSince,
        'post_count' => $showPostCount ? bms_profile_post_count((int)$user['id']) : 0,
        'comment_count' => $showCommentCount ? bms_profile_comment_count((int)$user['id']) : 0,
        'member_since' => $showMemberSince ? bms_profile_member_since_label($user) : '',
        'profile_url' => $user ? bms_public_profile_url_for_user($user) : '',
        'is_profile_owner' => $isOwner,
        'edit_profile_url' => $isOwner ? bms_url_path('account.php?section=profile') : '',
    ];

    return bms_render_public_theme_template('profile', $view);
}
