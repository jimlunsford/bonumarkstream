<?php
/**
 * System interface and HTTP preservation checks using synthetic data only,
 * against a disposable install (scripts/fixtures/disposable-site.php).
 * Requires explicit BMS_DB_DANGER_RESET=1 and BMS_DB_HOST/NAME/USER/PASS.
 * Creates only random bms_t* tables and a private loopback installation.
 * Diagnostic/capability doubles exist ONLY in the temporary copy. An unconditional
 * barrier stops the real upgrader immediately before backup/copy. No source
 * replacement or upgrade migrations can run. Archives and secrets are never logged.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

function bms_system_test_zip(array $entries): string
{
    $path = $GLOBALS['root'] . '/test.zip';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $name => $bytes) { $zip->addFromString($name, $bytes); }
    $zip->close();
    $bytes = (string)file_get_contents($path); unlink($path); return $bytes;
}
function bms_system_test_state(array $state): void
{
    file_put_contents($GLOBALS['root'] . '/_bonumark_stream/data/system-test.json', json_encode($state));
}
function bms_system_test_session(array $cookies, string $code): void
{
    $key = array_key_first($cookies);
    $script = 'ini_set("session.use_cookies", "0"); session_cache_limiter(""); session_name($argv[1]); session_id($argv[2]); session_start(); ' . $code . ' session_write_close();';
    $process = proc_open([PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'session.save_path=' . $GLOBALS['root'] . '/sessions', '-r', $script, $key, $cookies[$key]], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process) !== 0 || $out !== '') { throw new RuntimeException('Fixture session setup failed.'); }
}
function bms_system_test_cbor(mixed $value): string
{
    $length = static fn(int $major, int $n): string => $n < 24 ? chr(($major << 5) | $n) : chr(($major << 5) | 24) . chr($n);
    if (is_int($value)) { return $length(0, $value); }
    if (is_string($value)) { return $length(3, strlen($value)) . $value; }
    $out = $length(5, count($value));
    foreach ($value as $k => $v) { $out .= bms_system_test_cbor((string)$k) . bms_system_test_cbor($v); }
    return $out;
}
function bms_system_test_varint(int $n): string
{
    $s=''; do { $s .= chr(($n & 127) | ($n > 127 ? 128 : 0)); $n >>= 7; } while ($n); return $s;
}
function bms_system_test_car(): string
{
    $header = bms_system_test_cbor(['version' => 1]); $out = bms_system_test_varint(strlen($header)) . $header;
    foreach (['Synthetic Bluesky one', 'Synthetic Bluesky two'] as $text) {
        $data = bms_system_test_cbor(['$type' => 'app.bsky.feed.post', 'text' => $text, 'createdAt' => '2026-01-02T10:00:00Z']);
        $block = "\x01\x71\x12\x20" . hash('sha256', $data, true) . $data;
        $out .= bms_system_test_varint(strlen($block)) . $block;
    }
    return $out;
}

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'System Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test'],
    'accounts' => ['commenter' => 'commenter'],
    'php_ini' => ['opcache.enable=0'],
    'serve' => false,
]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
$insertSetting = $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();

$functionFile = $root . '/_bonumark_stream/app/functions.php';
$functions = (string)file_get_contents($functionFile);
$functions = str_replace('function bms_security_status(): array', 'function bms_system_test_real_security_status(): array', $functions);
$functions = str_replace('function bms_automatic_upgrade_capability(?array $relativePaths = null): array', 'function bms_system_test_real_upgrade_capability(?array $relativePaths = null): array', $functions);
$functions .= <<<'FIXTURE'

function bms_security_status(): array {
    $state = json_decode((string)file_get_contents(__DIR__ . '/../data/system-test.json'), true) ?: [];
    if (array_key_exists('checks', $state)) {
        if ($state['checks'] === null) { throw new RuntimeException('Synthetic diagnostic outage'); }
        return $state['checks'];
    }
    return bms_system_test_real_security_status();
}
function bms_automatic_upgrade_capability(?array $relativePaths = null): array {
    $state = json_decode((string)file_get_contents(__DIR__ . '/../data/system-test.json'), true) ?: [];
    return $state['capability'] ?? bms_system_test_real_upgrade_capability($relativePaths);
}
FIXTURE;
file_put_contents($functionFile, $functions);
$upgraderFile = $root . '/_bonumark_stream/app/upgrader.php';
$upgrader = (string)file_get_contents($upgraderFile);
// Existing validation, recovery, write-access and backup-directory guards run.
// Stop unconditionally immediately before backup/copy, so no software can be replaced.
$barrier = "file_put_contents(__DIR__ . '/../data/install-barrier.txt', 'reached'); throw new RuntimeException('Synthetic install barrier: no replacement performed.');";
$upgrader = str_replace('    bms_upgrade_backup_existing($softwareItems, $backupRoot, $publicRoot);', '    ' . $barrier, $upgrader, $barrierCount);
if ($barrierCount !== 1) { throw new RuntimeException('Cannot install upgrade safety barrier.'); }
file_put_contents($upgraderFile, $upgrader);
bms_system_test_state(['checks' => [['status' => 'pass', 'label' => 'Synthetic hosting', 'message' => 'Synthetic diagnostic result.']]]);
bts_server_launch($site);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$guest = [];
$sessions = [];
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username);
    bts_expect($login['response']['status'] === 302, $username . ' authenticates through real login');
    $sessions[$username] = $login['cookies'];
}
$owner =& $sessions['owner'];
$get = static function(string $route) use ($site, &$owner): array { return bts_request($site, '/admin/' . $route . '.php', $owner); };
$token = bts_token($get('tools')['body']);
$post = static function(string $route, array $form) use ($site, &$owner, $token): array { return bts_request($site, '/admin/' . $route . '.php', $owner, ['csrf_token' => $token] + $form); };
$stage = static function(string $name, string $bytes) use ($site, &$owner, $token): array { return bts_request($site, '/admin/import.php', $owner, ['csrf_token' => $token, 'import_action' => 'preview'], ['files' => ['import_file' => [$name, 'application/octet-stream', $bytes]], 'timeout' => 20]); };
$countPosts = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts`")->fetchColumn();
$setting = static function(string $key) use ($pdo, $prefix): string { $q=$pdo->prepare("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key=?");$q->execute([$key]);return (string)$q->fetchColumn(); };
$set = static function(string $key, string $value) use ($insertSetting): void { $insertSetting->execute([$key,$value]); };
$confirm = static function(string $html, array $options = []) use ($post): array {
    preg_match('/name="preview_token" value="([^"]+)"/', $html, $match);
    if (empty($match[1])) { throw new RuntimeException('No staged import token.'); }
    return $post('import', ['import_action'=>'import','preview_token'=>$match[1]] + $options + ['target_status'=>'draft','duplicate_policy'=>'skip','media_policy'=>'remote','preserve_dates'=>'1','range_start'=>'1','batch_size'=>'0']);
};
$actions = [
    'tools'=>['tool_action'=>'run_due_scheduled_posts'], 'scheduled-tasks'=>['scheduled_tasks_action'=>'save_settings'],
    'export'=>['export_kind'=>'database'], 'import'=>['import_action'=>'import','preview_token'=>'invalid'],
    'import-markdown'=>['force_import'=>'1'], 'upgrade'=>['confirm_upgrade'=>'1'],
];
$baselinePosts=$countPosts();$baselineVersion=hash_file('sha256',$root.'/VERSION');
foreach ($actions as $route=>$form) {
    $response=bts_request($site,'/admin/'.$route.'.php',$guest,$form);
    bts_expect($response['status']===302 && str_ends_with($response['location'],'/login.php'),$route.': guest mutation refused');
    $response=bts_request($site,'/admin/'.$route.'.php',$sessions['commenter'],['csrf_token'=>$token]+$form);
    bts_expect($response['status']===403,$route.': commenter mutation refused');
    foreach (['', 'invalid'] as $badToken) {
        $response=bts_request($site,'/admin/'.$route.'.php',$owner,['csrf_token'=>$badToken]+$form);
        bts_expect($response['status']===403,$route.': '.($badToken===''?'missing':'invalid').' CSRF refused');
    }
}
bts_expect($countPosts()===$baselinePosts && hash_file('sha256',$root.'/VERSION')===$baselineVersion,'Rejected actions preserve content and software');
foreach (['tools','system-check','scheduled-tasks','export','import','import-markdown','upgrade','link-recovery','editor-recovery','help'] as $route) {
    $response=$get($route);
    bts_expect($response['status']===200 && substr_count($response['body'],'<h1>')===1,$route.': one semantic page heading');
    bts_expect(str_contains($response['body'],'system-workspace') && str_contains($response['body'],'aria-label="System navigation"'),$route.': scoped System presentation and contextual navigation');
}
$overview=$get('tools')['body'];
foreach (['system-check','scheduled-tasks','export','import','import-markdown','upgrade','help','analytics','security','remote-posting'] as $route) {
    bts_expect(str_contains($overview,'/admin/'.$route.'.php'),'Overview retains '.$route.' destination');
}
// Render diagnostic states through the real page and a source-only diagnostic double.
foreach ([
    'passing'=>[[['status'=>'pass','label'=>'Passing fixture','message'=>'Read-only result.']], 'Healthy', [1,0,0]],
    'warning'=>[[['status'=>'warning','label'=>'Optional capability','message'=>'Intentional host choice.']], 'Review warnings', [0,1,0]],
    'failing'=>[[['status'=>'error','label'=>'Failed fixture','message'=>'Action required.']], 'Needs attention', [0,0,1]],
    'mixed'=>[[['status'=>'pass'],['status'=>'warning'],['status'=>'fail']], 'Needs attention', [1,1,1]],
    'empty'=>[[], 'No check results', [0,0,0]], 'unavailable'=>[null, 'Checks unavailable', [0,0,0]],
] as $name=>[$checksData,$label,$countsExpected]) {
    bms_system_test_state(['checks'=>$checksData]);$html=$get('system-check')['body'];
    bts_expect(str_contains($html,$label),'Diagnostics '.$name.': truthful state');
    foreach (['passing','warning','failing'] as $i=>$suffix) { bts_expect(str_contains($html,$countsExpected[$i].' '.$suffix),'Diagnostics '.$name.': '.$suffix.' count'); }
    if (empty($checksData)) { bts_expect(!str_contains($html,'>Healthy<'),'Diagnostics '.$name.': no false Healthy'); }
    bts_expect(str_contains($get('tools')['body'],$label),'Overview reflects '.$name.' diagnostic source');
}
bms_system_test_state(['checks'=>[]]);
// Settings, timing sources and real publication on disposable content.
foreach ([1,5,15,30,60,7] as $interval) {
    $post('scheduled-tasks',['scheduled_tasks_action'=>'save_settings','scheduled_tasks_expected_interval_minutes'=>(string)$interval,'scheduled_tasks_public_traffic_enabled'=>'1','scheduled_tasks_heartbeat_enabled'=>'1']);
    bts_expect($setting('scheduled_tasks_expected_interval_minutes')===(string)($interval===7?5:$interval),'Expected interval persists allowed value '.$interval);
}
$post('scheduled-tasks',['scheduled_tasks_action'=>'save_settings','scheduled_tasks_expected_interval_minutes'=>'5']);
bts_expect($setting('scheduled_tasks_public_traffic_enabled')==='0' && $setting('scheduled_tasks_heartbeat_enabled')==='0','Unchecked fallbacks save as disabled');
foreach (['healthy'=>time(),'stale'=>time()-7200,'unknown'=>0] as $state=>$last) {
    $set('scheduled_tasks_last_run_at',(string)$last);
    $html=$get('scheduled-tasks')['body'];
    bts_expect(str_contains($html,match($state){'healthy'=>'Healthy','stale'=>'Stale',default=>'Not checked yet'}),'Runner '.$state.' remains distinct');
}
foreach (['server_cron'=>'Server cron','public_traffic'=>'Public traffic','heartbeat'=>'Browser heartbeat','web_cron'=>'Web cron','manual'=>'Manual run'] as $sourceLabel=>$label) {
    $set('scheduled_tasks_last_run_at',(string)time());$set('scheduled_tasks_last_source',$sourceLabel);
    bts_expect(str_contains($get('scheduled-tasks')['body'],$label),'Runner source: '.$label);
}
$duePost=bms_parse_markdown_string(bms_build_markdown_document(['slug'=>'system-due','title'=>'Disposable due post','seo_title'=>'Disposable due post','date'=>'2026-01-01','scheduled_at'=>gmdate('Y-m-d H:i:s',time()-60)],'Synthetic scheduled body'));
bms_upsert_database_content($duePost,'scheduled','system-due.md',1);
$set('scheduled_tasks_last_run_at',(string)time());$post('scheduled-tasks',['scheduled_tasks_action'=>'run_now']);
bts_expect($pdo->query("SELECT status FROM `{$prefix}posts` WHERE slug='system-due'")->fetchColumn()==='published','Run Tasks Now publishes disposable due record');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}scheduled_task_runs` WHERE source='manual' AND scheduled_posts_published=1")->fetchColumn()>0,'Manual result and published count recorded in history');
// Force a safe runner failure without changing code, then restore the isolated path.
$lock=$root.'/_bonumark_stream/tmp/scheduled-tasks.lock';if(is_file($lock)){unlink($lock);}mkdir($lock);
$post('scheduled-tasks',['scheduled_tasks_action'=>'run_now']);$html=$get('scheduled-tasks')['body'];rmdir($lock);
bts_expect(str_contains($html,'Could not create the scheduled-task lock file.'),'Manual runner failure is reported honestly');
$keys=[];
for($i=0;$i<2;$i++) {
    $post('scheduled-tasks',['scheduled_tasks_action'=>'generate_web_cron_key']);$html=$get('scheduled-tasks')['body'];
    preg_match('/id="web-cron-key"[^>]*value="([^"]+)"/',$html,$m);$key=$m[1]??'';
    bts_expect(strlen($key)===64 && password_verify($key,$setting('scheduled_tasks_web_cron_key_hash')),'Synthetic cron key generated and stored only as a hash');
    bts_expect(str_contains($html,'X-Bonumark-Cron-Key:') && str_contains($html,'interrupts'),'One-time reveal retains header command and rotation warning');
    bts_expect(!str_contains($get('scheduled-tasks')['body'],$key),'Cron key is not redisplayed');$keys[]=$key;
}
bts_expect($keys[0]!==$keys[1] && !password_verify($keys[0],$setting('scheduled_tasks_web_cron_key_hash')),'Rotation invalidates previous synthetic key');
$post('scheduled-tasks',['scheduled_tasks_action'=>'disable_web_cron']);
bts_expect($setting('scheduled_tasks_web_cron_enabled')==='0' && $setting('scheduled_tasks_web_cron_key_hash')==='','Disable removes cron key and enablement');unset($keys,$key,$html);
$exportPath=$root.'/admin/export.php';$originalExportSource=(string)file_get_contents($exportPath);
$html=$get('export')['body'];
bts_expect(!str_contains($html,'Static output unavailable') && preg_match_all('/<button\b[^>]*\sdisabled\b/', $html)===0,'Operational core renderer enables all five export controls');
// Remove actual dependencies only in this disposable installation. A partially
// loaded renderer must not make the screen disagree with the POST handler.
$rendererPath=$root.'/_bonumark_stream/app/renderer.php';
rename($rendererPath,$rendererPath.'.fixture-hidden');
$html=$get('export')['body'];
bts_expect(str_contains($html,'Static output unavailable') && preg_match_all('/<button\b[^>]*\sdisabled\b/', $html)===2,'Missing renderer honestly disables Static Site and Full controls');
rename($rendererPath.'.fixture-hidden',$rendererPath);
$pagesPath=$root.'/_bonumark_stream/app/pages.php';
$pagesSource=(string)file_get_contents($pagesPath);
foreach (['missing','load-failure'] as $failure) {
    if($failure==='missing'){rename($pagesPath,$pagesPath.'.fixture-hidden');}
    else{file_put_contents($pagesPath,"<?php throw new RuntimeException('Synthetic renderer dependency failure');\n".substr($pagesSource,5));}
    $html=$get('export')['body'];
    bts_expect(str_contains($html,'Static output unavailable') && preg_match_all('/<button\b[^>]*\sdisabled\b/', $html)===2,'Renderer dependency '.$failure.' disables only Static Site and Full');
    foreach(['static','full'] as $kind){
        $response=$post('export',['export_kind'=>$kind]);
        bts_expect($response['status']===302 && !str_contains(implode("\n",$response['headers']),'application/zip'),'Renderer dependency '.$failure.' rejects forced '.$kind.' download');
    }
    if($failure==='missing'){rename($pagesPath.'.fixture-hidden',$pagesPath);}
    else{file_put_contents($pagesPath,$pagesSource);}
}
bts_expect(!str_contains($get('export')['body'],'Static output unavailable'),'Restored renderer dependencies re-enable static exports');
// No archive bytes are printed or retained outside the private temporary directory.
file_put_contents($root.'/media/synthetic.txt','Synthetic media');
foreach (['markdown','static','media','database','full'] as $kind) {
    $response=$post('export',['export_kind'=>$kind]);$headers=implode("\n",$response['headers']);
    bts_expect($response['status']===200 && str_contains($headers,'application/zip') && str_contains($headers,'attachment; filename="bonumark-stream-export-'.$kind.'-'),'Export '.$kind.': ZIP download and filename contract');
    $path=$root.'/download.zip';file_put_contents($path,$response['body']);$zip=new ZipArchive();bts_expect($zip->open($path)===true,'Export '.$kind.': readable ZIP');
    bts_expect(str_contains((string)$zip->getFromName('EXPORT.txt'),'Type: '.$kind),'Export '.$kind.': correct declared type');
    $entry=match($kind){'markdown'=>'markdown/manifest.json','static'=>'static/assets/style.css','media'=>'media/synthetic.txt','database'=>'database/bonumark.sql','full'=>'database/bonumark.sql'};
    bts_expect($zip->locateName($entry)!==false,'Export '.$kind.': baseline content entry');
    if(in_array($kind,['static','full'],true)){
        bts_expect(str_contains((string)$zip->getFromName('static/index.html'),'Synthetic scheduled body'),'Export '.$kind.': rendered homepage contains the published Stream Post');
        $postHtml=(string)$zip->getFromName('static/stream/system-due/index.html');
        bts_expect(str_contains($postHtml,'Disposable due post') && str_contains($postHtml,'Synthetic scheduled body'),'Export '.$kind.': published Stream Post title and body survive ZIP finalization');
    }
    if($kind==='full'){bts_expect($zip->locateName('markdown/manifest.json')!==false && $zip->locateName('media/synthetic.txt')!==false,'Full export retains content and media');}
    if(in_array($kind,['database','full'],true)){bts_expect(str_contains((string)$zip->getFromName($entry),'password_hash'),'Private export includes synthetic account data and must remain private');}
    $zip->close();unlink($path);unset($response);
    bts_expect(glob($root.'/_bonumark_stream/tmp/exports/*.zip')===[],'Export '.$kind.': temporary output removed');
}
// ZIP absence is simulated only in the copied export template, then restored.
$exportPath=$root.'/admin/export.php';$exportSource=(string)file_get_contents($exportPath);
file_put_contents($exportPath,str_replace("class_exists('ZipArchive')",'false',$exportSource));
$html=$get('export')['body'];bts_expect(preg_match_all('/<button\b[^>]*\sdisabled\b/', $html)===5 && str_contains($html,'Exports unavailable'),'ZipArchive unavailable disables all five exports');
bts_expect($post('export',['export_kind'=>'markdown'])['status']===302,'ZipArchive unavailable rejects forced POST');file_put_contents($exportPath,$originalExportSource);
// Every supported parser stages actual bytes over HTTP, without committing content.
$markdown="---\ntitle: Synthetic import\nslug: system-markdown\ndate: 2026-01-02\nstatus: draft\n---\nSynthetic body.\n";
$wxr='<?xml version="1.0"?><rss xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><wp:wxr_version>1.2</wp:wxr_version><item><title>WXR fixture</title><wp:post_type>post</wp:post_type><wp:status>publish</wp:status><wp:post_name>system-wxr</wp:post_name><wp:post_date>2026-01-02 10:00:00</wp:post_date><content:encoded><![CDATA[<p>Synthetic WXR body.</p>]]></content:encoded></item></channel></rss>';
$sources=[
    'fixture.md'=>$markdown,
    'fixture.json'=>json_encode([['title'=>'JSON fixture','slug'=>'system-json','body'=>'Synthetic JSON body','date'=>'2026-01-02','status'=>'published']]),
    'fixture.xml'=>$wxr,
    'bonumark.zip'=>bms_system_test_zip(['EXPORT.txt'=>"Bonumark Stream export\nType: markdown\nVersion: 0.8.3\n",'markdown/posts/drafts/system-bonumark.md'=>str_replace('system-markdown','system-bonumark',$markdown)]),
    'twitter.zip'=>bms_system_test_zip(['data/tweets.js'=>'window.YTD.tweets.part0 = '.json_encode([['tweet'=>['id_str'=>'123456','full_text'=>'Synthetic tweet #test','created_at'=>'Fri Jan 02 10:00:00 +0000 2026']]])]),
    'fixture.car'=>bms_system_test_car(),
];
foreach($sources as $name=>$bytes){$before=$countPosts();$response=$stage($name,$bytes);
    bts_expect($response['status']===200 && str_contains($response['body'],'name="preview_token"'),'Import '.$name.': real parser creates preview');
    bts_expect($countPosts()===$before,'Import '.$name.': preview makes no content commit');
    bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}import_previews` WHERE state='ready'")->fetchColumn()===1 && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}import_preview_items`")->fetchColumn()>0,'Import '.$name.': private preview storage inspected');
    if($name==='fixture.car'){
        bts_expect(str_contains($response['body'],'name="batch_size" value="0"') && str_contains($response['body'],'name="media_policy" value="remote"'),'Bluesky preserves whole-set and media restrictions');
        $confirm($response['body'],['batch_size'=>'1','range_start'=>'2','media_policy'=>'import']);bts_expect($countPosts()===$before+2,'Bluesky ignores incompatible batch/media overrides and imports full text set');
    }else{$post('import',['import_action'=>'clear']);bts_expect(!str_contains($get('import')['body'],'name="preview_token"'),'Import '.$name.': Clear Preview removes staged UI');}
}
$response=$stage('bad.json','{broken');bts_expect($response['status']===302 && !str_contains($get('import')['body'],'name="preview_token"'),'Malformed source fails staging without a preview');
$response=$stage('empty.json','[]');bts_expect($response['status']===302,'Empty source does not masquerade as a usable preview');
$response=$stage('fixture.md',$markdown);$before=$countPosts();$post('import',['import_action'=>'import','preview_token'=>'invalid']);
bts_expect($countPosts()===$before && str_contains($get('import')['body'],'preview expired'),'Invalid preview token rejects content commit');
$pdo->exec("UPDATE `{$prefix}import_previews` SET updated_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR)");
bts_expect(!str_contains($get('import')['body'],'name="preview_token"'),'Expired preview removes confirmation controls');
$response=$stage('fixture.md',$markdown);$confirm($response['body']);
bts_expect($pdo->query("SELECT status FROM `{$prefix}posts` WHERE slug='system-markdown'")->fetchColumn()==='draft','Draft is the default confirmed target');
bts_expect($pdo->query("SELECT date_published FROM `{$prefix}posts` WHERE slug='system-markdown'")->fetchColumn()==='2026-01-02','Imported date is preserved');
$before=$countPosts();$response=$stage('fixture.md',$markdown);$confirm($response['body']);bts_expect($countPosts()===$before,'Duplicate skip leaves record count unchanged');
$response=$stage('fixture.md',$markdown);$confirm($response['body'],['duplicate_policy'=>'rename']);bts_expect($countPosts()===$before+1,'Duplicate rename creates separate content');
foreach(['published','original'] as $status){$bytes=json_encode([['slug'=>'target-'.$status,'body'=>'Synthetic target','status'=>'published','date'=>'2026-01-02']]);$response=$stage('target.json',$bytes);$confirm($response['body'],['target_status'=>$status]);bts_expect($pdo->query("SELECT status FROM `{$prefix}posts` WHERE slug='target-$status'")->fetchColumn()==='published',$status.' target is preserved');}
$items=[];for($i=1;$i<=52;$i++){$items[]=['slug'=>'batch-'.$i,'body'=>'Synthetic batch '.$i,'date'=>'2026-01-02'];}
$response=$stage('long-synthetic-'.str_repeat('filename-',15).'.json',json_encode($items));
bts_expect(str_contains($response['body'],'Displaying 50 of 52 staged item(s)'),'Preview sample count differs explicitly from total');
$before=$countPosts();$confirm($response['body'],['batch_size'=>'2']);$html=$get('import')['body'];
bts_expect($countPosts()===$before+2 && str_contains($html,'2 of 52 prepared item(s) processed') && str_contains($html,'Import Next Batch'),'Partial batch advances progress and retains confirmation');
$confirm($html,['range_start'=>'3','batch_size'=>'0']);bts_expect($countPosts()===$before+52 && !str_contains($get('import')['body'],'name="preview_token"'),'Final batch commits remainder and clears preview');
foreach(['remote','skip','import'] as $policy){$response=$stage('media.json',json_encode([['slug'=>'policy-'.$policy,'body'=>'Synthetic ![test](http://127.0.0.1:1/private.png)']]));$confirm($response['body'],['media_policy'=>$policy]);$body=(string)$pdo->query("SELECT content_body FROM `{$prefix}posts` WHERE slug='policy-$policy'")->fetchColumn();
    bts_expect($policy==='skip'?!str_contains($body,'private.png'):str_contains($body,'private.png'),'Media policy '.$policy.' preserves existing behavior');
    if($policy==='import'){bts_expect(str_contains($get('content')['body'],'Some media could not be imported'),'Partial media failure is reported after content import');}
}
// Direct private-folder import has no fabricated preview.
$folder=$root.'/_bonumark_stream/content/drafts';if(!is_dir($folder)){mkdir($folder,0700,true);}
file_put_contents($folder.'/folder-fixture.md',str_replace(['system-markdown','Synthetic body.'],['folder-fixture','Folder first body.'],$markdown));$set('database_first_import_complete','0');
$post('import-markdown',[]);bts_expect(trim((string)$pdo->query("SELECT content_body FROM `{$prefix}posts` WHERE slug='folder-fixture'")->fetchColumn())==='Folder first body.','Markdown folders normal import writes disposable record');
file_put_contents($folder.'/folder-fixture.md',str_replace(['system-markdown','Synthetic body.'],['folder-fixture','Folder refreshed body.'],$markdown));$post('import-markdown',[]);
bts_expect(trim((string)$pdo->query("SELECT content_body FROM `{$prefix}posts` WHERE slug='folder-fixture'")->fetchColumn())==='Folder first body.','Completed folder import skips normal repeat');$post('import-markdown',['force_import'=>'1']);
bts_expect(trim((string)$pdo->query("SELECT content_body FROM `{$prefix}posts` WHERE slug='folder-fixture'")->fetchColumn())==='Folder refreshed body.','Force folder import refreshes existing record');
// Genuine package prechecks, with an unconditional barrier before backup/copy.
$packageEntries=['_bonumark_stream/VERSION'=>"99.0.0\n",'VERSION'=>"99.0.0\n",'_bonumark_stream/PACKAGE.json'=>json_encode(['name'=>'bonumark-stream','version'=>'99.0.0','release_name'=>'Synthetic validation fixture']), 'admin/index.php'=>"<?php // Synthetic, never installed.\n",'_bonumark_stream/migrations/9999_system_fixture.php'=>"<?php return [];\n"];
$manifest=[];foreach($packageEntries as $path=>$bytes){$manifest[]=['path'=>$path,'sha256'=>hash('sha256',$bytes)];}
$packageEntries['_bonumark_stream/RELEASE-MANIFEST.json']=json_encode(['name'=>'bonumark-stream','version'=>'99.0.0','files'=>$manifest]);
$package=bms_system_test_zip($packageEntries);
$uploadUpgrade=static function(string $bytes, string $name='synthetic-release.zip') use ($site,&$owner,$token):array{return bts_request($site,'/admin/upgrade.php',$owner,['csrf_token'=>$token],['files'=>['upgrade_zip'=>[$name,'application/octet-stream',$bytes]],'timeout'=>20]);};
bts_expect(str_contains($get('upgrade')['body'],'Not uploaded'),'Upgrade initial state has no pending package');
$response=$uploadUpgrade('not a zip');bts_expect($response['status']===302 && str_contains($get('upgrade')['body'],'Could not open the uploaded ZIP package.'),'Invalid package fails precheck and says why');
$olderEntries=['_bonumark_stream/VERSION'=>"0.4.0\n",'VERSION'=>"0.4.0\n",'_bonumark_stream/PACKAGE.json'=>json_encode(['name'=>'bonumark-stream','version'=>'0.4.0']),'admin/index.php'=>"<?php // Synthetic, never installed.\n"];$olderManifest=[];foreach($olderEntries as $path=>$bytes){$olderManifest[]=['path'=>$path,'sha256'=>hash('sha256',$bytes)];}
$olderEntries['_bonumark_stream/RELEASE-MANIFEST.json']=json_encode(['name'=>'bonumark-stream','version'=>'0.4.0','files'=>$olderManifest]);
$response=$uploadUpgrade(bms_system_test_zip($olderEntries));bts_expect($response['status']===302 && str_contains($get('upgrade')['body'],'This package is not newer than the installed version.'),'An older package is refused with the reason');
$response=$uploadUpgrade($package);bts_expect($response['status']===200 && str_contains($response['body'],'99.0.0') && str_contains($response['body'],'9999_system_fixture'),'Valid manifest package and pending migration display');
bts_expect(str_contains($response['body'],'Backup folder') && str_contains($response['body'],'Writable') && str_contains($response['body'],'does not verify an external database backup'),'Backup readiness language reflects directory capability only');
bts_expect(!str_contains($response['body'],'/tmp/upgrades/pending/') && !str_contains($response['body'],'"zip_path"'),'Private pending package paths are not exposed');
$post('upgrade',['cancel_upgrade'=>'1']);bts_expect(!str_contains($get('upgrade')['body'],'name="confirm_upgrade"') && glob($root.'/_bonumark_stream/tmp/upgrades/pending/*.zip')===[],'Cancel Package removes staged archive without replacement');
$post('upgrade',['confirm_upgrade'=>'1']);bts_expect(str_contains($get('upgrade')['body'],'confirmation expired') && !file_exists($root.'/_bonumark_stream/data/install-barrier.txt'),'Expired confirmation never reaches installer');
bms_system_test_state(['checks'=>[],'capability'=>['available'=>false,'status'=>'unavailable','blocked'=>[['relative_path'=>'admin/synthetic-locked.php']]]]);
$response=$uploadUpgrade($package);$html=$response['body'];
bts_expect(preg_match('/name="confirm_upgrade"[^>]*disabled/',$html)===1 && str_contains($html,'Keep those permissions locked'),'Locked hosting disables Run Upgrade and retains manual guidance');
$post('upgrade',['confirm_upgrade'=>'1']);bts_expect(!file_exists($root.'/_bonumark_stream/data/install-barrier.txt') && str_contains($get('upgrade')['body'],'cannot safely replace'),'Forced POST still hits existing server-side capability guard');
bms_system_test_state(['checks'=>[]]);$response=$uploadUpgrade($package);
bms_system_test_session($owner,'$_SESSION["pending_upgrade"]["backup_ready"] = false;');$html=$get('upgrade')['body'];
bts_expect(preg_match('/name="confirm_upgrade"[^>]*disabled/',$html)===1 && str_contains($html,'blocked until the backup folder is writable'),'Backup-unavailable UI preserves disabled guard');
$post('upgrade',['cancel_upgrade'=>'1']);
$recovery=['status'=>'recovery_required','phase'=>'database_migration','from_version'=>'0.8.3','to_version'=>'99.0.0','backup_path'=>'/private/synthetic/fixture-backup','started_at'=>'2026-01-02T10:00:00Z'];
file_put_contents($root.'/_bonumark_stream/data/upgrade-recovery.json',json_encode($recovery));
$html=$get('upgrade')['body'];bts_expect(str_contains($html,'role="alert"') && strpos($html,'upgrade-recovery-panel')<strpos($html,'upgrade-upload-panel') && str_contains($html,'Do not use another package'),'Recovery warning is prominent before upload and preserves same-package instruction');
bts_expect(str_contains($html,'fixture-backup') && !str_contains($html,'/private/synthetic/'),'Recovery backup reference uses basename only');
// A recovery record without a package digest (an earlier version wrote it)
// cannot prove the package is the same, so resuming needs acknowledgement.
$barrierFile=$root.'/_bonumark_stream/data/install-barrier.txt';
$response=$uploadUpgrade($package);
bts_expect($response['status']===200 && str_contains($response['body'],'This is not the package that started the interrupted upgrade') && str_contains($response['body'],'name="acknowledge_different_package"') && !str_contains($response['body'],'This package matches the recorded recovery target'),'A recovery record without a package digest asks for acknowledgement');
$post('upgrade',['confirm_upgrade'=>'1']);$html=$get('upgrade')['body'];
bts_expect(!file_exists($barrierFile) && str_contains($html,'not the package that started the interrupted upgrade') && str_contains($html,'name="confirm_upgrade"'),'Resuming without acknowledgement is refused before any change and keeps the package staged');
$post('upgrade',['confirm_upgrade'=>'1','acknowledge_different_package'=>'1']);
bts_expect(file_exists($barrierFile),'An explicitly acknowledged package resumes recovery');
@unlink($barrierFile);$post('upgrade',['cancel_upgrade'=>'1']);
// A record with the package digest resumes with that exact ZIP only.
file_put_contents($root.'/_bonumark_stream/data/upgrade-recovery.json',json_encode($recovery+['package_sha256'=>hash('sha256',$package)]));
$html=$get('upgrade')['body'];bts_expect(str_contains($html,hash('sha256',$package)),'Recovery panel shows the recorded package digest');
$response=$uploadUpgrade($package);bts_expect($response['status']===200 && str_contains($response['body'],'This package matches the recorded recovery target') && !str_contains($response['body'],'name="acknowledge_different_package"'),'Recovery accepts the exact recorded package without acknowledgement');
$post('upgrade',['confirm_upgrade'=>'1']);bts_expect(file_exists($barrierFile),'The exact recorded package resumes recovery');
@unlink($barrierFile);$post('upgrade',['cancel_upgrade'=>'1']);
$sameVersion=$packageEntries;$sameVersion['_bonumark_stream/PACKAGE.json']=json_encode(['name'=>'bonumark-stream','version'=>'99.0.0','release_name'=>'Different bytes, same version']);unset($sameVersion['_bonumark_stream/RELEASE-MANIFEST.json']);$manifest=[];foreach($sameVersion as $path=>$bytes){$manifest[]=['path'=>$path,'sha256'=>hash('sha256',$bytes)];}$sameVersion['_bonumark_stream/RELEASE-MANIFEST.json']=json_encode(['name'=>'bonumark-stream','version'=>'99.0.0','files'=>$manifest]);
$otherPackage=bms_system_test_zip($sameVersion);
$response=$uploadUpgrade($otherPackage);bts_expect($response['status']===200 && str_contains($response['body'],'This is not the package that started the interrupted upgrade') && str_contains($response['body'],hash('sha256',$package)) && str_contains($response['body'],hash('sha256',$otherPackage)),'A different package with the recovery version shows both digests');
$post('upgrade',['confirm_upgrade'=>'1']);bts_expect(!file_exists($barrierFile),'A different package with the recovery version never resumes without acknowledgement');
$post('upgrade',['cancel_upgrade'=>'1']);
$different=$packageEntries;$different['_bonumark_stream/PACKAGE.json']=json_encode(['name'=>'bonumark-stream','version'=>'99.0.1']);$different['_bonumark_stream/VERSION']="99.0.1\n";$different['VERSION']="99.0.1\n";unset($different['_bonumark_stream/RELEASE-MANIFEST.json']);$manifest=[];foreach($different as $path=>$bytes){$manifest[]=['path'=>$path,'sha256'=>hash('sha256',$bytes)];}$different['_bonumark_stream/RELEASE-MANIFEST.json']=json_encode(['name'=>'bonumark-stream','version'=>'99.0.1','files'=>$manifest]);
$response=$uploadUpgrade(bms_system_test_zip($different));bts_expect($response['status']===302 && !str_contains($get('upgrade')['body'],'name="confirm_upgrade"'),'Recovery rejects a different target package');
unlink($root.'/_bonumark_stream/data/upgrade-recovery.json');$uploadUpgrade($package);$post('upgrade',['confirm_upgrade'=>'1']);
bts_expect(file_exists($root.'/_bonumark_stream/data/install-barrier.txt'),'Explicit valid confirmation reaches controlled installation barrier');
bts_expect(hash_file('sha256',$root.'/VERSION')===$baselineVersion && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn()===$migrationCount,'Upgrade tests replace no software and run no migrations');
// The upgrader and the owner-run helper record a finished upgrade as 'complete'.
$pdo->exec("INSERT INTO `{$prefix}upgrade_history` (from_version,to_version,status,notes,ran_at) VALUES ('0.8.2','0.8.3','complete','Synthetic history',UTC_TIMESTAMP()), ('0.8.3','0.8.4','recovery_required','Synthetic history',UTC_TIMESTAMP())");
$history=$get('upgrade')['body'];
bts_expect(str_contains($history,'<span class="static-pill generated">COMPLETE</span>'),'Upgrade history shows a finished upgrade with the success pill');
bts_expect(str_contains($history,'<span class="static-pill warning">RECOVERY_REQUIRED</span>'),'Upgrade history shows an upgrade awaiting recovery with the warning pill');
$public=bts_request($site,'/',$guest);bts_expect($public['status']===200 && !str_contains($public['body'],'admin-operations.css'),'Public frontend is unaffected by System presentation');
// Optional Chrome acceptance reuses only this disposable fixture and its
// unconditional upgrade barrier. Reports contain no sessions or ZIP bytes.
$browserReport=(string)getenv('BMS_SYSTEM_BROWSER_REPORT');
if($browserReport!==''){
    bms_system_test_state(['checks'=>[['status'=>'pass','label'=>'Synthetic hosting','message'=>'Synthetic diagnostic result.']]]);
    foreach ([['browser-post','Browser Published Post','published','published'],['browser-page','Browser Published Page','pages/published','published'],['browser-draft','Browser Private Draft','drafts','draft'],['browser-future','Browser Future Post','scheduled','scheduled']] as [$slug,$title,$section,$status]) {
        $fields=['slug'=>$slug,'title'=>$title,'seo_title'=>$title,'date'=>'2026-01-02','status'=>$status,'content_type'=>str_starts_with($section,'pages/')?'page':'stream','scheduled_at'=>'2099-01-02 12:00:00'];
        bms_upsert_database_content(bms_parse_markdown_string(bms_build_markdown_document($fields,'Synthetic browser body for '.$slug.'.')),$section,$slug.'.md',1);
    }
    $browser=bts_command(['node',__DIR__.'/admin-system-browser-test.cjs',$root,$base,$browserReport,BTS_OWNER_PASSWORD],$root.'/browser.log');
    fwrite(STDOUT,(string)file_get_contents($root.'/browser.log'));
    if($browser['status']!==0){throw new RuntimeException('Chrome acceptance failed.');}
    if(hash_file('sha256',$root.'/VERSION')!==$baselineVersion || (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn()!==$migrationCount){throw new RuntimeException('Browser verification altered software or migrations.');}
}else{
    bts_skip('Chrome acceptance of System', 'BMS_SYSTEM_BROWSER_REPORT is unset.');
}

bts_finish('System runtime regression');
