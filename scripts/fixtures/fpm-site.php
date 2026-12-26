<?php
/**
 * A disposable site under PHP-FPM behind Nginx, with the shipped server
 * block: for a test that needs a PHP setting a site can't change, which
 * PHP's built-in server can't lock. Load it after disposable-site.php.
 */
declare(strict_types=1);

/** A program on PATH or in the usual system folders, or ''. */
function bts_fpm_binary(array $names): string
{
    $folders = array_unique(array_merge(array_filter(explode(PATH_SEPARATOR, (string)getenv('PATH'))), ['/usr/sbin', '/usr/local/sbin', '/sbin', '/usr/bin', '/usr/local/bin']));
    foreach ($names as $name) {
        foreach ($folders as $folder) {
            $path = rtrim($folder, '/') . '/' . $name;
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }
    }
    return '';
}

/** A PHP-FPM that loads pdo_mysql, this PHP's version first, or ''. */
function bts_fpm_php(): string
{
    foreach (array_unique(['php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php-fpm', 'php-fpm8.5', 'php-fpm8.4', 'php-fpm8.3', 'php-fpm8.2', 'php-fpm8.1']) as $name) {
        $binary = bts_fpm_binary([$name]);
        if ($binary !== '' && str_contains((string)shell_exec(escapeshellarg($binary) . ' -m 2>/dev/null'), 'pdo_mysql')) {
            return $binary;
        }
    }
    return '';
}

/**
 * What a test under PHP-FPM lacks here, or ''. With $require, the value of
 * the test's own BMS_*_REQUIRE variable, '1' in CI, a missing program fails
 * the test; otherwise that part of it is skipped.
 */
function bts_fpm_missing(string $label, string $require): string
{
    $missing = bts_fpm_php() === '' ? 'PHP-FPM with pdo_mysql' : (bts_fpm_binary(['nginx']) === '' ? 'Nginx' : '');
    if ($missing !== '' && $require === '1') {
        bts_check(false, $missing . ' is installed');
    } elseif ($missing !== '') {
        bts_skip($label, $missing . ' is not installed');
    }
    return $missing;
}

/**
 * Run $check with the site $site, installed with serve => false, served by
 * PHP-FPM behind Nginx at the site's own address. $pool holds lines of the
 * pool's configuration, such as php_admin_flag[display_errors] = on. $check
 * gets the path of the pool's PHP error log. Nothing stays compiled between
 * requests, so a test can change the site's files. With $opcache, for a
 * test that sends thousands of requests, a file does while it stays as it
 * was: opcache compares its time at each request, and leaves out one that
 * changed in the last two seconds. Of two requests at once right after a
 * change, one can still run the file as it was: a test opens one address
 * alone first. bts_site() says that it's on, as 'opcache'.
 */
function bts_fpm_serve(string $site, array $pool, callable $check, bool $opcache = false): void
{
    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
    $fpm = bts_fpm_php();
    fwrite(STDOUT, 'PHP-FPM is ' . $fpm . ', ' . trim((string)strtok((string)shell_exec(escapeshellarg($fpm) . ' -v 2>/dev/null'), "\n")) . ".\n");
    $directory = bts_temp_dir('fpm-servers');
    chmod($directory, 0755);
    ['address' => $address, 'root' => $root, 'docroot' => $docroot, 'source' => $source] = bts_site($site);
    $socket = $directory . '/pool.sock';
    $log = $directory . '/pool-php-error.log';
    file_put_contents($directory . '/php-fpm.conf', "[global]\npid = {$directory}/php-fpm.pid\nerror_log = {$directory}/php-fpm.log\ndaemonize = no\n"
        . "\n[pool]\n" . ($isRoot ? "user = root\ngroup = root\n" : '')
        . "listen = {$socket}\nlisten.mode = 0666\npm = ondemand\npm.max_children = 4\npm.process_idle_timeout = 30s\ncatch_workers_output = yes\nclear_env = no\n"
        . "php_admin_value[session.save_path] = {$root}/sessions\nphp_admin_value[error_log] = {$log}\nphp_admin_flag[log_errors] = on\nphp_admin_value[error_reporting] = -1\n"
        . implode("\n", $pool) . "\n");
    if (preg_match('/^server \{.*^\}/ms', (string)file_get_contents($source . '/docs/server/bonumark-stream-nginx.conf'), $block) !== 1) {
        throw new RuntimeException('The shipped Nginx example has no server block.');
    }
    $server = str_replace(['listen 80;', 'server_name example.com;', 'root /var/www/example.com;', 'fastcgi_pass unix:/run/php/php8.3-fpm.sock;'],
        ['listen ' . $address . ';', 'server_name 127.0.0.1;', 'root ' . $docroot . ';', 'fastcgi_pass unix:' . $socket . ';'], $block[0]);
    if (is_file('/etc/nginx/fastcgi_params')) {
        copy('/etc/nginx/fastcgi_params', $directory . '/fastcgi_params');
    } else {
        $params = '';
        foreach (['QUERY_STRING' => '$query_string', 'REQUEST_METHOD' => '$request_method', 'CONTENT_TYPE' => '$content_type', 'CONTENT_LENGTH' => '$content_length', 'SCRIPT_NAME' => '$fastcgi_script_name', 'REQUEST_URI' => '$request_uri', 'DOCUMENT_URI' => '$document_uri', 'DOCUMENT_ROOT' => '$document_root', 'SERVER_PROTOCOL' => '$server_protocol', 'REQUEST_SCHEME' => '$scheme', 'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_SOFTWARE' => 'nginx', 'REMOTE_ADDR' => '$remote_addr', 'REMOTE_PORT' => '$remote_port', 'SERVER_ADDR' => '$server_addr', 'SERVER_PORT' => '$server_port', 'SERVER_NAME' => '$server_name', 'REDIRECT_STATUS' => '200'] as $key => $value) {
            $params .= "fastcgi_param {$key} {$value};\n";
        }
        file_put_contents($directory . '/fastcgi_params', $params);
    }
    $temp = '';
    foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $kind) {
        @mkdir($directory . '/nginx-' . $kind, 0777, true);
        $temp .= "{$kind}_temp_path {$directory}/nginx-{$kind};\n";
    }
    $types = is_file('/etc/nginx/mime.types') ? "include /etc/nginx/mime.types;\n" : "types { text/html html; text/css css; text/javascript js; }\n";
    file_put_contents($directory . '/nginx.conf', ($isRoot ? "user root;\n" : '') . "worker_processes 1;\ndaemon off;\npid {$directory}/nginx.pid;\nerror_log {$directory}/nginx-error.log warn;\n"
        . "events { worker_connections 256; }\nhttp {\n{$types}default_type application/octet-stream;\naccess_log {$directory}/nginx-access.log;\n{$temp}{$server}\n}\n");
    $GLOBALS['bts_sites'][$site]['opcache'] = $opcache;
    $processes = [];
    try {
        $processes[] = bts_start(array_merge([$fpm], $opcache ? ['-d', 'opcache.enable=1', '-d', 'opcache.revalidate_freq=0', '-d', 'opcache.file_update_protection=2'] : ['-d', 'opcache.enable=0'], ['-y', $directory . '/php-fpm.conf', '-F'], $isRoot ? ['-R'] : []), $directory . '/php-fpm.out', $directory, null, $directory . '/php-fpm.conf');
        $processes[] = bts_start([bts_fpm_binary(['nginx']), '-e', $directory . '/nginx-startup.log', '-c', $directory . '/nginx.conf', '-p', $directory], $directory . '/nginx.out', $directory, null, $directory . '/nginx.conf');
        for ($attempt = 0; $attempt < 100 && !file_exists($socket); $attempt++) {
            usleep(100000);
        }
        bts_expect(bts_wait_for_address($address, 10.0), 'Nginx serves the site');
        $check($log);
    } finally {
        foreach (array_reverse($processes) as $process) {
            bts_stop($process);
        }
    }
}
