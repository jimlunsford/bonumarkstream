<?php

require_once dirname(__DIR__) . '/importers.php';

class BMS_BonumarkExportImporter implements BMS_ImporterInterface
{
    private const MAX_MARKDOWN_BYTES = 4194304;

    /**
     * The folders that hold content, in the order their items are prepared:
     * the older content/ layout, then Pages, then Stream Posts, each by
     * status, as the folder names sort.
     */
    private const CONTENT_SECTIONS = [
        'content/drafts/' => ['content_type' => 'stream', 'status' => 'draft'],
        'content/published/' => ['content_type' => 'stream', 'status' => 'published'],
        'content/scheduled/' => ['content_type' => 'stream', 'status' => 'scheduled'],
        'markdown/pages/drafts/' => ['content_type' => 'page', 'status' => 'draft'],
        'markdown/pages/published/' => ['content_type' => 'page', 'status' => 'published'],
        'markdown/posts/drafts/' => ['content_type' => 'stream', 'status' => 'draft'],
        'markdown/posts/published/' => ['content_type' => 'stream', 'status' => 'published'],
        'markdown/posts/scheduled/' => ['content_type' => 'stream', 'status' => 'scheduled'],
    ];

    public function label(): string
    {
        return 'Bonumark Stream Export';
    }

    public function canImport(array $file): bool
    {
        $name = strtolower((string)($file['name'] ?? ''));
        if (!str_ends_with($name, '.zip')) {
            return false;
        }
        if (!class_exists('ZipArchive')) {
            return false;
        }
        $path = (string)($file['tmp_name'] ?? '');
        if ($path === '' || !bms_import_uploaded_file_is_readable($path)) {
            return false;
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        try {
            $root = $this->rootFolder($zip);
            return $root !== null && stripos($this->readZipEntry($zip, $root . 'EXPORT.txt', 32768), 'Bonumark Stream export') !== false;
        } finally {
            $zip->close();
        }
    }

    public function importPreview(array $file, ?BMS_ImportPreviewWriter $writer = null): BMS_ImportResult
    {
        $result = new BMS_ImportResult($this->label(), $writer);
        if (!class_exists('ZipArchive')) {
            $result->addError('Bonumark export restore requires PHP ZipArchive. Ask the host to enable it.');
            return $result;
        }

        $path = (string)($file['tmp_name'] ?? '');
        if ($path === '' || !bms_import_uploaded_file_is_readable($path)) {
            $result->addError('Uploaded Bonumark export ZIP could not be read.');
            return $result;
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            $result->addError('Could not open the Bonumark export ZIP.');
            return $result;
        }

        $library = ['count' => 0];
        $revisionCount = 0;
        $root = '';
        $stagingToken = '';
        try {
            $root = $this->rootFolder($zip) ?? '';
            $exportText = $this->readZipEntry($zip, $root . 'EXPORT.txt', 32768);
            if (stripos($exportText, 'Bonumark Stream export') === false) {
                $result->addError('This ZIP does not appear to be a Bonumark Stream export.');
                return $result;
            }

            $exportInfo = $this->parseExportInfo($exportText);
            $exportType = (string)($exportInfo['type'] ?? 'unknown');
            $exportVersion = (string)($exportInfo['version'] ?? 'unknown');
            $result->addWarning('Detected Bonumark Stream export type ' . $exportType . ' from version ' . $exportVersion . '. Database SQL is not executed during safe restore imports. Posts, Pages, and media library files are restored through the importer. Comments, accounts, settings, and analytics are not restored.');
            if ($root !== '') {
                $result->addWarning('The export is inside the folder ' . rtrim($root, '/') . ' in this ZIP, and is read from there.');
            }

            $formatVersion = $this->formatVersion($zip, $root);
            $fromV087 = $formatVersion < 2
                || (preg_match('/^Version: (\d+\.\d+\.\d+)\s*$/m', $this->readZipEntry($zip, $root . 'EXPORT.txt', 32768), $made) === 1 && version_compare($made[1], '0.8.7', '<='));
            $foundContent = false;
            $contentCount = 0;
            $referenced = [];
            /** @var list<string> $unread the posts and Pages that can't be read */
            $unread = [];

            // Each folder is read in turn, its entries in the order the ZIP
            // holds them, so no list of every post is kept in memory.
            foreach (self::CONTENT_SECTIONS as $section => $entryInfo) {
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $entry = $this->safeZipName((string)$zip->getNameIndex($index));
                    if ($entry === '' || !str_starts_with($entry, $root . $section) || !str_ends_with(strtolower($entry), '.md')) {
                        continue;
                    }
                    $foundContent = true;
                    try {
                        $raw = bms_zip_read_entry($zip, $entry, self::MAX_MARKDOWN_BYTES);
                    } catch (BmsZipEntryException $e) {
                        $unread[] = substr($entry, strlen($root)) . (in_array($e->reason(), ['unreadable', 'checksum'], true) ? '' : ' (larger than ' . bms_format_bytes(self::MAX_MARKDOWN_BYTES) . ')');
                        continue;
                    }
                    if (trim($raw) === '') {
                        $unread[] = substr($entry, strlen($root)) . ' (empty)';
                        continue;
                    }
                    if ($this->addContentItem($result, $raw, substr($entry, strlen($root)), $entryInfo, $formatVersion, $fromV087, $referenced)) {
                        $contentCount++;
                    }
                }
            }
            if ($unread !== []) {
                // Each by its name in the export, which is its address.
                $result->addWarning(count($unread) . ' post(s) or Page(s) of this export can\'t be read, so they will not be imported. The file is damaged, or cut short: download or copy the export again, or make a new one. They are: ' . implode(', ', array_slice($unread, 0, 50)) . (count($unread) > 50 ? ', and ' . (count($unread) - 50) . ' more' : '') . '.');
            }
            if (!$foundContent) {
                $result->addWarning('The export did not contain Bonumark Markdown content entries. Media-only, static-only, and database-only exports cannot restore content through the Import screen.');
                return $result;
            }
            if ($contentCount === 0) {
                $result->addWarning('No readable Markdown content entries were found in this Bonumark export.');
                return $result;
            }

            $result->addNotPublicWarning();
            $stagingToken = bms_import_staging_token();
            $library = $this->prepareMediaLibrary($zip, $root, $referenced, $result);
            $revisionCount = $this->revisionCount($zip, $root);
            if ($revisionCount > 0) {
                $result->revisions = ['count' => $revisionCount];
                $result->addWarning('Found ' . number_format($revisionCount) . ' revision(s) of Stream Posts and Pages, restored after the posts when the import is confirmed.');
            }
            if ($formatVersion < 2) {
                $result->addWarning('This export was made by an earlier version. Publication times come from each post\'s saved creation time, and pin state and media library details are not included. It holds no tags of posts that were imported into that site. To bring them along, upgrade that site first, then export it again.');
            }
        } finally {
            $zip->close();
        }

        // Media and revisions are read from the export one at a time while
        // the import is confirmed, so the export is kept until then.
        if ($library['count'] > 0 || $revisionCount > 0) {
            try {
                $result->mediaLibrary = ['token' => $stagingToken, 'archive' => bms_import_keep_archive($file, $stagingToken), 'root' => $root] + $result->mediaLibrary;
            } catch (Throwable $e) {
                bms_import_cleanup_staging_token($stagingToken);
                $result->addError('Bonumark Stream could not keep the export to restore its media and revisions. Check that the private import staging folder is writable, then try again.');
            }
        }

        return $result;
    }

    /**
     * Prepare one content entry: a Stream Post or Page with every carried
     * field. Its media keeps the exported paths, which the library restore
     * puts the files back at during confirmation.
     *
     * An entry Bonumark cannot read as text is left out, and one it converted
     * to UTF-8 is named, each with a warning.
     *
     * @param array{content_type:string,status:string} $entryInfo
     * @param bool $fromV087 whether v0.8.7 or earlier made the export
     * @param array<string,string> $referenced media path => alt text, filled here
     */
    private function addContentItem(BMS_ImportResult $result, string $raw, string $entry, array $entryInfo, int $formatVersion, bool $fromV087, array &$referenced): bool
    {
        $parsed = bms_parse_markdown_string($raw);
        if ($parsed['encoding_problem'] !== '') {
            $result->addWarning($entry . ' was not imported. ' . $parsed['encoding_problem']);
            return false;
        }
        if ($parsed['encoding_converted'] !== '') {
            $result->addWarning(bms_markdown_converted_notice($entry, $parsed['encoding_converted']));
        }
        $frontMatter = is_array($parsed['front_matter'] ?? null) ? $parsed['front_matter'] : [];
        $section = $entryInfo['status'];
        $contentType = $entryInfo['content_type'];
        $body = trim((string)($parsed['body'] ?? ''));

        $featuredMedia = trim((string)($parsed['featured_media'] ?? ''));
        $mediaGallery = bms_normalize_media_gallery($parsed['media_gallery'] ?? [], $featuredMedia);
        $featuredMedia = $mediaGallery[0] ?? '';
        foreach (bms_portability_referenced_media($body, $mediaGallery) as $mediaPath => $altText) {
            if (!isset($referenced[$mediaPath]) || ($referenced[$mediaPath] === '' && $altText !== '')) {
                $referenced[$mediaPath] = $altText;
            }
        }

        $title = trim((string)($parsed['title'] ?? ''));
        if ($title === '') {
            $title = $contentType === 'page' ? 'Restored Bonumark Page' : 'Restored Bonumark Post';
        }
        $slug = trim((string)($parsed['slug'] ?? pathinfo($entry, PATHINFO_FILENAME)));
        $date = bms_import_normalize_date((string)($parsed['date'] ?? ''));
        // The creation time on this site's clock. An export names it with
        // its offset; an earlier export wrote the clock of the site it came
        // from, kept as it was. An empty one stays empty, as it was stored.
        $createdAt = bms_portability_local_time_from_value(trim((string)($parsed['stream_created_at'] ?? '')));
        $description = trim((string)($parsed['description'] ?? ''));
        $tags = isset($parsed['tags']) && is_array($parsed['tags']) ? $parsed['tags'] : [];

        $meta = [
            'exact' => '1',
            // v0.8.6 and later name the layout version.
            'from_v085' => $formatVersion < 2 ? '1' : '',
            'from_v087' => $fromV087 ? '1' : '',
            'seo_title' => (string)($parsed['seo_title'] ?? ''),
            'robots' => (string)($parsed['robots'] ?? ''),
            'scheduled_at' => bms_portability_utc_from_value((string)($frontMatter['scheduled_at'] ?? '')),
            'published_at' => bms_portability_utc_from_value((string)($frontMatter['published_at'] ?? '')),
            'is_pinned' => trim((string)($frontMatter['pinned'] ?? '')) === '1' ? '1' : '0',
            'pinned_at' => bms_portability_utc_from_value((string)($frontMatter['pinned_at'] ?? '')),
            'source_not_public' => $section !== 'published' ? '1' : '',
            // A post the Remote API created stays marked as one.
            'remote_api' => bms_content_is_remote_api_post(['front_matter' => $frontMatter]) ? '1' : '',
        ];
        foreach (array_merge(bms_portability_link_preview_keys(), bms_portability_location_keys()) as $key) {
            $meta[$key] = (string)($parsed[$key] ?? '');
        }
        if ($formatVersion < 2 && $section === 'published' && $meta['published_at'] === '') {
            // Earlier exports had no publication time. Their
            // stream_created_at holds the stored published time.
            $meta['published_at'] = bms_portability_utc_from_value((string)($parsed['stream_created_at'] ?? ''));
            $meta['published_at_source'] = 'stream_created_at';
        }

        $result->addItem(bms_import_make_item([
            'title' => $title,
            'slug' => $slug,
            'body' => $body,
            'date' => $date,
            'created_at' => $createdAt,
            'description' => $description,
            'status' => $section,
            'source' => 'Bonumark export: ' . $entry,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'content_type' => $contentType,
            'tags' => $contentType === 'page' ? [] : $tags,
            'meta' => $meta,
        ]));
        return true;
    }

    /**
     * The export layout version its manifest names, 1 when it names none.
     * The manifest lists every post, so only its opening, where the version
     * is written, is read: a manifest of any length takes little memory.
     */
    private function formatVersion(ZipArchive $zip, string $root): int
    {
        $stream = $zip->getStream($this->safeZipName($root . 'markdown/manifest.json'));
        if (!$stream) {
            return 1;
        }
        $opening = (string)fread($stream, 65536);
        fclose($stream);
        return preg_match('/"format_version"\s*:\s*(\d+)/', $opening, $match) === 1 ? max(1, (int)$match[1]) : 1;
    }

    /** How many revisions the export carries (bms_import_is_revision_entry()). */
    private function revisionCount(ZipArchive $zip, string $root): int
    {
        $count = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (bms_import_is_revision_entry($this->safeZipName((string)$zip->getNameIndex($index)), $root)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Where the export's files sit in the ZIP: '' when EXPORT.txt is at the
     * top, or 'folder/' when the whole export is inside one folder, as when
     * an export is unzipped and zipped again. Null when neither holds
     * EXPORT.txt, or more than one folder does. The __MACOSX folder macOS
     * adds is never the export.
     */
    private function rootFolder(ZipArchive $zip): ?string
    {
        if ($zip->statName('EXPORT.txt') !== false) {
            return '';
        }
        $found = null;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $this->safeZipName((string)$zip->getNameIndex($index));
            if (preg_match('#^([^/]+)/EXPORT\.txt$#D', $name, $match) !== 1 || strcasecmp($match[1], '__MACOSX') === 0) {
                continue;
            }
            if ($found !== null && $found !== $match[1] . '/') {
                return null;
            }
            $found = $match[1] . '/';
        }
        return $found;
    }

    /**
     * One media library file the export's manifest lists, cleaned, or null
     * when it names no library file.
     *
     * @return array<string,mixed>|null
     */
    private function cleanManifestItem(mixed $item): ?array
    {
        if (!is_array($item)) {
            return null;
        }
        $path = bms_portability_clean_media_path((string)($item['public_path'] ?? ''));
        if ($path === '' || bms_portability_media_category($path) !== 'library') {
            return null;
        }
        $variants = [];
        foreach (is_array($item['variants'] ?? null) ? $item['variants'] : [] as $variant) {
            $variantPath = is_array($variant) ? bms_portability_clean_media_path((string)($variant['path'] ?? '')) : '';
            if ($variantPath !== '' && bms_portability_media_category($variantPath) === 'derivative') {
                $variants[] = ['label' => substr(preg_replace('/[^a-z0-9_-]/i', '', (string)($variant['label'] ?? '')) ?? '', 0, 40), 'path' => $variantPath];
            }
        }
        $text = static fn(string $key, int $limit): string => is_scalar($item[$key] ?? null) ? substr((string)$item[$key], 0, $limit) : '';
        return [
            'public_path' => $path,
            'original_filename' => $text('original_filename', 1024),
            'alt_text' => $text('alt_text', 2048),
            'caption' => $text('caption', 65535),
            'file_hash' => strtolower(preg_replace('/[^a-f0-9]/i', '', $text('file_hash', 64)) ?? ''),
            'privacy_status' => preg_replace('/[^a-z_]/', '', $text('privacy_status', 30)) ?? '',
            'privacy_note' => $text('privacy_note', 1024),
            'created_at' => $text('created_at', 40),
            'updated_at' => $text('updated_at', 40),
            'trashed_at' => $text('trashed_at', 40),
            'variants' => array_slice($variants, 0, 8),
        ];
    }

    /**
     * List every media library file the export includes, whether or not a
     * post uses it, with the ZIP entry the restore reads it from, and hand
     * each to the result as it is found. Files listed in the media manifest
     * keep their recorded details. Other library files keep their file name.
     * Profile and account media is counted and left out; content import
     * does not restore it. Nothing is copied yet: the restore reads each
     * file from the export when the import is confirmed.
     *
     * @param array<string,string> $referenced
     * @return array{count:int}
     */
    private function prepareMediaLibrary(ZipArchive $zip, string $root, array $referenced, BMS_ImportResult $result): array
    {
        $warnings = [];
        $listed = [];
        $checked = [];
        $counts = ['all' => 0, 'included' => 0, 'unused' => 0];
        $missing = 0;
        $profile = 0;
        $unsupported = 0;
        $bytes = 0;
        $limit = bms_current_media_upload_limit_bytes();
        $add = static function (array $item) use ($result, &$counts): void {
            $result->addMediaLibraryItem($item);
            $counts['all']++;
            if ((string)$item['entry'] !== '') {
                $counts['included']++;
                if (empty($item['referenced'])) {
                    $counts['unused']++;
                }
            }
        };

        foreach ($this->manifestItems($zip, $root) as $manifestItem) {
            $item = $this->cleanManifestItem($manifestItem);
            if ($item === null || isset($listed[$item['public_path']])) {
                continue;
            }
            $path = $item['public_path'];
            $listed[$path] = true;
            $entry = $this->mediaEntry($zip, $root, $path);
            $size = $entry !== '' ? $this->mediaEntrySize($zip, $entry, $warnings, $limit, $checked) : 0;
            if ($entry !== '' && $size === 0) {
                continue;
            }
            if ($entry === '') {
                $missing++;
            }
            $bytes += $size;
            $variants = [];
            foreach ($item['variants'] as $variant) {
                $listed[$variant['path']] = true;
                $variantEntry = $this->mediaEntry($zip, $root, $variant['path']);
                if ($variantEntry !== '' && $entry !== '' && ($variantSize = $this->mediaEntrySize($zip, $variantEntry, $warnings, $limit, $checked)) > 0) {
                    $variants[] = ['label' => $variant['label'], 'path' => $variant['path'], 'entry' => $variantEntry];
                    $bytes += $variantSize;
                }
            }
            $add(array_merge($item, [
                'entry' => $entry,
                'variants' => $variants,
                'referenced' => isset($referenced[$path]),
                'source' => 'manifest',
            ]));
        }

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $this->safeZipName((string)$zip->getNameIndex($index));
            if ($entry === '' || !str_starts_with($entry, $root . 'media/') || str_ends_with($entry, '/')) {
                continue;
            }
            $relative = $this->normalizeMediaRelative(substr($entry, strlen($root) + 6));
            if ($relative === '') {
                continue;
            }
            $path = bms_portability_clean_media_path('media/' . $relative);
            if ($path === '') {
                if (!str_starts_with(basename($relative), '.')) {
                    $unsupported++;
                }
                continue;
            }
            if (isset($listed[$path])) {
                continue;
            }
            $category = bms_portability_media_category($path);
            if ($category === 'profile') {
                $profile++;
                continue;
            }
            if ($category === 'derivative') {
                // Derivatives without a recorded original can be regenerated.
                continue;
            }
            if ($category !== 'library') {
                $unsupported++;
                continue;
            }
            $listed[$path] = true;
            $size = $this->mediaEntrySize($zip, $entry, $warnings, $limit, $checked);
            if ($size === 0) {
                continue;
            }
            $bytes += $size;
            $add([
                'public_path' => $path,
                'original_filename' => basename($path),
                'alt_text' => (string)($referenced[$path] ?? ''),
                'caption' => '',
                'file_hash' => '',
                'privacy_status' => '',
                'privacy_note' => '',
                'created_at' => '',
                'updated_at' => '',
                'trashed_at' => '',
                'entry' => $entry,
                'variants' => [],
                'referenced' => isset($referenced[$path]),
                'source' => 'archive',
            ]);
        }

        foreach ($warnings as $warning) {
            $result->addWarning($warning);
        }
        if ($counts['included'] > 0) {
            $result->addWarning('Found ' . $counts['included'] . ' media library file(s), ' . bms_format_bytes($bytes) . ' in all, to restore during confirmation' . ($counts['unused'] > 0 ? ', including ' . $counts['unused'] . ' that no post uses' : '') . '.');
        }
        if ($missing > 0) {
            $result->addWarning($missing . ' media file(s) listed in this export are not included in it. A Markdown export carries media details only; use a Full export to move media files.');
        }
        if ($profile > 0) {
            $result->addWarning($profile . ' Profile or account media file(s) in the export are not restored. Content import does not restore Profiles or accounts.');
        }
        if ($unsupported > 0) {
            $result->addWarning($unsupported . ' file(s) in the export media folder are not supported media and are not restored.');
        }
        return ['count' => $counts['all']];
    }

    /**
     * The items the export's media manifest lists, one at a time. The
     * manifest is read twice, a value at a time, so it can list any number of
     * files: first to check it and find its items, then to read them. A
     * manifest that is missing, is not JSON, or is not a Bonumark media
     * manifest lists none.
     *
     * @return Generator<int,mixed>
     */
    private function manifestItems(ZipArchive $zip, string $root): Generator
    {
        $entry = $this->safeZipName($root . bms_portability_media_manifest_entry());
        $member = $entry !== '' ? $this->manifestItemsMember($zip, $entry) : -1;
        $handle = $member >= 0 ? $zip->getStream($entry) : false;
        if (!$handle) {
            return;
        }
        try {
            $stream = new BMS_JsonStream($handle);
            $stream->enter();
            for ($index = 0; $stream->nextKey() !== null; $index++) {
                if ($index < $member) {
                    $stream->skip();
                    continue;
                }
                if ($stream->enter() === '[') {
                    while ($stream->nextElement()) {
                        yield $stream->decode();
                    }
                } else {
                    while ($stream->nextKey() !== null) {
                        yield $stream->decode();
                    }
                }
                return;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Where a Bonumark media manifest keeps its items: the index of the
     * manifest's items member, or -1 when it has none. As with json_decode(),
     * a repeated key's last value counts.
     */
    private function manifestItemsMember(ZipArchive $zip, string $entry): int
    {
        $handle = $zip->getStream($entry);
        if (!$handle) {
            return -1;
        }
        try {
            $stream = new BMS_JsonStream($handle);
            if ($stream->peek() !== '{') {
                return -1;
            }
            $stream->enter();
            $format = false;
            $items = -1;
            for ($index = 0; ($key = $stream->nextKey()) !== null; $index++) {
                if ($key === 'format') {
                    $format = $stream->decode() === 'bonumark-media-library';
                    continue;
                }
                if ($key === 'items') {
                    $first = $stream->peek();
                    $items = $first === '{' || $first === '[' ? $index : -1;
                }
                $stream->check();
            }
            $stream->finish();
            return $format ? $items : -1;
        } catch (BMS_JsonStreamError) {
            return -1;
        } finally {
            fclose($handle);
        }
    }

    /** The ZIP entry that holds the media file at $path ("media/..."), or ''. */
    private function mediaEntry(ZipArchive $zip, string $root, string $path): string
    {
        $entry = $root . $path;
        return $zip->statName($entry) !== false ? $entry : '';
    }

    /**
     * The size of a media file the restore can read from the export, or 0
     * with a warning when it is skipped.
     *
     * @param list<string> $warnings
     * @param array<string,int> $checked
     */
    private function mediaEntrySize(ZipArchive $zip, string $entry, array &$warnings, int $maxBytes, array &$checked): int
    {
        if (isset($checked[$entry])) {
            return $checked[$entry];
        }
        $stat = $zip->statName($entry);
        $size = is_array($stat) ? (int)($stat['size'] ?? 0) : 0;
        $extension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        if ($size <= 0) {
            $warnings[] = 'Skipped empty media file in export: ' . basename($entry) . '.';
            $size = 0;
        } elseif ($size > $maxBytes) {
            $warnings[] = 'Skipped media file larger than this site\'s upload limit: ' . basename($entry) . '.';
            $size = 0;
        } elseif (!isset(bms_allowed_media_extensions()[$extension])) {
            $warnings[] = 'Skipped unsupported media file in export: ' . basename($entry) . '.';
            $size = 0;
        } elseif (bms_path_has_script_extension($entry)) {
            // A name such as report.php.pdf: a server could run it as a script.
            $warnings[] = 'Skipped media file whose name holds a script extension: ' . basename($entry) . '.';
            $size = 0;
        }
        return $checked[$entry] = $size;
    }

    /** @return array<string,string> */
    private function parseExportInfo(string $text): array
    {
        $info = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^([A-Za-z ]+):\s*(.+)$/', trim($line), $match) === 1) {
                $key = strtolower(str_replace(' ', '_', trim((string)$match[1])));
                $info[$key] = trim((string)$match[2]);
            }
        }
        return $info;
    }

    private function normalizeMediaRelative(string $path): string
    {
        $path = rawurldecode(str_replace('\\', '/', trim($path)));
        return bms_zip_entry_name(ltrim(preg_replace('#/+#', '/', $path) ?? $path, '/'));
    }

    /** The entry named $entry, at most $maxBytes of it, or '' (bms_zip_read_entry()). */
    private function readZipEntry(ZipArchive $zip, string $entry, int $maxBytes): string
    {
        try {
            return bms_zip_read_entry($zip, $entry, $maxBytes);
        } catch (BmsZipEntryException $e) {
            return '';
        }
    }

    /** $name as an entry name (bms_zip_entry_name()), without a slash before it: '' when it is unsafe. */
    private function safeZipName(string $name): string
    {
        return bms_zip_entry_name(ltrim(trim(str_replace('\\', '/', $name)), '/'));
    }
}
