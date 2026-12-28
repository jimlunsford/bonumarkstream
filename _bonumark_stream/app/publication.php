<?php

/**
 * Core publication-transition seam.
 *
 * Publishing remains authoritative in the posts table. Optional integrations
 * may observe completed transitions, but they must never own the post state or
 * make normal publishing depend on an external service.
 */

require_once __DIR__ . '/functions.php';

function bms_register_publication_transition_handler(string $name, callable $handler): void
{
    $name = strtolower(trim($name));
    if ($name === '' || preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) !== 1) {
        throw new InvalidArgumentException('Publication transition handler names must use lowercase letters, numbers, underscores, or hyphens.');
    }
    $GLOBALS['bms_publication_transition_handlers'][$name] = $handler;
}

function bms_publication_transition_handlers(): array
{
    $handlers = $GLOBALS['bms_publication_transition_handlers'] ?? [];
    return is_array($handlers) ? $handlers : [];
}

/**
 * Run an import's content writes with its federation choice.
 *
 * What an import publishes reaches followers only when the owner chooses that
 * for the import. While the callback runs, every publication transition
 * carries the choice as `import`, and a Stream Post the import writes already
 * published, without it, is stored with `federation_withheld`, so editing,
 * unpublishing, republishing, or trashing it later sends nothing either.
 * Imported drafts and scheduled posts are not withheld: they federate when
 * they are published, like posts created outside an import.
 */
function bms_publication_import(bool $federate, callable $callback): mixed
{
    $previous = $GLOBALS['bms_publication_import'] ?? null;
    $GLOBALS['bms_publication_import'] = ['federate' => $federate];
    try {
        return $callback();
    } finally {
        $GLOBALS['bms_publication_import'] = $previous;
    }
}

/** The running import's federation choice, or null outside an import. */
function bms_publication_import_context(): ?array
{
    $context = $GLOBALS['bms_publication_import'] ?? null;
    return is_array($context) ? ['federate' => !empty($context['federate'])] : null;
}

/** True while an import writes content its owner did not choose to federate. */
function bms_publication_import_withholds_federation(): bool
{
    $context = bms_publication_import_context();
    return $context !== null && !$context['federate'];
}

/**
 * What of a post followers are told a change of: null for no post. Without
 * $withPlace the hash is the one earlier versions stored, which left out the
 * place of a check-in without words.
 */
function bms_publication_state(?array $content, bool $withPlace = true): ?array
{
    if ($content === null) {
        return null;
    }

    $postType = strtolower(trim((string)($content['post_type'] ?? $content['content_type'] ?? 'stream')));
    $status = strtolower(trim((string)($content['status'] ?? $content['content_status'] ?? 'draft')));
    $postId = (int)($content['id'] ?? $content['post_id'] ?? 0);
    $frontMatter = $content['content_front_matter'] ?? $content['front_matter'] ?? [];
    if (is_string($frontMatter)) {
        $decoded = json_decode($frontMatter, true);
        $frontMatter = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($frontMatter)) {
        $frontMatter = [];
    }
    $contentHash = strtolower(trim((string)($content['content_hash'] ?? '')));
    $hasMaterialContent = array_key_exists('content_body', $content) || array_key_exists('body', $content);
    if ($hasMaterialContent) {
        $body = str_replace(["\r\n", "\r"], "\n", (string)($content['content_body'] ?? $content['body'] ?? ''));
        $featured = (string)($content['featured_media'] ?? $frontMatter['featured_media'] ?? '');
        $gallery = bms_normalize_media_gallery($content['media_gallery'] ?? $frontMatter['media_gallery'] ?? [], $featured);
        $material = [
            'body' => $body,
            'featured_media' => $featured,
            'media_gallery' => $gallery,
        ];
        // A check-in without words says where it was, so there the place as
        // the post shows it is what followers read, and its change is told. A
        // text without words has that part of the hash without a place, too.
        $place = $postType === 'page' || !$withPlace ? null : bms_publication_check_in_label(['body' => $body, 'front_matter' => $frontMatter] + $content);
        if ($place !== null) {
            $material['place'] = $place;
        }
        $material = json_encode($material, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $contentHash = hash('sha256', is_string($material) ? $material : $body);
    } elseif (preg_match('/^[a-f0-9]{64}$/', $contentHash) !== 1) {
        $body = (string)($content['raw'] ?? '');
        $encodedFrontMatter = json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $contentHash = hash('sha256', $body . "\n" . (is_string($encodedFrontMatter) ? $encodedFrontMatter : ''));
    }

    return [
        'post_id' => $postId,
        'post_type' => $postType === 'page' ? 'page' : 'stream',
        'status' => $status,
        'slug' => bms_slug_before_trash(trim((string)($content['slug'] ?? ''))),
        'content_hash' => $contentHash,
        'published_at' => trim((string)($content['published_at'] ?? $content['stream_created_at'] ?? '')),
        'updated_at' => trim((string)($content['updated_at'] ?? '')),
    ];
}

/** The place a post shows when its text has no words, '' when it shows none then, or null for a text with words. */
function bms_publication_check_in_label(array $content): ?string
{
    require_once __DIR__ . '/places.php';
    $label = bms_place_shown_label($content);
    $body = trim((string)$content['body']);
    if ($body === '') {
        return $label;
    }
    // A text beside a place is always read as followers get it. Without one,
    // only what a picture or a first heading may leave without words is.
    if ($label === '' && preg_match('/!\[|<img|\A#/i', $body) !== 1) {
        return null;
    }
    require_once __DIR__ . '/markdown.php';
    require_once __DIR__ . '/media.php';
    return trim(html_entity_decode(strip_tags(bms_markdown_to_html($body, true)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '' ? $label : null;
}

function bms_publication_transition(?array $before, ?array $after, array $context = []): ?array
{
    $beforeState = bms_publication_state($before);
    $afterState = bms_publication_state($after);
    $beforePublished = $beforeState !== null && $beforeState['post_type'] === 'stream' && $beforeState['status'] === 'published';
    $afterPublished = $afterState !== null && $afterState['post_type'] === 'stream' && $afterState['status'] === 'published';

    $eventType = '';
    if (!$beforePublished && $afterPublished) {
        $eventType = 'published';
    } elseif ($beforePublished && $afterPublished) {
        $sameContent = hash_equals((string)$beforeState['content_hash'], (string)$afterState['content_hash']);
        $sameSlug = hash_equals((string)$beforeState['slug'], (string)$afterState['slug']);
        $samePublishedAt = hash_equals((string)$beforeState['published_at'], (string)$afterState['published_at']);
        if ($sameContent && $sameSlug && $samePublishedAt) {
            return null;
        }
        $eventType = 'updated';
    } elseif ($beforePublished && !$afterPublished) {
        $eventType = $afterState === null ? 'deleted' : 'unpublished';
    } else {
        return null;
    }

    $current = ($eventType === 'unpublished' || $eventType === 'deleted') ? $beforeState : ($afterState ?? $beforeState);
    return [
        'event_type' => $eventType,
        'source' => strtolower(trim((string)($context['source'] ?? 'application'))) ?: 'application',
        'post_id' => (int)($current['post_id'] ?? 0),
        'post_type' => (string)($current['post_type'] ?? 'stream'),
        'slug' => (string)($current['slug'] ?? ''),
        'content_hash' => (string)($current['content_hash'] ?? ''),
        'before' => $beforeState,
        'after' => $afterState,
    ];
}

/**
 * The transitions that wait for the transaction that makes them to be
 * stored (bms_content_transaction()), or null while none is under way.
 */
function &bms_waiting_publication_transitions(): ?array
{
    static $waiting = null;
    return $waiting;
}

/**
 * Tell the publication handlers, such as ActivityPub, that a post was
 * published, changed or withdrawn: at once, or, inside
 * bms_content_transaction(), once what it writes is stored.
 */
function bms_dispatch_publication_transition(?array $before, ?array $after, array $context = []): void
{
    $transition = bms_publication_transition($before, $after, $context);
    if ($transition === null) {
        return;
    }
    $import = bms_publication_import_context();
    if ($import !== null) {
        $transition['import'] = $import;
        // The hash an earlier version stored for the post as the import found it.
        $transition['before_earlier_hash'] = (string)(bms_publication_state($before, false)['content_hash'] ?? '');
    }
    $waiting = &bms_waiting_publication_transitions();
    if ($waiting !== null) {
        $waiting[] = $transition;
        return;
    }
    bms_announce_publication_transition($transition);
}

/** Pass a transition to each publication handler. One that fails is logged, and changes nothing about the post. */
function bms_announce_publication_transition(array $transition): void
{
    foreach (bms_publication_transition_handlers() as $name => $handler) {
        try {
            $handler($transition);
        } catch (Throwable $e) {
            error_log('Bonumark Stream publication transition handler ' . $name . ' failed: ' . $e->getMessage());
        }
    }
}
