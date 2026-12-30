# Page lifecycle contract

How Bonumark Stream creates a Page, restores one from Trash, keeps its revisions, and shows it in the public menu, and what each promises when a step fails. The functions are in `_bonumark_stream/app/pages.php`, and in `database-content-save.php`, `database-posts.php`, `database-revisions.php` and `appearance.php` beside it.

## Creating a Page

`bms_insert_new_page()` creates one Page with its category and tags as one operation. **New Page** in Admin → Content → Pages calls it, and so does restoring a Page from Trash.

- It always inserts. It never updates another Page or takes over its identity: the unique `(post_type, slug, status)` key of the posts table decides between requests that create the same Page at the same time, on MySQL and MariaDB, under REPEATABLE READ and READ COMMITTED. The request that loses fails.
- It starts a transaction when none is open. Inside a caller's transaction it uses a savepoint named `bms_page_create_` followed by random hex, and the new Page stays uncommitted until the caller commits. It returns only after the commit or the savepoint release succeeds.
- When a step fails, the rollback removes the Page, its category and tag associations, and any terms the operation created. Inside a caller's transaction only the savepoint is rolled back, so the caller's earlier writes stay.
- Each step's result is checked, false returns included: starting and finishing the transaction or savepoint, the insert, and each term deletion, lookup, creation, and association. A term lookup that finds nothing counts as "not found" only when its statement reports success. An association that already exists adds no row and still succeeds.
- If the rollback itself fails, the error says to check Pages before trying again and keeps the original error as its cause. A caller must resolve that before it goes on with its transaction.
- After a rollback that succeeded, a retry can use the same slug.

The term helpers are shared with `bms_upsert_database_content()`, `bms_sync_stream_metadata()`, and `bms_sync_page_metadata()`. They start no transaction of their own.

## Saving a Page

The Page editor, and its preview, build the Page to store with `bms_page_prepare_saved_fields()` (`_bonumark_stream/app/functions-content.php`), from the form and the Page as it is stored.

- A new Page's blank Meta Description is made from its text, and its blank Slug from its title. Each save makes them again while they are still what the site made from the Page as it is stored just before the save: the Meta Description when the text changed (`bms_page_description_is_made()`), and the Slug when what the title makes changed (`bms_page_slug_made_from()`). Any other value is the owner's and is never changed. A field left blank is made.
- What earlier versions made counts too: a Meta Description with the backslashes v0.8.5 and earlier stored before each quote, whenever the Page is dated, since Trash and Restore as Draft date it anew; a Slug with the number it got when others had the ones before it, up to `-999`; one with the mark Restore as Draft adds, `-revision-<date>-<time>`, once or more, which is read as without it, so `about-2-revision-…` is the site's and `budget-2027-revision-…` the owner's; and one the editor made of a title with an `&`.
- The Slug follows only while the Page was never public (`bms_post_was_public()`): it isn't out, it keeps no time it was published at, and no published revision is its own, or that of a Page that is gone and had its address. When that can't be read, the address stays.
- The form sends what the site had made as it opened (`page_as_made`), so a tab left open doesn't turn the site's words into the owner's. In the editor, Slug and the address follow the title as it is typed, until the owner types in Slug. A menu link to a Page whose address changes is named after the save.
- The editor's autosave copies are kept under the Page's id, so they stay with a draft whose address changes. They hold its title and, where the owner typed it, its Slug.
- A save over a version newer than the one the editor was opened on is refused, and a refused save comes back with what was typed (see [Architecture](ARCHITECTURE.md)).
- New Page's form sent again, as by a browser that never got its answer, makes no second Page: it leads to the one it made (`bms_editor_page_made_already()`). Another title, text or field makes another Page.
- New Page, an import and Publish in the Pages list store the values they are given. Restore Over Current does too, but for the Slug: see [Keeping revisions](#keeping-revisions).

## Restoring a Page from Trash

`bms_restore_page_trash_item()` restores one Page from **Trash** in Admin → Content → Pages.

- It first checks that the user may manage Pages.
- It starts a transaction, or, inside a caller's transaction, a savepoint named `bms_page_restore_` followed by random hex.
- It locks and reads the Trash row (`bms_hold_page_trash_item()`, `SELECT … FOR UPDATE`), so two requests cannot restore the same item, or one restore it while another deletes it, even when the caller's transaction holds an older REPEATABLE READ snapshot. A request for an item that was already restored or deleted finds it gone, creates nothing, and says that the Page is no longer in Trash.
- It rebuilds the Page from the stored body and front matter. The body is neither trimmed nor rebuilt. Every front-matter key, the original date, tags, supported media references, SEO fields, and the original author are kept; when no original author is stored, the user restoring the Page becomes its author. The stored original status decides Draft or Published.
- When a Page with the same status already uses the slug, it stops and asks for that Page to be renamed or removed first.
- It creates the Page with `bms_insert_new_page()`, in that function's own savepoint, and then deletes exactly one Trash row.
- It returns only after the commit or the savepoint release succeeds. On any failure it rolls back: no Page is created, the Trash item stays, and the error reaches the caller.
- When the database ends its transaction because another one waits for the same rows (a deadlock), it is tried again, up to ten times in all (`bms_retry_after_deadlock()`). Inside a caller's transaction it isn't: that is the caller's to do.

## Deleting a Page for good

`bms_delete_page_trash_item_permanently()` deletes one Page in Trash, and `bms_empty_page_trash()` each of them. The Trash row is locked and deleted in one transaction, as Restore takes it. The one that comes second finds it gone, deletes nothing, and says that the Page is no longer in Trash; Empty Trash counts only the Pages it deleted. A file an earlier version kept beside the row is removed once the row is gone.

## Keeping revisions

A Page keeps revisions as a Stream Post does. `bms_update_existing_page()` keeps one when it is asked to, through `bms_record_revision_from_page()`.

- Saving a Page from the Page editor, and moving it to drafts, keep the Page as it stood before the change as a revision. The revision is written in the change's own transaction, so a change that fails keeps none. Publishing a draft with **Publish page** keeps none, as publishing a Stream Post keeps none.
- A restore in Admin → System → **Recovery** keeps the Page as it stood before the restore as a revision, as it does for a Stream Post. A Meta Description that is still what the site made follows the text put back.
- Each revision records the post type of what it was saved from (migration 0041), so a Page's revisions are listed, compared, and restored apart from those of a Stream Post with the same slug. Each also records the id of its Page, so a Page's revisions are listed, counted, and restored by that id and follow the Page when its slug changes; a revision kept without an id is found by the Page's slug. The Page editor's **Revisions** card and a Page's Actions menu open them.
- **Restore Over Current** writes the fields the Page editor saves (title, date, descriptions, indexing setting, and body) back on the Page the revision belongs to, through `bms_update_existing_page()`, which keeps the Page as it stood as a revision first. The Page keeps its status, and its slug and address too, but for a Page that was never public whose slug is still what the site made (`bms_page_slug_made_from()`): that one is made again from the title put back, with a number while something else has it (`bms_page_slug_made_again()`, decided on the Page's locked row). A menu link to the address it had is named after the restore. A revision kept without its Page's id is written over the Page with its file name or slug. Restore Over Current never makes a Page: when the Page is in Trash, or no longer exists, it is refused. **Restore as Draft** always makes a new draft Page, under a slug of its own when the revision's slug is taken.
- A revision with no text, in the database or in its file under `content/revisions/`, is not offered for either restore, and both refuse it (`bms_revision_has_content()`): restoring it would give the Page the editor's placeholder text.
- Revisions are kept as long as a Stream Post's are: also when the Page is deleted for good. Then the Revisions screen has a button that deletes them, after a question that says how many there are (`bms_delete_revisions_of_gone_post()`). While the Page is in Pages or in Trash, or where the revisions can't tell whether it is (`bms_revision_post_is_gone()`), there is none. A draft made from one keeps the address because it was public, which only the revisions say: the screen and the question say so. Saves made before migration 0041 kept no revision of a Page, and none is made up for them.

## A Page in the public menu

The public menu shows an item for a Page only while that Page is published (`bms_navigation_items_shown()`).

- The rule covers a Page added in Admin → Settings → Navigation and a link typed there to one of the site's own Pages: `/pages/<slug>/`, or `page.php`, also with a path after it, with the slug in its query, as a path or as a full address on the site's own host, read as a browser and the site's routes read it (`bms_navigation_page_slugs()`). The host's name counts in any spelling a browser takes for the same one (`bms_navigation_site_address()`): with a dot at its end, percent-encoded, and, where PHP has intl, an internationalized name in its own letters or in punycode. A link to anything else stays.
- A link whose host differs from the site's only by a `www.` in front can be another site's. It is left out only while this site has that Page and the Page isn't published: it is a draft or in Trash. Once the Page is deleted for good, or has another Slug, visitors see the link again.
- The links the site adds, Profile, Following and the account links, come after all of the menu's own, also while an item is left out.
- The item itself is kept. It is there again once a Page with that slug is published, and Navigation goes on listing it, marked **Not shown**, and says why: the Page is a draft or in Trash, or no Page has the address.
- Moving a Page to Drafts or Trash, and changing its Slug, say so when the menu has the Page, unless another Page is published at that address, which the item then shows. The item keeps its address, so after a new Slug its URL is changed in Navigation. Where visitors go on seeing the item with the old address, as with a link that differs by `www.`, Admin says that too.
- The Static Site Export's menu follows the same rule. It holds no Profile page, so the site adds no Profile link to its menu, and its sitemap lists no Profile, whether the Profile is public or private. Its pages are for visitors, whoever makes it.
- The Pages of the whole menu are read in one query, and Trash in a second one only for a link that differs by `www.`. When a read fails, a public page answers HTTP 503 with its notice, which names no Page, and the export stops: neither shows a shorter menu. The page that says what became of a form or a mailed link is shown without the items of Pages.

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
php scripts/page-values-follow-runtime-test.php
php scripts/posts-changed-together-runtime-test.php
php scripts/menu-pages-runtime-test.php
php scripts/admin-content-runtime-test.php
```

`scripts/admin-content-runtime-test.php` covers a Page's revisions on the Revisions screens (Pages keep revisions), and `scripts/page-lifecycle-runtime-test.php` the revision each save keeps. `scripts/page-values-follow-runtime-test.php` covers a Page's Meta Description and Slug, with a check in Chrome when `NODE_PATH` finds `playwright-core`. `scripts/revisions-follow-post-runtime-test.php` covers revisions after a Page's slug changes and Restore Over Current of a Page in Trash, and `scripts/revisions-restore-needs-text-runtime-test.php` a revision with no text. `scripts/posts-changed-together-runtime-test.php` covers a Page restored and deleted for good at the same moment, and `scripts/menu-pages-runtime-test.php` a Page in the public menu.

`scripts/page-creation-runtime-test.php` also runs its Chrome check of a failed creation, its retry with the same slug, and success when `BMS_CREATION_BROWSER_REPORT` names a folder for its report and `NODE_PATH` finds `playwright-core`. The tests inject their faults only into their own disposable copies of the application, never into application code.
