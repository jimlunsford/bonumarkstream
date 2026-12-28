<?php

require_once dirname(__DIR__) . '/importers.php';

class BMS_TwitterArchiveImporter implements BMS_ImporterInterface
{
    public function label(): string
    {
        return 'Twitter/X Archive';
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
            return $this->archiveRoot($zip) !== null;
        } finally {
            $zip->close();
        }
    }

    /**
     * The folder of the archive that holds data/, as '' or 'folder/': the top
     * of the ZIP, or one folder an archive zipped again sits in. null when the
     * ZIP holds no X archive, or more than one.
     */
    private function archiveRoot(ZipArchive $zip): ?string
    {
        $found = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $this->normalizeZipName((string)$zip->getNameIndex($i));
            if (preg_match('#^((?:[^/]+/)?)(data/[^/]+\.js|your_archive\.html)$#i', $entry, $match) !== 1 || strcasecmp($match[1], '__MACOSX/') === 0) {
                continue;
            }
            $file = strtolower($match[2]);
            if ($this->isTweetDataFile($file) || $file === 'data/account.js' || $file === 'your_archive.html') {
                if ($match[1] === '') {
                    return '';
                }
                $found[$match[1]] = true;
            }
        }
        return count($found) === 1 ? (string)array_key_first($found) : null;
    }

    public function importPreview(array $file, ?BMS_ImportPreviewWriter $writer = null): BMS_ImportResult
    {
        $result = new BMS_ImportResult($this->label(), $writer);
        $path = (string)($file['tmp_name'] ?? '');
        $sourceName = (string)($file['name'] ?? 'twitter-archive.zip');

        if (!class_exists('ZipArchive')) {
            $result->addError('ZipArchive is required to import Twitter/X archive ZIP files.');
            return $result;
        }
        if ($path === '' || !bms_import_uploaded_file_is_readable($path)) {
            $result->addError('Uploaded Twitter/X archive could not be read.');
            return $result;
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            $result->addError('The uploaded file is not a readable ZIP archive.');
            return $result;
        }

        $stagingToken = bms_import_staging_token();
        $mediaEntries = [];
        $tweetDataEntries = [];
        /** @var array<string,string> the archive's entry of each staged file, by its staged name */
        $staged = [];
        $stagedBytes = 0;
        $open = true;

        try {
            $root = (string)$this->archiveRoot($zip);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                $entry = bms_zip_entry_name($name);
                if ($entry === '') {
                    if ($this->normalizeZipName($name) !== '') {
                        $result->addWarning('Skipped unsafe archive path: ' . $this->normalizeZipName($name) . '.');
                    }
                    continue;
                }
                if (str_ends_with($entry, '/') || !str_starts_with($entry, $root)) {
                    continue;
                }
                $inRoot = substr($entry, strlen($root));
                if ($this->isTweetDataFile($inRoot)) {
                    $tweetDataEntries[] = $entry;
                } elseif ($this->isTweetMediaFile($inRoot)) {
                    $mediaEntries[] = $entry;
                }
            }

            sort($tweetDataEntries, SORT_NATURAL | SORT_FLAG_CASE);
            sort($mediaEntries, SORT_NATURAL | SORT_FLAG_CASE);

            if (!$tweetDataEntries) {
                $result->addError('No Twitter/X tweet data file was found. Expected files like data/tweets.js or data/tweets-part0.js inside the archive.');
                $this->addDiagnosticWarning($result, $zip);
                return $result;
            }

            $mediaMap = $this->indexMediaEntries($mediaEntries);
            $totalSeen = 0;
            $skippedRetweets = 0;
            $skippedReplies = 0;
            $skippedEmpty = 0;
            $videosLeftOut = 0;
            $cutPosts = 0;

            // Each data file is read a value at a time, so memory does not
            // grow with it: first to check it, then for which posts there are
            // and which answer another, then for its tweets.
            $readable = [];
            foreach ($tweetDataEntries as $entry) {
                $stat = $zip->statName($entry);
                if (!is_array($stat) || (int)($stat['size'] ?? 0) <= 0) {
                    $result->addWarning('Skipped empty tweet data file: ' . $entry . '.');
                    continue;
                }
                if ($this->tweetRecordCount($zip, $entry) === 0) {
                    $result->addWarning('Could not parse tweet data file: ' . $entry . '.');
                    continue;
                }
                $readable[] = $entry;
            }
            [$own, $replies] = $this->ownPosts($zip, $readable);
            $account = $this->account($zip, $root);

            foreach ($readable as $entry) {
                foreach ($this->tweetRecords($zip, $entry) as $record) {
                    $tweet = $this->extractTweetRecord($record);
                    if (!$tweet) {
                        continue;
                    }
                    $totalSeen++;

                    if ($this->isRetweet($tweet)) {
                        $skippedRetweets++;
                        continue;
                    }
                    // The owner's own threads come in, each post as one of its
                    // own; a reply to someone else stays out.
                    if ($this->replyTo($tweet) !== null && !$this->inOwnThread($this->tweetId($tweet), $this->replyTo($tweet), $own, $replies, $account)) {
                        $skippedReplies++;
                        continue;
                    }

                    $item = $this->tweetToItem($tweet, $sourceName, $entry, $zip, $mediaMap, $stagingToken, $staged, $videosLeftOut);
                    if (trim($item->body) === '') {
                        $skippedEmpty++;
                        continue;
                    }
                    if ($this->isCut($tweet)) {
                        $cutPosts++;
                        $item->warnings[] = 'X cut this post short in the archive. It ends with a link back to the whole post on X.';
                    }
                    $result->addItem($item);
                }
            }

            $result->addWarning('Prepared ' . number_format($result->itemCount()) . ' Twitter/X post(s) for import.');
            if ($skippedRetweets > 0) {
                $result->addWarning('Skipped ' . $skippedRetweets . ' retweet(s) so only authored posts are imported.');
            }
            if ($skippedReplies > 0) {
                $result->addWarning('Left out ' . number_format($skippedReplies) . ' reply(ies) to other people. Your own threads come in, each post as one of its own.');
            }
            if ($skippedEmpty > 0) {
                $result->addWarning('Skipped ' . $skippedEmpty . ' empty or unsupported tweet record(s).');
            }
            if ($videosLeftOut > 0) {
                $result->addWarning('Left out ' . number_format($videosLeftOut) . ' video(s) or GIF(s) that the archive doesn\'t hold or that are larger than this site\'s upload limit of ' . bms_format_bytes(bms_current_media_upload_limit_bytes()) . '. Those posts keep a still picture from X.');
            }
            if ($cutPosts > 0) {
                $result->addWarning(number_format($cutPosts) . ' post(s) end cut short, with a link back to X for the whole post.');
            }
            if ($staged !== []) {
                foreach ($staged as $name) {
                    $stagedBytes += (int)($zip->statName($name)['size'] ?? 0);
                }
                $result->addWarning('Found ' . number_format(count($staged)) . ' photo(s) and video(s) of these posts in the archive, ' . bms_format_bytes($stagedBytes, 'tenths') . '. Each is copied into Media as its post is written.');
            }
            if ($totalSeen === 0) {
                $result->addError('Tweet data files were found, but no tweet records could be read.');
                $this->addDiagnosticWarning($result, $zip);
            } elseif (!$result->hasItems()) {
                $result->addError('No importable authored Twitter/X posts were found. Retweets, replies to other people, and empty records are skipped.');
            }
            // The archive is kept until the import ends, and each photo and
            // video is read from it as its post is written.
            if ($staged !== [] && !$result->errors && $result->hasItems()) {
                $zip->close();
                $open = false;
                $archive = bms_import_keep_archive($file, $stagingToken);
                bms_import_stage_archive_entries($stagingToken, $archive, $staged);
                $result->mediaLibrary = ['token' => $stagingToken, 'archive' => $archive];
            }
        } catch (Throwable $e) {
            bms_import_cleanup_staging_token($stagingToken);
            $result->addError('Twitter/X archive import failed during preview: ' . bms_failure_message($e, 'An error on this site stopped the preview. The server error log has the detail.', 'import-preview'));
        } finally {
            if ($open) {
                $zip->close();
            }
        }

        return $result;
    }

    /**
     * The ids of the posts the archive holds, its retweets aside, and what
     * each that answers another post answers.
     *
     * @param list<string> $entries
     * @return array{0:array<string,true>,1:array<string,array{status:string,user:string,name:string}>}
     */
    private function ownPosts(ZipArchive $zip, array $entries): array
    {
        $own = [];
        $replies = [];
        foreach ($entries as $entry) {
            foreach ($this->tweetRecords($zip, $entry) as $record) {
                $tweet = $this->extractTweetRecord($record);
                $id = $tweet ? $this->tweetId($tweet) : '';
                if ($id === '' || $this->isRetweet($tweet)) {
                    continue;
                }
                $own[$id] = true;
                $reply = $this->replyTo($tweet);
                if ($reply !== null) {
                    $replies[$id] = $reply;
                }
            }
        }
        return [$own, $replies];
    }

    /** @param array<string,mixed> $tweet */
    private function tweetId(array $tweet): string
    {
        $id = $tweet['id_str'] ?? $tweet['id'] ?? '';
        return is_scalar($id) ? trim((string)$id) : '';
    }

    /**
     * The post and the account a tweet answers, or null for one that answers
     * none.
     *
     * @param array<string,mixed> $tweet
     * @return array{status:string,user:string,name:string}|null
     */
    private function replyTo(array $tweet): ?array
    {
        $reply = [];
        foreach (['status' => ['in_reply_to_status_id_str', 'in_reply_to_status_id'], 'user' => ['in_reply_to_user_id_str', 'in_reply_to_user_id'], 'name' => ['in_reply_to_screen_name', 'in_reply_to_screen_name']] as $part => [$first, $second]) {
            $value = $tweet[$first] ?? $tweet[$second] ?? '';
            $reply[$part] = is_scalar($value) ? trim((string)$value) : '';
        }
        return implode('', $reply) === '' ? null : $reply;
    }

    /**
     * Whether a reply belongs to a thread of the owner's own: every post it
     * answers, up to the thread's first, is the owner's. One the archive
     * doesn't hold, such as a deleted post, counts as theirs when the reply
     * names the owner's account.
     *
     * @param array{status:string,user:string,name:string} $reply
     * @param array<string,true> $own
     * @param array<string,array{status:string,user:string,name:string}> $replies
     * @param array{id:string,name:string} $account
     */
    private function inOwnThread(string $id, array $reply, array $own, array $replies, array $account): bool
    {
        $seen = [$id => true];
        while ($reply !== null) {
            $parent = $reply['status'];
            if ($parent !== '' && isset($own[$parent]) && !isset($seen[$parent])) {
                $seen[$parent] = true;
                $reply = $replies[$parent] ?? null;
                continue;
            }
            return ($account['id'] !== '' && $reply['user'] === $account['id'])
                || ($account['name'] !== '' && strcasecmp($reply['name'], $account['name']) === 0);
        }
        return true;
    }

    /** The owner's account id and name, from data/account.js. @return array{id:string,name:string} */
    private function account(ZipArchive $zip, string $root): array
    {
        $none = ['id' => '', 'name' => ''];
        if ($zip->statName($root . 'data/account.js') === false) {
            return $none;
        }
        $text = $this->readZipEntry($zip, $root . 'data/account.js', 1_000_000);
        $start = strpos($text, '=');
        $data = $start === false ? null : json_decode(trim(substr($text, $start + 1), " \t\r\n;"), true);
        $account = is_array($data) ? ($data[0]['account'] ?? null) : null;
        if (!is_array($account)) {
            return $none;
        }
        return ['id' => trim((string)($account['accountId'] ?? '')), 'name' => trim((string)($account['username'] ?? ''))];
    }

    /** Whether X cut a long post short: it ends in "…" and a link to itself. @param array<string,mixed> $tweet */
    private function isCut(array $tweet): bool
    {
        if (!str_contains($this->tweetText($tweet), "\u{2026}")) {
            return false;
        }
        $urls = is_array($tweet['entities']['urls'] ?? null) ? $tweet['entities']['urls'] : [];
        foreach ($urls as $url) {
            if (is_array($url) && preg_match('#^https?://(?:www\.)?(?:twitter|x)\.com/i/web/status/\d+#i', (string)($url['expanded_url'] ?? '')) === 1) {
                return true;
            }
        }
        return false;
    }

    private function normalizeZipName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = preg_replace('#/+#', '/', $name) ?? $name;
        return trim($name, '/');
    }

    private function isTweetDataFile(string $entry): bool
    {
        $entry = strtolower($this->normalizeZipName($entry));
        if (!str_starts_with($entry, 'data/') || !str_ends_with($entry, '.js')) {
            return false;
        }
        $base = basename($entry);
        return $base === 'tweets.js'
            || $base === 'tweet.js'
            || preg_match('/^tweets?-part\d+\.js$/', $base) === 1
            || preg_match('/^tweets?\.part\d+\.js$/', $base) === 1;
    }

    private function isTweetMediaFile(string $entry): bool
    {
        $entry = strtolower($this->normalizeZipName($entry));
        if (!str_starts_with($entry, 'data/')) {
            return false;
        }
        if (!str_contains($entry, 'tweet') || !str_contains($entry, 'media')) {
            return false;
        }
        return preg_match('/\.(jpe?g|png|gif|webp|mp4)$/i', $entry) === 1;
    }

    /** @param list<string> $entries @return array<string,list<string>> */
    private function indexMediaEntries(array $entries): array
    {
        $map = [];
        foreach ($entries as $entry) {
            $base = basename($entry);
            if (preg_match('/^(\d{5,})[-_]/', $base, $match) === 1) {
                $map[$match[1]][] = $entry;
            }
        }
        return $map;
    }

    /** The entry named $entry, read into memory up to $maxBytes (bms_zip_read_entry()). */
    private function readZipEntry(ZipArchive $zip, string $entry, int $maxBytes): string
    {
        try {
            return bms_zip_read_entry($zip, $entry, $maxBytes);
        } catch (BmsZipEntryException $e) {
            if (in_array($e->reason(), ['unreadable', 'checksum'], true)) {
                throw new RuntimeException('The archive is damaged: ' . $entry . ' can\'t be read. Download it again.');
            }
            throw new RuntimeException(($e->reason() === 'declared_size' ? 'Archive data file is too large to parse safely: ' : 'Archive data file exceeded the safe read limit: ') . $entry . '.');
        }
    }

    /**
     * How many records a tweet data file holds: the array or object of JSON
     * after the "window.YTD.tweets.part0 =" the archive puts before it, and
     * before any semicolon after it. 0 when it holds none or is not JSON.
     */
    private function tweetRecordCount(ZipArchive $zip, string $entry): int
    {
        $handle = $zip->getStream($entry);
        if (!$handle) {
            return 0;
        }
        try {
            $stream = new BMS_JsonStream($handle);
            $stream->skipPrefix('=');
            $first = $stream->peek();
            if ($first !== '[' && $first !== '{') {
                return 0;
            }
            $count = $stream->check();
            $stream->finish(";\0\x0B");
            return $count;
        } catch (BMS_JsonStreamError) {
            return 0;
        } finally {
            fclose($handle);
        }
    }

    /**
     * The records of a tweet data file tweetRecordCount() has checked, one
     * at a time.
     *
     * @return Generator<int,mixed>
     */
    private function tweetRecords(ZipArchive $zip, string $entry): Generator
    {
        $handle = $zip->getStream($entry);
        if (!$handle) {
            throw new RuntimeException('Archive data file could not be read again: ' . $entry . '.');
        }
        try {
            $stream = new BMS_JsonStream($handle);
            $stream->skipPrefix('=');
            if ($stream->enter() === '[') {
                while ($stream->nextElement()) {
                    yield $stream->decode();
                }
            } else {
                while ($stream->nextKey() !== null) {
                    yield $stream->decode();
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /** @param mixed $record @return array<string,mixed> */
    private function extractTweetRecord(mixed $record): array
    {
        if (!is_array($record)) {
            return [];
        }
        if (isset($record['tweet']) && is_array($record['tweet'])) {
            return $record['tweet'];
        }
        if (isset($record['tweetCreate']) && is_array($record['tweetCreate'])) {
            return $record['tweetCreate'];
        }
        if (isset($record['legacy']) && is_array($record['legacy'])) {
            return $record['legacy'];
        }
        return $record;
    }

    /** @param array<string,mixed> $tweet */
    private function isRetweet(array $tweet): bool
    {
        $text = $this->tweetText($tweet);
        if (preg_match('/^RT\s+@/u', $text) === 1) {
            return true;
        }
        return isset($tweet['retweeted_status']) || isset($tweet['retweeted_status_result']);
    }

    /**
     * @param array<string,mixed> $tweet
     * @param array<string,list<string>> $mediaMap
     * @param array<string,string> $staged the archive's entry of each staged file, added to
     */
    private function tweetToItem(array $tweet, string $sourceName, string $entry, ZipArchive $zip, array $mediaMap, string $stagingToken, array &$staged, int &$videosLeftOut): BMS_ImportItem
    {
        $id = $this->tweetId($tweet);
        $dateRaw = trim((string)($tweet['created_at'] ?? $tweet['createdAt'] ?? ''));
        $text = $this->tweetText($tweet);
        $hashtags = $this->hashtags($tweet);
        $body = $this->tweetBodyToMarkdown($text, $tweet);
        $warnings = [];

        $photos = [];
        $films = [];
        foreach ($id !== '' ? ($mediaMap[$id] ?? []) : [] as $mediaEntry) {
            $stagedUrl = $this->stageMediaEntry($zip, $mediaEntry, $stagingToken, $staged, $warnings);
            if ($stagedUrl === '') {
                continue;
            }
            if (str_ends_with(strtolower($mediaEntry), '.mp4')) {
                $films[] = ['url' => $stagedUrl, 'name' => strtolower(basename($mediaEntry))];
            } else {
                $photos[] = $stagedUrl;
            }
        }

        // The still pictures of the videos the archive brings are left out.
        $stills = [];
        $videos = $this->videos($tweet);
        $unused = $films;
        foreach ($videos as $video) {
            $chosen = null;
            foreach ($unused as $index => $film) {
                foreach ($video['names'] as $name) {
                    if (str_ends_with($film['name'], '-' . $name)) {
                        $chosen = $index;
                        break 2;
                    }
                }
            }
            $chosen ??= array_key_first($unused);
            if ($chosen === null) {
                $videosLeftOut++;
                $warnings[] = 'Its video is not brought in: the archive doesn\'t hold it, or it is larger than this site\'s upload limit.';
                continue;
            }
            unset($unused[$chosen]);
            $stills[$video['still']] = true;
        }

        $remoteMedia = array_values(array_filter($this->remoteMediaUrls($tweet), static fn(string $url): bool => !isset($stills[$url])));
        foreach ($photos as $url) {
            $body = trim($body . "\n\n" . '![Tweet image](' . $url . ')');
        }
        foreach ($films as $film) {
            $body = trim($body . "\n\n" . '[Tweet video](' . $film['url'] . ')');
        }
        $fromX = 0;
        foreach ($remoteMedia as $url) {
            if (!str_contains($body, $url) && !$this->hasStagedMediaForRemote($url, $photos)) {
                $body = trim($body . "\n\n" . '![Tweet image](' . $url . ')');
                $fromX++;
            }
        }

        $title = 'Twitter/X post';
        if ($id !== '') {
            $title .= ' ' . $id;
        }
        $slug = $id !== '' ? 'twitter-x-' . $id : '';
        $source = $sourceName . ' ' . basename($entry);
        if ($id !== '') {
            $source .= ' #' . $id;
        }

        $dates = bms_import_date_fields(bms_import_utc_instant($dateRaw), $dateRaw);
        $item = bms_import_make_item([
            'title' => $title,
            'slug' => $slug,
            'body' => $body,
            'date' => $dates['date'],
            'created_at' => $dates['created_at'],
            'description' => $this->descriptionFromText($this->expandedText($text, $tweet)),
            'status' => 'published',
            'source' => $source,
            'featured_media' => '',
            'tags' => $hashtags,
            'meta' => ['published_at' => $dates['published_at']],
        ]);

        foreach ($warnings as $warning) {
            $item->warnings[] = $warning;
        }
        if ($photos || $films) {
            $item->warnings[] = (count($photos) + count($films)) . ' photo(s) or video(s) from the archive are copied into Media with this post.';
        }
        if ($fromX > 0) {
            $item->warnings[] = $fromX . ' remote media URL(s) detected. If no local archive image is available, the standard remote media importer can try to copy supported images during confirmation.';
        }

        return $item;
    }

    /** @param array<string,mixed> $tweet */
    private function tweetText(array $tweet): string
    {
        foreach (['full_text', 'text', 'fullText'] as $key) {
            if (isset($tweet[$key]) && is_scalar($tweet[$key])) {
                return html_entity_decode((string)$tweet[$key], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return '';
    }

    /** A post's text as Markdown that keeps its lines. @param array<string,mixed> $tweet */
    private function tweetBodyToMarkdown(string $text, array $tweet): string
    {
        return BMS_HtmlMarkdown::textLineBreaks($this->expandedText($text, $tweet));
    }

    /** A post's text with its links written out, and without the addresses of its media. @param array<string,mixed> $tweet */
    private function expandedText(string $text, array $tweet): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $entities = is_array($tweet['entities'] ?? null) ? $tweet['entities'] : [];

        foreach (($entities['media'] ?? []) as $media) {
            if (!is_array($media)) {
                continue;
            }
            foreach (['url', 'display_url', 'expanded_url'] as $mediaUrlKey) {
                $short = (string)($media[$mediaUrlKey] ?? '');
                if ($short !== '') {
                    $text = str_replace($short, '', $text);
                }
            }
        }

        foreach (($entities['urls'] ?? []) as $url) {
            if (!is_array($url)) {
                continue;
            }
            $short = (string)($url['url'] ?? '');
            $expanded = (string)($url['expanded_url'] ?? $url['display_url'] ?? '');
            if ($short !== '' && $expanded !== '') {
                $text = str_replace($short, $expanded, $text);
            }
        }

        $text = preg_replace('/[ \t]+\n/', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
        return trim($text);
    }

    /** @param array<string,mixed> $tweet @return list<string> */
    private function hashtags(array $tweet): array
    {
        $tags = [];
        $entities = is_array($tweet['entities'] ?? null) ? $tweet['entities'] : [];
        foreach (($entities['hashtags'] ?? []) as $tag) {
            if (is_array($tag) && isset($tag['text'])) {
                $tags[] = (string)$tag['text'];
            }
        }
        if (!$tags) {
            $text = $this->tweetText($tweet);
            if (preg_match_all('/(^|\s)#([\p{L}\p{N}_]+)/u', $text, $matches) !== false) {
                $tags = array_values(array_map('strval', $matches[2] ?? []));
            }
        }
        return bms_normalize_terms($tags);
    }

    /**
     * The videos and GIFs of a post: the address of each one's still picture,
     * and the names its files have.
     *
     * @param array<string,mixed> $tweet
     * @return list<array{still:string,names:list<string>}>
     */
    private function videos(array $tweet): array
    {
        $videos = [];
        $media = $tweet['extended_entities']['media'] ?? $tweet['entities']['media'] ?? [];
        foreach (is_array($media) ? $media : [] as $one) {
            if (!is_array($one) || !in_array(strtolower((string)($one['type'] ?? '')), ['video', 'animated_gif'], true)) {
                continue;
            }
            $names = [];
            foreach (is_array($one['video_info']['variants'] ?? null) ? $one['video_info']['variants'] : [] as $variant) {
                $name = strtolower(basename((string)parse_url((string)($variant['url'] ?? ''), PHP_URL_PATH)));
                if (str_ends_with($name, '.mp4')) {
                    $names[] = $name;
                }
            }
            $videos[] = ['still' => (string)($one['media_url_https'] ?? $one['media_url'] ?? ''), 'names' => $names];
        }
        return $videos;
    }

    /** @param array<string,mixed> $tweet @return list<string> */
    private function remoteMediaUrls(array $tweet): array
    {
        $urls = [];
        $sets = [];
        if (isset($tweet['extended_entities']) && is_array($tweet['extended_entities'])) {
            $sets[] = $tweet['extended_entities'];
        }
        if (isset($tweet['entities']) && is_array($tweet['entities'])) {
            $sets[] = $tweet['entities'];
        }
        foreach ($sets as $set) {
            foreach (($set['media'] ?? []) as $media) {
                if (!is_array($media)) {
                    continue;
                }
                $type = strtolower((string)($media['type'] ?? ''));
                if ($type !== '' && $type !== 'photo') {
                    continue;
                }
                $url = (string)($media['media_url_https'] ?? $media['media_url'] ?? '');
                if ($url !== '' && bms_import_is_remote_http_url($url)) {
                    $urls[] = $url;
                }
            }
        }
        return array_values(array_unique($urls));
    }

    private function hasStagedMediaForRemote(string $remoteUrl, array $stagedMedia): bool
    {
        if (!$stagedMedia) {
            return false;
        }
        $base = strtolower(pathinfo((string)(parse_url($remoteUrl, PHP_URL_PATH) ?: ''), PATHINFO_FILENAME));
        if ($base === '') {
            return true;
        }
        foreach ($stagedMedia as $staged) {
            if (str_contains(strtolower($staged), $base)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The staged address of a photo or video of the archive, or '' for one
     * that can't be used. Nothing is copied yet: the file is read from the
     * archive as its post is written.
     *
     * @param array<string,string> $staged the archive's entry of each staged file, added to
     * @param list<string> $warnings
     */
    private function stageMediaEntry(ZipArchive $zip, string $entry, string $token, array &$staged, array &$warnings): string
    {
        $relative = basename($entry);
        if (isset($staged[$relative])) {
            return bms_import_staged_media_url($token, $relative);
        }
        $stat = $zip->statName($entry);
        $size = is_array($stat) ? (int)($stat['size'] ?? 0) : 0;
        if ($size <= 0) {
            return '';
        }
        // A photo keeps the limit of one copied from another site; a video
        // has this site's upload limit.
        $video = str_ends_with(strtolower($entry), '.mp4');
        if ($size > ($video ? bms_current_media_upload_limit_bytes() : bms_import_remote_image_max_bytes())) {
            $warnings[] = 'Skipped oversized archive media file: ' . $relative . '.';
            return '';
        }
        // Read once, so a damaged archive is named in the preview.
        if ($video) {
            $this->checkVideo($zip, $entry, $stat);
        } else {
            $this->readZipEntry($zip, $entry, bms_import_remote_image_max_bytes());
        }
        $staged[$relative] = $entry;
        return bms_import_staged_media_url($token, $relative);
    }

    /** Read a video once, a piece at a time, and compare its checksum. @param array<string,mixed> $stat */
    private function checkVideo(ZipArchive $zip, string $entry, array $stat): void
    {
        $handle = $zip->getStream($entry);
        $hash = hash_init('crc32b');
        $read = 0;
        while ($handle && !feof($handle) && $read <= (int)$stat['size']) {
            $chunk = fread($handle, 1048576);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $read += strlen($chunk);
            hash_update($hash, $chunk);
        }
        if ($handle) {
            fclose($handle);
        }
        if ($read !== (int)$stat['size'] || hexdec(hash_final($hash)) !== ((int)$stat['crc'] & 0xFFFFFFFF)) {
            throw new RuntimeException('The archive is damaged: ' . $entry . ' can\'t be read. Download it again.');
        }
    }

    private function descriptionFromText(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        if (function_exists('mb_substr')) {
            return bms_text_substr($text, 0, 156);
        }
        return substr($text, 0, 156);
    }

    private function addDiagnosticWarning(BMS_ImportResult $result, ZipArchive $zip): void
    {
        $sample = [];
        for ($i = 0; $i < min(25, $zip->numFiles); $i++) {
            $name = $this->normalizeZipName((string)$zip->getNameIndex($i));
            if ($name !== '') {
                $sample[] = $name;
            }
        }
        if ($sample) {
            $result->addWarning('Archive diagnostic sample: ' . implode(', ', $sample) . '.');
        }
    }
}
