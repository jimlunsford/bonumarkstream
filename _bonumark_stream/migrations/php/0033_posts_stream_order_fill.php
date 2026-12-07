<?php
// Migration 0033 added the columns of each post's place in the Stream
// order. This step computes and stores the place of every post that has
// none, with the settings as the database now holds them. A list fills any
// post it finds without one before it reads, so the Stream is in order
// before this step runs too. See _bonumark_stream/app/stream-sort-key.php.
return static function (PDO $pdo, string $prefix): void {
    bms_stream_sort_keys_migrate($pdo, $prefix);
};
