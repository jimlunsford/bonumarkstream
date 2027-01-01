# Privacy-Safe Media Uploads

Bonumark Stream randomizes public filenames for newly uploaded media and attempts to remove metadata from supported image uploads. This is designed for normal shared hosting and does not require shell tools, SSH, Composer, npm, background workers, or server packages.

## What happens on upload

- The original filename is not used as the public media filename.
- The public file is saved under a randomized name in `/media/YYYY/MM/`.
- JPG, PNG, and WebP images are re-encoded when the server supports the needed PHP image functions. Re-encoding saves new pixel data and normally removes embedded metadata such as camera, device, date, editing, and location metadata.
- A JPEG keeps its colour profile, which says what its pixels' colours are, such as the Display P3 of many phones. Without it, browsers show strong colours duller. Only the profile (the file's `ICC_PROFILE` segments) goes back into the cleaned file and its smaller sizes, nothing else of the upload, and only one for RGB of at most 64 KB. A profile holds its own name and who made it, such as "Display P3" and "Apple", and nothing of the photo. A photo uploaded before this change has no profile in its stored file, and stays as it is.
- Only images are cleaned. A video or audio file is stored as it was uploaded, under a randomized name, so whatever its camera, phone or program saved in it stays, often the place it was recorded at. Anyone who downloads the file can read that. The upload and the Media Library say so, also for files uploaded before. To take it out, remove it with another program first, and then upload the file.
- GIFs and other unsupported image formats are still saved with randomized public filenames in best-effort mode, but Bonumark Stream warns when metadata removal cannot be confirmed.
- An image is judged by its width and height before anything decodes it. Decoding and cleaning an image takes 8 bytes for each of its pixels: GD holds 4 bytes a pixel, and cleaning holds the image and its new copy at once. An image that would take more than the memory PHP has left, its `memory_limit` less what the request already uses, is refused with a message that names the size to resize it to. With a 128 MB `memory_limit`, that is about 16 megapixels, such as 4,600 × 3,450; with 256 MB, about 33 megapixels. Where PHP has no limit, images have one of 512 MB, about 67 megapixels. Smaller sizes and copies of an image stored before are not made when it does not fit; the page shows what it already has.
- A JPEG saved in more than 64 passes ("scans") is refused, with a message to save it again as a normal JPEG. Each pass goes over the whole picture, so a small file with hundreds of them takes a server seconds to read. An ordinary JPEG has one, and a progressive one about ten.
- Imagick, where the server has it and GD can't read an image, opens the first frame alone, and gets a memory limit of its own for each image, since it works outside PHP's `memory_limit`. Where the server gives Imagick less than an image takes, it goes on in temporary files, as Imagick does by itself. It reads a moving WebP whole even for its first frame, so one whose frames come to more than 16 megapixels together is not opened.

## Best-effort mode

Best-effort mode is the default. It keeps Bonumark Stream usable on common shared hosting. If metadata removal succeeds, the media item is marked as cleaned. If metadata removal cannot be confirmed, the upload is still saved with a randomized public filename and the admin media library shows a warning.

## Strict privacy mode

Strict privacy mode is optional and can be enabled from **Admin → Settings → Writing**. In strict mode, image uploads are rejected when Bonumark Stream cannot confirm metadata removal on the current server.

## Profile pictures, covers and photos

A profile picture, a cover and a Profile photo are stored as other image uploads are: re-encoded without their metadata, or, in strict mode, refused when that cannot be confirmed. A GIF profile picture is refused in strict mode, as a GIF post photo is.

Pages never show the stored file of a profile picture, cover or photo. They show only copies in `/media/_generated/` made without metadata: its smaller sizes, and a copy at its own size where the stored file used to appear, such as the largest size a page offers, the link that opens a photo, the image other sites show for a Profile, and the ActivityPub profile. A copy is made the first time a page needs it. A GIF profile picture is shown as a still copy of its first frame, and so is a moving WebP where the server has Imagick. An image the server can make no copy of, such as a moving WebP without Imagick, is refused, and the picture it was to replace stays.

An account other than the owner's can store 20 pictures on its Profile in an hour. The owner has no such limit.

A picture, cover or photo uploaded with v0.8.7 or earlier, such as v0.8.3, keeps its file at its address, with whatever metadata it was uploaded with. Pages no longer name that address, but anyone who saved it can still open it. To delete the file, upload a new picture, cover or photo in its place, or remove it.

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
