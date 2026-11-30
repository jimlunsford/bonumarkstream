<?php
// Stream Posts published without reaching ActivityPub followers.
//
// A Stream Post that has been published on this site and has never federated
// (no local ActivityPub object and no publication activity recorded for
// delivery) is marked federation_withheld, so editing, unpublishing,
// republishing, restoring, or trashing it later sends nothing to followers.
// That covers posts published before ActivityPub was enabled or while it was
// paused, including posts now in drafts or Trash. A post counts as published
// when it is published, keeps a publication time, or sits in Trash from the
// published state. Posts that have federated, drafts and scheduled posts that
// were never published, and Pages are left unchanged.
//
// Nothing is sent and no other value changes. The statement only sets the
// column, so it is safe to repeat after an interrupted attempt.
return [
    "UPDATE `{{prefix}}posts` p
     SET p.`federation_withheld` = 1
     WHERE p.`post_type` = 'stream'
       AND p.`federation_withheld` = 0
       AND (
           p.`status` = 'published'
           OR p.`published_at` IS NOT NULL
           OR EXISTS (
               SELECT 1 FROM `{{prefix}}trash` t
               WHERE t.`post_id` = p.`id` AND t.`original_status` = 'published'
           )
       )
       AND NOT EXISTS (
           SELECT 1 FROM `{{prefix}}activitypub_local_objects` o
           WHERE o.`post_id` = p.`id`
       )
       AND NOT EXISTS (
           SELECT 1 FROM `{{prefix}}activitypub_publication_events` e
           WHERE e.`post_id` = p.`id` AND e.`status` <> 'observed'
       )",
];
