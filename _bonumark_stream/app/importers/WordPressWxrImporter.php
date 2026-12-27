<?php

require_once dirname(__DIR__) . '/importers.php';

class BMS_WordPressWxrImporter implements BMS_ImporterInterface
{
    public function label(): string
    {
        return 'WordPress WXR';
    }

    public function canImport(array $file): bool
    {
        $name = strtolower((string)($file['name'] ?? ''));
        if (!str_ends_with($name, '.xml')) {
            return false;
        }

        $path = (string)($file['tmp_name'] ?? '');
        if ($path === '' || !bms_import_uploaded_file_is_readable($path)) {
            return false;
        }

        $handle = fopen($path, 'rb');
        if (!$handle) {
            return false;
        }
        $sample = (string)fread($handle, 65536);
        fclose($handle);

        return str_contains($sample, '<wp:wxr_version')
            || str_contains($sample, 'xmlns:wp="http://wordpress.org/export/')
            || str_contains($sample, '<wp:post_type>');
    }

    public function importPreview(array $file, ?BMS_ImportPreviewWriter $writer = null): BMS_ImportResult
    {
        $result = new BMS_ImportResult($this->label(), $writer);
        $path = (string)($file['tmp_name'] ?? '');
        $name = (string)($file['name'] ?? 'wordpress-export.xml');
        if ($path === '' || !bms_import_uploaded_file_is_readable($path)) {
            $result->addError('Uploaded WordPress export file could not be read.');
            return $result;
        }

        $facts = $this->fileFacts($path);
        if ($facts['empty']) {
            $result->addError('The uploaded WordPress export file is empty.');
            return $result;
        }

        if (!$facts['wordpress']) {
            $result->addError('The uploaded XML file does not look like a WordPress export. Use the XML file from Tools > Export in WordPress.');
            return $result;
        }

        // The export is read an item at a time, twice, so memory does not
        // grow with it: first for the attachments featured images name, then
        // for the posts. A well-formed export is read with XMLReader. One that
        // is not, as WordPress sometimes writes, is read as text, as before.
        $xml = class_exists('XMLReader') && class_exists('DOMDocument');
        try {
            [$itemCount, $attachments] = $this->scanItems($this->items($path, $xml));
        } catch (BMS_WxrXmlError) {
            $xml = false;
            [$itemCount, $attachments] = $this->scanItems($this->items($path, false));
        }
        if ($itemCount === 0) {
            $result->addError('No WordPress export items were found in the XML file.');
            return $result;
        }

        $featuredImageCount = 0;
        $remoteImageReferenceCount = 0;
        $skippedNonPosts = 0;
        $skippedStatuses = 0;
        $passwordProtected = 0;
        /** @var array<string,int> posts that are not public in WordPress, by status */
        $notPublic = [];

        foreach ($this->items($path, $xml) as $index => $xmlItem) {
            $postType = trim($this->childValue($xmlItem, 'wp:post_type'));
            if ($postType !== 'post') {
                $skippedNonPosts++;
                continue;
            }

            $wpStatus = strtolower(trim($this->childValue($xmlItem, 'wp:status')));
            if (in_array($wpStatus, ['trash', 'auto-draft', 'inherit'], true)) {
                $skippedStatuses++;
                continue;
            }

            $item = $this->postToItem($xmlItem, $attachments, $name, $index + 1);
            if ($item->featuredMedia !== '') {
                $featuredImageCount++;
                if (bms_import_is_remote_http_url($item->featuredMedia)) {
                    $remoteImageReferenceCount++;
                }
            }
            $remoteImageReferenceCount += count(bms_import_extract_remote_image_urls($item->body));

            if (trim($item->body) === '' && trim($item->featuredMedia) === '') {
                $result->addWarning($this->textTooLarge($xmlItem)
                    ? 'Skipped WordPress post ' . ($index + 1) . $this->postName($xmlItem) . ' because it is too large to read (' . bms_format_bytes(strlen($xmlItem), 'megabytes') . ').'
                    : 'Skipped WordPress post ' . ($index + 1) . ' because it had no importable body or featured image.');
                continue;
            }

            if ($item->metaValue('password_protected') === '1') {
                $passwordProtected++;
            }
            if ($item->metaValue('source_not_public') === '1') {
                $notPublic[$wpStatus] = ($notPublic[$wpStatus] ?? 0) + 1;
            }
            $result->addItem($item);
        }

        $result->addWarning('Prepared ' . number_format($result->itemCount()) . ' WordPress post(s) for import.');
        if ($featuredImageCount > 0) {
            $result->addWarning('Detected ' . $featuredImageCount . ' WordPress featured image reference(s). Choose Import media into Media during confirmation to copy supported images into Bonumark Stream.');
        }
        $curlWarning = $remoteImageReferenceCount > 0 ? bms_import_remote_media_curl_warning('WordPress') : '';
        if ($curlWarning !== '') {
            $result->addWarning($curlWarning);
        }
        if ($skippedNonPosts > 0) {
            $result->addWarning('Skipped ' . $skippedNonPosts . ' non-post WordPress item(s), including pages, revisions, menu items, and attachments used only for media URL lookup.');
        }
        if ($skippedStatuses > 0) {
            $result->addWarning('Skipped ' . $skippedStatuses . ' trashed, inherited, or auto-draft WordPress item(s).');
        }
        if ($passwordProtected > 0) {
            $result->addWarning($passwordProtected . ' WordPress post(s) have a password. Bonumark Stream has no post passwords, so they import as drafts, whatever status you choose below, and stay private until you publish them.');
        }
        if ($notPublic !== []) {
            $total = array_sum($notPublic);
            $private = isset($notPublic['private']);
            $counts = [];
            foreach (['private', 'draft', 'pending', 'future'] as $wpStatus) {
                if (isset($notPublic[$wpStatus])) {
                    $counts[] = $notPublic[$wpStatus] . ' ' . $this->wordPressStatusCountLabel($wpStatus);
                    unset($notPublic[$wpStatus]);
                }
            }
            if ($notPublic !== []) {
                $counts[] = array_sum($notPublic) . ' ' . $this->wordPressStatusCountLabel('');
            }
            $result->addWarning($total . ' WordPress post(s) are not public in WordPress (' . implode(', ', $counts) . '), so they import as drafts, whatever status you choose below, and stay private until you publish them.'
                . ($private ? ' The address of a private one comes from WordPress: check Slug before you publish it.' : ''));
        }
        if (!$result->hasItems()) {
            $result->addError('No importable WordPress posts were found. Bonumark Stream imports WordPress posts, not pages, attachments, revisions, or menus.');
        }

        return $result;
    }

    private function looksLikeWordPressExport(string $xml): bool
    {
        return str_contains($xml, '<wp:wxr_version')
            || str_contains($xml, 'xmlns:wp="http://wordpress.org/export/')
            || str_contains($xml, '<wp:post_type>');
    }

    /**
     * Whether the export holds anything but whitespace, and whether it names
     * WordPress, read a piece at a time.
     *
     * @return array{empty:bool,wordpress:bool}
     */
    private function fileFacts(string $path): array
    {
        $handle = fopen($path, 'rb');
        $empty = true;
        $tail = '';
        try {
            while ($handle && ($chunk = fread($handle, 1048576)) !== false && $chunk !== '') {
                if ($empty && strspn($chunk, " \t\n\r\0\x0B") < strlen($chunk)) {
                    $empty = false;
                }
                // The end of the last piece, for a marker split between two.
                $joined = $tail . $chunk;
                if ($this->looksLikeWordPressExport($joined)) {
                    return ['empty' => false, 'wordpress' => true];
                }
                $tail = substr($joined, -64);
            }
        } finally {
            if ($handle) {
                fclose($handle);
            }
        }
        return ['empty' => $empty, 'wordpress' => false];
    }

    /**
     * The export's items, one at a time, each as the XML between its <item>
     * and </item> tags, under its index among all items.
     *
     * @return Generator<int,string>
     */
    private function items(string $path, bool $xml): Generator
    {
        return $xml ? $this->xmlItems($path) : $this->textItems($path);
    }

    /**
     * The items of a well-formed export, read with XMLReader. Throws
     * BMS_WxrXmlError where the export is not well-formed XML, before the
     * item it is in.
     *
     * @return Generator<int,string>
     */
    private function xmlItems(string $path): Generator
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader();
        $opened = false;
        try {
            // No network, external entities, or DTDs; libxml's size and
            // entity limits stay on, and an export past them is read as text.
            $opened = $reader->open($path, null, LIBXML_NONET);
            if (!$opened) {
                throw new BMS_WxrXmlError('The export could not be opened as XML.');
            }
            $index = 0;
            $more = $reader->read();
            while (true) {
                $this->checkXml();
                if (!$more) {
                    return;
                }
                if ($reader->nodeType !== XMLReader::ELEMENT || strcasecmp($reader->name, 'item') !== 0) {
                    $more = $reader->read();
                    continue;
                }
                $dom = new DOMDocument('1.0', 'UTF-8');
                // An item that is not well-formed also raises a PHP warning;
                // checkXml() reports it.
                $node = @$reader->expand($dom);
                $this->checkXml();
                if (!$node) {
                    throw new BMS_WxrXmlError('An item could not be read.');
                }
                // As written, with each empty element's closing tag, so the
                // fields read as they do from the export's text.
                $inner = '';
                foreach ($node->childNodes as $child) {
                    $inner .= (string)$dom->saveXML($child, LIBXML_NOEMPTYTAG);
                }
                unset($dom, $node);
                libxml_use_internal_errors($previous);
                yield $index++ => $inner;
                $previous = libxml_use_internal_errors(true);
                libxml_clear_errors();
                $more = $reader->next();
            }
        } finally {
            if ($opened) {
                $reader->close();
            }
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Throw BMS_WxrXmlError when libxml has met an error since the last check; warnings pass. */
    private function checkXml(): void
    {
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) {
                libxml_clear_errors();
                throw new BMS_WxrXmlError('The export is not well-formed XML at line ' . (int)$error->line . '.');
            }
        }
        libxml_clear_errors();
    }

    /**
     * The items of an export read as text, as the pattern
     * <item\b[^>]*>(.*?)</item>, ignoring case, finds them: "<item" not
     * followed by a letter, digit, or underscore, the rest of its tag, then
     * the text up to the next "</item>". An export that is not well-formed
     * XML imports as it did before.
     *
     * @return Generator<int,string>
     */
    private function textItems(string $path): Generator
    {
        $scanner = new BMS_WxrTextScanner($path);
        try {
            $index = 0;
            $from = 0;
            while (($start = $scanner->find('<item', $from)) >= 0) {
                $next = $scanner->read($start + 5, 1);
                if ($next !== '' && preg_match('/\w/', $next) === 1) {
                    $from = $start + 1;
                    continue;
                }
                $open = $scanner->find('>', $start + 5);
                $close = $open >= 0 ? $scanner->find('</item>', $open + 1) : -1;
                if ($close < 0) {
                    return;
                }
                yield $index++ => $scanner->read($open + 1, $close - $open - 1);
                $from = $close + 7;
            }
        } finally {
            $scanner->close();
        }
    }

    /**
     * Count the items and find the URL of each attachment, by its id, for
     * the featured images posts name.
     *
     * @param iterable<int,string> $items
     * @return array{0:int,1:array<string,string>}
     */
    private function scanItems(iterable $items): array
    {
        $count = 0;
        $attachments = [];
        foreach ($items as $xmlItem) {
            $count++;
            if (trim($this->childValue($xmlItem, 'wp:post_type')) !== 'attachment') {
                continue;
            }
            $id = trim($this->childValue($xmlItem, 'wp:post_id'));
            $url = trim($this->childValue($xmlItem, 'wp:attachment_url'));
            if ($id !== '' && $url !== '') {
                $attachments[$id] = $url;
            }
        }
        return [$count, $attachments];
    }

    /** @param array<string,string> $attachments attachment URLs by id */
    private function postToItem(string $xmlItem, array $attachments, string $sourceName, int $index): BMS_ImportItem
    {
        $postId = trim($this->childValue($xmlItem, 'wp:post_id'));
        $title = trim($this->childValue($xmlItem, 'title'));
        if ($title === '') {
            $title = 'Imported WordPress post ' . $index;
        }

        $slug = trim($this->childValue($xmlItem, 'wp:post_name'));
        $dateRaw = trim($this->childValue($xmlItem, 'wp:post_date'));
        if ($dateRaw === '' || str_starts_with($dateRaw, '0000-00-00')) {
            $dateRaw = trim($this->childValue($xmlItem, 'pubDate'));
        }
        // post_date is the clock of the WordPress site, whose timezone the
        // export does not name. post_date_gmt is the same moment in UTC; a
        // draft that was never published has none.
        $dates = bms_import_date_fields(bms_import_utc_instant(trim($this->childValue($xmlItem, 'wp:post_date_gmt')), bms_utc_timezone()), $dateRaw);

        $contentHtml = trim($this->childHtml($xmlItem, 'content:encoded'));
        if ($contentHtml === '') {
            $contentHtml = trim($this->childHtml($xmlItem, 'description'));
        }

        $body = $this->htmlToMarkdown($contentHtml);
        $featuredId = $this->featuredImageId($xmlItem);
        $featuredImage = $featuredId !== '' ? (string)($attachments[$featuredId] ?? '') : '';

        $description = $this->htmlToPlainText(trim($this->childHtml($xmlItem, 'excerpt:encoded')));
        if ($description === '') {
            $description = $this->htmlToPlainText(trim($this->childHtml($xmlItem, 'description')));
        }

        $terms = $this->termsFromItem($xmlItem);
        $wordPressStatus = strtolower(trim($this->childValue($xmlItem, 'wp:status')));
        $status = $this->normalizeWordPressStatus($wordPressStatus);
        // WordPress shows everyone only a published post. A private, draft,
        // pending, or scheduled post must not become public here, whatever
        // status the owner chooses for the import.
        $notPublic = $status !== 'published';
        // A private post keeps its WordPress date, so it counts as one that
        // was out, and the address WordPress made for it stays.
        $private = $wordPressStatus === 'private';
        // WordPress shows a post with a password only to readers who enter it.
        // Bonumark has no post passwords, so the post must not become public.
        $passwordProtected = $this->childValue($xmlItem, 'wp:post_password') !== '';
        if ($passwordProtected) {
            $status = 'draft';
        }
        $author = trim($this->childValue($xmlItem, 'dc:creator'));
        $source = $sourceName . ' post';
        if ($postId !== '') {
            $source .= ' #' . $postId;
        } else {
            $source .= ' ' . $index;
        }

        $item = bms_import_make_item([
            'title' => $title,
            'slug' => $slug,
            'body' => $body,
            'date' => $dates['date'],
            'created_at' => $dates['created_at'],
            'description' => $description,
            'status' => $status,
            'source' => $source,
            'featured_media' => $featuredImage,
            'tags' => $terms,
            'meta' => ['published_at' => $dates['published_at'], 'password_protected' => $passwordProtected ? '1' : '', 'source_not_public' => $notPublic ? '1' : '', 'source_private' => $private ? '1' : '',
                'media_missing' => $featuredId !== '' && $featuredImage === '' ? 'Could not import media: the file doesn\'t hold the featured image (WordPress attachment ' . $featuredId . ').' : ''],
        ]);
        if ($featuredId !== '' && $featuredImage === '') {
            $item->warnings[] = 'Its featured image is not in this file: export All content in WordPress to bring it along.';
        }

        if ($notPublic) {
            $item->warnings[] = 'This post is ' . $this->wordPressStatusPhrase($wordPressStatus) . ' in WordPress. It imports as a draft, whatever status you choose.'
                . ($private ? ' Its address comes from WordPress: check Slug before you publish it.' : '');
        }
        if ($passwordProtected) {
            $item->warnings[] = 'This post has a password in WordPress. It imports as a draft, whatever status you choose.';
        }

        $remoteImages = bms_import_extract_remote_image_urls($body);
        if ($remoteImages) {
            $item->warnings[] = count($remoteImages) . ' inline remote image reference(s) detected. Choose Import media into Media during confirmation to copy supported images into Bonumark Stream.';
        }
        if ($featuredImage !== '') {
            $item->warnings[] = 'WordPress featured image detected and will be imported as featured media when media import is selected.';
        }
        if ($author !== '') {
            $item->warnings[] = 'Original WordPress author: ' . $author . '.';
        }

        return $item;
    }

    /** The pattern that reads the first $tag element of an item. */
    private function fieldPattern(string $tag): string
    {
        $quoted = preg_quote($tag, '#');
        return '#<' . $quoted . '\b[^>]*>(.*?)</' . $quoted . '>#is';
    }

    private function childValue(string $xml, string $tag): string
    {
        if (preg_match($this->fieldPattern($tag), $xml, $match) !== 1) {
            return '';
        }
        return $this->decodeXmlValue((string)$match[1]);
    }

    /**
     * The HTML of an item's $tag field, such as a post's content. A CDATA
     * section, in which WordPress writes it, holds the HTML as written, and
     * is kept so; other text is XML, whose entities are decoded once.
     * Decoding the HTML too, as childValue() does, would turn the post's own
     * "&lt;" into a "<", and "Vec&lt;T&gt;" into a tag.
     */
    private function childHtml(string $xml, string $tag): string
    {
        if (preg_match($this->fieldPattern($tag), $xml, $match) !== 1) {
            return '';
        }
        $value = trim((string)$match[1]);
        $html = '';
        $at = 0;
        while (($start = strpos($value, '<![CDATA[', $at)) !== false && ($end = strpos($value, ']]>', $start + 9)) !== false) {
            $html .= html_entity_decode(substr($value, $at, $start - $at), ENT_QUOTES | ENT_HTML5, 'UTF-8') . substr($value, $start + 9, $end - $start - 9);
            $at = $end + 3;
        }
        return $html . html_entity_decode(substr($value, $at), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Whether a post's text is too large for this server to read. The
     * pattern that reads a field stops at PCRE's limits, which a field of
     * about 1 MB reaches with PHP's default pcre.backtrack_limit, and then
     * reads as empty.
     */
    private function textTooLarge(string $xmlItem): bool
    {
        foreach (['content:encoded', 'description'] as $tag) {
            if (preg_match($this->fieldPattern($tag), $xmlItem) === false) {
                return true;
            }
        }
        return false;
    }

    /** The post's title, or its slug, as ', "Title",' for a warning; '' when it has neither. */
    private function postName(string $xmlItem): string
    {
        $name = $this->htmlToPlainText($this->childValue($xmlItem, 'title'));
        if ($name === '') {
            $name = trim($this->childValue($xmlItem, 'wp:post_name'));
        }
        return $name !== '' ? ', "' . bms_stream_limit_text($name, 80) . '",' : '';
    }

    private function decodeXmlValue(string $value): string
    {
        $value = trim($value);
        if (str_starts_with($value, '<![CDATA[') && str_ends_with($value, ']]>')) {
            $value = substr($value, 9, -3);
        }
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function normalizeWordPressStatus(string $status): string
    {
        $status = strtolower(trim($status));
        return $status === 'publish' || $status === 'published' ? 'published' : 'draft';
    }

    /** How a post that is not public in WordPress is described, as in "This post is private". */
    private function wordPressStatusPhrase(string $status): string
    {
        return match ($status) {
            'private' => 'private',
            'draft' => 'a draft',
            'pending' => 'pending review',
            'future' => 'scheduled',
            default => 'not published',
        };
    }

    /** How a number of posts that are not public in WordPress is described, as in "2 private". */
    private function wordPressStatusCountLabel(string $status): string
    {
        return match ($status) {
            'private' => 'private',
            'draft' => 'draft',
            'pending' => 'pending review',
            'future' => 'scheduled',
            default => 'not published',
        };
    }

    /** @return list<string> */
    private function termsFromItem(string $xmlItem): array
    {
        $terms = [];
        $matched = preg_match_all('#<category\b[^>]*>(.*?)</category>#is', $xmlItem, $matches);
        if ($matched === false || $matched === 0) {
            return [];
        }
        foreach ($matches[1] as $rawTerm) {
            $term = trim($this->decodeXmlValue((string)$rawTerm));
            if ($term === '') {
                continue;
            }
            $terms[] = $term;
        }
        return bms_normalize_terms($terms);
    }

    /** The id of a post's featured image, or ''. */
    private function featuredImageId(string $xmlItem): string
    {
        $thumbnailId = '';
        $matched = preg_match_all('#<wp:postmeta\b[^>]*>(.*?)</wp:postmeta>#is', $xmlItem, $matches);
        if ($matched !== false && $matched > 0) {
            foreach ($matches[1] as $meta) {
                $key = trim($this->childValue((string)$meta, 'wp:meta_key'));
                if ($key === '_thumbnail_id') {
                    $thumbnailId = trim($this->childValue((string)$meta, 'wp:meta_value'));
                    break;
                }
            }
        }
        return $thumbnailId;
    }

    private function htmlToMarkdown(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        $html = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', '', $html) ?? $html;
        // Each step below writes Markdown from decoded text, as HTML text
        // (markdownAsHtml()), so the steps after it read a "<" in it as text.
        $html = preg_replace_callback('#<img\b([^>]*)>#i', function ($matches): string {
            $src = $this->attributeValue((string)$matches[1], 'src');
            if ($src === '') {
                return '';
            }
            $alt = $this->attributeValue((string)$matches[1], 'alt');
            return "\n\n" . $this->markdownAsHtml('![' . $this->markdownLinkText($alt !== '' ? $alt : 'Image') . '](' . $src . ')') . "\n\n";
        }, $html) ?? $html;

        $html = preg_replace_callback('#<a\b([^>]*)>(.*?)</a>#is', function ($matches): string {
            $href = $this->attributeValue((string)$matches[1], 'href');
            $label = $this->htmlToPlainText((string)$matches[2]);
            if ($href === '' || $label === '') {
                return $this->markdownAsHtml($label);
            }
            return $this->markdownAsHtml('[' . $this->markdownLinkText($label) . '](' . $href . ')');
        }, $html) ?? $html;

        // Headings from h6 to h1. The loop counts up and the level is worked
        // out from it: PHP's JIT miscompiled loops that count down
        // (docs/COMPATIBILITY.md).
        for ($step = 0; $step < 6; $step++) {
            $level = 6 - $step;
            $html = preg_replace_callback('#<h' . $level . '\b[^>]*>(.*?)</h' . $level . '>#is', function ($matches) use ($level): string {
                $text = $this->htmlToPlainText((string)$matches[1]);
                return $text !== '' ? "\n\n" . $this->markdownAsHtml(str_repeat('#', $level) . ' ' . $text) . "\n\n" : '';
            }, $html) ?? $html;
        }

        // Lists, tables, and definition lists keep their structure: each is
        // written as Markdown here (BMS_HtmlMarkdown), held under a key, and
        // put back once the rest of the post is text.
        $structures = [];
        $key = 'bmsstructure' . bin2hex(random_bytes(8));
        $html = BMS_HtmlMarkdown::replaceStructures($html, static function (string $markdown) use (&$structures, $key): string {
            if ($markdown === '') {
                return "\n\n";
            }
            $held = $key . 'n' . count($structures) . 'x';
            $structures[$held] = $markdown;
            return "\n\n" . $held . "\n\n";
        });

        // A list item outside a list.
        $html = preg_replace_callback('#<li\b[^>]*>(.*?)</li>#is', function ($matches): string {
            $text = $this->htmlToPlainText((string)$matches[1]);
            return $text !== '' ? "\n" . $this->markdownAsHtml('- ' . $text) : '';
        }, $html) ?? $html;

        // A line break, with the new line written after it, waits under a key
        // that text cannot spell until the text is laid out, and is then
        // written as two spaces at the end of its line (lineBreaks()).
        $break = 'bmsbreak' . bin2hex(random_bytes(8));
        $html = preg_replace('#<br\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>[ \t]*(?:\r\n|\n|\r)?#i', $break . "\n", $html) ?? $html;
        $html = preg_replace('#</(p|div|section|article|blockquote|ul|ol)>#i', "\n\n", $html) ?? $html;
        $html = preg_replace('#<(p|div|section|article|blockquote|ul|ol)[^>]*>#i', "\n\n", $html) ?? $html;
        $html = bms_html_strip_tags(bms_html_block_spaces($html));
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = preg_replace('/[ \t]+/', ' ', $html) ?? $html;
        $html = preg_replace('/\n[ \t]+/', "\n", $html) ?? $html;
        $html = preg_replace('/\n{3,}/', "\n\n", $html) ?? $html;
        $html = BMS_HtmlMarkdown::lineBreaks(trim($html), $break);
        $html = preg_replace('/\n{3,}/', "\n\n", $html) ?? $html;

        return strtr(trim($html), $structures);
    }

    /** $html as one line of text. A "<" that begins no tag stays, with the text after it (bms_html_strip_tags()). */
    private function htmlToPlainText(string $html): string
    {
        $html = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $text = bms_html_strip_tags(bms_html_block_spaces($html));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        return trim($text);
    }

    private function attributeValue(string $attributes, string $name): string
    {
        if (preg_match('/\b' . preg_quote($name, '/') . '\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attributes, $match) !== 1) {
            return '';
        }
        return html_entity_decode((string)($match[2] ?? $match[3] ?? $match[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Markdown written from decoded text, as HTML text: "&", "<", and ">"
     * become entities, which htmlToMarkdown() decodes last. So "I <3 this"
     * in a heading, a link's text, or an image's alt text stays text through
     * the steps that remove tags, and "Vec<T>" is not read as a tag.
     */
    private function markdownAsHtml(string $markdown): string
    {
        return strtr($markdown, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    }

    private function markdownLinkText(string $text): string
    {
        $text = str_replace(["\r", "\n"], ' ', trim($text));
        $text = str_replace(['[', ']'], ['\\[', '\\]'], $text);
        return $text !== '' ? $text : 'Link';
    }
}

/** An export BMS_WordPressWxrImporter reads with XMLReader is not well-formed XML. */
final class BMS_WxrXmlError extends RuntimeException
{
}

/**
 * Finds text in a file a piece at a time, ignoring ASCII case, and reads the
 * bytes between, for BMS_WordPressWxrImporter's text reader. Each search
 * starts at or after the last one, so only one piece of the file is held.
 */
final class BMS_WxrTextScanner
{
    private const CHUNK_BYTES = 1048576;

    /** @var resource */
    private $search;
    /** @var resource */
    private $read;
    /** The bytes of the file from $start, in lower case; the search handle is at its end. */
    private string $window = '';
    private int $start = 0;
    private bool $ended = false;

    public function __construct(string $path)
    {
        $search = fopen($path, 'rb');
        $read = $search ? fopen($path, 'rb') : false;
        if (!$search || !$read) {
            if ($search) {
                fclose($search);
            }
            throw new RuntimeException('The WordPress export could not be opened.');
        }
        $this->search = $search;
        $this->read = $read;
    }

    public function close(): void
    {
        fclose($this->search);
        fclose($this->read);
    }

    /** Where the first $needle, in lower case, starts at or after $from; -1 when it is not found. */
    public function find(string $needle, int $from): int
    {
        if ($from < $this->start) {
            throw new LogicException('BMS_WxrTextScanner searches only forward.');
        }
        while (true) {
            $offset = $from - $this->start;
            if ($offset <= strlen($this->window)) {
                $found = strpos($this->window, $needle, $offset);
                if ($found !== false) {
                    return $this->start + $found;
                }
            }
            if ($this->ended) {
                return -1;
            }
            // Keep only what could still start the needle.
            $drop = min(strlen($this->window), max($offset, strlen($this->window) - strlen($needle) + 1));
            $this->window = substr($this->window, $drop);
            $this->start += $drop;
            // What was let go has been searched.
            $from = max($from, $this->start);
            $chunk = fread($this->search, self::CHUNK_BYTES);
            if ($chunk === false || $chunk === '') {
                $this->ended = true;
                continue;
            }
            $this->window .= strtr($chunk, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
        }
    }

    /** $length bytes of the file at $offset, as they are. */
    public function read(int $offset, int $length): string
    {
        if ($length <= 0 || fseek($this->read, $offset) !== 0) {
            return '';
        }
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($this->read, min(self::CHUNK_BYTES, $length - strlen($data)));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }
}
