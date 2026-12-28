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
        $missingMedia = 0;
        $addressesByDate = 0;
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

            // A post left with nothing because the file doesn't hold its
            // pictures or players still comes in, as a draft, and is named.
            if (trim($item->body) === '' && trim($item->featuredMedia) === '' && $item->metaValue('media_missing') === '') {
                $result->addWarning($this->textTooLarge($xmlItem)
                    ? 'Skipped WordPress post ' . ($index + 1) . $this->postName($xmlItem) . ' because it is too large to read (' . bms_format_bytes(strlen($xmlItem), 'megabytes') . ').'
                    : 'Skipped WordPress post ' . ($index + 1) . ' because it had no importable body or featured image.');
                continue;
            }

            $missingMedia += count(array_filter(explode("\n", $item->metaValue('media_missing'))));
            if (str_starts_with($item->metaValue('slug_made'), 'post-') && preg_match('/%[0-9a-f]{2}/i', $this->childValue($xmlItem, 'wp:post_name')) === 1) {
                $addressesByDate++;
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
        if ($missingMedia > 0) {
            $result->addWarning($missingMedia . ' photo(s), video(s) or sound file(s) that posts show are not in this file, so they can\'t come in. Each post says which. Export All content in WordPress to bring its media along.');
        }
        if ($addressesByDate > 0) {
            $result->addWarning($addressesByDate . ' post(s) have an address written in another script, percent-encoded. Each gets an address by its date instead.');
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
     * Count the items and find each attachment, by its id, with what its
     * post's featured image, galleries, and players name: its address, the
     * post it is attached to, its place in that post's gallery, its alt text,
     * and its caption.
     *
     * @param iterable<int,string> $items
     * @return array{0:int,1:array<int|string,array{url:string,parent:string,order:int,alt?:string,caption?:string}>}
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
            if ($id === '' || $url === '') {
                continue;
            }
            $attachment = ['url' => $url, 'parent' => trim($this->childValue($xmlItem, 'wp:post_parent')), 'order' => (int)$this->childValue($xmlItem, 'wp:menu_order')];
            $alt = $this->postMeta($xmlItem, '_wp_attachment_image_alt');
            if ($alt !== '') {
                $attachment['alt'] = $alt;
            }
            $caption = trim($this->childHtml($xmlItem, 'excerpt:encoded'));
            if ($caption !== '') {
                $attachment['caption'] = $caption;
            }
            $attachments[$id] = $attachment;
        }
        return [$count, $attachments];
    }

    /** @param array<int|string,array{url:string,parent:string,order:int,alt?:string,caption?:string}> $attachments by id */
    private function postToItem(string $xmlItem, array $attachments, string $sourceName, int $index): BMS_ImportItem
    {
        $postId = trim($this->childValue($xmlItem, 'wp:post_id'));
        $title = trim($this->childValue($xmlItem, 'title'));
        if ($title === '') {
            $title = 'Imported WordPress post ' . $index;
        }

        $slug = trim($this->childValue($xmlItem, 'wp:post_name'));
        $wordPressStatus = strtolower(trim($this->childValue($xmlItem, 'wp:status')));
        $dateRaw = trim($this->childValue($xmlItem, 'wp:post_date'));
        if ($dateRaw === '' || str_starts_with($dateRaw, '0000-00-00')) {
            $dateRaw = trim($this->childValue($xmlItem, 'pubDate'));
        }
        // post_date is the clock of the WordPress site, whose timezone the
        // export does not name. post_date_gmt is the same moment in UTC; a
        // draft that was never published has none. A post that was out
        // without one gets its own date, read on this site's clock.
        $instant = bms_import_utc_instant(trim($this->childValue($xmlItem, 'wp:post_date_gmt')), bms_utc_timezone());
        if ($instant === '' && in_array($wordPressStatus, ['publish', 'published', 'private'], true)) {
            $instant = bms_import_utc_instant(trim($this->childValue($xmlItem, 'wp:post_date')));
        }
        $dates = bms_import_date_fields($instant, $dateRaw);

        $contentHtml = trim($this->childHtml($xmlItem, 'content:encoded'));
        if ($contentHtml === '') {
            $contentHtml = trim($this->childHtml($xmlItem, 'description'));
        }

        ['markdown' => $body, 'missing' => $missing] = $this->htmlToMarkdown($contentHtml, $attachments, $postId);
        $featuredId = $this->featuredImageId($xmlItem);
        $featuredImage = $featuredId !== '' ? (string)($attachments[$featuredId]['url'] ?? '') : '';
        $mediaMissing = $featuredId !== '' && $featuredImage === '' ? ['Could not import media: the file doesn\'t hold the featured image (WordPress attachment ' . $featuredId . ').'] : [];
        foreach ($missing as $what) {
            $mediaMissing[] = 'Could not import media: the file doesn\'t hold ' . $what . '.';
        }

        $description = $this->htmlToPlainText(trim($this->childHtml($xmlItem, 'excerpt:encoded')));
        if ($description === '') {
            $description = $this->htmlToPlainText(trim($this->childHtml($xmlItem, 'description')));
        }

        $terms = $this->termsFromItem($xmlItem);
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
                'media_missing' => implode("\n", $mediaMissing)],
        ]);
        if ($featuredId !== '' && $featuredImage === '') {
            $item->warnings[] = 'Its featured image is not in this file: export All content in WordPress to bring it along.';
        }
        foreach ($missing as $what) {
            $item->warnings[] = 'This file doesn\'t hold ' . $what . '.';
        }
        // WordPress writes a title in another script into the address
        // percent-encoded, which makes a long address of "e6-9d-b1" here. A
        // post an earlier import stored under that address keeps it, so the
        // same file doesn't add it again.
        if (preg_match('/%[0-9a-f]{2}/i', $slug) === 1) {
            $earlier = bms_slug_text($slug);
            if (strlen($earlier) > 190 || !bms_import_slug_is_taken($earlier, 'stream')) {
                $item->slug = 'post-' . $item->date;
                $item->slugGenerated = true;
                $item->meta['slug_made'] = $item->slug;
                $item->warnings[] = 'Its WordPress address is written in another script, percent-encoded, so it gets an address by its date: ' . $item->slug . ', with a number when that is taken.';
            }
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
        return $this->postMeta($xmlItem, '_thumbnail_id');
    }

    /** The value of the first post meta named $name, or ''. */
    private function postMeta(string $xmlItem, string $name): string
    {
        $matched = preg_match_all('#<wp:postmeta\b[^>]*>(.*?)</wp:postmeta>#is', $xmlItem, $matches);
        foreach ($matched !== false && $matched > 0 ? $matches[1] : [] as $meta) {
            if (trim($this->childValue((string)$meta, 'wp:meta_key')) === $name) {
                return trim($this->childValue((string)$meta, 'wp:meta_value'));
            }
        }
        return '';
    }

    /** $html as one line of text. A "<" that begins no tag stays, with the text after it (bms_html_strip_tags()). */
    private function htmlToPlainText(string $html): string
    {
        $html = $this->withoutScripts($html);
        // A comment left open is text. Marked so, its end isn't looked for
        // from each.
        $last = strrpos($html, '-->');
        $from = $last === false ? 0 : $last + 3;
        $rest = substr($html, $from);
        $html = substr($html, 0, $from) . (preg_replace('/<!--(?![^<>]*+>)/', '&lt;!--', $rest) ?? $rest);
        $text = bms_html_strip_tags(bms_html_block_spaces($html));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        return trim($text);
    }

    /** $html without its scripts and styles, read in one pass. */
    private function withoutScripts(string $html): string
    {
        if (preg_match_all('#<(script|style)\b[^<>]*+>#i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return $html;
        }
        $result = '';
        $at = 0;
        $open = [];
        foreach ($tags as $tag) {
            [$written, $start] = $tag[0];
            $name = strtolower($tag[1][0]);
            if ($start < $at || isset($open[$name])) {
                continue;
            }
            $close = stripos($html, '</' . $name . '>', $start + strlen($written));
            if ($close === false) {
                $open[$name] = true;
                continue;
            }
            $result .= substr($html, $at, $start - $at);
            $at = $close + strlen($name) + 3;
        }
        return $result . substr($html, $at);
    }

    /**
     * A post's HTML as Markdown (BMS_HtmlMarkdown::wordPress()), with its
     * captions, galleries, and players, and what the file doesn't hold of
     * them.
     *
     * @param array<int|string,array{url:string,parent:string,order:int,alt?:string,caption?:string}> $attachments
     * @return array{markdown:string,missing:list<string>}
     */
    private function htmlToMarkdown(string $html, array $attachments, string $postId): array
    {
        $html = trim($html);
        if ($html === '') {
            return ['markdown' => '', 'missing' => []];
        }
        // A post written in blocks holds its paragraphs as HTML. WordPress
        // makes a new line in any other a line break, and so does this.
        $newLines = !str_contains($html, '<!-- wp:');
        $missing = [];
        $converted = BMS_HtmlMarkdown::wordPress($this->shortcodes($html, $attachments, $postId, $missing), $newLines);
        if ($converted['lost'] > 0) {
            $missing[] = ($converted['lost'] === 1 ? 'an address the public page can show for a picture or player' : 'an address the public page can show for ' . $converted['lost'] . ' pictures or players');
        }
        return ['markdown' => trim($converted['markdown']), 'missing' => $missing];
    }

    /**
     * $html with each [caption], [gallery], [video], [audio], [playlist], and
     * [embed] shortcode written as the HTML WordPress shows for it. Other
     * shortcodes, and those in a code block or code span, stay as written.
     *
     * @param array<int|string,array{url:string,parent:string,order:int,alt?:string,caption?:string}> $attachments
     * @param list<string> $missing what the shortcodes show and the file doesn't hold, added to
     */
    private function shortcodes(string $html, array $attachments, string $postId, array &$missing): string
    {
        if (!str_contains($html, '[') || preg_match_all('#\[(/?)(wp_caption|caption|gallery|video|audio|playlist|embed)(?=[\s\]]|/\])([^\[\]]*)\]#', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return $html;
        }

        // Where the code is, whose shortcodes are only text.
        $code = [];
        $depth = 0;
        preg_match_all('#<(/?)(?:pre|code)(?=[\s/>])[^<>]*>#i', $html, $marks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($marks as $mark) {
            if ($mark[1][0] !== '/') {
                if ($depth++ === 0) {
                    $code[] = [$mark[0][1], strlen($html)];
                }
            } elseif ($depth > 0 && --$depth === 0) {
                $code[count($code) - 1][1] = $mark[0][1];
            }
        }
        // A shortcode inside a tag, as in an alt text, stays there.
        preg_match_all('#<[A-Za-z](?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>#', $html, $elements, PREG_OFFSET_CAPTURE);
        $inside = 0;

        // Where each closing tag is, by name.
        $closers = [];
        foreach ($tags as $index => $tag) {
            if ($tag[1][0] === '/') {
                $closers[strtolower($tag[2][0])][] = $index;
            }
        }

        // $copied is how far $result has the HTML; no tag before $at is read.
        $result = '';
        $copied = 0;
        $at = 0;
        $block = 0;
        $next = [];
        foreach ($tags as $index => $tag) {
            [$written, $start] = $tag[0];
            while (isset($code[$block]) && $code[$block][1] <= $start) {
                $block++;
            }
            $end = $start + strlen($written);
            while (isset($elements[0][$inside]) && $elements[0][$inside][1] + strlen($elements[0][$inside][0]) <= $start) {
                $inside++;
            }
            $inTag = isset($elements[0][$inside]) && $elements[0][$inside][1] < $start;
            if ($start < $at || $tag[1][0] === '/' || $inTag || (isset($code[$block]) && $code[$block][0] <= $start)) {
                continue;
            }
            $name = $tag[2][0];
            $attributes = $this->shortcodeAttributes($tag[3][0]);

            // The closing tag that ends this one, if one does.
            $next[$name] ??= 0;
            while (isset($closers[$name][$next[$name]]) && $closers[$name][$next[$name]] < $index) {
                $next[$name]++;
            }
            $closer = isset($closers[$name][$next[$name]]) && !str_ends_with(rtrim($tag[3][0]), '/') ? $tags[$closers[$name][$next[$name]]] : null;
            $inner = $closer !== null ? substr($html, $end, $closer[0][1] - $end) : '';
            // Another of its kind that opens first takes the closing tag.
            if ($closer !== null && preg_match('#\[' . $name . '(?=[\s\]])#i', $inner) === 1) {
                $closer = null;
                $inner = '';
            }
            $closedAt = $closer !== null ? $closer[0][1] + strlen($closer[0][0]) : $end;
            // [[gallery]] and [[caption]…[/caption]] are how WordPress writes
            // a shortcode's own words.
            if ($start > 0 && $html[$start - 1] === '[' && ($html[$closedAt] ?? '') === ']') {
                $at = $closedAt;
                $result .= substr($html, $copied, $closedAt - $copied);
                $copied = $closedAt;
                continue;
            }

            $replacement = null;
            if ($name === 'caption' || $name === 'wp_caption') {
                if ($closer !== null) {
                    $replacement = $this->captionHtml($inner, (string)($attributes['caption'] ?? ''));
                }
            } elseif ($name === 'gallery') {
                $replacement = $this->galleryHtml($attributes, $attachments, $postId, $missing);
                $closedAt = $end;
            } elseif ($name === 'playlist') {
                $replacement = $this->playlistHtml($attributes, $attachments, $postId, $missing);
                $closedAt = $end;
            } elseif ($name === 'embed') {
                $address = trim($inner);
                if ($closer !== null && preg_match('#^https?://[^\s<>"]+$#i', $address) === 1) {
                    $replacement = $this->playerHtml('iframe', $address);
                }
            } else {
                $replacement = $this->mediaHtml($name, $attributes, trim($tag[3][0]), $inner, $attachments, $postId, $missing);
            }
            if ($replacement === null) {
                continue;
            }
            $result .= substr($html, $copied, $start - $copied) . $replacement;
            $at = $copied = $closedAt;
        }
        return $result . substr($html, $copied);
    }

    /** @return array<string,string> a shortcode's attributes, by name */
    private function shortcodeAttributes(string $written): array
    {
        preg_match_all('#([\w-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))#', $written, $matches, PREG_SET_ORDER);
        $attributes = [];
        foreach ($matches as $match) {
            $attributes[strtolower($match[1])] = html_entity_decode(($match[2] ?? '') . ($match[3] ?? '') . ($match[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $attributes;
    }

    /** A [caption]: its picture, and its words as the picture's caption. */
    private function captionHtml(string $inner, string $words): string
    {
        $picture = '';
        if (preg_match('#^\s*((?:<a\b(?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>\s*)?<img\b(?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>(?:\s*</a\s*>)?)(.*)\z#is', $inner, $match) === 1) {
            $picture = $match[1];
            $inner = $match[2];
        }
        $words = trim($inner) !== '' ? trim($inner) : ($picture !== '' ? trim($words) : '');
        return '<figure>' . $picture . ($words !== '' ? '<figcaption>' . $words . '</figcaption>' : '') . '</figure>';
    }

    /**
     * A [gallery]: the pictures it names, or without ids those attached to
     * its post, from the file's own attachments.
     *
     * @param array<string,string> $attributes
     * @param array<int|string,array{url:string,parent:string,order:int,alt?:string,caption?:string}> $attachments
     * @param list<string> $missing
     */
    private function galleryHtml(array $attributes, array $attachments, string $postId, array &$missing): string
    {
        $listed = $attributes['ids'] ?? $attributes['include'] ?? '';
        $ids = $listed !== '' ? $this->idList($listed) : $this->attachedIds($attachments, (string)($attributes['id'] ?? $postId), 'jpe?g|png|gif|webp|avif');
        $ids = array_diff($ids, $this->idList($attributes['exclude'] ?? ''));
        if ($ids === [] && $listed === '') {
            $missing[] = 'the pictures of a [gallery]: none in it is attached to this post';
        }
        $html = '';
        foreach ($ids as $id) {
            $attachment = $attachments[$id] ?? null;
            if ($attachment === null) {
                $missing[] = 'a picture of a gallery (WordPress attachment ' . $id . ')';
                continue;
            }
            $caption = (string)($attachment['caption'] ?? '');
            $html .= '<figure><img src="' . htmlspecialchars($attachment['url'], ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars((string)($attachment['alt'] ?? ''), ENT_QUOTES, 'UTF-8') . '">'
                . ($caption !== '' ? '<figcaption>' . $caption . '</figcaption>' : '') . '</figure>';
        }
        return '<div>' . $html . '</div>';
    }

    /**
     * A [video] or [audio]: its address, or that of the first file of its
     * kind attached to the post.
     *
     * @param array<string,string> $attributes
     * @param array<int|string,array{url:string,parent:string,order:int,alt?:string,caption?:string}> $attachments
     * @param list<string> $missing
     */
    private function mediaHtml(string $name, array $attributes, string $written, string $inner, array $attachments, string $postId, array &$missing): string
    {
        foreach ($name === 'video' ? ['src', 'mp4', 'm4v', 'webm', 'ogv', 'flv'] : ['src', 'mp3', 'm4a', 'ogg', 'wav'] as $key) {
            if (trim($attributes[$key] ?? '') !== '') {
                return $this->playerHtml($name, trim($attributes[$key]));
            }
        }
        // The oldest form names the address alone: [video https://…].
        if (preg_match('#^(https?://\S+)#i', $written, $match) === 1) {
            return $this->playerHtml($name, $match[1]);
        }
        if (preg_match('#<source\b[^<>]*?\bsrc\s*=\s*["\']([^"\']+)#i', $inner, $match) === 1) {
            return $this->playerHtml($name, html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $attached = $this->attachedIds($attachments, $postId, $name === 'video' ? 'mp4|m4v|webm|ogv|mov|flv' : 'mp3|m4a|ogg|wav');
        if ($attached !== []) {
            return $this->playerHtml($name, $attachments[$attached[0]]['url']);
        }
        $missing[] = $name === 'video' ? 'the video of a [video]' : 'the sound file of an [audio]';
        return '';
    }

    /**
     * A [playlist]: a player for each file it names, or without ids for each
     * of its kind attached to the post.
     *
     * @param array<string,string> $attributes
     * @param array<int|string,array{url:string,parent:string,order:int,alt?:string,caption?:string}> $attachments
     * @param list<string> $missing
     */
    private function playlistHtml(array $attributes, array $attachments, string $postId, array &$missing): string
    {
        $kind = strtolower($attributes['type'] ?? '') === 'video' ? 'video' : 'audio';
        $listed = $attributes['ids'] ?? $attributes['include'] ?? '';
        $ids = $listed !== '' ? $this->idList($listed) : $this->attachedIds($attachments, $postId, $kind === 'video' ? 'mp4|m4v|webm|ogv|mov|flv' : 'mp3|m4a|ogg|wav');
        if ($ids === []) {
            $missing[] = 'the files of a [playlist]';
        }
        $html = '';
        foreach ($ids as $id) {
            if (!isset($attachments[$id])) {
                $missing[] = 'a file of a playlist (WordPress attachment ' . $id . ')';
                continue;
            }
            $html .= $this->playerHtml($kind, $attachments[$id]['url']);
        }
        return $html;
    }

    private function playerHtml(string $element, string $address): string
    {
        return '<div><' . $element . ' src="' . htmlspecialchars($address, ENT_QUOTES, 'UTF-8') . '"></' . $element . '></div>';
    }

    /** @return list<string> the ids of a list such as "15, 16" */
    private function idList(string $list): array
    {
        preg_match_all('/\d+/', $list, $matches);
        return $matches[0];
    }

    /**
     * The ids of the files attached to post $postId whose address ends in one
     * of $extensions, in their gallery's order.
     *
     * @param array<int|string,array{url:string,parent:string,order:int,alt?:string,caption?:string}> $attachments
     * @return list<string>
     */
    private function attachedIds(array $attachments, string $postId, string $extensions): array
    {
        $found = [];
        foreach ($postId !== '' && $postId !== '0' ? $attachments : [] as $id => $attachment) {
            if ($attachment['parent'] === $postId && preg_match('#\.(?:' . $extensions . ')(?:[?\#]|$)#i', $attachment['url']) === 1) {
                $found[] = [$attachment['order'], (int)$id];
            }
        }
        sort($found);
        return array_map(static fn(array $file): string => (string)$file[1], $found);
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
