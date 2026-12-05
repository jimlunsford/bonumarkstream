<?php
// Titles and descriptions a save made from a post's text with the helpers
// of v0.8.7 and earlier, which lost the text after an HTML tag, are made
// again from the same text with the current helpers, and whether the
// sitemap lists each post is computed again. A value the owner wrote, or one
// made from text edited since, stays. See
// _bonumark_stream/app/generated-text-migration.php.
return [
    static function (PDO $pdo, string $prefix): void {
        require_once __DIR__ . '/../app/generated-text-migration.php';
        bms_generated_text_migrate($pdo, $prefix);
    },
];
