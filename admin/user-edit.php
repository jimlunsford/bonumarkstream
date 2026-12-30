<?php
require_once __DIR__ . '/../_bonumark_stream/app/profiles.php';
require_once __DIR__ . '/../_bonumark_stream/app/registration.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('manage_users');

$userId = (int)bms_request_text($_GET, 'id', bms_request_text($_POST, 'user_id', '0'));
$user = $userId > 0 ? bms_find_user_by_id_any($userId) : null;
if (!$user) {
    bms_flash('Account was not found.', 'error');
    bms_redirect(bms_admin_url('users.php'));
}

$currentUser = bms_current_user();
$currentUserId = (int)($currentUser['id'] ?? 0);
$isCurrentUser = (int)($user['id'] ?? 0) === $currentUserId;
$reassignTargets = bms_user_delete_reassign_targets((int)($user['id'] ?? 0));
$defaultReassignId = 0;
foreach ($reassignTargets as $target) {
    if ((int)($target['id'] ?? 0) === $currentUserId) {
        $defaultReassignId = $currentUserId;
        break;
    }
}
if ($defaultReassignId === 0 && !empty($reassignTargets)) {
    $defaultReassignId = (int)($reassignTargets[0]['id'] ?? 0);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    $action = bms_request_text($_POST, 'action');
    try {
        if ($action === 'update_account') {
            $user = bms_admin_update_user_account(
                $userId,
                bms_request_text($_POST, 'username'),
                bms_request_text($_POST, 'display_name'),
                bms_request_text($_POST, 'email'),
                bms_normalize_role((string)($user['role'] ?? 'commenter')),
                bms_request_text($_POST, 'status', 'active'),
                bms_request_text($_POST, 'profile_visibility', 'public'),
                !empty($_POST['email_verified']),
                bms_request_text($_POST, 'current_password')
            );
            bms_flash('Account updated.', 'success');
            bms_redirect(bms_admin_url('user-edit.php?id=' . $userId));
        }

        if ($action === 'reset_password') {
            bms_admin_reset_user_password(
                $userId,
                bms_request_text($_POST, 'new_password'),
                bms_request_text($_POST, 'confirm_password'),
                bms_request_text($_POST, 'reset_current_password')
            );
            bms_flash($isCurrentUser
                ? 'Password reset. Every other device signed in to your account is signed out; this browser stays signed in.'
                : 'Password reset. Every device signed in to this account is signed out. Share the temporary password securely.', 'success');
            bms_redirect(bms_admin_url('user-edit.php?id=' . $userId . '#reset-password'));
        }

        if ($action === 'delete_user') {
            $trashComments = bms_request_text($_POST, 'comments_action') === 'trash';
            $deleted = bms_admin_delete_user(
                $userId,
                (int)bms_request_text($_POST, 'reassign_to', '0'),
                bms_request_text($_POST, 'confirm_username'),
                $trashComments
            );
            $comments = $deleted['comments'] === 1 ? 'Its comment' : 'Its ' . $deleted['comments'] . ' comments';
            bms_flash('Account deleted. ' . match (true) {
                $deleted['comments'] < 1 => 'Its records now belong to ' . $deleted['name'] . '.',
                $trashComments => $comments . ($deleted['comments'] === 1 ? ' is' : ' are') . ' in Trash, and its other records now belong to ' . $deleted['name'] . '.',
                default => $comments . ' and its other records now belong to ' . $deleted['name'] . '.',
            }, 'success');
            bms_redirect(bms_admin_url('users.php'));
        }

        bms_flash('Unknown account management action.', 'error');
        bms_redirect(bms_admin_url('user-edit.php?id=' . $userId));
    } catch (Throwable $e) {
        bms_log_admin_exception('user-edit', $e);

        bms_admin_flash_exception($e, 'The requested action could not be completed. Please try again.');
        bms_redirect(bms_admin_url('user-edit.php?id=' . $userId));
    }
}

function bms_admin_user_count_rows(int $userId): array
{
    $counts = ['stream_posts' => 0, 'comments' => 0, 'comments_kept' => 0, 'media' => 0];
    try {
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('posts') . ' WHERE author_id = :id');
        $stmt->execute(['id' => $userId]);
        $counts['stream_posts'] = (int)$stmt->fetchColumn();
    } catch (Throwable $e) {}
    try {
        $stmt = bms_db()->prepare('SELECT COUNT(*), COUNT(CASE WHEN status <> \'trash\' THEN 1 END) FROM ' . bms_table('comments') . ' WHERE user_id = :id');
        $stmt->execute(['id' => $userId]);
        [$counts['comments'], $counts['comments_kept']] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
    } catch (Throwable $e) {}
    try {
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('media') . ' WHERE uploaded_by = :id');
        $stmt->execute(['id' => $userId]);
        $counts['media'] = (int)$stmt->fetchColumn();
    } catch (Throwable $e) {}
    return $counts;
}

$counts = bms_admin_user_count_rows((int)($user['id'] ?? 0));
$pendingEmail = bms_account_pending_email($user);
$viewProfileUrl = bms_public_profile_url_for_user($user);

bms_admin_header('Edit Account', [
    ['label' => 'Accounts', 'href' => bms_admin_url('users.php'), 'style' => 'secondary'],
    ['label' => 'View Profile', 'href' => $viewProfileUrl, 'style' => 'secondary', 'target' => true],
]);
?>
<section class="panel page-intro-panel">
  <h2><bdi><?= htmlspecialchars((string)($user['display_name'] ?? $user['username'] ?? 'Account'), ENT_QUOTES, 'UTF-8') ?></bdi></h2>
  <p class="meta">Edit account details, reset the password, and manage account deletion from one place.</p>
</section>

<section class="panel">
  <div class="info-grid">
    <div class="info-card"><strong>Account type</strong><p><?= htmlspecialchars(bms_role_label((string)($user['role'] ?? 'commenter')), ENT_QUOTES, 'UTF-8') ?></p></div>
    <div class="info-card"><strong>Status</strong><p><?= htmlspecialchars(bms_user_status_label((string)($user['status'] ?? 'active')), ENT_QUOTES, 'UTF-8') ?></p></div>
    <div class="info-card"><strong>Email</strong><p><?= trim((string)($user['email_verified_at'] ?? '')) !== '' ? 'Verified' : 'Not verified' ?></p></div>
  </div>
</section>

<section class="panel settings-panel">
  <h2>Account details</h2>
  <form method="post" class="settings-form">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="update_account">
    <input type="hidden" name="user_id" value="<?= (int)($user['id'] ?? 0) ?>">

    <label for="username">Username</label>
    <input id="username" name="username" type="text" value="<?= htmlspecialchars((string)($user['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>

    <label for="display_name">Display name</label>
    <input id="display_name" name="display_name" type="text" value="<?= htmlspecialchars((string)($user['display_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>

    <label for="email">Email</label>
    <input id="email" name="email" type="email" value="<?= htmlspecialchars((string)($user['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
    <p class="field-help">Each email address can belong to only one account.</p>
    <?php if ($pendingEmail !== ''): ?>
    <p class="field-help">Waiting for confirmation: <?= htmlspecialchars($pendingEmail, ENT_QUOTES, 'UTF-8') ?>. The account keeps its current address until the link sent to that address is opened, within 24 hours. Resetting the password or changing the status cancels the change.</p>
    <?php endif; ?>
    <?php if ($isCurrentUser): ?>
    <label for="current_password">Your current password</label>
    <input id="current_password" name="current_password" type="password" autocomplete="current-password">
    <p class="field-help">Needed only to change your own username or email address.</p>
    <?php endif; ?>

    <p class="field-help"><strong>Account type:</strong> <?= htmlspecialchars(bms_role_label((string)($user['role'] ?? 'commenter')), ENT_QUOTES, 'UTF-8') ?>. Account type is fixed in Bonumark Stream: one admin, plus commenter accounts.</p>

    <label for="status">Status</label>
    <select id="status" name="status">
      <?php foreach (bms_user_status_options() as $statusKey => $statusLabel): ?>
        <option value="<?= htmlspecialchars($statusKey, ENT_QUOTES, 'UTF-8') ?>" <?= bms_normalize_user_status((string)($user['status'] ?? 'active')) === $statusKey ? 'selected' : '' ?>><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></option>
      <?php endforeach; ?>
    </select>
    <?php if ($isCurrentUser): ?><p class="field-help">You cannot remove your own active admin access from this screen.</p><?php endif; ?>

    <label for="profile_visibility">Profile visibility</label>
    <select id="profile_visibility" name="profile_visibility">
      <option value="public" <?= ((string)($user['profile_visibility'] ?? 'public') === 'public') ? 'selected' : '' ?>>Public</option>
      <option value="private" <?= ((string)($user['profile_visibility'] ?? 'public') === 'private') ? 'selected' : '' ?>>Private</option>
    </select>
    <?php $visibilityNote = bms_activitypub_profile_visibility_note($user); ?>
    <?php if ($visibilityNote !== ''): ?><p class="field-help"><?= htmlspecialchars($visibilityNote, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>

    <label class="checkbox-row"><input type="checkbox" name="email_verified" value="1" <?= trim((string)($user['email_verified_at'] ?? '')) !== '' ? 'checked' : '' ?>> Mark email as verified</label>

    <div class="form-actions-row user-edit-actions">
      <button type="submit">Save Account</button>
      <a class="button secondary-button" href="<?= htmlspecialchars(bms_admin_url('users.php'), ENT_QUOTES, 'UTF-8') ?>">Cancel</a>
    </div>
  </form>
</section>

<section id="reset-password" class="panel settings-panel">
  <h2>Reset password</h2>
  <p class="meta">Set a temporary password for this account. They should change it after signing in. Resetting it signs out every device signed in to the account<?= $isCurrentUser ? ' except this browser' : '' ?>.</p>
  <form method="post" class="settings-form">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="action" value="reset_password">
    <input type="hidden" name="user_id" value="<?= (int)($user['id'] ?? 0) ?>">

    <label for="new_password">Temporary password</label>
    <input id="new_password" name="new_password" type="password" autocomplete="new-password" required>

    <label for="confirm_password">Confirm temporary password</label>
    <input id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" required>

    <?php if ($isCurrentUser): ?>
    <label for="reset_current_password">Your current password</label>
    <input id="reset_current_password" name="reset_current_password" type="password" autocomplete="current-password" required>
    <p class="field-help">Needed to reset your own password.</p>
    <?php endif; ?>

    <button type="submit">Reset Password</button>
  </form>
</section>

<section class="panel">
  <h2>Owned records</h2>
  <div class="info-grid">
    <div class="info-card"><strong>Posts and pages</strong><p><?= (int)$counts['stream_posts'] ?></p></div>
    <div class="info-card"><strong>Comments</strong><p><?= (int)$counts['comments'] ?></p></div>
    <div class="info-card"><strong>Media uploads</strong><p><?= (int)$counts['media'] ?></p></div>
  </div>
</section>

<section class="panel danger-zone">
  <h2>Delete account</h2>
  <?php if ($isCurrentUser): ?>
    <div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Warning</strong><p>You cannot delete your own account while signed in. Create or sign in as another admin first.</p></div></div></div>
  <?php elseif (empty($reassignTargets)): ?>
    <div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Warning</strong><p>Create or activate another admin before deleting this account so owned records have somewhere safe to go.</p></div></div></div>
  <?php else: ?>
    <?php
    // A commenter's comments would go on under another account's name.
    $trashByDefault = bms_normalize_role((string)($user['role'] ?? 'commenter')) !== 'admin';
    // Those in Trash already stay there, whatever is chosen.
    $kept = (int)$counts['comments_kept'];
    $one = $kept === 1;
    $commentsNamed = $one ? 'Its comment' : 'Its ' . $kept . ' comments';
    $none = $kept < 1 ? 'Delete this account? Its records go to the account chosen in the form.' : '';
    $commentChoices = [
        'trash' => ['Move them to Trash', $none ?: 'Delete this account? ' . $commentsNamed . ($one ? ' moves' : ' move') . ' to Trash. Its other records go to the account chosen in the form.'],
        'reassign' => ['Give them to the account chosen below', $none ?: 'Delete this account? ' . $commentsNamed . ($one ? ' stays' : ' stay') . ' on the site under the name of the account chosen in the form, which also gets its other records.'],
    ];
    ?>
    <p class="meta">Deleting an account removes the login, and gives its posts, media ownership and moderation records to another active account. Its profile picture, cover and photos are deleted.</p>
    <form method="post" class="settings-form" data-confirm="<?= htmlspecialchars($commentChoices[$trashByDefault ? 'trash' : 'reassign'][1], ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="action" value="delete_user">
      <input type="hidden" name="user_id" value="<?= (int)($user['id'] ?? 0) ?>">

      <label for="comments_action">Its comments</label>
      <select id="comments_action" name="comments_action" data-confirm-choice aria-describedby="comments-action-help">
        <?php foreach ($commentChoices as $choice => [$choiceLabel, $choiceQuestion]): ?>
          <option value="<?= $choice ?>" data-confirm="<?= htmlspecialchars($choiceQuestion, ENT_QUOTES, 'UTF-8') ?>" <?= ($choice === 'trash') === $trashByDefault ? 'selected' : '' ?>><?= htmlspecialchars($choiceLabel, ENT_QUOTES, 'UTF-8') ?></option>
        <?php endforeach; ?>
      </select>
      <p id="comments-action-help" class="field-help">Comments in Trash are kept under the account chosen below. One you restore later shows that account's name and picture.</p>

      <label for="reassign_to">Reassign owned records to</label>
      <select id="reassign_to" name="reassign_to" required>
        <?php foreach ($reassignTargets as $target): ?>
          <?php $targetId = (int)($target['id'] ?? 0); ?>
          <option value="<?= $targetId ?>" <?= $targetId === $defaultReassignId ? 'selected' : '' ?>><?= htmlspecialchars((string)($target['display_name'] ?? $target['username'] ?? 'Account'), ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars(bms_role_label((string)($target['role'] ?? 'commenter')), ENT_QUOTES, 'UTF-8') ?>)</option>
        <?php endforeach; ?>
      </select>

      <label for="confirm_username">Type username to confirm deletion</label>
      <input id="confirm_username" name="confirm_username" type="text" autocomplete="off" placeholder="<?= htmlspecialchars((string)($user['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>

      <button type="submit" class="danger">Delete Account</button>
    </form>
  <?php endif; ?>
</section>
<?php bms_admin_footer(); ?>
