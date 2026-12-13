<?php

/**
 * Finding a Media Library file from an address or a file name.
 * media.php loads this file.
 */

require_once __DIR__ . '/media.php';

function bms_media_filename_lookup_key(string $filename): string
{
    $filename = basename(rawurldecode(str_replace('\\', '/', html_entity_decode(trim($filename), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    if ($filename === '') {
        return '';
    }

    $extension = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
    $name = (string)pathinfo($filename, PATHINFO_FILENAME);
    $slug = bms_slugify($name);
    $slug = trim($slug, '-');
    if ($slug === '') {
        return '';
    }

    return $slug . ($extension !== '' ? '.' . $extension : '');
}

function bms_media_filename_lookup_stem(string $filename): string
{
    $key = bms_media_filename_lookup_key($filename);
    if ($key === '') {
        return '';
    }

    $extension = strtolower((string)pathinfo($key, PATHINFO_EXTENSION));
    $stem = (string)pathinfo($key, PATHINFO_FILENAME);
    if ($extension === '') {
        return $stem;
    }
    return $stem;
}

function bms_media_candidate_public_paths_from_url(string $url): array
{
    $url = trim(str_replace('\\', '/', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if ($url === '' || str_contains($url, "\0")) {
        return [];
    }

    $candidates = [];
    $path = (string)(parse_url($url, PHP_URL_PATH) ?: $url);
    $path = rawurldecode(str_replace('\\', '/', $path));
    $path = ltrim($path, '/');
    $basePath = trim(bms_base_path(), '/');
    if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
        $path = substr($path, strlen($basePath) + 1);
    }

    if (str_starts_with($path, 'media/')) {
        $candidates[] = trim($path, '/');
    }

    $position = strpos('/' . $path, '/media/');
    if ($position !== false) {
        $candidates[] = trim(substr('/' . $path, $position + 1), '/');
    }

    $basename = basename($path);
    if ($basename !== '') {
        $normalized = bms_media_filename_lookup_key($basename);
        $extension = strtolower((string)pathinfo($normalized !== '' ? $normalized : $basename, PATHINFO_EXTENSION));
        if (preg_match('#(?:^|/)(\d{4})/(\d{2})/#', $path, $match) === 1) {
            $folder = $match[1] . '/' . $match[2] . '/';
            $candidates[] = 'media/' . $folder . $basename;
            if ($normalized !== '') {
                $candidates[] = 'media/' . $folder . $normalized;
            }
        }

        if ($normalized !== '') {
            $candidates[] = 'media/' . $normalized;
        }
    }

    $safe = [];
    foreach (array_unique($candidates) as $candidate) {
        $candidate = trim(str_replace('\\', '/', $candidate), '/');
        if ($candidate === '' || !str_starts_with($candidate, 'media/') || str_starts_with($candidate, 'media/_generated/')) {
            continue;
        }
        if (preg_match('#(^|/)\.\.(/|$)#', $candidate) === 1 || preg_match('/[\r\n]/', $candidate) === 1) {
            continue;
        }
        $safe[] = $candidate;
    }
    return array_values(array_unique($safe));
}

function bms_media_find_existing_public_path_by_filename(string $filename): string
{
    $filename = basename(rawurldecode(str_replace('\\', '/', html_entity_decode(trim($filename), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    if ($filename === '') {
        return '';
    }

    $normalized = bms_media_filename_lookup_key($filename);
    $stem = bms_media_filename_lookup_stem($filename);
    $extension = strtolower((string)pathinfo($normalized !== '' ? $normalized : $filename, PATHINFO_EXTENSION));
    $directNames = array_values(array_unique(array_filter([$filename, $normalized])));

    if (bms_is_installed()) {
        try {
            $conditions = [];
            $params = [];
            // Each placeholder is named once: the database refuses a name
            // used twice, as it reads prepared statements.
            foreach ($directNames as $index => $name) {
                $conditions[] = 'filename = :name' . $index;
                $conditions[] = 'original_filename = :original' . $index;
                $conditions[] = 'public_path LIKE :path' . $index;
                $params['name' . $index] = $name;
                $params['original' . $index] = $name;
                $params['path' . $index] = '%/' . $name;
            }
            if ($stem !== '' && $extension !== '') {
                $conditions[] = 'public_path LIKE :stem_like';
                $conditions[] = 'filename LIKE :stem_name_like';
                $params['stem_like'] = '%/' . $stem . '%.'. $extension;
                $params['stem_name_like'] = $stem . '%.'. $extension;
            }

            if ($conditions) {
                $sql = 'SELECT public_path, filename, original_filename FROM ' . bms_table('media') . ' WHERE ' . implode(' OR ', $conditions) . ' ORDER BY id DESC LIMIT 50';
                $stmt = bms_db()->prepare($sql);
                $stmt->execute($params);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                foreach ($rows as $row) {
                    $publicPath = trim((string)($row['public_path'] ?? ''));
                    if ($publicPath !== '' && str_starts_with($publicPath, 'media/') && bms_media_file_exists($publicPath)) {
                        return $publicPath;
                    }
                }
            }
        } catch (Throwable $e) {
            bms_log_lookup_failure('bms_media_find_existing_public_path_by_filename', $e);
            // File-system fallback below keeps public rendering resilient when the DB cannot be queried.
        }
    }

    $patterns = [];
    foreach ($directNames as $name) {
        $patterns[] = bms_public_path('media/*/*/' . $name);
        $patterns[] = bms_public_path('media/*/' . $name);
        $patterns[] = bms_public_path('media/' . $name);
    }
    if ($stem !== '' && $extension !== '') {
        $patterns[] = bms_public_path('media/*/*/' . $stem . '*.' . $extension);
        $patterns[] = bms_public_path('media/*/' . $stem . '*.' . $extension);
        $patterns[] = bms_public_path('media/' . $stem . '*.' . $extension);
    }

    foreach ($patterns as $pattern) {
        $matches = glob($pattern, GLOB_NOSORT);
        if (!is_array($matches)) {
            continue;
        }
        foreach ($matches as $file) {
            if (!is_file($file)) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file, strlen(rtrim(bms_public_path(), '/\\')) + 1));
            if (str_starts_with($relative, 'media/')) {
                return $relative;
            }
        }
    }

    return '';
}

function bms_media_resolve_existing_public_relative_from_url(string $url): string
{
    $candidates = bms_media_candidate_public_paths_from_url($url);
    foreach ($candidates as $candidate) {
        if (bms_media_file_exists($candidate)) {
            return $candidate;
        }
    }

    $path = (string)(parse_url($url, PHP_URL_PATH) ?: $url);
    $basename = basename(rawurldecode(str_replace('\\', '/', $path)));
    if ($basename === '') {
        return '';
    }

    return bms_media_find_existing_public_path_by_filename($basename);
}

function bms_media_public_relative_from_url(string $url): string
{
    $url = trim(str_replace('\\', '/', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if ($url === '' || str_contains($url, "\0")) {
        return '';
    }

    $path = $url;
    $externalHost = false;
    if (preg_match('#^https?://#i', $url) === 1) {
        $site = rtrim(bms_site_url(''), '/');
        if ($site !== '' && str_starts_with($url, $site . '/')) {
            $path = substr($url, strlen($site) + 1);
        } else {
            $externalHost = true;
            $pathOnly = parse_url($url, PHP_URL_PATH);
            $path = is_string($pathOnly) ? $pathOnly : '';
        }
    }

    $pathOnly = parse_url($path, PHP_URL_PATH);
    $path = is_string($pathOnly) ? $pathOnly : $path;
    $basePath = trim(bms_base_path(), '/');
    $path = ltrim(rawurldecode($path), '/');
    if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
        $path = substr($path, strlen($basePath) + 1);
    }

    $path = trim($path, '/');
    if (!str_starts_with($path, 'media/')) {
        $position = strpos('/' . $path, '/media/');
        if ($position !== false) {
            $path = substr('/' . $path, $position + 1);
        }
    }

    if (!str_starts_with($path, 'media/') || str_starts_with($path, 'media/_generated/')) {
        return '';
    }
    if (preg_match('#(^|/)\.\.(/|$)#', $path) === 1 || preg_match('/[\r\n]/', $path) === 1) {
        return '';
    }

    if ($externalHost && !bms_media_file_exists($path)) {
        return '';
    }

    return $path;
}
