# Bonumark Stream Themes

Bonumark Stream themes are code-free presentation packages.

Midnight Ledger is the single bundled/default theme and the working legacy CSS-only example. Its manifest, documentation, and layouts are in `_bonumark_stream/themes/default/`; its CSS and screenshot are in `assets/themes/default/assets/`, the folder browsers load them from. Site owners may install additional third-party themes from Admin → Settings → Themes without changing Bonumark core.

To create a traditional CSS-only theme, copy `_bonumark_stream/themes/default/`, copy `assets/themes/default/assets/` into the copy as its `assets/` folder, rename the folder and slug, update `theme.json`, replace the screenshot, edit the CSS, zip the folder, and upload it with Install Theme in Admin → Settings → Themes.

To create a Declarative Layout theme, use the same code-free theme package rules and follow `docs/DECLARATIVE-LAYOUTS.md` for Layout Schema 1, private `layouts/*.json`, supported surfaces, core component identifiers, validation, and fallback behavior.

Themes may include metadata, settings, CSS, images, fonts, screenshots, documentation, and explicitly declared private layout JSON. Themes may not include PHP, JavaScript, arbitrary HTML, route handlers, database writes, permission logic, server config files, symlinks, expressions, callbacks, or application behavior.

Theme asset URLs carry a fingerprint of the file, so an edited stylesheet or screenshot gets a new address without a version change. Fonts and images a stylesheet loads with `url()` have none: give an edited one a new file name. Bump the theme version whenever presentation assets or layout files change, so owners can tell releases apart.
