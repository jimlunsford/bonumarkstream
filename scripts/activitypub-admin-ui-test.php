<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
// _activitypub-ui.php loads functions.php, whose bms_admin_url(),
// bms_site_url() and bms_format_stored_datetime() the view uses. With no
// configuration the site has no base URL and runs on UTC; stored times show
// as a UTC site shows them. scripts/admin-site-times-runtime-test.php checks
// the conversion to another timezone.
require_once dirname(__DIR__).'/admin/_activitypub-ui.php';
require_once dirname(__DIR__).'/_bonumark_stream/app/activitypub-interactions.php';
function bms_csrf_token(): string { return 'fixture-csrf'; }
function ap_check(bool $ok,string $message): void { if (!$ok) { throw new RuntimeException($message); } }
define('BMS_ADMIN_ACTIVITYPUB_VIEW',true);
set_error_handler(static function(int $severity,string $message): bool { if (error_reporting() & $severity) { throw new RuntimeException($message); } return false; });
function ap_render(bool $failed=false,bool $retired=false,array $fixture=[]): string {
    $enabled=!$retired; $operationalState=$retired?'deactivated':'active'; $deliverySuspended=(bool)($fixture['suspended']??false);
    $operationalState=(string)($fixture['state']??$operationalState);
    $retirement=$retired?['retired_at'=>'2026-09-01 00:00:00','actor_uri'=>'https://local.test/activitypub/actor']:null;
    $owner=['display_name'=>'Owner'];$profileHandle='@owner@local.test';$actorUrl='https://local.test/activitypub/actor';$policy='manual';
    $key=['id'=>1];$keyHealth=['ok'=>true,'message'=>'Signing key is healthy.'];$keyHistory=[['id'=>1,'algorithm'=>'rsa-sha256','status'=>'active','created_at'=>'2026-01-01 00:00:00']];
    $checks=[['label'=>'Canonical URL','status'=>$failed?'fail':'pass','message'=>$failed?'Correct the URL.':'Ready.']];
    $queueSummary=[['delivery_type'=>'publication','status'=>$failed?'retry':'delivered','total'=>44,'oldest_available_at'=>'2026-01-01']];
    $queueSummary=$fixture['queueSummary']??$queueSummary;
    $queueIssues=$fixture['queueIssues']??[];
    $deliveryStatus=$fixture['deliveryStatus']??null;
    $attention=bms_ap_admin_attention($checks,$queueSummary,$queueIssues);
    $following=[['id'=>1,'display_name'=>'Remote <script>alert(1)</script>','preferred_username'=>'remote','actor_uri'=>'https://remote.test/users/long-name','state'=>'accepted','last_error'=>'']];
    $followers=$following;
    $remoteReplies=[['id'=>2,'moderation_state'=>'pending','lifecycle_state'=>'active','display_name'=>'Remote','preferred_username'=>'remote','actor_uri'=>'https://remote.test/users/long-name','post_title'=>'Local post','target_post_id'=>1,'target_publication_generation'=>2,'target_object_uri'=>'https://local.test/object/1','content_text'=>'Review this <img src=x onerror=alert(1)> reply.','remote_object_uri'=>'https://remote.test/post/2','last_activity_uri'=>'https://remote.test/activity/2']];
    $delivery=['id'=>3,'delivery_type'=>'publication','status'=>$failed?'retry':'delivered','event_type'=>'published','post_id'=>1,'inbox_url'=>'https://remote.test/inbox','activity_uri'=>'https://local.test/activity/3','attempt_count'=>1,'http_status'=>$failed?503:202,'last_error'=>$failed?'Remote server unavailable':'','updated_at'=>'2026-09-25 13:00:00'];
    $publicationDeliveries=array_fill(0,10,$delivery);$operationalDeliveries=$failed?[$delivery]:[];
    $blocks=[['block_type'=>'domain','block_value'=>'blocked.test','created_at'=>'2026-09-02 10:00:00'],['block_type'=>'actor','block_value'=>'https://remote.test/users/<b>','created_at'=>'2026-09-01 10:00:00']];
    $domainReach=['remote.test'=>['followers'=>4,'following'=>1,'replies'=>2]];
    $pages=[];
    foreach (['following'=>$following,'followers'=>$followers,'replies'=>$remoteReplies,'blocks'=>$blocks,'deliveries'=>array_fill(0,11,$delivery),'operations'=>$operationalDeliveries] as $k=>$rows) { $pages[$k]=bms_ap_admin_page($rows,1); }
    foreach (['following','followers','remoteReplies','publicationDeliveries','operationalDeliveries','pages'] as $name) { if (array_key_exists($name,$fixture)) { $$name=$fixture[$name]; } }
    ob_start();include dirname(__DIR__).'/admin/_activitypub-view.php';return ob_get_clean();
}
foreach ([false,true] as $failed) {
    $html=ap_render($failed);$doc=new DOMDocument();@$doc->loadHTML($html);$x=new DOMXPath($doc);
    ap_check($x->query('//script')->length===0 && $x->query('//img')->length===0,'Remote values must be escaped');
    $last=-1;
    foreach (['ap-profile','ap-following','ap-followers','ap-replies','ap-blocks','ap-settings','ap-diagnostics','ap-danger'] as $id) {
        $pos=strpos($html,'id="'.$id.'"');ap_check($pos!==false && $pos>$last,'Owner workflow order: '.$id);$last=$pos;
    }
    foreach ($x->query('//form') as $form) {
        ap_check($form->getAttribute('method')==='post','Mutations remain POST');
        ap_check($x->query('.//input[@name="csrf_token"]',$form)->length===1,'Every mutation preserves CSRF');
    }
    ap_check($x->query('//section[@id="ap-deliveries"]//article')->length===10,'Publication list is bounded to ten');
    ap_check($x->query('//section[@id="ap-following"]//button[text()="Follow"]')->length===1,'Follow is a primary owner action');
    ap_check($x->query('//section[@id="ap-deliveries"]//a[contains(@href,"deliveries_page=2")]')->length===1,'Older delivery history is reachable');
    ap_check($x->query('//section[@id="ap-danger"]/parent::details[@open]')->length===0,'Danger zone starts collapsed');
    ap_check($x->query('//section[@id="ap-operations"]/parent::details[@open]')->length===($failed?1:0),'Failures expand queue diagnostics');
    ap_check($x->query('//section[contains(@class,"ap-attention")]')->length===($failed?1:0),'Failures surface above workflows');
    ap_check($x->query('//time[@datetime]')->length===12+($failed?1:0),'Delivery times have readable and machine-readable semantics');
    ap_check(str_contains($html,'PERMANENTLY DELETE FEDERATED ACTOR'),'Irreversible confirmation text is preserved');
}
// Block of one profile, and of a whole server, which asks first; and the blocks.
$doc=new DOMDocument();@$doc->loadHTML('<?xml encoding="UTF-8">'.ap_render());$x=new DOMXPath($doc);
$server=$x->query('//section[@id="ap-replies"]//form[input[@value="block_reply_domain"]]');
ap_check($server->length===1 && $server->item(0)->getAttribute('data-confirm')==='Block everyone on remote.test? This touches 4 followers, 1 account you follow and 2 replies. You can lift the block under Blocks, but followers and follows don’t come back by themselves.','Blocking a server asks first, with what it touches');
ap_check($x->query('.//button',$server->item(0))->item(0)->textContent==='Block all of remote.test' && $x->query('ancestor::details',$server->item(0))->length===1,'Its button names the server and stands apart from Block profile');
ap_check($x->query('//section[@id="ap-blocks"]//form[input[@name="activitypub_action"][@value="unblock"]][input[@name="block_type"][@value="domain"]][input[@name="block_value"][@value="blocked.test"]]//button[text()="Unblock"]')->length===1,'A blocked server is listed with Unblock');
ap_check($x->query('//section[@id="ap-blocks"]//article')->length===2 && $x->query('//section[@id="ap-blocks"]//time[@datetime="2026-09-02T10:00:00+00:00"]')->length===1,'So is a blocked profile, each with its date');
$blockedFollower=[['id'=>7,'display_name'=>'Blocked','preferred_username'=>'blocked','actor_uri'=>'https://remote.test/users/blocked','state'=>'blocked']];
$doc=new DOMDocument();@$doc->loadHTML(ap_render(false,false,['followers'=>$blockedFollower]));$x=new DOMXPath($doc);
ap_check($x->query('//section[@id="ap-followers"]//button')->length===0 && $x->query('//section[@id="ap-followers"]//a[@href="#ap-blocks"]')->length===1,'A blocked follower points to Blocks and has no other choice');
// Mixed states must use each row's status, even with unrelated delivery-loop state.
$summaryRows=[];$issueRows=[];
foreach (['retry','dead','delivered','pending','processing','cancelled'] as $index=>$status) {
    $summaryRows[]=['delivery_type'=>'summary-'.$status,'status'=>$status,'total'=>7,'oldest_available_at'=>'2026-01-01'];
    $issueRows[]=['id'=>100+$index,'delivery_type'=>'publication','status'=>$status,'issue_code'=>'invalid_payload','activity_uri'=>'https://local.test/issue/'.$index];
}
foreach (['delivered','dead'] as $unrelatedStatus) {
    $html=ap_render(false,false,['queueSummary'=>$summaryRows,'queueIssues'=>$issueRows,'deliveryStatus'=>$unrelatedStatus]);
    $doc=new DOMDocument();@$doc->loadHTML($html);$x=new DOMXPath($doc);
    foreach ($summaryRows as $index=>$row) {
        $expected=in_array($row['status'],['retry','dead'],true);
        foreach ([$row['delivery_type'],'Delivery #'.(100+$index)] as $label) {
            $nodes=$x->query('//section[@id="ap-operations"]//article[.//strong[text()="'.$label.'"]]');
            ap_check($nodes->length===1,'Fixture row rendered: '.$label);
            $failedClass=in_array('ap-record-failed',explode(' ',$nodes->item(0)->getAttribute('class')),true);
            ap_check($failedClass===$expected,'Failure styling follows current row status: '.$label);
        }
    }
    ap_check(str_contains($html,'14 deliveries are retrying or failed. 6 queue issue(s).'),'Global counts remain independent of healthy delivery page');
    ap_check($x->query('//section[@id="ap-operations"]/parent::details[@open]')->length===1,'Mixed failed summary opens diagnostics');
    ap_check($x->query('//section[@id="ap-operations"]//form[input[@value="retry_failed"]]//button[text()="Retry All Failed"]')->length===1,'Failed deliveries can all be sent again with one button');
    ap_check($x->query('//section[@id="ap-deliveries"]//article[contains(@class,"ap-record-failed")]')->length===0,'Healthy delivery rows retain healthy styling');
}
ap_check(!str_contains(ap_render(),'value="retry_failed"'),'With none failed, there is no such button');
ap_check(!str_contains(ap_render(false,true),'name="permanent_deactivation_confirmation"'),'Retired identity cannot be deactivated again');
ap_check(bms_ap_admin_page_number(-1)===1 && bms_ap_admin_page_number(9999999)===100000,'Page inputs are bounded');
$pages=['deliveries'=>bms_ap_admin_page(range(1,11),2),'following'=>bms_ap_admin_page([],3)];
ob_start();bms_ap_admin_pager('deliveries',$pages);$pager=ob_get_clean();
ap_check(str_contains($pager,'deliveries_page=1') && str_contains($pager,'deliveries_page=3') && str_contains($pager,'following_page=3'),'Pagination preserves other list positions');
echo "PASS ActivityPub Admin: healthy/failure/retired views, workflow order, escaping, CSRF, disclosures, pagers, timestamps\n";

// Work 33: every operational label is distinct and independent pagers retain
// all other list positions. The controller and federation functions are unchanged.
foreach ([['active',false,'Active'],['paused',false,'Paused'],['active',true,'Delivery suspended'],['disabled',false,'Disabled']] as [$state,$suspended,$label]) {
    $html=ap_render(false,false,['state'=>$state,'suspended'=>$suspended]);
    ap_check(str_contains($html,'>'.$label.'</span>'),'Operational state: '.$label);
}
ap_check(str_contains(ap_render(false,true),'>Retired</span>'),'Retired identity has an explicit label');
$keys=['following','followers','replies','blocks','deliveries','operations'];$pages=[];
foreach($keys as $i=>$key){$pages[$key]=bms_ap_admin_page(range(1,11),$i+2);}
foreach($keys as $key){
    ob_start();bms_ap_admin_pager($key,$pages);$html=ob_get_clean();
    $doc=new DOMDocument();@$doc->loadHTML($html);$x=new DOMXPath($doc);
    foreach($x->query('//a') as $link){
        $url=parse_url($link->getAttribute('href'));parse_str($url['query']??'', $query);
        foreach($keys as $other){ap_check((int)($query[$other.'_page']??1)===($pages[$other]['number']+($other===$key?($link->textContent==='Next'?1:-1):0)),'Independent pager '.$key.' preserves '.$other);}
        ap_check(($url['fragment']??'')==='ap-'.$key,'Pager keeps section destination '.$key);
    }
}
$html=ap_render(true);$doc=new DOMDocument();@$doc->loadHTML($html);$x=new DOMXPath($doc);
ap_check($x->query('//section[@id="ap-deliveries"]/parent::details[@open]')->length===1,'Active publication failures are not hidden in a closed disclosure');
ap_check(strpos($html,'Irreversible. Retires the federated identity permanently.')<strpos($html,'<details class="ap-disclosure ap-danger-disclosure">'),'Retirement consequence is visible before its disclosure');
foreach(['ap-following','ap-followers','ap-replies','ap-blocks','ap-settings','ap-diagnostics'] as $id){ap_check($x->query('//nav[@aria-label="ActivityPub sections"]/a[@href="#'.$id.'"]')->length===1,'Ordinary section anchor '.$id);}
foreach(['pending','approved','rejected','hidden','target_retired'] as $state){
    $reply=['id'=>9,'moderation_state'=>$state,'lifecycle_state'=>'active','display_name'=>'Synthetic profile','actor_uri'=>'https://remote.test/actor','post_title'=>'Synthetic Stream Post','target_post_id'=>2,'target_publication_generation'=>1,'target_object_uri'=>'https://local.test/object/2','content_text'=>'Synthetic reply','remote_object_uri'=>'https://remote.test/reply/9','last_activity_uri'=>'https://remote.test/activity/9'];
    $html=ap_render(false,false,['remoteReplies'=>[$reply]]);
    ap_check(str_contains($html,'>'.strtoupper($state).'</span>'),'Reply state remains explicit: '.$state);
    ap_check(str_contains($html,'value="moderate_reply"')===($state!=='target_retired'),'Reply moderation eligibility: '.$state);
    foreach(['block_reply_actor','block_reply_domain'] as $action){ap_check(str_contains($html,'value="'.$action.'"'),'Block action remains available: '.$action);}
}
echo "PASS Work 33 ActivityPub: five states, all six independent pagers, native anchors, visible warnings and reply moderation states\n";
