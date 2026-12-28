<?php
// Admin pages include this file; a direct request for it is refused.
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/../_bonumark_stream/app/functions.php';
require_once __DIR__ . '/../_bonumark_stream/app/activitypub-interactions.php';
/** Core owner-facing ActivityPub presentation helpers. */
function bms_ap_admin_h($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function bms_ap_admin_page_number($value): int { return max(1, min(100000, (int)$value)); }
function bms_ap_admin_page(array $rows, int $number): array {
    return ['number'=>$number, 'has_next'=>count($rows)>10, 'rows'=>array_slice($rows,0,10)];
}
function bms_ap_admin_pager(string $key, array $pages): void {
    $page=$pages[$key]; $query=[];
    foreach ($pages as $name=>$state) { if ($state['number']>1) { $query[$name.'_page']=$state['number']; } }
    echo '<nav class="ap-pagination" aria-label="'.bms_ap_admin_h(ucfirst($key).' pages').'">';
    foreach (['Previous'=>-1,'Next'=>1] as $label=>$step) {
        if (($step<0 && $page['number']<=1) || ($step>0 && !$page['has_next'])) { continue; }
        $next=$query; $next[$key.'_page']=$page['number']+$step;
        echo '<a class="button-link secondary" href="'.bms_ap_admin_h(bms_admin_url('activitypub.php?'.http_build_query($next)).'#ap-'.$key).'">'.$label.'</a>';
    }
    echo '<span>Page '.(int)$page['number'].' · '.count($page['rows']).' shown</span></nav>';
}
function bms_ap_admin_time(string $value): string {
    if (trim($value)==='') { return ''; }
    try { $date=new DateTimeImmutable($value,new DateTimeZone('UTC')); }
    catch (Throwable $e) { return bms_ap_admin_h($value); }
    return '<time datetime="'.bms_ap_admin_h($date->format(DATE_ATOM)).'">'.bms_ap_admin_h(bms_format_stored_datetime($value)).'</time>';
}
/**
 * A remote reply's text as Reply moderation shows it: each paragraph, list
 * item, quote, and line on a line of its own. It is read from the sanitized
 * HTML kept for the reply, which still has its blocks; the text kept beside
 * it has a space between them, or nothing in replies v0.8.7 and earlier
 * kept. A reply kept with no HTML shows that text.
 */
function bms_ap_admin_reply_lines(array $reply): string {
    $html=(string)($reply['content_html']??'');
    if (trim($html)==='') { return trim((string)($reply['content_text']??'')); }
    // A run of tags that begins or ends a block, or breaks a line, ends the line.
    $text=preg_replace_callback('#(?:<[^<>]*>)+#', static fn(array $match): string => preg_match('#<\s*/?\s*(?:'.BMS_HTML_BLOCK_TAGS.')\b#i',$match[0])===1 ? "\n" : $match[0], $html) ?? $html;
    $lines=[];
    foreach (preg_split('/\R/u', html_entity_decode(bms_html_strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: [] as $line) {
        $line=trim(preg_replace('/[ \t]+/u',' ',$line) ?? $line);
        if ($line!=='') { $lines[]=$line; }
    }
    return implode("\n",$lines);
}
/** What the owner has to know of a remote reply before approving it, above its text. */
function bms_ap_admin_reply_marks(array $reply, array $details): void {
    $marks=[];
    if ((string)($reply['lifecycle_state']??'')==='active' && bms_activitypub_reply_changed_since_approval($reply)) {
        $marks[]='You approved this reply before, and its author has changed it since. It isn’t public until you approve it again.';
    }
    $private=bms_activitypub_visibility_label($details['visibility']);
    if ($private!=='') { $marks[]=$private.'. Visitors don’t see it, even when you approve it.'; }
    if ($details['warning']!=='') { $marks[]='Content warning: '.$details['warning']; }
    foreach ($marks as $mark) { echo '<p><strong>'.bms_ap_admin_h($mark).'</strong></p>'; }
}
/** The pictures and other media of a remote reply, as links to them. */
function bms_ap_admin_reply_media(array $media): void {
    foreach ($media as $item) {
        $kind=['video'=>'Video','audio'=>'Audio'][$item['kind']] ?? 'Picture';
        echo '<p><a href="'.bms_ap_admin_h($item['url']).'" rel="nofollow noopener noreferrer">'.bms_ap_admin_h($kind.($item['alt_text']!=='' ? ': '.$item['alt_text'] : ', without a description')).'</a></p>';
    }
}
function bms_ap_admin_attention(array $checks, array $queueSummary, array $queueIssues): array {
    $failures=array_values(array_filter($checks, static fn(array $c): bool => ($c['status']??'')!=='pass'));
    $failed=0; $pending=0; $delivered=0;
    foreach ($queueSummary as $row) {
        if (in_array($row['status'],['retry','dead'],true)) { $failed+=(int)$row['total']; }
        elseif (in_array($row['status'],['pending','processing'],true)) { $pending+=(int)$row['total']; }
        elseif ($row['status']==='delivered') { $delivered+=(int)$row['total']; }
    }
    return ['checks'=>$failures,'failed'=>$failed,'pending'=>$pending,'delivered'=>$delivered,'issues'=>count($queueIssues),
        'needed'=>count($failures)>0 || $failed>0 || count($queueIssues)>0];
}
/** The question before a whole server is blocked, with what the block touches there. */
function bms_ap_admin_domain_question(string $domain, array $reach): string {
    $count=static fn(int $n, string $one, string $many): string => $n.' '.($n===1 ? $one : $many);
    return 'Block everyone on '.$domain.'? This touches '.$count((int)($reach['followers']??0),'follower','followers').', '
        .$count((int)($reach['following']??0),'account you follow','accounts you follow').' and '.$count((int)($reach['replies']??0),'reply','replies')
        .'. You can lift the block under Blocks, but followers and follows don’t come back by themselves.';
}
