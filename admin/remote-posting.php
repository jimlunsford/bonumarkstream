<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/api.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('manage_settings');

function bms_admin_api_token_state(array $token): string
{
    $status = (string)($token['status'] ?? 'active');
    if ($status !== 'active') {
        return $status;
    }
    return bms_api_token_expired($token) ? 'expired' : 'active';
}

$newPlainToken = '';
$newTokenName = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save_settings') {
            $enabled = !empty($_POST['remote_posting_enabled']) ? '1' : '0';
            $directPublish = !empty($_POST['remote_posting_direct_publish_enabled']) ? '1' : '0';
            $defaultStatus = strtolower(trim((string)($_POST['remote_posting_default_status'] ?? 'draft')));
            $defaultStatus = $defaultStatus === 'published' ? 'published' : 'draft';
            if ($directPublish !== '1') {
                $defaultStatus = 'draft';
            }
            $confirmationRequired = !empty($_POST['remote_posting_publish_confirmation_required']) ? '1' : '0';
            $rateLimit = max(5, min(600, (int)($_POST['remote_posting_rate_limit_per_minute'] ?? 60)));
            $remoteMediaUpload = !empty($_POST['remote_media_upload_enabled']) ? '1' : '0';
            // Turning on the Remote API, direct publishing or remote image
            // uploads, or turning off publish confirmation, needs the
            // account's current password, as an email change does. Turning
            // any of them back, the default status and the rate limit don't.
            $widens = ($enabled === '1' && (string)bms_setting_or_config('remote_posting_enabled') !== '1')
                || ($directPublish === '1' && !bms_api_direct_publish_enabled())
                || ($remoteMediaUpload === '1' && !bms_api_remote_media_upload_enabled())
                || ($confirmationRequired === '0' && bms_api_publish_confirmation_required());
            if ($widens) {
                bms_check_current_password(bms_current_user(), (string)($_POST['current_password'] ?? ''), 'Enter your current password to turn on the Remote API, direct publishing or remote image uploads, or to turn off publish confirmation. Nothing was changed.');
            }
            bms_set_setting('remote_posting_enabled', $enabled);
            bms_set_setting('remote_posting_direct_publish_enabled', $directPublish);
            bms_set_setting('remote_posting_default_status', $defaultStatus);
            bms_set_setting('remote_posting_publish_confirmation_required', $confirmationRequired);
            bms_set_setting('remote_posting_rate_limit_per_minute', (string)$rateLimit);
            bms_set_setting('remote_media_upload_enabled', $remoteMediaUpload);
            bms_flash('Remote posting settings saved.', 'success');
            bms_redirect(bms_admin_url('remote-posting.php'));
        }
        if ($action === 'create_token') {
            // A new token needs the account's current password; revoking one doesn't.
            $current = bms_current_user();
            bms_check_current_password($current, (string)($_POST['current_password'] ?? ''), 'Enter your current password to create an API token. No token was created.');
            $name = (string)($_POST['token_name'] ?? '');
            $scopes = is_array($_POST['scopes'] ?? null) ? $_POST['scopes'] : [];
            $expiresAt = null;
            $expiresDate = trim((string)($_POST['expires_date'] ?? ''));
            if ($expiresDate !== '') {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $expiresDate . ' 23:59:59');
                if (!$date || $date->format('Y-m-d') !== $expiresDate) {
                    throw new RuntimeException('Enter the expiration date in YYYY-MM-DD format or leave it blank.');
                }
                if ($date->getTimestamp() < time()) {
                    throw new RuntimeException('That expiration date has passed, so the token would never work. Choose today or a later date, or leave it blank. No token was created.');
                }
                $expiresAt = $date->format('Y-m-d H:i:s');
            }
            $createdBy = (int)($current['id'] ?? 0);
            $result = bms_api_create_token($name, $scopes, $expiresAt, $createdBy > 0 ? $createdBy : null);
            $newPlainToken = (string)($result['plain_token'] ?? '');
            $token = is_array($result['token'] ?? null) ? $result['token'] : [];
            $newTokenName = (string)($token['token_name'] ?? $name);
            bms_flash('API token created. Copy it now because Bonumark Stream only shows it once.', 'success');
        }
        if ($action === 'revoke_token') {
            bms_api_revoke_token((int)($_POST['token_id'] ?? 0));
            bms_flash('API token revoked.', 'success');
            bms_redirect(bms_admin_url('remote-posting.php'));
        }
    } catch (Throwable $e) {
        bms_log_admin_exception('remote-posting', $e);
        bms_admin_flash_exception($e, 'Remote posting action failed. Please try again.');
    }
}

$enabled = (string)bms_setting_or_config('remote_posting_enabled') === '1';
$directPublishEnabled = bms_api_direct_publish_enabled();
$defaultStatus = bms_api_default_status();
$publishConfirmationRequired = bms_api_publish_confirmation_required();
$remoteMediaUploadEnabled = bms_api_remote_media_upload_enabled();
$rateLimit = bms_api_rate_limit_per_minute();
$scopeDefinitions = bms_api_token_scope_definitions();
$tokens = bms_api_list_tokens();
$auditLog = bms_api_recent_audit_log(12);
$activeTokens = count(array_filter($tokens, static fn(array $token): bool => bms_admin_api_token_state($token) === 'active'));
$statusEndpoint = bms_site_url('api/v1/status');
$streamPostsEndpoint = bms_site_url('api/v1/stream/posts');
$mediaEndpoint = bms_site_url('api/v1/media');
$mediaImportEndpoint = bms_site_url('api/v1/media/import');

// A separate GET review keeps confirmation usable without JavaScript. The final
// form retains the existing authorized, CSRF-protected POST contract.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['revoke_token'])) {
    $selectedToken = null;
    foreach ($tokens as $candidate) {
        if ((int)$candidate['id'] === (int)$_GET['revoke_token'] && bms_admin_api_token_state($candidate) === 'active') {
            $selectedToken = $candidate;
            break;
        }
    }
    bms_admin_header('Revoke API token');
    ?>
    <section class="panel settings-section-panel">
      <?php if ($selectedToken !== null): ?>
        <h2>Confirm revocation</h2>
        <p>Revoke this API token? Connected clients using it will stop working.</p>
        <p><strong><?= htmlspecialchars((string)$selectedToken['token_name'], ENT_QUOTES, 'UTF-8') ?></strong><br>
        <code><?= htmlspecialchars((string)$selectedToken['token_prefix'] . '…' . (string)$selectedToken['token_hint'], ENT_QUOTES, 'UTF-8') ?></code></p>
        <form method="post" action="<?= htmlspecialchars(bms_admin_url('remote-posting.php'), ENT_QUOTES, 'UTF-8') ?>" class="revocation-confirm-form">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="action" value="revoke_token">
          <input type="hidden" name="token_id" value="<?= (int)$selectedToken['id'] ?>">
          <div class="settings-form-actions">
            <a class="button-link secondary" href="<?= htmlspecialchars(bms_admin_url('remote-posting.php'), ENT_QUOTES, 'UTF-8') ?>">Cancel</a>
            <button type="submit" class="danger">Revoke API token</button>
          </div>
        </form>
      <?php else: ?>
        <h2>API token unavailable</h2>
        <p>This token is no longer available for revocation. Return to the token list to check its current status.</p>
        <a class="button-link secondary" href="<?= htmlspecialchars(bms_admin_url('remote-posting.php'), ENT_QUOTES, 'UTF-8') ?>">Back to API tokens</a>
      <?php endif; ?>
    </section>
    <?php
    bms_admin_footer();
    return;
}

bms_admin_header('Remote Posting', [
    ['label' => 'Tools', 'href' => bms_admin_url('tools.php'), 'style' => 'secondary'],
    ['label' => 'API Status', 'href' => bms_url_path('api/v1/status'), 'style' => 'secondary', 'target' => true],
    ['label' => 'API Documentation', 'href' => bms_url_path('docs/API.md'), 'style' => 'secondary', 'target' => true],
]);
?>
<div class="settings-detail">
<p class="meta settings-detail-intro">Control remote publishing through scoped API tokens and explicit publishing rules.</p>
<p class="meta">API <strong><?= $enabled ? 'enabled' : 'disabled' ?></strong> · <?= (int)$activeTokens ?> active token<?= $activeTokens === 1 ? '' : 's' ?></p>

<?php if ($enabled && $activeTokens === 0): ?><section class="panel settings-attention-panel"><h2 class="heading-flush">The API is enabled without an active token.</h2><p class="meta">No client can authenticate until a scoped token is created. Disable the API if remote access is not currently needed.</p></section><?php endif; ?>

<?php if ($newPlainToken !== ''): ?>
<section class="panel settings-attention-panel"><h2 class="heading-flush">Copy this token now: <?= htmlspecialchars($newTokenName !== '' ? $newTokenName : 'New API Token', ENT_QUOTES, 'UTF-8') ?></h2><p class="meta">Bonumark Stream stores only a hash. This is the only time the full token will be displayed.</p><label for="new_api_token">API token</label><textarea id="new_api_token" class="settings-token-once" rows="3" readonly><?= htmlspecialchars($newPlainToken, ENT_QUOTES, 'UTF-8') ?></textarea></section>
<?php endif; ?>

<div class="settings-workflow-grid">
  <section class="panel settings-section-panel">
    <div class="settings-section-header"><div><h2>Remote access and publishing safety</h2><p class="meta">These rules apply across every API token. Individual tokens still need the matching scopes.</p></div></div>
    <form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="save_settings">
      <div class="settings-option-list">
        <label class="settings-option-card"><input type="checkbox" id="remote_posting_enabled" name="remote_posting_enabled" value="1" <?= $enabled ? 'checked' : '' ?>><span class="settings-option-copy"><strong>Enable the Remote API</strong><small>Keep disabled until a trusted client and a scoped token are ready.</small></span></label>
        <label class="settings-option-card"><input type="checkbox" id="remote_posting_direct_publish_enabled" name="remote_posting_direct_publish_enabled" value="1" <?= $directPublishEnabled ? 'checked' : '' ?>><span class="settings-option-copy"><strong>Allow direct remote publishing</strong><small>When off, remote Stream Posts are saved as drafts. A request to publish or schedule a post is refused with <code>remote_publish_disabled</code>, and no post is created.</small></span></label>
        <label class="settings-option-card"><input type="checkbox" id="remote_posting_publish_confirmation_required" name="remote_posting_publish_confirmation_required" value="1" <?= $publishConfirmationRequired ? 'checked' : '' ?>><span class="settings-option-copy"><strong>Require explicit publish confirmation</strong><small>Recommended. Publishing clients must send <code>confirm_publish: true</code> or <code>confirmation: "publish"</code>.</small></span></label>
        <label class="settings-option-card"><input type="checkbox" id="remote_media_upload_enabled" name="remote_media_upload_enabled" value="1" <?= $remoteMediaUploadEnabled ? 'checked' : '' ?>><span class="settings-option-copy"><strong>Allow remote image uploads</strong><small>Trusted clients with <code>media:upload</code> can upload images or import public image URLs. Other media remains admin-only.</small></span></label>
      </div>
      <div class="settings-field-grid">
        <div class="settings-field-card"><label for="remote_posting_default_status">Default remote post status</label><select id="remote_posting_default_status" name="remote_posting_default_status"><option value="draft" <?= $defaultStatus === 'draft' ? 'selected' : '' ?>>Draft</option><option value="published" <?= $defaultStatus === 'published' ? 'selected' : '' ?> <?= $directPublishEnabled ? '' : 'disabled' ?>>Published</option></select><p class="field-help">Explicit published and scheduled requests still require direct publishing and the publish scope.</p></div>
        <div class="settings-field-card"><label for="remote_posting_rate_limit_per_minute">Rate limit per token per minute</label><input type="number" id="remote_posting_rate_limit_per_minute" name="remote_posting_rate_limit_per_minute" min="5" max="600" value="<?= (int)$rateLimit ?>"><p class="field-help">The requests one token may send to each endpoint in a minute, from 5 to 600. Protects endpoints from loops and abuse.</p></div>
        <div class="settings-field-card"><label for="remote_settings_current_password">Your current password</label><input type="password" id="remote_settings_current_password" name="current_password" autocomplete="current-password"><p class="field-help">Needed only to turn on the Remote API, direct publishing or remote image uploads, or to turn off publish confirmation.</p></div>
      </div>
      <div class="settings-save-bar"><div><strong>Save remote posting settings</strong><p class="meta">The API uses the updated rules immediately.</p></div><button type="submit">Save remote posting settings</button></div>
    </form>
  </section>

  <details class="settings-endpoint-details"><summary>API endpoints</summary>
    <section class="panel settings-section-panel"><h2 class="heading-flush">API routes</h2><p class="meta">Clients authenticate with a Bearer token and use only the routes allowed by their scopes.</p><div class="settings-endpoint-list"><div><span>Status</span><code class="settings-technical-value"><?= htmlspecialchars($statusEndpoint, ENT_QUOTES, 'UTF-8') ?></code></div><div><span>Stream Posts</span><code class="settings-technical-value"><?= htmlspecialchars($streamPostsEndpoint, ENT_QUOTES, 'UTF-8') ?></code></div><div><span>Media upload</span><code class="settings-technical-value"><?= htmlspecialchars($mediaEndpoint, ENT_QUOTES, 'UTF-8') ?></code></div><div><span>Media import</span><code class="settings-technical-value"><?= htmlspecialchars($mediaImportEndpoint, ENT_QUOTES, 'UTF-8') ?></code></div></div></section>
  </details>
</div>

<section class="panel settings-section-panel">
  <div class="settings-section-header"><div><h2>Create a scoped API token</h2><p class="meta">Name the client, grant only the scopes it needs, and set an expiration when practical.</p></div></div>
  <form method="post"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="create_token">
    <div class="settings-field-grid"><div class="settings-field-card"><label for="token_name">Token name</label><input type="text" id="token_name" name="token_name" maxlength="120" placeholder="Example: ChatGPT Action" required></div><div class="settings-field-card"><label for="expires_date">Expiration date, optional</label><input type="date" id="expires_date" name="expires_date" min="<?= htmlspecialchars(date('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>"><p class="field-help">The token expires at the end of this date.</p></div><div class="settings-field-card"><label for="token_current_password">Your current password</label><input type="password" id="token_current_password" name="current_password" autocomplete="current-password" required><p class="field-help">Needed to create a token.</p></div></div>
    <p class="field-label"><strong>Scopes</strong></p><div class="settings-scope-grid"><?php foreach ($scopeDefinitions as $scope => $definition): ?><?php $available = !empty($definition['available']); ?><label class="settings-scope-card <?= $available ? '' : 'is-reserved' ?>"><input type="checkbox" name="scopes[]" value="<?= htmlspecialchars($scope, ENT_QUOTES, 'UTF-8') ?>" <?= $scope === 'status:read' ? 'checked' : '' ?> <?= $available ? '' : 'disabled' ?>><span><strong><?= htmlspecialchars((string)($definition['label'] ?? $scope), ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars((string)($definition['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small></span></label><?php endforeach; ?></div>
    <div class="settings-form-actions"><button type="submit">Create API token</button></div>
  </form>
</section>

<section class="panel settings-section-panel">
  <div class="settings-record-heading"><div><h2 class="heading-flush">Existing API tokens</h2><p class="meta">Full token values cannot be recovered. Revoke a token when a client should lose access.</p></div><span class="static-pill draft"><?= count($tokens) ?> TOKEN<?= count($tokens) === 1 ? '' : 'S' ?></span></div>
  <?php if (!$tokens): ?><div class="settings-empty-state"><h3>No API tokens yet.</h3><p class="meta">Create a scoped token when a trusted client is ready to connect.</p></div><?php else: ?>
  <div class="settings-record-header settings-token-record"><span>Token</span><span>Scopes</span><span>Status</span><span>Use and expiration</span><span>Action</span></div><div class="settings-record-list"><?php foreach ($tokens as $token): ?><?php $status = bms_admin_api_token_state($token); ?>
    <article class="settings-token-record">
      <div class="settings-record-cell is-primary"><span class="settings-mobile-label">Token</span><strong><?= htmlspecialchars((string)($token['token_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong><code><?= htmlspecialchars((string)($token['token_prefix'] ?? ''), ENT_QUOTES, 'UTF-8') ?>…<?= htmlspecialchars((string)($token['token_hint'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code><small class="meta">Created <?= htmlspecialchars(bms_format_stored_datetime((string)($token['created_at'] ?? '')), ENT_QUOTES, 'UTF-8') ?></small></div>
      <div class="settings-record-cell"><span class="settings-mobile-label">Scopes</span><?= htmlspecialchars(bms_api_scope_labels($token['scopes'] ?? []), ENT_QUOTES, 'UTF-8') ?></div>
      <div class="settings-record-cell"><span class="settings-mobile-label">Status</span><span class="static-pill <?= $status === 'active' ? 'generated' : 'draft' ?>"><?= htmlspecialchars(strtoupper($status), ENT_QUOTES, 'UTF-8') ?></span></div>
      <div class="settings-record-cell"><span class="settings-mobile-label">Use and expiration</span><small>Last used: <?= htmlspecialchars(bms_format_stored_datetime((string)($token['last_used_at'] ?? '')) ?: 'Never', ENT_QUOTES, 'UTF-8') ?></small><br><small>Expires: <?= htmlspecialchars(bms_format_stored_datetime((string)($token['expires_at'] ?? ''), bms_site_timezone()) ?: 'Never', ENT_QUOTES, 'UTF-8') ?></small></div>
      <div class="settings-record-actions"><span class="settings-mobile-label">Action</span><?php if ($status === 'active'): ?><a class="button-link secondary danger" href="<?= htmlspecialchars(bms_admin_url('remote-posting.php?revoke_token=' . (int)($token['id'] ?? 0)), ENT_QUOTES, 'UTF-8') ?>">Revoke</a><?php else: ?><span class="meta">No action</span><?php endif; ?></div>
    </article><?php endforeach; ?></div><?php endif; ?>
</section>

<section class="panel settings-section-panel">
  <div class="settings-record-heading"><div><h2 class="heading-flush">Recent API activity</h2><p class="meta">The latest authenticated and failed API events are retained for review.</p></div><span class="static-pill draft"><?= count($auditLog) ?> EVENT<?= count($auditLog) === 1 ? '' : 'S' ?></span></div>
  <?php if (!$auditLog): ?><div class="settings-empty-state"><h3>No API activity logged yet.</h3><p class="meta">Events appear after clients begin using the API.</p></div><?php else: ?>
  <div class="settings-record-header settings-audit-record"><span>Time</span><span>Event</span><span>Token</span><span>Status</span><span>Route</span><span>Message</span></div><div class="settings-record-list"><?php foreach ($auditLog as $event): ?>
    <article class="settings-audit-record"><div class="settings-record-cell"><span class="settings-mobile-label">Time</span><?= htmlspecialchars(bms_format_stored_datetime((string)($event['created_at'] ?? '')), ENT_QUOTES, 'UTF-8') ?></div><div class="settings-record-cell"><span class="settings-mobile-label">Event</span><?= htmlspecialchars((string)($event['event'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div><div class="settings-record-cell"><span class="settings-mobile-label">Token</span><?= htmlspecialchars((string)($event['token_name'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') ?></div><div class="settings-record-cell"><span class="settings-mobile-label">Status</span><span class="static-pill <?= !empty($event['success']) ? 'generated' : 'warning' ?>"><?= !empty($event['success']) ? 'SUCCESS' : 'FAILED' ?> <?= (int)($event['status_code'] ?? 0) ?></span></div><div class="settings-record-cell"><span class="settings-mobile-label">Route</span><code class="settings-technical-value"><?= htmlspecialchars((string)($event['route'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code></div><div class="settings-record-cell"><span class="settings-mobile-label">Message</span><?= htmlspecialchars((string)($event['message'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div></article>
  <?php endforeach; ?></div><?php endif; ?>
</section>
</div>
<?php bms_admin_footer(); ?>
