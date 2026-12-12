<?php
/**
 * One check of ZIP entries, for every ZIP Bonumark Stream opens (Work 64B):
 * upgrade packages, theme packages, and the Bonumark export, Bluesky and
 * Twitter/X archives the importers read.
 *
 * An entry's name is unsafe when it is empty, holds a NUL byte, starts with
 * a slash or a drive letter, has a .. segment, or holds "../"; backslashes
 * count as slashes. A ZIP is extracted only when every entry passes its
 * caller's limits: how many entries it may have, how large one entry and
 * all of them may be, how long and how deep a name may be. A symbolic link
 * is neither extracted nor left behind by an extraction. An entry is read or
 * copied only up to its caller's size: the size the ZIP declares is checked
 * before reading, and the bytes as they are read.
 *
 * Each caller keeps its own limits and messages. This file uses nothing but
 * PHP itself: the upgrade engine loads it next to the functions of the
 * release it upgrades.
 */

final class BmsZipEntryException extends RuntimeException
{
    private string $reason;

    /**
     * $reason: count, name, path, link, entry_size, total_size, extract or
     * extracted_link for an extraction; declared_size, read_size or
     * unreadable for one entry.
     */
    public function __construct(string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : 'The ZIP entry was refused: ' . $reason . '.');
        $this->reason = $reason;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}

/**
 * The name of a ZIP entry as Bonumark uses it: backslashes as slashes,
 * repeated slashes as one, a folder's trailing slash kept. '' when the name
 * is unsafe.
 */
function bms_zip_entry_name(string $name): string
{
    $name = str_replace('\\', '/', $name);
    if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name) === 1
        || preg_match('#(^|/)\.\.(/|$)#', $name) === 1 || str_contains($name, '../')) {
        return '';
    }
    return preg_replace('#/{2,}#', '/', $name) ?? '';
}

/**
 * The name of the entry at $index, as bms_zip_entry_name() gives it once
 * the spaces around it and the slashes before it are dropped, as the
 * Bonumark export importer reads names. '' when the name is unsafe or no
 * entry has that index.
 */
function bms_zip_entry_name_at(ZipArchive $zip, int $index): string
{
    $name = $zip->getNameIndex($index);
    return is_string($name) ? bms_zip_entry_name(ltrim(trim(str_replace('\\', '/', $name)), '/')) : '';
}

/** True when the entry at $index is a symbolic link made on a Unix system. */
function bms_zip_entry_is_symlink(ZipArchive $zip, int $index): bool
{
    if (!method_exists($zip, 'getExternalAttributesIndex')) {
        return false;
    }
    $opsys = 0;
    $attr = 0;
    if (!$zip->getExternalAttributesIndex($index, $opsys, $attr)) {
        return false;
    }
    if (defined('ZipArchive::OPSYS_UNIX') && $opsys === ZipArchive::OPSYS_UNIX) {
        return (($attr >> 16) & 0170000) === 0120000;
    }
    return false;
}

/**
 * Check every entry, then extract the ZIP into $destination and check what
 * it holds. $limits:
 *   max_entries, max_entry_bytes, max_total_bytes, max_name_length, max_depth
 *   messages   reason => the message to refuse with (BmsZipEntryException)
 * $each($name), for each entry in turn with its name, backslashes as
 * slashes, may refuse it by throwing. $extracted($relative), for each file
 * extracted, may refuse it the same way.
 */
function bms_zip_safe_extract(ZipArchive $zip, string $destination, array $limits, ?callable $each = null, ?callable $extracted = null): void
{
    $messages = (array)($limits['messages'] ?? []);
    $refuse = static fn(string $reason): BmsZipEntryException => new BmsZipEntryException($reason, (string)($messages[$reason] ?? ''));
    $count = (int)$zip->numFiles;
    if ($count < 1 || $count > (int)$limits['max_entries']) {
        throw $refuse('count');
    }
    $totalBytes = 0;
    for ($index = 0; $index < $count; $index++) {
        $name = str_replace('\\', '/', (string)$zip->getNameIndex($index));
        $stat = $zip->statIndex($index) ?: [];
        $size = (int)($stat['size'] ?? 0);
        if (bms_zip_entry_name($name) === '') {
            throw $refuse('name');
        }
        if (strlen($name) > (int)$limits['max_name_length'] || substr_count(trim($name, '/'), '/') > (int)$limits['max_depth']) {
            throw $refuse('path');
        }
        if (bms_zip_entry_is_symlink($zip, $index)) {
            throw $refuse('link');
        }
        if ($size > (int)$limits['max_entry_bytes']) {
            throw $refuse('entry_size');
        }
        $totalBytes += $size;
        if ($totalBytes > (int)$limits['max_total_bytes']) {
            throw $refuse('total_size');
        }
        if ($each !== null) {
            $each($name);
        }
    }

    if (!$zip->extractTo($destination)) {
        throw $refuse('extract');
    }

    $root = rtrim(str_replace('\\', '/', $destination), '/');
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($destination, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isLink()) {
            throw $refuse('extracted_link');
        }
        if ($extracted !== null && $item->isFile()) {
            $extracted(substr(str_replace('\\', '/', $item->getPathname()), strlen($root) + 1));
        }
    }
}

/**
 * Read the entry named $entry into memory. '' when the name is unsafe or no
 * entry has it, or it cannot be read; a BmsZipEntryException when it is
 * larger than $maxBytes: declared_size when the ZIP says so, read_size when
 * its bytes say so as they are read.
 */
function bms_zip_read_entry(ZipArchive $zip, string $entry, int $maxBytes): string
{
    $entry = bms_zip_entry_name($entry);
    if ($entry === '') {
        return '';
    }
    $stat = $zip->statName($entry);
    if (is_array($stat) && (int)($stat['size'] ?? 0) > $maxBytes) {
        throw new BmsZipEntryException('declared_size');
    }
    $stream = $zip->getStream($entry);
    if (!$stream) {
        return '';
    }
    $data = '';
    try {
        while (!feof($stream)) {
            $data .= (string)fread($stream, 8192);
            if (strlen($data) > $maxBytes) {
                throw new BmsZipEntryException('read_size');
            }
        }
    } finally {
        fclose($stream);
    }
    return $data;
}

/**
 * Copy the entry named $entry to the file $destination without reading it
 * into memory, and return its size. It must declare a size from 1 byte to
 * $maxBytes (declared_size), open and write (unreadable), and copy exactly
 * the bytes it declares (read_size); otherwise nothing is left at
 * $destination.
 */
function bms_zip_copy_entry(ZipArchive $zip, string $entry, string $destination, int $maxBytes): int
{
    $entry = bms_zip_entry_name($entry);
    $stat = $entry !== '' ? $zip->statName($entry) : false;
    $size = is_array($stat) ? (int)($stat['size'] ?? 0) : -1;
    if ($size < 1 || $size > $maxBytes) {
        throw new BmsZipEntryException('declared_size');
    }
    $input = $zip->getStream($entry);
    $output = $input ? fopen($destination, 'wb') : false;
    if (!$input || !$output) {
        if ($input) {
            fclose($input);
        }
        throw new BmsZipEntryException('unreadable');
    }
    try {
        $copied = stream_copy_to_stream($input, $output, $maxBytes + 1);
    } finally {
        fclose($input);
        fclose($output);
    }
    if ($copied !== $size) {
        @unlink($destination);
        throw new BmsZipEntryException('read_size');
    }
    return $size;
}
