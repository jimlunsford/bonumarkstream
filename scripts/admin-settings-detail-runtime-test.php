<?php
/**
 * Settings detail HTTP contract regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

function bms_settings_test_values(PDO $pdo, string $prefix): array
{
    return $pdo->query("SELECT setting_key, setting_value FROM `{$prefix}settings` WHERE setting_key IN ('site_name','site_tagline','site_admin_email','timezone','base_url','base_path') ORDER BY setting_key")->fetchAll(PDO::FETCH_KEY_PAIR);
}

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Settings Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test'],
    'accounts' => ['commenter' => 'commenter'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$guest = [];
$original = bms_settings_test_values($pdo, $prefix);
$response = bts_request($site, '/admin/settings.php', $guest, ['site_name' => 'Unauthorized']);
bts_expect($response['status'] === 302 && str_ends_with($response['location'], '/admin/login.php'), 'Unauthenticated settings POST redirects to login');
bts_expect(bms_settings_test_values($pdo, $prefix) === $original, 'Unauthenticated POST leaves settings unchanged');

$sessions = [];
$loginTokens = [];
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username);
    $loginTokens[$username] = $login['token'];
    bts_expect($login['response']['status'] === 302, ucfirst($username) . ' fixture authenticates through real login');
    $sessions[$username] = $login['cookies'];
}
$setting = static function (string $key) use ($pdo, $prefix): string {
    $q=$pdo->prepare("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key=?");$q->execute([$key]);return (string)$q->fetchColumn();
};
$snapshot = static function () use ($pdo,$prefix): array { return $pdo->query("SELECT setting_key,setting_value FROM `{$prefix}settings` ORDER BY setting_key")->fetchAll(PDO::FETCH_KEY_PAIR); };
// The scheduled-task check runs on the owner's Admin page loads, at most
// once every 30 seconds, and records its own run in these five settings.
// A comparison that spans the owner's page loads leaves out only those.
$schedulerKeys = ['scheduled_tasks_last_run_at', 'scheduled_tasks_last_source', 'scheduled_tasks_last_status', 'scheduled_tasks_last_message', 'scheduled_posts_last_due_check'];
$ownerSnapshot = static fn(): array => array_diff_key($snapshot(), array_flip($schedulerKeys));
$owner=&$sessions['owner']; $csrf=bts_token(bts_request($site,'/admin/settings.php',$owner)['body']);
$get=static function(string $route) use($site,&$owner):array{return bts_request($site,'/admin/'.$route.'.php',$owner);};
$post=static function(string $route,array $data) use($site,&$owner,$csrf):array{return bts_request($site,'/admin/'.$route.'.php',$owner,['csrf_token'=>$csrf]+$data);};
$fields=[
    'settings-writing'=>['default_editor_mode','media_upload_limit_mb','media_privacy_mode','autosave_enabled'],
    'settings-reading'=>['stream_posts_per_page','stream_index_policy','stream_show_dates','sitemap_enabled','sitemap_include_stream_posts','sitemap_include_pages','sitemap_include_profiles','pwa_enabled','pwa_share_target_enabled','remember_login_enabled','remember_login_days'],
    'site-identity'=>['site_name','site_tagline','homepage_eyebrow','site_footer_text','show_powered_by','favicon_action','site_favicon_media_id','site_favicon_file'],
    'theme'=>[], 'theme-settings'=>['active_public_theme','theme_settings[accent]','theme_settings[density]','theme_settings[content_width]','theme_settings[show_page_updated_date]','theme_settings[menu_label]'],
    'navigation'=>['nav_action','primary_navigation_enabled','public_navigation_account_links_enabled','custom_label','custom_url','custom_target'],
    'security'=>[], 'registration'=>['action','registration_mode','registration_require_email_verification','registration_require_admin_approval','registration_honeypot_enabled','label','max_uses','expires_at'],
    'mail'=>['mail_action','mail_transport','mail_from_name','mail_from_email','mail_reply_to','mail_smtp_host','mail_smtp_port','mail_smtp_encryption','mail_smtp_username','mail_smtp_password','test_recipient'],
    'remote-posting'=>['action','remote_posting_enabled','remote_posting_direct_publish_enabled','remote_posting_publish_confirmation_required','remote_media_upload_enabled','remote_posting_default_status','remote_posting_rate_limit_per_minute','token_name','expires_date','scopes[]'],
    'activitypub'=>['activitypub_action','actor_uri','activitypub_enabled','activitypub_paused','activitypub_delivery_suspended','activitypub_follow_policy','permanent_deactivation_confirmation'],
];
foreach($fields as $route=>$names){
    $html=$get($route); bts_expect($html['status']===200,$route.' loads for owner');
    bts_expect(str_contains($html['body'],'Back to Settings'),$route.' keeps Settings return link');
    foreach($names as $name){bts_expect(str_contains($html['body'],'name="'.$name.'"'),$route.' preserves '.$name);}
    $before=$snapshot();$anon=[];
    foreach(['GET','POST'] as $method){
        $form=$method==='POST'?['csrf_token'=>$csrf]:null;
        $r=bts_request($site,'/admin/'.$route.'.php',$anon,$form);
        bts_expect($r['status']===302 && str_contains($r['location'],'login.php'),$route.' rejects anonymous '.$method);
        $r=bts_request($site,'/admin/'.$route.'.php',$sessions['commenter'],$method==='POST'?['csrf_token'=>$loginTokens['commenter']]:null);
        bts_expect($r['status']===403,$route.' rejects commenter '.$method);
    }
    if($names){foreach(['','invalid-token'] as $bad){$r=bts_request($site,'/admin/'.$route.'.php',$owner,['csrf_token'=>$bad]);bts_expect($r['status']===403,$route.' rejects '.($bad===''?'missing':'invalid').' CSRF');}}
    bts_expect($snapshot()===$before,$route.' unauthorized writes preserve settings');
}
$html=$get('settings-index')['body'];
foreach(array_merge(['settings'],array_keys($fields)) as $route){bts_expect(str_contains($html,'/'.$route.'.php'), 'Settings index retains '.$route);}

$post('settings-writing',['default_editor_mode'=>'markdown','media_upload_limit_mb'=>64,'media_privacy_mode'=>'strict','autosave_enabled'=>1]);
bts_expect($setting('default_editor_mode')==='markdown'&&$setting('media_upload_limit_mb')==='64'&&$setting('media_privacy_mode')==='strict'&&$setting('autosave_enabled')==='1','Writing saves all four settings');
$post('settings-writing',['default_editor_mode'=>'unknown','media_upload_limit_mb'=>999,'media_privacy_mode'=>'unknown']);
bts_expect($setting('default_editor_mode')==='visual'&&$setting('media_upload_limit_mb')==='128'&&$setting('media_privacy_mode')==='best_effort'&&$setting('autosave_enabled')==='0','Writing retains invalid-value fallbacks, clamp and absent checkbox');
$post('settings-writing',['media_upload_limit_mb'=>0]);bts_expect($setting('media_upload_limit_mb')==='1','Writing upload lower limit');
$reading=['stream_posts_per_page'=>44,'stream_index_policy'=>'noindex','remember_login_days'=>45];
foreach(['stream_show_dates','sitemap_enabled','sitemap_include_stream_posts','sitemap_include_pages','sitemap_include_profiles','pwa_enabled','pwa_share_target_enabled','remember_login_enabled'] as $key){$reading[$key]=1;}
$post('settings-reading',$reading);foreach($reading as $key=>$value){bts_expect($setting($key)===(string)$value,'Reading saves '.$key);}
$post('settings-reading',['stream_posts_per_page'=>1000,'stream_index_policy'=>'bad','remember_login_days'=>1000]);
foreach(array_keys($reading) as $key){if(!in_array($key,['stream_posts_per_page','stream_index_policy','remember_login_days'],true)){bts_expect($setting($key)==='0','Reading checkbox absence clears '.$key);}}
bts_expect($setting('stream_posts_per_page')==='100'&&$setting('remember_login_days')==='90'&&$setting('stream_index_policy')==='smart','Reading retains upper ranges and indexing fallback');
$post('settings-reading',['stream_posts_per_page'=>0,'remember_login_days'=>0]);bts_expect($setting('stream_posts_per_page')==='1'&&$setting('remember_login_days')==='1','Reading lower ranges');

$post('registration',['action'=>'save_settings','registration_mode'=>'invite','registration_require_email_verification'=>1,'registration_require_admin_approval'=>1,'registration_honeypot_enabled'=>1]);
bts_expect($setting('registration_default_role')==='commenter'&&$setting('registration_require_email_verification')==='1'&&$setting('registration_require_admin_approval')==='1'&&$setting('registration_honeypot_enabled')==='1','Registration keeps sole-Admin architecture and enabled protections');
$post('registration',['action'=>'save_settings','registration_mode'=>'open']);
bts_expect($setting('registration_mode')==='open'&&$setting('registration_require_admin_approval')==='0'&&$setting('registration_require_email_verification')==='0'&&$setting('registration_honeypot_enabled')==='0','Registration absent checkbox contract');
$post('registration',['action'=>'save_settings','registration_mode'=>'bad']);bts_expect($setting('registration_mode')==='disabled','Registration invalid mode falls back to disabled');
$post('registration',['action'=>'create_invite','label'=>'Synthetic invite','max_uses'=>2,'expires_at'=>'2099-01-01T12:00']);
$invite=$pdo->query("SELECT * FROM `{$prefix}registration_invites` ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
bts_expect(is_array($invite)&&$invite['label']==='Synthetic invite'&&(int)$invite['max_uses']===2,'Invite creation preserves limit and label');
$html=$get('registration')['body'];bts_expect(str_contains($html,'registration.php?revoke_invite='.(int)$invite['id'])&&!str_contains($html,'onsubmit='),'Invite revoke opens server-rendered confirmation');
$post('registration',['action'=>'revoke_invite','invite_id'=>$invite['id']]);
bts_expect($pdo->query("SELECT status FROM `{$prefix}registration_invites` WHERE id=".(int)$invite['id'])->fetchColumn()==='revoked','Invite revocation works');

$secret=bin2hex(random_bytes(24));
$mail=['mail_action'=>'save','mail_transport'=>'disabled','mail_from_name'=>'Fixture sender','mail_from_email'=>'sender@example.test','mail_reply_to'=>'reply@example.test','mail_smtp_host'=>'smtp.example.test','mail_smtp_port'=>2525,'mail_smtp_encryption'=>'tls','mail_smtp_username'=>'fixture-user','mail_smtp_password'=>$secret,'mail_sendmail_path'=>'/nonexistent/disposable-sendmail'];
$post('mail',$mail);$html=$get('mail')['body'];$storedSecret=(string)$setting('mail_smtp_password');
bts_expect(str_starts_with($storedSecret,'bms-enc:v1:')&&!str_contains($storedSecret,$secret)&&!str_contains($html,$secret)&&str_contains($html,'name="mail_smtp_password" value=""'),'Saved SMTP password is stored encrypted and never appears in markup');
bts_expect(str_contains($html,'name="clear_smtp_password"'),'Saved password clearing remains available');
bts_expect(!str_contains($html,'name="mail_sendmail_path"')&&str_contains($html,'/usr/sbin/sendmail')&&$setting('mail_sendmail_path')!=='/nonexistent/disposable-sendmail','Sendmail path is read-only from config.php and a posted path is not stored');
$post('mail',array_replace($mail,['mail_smtp_password'=>'']));bts_expect($setting('mail_smtp_password')===$storedSecret,'Blank SMTP password keeps saved value');
$get('mail');$before=$ownerSnapshot();$post('mail',array_replace($mail,['mail_from_email'=>'invalid','mail_from_name'=>'must-not-save']));$html=$get('mail')['body'];
bts_expect($ownerSnapshot()===$before&&str_contains($html,'Enter a valid From Email')&&!str_contains($html,'Mail settings saved.'),'Invalid mail address changes nothing and has no false success');
$post('mail',array_replace($mail,['mail_smtp_port'=>65536]));bts_expect($ownerSnapshot()===$before,'Invalid SMTP port is rejected');
$post('mail',array_replace($mail,['mail_smtp_password'=>'','clear_smtp_password'=>1]));bts_expect($setting('mail_smtp_password')==='','Explicit clearing removes saved SMTP password');
$post('mail',['mail_action'=>'test','test_recipient'=>'test@example.test']);$html=$get('mail')['body'];
bts_expect(str_contains($html,'Test email failed.')&&!str_contains($html,'Test email sent.'),'Disabled test transport reports failure without sending');

$api=['action'=>'save_settings','remote_posting_enabled'=>1,'remote_posting_direct_publish_enabled'=>1,'remote_posting_publish_confirmation_required'=>1,'remote_media_upload_enabled'=>1,'remote_posting_default_status'=>'published','remote_posting_rate_limit_per_minute'=>123];
$post('remote-posting',$api);foreach($api as $key=>$value){if($key!=='action')bts_expect($setting($key)===(string)$value,'Remote API saves '.$key);}
$post('remote-posting',['action'=>'save_settings','remote_posting_default_status'=>'published','remote_posting_rate_limit_per_minute'=>1]);
bts_expect($setting('remote_posting_default_status')==='draft'&&$setting('remote_posting_rate_limit_per_minute')==='5'&&$setting('remote_posting_enabled')==='0'&&$setting('remote_media_upload_enabled')==='0','Remote API preserves absent controls, publishing restriction and rate floor');
$post('remote-posting',['action'=>'save_settings','remote_posting_rate_limit_per_minute'=>1000]);bts_expect($setting('remote_posting_rate_limit_per_minute')==='600','Remote rate ceiling');
$r=$post('remote-posting',['action'=>'create_token','token_name'=>'Disposable client','scopes'=>['status:read','stream:read','stream:draft','stream:publish','media:upload'],'expires_date'=>'2099-01-01']);
preg_match('/<textarea[^>]*id="new_api_token"[^>]*>([^<]+)<\/textarea>/',$r['body'],$match);$plain=html_entity_decode($match[1]??'',ENT_QUOTES,'UTF-8');
$row=$pdo->query("SELECT * FROM `{$prefix}api_tokens` ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
bts_expect($r['status']===200&&strlen($plain)>30&&is_array($row)&&$row['token_hash']!==$plain&&!str_contains(json_encode($row),$plain),'Token is visible once and stored only as a hash');
bts_expect(count(json_decode($row['scopes_json'],true))===5&&str_starts_with($row['expires_at'],'2099-01-01'),'All five scopes and expiry are preserved');
$html=$get('remote-posting')['body'];bts_expect(!str_contains($html,$plain)&&str_contains($html,'remote-posting.php?revoke_token='.(int)$row['id']),'Reload hides full token and links to revoke review');
$post('remote-posting',['action'=>'revoke_token','token_id'=>$row['id']]);bts_expect($pdo->query("SELECT status FROM `{$prefix}api_tokens` WHERE id=".(int)$row['id'])->fetchColumn()==='revoked','API token revoke persists');
$count=(int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}api_tokens`")->fetchColumn();
$r=$post('remote-posting',['action'=>'create_token','token_name'=>'','scopes'=>[]]);bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}api_tokens`")->fetchColumn()===$count&&str_contains($r['body'],'Token name is required.')&&!str_contains($r['body'],'Please try again.'),'Invalid token creation says why, cannot report success or add a token');

$post('site-identity',['site_name'=>'New identity','site_tagline'=>'<a href="https://example.test">Safe</a><script>unsafe()</script>','homepage_eyebrow'=>'Hello','site_footer_text'=>'Footer','show_powered_by'=>1,'favicon_action'=>'keep']);
bts_expect($setting('site_name')==='New identity'&&$setting('homepage_eyebrow')==='Hello'&&$setting('site_footer_text')==='Footer'&&$setting('show_powered_by')==='1'&&!str_contains($setting('site_tagline'),'<script'),'Site identity persists text, credit and sanitization');
$post('site-identity',['site_name'=>'New identity','favicon_action'=>'remove']);bts_expect($setting('site_favicon_media_id')==='0'&&$setting('site_favicon_path')===''&&$setting('show_powered_by')==='0','Favicon removal and absent credit checkbox work');
$get('site-identity');$r=$post('site-identity',['site_name'=>'Changed by a refused save','favicon_action'=>'select','site_favicon_media_id'=>0]);bts_expect(str_contains($r['body'],'Choose an image from the Media Library or select Keep current favicon.')&&!str_contains($r['body'],'Site identity saved.'),'Invalid favicon selection says why, no false success');
bts_expect($setting('site_name')==='New identity','A refused favicon leaves the site name unsaved');
$get('site-identity');$r=$post('site-identity',['site_name'=>'Changed by a refused save','favicon_action'=>'select','site_favicon_media_id'=>999999]);bts_expect(str_contains($r['body'],'The selected favicon image could not be found.')&&$setting('site_name')==='New identity','A missing favicon image is named and nothing is saved');
$get('site-identity');$r=$post('site-identity',['site_name'=>'Changed by a refused save','favicon_action'=>'upload']);bts_expect(str_contains($r['body'],'Choose a favicon image to upload, or select Keep current favicon.')&&$setting('site_name')==='New identity','Upload without a file says why and nothing is saved');
$post('theme-settings',['active_public_theme'=>'default','theme_settings'=>['accent'=>'forest','density'=>'compact','content_width'=>'wide','show_page_updated_date'=>1,'menu_label'=>'Explore']]);
$html=$get('theme-settings')['body'];bts_expect(str_contains($html,'value="forest" selected')&&str_contains($html,'value="compact" selected')&&str_contains($html,'value="Explore"'),'Theme settings save their public presentation values');
$post('theme',['theme_action'=>'activate','slug'=>'default']);bts_expect($setting('active_public_theme')==='default','Bundled public theme activation remains available');

$nav=['nav_action'=>'save','primary_navigation_enabled'=>1,'public_navigation_account_links_enabled'=>1,'nav_label'=>['First','Second'],'nav_url'=>['/first/','/second/'],'nav_target'=>['_self','_blank'],'nav_source'=>['custom','custom'],'nav_object_type'=>['',''],'nav_object_slug'=>['','']];
$post('navigation',$nav);$items=json_decode($setting('primary_navigation'),true);bts_expect(count($items)===2&&$items[0]['label']==='First'&&$items[1]['target']==='_blank','Navigation saves labels, URLs, order and target');
$post('navigation',array_replace($nav,['nav_action'=>'move-up:1']));$items=json_decode($setting('primary_navigation'),true);bts_expect($items[0]['label']==='Second','Navigation move up saves immediately');
$post('navigation',array_replace($nav,['nav_action'=>'move-down:0']));$items=json_decode($setting('primary_navigation'),true);bts_expect($items[1]['label']==='First','Navigation move down saves immediately');
$post('navigation',array_replace($nav,['nav_action'=>'remove:0']));$items=json_decode($setting('primary_navigation'),true);bts_expect(count($items)===1&&$items[0]['label']==='Second','Navigation removal retains remaining item');
$post('navigation',['nav_action'=>'add_custom','custom_label'=>'Third','custom_url'=>'https://example.test/third','custom_target'=>'_blank']);$items=json_decode($setting('primary_navigation'),true);bts_expect(count($items)===2&&$items[1]['label']==='Third','Custom navigation destination can be added');
$get('navigation');$before=$setting('primary_navigation');$r=$post('navigation',['nav_action'=>'add_custom','custom_label'=>'','custom_url'=>'']);$html=$r['body'];bts_expect($setting('primary_navigation')===$before&&str_contains($html,'Custom links need both a label and a URL.')&&!str_contains($html,'Navigation saved.'),'Invalid custom destination says why, does not save or report success');

$post('activitypub',['activitypub_action'=>'save','activitypub_follow_policy'=>'automatic']);
bts_expect($setting('activitypub_enabled')==='0'&&$setting('activitypub_paused')==='0'&&$setting('activitypub_delivery_suspended')==='0'&&$setting('activitypub_follow_policy')==='automatic','Federation Save preserves absent checkboxes and approval policy');
$get('activitypub');$post('activitypub',['activitypub_action'=>'save','activitypub_enabled'=>1]);$html=$get('activitypub')['body'];bts_expect($setting('activitypub_enabled')==='0'&&str_contains($html,'ActivityPub cannot be enabled until the canonical HTTPS URL, root WebFinger routing, and public owner Profile are ready.')&&!str_contains($html,'ActivityPub settings saved.'),'Enable fails honestly, saying why, when isolated HTTP identity is not ready');
$post('activitypub',['activitypub_action'=>'permanent_deactivation','permanent_deactivation_confirmation'=>'WRONG']);
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}activitypub_local_actor_lifecycle`")->fetchColumn()===0,'Wrong permanent confirmation cannot retire actor');
$get('activitypub');
foreach(['provision_key','reconcile_queue'] as $action){$post('activitypub',['activitypub_action'=>$action]);$html=$get('activitypub')['body'];bts_expect(!str_contains($html,'class="flash notice error"'),'Disposable federation action succeeds: '.$action);}
$post('activitypub',['activitypub_action'=>'cleanup_remote_cache']);$html=$get('activitypub')['body'];
bts_expect(!str_contains($html,'class="flash notice error"')&&str_contains($html,'Remote cache cleanup cleared 0 blocked object(s) and removed 0 expired, unreferenced object(s).'),'Empty remote cache cleanup reports actual zero counts');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}activitypub_keys` WHERE status='active'")->fetchColumn()===1,'Key provisioning creates one active key');
$html=$get('activitypub')['body'];bts_expect(!str_contains($html,'PRIVATE KEY')&&!str_contains($html,'private_key_encrypted'),'Signing material is never rendered');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}activitypub_deliveries`")->fetchColumn()===0,'Local configuration tests create no federation delivery');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn()===$migrationCount,'Detail screens introduce no migration');

bts_finish('Settings detail runtime regression');
