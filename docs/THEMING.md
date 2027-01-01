# Bonumark Stream Themes

Bonumark Stream uses **Midnight Ledger** as the bundled/default reference for code-free presentation themes.

## Core rule

Core runs the application. Themes provide presentation and validated composition.

Core owns routing, data preparation, permissions, database access, publishing, forms, comments, likes, media processing, Profiles, feeds, sitemaps, imports, exports, static export, scheduled work, APIs, SEO, accessibility semantics, and upgrades.

A theme package may include:

- `theme.json`
- Metadata
- Supports declarations
- Editable settings schema
- Screenshot (PNG, JPEG, GIF, or WebP)
- CSS assets
- Image assets (PNG, JPEG, GIF, WebP, or ICO)
- Font assets (WOFF or WOFF2)
- Documentation: `README.md`, `README.txt`, `LICENSE`, `LICENSE.txt`, and `CHANGELOG.md`
- Private declarative Layout Schema JSON for supported surfaces

A theme package may not include:

- PHP
- JavaScript
- HTML templates
- SVG images
- SQL
- Route handlers
- Database writes
- Permission logic
- Business logic
- Callbacks or expressions
- Server configuration files
- Symlinks
- Arbitrary executable code

Theme packages cannot include SVG files. The theme installer refuses any package that contains or declares one. A theme that was installed with an SVG image or screenshot before this rule keeps working. Theme Health warns about each SVG image and screenshot the theme's `theme.json` declares; an SVG file it does not declare gets no warning. An update of that theme must hold no SVG file, and must replace the declared ones with PNG, JPEG, GIF, or WebP files. The shipped Apache rules and Nginx example also serve `assets/themes/` and `media/` with a restrictive Content-Security-Policy and `X-Content-Type-Options: nosniff`.

No file or folder name in a theme can hold a script extension, `php`, `php3` to `php8`, `phtml`, `pht`, `phps`, `phar`, `cgi`, or `pl`, anywhere in it, not only at its end: `style.php.css`, `logo.php.png`, and `notes.pl.txt` are refused as `style.php` is. The theme installer refuses a package with such a name and names the file. Theme Health lists such a file in an installed theme as an error, so the theme cannot be activated until the file is renamed or removed. An active theme that holds such a file is not used while it does: public pages use Midnight Ledger, and Admin → Settings → Themes shows Midnight Ledger as the active theme and lists the file under the theme. The site keeps the theme as its choice, so once the file is renamed or removed, public pages use the theme again without activating it again. The shipped Apache rules and Nginx example serve every file in `assets/themes/` and `media/` as a file, and never run one as a script, whatever its name.

## Copying Midnight Ledger

Midnight Ledger is installed in two folders, as every theme is: its manifest, documentation, and layouts in `_bonumark_stream/themes/default/`, and its CSS and screenshot in `assets/themes/default/assets/`, the folder browsers load them from. Each file is in one of them only.

To create a theme:

1. Copy `_bonumark_stream/themes/default/`, and copy `assets/themes/default/assets/` into the copy as its `assets/` folder.
2. Rename the folder and theme slug.
3. Update `theme.json` metadata and version.
4. Replace `assets/images/screenshot.png` with a PNG, JPEG, GIF, or WebP screenshot.
5. Edit the design tokens and presentation rules in `assets/css/theme.css`. List any stylesheet, image, or font you add in `theme.json` (see [Theme manifest](#theme-manifest)).
6. Adjust or remove declarative layouts as needed.
7. Zip the theme folder.
8. Upload it with **Install Theme** in **Admin → Settings → Themes** when System Check reports **Theme ZIP installation** as available.
9. Run Theme Health before activation.

On a locked-down installation, PHP may intentionally lack write access to `_bonumark_stream/themes/` and `assets/themes/`. Bonumark treats that as a feature-capability warning, not a broken site. Use the maintained [manual theme deployment workflow](server/MANUAL-THEME-DEPLOYMENT.md), then run Theme Health before activation. Do not make the whole application tree writable merely to use the Admin ZIP uploader.

## Rendering boundary

Themes do not provide public markup files or rendering logic. Bonumark Stream core renders the site and the active theme supplies presentation assets, settings, and optional validated composition.

Theme CSS should use stable public hooks instead of depending on accidental DOM ancestry.

## Theme manifest

A typical theme manifest can declare metadata, assets, settings, supports, and optional Layout Schema surfaces.

Example:

```json
{
  "name": "Example Theme",
  "slug": "example-theme",
  "version": "1.0.0",
  "author": "Example Author",
  "description": "A short description of the theme.",
  "screenshot": "assets/images/screenshot.png",
  "assets": {
    "css": ["assets/css/theme.css"],
    "images": ["assets/images/screenshot.png"],
    "fonts": []
  },
  "layout_schema": 1,
  "layouts": {
    "profile": "layouts/profile.json",
    "stream-card": "layouts/stream-card.json",
    "site-header": "layouts/site-header.json",
    "home": "layouts/home.json"
  }
}
```

Declare every file the theme ships. **Install Theme** copies only the stylesheets, images, and fonts listed under `assets`, the `screenshot`, the declared layouts, and the documentation files listed above, and leaves out any other file of the package that a theme may hold. A theme may hold only files ending in `.json`, `.md`, `.txt`, `.css`, `.png`, `.jpg`, `.jpeg`, `.gif`, `.webp`, `.woff`, `.woff2`, or `.ico`, and files named `LICENSE`, `COPYING`, or `NOTICE`. A package that holds any other file is refused whole, and nothing is installed: a `.ttf` or `.otf` font, a `.map` or `.scss` file, an `.avif` image, an `.html` page, a name that starts with a dot, such as `.DS_Store`, or a file in a folder named `app`, `admin`, `template`, `templates`, `view`, `views`, `vendor`, or `node_modules`. Install Theme then says "Theme package contains a file type or path that is not allowed" and names the file. A page loads only the stylesheets listed under `assets.css`, in their order, so a theme that lists none adds no styles of its own, and Theme Health warns about it. A font or image that a stylesheet loads with `url()` must be listed under `fonts` or `images` too: otherwise it is not installed, and the browser cannot load it.

`slug` is the one thing every `theme.json` must give: lowercase letters, numbers, hyphens and underscores, and the same as the theme's folder. Give `name`, `version`, `author` and `description` too. A theme without a name goes by its slug, Themes says "Not given" for the version and the author, and Theme Health warns about each. A setting's label and an option hold up to 120 letters, a description 255, and a text field's default 255, or 1,000 in a `textarea`; longer ones are cut between letters.

Only declared private layout files are installed. Layout JSON is never copied into public theme assets.

## Declarative Layout Themes

Theme Architecture 2.0 lets a code-free theme arrange registered core components through Layout Schema 1.

The four currently supported surfaces are:

- `profile`
- `stream-card`
- `site-header`
- `home`

Each layout contains only `group` and `component` nodes. The validator rejects unsupported properties, components, surfaces, paths, nesting, occurrence counts, and malformed documents.

There is no expression language. A theme cannot query data, inspect permissions, run conditionals, or recreate application behavior. Optional state is handled by the core component itself.

A theme may declare any supported subset. Older themes remain compatible because a surface without a declarative layout continues through the fixed legacy composition.

See [DECLARATIVE-LAYOUTS.md](DECLARATIVE-LAYOUTS.md) for the complete component registry and schema rules.

## Stable hooks

Declarative output provides stable hooks such as:

- `[data-bms-layout="profile"]`
- `[data-bms-layout="stream-card"]`
- `[data-bms-layout="site-header"]`
- `[data-bms-layout="home"]`
- `[data-bms-layout-group="..."]`
- `[data-bms-component="..."]`

Themes should allow grid/flex children to shrink with `min-width: 0`, constrain composed regions to the available width, and allow long user-controlled text to wrap.

## Theme Health

Theme Health validates installed theme metadata and every declared layout before activation. It lists errors, which keep a theme from being activated, and from being used while it is active, and warnings, which do not: a theme that declares no stylesheet or no screenshot, one whose `theme.json` gives no `name`, `version`, `author` or `description`, and an SVG image or screenshot its `theme.json` declares. A folder of the theme that PHP can't read is an error, which names the folder. While the chosen theme has an error, the site shows Midnight Ledger, and **Admin → Settings → Themes** and System Check's **Public theme** row say why.

A declared but missing, malformed, unsupported, or structurally invalid layout must fail validation. Bonumark Stream does not execute or interpret unvalidated theme input.

## What a stylesheet can load

A theme's stylesheets load files of the theme alone. Name each by its address relative to the stylesheet, such as `url("../images/paper.webp")` in `assets/css/theme.css`, or write it as a `data:` address. Any other address is an error in Theme Health:

- one on another server, such as `https://fonts.example/font.css`, `//cdn.example/paper.webp`, or an `@import` of either: ship the font or the image with the theme, and declare it in `theme.json`
- one on the site itself but outside the theme's folder, such as `/media/2026/01/paper.jpg` or `../../../other-theme/assets/images/paper.webp`: copy the file into the theme

**Install Theme** refuses such a theme and names the stylesheet and the address. A theme that is installed already is not loaded until it is corrected: the site shows Midnight Ledger. So a visitor's browser, and yours, asks no other server for anything on a theme's account.

The stylesheet is read as a browser reads it. `url()` with and without quotes, `@import`, `image-set()`, `image()`, `src()`, upper case, escapes such as `\75rl(`, `//` addresses, and backslashes all count; comments and the text of `content` don't. Some things can't be checked and are errors too: an address that `image-set()`, `image()` or `src()` takes from another value, as in `image-set(var(--paper))`, for which `background: var(--paper)` with `--paper: url(...)` does the same; an `@import` of a `data:` address; an `@import` of a file that isn't a `.css` file; and a stylesheet in a character set other than UTF-8, or one so long that PHP can't read it.

The account page, with sign-in, password reset and Edit Profile, also has a policy of its own: whatever a stylesheet asks for, the browser loads images there only from the site itself.

## Theme asset versioning

Browsers keep theme files for up to a year, and the service worker keeps them until the next Bonumark Stream version. So that an edited file reaches visitors at once, the address of each theme file Bonumark Stream links, the stylesheets `theme.json` declares and the screenshot, carries a fingerprint of the file, as in `theme.css?h=0123456789abcdef`: the first 16 hexadecimal digits of its SHA-256. The address changes when the file's bytes change, and only then, whatever the theme's `version` says. Fonts and images that a stylesheet loads itself with `url()` have no fingerprint: give an edited one a new file name.

Bump the theme `version` whenever the theme's files change, so owners can tell one release of the theme from another.

## Profile presentation

Profile data, visibility, owner controls, Profile metadata, canonical URLs, social metadata, JSON-LD, media behavior, and component markup are core-owned.

A declarative theme can arrange the registered Profile components but cannot change Profile data access or application behavior.

Profile cover and photo-gallery image delivery is also core-owned. Themes control the visual slot and cropping presentation around the generated media contract.

## Stream Card presentation

Core owns the outer Stream Post `<article>`, prepared post data, Quick edit, likes, comments, Post Options, pin/trash/editor actions, media, interaction hooks, and accessibility.

Themes may arrange the registered Stream Card components and style them. Static Site Export and dynamic output use the same core Stream Card renderer.

## Site Header presentation

Core owns the semantic header shell, site identity data, navigation URLs, active state, authenticated account destinations, menu behavior, heading semantics, and accessibility.

A declarative theme may arrange site identity, primary navigation, optional menu toggle, and optional published Stream count components.

## Home presentation

Core owns the Home document shell and `<main>`.

The Home declarative surface consists of notices, the atomic composer, pinned posts, the feed/empty state, and pagination. Pinned and normal posts are already rendered through the active Stream Card composition before Home receives them.

## Photo gallery presentation

Photo galleries are core behavior, not theme behavior. A Stream Post may store an ordered `media_gallery` list containing one to four image paths. The first item is also stored as `featured_media` for compatibility with existing posts, feeds, metadata, and integrations.

Core owns upload validation, ordering, responsive derivatives, dimensions, `srcset`, `sizes`, loading priority, accessibility labels, and gallery markup. Core also owns the full-size photo viewer and its keyboard/click-outside behavior. While the viewer is open, core adds the `stream-media-viewer-open` class to both the root `html` element and `body`, and its stylesheet sets `overflow: hidden` on both, so the page behind the viewer does not scroll, whichever element a theme lets scroll the page.

Themes style the stable `.stream-media-gallery*` contract and `--bms-media-gallery-*` variables. Older themes remain compatible through the core fallback gallery layout.

## Pinned posts

Pinned posts are core behavior. Core stores pin state, orders the pinned group, removes duplicates from the normal page-one timeline, and provides authorized post actions.

Themes receive rendered markup and style it. Pinning does not change original publish time, URLs, RSS/feed order, sitemap output, search, archives, or static export.

## Scheduled publishing

Scheduled publishing is core behavior. Scheduled records remain outside public queries, feeds, sitemap, search, static export, and single-post routing until they are published.

The saved site timezone controls authoring/display while canonical database scheduling uses UTC. Scheduled work runs through the shared Scheduled Tasks runner.

## Static export

Static Site Export is optional portability/deployment tooling. It reuses normal core public rendering and does not replace dynamic database-first operation.

## Compatibility promise

Layout Schema 1 component identifiers documented in [DECLARATIVE-LAYOUTS.md](DECLARATIVE-LAYOUTS.md) are public theme-author APIs for the schema. Bonumark Stream may add new surfaces or components in later releases, but an existing valid theme is not required to adopt them. Undeclared surfaces continue through legacy fallback.
