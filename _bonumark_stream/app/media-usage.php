<?php

/**
 * How many items the Media Library holds, and where each is used.
 * media.php loads this file.
 */

require_once __DIR__ . '/media.php';

function bms_media_count(string $status = 'active'): int
{
    try {
        $status = bms_media_normalize_status($status);
        $sql = 'SELECT COUNT(*) FROM ' . bms_table('media');
        $params = [];
        $where = [];
        [$ownerWhere, $ownerParams] = bms_media_user_scope_sql();
        if ($ownerWhere !== '') {
            $where[] = $ownerWhere;
            $params = $ownerParams;
        }
        if ($status === 'trash') {
            $where[] = 'trashed_at IS NOT NULL';
        } elseif ($status === 'active') {
            $where[] = 'trashed_at IS NULL';
        }
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $stmt = bms_db()->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_media_count', $e);
        return 0;
    }
}

function bms_media_usage_references(array $media, int $limit = 20): array
{
    $publicPath = trim((string)($media['public_path'] ?? ''));
    if ($publicPath === '') {
        return [];
    }

    $needles = array_values(array_unique(array_filter([
        $publicPath,
        '/' . ltrim($publicPath, '/'),
        bms_url_path($publicPath),
        bms_media_public_url_for_item($media),
        basename($publicPath),
    ])));

    $references = [];

    try {
        $where = [];
        $params = [];
        foreach ($needles as $index => $needle) {
            if ($needle === '') {
                continue;
            }
            foreach (['content_body', 'content_front_matter', 'description'] as $column) {
                $param = ':needle_' . $index . '_' . $column;
                $where[] = $column . ' LIKE ' . $param;
                $params[$param] = '%' . addcslashes($needle, "\\%_") . '%';
            }
        }
        if ($where) {
            $sql = 'SELECT id, title, slug, status, post_type FROM ' . bms_table('posts') . ' WHERE ' . implode(' OR ', $where) . ' ORDER BY updated_at DESC LIMIT ' . max(1, $limit);
            $stmt = bms_db()->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() ?: [] as $row) {
                $postType = (string)($row['post_type'] ?? 'stream') === 'page' ? 'Page' : 'Stream Post';
                $status = match ((string)($row['status'] ?? 'draft')) {
                    'published' => 'Published', 'scheduled' => 'Scheduled', 'trash' => 'Trashed', default => 'Draft',
                };
                $slug = bms_slug_before_trash((string)($row['slug'] ?? ''));
                $path = $slug !== ''
                    ? (($postType === 'Page') ? bms_url_path('pages/' . $slug . '/') : bms_url_path('stream/' . $slug . '/'))
                    : 'database record #' . (int)($row['id'] ?? 0);
                $references[] = [
                    'label' => $status . ' ' . $postType,
                    'file' => (string)($row['title'] ?? $slug ?: 'Untitled'),
                    'path' => $path,
                ];
                if (count($references) >= $limit) {
                    return $references;
                }
            }
        }
    } catch (Throwable $e) {
        throw new RuntimeException('Current post and page usage could not be checked.', 0, $e);
    }

    $roots = [
        'Draft Markdown import' => bms_content_path('drafts'),
        'Published Markdown import' => bms_content_path('published'),
        'Page draft Markdown import' => bms_content_path('pages/drafts'),
        'Published page Markdown import' => bms_content_path('pages/published'),
    ];

    foreach ($roots as $label => $root) {
        if (!is_dir($root)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || strtolower($file->getExtension()) !== 'md') {
                continue;
            }
            $contents = (string)@file_get_contents($file->getPathname());
            if ($contents === '') {
                continue;
            }
            foreach ($needles as $needle) {
                if ($needle !== '' && str_contains($contents, $needle)) {
                    $references[] = [
                        'label' => $label,
                        'file' => basename($file->getPathname()),
                        'path' => $file->getPathname(),
                    ];
                    break;
                }
            }
            if (count($references) >= $limit) {
                return $references;
            }
        }
    }

    return $references;
}

function bms_media_usage_summary(array $media): string
{
    try {
        $references = bms_media_usage_references($media, 5);
    } catch (Throwable $e) {
        return 'Usage check unavailable. Do not assume this file is unused.';
    }
    $count = count($references);
    if ($count === 0) {
        return 'No current post or page references found. Profile and revision history are not included.';
    }
    if ($count === 1) {
        return 'Referenced in 1 content record.';
    }
    return 'Referenced in at least ' . $count . ' content records.';
}
