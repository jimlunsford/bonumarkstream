<?php
// Migration 0036 made again, in the posts table, the titles and descriptions
// a save made from a post's text with the helpers of v0.8.7 and earlier. A
// Stream Post or Page in Trash keeps a copy of itself in the trash table,
// which restoring it writes back: this applies 0036's rule to those copies.
// A value the owner wrote, one made from text edited since, and the slug
// stay. See _bonumark_stream/app/generated-text-trash-migration.php.
return [
    static function (PDO $pdo, string $prefix): void {
        require_once __DIR__ . '/../app/generated-text-trash-migration.php';
        bms_generated_text_migrate_trash($pdo, $prefix);
    },
];
