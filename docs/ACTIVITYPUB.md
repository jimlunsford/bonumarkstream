# ActivityPub in Bonumark Stream

ActivityPub is an optional, default-off federation layer around Bonumark Stream. Bonumark remains a self-hosted personal publishing platform first. The owner publishes normal Stream Posts from Bonumark, and federation observes those committed publication transitions without making remote delivery part of the local save transaction.

ActivityPub does not create a multi-user social server, a public federated timeline, or a second federation-only post store. Remote users never become Bonumark accounts. The public site remains centered on the owner's own publishing.

## Discovery and public federation routes

Remote platforms discover the owner through domain-root WebFinger at `/.well-known/webfinger`. WebFinger advertises the one stable owner actor at `/activitypub/actor`. The actor document publishes the owner's public identity, inbox, outbox, follower and Following collections, active public signing key, and whether a follow waits for the owner's approval.

The follower collection lists the accepted followers. The Following collection gives the number of accounts the owner follows and names none of them, to everyone who asks. Who they are is on the owner's own Following page and in Admin.

Making the owner's Profile private takes the actor and WebFinger away: they answer 404, so nobody on another server can find or follow the owner. Posts still go to the followers there are. While ActivityPub is on, Edit Profile says so beside **Profile visibility**. While the Profile can't be read, the actor answers HTTP 503, never an empty profile.

Turning ActivityPub on needs a public Profile. Once it is on, a pause can begin and end, and the other settings can be saved, while the Profile is private. After Resume, followers hear of the posts that changed in the pause, and of nothing in the Profile. The site's signing key is in the actor document, so while the Profile is private no other server can fetch it. A server that keeps the key from before accepts what is sent. One that asks for it at that moment gets a 404 and can refuse, so a post you took down can stay up there. Once its tries are used up, such a delivery is listed as failed in Admin → Settings → ActivityPub: make the Profile public, press **Retry All Failed**, and make it private again once the list shows it as sent.

The outbox and generation-aware object routes are read-only views of already published Bonumark state. They do not create a second post store and do not scan old posts into new delivery work. Human-facing Bonumark Profile and Stream Post URLs remain the normal presentation addresses.

## Owner experience

When ActivityPub is enabled, the authenticated Admin owner sees **Following** in the frontend navigation. `/following/` and its conversation views are private, use `no-store` and `noindex` controls, and are unavailable to logged-out visitors and Commenter accounts.

Following is chronological and contains only sanitized cached content from accepted outbound Following relationships. It has no ranking, recommendations, or public fediverse timeline. A remote card shows its images; its video and audio attachments are links to the files, with each attachment's description, because pages play audio and video only from the site itself. Media marked as sensitive waits for a press, and so does all of a note behind its content warning. An answer to someone else says so, with a link. A note that wasn't sent to the public says that too: sent to followers only, sent only to the owner, or private. It has no Boost button, and the server refuses a Boost of it. A note an earlier version kept doesn't say whom it was sent to; its server is asked before it is boosted. A poll is shown as its text, its options, and a link to it, and an article as its title, its summary, and a link. A stored note that can't be cleaned again is shown as its text. A remote card opens a private conversation. Reply creates a normal Bonumark draft with an ActivityPub reply target. That answer is a public post, and above the box to answer a note that was sent only to the owner, or to followers only, the conversation says so. Like, Unlike, Boost, and Unboost are direct owner actions backed by immutable ActivityPub activity history.

Admin prioritizes the federated profile and shareable handle, Following with feed access, Followers, reply moderation, blocks, settings, and diagnostics. Healthy diagnostic details are collapsed; failures remain visible. History and relationship lists use ten-record Previous/Next pages. Permanent deactivation is isolated in a collapsed Danger Zone. Admin retains configuration, keys, delivery history, queue repair, and cache cleanup. Themes remain code-free and receive only core-prepared semantic presentation data. Core owns routing, federation logic, security, privacy, sanitation, permissions, and structural safety.

## Publishing and media

The first federated publication of a Stream Post sends `Create`. A material edit or slug change sends `Update`. Unpublish, trash, or permanent deletion of an active generation sends `Delete`. It goes to the servers of those who follow you then. The server of someone who had the post and unfollowed since, or whom you removed or blocked, isn't told unless somebody else there follows you, and may keep it. These activities are recorded only after the local Bonumark transition commits. The post is read again as each is recorded, and held until it is: a `Create` or an `Update` is recorded only while the post is still published. When the post was moved to Drafts or Trash, or deleted, before the turn of an edit or a Publish came, that change records nothing, and the withdrawal sends the `Delete`. When it was published again before the withdrawal's turn came, the withdrawal records nothing, and followers keep the post: the Publish records an `Update` when the post differs from what they were sent, and nothing when it doesn't. When the database ends a recording because it and another one wait for each other, as when two posts are published at the same moment, it is recorded again.

A change to a post followers have that is made while ActivityPub is paused is not lost: see [Operational states](#operational-states).

### The owner's profile

The scheduled tasks compare the owner's account, as its address serves it, with what followers were last told, and send them one `Update` when it differs: a new name, picture, or About. The first run after ActivityPub is turned on, or after an upgrade from a version that didn't send these, only remembers the account as it is. A new signing key alone sends nothing, since other servers fetch it when they need it. While ActivityPub is paused a change waits for Resume. An `Update` still waiting to be sent gives way to a newer one, and each try carries the account as its address serves it at that moment, so a later try sends no name, picture, or About you have changed since. Nothing is sent while the Profile is private. An `Update` that waits then, or that failed, ends: it is marked superseded, and Admin's list of deliveries says why. Once the Profile is public again, followers get one `Update` if the account differs from what they were last told, or if one ended before every server had it. While a picture the Profile has can't be read by the account that runs the scheduled tasks, nothing is sent either, and what waits goes on waiting.

Published image posts include ActivityStreams image attachments: the gallery's images, in order, then the images in the text, four in all, since many servers show no image of the text itself. An attachment's name is the description written with the image, or the stored media alt text. An image without one is sent without a name, never with its file's name. A description you change in Media sends nothing by itself: followers who have the post see the new one once you next change the post's text or photos, and saving the post without a change sends nothing. The post's own address has it at once. A picture in the text keeps the description written there. Remote delivery does not expose private media or turn remote media into local Media Library records.

Bonumark Stream does not implement followers-only or private federation, direct messages, or another private-post visibility model. Federated Bonumark Stream Posts are public posts.

A post's hashtags are sent as `Hashtag` entries: those typed in its text, such as `#coffee`, and those of its tags whose words are in its text. The site shows a post's tags nowhere, so a tag the text doesn't have is not sent. A hashtag has no spaces, dashes or apostrophes, so the tag "snow day" is sent as `#snowday`, and a tag with any other mark, such as C++, is not sent. The site has no page for each tag, so the entry links the search for it. A change of a post's tags alone sends nothing.

A check-in without words says where it was, as its page does, by the post's own **Show as**: `Checked in at` and the place, the city, or the area. When **Show as** or the place changes there, followers get an `Update`. A post with words is sent without its place, as before.

Posts that are out already are not sent again for any of this. Their own addresses serve it, and so does their next `Update`. One exception: a post without words that an earlier version sent, saved while ActivityPub is paused, gets one `Update` after Resume, whether or not its place changed, so that a place hidden meanwhile stays with nobody.

### Posts followers never received

Followers receive a Stream Post when it is published while ActivityPub is enabled and not paused, or when the owner sends it to them. A Stream Post published while ActivityPub was off or paused never reached followers, so Bonumark sends nothing for it later: no `Create`, `Update`, or `Delete` when it is edited, unpublished, republished, restored from Trash, trashed, or deleted. That includes a post moved to drafts or Trash before ActivityPub was enabled and published or restored afterwards, and any published Stream Post that never received a publication generation, such as a scheduled post an earlier version published from cron without federating it.

A draft or scheduled post that was never published is not affected: it federates when it is first published.

While ActivityPub is enabled, the editor marks such a post **Not sent to your fediverse followers**. For a published post, **Publish → More actions → Send to Followers as New Post** sends it once as a new post dated that day: a `Create` for a new publication generation. After that it federates like any other post. A post followers already have keeps the generation lifecycle below.

Bonumark records this in `posts.federation_withheld`, the field imports use. Upgrading runs migration `0031`, which marks every Stream Post that has been published (it is published, keeps a publication time in drafts or Trash, or sits in Trash from the published state) and has no publication generation. The upgrade sends nothing. From then on, a post published while ActivityPub is off or paused is marked when it is published, and a never-federated post that is moved to Drafts or Trash is marked then, unless it is published again by the time that is recorded. So a post moved to Drafts or Trash at the moment it is first published, before its `Create` was recorded, is marked, while one that is edited at that moment, or published again by then, is sent once, as it is stored.

### Imported content

Imports never federate by default. Admin → System → Import and Admin → System → Import → Markdown Folders send nothing to followers unless the owner turns on **Send imported posts to your fediverse followers** for that import. The option is off for every import and is offered only while ActivityPub is enabled and not paused; the server refuses it otherwise.

The choice covers the Stream Posts that are already published when the import writes them. Without it, each of them is withheld from federation for good: no `Create`, `Update`, or `Delete` is recorded for it when it is imported, or later when it is edited, unpublished, republished, restored, or trashed, because it never receives a publication generation. With it, each of them is sent to followers as a new post dated the day it is sent, not its original date.

Imported drafts and scheduled posts are never withheld by the import. Whatever the choice, each one federates like a native post when the owner publishes it or the scheduler publishes it when it is due, unless it is published while ActivityPub is off or paused. Pages never federate. A Markdown Folders import that refreshes a post followers already have sends its `Update` only with the choice; refreshing a post followers never received sends nothing. Without the choice, which isn't offered while ActivityPub is paused, followers keep the text they have, after Resume too, until you next edit the post: that `Update` carries the whole post. Only a server that still waits for the post, or for an earlier edit of it, gets the imported text, since each try sends the post as it is then. Where you had changed the post yourself in the same pause, before the import or after it, they get it as it is once ActivityPub is resumed. An import that v0.8.11 or earlier made kept no word of the choice: where ActivityPub is paused while you upgrade from such a version, followers get the text it wrote once you resume. A post an earlier version imported follows the rules above: one followers received keeps federating, and one that never federated is withheld. A withheld imported post can be sent with **Send to Followers as New Post** like any other.

Withheld posts remain public Bonumark posts. Like posts published before ActivityPub was enabled, they appear in the read-only outbox and object routes, which a remote server may read; nothing is delivered to followers.

## Local identity and publication generations

The site has one stable owner actor URI:

`https://example.com/activitypub/actor`

The active signing key is advertised through the stable `#main-key` key identifier. Signing-key rotation changes key material, not the actor URI or key ID. Retired key rows are retained for operational history, while only the active public key is advertised.

A Bonumark Post ID and an ActivityPub object identity are different concepts. The durable local `post_id` survives slug changes, draft and publish transitions, scheduling, trash, restore, and republishing. ActivityPub identity is generation-aware:

- First publication creates generation 1 and sends `Create`.
- An identical published save sends nothing.
- A material edit or slug change sends `Update` for the current generation.
- Unpublish, trash, or permanent deletion of an active generation sends `Delete`.
- Restore to draft sends nothing.
- Republishing after `Delete` increments the generation and sends a new `Create` with a new object URI.

While the site can't read its database, its ActivityPub addresses answer HTTP 503 with `Retry-After`, never `404` or `410`, so other servers try again later and don't take the account or a post for gone.

Once a generation is deleted, its object URI is permanently retired. Direct dereference returns `410 Gone` with a Tombstone. A stale retry, Create, or Update cannot revive it. Replies, Likes, Announces, and Undo history remain attached to the generation they originally targeted.

Each `Create`, `Update`, and `Delete` the site sends is stored and served at its id: a post's first `Create` at `/activitypub/activities/create/<post>`, every other activity at `/activitypub/activities/events/<n>`. A stored activity is served only while its post is published, in the generation the activity belongs to. Once the post is moved to Drafts, trashed, deleted, or published again as a new generation, or stops being published any other way, its stored activities answer `410 Gone`, and its object answers `410 Gone` with a Tombstone. While the post stays published in the same generation, its object and each `Create` and `Update` stored for it serve the post as it renders now: its text, its address, and its pictures' descriptions, also one changed in Media since. So an edit withdraws the text it replaced, wherever it was served, and what the queue sends later follows the post in the same way (see [Delivery and recovery](#delivery-and-recovery)). The activities stay stored as they were recorded.

## Followers, Following, and interactions

Inbound Follow requests are authenticated and follow the configured manual or automatic approval policy. Accept, Reject, and Undo Follow state is durable. A follower who asks again stays accepted. An `Accept` from another server moves only a follow that waits for one: it never brings back one the owner ended.

The owner's decisions are stored first and don't need the other server: Unfollow, Unlike, Unboost, Block, Reject, and Remove work while it is away, and it hears of them once it answers, at the address Bonumark has stored. A removed follower's server is told with a `Reject`.

### Blocks

**Block** in the followers list and **Block profile** in Reply moderation are the same block. **Block the whole server**, in Reply moderation, blocks everyone on that server: it asks first, with how many followers, follows, and replies it touches. A block hides the replies and likes of those it covers, ends the owner's follow of them and theirs of the owner, empties their cached notes, and refuses what they send, a new `Follow` included. A blocked follower's server gets a `Reject`; for a whole server only an `Accept` that waits is held back. What waits to be sent to a blocked profile goes to the others on its server only. A `Delete` that already waits still goes to it, since that takes back what it has.

Admin → Settings → ActivityPub lists every block under **Blocks**, with its date and **Unblock**. That includes followers an earlier version blocked in the followers list. Only Unblock lifts a block. Nothing another server sends does, and neither does a gone inbox. Afterwards the replies the block hid wait for approval again, and likes count again, but for one taken back meanwhile. Followers and follows don't come back by themselves: they have to follow again, and so does the owner. A profile blocked by itself stays blocked when the block of its server is lifted, and the other way round. Only where an earlier version blocked a follower in the followers list and then its server is there one block, the server's.

Outbound Follow accepts a fediverse handle, a conventional profile URL, or a canonical actor URI. Discovery uses HTTPS-only WebFinger and actor fetches through the same SSRF-safe transport. Follow remains pending until the remote actor accepts or rejects it. Unfollow sends an exact Undo of the retained Follow activity.

Inbound remote replies remain separate from local comments internally. Public Comment totals combine approved publicly visible local comments with eligible active, approved remote replies for the current publication generation. Pending, private, deleted, blocked/ineligible, and stale-generation remote replies do not count.

A reply can be only a picture, a poll, or an article. A reply without words is a link to it, with its picture's description. An approved reply whose text, pictures, or content warning its author changes waits for approval again, and isn't public until then; Reply moderation says that it was approved before. So does a private one, sent only to the owner or to followers, that its author then sends to the public. A reply's content warning goes with it: visitors see the warning and open the text. Reply moderation shows the warning, links the reply's pictures, and says when it was sent only to the owner or to followers. **Approve** is for what the page showed: when the reply's text, pictures, warning, or whom it was sent to changed since the page was opened, nothing is approved, and the page says so and shows the reply as it is now. The Dashboard counts the follow requests and the replies that wait, while ActivityPub is on. A reply stored by an earlier version has no warning until its author's server sends it again. With a warning it then waits for approval again.

Public Like totals combine eligible local Likes with eligible active current-generation remote Likes. Remote interactions remain separate database records, and private reaction identities are not exposed by the public aggregate. Boosts are not counted as Likes. Undo/removal, moderation, and eligibility changes update public totals; asynchronous controls and subsequent page loads use the same contract. Comment metadata shows the full remote identity, a readable site-local date, and a machine-readable datetime.

Owner replies are normal Bonumark posts with retained permalinks and conversation context. A reply names the author of the note it answers in its `cc` and in a `Mention`, so their server tells them of it, unless the owner has blocked them since. Its page says what it answers, with a link, when that note is known to be public. Published owner federated replies are excluded from the ordinary main Stream, including its pinned and archive presentation. Owner Like and Announce actions retain exact Undo history.

Remote Actor Delete permanently marks that remote identity deleted locally, retires active follower and Following relationships, hides or tombstones its cached content, and preserves its identity history. The actor keeps its row, so it stays deleted, with its stored profile cleared. Its inbox receipts are kept for 30 days, like any other (see Security model). A remote actor URI returning `410` receives the same permanent treatment. A `404` is recorded as unavailable and can recover if a later validated fetch succeeds. An inbox that answers `404` or `410` makes Bonumark look at the profiles behind it, and an account whose inbox and profile are both not found three times loses its follower and Following relationships, without its history.

## Operational states

The following states are deliberately different:

| State | Discovery | Inbox | New publication work | Outbound delivery | Relationships |
| --- | --- | --- | --- | --- | --- |
| Disabled before use | Off | Off | Off | Off | None established |
| Paused | Actor remains live | Temporarily unavailable | Not recorded | Not claimed | Preserved |
| Delivery suspended | Actor remains live | Active | Recorded | Not claimed | Preserved |
| Permanently deactivated | Actor Tombstone | Gone | Off forever | Only final Actor Delete | Preserved as inactive history |

Pause and delivery suspension are fully reversible and never send Actor Delete. A Stream Post published while federation is paused is not sent when it resumes, and later changes to it send nothing; **Send to Followers as New Post** sends it.

A post followers already have can change during a pause too. Once ActivityPub is resumed, or turned on again, the scheduled tasks look at those posts, 50 in a run, and send a `Delete` for each that isn't published any more and an `Update` for each whose text, pictures, or address was changed. A post that wasn't changed since the pause began sends nothing, whatever version of Bonumark renders it. Neither does one that only an import changed without the choice to send it (see [Imported content](#imported-content)). While ActivityPub is paused, the notice after Move to Drafts and Move to Trash says that followers hear of it after Resume.

Posts published while delivery is suspended are recorded and sent once delivery resumes.

Permanent deactivation requires the exact Admin confirmation phrase `PERMANENTLY DELETE FEDERATED ACTOR`. The transaction records durable retirement state, stores one immutable Actor Delete payload, queues it to the accepted follower targets known at retirement, cancels unrelated unfinished federation work, and marks relationships inactive. The actor URI then returns `410 Gone`, WebFinger stops advertising it, and it cannot be re-enabled. Bonumark does not manufacture a replacement actor URI. Posts, comments, local likes, media, Profile data, Pages, themes, imports, exports, and other non-federation content are untouched.

**Permanent federation deactivation cannot currently be reversed. Use pause or delivery suspension if there is any possibility that this actor identity will be needed again.**

## Delivery and recovery

All remote delivery is asynchronous. Local publication commits first and never depends on remote network success. Server cron or protected web cron is required for dependable federation delivery. Public traffic and browser heartbeats are not dependable federation workers.

Workers use bounded batches, atomic claims, stale-processing recovery, bounded exponential retry, `Retry-After`, and dead-letter state. A run and an action in Admin, such as Retry, can change the same deliveries at the same moment: where the database ends one of the two, that one is done again (`bms_activitypub_execute()`), so a delivery that arrived is noted, and not sent again. Every try of an activity sends it under the same id. A delivery is tried 14 times: at once, then 1, 2, 4, and up to 1,024 minutes later, nearly three days in all. That goes for posts, for the owner's actions, and for answers to follows. Network failures, HTTP `408`, `425`, `429`, and `5xx` responses are retryable. After a `429` the next try comes after the time `Retry-After` names, a day at most, or after the usual time when that is longer. So is `401`, five times, since a server that can't fetch the site's key at that moment answers so. Other protocol or target failures become dead letters at once.

Deliveries run after the other scheduled tasks and under a lock of their own, so a run that waits for a slow server doesn't keep the next one from publishing a scheduled post. A run starts no delivery after 25 seconds. A server that doesn't answer is asked once in a run, and its other deliveries wait for the next. A delivery that was never tried goes before one that is tried again, but a post goes to a server before its own edits: while its first delivery there waits for its next try, they wait too, listed as `RETRY` with what they wait for, and they count as tried again. Where a follower's inbox is another one by the time of an edit, the post goes there first. A post that is taken down stops both, and its `Delete` waits for nothing.

A delivery goes to the inbox stored for each follower, and one delivery serves all followers at a shared inbox. A shared inbox is used only when it is on the same host as the follower's own inbox. No profile is fetched before a delivery, so one follower's missing profile doesn't stop the others' delivery. Followers' profiles that are a day old are fetched again after the deliveries, up to five in a run, and one that can't be had changes nothing for anyone else. When an inbox answers `404` or `410`, the profiles of those it serves are fetched, each for itself: whoever has a new inbox gets the delivery there, and a profile that is gone ends that follower only. Where a delivery of the same activity waits at that inbox already, as when followers of one server move there one after another, whoever moves joins it, so it is for them too when the others are blocked or move on. One that ended because nobody was left at the inbox comes back. An inbox that took the activity doesn't get it again.

What the owner takes back arrives in order. A follow, a like, or a boost taken back before it was tried is not sent, and neither is its `Undo`. One that was tried may have arrived, so it is not tried again, and its `Undo` is sent. One made again while the `Undo` waits is sent after it. An RFC 9421 attempt may fall back to the legacy RSA signature format only for the existing bounded compatibility cases.

A `Create` or an `Update` is checked each time it is about to be sent. It is sent only while its post is published, in the generation the activity belongs to, and it carries what its own address serves at that moment: the post as it renders then. So a later try sends neither a post that was moved to Drafts or Trash or deleted since, nor text an edit took out. An activity that is not to be sent any more is marked superseded, and the list of deliveries in Admin gives the reason; a retry in Admin gives it too, and sends nothing. If the post was published again before its withdrawal was recorded, so followers keep it, such an activity is queued again. A `Delete` is always sent, as it was recorded.

Admin queue operations provide:

- grouped queue state and recent active, failed, and cancelled rows;
- stuck-processing recovery;
- orphan, identity mismatch, unsafe target, and malformed payload detection;
- safe retry after immutable payload and identity validation;
- **Retry All Failed**, which sends every failed delivery again that is still right to send, and marks superseded the ones that aren't: a post withdrawn since, a like taken back or a follow answered since, or an answer to a follower that a newer one replaced;
- permanent cancellation that retains the delivery row and reconciles its parent event or owner action;
- retired-actor isolation so ordinary work cannot restart after Actor Delete.

The record of a delivery that was sent or superseded is removed 30 days after it was settled, up to 1,000 in a run. Failed and cancelled ones stay, and so does the history of likes and boosts, which an `Undo` is matched against.

### Remote cache cleanup

**Clean Remote Cache Safely**, in Admin → Settings → ActivityPub, runs one cleanup pass. It changes only cached remote objects, in two phases within one transaction: it first clears blocked content, then deletes expired objects nothing protects.

| Record or condition | What cleanup does |
| --- | --- |
| Blocked object that still has HTML, text, or metadata | Clears its HTML, text, and metadata, and keeps its identity and other fields. A blocked object that is already cleared is left as it is and keeps its `updated_at`. |
| Active object of an actor with an actor block | Marks it blocked and clears it the same way. Cleanup matches actor blocks, not domain strings; domain blocking is handled by the blocking operation. |
| Expired active object | Deleted only when its `expires_at` is more than 30 days past (`expires_at < UTC_TIMESTAMP() - INTERVAL 30 DAY`), not merely after its short fetch-cache expiry, and only when no row below protects it. |
| Object of a remote actor with an accepted Following | Never deleted. Other Following states give no protection. |
| Object that an owner interaction targets | Never deleted, whatever the interaction's state, an undone one included. |
| Object that a reply target references | Never deleted. |
| Object of an actor with an actor block | Never deleted, also while it is still active because clearing has not reached it yet. |
| Deleted-object tombstone | Neither cleared nor deleted, also when its actor is blocked. |
| Remote actors and relationships | Not changed. Relationships are never deleted. The scheduled task ActivityPub remote actors removes a remote actor nothing refers to, 30 days after it was last fetched (see [Remote actors](#remote-actors)). |

Each phase selects at most 200 objects, in object ID order, so a large cache takes more than one pass. The final update and delete check each selected object again against its current state: a block, accepted Following, owner interaction, or reply target committed after the selection still protects the object. The Admin message counts the objects actually cleared and deleted. Cleanup runs in its own transaction, or in a savepoint when a transaction is already open; any error, a database concurrency error included, rolls the whole pass back, reports no counts, and shows that the change could not be completed.

## Signing keys

Private signing keys are encrypted with installation-derived key material and are never displayed or returned through routes or diagnostics. Provisioning and rotation perform a cryptographic self-test before activation. Rotation is transactional: the verified replacement becomes active and the prior key becomes retired without changing actor identity.

If the active key is missing, corrupted, undecryptable, or mismatched, delivery stops safely and System Check reports recovery is needed. Admin can provision or rotate a usable key while the actor is live. A permanently retired actor cannot receive a new signing key. Its retained key is needed until final Actor Delete delivery has completed.

Inbound verification supports legacy HTTP Signatures and RFC 9421 HTTP Message Signatures. A cached remote actor is refreshed once when a legitimate key-ID change or stable-key-ID signature mismatch indicates possible remote rotation. The refreshed actor URI, key owner, key ID, request coverage, digest, and signature must all validate. Refreshes count against the inbox lookup limits described under Security model.

## Security model

Federation remote access requires public HTTPS and the hardened Bonumark transport. It rejects loopback, private, link-local, reserved, carrier-grade NAT, and metadata destinations; validates DNS; pins connections when supported; verifies the connected address; and revalidates every bounded redirect. Timeouts, redirect counts, response sizes, JSON depth, inbound request size, and remote HTML are bounded. A time that doesn't exist, or that is before the year 1000 or after 9999, is refused with HTTP 400.

Inbox processing verifies Host, Date or signature creation time, Digest or Content-Digest, signed target fields, actor, key owner, activity identity, replay state, and durable deduplication. An activity's id must be on its actor's host; one whose id is on another host is refused with HTTP 400. Every identifier the inbox keeps, the id of an activity, an object, an actor, a key, or an inbox, is at most 500 bytes and valid UTF-8: any other is refused with HTTP 400, as an invalid identifier is. When a profile lists more than one key, an entry whose address is longer is passed over, and a later entry may be the actor's key. Identifiers stored by earlier versions stay as they are and keep working as stored: an earlier version kept any identifier of up to 500 characters, which can be longer than 500 bytes. An actor stored with such an identifier, as its id, an inbox, or its key, and a note stored with such an id, are not fetched again for a delivery or for the owner's likes, boosts, replies, undos, unfollows, and blocks: Bonumark uses them as stored. Deliveries reach such an actor, shared inboxes included, and the Following page, its conversations, a post's likes and boosts, and the owner's likes, boosts, replies, undos, unfollows, follower removals, and blocks work as before. Following such an actor again is refused when its id is longer than 500 bytes, and otherwise when its profile, fetched again, still has a longer identifier, as for any account. An actor whose id is longer than 500 bytes can send nothing new: its activities, a `Delete` of itself included, are refused with HTTP 400. The owner can remove such an actor by unfollowing it, removing it as a follower, or blocking it. Receipts are kept per actor and activity id (migration 0042), so an activity is a duplicate only when the same actor sent the same id before. A remote actor or object document is accepted only when the address that answered is its id: a document reached through a redirect from another address is refused, whatever id it gives. Remote HTML and links are sanitized before presentation. Frontend owner actions require authentication, owner capability, and CSRF validation.

Inbox checks that need neither the network nor the signer's key run first: Host, the signature fields and covered components, Digest or Content-Digest, and Date or signature creation time. A request that fails any of them is rejected before Bonumark fetches anything. A request from a cached actor whose cache entry is still fresh then goes straight to signature verification, asks no name server, and is never limited. A `Delete` of an account by itself, when the site has no row for that account, gets HTTP 202 and no lookup. Only a request whose actor must be fetched or refreshed reaches the inbox lookup limits:

- Lookups that fail, or whose request then does not authenticate, count against the client network (an IPv4 address, or the /64 network of an IPv6 address) and against the actor's host. Within any 10 minutes, one network may cause 10 such lookups and one actor host 30.
- An actor whose fetch failed is not fetched again for 10 minutes, whichever network names it.
- A lookup whose request authenticates stops counting, so ordinary federation from new actors is not limited.
- For an actor the site has a row for, a lookup that fails counts against that actor in place of its host, and the host's count doesn't stop it.

All lookups for one request take at most 5 seconds together, redirects included. Where the host disables PHP's `putenv` or `dns_get_record`, a name server that doesn't answer can make that longer. Two run at once for the whole site, and one for each host. A request that needs one while no place is free receives HTTP 503 with `Retry-After` at once, and federation servers send it again later. So a server that answers slowly doesn't hold up the site's other pages.

A request refused by the counts above receives HTTP 429, which federation servers retry later. The lookup records hold only salted hashes of the network, host, and actor, in `throttle_hits`, the table every rate limit shares. Each is removed once its 10 minutes have passed, as new hits are recorded.

Every authenticated activity, whatever its type, counts toward one inbound limit: 120 in 10 minutes from one actor, and 300 in 10 minutes and 20,000 a day from one network, whatever the actors, those Bonumark already knows included. `Create`, `Update`, and `Delete` are also limited to 30 of each type, and `Like`, `Announce`, and `Undo` to 120 of each, from one actor in 10 minutes. The network's limits are checked first, before the inbox fetches or stores anything: a request from a network past either receives HTTP 429 at once. An activity past a limit receives HTTP 429, which federation servers retry later. A request that does not authenticate, or an activity that stores no new receipt, such as a duplicate, gives its places back.

A remote reply's content may be at most 64 KiB, before cleaning and after: a `Create` or `Update` whose content is larger, as cleaning writes it, receives HTTP 413 and changes nothing. A reply's text is kept to 10,000 characters.

One network may add at most 1,000 new remote replies a day. Past that, a `Create` that would add a reply to one of the site's posts, or to a reply the site keeps, receives HTTP 429, which federation servers retry later, before the inbox fetches its actor. A `Create` that then adds no reply gives its place back. A reply to a reply that the site stored while the request was under way takes its place when it is stored, and past the limit receives HTTP 429 too. Updates and deletions of replies the site already keeps are not counted.

The notes of the accounts the owner follows, which the Following page shows, are held to a remote reply's size: at most 64 KiB of content, before cleaning and after. A `Create` or `Update` of such a note whose content is larger, as cleaning writes it, receives HTTP 413 and changes nothing, so an edited note keeps what it had. Its text is kept to 10,000 characters and its summary to 1,000. The same holds for a note Bonumark fetches when the owner likes, boosts, or replies to it: a larger one is refused, and the owner is told that the remote note is too large. A note's link is kept in at most 500 bytes, as an identifier is; a note whose link is longer is kept, and links to its id instead.

One account the owner follows may add at most 200 new notes a day, and one network at most 2,000, its followed accounts together. Past either, a `Create` of a new note receives HTTP 429, which federation servers retry later, before the inbox fetches its actor or stores anything. A `Create` that then caches no note gives its places back. A note from an account whose acceptance of the owner's follow Bonumark stored while the request was under way takes its places when it is stored, and past a limit receives HTTP 429 too. Updates and deletions of notes Bonumark already keeps are not counted, and neither is a reply to one of the site's posts, which counts toward the limit on new replies.

A cached note is used for 15 minutes, and then fetched again when the owner likes, boosts, or answers it. The server of a note that wasn't sent to the public may not give it out again. A like and an answer are then made by the cached copy, and a boost is not. The answer goes to the same people as one within the 15 minutes. A server that says the note is gone (HTTP 410) is believed. Where there is no copy to go by, Bonumark says why: the post is gone from its server (HTTP 410 or 404, or a `Delete` that came before), or it couldn't be read just now. A server answers 404 as well for a post that isn't for everyone when it doesn't show it, so there Bonumark says that it is one or the other. A note that answers something without an `https:` address, such as an `http:`, `tag:` or `urn:` one, which nothing Bonumark keeps is at, is kept without that link.

The inbox keeps a receipt of each activity it takes: its id, its type, the hash of its body, and who sent it. Of the activity itself, a receipt keeps only what Bonumark reads later. A follower's `Follow` keeps its id, its type, its actor, and the account it follows, which its `Accept` or `Reject` quotes, until a newer `Follow` from the same follower takes its place. A `Create` or `Update` that adds or changes a remote reply keeps its id, its type, its actor, the reply's id, which of the reply's `to`, `cc`, and `audience` address the public, which decides whether the reply is shown, its content warning, and the addresses and descriptions of up to eight pictures or other media. Of a reply not sent to the public it keeps two addresses at most, which say whom it was for. Every other receipt, whatever its type and including one the inbox ignores, keeps nothing more. The scheduled task ActivityPub inbox receipts removes receipts older than 30 days, except a follower's `Follow` and the `Create` or `Update` a remote reply is shown from. It also trims receipts that earlier versions stored whole down to what Bonumark keeps, at most 1,000 a run.

Each follower has at most one `Accept` or `Reject` waiting to be sent: the newest. An earlier response still waiting is marked superseded and is never sent, and returning to an earlier decision sends its response again.

### Remote actors

A remote actor is the one with exactly its id. The database takes ids that differ only in letter case, accents, or width for one and keeps one row for them, so an actor whose id is like that of one Bonumark has is refused with HTTP 409 before anything is fetched, and the owner can't follow it. Through v0.8.11 such an actor was written over the other. Where that happened, the row belongs to the one the owner follows, or, without one, to the one that follows the site, and holds that one's name, inboxes, and key again from its next activity on. A block counts for all ids that are alike.

The inbox fetches the profile of an actor that sends an activity and that Bonumark has no row for, and keeps it once the activity authenticates. One network may add at most 5,000 new actors a day. Past that, an activity from a new actor receives HTTP 429, which federation servers retry later, and its actor is neither fetched nor stored; actors Bonumark already knows are not counted, from any network. A new actor's place is given back when its request does not store it.

Of a profile, Bonumark keeps the actor's name, username, inboxes, and key, and of the rest only what it reads: the avatar the Following page shows, and whether the actor takes RFC 9421 signatures. The name and the username are cut to 255 and 190 bytes, at a character boundary. The key is kept as OpenSSL exports it, so text around it in the profile is not kept. All it keeps of a profile is at most 16 KiB: a profile whose kept parts are larger, such as one with a very long avatar address, is refused with HTTP 502. The stored profile of a deleted actor, and of one the owner blocked, by name or by domain, is cleared.

The scheduled task ActivityPub remote actors removes an actor nothing refers to, 30 days after it was last fetched. Nothing refers to an actor when it has no follower, Following, reply, interaction, the owner's interaction, cached object, reply target, block by name, or delivery waiting to be sent or failed, in any state and including their logs. A deleted actor keeps its row, so it stays deleted, and so does an actor blocked by name. A domain block holds by its domain, so the domain's actors are removed like any other. The task also trims profiles that earlier versions stored whole down to what Bonumark keeps, and brings each stored key and name to the same rules as a new actor's, a batch of rows at a time. A key whose form alone changes is the same key, so its actor is not fetched again. An actor whose name, inboxes, and key are still larger than 16 KiB, such as one whose key OpenSSL cannot read, loses its key, and is fetched again the next time it sends an activity. Each run makes at most 200 of each change, so a large table takes more than one run.

## Hosting requirements

ActivityPub requires:

- a canonical root-level HTTPS site URL;
- `/.well-known/webfinger` mapped at the domain root;
- PHP OpenSSL and a high-entropy installation security salt;
- PHP cURL and outbound HTTPS access;
- server cron or protected web cron for dependable delivery;
- writable Bonumark runtime paths reported by System Check;
- `_bonumark_stream` and private configuration blocked from public HTTP access;
- `Signature`, `Signature-Input`, `Digest`, `Content-Digest`, `Authorization`, `Host`, `Content-Type`, and `Content-Length` forwarded unchanged to PHP.

The shipped root `.htaccess` contains Apache routes. The example Nginx configuration in `docs/server/bonumark-stream-nginx.conf` contains the equivalent routes and explicit federation header forwarding. A subdirectory installation cannot provide standards-compliant domain-root WebFinger without hosting-level routing, so Bonumark reports it as unsupported for automatic ActivityPub enablement.

Do not give the web process ownership of package-managed application code. Only the documented runtime paths need web-process write access.

Before enabling ActivityPub:

1. Open **Admin → System → System Check** and resolve every ActivityPub requirement failure.
2. Confirm the canonical site URL is the permanent root-level HTTPS identity you intend to federate.
3. Confirm domain-root WebFinger reaches this Bonumark installation.
4. Configure dependable server cron or protected web cron.
5. Open **Admin → Settings → ActivityPub**, provision the signing key, review the key health result, and then enable ActivityPub.

Changing the canonical domain after federation begins is not an automatic migration. Do not move or retire the actor identity without a separate migration plan. The account at the new address is another one to every other server. What you want taken down or changed there, do before you change the address, and wait until it is sent. After the change, nothing here can take down or change what the old followers' servers hold, and new posts reach only those who follow the new address.

## Troubleshooting

Start with **Admin → System → System Check** and **Admin → Settings → ActivityPub**.

1. Confirm the canonical URL is HTTPS and has no path, query, fragment, or credentials.
2. Confirm domain-root WebFinger reaches Bonumark.
3. Confirm OpenSSL, cURL, the installation salt, and signing-key health pass.
4. Confirm a recent server-cron or protected web-cron run.
5. Review pause and delivery-suspension state.
6. Review queue consistency findings and dead deliveries before using safe retry, Retry All Failed, or permanent cancellation.
7. Confirm the reverse proxy forwards all signed and digest headers unchanged.
8. For `401` or `403`, check remote-key rotation, Host forwarding, signature coverage, and clock synchronization.
9. For `429`, leave the bounded `Retry-After` retry in place.
10. For `404` or `410`, review remote actor and relationship lifecycle state instead of deleting audit history manually.

## Interoperability status

Live publishing interoperability was accepted with Mastodon, GoToSocial, and Misskey.io for the behavior implemented through Stage 6. Stage 7 changes should be retested only where lifecycle behavior changed.

Misskey.io accepted a correctly formed Update delivery during acceptance testing but did not apply the changed Note text. No Bonumark payload defect was found, so this remains a documented Misskey limitation. Sharkey.world connection failures observed during testing were server or connection specific and were not treated as a Bonumark protocol defect.

NodeInfo is intentionally not implemented. Its common usage and user-count fields are designed around social-server deployments and could misrepresent Bonumark's single-owner publishing model or leak private participation data. WebFinger and ActivityPub actor discovery provide the interoperability Bonumark currently needs. A future NodeInfo implementation requires a concrete consumer need and a privacy-safe single-owner reporting contract.

## Deliberately unsupported

- NodeInfo;
- automatic domain migration;
- replacement actor identities after permanent retirement;
- multi-user federation;
- public federated timelines;
- algorithmic Following;
- followers-only or private federation;
- direct messages.
