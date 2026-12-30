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
 * - Bold, italics and code (<strong>, <b>, <em>, <i>, <code>) become their
 *   Markdown marks where the renderer reads them so; where it would not, as
 *   with a "*" in the text, they give the text alone.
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
 *
 * markdown() writes a whole body, for the Generic JSON importer,
 * wordPress() a WordPress post, and linksAndImages() the links, images, bold,
 * italics and code of a body written as text with inline tags.
 *
 * A WordPress post is read the same way, but for what WordPress does with it:
 * a video, a sound file, and an embedded player become a link to their
 * address, a picture without alt text is named "Image", and the square
 * brackets of a link's text or a picture's alt text, which would end it,
 * become parentheses. Those around a link stay. A picture a page loads late is
 * read from its data-src. A verse block, and preformatted text that holds
 * links, pictures, or players and is no code, keep them, as lines of text.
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

    /** Elements that show a film, a sound, or a page of another site at their address. */
    private const PLAYERS = ['video' => true, 'audio' => true, 'iframe' => true, 'embed' => true, 'object' => true];

    /** The Markdown kind of each element that marks its text. */
    private const MARKS = ['strong' => 'bold', 'b' => 'bold', 'em' => 'italic', 'i' => 'italic', 'code' => 'code'];

    /**
     * The marks of bold and italic text, each as the character that stands
     * for it at its start and at its end until the text beside it is known
     * (settled()). No text holds these: they are none of Unicode's own.
     */
    private const HELD = ['**' => ["\u{FDD0}", "\u{FDD1}"], '__' => ["\u{FDD2}", "\u{FDD3}"], '*' => ["\u{FDD4}", "\u{FDD5}"], '_' => ["\u{FDD6}", "\u{FDD7}"]];
    private const HELD_MARKS = [
        "\u{FDD0}" => '**', "\u{FDD1}" => '**', "\u{FDD2}" => '__', "\u{FDD3}" => '__',
        "\u{FDD4}" => '*', "\u{FDD5}" => '*', "\u{FDD6}" => '_', "\u{FDD7}" => '_',
    ];

    /** The square brackets of the text, held the same way until what stands between them is known (brackets()). */
    private const HELD_BRACKETS = ["\u{FDD8}" => '[', "\u{FDD9}" => ']'];

    /** What stands before a link until what stands before that is known (brackets()). */
    private const HELD_LINK = "\u{FDDA}";

    /** Marks nest no deeper than this in a body written as text (linksAndImages()). */
    private const MAX_MARK_DEPTH = 8;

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

    /** Set while a link's text is read, so a link in it gives its text; and with $textOnly, an image in it gives none. */
    private bool $inLink = false;
    private bool $textOnly = false;

    /** How many of the elements being read now are bold, and how many italics. */
    private int $inBold = 0;
    private int $inItalics = 0;

    /** Whether the HTML has no later "-->", or no later end tag of a script or style. @var array<string,true> */
    private array $unclosed = [];

    /** How many pictures and players of a WordPress post had no address the public page can show. */
    private int $lost = 0;

    /**
     * With $newLines, a new line in the text is a line break, and a blank
     * line ends a paragraph, as in WordPress post text; otherwise new lines
     * are spaces, as in HTML. With $marks, links and images are written as
     * Markdown, as in a whole body. $wordpress reads a WordPress post.
     */
    private function __construct(private readonly string $html, private bool $newLines = false, private readonly bool $marks = false, private readonly bool $wordpress = false)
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
        return (new self(self::withoutHeld($html), false, true))->body();
    }

    /**
     * The Markdown of a WordPress post's HTML, and how many of its pictures
     * and players had no address the public page can show. With $newLines,
     * as for a post that was not written in blocks, a new line is a line
     * break and a blank line ends a paragraph, as WordPress shows it.
     *
     * @return array{markdown:string,lost:int}
     */
    public static function wordPress(string $html, bool $newLines): array
    {
        $document = new self(self::withoutHeld($html), $newLines, true, true);
        $markdown = $document->body();
        return ['markdown' => $markdown, 'lost' => $document->lost];
    }

    private function body(): string
    {
        $blocks = [];
        // The blocks read so far are written, and their elements let go,
        // as the HTML is read, so memory does not grow with a long body.
        $this->parse(function (array $done) use (&$blocks): void {
            array_push($blocks, ...$done);
        });
        array_push($blocks, ...$this->blocks($this->nodes[0][self::CHILDREN]));
        // A rule before anything else separates nothing, and a body must not
        // begin with a line a front-matter reader would take for its start.
        while (($blocks[0] ?? null) === '---') {
            array_shift($blocks);
        }
        return implode("\n\n", $blocks);
    }

    /**
     * Plain text as Markdown that keeps its lines: a new line between two
     * lines with text is a line break, two spaces before it.
     */
    public static function textLineBreaks(string $text): string
    {
        return preg_replace('/(?<![ \t\n])[ \t]*\n(?=[ \t]*[^ \t\n])/', "  \n", $text) ?? $text;
    }

    /**
     * $html, text with inline tags, with each link and image in it written as
     * Markdown, as markdown() writes them, in HTML text: "&", "<", and ">" in
     * the Markdown as entities. Taking the other tags out and decoding the
     * entities, as the Generic JSON importer does next, gives the Markdown
     * back as written. A link Markdown cannot hold is left as it was, and an
     * image the public page cannot show is taken out. Bold, italics and code
     * are written as Markdown too, the marks of bold and italics, and the square
     * brackets of the text, by settled(), which the text as shown goes through
     * last. $break is the key each line break waits under (lineBreaks()).
     */
    public static function linksAndImages(string $html, string $break = ''): string
    {
        if (preg_match('#<(?:a|img|b|strong|i|em|code)[\s/>]#i', $html) !== 1) {
            return $html;
        }
        $html = self::inlineMarks(self::withoutHeld($html), $break);
        // The brackets of the text, as brackets() reads them.
        $html = preg_replace_callback('#<(?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>|[\[\]]#', static fn(array $match): string => strtr($match[0], strlen($match[0]) === 1 ? array_flip(self::HELD_BRACKETS) : []), $html) ?? $html;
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
        $html = preg_replace_callback('#<a\b((?:[^<>"\']|"[^"]*"|\'[^\']*\')*)>((?:[^<]++|<(?!/?a[\s/>]))*+)</a\s*>#is', static function (array $match) use ($images): string {
            $text = strtr(self::oneLine(html_entity_decode(bms_html_strip_tags((string)$match[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')), ["\u{FDD8}" => '(', "\u{FDD9}" => ']']);
            $plain = strtr($text, array_fill_keys(array_keys($images), ''));
            $markdown = self::markdownLink(self::settled(strtr($text, $images)), $plain, self::attributeIn($match[1], 'href'), self::attributeIn($match[1], 'title'));
            return $markdown === null ? (string)$match[0] : self::HELD_LINK . self::asHtmlText($markdown);
        }, $html) ?? $html;
        return strtr($html, array_map(self::asHtmlText(...), $images));
    }

    /**
     * $html, text with inline tags, with the tags of bold, italics and code
     * around text the renderer can mark so replaced by their marks. The tags
     * that stay are taken out with the others.
     */
    private static function inlineMarks(string $html, string $break): string
    {
        if (preg_match_all('#<(/?)(strong|b|em|i|code)(?=[\s/>])(?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>#i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return $html;
        }
        // Each pair of tags, the innermost first, by where they stand.
        $open = [];
        $pairs = [];
        foreach ($tags as $tag) {
            [$written, $at] = $tag[0];
            $kind = self::MARKS[strtolower($tag[2][0])];
            if ($tag[1][0] !== '/') {
                if (count($open) < self::MAX_MARK_DEPTH) {
                    $open[] = [$kind, $at, $at + strlen($written)];
                }
                continue;
            }
            $count = count($open);
            for ($fromTop = 0; $fromTop < $count; $fromTop++) {
                $index = $count - 1 - $fromTop;
                if ($open[$index][0] === $kind) {
                    $pairs[] = [$kind, $open[$index][1], $open[$index][2], $at, $at + strlen($written)];
                    array_splice($open, $index);
                    break;
                }
            }
        }
        if ($pairs === []) {
            return $html;
        }
        usort($pairs, static fn(array $a, array $b): int => $a[1] <=> $b[1]);
        $edits = [];
        // Where each open pair ends, with whether it is bold or code, and its mark.
        $around = [];
        // The pair that ended last, the outermost where several end together:
        // where the tags right after it end, and its mark. A pair that starts
        // among them has its mark right beside that one.
        $previousTags = -1;
        $previousMark = '*';
        // The spaces that were put outside a mark already, by where they stand.
        $moved = [];
        foreach ($pairs as [$kind, $start, $inner, $close, $end]) {
            $ended = null;
            while ($around !== [] && $around[count($around) - 1][0] <= $start) {
                $ended = array_pop($around);
            }
            if ($ended !== null) {
                $previousMark = $ended[2];
                $previousTags = $ended[0] + (preg_match('#\G(?:</?(?!(?:a|img|br)[\s/>])[a-z][^<>"\']*+>)++#i', $html, $tagsAfter, 0, $ended[0]) === 1 ? strlen($tagsAfter[0]) : 0);
            }
            $kinds = array_column($around, 1);
            // Bold in bold, and italics in italics, have their marks already.
            if (in_array('code', $kinds, true) || in_array($kind, $kinds, true)) {
                continue;
            }
            $content = substr($html, $inner, $close - $inner);
            if ($kind === 'code' && preg_match('#<(?:a|img)[\s/>]#i', $content) === 1) {
                continue;
            }
            $plain = html_entity_decode((string)preg_replace('#<(?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>#', '', $content), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // A line break is no word.
            $plain = $break === '' ? $plain : str_replace($break, '', $plain);
            // Italics in bold text are written with underscores, which bold
            // text between two underscores can't hold.
            $beside = $start <= $previousTags && !($kind === 'bold' && preg_match('#<(?:em|i)[\s/>]#i', $content) === 1);
            $mark = self::mark($kind, $plain, in_array('bold', $kinds, true), !$beside ? '' : ($previousMark[0] === '_' ? '_' : '*'));
            if ($mark === '') {
                continue;
            }
            [$opening, $closing] = self::HELD[$mark] ?? [$mark, $mark];
            // The spaces and line breaks at either end go outside every mark
            // there, those in the elements it begins or ends with too.
            $outside = ['', ''];
            foreach (self::spacesAtEnds($html, $inner, $close, $break, $kind !== 'code') as $side => $spaces) {
                foreach ($spaces as [$at, $length]) {
                    if (!isset($moved[$at])) {
                        $moved[$at] = true;
                        $edits[] = [$at, $length, ''];
                        $outside[$side] .= substr($html, $at, $length);
                    }
                }
            }
            $edits[] = [$start, $inner - $start, $outside[0] . $opening];
            $edits[] = [$close, $end - $close, $closing . $outside[1]];
            $around[] = [$end, $kind, $mark];
            // What comes next stands right after this mark's start.
            $previousTags = -1;
        }
        usort($edits, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $result = '';
        $at = 0;
        foreach ($edits as [$from, $length, $text]) {
            if ($from < $at) {
                continue;
            }
            $result .= substr($html, $at, $from - $at) . $text;
            $at = $from + $length;
        }
        return $result . substr($html, $at);
    }

    /**
     * The spaces, with $hard hard ones too, new lines and line breaks ($break) at the start and at the
     * end of the HTML from $from to $to, those behind the tags it begins with, an empty element's
     * too, and before the tags it ends with, each as where it stands and its length.
     *
     * @return array{0:list<array{0:int,1:int}>,1:list<array{0:int,1:int}>}
     */
    private static function spacesAtEnds(string $html, int $from, int $to, string $break, bool $hard): array
    {
        $first = [];
        $at = $from;
        while ($at < $to) {
            $length = min($hard ? self::spaceAt($html, $at, true) : strspn($html, " \t\n\r\0\x0B", $at), $to - $at);
            if ($length === 0 && $break !== '' && substr_compare($html, $break, $at, strlen($break)) === 0) {
                $length = strlen($break);
            }
            if ($length > 0) {
                $first[] = [$at, $length];
            } elseif (preg_match('#\G</?(?!(?:a|img|br)[\s/>])[a-z](?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>#i', $html, $tag, 0, $at) === 1) {
                $length = strlen($tag[0]);
            } else {
                break;
            }
            $at += $length;
        }
        $last = [];
        // From the end, by how far from it (docs/COMPATIBILITY.md, PHP's JIT).
        for ($fromEnd = 0; $to - $fromEnd > $at;) {
            $end = $to - $fromEnd;
            $tail = substr($html, max($at, $end - 1024), min(1024, $end - $at));
            $length = $hard ? self::spaceBefore($tail, true) : strlen($tail) - strlen(rtrim($tail));
            if ($length === 0 && $break !== '' && str_ends_with($tail, $break)) {
                $length = strlen($break);
            }
            if ($length > 0) {
                $last[] = [$end - $length, $length];
            } elseif ($html[$end - 1] === '>' && preg_match('#</?(?!(?:a|img|br)[\s/>])[a-z](?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>\z#i', $tail, $tag) === 1) {
                $length = strlen($tag[0]);
            } else {
                break;
            }
            $fromEnd += $length;
        }
        return [$first, array_reverse($last)];
    }

    /** How long the run of spaces and new lines, or the hard space, at $at in $text is: 0 for none. A hard space can be written as a reference in $html. */
    private static function spaceAt(string $text, int $at, bool $html = false): int
    {
        $length = strspn($text, " \t\n\r\0\x0B", $at);
        return $length === 0 && preg_match($html ? '/\G(?:\xC2\xA0|&nbsp;|&#0*+160;|&#x0*+a0;)/i' : '/\G\xC2\xA0/', $text, $space, 0, $at) === 1 ? strlen($space[0]) : $length;
    }

    /** The same at the end of $text. */
    private static function spaceBefore(string $text, bool $html = false): int
    {
        $length = strlen($text) - strlen(rtrim($text));
        return $length === 0 && preg_match($html ? '/(?:\xC2\xA0|&nbsp;|&#0{0,8}160;|&#x0{0,8}a0;)\z/i' : '/\xC2\xA0\z/', substr($text, -16), $space) === 1 ? strlen($space[0]) : $length;
    }

    /** $html without the characters that stand for marks (HELD). */
    private static function withoutHeld(string $html): string
    {
        return str_contains($html, "\xEF\xB7") ? str_replace([...array_keys(self::HELD_MARKS + self::HELD_BRACKETS), self::HELD_LINK], '', $html) : $html;
    }

    /**
     * Text of one line, paragraph, or link's text with its marks of bold and
     * italics written. Each is written as it was chosen (mark()), unless an
     * underscore would stand inside a word, where the renderer reads it as
     * text: then it, and the marks around it and right beside it, are written
     * with asterisks (starred()).
     */
    public static function settled(string $text): string
    {
        if (!str_contains($text, "\xEF\xB7")) {
            return $text;
        }
        // Italics that end right where others with the same mark begin are one:
        // the two marks side by side would read as bold, or as text.
        $text = strtr($text, ["\u{FDD5}\u{FDD4}" => '', "\u{FDD7}\u{FDD6}" => '']);
        $text = self::brackets($text);
        $written = strtr($text, self::HELD_MARKS);
        if (!str_contains($written, '_') || preg_match_all(bms_markdown_word_underscores(), $written, $words, PREG_OFFSET_CAPTURE) < 1) {
            return $written;
        }
        $inWord = [];
        foreach ($words[0] as [$run, $at]) {
            for ($i = 0, $length = strlen($run); $i < $length; $i++) {
                $inWord[$at + $i] = true;
            }
        }
        // Each stretch of text with marks around it, up to the next text
        // with none, and whether a mark in it stands inside a word.
        $settled = '';
        $marked = '';
        $starred = false;
        $depth = 0;
        $at = 0;
        foreach (preg_split('/([\x{FDD0}-\x{FDD7}])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $mark = self::HELD_MARKS[$part] ?? null;
            if ($mark === null && $depth === 0) {
                $settled .= ($starred ? self::starred($marked) : null) ?? strtr($marked, self::HELD_MARKS);
                $settled .= $part;
                $marked = '';
                $starred = false;
            } else {
                $marked .= $part;
            }
            if ($mark !== null) {
                $depth += $part === self::HELD[$mark][0] ? 1 : -1;
                $starred = $starred || ($mark[0] === '_' && isset($inWord[$at]));
            }
            $at += strlen($mark ?? $part);
        }
        return $settled . (($starred ? self::starred($marked) : null) ?? strtr($marked, self::HELD_MARKS));
    }

    /**
     * $text with the square brackets held in it written, as the source has
     * them. "![" with a link or an image before the next "]" of the text, as in
     * "![see [a link](address)]", would read as a picture at that address, so
     * there a space goes after the "!", and so it does before a link right
     * after one, as in "Look![here](address)". What stands between two
     * backticks is code, and stays.
     */
    private static function brackets(string $text): string
    {
        if (str_contains($text, self::HELD_LINK)) {
            $text = preg_replace_callback('/`[^`]*+`|!' . self::HELD_LINK . '/u', static fn(array $match): string => $match[0][0] === '`' ? $match[0] : '! ', $text) ?? $text;
            $text = str_replace(self::HELD_LINK, '', $text);
        }
        if (!str_contains($text, "!\u{FDD8}")) {
            return strtr($text, self::HELD_BRACKETS);
        }
        $parts = preg_split('/(`[^`]*+`|[\x{FDD8}\x{FDD9}]|\]\()/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        // Those right after a "!" that no "]" has followed yet.
        $open = [];
        foreach ($parts as $index => $part) {
            if ($part === "\u{FDD8}") {
                if (str_ends_with($parts[$index - 1], '!')) {
                    $open[] = $index;
                }
            } elseif ($part === "\u{FDD9}") {
                $open = [];
            } elseif ($part === '](') {
                foreach ($open as $at) {
                    $parts[$at] = ' [';
                }
                $open = [];
            }
        }
        return strtr(implode('', $parts), self::HELD_BRACKETS);
    }

    /**
     * $text with every mark an asterisk, each where the renderer reads it:
     * italics around the bold text in them, and bold text in pieces where
     * italics begin or end in it, as in "**un*****believ*****able**". Null
     * for text with a mark that has no other end.
     */
    private static function starred(string $text): ?string
    {
        $bold = 0;
        $italic = 0;
        // Each run of text, with whether it is bold and italic.
        $runs = [];
        foreach (preg_split('/([\x{FDD0}-\x{FDD7}])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $mark = self::HELD_MARKS[$part] ?? null;
            if ($mark !== null) {
                $change = $part === self::HELD[$mark][0] ? 1 : -1;
                $bold += strlen($mark) === 2 ? $change : 0;
                $italic += strlen($mark) === 1 ? $change : 0;
                if ($bold < 0 || $italic < 0) {
                    return null;
                }
                continue;
            }
            $shown = !self::blank($part);
            $run = [$shown && $bold > 0, $shown && $italic > 0];
            $last = count($runs) - 1;
            if ($last >= 0 && [$runs[$last][0], $runs[$last][1]] === $run) {
                $runs[$last][2] .= $part;
            } else {
                $runs[] = [...$run, $part];
            }
        }
        if ($bold !== 0 || $italic !== 0) {
            return null;
        }
        $written = '';
        $italics = '';
        foreach ([...$runs, [false, false, '']] as [$isBold, $isItalic, $part]) {
            $part = $isBold ? self::marks($part, '**') : $part;
            if ($isItalic) {
                $italics .= $part;
                continue;
            }
            $written .= ($italics === '' ? '' : self::marks($italics, '*')) . $part;
            $italics = '';
        }
        return $written;
    }

    /** $text between two of $mark, the spaces, hard ones too, and line breaks at either end outside them. */
    private static function marks(string $text, string $mark, ?string $closing = null): string
    {
        $start = 0;
        while (($length = self::spaceAt($text, $start)) > 0) {
            $start += $length;
        }
        $end = strlen($text);
        while ($end > $start && ($length = self::spaceBefore(substr($text, max($start, $end - 1024), min(1024, $end - $start)))) > 0) {
            $end -= $length;
        }
        return substr($text, 0, $start) . $mark . substr($text, $start, $end - $start) . ($closing ?? $mark) . substr($text, $end);
    }

    /**
     * The mark that shows $text as $kind ('bold', 'italic' or 'code') on the
     * public page, or '' where none would: text with no words or over more
     * than one paragraph, or with the mark's own character in it. $inBold
     * says bold marks stand around it, and $follows is the character of the
     * mark that ends right before it, or ''.
     */
    private static function mark(string $kind, string $text, bool $inBold, string $follows): string
    {
        $text = trim($text);
        if (self::blank($text) || preg_match('/\n[ \t]*\n/', $text) === 1) {
            return '';
        }
        if ($kind === 'code') {
            return str_contains($text, '`') ? '' : '`';
        }
        $text = strtr($text, self::HELD_MARKS + self::HELD_BRACKETS + [self::HELD_LINK => '']);
        // An address holds no mark the page reads, and those in a link's text
        // are read apart from the text around the link.
        $words = preg_replace('/\]\([^)\n]*\)/', ']', $text) ?? $text;
        $outside = preg_replace('/\[[^\]\n]*\]\([^)\n]*\)/', '[]', $text) ?? $words;
        if ($kind === 'bold') {
            if (str_contains($outside, '*')) {
                return '';
            }
            return $follows !== '' && ($inBold || $follows === '*') && !str_contains($words, '_') ? '__' : '**';
        }
        // Bold is read first, so italics around it can be "*", but italics
        // inside bold cannot, but for those settled() writes so.
        $alone = preg_replace('/\*\*[^*]+\*\*/', '', $outside) ?? $outside;
        if (($inBold || $follows === '*') && !str_contains($words, '_') && !str_contains($inBold ? $outside : $alone, '*')) {
            return '_';
        }
        return $inBold || str_contains($alone, '*') ? '' : '*';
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

    /**
     * An image as Markdown the renderer reads back, ![alt](address "title"),
     * or '' for one the public page cannot show or whose alt text has a "]".
     * A code mark in the alt text is an apostrophe: the page reads code
     * before images, and a pair of them would leave no image.
     */
    private static function markdownImage(string $src, string $alt, string $title): string
    {
        $address = self::address($src);
        $alt = str_replace('`', "'", self::oneLine($alt));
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

    /** The title of an image or a link as Markdown, ' "title"', or '' for none or one with a double quote, which would end it. A code mark is an apostrophe, as in alt text. */
    private static function markdownTitle(string $title): string
    {
        $title = str_replace('`', "'", self::oneLine($title));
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
                // Looked for once: where no end tag follows one, none follows
                // a later one.
                $closed = !isset($this->unclosed[$name]) && preg_match('#</' . $name . '[\s/>]#i', $html, $close, PREG_OFFSET_CAPTURE, $after) === 1;
                if ($closed) {
                    $end = strpos($html, '>', (int)$close[0][1]);
                    $offset = $end === false ? $length : $end + 1;
                } else {
                    $this->unclosed[$name] = true;
                    // A WordPress post keeps the text after a tag left open.
                    $offset = $this->wordpress ? $after : $length;
                }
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
            // In a WordPress post, a link around a block keeps its paragraph
            // open, so the link holds the block and keeps its address.
            $this->closeWithin($stack, ['p' => true], self::PARAGRAPH_SCOPE + ($this->wordpress ? ['a' => true] : []), $at);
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
        // A player written as <iframe … /> holds nothing.
        if (isset(self::VOID[$name]) || (isset(self::PLAYERS[$name]) && str_ends_with(rtrim($attributes), '/'))) {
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
        foreach ($this->opened($children) as $child) {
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
            if (is_string($child) || (!isset(self::BLOCK[$this->nodes[$child][self::NAME]]) && !$this->nodes[$child][self::HOLDS_BLOCK] && !$this->isPlayer($child))) {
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

    /**
     * $children, with each link and player that has no end tag followed by
     * what the reading put in it: a link left open is no link, and a player
     * left open holds none of the post's text.
     *
     * @param list<int|string> $children
     * @return list<int|string>
     */
    private function opened(array $children): array
    {
        $result = [];
        foreach ($children as $child) {
            if (!is_int($child) || !$this->marks || $this->closed($child)) {
                $result[] = $child;
                continue;
            }
            $name = $this->nodes[$child][self::NAME];
            if ($name !== 'a' && !($this->wordpress && (isset(self::PLAYERS[$name]) || $name === 'pre'))) {
                $result[] = $child;
                continue;
            }
            if (isset(self::PLAYERS[$name])) {
                $result[] = $child;
            }
            array_push($result, ...$this->opened($this->nodes[$child][self::CHILDREN]));
        }
        return $result;
    }

    /** Whether element $id ends with its own end tag, or is one that has none. */
    private function closed(int $id): bool
    {
        $node = $this->nodes[$id];
        $name = $node[self::NAME];
        if (isset(self::VOID[$name]) || str_ends_with(rtrim($node[self::ATTRIBUTES]), '/')) {
            return true;
        }
        $from = max($node[self::START], $node[self::END] - strlen($name) - 16);
        return preg_match('#</' . preg_quote($name, '#') . '(?:\s[^<>]*)?>\z#i', substr($this->html, $from, $node[self::END] - $from)) === 1;
    }

    private function isPlayer(int $id): bool
    {
        return $this->wordpress && isset(self::PLAYERS[$this->nodes[$id][self::NAME]]);
    }

    /** A player of a WordPress post as a link to its address, or '' when it names none the public page can show. */
    private function player(int $id): string
    {
        $name = $this->nodes[$id][self::NAME];
        $address = $this->attribute($id, $name === 'object' ? 'data' : 'src') ?: $this->attribute($id, 'data-src');
        foreach ($address === '' ? $this->nodes[$id][self::CHILDREN] : [] as $child) {
            if (is_int($child) && in_array($this->nodes[$child][self::NAME], ['source', 'embed'], true) && ($address = $this->attribute($child, 'src')) !== '') {
                break;
            }
        }
        $address = self::address($this->withScheme($address));
        if ($address === '') {
            $this->lost++;
            return '';
        }
        // The address is the link's text too, so it shows where the file is.
        // Two of "_" or "*" there would read as italics.
        $label = preg_match('/_[^_]*_|\*[^*]*\*/', $address) === 1 ? strtr($address, ['_' => '%5F', '*' => '%2A']) : $address;
        return '[' . $label . '](' . $address . ')';
    }

    /** An address a WordPress post writes without its scheme, //host/path, as https. */
    private function withScheme(string $address): string
    {
        $address = trim($address);
        return $this->wordpress && str_starts_with($address, '//') ? 'https:' . $address : $address;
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
        $paragraph = self::settled($paragraph);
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
                return $this->wordpress ? $this->preformattedBlocks($id) : $this->codeBlocks($id);
            }
            if ($name === 'a') {
                return $this->linkedBlocks($id);
            }
        }
        if ($this->isPlayer($id)) {
            $player = $this->player($id);
            return $player === '' ? [] : [$player];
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
            // The whole term is bold, so bold in it needs no marks of its own.
            $this->inBold++;
            $term = $this->line($node[self::CHILDREN], true);
            $this->inBold--;
            return $term === '' ? [] : [$term];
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

    /**
     * A link around blocks, as a link around a picture and its caption: the
     * link around the one line they make, or the blocks with a link to the
     * address after them.
     *
     * @return list<string>
     */
    private function linkedBlocks(int $id): array
    {
        $blocks = $this->blocks($this->nodes[$id][self::CHILDREN]);
        $href = $this->withScheme($this->attribute($id, 'href'));
        $address = self::address($href);
        if ($address === '') {
            return $blocks;
        }
        if (count($blocks) === 1 && preg_match('/\n|^(?:#|>|```|\||[-*+] |\d+\. )/', $blocks[0]) !== 1) {
            $plain = trim((string)preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $blocks[0]));
            $link = self::markdownLink($blocks[0], $plain, $href, $this->attribute($id, 'title'));
            if ($link !== null) {
                return [$link];
            }
        }
        $blocks[] = '[' . $address . '](' . $address . ')';
        return $blocks;
    }

    /**
     * A WordPress post's preformatted text. A verse, and one that holds links,
     * pictures, or players and is no code, keeps them in lines of text: a
     * code block would show none. Code that holds some becomes a code block
     * with them after it.
     *
     * @return list<string>
     */
    private function preformattedBlocks(int $id): array
    {
        $class = ' ' . $this->attribute($id, 'class') . ' ';
        $embedded = $this->embedded($this->nodes[$id][self::CHILDREN]);
        $code = str_contains($class, ' wp-block-code ') || str_contains($class, ' language-') || $this->holds($id, ['code']);
        if (str_contains($class, ' wp-block-verse ') || (!$code && $embedded !== [])) {
            $newLines = $this->newLines;
            $this->newLines = true;
            $blocks = $this->blocks($this->nodes[$id][self::CHILDREN]);
            $this->newLines = $newLines;
            return $blocks;
        }
        $blocks = $this->codeBlocks($id);
        foreach ($embedded as $child) {
            $name = $this->nodes[$child][self::NAME];
            if ($name === 'img') {
                $written = $this->image($child);
            } elseif ($name === 'a') {
                $address = self::address($this->withScheme($this->attribute($child, 'href')));
                $written = $address === '' ? '' : '[' . $address . '](' . $address . ')';
            } else {
                $written = $this->player($child);
            }
            if ($written !== '') {
                $blocks[] = $written;
            }
        }
        return $blocks;
    }

    /** The links, pictures, and players in $children, at any depth. @param list<int|string> $children @return list<int> */
    private function embedded(array $children): array
    {
        $found = [];
        foreach ($children as $child) {
            if (!is_int($child)) {
                continue;
            }
            $name = $this->nodes[$child][self::NAME];
            if ($name === 'img' || isset(self::PLAYERS[$name]) || ($name === 'a' && $this->attribute($child, 'href') !== '')) {
                $found[] = $child;
            }
            if (!isset(self::PLAYERS[$name])) {
                array_push($found, ...$this->embedded($this->nodes[$child][self::CHILDREN]));
            }
        }
        return $found;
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
     * In preformatted text, a new line is a line break. $before is the end of
     * the text right before it, where no mark stands between the two.
     *
     * @param list<int|string> $children
     */
    private function text(array $children, string $break, bool $preformatted = false, string $before = ''): string
    {
        $text = '';
        $broke = false;
        foreach ($this->opened($children) as $child) {
            if (is_string($child)) {
                $child = html_entity_decode($child, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($this->inLink) {
                    // A link's text holds none on the page. Elsewhere than in
                    // a WordPress post, one with a "]" is no link.
                    $child = $this->wordpress ? strtr($child, '[]', '()') : strtr($child, '[', '(');
                } elseif ($this->marks) {
                    $child = strtr($child, array_flip(self::HELD_BRACKETS));
                }
                if (!$preformatted && !$this->newLines) {
                    $text .= preg_replace('/[ \t\n\r\f]+/', ' ', $child) ?? $child;
                    continue;
                }
                $child = preg_replace('/[ \t\f]+/', ' ', str_replace(["\r\n", "\r"], "\n", $child)) ?? $child;
                // A new line right after a <br> makes no second break.
                if ($broke && !$preformatted) {
                    $child = preg_replace('/\A ?\n/', '', $child) ?? $child;
                }
                $broke = false;
                $text .= str_replace("\n", $break, $child);
                continue;
            }
            $name = $this->nodes[$child][self::NAME];
            $broke = $name === 'br';
            // A WordPress post keeps its links and pictures in preformatted
            // text that is one line, as in a list item.
            $marked = !$preformatted || $this->wordpress;
            if ($name === 'br') {
                $text .= $break;
            } elseif ($name === 'a' && $this->marks && $marked && !$this->inLink) {
                $text .= $this->link($child, $break);
            } elseif ($name === 'img' && $this->marks && $marked) {
                if (!$this->textOnly) {
                    $text .= $this->image($child);
                }
            } elseif ($this->isPlayer($child) && $marked) {
                if (!$this->textOnly) {
                    $player = $this->player($child);
                    $text .= $player === '' ? '' : ' ' . $player . ' ';
                }
            } elseif (isset(self::MARKS[$name]) && !$preformatted && !$this->textOnly && $this->closed($child)) {
                $text .= $this->marked($child, self::MARKS[$name], $break, $before . substr($text, -3));
            } elseif (!isset(self::HIDDEN[$name])) {
                $block = isset(self::BLOCK[$name]);
                $inner = $this->text($this->nodes[$child][self::CHILDREN], $break, $preformatted || $name === 'pre', $block ? '' : substr($before . substr($text, -3), -3));
                $text .= $block ? ' ' . $inner . ' ' : $inner;
            }
        }
        return $text;
    }

    /** The text of a bold, italic, or code element with its marks, where the renderer reads them so. $before is the text before it. */
    private function marked(int $id, string $kind, string $break, string $before): string
    {
        $children = $this->nodes[$id][self::CHILDREN];
        if ($kind === 'code') {
            if (!$this->holds($id, ['a', 'img'])) {
                $code = trim(preg_replace('/[ \t\n\r\f]+/', ' ', $this->preformattedText($children)) ?? '');
                $mark = self::mark($kind, $code, false, '');
                if ($mark !== '') {
                    return $mark . $code . $mark;
                }
            }
            return $this->text($children, $break);
        }
        $lost = $this->lost;
        $this->inBold += $kind === 'bold' ? 1 : 0;
        $this->inItalics += $kind === 'italic' ? 1 : 0;
        $inner = $this->text($children, $break);
        $this->inBold -= $kind === 'bold' ? 1 : 0;
        $this->inItalics -= $kind === 'italic' ? 1 : 0;
        // Bold in bold, and italics in italics, have their marks already.
        if (($kind === 'bold' ? $this->inBold : $this->inItalics) > 0) {
            return $inner;
        }
        // Only the ends are looked at: a pattern over all the text so far, or
        // over a long element, takes long or gives up.
        $last = substr(strtr(substr($before, -3), self::HELD_MARKS), -1);
        $follows = in_array($last, ['*', '_'], true) && $inner !== '' && self::spaceAt($inner, 0) === 0 ? $last : '';
        $mark = self::mark($kind, str_replace($break, "\n", $inner), $this->inBold > 0, $follows);
        if ($mark === '' && $kind === 'italic' && $this->holds($id, ['em', 'i'])) {
            // None can stand around all of it, so those in it keep theirs.
            $this->lost = $lost;
            return $this->text($children, $break);
        }
        if ($mark === '') {
            return $inner;
        }
        return self::marks($inner, ...self::HELD[$mark]);
    }

    /** Whether element $id holds an element named in $names, at any depth. @param list<string> $names */
    private function holds(int $id, array $names): bool
    {
        foreach ($this->nodes[$id][self::CHILDREN] as $child) {
            if (is_int($child) && (in_array($this->nodes[$child][self::NAME], $names, true) || $this->holds($child, $names))) {
                return true;
            }
        }
        return false;
    }

    /** A link as Markdown (markdownLink()), or the text and images in it where Markdown cannot hold it. */
    private function link(int $id, string $break): string
    {
        $children = $this->nodes[$id][self::CHILDREN];
        $href = $this->withScheme($this->attribute($id, 'href'));
        $title = $this->attribute($id, 'title');
        $this->inLink = true;
        $text = self::settled(self::oneLine($this->text($children, ' ')));
        $this->textOnly = true;
        $plain = self::oneLine($this->text($children, ' '));
        $this->textOnly = false;
        $this->inLink = false;
        $link = self::markdownLink($text, $plain, $href, $title);
        return $link === null ? $this->text($children, $break) : self::HELD_LINK . $link;
    }

    /** An image as Markdown (markdownImage()). */
    private function image(int $id): string
    {
        $src = $this->attribute($id, 'src');
        $alt = $this->attribute($id, 'alt');
        if ($this->wordpress) {
            // A page that loads a picture late names it in data-src, and
            // holds only a stand-in in src.
            $src = $this->attribute($id, 'data-src') ?: $this->attribute($id, 'data-lazy-src') ?: $src;
            $src = $this->withScheme($src);
            $alt = strtr($alt !== '' ? $alt : 'Image', '[]', '()');
        }
        $image = self::markdownImage($src, $alt, $this->attribute($id, 'title'));
        if ($image === '' && $this->wordpress && trim($src) !== '') {
            $this->lost++;
        }
        return $image;
    }

    /** The text of $children on one line, or '' when it has none, in bold with $bold. @param list<int|string> $children */
    private function line(array $children, bool $bold = false): string
    {
        $line = trim(preg_replace('/[ \t\n\r\f]+/', ' ', $this->text($children, ' ')) ?? '');
        return self::blank($line) ? '' : self::settled($bold ? self::marks($line, ...self::HELD['**']) : $line);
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
        // A hard space at the start of the text would count as the marker's
        // own on the page, and the lists under the item would not nest.
        while (str_starts_with($text, "\u{00A0}")) {
            $text = ltrim(substr($text, 2));
        }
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

    /** The value of attribute $name in a tag's $attributes, decoded, or ''. One without quotes ends at a space, as a browser reads it. */
    private static function attributeIn(string $attributes, string $name): string
    {
        preg_match_all('#([^\s"\'<>/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'<>][^\s<>]*+)))?#', $attributes, $matches, PREG_SET_ORDER);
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
