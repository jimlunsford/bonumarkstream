<?php
/**
 * Exports built in steps.
 *
 * An export is a job: a private folder under tmp/exports/ that holds the ZIP
 * as it grows, its central directory, and a small state file. Each request
 * works on the job for about ten seconds and stops at the next boundary, so a
 * large site's export completes over several requests, each well inside
 * ordinary PHP time limits. A small site's export finishes in the first
 * request and downloads at once, as before.
 *
 * BMS_ZipWriter appends entries to the ZIP and records each one's central
 * directory entry; the archive is finished, with its central directory, only
 * once every entry is written. The state names how many bytes of each file
 * are complete, so a request stopped part way, at PHP's time limit say,
 * leaves at most a partial entry that the next step cuts off and writes
 * again. The same holds for the files the job writes beside the ZIP, the
 * private SQL and the list of Markdown documents: what a stopped request
 * wrote past the state is cut off, and a part that has used such a file
 * removes it only once the saved state has moved past that part.
 *
 * Posts are read one at a time, and a step looks at which there are when it
 * starts and when it has written all it knew of (bms_export_each_post()). So
 * a post that goes out, or is moved, while the export is built is in it, and
 * no post is in it twice. The contents are those of the single-request
 * export this replaces.
 *
 * A job belongs to the session that started it. Cancelling it, starting
 * another, a failed step, and signing out remove it at once; one nobody
 * continues for an hour is removed on the next visit to Export, and
 * bms_sweep_stale_temporary_files() removes any left for a day.
 */
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/portability.php';

/**
 * Writes a ZIP archive an entry at a time, across requests. Entries are
 * written with their sizes and CRC in the local header; ZIP64 records are
 * added when an archive, an entry, or the number of entries needs them. An
 * entry that another one of its name takes the place of (replaced()) is left
 * out of the central directory, which is what the archive holds.
 */
final class BMS_ZipWriter
{

    /** @var resource */
    private $archive;
    /** @var resource */
    private $central;
    private int $offset;
    private int $entries;
    private int $centralBytes;
    /** @var array<string,true> the names of which only the last entry counts */
    private array $replaced;

    /** @param resource $archive @param resource $central @param list<string> $replaced */
    private function __construct($archive, $central, int $offset, int $entries, int $centralBytes, array $replaced)
    {
        $this->archive = $archive;
        $this->central = $central;
        $this->offset = $offset;
        $this->entries = $entries;
        $this->centralBytes = $centralBytes;
        $this->replaced = array_fill_keys($replaced, true);
    }

    /**
     * Open the archive at $archivePath with its central directory at
     * $centralPath, as $state left them. Bytes past the state, written by a
     * step that stopped part way, are cut off.
     *
     * @param array{offset?:int,entries?:int,central_bytes?:int,replaced?:list<string>} $state
     */
    public static function open(string $archivePath, string $centralPath, array $state): self
    {
        $archive = fopen($archivePath, 'c+b');
        $central = $archive !== false ? fopen($centralPath, 'c+b') : false;
        if ($archive === false || $central === false) {
            throw new RuntimeException('Could not open the export ZIP.');
        }
        $offset = max(0, (int)($state['offset'] ?? 0));
        $centralBytes = max(0, (int)($state['central_bytes'] ?? 0));
        if (!ftruncate($archive, $offset) || !ftruncate($central, $centralBytes)) {
            throw new RuntimeException('Could not prepare the export ZIP.');
        }
        fseek($archive, $offset);
        fseek($central, $centralBytes);
        return new self($archive, $central, $offset, max(0, (int)($state['entries'] ?? 0)), $centralBytes, array_map('strval', (array)($state['replaced'] ?? [])));
    }

    /**
     * The size or offset from which ZIP64 fields are written: just under
     * the 4 GB the classic fields hold. Tests may define
     * BMS_ZIP_WRITER_ZIP64_FROM to reach every ZIP64 record with a small
     * archive.
     */
    private static function zip64From(): int
    {
        return defined('BMS_ZIP_WRITER_ZIP64_FROM') ? max(1, (int)BMS_ZIP_WRITER_ZIP64_FROM) : 0xFFFF0000;
    }

    /** @return array{offset:int,entries:int,central_bytes:int,replaced?:list<string>} */
    public function state(): array
    {
        return ['offset' => $this->offset, 'entries' => $this->entries, 'central_bytes' => $this->centralBytes] + ($this->replaced !== [] ? ['replaced' => array_map('strval', array_keys($this->replaced))] : []);
    }

    /** Of the entries named $name, only the last one counts from here on. */
    public function replaced(string $name): void
    {
        $this->replaced[$name] = true;
    }

    /** Write what is buffered, so the state names only bytes on disk. */
    public function flush(): void
    {
        if (!fflush($this->archive) || !fflush($this->central)) {
            throw new RuntimeException('Could not write the export ZIP. Check the available storage.');
        }
    }

    public function close(): void
    {
        if (is_resource($this->archive)) {
            fclose($this->archive);
        }
        if (is_resource($this->central)) {
            fclose($this->central);
        }
    }

    /** Add $data as the entry $name, compressed unless that would not make it smaller. */
    public function addString(string $name, string $data, bool $compress = true, ?int $time = null): void
    {
        // One time for both headers: the local header and the central
        // directory must agree.
        $time = $time ?? time();
        $crc = crc32($data);
        $size = strlen($data);
        $method = 0;
        $payload = $data;
        if ($compress && $size > 0) {
            $deflated = gzdeflate($data, 6);
            if ($deflated !== false && strlen($deflated) < $size) {
                $payload = $deflated;
                $method = 8;
            }
        }
        $headerAt = $this->offset;
        $zip64 = $size >= self::zip64From();
        $this->write($this->localHeader($name, $method, $time, $crc, strlen($payload), $size, $zip64));
        $this->write($payload);
        $this->record($name, $method, $time, $crc, strlen($payload), $size, $headerAt, $zip64);
    }

    /**
     * Add the file at $path as the entry $name, read a block at a time, so a
     * file of any size takes little memory. With $compress false it is
     * stored as it is, as already-compressed media should be. Throws
     * BmsExportFileUnreadable, with nothing of the entry in the archive, when
     * the file can't be read whole.
     */
    public function addFile(string $name, string $path, bool $compress, ?int $time = null): void
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        $input = $size !== false ? @fopen($path, 'rb') : false;
        if ($input === false) {
            throw new BmsExportFileUnreadable('Could not read a file for the export ZIP.');
        }
        $time = $time ?? ((int)@filemtime($path) ?: time());
        $zip64 = (int)$size >= self::zip64From();
        $headerAt = $this->offset;
        try {
            if (!$compress || (int)$size === 0) {
                $sum = @hash_file('crc32b', $path);
                if ($sum === false) {
                    throw new BmsExportFileUnreadable('Could not read a file for the export ZIP.');
                }
                $crc = (int)hexdec($sum);
                $this->write($this->localHeader($name, 0, $time, $crc, (int)$size, (int)$size, $zip64));
                $copied = 0;
                while (!feof($input) && $copied <= (int)$size) {
                    $chunk = @fread($input, 1048576);
                    if ($chunk === false) {
                        break;
                    }
                    $copied += strlen($chunk);
                    $this->write($chunk);
                }
                if ($copied !== (int)$size) {
                    $this->rewind($headerAt);
                    throw new BmsExportFileUnreadable('A file changed while it was added to the export ZIP.');
                }
                $this->record($name, 0, $time, $crc, (int)$size, (int)$size, $headerAt, $zip64);
                return;
            }
            // The local header is written first and completed once the
            // compressed size and CRC are known.
            $this->write($this->localHeader($name, 8, $time, 0, 0, 0, $zip64));
            $context = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
            $hash = hash_init('crc32b');
            $read = 0;
            $written = 0;
            while (!feof($input)) {
                $chunk = @fread($input, 1048576);
                if ($chunk === false) {
                    break;
                }
                if ($chunk === '') {
                    continue;
                }
                $read += strlen($chunk);
                hash_update($hash, $chunk);
                $out = deflate_add($context, $chunk, ZLIB_NO_FLUSH);
                $written += strlen($out);
                $this->write($out);
            }
            $out = deflate_add($context, '', ZLIB_FINISH);
            $written += strlen($out);
            $this->write($out);
            if ($read !== (int)$size) {
                $this->rewind($headerAt);
                throw new BmsExportFileUnreadable('A file changed while it was added to the export ZIP.');
            }
            $crc = (int)hexdec(hash_final($hash));
            $end = $this->offset;
            fseek($this->archive, $headerAt + 14);
            fwrite($this->archive, $zip64 ? pack('V', $crc) : pack('VVV', $crc, $written, $read));
            if ($zip64) {
                fseek($this->archive, $headerAt + 30 + strlen($name) + 4);
                fwrite($this->archive, pack('PP', $read, $written));
            }
            fseek($this->archive, $end);
            $this->record($name, 8, $time, $crc, $written, $read, $headerAt, $zip64);
        } finally {
            fclose($input);
        }
    }

    /** Write the central directory and the end records. The archive is complete afterwards. */
    public function finish(): void
    {
        $this->flush();
        $centralAt = $this->offset;
        fseek($this->central, 0);
        if ($this->replaced !== []) {
            $this->writeRecordsThatCount();
        } else {
            $copied = stream_copy_to_stream($this->central, $this->archive);
            if ($copied !== $this->centralBytes) {
                throw new RuntimeException('Could not finish the export ZIP.');
            }
            $this->offset += $copied;
        }
        $needs64 = $this->entries >= 0xFFFF || $centralAt >= self::zip64From() || $this->centralBytes >= self::zip64From();
        if ($needs64) {
            // The ZIP64 end record holds the real values; the classic one
            // says so with its largest values.
            $record64At = $this->offset;
            $this->write(pack('VPvvVVPPPP', 0x06064b50, 44, 0x0314, 45, 0, 0, $this->entries, $this->entries, $this->centralBytes, $centralAt));
            $this->write(pack('VVPV', 0x07064b50, 0, $record64At, 1));
        }
        $this->write(pack('VvvvvVVv',
            0x06054b50, 0, 0,
            $needs64 ? 0xFFFF : $this->entries, $needs64 ? 0xFFFF : $this->entries,
            $needs64 ? 0xFFFFFFFF : $this->centralBytes, $needs64 ? 0xFFFFFFFF : $centralAt, 0));
        $this->flush();
    }

    /** Write the central directory without the entries that were replaced. */
    private function writeRecordsThatCount(): void
    {
        $more = [];
        foreach ($this->records() as $name => $record) {
            if (isset($this->replaced[$name])) {
                $more[$name] = ($more[$name] ?? 0) + 1;
            }
        }
        $this->entries = 0;
        $began = $this->offset;
        foreach ($this->records() as $name => $record) {
            if (!isset($more[$name]) || --$more[$name] === 0) {
                $this->write($record);
                $this->entries++;
            }
        }
        $this->centralBytes = $this->offset - $began;
    }

    /** The records of the central directory, each by the name of its entry. @return Generator<string,string> */
    private function records(): Generator
    {
        fseek($this->central, 0);
        for ($read = 0, $bytes = $this->centralBytes; $read < $bytes; $read += strlen($record)) {
            $record = (string)fread($this->central, 46);
            $lengths = strlen($record) === 46 ? unpack('vname/vextra/vcomment', $record, 28) : false;
            if ($lengths === false) {
                throw new RuntimeException('Could not finish the export ZIP.');
            }
            $record .= (string)fread($this->central, max(1, array_sum($lengths)));
            yield substr($record, 46, $lengths['name']) => $record;
        }
    }

    /** Take the bytes from $offset on out of the archive: an entry that was not finished. */
    private function rewind(int $offset): void
    {
        if (!fflush($this->archive) || !ftruncate($this->archive, $offset) || fseek($this->archive, $offset) !== 0) {
            throw new RuntimeException('Could not write the export ZIP. Check the available storage.');
        }
        $this->offset = $offset;
    }

    private function write(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }
        $length = strlen($bytes);
        $done = 0;
        while ($done < $length) {
            $wrote = fwrite($this->archive, $done === 0 ? $bytes : substr($bytes, $done));
            if ($wrote === false || $wrote === 0) {
                throw new RuntimeException('Could not write the export ZIP. Check the available storage.');
            }
            $done += $wrote;
        }
        $this->offset += $length;
    }

    /** DOS time and date of a Unix time, as ZIP headers hold them. @return array{int,int} */
    private static function dosTime(int $time): array
    {
        $parts = getdate(max($time, mktime(0, 0, 0, 1, 1, 1980)));
        return [
            ($parts['hours'] << 11) | ($parts['minutes'] << 5) | intdiv($parts['seconds'], 2),
            (($parts['year'] - 1980) << 9) | ($parts['mon'] << 5) | $parts['mday'],
        ];
    }

    private static function flags(string $name): int
    {
        // Names with bytes outside ASCII are UTF-8.
        return preg_match('/[\x80-\xFF]/', $name) === 1 ? 0x0800 : 0;
    }

    private function localHeader(string $name, int $method, int $time, int $crc, int $compressed, int $size, bool $zip64): string
    {
        [$dosTime, $dosDate] = self::dosTime($time);
        $extra = $zip64 ? pack('vvPP', 0x0001, 16, $size, $compressed) : '';
        return pack('VvvvvvVVVvv',
            0x04034b50, $zip64 ? 45 : 20, self::flags($name), $method, $dosTime, $dosDate, $crc,
            $zip64 ? 0xFFFFFFFF : $compressed, $zip64 ? 0xFFFFFFFF : $size,
            strlen($name), strlen($extra)) . $name . $extra;
    }

    private function record(string $name, int $method, int $time, int $crc, int $compressed, int $size, int $headerAt, bool $zip64): void
    {
        [$dosTime, $dosDate] = self::dosTime($time);
        $farOffset = $headerAt >= self::zip64From();
        $extra = '';
        if ($zip64 || $farOffset) {
            $fields = ($zip64 ? pack('PP', $size, $compressed) : '') . ($farOffset ? pack('P', $headerAt) : '');
            $extra = pack('vv', 0x0001, strlen($fields)) . $fields;
        }
        $entry = pack('VvvvvvvVVVvvvvvVV',
            0x02014b50, 0x0314, ($zip64 || $farOffset) ? 45 : 20, self::flags($name), $method, $dosTime, $dosDate, $crc,
            $zip64 ? 0xFFFFFFFF : $compressed, $zip64 ? 0xFFFFFFFF : $size,
            strlen($name), strlen($extra), 0, 0, 0, 0100644 << 16,
            $farOffset ? 0xFFFFFFFF : $headerAt) . $name . $extra;
        if (fwrite($this->central, $entry) !== strlen($entry)) {
            throw new RuntimeException('Could not write the export ZIP. Check the available storage.');
        }
        $this->centralBytes += strlen($entry);
        $this->entries++;
    }
}

/** A file that can't be read, so it can't be added to an export. */
final class BmsExportFileUnreadable extends RuntimeException
{
}

/**
 * Note in the export job $job that the file $name can't be read, so it isn't
 * in the ZIP. The first 100 are named, each once, and all are counted.
 */
function bms_export_leave_out(array &$job, string $name): void
{
    if (in_array($name, (array)($job['left_out'] ?? []), true)) {
        return;
    }
    $job['left_out_count'] = (int)($job['left_out_count'] ?? 0) + 1;
    if (count((array)($job['left_out'] ?? [])) < 100) {
        $job['left_out'][] = $name;
    }
}

/**
 * What it means for the export job $job that reading $table failed with $e.
 * When the connection is lost, the export fails with that reason: nothing
 * after it could be read. Otherwise the table is named as left out, unless
 * the site has none of that name.
 */
function bms_export_table_not_read(array &$job, string $table, Throwable $e): void
{
    try {
        bms_db()->query('SELECT 1')->fetchColumn();
    } catch (Throwable $lost) {
        throw new RuntimeException('The connection to the database was lost while the export read it. Start the export again.', 0, $e);
    }
    if ((string)(bms_database_error_in($e)?->errorInfo[0] ?? '') !== '42S02') {
        bms_export_leave_out($job, 'the table ' . $table);
    }
}

/** What Export says of the files that are not in $job's ZIP, with a space before it, or ''. */
function bms_export_left_out_text(array $job): string
{
    $names = array_map('strval', (array)($job['left_out'] ?? []));
    $count = max(count($names), (int)($job['left_out_count'] ?? 0));
    $what = array_filter($names, static fn(string $name): bool => str_starts_with($name, 'the table ')) === [] ? 'file(s)' : 'file(s) or table(s)';
    return $count === 0 ? '' : ' ' . $count . ' ' . $what . ' could not be read and are not in it: ' . implode(', ', array_slice($names, 0, 10)) . ($count > 10 ? ', and others. EXPORT.txt in the ZIP names more' : '') . '.';
}

/** The kinds of export Admin → Export builds. */
function bms_export_kinds(): array
{
    return ['markdown', 'static', 'media', 'database', 'full'];
}

/**
 * The work of each kind of export, in the order its entries are written. The
 * pages of the Stream Posts come before all that link them, so that a post
 * which is moved to Trash while those are written has its page there, and
 * those of the posts that went out meanwhile, or took the address of another,
 * come after (static_late_posts).
 */
function bms_export_job_phases(string $kind): array
{
    return match ($kind) {
        'markdown' => ['markdown', 'markdown_files', 'versions', 'export_txt', 'finish'],
        'static' => ['static_posts', 'static_archive', 'static_index', 'static_pages', 'static_late_posts', 'static_assets', 'static_media', 'export_txt', 'finish'],
        'media' => ['media', 'export_txt', 'finish'],
        'database' => ['database', 'database_file', 'export_txt', 'finish'],
        'full' => ['markdown', 'markdown_files', 'versions', 'revisions', 'revision_files', 'static_posts', 'static_archive', 'static_index', 'static_pages', 'static_late_posts', 'static_assets', 'media', 'database', 'database_file', 'export_txt', 'finish'],
        default => throw new RuntimeException('Unknown export type.'),
    };
}

/** The time one request may spend on an export before it stops and lets the owner continue. */
function bms_export_step_seconds(): float
{
    $limit = (int)ini_get('max_execution_time');
    return $limit > 0 ? max(2.0, min(10.0, $limit * 0.4)) : 10.0;
}

/**
 * The version of an export job's state. It changes when the parts of an
 * export change, as when the Full export began to carry revisions, or what
 * their state holds, as when it began to name how many bytes of each file
 * beside the ZIP are complete.
 */
function bms_export_job_version(): int
{
    return 5;
}

/** Seconds without a step after which an export the owner started is abandoned. */
function bms_export_job_idle_seconds(): int
{
    return 3600;
}

function bms_export_job_session_key(): string
{
    return 'bms_export_job';
}

/** The folder of the export job $token, or of all of them. */
function bms_export_job_directory(string $token = ''): string
{
    $root = bms_root_path('tmp/exports');
    $token = preg_replace('/[^a-f0-9]/', '', strtolower($token)) ?? '';
    return $token !== '' ? $root . '/export-' . $token : $root;
}

/** Start an export of $kind for the signed-in owner. */
function bms_export_job_start(string $kind): array
{
    bms_export_job_phases($kind);
    $token = bin2hex(random_bytes(12));
    $directory = bms_export_job_directory($token);
    if (!bms_make_folder($directory, 0700)) {
        throw new RuntimeException('Could not create export directory.');
    }
    $job = [
        'version' => bms_export_job_version(),
        'token' => $token,
        'kind' => $kind,
        'user_id' => (int)(bms_current_user_id() ?? 0),
        'filename' => 'bonumark-stream-export-' . $kind . '-' . date('Ymd-His') . '.zip',
        'started_at' => time(),
        'updated_at' => time(),
        'phase' => 0,
        'cursor' => [],
        'zip' => ['offset' => 0, 'entries' => 0, 'central_bytes' => 0],
        'done' => false,
        'steps' => 0,
    ];
    bms_export_job_save($job);
    $_SESSION[bms_export_job_session_key()] = ['token' => $token];
    return $job;
}

/** Save a job's state, replacing the earlier one in one rename. */
function bms_export_job_save(array $job): void
{
    $directory = bms_export_job_directory((string)$job['token']);
    $job['updated_at'] = time();
    $temporary = $directory . '/state.json.' . bin2hex(random_bytes(4));
    $encoded = json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($encoded) || file_put_contents($temporary, $encoded) === false || !rename($temporary, $directory . '/state.json')) {
        @unlink($temporary);
        throw new RuntimeException('Could not save the export progress.');
    }
}

/** The job with token $token, or null. */
function bms_export_job_load(string $token): ?array
{
    if (preg_match('/^[a-f0-9]{24}$/', $token) !== 1) {
        return null;
    }
    $directory = bms_export_job_directory($token);
    if (is_link($directory) || !is_file($directory . '/state.json')) {
        return null;
    }
    $job = json_decode((string)file_get_contents($directory . '/state.json'), true);
    return is_array($job) && (string)($job['token'] ?? '') === $token ? $job : null;
}

/**
 * The session's unfinished export, or null. One that belongs to another
 * owner is not returned; one nobody has continued for an hour is removed.
 */
function bms_export_job_current(): ?array
{
    $entry = $_SESSION[bms_export_job_session_key()] ?? null;
    if (!is_array($entry)) {
        return null;
    }
    $job = bms_export_job_load((string)($entry['token'] ?? ''));
    if ($job === null || (int)($job['user_id'] ?? -1) !== (int)(bms_current_user_id() ?? 0)) {
        unset($_SESSION[bms_export_job_session_key()]);
        return null;
    }
    if ((int)($job['version'] ?? 0) !== bms_export_job_version()) {
        // Started by an earlier version, whose parts were numbered
        // differently: the owner starts the export again.
        bms_export_job_delete($job);
        unset($_SESSION[bms_export_job_session_key()]);
        return null;
    }
    if (time() - (int)($job['updated_at'] ?? 0) > bms_export_job_idle_seconds()) {
        bms_export_job_delete($job);
        unset($_SESSION[bms_export_job_session_key()]);
        return null;
    }
    return $job;
}

/** Remove a job's folder and everything in it. */
function bms_export_job_delete(array $job): void
{
    $directory = bms_export_job_directory((string)($job['token'] ?? ''));
    if ($directory === bms_export_job_directory() || is_link($directory) || !is_dir($directory)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($directory);
}

/** Remove the session's export, finished or not. */
function bms_export_job_clear(): void
{
    $entry = $_SESSION[bms_export_job_session_key()] ?? null;
    unset($_SESSION[bms_export_job_session_key()]);
    if (is_array($entry)) {
        $job = bms_export_job_load((string)($entry['token'] ?? ''));
        if ($job !== null) {
            bms_export_job_delete($job);
        }
    }
}

/** The finished archive of a job. */
function bms_export_job_archive_path(array $job): string
{
    return bms_export_job_directory((string)$job['token']) . '/export.zip';
}

/**
 * Work on a job until $deadline (a microtime) passes or the export is
 * finished, at least one unit of work in either case, and save where it
 * stopped. Only one request works on a job at a time.
 */
function bms_export_job_step(array $job, float $deadline): array
{
    $directory = bms_export_job_directory((string)$job['token']);
    $lock = fopen($directory . '/lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock !== false) {
            fclose($lock);
        }
        throw new RuntimeException('This export is already running in another window or tab. Wait for it to finish, then reload this page.');
    }
    $zip = null;
    try {
        $zip = BMS_ZipWriter::open($directory . '/export.zip', $directory . '/central.bin', (array)$job['zip']);
        $phases = bms_export_job_phases((string)$job['kind']);
        $job['steps'] = (int)($job['steps'] ?? 0) + 1;
        $worked = false;
        while (!$job['done']) {
            $phase = $phases[(int)$job['phase']] ?? 'finish';
            $finished = bms_export_run_phase($phase, $job, $zip, $deadline, $worked);
            $worked = true;
            if ($finished) {
                $job['phase'] = (int)$job['phase'] + 1;
                $job['cursor'] = [];
                $job['done'] = $phase === 'finish';
            }
            $zip->flush();
            $job['zip'] = $zip->state();
            bms_export_job_save($job);
            if ($finished) {
                // Only now that the saved state has moved past the part: a
                // step stopped before the save does the part again, and
                // reads these files again.
                foreach (bms_export_phase_spent_files($phase) as $file) {
                    @unlink($directory . '/' . $file);
                }
            }
            if (!$job['done'] && microtime(true) >= $deadline) {
                break;
            }
        }
        return $job;
    } finally {
        $zip?->close();
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * The files in a job's folder that phase $phase reads and nothing after it
 * does. bms_export_job_step() removes them once the phase is finished and
 * saved.
 *
 * @return list<string>
 */
function bms_export_phase_spent_files(string $phase): array
{
    return match ($phase) {
        // A Full export's revisions name their post's entry by it.
        'revisions' => ['manifest-items.json'],
        'static_late_posts' => ['static-posts.txt'],
        'versions', 'revision_files', 'static_assets', 'static_media', 'media' => [bms_export_directory_list_name($phase)],
        'database_file' => ['database.sql'],
        default => [],
    };
}

/**
 * Open the file $path in a job's folder to write after its first $bytes,
 * the bytes the job's state names as complete. Bytes past them, written by
 * a step that stopped before it saved where it was, are cut off, as
 * BMS_ZipWriter::open() cuts off the archive's. A file shorter than that has
 * lost what the state names, so the export cannot go on.
 *
 * @return resource
 */
function bms_export_job_file_open(string $path, int $bytes, string $failure)
{
    $file = fopen($path, 'c+b');
    if ($file === false) {
        throw new RuntimeException($failure);
    }
    $stat = fstat($file);
    if ($stat === false || (int)$stat['size'] < $bytes || !ftruncate($file, $bytes) || fseek($file, $bytes) !== 0) {
        fclose($file);
        throw new RuntimeException($failure);
    }
    return $file;
}

/**
 * Write $bytes to a file bms_export_job_file_open() opened, and return how
 * many bytes the file holds now.
 *
 * @param resource $file
 */
function bms_export_job_file_write($file, string $bytes, string $failure): int
{
    if (fwrite($file, $bytes) !== strlen($bytes)) {
        throw new RuntimeException($failure . ' Check the available storage.');
    }
    $position = ftell($file);
    if ($position === false) {
        throw new RuntimeException($failure);
    }
    return $position;
}

/**
 * Run phase $phase of a job until it finishes or $deadline passes. Returns
 * true when the phase is finished. $job['cursor'] holds where it stopped.
 */
function bms_export_run_phase(string $phase, array &$job, BMS_ZipWriter $zip, float $deadline, bool $worked): bool
{
    $cursor = &$job['cursor'];
    // A step does at least one unit of work before it stops for time.
    $timeUp = static function () use ($deadline, &$worked): bool {
        if (!$worked) {
            $worked = true;
            return false;
        }
        return microtime(true) >= $deadline;
    };
    $directory = bms_export_job_directory((string)$job['token']);
    switch ($phase) {
        case 'markdown':
            return bms_export_markdown_phase($cursor, $zip, $directory, $timeUp);
        case 'markdown_files':
            return bms_export_markdown_files_phase($job, $cursor, $zip, $directory);
        case 'versions':
            // Files an earlier version left in content/versions/, kept as
            // owner data. Nothing writes there now.
            return bms_export_directory_phase($job, $cursor, $zip, $directory, $phase, bms_content_path('versions'), 'content/versions', false, $timeUp);
        case 'revisions':
            return bms_export_revisions_phase($cursor, $zip, $directory, $timeUp);
        case 'revision_files':
            // Revision texts earlier versions kept as files, under
            // content/revisions/. Each revision that names one also carries
            // its text; the files are kept as they are, as owner data.
            return bms_export_directory_phase($job, $cursor, $zip, $directory, $phase, bms_content_path('revisions'), 'content/revisions', false, $timeUp);
        case 'static_posts':
        case 'static_archive':
        case 'static_index':
        case 'static_pages':
        case 'static_late_posts':
            return bms_export_static_phase($phase, $cursor, $zip, $directory, $timeUp);
        case 'static_assets':
            return bms_export_directory_phase($job, $cursor, $zip, $directory, $phase, bms_public_path('assets'), 'static/assets', false, $timeUp);
        case 'static_media':
            return bms_export_directory_phase($job, $cursor, $zip, $directory, $phase, bms_public_path('media'), 'static/media', true, $timeUp);
        case 'media':
            return bms_export_directory_phase($job, $cursor, $zip, $directory, $phase, bms_public_path('media'), 'media', true, $timeUp);
        case 'database':
            return bms_export_database_phase($job, $cursor, $directory, $timeUp);
        case 'database_file':
            $zip->addFile('database/bonumark.sql', $directory . '/database.sql', true);
            return true;
        case 'export_txt':
            $kind = (string)$job['kind'];
            $note = $kind === 'full' ? "Media: stored once, in media/. To publish the static copy in static/, copy media/ to static/media/.\n" : '';
            $zip->addString('EXPORT.txt', "Bonumark Stream export\nType: {$kind}\nVersion: " . bms_version() . "\nGenerated: " . date('c') . "\n" . $note
                . (empty($job['left_out']) ? '' : 'Files left out: ' . (int)$job['left_out_count'] . ", because they could not be read:\n" . implode("\n", array_map(static fn($name): string => '- ' . $name, (array)$job['left_out'])) . "\n"));
            return true;
        case 'finish':
            $zip->finish();
            return true;
    }
    throw new RuntimeException('Unknown export step.');
}

/** What a job has done and is doing, for the owner. */
function bms_export_job_progress_text(array $job): string
{
    $labels = [
        'markdown' => 'Writing Stream Posts and Pages as Markdown',
        'markdown_files' => 'Writing the Markdown manifest and media library details',
        'versions' => 'Adding stored content versions',
        'revisions' => 'Writing the revisions of Stream Posts and Pages',
        'revision_files' => 'Adding stored revision files',
        'static_posts' => 'Writing the static copy of each published Stream Post',
        'static_archive' => 'Writing the static Stream archive and home page',
        'static_index' => 'Writing the static feeds and sitemap',
        'static_pages' => 'Writing the static copy of each Page',
        'static_late_posts' => 'Writing the static copy of the Stream Posts published since',
        'static_assets' => 'Adding the static site\'s assets',
        'static_media' => 'Adding media files to the static copy',
        'media' => 'Adding media files',
        'database' => 'Writing the private database copy',
        'database_file' => 'Adding the private database copy',
        'export_txt' => 'Finishing the export',
        'finish' => 'Finishing the export',
    ];
    if (!empty($job['done'])) {
        return 'The export is ready to download.';
    }
    $phases = bms_export_job_phases((string)$job['kind']);
    $phase = $phases[(int)$job['phase']] ?? 'finish';
    $cursor = is_array($job['cursor'] ?? null) ? $job['cursor'] : [];
    $text = ($labels[$phase] ?? 'Building the export') . ' (part ' . min(count($phases), (int)$job['phase'] + 1) . ' of ' . count($phases) . ')';
    if (isset($cursor['done'], $cursor['total']) && (int)$cursor['total'] > 0) {
        $text .= ': ' . number_format((int)$cursor['done']) . ' of ' . number_format((int)$cursor['total']) . ' done';
    }
    return $text . '.';
}

/**
 * Whether this site keeps posts in its database, as every one does by now.
 * Throws when the database can't say, so that no export goes out without
 * the posts and looks whole.
 */
function bms_export_has_posts(): bool
{
    if (bms_database_content_enabled() && bms_database_content_columns_ready()) {
        return true;
    }
    $columns = bms_db()->query('SHOW COLUMNS FROM ' . bms_table('posts') . " LIKE 'content_body'")->fetch() !== false;
    if ($columns && bms_database_content_enabled()) {
        throw new RuntimeException('The posts could not be read from the database. Start the export again.');
    }
    return false;
}

/**
 * Hand $write the row of each post the condition $where names, once, in the
 * order $order: false when $timeUp() stops it before it is through. Each row
 * is read when its turn comes. The list is made again when every post in it
 * is written, so one that went out, was restored or was made meanwhile comes
 * too. $cursor['ids'] holds the numbers of the posts written, so one that
 * changed its place since, and one a later step finds, isn't written again.
 *
 * @param callable(array<string,mixed>): void $write
 */
function bms_export_each_post(array &$cursor, string $where, string $order, callable $write, callable $timeUp): bool
{
    $cursor += ['ids' => [], 'done' => 0, 'total' => 0];
    if (!bms_export_has_posts()) {
        return true;
    }
    $posts = bms_table('posts');
    $written = array_fill_keys((array)$cursor['ids'], true);
    $read = bms_db()->prepare('SELECT * FROM ' . $posts . ' WHERE id = ? AND (' . $where . ')');
    while (true) {
        $ids = array_map('intval', bms_db()->query('SELECT id FROM ' . $posts . ' WHERE ' . $where . ' ORDER BY ' . $order)->fetchAll(PDO::FETCH_COLUMN));
        $ids = array_filter($ids, static fn(int $id): bool => !isset($written[$id]));
        if ($ids === []) {
            return true;
        }
        $cursor['total'] = count($written) + count($ids);
        foreach ($ids as $id) {
            if ($timeUp()) {
                return false;
            }
            $read->execute([$id]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            $read->closeCursor();
            if (is_array($row)) {
                $write($row);
                $written[$id] = true;
                $cursor['ids'][] = $id;
                $cursor['done'] = count($written);
            }
        }
    }
}

/**
 * The Markdown export: each Stream Post and Page in the database, with its
 * front matter, by status, in the order the export has always listed them.
 * Its manifest entry is kept in a file and joined into manifest.json later.
 */
function bms_export_markdown_phase(array &$cursor, BMS_ZipWriter $zip, string $directory, callable $timeUp): bool
{
    if (!isset($cursor['bytes'])) {
        // bytes: how much of manifest-items.json the items written so far fill.
        $cursor = ['bytes' => 0];
        @unlink($directory . '/manifest-items.json');
    }
    $items = bms_export_job_file_open($directory . '/manifest-items.json', (int)$cursor['bytes'], 'Could not write the export manifest.');
    try {
        return bms_export_each_post(
            $cursor,
            "((post_type = 'stream' AND status IN ('published', 'draft', 'scheduled')) OR (post_type = 'page' AND status IN ('published', 'draft')))",
            "post_type = 'page', FIELD(status, 'published', 'draft', 'scheduled'), CASE WHEN status = 'scheduled' THEN COALESCE(scheduled_at, created_at) ELSE COALESCE(published_at, created_at) END DESC, id DESC",
            static function (array $row) use (&$cursor, $zip, $items): void {
                $page = bms_database_row_to_content_page($row);
                $slug = bms_slugify((string)($page['slug'] ?? ''));
                // The database took its status for one of these three: one
                // that is spelled like none of them goes with the drafts.
                $zipPath = bms_portability_post_entry((string)$row['post_type'], (string)$row['status'], $slug)
                    ?: bms_portability_post_entry((string)$row['post_type'] === 'page' ? 'page' : 'stream', 'draft', $slug);
                // The stored document plus the publication fields kept in
                // database columns: the publication instant and the pin state.
                $zip->addString($zipPath, bms_portability_export_document($page));
                $item = [
                    // For the revisions; manifest.json doesn't have it.
                    'id' => (int)$row['id'],
                    'path' => $zipPath,
                    'title' => (string)($page['title'] ?? ''),
                    'slug' => $slug,
                    'status' => (string)($page['status'] ?? ''),
                    'content_type' => (string)($page['content_type'] ?? $page['post_type'] ?? 'stream'),
                    'date' => (string)($page['date'] ?? ''),
                ];
                $cursor['bytes'] = bms_export_job_file_write($items, (string)json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", 'Could not write the export manifest.');
            },
            $timeUp
        );
    } finally {
        fclose($items);
    }
}

/** What the Markdown phase wrote down of each document, in order. @return Generator<array<string,mixed>> */
function bms_export_manifest_items(string $directory): Generator
{
    $input = @fopen($directory . '/manifest-items.json', 'rb');
    if ($input === false) {
        return;
    }
    try {
        while (($line = fgets($input)) !== false) {
            $item = json_decode($line, true);
            if (is_array($item)) {
                yield $item;
            }
        }
    } finally {
        fclose($input);
    }
}

/**
 * The revisions of Stream Posts and Pages, for a Full export: each as the
 * entry bms_portability_revision_entry() names, holding the document
 * bms_portability_revision_document() writes. Revisions are read in the
 * order they were kept, one at a time, so a revision of any size takes
 * little memory, and the job's cursor names the last one written.
 */
function bms_export_revisions_phase(array &$cursor, BMS_ZipWriter $zip, string $directory, callable $timeUp): bool
{
    if (!isset($cursor['after'])) {
        $cursor = ['after' => 0, 'done' => 0, 'total' => (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('revisions'))->fetchColumn()];
    }
    // Where the Markdown phase wrote each post, which its revisions name.
    $entries = [];
    foreach (bms_export_manifest_items($directory) as $item) {
        $entries[(int)($item['id'] ?? 0)] = (string)($item['path'] ?? '');
    }
    $pdo = bms_db();
    $next = $pdo->prepare('SELECT id FROM ' . bms_table('revisions') . ' WHERE id > ? ORDER BY id LIMIT 100');
    $read = $pdo->prepare('SELECT r.*, p.post_type AS post_post_type, p.slug AS post_slug, p.status AS post_status FROM ' . bms_table('revisions') . ' r LEFT JOIN ' . bms_table('posts') . ' p ON p.id = r.post_id WHERE r.id = ?');
    while (true) {
        $next->execute([(int)$cursor['after']]);
        $ids = array_map('intval', $next->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            return true;
        }
        foreach ($ids as $id) {
            if ($timeUp()) {
                return false;
            }
            $read->execute([$id]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            $read->closeCursor();
            if (is_array($row)) {
                $zip->addString(bms_portability_revision_entry($id), bms_portability_revision_document($row, $entries[(int)($row['post_id'] ?? 0)] ?? ''));
            }
            $cursor['after'] = $id;
            $cursor['done'] = (int)$cursor['done'] + 1;
        }
    }
}

/**
 * Write a JSON document $head with the list $list . "\n" names, one encoded
 * item a line, as its last member $key, formatted exactly as json_encode()
 * with JSON_PRETTY_PRINT writes the whole document, a line at a time.
 *
 * @param resource $output
 * @param iterable<array<string,mixed>> $items
 */
function bms_export_write_pretty_json($output, array $head, string $key, iterable $items): void
{
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $opening = (string)json_encode($head + [$key => []], $flags);
    $marker = '"' . $key . '": []' . "\n}";
    if (!str_ends_with($opening, $marker)) {
        throw new RuntimeException('Could not write the export manifest.');
    }
    $first = true;
    foreach ($items as $item) {
        if ($first) {
            fwrite($output, substr($opening, 0, -strlen('[]' . "\n}")) . "[\n");
        } else {
            fwrite($output, ",\n");
        }
        $first = false;
        fwrite($output, '        ' . str_replace("\n", "\n        ", (string)json_encode($item, $flags)));
    }
    fwrite($output, $first ? $opening : "\n    ]\n}");
}

/** markdown/manifest.json, markdown/media.json, and markdown/README.txt. */
function bms_export_markdown_files_phase(array &$job, array &$cursor, BMS_ZipWriter $zip, string $directory): bool
{
    $manifest = $directory . '/manifest.json';
    $output = fopen($manifest, 'wb');
    if ($output === false) {
        throw new RuntimeException('Could not write the export manifest.');
    }
    try {
        $listed = static function () use ($directory): Generator {
            foreach (bms_export_manifest_items($directory) as $item) {
                unset($item['id']);
                yield $item;
            }
        };
        bms_export_write_pretty_json($output, [
            'generated_at' => date('c'),
            'source' => 'database-first-content-records',
            'version' => bms_version(),
            'format_version' => bms_portability_format_version(),
        ], 'items', $listed());
    } finally {
        fclose($output);
    }
    $zip->addFile('markdown/manifest.json', $manifest, true);
    @unlink($manifest);

    // Media library details, including files no post uses. A Full export also
    // carries the files; Import restores both.
    $mediaManifest = $directory . '/media.json';
    $output = fopen($mediaManifest, 'wb');
    if ($output === false) {
        throw new RuntimeException('Could not write the media library details.');
    }
    try {
        bms_export_write_pretty_json($output, [
            'format' => 'bonumark-media-library',
            'version' => 1,
            'generated_at' => gmdate('c'),
        ], 'items', bms_portability_media_manifest_items(static function (Throwable $e) use (&$job): void {
            bms_export_table_not_read($job, bms_table('media'), $e);
        }));
    } finally {
        fclose($output);
    }
    $zip->addFile(bms_portability_media_manifest_entry(), $mediaManifest, true);
    @unlink($mediaManifest);
    $zip->addString('markdown/README.txt', "This Markdown export was generated from database-first Bonumark Stream content records. Markdown is export output and import material only.\n\nThe Markdown is content only, not a backup. It carries Stream Posts, Pages, and media library details, not comments, commenter accounts, settings, analytics, Profiles, the Local Places directory, or ActivityPub state. A Full export also holds database/bonumark.sql, a private copy of the whole database, accounts and their password hashes included: keep a Full export private. Use server backups of the database and site files for full recovery.\n");
    return true;
}

/**
 * Add every file under $source as $prefix/..., a few at a time. The files
 * are listed once, into the job's folder, so a long list is read a line at a
 * time. With $storeCompressed, files whose format is already compressed,
 * such as photos, audio, and video, are stored as they are instead of
 * compressed again. A file or a folder that can't be read is left out and
 * named in $job (bms_export_leave_out()), but for one of the site's own
 * assets, without which the static copy is broken: that ends the export.
 */
function bms_export_directory_phase(array &$job, array &$cursor, BMS_ZipWriter $zip, string $directory, string $phase, string $source, string $prefix, bool $storeCompressed, callable $timeUp): bool
{
    $list = $directory . '/' . bms_export_directory_list_name($phase);
    if (!isset($cursor['position'])) {
        $output = fopen($list, 'wb');
        if ($output === false) {
            throw new RuntimeException('Could not list the files to export.');
        }
        $total = 0;
        try {
            $base = rtrim($source, '/\\');
            if (is_dir($base)) {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD) as $file) {
                    $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($base))), '/');
                    if ($file->isDir() && !$file->isLink() && !$file->isReadable()) {
                        bms_export_leave_out($job, trim($prefix . '/' . $relative, '/') . '/');
                    }
                    if (!$file->isFile()) {
                        continue;
                    }
                    if (preg_match('/[\r\n]/', $relative) === 1) {
                        // A name with a line break cannot be listed safely.
                        continue;
                    }
                    fwrite($output, $relative . "\n");
                    $total++;
                }
            }
        } finally {
            fclose($output);
        }
        $cursor = ['position' => 0, 'done' => 0, 'total' => $total];
    }
    $stored = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp3', 'm4a', 'ogg', 'mp4', 'webm', 'mov', 'pdf', 'docx', 'zip'];
    $input = fopen($list, 'rb');
    if ($input === false) {
        throw new RuntimeException('Could not list the files to export.');
    }
    try {
        fseek($input, (int)$cursor['position']);
        $base = rtrim($source, '/\\');
        while (($line = fgets($input)) !== false) {
            if ($timeUp()) {
                return false;
            }
            $relative = rtrim($line, "\n");
            if ($relative !== '') {
                $entry = trim($prefix . '/' . $relative, '/');
                $compress = !($storeCompressed && in_array(strtolower(pathinfo($entry, PATHINFO_EXTENSION)), $stored, true));
                try {
                    $zip->addFile($entry, $base . '/' . $relative, $compress);
                } catch (BmsExportFileUnreadable $e) {
                    if ($phase === 'static_assets') {
                        throw new RuntimeException('Could not read ' . $relative . ', a file of the site, for the export ZIP. Upload it again from the release, then try again.');
                    }
                    bms_export_leave_out($job, $entry);
                }
            }
            $cursor['position'] = ftell($input);
            $cursor['done'] = (int)$cursor['done'] + 1;
        }
    } finally {
        fclose($input);
    }
    return true;
}

/** The file in a job's folder that lists the files phase $phase adds. */
function bms_export_directory_list_name(string $phase): string
{
    return 'list-' . $phase . '.txt';
}

/**
 * The static site, rendered by the public renderer as Static Site Export
 * always did: the page of each published Stream Post, the Stream archive a
 * page at a time and the home page, the feeds and sitemap, each Page, and the
 * pages of the posts that went out meanwhile.
 */
function bms_export_static_phase(string $phase, array &$cursor, BMS_ZipWriter $zip, string $directory, callable $timeUp): bool
{
    require_once __DIR__ . '/renderer.php';
    require_once __DIR__ . '/pages.php';
    require_once __DIR__ . '/sitemap.php';
    $previous = bms_static_site_export_rendering();
    bms_set_static_site_export_rendering(true);
    try {
        if ($phase === 'static_archive') {
            return bms_export_static_archive($cursor, $zip, $timeUp);
        }

        if ($phase === 'static_index') {
            $zip->addString('static/stream/feed.xml', bms_render_rss_feed_from_database('stream'));
            $zip->addString('static/feed.xml', bms_render_rss_feed_from_database('root'));
            if (bms_sitemap_enabled()) {
                $sitemap = $directory . '/sitemap.xml';
                bms_export_write_static_sitemap($sitemap);
                $zip->addFile('static/sitemap.xml', $sitemap, true);
                @unlink($sitemap);
                $zip->addString('static/robots.txt', bms_render_robots_txt());
            }
            return true;
        }

        if ($phase === 'static_pages') {
            return bms_export_each_post($cursor, "post_type = 'page' AND status = 'published'", 'id', static function (array $row) use ($zip): void {
                $page = bms_database_row_to_content_page($row);
                $zip->addString('static/' . bms_page_relative_directory_for_page($page) . '/index.html', bms_render_page($page));
            }, $timeUp);
        }

        $write = static function (array $row) use ($zip): string {
            $page = bms_database_row_to_content_page($row);
            $address = bms_stream_relative_directory_for_post($page);
            $zip->addString('static/' . $address . '/index.html', bms_render_public_content_page($page));
            return $address;
        };
        if ($phase === 'static_late_posts') {
            return bms_export_static_late_posts($cursor, $directory, $write, static fn(string $address) => $zip->replaced('static/' . $address . '/index.html'), $timeUp);
        }

        // static_posts. bytes: how much of static-posts.txt, which has the
        // address of each page and the number of its post, the posts written
        // so far fill.
        $cursor += ['bytes' => 0];
        $list = bms_export_job_file_open($directory . '/static-posts.txt', (int)$cursor['bytes'], 'Could not write the list of static pages.');
        try {
            return bms_export_each_post($cursor, "post_type = 'stream' AND status = 'published'", 'id', static function (array $row) use (&$cursor, $list, $write): void {
                $cursor['bytes'] = bms_export_job_file_write($list, $write($row) . ' ' . (int)$row['id'] . "\n", 'Could not write the list of static pages.');
            }, $timeUp);
        } finally {
            fclose($list);
        }
    } finally {
        bms_set_static_site_export_rendering($previous);
    }
}

/**
 * Have $write write the page of each published Stream Post that the static
 * copy hasn't at its address yet: one that went out, or got another address,
 * since its turn. Where another post had that address before, its page goes
 * ($replaced); one that nobody took keeps it, as pages written before link it.
 * $cursor['late'] holds the addresses written here, each with the number of
 * its post.
 *
 * @param callable(array<string,mixed>): string $write
 * @param callable(string): void $replaced
 */
function bms_export_static_late_posts(array &$cursor, string $directory, callable $write, callable $replaced, callable $timeUp): bool
{
    $cursor += ['late' => []];
    $list = @file($directory . '/static-posts.txt', FILE_IGNORE_NEW_LINES);
    if ($list === false) {
        throw new RuntimeException('Could not read the list of static pages.');
    }
    if (!bms_export_has_posts()) {
        return true;
    }
    $there = [];
    foreach ($list as $line) {
        [$address, $id] = explode(' ', $line, 2) + [1 => ''];
        if (isset($there[$address])) {
            $replaced($address);
        }
        $there[$address] = (int)$id;
    }
    $there = array_replace($there, (array)$cursor['late']);
    $published = ' FROM ' . bms_table('posts') . " WHERE post_type = 'stream' AND status = 'published'";
    $read = bms_db()->prepare('SELECT *' . $published . ' AND id = ?');
    foreach (bms_db()->query('SELECT id, slug' . $published . ' ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $slug) {
        if (($there[bms_stream_relative_directory_for_post(['slug' => bms_slug_before_trash((string)$slug)])] ?? 0) === (int)$id) {
            continue;
        }
        if ($timeUp()) {
            return false;
        }
        $read->execute([(int)$id]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        $read->closeCursor();
        if (is_array($row)) {
            $address = $write($row);
            if (isset($there[$address])) {
                $replaced($address);
            }
            $there[$address] = $cursor['late'][$address] = (int)$id;
        }
    }
    return true;
}

/**
 * The static copy's Stream archive, from its last page to its first, and the
 * home page. Which posts the older pages have is settled when the first of
 * them is written ($cursor['ids'], in the Stream's order). The first page
 * and the home page come last and have all the others, with those that went
 * out meanwhile and those that were not published when their page was written
 * ($cursor['gone']). So each post is listed once.
 */
function bms_export_static_archive(array &$cursor, BMS_ZipWriter $zip, callable $timeUp): bool
{
    require_once __DIR__ . '/renderer.php';
    $listed = static function (): array {
        $ids = [];
        if (!bms_export_has_posts()) {
            return $ids;
        }
        bms_stream_query_each(['statuses' => ['published'], 'main_stream' => true], ['id'], static function (array $row) use (&$ids): bool {
            $ids[] = (int)$row['id'];
            return true;
        }, 0, 5000);
        return $ids;
    };
    if (!isset($cursor['ids'])) {
        $ids = $listed();
        $perPage = max(1, bms_stream_posts_per_page());
        $pages = max(1, (int)ceil(count($ids) / $perPage));
        $cursor = ['ids' => $ids, 'gone' => [], 'per_page' => $perPage, 'page' => $pages, 'done' => 0, 'total' => $pages];
    }
    $perPage = (int)$cursor['per_page'];
    $pages = (int)$cursor['total'];
    while ((int)$cursor['page'] > 1) {
        if ($timeUp()) {
            return false;
        }
        $number = (int)$cursor['page'];
        $its = array_slice((array)$cursor['ids'], ($number - 1) * $perPage, $perPage);
        $posts = bms_export_published_posts($its);
        $cursor['gone'] = array_merge((array)$cursor['gone'], array_values(array_diff($its, array_column($posts, 'post_id'))));
        $zip->addString('static/stream/page/' . $number . '/index.html', bms_render_stream_index_view($posts, count((array)$cursor['ids']), false, $number, $pages, 'archive'));
        $cursor['page'] = $number - 1;
        $cursor['done'] = $pages - $number + 1;
    }
    if ($timeUp()) {
        return false;
    }
    $ids = $listed();
    $older = array_diff(array_slice((array)$cursor['ids'], $perPage), (array)$cursor['gone']);
    $posts = bms_export_published_posts(array_values(array_diff($ids, $older)));
    $zip->addString('static/stream/index.html', bms_render_stream_index_view($posts, count($ids), false, 1, $pages, 'archive'));
    $home = bms_render_stream_index_view($posts, count($ids), false, 1, $pages, 'home');
    // Zero posts is valid, but even an empty site must have a homepage.
    if (trim($home) === '') {
        throw new RuntimeException('Static generation did not produce a homepage.');
    }
    $zip->addString('static/index.html', $home);
    return true;
}

/**
 * The published Stream Posts with the numbers $ids, in that order.
 *
 * @param list<int> $ids
 * @return list<array<string,mixed>>
 */
function bms_export_published_posts(array $ids): array
{
    $found = [];
    foreach (array_chunk($ids, 500) as $some) {
        $rows = bms_db()->query('SELECT * FROM ' . bms_table('posts') . " WHERE post_type = 'stream' AND status = 'published' AND id IN (" . implode(', ', array_map('intval', $some)) . ')')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $found[(int)$row['id']] = bms_database_row_to_content_page($row);
        }
    }
    return array_values(array_filter(array_map(static fn(int $id): ?array => $found[$id] ?? null, $ids)));
}

/**
 * The static copy's sitemap.xml at $path: every URL in one file, as the
 * static copy has no sitemap index. It is written as it is read, so a large
 * site takes little memory.
 */
function bms_export_write_static_sitemap(string $path): void
{
    require_once __DIR__ . '/sitemap.php';
    $output = fopen($path, 'wb');
    if ($output === false) {
        throw new RuntimeException('Could not write the static sitemap.');
    }
    $plan = bms_sitemap_plan();
    if ($plan['kind'] !== 'legacy') {
        $plan = ['kind' => 'urlset', 'from' => 0, 'to' => null] + $plan;
    }
    ob_start(static function (string $buffer) use ($output): string {
        fwrite($output, $buffer);
        return '';
    }, 65536);
    try {
        bms_send_xml_sitemap($plan);
    } finally {
        ob_end_flush();
        fclose($output);
    }
}

/**
 * Settings that hold secrets. Their values are never written to an export.
 *
 * @return list<string>
 */
function bms_export_secret_setting_keys(): array
{
    return ['mail_smtp_password'];
}

/**
 * Every table the migrations make, by its name without the prefix, with those
 * a later one drops again. A migration that makes a table adds it here: one
 * that isn't in the list is in no export.
 */
const BMS_DATABASE_TABLES = [
    'activitypub_blocks', 'activitypub_deliveries', 'activitypub_follow_log', 'activitypub_followers',
    'activitypub_following', 'activitypub_inbox_receipts', 'activitypub_interaction_log', 'activitypub_keys',
    'activitypub_local_actor_lifecycle', 'activitypub_local_objects', 'activitypub_owner_action_log',
    'activitypub_owner_interactions', 'activitypub_permalink_aliases', 'activitypub_publication_events',
    'activitypub_remote_actors', 'activitypub_remote_interactions', 'activitypub_remote_objects',
    'activitypub_remote_replies', 'activitypub_reply_targets', 'activitypub_signature_replays', 'analytics_daily',
    'api_audit_log', 'api_idempotency_keys', 'api_rate_limit_attempts', 'api_tokens', 'autosaves', 'comments',
    'email_verification_attempts', 'import_preview_items', 'import_preview_media', 'import_previews',
    'login_attempts', 'mail_test_deliveries', 'media', 'migrations', 'password_reset_attempts',
    'password_reset_tokens', 'pending_shares', 'places', 'post_terms', 'posts', 'registration_invites',
    'remember_tokens', 'revisions', 'scheduled_task_runs', 'settings', 'stream_like_attempts', 'stream_likes',
    'terms', 'throttle_hits', 'trash', 'upgrade_history', 'user_profiles', 'users',
];

/**
 * This site's tables, by name (BMS_DATABASE_TABLES). Another Bonumark Stream
 * can share the database under a prefix that begins with this one's, such as
 * bms_ and bms_blog_, so how a table's name begins doesn't tell whose it is.
 *
 * @return list<string>
 */
function bms_export_database_tables(): array
{
    $tables = array_map('bms_table', BMS_DATABASE_TABLES);
    sort($tables, SORT_NATURAL);
    try {
        // A server can keep the names in small letters, whatever the prefix has.
        $there = array_map(static fn($name): string => strtolower((string)$name), bms_db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        // Each is asked for then, and one that isn't there is left out.
        bms_log_lookup_failure('bms_export_database_tables', $e);
        return $tables;
    }
    return array_values(array_filter($tables, static fn(string $table): bool => in_array(strtolower($table), $there, true)));
}

/** The columns of $table's primary key, in key order. @return list<string> */
function bms_export_primary_key(string $table): array
{
    $columns = [];
    try {
        foreach (bms_db()->query('SHOW KEYS FROM `' . $table . "` WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $columns[(int)$row['Seq_in_index']] = (string)$row['Column_name'];
        }
    } catch (Throwable $e) {
        return [];
    }
    ksort($columns);
    return array_values($columns);
}

/**
 * The private database copy: every table's rows as SQL INSERT records,
 * written to the job's folder a table and a batch of rows at a time. A
 * table with a one-column key resumes after its last row; another resumes
 * by count. The SMTP password is never written. A table that can't be read is
 * named in $job, and a lost connection ends the export
 * (bms_export_table_not_read()).
 */
function bms_export_database_phase(array &$job, array &$cursor, string $directory, callable $timeUp): bool
{
    $path = $directory . '/database.sql';
    $failure = 'Could not write the private database copy.';
    $fresh = !isset($cursor['tables']);
    if ($fresh) {
        $tables = bms_export_database_tables();
        // bytes: how much of database.sql the rows written so far fill.
        $cursor = ['tables' => $tables, 'table' => 0, 'rows' => 0, 'after' => null, 'started' => false, 'done' => 0, 'total' => count($tables), 'bytes' => 0];
    }
    $output = bms_export_job_file_open($path, (int)($cursor['bytes'] ?? 0), $failure);
    $pdo = bms_db();
    $settingsTable = bms_table('settings');
    $secretSettings = bms_export_secret_setting_keys();
    try {
        if ($fresh) {
            $cursor['bytes'] = bms_export_job_file_write($output, "-- Bonumark Stream database export\n-- Generated: " . date('c') . "\n-- This is a reference copy of table contents, not a backup: it has no CREATE TABLE schema, and Import never runs it.\n-- For full recovery, keep server backups of the database and the site files.\n-- Keep this file private: it may contain password hashes, email addresses, API token hashes, security logs, and account data.\n-- The SMTP password is never included.\n\n", $failure);
        }
        while ((int)$cursor['table'] < count($cursor['tables'])) {
            $table = preg_replace('/[^A-Za-z0-9_]/', '', (string)$cursor['tables'][(int)$cursor['table']]) ?: '';
            $key = bms_export_primary_key($table);
            $sql = 'SELECT * FROM `' . $table . '`';
            if (count($key) === 1) {
                if ($cursor['after'] !== null) {
                    $sql .= ' WHERE `' . $key[0] . '` > ' . $pdo->quote((string)$cursor['after']);
                }
                $sql .= ' ORDER BY `' . $key[0] . '` LIMIT 500';
            } else {
                $sql .= ($key !== [] ? ' ORDER BY ' . implode(', ', array_map(static fn(string $column): string => '`' . $column . '`', $key)) : '')
                    . ' LIMIT 500 OFFSET ' . (int)$cursor['rows'];
            }
            try {
                $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) {
                bms_log_lookup_failure('bms_export_database_phase ' . $table, $e);
                bms_export_table_not_read($job, $table, $e);
                $cursor['table'] = (int)$cursor['table'] + 1;
                $cursor['rows'] = 0;
                $cursor['after'] = null;
                $cursor['started'] = false;
                $cursor['done'] = (int)$cursor['table'];
                continue;
            }
            $bytes = (int)$cursor['bytes'];
            if (!$cursor['started']) {
                $bytes = bms_export_job_file_write($output, "-- Table: {$table}\n", $failure);
                $cursor['started'] = true;
            }
            foreach ($rows as $row) {
                if ($table === $settingsTable && in_array((string)($row['setting_key'] ?? ''), $secretSettings, true)) {
                    continue;
                }
                $columns = array_map(static fn($column): string => '`' . str_replace('`', '``', (string)$column) . '`', array_keys($row));
                $values = array_map(static fn($value): string => $value === null ? 'NULL' : $pdo->quote((string)$value), array_values($row));
                $bytes = bms_export_job_file_write($output, 'INSERT INTO `' . $table . '` (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ");\n", $failure);
            }
            $cursor['rows'] = (int)$cursor['rows'] + count($rows);
            if (count($key) === 1 && $rows !== []) {
                $cursor['after'] = (string)$rows[count($rows) - 1][$key[0]];
            }
            if (count($rows) < 500) {
                $bytes = bms_export_job_file_write($output, "\n", $failure);
                $cursor['table'] = (int)$cursor['table'] + 1;
                $cursor['rows'] = 0;
                $cursor['after'] = null;
                $cursor['started'] = false;
                $cursor['done'] = (int)$cursor['table'];
            }
            $cursor['bytes'] = $bytes;
            if ($timeUp()) {
                return (int)$cursor['table'] >= count($cursor['tables']);
            }
        }
        return true;
    } finally {
        fclose($output);
    }
}
