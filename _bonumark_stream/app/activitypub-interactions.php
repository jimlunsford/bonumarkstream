<?php

/**
 * Federation-owned inbound replies and lightweight social interactions.
 *
 * Every record is bound to an immutable local ActivityPub object URI and its
 * publication generation. These helpers do not create local users, comments,
 * or anonymous Stream likes.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/throttle.php';

function bms_activitypub_stage5_activity_types(): array
{
    return ['Create', 'Update', 'Delete', 'Like', 'Announce', 'Undo'];
}

function bms_activitypub_remote_plain_text(string $value, int $limit = 5000): string
{
    $value = html_entity_decode(bms_html_strip_tags(bms_html_block_spaces($value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    $value = preg_replace('/[ \t]+/u', ' ', $value) ?? $value;
    $value = preg_replace('/\R{3,}/u', "\n\n", $value) ?? $value;
    return trim(bms_text_substr($value, 0, max(0, $limit)));
}

function bms_activitypub_remote_link_url(string $value): string
{
    $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($value === '' || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
        return '';
    }
    $parts = parse_url($value);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || trim((string)($parts['host'] ?? '')) === '' || isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }
    $host = strtolower(rtrim(trim((string)$parts['host'], '[]'), '.'));
    if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')
        || str_ends_with($host, '.internal') || str_ends_with($host, '.home.arpa')
        || (filter_var($host, FILTER_VALIDATE_IP) !== false && !bms_activitypub_ip_is_public($host))) {
        return '';
    }
    return filter_var($value, FILTER_VALIDATE_URL) ? $value : '';
}

/**
 * The address of a link to $identifier, an ActivityPub ID as it is stored, or
 * '' when it can't be one. An ID can hold letters past ASCII as they are, and
 * the link has those percent-encoded. A form sends the ID itself.
 */
function bms_activitypub_identifier_link_url(string $identifier): string
{
    return bms_activitypub_remote_link_url((string)preg_replace_callback('/[^\x00-\x7f]+/', static fn(array $letters): string => rawurlencode($letters[0]), $identifier));
}

function bms_activitypub_sanitize_remote_html_node(DOMNode $node): string
{
    if ($node instanceof DOMText) {
        return htmlspecialchars((string)$node->nodeValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    if (!($node instanceof DOMElement)) {
        return '';
    }
    $tag = strtolower($node->tagName);
    if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form'], true)) {
        return '';
    }
    $children = '';
    foreach ($node->childNodes as $child) {
        $children .= bms_activitypub_sanitize_remote_html_node($child);
    }
    if (!in_array($tag, ['p', 'br', 'a', 'strong', 'b', 'em', 'i', 'code', 'pre', 'blockquote', 'ul', 'ol', 'li'], true)) {
        // A block that is taken out, such as a div, a heading, or a table
        // cell, keeps its text apart from the text beside it: the marks
        // become a space where the two would otherwise run together.
        return preg_match('#^(?:' . BMS_HTML_BLOCK_TAGS . ')$#', $tag) === 1 ? '<bms-block>' . $children . '<bms-block>' : $children;
    }
    if ($tag === 'br') {
        return '<br>';
    }
    if ($tag === 'a') {
        $href = bms_activitypub_remote_link_url((string)$node->getAttribute('href'));
        return $href === '' ? $children : '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" rel="nofollow noopener noreferrer">' . $children . '</a>';
    }
    $normalized = match ($tag) {
        'b' => 'strong',
        'i' => 'em',
        default => $tag,
    };
    return '<' . $normalized . '>' . $children . '</' . $normalized . '>';
}

function bms_activitypub_sanitize_remote_html_fallback(string $html, string $text): string
{
    $html = preg_replace('#<(script|style|iframe|object|embed|svg|math|form)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? '';
    $html = preg_replace('#<(?:br|/p|/li|/blockquote)\s*/?>#i', "\n", $html) ?? $html;
    $safeLinks = [];
    $tokenSalt = substr(hash('sha256', $html), 0, 16);
    $html = preg_replace_callback('#<a\b([^>]*)>(.*?)</a\s*>#is', static function (array $match) use (&$safeLinks, $tokenSalt): string {
        $href = '';
        if (preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', (string)$match[1], $hrefMatch) === 1) {
            $href = (string)($hrefMatch[1] ?? $hrefMatch[2] ?? $hrefMatch[3] ?? '');
        }
        $label = bms_activitypub_remote_plain_text((string)$match[2], 1000);
        $href = bms_activitypub_remote_link_url($href);
        if ($href === '' || $label === '') {
            return $label;
        }
        $token = 'BMSREMOTELINK' . $tokenSalt . count($safeLinks) . 'TOKEN';
        $safeLinks[$token] = '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" rel="nofollow noopener noreferrer">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
        return $token;
    }, $html) ?? $html;
    $plain = html_entity_decode(bms_html_strip_tags(bms_html_block_spaces($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plain = preg_replace('/\R{3,}/u', "\n\n", $plain) ?? $plain;
    $parts = preg_split('/(BMSREMOTELINK' . preg_quote($tokenSalt, '/') . '[0-9]+TOKEN)/', $plain, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$plain];
    $safe = '';
    foreach ($parts as $part) {
        $safe .= $safeLinks[$part] ?? nl2br(htmlspecialchars($part, ENT_QUOTES, 'UTF-8'), false);
    }
    $safe = trim($safe);
    return $safe !== '' ? '<p>' . $safe . '</p>' : '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), false) . '</p>';
}

function bms_activitypub_sanitize_remote_html(string $html, bool $allowEmpty = false): array
{
    if (strlen($html) > 65536) {
        throw new BmsActivityPubSecurityException('The remote Note content is too large.', 413);
    }
    $text = bms_activitypub_remote_plain_text($html, 10000);
    if ($text === '') {
        if ($allowEmpty) {
            return ['html' => '', 'text' => ''];
        }
        throw new BmsActivityPubSecurityException('The remote Note content is empty.', 400);
    }
    if (!class_exists('DOMDocument')) {
        return ['html' => bms_activitypub_sanitize_remote_html_fallback($html, $text), 'text' => $text];
    }
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $loaded = $document->loadHTML('<?xml encoding="UTF-8"><div id="bms-remote-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        return ['html' => bms_activitypub_sanitize_remote_html_fallback($html, $text), 'text' => $text];
    }
    $root = $document->getElementById('bms-remote-root');
    if (!($root instanceof DOMElement)) {
        return ['html' => bms_activitypub_sanitize_remote_html_fallback($html, $text), 'text' => $text];
    }
    $safe = '';
    foreach ($root->childNodes as $child) {
        $safe .= bms_activitypub_sanitize_remote_html_node($child);
    }
    // Where a block was taken out, a space keeps its text apart from the
    // text beside it, unless a paragraph, list, quote, or line break that
    // stays already does.
    $safe = preg_replace_callback('#(?:<[^<>]*>)+#', static fn(array $match): string => str_contains($match[0], '<bms-block>') && preg_match('#<(?:/?(?:p|pre|blockquote|ul|ol|li)|br)>#', $match[0]) === 1 ? str_replace('<bms-block>', '', $match[0]) : $match[0], $safe) ?? $safe;
    $safe = trim(str_replace('<bms-block>', '', bms_html_block_spaces($safe, 'bms-block')));
    if ($safe === '') {
        $safe = '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), false) . '</p>';
    }
    return ['html' => $safe, 'text' => $text];
}

/** A field another server sent that is meant to be text, or '' when it is anything else, such as a list. */
function bms_activitypub_text_field(array $document, string $field): string
{
    return is_string($document[$field] ?? null) ? trim($document[$field]) : '';
}

/**
 * A time another server gives, in UTC as the database keeps it, or null for
 * none. A day or a time that doesn't exist is refused, and so is one the
 * database can't keep: before the year 1000 or after 9999.
 */
function bms_activitypub_remote_datetime(mixed $value): ?string
{
    if (!is_string($value) || trim($value) === '') {
        return null;
    }
    $value = trim($value);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,9})?(?:Z|[+-](\d{2}):(\d{2}))$/D', $value, $part) === 1
        && checkdate((int)$part[2], (int)$part[3], (int)$part[1]) && (int)$part[4] < 24 && (int)$part[5] < 60 && (int)$part[6] <= 60
        && (int)($part[7] ?? 0) < 24 && (int)($part[8] ?? 0) < 60) {
        try {
            $date = (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            $date = null;
        }
        if ($date !== null && (int)$date->format('Y') >= 1000 && (int)$date->format('Y') <= 9999) {
            return $date->format('Y-m-d H:i:s');
        }
    }
    throw new BmsActivityPubSecurityException('A remote timestamp is invalid.', 400);
}

function bms_activitypub_local_generation_by_uri(string $objectUri): ?array
{
    $stmt = bms_db()->prepare('SELECT lo.*, p.slug, p.title, p.status AS post_status FROM ' . bms_table('activitypub_local_objects') . ' lo LEFT JOIN ' . bms_table('posts') . ' p ON p.id = lo.post_id WHERE lo.object_uri = :object_uri LIMIT 1');
    $stmt->execute(['object_uri' => $objectUri]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_activitypub_remote_reply_by_uri(string $objectUri, bool $lock = false): ?array
{
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_replies') . ' WHERE remote_object_uri = :object_uri LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute(['object_uri' => $objectUri]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_activitypub_target_for_reply(string $inReplyTo): ?array
{
    $local = bms_activitypub_local_generation_by_uri($inReplyTo);
    if (is_array($local)) {
        return ['local' => $local, 'parent' => null];
    }
    $parent = bms_activitypub_remote_reply_by_uri($inReplyTo, true);
    if (!is_array($parent)) {
        return null;
    }
    $local = bms_activitypub_local_generation_by_uri((string)$parent['target_object_uri']);
    return is_array($local) ? ['local' => $local, 'parent' => $parent] : null;
}

function bms_activitypub_actor_domain(string $actorUri): string
{
    return strtolower(rtrim((string)(parse_url($actorUri, PHP_URL_HOST) ?? ''), '.'));
}

/** A remote actor's handle, such as @ann@masto.example, from its preferred_username and actor_uri, or ''. */
function bms_activitypub_actor_handle(array $actor): string
{
    $username = trim((string)($actor['preferred_username'] ?? ''));
    $host = bms_activitypub_actor_domain((string)($actor['actor_uri'] ?? ''));
    return $username !== '' && $host !== '' ? '@' . $username . '@' . $host : '';
}

/**
 * Whether the owner blocked $actorUri or its domain. A block counts for every
 * ID the database takes for the blocked one, since it can store only one.
 */
function bms_activitypub_actor_is_blocked(string $actorUri): bool
{
    $stmt = bms_db()->prepare("SELECT 1 FROM " . bms_table('activitypub_followers') . " WHERE actor_uri = :actor_uri AND state = 'blocked' LIMIT 1");
    $stmt->execute(['actor_uri' => $actorUri]);
    if ($stmt->fetchColumn() !== false) {
        return true;
    }
    $domain = bms_activitypub_actor_domain($actorUri);
    $stmt = bms_db()->prepare('SELECT 1 FROM ' . bms_table('activitypub_blocks') . ' WHERE (block_type = :actor_type AND block_value = :actor_uri) OR (block_type = :domain_type AND block_value = :domain) LIMIT 1');
    $stmt->execute(['actor_type' => 'actor', 'actor_uri' => $actorUri, 'domain_type' => 'domain', 'domain' => $domain]);
    return $stmt->fetchColumn() !== false;
}

/**
 * Take a place for one inbound activity from $actorUri under its limit: 30
 * Create, Update or Delete activities of each type, and 120 of each other
 * Stage 5 type, in ten minutes. The places are kept in the shared rate limit
 * store; see throttle.php. The actor counts as the receipts table compared
 * it, ignoring letter case.
 *
 * @return int The place's hit, which the inbox gives back when the activity
 *     stores no new receipt; 0 for an activity type without a limit.
 */
function bms_activitypub_enforce_stage5_rate_limit(string $actorUri, string $type): int
{
    if (!in_array($type, bms_activitypub_stage5_activity_types(), true)) {
        return 0;
    }
    $limit = in_array($type, ['Create', 'Update', 'Delete'], true) ? 30 : 120;
    $take = bms_throttle_take('activitypub_activity', [bms_text_lower($actorUri) . "\0" . $type], $limit, 600, ['inclusive' => true]);
    if (!$take['allowed']) {
        throw new BmsActivityPubSecurityException('The remote actor has exceeded the inbound activity rate limit.', 429);
    }
    return (int)$take['id'];
}

/**
 * The inbound limits on activities of every type, the six above included:
 * 300 in ten minutes from one network, whatever the actors
 * (bms_client_network_key(): an IPv4 address, or an IPv6 /64), and 120 in
 * ten minutes from one actor; and 20,000 a day from one network
 * (bms_activitypub_take_inbound_network_day_place()). The inbox takes the
 * network's places before it fetches or stores any actor, and the actor's
 * once the request has authenticated. Each returns the hit taken, which
 * the inbox gives back when an activity stores no new receipt.
 */
function bms_activitypub_enforce_inbound_network_limit(string $clientAddress): int
{
    return bms_activitypub_take_inbound_place('activitypub_inbound_network', bms_client_network_key($clientAddress), 300);
}

/** The inbound limit per actor: see bms_activitypub_enforce_inbound_network_limit(). */
function bms_activitypub_enforce_inbound_actor_limit(string $actorUri): int
{
    return bms_activitypub_take_inbound_place('activitypub_inbound_actor', bms_text_lower($actorUri), 120);
}

/**
 * The inbound limit on activities a day: 20,000 of every type from one
 * network (an IPv4 address or an IPv6 /64), whatever the actors, those
 * the site knows included. The inbox takes its place with the network's
 * place under its limit per ten minutes, before it fetches or stores
 * anything, and gives it back when an activity stores no new receipt.
 * Past the limit the request gets 429, which servers retry later. The
 * places are kept in the shared rate limit store.
 *
 * @return int The place's hit.
 */
function bms_activitypub_take_inbound_network_day_place(string $clientAddress): int
{
    $take = bms_throttle_take('activitypub_inbound_network_day', [bms_client_network_key($clientAddress)], 20000, 86400, ['inclusive' => true]);
    if (!$take['allowed']) {
        throw new BmsActivityPubSecurityException('Too many activities from this network today. Try again later.', 429);
    }
    return (int)$take['id'];
}

function bms_activitypub_take_inbound_place(string $bucket, string $key, int $limit): int
{
    $take = bms_throttle_take($bucket, [$key], $limit, 600, ['inclusive' => true]);
    if (!$take['allowed']) {
        throw new BmsActivityPubSecurityException('The remote actor has exceeded the inbound activity rate limit.', 429);
    }
    return (int)$take['id'];
}

function bms_activitypub_note_actor(array $note): string
{
    return bms_activitypub_actor_reference($note['attributedTo'] ?? $note['actor'] ?? null);
}

/**
 * The most bytes of HTML a remote note keeps once cleaned, a remote reply
 * and a note cached from an account the owner follows alike: 64 KiB, as
 * much as its content may have before cleaning.
 */
function bms_activitypub_remote_note_html_max_bytes(): int
{
    return 65536;
}

/**
 * $note's content as the site keeps a remote note, a remote reply and a
 * note cached from an account the owner follows alike: cleaned
 * (bms_activitypub_sanitize_remote_html()), and refused with 413 when its
 * cleaned HTML is larger than a note keeps, as content larger than that is
 * before cleaning. With $allowEmpty, for a note with media, a note with no
 * text is kept with none.
 *
 * @return array{html:string,text:string}
 */
function bms_activitypub_remote_note_content(array $note, bool $allowEmpty = false): array
{
    $content = bms_activitypub_sanitize_remote_html(is_string($note['content'] ?? null) ? (string)$note['content'] : '', $allowEmpty);
    if (strlen((string)$content['html']) > bms_activitypub_remote_note_html_max_bytes()) {
        throw new BmsActivityPubSecurityException('The remote Note content is too large.', 413);
    }
    return $content;
}

/**
 * The object of a Create or an Update as the Note the site keeps, or null
 * when it is something it doesn't. A poll is its text, its options, and a
 * link to it. An article is its title, its summary, and a link to it. Its
 * summary is a content warning instead when the article is marked sensitive.
 */
function bms_activitypub_object_as_note(mixed $object): ?array
{
    if (!is_array($object) || array_is_list($object)) {
        return null;
    }
    $type = strtolower(bms_activitypub_text_field($object, 'type'));
    if ($type === 'note') {
        return $object;
    }
    if (!in_array($type, ['question', 'article'], true)) {
        return null;
    }
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // A name is text, not HTML.
    $name = static fn(mixed $named): string => is_array($named) ? $escape(bms_text_substr(bms_activitypub_text_field($named, 'name'), 0, 500)) : '';
    $title = $name($object);
    $url = bms_activitypub_remote_link_url(bms_activitypub_text_field($object, 'url')) ?: bms_activitypub_identifier_link_url(bms_activitypub_text_field($object, 'id'));
    $link = static fn(string $words): string => $url !== '' ? '<p><a href="' . $escape($url) . '">' . $words . '</a></p>' : '';
    if ($type === 'question') {
        $options = '';
        foreach (['oneOf', 'anyOf'] as $field) {
            foreach (is_array($object[$field] ?? null) ? array_slice($object[$field], 0, 20) : [] as $option) {
                $options .= $name($option) !== '' ? '<li>' . $name($option) . '</li>' : '';
            }
        }
        $text = bms_activitypub_text_field($object, 'content');
        $object['content'] = ($text !== '' ? $text : '<p>' . $title . '</p>') . ($options !== '' ? '<ul>' . $options . '</ul>' : '') . $link('Open the poll');
    } else {
        $sensitive = !empty($object['sensitive']);
        $object['content'] = ($title !== '' ? '<p><strong>' . $title . '</strong></p>' : '')
            . ($sensitive ? '' : '<div>' . bms_activitypub_text_field($object, 'summary') . '</div>') . $link('Read the article');
        if (!$sensitive) {
            unset($object['summary']);
        }
    }
    $object['type'] = 'Note';
    return $object;
}

/**
 * Whom a remote note was sent to: 'public', 'followers' of its author,
 * 'owner' when it names only the site's owner, or 'people' when it names
 * others too, or nobody.
 */
function bms_activitypub_note_visibility(array $note): string
{
    if (bms_activitypub_note_is_public($note)) {
        return 'public';
    }
    $addresses = bms_activitypub_note_addresses($note);
    foreach ($addresses as $address) {
        if (bms_activitypub_is_followers_address($address)) {
            return 'followers';
        }
    }
    return $addresses === [bms_activitypub_actor_url()] ? 'owner' : 'people';
}

/** Whether $address is an account's list of followers, by how servers name it. */
function bms_activitypub_is_followers_address(string $address): bool
{
    return preg_match('#/followers/?$#D', $address) === 1;
}

/**
 * The addresses in a Note's to, cc and audience, each once and as it came,
 * as bms_activitypub_note_public_addressing() reads them.
 *
 * @return list<string>
 */
function bms_activitypub_note_addresses(array $note): array
{
    $addresses = [];
    foreach (['to', 'cc', 'audience'] as $field) {
        $values = $note[$field] ?? [];
        foreach (is_array($values) && array_is_list($values) ? $values : [$values] as $value) {
            $id = is_string($value) ? $value : (is_array($value) && is_string($value['id'] ?? null) ? $value['id'] : '');
            if (trim($id) !== '') {
                $addresses[$id] = true;
            }
        }
    }
    return array_map('strval', array_keys($addresses));
}

/** What the owner reads about a note that wasn't sent to the public, or '' for one that was. */
function bms_activitypub_visibility_label(string $visibility): string
{
    return match ($visibility) {
        'followers' => 'Sent to followers only',
        'owner' => 'Private: sent only to you',
        'people' => 'Private: not sent to the public',
        default => '',
    };
}

/**
 * What the owner reads above the box to answer a note that wasn't sent to
 * the public, whose answer, a post of this site, is; or '' for one that was.
 */
function bms_activitypub_answer_notice(string $visibility): string
{
    $sent = match ($visibility) {
        'followers' => 'This note was sent to followers only.',
        'owner' => 'This note was sent only to you.',
        'people' => 'This note wasn’t sent to the public.',
        default => '',
    };
    return $sent !== '' ? $sent . ' Your answer is a public post.' : '';
}

/**
 * What a remote reply's stored receipt says of it besides its text
 * (bms_activitypub_receipt_kept_activity()): its content warning, its
 * pictures and other media, and whom it was sent to. A receipt an earlier
 * version stored has no warning and no media, and complete says so.
 *
 * @return array{warning:string,media:list<array>,visibility:string,complete:bool}
 */
function bms_activitypub_reply_receipt_details(string $receiptJson): array
{
    $receipt = json_decode($receiptJson, true);
    return bms_activitypub_kept_reply_details(is_array($receipt) && is_array($receipt['object'] ?? null) ? $receipt['object'] : null);
}

/** bms_activitypub_reply_receipt_details() of the note a receipt keeps, or of none. */
function bms_activitypub_kept_reply_details(?array $note): array
{
    return [
        'warning' => $note !== null ? bms_activitypub_remote_plain_text(bms_activitypub_text_field($note, 'summary'), 1000) : '',
        'media' => $note !== null ? bms_activitypub_remote_media_items($note['attachment'] ?? []) : [],
        'complete' => isset($note['type']) || isset($note['summary']),
        // An emptied receipt says nothing, and neither does the owner's screen.
        'visibility' => $note !== null ? bms_activitypub_note_visibility($note) : '',
    ];
}

/**
 * Whether two receipts' details (bms_activitypub_reply_receipt_details()) show
 * the same: the warning, and each picture with its description. One that was
 * private and isn't any more doesn't: visitors would see it for the first
 * time. Of a reply an earlier version stored, the pictures aren't known, and
 * the site showed none. Whom a reply was sent to isn't known when its receipt
 * keeps nothing of it, and that is no change.
 */
function bms_activitypub_reply_shows_same(array $left, array $right): bool
{
    if ($right['visibility'] === 'public' && !in_array($left['visibility'], ['public', ''], true)) {
        return false;
    }
    if (!$left['complete']) {
        return $right['warning'] === '';
    }
    $media = static fn(array $details): array => array_map(static fn(array $item): array => [$item['url'], $item['alt_text']], $details['media']);
    return $left['warning'] === $right['warning'] && $media($left) === $media($right);
}

/**
 * Store a reply that arrives. One that is here already is read without a lock:
 * a locking read of one that isn't would also hold the place in the index
 * where the next new reply goes, and of two that arrive together one would be
 * turned away. The unique key on remote_object_uri keeps a reply from being
 * stored twice.
 */
function bms_activitypub_process_reply_create(array $activity, array $remoteActor, int $receiptId): string
{
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    $note = bms_activitypub_object_as_note($activity['object'] ?? null);
    if ($note === null) {
        throw new BmsActivityPubSecurityException('Create must contain a remote Note.', 400);
    }
    if (!hash_equals($actorUri, bms_activitypub_note_actor($note))) {
        throw new BmsActivityPubSecurityException('The authenticated actor does not own the remote Note.', 403);
    }
    $objectUri = bms_activitypub_identifier_uri(bms_activitypub_text_field($note, 'id'), false);
    $inReplyTo = bms_activitypub_identifier_uri(bms_activitypub_target_object_id($note['inReplyTo'] ?? null), false);
    $existing = bms_activitypub_remote_reply_by_uri($objectUri);
    if (is_array($existing)) {
        return (string)$existing['lifecycle_state'] === 'deleted' ? 'reply_create_after_delete' : 'reply_duplicate_object';
    }
    $target = bms_activitypub_target_for_reply($inReplyTo);
    if (!is_array($target)) {
        return 'reply_unknown_target';
    }
    $parent = $target['parent'];
    if (is_array($parent) && (string)$parent['lifecycle_state'] === 'deleted') {
        return 'reply_parent_deleted';
    }
    $local = $target['local'];
    $retired = !empty($local['deleted_at']);
    // A reply can be only a picture.
    $content = bms_activitypub_remote_note_content($note, bms_activitypub_remote_media_items($note['attachment'] ?? []) !== []);
    $activityUri = bms_activitypub_identifier_uri((string)$activity['id'], true);
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_remote_replies') . ' (remote_actor_id, actor_uri, remote_object_uri, create_activity_uri, last_activity_uri, created_receipt_id, last_receipt_id, target_post_id, target_publication_generation, target_object_uri, parent_reply_id, in_reply_to_uri, content_html, content_text, content_hash, moderation_state, lifecycle_state, remote_published_at, remote_updated_at, deleted_at, moderated_at, moderator_user_id, created_at, updated_at) VALUES (:remote_actor_id, :actor_uri, :remote_object_uri, :create_activity_uri, :last_activity_uri, :created_receipt_id, :last_receipt_id, :target_post_id, :target_generation, :target_object_uri, :parent_reply_id, :in_reply_to_uri, :content_html, :content_text, :content_hash, :moderation_state, :lifecycle_state, :remote_published_at, :remote_updated_at, NULL, NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
    $values = [
        'remote_actor_id' => (int)$remoteActor['id'], 'actor_uri' => $actorUri, 'remote_object_uri' => $objectUri,
        'create_activity_uri' => $activityUri, 'last_activity_uri' => $activityUri, 'created_receipt_id' => $receiptId,
        'last_receipt_id' => $receiptId, 'target_post_id' => (int)$local['post_id'],
        'target_generation' => (int)$local['publication_generation'], 'target_object_uri' => (string)$local['object_uri'],
        'parent_reply_id' => is_array($parent) ? (int)$parent['id'] : null, 'in_reply_to_uri' => $inReplyTo,
        'content_html' => (string)$content['html'], 'content_text' => (string)$content['text'],
        'content_hash' => hash('sha256', (string)$content['html']), 'moderation_state' => $retired ? 'target_retired' : 'pending',
        'lifecycle_state' => 'active', 'remote_published_at' => bms_activitypub_remote_datetime($note['published'] ?? null),
        'remote_updated_at' => bms_activitypub_remote_datetime($note['updated'] ?? null),
    ];
    try {
        $stmt->execute($values);
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) !== 1062) {
            throw $e;
        }
        // Another request stored it since. Every request that comes to this
        // point holds a shared lock on its row, so none asks for more.
        $stored = bms_db()->prepare('SELECT lifecycle_state FROM ' . bms_table('activitypub_remote_replies') . ' WHERE remote_object_uri = ? LOCK IN SHARE MODE');
        $stored->execute([$objectUri]);
        $state = $stored->fetchColumn();
        if ($state === false) {
            throw $e;
        }
        return (string)$state === 'deleted' ? 'reply_create_after_delete' : 'reply_duplicate_object';
    }
    return $retired ? 'reply_target_retired' : 'reply_pending';
}

/**
 * Take an author's edit of a reply. An approved reply whose cleaned text,
 * pictures or warning differ, or that was private and is sent to the public
 * now, waits for approval again, and isn't public until then. It keeps the
 * moderator who approved it and loses the time, which tells it from one that
 * never was (bms_activitypub_reply_changed_since_approval()).
 */
function bms_activitypub_process_reply_update(array $activity, int $receiptId): string
{
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    $note = bms_activitypub_object_as_note($activity['object'] ?? null);
    if ($note === null) {
        throw new BmsActivityPubSecurityException('Update must contain a remote Note.', 400);
    }
    if (!hash_equals($actorUri, bms_activitypub_note_actor($note))) {
        throw new BmsActivityPubSecurityException('The authenticated actor does not own the updated Note.', 403);
    }
    $objectUri = bms_activitypub_identifier_uri(bms_activitypub_text_field($note, 'id'), false);
    $reply = bms_activitypub_remote_reply_by_uri($objectUri, true);
    if (!is_array($reply)) {
        return 'reply_update_unmatched';
    }
    if (!hash_equals((string)$reply['actor_uri'], $actorUri)) {
        throw new BmsActivityPubSecurityException('A remote actor cannot update another actor\'s reply.', 403);
    }
    if ((string)$reply['lifecycle_state'] === 'deleted') {
        return 'reply_update_after_delete';
    }
    if (isset($note['inReplyTo']) && !hash_equals((string)$reply['in_reply_to_uri'], bms_activitypub_identifier_uri(bms_activitypub_target_object_id($note['inReplyTo']), false))) {
        throw new BmsActivityPubSecurityException('A remote reply cannot change its parent or publication generation.', 400);
    }
    $content = bms_activitypub_remote_note_content($note, bms_activitypub_remote_media_items($note['attachment'] ?? []) !== []);
    $hash = hash('sha256', (string)$content['html']);
    $receipt = bms_db()->prepare('SELECT activity_json FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE id = :id LIMIT 1');
    $receipt->execute(['id' => (int)$reply['last_receipt_id']]);
    $same = hash_equals((string)$reply['content_hash'], $hash) && bms_activitypub_reply_shows_same(
        bms_activitypub_reply_receipt_details((string)$receipt->fetchColumn()),
        bms_activitypub_reply_receipt_details(bms_activitypub_receipt_json($activity))
    );
    $waits = !$same && (string)$reply['moderation_state'] === 'approved';
    $activityUri = bms_activitypub_identifier_uri((string)$activity['id'], true);
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('activitypub_remote_replies') . ' SET last_activity_uri = :activity_uri, last_receipt_id = :receipt_id, content_html = :content_html, content_text = :content_text, content_hash = :content_hash, remote_updated_at = :remote_updated_at, ' . ($waits ? "moderation_state = 'pending', moderated_at = NULL, " : '') . 'updated_at = UTC_TIMESTAMP() WHERE id = :id');
    $stmt->execute(['activity_uri' => $activityUri, 'receipt_id' => $receiptId, 'content_html' => (string)$content['html'], 'content_text' => (string)$content['text'], 'content_hash' => $hash, 'remote_updated_at' => bms_activitypub_remote_datetime($note['updated'] ?? null), 'id' => (int)$reply['id']]);
    bms_activitypub_clear_receipt_json((int)$reply['last_receipt_id'], $receiptId);
    return $same ? 'reply_update_unchanged' : 'reply_updated';
}

/** Whether a reply that waits for approval was approved before, and its author changed it since. */
function bms_activitypub_reply_changed_since_approval(array $reply): bool
{
    return (string)($reply['moderation_state'] ?? '') === 'pending'
        && ($reply['moderated_at'] ?? null) === null && (int)($reply['moderator_user_id'] ?? 0) > 0;
}

function bms_activitypub_process_reply_delete(array $activity, int $receiptId): string
{
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    $objectUri = bms_activitypub_identifier_uri(bms_activitypub_target_object_id($activity['object'] ?? null), false);
    $reply = bms_activitypub_remote_reply_by_uri($objectUri, true);
    if (!is_array($reply)) {
        return 'reply_delete_unmatched';
    }
    if (!hash_equals((string)$reply['actor_uri'], $actorUri)) {
        throw new BmsActivityPubSecurityException('A remote actor cannot delete another actor\'s reply.', 403);
    }
    if ((string)$reply['lifecycle_state'] === 'deleted') {
        return 'reply_delete_duplicate';
    }
    $stmt = bms_db()->prepare("UPDATE " . bms_table('activitypub_remote_replies') . " SET lifecycle_state = 'deleted', last_activity_uri = :activity_uri, last_receipt_id = :receipt_id, deleted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id");
    $stmt->execute(['activity_uri' => bms_activitypub_identifier_uri((string)$activity['id'], true), 'receipt_id' => $receiptId, 'id' => (int)$reply['id']]);
    bms_activitypub_clear_receipt_json((int)$reply['last_receipt_id'], $receiptId);
    return 'reply_deleted';
}

function bms_activitypub_interaction_semantic_key(string $actorUri, string $type, string $targetUri): string
{
    return hash('sha256', $actorUri . "\n" . strtolower($type) . "\n" . $targetUri);
}

function bms_activitypub_process_remote_interaction(array $activity, array $remoteActor, int $receiptId, string $type): string
{
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    $targetUri = bms_activitypub_identifier_uri(bms_activitypub_target_object_id($activity['object'] ?? null), false);
    $local = bms_activitypub_local_generation_by_uri($targetUri);
    if (!is_array($local)) {
        return strtolower($type) . '_unknown_target';
    }
    $activityUri = bms_activitypub_identifier_uri((string)$activity['id'], true);
    $semanticKey = bms_activitypub_interaction_semantic_key($actorUri, $type, $targetUri);
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_interactions') . ' WHERE semantic_key = :semantic_key LIMIT 1 FOR UPDATE');
    $stmt->execute(['semantic_key' => $semanticKey]);
    $interaction = $stmt->fetch();
    $retired = !empty($local['deleted_at']);
    $ledgerState = $retired ? 'retired' : 'active';
    if (!is_array($interaction)) {
        $state = $retired ? 'target_retired' : 'active';
        $insert = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_remote_interactions') . ' (semantic_key, interaction_type, remote_actor_id, actor_uri, target_post_id, target_publication_generation, target_object_uri, current_activity_uri, state, activity_at, undone_at, created_at, updated_at) VALUES (:semantic_key, :interaction_type, :remote_actor_id, :actor_uri, :target_post_id, :target_generation, :target_object_uri, :activity_uri, :state, :activity_at, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
        $insert->execute(['semantic_key' => $semanticKey, 'interaction_type' => $type, 'remote_actor_id' => (int)$remoteActor['id'], 'actor_uri' => $actorUri, 'target_post_id' => (int)$local['post_id'], 'target_generation' => (int)$local['publication_generation'], 'target_object_uri' => $targetUri, 'activity_uri' => $activityUri, 'state' => $state, 'activity_at' => bms_activitypub_remote_datetime($activity['published'] ?? null)]);
        $interactionId = (int)bms_db()->lastInsertId();
    } else {
        $interactionId = (int)$interaction['id'];
        if ($retired) {
            $ledgerState = 'retired';
        } elseif ((string)$interaction['state'] === 'undone') {
            $update = bms_db()->prepare("UPDATE " . bms_table('activitypub_remote_interactions') . " SET current_activity_uri = :activity_uri, state = 'active', activity_at = :activity_at, undone_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id");
            $update->execute(['activity_uri' => $activityUri, 'activity_at' => bms_activitypub_remote_datetime($activity['published'] ?? null), 'id' => $interactionId]);
        } else {
            $ledgerState = 'duplicate';
        }
    }
    $ledger = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_interaction_log') . ' (interaction_id, remote_actor_id, actor_uri, activity_uri, activity_type, receipt_id, state, undo_activity_uri, activity_at, undone_at, created_at, updated_at) VALUES (:interaction_id, :remote_actor_id, :actor_uri, :activity_uri, :activity_type, :receipt_id, :state, NULL, :activity_at, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
    $ledger->execute(['interaction_id' => $interactionId, 'remote_actor_id' => (int)$remoteActor['id'], 'actor_uri' => $actorUri, 'activity_uri' => $activityUri, 'activity_type' => $type, 'receipt_id' => $receiptId, 'state' => $ledgerState, 'activity_at' => bms_activitypub_remote_datetime($activity['published'] ?? null)]);
    if ($retired) {
        return strtolower($type) . '_target_retired';
    }
    return $ledgerState === 'duplicate' ? strtolower($type) . '_duplicate' : strtolower($type) . '_recorded';
}

function bms_activitypub_process_interaction_undo(array $activity): ?string
{
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    $object = $activity['object'] ?? null;
    $objectUri = bms_activitypub_identifier_uri(bms_activitypub_target_object_id($object), true);
    $embeddedType = is_array($object) ? bms_activitypub_text_field($object, 'type') : '';
    if ($embeddedType !== '' && !in_array($embeddedType, ['Like', 'Announce'], true)) {
        return null;
    }
    if (is_array($object) && !hash_equals($actorUri, bms_activitypub_actor_reference($object['actor'] ?? null))) {
        throw new BmsActivityPubSecurityException('The Undo actor does not own the referenced interaction.', 403);
    }
    $stmt = bms_db()->prepare('SELECT ia.*, i.current_activity_uri, i.state AS interaction_state FROM ' . bms_table('activitypub_interaction_log') . ' ia INNER JOIN ' . bms_table('activitypub_remote_interactions') . ' i ON i.id = ia.interaction_id WHERE ia.activity_uri = :activity_uri LIMIT 1 FOR UPDATE');
    $stmt->execute(['activity_uri' => $objectUri]);
    $ledger = $stmt->fetch();
    if (!is_array($ledger)) {
        return null;
    }
    if (!hash_equals((string)$ledger['actor_uri'], $actorUri)) {
        throw new BmsActivityPubSecurityException('A remote actor cannot Undo another actor\'s interaction.', 403);
    }
    if ((string)$ledger['state'] !== 'active' || !hash_equals((string)$ledger['current_activity_uri'], $objectUri) || !in_array((string)$ledger['interaction_state'], ['active', 'blocked'], true)) {
        return strtolower((string)$ledger['activity_type']) . '_undo_inactive';
    }
    $undoUri = bms_activitypub_identifier_uri((string)$activity['id'], true);
    $update = bms_db()->prepare("UPDATE " . bms_table('activitypub_interaction_log') . " SET state = 'undone', undo_activity_uri = :undo_uri, undone_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id");
    $update->execute(['undo_uri' => $undoUri, 'id' => (int)$ledger['id']]);
    $aggregate = bms_db()->prepare("UPDATE " . bms_table('activitypub_remote_interactions') . " SET state = 'undone', undone_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id");
    $aggregate->execute(['id' => (int)$ledger['interaction_id']]);
    return strtolower((string)$ledger['activity_type']) . '_undone';
}

function bms_activitypub_result_is_ignored(string $result): bool
{
    return $result === 'unsupported_activity'
        || str_contains($result, '_unknown_target') || str_contains($result, '_target_retired')
        || str_contains($result, '_unmatched') || str_contains($result, '_after_delete')
        || str_contains($result, '_duplicate') || str_contains($result, '_inactive')
        || str_contains($result, 'remote_note_not_followed')
        || in_array($result, ['reply_parent_deleted', 'blocked_actor'], true);
}

/**
 * Remote replies for Reply moderation, those that wait for approval first,
 * then the newest. receipt_json is what bms_activitypub_reply_receipt_details()
 * reads.
 */
function bms_activitypub_remote_reply_rows(string $state = '', int $limit = 200, int $offset = 0): array
{
    $limit = max(1, min(500, $limit));
    $offset = max(0, $offset);
    $where = $state !== '' ? ' WHERE r.moderation_state = :state' : '';
    $stmt = bms_db()->prepare('SELECT r.*, a.preferred_username, a.display_name, p.slug AS post_slug, ' . bms_listed_post_columns('p') . ', receipt.activity_json AS receipt_json FROM ' . bms_table('activitypub_remote_replies') . ' r INNER JOIN ' . bms_table('activitypub_remote_actors') . ' a ON a.id = r.remote_actor_id LEFT JOIN ' . bms_table('activitypub_inbox_receipts') . ' receipt ON receipt.id = r.last_receipt_id LEFT JOIN ' . bms_table('posts') . ' p ON p.id = r.target_post_id' . $where . " ORDER BY (r.moderation_state = 'pending' AND r.lifecycle_state = 'active') DESC, r.updated_at DESC, r.id DESC LIMIT " . $limit . ' OFFSET ' . $offset);
    $stmt->execute($state !== '' ? ['state' => $state] : []);
    return array_map('bms_with_listed_post_title', $stmt->fetchAll() ?: []);
}

/**
 * How many replies Reply moderation lists before the reply $replyId, in the
 * order bms_activitypub_remote_reply_rows() lists them.
 */
function bms_activitypub_remote_reply_position(int $replyId): int
{
    $waits = static fn(string $row): string => "({$row}.moderation_state = 'pending' AND {$row}.lifecycle_state = 'active')";
    $table = bms_table('activitypub_remote_replies');
    $stmt = bms_db()->prepare("SELECT COUNT(*) FROM {$table} r INNER JOIN {$table} own ON own.id = :id WHERE {$waits('r')} > {$waits('own')} OR ({$waits('r')} = {$waits('own')} AND (r.updated_at > own.updated_at OR (r.updated_at = own.updated_at AND r.id > own.id)))");
    $stmt->execute(['id' => $replyId]);
    return (int)$stmt->fetchColumn();
}

/**
 * A mark of what Reply moderation shows of $reply, whose receipt says
 * $details (bms_activitypub_reply_receipt_details()): its text, its pictures
 * with their descriptions, its content warning, and whom it was sent to. It
 * changes when one of them does. Approve sends the one its page was made with.
 */
function bms_activitypub_reply_shown_mark(array $reply, array $details): string
{
    $media = array_map(static fn(array $item): array => [$item['kind'] ?? '', $item['url'], $item['alt_text']], $details['media']);
    return hash('sha256', (string)json_encode([(string)($reply['content_html'] ?? ''), (string)($reply['content_text'] ?? ''), $details['warning'], $media, $details['visibility']], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
}

/**
 * Give a reply the state $action asks for, and return it. An approval with
 * $shown, the mark of what its page showed (bms_activitypub_reply_shown_mark()),
 * is for that alone: when the reply's author changed it since, nothing is
 * approved, and 'changed' is returned.
 */
function bms_activitypub_moderate_remote_reply(int $replyId, string $action, int $moderatorUserId, ?string $shown = null): string
{
    $state = match (strtolower(trim($action))) {
        'approve' => 'approved', 'pending' => 'pending', 'reject' => 'rejected', 'hide' => 'hidden',
        default => throw new InvalidArgumentException('Unsupported remote reply moderation action.'),
    };
    return bms_activitypub_transaction(static function () use ($replyId, $state, $moderatorUserId, $shown): string {
        if ($state === 'approved' && $shown !== null) {
            // Held, so an edit that arrives now waits for the answer.
            $held = bms_db()->prepare('SELECT content_html, content_text, last_receipt_id FROM ' . bms_table('activitypub_remote_replies') . " WHERE id = :id AND lifecycle_state = 'active' LIMIT 1 FOR UPDATE");
            $held->execute(['id' => $replyId]);
            $reply = $held->fetch();
            if (is_array($reply)) {
                $receipt = bms_db()->prepare('SELECT activity_json FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE id = :id LIMIT 1');
                $receipt->execute(['id' => (int)$reply['last_receipt_id']]);
                if (!hash_equals(bms_activitypub_reply_shown_mark($reply, bms_activitypub_reply_receipt_details((string)$receipt->fetchColumn())), $shown)) {
                    return 'changed';
                }
            }
        }
        $stmt = bms_db()->prepare('UPDATE ' . bms_table('activitypub_remote_replies') . ' SET moderation_state = :state, moderated_at = UTC_TIMESTAMP(), moderator_user_id = :moderator_user_id, updated_at = UTC_TIMESTAMP() WHERE id = :id AND lifecycle_state = :lifecycle_state AND moderation_state <> :retired_state');
        $stmt->execute(['state' => $state, 'moderator_user_id' => $moderatorUserId > 0 ? $moderatorUserId : null, 'id' => $replyId, 'lifecycle_state' => 'active', 'retired_state' => 'target_retired']);
        if ($stmt->rowCount() < 1) {
            throw new RuntimeException('The active remote reply was not available for moderation.');
        }
        return $state;
    });
}

/** A blocked actor keeps its row, with its stored profile cleared. */
function bms_activitypub_clear_remote_actor_profile(string $actorUri): void
{
    bms_db()->prepare("UPDATE " . bms_table('activitypub_remote_actors') . " SET document_json = '{}', updated_at = UTC_TIMESTAMP() WHERE actor_uri = :actor_uri AND CAST(document_json AS BINARY) <> CAST('{}' AS BINARY)")->execute(['actor_uri' => $actorUri]);
}

/**
 * The actor id a block by the owner names. An id longer than 500 bytes is
 * one an earlier version stored, so it is taken only for an actor the site
 * has a row for, and spelled as that row has it: a block never stores a new
 * identifier longer than 500 bytes.
 */
function bms_activitypub_block_target_actor_uri(string $actorUri): string
{
    $actorUri = bms_activitypub_stored_identifier_uri($actorUri, false);
    if (strlen($actorUri) <= bms_activitypub_identifier_max_bytes()) {
        return $actorUri;
    }
    $known = bms_db()->prepare('SELECT actor_uri FROM ' . bms_table('activitypub_remote_actors') . ' WHERE actor_uri = :actor_uri LIMIT 1');
    $known->execute(['actor_uri' => $actorUri]);
    $stored = $known->fetchColumn();
    if ($stored === false) {
        throw new BmsActivityPubSecurityException('The ActivityPub identifier is invalid.', 400);
    }
    return (string)$stored;
}

/**
 * Run $work in a transaction, or in the one that is under way: every change it
 * makes is stored, or none.
 */
function bms_activitypub_transaction(callable $work): mixed
{
    $pdo = bms_db();
    if ($pdo->inTransaction()) {
        return $work();
    }
    $pdo->beginTransaction();
    try {
        $result = $work();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function bms_activitypub_store_block(string $type, string $value, string $reason): void
{
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_blocks') . ' (block_type, block_value, reason, created_at, updated_at) VALUES (:block_type, :block_value, :reason, UTC_TIMESTAMP(), UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE reason = VALUES(reason), updated_at = UTC_TIMESTAMP()');
    $stmt->execute(['block_type' => $type, 'block_value' => $value, 'reason' => bms_activitypub_remote_plain_text($reason, 255)]);
}

/**
 * Block one profile, whichever screen the owner blocks it from. Its replies
 * are hidden and its likes no longer count, it follows no more, and what
 * waits to be sent to it goes to the others on its server only. A follower's
 * server is told with a Reject.
 */
function bms_activitypub_block_actor(string $actorUri, string $reason = ''): void
{
    $actorUri = bms_activitypub_block_target_actor_uri($actorUri);
    bms_activitypub_transaction(static function () use ($actorUri, $reason): void {
        bms_activitypub_store_block('actor', $actorUri, $reason);
        $follower = bms_activitypub_apply_block($actorUri, 'Actor blocked locally.');
        if (is_array($follower) && in_array((string)$follower['state'], ['pending', 'accepted'], true)) {
            bms_activitypub_tell_follower($follower);
        }
        bms_activitypub_take_off_deliveries([$actorUri]);
    });
}

function bms_activitypub_block_domain_for_actor(string $actorUri, string $reason = ''): string
{
    $actorUri = bms_activitypub_block_target_actor_uri($actorUri);
    $domain = bms_activitypub_actor_domain($actorUri);
    if ($domain === '') {
        throw new InvalidArgumentException('The remote actor domain is invalid.');
    }
    bms_activitypub_transaction(static function () use ($domain, $reason): void {
        $actorUris = bms_activitypub_actor_uris_on_domain($domain);
        // A follower an earlier version blocked by itself keeps that block
        // when this one is lifted.
        foreach ($actorUris as $candidate) {
            $blocked = bms_db()->prepare("SELECT 1 FROM " . bms_table('activitypub_followers') . " WHERE actor_uri = :actor_uri AND state = 'blocked' LIMIT 1");
            $blocked->execute(['actor_uri' => $candidate]);
            if ($blocked->fetchColumn() !== false && !bms_activitypub_block_exists('domain', $domain)) {
                bms_activitypub_store_block('actor', $candidate, 'Blocked as a follower.');
            }
        }
        bms_activitypub_store_block('domain', $domain, $reason);
        foreach ($actorUris as $candidate) {
            bms_activitypub_apply_block($candidate, 'Domain blocked locally.');
        }
        bms_activitypub_take_off_deliveries($actorUris);
    });
    return $domain;
}

function bms_activitypub_block_exists(string $type, string $value): bool
{
    $stmt = bms_db()->prepare('SELECT 1 FROM ' . bms_table('activitypub_blocks') . ' WHERE block_type = :block_type AND block_value = :block_value LIMIT 1');
    $stmt->execute(['block_type' => $type, 'block_value' => $value]);
    return $stmt->fetchColumn() !== false;
}

/**
 * The remote actors on $domain the site has a row for.
 *
 * @return list<string>
 */
function bms_activitypub_actor_uris_on_domain(string $domain): array
{
    $match = bms_activitypub_domain_actor_match($domain);
    $stmt = bms_db()->prepare('SELECT a.actor_uri FROM ' . bms_table('activitypub_remote_actors') . ' a WHERE ' . $match['sql'] . ' ORDER BY a.id ASC');
    $stmt->execute($match['params']);
    return array_values(array_filter(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []), static fn(string $uri): bool => hash_equals($domain, bms_activitypub_actor_domain($uri))));
}

/**
 * What a block does to one profile's rows. A reply hidden by it keeps no
 * moderator, which tells it from one the owner hid, so Unblock knows which
 * replies wait for approval again. Returns the follower as it was, or null.
 */
function bms_activitypub_apply_block(string $actorUri, string $message): ?array
{
    $pdo = bms_db();
    $actor = ['actor_uri' => $actorUri];
    $pdo->prepare("UPDATE " . bms_table('activitypub_remote_replies') . " SET moderation_state = 'hidden', moderated_at = UTC_TIMESTAMP(), moderator_user_id = NULL, updated_at = UTC_TIMESTAMP() WHERE actor_uri = :actor_uri AND lifecycle_state = 'active' AND moderation_state IN ('approved', 'pending')")->execute($actor);
    $pdo->prepare("UPDATE " . bms_table('activitypub_remote_interactions') . " SET state = 'blocked', updated_at = UTC_TIMESTAMP() WHERE actor_uri = :actor_uri AND state = 'active'")->execute($actor);
    $select = $pdo->prepare('SELECT * FROM ' . bms_table('activitypub_followers') . ' WHERE actor_uri = :actor_uri LIMIT 1 FOR UPDATE');
    $select->execute($actor);
    $follower = $select->fetch();
    if (is_array($follower) && (string)$follower['state'] !== 'blocked') {
        $pdo->prepare("UPDATE " . bms_table('activitypub_followers') . " SET state = 'blocked', moderated_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id")->execute(['id' => (int)$follower['id']]);
        if ((string)$follower['state'] === 'accepted') {
            // An Accept that waits isn't sent any more.
            bms_activitypub_supersede_responses_of($follower);
        }
    }
    bms_activitypub_clear_remote_actor_profile($actorUri);
    $pdo->prepare("UPDATE " . bms_table('activitypub_following') . " SET state = 'removed', state_changed_at = UTC_TIMESTAMP(), removed_at = UTC_TIMESTAMP(), last_error = :message, updated_at = UTC_TIMESTAMP() WHERE actor_uri = :actor_uri AND state <> 'removed'")->execute($actor + ['message' => $message]);
    $pdo->prepare("UPDATE " . bms_table('activitypub_remote_objects') . " SET lifecycle_state = 'blocked', content_html = '', content_text = '', metadata_json = '{}', updated_at = UTC_TIMESTAMP() WHERE actor_uri = :actor_uri AND lifecycle_state = 'active'")->execute($actor);
    return is_array($follower) ? $follower : null;
}

/**
 * Take the actors at $actorUris off the posts and the owner's actions that
 * wait to be sent. A delivery ends only when it was for nobody else. A Delete
 * still goes to them: it takes back what they have.
 *
 * @param list<string> $actorUris
 */
function bms_activitypub_take_off_deliveries(array $actorUris): void
{
    if ($actorUris === []) {
        return;
    }
    $ids = [];
    foreach (array_chunk($actorUris, 500) as $chunk) {
        $stmt = bms_db()->prepare('SELECT id FROM ' . bms_table('activitypub_remote_actors') . ' WHERE actor_uri IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $stmt->execute($chunk);
        $ids = array_merge($ids, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }
    $waiting = bms_db()->query('SELECT d.id, d.delivery_type, d.event_id, d.activity_uri, d.recipient_actor_ids_json, d.last_error FROM ' . bms_table('activitypub_deliveries') . ' d LEFT JOIN ' . bms_table('activitypub_publication_events') . " e ON e.id = d.event_id WHERE d.status IN ('pending', 'retry') AND (d.delivery_type = 'owner_activity' OR (d.delivery_type = 'publication' AND e.event_type IN ('published', 'updated')))");
    foreach ($waiting ? ($waiting->fetchAll() ?: []) : [] as $delivery) {
        $recipients = bms_activitypub_delivery_recipient_ids($delivery);
        $left = array_values(array_diff($recipients, $ids));
        if (count($left) === count($recipients)) {
            continue;
        }
        if ($left === []) {
            bms_activitypub_supersede_delivery($delivery, BMS_ACTIVITYPUB_RECIPIENT_BLOCKED);
            continue;
        }
        bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . " SET recipient_actor_ids_json = :actor_ids, updated_at = UTC_TIMESTAMP() WHERE id = :id AND status IN ('pending', 'retry')")->execute(['actor_ids' => json_encode($left), 'id' => (int)$delivery['id']]);
    }
}

/**
 * The blocks, newest first: each with its block_type, actor or domain, its
 * block_value and its created_at. A follower an earlier version blocked in
 * the followers list, which stored no block of its own, is in it too.
 *
 * @return list<array<string,string>>
 */
function bms_activitypub_block_rows(int $limit = 100, int $offset = 0): array
{
    $blocks = bms_table('activitypub_blocks');
    $stmt = bms_db()->query('SELECT b.block_type, b.block_value, b.created_at FROM ' . $blocks . " b WHERE b.block_type IN ('actor', 'domain')"
        . " UNION ALL SELECT 'actor', f.actor_uri, COALESCE(f.moderated_at, f.updated_at) FROM " . bms_table('activitypub_followers') . " f WHERE f.state = 'blocked'"
        . ' AND NOT EXISTS (SELECT 1 FROM ' . $blocks . " a WHERE a.block_type = 'actor' AND a.block_value = f.actor_uri)"
        . ' AND NOT EXISTS (SELECT 1 FROM ' . $blocks . " d WHERE d.block_type = 'domain' AND (f.actor_uri LIKE CONCAT('https://', d.block_value, '/%') OR f.actor_uri LIKE CONCAT('https://', d.block_value, ':%')))"
        . ' ORDER BY created_at DESC, block_value ASC LIMIT ' . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset));
    return $stmt ? ($stmt->fetchAll() ?: []) : [];
}

/**
 * Lift a block of a profile or of a whole domain. Replies it hid wait for
 * approval again, and likes count again. Followers and follows don't come
 * back by themselves. What another block still covers stays as it is.
 */
function bms_activitypub_unblock(string $type, string $value): void
{
    if (!in_array($type, ['actor', 'domain'], true) || $value === '') {
        throw new InvalidArgumentException('The block was not recognized.');
    }
    bms_activitypub_transaction(static function () use ($type, $value): void {
        $pdo = bms_db();
        $block = $pdo->prepare('SELECT created_at FROM ' . bms_table('activitypub_blocks') . ' WHERE block_type = :block_type AND block_value = :block_value LIMIT 1 FOR UPDATE');
        $block->execute(['block_type' => $type, 'block_value' => $value]);
        $since = (string)$block->fetchColumn();
        $follower = $pdo->prepare("SELECT moderated_at FROM " . bms_table('activitypub_followers') . " WHERE actor_uri = :actor_uri AND state = 'blocked' LIMIT 1");
        $follower->execute(['actor_uri' => $value]);
        $followerSince = (string)$follower->fetchColumn();
        if ($since === '' && ($type !== 'actor' || $followerSince === '')) {
            throw new RuntimeException('This block was lifted already.');
        }
        $since = $since !== '' ? $since : $followerSince;
        $pdo->prepare('DELETE FROM ' . bms_table('activitypub_blocks') . ' WHERE block_type = :block_type AND block_value = :block_value')->execute(['block_type' => $type, 'block_value' => $value]);
        foreach ($type === 'actor' ? [$value] : bms_activitypub_actor_uris_on_domain($value) as $actorUri) {
            // A profile and its domain can be blocked each by itself.
            if (bms_activitypub_block_exists('actor', $actorUri) || bms_activitypub_block_exists('domain', bms_activitypub_actor_domain($actorUri))) {
                continue;
            }
            bms_activitypub_lift_block($actorUri, $since);
        }
    });
}

/** Undo for one profile what bms_activitypub_apply_block() did in the block made at $since. */
function bms_activitypub_lift_block(string $actorUri, string $since): void
{
    $pdo = bms_db();
    $actor = ['actor_uri' => $actorUri];
    $pdo->prepare("UPDATE " . bms_table('activitypub_followers') . " SET state = 'removed', moderated_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE actor_uri = :actor_uri AND state = 'blocked'")->execute($actor);
    // Earlier versions left the moderator on a reply a block hid.
    $pdo->prepare("UPDATE " . bms_table('activitypub_remote_replies') . " SET moderation_state = 'pending', moderator_user_id = NULL, moderated_at = NULL, updated_at = UTC_TIMESTAMP() WHERE actor_uri = :actor_uri AND lifecycle_state = 'active' AND moderation_state = 'hidden' AND (moderator_user_id IS NULL OR moderated_at BETWEEN :since AND DATE_ADD(:until, INTERVAL 1 MINUTE))")->execute($actor + ['since' => $since, 'until' => $since]);
    $pdo->prepare("UPDATE " . bms_table('activitypub_remote_interactions') . " SET state = 'active', updated_at = UTC_TIMESTAMP() WHERE actor_uri = :actor_uri AND state = 'blocked'")->execute($actor);
    // Its cached notes were emptied. One that a like, a boost or a reply of
    // the owner's names is fetched again when it is used; the others go.
    $pdo->prepare('DELETE o FROM ' . bms_table('activitypub_remote_objects') . ' o LEFT JOIN ' . bms_table('activitypub_owner_interactions') . ' i ON i.target_object_uri = o.object_uri LEFT JOIN ' . bms_table('activitypub_reply_targets') . " r ON r.remote_object_id = o.id WHERE o.actor_uri = :actor_uri AND o.lifecycle_state = 'blocked' AND i.id IS NULL AND r.post_id IS NULL")->execute($actor);
    $pdo->prepare("UPDATE " . bms_table('activitypub_remote_objects') . " SET lifecycle_state = 'active', expires_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE actor_uri = :actor_uri AND lifecycle_state = 'blocked'")->execute($actor);
    // So was its profile, which is fetched the next time it is used.
    $pdo->prepare("UPDATE " . bms_table('activitypub_remote_actors') . " SET expires_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE actor_uri = :actor_uri AND lifecycle_state <> 'deleted'")->execute($actor);
}

/**
 * How many followers, follows and replies a block of $domain touches, for the
 * question Admin asks first.
 *
 * @return array{followers:int,following:int,replies:int}
 */
function bms_activitypub_domain_block_reach(string $domain): array
{
    $match = bms_activitypub_domain_actor_match($domain);
    $count = static function (string $table, string $where) use ($match): int {
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table($table) . ' a WHERE ' . $match['sql'] . ' AND ' . $where);
        $stmt->execute($match['params']);
        return (int)$stmt->fetchColumn();
    };
    return [
        'followers' => $count('activitypub_followers', "a.state IN ('pending', 'accepted')"),
        'following' => $count('activitypub_following', "a.state IN ('pending', 'accepted')"),
        'replies' => $count('activitypub_remote_replies', "a.lifecycle_state = 'active' AND a.moderation_state IN ('pending', 'approved')"),
    ];
}

/** The addresses that make a Note public, in its to, cc or audience. */
function bms_activitypub_public_addresses(): array
{
    return ['https://www.w3.org/ns/activitystreams#Public', 'as:Public', 'Public'];
}

/**
 * The public addresses in a Note's to, cc and audience, by field: all that
 * bms_activitypub_note_is_public() reads of it.
 *
 * @return array<string,list<string>>
 */
function bms_activitypub_note_public_addressing(array $note): array
{
    $addressing = [];
    foreach (['to', 'cc', 'audience'] as $field) {
        $values = $note[$field] ?? [];
        if (!is_array($values) || !array_is_list($values)) {
            $values = [$values];
        }
        foreach ($values as $value) {
            $id = is_string($value) ? $value : (is_array($value) ? ($value['id'] ?? '') : '');
            if (in_array($id, bms_activitypub_public_addresses(), true)) {
                $addressing[$field][] = $id;
            }
        }
    }
    return $addressing;
}

/** Public presentation requires explicit public addressing on the Note itself. */
function bms_activitypub_note_is_public(array $note): bool
{
    return bms_activitypub_note_public_addressing($note) !== [];
}

/** One eligibility path for public reply lists and aggregate counts. */
function bms_activitypub_public_reply_rows(array $postIds): array
{
    $postIds = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn(int $id): bool => $id > 0)));
    if (!$postIds || !bms_activitypub_enabled()) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($postIds), '?'));
    $stmt = bms_db()->prepare("SELECT r.*, a.preferred_username, a.display_name, receipt.activity_json AS visibility_receipt FROM " . bms_table('activitypub_remote_replies') . " r INNER JOIN " . bms_table('activitypub_remote_actors') . " a ON a.id = r.remote_actor_id INNER JOIN " . bms_table('posts') . " p ON p.id = r.target_post_id INNER JOIN " . bms_table('activitypub_local_objects') . " o ON o.post_id = r.target_post_id AND o.publication_generation = r.target_publication_generation AND o.object_uri = r.target_object_uri INNER JOIN " . bms_table('activitypub_inbox_receipts') . " receipt ON receipt.id = r.last_receipt_id AND receipt.activity_uri = r.last_activity_uri AND receipt.actor_uri = r.actor_uri WHERE r.target_post_id IN (" . $marks . ") AND p.status = 'published' AND p.post_type = 'stream' AND o.deleted_at IS NULL AND r.moderation_state = 'approved' AND r.lifecycle_state = 'active' AND r.deleted_at IS NULL AND a.lifecycle_state = 'active' ORDER BY r.created_at ASC, r.id ASC");
    $stmt->execute($postIds);
    $rows = [];
    $blocked = [];
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $actor = (string)$row['actor_uri'];
        $blocked[$actor] ??= bms_activitypub_actor_is_blocked($actor);
        $receipt = json_decode((string)$row['visibility_receipt'], true);
        $note = is_array($receipt) ? ($receipt['object'] ?? null) : null;
        unset($row['visibility_receipt']);
        if (!$blocked[$actor] && is_array($note) && bms_activitypub_note_is_public($note)
            && ($note['id'] ?? '') === $row['remote_object_uri']) {
            $details = bms_activitypub_kept_reply_details($note);
            $rows[] = $row + ['content_warning' => $details['warning'], 'media' => $details['media']];
        }
    }
    return $rows;
}

function bms_activitypub_approved_replies_for_post(int $postId, int $generation): array
{
    return array_values(array_filter(bms_activitypub_public_reply_rows([$postId]),
        static fn(array $row): bool => (int)$row['target_publication_generation'] === $generation));
}

function bms_activitypub_current_local_generation_for_post(int $postId): ?array
{
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_local_objects') . ' WHERE post_id = :post_id AND deleted_at IS NULL ORDER BY publication_generation DESC LIMIT 1');
    $stmt->execute(['post_id' => $postId]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}
