<?php
// 0038 changes no data. Each runner, of this version and of every earlier
// one, loads a pending migration with require in the process that copied the
// new release's files, right after copying them. Loading this one has PHP's
// opcode cache recompile each PHP file of the release from the copy on disk
// the next time a request loads it, so the request after an upgrade runs only
// the new release's code, whichever upgrader ran it. Upgraders of v0.6.0 and
// later also do this themselves.
//
// The work runs in a closure: a runner loads migrations inside one of its own
// functions, and a variable set here would replace one of its own. Where PHP
// restricts the opcode cache functions to certain scripts
// (opcache.restrict_api), nothing is done. The statement changes nothing:
// every runner expects at least one.
(static function (): void {
    if (!function_exists('opcache_invalidate') || (string)ini_get('opcache.restrict_api') !== '') {
        return;
    }
    $root = dirname(__DIR__, 2);
    $manifest = json_decode((string)@file_get_contents(dirname(__DIR__) . '/RELEASE-MANIFEST.json'), true);
    foreach ((is_array($manifest) && is_array($manifest['files'] ?? null)) ? $manifest['files'] : [] as $file) {
        $path = is_array($file) ? str_replace('\\', '/', (string)($file['path'] ?? '')) : '';
        if (str_ends_with($path, '.php') && !str_contains('/' . $path . '/', '/../')) {
            opcache_invalidate($root . '/' . $path, true);
        }
    }
})();

return [
    'DO 0',
];
