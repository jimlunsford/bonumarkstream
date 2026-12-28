<?php

require_once dirname(__DIR__) . '/functions.php';
require_once dirname(__DIR__) . '/markdown.php';

/**
 * Markdown blocks from HTML, for the importers, written as the Markdown
 * renderer reads them back.
 *
 * - Paragraphs and other blocks are separated by a blank line. A line break
 *   is a line break in a paragraph, written as two spaces at the end of its
 *   line, and a space in a heading, list item, table cell, or definition
 *   term, which are one line each.
 * - Lists keep their nesting and kind, with each nested list indented to
 *   its item's text, and a numbered list starts at its start number. An item
 *   with no text of its own puts its nested lists under the item before it.
 * - A table becomes a Markdown table, its first row the header row. A cell
 *   spanning columns or rows keeps its text in its first cell and leaves the
 *   others empty, and blocks in a cell, such as paragraphs or a list, become
 *   one line. A caption becomes a paragraph above the table. A table with a
 *   "|" in a cell, which the renderer would read as two cells, becomes one
 *   paragraph a row instead, its cells between " | ".
 * - A definition list becomes each term in bold, in its own paragraph, with
 *   its definitions after it as blocks.
 * - Text keeps every word: entities are decoded, and runs of spaces and new
 *   lines become one space, as a browser shows them. A "<" that begins no
 *   tag is text, as bms_html_strip_tags() reads it. Scripts, styles, and
 *   comments give no text, and other elements give the text in them.
 * - In a whole body (markdown()), a link becomes a Markdown link and an
 *   image a Markdown image, their addresses as the renderer reads them
 *   (bms_clean_url()). A link Markdown cannot hold gives its text: one to an
 *   address the public page does not link, or with a "]" in its text. An
 *   image the public page cannot show, or with a "]" in its alt text, is
 *   left out. Elsewhere images give no text and links their text.
 * - In a whole body, a quote becomes a Markdown quote of its blocks, a code
 *   block (<pre>) a fenced code block that keeps every space and line, with
 *   the language of a language-* class on it or its <code>, and a rule
 *   "---". A line of "```" in the code ends the renderer's code block, so
 *   the code after it goes in a new one. In a list item, table cell,
 *   heading, or term, which are one line, their text joins the line.
 *   Elsewhere a quote's or code block's text becomes paragraphs, and a rule
 *   separates blocks.
 *
 * markdown() writes a whole body, for the Generic JSON importer, and
 * linksAndImages() the links and images of one written as text with inline
 * tags. replaceStructures() writes only the lists, tables, and definition
 * lists of a WordPress post, whose other HTML the WordPress importer
 * converts.
 *
 * Every loop counts up. A loop that runs from the end, over the open
 * elements or a list of children or digits, works out its index from the
 * count: PHP's JIT miscompiled loops that count down (a PHP bug; see
 * docs/COMPATIBILITY.md).
 */
final class BMS_HtmlMarkdown
{
    /** A node's parts: its name, its attributes as written, its children (text, or the ids of elements), where it starts and ends in the HTML, and whether it holds a block. */
    private const NAME = 0;
    private const ATTRIBUTES = 1;
    private const CHILDREN = 2;
    private const START = 3;
    private const END = 4;
    private const HOLDS_BLOCK = 5;

    /** Elements nest no deeper than this: a start tag deeper in is read as part of the element it is in. */
    private const MAX_DEPTH = 200;

    /** Elements with no end tag. */
    private const VOID = ['area' => true, 'base' => true, 'br' => true, 'col' => true, 'embed' => true, 'hr' => true, 'img' => true, 'input' => true, 'link' => true, 'meta' => true, 'param' => true, 'source' => true, 'track' => true, 'wbr' => true];

    /** Elements whose content is not HTML and is not shown. */
    private const RAW = ['script' => true, 'style' => true];

    /** Elements whose content is not shown. */
    private const HIDDEN = ['template' => true, 'head' => true];

    /** Elements that begin and end a block of text. */
    private const BLOCK = [
        'address' => true, 'article' => true, 'aside' => true, 'blockquote' => true, 'body' => true, 'caption' => true, 'center' => true,
        'dd' => true, 'details' => true, 'dialog' => true, 'dir' => true, 'div' => true, 'dl' => true, 'dt' => true, 'fieldset' => true,
        'figcaption' => true, 'figure' => true, 'footer' => true, 'form' => true, 'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true,
        'h5' => true, 'h6' => true, 'header' => true, 'hgroup' => true, 'hr' => true, 'html' => true, 'legend' => true, 'li' => true,
        'main' => true, 'menu' => true, 'nav' => true, 'ol' => true, 'p' => true, 'pre' => true, 'search' => true, 'section' => true,
        'summary' => true, 'table' => true, 'tbody' => true, 'td' => true, 'tfoot' => true, 'th' => true, 'thead' => true, 'tr' => true,
        'ul' => true,
    ];

    /** Start tags that end an open paragraph. */
    private const ENDS_PARAGRAPH = [
        'address' => true, 'article' => true, 'aside' => true, 'blockquote' => true, 'center' => true, 'dd' => true, 'details' => true,
        'dialog' => true, 'dir' => true, 'div' => true, 'dl' => true, 'dt' => true, 'fieldset' => true, 'figcaption' => true, 'figure' => true,
        'footer' => true, 'form' => true, 'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true, 'h5' => true, 'h6' => true, 'header' => true,
        'hgroup' => true, 'hr' => true, 'li' => true, 'main' => true, 'menu' => true, 'nav' => true, 'ol' => true, 'p' => true, 'pre' => true,
        'search' => true, 'section' => true, 'summary' => true, 'table' => true, 'ul' => true,
    ];

    /** Elements past which an open paragraph is not ended. */
    private const PARAGRAPH_SCOPE = ['html' => true, 'table' => true, 'td' => true, 'th' => true, 'caption' => true, 'button' => true, 'object' => true, 'template' => true, 'marquee' => true, 'applet' => true];

    /** Elements past which an open list item or definition is not ended by the next one. */
    private const ITEM_SCOPE = [
        'blockquote' => true, 'caption' => true, 'center' => true, 'dd' => true, 'details' => true, 'dl' => true, 'dt' => true, 'fieldset' => true,
        'figcaption' => true, 'figure' => true, 'footer' => true, 'form' => true, 'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true,
        'h5' => true, 'h6' => true, 'header' => true, 'li' => true, 'main' => true, 'nav' => true, 'ol' => true, 'pre' => true,
        'section' => true, 'summary' => true, 'table' => true, 'td' => true, 'th' => true, 'tr' => true, 'ul' => true, 'article' => true,
        'aside' => true, 'html' => true, 'menu' => true, 'dir' => true, 'search' => true, 'hgroup' => true, 'object' => true, 'template' => true,
    ];

    /** Elements of a table, which an end tag of any other element does not reach past a cell to close. */
    private const TABLE_PARTS = ['table' => true, 'caption' => true, 'colgroup' => true, 'thead' => true, 'tbody' => true, 'tfoot' => true, 'tr' => true, 'td' => true, 'th' => true];

    /** @var array<int,array{0:string,1:string,2:list<int|string>,3:int,4:int,5:bool}> */
    private array $nodes = [];

    /** Tag names as read, each kept once. @var array<string,string> */
    private array $names = [];

    /** The id the next element read gets, and its id when blocks were last written while reading. */
    private int $next = 1;
    private int $written = 0;

    /** Whether the HTML has no later "-->". @var array<string,true> */
    private array $unclosed = [];

    /** Set while a link's text is read, so a link in it gives its text; and with $textOnly, an image in it gives none. */
    private bool $inLink = false;
    private bool $textOnly = false;

    /**
     * With $newLines, a new line in the text is a line break, and a blank
     * line ends a paragraph, as in WordPress post text; otherwise new lines
     * are spaces, as in HTML. With $marks, links and images are written as
     * Markdown, as in a whole body.
     */
    private function __construct(private readonly string $html, private readonly bool $newLines = false, private readonly bool $marks = false)
    {
    }

    /** Whether $html has a block element's tag: HTML laid out in blocks, not text with a line break or an inline tag in it. */
    public static function hasBlocks(string $html): bool
    {
        return preg_match('#</?(?:' . implode('|', array_keys(self::BLOCK)) . ')(?=[\s/>])#i', $html) === 1;
    }

    /**
     * $text with each $key and the new line after it written as a line
     * break: two spaces before the new line where the lines on both sides
     * have text, and the new line alone elsewhere. A $key with no new line
     * after it, such as one a link's text took onto one line, is taken out.
     */
    public static function lineBreaks(string $text, string $key): string
    {
        if (!str_contains($text, $key)) {
            return $text;
        }
        $lines = explode("\n", $text);
        $last = count($lines) - 1;
        foreach ($lines as $index => $line) {
            if (!str_contains($line, $key)) {
                continue;
            }
            $breaks = str_ends_with($line, $key);
            $line = str_replace($key, '', $line);
            $next = $index < $last ? trim(str_replace($key, '', $lines[$index + 1])) : '';
            $lines[$index] = $breaks && trim($line) !== '' && $next !== '' ? rtrim($line) . '  ' : $line;
        }
        return implode("\n", $lines);
    }

    /** The Markdown of an HTML body: its blocks, as the class comment describes. */
    public static function markdown(string $html): string
    {
        $document = new self($html, false, true);
        $blocks = [];
        // The blocks read so far are written, and their elements let go,
        // as the HTML is read, so memory does not grow with a long body.
        $document->parse(static function (array $done) use (&$blocks): void {
            array_push($blocks, ...$done);
        });
        array_push($blocks, ...$document->blocks($document->nodes[0][self::CHILDREN]));
        // A rule before anything else separates nothing, and a body must not
        // begin with a line a front-matter reader would take for its start.
        while (($blocks[0] ?? null) === '---') {
            array_shift($blocks);
        }
        return implode("\n\n", $blocks);
    }

    /**
     * $html with each list, table, and definition list that is not inside
     * another replaced by what $replace gives for its Markdown; the rest is
     * kept as written. Their text is read as WordPress shows a post's text:
     * a new line is a line break, and a blank line ends a paragraph.
     *
     * @param callable(string):string $replace
     */
    public static function replaceStructures(string $html, callable $replace): string
    {
        if (preg_match('#<(?:ul|ol|table|dl)(?=[\s/>])#i', $html) !== 1) {
            return $html;
        }
        $document = new self($html, true);
        $document->parse();
        $found = [];
        $document->findStructures(0, $found);
        $result = '';
        $at = 0;
        foreach ($found as $id) {
            $node = $document->nodes[$id];
            $result .= substr($html, $at, $node[self::START] - $at) . $replace(implode("\n\n", $document->block($id)));
            $at = $node[self::END];
        }
        return $result . substr($html, $at);
    }

    /**
     * $html, text with inline tags, with each link and image in it written as
     * Markdown, as markdown() writes them, in HTML text: "&", "<", and ">" in
     * the Markdown as entities. Taking the other tags out and decoding the
     * entities, as the Generic JSON importer does next, gives the Markdown
     * back as written. A link Markdown cannot hold is left as it was, and an
     * image the public page cannot show is taken out.
     */
    public static function linksAndImages(string $html): string
    {
        if (preg_match('#<(?:a|img)[\s/>]#i', $html) !== 1) {
            return $html;
        }
        // Each image waits under a key that text cannot spell, so a link's
        // text can be read with and without the images in it.
        $key = 'bmsimage' . bin2hex(random_bytes(8));
        $images = [];
        $html = preg_replace_callback('#<img\b((?:[^<>"\']|"[^"]*"|\'[^\']*\')*)>#i', static function (array $match) use (&$images, $key): string {
            $held = $key . 'n' . count($images) . 'x';
            $images[$held] = self::markdownImage(self::attributeIn($match[1], 'src'), self::attributeIn($match[1], 'alt'), self::attributeIn($match[1], 'title'));
            return $held;
        }, $html) ?? $html;
        // A link's text holds no other link, so a tag left open is left at
        // the next one and isn't looked past from each.
        $html = preg_replace_callback('#<a\b((?:[^<>"\']|"[^"]*"|\'[^\']*\')*)>((?:[^<]++|<(?!/?a[\s/>]))*+)</a\s*>#is', static function  (array $match) use ($images): string {
            $text = self::oneLine(html_entity_decode(bms_html_strip_tags((string)$match[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $plain = strtr($text, array_fill_keys(array_keys($images), ''));
            $markdown = self::markdownLink(strtr($text, $images), $plain, self::attributeIn($match[1], 'href'), self::attributeIn($match[1], 'title'));
            return $markdown === null ? (string)$match[0] : self::asHtmlText($markdown);
        }, $html) ?? $html;
        return strtr($html, array_map(self::asHtmlText(...), $images));
    }

    /**
     * A link as Markdown the renderer reads back, [text](address "title"),
     * or null where it cannot be: a link with no text, one whose text
     * without its images ($plain) has a "]", which would end the text, or
     * one to an address the public page does not link.
     */
    private static function markdownLink(string $text, string $plain, string $href, string $title): ?string
    {
        $address = self::address($href);
        if ($address === '' || self::blank($text) || str_contains($plain, ']')) {
            return null;
        }
        return '[' . $text . '](' . $address . self::markdownTitle($title) . ')';
    }

    /** An image as Markdown the renderer reads back, ![alt](address "title"), or '' for one the public page cannot show or whose alt text has a "]". */
    private static function markdownImage(string $src, string $alt, string $title): string
    {
        $address = self::address($src);
        $alt = self::oneLine($alt);
        if ($address === '' || str_contains($alt, ']')) {
            return '';
        }
        return '![' . $alt . '](' . $address . self::markdownTitle($title) . ')';
    }

    /**
     * An address as the public page reads it (bms_clean_url()), or '' when
     * the page does not link it, such as javascript: or ../. Tabs and new
     * lines are taken out, as a browser does, and a space, parenthesis, or
     * "|", which would end the address or a table cell, is percent-encoded,
     * as the editor's Link button writes them.
     */
    private static function address(string $url): string
    {
        $url = trim(str_replace(["\t", "\n", "\r"], '', $url), " \f");
        $url = strtr($url, [' ' => '%20', '(' => '%28', ')' => '%29', '|' => '%7C', "\f" => '%0C', "\v" => '%0B']);
        $clean = bms_clean_url($url);
        return $clean === '#' ? '' : $clean;
    }

    /** A title as Markdown, ' "title"', or '' for none or one with a double quote, which would end it. */
    private static function markdownTitle(string $title): string
    {
        $title = self::oneLine($title);
        return $title === '' || str_contains($title, '"') ? '' : ' "' . $title . '"';
    }

    /** Markdown as HTML text: "&", "<", and ">" as entities. */
    private static function asHtmlText(string $markdown): string
    {
        return strtr($markdown, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    }

    private static function oneLine(string $text): string
    {
        return trim(preg_replace('/[ \t\n\r\f]+/', ' ', $text) ?? $text);
    }

    // Reading the HTML.

    /**
     * Reads the HTML into elements and text, closing elements where a
     * browser does: a paragraph at the start of a block, a list item at the
     * next item, a definition at the next term or definition, a table cell
     * or row at the next one, and every element at the end tag of an element
     * it is in. An end tag with no open element of its name is left out.
     *
     * With $written, the blocks read so far are given to it now and then
     * when no element is open, and their elements are let go.
     *
     * @param ?callable(list<string>):void $written
     */
    private function parse(?callable $written = null): void
    {
        $html = $this->html;
        $length = strlen($html);
        $this->nodes = [['#root', '', [], 0, $length, false]];
        $stack = [0];
        $offset = 0;
        while ($offset < $length) {
            $lt = strpos($html, '<', $offset);
            if ($lt === false) {
                $this->nodes[$stack[count($stack) - 1]][self::CHILDREN][] = substr($html, $offset);
                break;
            }
            if ($lt > $offset) {
                $this->nodes[$stack[count($stack) - 1]][self::CHILDREN][] = substr($html, $offset, $lt - $offset);
            }
            $skip = $this->skippedMarkup($lt);
            if ($skip !== null) {
                $offset = $skip;
                continue;
            }
            if (preg_match('#\G<(/?)([A-Za-z][^\s/<>"\']*+)((?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+)>#', $html, $tag, 0, $lt) !== 1) {
                // A "<" that begins no tag is text.
                $this->nodes[$stack[count($stack) - 1]][self::CHILDREN][] = '<';
                $offset = $lt + 1;
                continue;
            }
            $after = $lt + strlen($tag[0]);
            $name = strtolower($tag[2]);
            $name = $this->names[$name] ??= $name;
            $offset = $after;
            if ($tag[1] === '/') {
                $this->endTag($stack, $name, $lt, $after);
            } elseif (isset(self::RAW[$name])) {
                $offset = preg_match('#</' . $name . '[\s/>]#i', $html, $close, PREG_OFFSET_CAPTURE, $after) === 1
                    ? (($end = strpos($html, '>', (int)$close[0][1])) === false ? $length : $end + 1)
                    : $length;
            } else {
                $this->startTag($stack, $name, $tag[3], $lt, $after);
            }
            if ($written !== null && count($stack) <= 2 && $this->next - $this->written >= 2048) {
                $this->writeDone($written, count($stack) === 2 ? $stack[1] : null);
            }
        }
        while (count($stack) > 1) {
            $this->nodes[array_pop($stack)][self::END] = $length;
        }
    }

    /**
     * Gives $written the blocks of the elements read so far, up to the last
     * that ends a paragraph, and lets them go. The text and inline elements
     * after it may go on, and $open, the element still open, if any, is not
     * read yet, so they stay.
     *
     * @param callable(list<string>):void $written
     */
    private function writeDone(callable $written, ?int $open): void
    {
        $this->written = $this->next;
        $children = $this->nodes[0][self::CHILDREN];
        $count = count($children);
        // The open element, when it is the last child, is not read yet.
        $skip = $open !== null && ($children[$count - 1] ?? null) === $open ? 1 : 0;
        $cut = -1;
        for ($fromEnd = $skip; $fromEnd < $count; $fromEnd++) {
            $child = $children[$count - 1 - $fromEnd];
            if (is_int($child) && $this->nodes[$child][self::NAME] !== 'li' && (isset(self::BLOCK[$this->nodes[$child][self::NAME]]) || $this->nodes[$child][self::HOLDS_BLOCK])) {
                $cut = $count - 1 - $fromEnd;
                break;
            }
        }
        if ($cut < 0) {
            return;
        }
        $done = array_slice($children, 0, $cut + 1);
        $this->nodes[0][self::CHILDREN] = array_slice($children, $cut + 1);
        $written($this->blocks($done));
        foreach ($done as $child) {
            if (is_int($child)) {
                $this->release($child);
            }
        }
    }

    /** Lets an element and the elements in it go. */
    private function release(int $id): void
    {
        foreach ($this->nodes[$id][self::CHILDREN] as $child) {
            if (is_int($child)) {
                $this->release($child);
            }
        }
        unset($this->nodes[$id]);
    }

    /** The offset after a comment, doctype, or processing instruction at $lt, or null when none starts there. */
    private function skippedMarkup(int $lt): ?int
    {
        $next = $this->html[$lt + 1] ?? '';
        if ($next !== '!' && $next !== '?') {
            return null;
        }
        if (!isset($this->unclosed['-->']) && substr_compare($this->html, '<!--', $lt, 4) === 0) {
            $close = strpos($this->html, '-->', $lt + 4);
            if ($close !== false) {
                return $close + 3;
            }
            $this->unclosed['-->'] = true;
        }
        // "<!" or "<?" runs to the next ">", when no "<" comes first.
        return preg_match('#\G<[!?][^<>]*+>#', $this->html, $match, 0, $lt) === 1 ? $lt + strlen($match[0]) : null;
    }

    /** @param list<int> $stack */
    private function startTag(array &$stack, string $name, string $attributes, int $at, int $after): void
    {
        if (isset(self::ENDS_PARAGRAPH[$name])) {
            $this->closeWithin($stack, ['p' => true], self::PARAGRAPH_SCOPE, $at);
        }
        if ($name === 'li') {
            $this->closeWithin($stack, ['li' => true], self::ITEM_SCOPE, $at);
        } elseif ($name === 'dt' || $name === 'dd') {
            $this->closeWithin($stack, ['dt' => true, 'dd' => true], self::ITEM_SCOPE, $at);
        } elseif ($name === 'td' || $name === 'th') {
            $this->closeWithin($stack, ['td' => true, 'th' => true], ['table' => true, 'html' => true], $at);
            $current = $this->nodes[$stack[count($stack) - 1]][self::NAME];
            if (in_array($current, ['table', 'thead', 'tbody', 'tfoot'], true)) {
                // A cell outside a row starts one.
                $this->push($stack, 'tr', '', $at);
            }
        } elseif ($name === 'tr') {
            $this->closeWithin($stack, ['td' => true, 'th' => true], ['table' => true, 'html' => true], $at);
            $this->closeWithin($stack, ['tr' => true], ['table' => true, 'html' => true], $at);
        } elseif ($name === 'thead' || $name === 'tbody' || $name === 'tfoot' || $name === 'caption') {
            $this->closeWithin($stack, ['td' => true, 'th' => true], ['table' => true, 'html' => true], $at);
            $this->closeWithin($stack, ['tr' => true], ['table' => true, 'html' => true], $at);
            $this->closeWithin($stack, ['thead' => true, 'tbody' => true, 'tfoot' => true, 'caption' => true], ['table' => true, 'html' => true], $at);
        } elseif (preg_match('/^h[1-6]$/', $name) === 1 && preg_match('/^h[1-6]$/', $this->nodes[$stack[count($stack) - 1]][self::NAME]) === 1) {
            // A heading does not hold another.
            $this->nodes[array_pop($stack)][self::END] = $at;
        }
        if (isset(self::VOID[$name])) {
            $this->nodes[$this->next] = [$name, $attributes, [], $at, $after, false];
            $this->nodes[$stack[count($stack) - 1]][self::CHILDREN][] = $this->next++;
            if (isset(self::BLOCK[$name])) {
                $this->markHoldsBlock($stack);
            }
            return;
        }
        if (count($stack) > self::MAX_DEPTH) {
            return;
        }
        $this->push($stack, $name, $attributes, $at);
    }

    /** @param list<int> $stack */
    private function push(array &$stack, string $name, string $attributes, int $at): void
    {
        if (isset(self::BLOCK[$name])) {
            $this->markHoldsBlock($stack);
        }
        $id = $this->next++;
        $this->nodes[$id] = [$name, $attributes, [], $at, strlen($this->html), false];
        $this->nodes[$stack[count($stack) - 1]][self::CHILDREN][] = $id;
        $stack[] = $id;
    }

    /** Marks the open elements as holding a block, from the innermost out to one already marked. @param list<int> $stack */
    private function markHoldsBlock(array $stack): void
    {
        $top = count($stack) - 1;
        for ($fromTop = 0; $fromTop < $top && !$this->nodes[$stack[$top - $fromTop]][self::HOLDS_BLOCK]; $fromTop++) {
            $this->nodes[$stack[$top - $fromTop]][self::HOLDS_BLOCK] = true;
        }
    }

    /**
     * Closes the innermost open element named in $names, and every element
     * in it, when one is open inside the innermost element named in $scope.
     *
     * @param list<int> $stack
     * @param array<string,true> $names
     * @param array<string,true> $scope
     */
    private function closeWithin(array &$stack, array $names, array $scope, int $at): void
    {
        $top = count($stack) - 1;
        for ($fromTop = 0; $fromTop < $top; $fromTop++) {
            $index = $top - $fromTop;
            $name = $this->nodes[$stack[$index]][self::NAME];
            if (isset($names[$name])) {
                while (count($stack) > $index) {
                    $this->nodes[array_pop($stack)][self::END] = $at;
                }
                return;
            }
            if (isset($scope[$name])) {
                return;
            }
        }
    }

    /** @param list<int> $stack */
    private function endTag(array &$stack, string $name, int $at, int $after): void
    {
        if ($name === 'br') {
            // "</br>" is read as a line break.
            $this->startTag($stack, 'br', '', $at, $after);
            return;
        }
        $top = count($stack) - 1;
        for ($fromTop = 0; $fromTop < $top; $fromTop++) {
            $index = $top - $fromTop;
            $open = $this->nodes[$stack[$index]][self::NAME];
            if ($open === $name) {
                while (count($stack) > $index + 1) {
                    $this->nodes[array_pop($stack)][self::END] = $at;
                }
                $this->nodes[array_pop($stack)][self::END] = $after;
                return;
            }
            if (($open === 'td' || $open === 'th' || $open === 'caption' || $open === 'table') && !isset(self::TABLE_PARTS[$name])) {
                return;
            }
        }
    }

    /** @param list<int> $found */
    private function findStructures(int $id, array &$found): void
    {
        foreach ($this->nodes[$id][self::CHILDREN] as $child) {
            if (is_int($child)) {
                if (in_array($this->nodes[$child][self::NAME], ['ul', 'ol', 'table', 'dl'], true)) {
                    $found[] = $child;
                } elseif ($this->nodes[$child][self::HOLDS_BLOCK]) {
                    $this->findStructures($child, $found);
                }
            }
        }
    }

    // Writing Markdown.

    /**
     * The Markdown blocks of $children, in order: each run of text and inline
     * elements is a paragraph.
     *
     * @param list<int|string> $children
     * @return list<string>
     */
    private function blocks(array $children): array
    {
        $blocks = [];
        $inline = [];
        $items = [];
        foreach ($children as $child) {
            if ($items !== [] && is_string($child) && self::blank($child)) {
                continue;
            }
            if (is_int($child) && $this->nodes[$child][self::NAME] === 'li') {
                // List items outside a list: a run of them is one list.
                $this->addParagraph($blocks, $inline);
                $inline = [];
                $items[] = $child;
                continue;
            }
            $this->addList($blocks, $items);
            $items = [];
            if (is_string($child) || (!isset(self::BLOCK[$this->nodes[$child][self::NAME]]) && !$this->nodes[$child][self::HOLDS_BLOCK])) {
                $inline[] = $child;
                continue;
            }
            $this->addParagraph($blocks, $inline);
            $inline = [];
            array_push($blocks, ...$this->block($child));
        }
        $this->addList($blocks, $items);
        $this->addParagraph($blocks, $inline);
        return $blocks;
    }

    /** @param list<string> $blocks @param list<int> $items */
    private function addList(array &$blocks, array $items): void
    {
        if ($items === []) {
            return;
        }
        $lines = $this->listLines($items, false, '1');
        if ($lines !== []) {
            $blocks[] = implode("\n", $lines);
        }
    }

    /** @param list<string> $blocks @param list<int|string> $inline */
    private function addParagraph(array &$blocks, array $inline, bool $preformatted = false): void
    {
        if ($inline === []) {
            return;
        }
        // Each new line of the text is a line break (text()). Between two
        // lines with text it is written as one: two spaces at the end of the
        // line. A line with no text ends the paragraph.
        $lines = explode("\n", $this->text($inline, "\n", $preformatted));
        foreach ($lines as $index => $line) {
            $lines[$index] = trim(preg_replace('/ {2,}/', ' ', $line) ?? $line);
        }
        $paragraph = preg_replace('/\n{3,}/', "\n\n", trim(implode("\n", $lines), "\n")) ?? '';
        $paragraph = preg_replace('/(?<=[^\n])\n(?=[^\n])/', "  \n", $paragraph) ?? $paragraph;
        if (!self::blank($paragraph)) {
            $blocks[] = $paragraph;
        }
    }

    /** The Markdown blocks of one element. @return list<string> */
    private function block(int $id): array
    {
        $node = $this->nodes[$id];
        $name = $node[self::NAME];
        if ($this->marks) {
            if ($name === 'hr') {
                return ['---'];
            }
            if ($name === 'blockquote') {
                return $this->quoteBlocks($id);
            }
            if ($name === 'pre') {
                return $this->codeBlocks($id);
            }
        }
        if (isset(self::HIDDEN[$name]) || $name === 'hr') {
            return [];
        }
        if ($name === 'ul' || $name === 'ol') {
            $lines = $this->listLines($node[self::CHILDREN], $name === 'ol', $this->listStart($id));
            return $lines === [] ? [] : [implode("\n", $lines)];
        }
        if ($name === 'dl') {
            return $this->definitionBlocks($node[self::CHILDREN]);
        }
        if ($name === 'dt') {
            $term = $this->line($node[self::CHILDREN]);
            return $term === '' ? [] : ['**' . $term . '**'];
        }
        if ($name === 'table') {
            return $this->tableBlocks($id);
        }
        if (preg_match('/^h([1-6])$/', $name, $level) === 1) {
            $text = $this->line($node[self::CHILDREN]);
            return $text === '' ? [] : [str_repeat('#', (int)$level[1]) . ' ' . $text];
        }
        if ($name === 'pre') {
            $blocks = [];
            $this->addParagraph($blocks, $node[self::CHILDREN], true);
            return $blocks;
        }
        return $this->blocks($node[self::CHILDREN]);
    }

    /** A quote as Markdown: its blocks, each line marked with ">". @return list<string> */
    private function quoteBlocks(int $id): array
    {
        $blocks = $this->blocks($this->nodes[$id][self::CHILDREN]);
        if ($blocks === []) {
            return [];
        }
        $lines = explode("\n", implode("\n\n", $blocks));
        foreach ($lines as $index => $line) {
            $lines[$index] = $line === '' ? '>' : '> ' . $line;
        }
        return [implode("\n", $lines)];
    }

    /**
     * A code block as a fenced code block: its text with every space and
     * line kept, but for blank lines at its start and end, and the language
     * of a language-* class on its <code> or on it, when the renderer reads
     * that name. The renderer ends a code block at a line of "```", which no
     * Markdown it reads can hold inside one, so the code after such a line
     * goes in a new code block; the line itself is kept, as that end.
     *
     * @return list<string>
     */
    private function codeBlocks(int $id): array
    {
        $code = str_replace(["\r\n", "\r"], "\n", $this->preformattedText($this->nodes[$id][self::CHILDREN]));
        $code = preg_replace('/\A(?:[ \t\f\v]*\n)+|(?:\n[ \t\f\v]*)+\z/', '', $code) ?? $code;
        if (self::blank($code)) {
            return [];
        }
        $fence = '```' . $this->codeLanguage($id);
        $lines = [$fence];
        $open = true;
        foreach (explode("\n", $code) as $line) {
            if (!$open) {
                $lines[] = $fence;
                $open = true;
            }
            $lines[] = $line;
            // As bms_markdown_to_html() reads the end of a code block.
            if (preg_match('/^```\s*$/', trim(bms_markdown_normalize_public_spacing($line))) === 1) {
                $open = false;
            }
        }
        if ($open) {
            $lines[] = '```';
        }
        return [implode("\n", $lines)];
    }

    /** The language of a language-* class on a code block's <code> or on the block, or '' when it has none the renderer reads as a name. */
    private function codeLanguage(int $id): string
    {
        $elements = [];
        foreach ($this->nodes[$id][self::CHILDREN] as $child) {
            if (is_int($child) && $this->nodes[$child][self::NAME] === 'code') {
                $elements[] = $child;
                break;
            }
        }
        $elements[] = $id;
        foreach ($elements as $element) {
            if (preg_match('/(?:^|\s)language-(\S+)/', $this->attribute($element, 'class'), $match) === 1) {
                return preg_match('/^[A-Za-z0-9_-]+$/', $match[1]) === 1 ? $match[1] : '';
            }
        }
        return '';
    }

    /** The text of $children as written: entities decoded, every space and new line kept, a line break a new line. @param list<int|string> $children */
    private function preformattedText(array $children): string
    {
        $text = '';
        foreach ($children as $child) {
            if (is_string($child)) {
                $text .= html_entity_decode($child, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                continue;
            }
            $name = $this->nodes[$child][self::NAME];
            if ($name === 'br') {
                $text .= "\n";
            } elseif (!isset(self::HIDDEN[$name])) {
                $text .= $this->preformattedText($this->nodes[$child][self::CHILDREN]);
            }
        }
        return $text;
    }

    /**
     * The text of $children: decoded, with each run of spaces and new lines
     * one space, $break for each line break, and a space around each block.
     * In preformatted text, a new line is a line break.
     *
     * @param list<int|string> $children
     */
    private function text(array $children, string $break, bool $preformatted = false): string
    {
        $text = '';
        foreach ($children as $child) {
            if (is_string($child)) {
                $child = html_entity_decode($child, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $text .= $preformatted || $this->newLines
                    ? str_replace("\n", $break, preg_replace('/[ \t\f]+/', ' ', str_replace(["\r\n", "\r"], "\n", $child)) ?? $child)
                    : (preg_replace('/[ \t\n\r\f]+/', ' ', $child) ?? $child);
                continue;
            }
            $name = $this->nodes[$child][self::NAME];
            if ($name === 'br') {
                $text .= $break;
            } elseif ($name === 'a' && $this->marks && !$preformatted && !$this->inLink) {
                $text .= $this->link($child, $break);
            } elseif ($name === 'img' && $this->marks && !$preformatted) {
                if (!$this->textOnly) {
                    $text .= $this->image($child);
                }
            } elseif (!isset(self::HIDDEN[$name])) {
                $inner = $this->text($this->nodes[$child][self::CHILDREN], $break, $preformatted || $name === 'pre');
                $text .= isset(self::BLOCK[$name]) ? ' ' . $inner . ' ' : $inner;
            }
        }
        return $text;
    }

    /** A link as Markdown (markdownLink()), or the text and images in it where Markdown cannot hold it. */
    private function link(int $id, string $break): string
    {
        $children = $this->nodes[$id][self::CHILDREN];
        $this->inLink = true;
        $text = self::oneLine($this->text($children, ' '));
        $this->textOnly = true;
        $plain = self::oneLine($this->text($children, ' '));
        $this->textOnly = false;
        $this->inLink = false;
        return self::markdownLink($text, $plain, $this->attribute($id, 'href'), $this->attribute($id, 'title')) ?? $this->text($children, $break);
    }

    /** An image as Markdown (markdownImage()). */
    private function image(int $id): string
    {
        return self::markdownImage($this->attribute($id, 'src'), $this->attribute($id, 'alt'), $this->attribute($id, 'title'));
    }

    /** The text of $children on one line, or '' when it has none. @param list<int|string> $children */
    private function line(array $children): string
    {
        $line = trim(preg_replace('/[ \t\n\r\f]+/', ' ', $this->text($children, ' ')) ?? '');
        return self::blank($line) ? '' : $line;
    }

    private static function blank(string $text): bool
    {
        return trim(str_replace("\u{00A0}", ' ', $text)) === '';
    }

    /**
     * The lines of a list with these children, as the renderer reads them
     * back: each item on its own line, and each list nested in an item on the
     * lines under it, indented to the item's text. Text in a list outside its
     * items is an item, and a list in a list outside its items nests under
     * the item before it.
     *
     * @param list<int|string> $children
     * @return list<string>
     */
    private function listLines(array $children, bool $ordered, string $start): array
    {
        $lines = [];
        // Each item written: its indentation, the column its text starts at,
        // its kind and number, and the item last written under it. Item 0
        // stands for the outermost list.
        $items = [[0, 0, false, '', null]];
        $this->listWalk($children, $ordered, $start, 0, $items, $lines);
        return $lines;
    }

    /**
     * @param list<int|string> $children
     * @param list<array{0:int,1:int,2:bool,3:string,4:?int}> $items
     * @param list<string> $lines
     */
    private function listWalk(array $children, bool $ordered, string $start, int $parent, array &$items, array &$lines): void
    {
        $previous = null;
        foreach ($children as $child) {
            if (is_string($child)) {
                $text = $this->line([$child]);
                if ($text !== '') {
                    $previous = $this->listItem($text, $ordered, $start, $parent, $items, $lines);
                }
                continue;
            }
            $name = $this->nodes[$child][self::NAME];
            if ($name === 'ul' || $name === 'ol') {
                $this->listWalk($this->nodes[$child][self::CHILDREN], $name === 'ol', $this->listStart($child), $previous ?? $parent, $items, $lines);
                continue;
            }
            $nested = [];
            $own = [];
            foreach ($name === 'li' ? $this->nodes[$child][self::CHILDREN] : [$child] as $part) {
                if (is_int($part) && in_array($this->nodes[$part][self::NAME], ['ul', 'ol'], true)) {
                    $nested[] = $part;
                    // The text on either side stays apart.
                    $own[] = ' ';
                } else {
                    $own[] = $part;
                }
            }
            $text = $this->line($own);
            if ($text !== '') {
                $previous = $this->listItem($text, $ordered, $start, $parent, $items, $lines);
            }
            foreach ($nested as $list) {
                $this->listWalk($this->nodes[$list][self::CHILDREN], $this->nodes[$list][self::NAME] === 'ol', $this->listStart($list), $previous ?? $parent, $items, $lines);
            }
        }
    }

    /**
     * Writes one item under $parent and returns it: after the item last
     * written there, at its indentation and numbered after it when it is of
     * the same kind, or else at the parent's text column.
     *
     * @param list<array{0:int,1:int,2:bool,3:string,4:?int}> $items
     * @param list<string> $lines
     */
    private function listItem(string $text, bool $ordered, string $start, int $parent, array &$items, array &$lines): int
    {
        $before = $items[$parent][4];
        $indent = $before !== null ? $items[$before][0] : ($parent === 0 ? 0 : $items[$parent][1]);
        $number = '';
        if ($ordered) {
            $number = $before !== null && $items[$before][2] ? self::nextNumber($items[$before][3]) : $start;
        }
        $marker = $ordered ? $number . '. ' : '- ';
        $lines[] = str_repeat(' ', $indent) . $marker . $text;
        $items[] = [$indent, $indent + strlen($marker), $ordered, $number, null];
        $id = count($items) - 1;
        $items[$parent][4] = $id;
        return $id;
    }

    /** A numbered list's first number: its start attribute when that is a whole number, or 1. */
    private function listStart(int $id): string
    {
        if ($this->nodes[$id][self::NAME] !== 'ol') {
            return '1';
        }
        $start = trim($this->attribute($id, 'start'));
        return preg_match('/^\d+$/', $start) === 1 ? (ltrim($start, '0') ?: '0') : '1';
    }

    private static function nextNumber(string $number): string
    {
        $length = strlen($number);
        for ($fromEnd = 0; $fromEnd < $length; $fromEnd++) {
            $index = $length - 1 - $fromEnd;
            if ($number[$index] !== '9') {
                $number[$index] = (string)((int)$number[$index] + 1);
                return $number;
            }
            $number[$index] = '0';
        }
        return '1' . $number;
    }

    /** An attribute's value, decoded, or '' when the element has none. */
    private function attribute(int $id, string $name): string
    {
        return self::attributeIn($this->nodes[$id][self::ATTRIBUTES], $name);
    }

    /** The value of attribute $name in a tag's $attributes, decoded, or ''. */
    private static function attributeIn(string $attributes, string $name): string
    {
        preg_match_all('#([^\s"\'<>/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'<>`=]+)))?#', $attributes, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if (strtolower($match[1]) === $name) {
                return html_entity_decode(($match[2] ?? '') . ($match[3] ?? '') . ($match[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return '';
    }

    /**
     * The blocks of a definition list: each term in bold, then its
     * definitions' blocks.
     *
     * @param list<int|string> $children
     * @return list<string>
     */
    private function definitionBlocks(array $children): array
    {
        $blocks = [];
        $inline = [];
        foreach ($children as $child) {
            if (is_int($child) && in_array($this->nodes[$child][self::NAME], ['dt', 'dd', 'div'], true)) {
                array_push($blocks, ...$this->blocks($inline));
                $inline = [];
                $node = $this->nodes[$child];
                array_push($blocks, ...match ($node[self::NAME]) {
                    'dt' => $this->block($child),
                    'dd' => $this->blocks($node[self::CHILDREN]),
                    // A div in a definition list groups its terms and definitions.
                    'div' => $this->definitionBlocks($node[self::CHILDREN]),
                });
                continue;
            }
            $inline[] = $child;
        }
        array_push($blocks, ...$this->blocks($inline));
        return $blocks;
    }

    /**
     * The blocks of a table: its caption and any text outside its cells,
     * then the table, or a paragraph a row when a cell holds a "|".
     *
     * @return list<string>
     */
    private function tableBlocks(int $id): array
    {
        $outside = [];
        $captions = [];
        $rows = [];
        $footer = [];
        foreach ($this->nodes[$id][self::CHILDREN] as $child) {
            $name = is_int($child) ? $this->nodes[$child][self::NAME] : '';
            if ($name === 'caption') {
                $captions[] = $child;
            } elseif ($name === 'thead' || $name === 'tbody' || $name === 'tfoot') {
                foreach ($this->nodes[$child][self::CHILDREN] as $part) {
                    if (is_int($part) && $this->nodes[$part][self::NAME] === 'tr') {
                        if ($name === 'tfoot') {
                            $footer[] = $part;
                        } else {
                            $rows[] = $part;
                        }
                    } else {
                        array_push($outside, $part, ' ');
                    }
                }
            } elseif ($name === 'tr') {
                $rows[] = $child;
            } elseif ($name !== 'colgroup' && $name !== 'col') {
                array_push($outside, $child, ' ');
            }
        }

        // The table's own width: the most cells one of its rows has. A cell
        // spans no further, so one that says it spans a thousand columns
        // doesn't pad every row to that.
        $own = 0;
        $cellCount = 0;
        foreach (array_merge($rows, $footer) as $row) {
            $count = 0;
            foreach ($this->nodes[$row][self::CHILDREN] as $cell) {
                if (is_int($cell) && in_array($this->nodes[$cell][self::NAME], ['td', 'th'], true)) {
                    $count++;
                }
            }
            $own = max($own, $count);
            $cellCount += $count;
        }

        // Each row's cells, placed in columns: a cell spanning columns or rows
        // keeps its text in its first column and row.
        $grid = [];
        $spans = [];
        $width = 0;
        foreach (array_merge($rows, $footer) as $row) {
            $line = [];
            $covered = $spans;
            $spans = [];
            $column = 0;
            foreach ($this->nodes[$row][self::CHILDREN] as $cell) {
                if (!is_int($cell) || !in_array($this->nodes[$cell][self::NAME], ['td', 'th'], true)) {
                    array_push($outside, $cell, ' ');
                    continue;
                }
                while (isset($covered[$column])) {
                    $line[$column++] = '';
                }
                $columns = max(1, min((int)$this->attribute($cell, 'colspan'), $own - $column));
                $rowsSpanned = min(65534, max(1, (int)$this->attribute($cell, 'rowspan')));
                $line[$column] = $this->line($this->nodes[$cell][self::CHILDREN]);
                for ($offset = 0; $offset < $columns; $offset++) {
                    $line[$column + $offset] ??= '';
                    if ($rowsSpanned > 1) {
                        $spans[$column + $offset] = $rowsSpanned - 1;
                    }
                }
                $column += $columns;
            }
            foreach ($covered as $at => $left) {
                $line[$at] ??= '';
                if ($left > 1 && !isset($spans[$at])) {
                    $spans[$at] = $left - 1;
                }
            }
            $grid[] = $line;
            $width = max($width, $line === [] ? 0 : max(array_keys($line)) + 1);
        }

        // A table mostly of empty cells, such as one row far wider than the
        // many others, becomes a paragraph a row, as one with a "|" does.
        $wide = count($grid) * $width > 1000 + 8 * $cellCount;

        $blocks = [];
        foreach ($captions as $caption) {
            array_push($blocks, ...$this->blocks($this->nodes[$caption][self::CHILDREN]));
        }
        array_push($blocks, ...$this->blocks($outside));
        if ($width === 0) {
            return $blocks;
        }
        if ($wide) {
            foreach ($grid as $line) {
                ksort($line);
                $line = array_filter($line, static fn(string $cell): bool => $cell !== '');
                if ($line !== []) {
                    $blocks[] = implode(' | ', $line);
                }
            }
            return $blocks;
        }
        $hasText = false;
        $hasPipe = false;
        foreach ($grid as $index => $line) {
            $cells = [];
            for ($column = 0; $column < $width; $column++) {
                $cells[] = $line[$column] ?? '';
            }
            $grid[$index] = $cells;
            foreach ($cells as $cell) {
                $hasText = $hasText || $cell !== '';
                $hasPipe = $hasPipe || str_contains($cell, '|');
            }
        }
        if (!$hasText) {
            return $blocks;
        }
        if ($hasPipe) {
            // The renderer reads every "|" in a table row as the edge of a
            // cell, so each row is a paragraph instead.
            foreach ($grid as $cells) {
                $cells = array_values(array_filter($cells, static fn(string $cell): bool => $cell !== ''));
                if ($cells !== []) {
                    $blocks[] = implode(' | ', $cells);
                }
            }
            return $blocks;
        }
        $lines = ['| ' . implode(' | ', $grid[0]) . ' |', '| ' . implode(' | ', array_fill(0, max(2, $width), '---')) . ' |'];
        foreach (array_slice($grid, 1) as $cells) {
            $lines[] = '| ' . implode(' | ', $cells) . ' |';
        }
        $blocks[] = implode("\n", $lines);
        return $blocks;
    }
}
