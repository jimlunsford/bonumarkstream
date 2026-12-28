<?php

require_once dirname(__DIR__) . '/importers.php';

class BMS_JsonImporter implements BMS_ImporterInterface
{
    /** The keys whose array or object holds the records, first to last. */
    private const RECORD_SETS = ['posts', 'items', 'entries', 'data', 'records'];
    /** The keys that make the file itself one record. */
    private const SINGLE_RECORD_KEYS = ['content', 'body', 'text', 'markdown'];
    /** The keys recordToItem() reads. */
    private const RECORD_KEYS = [
        'body', 'content', 'markdown', 'text', 'post_content', 'description_html',
        'title', 'name', 'post_title', 'subject',
        'slug', 'post_name', 'uri', 'id',
        'date', 'date_published', 'published_at', 'created_at', 'post_date', 'timestamp',
        'description', 'summary', 'excerpt', 'seo_description',
        'status', 'post_status', 'draft', 'is_draft', 'private', 'is_private', 'published', 'is_published', 'visibility',
        'featured_media', 'image', 'media', 'attachment', 'media_gallery',
        'tags', 'tag_names', 'keywords',
    ];

    /** @var list<string> the records whose date can't be read, by number with it */
    private array $undated = [];

    public function label(): string
    {
        return 'Generic JSON';
    }

    public function canImport(array $file): bool
    {
        $name = strtolower((string)($file['name'] ?? ''));
        return str_ends_with($name, '.json');
    }

    public function importPreview(array $file, ?BMS_ImportPreviewWriter $writer = null): BMS_ImportResult
    {
        $result = new BMS_ImportResult($this->label(), $writer);
        $path = (string)($file['tmp_name'] ?? '');
        $name = (string)($file['name'] ?? 'import.json');
        if ($path === '' || !bms_import_uploaded_file_is_readable($path)) {
            $result->addError('Uploaded JSON file could not be read.');
            return $result;
        }

        // The file is read twice, a value at a time, so memory does not grow
        // with it: first to check that it is JSON and find its records, then
        // to read them.
        try {
            $records = $this->findRecords($path);
        } catch (BMS_JsonStreamError) {
            $result->addError('The uploaded JSON file is not valid JSON.');
            return $result;
        }
        if ($records['count'] === 0) {
            $result->addError('No importable post records were found in the JSON file.');
            return $result;
        }

        $this->undated = [];
        $skippedEmpty = 0;
        $skippedInvalid = 0;
        foreach ($this->readRecords($path, $records) as $index => $record) {
            if (!is_array($record)) {
                $skippedInvalid++;
                continue;
            }
            $item = $this->recordToItem($record, $name, $index + 1);
            if (trim($item->body) === '' && trim($item->featuredMedia) === '') {
                $skippedEmpty++;
                continue;
            }
            $result->addItem($item);
        }

        $result->addWarning('Prepared ' . number_format($result->itemCount()) . ' JSON record(s) for import.');
        $result->addNotPublicWarning();
        if ($this->undated !== []) {
            $result->addWarning(count($this->undated) . ' JSON record(s) have a date that can\'t be read, so they get the time of the import: ' . implode(', ', array_slice($this->undated, 0, 5)) . (count($this->undated) > 5 ? ', and others' : '') . '.');
        }
        if ($skippedInvalid > 0) {
            $result->addWarning('Skipped ' . $skippedInvalid . ' JSON record(s) because they were not objects.');
        }
        if ($skippedEmpty > 0) {
            $result->addWarning('Skipped ' . $skippedEmpty . ' JSON record(s) because they had no body or media reference.');
        }
        if (!$result->hasItems()) {
            $result->addError('No importable JSON records were found after filtering empty or invalid records.');
        }

        return $result;
    }

    /**
     * Check the whole file and find its records, as json_decode() would:
     * the array the file is; the array or object under the first of posts,
     * items, entries, data, and records that holds one; an object whose keys
     * are 0, 1, 2, and so on; or the file itself, as one record, when it has
     * a content, body, text, or markdown value. A repeated key's last value
     * counts.
     *
     * @return array{shape:string,member:int,count:int} shape is "array" (the
     *     file is the array), "under" (the value of the member at index
     *     member), "members", or "record"
     */
    private function findRecords(string $path): array
    {
        $handle = fopen($path, 'rb');
        if (!$handle) {
            throw new BMS_JsonStreamError('The file could not be opened.');
        }
        try {
            $stream = new BMS_JsonStream($handle);
            $first = $stream->peek();
            if ($first === '[') {
                $count = $stream->check();
                $stream->finish();
                return ['shape' => 'array', 'member' => 0, 'count' => $count];
            }
            if ($first !== '{') {
                throw new BMS_JsonStreamError('The file is not a JSON object or array.');
            }
            $stream->enter();
            /** @var array<string,array{member:int,array:bool,count:int}> $sets the last value under each of RECORD_SETS */
            $sets = [];
            /** @var array<string,bool> $recordKeys whether the last value under each of SINGLE_RECORD_KEYS is not null */
            $recordKeys = [];
            // As array_is_list() after json_decode(): the keys, in the order
            // each first appears, are 0, 1, 2, and so on.
            $next = 0;
            $listLike = true;
            for ($member = 0; ($key = $stream->nextKey()) !== null; $member++) {
                if ($listLike && $key === (string)$next) {
                    $next++;
                } elseif ($listLike) {
                    $listLike = preg_match('/^(0|[1-9][0-9]{0,17})$/', $key) === 1 && (int)$key < $next;
                }
                $value = $stream->peek();
                if (in_array($key, self::RECORD_SETS, true)) {
                    $sets[$key] = ['member' => $member, 'array' => $value === '{' || $value === '[', 'count' => $stream->check()];
                } else {
                    $stream->check();
                }
                if (in_array($key, self::SINGLE_RECORD_KEYS, true)) {
                    $recordKeys[$key] = $value !== 'n';
                }
            }
            $stream->finish();
            foreach (self::RECORD_SETS as $key) {
                if (!empty($sets[$key]['array'])) {
                    return ['shape' => 'under', 'member' => $sets[$key]['member'], 'count' => $sets[$key]['count']];
                }
            }
            if ($listLike) {
                return ['shape' => 'members', 'member' => 0, 'count' => $member];
            }
            return ['shape' => 'record', 'member' => 0, 'count' => in_array(true, $recordKeys, true) ? 1 : 0];
        } finally {
            fclose($handle);
        }
    }

    /**
     * The records findRecords() found, one at a time, each under its index.
     *
     * @param array{shape:string,member:int,count:int} $records
     * @return Generator<int,mixed>
     */
    private function readRecords(string $path, array $records): Generator
    {
        $handle = fopen($path, 'rb');
        if (!$handle) {
            throw new RuntimeException('The JSON file could not be opened again.');
        }
        try {
            $stream = new BMS_JsonStream($handle);
            $stream->enter();
            if ($records['shape'] === 'array') {
                for ($index = 0; $stream->nextElement(); $index++) {
                    yield $index => $stream->decode();
                }
                return;
            }
            if ($records['shape'] === 'record') {
                // Only the values recordToItem() reads are kept.
                $record = [];
                while (($key = $stream->nextKey()) !== null) {
                    if (in_array($key, self::RECORD_KEYS, true)) {
                        $record[$key] = $stream->decode();
                    } else {
                        $stream->skip();
                    }
                }
                yield 0 => $record;
                return;
            }
            for ($member = 0; $stream->nextKey() !== null; $member++) {
                if ($records['shape'] === 'members') {
                    yield $member => $stream->decode();
                } elseif ($member < $records['member']) {
                    $stream->skip();
                } else {
                    $index = 0;
                    if ($stream->enter() === '[') {
                        while ($stream->nextElement()) {
                            yield $index++ => $stream->decode();
                        }
                    } else {
                        while ($stream->nextKey() !== null) {
                            yield $index++ => $stream->decode();
                        }
                    }
                    return;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /** @param array<string,mixed> $record */
    private function recordToItem(array $record, string $sourceName, int $index): BMS_ImportItem
    {
        [$bodyKey, $body] = $this->firstField($record, ['body', 'content', 'markdown', 'text', 'post_content', 'description_html']);
        $body = $this->bodyMarkdown($bodyKey, $body);
        $title = $this->firstString($record, ['title', 'name', 'post_title', 'subject']);
        $slug = $this->firstString($record, ['slug', 'post_name', 'uri', 'id']);
        $dateRaw = $this->firstString($record, ['date', 'date_published', 'published_at', 'created_at', 'post_date', 'timestamp']);
        $description = $this->firstString($record, ['description', 'summary', 'excerpt', 'seo_description']);
        $status = $this->firstString($record, ['status', 'post_status']);
        $featuredMedia = $this->firstString($record, ['featured_media', 'image', 'media', 'attachment']);
        $mediaGallery = bms_normalize_media_gallery(is_array($record['media_gallery'] ?? null) ? $record['media_gallery'] : [], $featuredMedia);
        $tags = $this->termsFromRecord($record);

        if (trim($title) === '') {
            $title = 'Imported post ' . $index;
        }
        $dates = bms_import_date_fields(bms_import_utc_instant($dateRaw), $dateRaw);

        $notPublic = bms_import_not_public_reason(['status' => $status] + $record);
        $item = bms_import_make_item([
            'title' => $title,
            'slug' => $slug,
            'body' => $body,
            'date' => $dates['date'],
            'created_at' => $dates['created_at'],
            'description' => $description,
            'status' => bms_import_normalize_status($status),
            'source' => $sourceName . ' #' . $index,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'tags' => $tags,
            'meta' => [
                'published_at' => $dates['published_at'],
                'source_not_public' => $notPublic !== '' ? '1' : '',
                'unpublished_draft' => strtolower(trim($status)) === 'draft' && $this->firstString($record, ['date_published', 'published_at']) === '' ? '1' : '',
            ],
        ]);
        if ($dates['published_at'] === '' && $dateRaw !== '') {
            $item->warnings[] = bms_import_date_unread_text($dateRaw);
            $this->undated[] = '#' . $index . ' (' . bms_text_substr($dateRaw, 0, 40) . ')';
        }
        if ($notPublic !== '') {
            $item->warnings[] = 'This record ' . $notPublic . '. ' . bms_import_stays_draft_text($item);
        }
        return $item;
    }

    /**
     * A record's body as Markdown. The markdown field is Markdown and the
     * text field plain text: both are kept as written, since the public page
     * shows "<", ">", and "&" in them as written, so "Vec<T>" and "I <3
     * this" stay. Any other field may be HTML. HTML laid out in blocks
     * becomes Markdown blocks (BMS_HtmlMarkdown); otherwise its links and
     * images become Markdown links and images, its other tags are taken
     * out, and each line break (<br>) stays a line break.
     */
    private function bodyMarkdown(string $key, string $body): string
    {
        if ($key === 'markdown' || $key === 'text') {
            return $body;
        }
        if (BMS_HtmlMarkdown::hasBlocks($body)) {
            return BMS_HtmlMarkdown::markdown($body);
        }
        // Each line break waits under a key that text cannot spell, with the
        // new line it ends, until the tags are out.
        $break = 'bmsbreak' . bin2hex(random_bytes(8));
        $body = preg_replace('#<br\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>[ \t]*(?:\r\n|\n|\r)?#i', $break . "\n", $body) ?? $body;
        $body = BMS_HtmlMarkdown::linksAndImages($body, $break);
        $body = trim(html_entity_decode(bms_html_strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return trim(BMS_HtmlMarkdown::settled(BMS_HtmlMarkdown::lineBreaks($body, $break)));
    }

    /** @param array<string,mixed> $record @param list<string> $keys */
    private function firstString(array $record, array $keys): string
    {
        return $this->firstField($record, $keys)[1];
    }

    /**
     * The first of $keys the record has, with its value: a scalar, or the
     * url of an object; ['', ''] when it has none of them.
     *
     * @param array<string,mixed> $record
     * @param list<string> $keys
     * @return array{0:string,1:string}
     */
    private function firstField(array $record, array $keys): array
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $record)) {
                continue;
            }
            $value = $record[$key];
            if (is_scalar($value)) {
                return [$key, trim((string)$value)];
            }
            if (is_array($value) && isset($value['url']) && is_scalar($value['url'])) {
                return [$key, trim((string)$value['url'])];
            }
        }
        return ['', ''];
    }

    /** @param array<string,mixed> $record @return list<string> */
    private function termsFromRecord(array $record): array
    {
        foreach (['tags', 'tag_names', 'keywords'] as $key) {
            if (!isset($record[$key])) {
                continue;
            }
            $value = $record[$key];
            if (is_string($value)) {
                return bms_normalize_terms($value);
            }
            if (is_array($value)) {
                return bms_normalize_terms($value);
            }
        }
        return [];
    }
}
