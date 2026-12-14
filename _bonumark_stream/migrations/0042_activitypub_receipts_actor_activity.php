<?php
// The inbox keeps one receipt per actor and activity id, not one per id: an
// activity whose id another actor used first is still taken. The new key
// holds the whole id and the first 250 characters of the actor, within the
// key limit of the DYNAMIC row format the receipts table was created in, and
// replaces the key on the id alone. It changes no row. A key that is already
// there counts as added, and one already gone as dropped, so the statements
// are safe to repeat after a partial failure.
return [
    "ALTER TABLE `{{prefix}}activitypub_inbox_receipts` ADD UNIQUE KEY `activity_actor` (`activity_uri`, `actor_uri`(250))",
    "ALTER TABLE `{{prefix}}activitypub_inbox_receipts` DROP INDEX `activity_uri`",
];
