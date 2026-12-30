<?php

/**
 * A Page's or a Stream post's fields as the editor sends them, and the
 * lists of Pages, posts and Markdown Folders files. functions.php loads
 * this file.
 */

require_once __DIR__ . '/functions.php';

function bms_page_status_section(string $status): string
{
    return $status === 'published' ? 'pages/published' : 'pages/drafts';
}

function bms_page_slug_needs_generation(string $slug): bool
{
    $rawSlug = trim($slug);
    if ($rawSlug === '') {
        return true;
    }

    $cleanSlug = bms_slug_text($rawSlug);
    if ($cleanSlug === '' || in_array($cleanSlug, ['untitled', 'generated-on-save'], true)) {
        return true;
    }

    return preg_match('/^untitled-\d{8}(?:-\d{6})?$/', $cleanSlug) === 1;
}

function bms_page_prepare_metadata_fields(array $fields, string $body, string $currentSlug = ''): array
{
    require_once __DIR__ . '/renderer.php';
    $title = trim((string)($fields['title'] ?? ''));
    if ($title === '') {
        $title = bms_first_heading($body) ?: 'Untitled Page';
    }

    $slugInput = trim((string)($fields['slug'] ?? ''));
    $slug = bms_page_slug_needs_generation($slugInput) ? bms_page_unique_slug($title, $currentSlug) : bms_page_unique_slug($slugInput, $currentSlug);

    $seoTitle = trim((string)($fields['seo_title'] ?? ''));
    if ($seoTitle === bms_page_generated_seo_title($title) || $seoTitle === $title) {
        $seoTitle = '';
    }

    $description = trim((string)($fields['description'] ?? ''));
    if ($description === '') {
        $description = bms_plain_excerpt($body, 160);
    }

    $fields['title'] = $title;
    $fields['slug'] = $slug;
    $fields['seo_title'] = $seoTitle;
    $fields['description'] = $description;
    $fields['content_type'] = 'page';
    $fields['category'] = 'Page';
    $fields['tags'] = '';

    return $fields;
}

/**
 * bms_page_prepare_metadata_fields() for a save of the Page $stored, the Page
 * as it is stored just before the save: $fields and $body are what is being
 * saved. Its Meta Description is made again from the text while it is still
 * what the site made (bms_page_description_is_made()), and its Slug from the
 * title while it is (bms_page_slug_made_from()) and the Page was never public
 * (bms_post_was_public()). Any other is the owner's, and stays as it is
 * written. A blank one is made, as for a new Page.
 *
 * $asMade holds what the form showed for those the site had made as it
 * opened (bms_page_as_made_inputs()). A field sent as it was shown is one
 * the owner left alone, also when the Page was saved elsewhere since. So is
 * a Slug the editor made from the title as it was typed. Once the owner types
 * in Slug, the editor no longer sends it as the site's, and it stays as typed.
 */
function bms_page_prepare_saved_fields(array $fields, string $body, array $stored, array $asMade = []): array
{
    require_once __DIR__ . '/database.php';
    $leftAlone = static fn(string $field): bool => trim($asMade[$field] ?? '') !== '' && trim((string)($fields[$field] ?? '')) === trim($asMade[$field]);

    $description = trim((string)($stored['description'] ?? ''));
    if ($leftAlone('description')) {
        $fields['description'] = $description;
    }
    $text = static fn(string $body): string => trim(str_replace(["\r\n", "\r"], "\n", $body));
    if (trim((string)($fields['description'] ?? '')) === $description && $text($body) !== $text((string)($stored['body'] ?? '')) && bms_page_description_is_made($stored)) {
        $fields['description'] = '';
    }

    $storedSlug = bms_slugify((string)($stored['slug'] ?? ''));
    $typed = trim((string)($fields['slug'] ?? ''));
    $changed = $typed === '' || bms_slugify($typed) !== $storedSlug;
    $before = bms_page_slugs_from_title((string)($stored['title'] ?? ''));
    $now = bms_page_slugs_from_title(trim((string)($fields['title'] ?? '')));
    $filledIn = $changed && isset($asMade['slug']) && $now !== $before
        && ($typed !== '' ? in_array(bms_page_slug_base($typed), $now, true) : bms_slug_typed_from_title((string)($fields['title'] ?? '')) === '');
    if ($changed && !$filledIn && !$leftAlone('slug')) {
        return bms_page_prepare_metadata_fields($fields, $body, $storedSlug);
    }
    $fields['slug'] = $storedSlug;
    $public = bms_post_was_public($stored);
    $maker = $public || !isset($asMade['slug']) ? '' : bms_page_slug_made_from($stored);
    if ($maker !== '' && $now[$maker] !== $before[$maker]) {
        $fields['slug'] = $filledIn ? $typed : $now[$maker];
    }
    $prepared = bms_page_prepare_metadata_fields($fields, $body, $storedSlug);
    if ($public) {
        $prepared['slug'] = $storedSlug;
    }
    return $prepared;
}

/**
 * The form fields that say which of the Page $page's Meta Description and
 * Slug are still what the site made, as its editor opens
 * (bms_page_prepare_saved_fields()). The editor's Slug then follows the title
 * as it is typed (assets/editor.js).
 */
function bms_page_as_made_inputs(array $page): string
{
    require_once __DIR__ . '/database.php';
    $made = array_keys(array_filter(['description' => bms_page_description_is_made($page), 'slug' => bms_page_slug_follows_title($page)]));
    return bms_as_made_inputs('page_as_made', $page, $made);
}

/** Whether the Slug of the Page $page, as it is stored, follows its title: the site made it, and the Page was never public. */
function bms_page_slug_follows_title(array $page): bool
{
    require_once __DIR__ . '/database.php';
    return bms_page_slug_made_from($page) !== '' && !bms_post_was_public($page);
}

/**
 * The document of the Page the editor's form holds. $stored is the Page it
 * edits, as it is stored: what the site made for it follows what the form
 * holds (bms_page_prepare_saved_fields()).
 */
function bms_build_page_markdown_from_request(string $forcedStatus = 'draft', ?array $stored = null): string
{
    $body = (string)($_POST['body_markdown'] ?? '');
    $fields = [
        'title' => (string)($_POST['page_title'] ?? ''),
        'slug' => (string)($_POST['page_slug'] ?? ''),
        'status' => $forcedStatus,
        'date' => (string)($_POST['page_date'] ?? date('Y-m-d')),
        'content_type' => 'page',
        'description' => (string)($_POST['page_description'] ?? ''),
        'category' => 'Page',
        'tags' => '',
        'seo_title' => (string)($_POST['page_seo_title'] ?? ''),
        'robots' => (string)($_POST['page_robots'] ?? ''),
    ];
    $fields = $stored !== null
        ? bms_page_prepare_saved_fields($fields, $body, $stored, bms_as_made_from_request('page_as_made'))
        : bms_page_prepare_metadata_fields($fields, $body);
    return bms_build_markdown_document($fields, $body);
}

function bms_list_page_records(string $status = 'published'): array
{
    $section = $status === 'published' ? 'pages/published' : 'pages/drafts';
    return array_values(array_filter(bms_list_content_records($section), function (array $page): bool {
        return bms_normalize_content_type((string)($page['content_type'] ?? $page['post_type'] ?? 'page')) === 'page';
    }));
}

function bms_stream_slug_needs_generation(string $slug): bool
{
    $slug = bms_slugify($slug);

    if (in_array($slug, ['untitled', 'generated-on-save'], true)) {
        return true;
    }

    return preg_match('/^(stream|stream-post|untitled)-\d{8}(?:-\d{6})?$/', $slug) === 1;
}

function bms_stream_title_needs_generation(string $title): bool
{
    $title = trim($title);
    if ($title === '' || strtolower($title) === 'untitled') {
        return true;
    }

    return preg_match('/^Stream Post:\s+/i', $title) === 1;
}

function bms_stream_media_context_from_path(string $featuredMedia): array
{
    $featuredMedia = trim($featuredMedia);
    if ($featuredMedia === '') {
        return [];
    }

    return ['filename' => basename($featuredMedia)];
}

function bms_stream_prepare_metadata_fields(array $fields, string $body, string $currentSlug = ''): array
{
    $createdAt = trim((string)($fields['stream_created_at'] ?? $fields['created_at'] ?? $fields['date'] ?? date('Y-m-d H:i:s')));
    $featuredMedia = trim((string)($fields['featured_media'] ?? ''));
    $mediaGallery = bms_normalize_media_gallery($fields['media_gallery'] ?? [], $featuredMedia);
    if ($mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
        $fields['featured_media'] = $featuredMedia;
        $fields['media_gallery'] = $mediaGallery;
    }
    $mediaContext = bms_stream_media_context_from_path($featuredMedia);
    $metadataBody = bms_stream_made_text($fields, $body, $featuredMedia);

    $manualTitle = trim((string)($fields['title'] ?? ''));
    $title = $manualTitle;
    if (bms_stream_title_needs_generation($title)) {
        $title = bms_stream_admin_title_from_body($metadataBody, $createdAt, $featuredMedia, $mediaContext);
    }

    $slugInput = trim((string)($fields['slug'] ?? ''));
    if (bms_stream_slug_needs_generation($slugInput)) {
        $slug = bms_stream_unique_slug(bms_stream_slug_base($metadataBody, $createdAt, $mediaContext, $manualTitle), $currentSlug);
    } else {
        $slug = bms_slugify($slugInput);
    }

    $seoTitle = trim((string)($fields['seo_title'] ?? ''));
    if ($seoTitle === '') {
        $seoTitle = bms_stream_generated_seo_title($metadataBody, $createdAt, $featuredMedia, $mediaContext);
    }

    $description = trim((string)($fields['description'] ?? ''));
    if ($description === '') {
        $description = bms_stream_generated_description($metadataBody, $createdAt, $featuredMedia);
    }

    $fields['title'] = $title;
    $fields['slug'] = $slug;
    $fields['seo_title'] = $seoTitle;
    $fields['description'] = $description;
    $fields['stream_created_at'] = $createdAt;

    return $fields;
}

/**
 * bms_stream_prepare_metadata_fields() for a save of the Stream Post
 * $stored, the post as it is stored just before the save: $fields and $body
 * are what is being saved. Each of its title, search title, description and
 * address that is still what the site made is made again from them
 * (bms_stream_values_made_again(), bms_stream_slug_made_again()). Any other
 * is the owner's, and stays as it is written, and so does one the owner
 * changed in the form being saved. A blank one is made, as for a new post.
 *
 * $asMade holds what the form showed for the fields the site had made as it
 * opened (bms_stream_as_made_inputs()). A field sent as it was shown is one
 * the owner left alone, also when the post was saved elsewhere since: it
 * goes on from what the post stores now.
 */
function bms_stream_prepare_saved_post_fields(array $fields, string $body, array $stored, array $asMade = []): array
{
    require_once __DIR__ . '/database.php';
    foreach (['title', 'seo_title', 'description', 'slug'] as $field) {
        $shown = $asMade[$field] ?? null;
        if (is_string($shown) && trim($shown) !== '' && trim((string)($fields[$field] ?? '')) === trim($shown)) {
            $fields[$field] = (string)($stored[$field] ?? '');
        }
    }
    foreach (bms_stream_values_made_again($stored, $fields, $body) as $field => $value) {
        $fields[$field] = $value;
    }

    $storedSlug = bms_slugify((string)($stored['slug'] ?? ''));
    $slugInput = trim((string)($fields['slug'] ?? ''));
    $slugKept = $slugInput !== '' && bms_slugify($slugInput) === $storedSlug;
    if ($slugKept && ($slugMade = bms_stream_slug_made_again($stored, $fields, $body)) !== '') {
        $fields['slug'] = $slugMade;
        $slugKept = false;
    }

    $title = trim((string)($fields['title'] ?? ''));
    $prepared = bms_stream_prepare_metadata_fields($fields, $body, $storedSlug);
    if ($title !== '' && strtolower($title) !== 'untitled' && !bms_stream_title_made_before_v050($title, $body)) {
        $prepared['title'] = $title;
    }
    if ($slugKept && $prepared['slug'] !== $storedSlug && bms_post_was_public($stored)) {
        // A slug such as stream-post-20260704, which earlier versions gave a
        // post without text, is made again while the post is a draft, but
        // an address that was public changes only when the owner changes it.
        $prepared['slug'] = $storedSlug;
    }
    return $prepared;
}

/**
 * The form fields that say which of the Stream Post $page's title, search
 * title, description and address are still what the site made, as its editor
 * or its Quick Edit opens (bms_stream_prepare_saved_post_fields()).
 */
function bms_stream_as_made_inputs(array $page): string
{
    require_once __DIR__ . '/database.php';
    $made = array_keys(bms_stream_values_made($page));
    if (bms_stream_slug_made_from($page) !== '' && !bms_post_was_public($page)) {
        $made[] = 'slug';
    }
    return bms_as_made_inputs('stream_as_made', $page, $made);
}

/** A hidden field of the form's $name for each of the $made fields of $page, with its value. */
function bms_as_made_inputs(string $name, array $page, array $made): string
{
    $inputs = '';
    // An editor that comes back after a refused save says what it said before.
    if (isset($page['typed'])) {
        $page = array_intersect_key((array)($page['typed'][$name] ?? []), ['title' => 1, 'seo_title' => 1, 'description' => 1, 'slug' => 1]);
        $made = array_keys($page);
    }
    foreach ($made as $field) {
        $inputs .= '<input type="hidden" name="' . $name . '[' . $field . ']" value="' . htmlspecialchars((string)($page[$field] ?? ''), ENT_QUOTES, 'UTF-8') . '">' . "\n";
    }
    return $inputs;
}

/**
 * A hidden field, $name, that holds what $page has in the fields $keys of its
 * front matter as its editor opens, such as its place: a save goes on from
 * this, whatever another save has made of the post since
 * (bms_fields_as_opened()). An editor that comes back after a refused save
 * says what it said before.
 */
function bms_as_opened_input(string $name, array $page, array $keys): string
{
    $held = (string)json_encode(bms_fields_held($page, $keys), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $typed = $page['typed'][$name] ?? null;
    return '<input type="hidden" name="' . $name . '" value="' . htmlspecialchars(is_string($typed) ? $typed : $held, ENT_QUOTES, 'UTF-8') . '">' . "\n";
}

/** Those of the fields $keys that the front matter of $page holds something in. */
function bms_fields_held(array $page, array $keys): array
{
    $held = [];
    foreach ($keys as $key) {
        $value = $page['front_matter'][$key] ?? '';
        $held[$key] = is_scalar($value) ? trim((string)$value) : '';
    }
    return array_filter($held, static fn(string $value): bool => $value !== '');
}

/**
 * What bms_as_opened_input() sent as $name with the form being saved, or what
 * $stored, the post it edits, holds in $keys, where the form doesn't say, as
 * one that was opened before an upgrade.
 */
function bms_fields_as_opened(string $name, ?array $stored, array $keys): array
{
    $sent = json_decode(bms_request_text($_POST, $name), true);
    return bms_fields_held(is_array($sent) ? ['front_matter' => $sent] : (array)$stored, $keys);
}

/** What bms_as_made_inputs() sent as $name with the form being saved. */
function bms_as_made_from_request(string $name): array
{
    $asMade = $_POST[$name] ?? [];
    return is_array($asMade) ? array_filter($asMade, 'is_string') : [];
}

/**
 * The link card of the Stream Post the form being sent holds. $stored is the
 * post it edits, as it is stored, whose card stays while its link does
 * (bms_link_preview_stays()) and Remove this link card isn't ticked. Where
 * another save has taken the card off since the form was opened, or has put
 * another there, the form's own comes back while its address is in the text.
 * A new post has none. $removes (false) leaves the tick out of it, as for the
 * editor that comes back after a refused save.
 */
function bms_stream_link_preview_request_fields(?array $stored = null, bool $removes = true): array
{
    $keys = BMS_LINK_PREVIEW_FIELDS;
    if (array_key_exists('link_preview_enabled', $_POST)) {
        if ((string)($_POST['link_preview_enabled'] ?? '0') !== '1') {
            return [];
        }
        $fields = [];
        foreach ($keys as $key) {
            $fields[$key] = trim((string)($_POST[$key] ?? ''));
        }
        return trim((string)$fields['link_preview_url']) !== '' ? $fields : [];
    }

    require_once __DIR__ . '/link-preview.php';
    if ($stored === null || ($removes && bms_request_text($_POST, 'link_preview_remove') === '1')) {
        return [];
    }
    $body = bms_request_text($_POST, 'body_markdown');
    $fields = bms_fields_held($stored, $keys);
    $opened = bms_fields_as_opened('link_card_as_opened', $stored, $keys);
    $address = bms_link_preview_from_page(['front_matter' => $opened])['url'];
    if ($opened !== $fields && $address !== '' && isset(bms_link_preview_addresses($body)[$address])) {
        $fields = $opened;
    } elseif (!bms_link_preview_stays($stored, $body)) {
        return [];
    }
    return ($fields['link_preview_url'] ?? '') !== '' ? array_replace(array_fill_keys($keys, ''), $fields) : [];
}

/**
 * The document of the Stream Post the editor's form holds. $stored is the
 * post it edits, as it is stored: what the site made for it follows what the
 * form holds (bms_stream_prepare_saved_post_fields()), and its tags, which an
 * import brought and the form doesn't show, stay.
 */
function bms_build_markdown_from_request(string $forcedStatus = 'draft', string $currentSlug = '', ?array $stored = null): string
{
    require_once __DIR__ . '/database.php';
    $body = (string)($_POST['body_markdown'] ?? '');
    $fields = [
        'title' => (string)($_POST['stream_title'] ?? ''),
        'slug' => (string)($_POST['stream_slug'] ?? ''),
        'status' => $forcedStatus,
        'date' => (string)($_POST['stream_date'] ?? date('Y-m-d')),
        'content_type' => 'stream',
        'description' => (string)($_POST['stream_description'] ?? ''),
        'category' => 'Stream',
        'tags' => $stored !== null ? bms_stored_document_fields($stored)['tags'] ?? [] : [],
        'featured_media' => (string)($_POST['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($_POST['media_gallery'] ?? [], (string)($_POST['featured_media'] ?? '')),
        'stream_created_at' => (string)($_POST['stream_created_at'] ?? ($_POST['stream_date'] ?? date('Y-m-d H:i:s'))),
        'scheduled_at' => (string)($_POST['stream_scheduled_at_utc'] ?? ''),
        'seo_title' => (string)($_POST['stream_seo_title'] ?? ''),
        'robots' => (string)($_POST['stream_robots'] ?? ''),
    ];
    $fields = array_merge($fields, bms_stream_link_preview_request_fields($stored));
    if (function_exists('bms_place_request_fields')) {
        $fields = array_merge($fields, bms_place_request_fields($stored));
    }
    $fields = $stored !== null
        ? bms_stream_prepare_saved_post_fields($fields, $body, $stored, bms_as_made_from_request('stream_as_made'))
        : bms_stream_prepare_metadata_fields($fields, $body, $currentSlug);

    return bms_build_markdown_document($fields, $body);
}

/**
 * The folders Markdown Folders imports, by the section each holds, with their
 * paths from the site root. The import and System Check both read this list,
 * so the folders System Check names are the folders that are imported.
 *
 * @return array<string,string>
 */
function bms_markdown_folder_sections(): array
{
    return [
        'drafts' => '_bonumark_stream/content/drafts',
        'published' => '_bonumark_stream/content/published',
        'pages/drafts' => '_bonumark_stream/content/pages/drafts',
        'pages/published' => '_bonumark_stream/content/pages/published',
    ];
}

/**
 * System Check's report of the folders Markdown Folders imports. It warns
 * about a folder PHP cannot read, and about Markdown files left in
 * _bonumark_stream/content/import-markdown/, which earlier versions of this
 * check named but Markdown Folders has never read.
 *
 * @return array{label:string,status:string,message:string}
 */
function bms_markdown_folders_check_item(): array
{
    $folders = bms_markdown_folder_sections();
    $message = 'Markdown Folders imports the .md files in ' . $folders['drafts'] . '/ and ' . $folders['published'] . '/ as Stream Posts, and in '
        . $folders['pages/drafts'] . '/ and ' . $folders['pages/published'] . '/ as Pages, each as a draft or published by its folder. Create a folder with FTP or SFTP if it is not there yet.';
    $problems = [];
    foreach ($folders as $section => $relative) {
        $path = bms_content_path($section);
        if (is_dir($path) && !is_readable($path)) {
            $problems[] = $relative . '/ is not readable by the PHP process, so its files are not imported.';
        }
    }
    $unread = glob(bms_content_path('import-markdown') . '/*.md') ?: [];
    if ($unread !== []) {
        $problems[] = count($unread) . ' Markdown file(s) in _bonumark_stream/content/import-markdown/ are not imported. Move them into one of these folders.';
    }
    return [
        'label' => 'Markdown Folders',
        'status' => $problems === [] ? 'pass' : 'warn',
        'message' => $message . ($problems === [] ? '' : ' ' . implode(' ', $problems)),
    ];
}

/**
 * The Markdown files of one Markdown Folders folder, parsed. $notes names, by
 * section/filename, each file left out with the reason ('refused') and each
 * file converted to UTF-8 with the encoding it was read as ('converted').
 */
function bms_list_import_markdown_files(string $section, ?array &$notes = null): array
{
    $notes = ['refused' => [], 'converted' => []];
    $dir = bms_content_path($section);
    if (!is_dir($dir)) {
        return [];
    }

    $files = glob($dir . '/*.md') ?: [];
    $items = [];
    foreach ($files as $file) {
        $name = $section . '/' . basename($file);
        try {
            $parsed = bms_parse_markdown_file($file);
        } catch (Throwable $e) {
            $notes['refused'][$name] = 'It could not be read. Check that the PHP process can read it.';
            continue;
        }
        if ($parsed['encoding_problem'] !== '') {
            $notes['refused'][$name] = $parsed['encoding_problem'];
            continue;
        }
        if ($parsed['encoding_converted'] !== '') {
            $notes['converted'][$name] = $parsed['encoding_converted'];
        }
        $parsed['filename'] = basename($file);
        $parsed['path'] = $file;
        $parsed['section'] = $section;
        $parsed['content_storage'] = 'import-markdown';
        $items[] = $parsed;
    }

    usort($items, function ($a, $b) {
        return strcmp($b['date'] ?? '', $a['date'] ?? '');
    });

    return $items;
}

function bms_list_content_records(string $section): array
{
    if (function_exists('bms_database_content_enabled') && function_exists('bms_database_content_columns_ready') && bms_database_content_enabled() && bms_database_content_columns_ready()) {
        try {
            return bms_list_database_content_for_section($section);
        } catch (Throwable $e) {
            return [];
        }
    }

    return [];
}
