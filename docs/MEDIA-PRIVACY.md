# Privacy-Safe Media Uploads

Bonumark Stream randomizes public filenames for newly uploaded media and attempts to remove metadata from supported image uploads. This is designed for normal shared hosting and does not require shell tools, SSH, Composer, npm, background workers, or server packages.

## What happens on upload

- The original filename is not used as the public media filename.
- The public file is saved under a randomized name in `/media/YYYY/MM/`.
- JPG, PNG, and WebP images are re-encoded when the server supports the needed PHP image functions. Re-encoding saves new pixel data and normally removes embedded metadata such as camera, device, date, editing, and location metadata.
- GIFs and other unsupported image formats are still saved with randomized public filenames in best-effort mode, but Bonumark Stream warns when metadata removal cannot be confirmed.
- An image is judged by its width and height before anything decodes it. Decoding and cleaning an image takes 8 bytes for each of its pixels: GD holds 4 bytes a pixel, and cleaning holds the image and its new copy at once. An image that would take more than the memory PHP has left, its `memory_limit` less what the request already uses, is refused with a message that names the size to resize it to. With a 128 MB `memory_limit`, that is about 16 megapixels, such as 4,600 × 3,450; with 256 MB, about 33 megapixels. With no limit, no image is refused for its size. Smaller sizes and copies of an image stored before are not made when it does not fit; the page shows what it already has.

## Best-effort mode

Best-effort mode is the default. It keeps Bonumark Stream usable on common shared hosting. If metadata removal succeeds, the media item is marked as cleaned. If metadata removal cannot be confirmed, the upload is still saved with a randomized public filename and the admin media library shows a warning.

## Strict privacy mode

Strict privacy mode is optional and can be enabled from **Admin → Settings → Writing**. In strict mode, image uploads are rejected when Bonumark Stream cannot confirm metadata removal on the current server.

## Profile pictures, covers and photos

A profile picture, a cover and a Profile photo are stored as other image uploads are: re-encoded without their metadata, or, in strict mode, refused when that cannot be confirmed. A GIF profile picture is refused in strict mode, as a GIF post photo is.

Pages never show the stored file of a profile picture, cover or photo. They show only copies in `/media/_generated/` made without metadata: its smaller sizes, and a copy at its own size where the stored file used to appear, such as the largest size a page offers, the link that opens a photo, the image other sites show for a Profile, and the ActivityPub profile. A copy is made the first time a page needs it. A GIF profile picture is shown as a still copy of its first frame.

A picture, cover or photo uploaded before this change keeps its file at its address, with whatever metadata it was uploaded with. Pages no longer name that address, but anyone who saved it can still open it. To delete the file, upload a new picture, cover or photo in its place, or remove it.

## What this does not do

- It does not require or call command-line tools such as `exiftool`, `jpegoptim`, or ImageMagick CLI.
- It does not rewrite existing media files during upgrade.
- It does not remove metadata from already uploaded legacy files.
- It does not hide admin-only original filename records from administrators.

Existing media remains preserved. Newly uploaded media receives a privacy status in the media library.

## Image descriptions and validation

Authored alt text remains authoritative. Missing alt text does not copy the post title or excerpt. An empty description stays empty, including explicitly decorative Markdown images; an empty stored value does not prove decorative intent. Gallery links identify image position and the authored description, or state that no image description was provided.

Media alt text accepts at most 255 Unicode code points. Invalid or overlong descriptions are rejected explicitly instead of silently truncated. Admin retains rejected alt text and captions for correction. Describe meaningful visual information; leave alt empty only when the image is decorative in its context.

## Current content references

Media Edit reports current post and Page references, including galleries and legacy import files. It does not inventory Profile or revision-history references. A query failure reports usage as unavailable rather than claiming the media is unused.

This report is not a safe-delete guarantee. Trash preserves the file. Permanent deletion requires the existing explicit owner confirmation and can break references, so check usage before proceeding.
