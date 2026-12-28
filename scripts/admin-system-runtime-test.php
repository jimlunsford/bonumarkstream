<?php
/**
 * System interface and HTTP preservation checks using synthetic data only,
 * against a disposable install (scripts/fixtures/disposable-site.php).
 * Requires explicit BMS_DB_DANGER_RESET=1 and BMS_DB_HOST/NAME/USER/PASS.
 * Creates only random bms_t* tables and a private loopback installation.
 * Diagnostic/capability doubles exist ONLY in the temporary copy. An unconditional
 * barrier stops the real upgrader immediately before backup/copy. No source
 * replacement or upgrade migrations can run. Archives and secrets are never logged.
 * It also reads the Tools, System Check, Scheduled Tasks, Export, Import,
 * Import Markdown, Upgrade, Analytics and Help screens as rendered: groups,
 * steps, records, warnings and the actions each offers.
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
    $run = bts_capture([PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'session.save_path=' . $GLOBALS['root'] . '/sessions', '-r', $script, $key, $cookies[$key]]);
    if ($run['status'] !== 0 || $run['stdout'] !== '') { throw new RuntimeException('Fixture session setup failed.'); }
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
/**
 * A rendered page read as a browser reads it: an XPath over the document and
 * body, the content an Admin screen shows below the shared Admin navigation
 * and notices (div.admin-page-body).
 */
function bms_system_test_screen(string $html): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    return ['xpath' => $xpath, 'body' => $xpath->query('//div[' . bms_system_test_class('admin-page-body') . ']')->item(0) ?? $document->documentElement];
}
/** An XPath test that the node has the class $class. */
function bms_system_test_class(string $class): string
{
    return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
}
/** A node's text as a reader sees it, spaces collapsed; '' for no node. */
function bms_system_test_text(?DOMNode $node): string
{
    return $node === null ? '' : trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}
/** The nodes $query finds, from $context or the screen's body, in document order. */
function bms_system_test_nodes(array $screen, string $query, ?DOMNode $context = null): array
{
    return iterator_to_array($screen['xpath']->query($query, $context ?? $screen['body']), false);
}
/** The text of every node $query finds, from $context or the screen's body. */
function bms_system_test_texts(array $screen, string $query, ?DOMNode $context = null): array
{
    return array_map('bms_system_test_text', bms_system_test_nodes($screen, $query, $context));
}
/** The section of the page body whose own heading reads $heading, or null. */
function bms_system_test_section(array $screen, string $heading): ?DOMNode
{
    return bms_system_test_nodes($screen, './/section[./h2[normalize-space()="' . $heading . '"] or ./div/div/h2[normalize-space()="' . $heading . '"]]')[0] ?? null;
}
/** The message of every notice the page shows the owner. */
function bms_system_test_flashes(array $screen): array
{
    return bms_system_test_texts($screen, '//div[' . bms_system_test_class('flash') . ']//div[' . bms_system_test_class('notice-copy') . ']/p');
}
/**
 * The responsive records $query finds in $section: each cell's label (the
 * label phones show, class $label) => its value, the cells in $skip left out.
 */
function bms_system_test_records(array $screen, ?DOMNode $section, string $query, string $label, array $skip = []): array
{
    $records = [];
    foreach ($section === null ? [] : bms_system_test_nodes($screen, $query, $section) as $record) {
        $cells = [];
        foreach (bms_system_test_nodes($screen, './div', $record) as $cell) {
            $name = bms_system_test_text(bms_system_test_nodes($screen, './span[' . bms_system_test_class($label) . ']', $cell)[0] ?? null);
            if (!in_array($name, $skip, true)) {
                $cells[$name] = trim(substr(bms_system_test_text($cell), strlen($name)));
            }
        }
        $records[] = $cells;
    }
    return $records;
}
/**
 * Whether the page links the stylesheet at $path, such as
 * /assets/admin-operations.css, and the site serves it as CSS: the h=
 * fingerprint of the link is the start of the SHA-256 of the file served.
 */
function bms_system_test_stylesheet(string $site, array $screen, string $path): bool
{
    foreach (bms_system_test_nodes($screen, '//link[@rel="stylesheet"][@href]') as $link) {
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

// System Check's rows and the automatic upgrade capability are renamed in
// the files that define them, and functions.php gets stand-ins that answer
// from data/system-test.json.
foreach ([
    'functions-system-check.php' => ['function bms_security_status(bool $packageFiles = false): array', 'function bms_system_test_real_security_status(bool $packageFiles = false): array'],
    'functions-capabilities.php' => ['function bms_automatic_upgrade_capability(?array $relativePaths = null): array', 'function bms_system_test_real_upgrade_capability(?array $relativePaths = null): array'],
] as $definer => [$from, $to]) {
    $definer = $root . '/_bonumark_stream/app/' . $definer;
    file_put_contents($definer, str_replace($from, $to, (string)file_get_contents($definer)));
}
$functionFile = $root . '/_bonumark_stream/app/functions.php';
$functions = (string)file_get_contents($functionFile);
$functions .= <<<'FIXTURE'

function bms_security_status(bool $packageFiles = false): array {
    $state = json_decode((string)file_get_contents(__DIR__ . '/../data/system-test.json'), true) ?: [];
    if (array_key_exists('checks', $state)) {
        if ($state['checks'] === null) { throw new RuntimeException('Synthetic diagnostic outage'); }
        return $state['checks'];
    }
    return bms_system_test_real_security_status($packageFiles);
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
$upgrader = str_replace('    bms_upgrade_backup_existing($softwareItems, $backupRoot, $publicRoot, $ownFiles, array_map(\'strval\', array_keys($installed + $software)));', '    ' . $barrier, $upgrader, $barrierCount);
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
// Tools as rendered: the Operations stylesheet, then its groups in order.
$toolsScreen=bms_system_test_screen($overview);
bts_check(bms_system_test_stylesheet($site,$toolsScreen,'/assets/admin-operations.css'),'Tools links the served Operations stylesheet');
$toolsGroups=[];
foreach(bms_system_test_nodes($toolsScreen,'./div/section[./h2]') as $section){
    $toolsGroups[bms_system_test_text(bms_system_test_nodes($toolsScreen,'./h2',$section)[0])]=array_map(static fn(DOMElement $link):string=>bms_system_test_text(bms_system_test_nodes($toolsScreen,'.//strong',$link)[0]??$link).' -> '.$link->getAttribute('href'),bms_system_test_nodes($toolsScreen,'.//a[@href]',$section));
}
bts_check_same($toolsGroups,[
    'Inspect and schedule'=>['System Check -> /admin/system-check.php','Scheduled Tasks -> /admin/scheduled-tasks.php'],
    'Move data'=>['Export -> /admin/export.php','Import -> /admin/import.php','Import Markdown -> /admin/import-markdown.php'],
    'Maintain software'=>['Upgrade -> /admin/upgrade.php','Recovery -> /admin/link-recovery.php','Help -> /admin/help.php'],
    'Related settings'=>['Analytics -> /admin/analytics.php','Security -> /admin/security.php','Remote Posting -> /admin/remote-posting.php'],
],'Tools groups data movement, software, diagnostics and related settings');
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
// System Check as rendered: failures, then warnings, then passes, and a
// page that only reports.
bms_system_test_state(['checks'=>[['status'=>'pass','label'=>'Pass fixture','message'=>'Passing.'],['status'=>'warning','label'=>'Warning fixture','message'=>'Warning.'],['status'=>'error','label'=>'Error fixture','message'=>'Failing.']]]);
$checkScreen=bms_system_test_screen($get('system-check')['body']);
$checkRows=static fn(array $screen):array=>array_map(static fn(DOMElement $row):array=>[bms_system_test_text(bms_system_test_nodes($screen,'./span',$row)[0]??null),bms_system_test_text(bms_system_test_nodes($screen,'./div/h3',$row)[0]??null),bms_system_test_text(bms_system_test_nodes($screen,'./div/p',$row)[0]??null)],bms_system_test_nodes($screen,'./div/section/div[@class="system-check-list"]/article[@class="system-check-row"]'));
bts_check_same($checkRows($checkScreen),[['FAIL','Error fixture','Failing.'],['WARN','Warning fixture','Warning.'],['PASS','Pass fixture','Passing.']],'System Check lists failures, then warnings, then passes');
bts_check_same(bms_system_test_texts($checkScreen,'./div/section/h2'),['Hosting and application checks','Interpreting these checks'],'System Check sections');
bts_check(str_starts_with(bms_system_test_texts($checkScreen,'./p',bms_system_test_section($checkScreen,'Interpreting these checks')??$checkScreen['body'])[0]??'','Checks report conditions and do not perform repairs.'),'System Check says checks report conditions and do not perform repairs');
bts_check(bms_system_test_nodes($checkScreen,'.//form')===[],'System Check offers no action that changes the installation');
// The real System Check reports the web-upgrade capability (a double here).
$upgradeRow=static function(array $capability) use ($get,$checkRows):array{
    bms_system_test_state(['capability'=>$capability]);
    foreach($checkRows(bms_system_test_screen($get('system-check')['body'])) as [$status,$label,$message]){if($label==='Web-based software upgrades'){return [$status,$message];}}
    return [];
};
bts_check_same($upgradeRow(['available'=>true,'status'=>'available','blocked'=>[]]),['PASS','Package-managed application files are writable by the web/PHP process. Admin ZIP software upgrades are available.'],'System Check reports available web-based upgrades');
bts_check_same($upgradeRow(['available'=>false,'status'=>'unavailable','blocked'=>[['relative_path'=>'admin/synthetic-locked.php'],['relative_path'=>'admin/synthetic-second.php']]]),['WARN','Core operation is supported, but web-based software upgrades are unavailable because PHP cannot safely replace package-managed application files. First blocked path: admin/synthetic-locked.php (+1 more). Keep the application tree locked and run php scripts/deploy-update.php as the application owner when shell access is available; otherwise use the documented manual/hosting-layer deployment workflow.'],'System Check reports locked hosting as a warning with the owner-run upgrade command');
bts_check_same($upgradeRow(['available'=>false,'status'=>'unknown','blocked'=>[]]),['WARN','Web-based software upgrade capability could not be determined because the installed release manifest is unavailable or invalid.'],'System Check reports an undetermined upgrade capability as a warning');
bms_system_test_state(['checks'=>[]]);
// Settings, timing sources and real publication on disposable content.
foreach ([1,5,15,30,60,7] as $interval) {
    $post('scheduled-tasks',['scheduled_tasks_action'=>'save_settings','scheduled_tasks_expected_interval_minutes'=>(string)$interval,'scheduled_tasks_public_traffic_enabled'=>'1','scheduled_tasks_heartbeat_enabled'=>'1']);
    bts_expect($setting('scheduled_tasks_expected_interval_minutes')===(string)($interval===7?5:$interval),'Expected interval persists allowed value '.$interval);
}
$post('scheduled-tasks',['scheduled_tasks_action'=>'save_settings','scheduled_tasks_expected_interval_minutes'=>'5']);
bts_expect($setting('scheduled_tasks_public_traffic_enabled')==='0' && $setting('scheduled_tasks_heartbeat_enabled')==='0','Unchecked fallbacks save as disabled');
$set('scheduled_tasks_last_status','completed');
foreach (['healthy'=>time(),'stale'=>time()-7200,'unknown'=>0] as $state=>$last) {
    $set('scheduled_tasks_last_run_at',(string)$last);
    $html=$get('scheduled-tasks')['body'];
    bts_expect(str_contains($html,match($state){'healthy'=>'Healthy','stale'=>'Stale',default=>'Not checked yet'}),'Runner '.$state.' remains distinct');
}
// A failed run is not Healthy, and one stored ahead of the clock counts as none.
$set('scheduled_tasks_last_run_at',(string)time());$set('scheduled_tasks_last_status','error');
$html=$get('scheduled-tasks')['body'];
bts_expect(str_contains($html,'Needs attention') && !str_contains($html,'>Healthy<'),'A failed last run needs attention');
$set('scheduled_tasks_last_status','completed');$set('scheduled_tasks_last_run_at',(string)(time()+2592000));
$html=$get('scheduled-tasks')['body'];
bts_expect(str_contains($html,'Not checked yet') && !str_contains($html,'>Healthy<'),'A last run a month ahead counts as none');
$account=function_exists('posix_geteuid') ? (string)(posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
bts_expect(str_contains($html,'Run it as the account') && ($account === '' || str_contains($html,'<code>'.$account.'</code>')),'The screen names the account the cron command runs as');
foreach (['server_cron'=>'Server cron','public_traffic'=>'Public traffic','heartbeat'=>'Browser heartbeat','web_cron'=>'Web cron','manual'=>'Manual run'] as $sourceLabel=>$label) {
    $set('scheduled_tasks_last_run_at',(string)time());$set('scheduled_tasks_last_source',$sourceLabel);
    bts_expect(str_contains($get('scheduled-tasks')['body'],$label),'Runner source: '.$label);
}
$duePost=bms_parse_markdown_string(bms_build_markdown_document(['slug'=>'system-due','title'=>'Disposable due post','seo_title'=>'Disposable due post','date'=>'2026-01-01','scheduled_at'=>gmdate('Y-m-d H:i:s',time()-60)],'Synthetic scheduled body'));
bms_upsert_database_content($duePost,'scheduled','system-due.md',1);
$set('scheduled_tasks_last_run_at',(string)time());$post('scheduled-tasks',['scheduled_tasks_action'=>'run_now']);
bts_expect($pdo->query("SELECT status FROM `{$prefix}posts` WHERE slug='system-due'")->fetchColumn()==='published','Run Tasks Now publishes disposable due record');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}scheduled_task_runs` WHERE source='manual' AND scheduled_posts_published=1")->fetchColumn()>0,'Manual result and published count recorded in history');
$tasksScreen=bms_system_test_screen($get('scheduled-tasks')['body']);$runsSection=bms_system_test_section($tasksScreen,'Recent task runs');
$runs=bms_system_test_records($tasksScreen,$runsSection,'.//div[@class="settings-record-list"]/article[@class="settings-history-record"]','settings-mobile-label',['When']);
bts_check_same(array_map(static fn(array $run):array=>['Details'=>strtok($run['Details']??'','.').'.']+$run,$runs),[['Details'=>'Published 1 due scheduled post.','Source'=>'Manual run','Result'=>'COMPLETED','Published'=>'1']],'Recent task runs show the manual run as a record');
bts_check_same([bms_system_test_texts($tasksScreen,'.//div[@class="settings-record-header settings-history-record"]/span',$runsSection??$tasksScreen['body']),bms_system_test_texts($tasksScreen,'./div//span[@class="static-pill draft"]',$runsSection??$tasksScreen['body'])],[['When','Source','Result','Published','Details'],['1 RUN']],'Recent task runs columns and count');
bts_check(bms_system_test_nodes($tasksScreen,'.//table')===[],'Scheduled Tasks shows no table');
// Force a safe runner failure without changing code, then restore the isolated path.
$lock=$root.'/_bonumark_stream/tmp/scheduled-tasks.lock';if(is_file($lock)){unlink($lock);}mkdir($lock);
$post('scheduled-tasks',['scheduled_tasks_action'=>'run_now']);$html=$get('scheduled-tasks')['body'];rmdir($lock);
bts_expect(str_contains($html,'Could not create the scheduled-task lock file.') && str_contains($html,'Needs attention'),'Manual runner failure is reported honestly');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}scheduled_task_runs` WHERE status='error' AND details='Could not create the scheduled-task lock file.'")->fetchColumn()===1,'A run that could not start is in the history');
// A lock file another account made, which this one can only read.
if(is_file($lock)){unlink($lock);}touch($lock);chmod($lock,0444);
$post('scheduled-tasks',['scheduled_tasks_action'=>'run_now']);
bts_expect($setting('scheduled_tasks_last_status')==='completed','A lock file that can only be read does not stop a run');
chmod($lock,0644);
require_once $root . '/_bonumark_stream/app/scheduler.php';
// The site's own lock file is opened for writing, which flock() needs on a network file system.
$own=$root.'/_bonumark_stream/tmp/lock-probe';touch($own);$handle=bms_scheduled_open_lock($own);
bts_expect(is_resource($handle) && stream_get_meta_data($handle)['mode']==='c','A lock file the site can write is opened for writing');fclose($handle);unlink($own);
$keys=[];
$webCron=static function(string $html):array{$screen=bms_system_test_screen($html);$section=bms_system_test_section($screen,'Protected web cron');return $section===null?[]:[bms_system_test_texts($screen,'./div/span',$section),bms_system_test_texts($screen,'.//button',$section)];};
$webCronStates=['before'=>$webCron($get('scheduled-tasks')['body'])];
for($i=0;$i<2;$i++) {
    $post('scheduled-tasks',['scheduled_tasks_action'=>'generate_web_cron_key']);$html=$get('scheduled-tasks')['body'];$webCronStates[]=$webCron($html);
    preg_match('/id="web-cron-key"[^>]*value="([^"]+)"/',$html,$m);$key=$m[1]??'';
    bts_expect(strlen($key)===64 && hash_equals(bms_scheduled_tasks_web_cron_key_digest($key),$setting('scheduled_tasks_web_cron_key_hash')) && !str_contains($setting('scheduled_tasks_web_cron_key_hash'),$key),'Synthetic cron key generated and stored only as a keyed hash');
    bts_expect(str_contains($html,'X-Bonumark-Cron-Key:') && str_contains($html,'interrupts'),'One-time reveal retains header command and rotation warning');
    bts_expect(!str_contains($get('scheduled-tasks')['body'],$key),'Cron key is not redisplayed');$keys[]=$key;
}
bts_expect($keys[0]!==$keys[1] && !hash_equals(bms_scheduled_tasks_web_cron_key_digest($keys[0]),$setting('scheduled_tasks_web_cron_key_hash')),'Rotation invalidates previous synthetic key');
$post('scheduled-tasks',['scheduled_tasks_action'=>'disable_web_cron']);
bts_expect($setting('scheduled_tasks_web_cron_enabled')==='0' && $setting('scheduled_tasks_web_cron_key_hash')==='','Disable removes cron key and enablement');unset($keys,$key,$html);
$webCronStates['after']=$webCron($get('scheduled-tasks')['body']);
bts_check_same($webCronStates,['before'=>[['DISABLED'],['Enable Web Cron and Generate Key']],0=>[['ENABLED'],['Generate New Web Cron Key','Disable Web Cron']],1=>[['ENABLED'],['Generate New Web Cron Key','Disable Web Cron']],'after'=>[['DISABLED'],['Enable Web Cron and Generate Key']]],'Protected web cron shows its state and actions');
$exportPath=$root.'/admin/export.php';$originalExportSource=(string)file_get_contents($exportPath);
$html=$get('export')['body'];
bts_expect(str_contains($html,'Markdown and Full exports also hold the real name of a place whose post shows only its city or area.'),'The Export page says the exports hold a hidden place name');
bts_expect(!str_contains($html,'Static output unavailable') && preg_match_all('/<button\b[^>]*\sdisabled\b/', $html)===0,'Operational core renderer enables all five export controls');
// Export as rendered: portable outputs apart from private database packages.
$exportScreen=bms_system_test_screen($html);$exportGroups=[];$privateKinds=[];
foreach(bms_system_test_nodes($exportScreen,'./div/section[.//form[@data-export-start]]') as $section){
    $rows=[];
    foreach(bms_system_test_nodes($exportScreen,'.//form[@data-export-start]',$section) as $form){
        $kind=(bms_system_test_nodes($exportScreen,'.//input[@name="export_kind"]',$form)[0]??null)?->getAttribute('value')??'';
        $rows[]=[bms_system_test_text(bms_system_test_nodes($exportScreen,'.//h3',$form)[0]??null),$kind,bms_system_test_text(bms_system_test_nodes($exportScreen,'.//button',$form)[0]??null)];
        if(bms_system_test_texts($exportScreen,'.//h3/span',$form)===['Private']){$privateKinds[]=$kind;}
    }
    $exportGroups[]=[bms_system_test_text(bms_system_test_nodes($exportScreen,'./h2',$section)[0]??null),bms_system_test_texts($exportScreen,'./div[@class="system-warning"]/strong',$section),$rows];
}
bts_check_same($exportGroups,[
    ['Portable content and public-facing outputs',[],[['Markdown','markdown','Export Markdown'],['Static Site','static','Export Static Site'],['Media','media','Export Media']]],
    ['Private database packages',['Sensitive account and security data'],[['Database Private','database','Export Database'],['Full package Private','full','Export Full package']]],
],'Export keeps portable outputs apart from private database packages');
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
    $accountData=false;for($i=0;$i<$zip->numFiles && !$accountData;$i++){$accountData=str_contains((string)$zip->getFromIndex($i),'password_hash');}
    bts_check($accountData===in_array($kind,$privateKinds,true),'Export '.$kind.': account data only in a package the screen marks Private');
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
// Import as rendered: the steps, and which of them writes.
$importSteps=static function(string $html):array{$screen=bms_system_test_screen($html);return array_map(static fn(DOMElement $h2):array=>[bms_system_test_text($h2),bms_system_test_text(bms_system_test_nodes($screen,'../../span[@class="operation-risk-label is-safe" or @class="operation-risk-label is-sensitive" or @class="operation-risk-label"]',$h2)[0]??null)],bms_system_test_nodes($screen,'.//h2'));};
$importScreen=bms_system_test_screen($get('import')['body']);
bts_check_same(bms_system_test_texts($importScreen,'./div/ol[@aria-label="Import stages"]/li'),['Upload','Review preview','Confirm import'],'Import names its three stages');
bts_check_same($importSteps($get('import')['body']),[['1. Upload and create preview','No content written'],['Import formats','Reference']],'Import starts with the preview step, which writes no content');
foreach($sources as $name=>$bytes){$before=$countPosts();$response=$stage($name,$bytes);
    if($name==='fixture.md'){bts_check_same($importSteps($response['body']),[['1. Upload and create preview','No content written'],['2. Review 1 prepared item(s)',''],['3. Confirm the database import','Writes database'],['Import formats','Reference']],'A preview adds the review step and the database import confirmation');}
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
    if($policy==='import'){bts_expect(str_contains($get('content')['body'],'media file(s) could not be imported'),'Partial media failure is reported after content import');}
}
// Direct private-folder import has no fabricated preview.
$folderScreen=bms_system_test_screen($get('import-markdown')['body']);
bts_check_same([bms_system_test_texts($folderScreen,'./div/p[@class="system-intro"]'),bms_system_test_texts($folderScreen,'./div/div[@class="system-warning"]/strong'),array_map(static fn(DOMElement $link):string=>bms_system_test_text($link).' -> '.$link->getAttribute('href'),bms_system_test_nodes($folderScreen,'./div/div[@class="system-warning"]//a')),bms_system_test_texts($folderScreen,'./div/section/h2'),bms_system_test_texts($folderScreen,'.//button')],[['Advanced migration from private Markdown folders directly into database records.'],['This operation writes immediately.'],['Import -> /admin/import.php'],['Import private folders'],['Import Markdown Folders']],'Import Markdown is the advanced folder migration that writes immediately');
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
$html=$get('upgrade')['body'];bts_expect(str_contains($html,'Not uploaded'),'Upgrade initial state has no pending package');
// Upgrade as rendered: its steps with their risk labels, the history records.
$upgradeSteps=static function(string $html):array{$screen=bms_system_test_screen($html);return array_map(static fn(DOMElement $section):array=>[bms_system_test_text(bms_system_test_nodes($screen,'./div/div/h2',$section)[0]??null),bms_system_test_text(bms_system_test_nodes($screen,'./div/span',$section)[0]??null)],bms_system_test_nodes($screen,'./div/div[@class="system-upgrade-flow"]/div[@class="operations-workflow-main"]/section'));};
$upgradeHistory=static function(string $html):array{$screen=bms_system_test_screen($html);$section=bms_system_test_nodes($screen,'./div/div[@class="system-upgrade-flow"]/section[@class="system-section"][.//div[@class="operations-record-heading"]]')[0]??null;$records=[];
    foreach($section===null?[]:bms_system_test_nodes($screen,'./div[@class="operations-record-list"]/article[@class="operations-record operations-upgrade-record"]',$section) as $record){$records[]=[implode(' ',bms_system_test_texts($screen,'./div[@class="operations-record-cell is-version-change"]/strong/span',$record)),bms_system_test_texts($screen,'./div/span[@class="operations-mobile-label"]',$record),bms_system_test_texts($screen,'./div/span[contains(@class,"static-pill")]',$record)];}
    sort($records);
    return $section===null?[]:[bms_system_test_texts($screen,'./div/div/h2',$section),bms_system_test_texts($screen,'./div[@class="operations-record-heading"]/span',$section),bms_system_test_texts($screen,'./div[@class="operations-record-header operations-upgrade-record"]/span',$section),$records,bms_system_test_texts($screen,'./div[@class="operations-empty-state"]/h3',$section)];};
$upgradeScreen=bms_system_test_screen($html);
bts_check_same($upgradeSteps($html),[['1. Upload and check a trusted release ZIP','Precheck only']],'Upgrade starts with the package check, without a final confirmation');
bts_check_same([array_map(static fn(DOMElement $control):string=>$control->getAttribute('name'),bms_system_test_nodes($upgradeScreen,'.//form[@class="operations-workflow-main upgrade-form"]//input')),bms_system_test_texts($upgradeScreen,'.//form[@class="operations-workflow-main upgrade-form"]//button')],[['csrf_token','upgrade_zip'],['Upload and Check Package']],'Upgrade package check form');
bts_check_same($upgradeHistory($html),[['Recent upgrade attempts'],['0 RECORDS'],[],[],['No upgrade history returned.']],'Upgrade history starts empty and says so');
bts_check(bms_system_test_nodes($upgradeScreen,'.//table')===[],'Upgrade shows no table');
$response=$uploadUpgrade('not a zip');bts_expect($response['status']===302 && str_contains($get('upgrade')['body'],'Could not open the uploaded ZIP package.'),'Invalid package fails precheck and says why');
$olderEntries=['_bonumark_stream/VERSION'=>"0.4.0\n",'VERSION'=>"0.4.0\n",'_bonumark_stream/PACKAGE.json'=>json_encode(['name'=>'bonumark-stream','version'=>'0.4.0']),'admin/index.php'=>"<?php // Synthetic, never installed.\n"];$olderManifest=[];foreach($olderEntries as $path=>$bytes){$olderManifest[]=['path'=>$path,'sha256'=>hash('sha256',$bytes)];}
$olderEntries['_bonumark_stream/RELEASE-MANIFEST.json']=json_encode(['name'=>'bonumark-stream','version'=>'0.4.0','files'=>$olderManifest]);
$response=$uploadUpgrade(bms_system_test_zip($olderEntries));bts_expect($response['status']===302 && str_contains($get('upgrade')['body'],'This package is not newer than the installed version.'),'An older package is refused with the reason');
$response=$uploadUpgrade($package);bts_expect($response['status']===200 && str_contains($response['body'],'99.0.0') && str_contains($response['body'],'9999_system_fixture'),'Valid manifest package and pending migration display');
$precheckScreen=bms_system_test_screen($response['body']);$checkPanel=bms_system_test_nodes($precheckScreen,'.//section[@class="system-section upgrade-check-panel"]')[0]??null;
$precheckCards=static function(array $screen):array{$cards=[];foreach(bms_system_test_nodes($screen,'.//div[@class="upgrade-status-grid"]/div') as $card){$cards[bms_system_test_text(bms_system_test_nodes($screen,'./span',$card)[0]??null)]=bms_system_test_text(bms_system_test_nodes($screen,'./strong',$card)[0]??null);}return $cards;};
bts_check_same($upgradeSteps($response['body']),[['1. Upload and check a trusted release ZIP','Precheck only'],['2. Review and authorize the upgrade','Final confirmation']],'A checked package adds the final confirmation step');
$cards=$precheckCards($precheckScreen);unset($cards['Public output']);
bts_check_same($cards,['Current version'=>'v'.trim((string)file_get_contents($root.'/_bonumark_stream/VERSION')),'Uploaded version'=>'v99.0.0','Backup folder'=>'Writable','Software write access'=>'Ready','Migration status'=>'1 pending'],'The checked package shows versions, backup folder, write access and migrations');
bts_check_same([bms_system_test_texts($precheckScreen,'./p[@class="system-warning"]',$checkPanel??$precheckScreen['body']),array_map(static fn(DOMElement $button):string=>bms_system_test_text($button).($button->hasAttribute('disabled')?' (disabled)':''),bms_system_test_nodes($precheckScreen,'./form[@id="upgrade-confirm-form"]/button',$checkPanel??$precheckScreen['body']))],[['Run Upgrade replaces package-managed software and may run database migrations. Cancel Package only discards this pending upload; it does not roll back an installed upgrade.'],['Run Upgrade','Cancel Package']],'The final confirmation says what Run Upgrade replaces and offers Run Upgrade or Cancel Package');
bts_check(bms_system_test_nodes($precheckScreen,'.//table')===[],'Upgrade with a checked package shows no table');
bts_expect(str_contains($response['body'],'Backup folder') && str_contains($response['body'],'Writable') && str_contains($response['body'],'does not verify an external database backup'),'Backup readiness language reflects directory capability only');
bts_expect(!str_contains($response['body'],'/tmp/upgrades/pending/') && !str_contains($response['body'],'"zip_path"'),'Private pending package paths are not exposed');
$post('upgrade',['cancel_upgrade'=>'1']);bts_expect(!str_contains($get('upgrade')['body'],'name="confirm_upgrade"') && glob($root.'/_bonumark_stream/tmp/upgrades/pending/*.zip')===[],'Cancel Package removes staged archive without replacement');
$post('upgrade',['confirm_upgrade'=>'1']);bts_expect(str_contains($get('upgrade')['body'],'confirmation expired') && !file_exists($root.'/_bonumark_stream/data/install-barrier.txt'),'Expired confirmation never reaches installer');
bms_system_test_state(['checks'=>[],'capability'=>['available'=>false,'status'=>'unavailable','blocked'=>[['relative_path'=>'admin/synthetic-locked.php']]]]);
$response=$uploadUpgrade($package);$html=$response['body'];
bts_expect(preg_match('/name="confirm_upgrade"[^>]*disabled/',$html)===1 && str_contains($html,'Keep those permissions locked'),'Locked hosting disables Run Upgrade and retains manual guidance');
$lockedScreen=bms_system_test_screen($html);$capabilitySection=bms_system_test_section($lockedScreen,'Web-based software upgrades are unavailable on this installation.');
bts_check_same($capabilitySection===null?[]:[bms_system_test_texts($lockedScreen,'.//code',$capabilitySection),bms_system_test_texts($lockedScreen,'./div/span',$capabilitySection)],[['php scripts/deploy-update.php /path/to/release.zip','admin/synthetic-locked.php'],['Web upgrade unavailable']],'Upgrade hands locked hosting to the owner-run upgrade command and names the first blocked path');
bts_check_same([$precheckCards($lockedScreen)['Software write access']??'',bms_system_test_texts($lockedScreen,'.//details[@class="upgrade-details upgrade-precheck-details"]//p[strong="Automatic-upgrade blocker:"]'),array_map(static fn(DOMElement $button):string=>bms_system_test_text($button).($button->hasAttribute('disabled')?' (disabled)':''),bms_system_test_nodes($lockedScreen,'.//form[@id="upgrade-confirm-form"]/button'))],['Manual required',['Automatic-upgrade blocker: admin/synthetic-locked.php'],['Run Upgrade (disabled)','Cancel Package']],'Upgrade precheck on locked hosting names the blocker and disables Run Upgrade');
$post('upgrade',['confirm_upgrade'=>'1']);$forced=$get('upgrade')['body'];bts_expect(!file_exists($root.'/_bonumark_stream/data/install-barrier.txt') && str_contains($forced,'cannot safely replace'),'Forced POST still hits existing server-side capability guard');
bts_check_same(bms_system_test_flashes(bms_system_test_screen($forced)),['This PHP process cannot safely replace package-managed application files. First blocked path: admin/synthetic-locked.php. If this is the web/PHP-FPM process, keep the application tree locked and use php scripts/deploy-update.php as the application owner.'],'A forced Run Upgrade on locked hosting is refused with the owner-run command');
bms_system_test_state(['checks'=>[]]);$available=bms_system_test_screen($get('upgrade')['body']);
bts_check(bms_system_test_section($available,'Web-based software upgrades are unavailable on this installation.')===null && bms_system_test_texts($available,'./div/dl/div[dt="Web upgrade"]/dd')===['Write access available'],'Upgrade shows no owner-run hand-off when web upgrades are available');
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
bts_check_same($upgradeHistory($history),[['Recent upgrade attempts'],['2 RECORDS'],['Version change','Status','Ran'],[['v0.8.2 → v0.8.3',['Version change','Status','Ran'],['COMPLETE']],['v0.8.3 → v0.8.4',['Version change','Status','Ran'],['RECOVERY_REQUIRED']]],[]],'Upgrade history lists each attempt as a version change record');
bts_check(bms_system_test_nodes(bms_system_test_screen($history),'.//table')===[],'Upgrade history shows no table');
// Analytics as rendered: deleting aggregate data needs the typed confirmation.
$pdo->exec("INSERT INTO `{$prefix}analytics_daily` (report_date,page_path,page_views,updated_at) VALUES (UTC_DATE(),'/system-fixture/',3,UTC_TIMESTAMP())");
$analyticsRows=static fn():int=>(int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}analytics_daily`")->fetchColumn();
$analyticsScreen=bms_system_test_screen($get('analytics')['body']);$dangerZone=bms_system_test_nodes($analyticsScreen,'.//form[@class="panel operations-danger-zone analytics-danger-zone"]')[0]??null;
bts_check_same($dangerZone===null?[]:[bms_system_test_texts($analyticsScreen,'./h2 | ./label | ./button',$dangerZone),array_map(static fn(DOMElement $input):string=>$input->getAttribute('name'),bms_system_test_nodes($analyticsScreen,'.//input',$dangerZone))],[['Delete all aggregate analytics','Type CLEAR ANALYTICS DATA to confirm','Clear All Analytics Data'],['csrf_token','analytics_action','clear_confirmation']],'Analytics keeps clearing data in its danger zone');
$fields=[];foreach($dangerZone===null?[]:bms_system_test_nodes($analyticsScreen,'.//input',$dangerZone) as $input){$fields[$input->getAttribute('name')]=$input->getAttribute('value');}
$response=bts_request($site,'/admin/analytics.php',$owner,['clear_confirmation'=>'clear analytics']+$fields);
bts_check($response['status']===302 && $analyticsRows()===1 && bms_system_test_flashes(bms_system_test_screen($get('analytics')['body']))===['Analytics data was not cleared. Type CLEAR ANALYTICS DATA to confirm.'],'Analytics keeps its data without the exact confirmation and says why');
$response=bts_request($site,'/admin/analytics.php',$owner,['clear_confirmation'=>'CLEAR ANALYTICS DATA']+$fields);
bts_check($response['status']===302 && $analyticsRows()===0 && bms_system_test_flashes(bms_system_test_screen($get('analytics')['body']))===['Cleared 1 aggregate analytics row.'],'Analytics clears its aggregate data with the exact confirmation');
// Help as rendered: the product reference, grouped.
$helpBody=$get('help')['body'];$helpScreen=bms_system_test_screen($helpBody);$helpGroups=[];
// Work 65C: with no Site Identity favicon, Help names one empty icon, so a
// browser does not ask the site for /favicon.ico, which it does not have:
// the site answers 404 for it, as the shipped Apache and Nginx rules do.
// Work 65D: the test server answers a missing static file itself, on every
// PHP version, so the check asks it again rather than reading the folder.
$favicon=bts_request($site,'/favicon.ico',$guest);
bts_check_same([array_map(static fn(DOMElement $link):array=>[$link->getAttribute('rel'),$link->getAttribute('href')],bms_system_test_nodes($helpScreen,'//head/link[contains(concat(" ",normalize-space(@rel)," ")," icon ")]')),[$favicon['status'],$favicon['body']]],[[['icon','data:,']],[404,'Not Found']],'With no Site Identity favicon, Help names one empty icon, as the site answers 404 for /favicon.ico');
foreach(bms_system_test_nodes($helpScreen,'./div/div/section') as $section){$helpGroups[bms_system_test_text(bms_system_test_nodes($helpScreen,'./div/div/h2',$section)[0]??null)]=bms_system_test_texts($helpScreen,'.//article/h3',$section);}
bts_check_same([bms_system_test_texts($helpScreen,'./div/p[@class="system-intro"]'),$helpGroups],[['Bonumark Stream product reference. Use System Check to inspect the current installation.'],['Publishing model'=>['Stream Posts','Database-first content','Markdown','Dynamic rendering','Static Site Export'],'Discovery and public features'=>['RSS','XML Sitemap','Local Places','Media'],'Operations and recovery'=>['Import','Export','Scheduled Tasks','Upgrade'],'Go to the screen that owns the problem.'=>['Hosting or permissions','Accounts or remote access','Data movement']]],'Help is the grouped product reference');
// Work 63: the Markdown card links the Markdown reference the install serves, in a new tab.
bts_check_same(array_map(static fn(DOMElement $link):array=>[bms_system_test_text($link),$link->getAttribute('class'),$link->getAttribute('href'),$link->getAttribute('target'),$link->getAttribute('rel')],bms_system_test_nodes($helpScreen,'.//article[h3="Markdown"]//a')),[['Markdown reference (opens in a new tab)','button-link secondary','/docs/MARKDOWN.md','_blank','noopener']],'Help links the Markdown reference in a new tab');
$markdownReference=bts_request($site,'/docs/MARKDOWN.md',$owner);bts_check($markdownReference['status']===200 && str_starts_with((string)$markdownReference['body'],'# Markdown reference'),'The install serves the Markdown reference that Help links');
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
    // BMS_SYSTEM_BROWSER_ELSEWHERE names where it runs instead, as CI does.
    bts_skip('Chrome acceptance of System', (string)getenv('BMS_SYSTEM_BROWSER_ELSEWHERE') ?: 'BMS_SYSTEM_BROWSER_REPORT is unset.');
}

bts_finish('System runtime regression');
