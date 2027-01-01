# Bonumark Stream API

Bonumark Stream includes an optional API for trusted external clients. The API is disabled by default and must be enabled by the Admin under **Settings → Remote posting**.

This API is platform-neutral. It can be used by custom clients, automation tools, shortcuts, scripts, future apps, and ChatGPT Actions.

## Authentication

Authenticated endpoints use a bearer token:

```text
Authorization: Bearer YOUR_API_TOKEN_HERE
```

Tokens are created in the admin area under:

```text
Admin → Settings → Remote posting
```

Bonumark Stream stores only token hashes. The full token is shown once when created.

Each endpoint checks the token before it reads the request body. A request without a token, or with one that matches no active token, gets `401` whatever its body holds, and a token without the scope the endpoint always needs gets `403` before its body is read: `stream:draft` to create a post, `media:upload` to upload or import media. The scopes a post's body asks for, such as `stream:publish` for a published post, are checked once the body has been read.

## Scopes

| Scope | Purpose |
| --- | --- |
| `status:read` | Allows authenticated API status checks. |
| `stream:read` | Allows reading published Stream posts. |
| `stream:draft` | Allows remote stream post creation as drafts. |
| `stream:publish` | Allows remote stream post publishing when direct publishing is enabled. |
| `media:upload` | Allows remote image uploads when remote media uploads are enabled. |
| `media:read` | Allows a post's media reference fields, `media_id`, `media_ids`, `media_url`, `media_urls`, and `media_items`, to name any media library item. Without it, those fields name only media the token uploaded itself. An image in `content` or in a caption can name any library file by its `/media/` address or stored file name, with or without this scope. |

## Admin controls

Remote posting has these Admin settings:

| Setting | Default | Purpose |
| --- | --- | --- |
| Enable the Remote API | Off | Master switch for authenticated API requests. |
| Allow direct remote publishing | Off | Allows API clients to create published and scheduled posts when they also have the publish scope. While it is off, a request to publish or schedule a post gets `403 remote_publish_disabled` and creates no post. |
| Default remote post status | Draft | Used when a client does not send a `status` field. |
| Require explicit publish confirmation | On | Requires `confirm_publish: true` or `confirmation: "publish"` for published requests. |
| API rate limit per token per minute | 60 | Limits accidental loops and abuse: the requests a token may send to each endpoint in a minute, from 5 to 600. See [Rate limits](#rate-limits). |
| Allow remote image uploads | Off | Allows tokens with `media:upload` to upload image files through the API. |

## Rate limits

The rate limit set in Remote Posting counts each endpoint on its own: `/api/v1/status`, `/api/v1/stream/posts`, `/api/v1/media` and `/api/v1/media/import`. An endpoint counts once however its address is spelled, such as `/api/v1/status`, `/api/v1/status/` or `/api/v1/status.php`, and a `GET` and a `POST` to `/api/v1/stream/posts` count together. Two counts apply, each over the last minute:

- The client address counts the requests that fail authentication: those without a token, and those with a token that matches no active token. A request with a token is checked against its address first. Once the address has as many failures on the endpoint as the limit, the request gets `429 rate_limited`, whether its token is valid or not.
- The token counts each request that authenticates with it, whatever the answer, including one this limit refuses. Once the token has sent as many requests to the endpoint as the limit, its next request there gets `429 rate_limited`.

A request without a token is never refused with `429`, and a request to `/api/v1/status` without a token is not counted. See [Error responses](#error-responses) for the `Retry-After` header.

Images have two limits of their own:

- **A day.** A token stores at most 1 GB of images in any 24 hours, the smaller sizes the site makes of them included: through `POST /api/v1/media`, `POST /api/v1/media/import` and the uploads and imports of a post. A request that would go past it gets `429 media_daily_limit` and stores nothing. `Retry-After` is the time until enough of what the token stored is a day old. An image deleted for good in Media no longer counts. The limit is checked before an image is stored, so the last ones, with their smaller sizes, can bring it a little past 1 GB.
- **Imports.** The images one request imports from other servers have 20 seconds to arrive, all together, redirects included. Two requests can import at the same moment. The next one gets `429 media_import_busy`, before it has done anything: send it again, with the same idempotency key, after the seconds in `Retry-After`.

## Audit log

Remote Posting's **Recent API activity** lists the latest entries of the API audit log. A request is recorded only when its token matches an active token, under that token: a request without a token, with a token that matches none, or sent while the API is disabled adds nothing to the log. A request refused for its token's scopes is recorded as `scope_denied`, and one refused by its token's rate limit as `rate_limited`. A status check with a token, `GET /api/v1/status`, is recorded as `status_check` once its answer is built. Once its token has been checked, any other failure of a request to `/api/v1/status`, `/api/v1/stream/posts`, `/api/v1/media` or `/api/v1/media/import` is recorded with its HTTP status and error code, `500 server_error` included: a status check as `status_check_error`; a read, `GET /api/v1/stream/posts`, as `stream_read_error`; a post, `POST /api/v1/stream/posts`, as `remote_draft_error`, `remote_publish_error` or `remote_schedule_error`, by the status it asked for; a media upload as `remote_media_error`; and a media import as `remote_media_import_error`. Creating and revoking a token in Admin are recorded too. An entry keeps the address the request was sent to, up to 255 characters, with `?` in place of bytes that are no text. A repeat of a post request that gets its stored answer (see [Idempotency](#idempotency)) is recorded as `idempotency_replay`, with the stored answer's status, and is shown as a success or a failure as that answer was: a stored `500 server_error` is a failure. Each new entry removes up to 100 entries older than 90 days, the oldest first; nothing else removes them. While no entry is recorded, as while the API is off or no client uses it, older entries stay, and Recent API activity still lists the latest of them.

## Idempotency

`POST /api/v1/stream/posts` supports idempotency to prevent duplicate posts when a client retries a request.

Preferred header:

```text
Idempotency-Key: unique-client-request-id
```

Payload alternatives:

```json
{
  "idempotency_key": "unique-client-request-id"
}
```

or:

```json
{
  "client_request_id": "unique-client-request-id"
}
```

If the same token repeats the same request with the same key, Bonumark Stream returns the stored response instead of creating a duplicate post. If the same key is reused for different request content, the API returns `409 idempotency_key_conflict`.

The header is used when it is sent; otherwise `idempotency_key`, then `client_request_id`, then `request_id`. A key keeps only its ASCII letters, digits, `.`, `_`, `:` and `-`, up to the first 120 of them, and letter case is ignored: `order/1`, `order1` and `ORDER1` are one key. A key with none of those characters, such as one written only in other scripts, leaves the request without idempotency. A repeat must be the same request: the same body, sent to the address spelled the same way. A repeat sent to `/api/v1/stream/posts/` with a key first used at `/api/v1/stream/posts` gets `409 idempotency_key_conflict`.

While the first request with a key is still creating its post, a repeat of it gets `409 idempotency_key_processing`; send it again once the first request has answered to get the stored response. A key's record is kept for 24 hours after it is recorded. An answered key's record can be kept longer: until it is cleared, the key still gets its stored response, or `409 idempotency_key_conflict` for other content. If the first request ended without answering, for example because PHP stopped it at its time or memory limit, its key stays `processing` for those 24 hours; after that, a request with the key is taken as a new request. Requests sent at the same moment with one key create one post. A request that fails before saving its post begins, such as one refused with `422` or one that ends with a `500` while its media is stored, does not keep its key and stores no media, so the same request can be sent again. A request that fails once saving its post has begun, such as one that ends with `500 server_error` because of a database error while the post was saved, keeps its key with that answer: its post may have been saved, with the media the request stored, so the same request sent again with the key gets the same answer and never creates a second post. Look for the post, in Admin or with `GET /api/v1/stream/posts`, before sending the request again with a new key.

## Status endpoint

```text
GET /api/v1/status
```

This endpoint can be requested without a token. Without a token it confirms only that the site runs the Bonumark Stream API. It does not report the version or any API setting. When the API is enabled and the request includes a valid bearer token with the `status:read` scope, the response adds the version, API settings, capabilities, endpoints, and token metadata.

A request with a bearer token gets that full response or an error, never the short one: `401 invalid_bearer_token` for a token that matches no active token, `403 missing_scope` for one without `status:read`, `403 remote_posting_disabled` while the API is disabled, and `429 rate_limited` past the [rate limit](#rate-limits). Only a request without a bearer token gets the short response, whether the API is enabled or not. An `Authorization` header with another scheme, such as `Basic`, counts as no token.

### Unauthenticated response

```json
{
  "ok": true,
  "api": "bonumark-stream",
  "authenticated": false
}
```

### Authenticated response

```json
{
  "ok": true,
  "api": "bonumark-stream",
  "version": "0.8.13",
  "remote_posting_enabled": true,
  "authenticated": true,
  "direct_publish_enabled": true,
  "default_status": "draft",
  "publish_confirmation_required": true,
  "remote_media_upload_enabled": false,
  "capabilities": {
    "stream_read": true,
    "stream_read_scope": "stream:read",
    "stream_read_visibility": "published_only",
    "stream_read_max_per_page": 100
  },
  "idempotency": {
    "supported": true,
    "header": "Idempotency-Key",
    "payload_fields": ["idempotency_key", "client_request_id"]
  },
  "endpoints": {
    "status": "https://example.com/api/v1/status",
    "stream_posts": "https://example.com/api/v1/stream/posts",
    "media": "https://example.com/api/v1/media",
    "media_import": "https://example.com/api/v1/media/import"
  },
  "token": {
    "id": 1,
    "name": "Example Client",
    "scopes": ["status:read", "stream:read", "stream:draft", "stream:publish", "media:upload"],
    "expires_at": ""
  }
}
```

`capabilities` describes reading Stream posts: `stream_read` is `true`, since the site serves [`GET /api/v1/stream/posts`](#read-stream-posts); `stream_read_scope` names the scope that endpoint needs; `stream_read_visibility` is `published_only`, since it returns published posts only; and `stream_read_max_per_page` is the largest `per_page` it accepts.

## Read Stream posts

`GET /api/v1/stream/posts` retrieves published Stream posts for authorized third-party clients. It requires a bearer token with the `stream:read` scope. The endpoint is general-purpose and can support archival tools, migrations, search systems, feed clients, mobile applications, and other integrations.

By default it returns published posts ordered by ascending database ID. Supported query parameters are:

- `status`: `published` only (default `published`)
- `page`: catalog page, starting at `1`
- `per_page`: `1` through `100`
- `orderby`: `id`, `created_at`, `updated_at`, or `published_at`
- `order`: `asc` or `desc`
- `modified_after`: a date or ISO-8601 timestamp, in UTC unless it says otherwise. A `modified_at` this API gave works as it is, such as `modified_after=2026-12-29T01:01:21+00:00`: an address turns the `+` into a space, and it is read as the `+` it was. `%2B`, or `Z` for `+00:00`, works too
- `include_html`: `1` to include rendered HTML alongside Markdown
- `id`: retrieve one Stream post by stable database ID

Example catalog request:

```bash
curl -H "Authorization: Bearer YOUR_API_TOKEN_HERE" \
  "https://example.com/api/v1/stream/posts?status=published&per_page=100&page=1&orderby=id&order=asc&include_html=1"
```

`title` is the title of the post's own page, without the site's name: its search title, or the one the site makes from its text, or, for a photo without words, from its day, up to 65 characters. The Internal title, which a request that creates a post sends as `title`, is the owner's: no page, feed or search shows it, and the read API doesn't give it. `content.markdown` is the post's text as it was sent.

The catalog response includes `posts`, `pagination`, and normalized filters. Each published post includes its stable ID, title, slug, status, permalink, description, category, tags, Markdown content, optional rendered HTML, content hash where the site has a usable `security_salt` (see below), pin state, timestamps, and public metadata. The response also sends `X-Bonumark-Total` and `X-Bonumark-Total-Pages` headers.
A category and each tag have an `id`, a `name` and a `slug`. The `name` tells two tags apart. The `slug` keeps the name's Latin letters and digits, with a number after it when another name has the same one: `C++` is `c`, and `C#` then `c-2`. For a name without a Latin letter or digit, it is made from the name.
Local Places data is reduced to the public location labels selected for the post: `metadata.location` holds the display `mode` and the `primary` and `secondary` labels the post shows. Saved place IDs, coordinates, the place's category, and undisplayed location components are not returned.

`content_hash` changes whenever the post's Markdown body or its front matter changes, so a client can keep it and compare it with the next value it reads to find posts that changed. It is an HMAC-SHA-256, in hexadecimal, of the hash the site stores for the post, keyed with a key made from the site's `security_salt`: compare it only with an earlier `content_hash` from the same site. Every value changes when `security_salt` changes. `content_hash` says nothing else about the post. A `security_salt` that is empty, still the placeholder from `config.sample.php`, or shorter than 32 characters makes no key, so the read API leaves `content_hash` out of each post; Admin → System → System Check warns about such a salt and says how to set one.

Example single-post request:

```bash
curl -H "Authorization: Bearer YOUR_API_TOKEN_HERE" \
  "https://example.com/api/v1/stream/posts?id=42&include_html=1"
```

### A single post's answer

A real answer for a pinned post with a category, a tag, two photos, a place and a link card, read with `include_html=1`:

```json
{
    "ok": true,
    "post": {
        "id": 6,
        "type": "stream",
        "title": "Tomatoes are ripe at the garden",
        "slug": "tomatoes-are-ripe-at-the-garden",
        "status": "published",
        "permalink": "https://example.com/stream/tomatoes-are-ripe-at-the-garden/",
        "description": "Tomatoes are ripe at the garden.",
        "category": {
            "id": 3,
            "name": "Garden",
            "slug": "garden"
        },
        "tags": [
            {
                "id": 4,
                "name": "Tomatoes",
                "slug": "tomatoes"
            }
        ],
        "content": {
            "markdown": "Tomatoes are ripe at the [garden](https://example.com/garden).",
            "html": "<p>Tomatoes are ripe at the <a href=\"https://example.com/garden\">garden</a>.</p>"
        },
        "content_hash": "7a807c29544f39896281ce4328874b3a549eee5c6ffac84b79ae0d9db594b58a",
        "is_pinned": true,
        "pinned_at": "2027-01-01T12:30:00+00:00",
        "published_at": "2027-01-01T12:21:13+00:00",
        "modified_at": "2027-01-01T12:21:13+00:00",
        "created_at": "2027-01-01T12:21:13+00:00",
        "metadata": {
            "date_published": "2027-01-01",
            "stream_created_at": "2027-01-01 12:21:13",
            "seo_title": "Tomatoes are ripe at the garden",
            "robots": "",
            "featured_media": "media/2027/01/bms-b4c9f465e0fa851c86652385.png",
            "media_gallery": [
                "media/2027/01/bms-b4c9f465e0fa851c86652385.png",
                "media/2027/01/bms-faeae38650e3dd8a4ad3bc65.png"
            ],
            "link_preview_url": "https://example.com/garden",
            "link_preview_title": "Community Garden",
            "link_preview_description": "Beds, tools and open days.",
            "link_preview_image": "",
            "link_preview_site_name": "Example Garden",
            "location": {
                "mode": "city",
                "primary": "Springfield",
                "secondary": "Ohio"
            }
        }
    }
}
```

### A page of the list

A real answer to `per_page=1&page=2`, without `include_html`, so `content` has no `html`. The post has no place, so `metadata` has no `location`:

```json
{
    "ok": true,
    "posts": [
        {
            "id": 2,
            "type": "stream",
            "title": "one inside two A second list: 3",
            "slug": "one-inside-two-a-second-list-3",
            "status": "published",
            "permalink": "https://example.com/stream/one-inside-two-a-second-list-3/",
            "description": "one inside two A second list: 3. three 4. four",
            "category": {
                "id": 1,
                "name": "Stream",
                "slug": "stream"
            },
            "tags": [],
            "content": {
                "markdown": "- one\n  - inside\n- two\n\nA second list:\n\n3. three\n4. four"
            },
            "content_hash": "43687376f792050201baa153f5b6f9de456fbba24d41f1fe216125b8ee8feaa3",
            "is_pinned": false,
            "pinned_at": "",
            "published_at": "2027-01-01T12:14:37+00:00",
            "modified_at": "2027-01-01T12:14:37+00:00",
            "created_at": "2027-01-01T12:14:37+00:00",
            "metadata": {
                "date_published": "2027-01-01",
                "stream_created_at": "2027-01-01 12:14:37",
                "seo_title": "one inside two A second list: 3",
                "robots": "",
                "featured_media": "",
                "media_gallery": [],
                "link_preview_url": "",
                "link_preview_title": "",
                "link_preview_description": "",
                "link_preview_image": "",
                "link_preview_site_name": ""
            }
        }
    ],
    "pagination": {
        "page": 2,
        "per_page": 1,
        "returned": 1,
        "total": 5,
        "total_pages": 5
    },
    "filters": {
        "status": "published",
        "orderby": "id",
        "order": "asc",
        "modified_after": "",
        "include_html": false
    }
}
```

### Every field

The answer has `ok`, and `post` for a single post, or `posts`, `pagination` and `filters` for the list.

| Field | What it holds |
| --- | --- |
| `id` | The post's database ID. It doesn't change. |
| `type` | `stream`. |
| `title` | The title of the post's own page, without the site's name. |
| `slug` | The last part of the post's address. |
| `status` | `published`. |
| `permalink` | The post's full address. |
| `description` | The post's description. |
| `category` | `id`, `name` and `slug`. A post with no category has `id` 0 and the name `Stream`. |
| `tags` | A list, each with `id`, `name` and `slug`. |
| `content.markdown` | The post's text as Markdown. |
| `content.html` | The text as the site renders it. Only with `include_html=1`. |
| `content_hash` | Changes when the post's text or front matter changes. Left out on a site without a usable security salt. |
| `is_pinned`, `pinned_at` | Whether the post is pinned, and since when. `pinned_at` is empty when it isn't. |
| `published_at`, `modified_at`, `created_at` | Times in UTC. |
| `metadata.date_published` | The post's date, `YYYY-MM-DD`. |
| `metadata.stream_created_at` | The time that places the post in the Stream, as the database stores it, without a time zone. |
| `metadata.seo_title` | The search title. |
| `metadata.robots` | The indexing setting, empty for the site's own. |
| `metadata.featured_media` | The first photo's address under the site, or empty. |
| `metadata.media_gallery` | The photos' addresses, the first one included. |
| `metadata.link_preview_url`, `_title`, `_description`, `_image`, `_site_name` | The link card, empty where there is none. |
| `metadata.location` | `mode` (`exact`, `area` or `city`), `primary` and `secondary`, as the post shows them. Left out when the post shows no place. |
| `pagination` | `page`, `per_page`, `returned`, `total` and `total_pages`. The `X-Bonumark-Total` and `X-Bonumark-Total-Pages` headers repeat the last two. |
| `filters` | `status`, `orderby`, `order`, `modified_after` (empty when not given) and `include_html`, as the request was understood. |

## Create stream post

```text
POST /api/v1/stream/posts
```

Required scopes:

| Request type | Required scopes |
| --- | --- |
| Draft post | `stream:draft` |
| Published post | `stream:draft`, `stream:publish` |
| Scheduled post | `stream:draft`, `stream:publish` |
| Post with `media_upload`, `media_uploads`, or a URL import (`media_import`, `media_imports`, `media_import_url`, `image_url`, or `remote_image_url`) | Post scopes above plus `media:upload` |
| Post whose `media_id`, `media_ids`, `media_url`, `media_urls`, or `media_items` names library media the token did not upload | Post scopes above plus `media:read` |

An image in `content`, or in the `caption` of embedded media shown inline, names a media library file by its `/media/` address or by the file name the library keeps it under, such as the `url` or `filename` a media response gives. It can name any file of the library this way, whoever uploaded it, with or without `media:read`. A caption joins the post's Markdown after its media, so it is read as content is, and so is the caption a referenced item was stored with. A request whose content or caption has an image whose file name is the name a library file was uploaded with is refused with `media_name_not_allowed`, and nothing is saved, wherever the image's address points: with a library file uploaded as `harbor.jpg`, `https://cdn.example.net/photos/harbor.jpg` is refused too. An image whose address and file name name no library file, such as most images on another site, is kept as written.

Each post the API creates holds `remote_api: "1"` in its front matter. Wherever such a post is shown, on its page, on the Stream, in feeds, in posts sent to ActivityPub followers, in the `html` field of `GET /api/v1/stream/posts`, and in the editor's Visual and Preview panes, its images find a library file only by its `/media/` address or by the name the library keeps it under, for as long as the post exists. A file uploaded later never shows in it, whatever name it was uploaded with: an image that named no library file when the post was sent shows as written. Saving the post in Admin, Quick edit, exports and imports keep the mark. A post the API created before the mark existed does not hold it.

### Create draft request

```json
{
  "content": "This is a draft created from a trusted external client.",
  "status": "draft",
  "client_request_id": "example-draft-001"
}
```

### Create published request

Direct publishing only works when all of these are true:

- The Remote API is enabled.
- Direct remote publishing is enabled by the Admin.
- The token has `stream:draft` and `stream:publish` scopes.
- If confirmation is required, the request includes `confirm_publish: true` or `confirmation: "publish"`.

```json
{
  "content": "This is a published post created from a trusted external client.",
  "status": "published",
  "confirm_publish": true,
  "client_request_id": "example-published-001"
}
```

### Create scheduled request

Scheduled publishing only works when all of these are true:

- The Remote API is enabled.
- Direct remote publishing is enabled by the Admin.
- The token has `stream:draft` and `stream:publish` scopes.
- The request includes a `scheduled_at` value in the site timezone, more than 60 seconds ahead.

```json
{
  "content": "This post will publish later from a trusted external client.",
  "status": "scheduled",
  "scheduled_at": "2030-06-25T09:30",
  "client_request_id": "example-scheduled-001"
}
```

If `scheduled_at` is present and `status` is omitted, Bonumark treats the request as scheduled. `publish_at` is accepted as an alias.

### Create a post with existing media embedded

```json
{
  "content": "Testing a remote post with existing media.",
  "status": "draft",
  "media_ids": [42],
  "media_position": "after",
  "client_request_id": "example-embed-existing-001"
}
```

### Create a structured photo gallery

Use `media_display: "gallery"` with one to four existing, uploaded, or imported image items. Gallery media is stored as ordered post metadata instead of being inserted into the Markdown body.

```json
{
  "content": "Four photos from today.",
  "status": "draft",
  "media_ids": [42, 43, 44, 45],
  "media_display": "gallery",
  "client_request_id": "example-gallery-001"
}
```

The first gallery image becomes `featured_media` for social metadata and backward compatibility. Non-image media is rejected in gallery mode. A gallery shows the alt text and caption the media library has for a picture. So for one named by its ID or address, an `alt_text` or `caption` sent in `media_items` is not used, and the answer gives the library's words. An image the request uploads or imports is stored with the words sent for it, and shows those. Existing clients keep the current inline behavior when `media_display` is omitted.

### Create a post and upload image media in the same request

```json
{
  "content": "Testing a remote post with uploaded media.",
  "status": "draft",
  "media_uploads": [
    {
      "filename": "example.png",
      "content_base64": "BASE64_IMAGE_CONTENT_HERE",
      "alt_text": "Example uploaded image",
      "caption": "Optional caption"
    }
  ],
  "media_position": "after",
  "client_request_id": "example-embed-upload-001"
}
```

Optional fields:

```json
{
  "title": "Optional admin title",
  "slug": "optional-slug",
  "description": "Optional description",
  "seo_title": "Optional SEO title",
  "robots": "noindex",
  "date": "2026-06-10",
  "scheduled_at": "2030-06-25T09:30",
  "media_id": 42,
  "media_url": "https://example.com/media/2026/06/bms-5f0c3a9e81d24b7c6e19a0f3.png",
  "media_ids": [42, 43],
  "media_urls": ["https://example.com/media/2026/06/bms-5f0c3a9e81d24b7c6e19a0f3.png"],
  "media_items": [
    {
      "media_id": 42,
      "alt_text": "Override alt text",
      "caption": "Optional caption"
    }
  ],
  "media_upload": {
    "filename": "example.png",
    "content_base64": "BASE64_IMAGE_CONTENT_HERE",
    "alt_text": "Example uploaded image"
  },
  "media_import_url": "https://example.com/image.jpg",
  "media_imports": [
    {
      "image_url": "https://example.com/image.jpg",
      "alt_text": "Imported image alt text",
      "caption": "Optional caption"
    }
  ],
  "media_position": "before",
  "media_display": "gallery"
}
```

Notes:

- **Each field has one kind,** as `docs/openapi/bonumark-stream-api.json` gives it: text, a whole number from 1 up for a media ID, `true` or `false`, an object, or a list of one of these. A field of another kind, such as a list for `content`, `17` or `["17"]` for `media_ids`, or the text `"17"` for `media_id`, is refused with `invalid_field`, whose message names the field, such as `media_ids[0]`. It is never made into text or a number. A field that is `null`, or an empty text where none is taken, counts as not sent. A field the API doesn't know, such as `tags`, is ignored.
- `content` may also be sent as `body` or `body_markdown`.
- `date` is a day of the calendar, written `YYYY-MM-DD`, up to today; tomorrow is taken too, for a client ahead of the site's clock. Any other is refused with `invalid_date`. The site keeps it with the post, and the read API gives it as `metadata.date_published`. It doesn't change when the post goes out, or the date its page, the Stream and the feeds show: that is when it was sent. A scheduled post gets the day it goes out.
- Posts may be text-only, media-only, or text with embedded media.
- Embedded media is appended after the content by default. Use `media_position: "before"` to place embedded media first.
- `media_display` defaults to `inline`. Use `gallery` to store one to four image items as an ordered photo gallery without inserting them into the Markdown body.
- A post embeds at most four media items, inline as in a gallery, counting every reference, upload, and import together. A post with more is refused with `media_limit`, or `media_gallery_limit` in a gallery.
- The whole post is checked before any media it uploads or imports is stored: its media, its content and length, and its schedule. A refused post stores no media. If the post fails before it is saved, after its media was stored, the media is removed. An error on the site while the post is being saved keeps the media, since the post may have been saved.
- An entry of `media_imports` may also be the image's address alone, as text.
- A library item that is no image, named by its ID or address, shows as **Admin → Media** writes it: a link, which the page makes a player of for a video or a sound. Its `markdown` is that link, with the `alt_text` sent for it, or its own, as the words.
- Gallery mode accepts images only. The first gallery image also becomes `featured_media` for existing themes, feeds, and social metadata.
- Content plus embedded media must be 5,000 characters or fewer.
- Referenced media URLs must point to existing Bonumark media library items.
- Without `media:read`, the reference fields, `media_id`, `media_ids`, `media_url`, `media_urls`, and `media_items`, name only media the token uploaded itself: through `POST /api/v1/media`, `POST /api/v1/media/import`, or a post's own uploads and imports. Any other item, by its ID or its address, is refused with `media_reference_not_found`, as an item that does not exist is. Media uploaded in Admin, and media a token stored with v0.8.7 or earlier, can be referenced only with `media:read`. The rule is for the reference fields only: an image in `content` or in a caption can name any library file by its `/media/` address or stored file name, whoever uploaded it.
- One-step uploads and URL imports inside `POST /api/v1/stream/posts` only work when remote media uploads are enabled and the token also has the `media:upload` scope.
- URL imports accept public HTTP/HTTPS image URLs only. Bonumark rejects local, private, reserved, unsafe, non-image, oversized, or unsupported remote files.
- Known fake 1x1 placeholder uploads are rejected with `placeholder_media_rejected`.
- In the Markdown the API writes for an embedded image, a `[` or `]` in the alt text is written as `(` or `)`, and a code mark (`` ` ``) as an apostrophe, so the image shows: alt text `Chart [2024]` is written `![Chart (2024)](https://example.com/media/2026/01/chart.png)`. The media item keeps its alt text as sent.
- Slugs are normalized and made unique if needed. One so long that a number doesn't fit after it is cut to 180 letters first.
- A request always creates a new post and never changes one that exists. When the slug, the one asked for or the one made from the text, is taken, the post gets the next free slug, such as `my-post-2`, also when another post takes the slug while the request is saved.
- `title`, `description`, `seo_title`, and `robots` are each kept on one line: a line break, vertical tab, form feed, or line or paragraph separator (U+0085, U+2028, U+2029) in them is stored as a space.
- `scheduled_at` and `publish_at` take a date and time in the site timezone, written `YYYY-MM-DDTHH:MM` or `YYYY-MM-DD HH:MM` with optional seconds, and are stored internally as UTC. A time with `Z` or a UTC offset, one the calendar doesn't have, such as February 30, or one not more than 60 seconds ahead, is refused with `invalid_scheduled_at`. With the status `draft` or `published`, either field is refused with `invalid_field`: the post would not wait for that time.

### Draft response

```json
{
  "ok": true,
  "post": {
    "post_id": 123,
    "status": "draft",
    "slug": "trusted-external-client-draft",
    "title": "Trusted External Client Draft",
    "filename": "trusted-external-client-draft.md",
    "edit_url": "https://example.com/admin/edit.php?type=draft&file=trusted-external-client-draft.md",
    "public_url": null,
    "scheduled_at": null,
    "scheduled_for": null,
    "embedded_media": [
      {
        "media_id": 42,
        "url": "https://example.com/media/2026/06/bms-5f0c3a9e81d24b7c6e19a0f3.png",
        "public_path": "media/2026/06/bms-5f0c3a9e81d24b7c6e19a0f3.png",
        "filename": "bms-5f0c3a9e81d24b7c6e19a0f3.png",
        "original_filename": "example.png",
        "mime_type": "image/png",
        "file_size": 12345,
        "width": 1200,
        "height": 800,
        "alt_text": "Example uploaded image",
        "caption": "Optional caption",
        "privacy_status": "cleaned",
        "privacy_label": "Metadata removed",
        "privacy_note": "Filename randomized and image metadata removed by re-encoding on this server.",
        "markdown": "![Example uploaded image](https://example.com/media/2026/06/bms-5f0c3a9e81d24b7c6e19a0f3.png)",
        "edit_url": "https://example.com/admin/media-edit.php?id=42",
        "source": "uploaded"
      }
    ],
    "media_display": "inline",
    "media_gallery": [],
    "media_position": "after"
  }
}
```

### Published response

```json
{
  "ok": true,
  "post": {
    "post_id": 124,
    "status": "published",
    "slug": "trusted-external-client-post",
    "title": "Trusted External Client Post",
    "filename": "trusted-external-client-post.md",
    "edit_url": "https://example.com/admin/edit.php?type=published&file=trusted-external-client-post.md",
    "public_url": "https://example.com/stream/trusted-external-client-post/",
    "scheduled_at": null,
    "scheduled_for": null,
    "embedded_media": [],
    "media_display": "inline",
    "media_gallery": [],
    "media_position": "after"
  }
}
```

Each item in `embedded_media` has the fields of a [media response](#media-response), plus `source`: `library` for an item the post references, `uploaded` for one it uploads, and `imported` for one it imports by URL, which also has `source_url`. `scheduled_at` and `scheduled_for` are `null` unless the post is scheduled; then `scheduled_at` is its time in UTC and `scheduled_for` the same time written in the site timezone.

## Upload image media

```text
POST /api/v1/media
```

Required scope:

```text
media:upload
```

Remote media uploads only work when all of these are true:

- The Remote API is enabled.
- Remote image uploads are enabled by the Admin.
- The token has the `media:upload` scope.
- The uploaded file passes the existing Bonumark media validation rules.
- The uploaded file is a JPG, PNG, GIF, or WebP image. What is in the file decides, not its name: a WebP named `photo.jpg`, or a photo named `IMG_4021`, is taken, and stored with its own ending. Other media can be added only in Admin.
- The file fits the server: at most the site's own limit under **Admin → Settings → Writing**, and for a multipart form PHP's `upload_max_filesize` and `post_max_size`, which are 2 MB and 8 MB unless the host raised them. The answer names the size it takes. PHP's two limits don't apply to a JSON upload.
- The file's name is UTF-8 text of at most 255 characters.
- The image fits the memory the server has to process it: its width × height × 8 bytes is no more than the memory PHP has left. A larger one is refused with `media_upload_invalid` and a message that names the size to resize it to. See `docs/MEDIA-PRIVACY.md`.

Multipart form request fields:

| Field | Required | Purpose |
| --- | --- | --- |
| `media_file` | Yes | Image file upload. The field may also be named `file`, `media`, or `image`. A request without a file is refused with `media_file_required`. |
| `alt_text` | No | Alt text or description. |
| `caption` | No | Optional caption. |
| `client_request_id` | No | Request ID, stored with the request's audit log entry, up to 80 characters. Recent API activity does not show it. |

JSON base64 request:

```json
{
  "filename": "example.png",
  "content_base64": "BASE64_IMAGE_CONTENT_HERE",
  "alt_text": "Example uploaded image",
  "caption": "Optional caption",
  "client_request_id": "example-media-001"
}
```

Data URLs are also accepted in `content_base64`.

### Media response

```json
{
  "ok": true,
  "media": {
    "media_id": 42,
    "url": "https://example.com/media/2026/06/bms-5f0c3a9e81d24b7c6e19a0f3.png",
    "public_path": "media/2026/06/bms-5f0c3a9e81d24b7c6e19a0f3.png",
    "filename": "bms-5f0c3a9e81d24b7c6e19a0f3.png",
    "original_filename": "example.png",
    "mime_type": "image/png",
    "file_size": 12345,
    "width": 1200,
    "height": 800,
    "alt_text": "Example uploaded image",
    "caption": "Optional caption",
    "privacy_status": "cleaned",
    "privacy_label": "Metadata removed",
    "privacy_note": "Filename randomized and image metadata removed by re-encoding on this server.",
    "markdown": "![Example uploaded image](https://example.com/media/2026/06/bms-5f0c3a9e81d24b7c6e19a0f3.png)",
    "edit_url": "https://example.com/admin/media-edit.php?id=42"
  }
}
```

The library stores each upload under a new random name, such as `bms-5f0c3a9e81d24b7c6e19a0f3.png`: `filename`, `url`, and `public_path` use it, and `original_filename` keeps the name it was uploaded with. The owner's posts find a file the API stored only by its `url` or `filename`, never by the name it was uploaded with, so an upload never takes the place of a library file the owner's posts name that way. `privacy_status`, `privacy_label`, and `privacy_note` say whether its metadata was removed; see `docs/MEDIA-PRIVACY.md`.

Uploaded media can still be used in a second request. Clients can also upload media or import media by URL and embed it in a stream post in the same `POST /api/v1/stream/posts` request.

## Import image media by URL

```text
POST /api/v1/media/import
```

Required scope:

```text
media:upload
```

Remote media imports only work when all of these are true:

- The Remote API is enabled.
- Remote image uploads are enabled by the Admin.
- The token has the `media:upload` scope.
- The URL is public HTTP or HTTPS on port 80 or 443.
- The URL resolves only to public IP addresses.
- The downloaded file passes Bonumark media validation.
- The downloaded file is a JPG, PNG, GIF, or WebP image, whatever its address ends in or the server calls it.
- The image arrives within 20 seconds, redirects included; see [Rate limits](#rate-limits).

Request:

```json
{
  "image_url": "https://example.com/image.jpg",
  "alt_text": "Imported image alt text",
  "caption": "Optional caption",
  "client_request_id": "example-media-import-001"
}
```

Response shape matches `POST /api/v1/media` and includes `source_url` inside `media`.

## Error responses

Errors use a consistent JSON shape:

```json
{
  "ok": false,
  "error": {
    "code": "missing_scope",
    "message": "Token does not have the required scope."
  }
}
```

Error codes, by HTTP status:

| Status | Code | Meaning |
| --- | --- | --- |
| `400` | `missing_json_body` | A JSON request has an empty body. |
| `400` | `invalid_json` | The request body is not valid JSON. |
| `400` | `invalid_media_base64` | Base64 image content could not be decoded. |
| `400` | `page_out_of_range` | The requested catalog page is past the last page. |
| `401` | `missing_bearer_token` | No bearer token was sent. |
| `401` | `invalid_bearer_token` | The token does not match an active token. |
| `403` | `remote_posting_disabled` | The API is disabled in admin settings. |
| `403` | `missing_scope` | The token does not have the required scope. |
| `403` | `remote_publish_disabled` | Direct remote publishing is disabled in admin settings. |
| `403` | `remote_media_upload_disabled` | Remote image uploads are disabled in admin settings. |
| `404` | `stream_post_not_found` | No published Stream post has the requested `id`. |
| `405` | `method_not_allowed` | The endpoint does not serve the request's method. See [Methods](#methods). |
| `409` | `idempotency_key_conflict` | The idempotency key was already used for a different request. |
| `409` | `idempotency_key_processing` | A matching idempotent request is still processing. |
| `413` | `payload_too_large` | The request body is larger than the endpoint accepts, or a multipart upload is larger than PHP's `post_max_size`; its message then names both sizes. |
| `413` | `media_too_large` | A JSON base64 image is larger than the media upload limit set under **Admin → Settings → Writing**. A multipart upload over that limit, or over PHP's `upload_max_filesize`, gets `422 media_upload_invalid`. An image import over 8 MB gets `422 media_import_failed`, and one over the media upload limit `422 media_upload_invalid`. |
| `413` | `content_too_large` | The post is longer than 5,000 characters, counting the Markdown of any embedded media. |
| `413` | `post_too_large` | Generated post document exceeds the API size limit. |
| `422` | `invalid_field` | A field is of another kind than the API takes, or holds a value it can't store; the message names it. See the notes under [Create stream post](#create-stream-post). |
| `422` | `invalid_date` | `date` is not a day of the calendar written `YYYY-MM-DD`, or is a day to come. |
| `422` | `invalid_status` | Status must be `draft`, `published`, or `scheduled`; when reading posts, `published`. |
| `422` | `invalid_scheduled_at` | The scheduled date/time is not a date and time in the site timezone, such as one with `Z` or a UTC offset, the calendar doesn't have it, or it is not more than 60 seconds ahead. |
| `422` | `scheduled_at_required` | A scheduled request has no time: `scheduled_at`, or `publish_at` when `scheduled_at` is not sent, is missing or empty. |
| `422` | `content_required` | Content is empty and no media is embedded. |
| `422` | `invalid_media_display` | `media_display` is neither `inline` nor `gallery`. |
| `422` | `media_gallery_required` | Gallery mode was requested without an image. |
| `422` | `media_gallery_limit` | A gallery has more than four images. |
| `422` | `media_limit` | A post embeds more than four media items inline. |
| `422` | `media_gallery_images_only` | A gallery item is not an image. |
| `422` | `invalid_media_reference` | A media reference has neither `media_id` nor `media_url`, or its URL is not a Bonumark media item. |
| `422` | `media_reference_not_found` | The referenced media ID or URL was not found, or the token has no `media:read` and did not upload it. |
| `422` | `media_name_not_allowed` | An image in the content, or in the caption of embedded media shown inline, names a media library file by the name it was uploaded with, not by its `/media/` address or stored file name. |
| `422` | `media_file_required` | A media upload that is not JSON, such as a multipart upload, has no file. |
| `422` | `media_filename_required` | A JSON image upload has no file name. |
| `422` | `media_content_required` | A JSON image upload has no base64 content. |
| `422` | `placeholder_media_rejected` | The upload is a known 1x1 placeholder image. |
| `422` | `alt_text_invalid` | The alt text failed validation. |
| `422` | `media_upload_invalid` | The uploaded media failed validation. |
| `422` | `media_import_url_required` | A media import has no image URL. |
| `422` | `invalid_media_import_url` | The media import URL is not an HTTP or HTTPS URL. |
| `422` | `unsafe_media_import_url` | The media import URL was rejected for safety. |
| `422` | `media_import_failed` | The image at `image_url` could not be imported, for the reason in the message. |
| `422` | `invalid_id`, `invalid_page`, `invalid_per_page` | That query parameter is not an integer. |
| `422` | `invalid_order`, `invalid_orderby` | That query parameter has an unsupported value. |
| `422` | `invalid_modified_after` | `modified_after` is not a valid date or ISO-8601 timestamp. |
| `428` | `publish_confirmation_required` | A published request needs explicit confirmation. |
| `429` | `rate_limited` | The token, or the client address, reached the rate limit on this endpoint; see [Rate limits](#rate-limits). The `Retry-After` header gives the whole seconds, at least 1, until a request is taken again. While a site's upgrade waits for its database migration, every request with a token gets this answer, with `Retry-After: 60`. |
| `429` | `media_daily_limit` | The image would bring what the token stored in 24 hours over 1 GB; see [Rate limits](#rate-limits). |
| `429` | `media_import_busy` | Two other requests are importing images; see [Rate limits](#rate-limits). |
| `500` | `idempotency_failed` | The idempotency key could not be checked or recorded. |
| `500` | `idempotency_response_invalid` | The response stored for a repeated idempotency key could not be read. |
| `500` | `media_temp_failed` | A base64 image upload could not be written to a temporary file. |
| `500` | `server_error` | An error on the site stopped the request. |
| `503` | `not_installed` | Bonumark Stream is not installed. |
| `503` | `site_updating` | An upgrade is putting its files in place, which takes a moment. Nothing was done: send the request again after the seconds in `Retry-After`. |
| `503` | `server_error` | The site's database can't be read. Nothing was done: send the request again after the seconds in `Retry-After`. |

A `422` error's message is Bonumark's own reason, such as "The uploaded file does not appear to be a valid image." Any other failure, such as a database error, answers HTTP `500` with the code `server_error` and the message "The API request could not be completed."; the site's PHP error log keeps the detail. The other `500` codes, `idempotency_failed`, `idempotency_response_invalid`, and `media_temp_failed`, name the step that failed, and the error log records them too.

### Methods

Each endpoint answers a method it does not serve with HTTP `405`, the code `method_not_allowed`, and an `Allow` header that lists the methods it serves:

| Endpoint | `Allow` |
| --- | --- |
| `/api/v1/status` | `GET, HEAD` |
| `/api/v1/stream/posts` | `GET, HEAD, POST` |
| `/api/v1/media` | `POST` |
| `/api/v1/media/import` | `POST` |

A `HEAD` request gets the headers a `GET` would get, without the body.


## Client examples

For practical client setup examples, see `docs/REMOTE-POSTING-CLIENTS.md`. It includes PowerShell, curl, Python, GitHub Actions, Apple Shortcuts, Zapier Webhooks, Make HTTP module, IFTTT Webhooks, and generic no-code automation examples.

## OpenAPI schema

The OpenAPI schema is available in the package at:

```text
docs/openapi/bonumark-stream-api.json
```

## Security guidance

- Keep the API disabled until you are ready to use it.
- Create separate tokens for separate clients.
- Use the smallest scope needed.
- Leave direct publishing off unless you trust the client.
- Keep publish confirmation on unless you have a strong reason to disable it.
- Revoke tokens that are unused or exposed.
- Do not commit real tokens to GitHub.
- Do not paste real tokens into screenshots or support requests.
