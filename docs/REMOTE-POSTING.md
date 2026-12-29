# Remote Posting API

Bonumark Stream includes a disabled-by-default Remote Posting API for trusted external tools.

This feature is meant for site owners who want to connect Bonumark Stream to custom clients, automation systems, shortcuts, scripts, future apps, or ChatGPT Actions. The feature is platform-neutral.

## Current status in v0.8.11

Included now:

- Remote Posting API setting
- Scoped API token table
- Hashed token storage
- Token creation and revocation screen
- API authentication helper
- API audit log table
- API rate limits, kept in the table every rate limit shares
- API idempotency table
- `GET /api/v1/status`
- `GET /api/v1/stream/posts`
- `POST /api/v1/stream/posts`
- `stream:read` scope for read-only published Stream catalog access
- Paginated published Stream catalog with stable IDs, Markdown, optional HTML, terms, timestamps, and content hashes
- Draft creation by default
- Optional direct publishing
- Optional scheduled publishing through `scheduled_at`
- `stream:publish` scope
- Default remote status setting
- Optional publish confirmation requirement
- Admin edit URL returned after remote creation
- Public URL returned after remote publishing
- Full OpenAPI schema
- ChatGPT Actions setup documentation
- Client examples for PowerShell, curl, Python, GitHub Actions, Apple Shortcuts, Zapier, Make, IFTTT, and generic no-code tools
- Optional remote image uploads
- `media:upload` token scope
- `media:read` token scope, for media reference fields that name media library items the token did not upload
- `POST /api/v1/media` media endpoint
- `POST /api/v1/media/import` media URL import endpoint

Not included yet:

- Remote post update/delete endpoints

## Admin location

Go to:

```text
Admin → Settings → Remote Posting
```

The API is disabled by default. Create a token first, then enable the API only when you are ready to connect a trusted client.

Creating a token needs your current password, the one you sign in with, and so does saving settings that turn the API, direct publishing or remote image uploads on, or turn publish confirmation off. It is checked as for an email change, under the same limit on wrong passwords. Turning any of them off, the default status, the rate limit and revoking a token need no password.

## Recommended setup

The safest setup is:

```text
Enable Remote Posting API: On
Allow direct remote publishing: Off
Default remote post status: Draft
Require explicit publish confirmation: On
Token scopes: status:read, stream:draft
```

That setup lets external clients create drafts for review without publishing directly.

## Read-only integration setup

For archival, migration, search, feed, mobile, or knowledge-library clients that only need to retrieve content:

```text
Enable Remote Posting API: On
Token scopes: status:read, stream:read
```

The read token does not need draft, publish, or media-upload scopes.

## Direct publishing setup

To allow direct publishing:

```text
Enable Remote Posting API: On
Allow direct remote publishing: On
Default remote post status: Draft, Published, or request-level Scheduled
Require explicit publish confirmation: On
Token scopes: status:read, stream:draft, stream:publish
```

A token that publishes needs `stream:draft` as well as `stream:publish`: with only **Publish remotely**, every post is refused.

A request for `published` also needs confirmation when confirmation is required:

```json
{
  "content": "This post should publish now.",
  "status": "published",
  "confirm_publish": true,
  "client_request_id": "example-publish-001"
}
```

A request for `scheduled` needs a `scheduled_at` value in the site timezone, more than 60 seconds ahead. `publish_at` is also accepted. Existing clients that do not send `scheduled_at` keep the same draft/publish behavior.

```json
{
  "content": "This post should publish later.",
  "status": "scheduled",
  "scheduled_at": "2030-06-25T09:30",
  "client_request_id": "example-schedule-001"
}
```

## Token storage

Bonumark Stream only stores a token hash. The full token is shown once when it is created. A token with an expiration date works until the end of that day on the site's clock, and one whose date has passed is not made.

Store the token somewhere safe. If you lose it, revoke the old token and create a new one.

## Idempotency

Use an `Idempotency-Key` header, an `idempotency_key` field, or a unique `client_request_id` in the JSON body. This prevents accidental duplicate posts if a client retries the same request. If the same token reuses the same idempotency key for different request content, Bonumark Stream returns `409 idempotency_key_conflict`.

```text
Idempotency-Key: example-post-001
```

or:

```json
{
  "client_request_id": "example-post-001"
}
```

## Status endpoint

```text
GET /api/v1/status
```

Public request without a token. It does not report the version or any API setting:

```json
{
  "ok": true,
  "api": "bonumark-stream",
  "authenticated": false
}
```

Authenticated request:

```text
Authorization: Bearer YOUR_API_TOKEN_HERE
```

Authenticated response includes token metadata and scopes when the API is enabled and the token is valid.

## Stream posts endpoint

Read published Stream posts:

```text
GET /api/v1/stream/posts
```

Read scope:

```text
stream:read
```

Example:

```bash
curl -H "Authorization: Bearer YOUR_API_TOKEN_HERE" \
  "https://example.com/api/v1/stream/posts?status=published&per_page=100&page=1&orderby=id&order=asc"
```

Create a Stream post:

```text
POST /api/v1/stream/posts
```

Draft scope:

```text
stream:draft
```

Publish scope:

```text
stream:publish
```

Example draft request:

```json
{
  "content": "This is a remote draft created from a trusted client.",
  "status": "draft",
  "client_request_id": "example-draft-001"
}
```

Example published request:

```json
{
  "content": "This is a remote post published from a trusted client.",
  "status": "published",
  "confirm_publish": true,
  "client_request_id": "example-published-001"
}
```

## Remote image upload setup

To allow trusted clients to upload image media:

```text
Enable Remote Posting API: On
Allow remote image uploads: On
Token scopes: status:read, media:upload
```

Endpoint:

```text
POST /api/v1/media
```

Remote media upload is image-only in this pass: JPG, PNG, GIF, or WebP, by what is in the file and not by its name. Bonumark Stream uses the existing media upload validation and upload-size setting. The response includes a media URL and a ready-to-use Markdown image embed.

Example JSON request:

```json
{
  "filename": "example.png",
  "content_base64": "BASE64_IMAGE_CONTENT_HERE",
  "alt_text": "Example uploaded image",
  "caption": "Optional caption",
  "client_request_id": "example-media-001"
}
```

Example response:

```json
{
  "ok": true,
  "media": {
    "media_id": 42,
    "url": "https://example.com/media/2026/06/bms-5f0c3a9e81d24b7c6e19a0f3.png",
    "markdown": "![Example uploaded image](https://example.com/media/2026/06/bms-5f0c3a9e81d24b7c6e19a0f3.png)"
  }
}
```

This does not automatically create or update a post. Use the returned `markdown` value in a separate stream post request.

## Security notes

- The API is off by default.
- Tokens are created by the Admin only, with the Admin's current password.
- Changing your password and Sign out all other devices leave tokens working. After either, check the tokens listed here and revoke any you do not recognize.
- Tokens are stored as hashes.
- Tokens can be revoked.
- API activity is logged.
- Rate limiting is enforced. A request over the limit gets HTTP 429 with `Retry-After`.
- A token stores at most 1 GB of images in 24 hours, and two requests at most import images from other servers at the same moment; see [Rate limits](API.md#rate-limits).
- Direct publishing is disabled by default.
- Publish confirmation is required by default.
- Remote image upload and URL import are disabled by default.
- Remote media upload requires the `media:upload` token scope.
- Without the `media:read` scope, a token's media reference fields, `media_id`, `media_ids`, `media_url`, `media_urls`, and `media_items`, name only media it uploaded itself. An image in a post's text or a caption can still name any media library file by its `/media/` address or stored file name.

Do not publish real tokens in documentation, support tickets, GitHub issues, screenshots, or examples.

See `docs/API.md` for endpoint details, `docs/REMOTE-POSTING-CLIENTS.md` for client examples, and `docs/CHATGPT-ACTIONS.md` for ChatGPT Actions setup.
