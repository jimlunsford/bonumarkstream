<?php
/**
 * Import previews, kept in the database.
 *
 * A preview is one row of import_previews, one row of import_preview_items
 * for each prepared item, and one row of import_preview_media for each media
 * library file a Bonumark export restores (migration 0034). The importer
 * hands each item to BMS_ImportPreviewWriter as it reads it, and the writer
 * inserts them a batch at a time. Paging through a preview reads one page of
 * rows, and confirming it reads one step's items at a time, so no request
 * holds the whole preview, whatever its size.
 *
 * A preview belongs to the session that created it: the session keeps its
 * token, and the row its owner. It expires after an hour without use, and
 * signing out clears it. bms_sweep_stale_temporary_files() removes previews
 * nobody has used for a day, with the files they staged.
 *
 * Previews made by earlier versions were JSON files under
 * import-staging/previews/. They are never confirmed: an older preview may
 * lack marks Import relies on, such as source_not_public, which keeps posts
 * that were not public in WordPress from being published. Such a preview is
 * discarded and the owner is asked to create it again.
 */
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/import-media.php';
require_once __DIR__ . '/importers/ImportItem.php';

/**
 * The format of the items a preview stores. A preview row of another format
 * was written by another version and is refused. Raise it whenever the
 * meaning of a stored item changes.
 */
function bms_import_preview_format_version(): int
{
    // 2: every format marks what isn't public in its source.
    return 2;
}

/** Seconds without use after which the owner's preview expires. */
function bms_import_preview_idle_seconds(): int
{
    return 3600;
}

/** The session key that holds the token of the session's preview. */
function bms_import_preview_session_key(): string
{
    return 'bms_import_preview';
}

/**
 * True once migration 0034 has created the preview tables. Only a found
 * table is cached, so a site part way through its upgrade sees them as soon
 * as they exist.
 */
function bms_import_previews_ready(): bool
{
    static $ready = false;
    if ($ready) {
        return true;
    }
    if (!bms_is_installed()) {
        return false;
    }
    try {
        $ready = bms_database_table_exists(bms_db(), bms_table('import_preview_media'));
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/** The name Import shows for an item: its title, else its slug, else its number. */
function bms_import_item_label(string $title, string $slug, int $position): string
{
    $label = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
    if ($label === '') {
        $label = trim($slug);
    }
    if ($label === '') {
        return 'Item ' . $position;
    }
    return bms_text_length($label) > 120 ? rtrim(bms_text_substr($label, 0, 119)) . '…' : $label;
}

/**
 * The largest statement this database server accepts, less room for the
 * rest of a statement, so one item's row always fits.
 */
function bms_import_database_packet_limit(): int
{
    static $limit = null;
    if ($limit === null) {
        $packet = 0;
        try {
            $packet = (int)bms_db()->query('SELECT @@max_allowed_packet')->fetchColumn();
        } catch (Throwable $e) {
            $packet = 0;
        }
        $limit = max(256 * 1024, ($packet > 0 ? $packet : 4 * 1024 * 1024) - 256 * 1024);
    }
    return $limit;
}

/**
 * Why an item cannot be written as it is, as sentences for the owner, or
 * [] when it can. Each value is checked against the column that stores it:
 * a title of up to 255 characters, a slug of up to 190, each tag of up to
 * 190, a description of up to 64 KB, a date that is a calendar date, and a
 * whole item no larger than one statement this database server accepts.
 *
 * @return list<string>
 */
function bms_import_item_problems(BMS_ImportItem $item, int $encodedBytes = 0): array
{
    $problems = [];
    $title = trim($item->title);
    $titleLength = bms_text_length($title);
    if ($titleLength > 255) {
        $problems[] = 'Its title is ' . number_format($titleLength) . ' characters long. Bonumark Stream stores titles of up to 255 characters.';
    }
    $slug = bms_slug_text($item->slug);
    if (strlen($slug) > 190) {
        $problems[] = 'Its slug is ' . number_format(strlen($slug)) . ' characters long. Bonumark Stream stores slugs of up to 190 characters.';
    }
    foreach ($item->contentType === 'page' ? [] : $item->tags as $tag) {
        $tag = trim((string)$tag);
        $tagLength = max(bms_text_length($tag), strlen(bms_slug_text($tag)));
        if ($tagLength > 190) {
            $problems[] = 'Its tag “' . rtrim(bms_text_substr($tag, 0, 40)) . '…” is ' . number_format($tagLength) . ' characters long. Bonumark Stream stores tags of up to 190 characters.';
        }
    }
    if (strlen($item->description) > 65535) {
        $problems[] = 'Its description is larger than 64 KB, the most Bonumark Stream stores.';
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $item->date, $date) !== 1 || (int)$date[1] < 1000 || !checkdate((int)$date[2], (int)$date[3], (int)$date[1])) {
        $problems[] = 'Its date, ' . bms_text_substr($item->date, 0, 40) . ', is not a calendar date.';
    }
    $limit = bms_import_database_packet_limit();
    if ($encodedBytes > $limit) {
        $problems[] = 'It is larger than this database server accepts in one statement (' . bms_format_bytes($limit) . '). Ask your host to raise max_allowed_packet, then create the preview again.';
    }
    return $problems;
}

/**
 * Writes a preview's rows while an importer reads the file: items and media
 * library files go into the database a batch at a time, and what the preview
 * screen and the confirmation need is counted on the way.
 */
final class BMS_ImportPreviewWriter
{
    private const BATCH_ROWS = 200;

    private int $previewId;
    private string $token;
    private int $itemPosition = 0;
    private int $mediaPosition = 0;
    /** @var list<array<string,mixed>> */
    private array $items = [];
    private int $itemBytes = 0;
    /** @var list<array<string,mixed>> */
    private array $media = [];
    private int $mediaBytes = 0;
    private int $problemCount = 0;
    private int $remoteImages = 0;
    private int $stagedImages = 0;
    private string $earliestPublished = '';
    /** @var array<string,true> */
    private array $stagingTokens = [];
    /** @var array<string,array{name:string,locality:string}> */
    private array $places = [];
    private float $heartbeat;

    private function __construct(int $previewId, string $token)
    {
        $this->previewId = $previewId;
        $this->token = $token;
        $this->heartbeat = microtime(true);
    }

    /** Start a preview for the signed-in owner. Its rows are written as items arrive. */
    public static function begin(string $filename, string $importer): self
    {
        if (!bms_import_previews_ready()) {
            throw new RuntimeException('Import previews need the database update in this version. Finish the upgrade, then try again.');
        }
        $token = bin2hex(random_bytes(16));
        $statement = bms_db()->prepare('INSERT INTO ' . bms_table('import_previews') . ' (token, user_id, format_version, state, filename, importer, created_at, updated_at) VALUES (?, ?, ?, \'preparing\', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
        $statement->execute([$token, bms_current_user_id(), bms_import_preview_format_version(), bms_text_substr($filename, 0, 255), bms_text_substr($importer, 0, 100)]);
        return new self((int)bms_db()->lastInsertId(), $token);
    }

    public function previewId(): int
    {
        return $this->previewId;
    }

    public function token(): string
    {
        return $this->token;
    }

    public function itemCount(): int
    {
        return $this->itemPosition;
    }

    public function mediaCount(): int
    {
        return $this->mediaPosition;
    }

    /**
     * True when an earlier item of this preview has the slug $slug: an item
     * of the same type, or, for a Page, a Stream Post too, as Page slugs must
     * differ from every Stream Post slug.
     */
    public function slugTaken(string $slug, string $type): bool
    {
        $key = substr(bms_slug_text($slug), 0, 190);
        if ($key === '') {
            return false;
        }
        $types = $type === 'page' ? ['page', 'stream'] : ['stream'];
        foreach ($this->items as $row) {
            if ($row['slug'] === $key && in_array($row['content_type'], $types, true)) {
                return true;
            }
        }
        $statement = bms_db()->prepare('SELECT 1 FROM ' . bms_table('import_preview_items') . ' WHERE preview_id = ? AND content_type IN (' . implode(', ', array_fill(0, count($types), '?')) . ') AND slug = ? LIMIT 1');
        $statement->execute(array_merge([$this->previewId], $types, [$key]));
        return $statement->fetchColumn() !== false;
    }

    public function addItem(BMS_ImportItem $item): void
    {
        $position = ++$this->itemPosition;
        $type = $item->contentType === 'page' ? 'page' : 'stream';
        $encoded = (string)json_encode($item->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $problems = bms_import_item_problems($item, strlen($encoded));
        if (strlen($encoded) > bms_import_database_packet_limit()) {
            // Keep what the preview shows; the item itself cannot be stored.
            $stub = $item->toArray();
            $stub['body'] = '';
            $stub['description'] = '';
            $encoded = (string)json_encode($stub, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        if ($problems !== []) {
            $this->problemCount++;
        }
        $this->collect($item);
        $this->items[] = [
            'position' => $position,
            'content_type' => $type,
            'slug' => substr(bms_slug_text($item->slug), 0, 190),
            'label' => bms_import_item_label($item->title, $item->slug, $position),
            'item_json' => $encoded,
            'problems' => $problems !== [] ? (string)json_encode($problems, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'has_problems' => $problems !== [] ? 1 : 0,
        ];
        $this->itemBytes += strlen($encoded) + 512;
        if (count($this->items) >= self::BATCH_ROWS || $this->itemBytes >= $this->batchBytes()) {
            $this->flushItems();
        }
    }

    /** One media library file a Bonumark export restores during confirmation. */
    public function addMedia(array $media): void
    {
        $path = (string)($media['public_path'] ?? '');
        $encoded = (string)json_encode($media, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->media[] = ['position' => ++$this->mediaPosition, 'public_path' => substr($path, 0, 255), 'item_json' => $encoded];
        $this->mediaBytes += strlen($encoded) + 256;
        if (count($this->media) >= self::BATCH_ROWS || $this->mediaBytes >= $this->batchBytes()) {
            $this->flushMedia();
        }
    }

    /**
     * Finish the preview: write what is left, and record what the preview
     * screen and the confirmation need. The preview can be confirmed only
     * once this has run.
     */
    public function finish(BMS_ImportResult $result): void
    {
        $this->flushItems();
        $this->flushMedia();
        $library = $result->mediaLibrary;
        $libraryToken = strtolower((string)($library['token'] ?? ''));
        if (preg_match('/^[a-f0-9]{24}$/', $libraryToken) === 1) {
            $this->stagingTokens[$libraryToken] = true;
        }
        $warnings = $result->allWarnings();
        $details = [
            'warnings' => $warnings,
            'remote_images' => $this->remoteImages,
            'staged_images' => $this->stagedImages,
            'earliest_published_at' => $this->earliestPublished,
            'staging_tokens' => array_keys($this->stagingTokens),
            'media_library' => [
                'token' => $libraryToken,
                'archive' => is_array($library['archive'] ?? null) ? $library['archive'] : [],
                // The folder an export sits in when it was zipped again.
                'root' => preg_match('#^[^/]+/$#D', (string)($library['root'] ?? '')) === 1 ? (string)$library['root'] : '',
            ],
            'place_references' => $this->places,
            'revisions' => ['count' => max(0, (int)($result->revisions['count'] ?? 0))],
        ];
        $statement = bms_db()->prepare('UPDATE ' . bms_table('import_previews') . " SET state = 'ready', item_count = ?, problem_count = ?, media_count = ?, details_json = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?");
        $statement->execute([$this->itemPosition, $this->problemCount, $this->mediaPosition, (string)json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $this->previewId]);
    }

    /** The staging folders this preview's items use so far. @return list<string> */
    public function stagingTokens(): array
    {
        return array_keys($this->stagingTokens);
    }

    private function batchBytes(): int
    {
        return min(4 * 1024 * 1024, intdiv(bms_import_database_packet_limit(), 2));
    }

    /** Count what the preview screen shows for every item, so it never reads them all. */
    private function collect(BMS_ImportItem $item): void
    {
        $this->remoteImages += count(bms_import_extract_remote_image_urls($item->body));
        $staged = bms_import_extract_staged_media_urls($item->body);
        $this->stagedImages += count($staged);
        $featured = trim($item->featuredMedia);
        if ($featured !== '') {
            if (bms_import_is_staged_media_url($featured)) {
                $this->stagedImages++;
            } elseif (bms_import_is_remote_http_url($featured)) {
                $this->remoteImages++;
            }
        }
        foreach (array_merge($staged, array_values(array_filter(array_map('strval', $item->mediaGallery), 'bms_import_is_staged_media_url'))) as $url) {
            $parsed = bms_import_parse_staged_media_url($url);
            if ($parsed['token'] !== '') {
                $this->stagingTokens[$parsed['token']] = true;
            }
        }
        $published = bms_normalize_utc_datetime($item->metaValue('published_at'));
        if ($published !== '' && ($this->earliestPublished === '' || $published < $this->earliestPublished)) {
            $this->earliestPublished = $published;
        }
        $placeId = (int)$item->metaValue('location_place_id');
        if ($placeId > 0 && !isset($this->places[(string)$placeId])) {
            $this->places[(string)$placeId] = ['name' => $item->metaValue('location_name'), 'locality' => $item->metaValue('location_locality')];
        }
    }

    private function flushItems(): void
    {
        if ($this->items === []) {
            return;
        }
        $values = [];
        $parameters = [];
        foreach ($this->items as $row) {
            $values[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
            array_push($parameters, $this->previewId, $row['position'], $row['content_type'], $row['slug'], $row['label'], $row['item_json'], $row['problems'], $row['has_problems']);
        }
        bms_db()->prepare('INSERT INTO ' . bms_table('import_preview_items') . ' (preview_id, position, content_type, slug, label, item_json, problems, has_problems) VALUES ' . implode(', ', $values))->execute($parameters);
        $this->items = [];
        $this->itemBytes = 0;
        $this->beat();
    }

    private function flushMedia(): void
    {
        if ($this->media === []) {
            return;
        }
        $values = [];
        $parameters = [];
        foreach ($this->media as $row) {
            $values[] = '(?, ?, ?, ?)';
            array_push($parameters, $this->previewId, $row['position'], $row['public_path'], $row['item_json']);
        }
        bms_db()->prepare('INSERT INTO ' . bms_table('import_preview_media') . ' (preview_id, position, public_path, item_json) VALUES ' . implode(', ', $values))->execute($parameters);
        $this->media = [];
        $this->mediaBytes = 0;
        $this->beat();
    }

    /** Show that the preview is still being written, at most every few seconds. */
    private function beat(): void
    {
        if (microtime(true) - $this->heartbeat < 5.0) {
            return;
        }
        $this->heartbeat = microtime(true);
        bms_db()->prepare('UPDATE ' . bms_table('import_previews') . ' SET item_count = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$this->itemPosition, $this->previewId]);
    }
}

/** A preview row with its JSON columns decoded. */
function bms_import_preview_decode(array $row): array
{
    foreach (['details_json' => 'details', 'restore_json' => 'restore', 'progress_json' => 'progress'] as $column => $key) {
        $decoded = json_decode((string)($row[$column] ?? ''), true);
        $row[$key] = is_array($decoded) ? $decoded : [];
        unset($row[$column]);
    }
    foreach (['id', 'user_id', 'format_version', 'item_count', 'problem_count', 'media_count', 'next_position'] as $column) {
        $row[$column] = (int)($row[$column] ?? 0);
    }
    $row['token'] = (string)($row['token'] ?? '');
    $row['state'] = (string)($row['state'] ?? '');
    return $row;
}

/** The preview with token $token, or null. */
function bms_import_preview_find(string $token): ?array
{
    if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1 || !bms_import_previews_ready()) {
        return null;
    }
    $statement = bms_db()->prepare('SELECT * FROM ' . bms_table('import_previews') . ' WHERE token = ? LIMIT 1');
    $statement->execute([$token]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? bms_import_preview_decode($row) : null;
}

/** Bind the preview with token $token to this session. */
function bms_import_preview_bind(string $token): void
{
    $_SESSION[bms_import_preview_session_key()] = ['token' => $token, 'format' => bms_import_preview_format_version()];
}

/**
 * The session's preview, ready to confirm, or null.
 *
 * A preview made by an earlier version, a preview found only as a file, a
 * preview another owner made, and a preview unused for an hour are
 * discarded. The first two are never confirmed, and the owner is told to
 * create the preview again. A preview whose writing stopped part way, at a
 * time or memory limit say, is discarded too, and the owner is told.
 *
 * @return array<string,mixed>|null
 */
function bms_import_get_preview(): ?array
{
    $entry = $_SESSION[bms_import_preview_session_key()] ?? null;
    if (!is_array($entry)) {
        return null;
    }
    $token = (string)($entry['token'] ?? '');
    if (isset($entry['preview_file']) || (int)($entry['format'] ?? 0) !== bms_import_preview_format_version()) {
        bms_import_discard_legacy_preview($entry);
        unset($_SESSION[bms_import_preview_session_key()]);
        bms_import_preview_refusal_notice();
        return null;
    }
    $preview = bms_import_preview_find($token);
    if ($preview === null) {
        unset($_SESSION[bms_import_preview_session_key()]);
        return null;
    }
    if ($preview['format_version'] !== bms_import_preview_format_version()) {
        bms_import_preview_delete($preview);
        unset($_SESSION[bms_import_preview_session_key()]);
        bms_import_preview_refusal_notice();
        return null;
    }
    $currentUser = (int)(bms_current_user_id() ?? 0);
    if ($preview['user_id'] !== $currentUser) {
        unset($_SESSION[bms_import_preview_session_key()]);
        return null;
    }
    $idle = time() - bms_import_preview_timestamp((string)($preview['updated_at'] ?? ''));
    if ($preview['state'] === 'preparing') {
        if ($idle < 120) {
            return null;
        }
        bms_import_preview_delete($preview);
        unset($_SESSION[bms_import_preview_session_key()]);
        bms_flash('The import preview stopped before it was finished, which happens when the server runs out of time or memory. Create the preview again; for a very large file, ask your host about PHP\'s limits.', 'error');
        return null;
    }
    if ($idle > bms_import_preview_idle_seconds()) {
        bms_import_preview_delete($preview);
        unset($_SESSION[bms_import_preview_session_key()]);
        return null;
    }
    return $preview;
}

/** Say once that a preview from an earlier version was discarded. */
function bms_import_preview_refusal_notice(): void
{
    bms_flash('Your import preview was made by an earlier version of Bonumark Stream, so it cannot be imported. It was discarded. Create the preview again.', 'warning');
}

/** A UTC DATETIME from the preview tables as a Unix time, or 0. */
function bms_import_preview_timestamp(string $value): int
{
    return bms_parse_timestamp($value, bms_utc_timezone()) ?? 0;
}

/** Record that the preview was just used, so it does not expire. */
function bms_import_preview_touch(int $previewId): void
{
    bms_db()->prepare('UPDATE ' . bms_table('import_previews') . ' SET updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$previewId]);
}

/** The staging folders a preview uses: its staged media, the export it restores media from, and the remote images it has fetched. @return list<string> */
function bms_import_preview_staging_tokens(array $preview): array
{
    $details = is_array($preview['details'] ?? null) ? $preview['details'] : [];
    $tokens = array_map('strval', is_array($details['staging_tokens'] ?? null) ? $details['staging_tokens'] : []);
    $tokens[] = (string)($details['media_library']['token'] ?? '');
    if (($preview['token'] ?? '') !== '' && is_dir(bms_import_staging_root(bms_import_pictures_token((string)$preview['token'])))) {
        $tokens[] = bms_import_pictures_token((string)$preview['token']);
    }
    return array_values(array_unique(array_filter(array_map('strtolower', $tokens), static fn(string $token): bool => preg_match('/^[a-f0-9]{24}$/', $token) === 1)));
}

/**
 * Remove a preview: its rows, a few thousand at a time, and the files it
 * staged.
 */
function bms_import_preview_delete(array $preview): void
{
    $previewId = (int)($preview['id'] ?? 0);
    if ($previewId > 0) {
        $pdo = bms_db();
        foreach (['import_preview_items', 'import_preview_media'] as $table) {
            $statement = $pdo->prepare('DELETE FROM ' . bms_table($table) . ' WHERE preview_id = ? LIMIT 5000');
            do {
                $statement->execute([$previewId]);
            } while ($statement->rowCount() >= 5000);
        }
        $pdo->prepare('DELETE FROM ' . bms_table('import_previews') . ' WHERE id = ?')->execute([$previewId]);
    }
    foreach (bms_import_preview_staging_tokens($preview) as $token) {
        bms_import_cleanup_staging_token($token);
    }
}

/**
 * Let go of the files an import that is over staged, the kept archive and
 * its list of files among them: nothing on the Import page can read them
 * again, also when an item failed or was passed over. The preview's rows
 * stay, for the list of what happened.
 */
function bms_import_preview_release_files(array $preview): void
{
    $tokens = bms_import_preview_staging_tokens($preview);
    if ($tokens === []) {
        return;
    }
    // The preview names them no more before they go: one that can't be
    // removed now is in no preview's use, and is swept.
    $details = array_diff_key((array)$preview['details'], ['staging_tokens' => true, 'media_library' => true]);
    bms_db()->prepare('UPDATE ' . bms_table('import_previews') . ' SET details_json = ? WHERE id = ?')
        ->execute([(string)json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), (int)$preview['id']]);
    foreach ($tokens as $token) {
        bms_import_cleanup_staging_token($token);
    }
}

/** Whether bms_import_preview_release_files() let go of the preview's files, so no item of it can be written any more. */
function bms_import_preview_files_released(array $preview): bool
{
    return !isset($preview['details']['media_library']);
}

/** Remove a preview that was started but never finished, by its id. */
function bms_import_preview_discard_unfinished(int $previewId, array $stagingTokens = []): void
{
    bms_import_preview_delete(['id' => $previewId, 'details' => ['staging_tokens' => $stagingTokens]]);
}

/** Clear the session's preview, whatever its format, and the files it staged. */
function bms_import_clear_preview(): void
{
    $entry = $_SESSION[bms_import_preview_session_key()] ?? null;
    unset($_SESSION[bms_import_preview_session_key()]);
    if (!is_array($entry)) {
        return;
    }
    if (isset($entry['preview_file']) || (int)($entry['format'] ?? 0) !== bms_import_preview_format_version()) {
        bms_import_discard_legacy_preview($entry);
        return;
    }
    $preview = bms_import_preview_find((string)($entry['token'] ?? ''));
    if ($preview !== null && $preview['user_id'] === (int)(bms_current_user_id() ?? 0)) {
        bms_import_preview_delete($preview);
    }
}

/**
 * The import of $preview is over: remove it, with its files. Another one that
 * was made while its last step ran stays, in the session and in the database.
 */
function bms_import_finish_preview(array $preview): void
{
    $entry = $_SESSION[bms_import_preview_session_key()] ?? null;
    if (is_array($entry) && hash_equals((string)$preview['token'], (string)($entry['token'] ?? ''))) {
        unset($_SESSION[bms_import_preview_session_key()]);
    }
    bms_import_preview_delete($preview);
}

/**
 * Remove a preview an earlier version wrote as a JSON file, and the files it
 * staged. The file is scanned, not decoded, so a preview of any size takes
 * little memory.
 */
function bms_import_discard_legacy_preview(array $entry): void
{
    $token = preg_replace('/[^a-f0-9]/i', '', (string)($entry['token'] ?? '')) ?? '';
    $path = $token !== '' ? bms_import_staging_root('') . '/previews/' . $token . '.json' : '';
    if ($path === '' || !is_file($path) || is_link($path)) {
        return;
    }
    foreach (bms_import_legacy_preview_tokens($path) as $staged) {
        bms_import_cleanup_staging_token($staged);
    }
    @unlink($path);
}

/** The staging folders a legacy preview file names, read a block at a time. @return list<string> */
function bms_import_legacy_preview_tokens(string $path): array
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return [];
    }
    $tokens = [];
    $carry = '';
    try {
        while (!feof($handle)) {
            $chunk = $carry . (string)fread($handle, 1048576);
            if (preg_match_all('#bms-import-media:\\\\?/\\\\?/([a-f0-9]{24})\\\\?/#i', $chunk, $matches)) {
                foreach ($matches[1] as $match) {
                    $tokens[strtolower($match)] = true;
                }
            }
            if (preg_match_all('#"media_library":\{"token":"([a-f0-9]{24})"#i', $chunk, $matches)) {
                foreach ($matches[1] as $match) {
                    $tokens[strtolower($match)] = true;
                }
            }
            $carry = substr($chunk, -128);
        }
    } finally {
        fclose($handle);
    }
    return array_keys($tokens);
}

/**
 * How the items of a preview stand: pending, imported, skipped, and failed.
 *
 * @return array{pending:int,imported:int,skipped:int,failed:int}
 */
function bms_import_preview_status_counts(int $previewId): array
{
    $counts = ['pending' => 0, 'imported' => 0, 'skipped' => 0, 'failed' => 0];
    $statement = bms_db()->prepare('SELECT status, COUNT(*) FROM ' . bms_table('import_preview_items') . ' WHERE preview_id = ? GROUP BY status');
    $statement->execute([$previewId]);
    foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$status, $count]) {
        $key = $status === null ? 'pending' : (string)$status;
        if (isset($counts[$key])) {
            $counts[$key] += (int)$count;
        }
    }
    return $counts;
}

/**
 * The filters of a preview's items beside "all": each with its SQL condition
 * and what the items it lists are. The results they look for are
 * bms_import_commit_item()'s.
 *
 * @return array<string,array{where:string,label:string}>
 */
function bms_import_preview_filters(): array
{
    $says = static fn(string $text): string => "status = 'imported' AND result LIKE " . bms_db()->quote('%' . addcslashes($text, '%_\\') . '%');
    return [
        'problems' => ['where' => 'has_problems = 1', 'label' => 'item(s) that cannot be imported'],
        'failed' => ['where' => "status = 'failed'", 'label' => 'item(s) that were not imported'],
        'renamed' => ['where' => $says(BMS_IMPORT_RESULT_RENAMED), 'label' => 'item(s) that got another address'],
        'skipped' => ['where' => "status = 'skipped'", 'label' => 'item(s) that were skipped'],
        'media' => ['where' => $says(BMS_IMPORT_RESULT_MEDIA), 'label' => 'item(s) with media that was not copied'],
        'empty' => ['where' => $says(BMS_IMPORT_RESULT_EMPTY), 'label' => 'item(s) that hold nothing to show'],
    ];
}

/**
 * How many items of a preview each filter lists, once they were imported.
 *
 * @return array{failed:int,renamed:int,skipped:int,media:int,empty:int}
 */
function bms_import_preview_result_counts(int $previewId): array
{
    $columns = [];
    foreach (array_diff_key(bms_import_preview_filters(), ['problems' => true]) as $name => $filter) {
        $columns[] = 'COALESCE(SUM(' . $filter['where'] . '), 0) AS `' . $name . '`';
    }
    $statement = bms_db()->prepare('SELECT ' . implode(', ', $columns) . ' FROM ' . bms_table('import_preview_items') . ' WHERE preview_id = ?');
    $statement->execute([$previewId]);
    return array_map('intval', (array)$statement->fetch(PDO::FETCH_ASSOC));
}

/** Items shown per page of a preview. */
function bms_import_preview_page_size(): int
{
    return 50;
}

/**
 * One page of a preview's items, in order. $filter is one of
 * bms_import_preview_filters(), or '' for all of them.
 *
 * @return array{items:list<array<string,mixed>>,total:int,page:int,pages:int}
 */
function bms_import_preview_items_page(array $preview, int $page, string $filter = ''): array
{
    $previewId = (int)$preview['id'];
    $size = bms_import_preview_page_size();
    $where = 'preview_id = ?';
    $parameters = [$previewId];
    $filters = bms_import_preview_filters();
    if (isset($filters[$filter])) {
        $where .= ' AND ' . $filters[$filter]['where'];
        $total = $filter === 'problems' ? (int)$preview['problem_count'] : bms_import_preview_result_counts($previewId)[$filter];
    } else {
        $total = (int)$preview['item_count'];
    }
    $pages = max(1, (int)ceil($total / $size));
    $page = max(1, min($page, $pages));
    $statement = bms_db()->prepare('SELECT position, label, item_json, problems, status, result FROM ' . bms_table('import_preview_items') . ' WHERE ' . $where . ' ORDER BY position LIMIT ' . $size . ' OFFSET ' . (($page - 1) * $size));
    $statement->execute($parameters);
    $items = [];
    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
        $item = json_decode((string)$row['item_json'], true);
        $problems = json_decode((string)($row['problems'] ?? ''), true);
        $items[] = [
            'position' => (int)$row['position'],
            'label' => (string)$row['label'],
            'item' => is_array($item) ? $item : [],
            'problems' => is_array($problems) ? array_values(array_map('strval', $problems)) : [],
            'status' => $row['status'] === null ? '' : (string)$row['status'],
            'result' => (string)($row['result'] ?? ''),
        ];
    }
    return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/**
 * The first $limit items of a preview the import could not write, or that
 * cannot be imported as they are, by name with the reason.
 *
 * @return list<array{position:int,label:string,reason:string}>
 */
function bms_import_preview_failures(int $previewId, int $limit = 10, bool $problemsOnly = false): array
{
    $sql = $problemsOnly
        ? 'SELECT position, label, problems AS reason FROM ' . bms_table('import_preview_items') . ' WHERE preview_id = ? AND has_problems = 1 ORDER BY position LIMIT ' . max(1, $limit)
        : 'SELECT position, label, result AS reason FROM ' . bms_table('import_preview_items') . " WHERE preview_id = ? AND status = 'failed' ORDER BY position LIMIT " . max(1, $limit);
    $statement = bms_db()->prepare($sql);
    $statement->execute([$previewId]);
    $failures = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $reason = (string)($row['reason'] ?? '');
        if ($problemsOnly) {
            $decoded = json_decode($reason, true);
            $reason = is_array($decoded) ? implode(' ', array_map('strval', $decoded)) : $reason;
        }
        $failures[] = ['position' => (int)$row['position'], 'label' => (string)$row['label'], 'reason' => $reason];
    }
    return $failures;
}

/** Store a preview's import choices and step progress. */
function bms_import_preview_save_progress(int $previewId, array $progress): void
{
    bms_db()->prepare('UPDATE ' . bms_table('import_previews') . ' SET progress_json = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute([(string)json_encode($progress, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $previewId]);
}

/** Store a preview's media library restore state. */
function bms_import_preview_save_restore(int $previewId, array $restore): void
{
    bms_db()->prepare('UPDATE ' . bms_table('import_previews') . ' SET restore_json = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute([(string)json_encode($restore, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $previewId]);
}

/**
 * For bms_sweep_stale_temporary_files(): remove the previews nobody has used
 * since $cutoff (a Unix time), with what they staged, and return how many
 * were removed and the staging folders the remaining previews still use.
 *
 * @return array{removed:int,in_use:array<string,true>}
 */
function bms_import_preview_sweep(int $cutoff): array
{
    $result = ['removed' => 0, 'in_use' => []];
    if (!bms_import_previews_ready()) {
        return $result;
    }
    $statement = bms_db()->prepare('SELECT * FROM ' . bms_table('import_previews') . ' WHERE updated_at < ? ORDER BY id LIMIT 100');
    $statement->execute([gmdate('Y-m-d H:i:s', $cutoff)]);
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        bms_import_preview_delete(bms_import_preview_decode($row));
        $result['removed']++;
    }
    foreach (bms_db()->query('SELECT token, details_json FROM ' . bms_table('import_previews'))->fetchAll(PDO::FETCH_KEY_PAIR) as $preview => $details) {
        $decoded = json_decode((string)$details, true);
        foreach (bms_import_preview_staging_tokens(['token' => (string)$preview, 'details' => is_array($decoded) ? $decoded : []]) as $token) {
            $result['in_use'][$token] = true;
        }
    }
    return $result;
}
