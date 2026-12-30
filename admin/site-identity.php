<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/../_bonumark_stream/app/appearance.php';
require_once __DIR__ . '/../_bonumark_stream/app/media.php';
require_once __DIR__ . '/../_bonumark_stream/app/pwa.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('manage_appearance');

/** The Media Library images the favicon and the share image can be picked from. */
function bms_site_identity_image_media_options(): array
{
    $items = bms_media_list(200, '', 'active');
    return array_values(array_filter($items, static function (array $media): bool {
        return bms_site_identity_image_is_usable($media);
    }));
}

function bms_site_identity_uploaded_favicon_present(array $file): bool
{
    return isset($file['error']) && (int)$file['error'] !== UPLOAD_ERR_NO_FILE;
}

function bms_site_identity_validate_favicon_upload_name(array $file): void
{
    $name = (string)($file['name'] ?? '');
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
        throw new RuntimeException('Favicons must be JPG, PNG, GIF, or WebP images.');
    }
}

function bms_site_identity_store_image_media(string $kind, array $media): void
{
    if (!bms_site_identity_image_is_usable($media)) {
        throw new RuntimeException('Choose an active image from the Media Library.');
    }
    [$idSetting, $pathSetting] = bms_site_identity_image_settings($kind);
    bms_set_setting($idSetting, (string)(int)($media['id'] ?? 0));
    bms_set_setting($pathSetting, (string)($media['public_path'] ?? ''));
}

/**
 * What to do with the favicon or the share image: the action chosen for it,
 * or 'select' where that stayed at Keep and another picture was picked than
 * the form showed as it opened, in the field $field with _shown after its
 * name. A form without that field, one opened before it was there, keeps the
 * picture; so does one opened before the picture was changed elsewhere.
 */
function bms_site_identity_image_action(string $actionField, string $field): string
{
    $action = (string)($_POST[$actionField] ?? 'keep');
    $picked = max(0, (int)($_POST[$field] ?? 0));
    return $action === 'keep' && isset($_POST[$field . '_shown']) && $picked > 0 && $picked !== (int)$_POST[$field . '_shown'] ? 'select' : $action;
}

// What was typed, for the form that comes back when a save is refused.
$typed = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    $siteName = trim((string)($_POST['site_name'] ?? 'Bonumark Stream'));
    $tagline = bms_sanitize_site_identity_html((string)($_POST['site_tagline'] ?? ''));
    $footer = bms_sanitize_site_identity_html((string)($_POST['site_footer_text'] ?? ''));
    $powered = isset($_POST['show_powered_by']) ? '1' : '0';
    $faviconAction = bms_site_identity_image_action('favicon_action', 'site_favicon_media_id');
    $shareImageAction = bms_site_identity_image_action('share_image_action', 'site_share_image_media_id');
    if ($siteName === '') {
        $siteName = 'Bonumark Stream';
    }
    try {
        // The share image and the favicon are checked first, so a refused
        // image leaves every setting as it was. The share image goes first:
        // checking it uploads nothing.
        $shareImageMedia = null;
        $shareImageMessage = '';
        if ($shareImageAction === 'remove') {
            $shareImageMessage = ' Share image removed.';
        } elseif ($shareImageAction === 'select') {
            $selectedShareImageId = max(0, (int)($_POST['site_share_image_media_id'] ?? 0));
            if ($selectedShareImageId <= 0) {
                throw new RuntimeException('Choose an image from the Media Library or select Keep current share image.');
            }
            $shareImageMedia = bms_media_find($selectedShareImageId);
            if (!is_array($shareImageMedia)) {
                throw new RuntimeException('The selected share image could not be found.');
            }
            if (!bms_site_identity_image_is_usable($shareImageMedia)) {
                throw new RuntimeException('Choose an active image from the Media Library.');
            }
            $shareImageMessage = ' Share image selected.';
        }

        $faviconMedia = null;
        $faviconMessage = '';
        $uploadedFile = is_array($_FILES['site_favicon_file'] ?? null) ? $_FILES['site_favicon_file'] : [];
        if ($uploadedFile && bms_site_identity_uploaded_favicon_present($uploadedFile)) {
            bms_site_identity_validate_favicon_upload_name($uploadedFile);
            $faviconMedia = bms_media_upload($uploadedFile, 'Site favicon', 'Site favicon used for browser tabs, saved bookmarks, and installed app icons.', ['generate_derivatives' => false]);
            $faviconMessage = ' Favicon uploaded.';
        } elseif ($faviconAction === 'upload') {
            throw new RuntimeException('Choose a favicon image to upload, or select Keep current favicon.');
        } elseif ($faviconAction === 'remove') {
            $faviconMessage = ' Favicon removed.';
        } elseif ($faviconAction === 'select') {
            $selectedId = max(0, (int)($_POST['site_favicon_media_id'] ?? 0));
            if ($selectedId <= 0) {
                throw new RuntimeException('Choose an image from the Media Library or select Keep current favicon.');
            }
            $faviconMedia = bms_media_find($selectedId);
            if (!is_array($faviconMedia)) {
                throw new RuntimeException('The selected favicon image could not be found.');
            }
            $faviconMessage = ' Favicon selected.';
        }
        if ($faviconMedia !== null && !bms_site_identity_image_is_usable($faviconMedia)) {
            throw new RuntimeException('Choose an active image from the Media Library.');
        }

        // Only what was changed in this form is stored: a tab left open keeps
        // what another one saved since.
        bms_set_changed_settings(['site_name' => $siteName, 'site_tagline' => $tagline, 'site_footer_text' => $footer, 'show_powered_by' => $powered]);
        if ($faviconMedia !== null) {
            bms_site_identity_store_image_media('favicon', $faviconMedia);
            $faviconView = bms_site_favicon_view_data();
            if (!empty($faviconView['id']) && empty($faviconView['is_square'])) {
                bms_flash('Favicon saved. For best browser and mobile results, use a square image.', 'info');
            }
        } elseif ($faviconAction === 'remove') {
            bms_set_setting('site_favicon_media_id', '0');
            bms_set_setting('site_favicon_path', '');
        }
        if ($faviconMedia !== null && ($tooLarge = bms_pwa_favicon_too_large_message()) !== '') {
            bms_flash($tooLarge, 'warning');
        }
        if ($shareImageMedia !== null) {
            bms_site_identity_store_image_media('share_image', $shareImageMedia);
        } elseif ($shareImageAction === 'remove') {
            bms_set_setting('site_share_image_media_id', '0');
            bms_set_setting('site_share_image_path', '');
        }

        bms_flash('Site identity saved. Dynamic public routes and admin pages use the updated identity immediately.' . $faviconMessage . $shareImageMessage, 'success');
        bms_redirect(bms_admin_url('site-identity.php'));
    } catch (Throwable $e) {
        bms_log_admin_exception('site-identity', $e);

        bms_admin_flash_exception($e, 'Could not save site identity. Please try again.');
        $typed = $_POST;
    }
}

$currentFavicon = bms_site_favicon_view_data();
$currentFaviconMedia = is_array($currentFavicon['media'] ?? null) ? $currentFavicon['media'] : null;
$imageOptions = bms_site_identity_image_media_options();
$currentFaviconId = (int)($currentFavicon['id'] ?? 0);
$currentShareImage = bms_site_identity_image_view_data('share_image');
$currentShareImageMedia = is_array($currentShareImage['media'] ?? null) ? $currentShareImage['media'] : null;
$currentShareImageId = (int)($currentShareImage['id'] ?? 0);
$shareImageReady = (string)($currentShareImage['url'] ?? '') !== '';

$siteNameValue = $typed !== null ? (string)($typed['site_name'] ?? '') : (string)bms_setting_or_config('site_name');
$siteTaglineValue = $typed !== null ? (string)($typed['site_tagline'] ?? '') : bms_site_identity_field_text((string)bms_setting_or_config('site_tagline'));
$siteFooterValue = $typed !== null ? (string)($typed['site_footer_text'] ?? '') : bms_site_identity_field_text(bms_site_footer_text());
$poweredByEnabled = $typed !== null ? isset($typed['show_powered_by']) : bms_show_powered_by();
// The pictures the form shows as picked: the current ones, where the list has
// them, and after a refused save the ones picked in it.
$optionIds = array_map(static fn(array $media): int => (int)($media['id'] ?? 0), $imageOptions);
$listed = static fn(int $id): int => in_array($id, $optionIds, true) ? $id : 0;
// What it showed as it opened: a form that comes back goes on from there, so
// an older tab changes and picks nothing by it. One without the field had
// picked what it holds, and one that doesn't say what its texts were, as one
// opened before an upgrade, changes them all.
$shownTexts = $typed === null
    ? ['site_name' => $siteNameValue, 'site_tagline' => $siteTaglineValue, 'site_footer_text' => $siteFooterValue, 'show_powered_by' => $poweredByEnabled]
    : array_filter((array)($typed['shown'] ?? []), 'is_string');
$shown = static fn(string $field, int $current): int => $typed === null ? $listed($current) : (int)($typed[$field . '_shown'] ?? $typed[$field] ?? 0);
$pickedFaviconId = $listed((int)($typed['site_favicon_media_id'] ?? $currentFaviconId));
$pickedShareImageId = $listed((int)($typed['site_share_image_media_id'] ?? $currentShareImageId));
$faviconActionValue = (string)($typed['favicon_action'] ?? 'keep');
$shareImageActionValue = (string)($typed['share_image_action'] ?? 'keep');
$chosen = static fn(string $value, string $current): string => $value === $current ? ' selected' : '';
$faviconReady = (string)($currentFavicon['url'] ?? '') !== '';
$faviconTooLarge = bms_pwa_favicon_too_large_message();

bms_admin_header('Site Identity', [
    ['label' => 'Themes', 'href' => bms_admin_url('theme.php'), 'style' => 'secondary'],
]);
?>
<div class="appearance-detail">
<p class="meta settings-detail-intro">Set the public site name, footer, favicon and share image.</p>

<form method="post" enctype="multipart/form-data" class="appearance-identity-form">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
  <?= bms_settings_shown_inputs($shownTexts) ?>
  <input type="hidden" name="site_favicon_media_id_shown" value="<?= $shown('site_favicon_media_id', $currentFaviconId) ?>">
  <input type="hidden" name="site_share_image_media_id_shown" value="<?= $shown('site_share_image_media_id', $currentShareImageId) ?>">
  <div class="appearance-identity-layout">
    <section class="panel appearance-identity-copy-panel">
      <div class="appearance-section-heading">
        <div>
          <h2>Name and describe the site.</h2>
          <p class="meta">Keep these values broad enough to work in the homepage header, browser chrome, and footer.</p>
        </div>
      </div>

      <div class="appearance-field-list">
        <div class="appearance-field-card">
          <label for="site_name">Site name</label>
          <input type="text" id="site_name" name="site_name" value="<?= htmlspecialchars($siteNameValue, ENT_QUOTES, 'UTF-8') ?>" maxlength="160" required>
          <p class="field-help">The primary public name and browser-title identity.</p>
        </div>
        <div class="appearance-field-card">
          <label for="site_tagline">Tagline</label>
          <input type="text" id="site_tagline" name="site_tagline" value="<?= htmlspecialchars($siteTaglineValue, ENT_QUOTES, 'UTF-8') ?>" maxlength="500">
          <p class="field-help">Optional public description. Plain text and safe links are allowed.</p>
        </div>
        <div class="appearance-field-card">
          <label for="site_footer_text">Footer text</label>
          <input type="text" id="site_footer_text" name="site_footer_text" value="<?= htmlspecialchars($siteFooterValue, ENT_QUOTES, 'UTF-8') ?>" maxlength="500" placeholder="Optional footer line">
          <p class="field-help">Optional footer copy. Plain text and safe links are allowed.</p>
        </div>
      </div>

      <label class="appearance-toggle-card appearance-credit-toggle">
        <input type="checkbox" name="show_powered_by" value="1" <?= $poweredByEnabled ? 'checked' : '' ?>>
        <span><strong>Show Bonumark publishing credit</strong><small>Add “Published with Bonumark Stream.” to the public footer.</small></span>
      </label>
    </section>

    <aside class="panel appearance-favicon-panel">
      <div class="appearance-section-heading">
        <div>
          <h2>Browser and app identity.</h2>
          <p class="meta">Use one clear square image for browser tabs, bookmarks, Apple touch icons, and installed app icons.</p>
        </div>
      </div>

      <div class="appearance-favicon-current">
        <?php if ($faviconReady): ?>
          <img src="<?= htmlspecialchars((string)$currentFavicon['url'], ENT_QUOTES, 'UTF-8') ?>" alt="Current favicon preview" width="96" height="96">
        <?php else: ?>
          <span class="appearance-favicon-fallback" aria-hidden="true">B</span>
        <?php endif; ?>
        <div>
          <strong>Current favicon: <?= htmlspecialchars((string)($currentFaviconMedia['original_filename'] ?? $currentFaviconMedia['filename'] ?? ($faviconReady ? 'Selected image' : 'Default Bonumark mark')), ENT_QUOTES, 'UTF-8') ?></strong>
          <?php if (!empty($currentFavicon['width']) && !empty($currentFavicon['height'])): ?>
            <small><?= (int)$currentFavicon['width'] ?> × <?= (int)$currentFavicon['height'] ?><?= !empty($currentFavicon['is_square']) ? ' · square' : ' · not square' ?></small>
          <?php endif; ?>
        </div>
      </div>
      <?php if ($faviconTooLarge !== ''): ?><div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Warning</strong><p><?= htmlspecialchars($faviconTooLarge, ENT_QUOTES, 'UTF-8') ?></p></div></div></div><?php endif; ?>

      <div class="appearance-field-list appearance-favicon-controls">
        <div class="appearance-field-card">
          <label for="favicon_action">Favicon action</label>
          <select id="favicon_action" name="favicon_action" autocomplete="off">
            <option value="keep"<?= $chosen('keep', $faviconActionValue) ?>>Keep current favicon</option>
            <option value="select"<?= $chosen('select', $faviconActionValue) ?>>Use a Media Library image</option>
            <option value="upload"<?= $chosen('upload', $faviconActionValue) ?>>Upload a new image</option>
            <option value="remove"<?= $chosen('remove', $faviconActionValue) ?>>Remove favicon</option>
          </select>
        </div>
        <div class="appearance-field-card">
          <label for="site_favicon_media_id">Media Library image</label>
          <select id="site_favicon_media_id" name="site_favicon_media_id" autocomplete="off">
            <option value="0">Choose an image</option>
            <?php foreach ($imageOptions as $media): ?>
              <?php
                $mediaId = (int)($media['id'] ?? 0);
                $label = trim((string)($media['original_filename'] ?? $media['filename'] ?? ('Media #' . $mediaId)));
                $width = (int)($media['width'] ?? 0);
                $height = (int)($media['height'] ?? 0);
                if ($width > 0 && $height > 0) { $label .= ' (' . $width . ' × ' . $height . ')'; }
              ?>
              <option value="<?= $mediaId ?>" <?= $mediaId === $pickedFaviconId ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="appearance-field-card">
          <label for="site_favicon_file">Upload favicon image</label>
          <input id="site_favicon_file" type="file" name="site_favicon_file" accept="image/jpeg,image/png,image/gif,image/webp">
          <p class="field-help">JPG, PNG, GIF, or WebP. Use a square image, preferably at least 512 × 512.</p>
        </div>
      </div>
    </aside>

    <aside class="panel appearance-favicon-panel appearance-share-image-panel">
      <div class="appearance-section-heading">
        <h2>Link preview image.</h2>
      </div>

      <div class="appearance-favicon-current appearance-share-image-current">
        <?php if ($shareImageReady): ?>
          <img src="<?= htmlspecialchars((string)$currentShareImage['url'], ENT_QUOTES, 'UTF-8') ?>" alt="Current share image preview" width="160" height="84">
        <?php endif; ?>
        <div>
          <strong>Current share image: <?= htmlspecialchars((string)($currentShareImageMedia['original_filename'] ?? $currentShareImageMedia['filename'] ?? ($shareImageReady ? 'Selected image' : 'None')), ENT_QUOTES, 'UTF-8') ?></strong>
          <?php if (!empty($currentShareImage['width']) && !empty($currentShareImage['height'])): ?>
            <small><?= (int)$currentShareImage['width'] ?> × <?= (int)$currentShareImage['height'] ?></small>
          <?php endif; ?>
        </div>
      </div>

      <div class="appearance-field-list appearance-favicon-controls">
        <div class="appearance-field-card">
          <label for="share_image_action">Share image action</label>
          <select id="share_image_action" name="share_image_action" autocomplete="off">
            <option value="keep"<?= $chosen('keep', $shareImageActionValue) ?>>Keep current share image</option>
            <option value="select"<?= $chosen('select', $shareImageActionValue) ?>>Use a Media Library image</option>
            <option value="remove"<?= $chosen('remove', $shareImageActionValue) ?>>Remove share image</option>
          </select>
        </div>
        <div class="appearance-field-card">
          <label for="site_share_image_media_id">Media Library image</label>
          <select id="site_share_image_media_id" name="site_share_image_media_id" autocomplete="off" aria-describedby="site_share_image_help">
            <option value="0">Choose an image</option>
            <?php foreach ($imageOptions as $media): ?>
              <?php
                $mediaId = (int)($media['id'] ?? 0);
                $label = trim((string)($media['original_filename'] ?? $media['filename'] ?? ('Media #' . $mediaId)));
                $width = (int)($media['width'] ?? 0);
                $height = (int)($media['height'] ?? 0);
                if ($width > 0 && $height > 0) { $label .= ' (' . $width . ' × ' . $height . ')'; }
              ?>
              <option value="<?= $mediaId ?>" <?= $mediaId === $pickedShareImageId ? 'selected' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
          </select>
          <p class="field-help" id="site_share_image_help">Shown when a page without its own image is shared on social sites. 1200 × 630 works best.</p>
        </div>
      </div>
    </aside>
  </div>

  <div class="panel appearance-save-bar">
    <div><strong>Save public identity</strong><span>Dynamic routes and admin chrome update immediately.</span></div>
    <button type="submit">Save site identity</button>
  </div>
</form>
</div>
<?php bms_admin_footer(); ?>
