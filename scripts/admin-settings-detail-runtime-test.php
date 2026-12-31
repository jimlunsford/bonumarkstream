<?php
/**
 * Settings detail HTTP contract regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * Besides the saves, it reads the Reading, Writing, Registration, Mail,
 * Security, Remote Posting, Site Identity, Themes, Theme Details, Theme
 * Settings and Navigation screens as rendered: headings, records, button
 * labels, linked stylesheets and the fields their forms submit, and submits
 * those forms as rendered. It installs, activates and deletes a legacy theme
 * through the screens, checks the public site header and footer each theme
 * renders, and renders the footer template with several separators.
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

/**
 * A rendered page read as a browser reads it: its HTML, the document title,
 * the first h1, an XPath over the document, and body, the content an Admin
 * screen shows below the shared Admin navigation and notices
 * (div.admin-page-body; the whole document on a public page).
 */
function bms_settings_test_screen(string $html): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $body = $xpath->query('//div[' . bms_settings_test_class('admin-page-body') . ']')->item(0) ?? $document->documentElement;
    return ['html' => $html, 'xpath' => $xpath, 'body' => $body, 'title' => trim((string)$xpath->evaluate('string(//title)')), 'h1' => bms_settings_test_text($xpath->query('//h1')->item(0))];
}

/** An XPath test that the node has the class $class. */
function bms_settings_test_class(string $class): string
{
    return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
}

/** A node's text as a reader sees it, spaces collapsed; '' for no node. */
function bms_settings_test_text(?DOMNode $node): string
{
    return $node === null ? '' : trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}

/** The nodes $query finds, from $context or the screen's body, in document order. */
function bms_settings_test_nodes(array $screen, string $query, ?DOMNode $context = null): array
{
    return iterator_to_array($screen['xpath']->query($query, $context ?? $screen['body']), false);
}

/** The text of every node $query finds, from $context or the screen's body. */
function bms_settings_test_texts(array $screen, string $query, ?DOMNode $context = null): array
{
    return array_map('bms_settings_test_text', bms_settings_test_nodes($screen, $query, $context));
}

/** The name of every form control in $context, unchecked boxes included, in document order. */
function bms_settings_test_names(array $screen, ?DOMNode $context): array
{
    return $context === null ? [] : array_map(static fn(DOMElement $control): string => $control->getAttribute('name'), bms_settings_test_nodes($screen, './/input[@name] | .//select[@name] | .//textarea[@name]', $context));
}

/**
 * The fields a browser submits for $form, as PHP reads them: unchecked
 * boxes, disabled controls, buttons and files are left out. $tick names
 * boxes the owner ticks first.
 */
function bms_settings_test_form(array $screen, ?DOMNode $form, array $tick = []): array
{
    $pairs = [];
    foreach ($form === null ? [] : bms_settings_test_nodes($screen, './/input[@name] | .//select[@name] | .//textarea[@name]', $form) as $control) {
        $name = $control->getAttribute('name');
        $type = strtolower($control->getAttribute('type'));
        if ($control->hasAttribute('disabled') || in_array($type, ['submit', 'button', 'file', 'image', 'reset'], true)) {
            continue;
        }
        if (in_array($type, ['checkbox', 'radio'], true) && !$control->hasAttribute('checked') && !in_array($name, $tick, true)) {
            continue;
        }
        $value = $control->getAttribute('value');
        if ($control->nodeName === 'textarea') {
            $value = $control->textContent;
        } elseif ($control->nodeName === 'select') {
            $options = bms_settings_test_nodes($screen, './/option[@selected]', $control) ?: bms_settings_test_nodes($screen, './/option[not(@disabled)]', $control);
            $value = $options === [] ? '' : ($options[0]->hasAttribute('value') ? $options[0]->getAttribute('value') : $options[0]->textContent);
        } elseif (in_array($type, ['checkbox', 'radio'], true) && !$control->hasAttribute('value')) {
            $value = 'on';
        }
        $pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
    }
    parse_str(implode('&', $pairs), $fields);
    return $fields;
}

/** A responsive settings record's cells: each cell's label => its value. */
function bms_settings_test_cells(array $screen, DOMNode $record): array
{
    $cells = [];
    foreach (bms_settings_test_nodes($screen, './*', $record) as $cell) {
        $label = bms_settings_test_text(bms_settings_test_nodes($screen, './span[' . bms_settings_test_class('settings-mobile-label') . ']', $cell)[0] ?? null);
        $cells[$label] = trim(substr(bms_settings_test_text($cell), strlen($label)));
    }
    return $cells;
}

/**
 * Whether the page links the stylesheet at $path, such as
 * /assets/admin-registration.css, and the site serves it as CSS: the h=
 * fingerprint of the link is the start of the SHA-256 of the file served.
 */
function bms_settings_test_stylesheet(string $site, array $screen, string $path): bool
{
    foreach (bms_settings_test_nodes($screen, '//link[@rel="stylesheet"][@href]') as $link) {
        $href = $link->getAttribute('href');
        if ((string)parse_url($href, PHP_URL_PATH) !== $path) {
            continue;
        }
        parse_str((string)parse_url($href, PHP_URL_QUERY), $query);
        $jar = [];
        $css = bts_request($site, $href, $jar);
        return $css['status'] === 200 && str_starts_with(bts_header($css, 'Content-Type'), 'text/css') && $css['body'] !== ''
            && ($query['h'] ?? '') === substr(hash('sha256', $css['body']), 0, 16);
    }
    return false;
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
    'site-identity'=>['site_name','site_tagline','site_footer_text','show_powered_by','favicon_action','site_favicon_media_id','site_favicon_file','share_image_action','site_share_image_media_id'],
    'theme'=>[], 'theme-settings'=>['active_public_theme','theme_settings[accent]','theme_settings[density]','theme_settings[content_width]','theme_settings[show_page_updated_date]','theme_settings[menu_label]'],
    'navigation'=>['nav_action','primary_navigation_enabled','public_navigation_account_links_enabled','custom_label','custom_url','custom_target'],
    'security'=>[], 'registration'=>['action','registration_mode','registration_require_email_verification','registration_require_admin_approval','registration_honeypot_enabled','label','max_uses','expires_at'],
    'mail'=>['mail_action','mail_transport','mail_from_name','mail_from_email','mail_reply_to','mail_smtp_host','mail_smtp_port','mail_smtp_encryption','mail_smtp_username','mail_smtp_password','current_password','test_recipient'],
    'remote-posting'=>['action','remote_posting_enabled','remote_posting_direct_publish_enabled','remote_posting_publish_confirmation_required','remote_media_upload_enabled','remote_posting_default_status','remote_posting_rate_limit_per_minute','current_password','token_name','expires_date','scopes[]'],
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
// Work 86F: an emptied number is the setting's default, never 1, and the
// share target's choice outlives the app being off.
foreach(['','  ','abc'] as $emptied){
    $post('settings-reading',['stream_posts_per_page'=>$emptied,'remember_login_days'=>$emptied]);
    $post('settings-writing',['media_upload_limit_mb'=>$emptied]);
    bts_check_same([$setting('stream_posts_per_page'),$setting('remember_login_days'),$setting('media_upload_limit_mb')],['20','30','32'],'Posts a page, days and upload limit saved as "'.$emptied.'"');
}
$required=bms_settings_test_nodes(bms_settings_test_screen($get('settings-reading')['body']),'.//input[@type="number"][@required]');
$required=array_merge($required,bms_settings_test_nodes(bms_settings_test_screen($get('settings-writing')['body']),'.//input[@type="number"][@required]'));
bts_check(count($required)===3,'The browser asks for a number in each of the three fields');
$post('settings-reading',['pwa_enabled'=>1,'pwa_share_target_enabled'=>1]);
$readingFields=static fn():array=>bts_form_fields((string)$get('settings-reading')['body'],'name="stream_posts_per_page"');
$off=$readingFields();unset($off['pwa_enabled']);bts_request($site,'/admin/settings-reading.php',$owner,$off);
bts_request($site,'/admin/settings-reading.php',$owner,$readingFields());
bts_check_same([$setting('pwa_enabled'),$setting('pwa_share_target_enabled')],['0','1'],'The app and the share target after the app is turned off, and the screen saved again');
bts_request($site,'/admin/settings-reading.php',$owner,['pwa_enabled'=>'1']+$readingFields());
bts_check_same([$setting('pwa_enabled'),$setting('pwa_share_target_enabled')],['1','1'],'Both once the app is on again');
$post('settings-reading',['stream_posts_per_page'=>1,'remember_login_days'=>1]);$post('settings-writing',['media_upload_limit_mb'=>1]);
// Reading and Writing as the owner sees them: the title, the sections, the
// one save action, and exactly the fields the forms submit. A retired title,
// composer switch or default-status field is not on either screen.
$html=$get('settings-reading')['body'];$s=bms_settings_test_screen($html);
bts_check_same([$s['title'],$s['h1']],['Reading Settings | Bonumark Stream Admin','Reading Settings'],'Reading screen title and heading');
bts_check(!str_contains($html,'Stream Settings'),'Reading screen never shows the retired Stream Settings title');
$form=bms_settings_test_nodes($s,'./div['.bms_settings_test_class('settings-detail').']/form['.bms_settings_test_class('settings-section-list').']')[0]??null;
bts_check($form!==null,'Reading settings form is the settings-detail section list');
bts_check_same(bms_settings_test_texts($s,'./section/div/div/h2',$form??$s['body']),['Timeline reading','XML sitemap and robots','App metadata and mobile sharing','Remembered devices'],'Reading form sections');
bts_check_same(bms_settings_test_names($s,$form),array_merge(['csrf_token'],array_map(static fn(string $name): string=>'shown['.$name.']',['stream_posts_per_page','stream_show_dates','stream_index_policy','sitemap_enabled','sitemap_include_stream_posts','sitemap_include_pages','sitemap_include_profiles','pwa_enabled','pwa_share_target_enabled','remember_login_enabled','remember_login_days']),['stream_posts_per_page','stream_index_policy','stream_show_dates','sitemap_enabled','sitemap_include_stream_posts','sitemap_include_pages','sitemap_include_profiles','pwa_enabled','pwa_share_target_enabled','remember_login_enabled','remember_login_days']),'Reading form fields');
bts_check(!str_contains($html,'stream_composer_enabled'),'Reading has no switch to turn off the Stream composer');
bts_check_same(bms_settings_test_texts($s,'.//button | .//input[@type="submit"]'),['Save reading settings'],'Reading screen buttons');
bts_check_same(bms_settings_test_texts($s,'.//button[@type="submit"]',$form??$s['body']),['Save reading settings'],'Reading save action submits the settings form');
$r=bts_request($site,'/admin/settings-reading.php',$owner,bms_settings_test_form($s,$form));
bts_check($r['status']===302&&str_contains($get('settings-reading')['body'],'Reading settings saved.')&&$setting('stream_posts_per_page')==='1','Reading form as rendered saves with Save reading settings');
$html=$get('settings-writing')['body'];$s=bms_settings_test_screen($html);
$form=bms_settings_test_nodes($s,'./div['.bms_settings_test_class('settings-detail').']//form')[0]??null;
bts_check_same(bms_settings_test_names($s,$form),['csrf_token','shown[default_editor_mode]','shown[media_upload_limit_mb]','shown[media_privacy_mode]','shown[autosave_enabled]','default_editor_mode','media_upload_limit_mb','media_privacy_mode','autosave_enabled'],'Writing form fields');
bts_check(!str_contains($html,'default_content_status'),'Writing has no retired default status for new posts');
bts_check_same(bms_settings_test_texts($s,'.//label['.bms_settings_test_class('settings-option-card').'][input[@type="checkbox"][@name="autosave_enabled"]]/span/strong',$form??$s['body']),['Enable server autosave and recovery prompts'],'Writing autosave is an option card');
bts_check_same(bms_settings_test_texts($s,'.//button | .//input[@type="submit"]'),['Save writing settings'],'Writing screen buttons');

// What Registration says about the current rules: the Mail warning appears
// only while registration is on, requires verification and Mail is not ready
// (Mail is disabled here); while registration is off, the rules read as
// applying once it is enabled.
$access=static function() use($get):array{
    $s=bms_settings_test_screen($get('registration')['body']);$facts=[];$warning=[];
    foreach(bms_settings_test_nodes($s,'.//dl['.bms_settings_test_class('registration-public-summary').']/div') as $row){$facts[bms_settings_test_text($row->getElementsByTagName('dt')->item(0))]=bms_settings_test_text($row->getElementsByTagName('dd')->item(0));}
    foreach(bms_settings_test_nodes($s,'.//section['.bms_settings_test_class('admin-warning-panel').']//h2 | .//section['.bms_settings_test_class('admin-warning-panel').']//a') as $node){$warning[]=bms_settings_test_text($node).($node->nodeName==='a'?' -> '.$node->getAttribute('href'):'');}
    return ['warning'=>$warning,'verification'=>$facts['Verification']??'','approval'=>$facts['Approval']??''];
};
$post('registration',['action'=>'save_settings','registration_mode'=>'invite','registration_require_email_verification'=>1,'registration_require_admin_approval'=>1,'registration_honeypot_enabled'=>1]);
bts_expect($setting('registration_default_role')==='commenter'&&$setting('registration_require_email_verification')==='1'&&$setting('registration_require_admin_approval')==='1'&&$setting('registration_honeypot_enabled')==='1','Registration keeps sole-Admin architecture and enabled protections');
bts_check_same($access(),['warning'=>['Mail is not ready for verification.','Open Mail Settings -> /admin/mail.php'],'verification'=>'Email confirmation required','approval'=>'Admin approval required'],'Invite-only registration with verification and Mail not ready');
$post('registration',['action'=>'save_settings','registration_mode'=>'open']);
bts_expect($setting('registration_mode')==='open'&&$setting('registration_require_admin_approval')==='0'&&$setting('registration_require_email_verification')==='0'&&$setting('registration_honeypot_enabled')==='0','Registration absent checkbox contract');
bts_check_same($access(),['warning'=>[],'verification'=>'No email confirmation','approval'=>'Automatic after requirements'],'Open registration without verification or approval');
$post('registration',['action'=>'save_settings','registration_mode'=>'bad']);bts_expect($setting('registration_mode')==='disabled','Registration invalid mode falls back to disabled');
bts_check_same($access(),['warning'=>[],'verification'=>'Not required when enabled','approval'=>'Automatic when enabled'],'Disabled registration without verification or approval');
$post('registration',['action'=>'save_settings','registration_mode'=>'disabled','registration_require_email_verification'=>1,'registration_require_admin_approval'=>1]);
bts_check_same($access(),['warning'=>[],'verification'=>'Required when enabled','approval'=>'Required when enabled'],'Disabled registration with verification, approval and Mail not ready stays quiet');
$post('registration',['action'=>'save_settings','registration_mode'=>'disabled']);
$post('registration',['action'=>'create_invite','label'=>'Synthetic invite','max_uses'=>2,'expires_at'=>'2099-01-01T12:00']);
$invite=$pdo->query("SELECT * FROM `{$prefix}registration_invites` ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
bts_expect(is_array($invite)&&$invite['label']==='Synthetic invite'&&(int)$invite['max_uses']===2,'Invite creation preserves limit and label');
$html=$get('registration')['body'];bts_expect(str_contains($html,'registration.php?revoke_invite='.(int)$invite['id'])&&!str_contains($html,'onsubmit='),'Invite revoke opens server-rendered confirmation');
// The Registration screen: its stylesheet, the flat settings form with its
// option cards, and one responsive record per invite, never a table.
$s=bms_settings_test_screen($html);
bts_check(bms_settings_test_stylesheet($site,$s,'/assets/admin-registration.css'),'Registration links the served Registration stylesheet');
bts_check_same($s['h1'],'Registration','Registration screen heading');
$form=bms_settings_test_nodes($s,'./div['.bms_settings_test_class('registration-detail').']//form['.bms_settings_test_class('registration-settings-form').']')[0]??null;
bts_check_same(bms_settings_test_texts($s,'.//label['.bms_settings_test_class('registration-option-card').'][input[@type="checkbox"]]/span/strong',$form??$s['body']),['Require email verification','Require admin approval','Use the quiet anti-spam field',"Hold a new commenter's first comment for review"],'Registration options are option cards in the settings form');
bts_check_same(bms_settings_test_names($s,$form),['csrf_token','action','registration_mode','registration_require_email_verification','registration_require_admin_approval','registration_honeypot_enabled','comments_hold_first_comment'],'Registration settings form fields');
bts_check_same(bms_settings_test_texts($s,'.//select[@name="registration_mode"]/option',$form??$s['body']),['Disabled','Open registration','Invite only'],'Registration modes');
bts_check_same(bms_settings_test_texts($s,'.//button',$form??$s['body']),['Save registration settings'],'Registration settings save action');
$records=static function(array $s):array{$rows=[];foreach(bms_settings_test_nodes($s,'.//div[@role="list"][@aria-label="Registration invite codes"]/article['.bms_settings_test_class('registration-invite-record').'][@role="listitem"]') as $record){$rows[]=[bms_settings_test_text(bms_settings_test_nodes($s,'.//strong',$record)[0]??null),bms_settings_test_texts($s,'./div['.bms_settings_test_class('registration-invite-usage').']/span[2] | ./div['.bms_settings_test_class('registration-invite-status').']/span[2] | ./div['.bms_settings_test_class('registration-invite-actions').']/*',$record)];}return $rows;};
bts_check_same($records($s),[['Synthetic invite',['0 / 2','Active','Revoke']]],'Active invite record');
bts_check(bms_settings_test_nodes($s,'.//table')===[],'Registration shows no table');
$post('registration',['action'=>'revoke_invite','invite_id'=>$invite['id']]);
bts_expect($pdo->query("SELECT status FROM `{$prefix}registration_invites` WHERE id=".(int)$invite['id'])->fetchColumn()==='revoked','Invite revocation works');
bts_check_same($records(bms_settings_test_screen($get('registration')['body'])),[['Synthetic invite',['0 / 2','Revoked','Closed']]],'Revoked invite record');

$secret=bin2hex(random_bytes(24));
// A new host, port or username asks for the owner's current password.
$mail=['mail_action'=>'save','mail_transport'=>'disabled','mail_from_name'=>'Fixture sender','mail_from_email'=>'sender@example.test','mail_reply_to'=>'reply@example.test','mail_smtp_host'=>'smtp.example.test','mail_smtp_port'=>2525,'mail_smtp_encryption'=>'tls','mail_smtp_username'=>'fixture-user','mail_smtp_password'=>$secret,'mail_sendmail_path'=>'/nonexistent/disposable-sendmail','current_password'=>BTS_OWNER_PASSWORD];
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
// Test history: one responsive record per attempt, under labelled columns, never a table.
$s=bms_settings_test_screen($html);$rows=[];
foreach(bms_settings_test_nodes($s,'.//div['.bms_settings_test_class('settings-record-list').']/article['.bms_settings_test_class('settings-mail-record').']') as $record){$cells=bms_settings_test_cells($s,$record);unset($cells['When']);$rows[]=$cells;}
bts_check_same($rows,[['Recipient'=>'test@example.test','Transport'=>'Disabled','Status'=>'FAILED','Details'=>'Mail transport reported an internal error.']],'Mail test history record');
bts_check_same(bms_settings_test_texts($s,'.//div['.bms_settings_test_class('settings-record-header').']['.bms_settings_test_class('settings-mail-record').']/span'),['When','Recipient','Transport','Status','Details'],'Mail test history columns');
bts_check(bms_settings_test_nodes($s,'.//table')===[],'Mail shows no table');

$api=['action'=>'save_settings','remote_posting_enabled'=>1,'remote_posting_direct_publish_enabled'=>1,'remote_posting_publish_confirmation_required'=>1,'remote_media_upload_enabled'=>1,'remote_posting_default_status'=>'published','remote_posting_rate_limit_per_minute'=>123];
// Turning the Remote API, direct publishing or remote image uploads on, or
// publish confirmation off, asks for the owner's current password.
$post('remote-posting',$api+['current_password'=>BTS_OWNER_PASSWORD]);foreach($api as $key=>$value){if($key!=='action')bts_expect($setting($key)===(string)$value,'Remote API saves '.$key);}
$post('remote-posting',['action'=>'save_settings','remote_posting_default_status'=>'published','remote_posting_rate_limit_per_minute'=>1,'current_password'=>BTS_OWNER_PASSWORD]);
bts_expect($setting('remote_posting_default_status')==='draft'&&$setting('remote_posting_rate_limit_per_minute')==='5'&&$setting('remote_posting_enabled')==='0'&&$setting('remote_media_upload_enabled')==='0','Remote API preserves absent controls, publishing restriction and rate floor');
$post('remote-posting',['action'=>'save_settings','remote_posting_rate_limit_per_minute'=>1000]);bts_expect($setting('remote_posting_rate_limit_per_minute')==='600','Remote rate ceiling');
$r=$post('remote-posting',['action'=>'create_token','token_name'=>'Disposable client','scopes'=>['status:read','stream:read','stream:draft','stream:publish','media:upload'],'expires_date'=>'2099-01-01','current_password'=>BTS_OWNER_PASSWORD]);
preg_match('/<textarea[^>]*id="new_api_token"[^>]*>([^<]+)<\/textarea>/',$r['body'],$match);$plain=html_entity_decode($match[1]??'',ENT_QUOTES,'UTF-8');
$row=$pdo->query("SELECT * FROM `{$prefix}api_tokens` ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
bts_expect($r['status']===200&&strlen($plain)>30&&is_array($row)&&$row['token_hash']!==$plain&&!str_contains(json_encode($row),$plain),'Token is visible once and stored only as a hash');
bts_expect(count(json_decode($row['scopes_json'],true))===5&&str_starts_with($row['expires_at'],'2099-01-01'),'All five scopes and expiry are preserved');
$html=$get('remote-posting')['body'];bts_expect(!str_contains($html,$plain)&&str_contains($html,'remote-posting.php?revoke_token='.(int)$row['id']),'Reload hides full token and links to revoke review');
// The direct publishing help says what the API does when it is off: a
// request to publish or schedule is refused, not saved as a draft.
$help=preg_match('#<strong>Allow direct remote publishing</strong><small>(.*?)</small>#s',$html,$match)===1?trim(html_entity_decode(strip_tags($match[1]),ENT_QUOTES,'UTF-8')):'';
bts_check($help==='When off, remote Stream Posts are saved as drafts. A request to publish or schedule a post is refused with remote_publish_disabled, and no post is created.','Direct publishing help says a request to publish or schedule is refused while it is off: '.bts_show($help));
// Security is a settings hub with live state, not a redirect to System
// Check: six cards, each opening the setting responsible, and API tokens
// counting the active tokens.
$security=static function() use($get):array{
    $r=$get('security');$s=bms_settings_test_screen($r['body']);$cards=[];
    foreach(bms_settings_test_nodes($s,'./div['.bms_settings_test_class('settings-detail').']/section['.bms_settings_test_class('settings-security-grid').']/div['.bms_settings_test_class('settings-security-card').']') as $card){
        $links=[];foreach(bms_settings_test_nodes($s,'.//a',$card) as $a){$links[]=bms_settings_test_text($a).' -> '.$a->getAttribute('href');}
        $cards[bms_settings_test_text(bms_settings_test_nodes($s,'./h3',$card)[0]??null)]=[bms_settings_test_text(bms_settings_test_nodes($s,'./p[not(@class)]',$card)[0]??null),$links];
    }
    return ['status'=>$r['status'],'h1'=>$s['h1'],'cards'=>$cards];
};
$state=$security();
bts_check_same([$state['status'],$state['h1'],array_keys($state['cards'])],[200,'Security',['System and private storage','Account and password','Remembered login','Registration and recovery','API tokens','Release and upgrade safety']],'Security answers with its own hub of six cards');
bts_check_same($state['cards']['API tokens']??null,['The Remote API is disabled with 1 active token. Tokens are shown only once and stored as hashes.',['Remote Posting -> /admin/remote-posting.php']],'Security API tokens card with one active token');
$post('remote-posting',['action'=>'revoke_token','token_id'=>$row['id']]);bts_expect($pdo->query("SELECT status FROM `{$prefix}api_tokens` WHERE id=".(int)$row['id'])->fetchColumn()==='revoked','API token revoke persists');
bts_check_same($security()['cards']['API tokens'][0]??'','The Remote API is disabled with 0 active tokens. Tokens are shown only once and stored as hashes.','Security API tokens card after the revoke');
// Remote Posting lists tokens and API activity as responsive records under
// labelled columns, never a table.
$s=bms_settings_test_screen($get('remote-posting')['body']);$rows=[];
foreach(bms_settings_test_nodes($s,'.//div['.bms_settings_test_class('settings-record-list').']/article['.bms_settings_test_class('settings-token-record').']') as $record){$cells=bms_settings_test_cells($s,$record);$rows[]=[bms_settings_test_text(bms_settings_test_nodes($s,'./div/strong',$record)[0]??null),$cells['Status']??'',$cells['Action']??''];}
bts_check_same($rows,[['Disposable client','REVOKED','No action']],'Remote Posting token record');
$rows=[];
foreach(bms_settings_test_nodes($s,'.//div['.bms_settings_test_class('settings-record-list').']/article['.bms_settings_test_class('settings-audit-record').']') as $record){$cells=bms_settings_test_cells($s,$record);unset($cells['Time'],$cells['Route']);$rows[]=$cells;}
sort($rows);
bts_check_same($rows,[['Event'=>'token_created','Token'=>'Disposable client','Status'=>'SUCCESS 201','Message'=>'API token created from admin.'],['Event'=>'token_revoked','Token'=>'Disposable client','Status'=>'SUCCESS 200','Message'=>'API token revoked from admin.']],'Remote Posting API activity records');
bts_check_same([bms_settings_test_texts($s,'.//div['.bms_settings_test_class('settings-record-header').']['.bms_settings_test_class('settings-token-record').']/span'),bms_settings_test_texts($s,'.//div['.bms_settings_test_class('settings-record-header').']['.bms_settings_test_class('settings-audit-record').']/span')],[['Token','Scopes','Status','Use and expiration','Action'],['Time','Event','Token','Status','Route','Message']],'Remote Posting record columns');
bts_check(bms_settings_test_nodes($s,'.//table')===[],'Remote Posting shows no table');
$count=(int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}api_tokens`")->fetchColumn();
$r=$post('remote-posting',['action'=>'create_token','token_name'=>'','scopes'=>[],'current_password'=>BTS_OWNER_PASSWORD]);bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}api_tokens`")->fetchColumn()===$count&&str_contains($r['body'],'Token name is required.')&&!str_contains($r['body'],'Please try again.'),'Invalid token creation says why, cannot report success or add a token');

// Site Identity has no Homepage label field. A new site stores no
// homepage_eyebrow, and a save makes none, even when one is sent.
bts_check(!array_key_exists('homepage_eyebrow',$snapshot()),'A new site stores no homepage_eyebrow');
$post('site-identity',['site_name'=>'New identity','site_tagline'=>'<a href="https://example.test">Safe</a><script>unsafe()</script>','homepage_eyebrow'=>'Hello','site_footer_text'=>'Footer','show_powered_by'=>1,'favicon_action'=>'keep']);
bts_expect($setting('site_name')==='New identity'&&$setting('site_footer_text')==='Footer'&&$setting('show_powered_by')==='1'&&!str_contains($setting('site_tagline'),'<script'),'Site identity persists text, credit and sanitization');
bts_check(!array_key_exists('homepage_eyebrow',$snapshot()),'A Site Identity save stores no homepage_eyebrow');
// A value an earlier version stored stays as it is through every save below.
$pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES ('homepage_eyebrow', 'Stored by an earlier version', UTC_TIMESTAMP())")->execute();
// A link's address in single quotes, or in none, is kept as one in double quotes is (Work 78).
$post('site-identity',['site_name'=>'New identity','site_tagline'=>"Read <a href='https://example.test/a' title='Plain' target='_blank'>this</a> and <a href=/about/>that</a>",'site_footer_text'=>"<a href=https://example.test/b>Elsewhere</a> <a href='javascript:alert(1)'>No</a>",'show_powered_by'=>1,'favicon_action'=>'keep']);
bts_check_same([$setting('site_tagline'),$setting('site_footer_text')],['Read <a href="https://example.test/a" title="Plain" target="_blank" rel="noopener noreferrer">this</a> and <a href="/about/">that</a>','<a href="https://example.test/b">Elsewhere</a> No'],'Links with addresses in single quotes or none keep them, and only allowed addresses');
$post('site-identity',['site_name'=>'New identity','site_tagline'=>'<a href="https://example.test">Safe</a>','homepage_eyebrow'=>'Sent but not read','site_footer_text'=>'Footer','show_powered_by'=>1,'favicon_action'=>'keep']);
// Site Identity: public framing, the favicon and the share image (Work
// 65H), then one save bar after them. The form as rendered saves the values
// it shows.
$s=bms_settings_test_screen($get('site-identity')['body']);
$form=bms_settings_test_nodes($s,'./div['.bms_settings_test_class('appearance-detail').']/form['.bms_settings_test_class('appearance-identity-form').']')[0]??null;
$parts=[];foreach(bms_settings_test_nodes($s,'./*',$form??$s['body']) as $node){$parts[]=$node->nodeName.' '.$node->getAttribute('class');}
bts_check_same($parts,[...array_fill(0,7,'input '),'div appearance-identity-layout','div panel appearance-save-bar'],'Site Identity form holds its three hidden fields, its four texts as they were when it opened, and its panels, then the save bar');
$panels=[];foreach(bms_settings_test_nodes($s,'./div['.bms_settings_test_class('appearance-identity-layout').']/*',$form??$s['body']) as $panel){$panels[]=[$panel->nodeName,bms_settings_test_text(bms_settings_test_nodes($s,'.//h2',$panel)[0]??null),bms_settings_test_names($s,$panel)];}
bts_check_same($panels,[['section','Name and describe the site.',['site_name','site_tagline','site_footer_text','show_powered_by']],['aside','Browser and app identity.',['favicon_action','site_favicon_media_id','site_favicon_file']],['aside','Link preview image.',['share_image_action','site_share_image_media_id']]],'Site Identity separates public framing, the favicon and the share image');
bts_check_same(bms_settings_test_texts($s,'.//div['.bms_settings_test_class('appearance-favicon-current').']/div/*'),['Current favicon: Default Bonumark mark','Current share image: None'],'Site Identity shows the current favicon and share image');
bts_check_same(bms_settings_test_texts($s,'.//select[@name="favicon_action"]/option'),['Keep current favicon','Use a Media Library image','Upload a new image','Remove favicon'],'Site Identity favicon actions');
bts_check_same(bms_settings_test_texts($s,'.//select[@name="share_image_action"]/option'),['Keep current share image','Use a Media Library image','Remove share image'],'Site Identity share image actions');
bts_check_same([bms_settings_test_texts($s,'.//button | .//input[@type="submit"]'),bms_settings_test_texts($s,'./div['.bms_settings_test_class('appearance-save-bar').']//button',$form??$s['body'])],[['Save site identity'],['Save site identity']],'Site Identity has one save action, in the save bar');
$r=bts_request($site,'/admin/site-identity.php',$owner,bms_settings_test_form($s,$form));
bts_check($r['status']===302&&str_contains($get('site-identity')['body'],'Site identity saved.')&&$setting('site_footer_text')==='Footer'&&$setting('show_powered_by')==='1'&&$setting('homepage_eyebrow')==='Stored by an earlier version','Site Identity form as rendered saves its values unchanged, and leaves a stored homepage_eyebrow as it was');
// The public footer as a visitor sees it: the footer text and the credit,
// in that order, and nothing between them: no separator by default.
$footer=static function() use($site):array{
    $jar=[];$s=bms_settings_test_screen(bts_request($site,'/',$jar)['body']);$parts=[];
    foreach(bms_settings_test_nodes($s,'//footer['.bms_settings_test_class('site-footer').']/div['.bms_settings_test_class('site-info').']/node()') as $node){
        if($node instanceof DOMElement){$parts[]=[$node->getAttribute('class'),bms_settings_test_text($node)];}elseif(trim($node->textContent)!==''){$parts[]=['text',trim($node->textContent)];}
    }
    return [count(bms_settings_test_nodes($s,'//footer['.bms_settings_test_class('site-footer').']')),$parts];
};
bts_check_same($footer(),[1,[['footer-item footer-item-custom','Footer'],['footer-item footer-item-powered','Published with Bonumark Stream.']]],'Public footer shows the footer text, then the credit, with no separator');
// The footer template draws a separator only between items, and only for
// a non-empty separator; core passes none, and without one the template
// draws none. Rendered inside the install.
$rendered=bts_run($site,<<<'PHP'
require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/_bonumark_stream/app/appearance.php';
$items = [['key' => 'custom', 'text' => 'One', 'html' => 'One'], ['key' => 'powered', 'text' => 'Two', 'html' => 'Two'], ['key' => 'extra', 'text' => 'Three', 'html' => '<a href="/three/">Three</a>']];
$out = [];
foreach ($arguments as $name => [$count, $separator]) {
    $data = ['footer_items' => array_slice($items, 0, $count)];
    if ($separator !== null) {
        $data['footer_separator'] = $separator;
    }
    $out[$name] = (string)bms_render_public_theme_template('footer', $data);
}
bts_out($out);
PHP,['pipe'=>[2,'|'],'three'=>[3,'·'],'markup'=>[2,'<b>'],'empty'=>[2,''],'spaces'=>[2,'   '],'absent'=>[2,null],'single'=>[1,'|']]);
$parts=[];
foreach((array)$rendered as $name=>$html){$s=bms_settings_test_screen((string)$html);$parts[$name]=[];foreach(bms_settings_test_nodes($s,'//footer/div/*') as $node){$parts[$name][]=$node->getAttribute('class').($node->getAttribute('aria-hidden')==='true'?' (hidden from screen readers)':'').': '.bms_settings_test_text($node).($node->getElementsByTagName('b')->length>0?' <b>':'');}}
$item=static fn(string $key,string $text):string=>'footer-item footer-item-'.$key.': '.$text;$separator=static fn(string $text):string=>'footer-separator (hidden from screen readers): '.$text;
bts_check_same($parts,[
    'pipe'=>[$item('custom','One'),$separator('|'),$item('powered','Two')],
    'three'=>[$item('custom','One'),$separator('·'),$item('powered','Two'),$separator('·'),$item('extra','Three')],
    'markup'=>[$item('custom','One'),$separator('<b>'),$item('powered','Two')],
    'empty'=>[$item('custom','One'),$item('powered','Two')],
    'spaces'=>[$item('custom','One'),$item('powered','Two')],
    'absent'=>[$item('custom','One'),$item('powered','Two')],
    'single'=>[$item('custom','One')],
],'Footer template separators');
$post('site-identity',['site_name'=>'New identity','favicon_action'=>'remove']);bts_expect($setting('site_favicon_media_id')==='0'&&$setting('site_favicon_path')===''&&$setting('show_powered_by')==='0','Favicon removal and absent credit checkbox work');
bts_check_same($footer(),[0,[]],'Public footer is left out without footer text or credit');
// Work 65C: with no favicon, a page names one empty icon, so a browser does
// not ask the site for /favicon.ico, which it does not have, and shows its
// own icon, as it did after that request failed. The site answers 404 for
// /favicon.ico, as the shipped Apache and Nginx rules do. Work 65D: the test
// server answers a missing static file itself, with 404 and "Not Found", on
// every PHP version; the built-in server of PHP 8.4 and later would answer
// it with index.php.
$icons=static fn(string $html):array=>preg_match('~<head\b.*?</head>~is',$html,$head)===1&&preg_match_all('~<link\b[^>]*\brel=["\'](?:shortcut )?icon["\'][^>]*>~i',$head[0],$links)>0?$links[0]:[];
$static=static function(string $path) use($site):array{$jar=[];$r=bts_request($site,$path,$jar);return [$r['status'],$r['body']];};
// Work 65D: the sign-in page, which has a page header of its own, too.
bts_check_same([$icons(bts_request($site,'/',$guest)['body']),$icons($get('site-identity')['body']),$icons(bts_request($site,'/admin/login.php',$guest)['body']),$static('/favicon.ico')],[['<link rel="icon" href="data:,">'],['<link rel="icon" href="data:,">'],['<link rel="icon" href="data:,">'],[404,'Not Found']],'With no favicon, Home, Admin and the sign-in page name one empty icon, as the site answers 404 for /favicon.ico');
bts_check_same(array_map($static,['/assets/missing.css','/assets/missing.js','/assets/fonts/missing.woff2','/media/2026/01/missing.jpg','/media/2026/01/missing.mp4','/assets/themes/missing/theme.svg']),array_fill(0,6,[404,'Not Found']),'A missing stylesheet, script, font, image or media file answers 404, as the shipped Apache and Nginx rules answer it');
// A favicon.ico of the owner's own beside index.php: the browser still asks for it.
file_put_contents($root.'/favicon.ico','Synthetic icon of the owner');
bts_check_same([$icons(bts_request($site,'/',$guest)['body']),$icons($get('site-identity')['body']),$icons(bts_request($site,'/admin/login.php',$guest)['body']),$static('/favicon.ico')],[[],[],[],[200,'Synthetic icon of the owner']],'With a favicon.ico of its own beside index.php, Home, Admin and the sign-in page name no icon, so the browser asks for that file, which the site serves');
unlink($root.'/favicon.ico');
// Work 65D: a favicon chosen in Site identity is named on the sign-in page
// as on Home and Admin.
$chosenIcon=$root.'/media/sign-in-icon-test.png';if(!is_dir(dirname($chosenIcon)))mkdir(dirname($chosenIcon),0775,true);
file_put_contents($chosenIcon,(string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES ('site_favicon_path', 'media/sign-in-icon-test.png', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute();
bts_check_same([$icons(bts_request($site,'/',$guest)['body']),$icons($get('site-identity')['body']),$icons(bts_request($site,'/admin/login.php',$guest)['body'])],array_fill(0,3,['<link rel="icon" href="/media/sign-in-icon-test.png" type="image/png">','<link rel="shortcut icon" href="/media/sign-in-icon-test.png" type="image/png">']),'With a favicon chosen in Site identity, Home, Admin and the sign-in page name it');
$pdo->prepare("UPDATE `{$prefix}settings` SET setting_value='' WHERE setting_key='site_favicon_path'")->execute();unlink($chosenIcon);
// A site in a folder, where /favicon.ico belongs to the address above it,
// and a static site export, whose host may serve one, name no icon.
bts_check_same(bts_run($site,"require_once __DIR__ . '/_bonumark_stream/app/renderer.php';\n\$cache = &bms_setting_cache();\n\$cache['base_path'] = '/folder';\n\$folder = bms_site_favicon_tags();\n\$cache['base_path'] = '';\nbms_set_static_site_export_rendering(true);\n\$export = bms_site_favicon_tags();\nbms_set_static_site_export_rendering(false);\nbts_out([\$folder, \$export, bms_site_favicon_tags()]);"),['','',"  <link rel=\"icon\" href=\"data:,\">\n"],'A site in a folder and a static site export name no icon; the site at the root names the empty one');
$get('site-identity');$r=$post('site-identity',['site_name'=>'Changed by a refused save','favicon_action'=>'select','site_favicon_media_id'=>0]);bts_expect(str_contains($r['body'],'Choose an image from the Media Library or select Keep current favicon.')&&!str_contains($r['body'],'Site identity saved.'),'Invalid favicon selection says why, no false success');
bts_expect($setting('site_name')==='New identity','A refused favicon leaves the site name unsaved');
$get('site-identity');$r=$post('site-identity',['site_name'=>'Changed by a refused save','favicon_action'=>'select','site_favicon_media_id'=>999999]);bts_expect(str_contains($r['body'],'The selected favicon image could not be found.')&&$setting('site_name')==='New identity','A missing favicon image is named and nothing is saved');
$get('site-identity');$r=$post('site-identity',['site_name'=>'Changed by a refused save','favicon_action'=>'upload']);bts_expect(str_contains($r['body'],'Choose a favicon image to upload, or select Keep current favicon.')&&$setting('site_name')==='New identity','Upload without a file says why and nothing is saved');
// Work 92: a picture picked while its action stays at Keep is used, and a
// refused save gives back what was typed. What counts as a pick is another
// picture than the form showed as it opened, so a tab that was open while the
// picture was changed elsewhere doesn't bring the old one back, and neither
// does a form of a version whose form doesn't say what it showed.
$pictures=bts_run($site,<<<'PHP'
require_once __DIR__ . '/_bonumark_stream/app/media.php';
$ids = [];
@mkdir('media/2026/01', 0755, true);
foreach (['first', 'second', 'third'] as $number => $name) {
    $image = imagecreatetruecolor(64, 64);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 40 * $number, 90, 160));
    imagepng($image, "media/2026/01/{$name}.png");
    $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, created_at, updated_at) VALUES (?, ?, ?, 'image/png', ?, 64, 64, '', '', 1, ?, NOW(), NOW())")
        ->execute([$name . '.png', $name . '.png', "media/2026/01/{$name}.png", filesize("media/2026/01/{$name}.png"), hash('sha256', $name)]);
    $ids[$name] = (string)$pdo->lastInsertId();
}
bts_out($ids);
PHP);
$opened=static fn():array=>bts_form_fields($get('site-identity')['body'],'name="site_name"');
$identity=static function(array $form,array $files=[]) use($site,&$owner,$get):string{
    $r=bts_request($site,'/admin/site-identity.php',$owner,$form,['files'=>$files]);
    return $r['status']===302?$get('site-identity')['body']:$r['body'];
};
$stored=static fn():array=>[array_search($setting('site_favicon_media_id'),$pictures,true)?:'none',array_search($setting('site_share_image_media_id'),$pictures,true)?:'none'];
$html=$identity(array_merge($opened(),['site_favicon_media_id'=>$pictures['first'],'site_share_image_media_id'=>$pictures['second']]));
bts_check_same([$stored(),str_contains($html,'Favicon selected. Share image selected.')],[['first','second'],true],'Pictures picked with both actions at Keep are used, and the page says so');
$old=$opened();
$html=$identity($opened());
bts_check_same([$stored(),str_contains($html,'Site identity saved.')&&!str_contains($html,'selected.')],[['first','second'],true],'A save that picks nothing keeps both pictures');
$identity(array_merge($opened(),['site_favicon_media_id'=>$pictures['third'],'site_share_image_media_id'=>$pictures['third']]));
$identity(array_merge($old,['site_name'=>'Named in an older tab']));
bts_check_same([$stored(),$setting('site_name')],[['third','third'],'Named in an older tab'],'A tab opened before they were changed saves the name and leaves the new pictures');
$identity(array_diff_key(array_merge($old,['site_name'=>'Named before the upgrade']),['site_favicon_media_id_shown'=>1,'site_share_image_media_id_shown'=>1]));
bts_check_same([$stored(),$setting('site_name')],[['third','third'],'Named before the upgrade'],'So does a form opened before the upgrade');
// The same tab, once a save of it was refused and corrected.
foreach(['as it opened'=>[],'opened before the upgrade'=>['site_favicon_media_id_shown'=>1,'site_share_image_media_id_shown'=>1]] as $which=>$without){
    $back=bts_form_fields($identity(array_diff_key(array_merge($old,['site_name'=>'Corrected in an older tab','share_image_action'=>'select','site_share_image_media_id'=>'0']),$without)),'name="site_name"');
    $identity(array_merge($back,['share_image_action'=>'keep']));
    bts_check_same([$back['site_name'],$stored(),$setting('site_name')],['Corrected in an older tab',['third','third'],'Corrected in an older tab'],'Refused, corrected and saved, an older tab '.$which.' leaves the new pictures too');
    $identity(array_merge($opened(),['site_name'=>'Named before the upgrade']));
}
$identity(array_merge($opened(),['site_favicon_media_id'=>'0','share_image_action'=>'remove','site_share_image_media_id'=>$pictures['first']]));
bts_check_same($stored(),['third','none'],'Choose an image with the action at Keep keeps the picture, and Remove removes it whatever is picked');
$typed=['site_name'=>'A "new" name & more','site_tagline'=>'A tagline with <a href="https://example.test/">a link</a>','site_footer_text'=>'A new footer','site_share_image_media_id'=>$pictures['second'],'favicon_action'=>'upload'];
$form=array_diff_key(array_merge($opened(),$typed),['show_powered_by'=>1]);
$html=$identity($form,['site_favicon_file'=>['icon.ico','image/x-icon','x']]);
$back=bts_form_fields($html,'name="site_name"');
bts_check(str_contains($html,'Favicons must be JPG, PNG, GIF, or WebP images.')&&$setting('site_name')==='Named before the upgrade'&&$stored()===['third','none'],'A picture that can\'t be a favicon is refused with the reason, and nothing is saved');
bts_check_same(array_replace($typed,array_intersect_key($back,$typed))+['credit'=>isset($back['show_powered_by'])],$typed+['credit'=>false],'The form comes back with the name, tagline, footer, credit and picks as they were sent');
$html=$identity(array_merge($back,['favicon_action'=>'keep']));
bts_check_same([$stored(),$setting('site_name'),$setting('site_footer_text'),$setting('show_powered_by')],[['third','second'],'A "new" name & more','A new footer','0'],'Sent again without that picture, all of it is saved');
$identity(array_merge($opened(),['site_name'=>'New identity','favicon_action'=>'remove','share_image_action'=>'remove']));
bts_expect($stored()===['none','none'],'The pictures are taken off again');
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
// Themes, as the owner manages them: a code-free legacy theme is installed
// through the rendered upload form beside the bundled declarative theme.
$zipPath=bts_temp_file('legacy-theme','.zip');$zip=new ZipArchive();$zip->open($zipPath,ZipArchive::CREATE|ZipArchive::OVERWRITE);
$zip->addFromString('legacy-fixture/theme.json',(string)json_encode(['name'=>'Legacy Fixture','slug'=>'legacy-fixture','version'=>'1.0.0','author'=>'Bonumark test','description'=>'Disposable theme without layouts.','assets'=>['css'=>['assets/css/theme.css'],'images'=>[],'fonts'=>[]]],JSON_UNESCAPED_SLASHES));
$zip->addFromString('legacy-fixture/assets/css/theme.css',"body { color: #111; }\n");$zip->close();$zipBytes=(string)file_get_contents($zipPath);
$s=bms_settings_test_screen($get('theme-install')['body']);
$form=bms_settings_test_nodes($s,'.//form['.bms_settings_test_class('appearance-upload-form').']')[0]??null;
bts_check_same(bms_settings_test_texts($s,'.//section['.bms_settings_test_class('appearance-hero-panel').']/span['.bms_settings_test_class('status-pill').']'),['Code-free only'],'Install Theme says themes are code-free only');
$drop=bms_settings_test_nodes($s,'./label['.bms_settings_test_class('appearance-file-drop').'][@for="theme_zip"]',$form??$s['body'])[0]??null;
bts_check($drop!==null&&bms_settings_test_texts($s,'./span['.bms_settings_test_class('appearance-file-drop-title').']',$drop)===['Choose a theme ZIP']&&count(bms_settings_test_nodes($s,'./input[@id="theme_zip"][@type="file"][@name="theme_zip"][@accept=".zip,application/zip"]',$drop))===1,'Install Theme drop area labels the theme ZIP file input');
$rules=[];foreach(bms_settings_test_nodes($s,'.//ul['.bms_settings_test_class('appearance-rule-list').']/li') as $rule){$rules[bms_settings_test_text($rule->getElementsByTagName('strong')->item(0))]=bms_settings_test_text($rule->getElementsByTagName('span')->item(0));}
bts_check(array_keys($rules)===['Required','Allowed','Rejected','Protected']&&str_contains($rules['Allowed'],'declared private layouts/*.json files'),'Install Theme package rules allow declared layouts/*.json files');
bts_check_same(bms_settings_test_texts($s,'.//button',$form??$s['body']),['Install Theme'],'Install Theme upload action');
$r=bts_request($site,'/admin/theme-install.php',$owner,bms_settings_test_form($s,$form),['files'=>['theme_zip'=>['legacy-fixture.zip','application/zip',$zipBytes]]]);
bts_expect($r['status']===302&&str_ends_with($r['location'],'/admin/theme.php')&&is_dir($root.'/_bonumark_stream/themes/legacy-fixture'),'A legacy theme installs through the rendered upload form');
// The Themes grid: one card per theme with its renderer, layouts and the
// actions that suit it.
$themes=static function() use($get):array{
    $s=bms_settings_test_screen($get('theme')['body']);$cards=[];
    foreach(bms_settings_test_nodes($s,'./div['.bms_settings_test_class('appearance-detail').']/section['.bms_settings_test_class('appearance-theme-grid').'][@aria-label="Installed themes"]/article') as $card){
        $facts=[];foreach(bms_settings_test_nodes($s,'.//dl/div',$card) as $row){$facts[bms_settings_test_text($row->getElementsByTagName('dt')->item(0))]=bms_settings_test_text($row->getElementsByTagName('dd')->item(0));}
        $actions=[];foreach(bms_settings_test_nodes($s,'./footer//a | ./footer//button',$card) as $action){$actions[]=bms_settings_test_text($action).($action->nodeName==='a'?' -> '.$action->getAttribute('href'):'');}
        $cards[bms_settings_test_text(bms_settings_test_nodes($s,'.//h2',$card)[0]??null)]=[in_array('Active',bms_settings_test_texts($s,'.//span['.bms_settings_test_class('status-pill').']',$card),true),($facts['Renderer']??'').', '.($facts['Layouts']??'').' layouts',$actions];
    }
    return [$s,$cards];
};
[$s,$cards]=$themes();
bts_check(bms_settings_test_stylesheet($site,$s,'/assets/admin-appearance.css'),'Themes links the served Appearance stylesheet');
bts_check_same($cards,[
    'Midnight Ledger'=>[true,'Declarative Layouts, 4 layouts',['View Details -> /admin/theme-details.php?slug=default','Edit Settings -> /admin/theme-settings.php']],
    'Legacy Fixture'=>[false,'Legacy Core Renderer, 0 layouts',['View Details -> /admin/theme-details.php?slug=legacy-fixture','Activate','Delete -> /admin/theme-delete.php?slug=legacy-fixture']],
],'Themes grid cards');
foreach(['/admin/theme-details.php?slug=default'=>'Theme Details','/admin/theme-settings.php'=>'Theme Settings'] as $path=>$heading){$r=bts_request($site,$path,$owner);bts_check($r['status']===200&&bms_settings_test_screen($r['body'])['h1']===$heading,'Themes card link opens '.$heading);}
// Theme Details reports the renderer, the layout schema and each declared
// layout file; a legacy theme declares none.
$details=static function(string $slug) use($site,&$owner):array{
    $s=bms_settings_test_screen(bts_request($site,'/admin/theme-details.php?slug='.$slug,$owner)['body']);$facts=[];
    $layout=bms_settings_test_nodes($s,'./div['.bms_settings_test_class('appearance-theme-detail-layout').']')[0]??null;
    foreach($layout===null?[]:bms_settings_test_nodes($s,'.//dl['.bms_settings_test_class('appearance-detail-facts').']/div',$layout) as $row){$facts[bms_settings_test_text($row->getElementsByTagName('dt')->item(0))]=bms_settings_test_text($row->getElementsByTagName('dd')->item(0));}
    $actions=[];foreach($layout===null?[]:bms_settings_test_nodes($s,'.//div['.bms_settings_test_class('appearance-theme-actions').']//a | .//div['.bms_settings_test_class('appearance-theme-actions').']//button',$layout) as $action){$actions[]=bms_settings_test_text($action);}
    $records=[];foreach(bms_settings_test_nodes($s,'./section[div/h2="Declarative layouts"]/div['.bms_settings_test_class('appearance-record-list').']/div') as $row){$records[]=bms_settings_test_text($row);}
    return [array_intersect_key($facts,array_flip(['Renderer','Layout schema','Layouts'])),$actions,$records];
};
bts_check_same($details('default'),[['Renderer'=>'Declarative Layouts','Layout schema'=>'1','Layouts'=>'4'],['Edit Settings'],['layouts/profile.json Profile Validated','layouts/stream-card.json Stream Card Validated','layouts/site-header.json Site Header Validated','layouts/home.json Home Validated']],'Theme Details for the bundled declarative theme');
bts_check_same($details('legacy-fixture'),[['Renderer'=>'Legacy Core Renderer','Layout schema'=>'Not declared','Layouts'=>'0'],['Activate Theme','Delete Theme'],[]],'Theme Details for a legacy theme');
// Theme Settings edits the active theme only: its slug rides along hidden,
// there is no theme choice, and Choose Another Theme leads to Themes.
$s=bms_settings_test_screen($get('theme-settings')['body']);
$form=bms_settings_test_nodes($s,'./div['.bms_settings_test_class('appearance-detail').']/form['.bms_settings_test_class('appearance-theme-settings-form').']')[0]??null;
$active=[];foreach(bms_settings_test_nodes($s,'//*[@name="active_public_theme"]') as $control){$active[]=$control->nodeName.' '.$control->getAttribute('type').' '.$control->getAttribute('value');}
bts_check_same($active,['input hidden default'],'Theme Settings carries the active theme only as a hidden field');
bts_check_same(bms_settings_test_texts($s,'.//div['.bms_settings_test_class('appearance-setting-list').']/div/div['.bms_settings_test_class('appearance-setting-copy').']/label',$form??$s['body']),['Accent','Density','Content width','Show page updated date','Menu button label'],'Theme Settings lists the active theme settings');
$links=[];foreach(bms_settings_test_nodes($s,'.//a',$form??$s['body']) as $a){if(bms_settings_test_text($a)==='Choose Another Theme'){$links[]=$a->getAttribute('href');}}
bts_check_same($links,['/admin/theme.php'],'Theme Settings leaves choosing a theme to Themes');
$r=bts_request($site,'/admin/theme-settings.php',$owner,bms_settings_test_form($s,$form));
bts_check($r['status']===302&&$setting('active_public_theme')==='default'&&str_contains($get('theme-settings')['body'],'value="Explore"'),'Theme Settings form as rendered keeps the active theme and its values');
// Navigation: the menu options with their state, the ordered menu records,
// and the page and custom link additions. The rendered form saves the
// options the owner ticks.
$navigation=static function() use($get):array{
    $s=bms_settings_test_screen($get('navigation')['body']);
    $form=bms_settings_test_nodes($s,'./div['.bms_settings_test_class('appearance-detail').']/form['.bms_settings_test_class('appearance-navigation-form').']')[0]??null;
    $options=[];foreach($form===null?[]:bms_settings_test_nodes($s,'.//div['.bms_settings_test_class('appearance-navigation-option-list').']/label',$form) as $label){$box=$label->getElementsByTagName('input')->item(0);$options[]=bms_settings_test_text($label->getElementsByTagName('strong')->item(0)).($box!==null&&$box->hasAttribute('checked')?': on':': off');}
    $items=[];foreach($form===null?[]:bms_settings_test_nodes($s,'.//div[@aria-label="Current menu items"]/article['.bms_settings_test_class('appearance-navigation-item').']',$form) as $item){
        $fields=bms_settings_test_form($s,$item);$buttons=[];
        foreach(bms_settings_test_nodes($s,'.//button',$item) as $button){$buttons[]=bms_settings_test_text($button).($button->hasAttribute('disabled')?' (disabled)':'');}
        $items[]=[bms_settings_test_texts($s,'./header/span['.bms_settings_test_class('appearance-navigation-index').'] | ./header/div/h3 | ./header/div/code',$item),[$fields['nav_label'][0]??'',$fields['nav_url'][0]??'',$fields['nav_target'][0]??''],$buttons];
    }
    $additions=[];foreach(bms_settings_test_nodes($s,'./div['.bms_settings_test_class('appearance-detail').']/section/div['.bms_settings_test_class('appearance-navigation-add-grid').']/form') as $add){$fields=bms_settings_test_form($s,$add);unset($fields['csrf_token']);ksort($fields);$additions[]=[bms_settings_test_text(bms_settings_test_nodes($s,'./div/h3',$add)[0]??null),$fields,bms_settings_test_texts($s,'.//button | .//div['.bms_settings_test_class('empty-state').']/h3',$add)];}
    return ['screen'=>$s,'form'=>$form,'options'=>$options,'items'=>$items,'additions'=>$additions];
};
$state=$navigation();
bts_check_same($state['options'],['Display public navigation: off','Show automatic account links: off'],'Navigation options show the saved menu state');
bts_check_same($state['items'],[
    [['1','Second','/second/'],['Second','/second/','_blank'],['Up (disabled)','Down','Remove']],
    [['2','Third','https://example.test/third'],['Third','https://example.test/third','_blank'],['Up','Down (disabled)','Remove']],
],'Navigation lists the menu as ordered, editable records');
bts_check_same($state['additions'],[
    ['Add a page',['nav_action'=>'add_page'],['No published pages.']],
    ['Add a custom link',['custom_label'=>'','custom_target'=>'_self','custom_url'=>'','nav_action'=>'add_custom'],['Add Custom Link']],
],'Navigation offers page and custom link additions');
$r=bts_request($site,'/admin/navigation.php',$owner,bms_settings_test_form($state['screen'],$state['form'],['primary_navigation_enabled','public_navigation_account_links_enabled']));
$state=$navigation();
bts_check($r['status']===302&&str_contains($state['screen']['html'],'Navigation saved.'),'Navigation form as rendered saves');
bts_check_same([$state['options'],count($state['items']),array_column($state['additions'],1)],[['Display public navigation: on','Show automatic account links: on'],2,[['nav_action'=>'add_page','primary_navigation_enabled'=>'1','public_navigation_account_links_enabled'=>'1'],['custom_label'=>'','custom_target'=>'_self','custom_url'=>'','nav_action'=>'add_custom','primary_navigation_enabled'=>'1','public_navigation_account_links_enabled'=>'1']]],'Navigation shows both options on, and the additions keep them');
// The public site header: the bundled theme composes it from its validated
// site-header layout, with the menu label and menu core prepared; a legacy
// theme gets the core header from the same data.
$header=static function() use($site):array{
    $jar=[];$s=bms_settings_test_screen(bts_request($site,'/',$jar)['body']);$h=bms_settings_test_nodes($s,'//header['.bms_settings_test_class('site-header').']')[0]??null;
    if($h===null){return [];}
    $layout=bms_settings_test_nodes($s,'.//div[@data-bms-layout]',$h)[0]??null;
    return [
        'declarative'=>in_array('is-declarative-site-header',explode(' ',$h->getAttribute('class')),true),
        'layout'=>$layout===null?'':$layout->getAttribute('data-bms-layout').' schema '.$layout->getAttribute('data-bms-layout-schema'),
        'components'=>array_map(static fn(DOMElement $node):string=>$node->getAttribute('data-bms-component'),bms_settings_test_nodes($s,'.//*[@data-bms-component]',$h)),
        'toggle'=>bms_settings_test_texts($s,'.//button[@data-stream-menu-toggle][@aria-controls="site-primary-nav"]',$h),
        'menu'=>bms_settings_test_texts($s,'.//nav[@id="site-primary-nav"]//a',$h),
    ];
};
$menu=$header()['menu']??[];
bts_check_same($header(),['declarative'=>true,'layout'=>'site-header schema 1','components'=>['site-header.site-identity','site-header.menu-toggle','site-header.primary-navigation'],'toggle'=>['Explore'],'menu'=>$menu],'Bundled theme composes the site header from its declarative layout');
bts_check(array_slice($menu,0,2)===['Second','Third']&&in_array('Sign in',$menu,true),'Declarative site header shows the menu with its account links');
[$s]=$themes();$activate=static function(array $s,string $slug) use($site,&$owner):array{foreach(bms_settings_test_nodes($s,'.//form[.//input[@name="theme_action"][@value="activate"]][.//input[@name="slug"][@value="'.$slug.'"]]') as $form){return bts_request($site,'/admin/theme.php',$owner,bms_settings_test_form($s,$form));}return ['status'=>0];};
bts_expect($activate($s,'legacy-fixture')['status']===302&&$setting('active_public_theme')==='legacy-fixture','The legacy theme activates through its Themes card');
bts_check_same($header(),['declarative'=>false,'layout'=>'','components'=>[],'toggle'=>['Menu'],'menu'=>$menu],'A legacy theme gets the core site header from the same data');
[$s,$cards]=$themes();
bts_check_same($cards['Midnight Ledger'][2]??[],['View Details -> /admin/theme-details.php?slug=default','Activate'],'The inactive bundled theme offers activation, never deletion');
bts_expect($activate($s,'default')['status']===302&&$setting('active_public_theme')==='default','The bundled theme activates through its Themes card');
bts_check_same($header()['declarative']??null,true,'The declarative site header returns with the bundled theme');
// Deleting a theme: blocked for the bundled theme; a typed confirmation
// for another, which removes its package and public assets.
$s=bms_settings_test_screen(bts_request($site,'/admin/theme-delete.php?slug=default',$owner)['body']);
bts_check_same([bms_settings_test_texts($s,'.//div['.bms_settings_test_class('appearance-blocked-state').']/p | .//div['.bms_settings_test_class('appearance-blocked-state').']/h3'),count(bms_settings_test_nodes($s,'.//form'))],[['This theme cannot be deleted.'],0],'Deleting the bundled theme is blocked, with no form');
$deletion=static function() use($site,&$owner):array{$s=bms_settings_test_screen(bts_request($site,'/admin/theme-delete.php?slug=legacy-fixture',$owner)['body']);return [$s,bms_settings_test_nodes($s,'.//form['.bms_settings_test_class('appearance-delete-form').']')[0]??null];};
[$s,$form]=$deletion();
bts_check_same([bms_settings_test_names($s,$form),bms_settings_test_texts($s,'./label[@for="confirm_slug"] | .//button',$form??$s['body'])],[['csrf_token','slug','confirm_slug'],['Type legacy-fixture to confirm','Delete Theme']],'Deleting another theme asks for its slug');
$r=bts_request($site,'/admin/theme-delete.php?slug=legacy-fixture',$owner,['confirm_slug'=>'legacy']+bms_settings_test_form($s,$form));
clearstatcache();bts_check($r['status']===302&&is_dir($root.'/_bonumark_stream/themes/legacy-fixture')&&is_dir($root.'/assets/themes/legacy-fixture')&&str_contains($deletion()[0]['html'],'Confirmation did not match the theme slug.'),'A wrong confirmation keeps the theme and says why');
[$s,$form]=$deletion();
$r=bts_request($site,'/admin/theme-delete.php?slug=legacy-fixture',$owner,['confirm_slug'=>'legacy-fixture']+bms_settings_test_form($s,$form));
clearstatcache();bts_check($r['status']===302&&str_ends_with($r['location'],'/admin/theme.php')&&!is_dir($root.'/_bonumark_stream/themes/legacy-fixture')&&!is_dir($root.'/assets/themes/legacy-fixture'),'The confirmed deletion removes the theme package and its public assets');
bts_check_same(array_keys($themes()[1]),['Midnight Ledger'],'Themes lists only the bundled theme after the deletion');

$post('activitypub',['activitypub_action'=>'save','activitypub_follow_policy'=>'automatic']);
bts_expect($setting('activitypub_enabled')==='0'&&$setting('activitypub_paused')==='0'&&$setting('activitypub_delivery_suspended')==='0'&&$setting('activitypub_follow_policy')==='automatic','Federation Save preserves absent checkboxes and approval policy');
$get('activitypub');$post('activitypub',['activitypub_action'=>'save','activitypub_enabled'=>1]);$html=$get('activitypub')['body'];bts_expect($setting('activitypub_enabled')==='0'&&str_contains($html,'ActivityPub settings were not saved. ActivityPub requires an absolute canonical HTTPS URL')&&!str_contains($html,'Your Profile must be public')&&!str_contains($html,'ActivityPub settings saved.'),'Enable fails honestly, saying why, when isolated HTTP identity is not ready');
// A public Profile is asked for when ActivityPub is turned on, and not after (Work 89): a pause can begin and end while it is private.
$address=$setting('base_url');$profile=static function(string $visibility) use($pdo,$prefix):void{$pdo->exec("UPDATE `{$prefix}users` SET profile_visibility='{$visibility}' WHERE id=1");};
$pdo->exec("UPDATE `{$prefix}settings` SET setting_value='https://stream.example' WHERE setting_key='base_url'");
$federation=static function(array $fields) use($get,$post):string{$get('activitypub');$post('activitypub',['activitypub_action'=>'save','activitypub_follow_policy'=>'automatic']+$fields);return $get('activitypub')['body'];};
$profile('private');$html=$federation(['activitypub_enabled'=>1]);
bts_expect($setting('activitypub_enabled')==='0'&&str_contains($html,'ActivityPub settings were not saved. Your Profile must be public before ActivityPub can be turned on')&&!str_contains($html,'canonical HTTPS URL without'),'Turned on with a private Profile, it says that the Profile must be public, and no more');
$profile('public');$federation(['activitypub_enabled'=>1]);bts_expect($setting('activitypub_enabled')==='1','With a public Profile it is turned on');
$profile('private');$federation(['activitypub_enabled'=>1,'activitypub_paused'=>1]);bts_expect($setting('activitypub_paused')==='1','On already, a pause begins while the Profile is private');
$html=$federation(['activitypub_enabled'=>1]);bts_expect($setting('activitypub_paused')==='0'&&$setting('activitypub_enabled')==='1'&&str_contains($html,'ActivityPub settings saved.'),'And it ends');
$pdo->exec("UPDATE `{$prefix}settings` SET setting_value='http://stream.example' WHERE setting_key='base_url'");$html=$federation(['activitypub_enabled'=>1,'activitypub_paused'=>1]);
bts_expect($setting('activitypub_paused')==='0'&&str_contains($html,'ActivityPub requires an absolute canonical HTTPS URL')&&!str_contains($html,'Your Profile must be public'),'The site\'s address is asked for every time');
$federation([]);$profile('public');$pdo->prepare("UPDATE `{$prefix}settings` SET setting_value=? WHERE setting_key='base_url'")->execute([$address]);bts_expect($setting('activitypub_enabled')==='0'&&$setting('base_url')===$address,'Never used, it is turned off again');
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
