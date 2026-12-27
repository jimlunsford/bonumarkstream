<?php
/**
 * Admin → Upgrade, and signing in to reach it, while an upgrade is under way
 * or was stopped. Those pages load this file first, before any other file of
 * the release, since some files can be the old release's and some the new
 * one's then. It uses nothing but PHP and the upgrader's marker
 * (upgrader.php), and says to functions.php that this page does not wait.
 *
 * While the upgrade puts its files in place, the page waits until it is done
 * and is then opened again, on the new files. Where the upgrade was stopped
 * at that, the rest of the copies it had made ready, each beside the file it
 * replaces and checked already, are put in place here: Admin then runs one
 * release's code, and the owner can upload the same package again to finish.
 */

declare(strict_types=1);

if (!defined('BMS_UPGRADE_UNDER_WAY_LOADED')) {
    define('BMS_UPGRADE_UNDER_WAY_LOADED', true);

    (static function (): void {
        $private = dirname(__DIR__);
        $marker = $private . '/data/upgrade-recovery.json';
        // Whether files are being put in place: what the marker says, or null.
        $placing = static function () use ($marker): ?array {
            clearstatcache(true, $marker);
            $state = is_file($marker) ? json_decode((string)@file_get_contents($marker), true) : null;
            return is_array($state) && ($state['step'] ?? '') === 'placing' ? $state : null;
        };
        if (PHP_SAPI === 'cli' || $placing() === null) {
            return;
        }

        // The upgrade holds the migration lock while it runs.
        $lock = @fopen($private . '/tmp/migration.lock', 'r');
        for ($waited = 0; $lock !== false && !flock($lock, LOCK_EX | LOCK_NB); $waited++) {
            if ($waited === 200) {
                return;
            }
            usleep(100000);
        }
        $state = $placing();
        if ($state !== null && $lock !== false) {
            // It was stopped. The copies are named .bms-upgrade-, a token, a
            // hyphen and the file's own name.
            $root = dirname($private);
            $copies = [];
            $look = static function (string $folder, bool $below) use (&$look, &$copies): void {
                foreach (@scandir($folder) ?: [] as $name) {
                    $path = $folder . '/' . $name;
                    if (preg_match('/^\.bms-upgrade-[a-f0-9]{16}-(.+)$/', $name, $match) === 1 && is_file($path) && !is_link($path)) {
                        $copies[$path] = $folder . '/' . $match[1];
                    } elseif ($below && $name !== '.' && $name !== '..' && is_dir($path) && !is_link($path)) {
                        $look($path, true);
                    }
                }
            };
            foreach (['admin', 'api', 'assets', 'docs', 'scripts', '_bonumark_stream/app', '_bonumark_stream/migrations', '_bonumark_stream/themes', '_bonumark_stream/tools'] as $folder) {
                $look($root . '/' . $folder, true);
            }
            $look($private, false);
            $look($root, false);
            foreach ($copies as $copy => $file) {
                if (@rename($copy, $file) && function_exists('opcache_invalidate')) {
                    @opcache_invalidate($file, true);
                }
            }
            // The other pages need not wait any longer.
            unset($state['step']);
            $state['status'] = 'recovery_required';
            $temporary = $marker . '.' . bin2hex(random_bytes(8));
            if (@file_put_contents($temporary, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false || !@rename($temporary, $marker)) {
                @unlink($temporary);
            }
        }
        if ($lock !== false) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        if ($waited > 0 && !headers_sent()) {
            // This request may have begun on the old files.
            header('Location: ' . (string)strtok((string)($_SERVER['REQUEST_URI'] ?? ''), "\r\n"), true, 303);
            exit;
        }
    })();
}
