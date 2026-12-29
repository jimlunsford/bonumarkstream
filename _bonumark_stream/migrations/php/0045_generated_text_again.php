<?php
// Steps 0036 and 0037 made again the titles and descriptions a save made from
// a post's text with the helpers of v0.8.7 and earlier. They passed over two
// kinds: values with quotation marks from v0.8.5 and earlier, which stored a
// backslash before each, and a title with a date, such as "Media post from
// Dec 5, 2026", of a post whose time was stored in UTC, on the next day. This
// runs both once more for those two kinds alone, for posts, Pages and the
// copies in Trash. A value the owner wrote, since the first run too, one made
// from text edited since, and the slug stay. See _bonumark_stream/app/generated-text-migration.php.
return static function (PDO $pdo, string $prefix): void {
    require_once __DIR__ . '/../../app/generated-text-trash-migration.php';
    bms_generated_text_migrate($pdo, $prefix, passedOver: true);
    bms_generated_text_migrate_trash($pdo, $prefix, passedOver: true);
};
