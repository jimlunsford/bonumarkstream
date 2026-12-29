# Remote Posting Client Examples

Bonumark Stream exposes a normal HTTP API. Any trusted tool that can send HTTPS requests can create drafts, publish when allowed, upload image media, import public image URLs, or embed existing media in a stream post.

This document gives practical client examples for common tools. It does not add client-specific behavior to Bonumark Stream. These clients all call the same endpoints documented in `docs/API.md`.

## Before you connect a client

In Bonumark Stream, go to:

```text
Admin -> Settings -> Remote Posting
```

Recommended setup for first tests:

```text
Enable Remote Posting API: On
Allow direct remote publishing: Off
Default remote post status: Draft
Require explicit publish confirmation: On
Allow remote image uploads: Off unless needed
```

Create a token with the narrowest scopes needed:

| Use case | Scopes |
| --- | --- |
| Check API status | `status:read` |
| Read published Stream posts | `stream:read` |
| Create drafts | `stream:draft` |
| Publish directly | `stream:draft`, `stream:publish` |
| Upload or import media | `media:upload` plus the post scopes needed |
| Name media library items the token did not upload in `media_id`, `media_ids`, `media_url`, `media_urls`, or `media_items` | `media:read` plus the post scopes needed |

Use these placeholders in examples:

```text
BONUMARK_SITE=https://example.com
BONUMARK_TOKEN=YOUR_API_TOKEN_HERE
```

Never commit real tokens to Git, screenshots, support tickets, public notes, or examples.

## Read Stream posts

Read-only clients use the same Stream resource with `GET /api/v1/stream/posts` and a token that has `stream:read`. The endpoint returns published posts only.

```bash
BONUMARK_SITE="https://example.com"
BONUMARK_TOKEN="YOUR_API_TOKEN_HERE"

curl -sS "$BONUMARK_SITE/api/v1/stream/posts?status=published&per_page=100&page=1&orderby=id&order=asc" \
  -H "Authorization: Bearer $BONUMARK_TOKEN"
```

Use `id=42` to retrieve one stable Stream post, `modified_after=` for incremental reads, with a `modified_at` the API gave as it is, and `include_html=1` when rendered HTML is needed alongside Markdown.

## Common request values

Create a draft:

```json
{
  "content": "Posted remotely from a trusted client.",
  "status": "draft",
  "client_request_id": "client-example-001"
}
```

Publish directly, only when direct publishing is enabled and the token has `stream:publish`:

```json
{
  "content": "Published remotely from a trusted client.",
  "status": "published",
  "confirm_publish": true,
  "client_request_id": "client-publish-example-001"
}
```

Embed existing media after the text:

```json
{
  "content": "Testing remote posting with existing media.",
  "status": "draft",
  "media_ids": [42],
  "media_position": "after",
  "client_request_id": "client-media-example-001"
}
```

Import a public image URL and embed it in the same post:

```json
{
  "content": "Testing remote posting with an imported image.",
  "status": "draft",
  "media_import_url": "https://example.com/image.jpg",
  "media_position": "after",
  "client_request_id": "client-import-example-001"
}
```

## PowerShell

PowerShell is a good Windows test client because it can send JSON, bearer tokens, and multipart file uploads.

The examples send the JSON as UTF-8 bytes and say so. Windows PowerShell, and PowerShell before 7.4, send plain text in another character set: the site refuses a post with accents as invalid JSON, or gets `?` in place of an emoji.

### Check status

```powershell
$Site = "https://example.com"
$Token = "YOUR_API_TOKEN_HERE"

$Headers = @{
  Authorization = "Bearer $Token"
}

Invoke-RestMethod `
  -Method Get `
  -Uri "$Site/api/v1/status" `
  -Headers $Headers
```

### Create a draft

```powershell
$Site = "https://example.com"
$Token = "YOUR_API_TOKEN_HERE"

$Headers = @{
  Authorization = "Bearer $Token"
  "Idempotency-Key" = "powershell-draft-001"
}

$Json = @{
  content = "Posted from Windows PowerShell."
  status = "draft"
  client_request_id = "powershell-draft-001"
} | ConvertTo-Json -Depth 10
$Body = [System.Text.Encoding]::UTF8.GetBytes($Json)

Invoke-RestMethod `
  -Method Post `
  -Uri "$Site/api/v1/stream/posts" `
  -Headers $Headers `
  -ContentType "application/json; charset=utf-8" `
  -Body $Body
```

### Publish directly

```powershell
$Site = "https://example.com"
$Token = "YOUR_API_TOKEN_HERE"

$Headers = @{
  Authorization = "Bearer $Token"
  "Idempotency-Key" = "powershell-publish-001"
}

$Json = @{
  content = "Published from Windows PowerShell."
  status = "published"
  confirm_publish = $true
  client_request_id = "powershell-publish-001"
} | ConvertTo-Json -Depth 10
$Body = [System.Text.Encoding]::UTF8.GetBytes($Json)

Invoke-RestMethod `
  -Method Post `
  -Uri "$Site/api/v1/stream/posts" `
  -Headers $Headers `
  -ContentType "application/json; charset=utf-8" `
  -Body $Body
```

### Upload a local image

`-Form` needs PowerShell 7. Windows PowerShell 5.1 doesn't have it: see the example after this one.

```powershell
$Site = "https://example.com"
$Token = "YOUR_API_TOKEN_HERE"
$ImagePath = "C:\Users\You\Pictures\example.jpg"

$Headers = @{
  Authorization = "Bearer $Token"
}

$Form = @{
  media_file = Get-Item $ImagePath
  alt_text = "Example image uploaded from PowerShell"
  caption = "Optional caption"
  client_request_id = "powershell-media-001"
}

Invoke-RestMethod `
  -Method Post `
  -Uri "$Site/api/v1/media" `
  -Headers $Headers `
  -Form $Form
```

In Windows PowerShell 5.1, send the image as JSON:

```powershell
$Site = "https://example.com"
$Token = "YOUR_API_TOKEN_HERE"
$ImagePath = "C:\Users\You\Pictures\example.jpg"

$Headers = @{
  Authorization = "Bearer $Token"
}

$Json = @{
  filename = "example.jpg"
  content_base64 = [Convert]::ToBase64String([IO.File]::ReadAllBytes($ImagePath))
  alt_text = "Example image uploaded from PowerShell"
  client_request_id = "powershell-media-002"
} | ConvertTo-Json
$Body = [System.Text.Encoding]::UTF8.GetBytes($Json)

Invoke-RestMethod `
  -Method Post `
  -Uri "$Site/api/v1/media" `
  -Headers $Headers `
  -ContentType "application/json; charset=utf-8" `
  -Body $Body
```

Use the returned `media.markdown` value in a later post, or use the returned `media.media_id` as `media_id` or `media_ids` in `POST /api/v1/stream/posts`.

## curl

curl is the simplest cross-platform command-line client for Linux, macOS, Windows, and server scripts.

### Check status

```bash
BONUMARK_SITE="https://example.com"
BONUMARK_TOKEN="YOUR_API_TOKEN_HERE"

curl -sS "$BONUMARK_SITE/api/v1/status" \
  -H "Authorization: Bearer $BONUMARK_TOKEN"
```

### Create a draft

```bash
BONUMARK_SITE="https://example.com"
BONUMARK_TOKEN="YOUR_API_TOKEN_HERE"

curl -sS -X POST "$BONUMARK_SITE/api/v1/stream/posts" \
  -H "Authorization: Bearer $BONUMARK_TOKEN" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: curl-draft-001" \
  -d '{
    "content": "Posted from curl.",
    "status": "draft",
    "client_request_id": "curl-draft-001"
  }'
```

### Upload a local image

```bash
BONUMARK_SITE="https://example.com"
BONUMARK_TOKEN="YOUR_API_TOKEN_HERE"

curl -sS -X POST "$BONUMARK_SITE/api/v1/media" \
  -H "Authorization: Bearer $BONUMARK_TOKEN" \
  -F "media_file=@/path/to/example.jpg" \
  -F "alt_text=Example image uploaded from curl" \
  -F "caption=Optional caption" \
  -F "client_request_id=curl-media-001"
```

## Python

Python is useful for custom publishing scripts, RSS readers, local writing folders, release automation, or private tools.

```python
import json
import os
import urllib.request

site = os.environ.get("BONUMARK_SITE", "https://example.com")
token = os.environ["BONUMARK_TOKEN"]

payload = {
    "content": "Posted from Python.",
    "status": "draft",
    "client_request_id": "python-draft-001",
}

body = json.dumps(payload).encode("utf-8")
request = urllib.request.Request(
    f"{site}/api/v1/stream/posts",
    data=body,
    method="POST",
    headers={
        "Authorization": f"Bearer {token}",
        "Content-Type": "application/json",
        "Idempotency-Key": "python-draft-001",
    },
)

with urllib.request.urlopen(request, timeout=30) as response:
    print(response.read().decode("utf-8"))
```

Run it like this:

```bash
BONUMARK_SITE="https://example.com" BONUMARK_TOKEN="YOUR_API_TOKEN_HERE" python3 post-to-bonumark.py
```

## GitHub Actions

GitHub Actions is useful for posting release notes, deployment updates, build notifications, or project status notes to your own stream.

Store the token as a repository secret, for example:

```text
BONUMARK_TOKEN
```

Example workflow:

```yaml
name: Post release note to Bonumark Stream

on:
  release:
    types: [published]

jobs:
  post:
    runs-on: ubuntu-latest
    steps:
      - name: Create Bonumark Stream draft
        env:
          BONUMARK_SITE: https://example.com
          BONUMARK_TOKEN: ${{ secrets.BONUMARK_TOKEN }}
          RELEASE_NAME: ${{ github.event.release.name }}
          RELEASE_URL: ${{ github.event.release.html_url }}
        run: |
          python3 - <<'PY'
          import json
          import os
          import urllib.request

          site = os.environ["BONUMARK_SITE"]
          token = os.environ["BONUMARK_TOKEN"]
          release_name = os.environ.get("RELEASE_NAME", "New release")
          release_url = os.environ.get("RELEASE_URL", "")
          key = f"github-release-{os.environ.get('GITHUB_RUN_ID', 'manual')}"

          content = f"New release published: {release_name}\n\n{release_url}"
          payload = {
              "content": content,
              "status": "draft",
              "client_request_id": key,
          }
          body = json.dumps(payload).encode("utf-8")
          request = urllib.request.Request(
              f"{site}/api/v1/stream/posts",
              data=body,
              method="POST",
              headers={
                  "Authorization": f"Bearer {token}",
                  "Content-Type": "application/json",
                  "Idempotency-Key": key,
              },
          )
          with urllib.request.urlopen(request, timeout=30) as response:
              print(response.read().decode("utf-8"))
          PY
```

Keep release posts as drafts until you trust the workflow. Only switch to `published` after testing with your own install.

## Apple Shortcuts

Apple Shortcuts can call the Bonumark API from iPhone, iPad, or Mac using the URL and request body actions.

Basic draft shortcut:

```text
1. Text
   Posted from Apple Shortcuts.

2. Generate Hash
   Type: SHA256
   Input: the Text value above

3. Dictionary
   content: the Text value from step 1
   status: draft
   client_request_id: shortcuts-, then the Hash from step 2

4. Get Contents of URL
   URL: https://example.com/api/v1/stream/posts
   Method: POST
   Headers:
     Authorization: Bearer YOUR_API_TOKEN_HERE
     Content-Type: application/json
     Idempotency-Key: shortcuts-, then the Hash from step 2
   Request Body: JSON
   JSON: the Dictionary value above

5. Show Result
   Show the response from Get Contents of URL
```

For a reusable shortcut, replace the text in step 1 with dictated text, selected text, clipboard text, or Share Sheet input. The key is made from the text, so each new text gets its own key, and running the shortcut again with the same text, within 24 hours, gets the first run's answer instead of a second draft. A fixed key, such as `shortcuts-draft-001`, works only once: every later run with other text gets `409 idempotency_key_conflict`.

Good Shortcuts patterns:

| Pattern | Recommended Bonumark request |
| --- | --- |
| Dictate a note | `POST /api/v1/stream/posts` as draft |
| Share selected text | `POST /api/v1/stream/posts` as draft |
| Share a public image URL | Use `media_import_url` inside `POST /api/v1/stream/posts` |
| Post with existing media | Use `media_id` or `media_ids` |

Use draft mode first. Direct publishing from a phone shortcut is convenient, but easy to trigger by mistake.

## Zapier Webhooks

Use Zapier when you want another app event to create a Bonumark Stream draft.

Recommended Zap pattern:

```text
Trigger: New item in another app
Action: Webhooks by Zapier -> Custom Request or POST
URL: https://example.com/api/v1/stream/posts
Method: POST
Data Pass-Through: false
Payload Type: JSON
Headers:
  Authorization: Bearer YOUR_API_TOKEN_HERE
  Content-Type: application/json
  Idempotency-Key: a mapped unique ID from the trigger
Body:
  content: mapped text from the trigger
  status: draft
  client_request_id: the same mapped unique ID
```

Good Zapier use cases:

| Trigger | Bonumark action |
| --- | --- |
| New RSS item | Create a draft with the title and link |
| New row in a spreadsheet | Create a draft from selected columns |
| New form submission | Create a private review draft |
| New video or podcast episode | Create a release note draft |
| New GitHub issue or release | Create a project update draft |

Use a trigger-provided stable ID for `Idempotency-Key` and `client_request_id`. Do not use a timestamp unless duplicate prevention does not matter.

## Make HTTP module

Use Make when you want a visual scenario with more control over mapping, branching, and error handling.

Recommended module setup:

```text
Module: HTTP -> Make a request
URL: https://example.com/api/v1/stream/posts
Method: POST
Body type: Raw or JSON, depending on the Make UI
Content type: application/json
Headers:
  Authorization: Bearer YOUR_API_TOKEN_HERE
  Content-Type: application/json
  Idempotency-Key: mapped unique ID from the scenario
Body:
{
  "content": "Mapped content from a previous module",
  "status": "draft",
  "client_request_id": "mapped-unique-id"
}
Parse response: Yes
```

Good Make use cases:

| Scenario | Bonumark action |
| --- | --- |
| Watch RSS items | Create draft posts |
| Watch files in cloud storage | Import image URL or create media draft |
| Watch form submissions | Create review drafts |
| Run scheduled digest | Create a draft summary |
| Watch project tools | Create project status notes |

For media files, use multipart form data against `POST /api/v1/media` when Make has file data available. For public image URLs, use `media_import_url` inside `POST /api/v1/stream/posts` or call `POST /api/v1/media/import` first.

## IFTTT Webhooks

IFTTT is best for simple automations. Use it for short text drafts or public image URL imports. It is not the best fit for complex media upload flows.

Recommended Applet action:

```text
Action: Webhooks -> Make a web request
URL: https://example.com/api/v1/stream/posts
Method: POST
Content Type: application/json
Additional Headers:
  Authorization: Bearer YOUR_API_TOKEN_HERE
Body:
{
  "content": "{{TextField}}",
  "status": "draft",
  "client_request_id": "UNIQUE_ID_FROM_THE_TRIGGER"
}
```

Use the ingredient names available in your Applet. The exact names depend on the trigger service. For `client_request_id`, use an ingredient that names the event and no other, such as an item's ID or address. Do not use a time such as `{{OccurredAt}}`: two events in the same minute have the same time, and the second, with other text, gets `409 idempotency_key_conflict` instead of a draft. If the trigger has no such ingredient, leave `client_request_id` out: each event then makes its own draft, and nothing stops a repeated event from making a second one.

Good IFTTT use cases:

| Trigger | Bonumark action |
| --- | --- |
| Button widget | Create a draft from fixed text or input text |
| Location event | Create a private draft note |
| RSS event | Create a draft with title and link |
| Smart home event | Create a private log draft |
| Saved item event | Create a reading note draft |

Because IFTTT ingredient values can vary by service, test with draft mode and review the API response before enabling anything public.

## Generic no-code automation tools

Any no-code tool can work with Bonumark Stream when it supports an HTTP request or webhook action with custom headers and a JSON body.

Use this generic configuration:

```text
Method: POST
URL: https://example.com/api/v1/stream/posts
Headers:
  Authorization: Bearer YOUR_API_TOKEN_HERE
  Content-Type: application/json
  Idempotency-Key: UNIQUE_ID_FROM_THE_TRIGGER
Body type: JSON
Body:
{
  "content": "Mapped text from the trigger",
  "status": "draft",
  "client_request_id": "UNIQUE_ID_FROM_THE_TRIGGER"
}
```

For a no-code tool to support the full Bonumark API, it should allow:

- Custom request URL
- POST method
- Custom headers
- JSON request body
- Access to the JSON response
- Stable unique values for idempotency
- Multipart form data, only needed for direct file upload

When a tool cannot send custom headers, it should not be used with the Bonumark API. The API intentionally requires bearer token authentication in the `Authorization` header.

## Troubleshooting client requests

| Problem | Likely cause | Fix |
| --- | --- | --- |
| `missing_bearer_token` | The Authorization header was not sent. | Send `Authorization: Bearer YOUR_API_TOKEN_HERE`. |
| `invalid_bearer_token` | Token is wrong, revoked, expired, or copied with extra spaces. | Create a new token and paste it carefully. |
| `remote_posting_disabled` | API is disabled in admin settings. | Enable Remote Posting API. |
| `missing_scope` | Token does not include the needed scope. | Create a token with the correct scopes. |
| `remote_publish_disabled` | Client requested `published` or `scheduled` but direct publishing is off. No post is created. | Use `draft` or enable direct publishing. |
| `publish_confirmation_required` | Published request did not include confirmation. | Add `confirm_publish: true`. |
| `invalid_json` | Request body is not valid JSON. | Validate the JSON body and content type. |
| `invalid_field` | A field is of another kind than the API takes, such as a list where text goes, or an ID sent as text. The message names it. | Send the kind the [API documentation](API.md#create-stream-post) gives. In a no-code tool, map the ID as a number. |
| `media_upload_invalid` or `payload_too_large` with a size | The image is larger than the site or its server takes. | Send a smaller image, or ask the host to raise PHP's `upload_max_filesize` and `post_max_size`. |
| `media_import_busy` | Two other requests are importing images. | Send the same request again after the seconds in `Retry-After`. |
| `media_daily_limit` | The token has stored 1 GB of images in 24 hours. | Stop the client if it is in a loop. Otherwise go on after the seconds in `Retry-After`. |
| `idempotency_key_conflict` | Same key was reused for different content. | Use a new unique key for changed content. |
| `idempotency_key_processing` | A request with the same key is still creating its post. | Send the same request again after a few seconds to get its stored response. |
| `server_error` | An error on the site stopped the request. If it came once the post was being saved, the post may exist, and the same request sent again with the same key gets this answer again. | Look for the post in Admin before sending the request again with a new key. The site's PHP error log has the detail. |
| `rate_limited` | A loop or repeated test hit the rate limit. | Stop the client, wait, then retry with a fixed workflow. |

## Safety rules for all clients

- Start with drafts.
- Use the narrowest token scopes possible.
- Use a separate token for each client.
- Revoke tokens you stop using.
- Store tokens in the client secret manager when available.
- Use `Idempotency-Key` for any retrying or automated client.
- Do not direct publish from automation until the draft flow has been tested.
- Never let public user input publish directly without review.

## Structured photo galleries

Remote clients may create a one-to-four-photo gallery by supplying image media through `media_id`, `media_ids`, `media_items`, `media_uploads`, or `media_imports` and setting `media_display` to `gallery`. Gallery mode stores ordered image metadata instead of adding image Markdown to the body. Existing integrations remain inline by default.

```json
{
  "content": "Photos from today.",
  "status": "draft",
  "media_ids": [42, 43, 44, 45],
  "media_display": "gallery",
  "client_request_id": "remote-gallery-001"
}
```
