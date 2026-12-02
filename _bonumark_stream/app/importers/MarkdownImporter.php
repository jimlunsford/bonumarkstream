<?php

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

        $raw = (string)file_get_contents($path);
        if (trim($raw) === '') {
            $result->addError('The uploaded Markdown file is empty.');
            return $result;
        }

        $parsed = bms_parse_markdown_string($raw);
        $body = trim((string)($parsed['body'] ?? ''));
        if ($body === '') {
            $body = trim($raw);
        }

        $title = trim((string)($parsed['title'] ?? ''));
        if ($title === '' || strtolower($title) === 'untitled') {
            $title = preg_replace('/\.[^.]+$/', '', basename($name)) ?? basename($name);
            $title = trim(str_replace(['-', '_'], ' ', $title));
        }

        $date = bms_import_normalize_date((string)($parsed['date'] ?? ''));
        $frontMatter = is_array($parsed['front_matter'] ?? null) ? $parsed['front_matter'] : [];
        // The file's creation time, or its date when it names none.
        $createdRaw = trim((string)($parsed['stream_created_at'] ?? ''));
        if ($createdRaw === '') {
            $createdRaw = trim((string)($frontMatter['date'] ?? ''));
        }
        $createdAt = bms_import_normalize_datetime($createdRaw);
        // A Bonumark document names its publication instant in UTC. Without
        // one, the file's own time is read on this site's clock.
        $publishedAt = bms_import_utc_instant((string)($frontMatter['published_at'] ?? ''), bms_utc_timezone());
        if ($publishedAt === '') {
            $publishedAt = bms_import_utc_instant($createdRaw);
        }
        $status = bms_import_normalize_status((string)($parsed['status'] ?? 'draft'));
        $description = trim((string)($parsed['description'] ?? ''));
        $slug = trim((string)($parsed['slug'] ?? ''));
        $featuredMedia = trim((string)($parsed['featured_media'] ?? ''));
        $mediaGallery = bms_normalize_media_gallery($parsed['media_gallery'] ?? [], $featuredMedia);
        $tags = isset($parsed['tags']) && is_array($parsed['tags']) ? $parsed['tags'] : [];

        $result->addItem(bms_import_make_item([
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
            // A scheduled file keeps its time; without one it imports as a draft.
            'meta' => ['scheduled_at' => bms_portability_utc_from_value((string)($frontMatter['scheduled_at'] ?? '')), 'published_at' => $publishedAt],
        ]));

        return $result;
    }
}
