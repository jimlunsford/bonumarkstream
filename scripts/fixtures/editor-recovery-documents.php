<?php
/**
 * Documents for the Editor Recovery tests (Work 59E, M17).
 *
 * edr_corpus() gives named post bodies that cover every kind of damage
 * v0.8.7's editor did on a save, and links v0.8.7 pointed at #.
 * edr_corpus_v085() gives those the editor of v0.5.0 to v0.8.5 rewrote
 * otherwise. edr_generate() gives seeded documents built from the same
 * pieces in random order and nesting, for the differential test.
 * edr_media_code() is PHP code for bts_run() that gives an install the media
 * files and records these documents refer to, the same in every install.
 *
 * $base is the address of the site the documents are written for, such as
 * http://127.0.0.1:8123; documents refer to its media by full address too.
 */
declare(strict_types=1);

/** The media files and records every install gets: public path => [file name in the library, original file name, or null for no record]. */
function edr_media(): array
{
    return [
        'media/2025/01/photo.jpg' => ['photo.jpg', 'My Photo.JPG'],
        'media/2025/02/sunset-beach.png' => ['sunset-beach.png', 'Sunset Beach.png'],
        'media/2024/12/old-name.jpg' => [null, null],
        'media/song.mp3' => ['song.mp3', 'song.mp3'],
        // A record whose file is gone.
        'media/2025/03/gone.jpg' => ['gone.jpg', 'gone.jpg', 'missing'],
    ];
}

/** PHP code for bts_run(): writes edr_media() into the install it runs in. $arguments['media'] holds edr_media(). */
function edr_media_code(): string
{
    return <<<'PHP'
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        foreach ($arguments['media'] as $path => $record) {
            if (($record[2] ?? '') !== 'missing') {
                @mkdir(dirname(__DIR__ . '/' . $path), 0700, true);
                file_put_contents(__DIR__ . '/' . $path, $png);
            }
            if ($record[0] === null) {
                continue;
            }
            $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, 1, '', '', '2025-01-05 09:00:00', '2025-01-05 09:00:00')")
                ->execute([$record[0], $record[1], $path, str_ends_with($path, '.mp3') ? 'audio/mpeg' : 'image/png', strlen($png)]);
        }
        bts_out(true);
        PHP;
}

/**
 * The corpus: name => post body, as v0.8.7 stored bodies (a line break
 * before and after). Each covers one kind of damage or one case the
 * conversion reads in a special way.
 */
function edr_corpus(string $base): array
{
    $documents = [
        // The damage the brief names.
        'nested-list' => "Intro line.\n\n- One\n  - One A\n  - One B\n- Two\n    - Two A, deeper\n\nAfter the list.",
        'ordered-start' => "Steps:\n\n3. Third\n4. Fourth\n7. Seventh",
        'link-title' => 'See [the docs](https://example.com/docs "Read the docs") for more.',
        'image-title' => '![A photo](/media/2025/01/photo.jpg "Photo title")',
        'code-language' => "```php\n<?php echo 'hi'; ?>\n```",
        'hard-wrap' => "This is a paragraph\nwritten with hard\nline breaks.",
        'list-links' => "- Read [one](https://example.com/one) first\n- Then *two* and `three`",
        'strong-underscore' => 'This is __important__ and _subtle_.',
        'image-alt' => '![](/media/2025/01/photo.jpg)',
        'linked-image' => '[![Logo](/media/2025/01/photo.jpg)](https://example.com/)',
        // Links v0.8.7 pointed at #, alone and beside other damage.
        'hash-links' => 'Write to [me](mailto:owner@example.test) or see [notes](notes.html) and [up](../up/).',
        'hash-and-title' => "- Email [the owner](mailto:owner@example.test \"Mail\")\n  - and a nested item",
        // Two rewritten blocks in one post, for a block the owner also edited.
        'nested-and-title' => "Intro line.\n\n- One\n  - One A\n  - One B\n  - One C\n- Two\n\nSee [the docs](https://example.com/docs \"Read the docs\") for more.",
        // A block v0.8.7 removed: an imported figure whose image has no usable address.
        'figure-dropped' => "Before the figure.\n\n<figure><img src=\"data:image/png;base64,AAAA\" alt=\"Inline\"><figcaption>Gone</figcaption></figure>\n\nAfter the figure.",
        // Two different lists v0.8.7 made the same, for a block that lines up with either.
        'two-same-lists' => "- One\n  - One A\n\nText.\n\n* One\n  * One A",
        // A list above three paragraphs, for a block the owner moved below them.
        'list-above-paragraphs' => "- One\n  - One A\n\nFirst paragraph.\n\nSecond paragraph.\n\nThird paragraph.",
        // Other changes the conversion made.
        'code-indent' => "```\n    indented code\n\tand a tab\n```",
        'table' => "| Name | Value |\n|:---|---:|\n| a | 1 |\n| b |",
        'blockquote' => "> Quoted line one\n> line two\n>\n> - quoted list",
        'autolink' => 'Visit https://example.com/path.',
        'html-image' => '<img src="/media/2025/01/photo.jpg" alt="Raw HTML image">',
        'emphasis-leak' => "Some _emphasis then [a link](https://example.com/x_y) here.\n\nNext paragraph.\n\n- and a list",
        'emphasis-stray' => 'A [link](https://example.com/a_b) with snake_case text.',
        'entities' => 'Tom &amp; Jerry &lt;3 and a&nbsp;b, 5 > 3 & 2 < 4',
        'escaped' => 'Not \\*emphasis\\* and a\\_b.',
        'hr' => "Above\n\n***\n\nBelow",
        'headings' => "## Title with *emphasis* ##\n\n####### seven",
        'audio-video' => '[Listen](/media/song.mp3) and [watch](https://example.com/clip.mp4)',
        'code-dollar' => "Use `\$&` and `\$'` in replacements.",
        'nbsp' => "a\u{A0}b and c\u{A0}\u{A0}d",
        'unicode' => "Café naïve 日本語 🙂 — “quotes”",
        'figure' => '<figure class="wp-block-image"><img src="/media/2025/01/photo.jpg" alt="Fig"/><figcaption>Caption</figcaption></figure>',
        'ampersand-url' => '[Search](https://example.com/?a=1&b=2)',
        'line-break' => "Line one  \nLine two",
        'bullets' => "* one\n+ two",
        'hashtag' => '#hashtag at the start',
        'missing-image' => '![Gone](/media/2025/03/gone.jpg)',
        'external-image' => '![Ext](https://cdn.example.com/x.png)',
        'old-upload' => '![Old](https://old.example.com/wp-content/uploads/2019/05/sunset-beach.png)',
        'relative-image' => '![Rel](photo.jpg)',
        'site-image' => '![Site](' . $base . '/media/2025/01/photo.jpg)',
        'unclosed-fence' => "Before\n\n```js\nlet a = 1;\n\nlet b = 2;",
        'tight-blocks' => "A paragraph\n- then a list\n# then a heading\nthen text",
    ];
    $corpus = [];
    foreach ($documents as $name => $body) {
        $corpus[$name] = "\n" . $body . "\n";
    }
    return $corpus;
}

/**
 * Documents the renderer of v0.5.0 to v0.8.5 writes differently from
 * v0.8.7's, framed as edr_corpus() frames them: name => post body. Its
 * placeholder keys could be written as text, a web address ran on into the
 * inline code or image right after it, a placeholder was put back inside a
 * link's address or title or an image's alternative text, and the control
 * character v0.8.7 removes was kept. In the last, the two escape the quotes
 * in inline code differently, and the browser reads them the same.
 */
function edr_corpus_v085(string $base): array
{
    $documents = [
        'key-text' => 'Use `x` and then %%CODE0%% and %%IMAGE1%% again.',
        'url-code' => 'See https://example.com/path`code` here.',
        'url-image' => 'See https://example.com/![Alt](/media/2025/01/photo.jpg) here.',
        'link-code-address' => '[label](https://example.com/`x`)',
        'link-code-title' => '[label](https://example.com/ "`t`")',
        'image-code-alt' => '![`x`](/media/2025/01/photo.jpg)',
        'raw-image-code' => '<img src="/media/2025/01/photo.jpg" alt="`x`">',
        'image-in-link-address' => '[x](https://example.com/![i](' . $base . '/media/2025/01/photo.jpg))',
        'control-character' => "A \u{1A} control character.",
        // A block either renderer rewrites the same way beside one only the earlier one does.
        'nested-and-url-code' => "- One\n  - One A\n\nSee https://example.com/path`code` here.",
        'code-quotes' => 'Use `a = "b"` and `it\'s`.',
    ];
    $corpus = [];
    foreach ($documents as $name => $body) {
        $corpus[$name] = "\n" . $body . "\n";
    }
    return $corpus;
}

/** A seeded random number in [$min, $max]. */
function edr_rand(int $min, int $max): int
{
    return mt_rand($min, $max);
}

function edr_pick(array $items): mixed
{
    return $items[edr_rand(0, count($items) - 1)];
}

/** A word of text, sometimes with characters the conversion reads. */
function edr_word(): string
{
    if (edr_rand(0, 3) > 0) {
        return edr_pick(['alpha', 'beta', 'Gamma', 'delta', 'echo', 'fox', 'golf', 'hotel', 'india', 'juliet', 'kilo', 'lima', 'the', 'and', 'of', 'to']);
    }
    return edr_pick([
        'café', 'naïve', '日本語', '🙂', 'snake_case', 'a*b', '2*3', 'x_y_z', 'end.', 'comma,', '(paren)', '"quoted"', "it's",
        'a&b', '&amp;', '&lt;tag&gt;', '<b>', '</em>', '<em>', '&nbsp;', "\u{A0}", "a\u{A0}b", '\\*', '\\_', '$&', "$'", '$$', '$`',
        '%%CODE0%%', '%%CODE1%%', '#hash', '|pipe|', '100%', 'x<y', 'y>x', '1.', '*', '_', '__', '**', '`', '[', ']', '(', ')',
        '![', '](', '&copy;', '&#160;', '&#xA0;', '<br>', '<span>x</span>', "\t", "\u{2028}", "\u{3000}", "\u{FEFF}", '~', '^', '\\',
    ]);
}

/** An address for a link. */
function edr_link_address(string $base): string
{
    return edr_pick([
        'https://example.com/', 'https://example.com/a_b_c', 'https://example.com/path?x=1&y=2', 'http://example.com/*star*',
        'mailto:owner@example.test', 'tel:+15550100', 'page.html', './x', '../x', '/about/', '#top', '//host.example/x',
        'ftp://example.com/f', 'javascript:alert(1)', '/media/song.mp3', 'https://example.com/v.mp4', 'https://example.com/x_(y)',
        $base . '/media/2025/01/photo.jpg', 'https://example.com/a*b*c', 'https://example.com/__x__', 'HTTPS://EXAMPLE.COM/UP',
        'https://example.com/%7Euser', '/media/2025/02/sunset-beach.png', 'https://example.com/a_b?c=d_e',
    ]);
}

/** An address for an image. */
function edr_image_address(string $base): string
{
    return edr_pick([
        '/media/2025/01/photo.jpg', 'media/2025/01/photo.jpg', $base . '/media/2025/01/photo.jpg', 'https://cdn.example.com/x.png',
        'https://old.example.com/wp-content/uploads/2019/05/sunset-beach.png', 'photo.jpg', '/media/2025/03/gone.jpg',
        '/media/missing.jpg', 'https://example.com/a_b.jpg', '../x.png', '#', 'data:image/png;base64,xx',
        '/media/2025/01/photo.jpg?x=1&y=2', '/media/2024/12/old-name.jpg', '/media/2024/12/Old%20Name.jpg', 'https://example.com/*a*.png',
    ]);
}

function edr_title(): string
{
    return edr_pick(['Title', 'with_underscore_title', 'with *star* title', 'Tom & Jerry', '', 'x_y', 'Mail']);
}

/** One piece of inline text. */
function edr_inline_piece(string $base, int $depth = 0): string
{
    $kind = edr_rand(0, 19);
    $words = static function (int $min, int $max): string {
        $out = [];
        for ($i = edr_rand($min, $max); $i > 0; $i--) {
            $out[] = edr_word();
        }
        return implode(' ', $out);
    };
    switch ($kind) {
        case 0:
            return edr_pick(['*', '_', '**', '__', '***']) . $words(1, 3) . edr_pick(['*', '_', '**', '__', '***', '']);
        case 1:
            return '`' . edr_pick(['x', 'a_b', '*star*', '$&', "$'", '$`', '$$', '<b>', '&amp;', '%%CODE0%%', 'x | y', '[l](u)', '__init__', 'a`']) . '`';
        case 2:
        case 3:
            $label = $depth < 1 && edr_rand(0, 4) === 0 ? edr_inline_piece($base, $depth + 1) : $words(1, 3);
            $title = edr_rand(0, 2) === 0 ? ' "' . edr_title() . '"' : '';
            return '[' . $label . '](' . edr_link_address($base) . $title . ')';
        case 4:
        case 5:
            $alt = edr_pick(['', 'Alt', 'alt_with_underscores', 'A *star*', 'Tom & Jerry', 'x [y', 'Photo', '"q"']);
            $src = edr_image_address($base);
            $title = edr_rand(0, 3) === 0 ? ' "' . edr_title() . '"' : '';
            $image = edr_rand(0, 6) === 0 ? '![' . $alt . '](<' . $src . '>' . $title . ')' : '![' . $alt . '](' . $src . $title . ')';
            return edr_rand(0, 4) === 0 ? '[' . $image . '](' . edr_link_address($base) . ')' : $image;
        case 6:
            $src = edr_image_address($base);
            return edr_pick([
                '<img src="' . $src . '" alt="' . edr_pick(['Raw', '', 'a &amp; b', 'x_y']) . '">',
                "<img src='" . $src . "'>",
                '<img data-src="' . $src . '" alt="">',
                '<img srcset="' . $src . ' 1x, https://example.com/b.png 2x">',
                '<img alt="No source">',
                '<img src="' . $src . '" alt="A" title="T" class="x" />',
                '<IMG SRC="' . $src . '">',
            ]);
        case 7:
            return edr_pick(['https://example.com/x', 'https://example.com/x.', 'https://example.com/x)', '(https://example.com/x)',
                'https://example.com/a_b_c', 'https://example.com/(x)', 'http://example.com/*x*', 'https://example.com/x,', 'see:https://example.com']);
        case 8:
            return edr_pick(['<b>bold</b>', '<em>x</em>', '<a href="x">raw</a>', '&amp;', '&lt;', '&gt;', '&quot;', '&#39;', '&copy;', '&nbsp;', '&#160;', '&#xA0;', 'a & b', '<br>']);
        case 9:
            return '[' . $words(1, 2) . '](' . edr_pick(['/media/song.mp3', 'https://example.com/clip.mp4', 'clip.webm', '/x.MOV', 'a.ogg?x=1']) . ')';
        default:
            return $words(1, 4);
    }
}

/** A line of inline text. */
function edr_inline_line(string $base): string
{
    $pieces = [];
    for ($i = edr_rand(1, 5); $i > 0; $i--) {
        $pieces[] = edr_inline_piece($base);
    }
    $line = implode(edr_pick([' ', ' ', ' ', '', '  ']), $pieces);
    return $line . edr_pick(['', '', '', ' ', '  ', "\t"]);
}

/** A block of Markdown, as lines. */
function edr_block(string $base, int $depth = 0): array
{
    $kind = edr_rand(0, $depth > 1 ? 6 : 13);
    switch ($kind) {
        case 0:
        case 1:
        case 2:
            $lines = [];
            for ($i = edr_rand(1, 3); $i > 0; $i--) {
                $lines[] = edr_inline_line($base);
            }
            return $lines;
        case 3:
            return [str_repeat('#', edr_rand(1, 7)) . edr_pick([' ', ' ', '', '  ']) . edr_inline_line($base) . edr_pick(['', '', ' ##'])];
        case 4:
            return [edr_pick(['---', '***', '___', '- - -', '----------', ' * * *', '_ _ _', '--'])];
        case 5:
        case 6:
            $lines = [];
            $marker = edr_pick(['-', '*', '+']);
            for ($i = edr_rand(1, 4); $i > 0; $i--) {
                $lines[] = edr_pick(['', '', '  ', '    ', "\t", ' ']) . (edr_rand(0, 4) === 0 ? edr_pick(['-', '*', '+']) : $marker) . edr_pick([' ', ' ', '  ']) . edr_inline_line($base);
            }
            return $lines;
        case 7:
            $lines = [];
            $number = edr_pick([1, 1, 2, 3, 10, 99]);
            for ($i = edr_rand(1, 4); $i > 0; $i--) {
                $lines[] = edr_pick(['', '', '  ', '   ']) . $number . edr_pick(['.', '.', '.', ')']) . ' ' . edr_inline_line($base);
                $number += edr_pick([1, 1, 0, 2]);
            }
            return $lines;
        case 8:
        case 9:
            $lines = [];
            foreach (edr_block($base, $depth + 1) as $inner) {
                $lines[] = edr_pick(['> ', '> ', '>', '>  ', '> > ']) . $inner;
            }
            if (edr_rand(0, 3) === 0) {
                $lines[] = '>';
                foreach (edr_block($base, $depth + 1) as $inner) {
                    $lines[] = '> ' . $inner;
                }
            }
            return $lines;
        case 10:
            $lines = [edr_pick(['', '', '  ']) . '```' . edr_pick(['', '', 'php', 'js', 'c++', 'shell-session', 'x_y', ' ruby'])];
            for ($i = edr_rand(1, 4); $i > 0; $i--) {
                $lines[] = edr_pick(['', '    ', "\t", '  ']) . edr_pick(['echo $x;', '<div class="a">', '&amp; &lt;', 'a_b_c', '*not em*', '', 'trailing   ', '$& $1', '``', '<?php ?>']);
            }
            if (edr_rand(0, 6) > 0) {
                $lines[] = edr_pick(['```', '```', '  ```', '``` ']);
            }
            return $lines;
        case 11:
            $cells = edr_rand(2, 3);
            $row = static function (int $count) use ($base): string {
                $parts = [];
                for ($i = 0; $i < $count; $i++) {
                    $parts[] = edr_rand(0, 5) === 0 ? '' : (edr_rand(0, 6) === 0 ? '`a|b`' : edr_inline_piece($base, 1));
                }
                $line = implode(' | ', $parts);
                return edr_rand(0, 3) === 0 ? $line : '| ' . $line . ' |';
            };
            $lines = [$row($cells)];
            $lines[] = edr_pick(['|' . str_repeat('---|', $cells), '| ' . implode(' | ', array_fill(0, $cells, edr_pick([':---', '---:', ':-:', '---']))) . ' |', implode('|', array_fill(0, $cells, '---'))]);
            for ($i = edr_rand(0, 3); $i > 0; $i--) {
                $lines[] = $row(edr_rand(1, $cells + 1));
            }
            return $lines;
        case 12:
            $src = edr_image_address($base);
            return edr_pick([
                ['<figure class="wp-block-image"><img src="' . $src . '" alt="Fig"/><figcaption>Cap</figcaption></figure>'],
                ['<!-- wp:image {"id":1} -->', '<figure class="wp-block-image size-large"><img src="' . $src . '" alt=""/></figure>', '<!-- /wp:image -->'],
                ['<picture><source srcset="x.webp"><img src="' . $src . '" alt="P"></picture>'],
                ['<figure>', '<img src="' . $src . '" alt="Two lines">', '</figure>'],
                ['<noscript><img src="' . $src . '"></noscript>'],
                ['<figure><figcaption>No image</figcaption></figure>'],
            ]);
        default:
            return [edr_inline_line($base), edr_pick(['- ', '1. ', '> ', '# ', '```', '| a | b |']) . edr_inline_line($base)];
    }
}

/**
 * $count documents from $seed: name => post body. The same seed and base
 * give the same documents.
 */
function edr_generate(int $seed, int $count, string $base): array
{
    mt_srand($seed);
    $documents = [];
    for ($n = 0; $n < $count; $n++) {
        $lines = [];
        for ($b = edr_rand(1, 8); $b > 0; $b--) {
            if ($lines !== []) {
                for ($s = edr_pick([1, 1, 1, 0, 2]); $s > 0; $s--) {
                    $lines[] = edr_pick(['', '', '', '  ', "\t"]);
                }
            }
            array_push($lines, ...edr_block($base));
        }
        $body = implode("\n", $lines);
        if (edr_rand(0, 9) === 0) {
            $body = str_replace("\n", "\r\n", $body);
        }
        $documents['g' . $seed . '-' . $n] = edr_pick(["\n", "\n", '', "\n\n"]) . $body . edr_pick(["\n", "\n", '', '  ']);
    }
    return $documents;
}
