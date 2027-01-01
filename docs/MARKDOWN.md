# Markdown reference

Stream posts, Pages, and the Profile's About text are written in Markdown. This page lists the rules Bonumark Stream applies when it turns that Markdown into HTML: on public pages, in RSS feeds, in ActivityPub posts, and in the API's `html` field. Anything this page does not list is shown as typed.

- [Blocks](#blocks): [paragraphs](#paragraphs), [headings](#headings), [emphasis](#emphasis), [code](#code), [blockquotes](#blockquotes), [lists](#lists), [horizontal rules](#horizontal-rules), [tables](#tables)
- [Links and images](#links-and-images): [links](#links), [bare addresses](#bare-addresses), [images](#images), [addresses](#addresses)
- [HTML and special characters](#html-and-special-characters)
- [Not supported](#not-supported)

## Blocks

Blank lines separate blocks. Bonumark reads each block from its first line and checks, in this order, for a code fence, a heading, a horizontal rule, a table, a blockquote, and a list item. Any other line starts a paragraph.

### Paragraphs

- Lines next to each other form one paragraph: Bonumark joins them with a space. A blank line starts a new paragraph.
- A line that ends in two or more spaces ends in a line break: the next line starts on a new line of the same paragraph. The editor writes a line break typed in the Visual pane this way, and two after each other as the end of the paragraph. Only regular spaces count: one space, a tab, a non-breaking space (typed, or written as `&nbsp;`, `&#160;`, or `&#xA0;`), or a backslash at the end of a line makes no break, and the backslash is shown. The last line of a paragraph has no break.
- A heading, a list item, and a table cell are one line each. In the Visual pane, Shift+Enter ends a heading or a list item, as Enter does. Where a line break falls inside code, a link's label, an image's alt text, or a title, it shows as a space.
- A paragraph ends where the next line starts a heading, a code fence, a blockquote, a list item, or a table, even without a blank line. A line that starts with three backticks after any indentation ends it too, even when it is not a fence: `a` above a line of four backticks makes two paragraphs.
- A line of `---` directly under a paragraph line joins the paragraph as text. Leave a blank line above a horizontal rule.
- A line that starts with a number, a full stop, and a space is a list item, even under a paragraph line: `2026. was a good year` becomes a numbered list that starts at 2026. A line that starts with `-`, `*`, or `+` and a space is a list item too.

### Headings

```markdown
## A level-2 heading
```

- One to six `#` characters at the very start of a line, then a space or a tab, then the text, make a heading of that level.
- `#tag`, with no space after the `#`, is shown as text, and so are a heading with spaces before its `#` and a line of seven or more `#` characters.
- `#` characters at the end of the line are part of the heading's text.
- A heading can hold emphasis, code, and links.
- Each heading gets an `id`, so a link can point at it: `[See above](#a-level-2-heading)`. The id is the heading's text as typed, lowercased, with each run of characters other than A–Z, a–z, and 0–9 turned into one `-`, and no `-` at either end; it is `section` when nothing is left. `## Café & Crème` gets the id `caf-cr-me`. A link counts as its label alone, without its address and title: `## See [the guide](https://example.com/guide) below` gets the id `see-the-guide-below`. In the id, an HTML tag counts as a space, though the heading shows it as typed: `## Foo<br>Bar` gets the id `foo-bar`. A `<` that is not followed by a space or a tab starts such a tag, even where none is meant, and the tag runs to its `>`, or to the end of the heading: `## Sizes 5<10` gets the id `sizes-5`, and `## Sizes 5 < 10` gets `sizes-5-10`. Two headings with the same text get the same id.
- Earlier versions put a link's address and title in the id, and joined the words on the two sides of a tag: `## Foo<br>Bar` got the id `foobar`. A heading whose id changed so keeps its earlier id as a second anchor, an empty element at its start that shows nothing, so a link to `#foobar` still lands on the heading. Where the new id is the id of another heading in the same post, Page, or About text, the heading keeps its earlier id alone, so a link to that other heading still lands on it.

A Stream post or a Page that starts with a level-1 heading (`# Title`) is published without that heading: the public page, the RSS feed, and ActivityPub leave it out. Blank lines before it do not change that. Spaces or a tab before its `#` do: that line is text, as it is anywhere else, so `  # Title` is published as `# Title`, and a Page without a title of its own does not take it as its title. A first line of `#` with no text after it takes its text from the next line with text, even after blank lines: `#` on one line and `Harbor notes` on the next are left out together, as `# Harbor notes` is. A post that is only `#` shows the `#`. The API's `html` field keeps the heading, and the Profile's About text keeps a level-1 heading at its start.

### Emphasis

| You type | You get |
| --- | --- |
| `**bold**` or `__bold__` | **bold** |
| `*italic*` or `_italic_` | *italic* |
| `***bold italic***` | ***bold italic*** |

- Emphasis works in paragraphs, headings, list items, table cells, and link labels. It can run over the lines of one paragraph, but not from one list item or table cell into the next.
- An underscore inside a word, with a letter or a digit of any script on both sides, is text: `max_input_vars`, `@john_doe`, and `#my_long_tag` show as typed, and so does a run of them, as in `a__b`. It can stand in bold or italic text: `_a_b_` shows "a_b" in italics. To make a part of a word italic or bold, use asterisks: in `un*believ*able`, "believ" is shown in italics. Earlier versions read a pair of underscores inside words as italics too.
- Any other pair counts wherever it is, inside words and around spaces: in `2 * 3 * 4`, " 3 " is shown in italics. Put such text in backticks to show it as typed.
- Code, a link, or an image beside an underscore is no letter: in `[a link](https://example.com)_word_`, "word" is shown in italics.
- A `*` or `_` without a partner is shown as typed.
- Emphasis never applies inside code, link addresses, or bare addresses.
- A backslash does not escape: `\*` shows the backslash, and the `*` still pairs up.

### Code

Text between single backticks, such as `` `bms_markdown_to_html()` ``, is shown in a code font exactly as typed: no Markdown applies inside it. A non-breaking space, a reference such as `&nbsp;`, and HTML inside it stay as typed too, even the imported HTML that is tidied elsewhere (see [HTML and special characters](#html-and-special-characters)). A code span cannot hold a backtick, because double backticks are not supported.

A code block:

````markdown
```php
echo 'Hello';
```
````

- A code block starts with a line of three backticks and ends at the next line of three backticks. The fence lines may be indented.
- A language name may follow the opening backticks directly, written with letters, digits, `-`, and `_`. It is added to the block as `class="language-php"`.
- Every line inside is kept as typed, indentation included, and no Markdown applies. Non-breaking spaces, references such as `&nbsp;`, and HTML stay as typed too, as in a code span.
- A block without a closing fence runs to the end of the text.
- These lines are not fences: `~~~`, four backticks, a space before the language name (```` ``` php ````), and a language name with other characters (```` ```c++ ````). Such a line is shown as text, and the line of three backticks meant to close the block opens a new block instead.
- Indenting lines does not make a code block: indented lines are ordinary text.

### Blockquotes

```markdown
> A quoted paragraph.
>
> > A quote inside the quote.
```

- A line that starts with `>` is quoted. A space or a tab right after the `>` is dropped. Lines next to each other that start with `>` make one quote.
- Inside a quote, every rule on this page applies: paragraphs, headings, lists, code, tables, and quotes inside quotes. A level-1 heading at the start of a quote is kept.
- A `>` with nothing after it separates two paragraphs of the same quote.
- A line without `>` ends the quote. A blank line ends it too, so two quotes with a blank line between them stay two quotes.
- Quotes nest up to 32 levels. A `>` past the 32nd is text.
- A `>` with spaces before it is shown as text.

### Lists

```markdown
- Fruit
  - Apples
  - Pears
- Vegetables

3. Third
4. Fourth
   - A note under Fourth
```

- A bulleted item is `-`, `*`, or `+`, then a space or a tab, then the item's text. A numbered item is a number and a full stop, then a space or a tab, then the text. `1)` does not make an item, and neither does a marker with no text after it.
- Each item is one line. Any other line under an item ends the list, so a second line of text becomes a paragraph after the list. A blank line ends the list too, so a blank line between items makes two lists.
- An item can hold emphasis, code, links, and images.

**Nesting.** An item nests under the item above it when its marker starts at or past the column where that item's text starts: two spaces in under `- `, three under `1. `, and four under `10. `. More spaces nest it under that same item. An item with fewer spaces goes back to the nearest item above whose text column it reaches, or to the outermost list. A tab moves to the next multiple of four columns.

**Mixing.** Bulleted and numbered lists mix at any depth. Under an item, an item of the other kind starts a new list nested there. In the outermost list, an item of the other kind ends the list and starts a new one.

**Numbers.** A numbered list starts at its first item's number: a list that starts with `3.` counts 3, 4, 5. The numbers of the later items are ignored, so `1.`, `1.`, `1.` counts 1, 2, 3. Leading zeros are dropped, so `007.` starts at 7. A nested numbered list starts at its own first number, and so does a list after a blank line: `1.`, a blank line, then `2.` shows 1 and 2.

### Horizontal rules

- A line of three or more `-`, `*`, or `_` characters, in any mix and with nothing else on the line, makes a horizontal rule. Spaces may come before and after them, but not between them: `- - -` is a list item.
- Directly under a paragraph line, `---` joins the paragraph as text. Leave a blank line above it.

### Tables

```markdown
| Fruit  | Notes              |
| ------ | ------------------ |
| Apples | Crisp              |
| Pears  | **Soft** when ripe |
```

- A table starts with a header line that holds a `|`, directly followed by a separator line: groups of three or more `-`, with a `|` between groups. The separator line needs at least two groups, but the header line alone sets the columns: `| Notes |` above `| --- | --- |` makes a table of one column. The `|` at the start and end of each line is optional.
- Rows follow, one per line, up to a blank line or a line without a `|`.
- Each row gets as many cells as the header has: missing cells are left empty, and extra cells are dropped.
- The tables of one text are given up to 5,000 of those empty cells. A table that would bring the text past them is shown as its text.
- Cells hold emphasis, code, links, and images. A `|` always separates cells, even inside backticks.
- Colons in the separator line (`:---`, `:---:`, `---:`) are allowed, but they do not change the alignment.
- A table can start directly under a paragraph line.

## Links and images

### Links

```markdown
[Example](https://example.com/ "A tooltip")
```

- A link is the label in square brackets, then the address in parentheses, with an optional title in double quotes after a space. The title becomes the link's tooltip.
- The label can hold emphasis, code, and an image, but no square brackets: `[a [b] c](/x)` stays text. Brackets around a link show as typed: `[[note](/x)]` shows the link "note" in square brackets.
- The address cannot hold a space: write it as `%20`, or put the address in angle brackets. It can hold parentheses in pairs, nested up to 32 deep: `[Foo](https://example.com/Foo_(bar))` links `https://example.com/Foo_(bar)`. Where a `(` is left open, the address ends at the first `)`: write a parenthesis without its pair as `%28` or `%29`.
- An address in angle brackets, as in `[Draft](<https://example.com/my draft.html>)`, can hold spaces and parentheses, in pairs or not, but not `<` or `>`. It is on one line: a link or an image whose address in angle brackets runs on to the next line, or holds a line break, stays text. The brackets are not part of the address, and neither are spaces at its start and end. Each space inside it is written as `%20`, and each tab as `%09`: that link points at `https://example.com/my%20draft.html`.
- A link to a file on the site whose address ends in `.mp3`, `.m4a`, `.wav`, or `.ogg` becomes an audio player, and one that ends in `.mp4`, `.webm`, or `.mov` becomes a video player, in any letter case and with or without a query string. The player takes the place of the label and the title. A file is on the site when its address is relative, such as `/media/talk.mp3`, or a full address on the site's own host and port, such as `https://example.com/media/talk.mp3` for a site at `https://example.com`. Whether the address says `http://` or `https://` makes no difference: a site at an `https://` address plays its files stored with an `http://` one from their `https://` address. A link to an audio or video file anywhere else stays a link, with its label and title, because pages play audio and video only from their own site.

### Bare addresses

- Text that starts with `http://` or `https://`, in any letter case, becomes a link to itself. Other text, such as `www.example.com` or an email address, stays text: link an email address with `[label](mailto:name@example.com)`.
- The address runs to the next space, quotation mark (`"`), or angle bracket (`<` or `>`): `<https://example.com/>` links `https://example.com/`, and the brackets show as typed. A `.`, `,`, `;`, `:`, `!`, `?`, `)`, or `]` at its end is left out of it, unless that `)` or `]` closes one opened inside the address: `(see https://example.com/a_(b))` links `https://example.com/a_(b)`.
- An address ends before the asterisks or underscores that close bold or italics opened before it: `**see https://example.com/a**, then` shows "see https://example.com/a" in bold, with `https://example.com/a` as the link. What follows those marks is text, also without a space, as in `**https://example.com/a**です`. Without such an opening an address keeps its own marks: `*see* https://example.com/*` links `https://example.com/*`. One `*` or `**` between parts of an address belongs to it in bold and italics too, as in `*https://web.archive.org/web/*/example.com*`, and so do marks at its end beyond those that close, or where the next marks after it close: `**https://example.com/***` and `*see https://example.com/* now*` link `https://example.com/*`. A mark before a space, or one that belongs to the word before it, opens nothing around an address: in `Rated 5* at https://example.com/*` and `@anna_ at https://example.com/anna_` the addresses keep theirs.
- An address right after a letter from A to Z, a digit from 0 to 9, or `_` stays text, as in `seehttps://example.com`. After a letter of another script or one with an accent it is a link: `東京https://example.com` links `https://example.com`.
- An address inside code is not linked.

### Images

```markdown
![A harbor at dusk](/media/2026/01/harbor.jpg "Evening")
```

- An image is `!`, then the alt text in square brackets, then the address in parentheses, with an optional title in double quotes after a space. The alt text can be empty, but cannot hold `]`. An address without spaces can hold parentheses in pairs, as a link's can: `![Chart](/media/chart_(2024).png)`. Otherwise the address ends at the first `)`. Such an address can hold spaces, unlike a link's, and each space is written as `%20`, as in angle brackets: `![A harbor](/media/2026/01/harbor at dusk.jpg)` shows the image at `/media/2026/01/harbor%20at%20dusk.jpg`. An address in angle brackets can hold spaces and parentheses, as a link's can, and each space is written as `%20`: `![A harbor](</media/2026/01/harbor at dusk.jpg>)` shows the image at `/media/2026/01/harbor%20at%20dusk.jpg`.
- When the image's address is the `/media/` address of a file in the site's media library, or its file name is the name the library keeps that file under, or the name that file was uploaded with, the image shows that file, wherever its address points. A file the Remote API stored is the exception: only its `/media/` address and the name the library keeps it under find it, never the name it was uploaded with, so a file sent through the API never takes the place of one of yours. A file the Remote API stored before v0.8.8, or restored by an import, does not record that, and its upload name finds it as before. A name matches only whole: a file whose name merely starts with it is not shown. When several files match, the image shows the file at its address's `/media/` path or in the year and month folders its address names, and otherwise the newest. A `%20` in the address counts as a space there, and each space in the file's own address is written as `%20`: `![Old](/media/2019/03/old%20harbor.png)` shows the library file `old harbor.png` at `/media/2019/03/old%20harbor.png`.
- In the About text of a Commenter's profile, in content sent through the Remote API, and in a post the Remote API created, whose front matter holds `remote_api: "1"`, only a file's `/media/` address and the name the library keeps it under find it; the name it was uploaded with does not. The Remote API refuses content with an image that names a library file any other way.
- Otherwise, an image whose address is refused (see [Addresses](#addresses)) is left out. A refused address whose path holds `/media/`, such as `//example.com/media/2026/01/harbor.jpg`, shows the site's file at that path only when the file exists.
- An `<img>` tag in the text becomes an image too. Its attributes are read alike in double and in single quotes: `<img src='/media/2026/01/harbor.jpg' alt='A harbor'>` shows the same image as `<img src="/media/2026/01/harbor.jpg" alt="A harbor">`. A value without quotes counts as empty, so `<img src=/media/2026/01/harbor.jpg>` has no address and is removed. Each attribute is read where its name first appears as a word followed by `=`, even inside a longer name or another attribute's value: in `<img data-src="/a.jpg" src="/b.jpg">`, `src` is `/a.jpg`, and a `data-title` before `title` is read as the title. Its address comes from `src`, or else from `data-src`, `data-lazy-src`, `data-original`, `data-full-url`, `data-large-file`, or the first entry of `srcset`. Its `alt` and `title` are kept, and a missing or empty `alt` becomes "Imported image". An `<img>` tag without an address is removed. Written in place of a link's or an image's address, an `<img>` tag is that address, in angle brackets, whatever it starts with: a link or an image whose address is written `<img/logo.png>` points at `img/logo.png`.
- To make an image a link, put it in a link's label: `[![A harbor at dusk](/media/2026/01/harbor.jpg)](https://example.com/)`.

### Addresses

Links and images accept these addresses:

- `http:`, `https:`, `mailto:`, and `tel:` addresses, in any letter case;
- addresses on the site that start with `/`, such as `/about/`;
- relative addresses that start with A–Z, a–z, or 0–9 and hold only those characters and `.`, `_`, `~`, `/`, `?`, `#`, `=`, `&`, `%`, `+`, and `-`, such as `media/2026/01/harbor.jpg`;
- a `#` followed by A–Z, a–z, 0–9, `_`, `-`, `:`, or `.`, such as `#a-level-2-heading`.

A backslash in an address counts as `/`, and in an address in angle brackets or an image's address in parentheses, each space counts as `%20` and each tab as `%09`. Every other address is refused: a link to a refused address keeps its label but points at `#`, and an image with one is left out, unless it names a file of the media library (see [Images](#images)). Refused addresses include other schemes, such as `javascript:`, `data:`, and `ftp:`; addresses that start with `//`; and addresses without a scheme whose path starts with `./` or has a `..` part, also when it is written as `%2e%2e`.

## HTML and special characters

- Text is shown as typed: `<`, `>`, and `&` are escaped, so an HTML tag appears as text. This holds for alt text and titles too: `![Q&A](/media/qa.png "Q&A <draft>")` shows `Q&A` and `Q&A <draft>`. The exceptions are `<img>` tags (see [Images](#images)) and the imported HTML tidied below.
- Character references such as `&amp;`, `&copy;`, and `&#8212;` are shown as typed, in the alt text and titles of Markdown images and links too: type the character itself. The exception is the non-breaking space outside code: the character itself, `&nbsp;`, `&#160;`, and `&#xA0;` all become ordinary spaces. In an `<img>` tag, references in the attributes become their characters, as in HTML: `<img src="/a.png" alt="&copy; 2026">` has the alt text `© 2026`.
- Quotation marks, apostrophes, and dashes are shown as typed. Nothing becomes a curly quote or a dash.
- An HTML comment is shown as text.
- Before the Markdown is read, imported HTML outside code is tidied: `<noscript>` elements and WordPress image comments (`<!-- wp:image -->`) are removed, a `<picture>` element becomes its image, and a `<figure>` element that holds images becomes just those images, without its caption. Code inside such an element goes with it. A `<picture>` element that holds no image is removed with everything in it, and a `<figure>` element that holds none loses only its own tags.

## Not supported

- Strikethrough (`~~text~~`), reference links (`[label][1]`), footnotes (`[^1]`), and task-list boxes (`- [ ]`): shown as typed.
- Headings underlined with `===` or `---`: the underline joins the paragraph as text.
- Backslash escapes: the backslash is shown, and the character after it keeps its meaning.
- A backslash at the end of a line as a line break: end the line with two spaces instead.
- Indented code blocks: use a fence.
