<?php
/**
 * Admin → Upgrade, and signing in to reach it, while an upgrade is under way
 * or was stopped. Those pages load this file first, before any other file of
 * the release, since some files can be the old release's and some the new
 * one's then. It uses nothing but PHP and the upgrader's marker
 * (upgrader.php), and says to functions.php that this page does not wait.
 *
 * While the upgrade puts its files in place, or puts the old ones back, the
 * page waits until it is done and is then opened again. Where the upgrade was
 * stopped while it put its files in place, the rest of the copies it had made
 * are put in place here: Admin then runs one release's code, and the owner can
 * upload the same package again to finish. The marker names that set of copies
 * by its token, and only once every one of them was made and checked, so no
 * other copy is ever put in place here.
 *
 * scripts/deploy-update.php loads it too, to put the rest of such a set in
 * place, and names the site in BMS_UPGRADE_UNDER_WAY_SITE first. On the
 * command line it does nothing otherwise.
 */

declare(strict_types=1);

if (!defined('BMS_UPGRADE_UNDER_WAY_LOADED')) {
    define('BMS_UPGRADE_UNDER_WAY_LOADED', true);

    (static function (): void {
        $private = defined('BMS_UPGRADE_UNDER_WAY_SITE') ? BMS_UPGRADE_UNDER_WAY_SITE . '/_bonumark_stream' : dirname(__DIR__);
        $marker = $private . '/data/upgrade-recovery.json';
        // What the marker says while files are being replaced, or null.
        $replacing = static function () use ($marker): ?array {
            clearstatcache(true, $marker);
            $state = is_file($marker) ? json_decode((string)@file_get_contents($marker), true) : null;
            return is_array($state) && in_array($state['step'] ?? '', ['placing', 'putting_back'], true) ? $state : null;
        };
        if ((PHP_SAPI === 'cli' && !defined('BMS_UPGRADE_UNDER_WAY_SITE')) || $replacing() === null) {
            return;
        }

        // The upgrade holds the migration lock while it runs. Once the marker
        // says that the files are done, the lock is left alone: the database
        // migrations take it next.
        $lock = @fopen($private . '/tmp/migration.lock', 'r');
        for ($waited = 0; ($state = $replacing()) !== null && $lock !== false && !flock($lock, LOCK_EX | LOCK_NB); $waited++) {
            if ($waited === 200) {
                return;
            }
            usleep(100000);
        }
        // The upgrade may have finished just before the lock was free.
        $state = $replacing();
        $token = (string)($state['token'] ?? '');
        if ($state !== null && $lock !== false && $state['step'] === 'placing' && preg_match('/^[a-f0-9]{16}$/', $token) === 1) {
            // It was stopped. The copies are named .bms-upgrade-, the token, a
            // hyphen and the file's own name.
            $root = dirname($private);
            $prefix = '.bms-upgrade-' . $token . '-';
            $copies = [];
            $look = static function (string $folder, bool $below) use (&$look, &$copies, $prefix): void {
                foreach (@scandir($folder) ?: [] as $name) {
                    $path = $folder . '/' . $name;
                    if (str_starts_with($name, $prefix) && is_file($path) && !is_link($path)) {
                        $copies[$path] = $folder . '/' . substr($name, strlen($prefix));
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
            // A folder that is a symbolic link isn't gone through: of such a
            // one, the folders are looked in that hold a file of the release.
            $folders = [];
            foreach ([$prefix, ''] as $which) {
                $manifest = json_decode((string)@file_get_contents($private . '/' . $which . 'RELEASE-MANIFEST.json'), true);
                foreach (is_array($manifest) && is_array($manifest['files'] ?? null) ? $manifest['files'] : [] as $file) {
                    $folders[dirname((string)($file['path'] ?? ''))] = true;
                }
            }
            foreach (array_keys($folders) as $folder) {
                if (!preg_match('#(?:^|/)\.{1,2}(?:/|$)#', (string)$folder) && is_dir($root . '/' . $folder)) {
                    $look($root . '/' . $folder, false);
                }
            }
            $left = 0;
            foreach ($copies as $copy => $file) {
                if (!@rename($copy, $file)) {
                    $left++;
                } elseif (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($file, true);
                }
            }
            // The other pages need not wait any longer, unless this account
            // may not replace the site's files: they are still a mix then.
            if ($left === 0) {
                unset($state['step'], $state['token']);
                $state['status'] = 'recovery_required';
                $temporary = $marker . '.' . bin2hex(random_bytes(8));
                $written = @file_put_contents($temporary, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") !== false;
                // The site's PHP goes on reading it, whichever account this is
                // and whatever its umask.
                foreach (['chown' => @fileowner($marker), 'chgrp' => @filegroup($marker), 'chmod' => @fileperms($marker)] as $set => $value) {
                    if ($written && $value !== false && function_exists($set)) {
                        @$set($temporary, $set === 'chmod' ? $value & 0777 : $value);
                    }
                }
                if (!$written || !@rename($temporary, $marker)) {
                    @unlink($temporary);
                }
            }
        }
        if ($lock !== false) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        if ($waited > 0 && PHP_SAPI !== 'cli' && !headers_sent()) {
            // This request may have begun on the old files.
            header('Location: ' . (string)strtok((string)($_SERVER['REQUEST_URI'] ?? ''), "\r\n"), true, 303);
            exit;
        }
    })();
}
