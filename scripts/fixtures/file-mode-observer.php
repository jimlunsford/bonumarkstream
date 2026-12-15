<?php
/**
 * Notes the mode of every file in chosen folders at each step of the file
 * functions code calls (Work 66H).
 *
 * BtsFileModeObserver::watch() puts a stream wrapper in the place of PHP's
 * own for plain file paths. Each file function that goes through PHP's
 * streams (fopen(), file_put_contents(), copy(), chmod(), rename(), unlink(),
 * mkdir(), include ...) still does what it does, through PHP's own wrapper.
 * Before and after each one that changes a file or a folder, and after each
 * write, the wrapper notes every file in the watched folders: its inode, mode
 * and size. tempnam() does not go through streams: a file it makes is noted
 * at the next step, as it was made. stop() puts PHP's own wrapper back and
 * returns the notes.
 *
 * bts_file_mode_history() follows the file that ends at a path back through
 * the notes, by its inode, under any name, to the step it appeared at: a
 * file written under another name and renamed into place is followed from
 * the moment it was made.
 *
 * scripts/fixtures/file-mode-observer-installer.php, as the auto_prepend_file
 * of a disposable site's server, watches the installer's setup step with it.
 */
declare(strict_types=1);

final class BtsFileModeObserver
{
    /** @var list<string> */
    private static array $folders = [];
    /** @var list<array{step: string, files: array<string, array{inode: int, mode: int, size: int}>}> */
    private static array $notes = [];
    private static bool $watching = false;

    /** @var resource|null Set by PHP. */
    public $context;
    /** @var resource|false|null */
    private $handle = null;
    private bool $writes = false;
    /** @var resource|false|null */
    private $directory = null;

    /** Start noting the files of $folders. */
    public static function watch(array $folders): void
    {
        if (self::$watching) {
            throw new LogicException('The file mode observer is already watching.');
        }
        self::$folders = array_values(array_map(static fn(string $folder): string => rtrim($folder, '/'), $folders));
        self::$notes = [];
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
        self::$watching = true;
        self::note('start');
    }

    /** Stop, put PHP's own wrapper back, and return the notes. */
    public static function stop(): array
    {
        if (self::$watching) {
            self::note('stop');
            stream_wrapper_restore('file');
            self::$watching = false;
        }
        return self::$notes;
    }

    /** Run $call with PHP's own wrapper. */
    private static function native(callable $call): mixed
    {
        stream_wrapper_restore('file');
        try {
            return $call();
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }

    private static function note(string $step): void
    {
        $folders = self::$folders;
        $files = self::native(static function () use ($folders): array {
            $files = [];
            foreach ($folders as $folder) {
                foreach (@scandir($folder) ?: [] as $name) {
                    $path = $folder . '/' . $name;
                    clearstatcache(true, $path);
                    $stat = @lstat($path);
                    if (is_array($stat) && ($stat['mode'] & 0170000) === 0100000) {
                        $files[$path] = ['inode' => (int)$stat['ino'], 'mode' => $stat['mode'] & 07777, 'size' => (int)$stat['size']];
                    }
                }
            }
            return $files;
        });
        self::$notes[] = ['step' => $step, 'files' => $files];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->writes = strpbrk($mode, 'waxc+') !== false;
        if ($this->writes) {
            self::note('before fopen ' . $mode . ' ' . basename($path));
        }
        $usePath = ($options & STREAM_USE_PATH) !== 0;
        $quiet = ($options & STREAM_REPORT_ERRORS) === 0;
        $context = $this->context;
        $this->handle = self::native(static function () use ($path, $mode, $usePath, $quiet, $context) {
            if (is_resource($context)) {
                return $quiet ? @fopen($path, $mode, $usePath, $context) : fopen($path, $mode, $usePath, $context);
            }
            return $quiet ? @fopen($path, $mode, $usePath) : fopen($path, $mode, $usePath);
        });
        if ($this->writes) {
            self::note('fopen ' . $mode . ' ' . basename($path));
        }
        return $this->handle !== false;
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->handle, $count);
    }

    public function stream_write(string $data): int
    {
        $written = fwrite($this->handle, $data);
        fflush($this->handle);
        self::note('fwrite ' . strlen($data));
        return $written === false ? 0 : $written;
    }

    public function stream_close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        if ($this->writes) {
            self::note('fclose');
        }
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }

    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        return (int)ftell($this->handle);
    }

    public function stream_truncate(int $size): bool
    {
        $done = ftruncate($this->handle, $size);
        self::note('ftruncate ' . $size);
        return $done;
    }

    public function stream_lock(int $operation): bool
    {
        return $operation === 0 ? true : flock($this->handle, $operation);
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return match ($option) {
            STREAM_OPTION_BLOCKING => stream_set_blocking($this->handle, $arg1 !== 0),
            STREAM_OPTION_READ_TIMEOUT => stream_set_timeout($this->handle, $arg1, (int)$arg2),
            STREAM_OPTION_WRITE_BUFFER => stream_set_write_buffer($this->handle, (int)$arg2) === 0,
            default => false,
        };
    }

    /** @return resource|false */
    public function stream_cast(int $castAs)
    {
        return is_resource($this->handle) ? $this->handle : false;
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        self::note('before metadata ' . $option . ' ' . basename($path));
        $done = (bool)self::native(static fn(): bool => match ($option) {
            STREAM_META_TOUCH => is_array($value) && $value !== [] ? touch($path, (int)$value[0], (int)($value[1] ?? $value[0])) : touch($path),
            STREAM_META_OWNER, STREAM_META_OWNER_NAME => chown($path, $value),
            STREAM_META_GROUP, STREAM_META_GROUP_NAME => chgrp($path, $value),
            STREAM_META_ACCESS => chmod($path, (int)$value),
            default => false,
        });
        self::note('metadata ' . $option . ' ' . basename($path));
        return $done;
    }

    public function url_stat(string $path, int $flags): array|false
    {
        $link = ($flags & STREAM_URL_STAT_LINK) !== 0;
        return self::native(static fn() => $link ? @lstat($path) : @stat($path));
    }

    public function unlink(string $path): bool
    {
        self::note('before unlink ' . basename($path));
        $done = (bool)self::native(static fn(): bool => unlink($path));
        self::note('unlink ' . basename($path));
        return $done;
    }

    public function rename(string $from, string $to): bool
    {
        self::note('before rename ' . basename($from) . ' to ' . basename($to));
        $done = (bool)self::native(static fn(): bool => rename($from, $to));
        self::note('rename ' . basename($from) . ' to ' . basename($to));
        return $done;
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        $recursive = ($options & STREAM_MKDIR_RECURSIVE) !== 0;
        $done = (bool)self::native(static fn(): bool => mkdir($path, $mode, $recursive));
        self::note('mkdir ' . basename($path));
        return $done;
    }

    public function rmdir(string $path, int $options): bool
    {
        $done = (bool)self::native(static fn(): bool => rmdir($path));
        self::note('rmdir ' . basename($path));
        return $done;
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $this->directory = self::native(static fn() => @opendir($path));
        return $this->directory !== false;
    }

    public function dir_readdir(): string|false
    {
        return readdir($this->directory);
    }

    public function dir_rewinddir(): bool
    {
        rewinddir($this->directory);
        return true;
    }

    public function dir_closedir(): bool
    {
        closedir($this->directory);
        return true;
    }
}

/**
 * Every state, from $notes, of the file that ends at $path: the notes of its
 * inode, under any name, from the step it appeared at to the last. Each is
 * ['step', 'path', 'mode', 'size']. [] when the last note has no file there.
 */
function bts_file_mode_history(array $notes, string $path): array
{
    $last = $notes === [] ? [] : (array)($notes[array_key_last($notes)]['files'] ?? []);
    if (!isset($last[$path])) {
        return [];
    }
    $inode = (int)$last[$path]['inode'];
    $history = [];
    for ($i = count($notes) - 1; $i >= 0; $i--) {
        $seen = null;
        foreach ((array)$notes[$i]['files'] as $name => $file) {
            if ((int)$file['inode'] === $inode) {
                $seen = ['step' => (string)$notes[$i]['step'], 'path' => (string)$name, 'mode' => (int)$file['mode'], 'size' => (int)$file['size']];
                break;
            }
        }
        if ($seen === null) {
            break;
        }
        array_unshift($history, $seen);
    }
    return $history;
}

/**
 * The states in $history whose mode gives any account more than $mode does,
 * write access for the file's owner aside, as "step: path at 0644" lines.
 */
function bts_file_mode_wider(array $history, int $mode): array
{
    $wider = [];
    foreach ($history as $state) {
        if (($state['mode'] & 0777 & ~($mode | 0200)) !== 0) {
            $wider[] = sprintf('%s: %s at %04o, %d bytes', $state['step'], basename($state['path']), $state['mode'], $state['size']);
        }
    }
    return $wider;
}
