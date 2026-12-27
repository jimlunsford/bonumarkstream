<?php
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/markdown.php';
require_once __DIR__ . '/outbound-request.php';


/**
 * The first http or https address in $text, as the composer finds the one it
 * makes a card of (firstUrl() in assets/stream-owner.js). A bracket belongs
 * to it while its pair does, as in /wiki/Bit_(horse), and an apostrophe
 * inside it does too. Punctuation after it does not.
 */
function bms_link_preview_first_url(string $text): string
{
    if (preg_match('~\bhttps?://[^\s<>"]+~iu', $text, $m) !== 1) {
        return '';
    }
    $url = $m[0];
    $pairs = ['(' => ')', '[' => ']', '{' => '}'];
    $open = [];
    $length = strlen($url);
    for ($i = 0; $i < $length; $i++) {
        if (isset($pairs[$url[$i]])) {
            $open[] = [$i, $pairs[$url[$i]]];
        } elseif (in_array($url[$i], $pairs, true)) {
            if ($open === [] || $open[count($open) - 1][1] !== $url[$i]) {
                break;
            }
            array_pop($open);
        }
    }
    return bms_link_preview_clean_url(rtrim(substr($url, 0, $open === [] ? $i : $open[0][0]), '.,;:!?\''));
}

function bms_link_preview_clean_url(string $url): string
{
    $url = trim(htmlspecialchars_decode($url, ENT_QUOTES));
    $clean = bms_clean_url($url);
    if ($clean === '#' || preg_match('#^https?://#i', $clean) !== 1) {
        return '';
    }

    return $clean;
}

/**
 * Every http and https address in the Markdown $text, each cleaned as a
 * card's own is (bms_link_preview_clean_url()): those the page links, a
 * Markdown link's included, and those written out, as the composer finds the
 * one it makes a card of, also with entities, or with punctuation or
 * Markdown marks after them.
 *
 * @return array<string,true>
 */
function bms_link_preview_addresses(string $text): array
{
    if (stripos($text, 'http') === false && !str_contains($text, '&')) {
        return [];
    }
    $decode = static fn(string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $found = preg_match_all('~\bhref="([^"]*)"~i', bms_markdown_to_html($text, false), $links) > 0 ? array_map($decode, $links[1]) : [];
    foreach ([$text, $decode($text)] as $written) {
        if (preg_match_all('~(?<![a-z0-9])https?://[^\s<>()\[\]{}"\']+~iu', $written, $matches) > 0) {
            foreach ($matches[0] as $url) {
                array_push($found, $url, rtrim($url, '.,;:!?'), rtrim($url, '.,;:!?*_~|'));
            }
        }
    }
    $addresses = [];
    foreach ($found as $url) {
        $url = bms_link_preview_clean_url($url);
        if ($url !== '') {
            $addresses[$url] = true;
        }
    }
    return $addresses;
}

/**
 * Whether the Stream Post $page, as it is stored, keeps its link card when
 * its text becomes $body. The card goes with its link: when the stored text
 * has the card's address and $body doesn't. One whose address was never in
 * the text stays, as the composer, an import or the Remote API can store it.
 */
function bms_link_preview_stays(array $page, string $body): bool
{
    $url = bms_link_preview_from_page($page)['url'];
    $before = (string)($page['body'] ?? '');
    return $url === '' || trim($before) === trim($body)
        || isset(bms_link_preview_addresses($body)[$url]) || !isset(bms_link_preview_addresses($before)[$url]);
}

function bms_link_preview_trim_text(string $value, int $limit = 180): string
{
    $value = html_entity_decode(bms_html_strip_tags(bms_html_block_spaces($value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    $value = trim($value);
    if ($limit > 0) {
        if (function_exists('mb_substr') && function_exists('mb_strlen') && mb_strlen($value) > $limit) {
            $value = rtrim(mb_substr($value, 0, $limit - 1)) . '…';
        } elseif (strlen($value) > $limit) {
            $value = rtrim(substr($value, 0, $limit - 1)) . '…';
        }
    }
    return $value;
}

/**
 * The HTML of the page at $url, for its preview: at most $limit bytes, read
 * through bms_outbound_request() over http or https on the standard ports,
 * within 5 seconds. A redirect is not followed. $transport and $resolver
 * stand in for cURL and DNS, as bms_outbound_request() describes.
 */
function bms_link_preview_fetch_html(string $url, int $limit = 262144, ?callable $transport = null, ?callable $resolver = null): string
{
    try {
        $response = bms_outbound_request($url, [
            'schemes' => ['http', 'https'],
            'ports' => [80, 443],
            'fragment' => true,
            'user_agent' => 'Bonumark Stream Link Preview',
            'headers' => ['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.1'],
            'connect_timeout' => 3,
            'timeout' => 5,
            'max_bytes' => $limit,
            'oversize' => 'truncate',
            'max_redirects' => 0,
            'return_redirect' => true,
            'transport' => $transport,
            'resolver' => $resolver,
        ]);
    } catch (BmsOutboundRequestException $e) {
        // A page that stopped part way still has a preview in what came.
        $response = $e->partial();
        if ((string)($response['body'] ?? '') === '') {
            throw new RuntimeException(match ($e->reason()) {
                'url', 'scheme', 'host', 'credentials', 'fragment', 'port', 'local_name', 'unresolved', 'not_public' => 'That URL cannot be previewed safely.',
                'curl' => 'Safe link previews require the PHP cURL extension. Ask the host to enable cURL.',
                'curl_version' => 'Safe link previews require PHP cURL built with libcurl 7.49 or later. Ask the host to update cURL.',
                'init' => 'Could not start the preview request.',
                'options' => 'This server\'s PHP cURL refused a setting safe link previews need' . ($e->curlReason() !== '' ? ': ' . $e->curlReason() : '') . '. Ask the host to update cURL.',
                'connected_address' => 'Preview request connected to an unsafe address.',
                default => 'Preview request failed.',
            }, 0, $e);
        }
    }

    $buffer = (string)($response['body'] ?? '');
    $status = (int)($response['status'] ?? 0);
    $type = (string)($response['content_type'] ?? '');
    if ($status >= 400 && $buffer === '') {
        throw new RuntimeException('Preview request returned an error.');
    }
    if ($type !== '' && stripos($type, 'text/html') === false && stripos($type, 'application/xhtml+xml') === false && $buffer === '') {
        throw new RuntimeException('That URL does not look like a web page.');
    }
    return $buffer;
}

function bms_link_preview_meta_value(string $html, array $names): string
{
    foreach ($names as $name) {
        $quoted = preg_quote($name, '~');
        $patterns = [
            '~<meta\s+[^>]*(?:property|name)=["\']' . $quoted . '["\'][^>]*content=["\']([^"\']*)["\'][^>]*>~iu',
            '~<meta\s+[^>]*content=["\']([^"\']*)["\'][^>]*(?:property|name)=["\']' . $quoted . '["\'][^>]*>~iu',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $html, $m) === 1) {
                return bms_link_preview_trim_text((string)$m[1], 260);
            }
        }
    }
    return '';
}

function bms_link_preview_resolve_url(string $base, string $url): string
{
    $url = trim(htmlspecialchars_decode($url, ENT_QUOTES));
    if ($url === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $url) === 1) {
        return bms_link_preview_clean_url($url);
    }
    if (str_starts_with($url, '//')) {
        $scheme = strtolower((string)(parse_url($base, PHP_URL_SCHEME) ?: 'https'));
        return bms_link_preview_clean_url($scheme . ':' . $url);
    }

    $baseParts = parse_url($base);
    if (!is_array($baseParts) || empty($baseParts['scheme']) || empty($baseParts['host'])) {
        return '';
    }
    $origin = strtolower((string)$baseParts['scheme']) . '://' . $baseParts['host'] . (isset($baseParts['port']) ? ':' . (int)$baseParts['port'] : '');
    if (str_starts_with($url, '/')) {
        return bms_link_preview_clean_url($origin . $url);
    }
    $path = (string)($baseParts['path'] ?? '/');
    $dir = rtrim(str_replace('\\', '/', dirname($path)), '/');
    return bms_link_preview_clean_url($origin . ($dir !== '' ? $dir : '') . '/' . $url);
}

function bms_link_preview_document_title(string $html): string
{
    if (preg_match('~<title\b[^>]*>(.*?)</title>~isu', $html, $m) !== 1) {
        return '';
    }

    return bms_link_preview_trim_text((string)$m[1], 120);
}

function bms_link_preview_from_html(string $url, string $html): array
{
    $url = bms_link_preview_clean_url($url);
    if ($url === '') {
        throw new RuntimeException('Enter a valid http or https URL.');
    }
    if ($html === '') {
        throw new RuntimeException('No preview metadata was found.');
    }

    /*
     * External preview titles belong to the linked document.
     *
     * Prefer the remote HTML <title>. Open Graph and Twitter title metadata
     * are fallbacks only when the document does not provide a usable title.
     * The local Bonumark installation name is never appended, substituted,
     * or used to reconstruct an external title.
     */
    $title = bms_link_preview_document_title($html);
    if ($title === '') {
        $title = bms_link_preview_meta_value($html, ['og:title', 'twitter:title']);
    }

    $description = bms_link_preview_meta_value($html, ['og:description', 'twitter:description', 'description']);
    $siteName = bms_link_preview_meta_value($html, ['og:site_name', 'application-name']);
    $image = bms_link_preview_meta_value($html, ['og:image:secure_url', 'og:image', 'twitter:image']);
    $image = $image !== '' ? bms_link_preview_resolve_url($url, $image) : '';

    $host = (string)(parse_url($url, PHP_URL_HOST) ?: '');
    if ($title === '') {
        $title = $host !== '' ? $host : $url;
    }
    if ($siteName === '') {
        $siteName = $host;
    }

    return bms_link_preview_sanitize_payload([
        'url' => $url,
        'title' => $title,
        'description' => $description,
        'image' => $image,
        'site_name' => $siteName,
    ]);
}

function bms_link_preview_from_url(string $url): array
{
    $url = bms_link_preview_clean_url($url);
    if ($url === '') {
        throw new RuntimeException('Enter a valid http or https URL.');
    }

    return bms_link_preview_from_html($url, bms_link_preview_fetch_html($url));
}

function bms_link_preview_strip_local_site_suffix(string $title, string $remoteSiteName = ''): string
{
    $title = bms_link_preview_trim_text($title, 0);
    if ($title === '') {
        return '';
    }

    $localSiteName = bms_link_preview_trim_text((string)bms_setting_or_config('site_name'), 0);
    $remoteSiteName = bms_link_preview_trim_text($remoteSiteName, 0);

    /*
     * External metadata must never inherit this Bonumark installation's own
     * site name when the linked page identifies itself as a different site.
     *
     * This does not reconstruct the remote title and does not substitute a
     * different suffix. It only removes trailing local-site contamination.
     */
    if ($localSiteName === '' || $remoteSiteName === '' || strcasecmp($remoteSiteName, $localSiteName) === 0) {
        return $title;
    }

    $localQuoted = preg_quote($localSiteName, '~');
    $cleaned = preg_replace(
        '~\s*(?:\||-|–|—|»|:)\s*' . $localQuoted . '\s*$~iu',
        '',
        $title,
        1
    );

    return trim(is_string($cleaned) ? $cleaned : $title);
}

function bms_link_preview_sanitize_payload(array $payload): array
{
    $url = bms_link_preview_clean_url((string)($payload['url'] ?? ''));
    $siteName = bms_link_preview_trim_text((string)($payload['site_name'] ?? ''), 80);
    $title = bms_link_preview_strip_local_site_suffix((string)($payload['title'] ?? ''), $siteName);

    return [
        'url' => $url,
        'title' => bms_link_preview_trim_text($title, 120),
        'description' => bms_link_preview_trim_text((string)($payload['description'] ?? ''), 220),
        'image' => bms_link_preview_clean_url((string)($payload['image'] ?? '')),
        'site_name' => $siteName,
    ];
}

function bms_link_preview_payload_from_request(): array
{
    $enabled = (string)($_POST['link_preview_enabled'] ?? '0') === '1';
    if (!$enabled) {
        return [];
    }
    $payload = bms_link_preview_sanitize_payload([
        'url' => (string)($_POST['link_preview_url'] ?? ''),
        'title' => (string)($_POST['link_preview_title'] ?? ''),
        'description' => (string)($_POST['link_preview_description'] ?? ''),
        'image' => (string)($_POST['link_preview_image'] ?? ''),
        'site_name' => (string)($_POST['link_preview_site_name'] ?? ''),
    ]);
    return $payload['url'] !== '' ? $payload : [];
}

function bms_link_preview_front_matter_fields(array $payload): array
{
    $payload = bms_link_preview_sanitize_payload($payload);
    if ($payload['url'] === '') {
        return [];
    }
    return [
        'link_preview_url' => $payload['url'],
        'link_preview_title' => $payload['title'],
        'link_preview_description' => $payload['description'],
        'link_preview_image' => $payload['image'],
        'link_preview_site_name' => $payload['site_name'],
    ];
}

function bms_link_preview_from_page(array $page): array
{
    $frontMatter = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    return bms_link_preview_sanitize_payload([
        'url' => (string)($page['link_preview_url'] ?? $frontMatter['link_preview_url'] ?? ''),
        'title' => (string)($page['link_preview_title'] ?? $frontMatter['link_preview_title'] ?? ''),
        'description' => (string)($page['link_preview_description'] ?? $frontMatter['link_preview_description'] ?? ''),
        'image' => (string)($page['link_preview_image'] ?? $frontMatter['link_preview_image'] ?? ''),
        'site_name' => (string)($page['link_preview_site_name'] ?? $frontMatter['link_preview_site_name'] ?? ''),
    ]);
}
