<?php

require_once dirname(__DIR__) . '/importers.php';

class BMS_MarkdownImporter implements BMS_ImporterInterface
{
    public function label(): string
    {
        return 'Markdown';
    }

    public function canImport(array $file): bool
    {
        $name = strtolower((string)($file['name'] ?? ''));
        return preg_match('/\.(md|markdown|txt)$/', $name) === 1;
    }

    public function importPreview(array $file, ?BMS_ImportPreviewWriter $writer = null): BMS_ImportResult
    {
        $result = new BMS_ImportResult($this->label(), $writer);
        $path = (string)($file['tmp_name'] ?? '');
        $name = (string)($file['name'] ?? 'import.md');
        if ($path === '' || !bms_import_uploaded_file_is_readable($path)) {
            $result->addError('Uploaded Markdown file could not be read.');
            return $result;
        }

        $parsed = bms_parse_imported_markdown((string)file_get_contents($path), $name);
        if ($parsed['encoding_problem'] !== '') {
            $result->addError($name . ' could not be imported. ' . $parsed['encoding_problem']);
            return $result;
        }
        // The file's text as UTF-8, without a byte order mark.
        $raw = (string)$parsed['raw'];
        if (trim($raw) === '') {
            $result->addError('The uploaded Markdown file is empty.');
            return $result;
        }
        if ($parsed['encoding_converted'] !== '') {
            $result->addWarning(bms_markdown_converted_notice($name, $parsed['encoding_converted']));
        }

        // What follows the settings block, also when nothing does: the block
        // itself, which can name a hidden place, is never the text.
        $body = trim((string)($parsed['body'] ?? ''));

        $title = trim((string)($parsed['title'] ?? ''));
        if ($title === '' || strtolower($title) === 'untitled') {
            $title = bms_markdown_file_name_parts($name)['title'];
        }

        $date = bms_import_normalize_date((string)($parsed['date'] ?? ''));
        $frontMatter = is_array($parsed['front_matter'] ?? null) ? $parsed['front_matter'] : [];
        // The file's creation time, or its date when it names none.
        $createdAt = bms_import_normalize_datetime(bms_import_markdown_created_raw($parsed));
        $publishedAt = bms_import_markdown_published_instant($parsed);
        $status = bms_import_normalize_status((string)($parsed['status'] ?? 'draft'));
        $description = trim((string)($parsed['description'] ?? ''));
        $slug = trim((string)($parsed['slug'] ?? ''));
        $featuredMedia = trim((string)($parsed['featured_media'] ?? ''));
        $mediaGallery = bms_normalize_media_gallery($parsed['media_gallery'] ?? [], $featuredMedia);
        $tags = isset($parsed['tags']) && is_array($parsed['tags']) ? $parsed['tags'] : [];

        $notPublic = bms_import_not_public_reason($frontMatter);
        // The place of a check-in, and how it shows, as Markdown Folders
        // reads them.
        $place = [];
        foreach (bms_portability_location_keys() as $key) {
            $place[$key] = (string)($parsed[$key] ?? '');
        }
        $item = bms_import_make_item([
            'title' => $title,
            'slug' => $slug,
            'body' => $body,
            'date' => $date,
            'created_at' => $createdAt,
            'description' => $description,
            'status' => $status,
            'source' => $name,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'tags' => $tags,
            // A scheduled file keeps its time; without one it imports as a
            // draft. A post the Remote API created stays marked as one.
            'meta' => [
                'scheduled_at' => bms_portability_utc_from_value((string)($frontMatter['scheduled_at'] ?? '')),
                'published_at' => $publishedAt,
                'source_not_public' => $notPublic !== '' ? '1' : '',
                'unpublished_draft' => bms_import_markdown_is_unpublished($parsed) ? '1' : '',
                'remote_api' => bms_content_is_remote_api_post(['front_matter' => $frontMatter]) ? '1' : '',
            ] + $place,
        ]);
        if ($publishedAt === '' && ($dated = bms_import_markdown_created_raw($parsed)) !== '') {
            $result->addWarning($name . ': ' . bms_import_date_unread_text($dated));
        }
        if ($notPublic !== '') {
            $item->warnings[] = 'This file ' . $notPublic . '. ' . bms_import_stays_draft_text($item);
        }
        if (!empty($parsed['partly'])) {
            $item->warnings[] = 'Its +++ block has a line that can\'t be read.' . ($notPublic === '' ? ' It imports as a draft, whatever status you choose: check it before you publish it.' : '');
            $item->meta['source_not_public'] = '1';
        }
        $result->addItem($item);
        $result->addNotPublicWarning();

        return $result;
    }
}
