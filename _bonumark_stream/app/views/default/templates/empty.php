<?php
$data = is_array($bms_theme_data ?? null) ? $bms_theme_data : [];
// A notice that is the whole page, such as a not-found page, gives its
// heading as the page's main heading.
$headingTag = (int)($data['heading_level'] ?? 2) === 1 ? 'h1' : 'h2';
?>
<section class="stream-empty stream-state-card ledger-panel ledger-empty-panel">
  <<?= $headingTag ?>><?= htmlspecialchars((string)($data['title'] ?? 'No stream posts yet.'), ENT_QUOTES, 'UTF-8') ?></<?= $headingTag ?>>
  <p><?= htmlspecialchars((string)($data['message'] ?? 'No stream posts have been published yet.'), ENT_QUOTES, 'UTF-8') ?></p>
</section>
