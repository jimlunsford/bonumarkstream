<?php
/**
 * As a disposable site's auto_prepend_file: watch the files of the private
 * folder, where config.php goes, while the installer's setup step runs
 * (Work 66H). The step runs with the umask 0022, the usual one, under which a
 * new file is made at 0644. The notes (scripts/fixtures/file-mode-observer.php)
 * are appended to the file BTS_FILE_MODE_LOG names in the server's
 * environment, one JSON line for each request, with the folder they are of.
 */
declare(strict_types=1);

if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'install.php'
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && (string)($_GET['step'] ?? '') === 'setup'
    && (string)getenv('BTS_FILE_MODE_LOG') !== '') {
    require_once __DIR__ . '/file-mode-observer.php';
    umask(0022);
    $btsFileModeFolder = dirname((string)$_SERVER['SCRIPT_FILENAME']) . '/_bonumark_stream';
    BtsFileModeObserver::watch([$btsFileModeFolder]);
    // Registered from a shutdown function, it runs after the installer's own.
    register_shutdown_function(static function () use ($btsFileModeFolder): void {
        register_shutdown_function(static function () use ($btsFileModeFolder): void {
            $notes = BtsFileModeObserver::stop();
            file_put_contents((string)getenv('BTS_FILE_MODE_LOG'), json_encode(['folder' => $btsFileModeFolder, 'notes' => $notes], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        });
    });
}
