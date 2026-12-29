<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/../_bonumark_stream/app/appearance.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('manage_appearance');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    $action = (string)($_POST['theme_action'] ?? '');
    $slug = bms_theme_slug((string)($_POST['slug'] ?? 'default'));

    try {
        if ($action === 'activate') {
            $theme = bms_activate_public_theme($slug);
            bms_flash('Theme activated: ' . (string)($theme['name'] ?? $slug) . '. Dynamic public routes use the new theme immediately; use Static Site Export only when you want a portable HTML copy.', 'success');
            bms_redirect(bms_admin_url('theme.php'));
        }
        throw new RuntimeException('Unknown theme action.');
    } catch (Throwable $e) {
        bms_log_admin_exception('theme', $e);

        bms_admin_flash_exception($e, 'The requested action could not be completed. Please try again.');
        bms_redirect(bms_admin_url('theme.php'));
    }
}

$activePackage = bms_active_public_theme_slug();
$packages = bms_public_theme_packages();
$discoveryIssues = bms_public_theme_discovery_issues();
$themeCount = count($packages);
$readyThemeCount = 0;
foreach ($packages as $themePackage) {
    $packageHealth = is_array($themePackage['health'] ?? null)
        ? $themePackage['health']
        : bms_public_theme_package_health($themePackage);
    if (!empty($packageHealth['valid'])) {
        $readyThemeCount++;
    }
}
$activeThemeName = (string)($packages[$activePackage]['name'] ?? $activePackage);
$notLoaded = bms_public_theme_not_loaded();

bms_admin_header('Themes', [
    ['label' => 'Install Theme', 'href' => bms_admin_url('theme-install.php'), 'style' => 'primary'],
]);
?>
<div class="appearance-detail">
<p class="meta settings-detail-intro">Choose the public site presentation. Themes do not change Admin appearance.</p>
<p class="meta">Active: <strong><?= htmlspecialchars($activeThemeName, ENT_QUOTES, 'UTF-8') ?></strong> · <?= (int)$themeCount ?> installed</p>
<?php if ($notLoaded !== null): ?>
<div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong><?= htmlspecialchars($notLoaded['name'], ENT_QUOTES, 'UTF-8') ?> is chosen, but the site can't use it.</strong><p><?= htmlspecialchars(implode(' ', $notLoaded['errors']), ENT_QUOTES, 'UTF-8') ?></p></div></div></div>
<?php endif; ?>

<?php if ($discoveryIssues): ?>
  <section class="panel appearance-attention-panel">
    <div>
      <h2 class="heading-flush">Some theme folders cannot load.</h2>
      <p class="meta">Bonumark found folders under <code>_bonumark_stream/themes/</code> that do not meet the theme package contract.</p>
    </div>
    <ul class="appearance-issue-list">
      <?php foreach ($discoveryIssues as $issue): ?>
        <li><strong><?= htmlspecialchars((string)($issue['slug'] ?? 'theme'), ENT_QUOTES, 'UTF-8') ?></strong><span><?= htmlspecialchars((string)($issue['message'] ?? 'Invalid theme.'), ENT_QUOTES, 'UTF-8') ?></span></li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>

<section class="appearance-theme-grid" aria-label="Installed themes">
  <?php foreach ($packages as $key => $theme): ?>
    <?php
      $slug = bms_theme_slug($key);
      $screenshotUrl = bms_public_theme_screenshot_url($theme);
      $health = is_array($theme['health'] ?? null) ? $theme['health'] : bms_public_theme_package_health($theme);
      $summary = bms_public_theme_manager_summary($theme);
      $isActive = $slug === $activePackage;
      $isValidTheme = !empty($summary['valid']);
      $deleteStatus = bms_public_theme_delete_status($slug);
      $canDeleteTheme = !empty($deleteStatus['can_delete']);
      $healthErrors = is_array($health['errors'] ?? null) ? $health['errors'] : [];
      $healthWarnings = is_array($health['warnings'] ?? null) ? $health['warnings'] : [];
    ?>
    <article class="panel appearance-theme-card <?= $isActive ? 'is-active' : '' ?> <?= !$isValidTheme ? 'has-errors' : '' ?>">
      <div class="appearance-theme-preview">
        <?php if ($screenshotUrl !== ''): ?>
          <img src="<?= htmlspecialchars($screenshotUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars((string)($theme['name'] ?? $slug), ENT_QUOTES, 'UTF-8') ?> screenshot">
        <?php else: ?>
          <div class="appearance-theme-preview-empty"><span>No screenshot</span></div>
        <?php endif; ?>
        <div class="appearance-theme-status">
          <?php if ($isActive): ?><span class="status-pill published">Active</span><?php endif; ?>
          <span class="status-pill <?= $isValidTheme ? 'published' : 'trash' ?>"><?= htmlspecialchars((string)($health['label'] ?? ($isValidTheme ? 'Ready' : 'Not ready')), ENT_QUOTES, 'UTF-8') ?></span>
          <?php if ($healthWarnings): ?><span class="status-pill draft"><?= count($healthWarnings) ?> warning<?= count($healthWarnings) === 1 ? '' : 's' ?></span><?php endif; ?>
        </div>
      </div>

      <div class="appearance-theme-body">
        <div class="appearance-theme-title-row">
          <div>
            <h2 class="heading-flush"><?= htmlspecialchars((string)($theme['name'] ?? $slug), ENT_QUOTES, 'UTF-8') ?></h2>
          </div>
          <code><?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?></code>
        </div>
        <p class="meta appearance-theme-description"><?= htmlspecialchars((string)($theme['description'] ?? 'A Bonumark Stream public theme.'), ENT_QUOTES, 'UTF-8') ?></p>
        <dl class="appearance-theme-facts">
          <div><dt>Version</dt><dd><?= htmlspecialchars((string)($theme['version'] ?? '1.0.0'), ENT_QUOTES, 'UTF-8') ?></dd></div>
          <div><dt>Author</dt><dd><?= htmlspecialchars((string)($theme['author'] ?? 'Bonumark'), ENT_QUOTES, 'UTF-8') ?></dd></div>
          <div><dt>Renderer</dt><dd><?= htmlspecialchars((string)($summary['renderer'] ?? 'Legacy Core Renderer'), ENT_QUOTES, 'UTF-8') ?></dd></div>
          <div><dt>Assets</dt><dd><?= (int)($summary['asset_total'] ?? 0) ?></dd></div>
          <div><dt>Settings</dt><dd><?= (int)($summary['setting_total'] ?? 0) ?></dd></div>
          <div><dt>Layouts</dt><dd><?= (int)($summary['layout_total'] ?? 0) ?></dd></div>
        </dl>
        <?php if ($healthErrors): ?>
          <ul class="appearance-issue-list compact">
            <?php foreach ($healthErrors as $error): ?><li><span><?= htmlspecialchars((string)$error, ENT_QUOTES, 'UTF-8') ?></span></li><?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>

      <footer class="appearance-theme-actions">
        <a class="button-link secondary" href="<?= htmlspecialchars(bms_admin_url('theme-details.php?slug=' . rawurlencode($slug)), ENT_QUOTES, 'UTF-8') ?>">View Details</a>
        <?php if (!$isActive && $isValidTheme): ?>
          <form method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="theme_action" value="activate">
            <input type="hidden" name="slug" value="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit">Activate</button>
          </form>
        <?php elseif ($isActive): ?>
          <a class="button-link secondary" href="<?= htmlspecialchars(bms_admin_url('theme-settings.php'), ENT_QUOTES, 'UTF-8') ?>">Edit Settings</a>
        <?php else: ?>
          <span class="field-help">Fix validation before activation.</span>
        <?php endif; ?>
        <?php if ($canDeleteTheme): ?>
          <a class="button-link danger-link" href="<?= htmlspecialchars(bms_admin_url('theme-delete.php?slug=' . rawurlencode($slug)), ENT_QUOTES, 'UTF-8') ?>">Delete</a>
        <?php endif; ?>
      </footer>
    </article>
  <?php endforeach; ?>
</section>

</div>
<?php bms_admin_footer(); ?>
