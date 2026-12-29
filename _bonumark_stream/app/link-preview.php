<?php
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/markdown.php';
require_once __DIR__ . '/outbound-request.php';

/** The most characters the address of a card's picture has. */
const BMS_LINK_PREVIEW_IMAGE_LIMIT = 2048;


/**
 * The first http or https address in $text, as the composer finds the one it
 * makes a card of (firstUrl() in assets/stream-owner.js). A bracket belongs
 * to it while its pair does, as in /wiki/Bit_(horse), and an apostrophe
 * inside it does too. Punctuation after it does not, nor do the marks of
 * bold or italics around it.
 */
function bms_link_preview_first_url(string $text): string
{
    if (preg_match('~(?<![A-Za-z0-9_])https?://[^\s<>"]+~iu', $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
        return '';
    }
    [$url, $start] = $m[0];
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
    return bms_link_preview_clean_url(rtrim(bms_link_preview_without_marks($text, $start, substr($url, 0, $open === [] ? $i : $open[0][0])), '.,;:!?\''));
}

/**
 * $url, which starts at $start in $text, without the marks that close bold or
 * italics around it, as in **see https://example.com/a**: marks that open
 * before it in its paragraph, at its end or before a letter outside ASCII. Of
 * several underscores the last close, as in Foo_-_Bar_, and of asterisks
 * those that leave the ones after them in pairs. Where the next ones after it
 * close, those in it are its own, as in *see https://example.com/* now*.
 * withoutMarks() in assets/stream-owner.js reads the same.
 */
function bms_link_preview_without_marks(string $text, int $start, string $url): string
{
    if (strpbrk($url, '*_') === false) {
        return $url;
    }
    // Marks in code, and underscores inside a word, are text.
    $plain = static fn(string $part): string => preg_replace_callback('/(`[^`]*`)|([\p{L}\p{N}]\p{M}*)(_+)(?=[\p{L}\p{N}])/u', static fn(array $m): string => $m[1] !== '' ? str_repeat('x', strlen($m[1])) : $m[2] . str_repeat('x', strlen($m[3])), $part) ?? $part;
    $rest = $plain((preg_split('/\n[ \t\r]*\n/', substr($text, $start + strlen($url)), 2) ?: [''])[0]);
    $before = preg_split('/\n[ \t\r]*\n/', substr($text, 0, $start)) ?: [''];
    $before = $plain((string)end($before));
    foreach (['/\*\*([^*]+)\*\*/', '/__([^_]+)__/', '/(?<!\*)\*([^*]+)\*(?!\*)/', '/(?<!_)_([^_]+)_(?!_)/'] as $pair) {
        $before = preg_replace($pair, '$1', $before) ?? $before;
    }
    // 1 for italics, 2 for bold and 3 for both, by their mark.
    $open = ['*' => 0, '_' => 0];
    preg_match_all('~(?<![A-Za-z0-9@#/\\\\=*])\*++(?!\s)|(?<![A-Za-z0-9@#/\\\\=_])_++(?!\s)~', $before, $marks);
    foreach ($marks[0] as $mark) {
        $open[$mark[0]] |= min(strlen($mark), 3);
    }
    $closesLater = static function (string $mark, bool $bold) use ($rest): bool {
        preg_match_all('/\\' . $mark . '+/', $rest, $runs, PREG_OFFSET_CAPTURE);
        foreach ($runs[0] as [$run, $at]) {
            $last = $at > 0 ? $rest[$at - 1] : '';
            if (($bold || strlen($run) === 1) && $last !== '/' && $last !== '=') {
                return (!$bold || strlen($run) > 1) && trim($last) !== '' && !ctype_alnum($rest[$at + strlen($run)] ?? '');
            }
        }
        return false;
    };
    $held = $plain($url);
    $ends = ['*' => strlen($url), '_' => strlen($url)];
    preg_match_all('/\*+|_+/', $held, $runs, PREG_OFFSET_CAPTURE);
    foreach ($runs[0] as [$run, $at]) {
        $length = strlen($run);
        $closing = $open[$run[0]] === 3 && $length < 3 ? 2 : $open[$run[0]];
        $after = ltrim(substr($held, $at + $length), '.,;:!?)]}\'~|*_-');
        if ($closing === 0 || $length < $closing || $at < 9) {
            continue;
        }
        if (preg_match('~^https?://~i', $after) === 1) {
            return substr($url, 0, $at);
        }
        if (($after !== '' && ord($after) < 128) || $closesLater($run[0], $closing > 1)) {
            continue;
        }
        preg_match_all('/\*+/', substr($held, $at + $length), $others);
        $pairs = count(array_filter($others[0], static fn(string $other): bool => strlen($other) >= $closing)) % 2 === 0;
        if ($run[0] === '_' || ($pairs && $ends['*'] === strlen($url))) {
            $ends[$run[0]] = $at + ($after === '' ? $length - $closing : 0);
        }
    }
    return substr($url, 0, min($ends));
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
 * The HTML of the page at $url, for its preview, as UTF-8: at most $limit
 * bytes, read through bms_outbound_request() over http or https on the
 * standard ports. Up to two redirects are followed, each address checked as
 * the first is, and only an answer from 200 to 299 is read. All of it takes
 * at most 10 seconds. $answered receives the address that answered.
 * $transport and $resolver stand in for cURL and DNS, as
 * bms_outbound_request() describes.
 */
function bms_link_preview_fetch_html(string $url, int $limit = 262144, ?callable $transport = null, ?callable $resolver = null, ?string &$answered = null): string
{
    $send = $transport ?? 'bms_outbound_curl_transport';
    $deadline = microtime(true) + 10;
    $answered = $url;
    // Each request gets what is left of the 10 seconds, in whole seconds as
    // cURL takes them.
    $timed = static function (array $target, array $request) use ($send, $deadline, &$answered): mixed {
        $left = (int)floor($deadline - microtime(true));
        if ($left < 1) {
            throw new BmsOutboundRequestException('transfer');
        }
        $request['timeout'] = min((int)$request['timeout'], $left);
        $request['connect_timeout'] = min((int)$request['connect_timeout'], $left);
        $answered = (string)$target['url'];
        return $send($target, $request);
    };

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
            'max_redirects' => 2,
            'relative_redirects' => true,
            'transport' => $timed,
            'resolver' => $resolver,
        ]);
    } catch (BmsOutboundRequestException $e) {
        // A page that stopped part way still has a preview in what came.
        $response = $e->partial();
        if ((string)($response['body'] ?? '') === '') {
            throw new RuntimeException(match ($e->reason()) {
                'url', 'scheme', 'host', 'credentials', 'fragment', 'port', 'local_name', 'unresolved', 'not_public' => 'That URL cannot be previewed safely.',
                'redirect_limit' => 'That address redirects too many times to preview.',
                'redirect_location', 'redirect_form' => 'That address redirects somewhere a preview cannot follow.',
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
    if ($status < 200 || $status > 299) {
        throw new RuntimeException('Preview request returned an error.');
    }
    if ($type !== '' && stripos($type, 'text/html') === false && stripos($type, 'application/xhtml+xml') === false && $buffer === '') {
        throw new RuntimeException('That URL does not look like a web page.');
    }
    return bms_link_preview_utf8($buffer, bms_link_preview_charset($type, $buffer));
}

/**
 * The title and the meta tags of $html, read in one pass: each tag is found,
 * then its attributes, each value by the quote it opens with. Comments,
 * scripts and styles are passed over. A tag cut off at the end is left out.
 * "title" is the text of the first title element, or null.
 *
 * @return array{title:?string,meta:list<array<string,string>>}
 */
function bms_link_preview_document_tags(string $html): array
{
    $tags = ['title' => null, 'meta' => []];
    $length = strlen($html);
    $space = " \t\n\r\f";
    $at = 0;
    $titleCloses = true;
    while (preg_match('~<(?:!--|(meta|title|script|style)(?=[\s/>]))~i', $html, $found, PREG_OFFSET_CAPTURE, $at) === 1) {
        $at = $found[0][1] + strlen($found[0][0]);
        $name = strtolower($found[1][0] ?? '');
        if ($name === '') {
            $end = strpos($html, '-->', $at - 2);
            if ($end === false) {
                break;
            }
            $at = $end + 3;
            continue;
        }

        $attributes = [];
        while (true) {
            $at += strspn($html, $space . '/', $at);
            if ($at >= $length) {
                break 2;
            }
            if ($html[$at] === '>') {
                $at++;
                break;
            }
            $size = 1 + strcspn($html, $space . '/>=', $at + 1);
            $attribute = strtolower(substr($html, $at, min($size, 64)));
            $at += $size;
            $at += strspn($html, $space, $at);
            if ($at >= $length) {
                break 2;
            }
            if ($html[$at] !== '=') {
                $attributes += [$attribute => ''];
                continue;
            }
            $at++;
            $at += strspn($html, $space, $at);
            if ($at >= $length) {
                break 2;
            }
            $quote = $html[$at];
            if ($quote === '"' || $quote === "'") {
                $end = strpos($html, $quote, $at + 1);
                if ($end === false) {
                    break 2;
                }
                $value = substr($html, $at + 1, $end - $at - 1);
                $at = $end + 1;
            } else {
                $size = strcspn($html, $space . '>', $at);
                $value = substr($html, $at, $size);
                $at += $size;
            }
            $attributes += [$attribute => $value];
        }

        if ($name === 'meta') {
            $tags['meta'][] = $attributes;
        } elseif ($name === 'title') {
            if ($tags['title'] === null && $titleCloses) {
                $end = stripos($html, '</title', $at);
                if ($end === false) {
                    $titleCloses = false;
                } else {
                    $tags['title'] = substr($html, $at, $end - $at);
                    $at = $end;
                }
            }
        } else {
            $end = stripos($html, '</' . $name, $at);
            if ($end === false) {
                break;
            }
            $at = $end;
        }
    }
    return $tags;
}

/** The character set a page says it is written in: by its Content-Type, or else its meta tags. '' when neither says. */
function bms_link_preview_charset(string $contentType, string $html): string
{
    $pattern = '~;\s*+charset\s*+=\s*+["\']?([A-Za-z0-9._:\-]++)~i';
    if (preg_match($pattern, $contentType, $m) === 1) {
        return $m[1];
    }
    foreach (bms_link_preview_document_tags($html)['meta'] as $attributes) {
        if (($attributes['charset'] ?? '') !== '') {
            return trim($attributes['charset']);
        }
        if (strtolower($attributes['http-equiv'] ?? '') === 'content-type' && preg_match($pattern, (string)($attributes['content'] ?? ''), $m) === 1) {
            return $m[1];
        }
    }
    return '';
}

/**
 * $html, written in $charset, as UTF-8. What still isn't valid UTF-8, such
 * as a character cut in half where the page was cut, is dropped, as is all
 * of that in a page whose character set PHP cannot read.
 */
function bms_link_preview_utf8(string $html, string $charset = ''): string
{
    $charset = strtolower($charset);
    // Bytes that are already UTF-8, but for a character cut at the end, are
    // read as UTF-8 whatever the page says: a server often names another set
    // for every page it sends.
    $whole = preg_replace('/[\xC0-\xFF][\x80-\xBF]{0,2}$/D', '', $html) ?? $html;
    if (preg_match('/[\x80-\xFF]/', $whole) === 1 && preg_match('//u', $whole) === 1) {
        $charset = 'utf-8';
    }
    if (str_starts_with($html, "\xFF\xFE") || str_starts_with($html, "\xFE\xFF")) {
        $charset = 'utf-16';
    } elseif (str_starts_with($html, "\xEF\xBB\xBF") || str_starts_with($charset, 'utf-16')) {
        $charset = 'utf-8';
    }
    // Browsers read Latin-1 and ASCII as Windows-1252, and the old names of
    // the East Asian sets as their larger forms.
    $charset = match ($charset) {
        'iso-8859-1', 'latin1', 'us-ascii', 'ascii', 'cp1252' => 'windows-1252',
        'shift_jis', 'shift-jis', 'sjis', 'x-sjis', 'windows-31j' => 'cp932',
        'gb2312', 'gbk' => 'cp936',
        'euc-kr', 'ks_c_5601-1987' => 'cp949',
        'big5' => 'cp950',
        'iso-8859-8-i' => 'iso-8859-8',
        default => preg_replace('~^(?:x-)?cp(125\d)$~D', 'windows-$1', $charset) ?? $charset,
    };
    if (preg_match('~^(?:utf-16|iso-8859-\d{1,2}|windows-\d{3,4}|cp\d{3}|koi8-[ru]|euc-jp|gb18030|tis-620)$~D', $charset) === 1) {
        $converted = false;
        if (function_exists('mb_convert_encoding')) {
            $substitute = mb_substitute_character();
            mb_substitute_character('none');
            try {
                $converted = mb_convert_encoding($html, 'UTF-8', $charset);
            } catch (ValueError) {
                // mbstring does not know this one; iconv may.
            } finally {
                mb_substitute_character($substitute);
            }
        }
        if ($converted === false && function_exists('iconv')) {
            $converted = @iconv($charset, 'UTF-8//IGNORE', $html);
        }
        if (is_string($converted)) {
            $html = $converted;
        }
    }
    return htmlspecialchars_decode(htmlspecialchars($html, ENT_NOQUOTES | ENT_IGNORE, 'UTF-8'), ENT_NOQUOTES);
}

/** A title or a meta value as it came from the page, at most 8 KiB of it: what a card holds is far shorter. */
function bms_link_preview_bounded(string $value): string
{
    return strlen($value) > 8192 ? bms_link_preview_utf8(substr($value, 0, 8192)) : $value;
}

/** The content of the first meta tag whose property or name is the first of $names that any tag has. */
function bms_link_preview_meta_value(array $meta, array $names, bool $address = false): string
{
    foreach ($names as $name) {
        foreach ($meta as $attributes) {
            if (isset($attributes['content'])
                && (strtolower($attributes['property'] ?? '') === $name || strtolower($attributes['name'] ?? '') === $name)) {
                if ($address) {
                    // An address cut short leads nowhere: past the limit there is none.
                    $value = bms_link_preview_trim_text(bms_link_preview_bounded($attributes['content']), 0);
                    return bms_text_length($value) <= BMS_LINK_PREVIEW_IMAGE_LIMIT ? $value : '';
                }
                return bms_link_preview_trim_text(bms_link_preview_bounded($attributes['content']), 260);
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
    // An address that ends in "/" is itself the folder.
    $dir = rtrim(str_replace('\\', '/', str_ends_with($path, '/') ? $path : dirname($path)), '/');
    return bms_link_preview_clean_url($origin . ($dir !== '' ? $dir : '') . '/' . $url);
}

/**
 * The card for the page at $url, whose HTML is $html. The card keeps $url; a
 * picture's relative address is read from $answered, the address that
 * answered, when it is another.
 */
function bms_link_preview_from_html(string $url, string $html, string $answered = ''): array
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
    $tags = bms_link_preview_document_tags(bms_link_preview_utf8($html));
    $title = $tags['title'] !== null ? bms_link_preview_trim_text(bms_link_preview_bounded($tags['title']), 120) : '';
    if ($title === '') {
        $title = bms_link_preview_meta_value($tags['meta'], ['og:title', 'twitter:title']);
    }

    $description = bms_link_preview_meta_value($tags['meta'], ['og:description', 'twitter:description', 'description']);
    $siteName = bms_link_preview_meta_value($tags['meta'], ['og:site_name', 'application-name']);
    $image = bms_link_preview_meta_value($tags['meta'], ['og:image:secure_url', 'og:image', 'twitter:image'], true);
    $image = $image !== '' ? bms_link_preview_resolve_url($answered !== '' ? $answered : $url, $image) : '';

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

    $answered = '';
    $html = bms_link_preview_fetch_html($url, 262144, null, null, $answered);
    return bms_link_preview_from_html($url, $html, $answered);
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
