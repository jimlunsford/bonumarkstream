<?php
/*
 * The installer's address. The installer itself is
 * _bonumark_stream/app/installer.php.
 *
 * Bonumark Stream needs PHP 8.1, and an older PHP can't read its files: it
 * would answer with an empty page. So this file loads nothing before it has
 * looked at the version, and is written so that every PHP since 5.4 reads it.
 */
if (PHP_VERSION_ID < 80100) {
    header('HTTP/1.1 503 Service Unavailable');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Bonumark Stream needs a newer PHP</title></head><body>'
        . '<h1>Bonumark Stream needs a newer PHP</h1>'
        . '<p>It needs PHP 8.1 or newer, and this server runs PHP ' . htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8') . ' for this site. Nothing was changed.</p>'
        . '<p>Choose a newer PHP version for this site in your hosting control panel, or ask your host to, then reload this page.</p>'
        . '</body></html>';
    exit;
}

require __DIR__ . '/_bonumark_stream/app/installer.php';
