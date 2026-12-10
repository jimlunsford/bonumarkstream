# Page lifecycle contract

How Bonumark Stream creates a Page and restores one from Trash, and what each promises when a step fails. Both functions are in `_bonumark_stream/app/pages.php`.

## Creating a Page

`bms_insert_new_page()` creates one Page with its category and tags as one operation. **New Page** in Admin → Content → Pages calls it, and so does restoring a Page from Trash.

- It always inserts. It never updates another Page or takes over its identity: the unique `(post_type, slug, status)` key of the posts table decides between requests that create the same Page at the same time, on MySQL and MariaDB, under REPEATABLE READ and READ COMMITTED. The request that loses fails.
- It starts a transaction when none is open. Inside a caller's transaction it uses a savepoint named `bms_page_create_` followed by random hex, and the new Page stays uncommitted until the caller commits. It returns only after the commit or the savepoint release succeeds.
- When a step fails, the rollback removes the Page, its category and tag associations, and any terms the operation created. Inside a caller's transaction only the savepoint is rolled back, so the caller's earlier writes stay.
- Each step's result is checked, false returns included: starting and finishing the transaction or savepoint, the insert, and each term deletion, lookup, creation, and association. A term lookup that finds nothing counts as "not found" only when its statement reports success. An association that already exists adds no row and still succeeds.
- If the rollback itself fails, the error says to check Pages before trying again and keeps the original error as its cause. A caller must resolve that before it goes on with its transaction.
- After a rollback that succeeded, a retry can use the same slug.

The term helpers are shared with `bms_upsert_database_content()`, `bms_sync_stream_metadata()`, and `bms_sync_page_metadata()`. They start no transaction of their own.

## Restoring a Page from Trash

`bms_restore_page_trash_item()` restores one Page from **Trash** in Admin → Content → Pages.

- It first checks that the user may manage Pages and that the Trash item exists.
- It starts a transaction, or, inside a caller's transaction, a savepoint named `bms_page_restore_` followed by random hex.
- It locks and reads the Trash row again (`SELECT … FOR UPDATE`), so two requests cannot restore the same item, even when the caller's transaction holds an older REPEATABLE READ snapshot. A request for an item that was already restored finds it gone and creates nothing.
- It rebuilds the Page from the stored body and front matter. The body is neither trimmed nor rebuilt. Every front-matter key, the original date, tags, supported media references, SEO fields, and the original author are kept; when no original author is stored, the user restoring the Page becomes its author. The stored original status decides Draft or Published.
- When a Page with the same status already uses the slug, it stops and asks for that Page to be renamed or removed first.
- It creates the Page with `bms_insert_new_page()`, in that function's own savepoint, and then deletes exactly one Trash row.
- It returns only after the commit or the savepoint release succeeds. On any failure it rolls back: no Page is created, the Trash item stays, and the error reaches the caller.

## What is not promised

- An error that ends the whole transaction, such as an InnoDB deadlock, can discard a caller's earlier uncommitted work.
- A connection lost around COMMIT can leave the outcome unknown. Check Pages before trying again.
- Pages that share terms can wait for each other, or one can fail with a lock timeout or on the unique term key. The operation that fails rolls back completely and can be tried again once the conflict is over.
- Nothing is retried automatically.

## Tests

With a disposable database, set `BMS_DB_HOST`, `BMS_DB_NAME`, `BMS_DB_USER`, `BMS_DB_PASS`, and `BMS_DB_DANGER_RESET=1`, then run:

```sh
php scripts/page-creation-runtime-test.php
php scripts/page-restore-runtime-test.php
php scripts/page-lifecycle-runtime-test.php
```

`scripts/page-creation-runtime-test.php` also runs its Chrome check of a failed creation, its retry with the same slug, and success when `BMS_CREATION_BROWSER_REPORT` names a folder for its report and `NODE_PATH` finds `playwright-core`. The tests inject their faults only into their own disposable copies of the application, never into application code.
