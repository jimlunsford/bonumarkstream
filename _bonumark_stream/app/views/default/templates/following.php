<?php
require_once __DIR__ . '/_helpers.php';
$data = ml_theme_data($bms_theme_data ?? []);
$items = is_array($data['items'] ?? null) ? $data['items'] : [];
$conversation = !empty($data['conversation']);
$conversationObjectUri = (string)($data['conversation_object_uri'] ?? '');
$replyComposerHtml = (string)($data['reply_composer_html'] ?? '');
$csrf = (string)($data['csrf'] ?? '');
$h = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
ml_open_document($data, [
    'main_label' => $conversation ? 'Conversation' : 'Following',
    'fallback_title' => $conversation ? 'Conversation' : 'Following',
    'og_type' => 'website',
    'body_class' => 'following-template',
    'main_class' => 'site-main stream-shell timeline following-shell',
]);
?>
        <?= (string)($data['notice_html'] ?? '') ?>

        <?php if ($conversation): ?>
          <nav class="following-conversation-nav" aria-label="Following navigation">
            <a class="stream-meta-pill following-back" href="<?= $h((string)($data['following_url'] ?? '')) ?>">Back to Following</a>
          </nav>
        <?php endif; ?>

        <?php if ($conversation && empty($data['conversation_found'])): ?>
          <section class="following-empty stream-state-card">
            <h2>Conversation not found</h2>
            <p>The requested remote object is unavailable, blocked, or outside an accepted Following relationship.</p>
          </section>
        <?php elseif (!$items): ?>
          <section class="following-empty stream-state-card">
            <h2>New posts from people you follow will appear here.</h2>
          </section>
        <?php else: ?>
          <section class="following-feed" aria-label="<?= $conversation ? 'Remote conversation' : 'Following timeline' ?>">
            <?php foreach ($items as $item):
              $deleted = (string)($item['lifecycle_state'] ?? '') === 'deleted';
              $like = is_array($item['like'] ?? null) ? $item['like'] : [];
              $announce = is_array($item['announce'] ?? null) ? $item['announce'] : [];
              $media = is_array($item['media'] ?? null) ? $item['media'] : [];
              $hasContentWarning = !empty($item['sensitive']) && (string)($item['summary'] ?? '') !== '';
              $hidesMedia = !empty($item['sensitive']) && !$hasContentWarning && $media;
              $visibilityLabel = (string)($item['visibility_label'] ?? '');
              $replyLabel = (string)($item['in_reply_to_label'] ?? '');
              $conversationUrl = (string)($item['conversation_url'] ?? '');
              $replyUrl = (string)($item['reply_url'] ?? $conversationUrl);
              $replyAnchorId = (string)($item['reply_anchor_id'] ?? '');
              $replyTarget = $conversation
                && $conversationObjectUri !== ''
                && hash_equals($conversationObjectUri, (string)($item['object_uri'] ?? ''));
            ?>
              <div class="following-feed-item">
              <article class="following-card stream-card<?= !$conversation ? ' stream-card-clickable' : '' ?><?= $deleted ? ' is-deleted' : '' ?>"<?= !$conversation ? ' data-stream-card data-stream-url="' . $h($conversationUrl) . '"' : '' ?>>
                <div class="following-card-inner stream-card-inner">
                  <div class="following-avatar stream-card-avatar" aria-hidden="true">
                    <?php if ((string)($item['actor_avatar_url'] ?? '') !== ''): ?>
                      <img class="stream-author-image" src="<?= $h((string)$item['actor_avatar_url']) ?>" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">
                    <?php else: ?>
                      <span class="stream-author-initials"><?= $h(strtoupper(bms_text_substr((string)($item['actor_name'] ?? 'R'), 0, 1))) ?></span>
                    <?php endif; ?>
                  </div>
                  <div class="following-card-main stream-card-main">
                    <header class="following-card-header stream-card-headerline">
                      <a class="following-actor stream-card-author" href="<?= $h((string)($item['actor_uri'] ?? '')) ?>" rel="nofollow noopener noreferrer">
                        <?= $h((string)($item['actor_name'] ?? 'Remote actor')) ?>
                      </a>
                      <?php if ((string)($item['actor_handle'] ?? '') !== ''): ?><span class="following-handle"><?= $h((string)$item['actor_handle']) ?></span><?php endif; ?>
                      <span class="stream-card-separator" aria-hidden="true">&middot;</span>
                      <?php if ($conversation): ?>
                        <span class="following-time stream-card-datetime"><time<?= (string)($item['published_datetime'] ?? '') !== '' ? ' datetime="' . $h((string)$item['published_datetime']) . '"' : '' ?>><?= $h((string)($item['published_label'] ?? 'Time unavailable')) ?></time></span>
                      <?php else: ?>
                        <a class="following-time stream-card-datetime stream-card-permalink stream-permalink" href="<?= $h($conversationUrl) ?>"><time<?= (string)($item['published_datetime'] ?? '') !== '' ? ' datetime="' . $h((string)$item['published_datetime']) . '"' : '' ?>><?= $h((string)($item['published_label'] ?? 'Time unavailable')) ?></time></a>
                      <?php endif; ?>
                    </header>

                    <?php if ($deleted): ?>
                      <div class="following-tombstone"><p>This post was deleted and is no longer available.</p></div>
                    <?php else: ?>
                      <?php if ($visibilityLabel !== ''): ?><div class="following-visibility stream-card-content"><p><strong><?= $h($visibilityLabel) ?></strong></p></div><?php endif; ?>
                      <?php if ($replyLabel !== ''): ?><div class="following-reply-context stream-card-content"><p>In reply to <a href="<?= $h((string)$item['in_reply_to']) ?>" rel="nofollow noopener noreferrer"><?= $h($replyLabel) ?></a></p></div><?php endif; ?>
                      <?php if ($hasContentWarning): ?>
                        <details class="following-sensitive">
                          <summary><?= $h((string)$item['summary']) ?></summary>
                      <?php else: ?>
                        <?php if ((string)($item['summary'] ?? '') !== ''): ?><p class="following-summary"><?= $h((string)$item['summary']) ?></p><?php endif; ?>
                      <?php endif; ?>
                      <div class="following-content stream-card-content"><?= (string)($item['content_html'] ?? '') ?></div>

                      <?php if ($media): ?>
                        <?php if ($hidesMedia): ?><details class="following-sensitive"><summary>Marked as sensitive. Show the media</summary><?php endif; ?>
                        <div class="following-media stream-card-media<?= count($media) > 1 ? ' is-gallery' : '' ?>">
                          <?php foreach ($media as $attachment):
                            $kind = (string)($attachment['kind'] ?? '');
                            $altText = (string)($attachment['alt_text'] ?? '');
                          ?>
                            <?php if ($kind === 'image'): ?>
                              <a href="<?= $h((string)$attachment['url']) ?>" rel="nofollow noopener noreferrer">
                                <img src="<?= $h((string)$attachment['url']) ?>" alt="<?= $h($altText) ?>" loading="lazy" decoding="async" referrerpolicy="no-referrer"<?= (int)($attachment['width'] ?? 0) > 0 ? ' width="' . (int)$attachment['width'] . '"' : '' ?><?= (int)($attachment['height'] ?? 0) > 0 ? ' height="' . (int)$attachment['height'] . '"' : '' ?>>
                              </a>
                            <?php elseif (empty($attachment['player'])): ?>
                              <a class="following-media-link stream-doc-chip" href="<?= $h((string)$attachment['url']) ?>" rel="nofollow noopener noreferrer"><?= $h($altText !== '' ? $altText : ($kind === 'video' ? 'Video' : 'Audio')) ?></a>
                            <?php elseif ($kind === 'video'): ?>
                              <video controls preload="metadata" playsinline referrerpolicy="no-referrer"><source src="<?= $h((string)$attachment['url']) ?>" type="<?= $h((string)($attachment['media_type'] ?? '')) ?>"></video>
                              <?php if ($altText !== ''): ?><p class="following-media-alt"><?= $h($altText) ?></p><?php endif; ?>
                            <?php else: ?>
                              <audio controls preload="metadata"><source src="<?= $h((string)$attachment['url']) ?>" type="<?= $h((string)($attachment['media_type'] ?? '')) ?>"></audio>
                              <?php if ($altText !== ''): ?><p class="following-media-alt"><?= $h($altText) ?></p><?php endif; ?>
                            <?php endif; ?>
                          <?php endforeach; ?>
                        </div>
                        <?php if ($hidesMedia): ?></details><?php endif; ?>
                      <?php endif; ?>
                      <?php if ($hasContentWarning): ?></details><?php endif; ?>
                    <?php endif; ?>

                    <div class="following-meta stream-card-meta">
                      <div class="following-actions stream-card-actions">
                        <?php if (!$conversation): ?><a class="stream-meta-pill" href="<?= $h((string)($item['conversation_url'] ?? '')) ?>">Conversation</a><?php endif; ?>
                        <a class="stream-meta-pill" href="<?= $h((string)($item['permalink'] ?? '')) ?>" rel="nofollow noopener noreferrer">Remote post</a>
                        <?php if (!$deleted): ?>
                          <a class="stream-meta-pill following-reply-link" href="<?= $h($replyUrl) ?>">Reply</a>
                          <form method="post" class="following-action-form">
                            <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
                            <input type="hidden" name="object_uri" value="<?= $h((string)$item['object_uri']) ?>">
                            <input type="hidden" name="following_action" value="<?= !empty($like['active']) ? 'unlike' : 'like' ?>">
                            <?php if (!empty($like['active'])): ?><input type="hidden" name="interaction_id" value="<?= (int)($like['interaction_id'] ?? 0) ?>"><?php endif; ?>
                            <button type="submit" class="stream-meta-pill<?= !empty($like['active']) ? ' is-active' : '' ?>"><?= !empty($like['active']) ? 'Unlike' : 'Like' ?></button>
                          </form>

                          <?php if (!empty($announce['active']) || ($item['can_boost'] ?? true)): ?>
                          <form method="post" class="following-action-form">
                            <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
                            <input type="hidden" name="object_uri" value="<?= $h((string)$item['object_uri']) ?>">
                            <input type="hidden" name="following_action" value="<?= !empty($announce['active']) ? 'unboost' : 'boost' ?>">
                            <?php if (!empty($announce['active'])): ?><input type="hidden" name="interaction_id" value="<?= (int)($announce['interaction_id'] ?? 0) ?>"><?php endif; ?>
                            <button type="submit" class="stream-meta-pill<?= !empty($announce['active']) ? ' is-active' : '' ?>"><?= !empty($announce['active']) ? 'Unboost' : 'Boost' ?></button>
                          </form>
                          <?php endif; ?>
                        <?php endif; ?>
                      </div>
                    </div>
                    <?php if ((string)($like['error'] ?? '') !== ''): ?><p class="following-action-error">Like delivery: <?= $h((string)$like['error']) ?></p><?php endif; ?>
                    <?php if ((string)($announce['error'] ?? '') !== ''): ?><p class="following-action-error">Boost delivery: <?= $h((string)$announce['error']) ?></p><?php endif; ?>
                  </div>
                </div>
              </article>
              <?php if (!$deleted && $replyTarget): ?>
                <section class="following-reply-region stream-comments" id="<?= $h($replyAnchorId) ?>" aria-label="Reply to <?= $h((string)($item['actor_name'] ?? 'remote post')) ?>">
                  <?php if ((string)($item['answer_notice'] ?? '') !== ''): ?><div class="following-answer-notice"><p><strong><?= $h((string)$item['answer_notice']) ?></strong></p></div><?php endif; ?>
                  <?= $replyComposerHtml ?>
                </section>
              <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </section>
        <?php endif; ?>
<?php ml_close_document($data); ?>
