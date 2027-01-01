(function () {
  'use strict';

  // The helpers of assets/shared.js, which the Admin loads first.
  const shared = window.BonumarkShared;

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function cleanUrl(url) {
    const value = String(url || '').trim();
    if (/^(https?:\/\/|\/|\.\/|\.\.\/|#)/i.test(value)) {
      return value;
    }
    return '#';
  }

  function readStoredJson(key, fallback) {
    try {
      const raw = window.localStorage ? window.localStorage.getItem(key) : null;
      if (!raw) { return fallback; }
      return JSON.parse(raw);
    } catch (error) {
      return fallback;
    }
  }

  function writeStoredJson(key, value) {
    try {
      if (window.localStorage) {
        window.localStorage.setItem(key, JSON.stringify(value));
      }
    } catch (error) {
      // Editor state memory is helpful, but it should never block writing.
    }
  }

  function editorGlobalStateKey() {
    return 'bonumark-editor-state:global';
  }

  // The name of the record's file, which keys the editor's browser copies.
  // The form names the record by its id; the file keeps the keys as they were.
  function editorRecordFile(form) {
    return form ? String(form.getAttribute('data-editor-file') || '') : '';
  }

  function editorPostStateKey(form) {
    const file = editorRecordFile(form);
    const type = form && form.querySelector('input[name="type"]') ? form.querySelector('input[name="type"]').value : 'new';
    const slug = form && form.querySelector('#stream_slug') ? form.querySelector('#stream_slug').value : '';
    const id = file || slug || 'new';
    return 'bonumark-editor-state:post:' + location.pathname + ':' + type + ':' + id;
  }

  function screenControlsStateKey() {
    return 'bonumark-editor-state:screen-controls';
  }

  function safeEditorMode(mode, fallback) {
    const value = String(mode || '').toLowerCase();
    return ['visual', 'markdown', 'preview'].indexOf(value) !== -1 ? value : (fallback || 'visual');
  }

  const focusableSelector = 'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"]), [contenteditable="true"]';
  let activeDialogReturnTarget = null;

  function focusableElements(container) {
    if (!container) { return []; }
    return Array.from(container.querySelectorAll(focusableSelector)).filter(function (node) {
      return !node.hidden && node.offsetParent !== null;
    });
  }

  function trapFocus(event, container, closeCallback) {
    if (event.key === 'Escape') {
      event.preventDefault();
      if (closeCallback) { closeCallback(); }
      return true;
    }
    if (event.key !== 'Tab') { return false; }
    const focusable = focusableElements(container);
    if (!focusable.length) {
      event.preventDefault();
      return true;
    }
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
      return true;
    }
    if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
      return true;
    }
    return false;
  }

  function restoreDialogReturnFocus() {
    const target = activeDialogReturnTarget;
    activeDialogReturnTarget = null;
    if (target && typeof target.focus === 'function' && document.contains(target)) {
      target.focus();
    }
  }


  function mediaTypeFromMimeOrUrl(mime, url) {
    const m = String(mime || '').toLowerCase();
    const u = String(url || '').toLowerCase().split('?')[0].split('#')[0];
    if (m.indexOf('image/') === 0 || /\.(jpe?g|png|gif|webp)$/i.test(u)) { return 'image'; }
    if (m.indexOf('audio/') === 0 || /\.(mp3|m4a|wav|ogg)$/i.test(u)) { return 'audio'; }
    if (m.indexOf('video/') === 0 || /\.(mp4|webm|mov)$/i.test(u)) { return 'video'; }
    return 'file';
  }

  // The words for a library item, as Markdown and as text: on one line, and
  // without brackets, which would end them. A backslash stays one: the page
  // shows each one it finds there.
  function cleanMediaLabel(label, fallback) {
    const base = typeof fallback === 'undefined' ? 'Media' : fallback;
    const value = String(label || base || '').replace(/[\r\n\[\]]/g, ' ').replace(/\s+/g, ' ').trim();
    return value || base || '';
  }

  // Code marks in a picture's alt text would make it code, and no picture,
  // and so would they in its title or in a link's.
  function withoutCodeMarks(label) {
    return label.replace(/`/g, "'");
  }

  // A caption on one line, without the asterisks that would end its italics.
  function markdownSafeInlineText(value) {
    return String(value || '').replace(/\*/g, '').replace(/\s+/g, ' ').trim();
  }

  function mediaMarkdown(data, overrideLabel, overrideCaption) {
    const url = cleanUrl(data.url || '#');
    const type = mediaTypeFromMimeOrUrl(data.mime, url);
    const label = cleanMediaLabel(overrideLabel || data.alt || data.label, 'Media');
    const caption = markdownSafeInlineText(overrideCaption || data.caption || '');
    let output = '';
    if (type === 'image') { output = '![' + withoutCodeMarks(label) + '](' + url + ')'; }
    else if (type === 'audio') { output = '[Audio: ' + label + '](' + url + ')'; }
    else if (type === 'video') { output = '[Video: ' + label + '](' + url + ')'; }
    else { output = '[' + label + '](' + url + ')'; }
    return caption ? output + '\n\n*' + caption + '*' : output;
  }

  function mediaHtml(data, overrideLabel, overrideCaption) {
    const url = cleanUrl(data.url || '#');
    const type = mediaTypeFromMimeOrUrl(data.mime, url);
    const label = cleanMediaLabel(overrideLabel || data.alt || data.label, 'Media');
    const caption = markdownSafeInlineText(overrideCaption || data.caption || '');
    let html = '';
    if (type === 'image') { html = '<img src="' + escapeHtml(url) + '" alt="' + escapeHtml(withoutCodeMarks(label)) + '">'; }
    else if (type === 'audio') { html = '<audio controls preload="metadata" src="' + escapeHtml(url) + '" data-media-label="' + escapeHtml('Audio: ' + label) + '"></audio>'; }
    else if (type === 'video') { html = '<video controls preload="metadata" src="' + escapeHtml(url) + '" data-media-label="' + escapeHtml('Video: ' + label) + '"></video>'; }
    else { html = '<a href="' + escapeHtml(url) + '">' + escapeHtml(label) + '</a>'; }
    if (!caption) { return html; }
    return '<figure>' + html + '<figcaption>' + escapeHtml(caption) + '</figcaption></figure>';
  }

  // The Markdown round trip.
  //
  // The Markdown field is the post body. The Visual pane shows it the way
  // bms_markdown_to_html() in _bonumark_stream/app/markdown.php renders it,
  // one element for each block of the body, and the grammar below follows
  // that function line for line. Each element keeps track of the Markdown
  // it came from, so writing the pane back changes only what was edited:
  //
  // - a block the owner did not edit keeps its Markdown byte for byte, and
  //   so does the space between two such blocks;
  // - in an edited list, table, or quote, each item, row, or inner block
  //   that was not edited keeps its Markdown;
  // - what was edited is written from the pane, and each link, image, media
  //   link, bare link, code span, and bold or italic text in it that was not
  //   itself edited keeps the Markdown it was written with: its target, its
  //   title, and its markers. A list item keeps its marker, number, and
  //   indentation while they still nest it where the pane shows it (see
  //   mdListLines), a heading its marker, and a code block its fences and
  //   language.
  //
  // Imported HTML images (figure, picture, noscript, and wp:image comments)
  // are rewritten by the renderer before it reads the blocks. A block that
  // holds one is shown in the pane, cannot be edited there, and is kept as
  // written.

  const MD_SPACE = '[ \\t\\n\\x0B\\f\\r]';
  const MD_FENCE_OPEN = new RegExp('^```([A-Za-z0-9_-]+)?' + MD_SPACE + '*$');
  const MD_FENCE_CLOSE = new RegExp('^```' + MD_SPACE + '*$');
  const MD_HEADING = new RegExp('^(#{1,6})' + MD_SPACE + '+([^\\n]+)$');
  const MD_HEADING_START = new RegExp('^#{1,6}' + MD_SPACE);
  const MD_RULE = new RegExp('^' + MD_SPACE + '*[-*_]{3,}' + MD_SPACE + '*$');
  const MD_QUOTE = new RegExp('^>' + MD_SPACE + '?([^\\n]*)$');
  // Quotes nest this many levels, and the tables of a text are given this
  // many empty cells (BMS_MARKDOWN_QUOTE_LEVELS and BMS_MARKDOWN_ADDED_CELLS
  // in the renderer). Where a level is read, at says how many quotes it is
  // in (level) and counts the empty cells given so far (cells).
  const MD_QUOTE_LEVELS = 32;
  const MD_ADDED_CELLS = 5000;
  const MD_LIST_ITEM = new RegExp('^(' + MD_SPACE + '*)([-*+]|(\\d+)\\.)(' + MD_SPACE + '+)([^\\n]+)$');
  const MD_UL_START = new RegExp('^' + MD_SPACE + '*[-*+]' + MD_SPACE);
  const MD_OL_START = new RegExp('^' + MD_SPACE + '*\\d+\\.' + MD_SPACE);
  // The lines bms_is_table_start() reads as a table's divider. Where its
  // pattern has white space, an optional "|", and white space again, this
  // has white space and an optional "|" followed by white space, which read
  // the same lines, so a long run of spaces is read once.
  const MD_TABLE_DIVIDER = new RegExp('^' + MD_SPACE + '*(?:\\|' + MD_SPACE + '*)?:?-{3,}:?' + MD_SPACE + '*(\\|' + MD_SPACE + '*:?-{3,}:?' + MD_SPACE + '*)+(?:\\|' + MD_SPACE + '*)?$');
  const MD_BLOCK_TAGS = ['address', 'article', 'aside', 'blockquote', 'details', 'div', 'dl', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul'];
  const MD_TOKEN = /[\uE000-\uF8FF]/;
  // A link's or an image's address, as the renderer reads one
  // (bms_markdown_address_pattern()): no white space, and parentheses only
  // in balanced pairs, nested up to 32 deep. Where they do not balance, the
  // address ends at its first ")".
  const MD_ADDRESS = (function () {
    const plain = '[^ \\t\\n\\x0B\\f\\r()]*';
    let inside = plain;
    for (let depth = 1; depth < 32; depth++) {
      inside = plain + '(?:\\(' + inside + '\\)' + plain + ')*';
    }
    return '(?=[^ \\t\\n\\x0B\\f\\r)])' + plain + '(?:\\(' + inside + '\\)' + plain + ')*';
  })();
  // An address in angle brackets, as in [text](<address>)
  // (bms_markdown_angle_pattern()): it can hold spaces and any parentheses,
  // but not "<", ">", or a new line, so it is on one line, as CommonMark
  // reads it. In a paragraph's text (mdParagraphText()), every line ends in
  // a new line.
  const MD_ANGLE = '<[^<>\\r\\n]*>';
  // A bare address (bms_autolink_plain_urls()): http:// or https://, up to
  // a space, a quotation mark, an angle bracket, or an inline element, and
  // not right after A to Z, 0 to 9, or an underscore, which is all that \b
  // reads as a word here. It ends before the marks that close bold or italics
  // opened before it (mdAddressEnd()).
  const MD_BARE_ADDRESS = '\\bhttps?:\\/\\/[^ \\t\\n\\x0B\\f\\r<>"\\uE000-\\uF8FF]+';
  // An image's address otherwise, as the server reads it: up to the first
  // ")", spaces included, and as short as a title or the ")" after it
  // allows. It goes on over the next line of its paragraph, which the
  // server joins to it with a space, but not over a line break: in a
  // paragraph's text (mdParagraphText()), a new line after a space ends a
  // line written with two or more spaces at its end, and no other new line
  // follows a space. Nor does it go on over a new line that mdAngleLines()
  // made "\r". A run of spaces, tabs, vertical tabs, and form feeds is read
  // in one step, so the time to read an address grows in step with it: the
  // address can end before the run or after it, and after its first
  // character when the run starts the address, but nowhere else inside it.
  // That reads the same addresses: wherever a title could start inside the
  // run, it could start where the run does, and a ")" cannot.
  const MD_IMAGE_ADDRESS = '(?:\\n|[^\\r\\n) ]\\n??| )(?:[^\\r\\n) \\t\\x0B\\f]\\n??|[ \\t\\x0B\\f]*[\\t\\x0B\\f]\\n|[ \\t\\x0B\\f]+(?![ \\t\\x0B\\f]))*?';
  // Where "](" is followed, after white space if any, by "<" and then by a
  // ">" with no line break between (mdAngleLines()).
  const MD_ANGLE_LINES = /\]\(((?:[\t\x0B\0\n]| (?!\n))*)<\n?(?:[^<>\n ]\n?| (?!\n))*>/g;
  // Raw <img> tags (bms_markdown_normalize_raw_images()). One written where
  // a link's or an image's address goes, in angle brackets, is that address:
  // "](", white space if any (a new line after a space ends a line written
  // with a line break, which the server keeps), the tag on one line without
  // "<" inside it, then a title or white space if any, and ")". It is left
  // for the image and link rules, and read as a tag after them where
  // neither took it (MD_RAW_IMAGES_LEFT, bms_markdown_normalize_raw_images_left()).
  const MD_ADDRESS_SPACE = '(?:[\\t\\x0B\\x00\\n]| (?!\\n))*';
  const MD_RAW_IMAGES = new RegExp('(\\]\\(' + MD_ADDRESS_SPACE + '(?=<[^<>\\r\\n]*>(?:' + MD_SPACE + '+"[^"]*"|' + MD_ADDRESS_SPACE + ')\\)))?<img\\b([^>]*)>', 'gi');
  const MD_RAW_IMAGES_LEFT = new RegExp('(\\]\\(' + MD_ADDRESS_SPACE + ')?<img\\b([^>]*)>', 'gi');
  const MD_IMAGE = '!\\[([^\\]]*)\\]\\((' + MD_ANGLE + '|' + MD_ADDRESS + '|' + MD_IMAGE_ADDRESS + ')(?:' + MD_SPACE + '+"([^"]*)")?\\)';
  // A link's label holds no square bracket: a "[" before it is text
  // (bms_markdown_inline_patterns()).
  const MD_LINK_ADDRESS = '\\]\\((' + MD_ANGLE + '|' + MD_ADDRESS + '|[^ \\t\\n\\x0B\\f\\r)]+)(?:' + MD_SPACE + '+"([^"]*)")?\\)';
  const MD_LINK = '\\[([^\\[\\]]+)' + MD_LINK_ADDRESS;
  const MD_ANGLE_WHOLE = new RegExp('^' + MD_ANGLE + '$');
  const MD_BARE_ADDRESSES = new RegExp(MD_BARE_ADDRESS, 'gi');
  // The punctuation that can stand between an address and the marks around it.
  const MD_ADDRESS_END = '.,;:!?)]}\'~|-';
  const MD_IMAGES = new RegExp(MD_IMAGE, 'g');
  const MD_LINKS = new RegExp(MD_LINK, 'g');
  const MD_IMAGE_WHOLE = new RegExp('^' + MD_IMAGE + '$');
  // What an element of a link was written as, whose label can hold code with
  // a "[" in it.
  const MD_LINK_WHOLE = new RegExp('^\\[([^\\]]+)' + MD_LINK_ADDRESS + '$');
  const MD_TOKEN_LIMIT = 0x18FF;
  // bms_markdown_word_underscores(): a run of underscores inside a word, with
  // a letter or a digit on both sides, after the letter before it.
  const MD_WORD_UNDERSCORES = /([\p{L}\p{N}](?:(?![\u20E3\uFE0F])\p{M})*)(_+)(?=[\p{L}\p{N}])/gu;

  // PHP's trim() and rtrim(), which leave other whitespace in place. They
  // step in from the ends: a regular expression for the end of a line takes
  // time that grows with the square of a long run of spaces inside it.
  function mdTrim(value) {
    const text = String(value);
    let end = text.length;
    while (end > 0 && ' \t\n\r\0\x0B'.indexOf(text.charAt(end - 1)) !== -1) {
      end--;
    }
    let start = 0;
    while (start < end && ' \t\n\r\0\x0B'.indexOf(text.charAt(start)) !== -1) {
      start++;
    }
    return text.slice(start, end);
  }

  function mdSame(line) {
    return line;
  }

  function mdRtrim(value) {
    const text = String(value);
    let end = text.length;
    while (end > 0 && ' \t\n\r\0\x0B'.indexOf(text.charAt(end - 1)) !== -1) {
      end--;
    }
    return text.slice(0, end);
  }

  // How many regular spaces end text, counted from its end, for the same
  // reason.
  function mdEndingSpaces(text) {
    let start = text.length;
    while (start > 0 && text.charAt(start - 1) === ' ') {
      start--;
    }
    return text.length - start;
  }

  // text without the regular spaces at its ends.
  function mdTrimSpaces(text) {
    const end = text.length - mdEndingSpaces(text);
    let start = 0;
    while (start < end && text.charAt(start) === ' ') {
      start++;
    }
    return text.slice(start, end);
  }

  // Where the white space that ends text starts, as /\s+$/ finds it,
  // counted from its end.
  function mdWhiteSpaceEnd(text) {
    let end = text.length;
    while (end > 0 && /\s/.test(text.charAt(end - 1))) {
      end--;
    }
    return end;
  }

  // markdown without the new lines that start it and the white space that
  // ends it, as /^\n+|\s+$/g leaves it.
  function mdTrimPasted(markdown) {
    const end = mdWhiteSpaceEnd(markdown);
    let start = 0;
    while (start < end && markdown.charAt(start) === '\n') {
      start++;
    }
    return markdown.slice(start, end);
  }

  // value with the two or more spaces that end a line before a new line,
  // the spaces of a line break (mdParagraphText()), each replaced by what
  // mark makes of them.
  function mdLineBreakSpaces(value, mark) {
    return String(value).split('\n').map(function (line, index, lines) {
      const spaces = index < lines.length - 1 ? mdEndingSpaces(line) : 0;
      return spaces >= 2 ? line.slice(0, line.length - spaces) + mark(line.slice(line.length - spaces)) : line;
    }).join('\n');
  }

  function mdAttr(name, value) {
    return ' ' + name + '="' + escapeHtml(value) + '"';
  }

  // bms_markdown_normalize_public_spacing(): space is ' ' unless given.
  function mdNormalizeSpacing(text, space) {
    return String(text).replace(/\u00A0|&nbsp;|&#160;|&#xA0;|&#xa0;/g, space === undefined ? ' ' : space);
  }

  function mdImportedHtmlPatterns() {
    return [
      /<!--[ \t\n\x0B\f\r]*\/?wp:image[^>]*-->/gi,
      /<noscript\b[^>]*>[\s\S]*?<\/noscript>/gi,
      /<picture\b[^>]*>[\s\S]*?<\/picture>/gi,
      /<figure\b[^>]*>[\s\S]*?<\/figure>/gi
    ];
  }

  // bms_markdown_normalize_imported_html_images()
  function mdNormalizeImportedImages(text) {
    return String(text)
      .replace(/<!--[ \t\n\x0B\f\r]*\/?wp:image[^>]*-->/gi, '')
      .replace(/<noscript\b[^>]*>[\s\S]*?<\/noscript>/gi, '')
      .replace(/<picture\b[^>]*>([\s\S]*?)<\/picture>/gi, function (_, inner) {
        const image = inner.match(/<img\b[^>]*>/i);
        return image ? '\n\n' + image[0] + '\n\n' : '';
      })
      .replace(/<figure\b[^>]*>([\s\S]*?)<\/figure>/gi, function (_, inner) {
        const images = inner.match(/<img\b[^>]*>/gi);
        return images ? '\n\n' + images.join('\n\n') + '\n\n' : inner;
      });
  }

  // Code is left as typed (bms_markdown_code_ranges()): the passes over the
  // whole text skip each line inside a code fence and the text of each code
  // span. mdCodeRanges() gives them for lines, each without its "\r", as
  // [line, start, end], with the blocks read from the lines with each
  // non-breaking space a space, as the renderer reads them.
  function mdCodeRanges(lines) {
    if (!lines.some(function (line) { return line.indexOf('`') !== -1; })) { return []; }
    const maps = [];
    const read = lines.map(function (line) {
      const map = [];
      let at = 0;
      const value = line.replace(/\u00A0|&nbsp;|&#160;|&#xA0;|&#xa0;/g, function (space, offset) {
        for (; at <= offset; at += 1) { map.push(at); }
        at = offset + space.length;
        return ' ';
      });
      for (; at <= line.length; at += 1) { map.push(at); }
      maps.push(map);
      return value;
    });
    return mdCodeLineRanges(read, { level: 0, cells: 0 }).map(function (range) {
      return [range[0], maps[range[0]][range[1]], maps[range[0]][range[2]]];
    }).filter(function (range) { return range[2] > range[1]; });
  }

  // bms_markdown_code_line_ranges(), with the blocks of mdParseBlocks().
  function mdCodeLineRanges(lines, at) {
    const ranges = [];
    function spans(pieces) {
      mdSpanRanges(pieces).forEach(function (range) { ranges.push(range); });
    }
    mdParseBlocks(lines, at).forEach(function (block) {
      if (block.kind === 'code') {
        for (let i = block.start + 1; i < (block.closed ? block.end - 1 : block.end); i += 1) {
          ranges.push([i, 0, lines[i].length]);
        }
      } else if (block.kind === 'paragraph') {
        spans(lines.slice(block.start, block.end).map(function (line, index) { return [block.start + index, line]; }));
      } else if (block.kind === 'heading' || block.kind === 'ul' || block.kind === 'ol') {
        for (let i = block.start; i < block.end; i += 1) { spans([[i, lines[i]]]); }
      } else if (block.kind === 'table') {
        // Each cell is read apart, so a code span never runs past a |.
        for (let i = block.start; i < block.end; i += 1) {
          if (i === block.start + 1) { continue; }
          let from = 0;
          lines[i].split('|').forEach(function (cell) {
            mdSpanRanges([[i, cell]]).forEach(function (range) { ranges.push([i, from + range[1], from + range[2]]); });
            from += cell.length + 1;
          });
        }
      } else if (block.kind === 'quote') {
        const inner = [];
        const offsets = [];
        for (let i = block.start; i < block.end; i += 1) {
          const quoted = lines[i].match(MD_QUOTE)[1];
          inner.push(quoted);
          offsets.push(lines[i].length - quoted.length);
        }
        mdCodeLineRanges(inner, { level: at.level + 1, cells: block.cells }).forEach(function (range) {
          ranges.push([block.start + range[0], offsets[range[0]] + range[1], offsets[range[0]] + range[2]]);
        });
      }
    });
    return ranges;
  }

  // bms_markdown_span_ranges(): the text of the code spans in one piece of
  // inline text written over the lines pieces ([line, text], in order).
  function mdSpanRanges(pieces) {
    const text = pieces.map(function (piece) { return piece[1]; }).join('\n');
    const ranges = [];
    if (text.indexOf('`') === -1) { return ranges; }
    const pattern = /`(\x1A*[^`\x1A][^`]*)`/g;
    let match;
    while ((match = pattern.exec(text)) !== null) {
      const start = match.index + 1;
      const end = start + match[1].length;
      let at = 0;
      pieces.forEach(function (piece) {
        const lineEnd = at + piece[1].length;
        if (start < lineEnd && end > at) {
          ranges.push([piece[0], Math.max(start, at) - at, Math.min(end, lineEnd) - at]);
        }
        at = lineEnd + 1;
      });
    }
    return ranges;
  }

  // bms_markdown_outside_code(): text, written over lines joined by "\n",
  // with pass run on everything but the ranges of mdCodeRanges(), which stay
  // as typed.
  function mdOutsideCode(text, ranges, pass) {
    if (!ranges.length) { return pass(text); }
    const starts = [0];
    for (let i = 0; i < text.length; i += 1) {
      if (text.charAt(i) === '\n') { starts.push(i + 1); }
    }
    const nonce = Math.random().toString(36).slice(2);
    const held = {};
    let masked = '';
    let at = 0;
    ranges.map(function (range) {
      return [starts[range[0]] + range[1], starts[range[0]] + range[2]];
    }).sort(function (a, b) { return a[0] - b[0]; }).forEach(function (range, index) {
      const key = '\x1Abmsph' + nonce + 'cn' + index + '\x1A';
      held[key] = text.slice(range[0], range[1]);
      masked += text.slice(at, range[0]) + key;
      at = range[1];
    });
    masked += text.slice(at);
    return pass(masked).replace(/\x1Abmsph[a-z0-9]+cn\d+\x1A/g, function (key) {
      return Object.prototype.hasOwnProperty.call(held, key) ? held[key] : key;
    });
  }

  // bms_is_table_start()
  function mdIsTableStart(lines, i) {
    return i + 1 < lines.length && lines[i].indexOf('|') !== -1 && MD_TABLE_DIVIDER.test(lines[i + 1]);
  }

  // bms_split_table_row()
  function mdSplitRow(line) {
    return mdTrim(line).replace(/^\|+|\|+$/g, '').split('|').map(mdTrim);
  }

  // bms_table_end()
  function mdTableEnd(lines, i) {
    i += 2;
    while (i < lines.length && mdTrim(lines[i]) !== '' && lines[i].indexOf('|') !== -1) {
      i += 1;
    }
    return i;
  }

  // bms_table_fits()
  function mdTableFits(lines, start, end, at) {
    const columns = mdSplitRow(lines[start]).length;
    let added = 0;
    for (let i = start + 2; i < end; i += 1) {
      added += Math.max(0, columns - mdSplitRow(lines[i]).length);
    }
    if (at.cells + added > MD_ADDED_CELLS) { return false; }
    at.cells += added;
    return true;
  }

  function mdBreaksParagraph(lines, i, next, level) {
    return MD_HEADING_START.test(next) || mdTrim(next).indexOf('```') === 0 || (next.charAt(0) === '>' && (level || 0) < MD_QUOTE_LEVELS) ||
      MD_UL_START.test(next) || MD_OL_START.test(next) || mdIsTableStart(lines, i);
  }

  // bms_markdown_columns()
  function mdColumns(whitespace, column) {
    for (let i = 0; i < whitespace.length; i += 1) {
      column += whitespace.charAt(i) === '\t' ? 4 - (column % 4) : 1;
    }
    return column;
  }

  // bms_markdown_list_item(), with prefix, the item's line up to its text.
  function mdListItem(line) {
    const match = line.match(MD_LIST_ITEM);
    if (!match) { return null; }
    const indent = mdColumns(match[1], 0);
    const digits = match[3] === undefined ? '' : match[3];
    return {
      indent: indent,
      textColumn: mdColumns(match[4], indent + match[2].length),
      ordered: digits !== '',
      number: digits === '' ? '' : (digits.replace(/^0+/, '') || '0'),
      prefix: match[1] + match[2] + match[4],
      text: mdTrim(match[5])
    };
  }

  // bms_markdown_parse_list(): the list whose first item is line i, as its
  // items, each with the line it is on and the lists nested under it, and
  // its lists, each with its kind, first number, and items; list 0 is the
  // outermost. end is the line after the list.
  function mdParseList(lines, i) {
    const items = [];
    const lists = [];
    const open = [];
    while (i < lines.length) {
      const item = mdListItem(mdRtrim(lines[i]));
      if (!item) { break; }
      while (open.length && items[open[open.length - 1]].textColumn > item.indent) {
        open.pop();
      }
      let list = 0;
      if (!open.length) {
        if (lists.length && lists[0].ordered !== item.ordered) { break; }
        if (!lists.length) { lists.push({ ordered: item.ordered, start: item.number, items: [] }); }
      } else {
        const parent = items[open[open.length - 1]];
        list = parent.lists.length ? parent.lists[parent.lists.length - 1] : -1;
        if (list === -1 || lists[list].ordered !== item.ordered) {
          list = lists.length;
          lists.push({ ordered: item.ordered, start: item.number, items: [] });
          parent.lists.push(list);
        }
      }
      item.line = i;
      item.lists = [];
      items.push(item);
      lists[list].items.push(items.length - 1);
      open.push(items.length - 1);
      i += 1;
    }
    return { end: i, items: items, lists: lists };
  }

  // The blocks of bms_markdown_to_html(), as line ranges: start is the first
  // line of a block, end the line after its last. A quote has the empty
  // cells given to the tables before it (cells).
  function mdParseBlocks(lines, at) {
    const blocks = [];
    const count = lines.length;
    let i = 0;
    while (i < count) {
      const line = mdRtrim(lines[i]);
      if (mdTrim(line) === '') {
        i += 1;
        continue;
      }
      const start = i;
      const fence = mdTrim(line).match(MD_FENCE_OPEN);
      if (fence) {
        i += 1;
        while (i < count && !MD_FENCE_CLOSE.test(mdTrim(lines[i]))) {
          i += 1;
        }
        const closed = i < count;
        if (closed) { i += 1; }
        blocks.push({ kind: 'code', start: start, end: i, closed: closed, language: fence[1] || '' });
        continue;
      }
      if (MD_HEADING.test(line)) {
        blocks.push({ kind: 'heading', start: start, end: start + 1 });
        i += 1;
        continue;
      }
      if (MD_RULE.test(line)) {
        blocks.push({ kind: 'rule', start: start, end: start + 1 });
        i += 1;
        continue;
      }
      if (mdIsTableStart(lines, i)) {
        i = mdTableEnd(lines, i);
        blocks.push({ kind: mdTableFits(lines, start, i, at) ? 'table' : 'paragraph', start: start, end: i });
        continue;
      }
      if (at.level < MD_QUOTE_LEVELS && MD_QUOTE.test(line)) {
        while (i < count && MD_QUOTE.test(mdRtrim(lines[i]))) {
          i += 1;
        }
        blocks.push({ kind: 'quote', start: start, end: i, cells: at.cells });
        const quoted = lines.slice(start, i).map(function (quotedLine) { return mdRtrim(quotedLine).match(MD_QUOTE)[1]; });
        // Its tables count before those after it.
        if (quoted.some(function (quotedLine) { return quotedLine.indexOf('|') !== -1; })) {
          const inside = { level: at.level + 1, cells: at.cells };
          mdParseBlocks(quoted, inside);
          at.cells = inside.cells;
        }
        continue;
      }
      if (mdListItem(line)) {
        const list = mdParseList(lines, i);
        i = list.end;
        blocks.push({ kind: list.lists[0].ordered ? 'ol' : 'ul', start: start, end: i, items: list.items, lists: list.lists });
        continue;
      }
      i += 1;
      while (i < count) {
        const next = mdRtrim(lines[i]);
        if (mdTrim(next) === '' || mdBreaksParagraph(lines, i, next, at.level)) {
          break;
        }
        i += 1;
      }
      blocks.push({ kind: 'paragraph', start: start, end: i });
    }
    return blocks;
  }

  // A line of a paragraph that is not its last ends in a line break when it
  // ends, as written, in two or more regular spaces: a non-breaking space
  // does not count (bms_markdown_paragraph_text()). written holds the lines
  // of the paragraph as written.
  function mdHardBreakSpaces(written, index) {
    if (index >= written.length - 1) {
      return '';
    }
    const line = String(written[index]).replace(/\r$/, '');
    const spaces = mdEndingSpaces(line);
    return spaces >= 2 ? line.slice(line.length - spaces) : '';
  }

  // The lines of a paragraph, each trimmed, and with the spaces of a line
  // break, on their own lines. written holds the same lines as written.
  function mdParagraphText(lines, written) {
    return lines.map(function (line, index) {
      return mdTrim(line) + mdHardBreakSpaces(written, index);
    }).join('\n');
  }

  // One level of a body: the whole body, or the inside of a quote. raw holds
  // each line as written in the body, which a line break is read from;
  // content the same line at this level, with its spacing normalized and,
  // in a quote (quoted), its > marker removed.
  function mdBuildLevel(raw, content, quoted, at) {
    at = at || { level: 0, cells: 0 };
    const level = { raw: raw, content: content, at: { level: at.level, cells: at.cells }, blocks: mdParseBlocks(content, at), quoted: quoted === true };
    level.parsed = level.blocks.slice();
    level.blocks.forEach(function (block) {
      const line = mdRtrim(content[block.start]);
      if (block.kind === 'paragraph') {
        // The renderer joins the lines of a paragraph with a space, or with
        // a line break after a line that ends in two or more spaces. They
        // are kept apart here, where a new line shows as a space too, so an
        // edited paragraph keeps the lines it was written in; a line that
        // ends in a break keeps its spaces, which mdRenderInline() reads.
        block.text = mdParagraphText(content.slice(block.start, block.end), raw.slice(block.start, block.end));
      } else if (block.kind === 'heading') {
        const heading = line.match(MD_HEADING);
        block.level = heading[1].length;
        block.text = mdTrim(heading[2]);
        block.marker = line.slice(0, line.length - heading[2].length);
      } else if (block.kind === 'code') {
        // In a quote, a code line loses its trailing white space.
        block.code = content.slice(block.start + 1, block.closed ? block.end - 1 : block.end).map(level.quoted ? mdRtrim : mdSame).join('\n');
      } else if (block.kind === 'table') {
        block.rows = [];
        for (let i = block.start; i < block.end; i += 1) {
          if (i !== block.start + 1) {
            block.rows.push({ line: i, cells: mdSplitRow(content[i]) });
          }
        }
      } else if (block.kind === 'quote') {
        const inner = [];
        for (let i = block.start; i < block.end; i += 1) {
          inner.push(content[i].match(MD_QUOTE)[1]);
        }
        block.inner = mdBuildLevel(raw.slice(block.start, block.end), inner, true, { level: level.at.level + 1, cells: block.cells });
      }
    });
    return level;
  }

  // The body the Visual pane edits. A block the renderer would rewrite as an
  // imported HTML image is protected, with every block one image spans.
  function mdBuildDocument(markdown) {
    const raw = String(markdown || '').split('\n');
    // Code keeps its non-breaking spaces as typed (mdCodeRanges()).
    const lines = raw.map(function (line) { return line.replace(/\r$/, ''); });
    const code = mdCodeRanges(lines);
    const level = mdBuildLevel(raw, mdOutsideCode(lines.join('\n'), code, function (value) {
      return mdNormalizeSpacing(value);
    }).split('\n'));
    // Imported HTML is looked for outside code, where the renderer tidies
    // it: each character of code reads as a \x1A here.
    const text = raw.map(function (line, index) {
      let kept = line;
      code.forEach(function (range) {
        if (range[0] === index) {
          kept = kept.slice(0, range[1]) + '\x1A'.repeat(range[2] - range[1]) + kept.slice(range[2]);
        }
      });
      return kept;
    }).join('\n');
    const starts = [];
    let offset = 0;
    raw.forEach(function (line) {
      starts.push(offset);
      offset += line.length + 1;
    });
    function lineAt(index) {
      let line = 0;
      while (line + 1 < starts.length && starts[line + 1] <= index) { line += 1; }
      return line;
    }
    const spans = [];
    mdImportedHtmlPatterns().forEach(function (pattern) {
      let match;
      while ((match = pattern.exec(text)) !== null) {
        spans.push([lineAt(match.index), lineAt(match.index + Math.max(match[0].length, 1) - 1)]);
        if (match[0] === '') { pattern.lastIndex += 1; }
      }
    });
    if (!spans.length) { return level; }
    const blocks = [];
    let group = null;
    level.blocks.forEach(function (block) {
      let reach = -1;
      spans.forEach(function (span) {
        if (span[0] < block.end && span[1] >= block.start) { reach = Math.max(reach, span[1]); }
      });
      if (group && block.start <= group.reach) {
        group.end = block.end;
        group.reach = Math.max(group.reach, reach);
        return;
      }
      if (reach === -1) {
        group = null;
        blocks.push(block);
        return;
      }
      group = { kind: 'protected', start: block.start, end: block.end, reach: reach };
      blocks.push(group);
    });
    level.blocks = blocks;
    return level;
  }

  // bms_clean_url(): where a link or an image may point. It reads the URL
  // as the server does, as UTF-8 bytes and by the rules of PHP's
  // parse_url(), so the panes link where the public page links.
  function mdUtf8(value) {
    let bytes = '';
    for (const character of String(value)) {
      let code = character.codePointAt(0);
      if (code >= 0xD800 && code <= 0xDFFF) { code = 0xFFFD; }
      if (code < 0x80) {
        bytes += character;
      } else if (code < 0x800) {
        bytes += String.fromCharCode(0xC0 | (code >> 6), 0x80 | (code & 63));
      } else if (code < 0x10000) {
        bytes += String.fromCharCode(0xE0 | (code >> 12), 0x80 | ((code >> 6) & 63), 0x80 | (code & 63));
      } else {
        bytes += String.fromCharCode(0xF0 | (code >> 18), 0x80 | ((code >> 12) & 63), 0x80 | ((code >> 6) & 63), 0x80 | (code & 63));
      }
    }
    return bytes;
  }

  // strtol(value, &end, 10) for a port: the number, or null when no digit
  // was read.
  function mdStrtol(value) {
    const match = value.match(/^[ \t\n\x0B\f\r]*([+-]?)(\d+)/);
    if (!match) { return null; }
    return (match[1] === '-' ? -1 : 1) * parseInt(match[2], 10);
  }

  // PHP's parse_url() (php_url_parse_ex2() in ext/standard/url.c), step by
  // step, for the two parts bms_clean_url() reads: the scheme and the path.
  // null where parse_url() returns false.
  function mdParseUrl(bytes) {
    const ue = bytes.length;
    const at = function (index) { return bytes.charAt(index); };
    const digit = function (index) { return /[0-9]/.test(at(index)); };
    const memchr = function (character, from, to) {
      for (let index = from; index < to; index += 1) { if (at(index) === character) { return index; } }
      return -1;
    };
    const memrchr = function (character, from, to) {
      for (let index = to - 1; index >= from; index -= 1) { if (at(index) === character) { return index; } }
      return -1;
    };
    const strcspn = function (from, characters) {
      let end = ue;
      for (let index = 0; index < characters.length; index += 1) {
        const found = memchr(characters.charAt(index), from, end);
        if (found !== -1) { end = found; }
      }
      return end;
    };
    const twoSlashes = function (index) { return index + 1 < ue && at(index) === '/' && at(index + 1) === '/'; };
    const result = { scheme: null, path: null };
    let port = 0;
    let s = 0;
    let e = memchr(':', 0, ue);
    let p;
    let step = '';

    if (e > 0) {
      for (p = s; p < e && step === ''; p += 1) {
        if (!/[A-Za-z0-9+.\-]/.test(at(p))) {
          if (e + 1 < ue && e < strcspn(s, '?#')) {
            step = 'port';
          } else if (twoSlashes(s)) {
            s += 2;
            step = 'host';
          } else {
            step = 'path';
          }
        }
      }
      if (step === '') {
        if (e + 1 === ue) {
          result.scheme = bytes.slice(s, e);
          return result;
        }
        if (at(e + 1) !== '/') {
          p = e + 1;
          while (p < ue && digit(p)) { p += 1; }
          if ((p === ue || at(p) === '/') && p - e < 7) {
            step = 'port';
          } else {
            result.scheme = bytes.slice(s, e);
            s = e + 1;
            step = 'path';
          }
        } else {
          result.scheme = bytes.slice(s, e);
          step = 'host';
          if (e + 2 < ue && at(e + 2) === '/') {
            s = e + 3;
            if (result.scheme.toLowerCase() === 'file' && e + 3 < ue && at(e + 3) === '/') {
              if (e + 5 < ue && at(e + 5) === ':') { s = e + 4; }
              step = 'path';
            }
          } else {
            s = e + 1;
            step = 'path';
          }
        }
      }
    } else if (e === 0) {
      step = 'port';
    } else if (twoSlashes(s)) {
      s += 2;
      step = 'host';
    } else {
      step = 'path';
    }

    if (step === 'port') {
      p = e + 1;
      let pp = p;
      while (pp < ue && pp - p < 6 && digit(pp)) { pp += 1; }
      if (pp - p > 0 && pp - p < 6 && (pp === ue || at(pp) === '/')) {
        port = parseInt(bytes.slice(p, pp), 10);
        if (port > 65535) { return null; }
        if (twoSlashes(s)) { s += 2; }
        step = 'host';
      } else if (p === pp && pp === ue) {
        return null;
      } else if (twoSlashes(s)) {
        s += 2;
        step = 'host';
      } else {
        step = 'path';
      }
    }

    if (step === 'host') {
      e = strcspn(s, '/?#');
      p = memrchr('@', s, e);
      if (p !== -1) { s = p + 1; }
      p = s < ue && at(s) === '[' && at(e - 1) === ']' ? -1 : memrchr(':', s, e);
      if (p !== -1) {
        if (!port) {
          p += 1;
          if (e - p > 5) { return null; }
          if (e - p > 0) {
            port = mdStrtol(bytes.slice(p, e));
            if (port === null || port < 0 || port > 65535) { return null; }
          }
          p -= 1;
        }
      } else {
        p = e;
      }
      if (p - s < 1) { return null; }
      if (e === ue) { return result; }
      s = e;
    }

    e = ue;
    p = memchr('#', s, e);
    if (p !== -1) { e = p; }
    p = memchr('?', s, e);
    if (p !== -1) { e = p; }
    if (s < e || s === ue) {
      // parse_url() writes each control character of a part as "_".
      result.path = bytes.slice(s, e).replace(/[\x00-\x1F\x7F]/g, '_');
    }
    return result;
  }

  function mdCleanUrl(url) {
    const value = mdTrim(String(url).replace(/\\/g, '/'));
    if (value === '' || value.indexOf('\0') !== -1 || /[\r\n]/.test(value)) { return '#'; }
    if (value.charAt(0) === '#') { return /^#[A-Za-z0-9_\-:.]+$/.test(value) ? value : '#'; }
    if (value.slice(0, 2) === '//') { return '#'; }
    // A phone number, before parse_url() can read tel:911 as a host and a port.
    if (/^tel:/i.test(value)) { return value; }
    const bytes = mdUtf8(value);
    const parts = mdParseUrl(bytes);
    if (parts && parts.scheme) {
      return ['http', 'https', 'mailto'].indexOf(parts.scheme.toLowerCase()) !== -1 ? value : '#';
    }
    // rawurldecode(), then the path as parse_url() reads it, or the whole
    // decoded URL where it reads none.
    const decoded = bytes.replace(/%([0-9A-Fa-f]{2})/g, function (whole, hex) { return String.fromCharCode(parseInt(hex, 16)); });
    const decodedParts = mdParseUrl(decoded);
    const path = decodedParts && decodedParts.path !== null ? decodedParts.path : decoded;
    // PHP's "$" also matches before a final newline.
    if (path.slice(0, 2) === './' || path.slice(0, 3) === '../' || /(^|\/)\.\.(\/|(?=\n?$))/.test(path)) { return '#'; }
    if (value.charAt(0) === '/' || /^[A-Za-z0-9][A-Za-z0-9._~\/?#=&%+\-]*$/.test(value)) { return value; }
    return '#';
  }

  // bms_markdown_angle_url(): an address as href or src take it, without the
  // angle brackets of one written in them and the spaces at its ends, and
  // with each space left in it written as %20, and each tab as %09. Without
  // angle brackets, only an image's address can hold a space or a tab
  // (MD_IMAGE_ADDRESS).
  function mdAngleUrl(written) {
    return mdTrim(MD_ANGLE_WHOLE.test(written) ? written.slice(1, -1) : written).replace(/ /g, '%20').replace(/\t/g, '%09');
  }

  // bms_markdown_media_on_site(), with the page the editor runs on, which is
  // on the site, standing for the site's address: which of http and https an
  // address on it says is not compared. Without a page, as in a test, every
  // address with a scheme counts as elsewhere.
  function mdMediaOnSite(url) {
    const value = String(url);
    if (!/^[A-Za-z][A-Za-z0-9+.\-]*:/.test(value)) { return value.indexOf('//') !== 0; }
    if (typeof location === 'undefined' || typeof URL === 'undefined') { return false; }
    let address;
    try {
      address = new URL(value);
    } catch (error) {
      return false;
    }
    const ports = { 'http:': '80', 'https:': '443' };
    const scheme = address.protocol;
    const siteScheme = location.protocol;
    if (!ports[scheme] || !ports[siteScheme] || address.hostname !== location.hostname.toLowerCase()) { return false; }
    const port = address.port || ports[scheme];
    const sitePort = location.port || ports[siteScheme];
    return port === sitePort || (port === ports[scheme] && sitePort === ports[siteScheme]);
  }

  // bms_markdown_player_url(): a page opened over HTTPS plays the site's own
  // file from its https address, whichever scheme the text says.
  function mdPlayerUrl(url) {
    if (typeof location === 'undefined' || location.protocol !== 'https:' || !/^http:\/\//i.test(url)) { return url; }
    return url.replace(/^http:\/\/([^/?#]*?)(?::80)?(?=[/?#]|$)/i, 'https://$1');
  }

  // bms_media_type_from_url()
  function mdMediaType(url) {
    const path = String(url).split(/[?#]/)[0].toLowerCase();
    if (/\.(mp3|m4a|wav|ogg)$/.test(path)) { return 'audio'; }
    if (/\.(mp4|webm|mov)$/.test(path)) { return 'video'; }
    return 'file';
  }

  function mdDecodeEntities(value) {
    const holder = document.createElement('textarea');
    holder.innerHTML = value;
    return holder.value;
  }

  // bms_markdown_attribute_value(): a value without quotation marks reads
  // as empty, as the server reads it, so a raw <img> tag whose address has
  // none shows as written, as the page leaves it out.
  function mdAttributeValue(attributes, name) {
    const match = attributes.match(new RegExp('\\b' + name + MD_SPACE + '*=' + MD_SPACE + '*("([^"]*)"|\'([^\']*)\'|[^ \\t\\n\\x0B\\f\\r>]+)', 'i'));
    if (!match) { return ''; }
    return mdDecodeEntities(match[2] !== undefined ? match[2] : (match[3] !== undefined ? match[3] : ''));
  }

  // A srcset entry without the width or density that ends it, as
  // /[ \t\n\x0B\f\r]+\d+[wx]$/i finds it: white space, digits, and w or x.
  // Read from the end, so a long run of spaces is read once.
  function mdWithoutDescriptor(entry) {
    let end = entry.length - 1;
    if (end < 0 || 'wxWX'.indexOf(entry.charAt(end)) === -1) { return entry; }
    while (end > 0 && entry.charAt(end - 1) >= '0' && entry.charAt(end - 1) <= '9') {
      end--;
    }
    if (end === entry.length - 1) { return entry; }
    let start = end;
    while (start > 0 && ' \t\n\x0B\f\r'.indexOf(entry.charAt(start - 1)) !== -1) {
      start--;
    }
    return start === end ? entry : entry.slice(0, start);
  }

  // bms_markdown_image_source_from_attributes()
  function mdImageSourceFromAttributes(attributes) {
    const names = ['src', 'data-src', 'data-lazy-src', 'data-original', 'data-full-url', 'data-large-file'];
    for (let i = 0; i < names.length; i += 1) {
      const value = mdAttributeValue(attributes, names[i]);
      if (value !== '') { return value; }
    }
    const srcset = mdAttributeValue(attributes, 'srcset');
    const parts = srcset.split(',').map(mdTrim).filter(Boolean);
    for (let i = 0; i < parts.length; i += 1) {
      const candidate = mdTrim(mdWithoutDescriptor(parts[i]));
      if (candidate !== '') { return candidate; }
    }
    return '';
  }

  // bms_markdown_one_line(): where a paragraph's new line falls inside a
  // code span, an attribute, a title, or a link's text, it reads as a space,
  // with the spaces of a line break before it.
  function mdOneLine(value) {
    return String(value).split('\n').map(function (line, index, lines) {
      return index < lines.length - 1 ? line.slice(0, line.length - mdEndingSpaces(line)) : line;
    }).join(' ');
  }

  // A paragraph's text with each new line from the "<" to the ">" of an
  // address in angle brackets after "](" (MD_ANGLE_LINES) written "\r", as
  // the server keeps those lines apart (bms_markdown_paragraph_text()): no
  // address goes on over them, so an address in angle brackets is on one
  // line. A new line before the "<" is a space there, and stays one here.
  // Inline text holds no "\r" otherwise (mdRenderMarkdown()), so turning
  // each "\r" back into a new line gives the text as it was.
  function mdAngleLines(value) {
    return value.indexOf('\n') === -1 ? value : value.replace(MD_ANGLE_LINES, function (whole, space) {
      return '](' + space + whole.slice(2 + space.length).replace(/\n/g, '\r');
    });
  }

  // Where the punctuation of MD_ADDRESS_END and the marks other end that
  // stand in text from at on, up to 20 of them and not past end.
  function mdPastEnd(text, at, end, other) {
    let past = at;
    while (past < end && past < at + 20 && (MD_ADDRESS_END + other).indexOf(text.charAt(past)) !== -1) { past += 1; }
    return past;
  }

  // bms_markdown_mark_runs(): the runs of asterisks and of underscores in
  // text that can open or close bold or italics, and whether each can open
  // them around an address (counts) or is an address's own (within): 1 for
  // underscores inside it, before its end, 2 for those at its end where as
  // many stand inside it, and 3 for asterisks inside it.
  function mdMarkRuns(text) {
    const words = {};
    text.replace(MD_WORD_UNDERSCORES, function (whole, before, run, offset) {
      words[offset + before.length] = true;
      return whole;
    });
    const addresses = [];
    text.replace(MD_BARE_ADDRESSES, function (whole, offset) {
      addresses.push([offset, offset + whole.length]);
      return whole;
    });
    let address = 0;
    let inside = {};
    const runs = [];
    text.replace(/\*+|_+/g, function (marks, offset) {
      if (words[offset]) { return marks; }
      const before = offset > 0 ? text.charAt(offset - 1) : ' ';
      const after = text.charAt(offset + marks.length) || ' ';
      while (address < addresses.length && addresses[address][1] <= offset) { address += 1; inside = {}; }
      const end = address < addresses.length && addresses[address][0] < offset ? addresses[address][1] : offset + marks.length;
      const ends = mdPastEnd(text, offset + marks.length, end, marks.charAt(0) === '*' ? '_' : '*') >= end;
      let within = ends ? 0 : 3;
      if (marks.charAt(0) === '_') {
        within = ends ? (inside[marks.length] ? 2 : 0) : 1;
        if (within === 1) { inside[marks.length] = !inside[marks.length]; }
      }
      const own = /^\*\*/.test(marks) ? /[A-Za-z0-9]/.test(before) && /[0-9]/.test(after) : /[A-Za-z0-9@#\/\\=]/.test(before);
      runs.push({ at: offset, length: marks.length, mark: marks.charAt(0), counts: !own && !/[ \t\n\r\x0B\f]/.test(after), within: within });
      return marks;
    });
    return runs;
  }

  // bms_markdown_read_marks(): open holds where the bold and the italics that
  // are open so far start, or -1, in the order of the rules of emphasis() in
  // mdRenderInline(), and after them whether each counts around an address.
  function mdReadMarks(run, open) {
    const bold = run.mark === '*' ? 0 : 1;
    const italic = bold + 2;
    let length = run.length;
    function close(pass) {
      for (let inside = pass + 1; inside < 4; inside += 1) {
        if (open[inside] > open[pass]) { open[inside] = -1; }
      }
      open[pass] = -1;
    }
    if (open[bold] !== -1 && length > 1) {
      close(bold);
      length -= 2;
      if (length === 1 && open[italic] !== -1) {
        close(italic);
        length = 0;
      } else if (length > 0) {
        open[italic] = -1;
      }
    } else if (open[bold] !== -1) {
      open[bold] = open[italic] = -1;
    } else if (open[italic] !== -1 && (length === 1 || length === 3)) {
      close(italic);
      length -= 1;
    } else if (length > 3) {
      open[italic] = -1;
    }
    if (length === 1 || length === 3) { open[italic] = run.at; open[italic + 4] = run.counts; }
    if (length > 1) { open[bold] = run.at + length - 2; open[bold + 4] = run.counts; }
  }

  // bms_markdown_closes_later(): whether the bold or italics open at an
  // address are closed by the next marks of their kind after it, from run on.
  // atEnd passes over underscores that end an address with their pair in it,
  // and over asterisks inside one before others. Gives the run that says so
  // too, or the number of runs where none does.
  function mdClosesLater(text, runs, run, mark, bold, atEnd) {
    function own(one) { return one.within === 1 || (atEnd && one.within === 2); }
    for (; run < runs.length; run += 1) {
      const next = runs[run];
      if (next.mark !== mark || own(next) || (atEnd && next.within === 3) || (!bold && next.length !== 1) || /[/=]/.test(text.charAt(next.at - 1))) { continue; }
      if ((bold && next.length < 2) || /[ \t\n\r\x0B\f]/.test(text.charAt(next.at - 1))) { return [run, false]; }
      // An inline element (MD_TOKEN) stands for ASCII on the page.
      if (!/[\u0080-\uDFFF\uF900-\uFFFF]/.test(text.charAt(next.at + next.length))) {
        return [run, /^(?:$|[ \t\n\r\x0B\f.,;:!?)\]}'"~|*_<>\uE000-\uF8FF-])/.test(text.charAt(next.at + next.length))];
      }
      if (/[A-Za-z0-9]/.test(text.charAt(next.at - 1)) && /[\u2000-\u203F\u3000-\u303F]/.test(text.charAt(next.at + next.length))) { return [run, true]; }
      let left = 0;
      for (let i = run; i < run + 20 && i < runs.length; i += 1) {
        left += runs[i].mark === mark && !own(runs[i]) && (bold ? runs[i].length > 1 : runs[i].length === 1) ? 1 : 0;
      }
      return [run, left % 2 === 1];
    }
    return [run, false];
  }

  // bms_markdown_address_end(): where the bare address in text from at ends,
  // before the marks that close bold or italics open there, or at end, where
  // its characters end. run is the first run of marks from the address on.
  // later goes from one address of the text to the next, as in
  // bms_markdown_later_closes(): the first run after end, as run, where the
  // last asterisk of the text is, and what was worked out of the marks after
  // an address (known), which holds until the run that said so is passed.
  function mdAddressEnd(text, at, end, runs, run, open, later) {
    let inside = end;
    function closesLater(mark, pass, atEnd) {
      const key = pass + (atEnd ? 'end' : 'inside');
      if (!later.known[key] || later.run > later.known[key][0]) { later.known[key] = mdClosesLater(text, runs, later.run, mark, pass < 2, atEnd); }
      return later.known[key][1];
    }
    if (Math.max.apply(null, open.slice(0, 4)) === -1) { return end; }
    const start = text.indexOf('/', at) + 2;
    for (; run < runs.length && runs[run].at < end; run += 1) {
      const from = runs[run].at;
      const mark = runs[run].mark;
      const length = runs[run].length;
      const bold = mark === '*' ? 0 : 1;
      const italic = bold + 2;
      const pass = open[bold] !== -1 ? bold : italic;
      const closing = open[pass] === -1 ? 0 : (pass === italic ? 1 : (open[italic] !== -1 && length > 2 ? 3 : 2));
      if (closing === 0 || !open[pass + 4] || length < closing || from <= start) { continue; }
      // Marks of the other kind that are read first, opened after these and
      // closed right after them, leave these inside.
      const next = runs[run + 1];
      if (next && next.at < end && next.mark !== mark) {
        const first = next.mark === '*' ? (next.length > 1 && open[0] !== -1 ? 0 : 2) : 1;
        if (first < pass && open[first] > open[pass] && (first === 2 || next.length > 1)) { continue; }
      }
      // Past punctuation and the other kind of mark.
      const after = from + length;
      const past = mdPastEnd(text, after, end, mark === '*' ? '_' : '*');
      if (past === end) {
        if (closesLater(mark, pass, true)) { continue; }
        // Marks more than close belong to the address.
        return after - closing;
      }
      if (pass === italic && length > 1) { continue; }
      let again = past;
      while (text.charAt(again) === mark) { again += 1; }
      const opens = again > past && /[A-Za-z0-9]/.test(text.charAt(again));
      if (/^https?:\/\//i.test(text.substr(again, 8)) ||
        (mark === '*' && (opens || /^(?:[\uD800-\uDBFF][\uDC00-\uDFFF]|[\u0080-\uD7FF\uF900-\uFFFF]){1,4}\*[*A-Za-z0-9\u0080-\uD7FF\uD800-\uDFFF\uF900-\uFFFF]/.test(text.substr(past, 10))))) { return from; }
      const word = /[A-Za-z0-9\u0080-\uFFFF]/.test(text.charAt(from - 1));
      const script = opens || text.charCodeAt(past) > 127;
      const letter = /[A-Za-z0-9]/.test(text.charAt(after));
      if (!(script || (pass === bold && (word || letter)) || (word && letter && later.asterisk < end)) ||
        closesLater(mark, pass, false)) { continue; }
      // Where two marks stand in the address again, as in x**and**b**, the
      // first of an odd number closes, and in 2**32** the last.
      let pairs = 0;
      for (let i = run; pass === bold && i < run + 20 && i < runs.length && runs[i].at < end; i += 1) {
        pairs += runs[i].mark === mark && runs[i].length > 1 ? 1 : 0;
      }
      if (word && (pass === bold ? script || pairs % 2 === 1 : script && mark === '*')) { return from; }
      inside = Math.min(inside, from);
    }
    return inside;
  }

  // bms_inline_markdown(), with each element it makes carrying the Markdown
  // it came from in data-md. Code spans, raw images, images, links, bare
  // links, and line breaks become placeholder characters from the private
  // use area while the later rules run, as the renderer's placeholders do.
  function mdRenderInline(text) {
    const tokens = [];
    function token(source, html) {
      if (tokens.length >= MD_TOKEN_LIMIT) { throw new Error('Too many inline elements.'); }
      tokens.push({ source: source, html: html });
      return String.fromCharCode(0xE000 + tokens.length - 1);
    }
    // The text as written: with each new line that mdAngleLines() wrote
    // "\r" back.
    function source(value) {
      return value.replace(/[\uE000-\uF8FF]/g, function (character) {
        return tokens[character.charCodeAt(0) - 0xE000].source;
      }).replace(/\r/g, '\n');
    }
    function html(value) {
      let output = '';
      let last = 0;
      value.replace(/[\uE000-\uF8FF]/g, function (character, offset) {
        output += escapeHtml(value.slice(last, offset).replace(/\r/g, '\n')) + tokens[character.charCodeAt(0) - 0xE000].html;
        last = offset + 1;
        return character;
      });
      return output + escapeHtml(value.slice(last).replace(/\r/g, '\n'));
    }
    function element(tag, written, inner, attributes) {
      return '<' + tag + (attributes || '') + mdAttr('data-md', written) + '>' + inner + '</' + tag + '>';
    }
    // Each space in src is written as %20 (bms_markdown_image_html()).
    function image(src, alt, title, written) {
      return '<img' + mdAttr('src', src.replace(/ /g, '%20')) + mdAttr('alt', alt) + (title ? mdAttr('title', title) : '') + mdAttr('data-md', written) + '>';
    }
    // A raw <img> tag as an image, or as text where it has no address the
    // renderer keeps or its attributes hold an inline element.
    function rawImage(whole, attributes) {
      if (MD_TOKEN.test(attributes)) { return whole; }
      attributes = mdOneLine(source(attributes));
      const src = mdImageSourceFromAttributes(attributes);
      const clean = src === '' ? '#' : mdCleanUrl(src);
      if (clean === '#') { return whole; }
      const alt = mdAttributeValue(attributes, 'alt');
      return token(source(whole), image(clean, alt !== '' ? alt : 'Imported image', mdAttributeValue(attributes, 'title'), source(whole)));
    }
    // bms_autolink_address()
    function bareAddress(whole) {
      let url = whole;
      let trailing = '';
      while (url !== '' && /[.,;:!?)\]]$/.test(url)) {
        const last = url.slice(-1);
        if ((last === ')' && url.split('(').length >= url.split(')').length) || (last === ']' && url.split('[').length >= url.split(']').length)) {
          break;
        }
        trailing = last + trailing;
        url = url.slice(0, -1);
      }
      const clean = mdCleanUrl(url);
      if (clean === '#') { return null; }
      return token(url, element('a', url, escapeHtml(url), mdAttr('href', clean))) + trailing;
    }
    // bms_markdown_emphasis(): underscores inside a word are text, held as
    // one element while the marks are read.
    let wordUnderscore = '';
    function emphasis(value, from) {
      if (from === 0 && value.indexOf('_') !== -1) {
        value = value.replace(MD_WORD_UNDERSCORES, function (whole, before, run) {
          wordUnderscore = wordUnderscore || token('_', '_');
          return before + wordUnderscore.repeat(run.length);
        });
      }
      const rules = [
        { pattern: /\*\*([^*]+)\*\*/g, tag: 'strong', prefixed: false },
        { pattern: /__([^_]+)__/g, tag: 'strong', prefixed: false },
        { pattern: /(^|[^*])\*([^*]+)\*(?!\*)/g, tag: 'em', prefixed: true },
        { pattern: /(^|[^_])_([^_]+)_(?!_)/g, tag: 'em', prefixed: true }
      ];
      for (let pass = from; pass < rules.length; pass += 1) {
        const rule = rules[pass];
        value = value.replace(rule.pattern, function (whole, first, second) {
          const before = rule.prefixed ? first : '';
          const inner = rule.prefixed ? second : first;
          const written = source(whole.slice(before.length));
          return before + token(written, element(rule.tag, written, html(emphasis(inner, pass + 1))));
        });
      }
      return value;
    }

    try {
      // As the server reads a paragraph's text, an address in angle
      // brackets is on one line (mdAngleLines()).
      let value = mdAngleLines(String(text)).replace(/[\uE000-\uF8FF]/g, function (character) {
        return token(character, character);
      });
      value = value.replace(/`([^`]+)`/g, function (whole, inner) {
        return token(source(whole), element('code', source(whole), escapeHtml(mdOneLine(source(inner)))));
      });
      value = value.replace(MD_RAW_IMAGES, function (whole, place, attributes) {
        return place === undefined ? rawImage(whole, attributes) : whole;
      });
      value = value.replace(MD_IMAGES, function (whole, alt, src, title) {
        if (MD_TOKEN.test(whole)) { return whole; }
        const clean = mdCleanUrl(mdAngleUrl(mdTrim(mdOneLine(src))));
        if (clean === '#') {
          // The server leaves out an image whose address is refused; here it
          // shows as written. An <img> tag in it stays text: the server
          // never reads one there as a tag (MD_RAW_IMAGES_LEFT).
          return whole.replace(/<(?=img\b)/gi, function () { return token('<', '&lt;'); });
        }
        return token(source(whole), image(clean, mdOneLine(source(alt)), mdOneLine(source(title || '')), source(whole)));
      });
      value = value.replace(MD_LINKS, function (whole, label, href, title) {
        if (MD_TOKEN.test(href) || (title !== undefined && MD_TOKEN.test(title))) { return whole; }
        const clean = mdCleanUrl(mdAngleUrl(href));
        const written = source(whole);
        // A player plays only what the site holds (mdMediaOnSite()).
        const type = mdMediaOnSite(clean) ? mdMediaType(clean) : 'file';
        if (type === 'audio' || type === 'video') {
          return token(written, element(type, written, '', ' controls preload="metadata"' + mdAttr('src', mdPlayerUrl(clean)) + mdAttr('data-media-label', source(label))));
        }
        return token(written, element('a', written, html(emphasis(mdOneLine(label.replace(/\r/g, '\n')), 0)), mdAttr('href', clean) + (title !== undefined ? mdAttr('title', mdOneLine(source(title))) : '')));
      });
      // An <img> tag in an address's place that no image or link took. The
      // tags are found as MD_RAW_IMAGES finds them, so one read there is
      // never read again, and one left as text there is left as text again.
      value = value.replace(MD_RAW_IMAGES_LEFT, function (whole, place, attributes) {
        return place === undefined ? whole : place + rawImage(whole.slice(place.length), attributes);
      });
      const runs = mdMarkRuns(value);
      const open = [-1, -1, -1, -1];
      const later = { run: 0, asterisk: value.lastIndexOf('*'), known: {} };
      let run = 0;
      value = value.replace(MD_BARE_ADDRESSES, function (whole, offset, text) {
        const end = offset + whole.length;
        while (later.run < runs.length && runs[later.run].at < end) { later.run += 1; }
        const next = /\bhttps?:\/\//gi;
        let output = '';
        let at = offset;
        while (true) {
          for (; run < runs.length && runs[run].at < at; run += 1) { mdReadMarks(runs[run], open); }
          const stop = mdAddressEnd(text, at, end, runs, run, open, later);
          const link = bareAddress(text.slice(at, stop));
          output += link === null ? text.slice(at, stop) : link;
          // The marks in a link are its own; those left as text count.
          for (; link !== null && run < runs.length && runs[run].at < stop; run += 1) {
            const left = runs[run].at + runs[run].length - stop;
            if (left > 0) {
              runs[run] = { at: stop, length: left, mark: runs[run].mark, counts: false, within: 0 };
              break;
            }
          }
          if (stop === end) { return output; }
          next.lastIndex = stop;
          const found = next.exec(text);
          if (!found || found.index + found[0].length >= end) { return output + text.slice(stop, end); }
          at = found.index;
          output += text.slice(stop, at);
        }
      });
      // A line break: the spaces that end a paragraph line before a new
      // line (mdParagraphText()).
      value = mdLineBreakSpaces(value, function (spaces) {
        return token(spaces, '<br>');
      });
      return html(emphasis(value, 0));
    } catch (error) {
      return escapeHtml(text);
    }
  }

  function mdRenderBlock(level, block, index, mapped) {
    const attr = mapped ? mdAttr('data-md-block', String(index)) : '';
    if (block.kind === 'code') {
      return '<pre' + attr + '><code' + (block.language ? mdAttr('class', 'language-' + block.language) : '') + '>' + escapeHtml(block.code) + '</code></pre>';
    }
    if (block.kind === 'heading') {
      return '<h' + block.level + attr + '>' + mdRenderInline(block.text) + '</h' + block.level + '>';
    }
    if (block.kind === 'rule') {
      return '<hr' + attr + '>';
    }
    if (block.kind === 'table') {
      const header = block.rows[0].cells;
      return '<table' + attr + '><thead>' + block.rows.map(function (row, rowIndex) {
        const tag = rowIndex === 0 ? 'th' : 'td';
        const cells = header.map(function (_, cellIndex) {
          return '<' + tag + '>' + mdRenderInline(row.cells[cellIndex] || '') + '</' + tag + '>';
        }).join('');
        return '<tr' + (mapped ? mdAttr('data-md-row', String(rowIndex)) : '') + '>' + cells + '</tr>' + (rowIndex === 0 ? '</thead><tbody>' : '');
      }).join('') + '</tbody></table>';
    }
    if (block.kind === 'quote') {
      return '<blockquote' + attr + '>' + mdRenderLevel(block.inner, mapped) + '</blockquote>';
    }
    if (block.kind === 'ul' || block.kind === 'ol') {
      return mdRenderList(block, 0, attr, mapped);
    }
    if (block.kind === 'protected') {
      return '<div class="editor-protected-block" contenteditable="false"' + attr + '>' +
        '<span class="editor-protected-label">Imported HTML. Edit it in Markdown mode.</span>' +
        mdRenderMarkdown(level.content.slice(block.start, block.end).join('\n')) + '</div>';
    }
    return '<p' + attr + '>' + mdRenderInline(block.text) + '</p>';
  }

  // bms_markdown_list_html(): list number list of a list block, with the
  // lists nested under each item. In the pane, each item carries its number
  // in the block, which counts its items in the order of their lines.
  function mdRenderList(block, list, attr, mapped) {
    const tag = block.lists[list].ordered ? 'ol' : 'ul';
    const start = block.lists[list].ordered && block.lists[list].start !== '1' ? mdAttr('start', block.lists[list].start) : '';
    return '<' + tag + attr + start + '>' + block.lists[list].items.map(function (index) {
      return '<li' + (mapped ? mdAttr('data-md-item', String(index)) : '') + '>' + mdRenderInline(block.items[index].text) +
        block.items[index].lists.map(function (nested) { return mdRenderList(block, nested, '', mapped); }).join('') + '</li>';
    }).join('') + '</' + tag + '>';
  }

  function mdRenderLevel(level, mapped) {
    return level.blocks.map(function (block, index) {
      return mdRenderBlock(level, block, index, mapped);
    }).join('\n');
  }

  // The HTML for the Preview pane and for pasted Markdown. The lines as
  // written, which a line break is read from, keep each non-breaking space
  // as a tab, which the tidying of imported images reads as a space, so
  // both keep the same lines (bms_markdown_render()). Both passes leave
  // code as typed.
  function mdRenderMarkdown(markdown) {
    const text = String(markdown || '').replace(/\r\n?/g, '\n');
    const code = mdCodeRanges(text.split('\n'));
    const lines = mdOutsideCode(text, code, function (value) {
      return mdNormalizeImportedImages(mdNormalizeSpacing(value));
    }).split('\n');
    return mdRenderLevel(mdBuildLevel(mdOutsideCode(text, code, function (value) {
      return mdNormalizeImportedImages(mdNormalizeSpacing(value, '\t'));
    }).split('\n'), lines), false);
  }

  function markdownToHtml(markdown) {
    return mdRenderMarkdown(markdown);
  }

  // What each element of the pane looked like when it was rendered, so the
  // elements that were not edited can be told apart.
  function mdCaptureSignatures(level, container) {
    Array.from(container.children).forEach(function (node) {
      const attribute = node.getAttribute('data-md-block');
      const block = attribute !== null && /^\d+$/.test(attribute) ? level.blocks[Number(attribute)] : null;
      if (!block || block.sig !== undefined) { return; }
      block.sig = node.outerHTML;
      if (block.kind === 'ul' || block.kind === 'ol') {
        node.querySelectorAll('li[data-md-item]').forEach(function (item) {
          const itemIndex = Number(item.getAttribute('data-md-item'));
          if (block.items[itemIndex]) { block.items[itemIndex].sig = mdItemSignature(item); }
        });
      } else if (block.kind === 'table') {
        node.querySelectorAll('tr[data-md-row]').forEach(function (row) {
          const rowIndex = Number(row.getAttribute('data-md-row'));
          if (block.rows[rowIndex]) { block.rows[rowIndex].sig = row.outerHTML; }
        });
      } else if (block.kind === 'quote') {
        mdCaptureSignatures(block.inner, node);
      }
    });
  }

  // From the pane back to Markdown. A line written as it stood in the body
  // is raw; any other line is at the level being written and gets the >
  // marker of each quote it is in. Each line also carries content, what it
  // reads as at the level being written.

  function mdRawLine(level, index) {
    return { text: level.raw[index], raw: true, index: index, content: level.content[index] };
  }

  function mdRawLines(level, start, end) {
    const lines = [];
    for (let i = start; i < end; i += 1) {
      lines.push(mdRawLine(level, i));
    }
    return lines;
  }

  function mdNewLine(text) {
    return { text: text, raw: false, content: text };
  }

  function mdIsBlockNode(node) {
    return node.nodeType === Node.ELEMENT_NODE && MD_BLOCK_TAGS.indexOf(node.tagName.toLowerCase()) !== -1;
  }

  function mdNodeIsEmpty(node) {
    if (node.nodeType === Node.TEXT_NODE) {
      return (node.nodeValue || '').replace(/[\s\u00A0]+/g, '') === '';
    }
    if (node.nodeType !== Node.ELEMENT_NODE) { return true; }
    if (/^(hr|img|audio|video)$/i.test(node.tagName) || node.classList.contains('editor-protected-block')) { return false; }
    if (node.querySelector('hr, img, audio, video, .editor-protected-block')) { return false; }
    return (node.textContent || '').replace(/[\s\u00A0]+/g, '') === '';
  }

  // The elements a paragraph can hold in the pane that are blocks of their
  // own in Markdown.
  const MD_HELD_BLOCKS = 'p, ul, ol, table, pre, blockquote, hr, figure, h1, h2, h3, h4, h5, h6, .editor-protected-block';

  function mdHoldsBlocks(node) {
    return node.nodeType === Node.ELEMENT_NODE && node.tagName !== 'A' && (/^(p|h[1-6])$/i.test(node.tagName) || !mdIsBlockNode(node)) && node.querySelector(MD_HELD_BLOCKS) !== null;
  }

  // nodes with each paragraph, heading, or inline element that holds blocks
  // replaced by what it holds, as Bullets, Numbers, and a paste can leave
  // them. null stands at each end of what a paragraph held.
  function mdLifted(nodes) {
    const lifted = [];
    nodes.forEach(function (node) {
      if (!mdHoldsBlocks(node)) {
        lifted.push(node);
        return;
      }
      const held = mdLifted(Array.from(node.childNodes));
      if (mdIsBlockNode(node)) {
        lifted.push.apply(lifted, [null].concat(held, [null]));
        return;
      }
      const marks = /^(strong|b|em|i)$/i.test(node.tagName);
      held.forEach(function (child) { lifted.push(marks && child ? mdMarked(child, node) : child); });
    });
    return lifted;
  }

  // A copy of node with mark, a bold or italic element, around its text: in
  // a block, around the text of each block, list item, or table cell in it
  // that holds no other.
  function mdMarked(node, mark) {
    const inBlocks = MD_BLOCK_TAGS.concat(MD_SPACED_TAGS).join(', ');
    const holder = document.createElement('div');
    holder.appendChild(node.cloneNode(true));
    const blocks = Array.from(holder.querySelectorAll(inBlocks));
    (blocks.length ? blocks : [holder]).forEach(function (block) {
      if (/^(pre|hr)$/i.test(block.tagName) || block.querySelector(inBlocks) || mdNodeIsEmpty(block)) { return; }
      const inner = mark.cloneNode(false);
      inner.removeAttribute('data-md');
      inner.append.apply(inner, Array.from(block.childNodes));
      block.appendChild(inner);
    });
    return holder.firstChild;
  }

  // The children of a container: each block element on its own, and each run
  // of text and inline elements between them as one paragraph.
  function mdEntries(container) {
    const entries = [];
    let run = null;
    mdLifted(Array.from(container.childNodes)).forEach(function (child) {
      if (child === null) {
        run = null;
        return;
      }
      if (mdIsBlockNode(child)) {
        run = null;
        entries.push({ el: child, nodes: [child] });
        return;
      }
      if (child.nodeType !== Node.ELEMENT_NODE && child.nodeType !== Node.TEXT_NODE) { return; }
      if (!run) {
        run = [];
        entries.push({ el: null, nodes: run });
      }
      run.push(child);
    });
    return entries;
  }

  function mdEntryIsEmpty(entry) {
    return entry.nodes.every(mdNodeIsEmpty);
  }

  // The Markdown an inline element was rendered from, when it still looks
  // exactly as that Markdown renders it.
  const mdRenderedInline = {};

  function mdUnchangedSource(node) {
    const written = node.getAttribute('data-md');
    if (written === null) { return null; }
    if (!Object.prototype.hasOwnProperty.call(mdRenderedInline, written)) {
      const template = document.createElement('template');
      template.innerHTML = mdRenderInline(written);
      const nodes = template.content.childNodes;
      mdRenderedInline[written] = nodes.length === 1 && nodes[0].nodeType === Node.ELEMENT_NODE ? nodes[0].outerHTML : '';
    }
    return mdRenderedInline[written] === node.outerHTML ? written : null;
  }

  // content between two marks, which stand inside the spaces and the line
  // breaks at its ends, typed ones (MD_HARD_BREAK) included: marks around
  // those would show. Text with nothing else gets none. A mark that was
  // written with a space inside it, in written, keeps it: it can be a sign of
  // the text, as in "5 * 3 and 4 * 2".
  function mdWrapMarker(content, marker, written) {
    const blank = /[\s\u0000]/;
    const source = written || '';
    const inside = source.replace(/^(\*{1,2}|_{1,2})([^]*)\1$/, '$2');
    const keeps = inside !== source && /\S/.test(inside);
    const before = keeps && /^[ \t]/.test(inside) && /^[ \t]/.test(content);
    const after = keeps && /^[ \t]/.test(inside.slice(-1)) && /^[ \t]/.test(content.slice(-1));
    let start = 0;
    let end = content.length;
    while (start < end && blank.test(content.charAt(start))) { start += 1; }
    while (end > start && blank.test(content.charAt(end - 1))) { end -= 1; }
    if (start === end) { return content; }
    if (before) { start = 0; }
    if (after) { end = content.length; }
    return content.slice(0, start) + marker + content.slice(start, end) + marker + content.slice(end);
  }

  function mdLinkParts(written) {
    const value = written || '';
    let match = value.match(MD_IMAGE_WHOLE);
    if (match) { return { target: match[2], title: match[3] }; }
    match = value.match(MD_LINK_WHOLE);
    if (match) { return { target: match[2], title: match[3] }; }
    if (/^https?:\/\//i.test(value)) { return { target: value, title: undefined }; }
    if (/^<img\b/i.test(value)) { return { target: mdImageSourceFromAttributes(value), title: mdAttributeValue(value, 'title') || undefined }; }
    return null;
  }

  // The target to write for an edited link, image, or media link: as it was
  // written while it still points where it did, else where it points now.
  function mdTarget(node, attribute, written) {
    const current = node.getAttribute(attribute) || '';
    const parts = mdLinkParts(written);
    if (parts && parts.target) {
      const target = mdCleanUrl(mdAngleUrl(mdTrim(mdOneLine(parts.target))));
      // A player's address can differ from the one written (mdPlayerUrl()).
      if (target === current || (/^(?:AUDIO|VIDEO|SOURCE)$/.test(node.tagName) && mdPlayerUrl(target) === current)) {
        return parts.target;
      }
    }
    return (current || '#').replace(/ /g, '%20').replace(/\)/g, '%29');
  }

  // The address the Link button stores: as the owner typed it, with
  // whitespace and parentheses percent-encoded, so the Markdown link stays
  // one link. Never # unless # was typed. '' when nothing was typed.
  function linkButtonTarget(typed) {
    return String(typed === null || typeof typed === 'undefined' ? '' : typed).trim().replace(/[\s()]/g, function (character) {
      return character === '(' ? '%28' : (character === ')' ? '%29' : encodeURIComponent(character));
    });
  }

  // The Link button in the Visual pane: the selection becomes a link, or,
  // with nothing selected, the address is put in as a link to itself. Each
  // link made points where the public page will point (mdCleanUrl(), which
  // may be #), and carries the Markdown it stands for in data-md, so the
  // address is stored as typed (mdTarget()).
  function createLinkAtSelection(visual, target) {
    const marker = 'https://bonumark.invalid/link-' + Date.now().toString(36) + Math.random().toString(36).slice(2);
    const selection = window.getSelection();
    if (!selection || !selection.rangeCount || selection.isCollapsed || !selectionInside(visual)) {
      editPane(visual.closest('[data-bonumark-editor]'), visual, function (pane, range) {
        insertHtmlAt(range, '<a' + mdAttr('href', marker) + '>' + escapeHtml(target) + '</a>');
      });
    } else {
      document.execCommand('createLink', false, marker);
    }
    const href = mdCleanUrl(target);
    visual.querySelectorAll('a[href="' + marker + '"]').forEach(function (link) {
      link.setAttribute('href', href);
      link.setAttribute('data-md', '[' + mdTrim(mdMarkedText(Array.from(link.childNodes), true)) + '](' + target + ')');
    });
  }

  function mdTitle(node, written) {
    if (!node.hasAttribute('title')) { return ''; }
    const title = withoutCodeMarks(node.getAttribute('title').replace(/"/g, ''));
    const parts = mdLinkParts(written);
    if (title === '' && !(parts && parts.title === '')) { return ''; }
    return ' "' + title + '"';
  }

  // The elements whose text bms_html_block_spaces() keeps apart from the
  // text beside it: blocks, list items, table cells, and line breaks.
  const MD_TEXT_BLOCK_TAGS = /^(address|article|aside|blockquote|br|caption|dd|details|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|summary|table|tbody|td|tfoot|th|thead|tr|ul)$/i;

  // The text of a node, with a space between the text of two blocks, list
  // items, table cells, or lines where nothing else separates them, as
  // bms_html_block_spaces() gives it on the server: "<li>a</li><li>b</li>"
  // reads "a b", not "ab". With withoutLabels, the label the Visual pane
  // puts on imported HTML is left out.
  function mdSpacedText(node, withoutLabels) {
    let text = '';
    let apart = false;
    (function walk(parent) {
      Array.from(parent.childNodes).forEach(function (child) {
        if (child.nodeType === Node.TEXT_NODE) {
          const value = child.nodeValue || '';
          if (value === '') { return; }
          if (apart && /\S$/.test(text) && /^\S/.test(value)) { text += ' '; }
          text += value;
          apart = false;
          return;
        }
        if (child.nodeType !== Node.ELEMENT_NODE) { return; }
        if (withoutLabels && child.classList.contains('editor-protected-label')) { return; }
        const block = MD_TEXT_BLOCK_TAGS.test(child.tagName);
        apart = apart || block;
        walk(child);
        apart = apart || block;
      });
    })(node);
    return text;
  }

  // The elements of MD_TEXT_BLOCK_TAGS that have no block of their own in
  // Markdown: read in a line, their text is kept apart by a space.
  const MD_SPACED_TAGS = ['caption', 'dd', 'dt', 'summary', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr'];

  // The Markdown of nodes read in a row, with a space between the text of
  // an element of MD_SPACED_TAGS and the text beside it where nothing else
  // separates them: "<dt>Term</dt><dd>Text</dd>" reads "Term Text".
  function mdInlineNodes(nodes, singleLine) {
    let markdown = '';
    let apart = false;
    nodes.forEach(function (node) {
      const value = mdInline(node, singleLine);
      if (value === '') { return; }
      const spaced = node.nodeType === Node.ELEMENT_NODE && MD_SPACED_TAGS.indexOf(node.tagName.toLowerCase()) !== -1;
      if ((apart || spaced) && /[^\s\u0000]$/.test(markdown) && /^[^\s\u0000]/.test(value)) { markdown += ' '; }
      markdown += value;
      apart = spaced;
    });
    return markdown;
  }

  function mdInlineChildren(node, singleLine) {
    return mdInlineNodes(Array.from(node.childNodes), singleLine);
  }

  // The marks of bold and italic text written with underscores, held as
  // these characters, which no text holds, until the text beside them is
  // known (mdInlineText()).
  const MD_ITALIC_OPEN = '\uFDD0';
  const MD_ITALIC_CLOSE = '\uFDD1';
  const MD_BOLD_OPEN = '\uFDD2';
  const MD_BOLD_CLOSE = '\uFDD3';
  const MD_HELD_MARKS = /[\uFDD0-\uFDD3]/g;

  // mdWrapMarker() with one of those characters at the start, and the one
  // for the end at the end.
  function mdHoldMarks(content, opening, closing, written) {
    const held = mdWrapMarker(content, opening, written);
    const at = held.lastIndexOf(opening);
    return at === -1 ? held : held.slice(0, at) + closing + held.slice(at + 1);
  }

  function mdHeldMark(character, mark) {
    return mark.repeat(character === MD_BOLD_OPEN || character === MD_BOLD_CLOSE ? 2 : 1);
  }

  // A copy of nodes with links put in another way of writing the same
  // address: instead(link) gives the element for one, or null to leave it.
  // nodes themselves where it leaves them all.
  function mdRewrittenLinks(nodes, instead) {
    if (!nodes.some(function (node) { return node.nodeType === Node.ELEMENT_NODE && (node.tagName === 'A' || node.querySelector('a')); })) { return nodes; }
    const holder = document.createElement('div');
    nodes.forEach(function (node) { holder.appendChild(node.cloneNode(true)); });
    let changed = false;
    holder.querySelectorAll('a').forEach(function (link) {
      const other = link.hasAttribute('title') || link.querySelector('img, audio, video, code') ? null : instead(link);
      if (!other) { return; }
      link.replaceWith(other);
      changed = true;
    });
    return changed ? Array.from(holder.childNodes) : nodes;
  }

  // The link that written reads as, where it has the text and the address of
  // link, or null.
  function mdLinkWritten(link, written) {
    const template = document.createElement('template');
    template.innerHTML = mdRenderInline(written);
    const read = template.content.firstChild;
    return template.content.childNodes.length === 1 && read.nodeName === 'A' && read.textContent === link.textContent
      && read.getAttribute('href') === link.getAttribute('href') ? read : null;
  }

  // A link that shows its own address, all of it made bold or italic in the
  // pane, as the address in its marks, to be written **address**: in a
  // link's label, the marks in the address itself would count.
  function mdMarkedAddress(link) {
    const marks = Array.from(new Set(mdShown([link]).match(MD_SHOWN_MARKS)));
    if (marks.length !== 1 || marks[0].length < 3 || mdUnchangedSource(link) !== null) { return null; }
    let marked = mdLinkWritten(link, link.textContent);
    ['em', 'strong'].forEach(function (tag) {
      if (!marked || marks[0].indexOf(tag === 'em' ? 'i' : 'b') === -1) { return; }
      const around = document.createElement(tag);
      around.appendChild(marked);
      marked = around;
    });
    return marked;
  }

  // nodes with each bare address in their bold and italic text, or right
  // before it, as a link with the address as its label, which ends where it
  // says and not at the next space: those that are links in the pane, and
  // those typed since.
  function mdLabelledAddresses(nodes) {
    function labelled(link) { return mdLinkWritten(link, '[' + link.textContent + '](' + link.textContent + ')'); }
    const marks = 'strong, b, em, i';
    if (!nodes.some(function (node) { return node.nodeType === Node.ELEMENT_NODE && (node.matches(marks) || node.querySelector(marks)); })) { return nodes; }
    const holder = document.createElement('div');
    nodes.forEach(function (node) { holder.appendChild(node.cloneNode(true)); });
    // Whether node is marked, or something marked follows it without a space.
    function meetsMark(node) {
      if (paneElement(node).closest(marks)) { return true; }
      for (let at = node; at !== holder; at = at.parentNode) {
        for (let next = at.nextSibling; next; next = next.nextSibling) {
          if (next.nodeType === Node.ELEMENT_NODE && next.matches(marks)) { return /^\S/.test(next.textContent); }
          if (/\s/.test(next.textContent) || /^(BR|IMG|AUDIO|VIDEO|CODE)$/.test(next.nodeName)) { return false; }
        }
      }
      return false;
    }
    let changed = false;
    holder.querySelectorAll('a').forEach(function (link) {
      const written = link.hasAttribute('title') || link.querySelector('img, audio, video, code') ? null : mdUnchangedSource(link);
      const other = written === null || written.charAt(0) === '[' || !meetsMark(link) ? null : labelled(link);
      if (!other) { return; }
      link.replaceWith(other);
      changed = true;
    });
    const texts = [];
    const walker = document.createTreeWalker(holder, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) { texts.push(walker.currentNode); }
    texts.forEach(function (node) {
      if (node.parentElement.closest('a, code') || !meetsMark(node)) { return; }
      // A space typed last is one that does not break, and no part of an address.
      const data = node.data.replace(/\u00A0/g, ' ');
      const marked = node.parentElement.closest(marks) !== null;
      const text = document.createElement('div');
      let html = '';
      let last = 0;
      data.replace(MD_BARE_ADDRESSES, function (address, offset) {
        if (!marked && offset + address.length < data.length) { return address; }
        html += escapeHtml(data.slice(last, offset)) + mdRenderInline(address);
        last = offset + address.length;
        return address;
      });
      text.innerHTML = html + escapeHtml(data.slice(last));
      const links = Array.from(text.querySelectorAll('a')).map(function (link) { return [link, labelled(link)]; });
      if (!links.length || !links.every(function (pair) { return pair[1]; }) || text.textContent !== data) { return; }
      links.forEach(function (pair) { pair[0].replaceWith(pair[1]); });
      node.replaceWith.apply(node, Array.from(text.childNodes));
      changed = true;
    });
    return changed ? Array.from(holder.childNodes) : nodes;
  }

  // The addresses in a text that was typed, as Markdown reads them: where each
  // begins and ends, its link, which holds nothing yet, and whether Markdown
  // can write that with its address as its text (labels). The last one comes
  // first, so that a change at one leaves the places of the others.
  function mdTypedAddresses(text) {
    const found = [];
    text.replace(/\u00A0/g, ' ').replace(MD_BARE_ADDRESSES, function (address, offset) {
      const template = document.createElement('template');
      template.innerHTML = mdRenderInline(address);
      const read = template.content.firstChild;
      const shown = read && read.nodeName === 'A' ? read.textContent : '';
      if (shown === '' || address.indexOf(shown) !== 0) { return address; }
      const link = read.cloneNode(false);
      link.removeAttribute('data-md');
      found.unshift({ from: offset, to: offset + shown.length, link: link, labels: mdLinkWritten(read, '[' + shown + '](' + shown + ')') !== null });
      return address;
    });
    return found;
  }

  // nodes with each address that was typed, and that bold or italics begin or
  // end in, as a link around all of it.
  function mdAddressesOverMarks(nodes) {
    const marks = 'strong, b, em, i';
    const holder = document.createElement('div');
    nodes.forEach(function (node) { holder.appendChild(node.cloneNode(true)); });
    // The texts that stand side by side, with nothing but marks between them.
    const runs = [[]];
    (function walk(parent) {
      Array.from(parent.childNodes).forEach(function (node) {
        if (node.nodeType === Node.TEXT_NODE) {
          if (node.length) { runs[runs.length - 1].push(node); }
        } else if (node.nodeType === Node.ELEMENT_NODE && (node.matches(marks) || node.nodeName === 'SPAN')) {
          walk(node);
        } else {
          runs.push([]);
        }
      });
    })(holder);
    let changed = false;
    runs.forEach(function (texts) {
      // The text that holds the letter at a place in the run, and where in it.
      function at(place) {
        const index = texts.findIndex(function (node) {
          if (place < node.length) { return true; }
          place -= node.length;
          return false;
        });
        return [texts[index], place];
      }
      mdTypedAddresses(texts.map(function (node) { return node.data; }).join('')).forEach(function (address) {
        const from = at(address.from);
        const to = at(address.to - 1);
        if (from[0] === to[0] || !address.labels) { return; }
        const range = document.createRange();
        range.setStart(from[0], from[1]);
        range.setEnd(to[0], to[1] + 1);
        address.link.appendChild(range.extractContents());
        range.insertNode(address.link);
        changed = true;
      });
    });
    return changed ? Array.from(holder.childNodes) : nodes;
  }

  // Whether bold or italic text in nodes was made or changed in the pane. A
  // link's text is written by itself.
  function mdMarksChanged(nodes) {
    return nodes.some(function (node) {
      if (node.nodeType !== Node.ELEMENT_NODE || node.tagName === 'A') { return false; }
      if (/^(STRONG|B|EM|I)$/.test(node.tagName)) { return mdUnchangedSource(node) === null; }
      return mdMarksChanged(Array.from(node.childNodes));
    });
  }

  // Whether node, italic text, is a part of bold text written with asterisks:
  // bold text holds none, so the italic text is written with underscores.
  // Where all of the bold text is italic, "***text***" reads right.
  function mdInStarredBold(node) {
    const around = node.parentElement ? node.parentElement.closest('strong, b, a') : null;
    return around !== null && around.tagName !== 'A' && (around.getAttribute('data-md') || '').indexOf('__') !== 0
      && (around.textContent || '').trim() !== (node.textContent || '').trim();
  }

  // The Markdown of the nodes of one line or paragraph. An address that is
  // bold or italic as a whole is written in its marks, where that reads as it
  // shows (mdMarkedAddress()). Where a bare address would take in the marks
  // around it, as when something is typed right after them, so that they would
  // show, it is written as a link (mdLabelledAddresses()). Where they show
  // all the same, as with "https://" alone in bold, all of the address is one
  // (mdAddressesOverMarks()).
  function mdInlineText(nodes, singleLine) {
    const marked = mdRewrittenLinks(nodes, mdMarkedAddress);
    if (marked !== nodes) {
      const markdown = mdMarkedText(marked, singleLine);
      if (mdShownOf(markdown) === mdShown(nodes)) { return markdown; }
    }
    const written = mdMarkedText(nodes, singleLine);
    if (!/https?:\/\//i.test(written) || !/[*_]/.test(written)) { return written; }
    // Letters typed on to an address become a part of it, as before. One that
    // the letters before it would keep from being a link is written as one.
    function letters(shown) { return shown.replace(/<a>/g, ''); }
    function links(shown) { return shown.split('<a>').length; }
    const shown = mdShown(nodes);
    const read = mdShownOf(written);
    if (letters(read) === letters(shown) && links(read) >= links(shown)) { return written; }
    const labelled = mdLabelledAddresses(nodes);
    if (labelled !== nodes) {
      const markdown = mdMarkedText(labelled, singleLine);
      if (letters(mdShownOf(markdown)) === letters(shown)) { return markdown; }
    }
    const whole = letters(read) === letters(shown) ? nodes : mdAddressesOverMarks(nodes);
    const markdown = whole === nodes ? written : mdInlineText(whole, singleLine);
    return letters(mdShownOf(markdown)) === letters(shown) ? markdown : written;
  }

  // nodes with a space before each link, and each player, that is right after
  // a "!": side by side the two read as a picture, and Markdown has no other
  // way to write them. nodes themselves where there is none. A picture has a
  // "!" of its own, and marks between the two keep them apart.
  function mdLinksApart(nodes) {
    const links = 'a, audio, video';
    if (!nodes.some(function (node) { return (node.textContent || '').indexOf('!') !== -1; })
      || !nodes.some(function (node) { return node.nodeType === Node.ELEMENT_NODE && (node.matches(links) || node.querySelector(links)); })) { return nodes; }
    const holder = document.createElement('div');
    nodes.forEach(function (node) { holder.appendChild(node.cloneNode(true)); });
    // The last character of what is written before a node, or '' for a mark.
    let before = '';
    let changed = false;
    (function walk(parent) {
      Array.from(parent.childNodes).forEach(function (node) {
        if (node.nodeType === Node.TEXT_NODE) {
          before = node.data.slice(-1) || before;
          return;
        }
        const written = node.nodeType === Node.ELEMENT_NODE ? mdInline(node, true) : '';
        if (written === '') { return; }
        if (node.matches(links)) {
          if (before === '!' && written.charAt(0) === '[') {
            node.before(' ');
            changed = true;
          }
          before = written.slice(-1);
          return;
        }
        const tag = node.tagName.toLowerCase();
        const apart = /^(strong|b|em|i|code|img|br)$/.test(tag) || mdIsBlockNode(node) || MD_SPACED_TAGS.indexOf(tag) !== -1;
        before = apart ? '' : before;
        walk(node);
        before = apart ? '' : before;
      });
    })(holder);
    return changed ? Array.from(holder.childNodes) : nodes;
  }

  // The Markdown of nodes, with marks that read as they show. Bold and
  // italic text keeps the underscores it is written with while it reads with
  // them as the pane shows it, and italic text in bold text is written with
  // them. Where one comes to stand inside a word, or beside an underscore of
  // the text, it does not: then asterisks are written, for that text alone
  // where that will do. Bold text holds no asterisk, so italic text in it can
  // take all of them, with the bold text in pieces (mdStarred()). Where
  // asterisks in the text leave no way to write it, or the text typed is
  // Markdown of its own, a mark inside a word is left out, so it shows as no
  // underscore. Text whose marks nobody touched stays as it was written.
  function mdMarkedText(nodes, singleLine) {
    nodes = mdLinksApart(nodes);
    const held = mdInlineNodes(nodes, singleLine);
    if (held.search(MD_HELD_MARKS) === -1 && !mdMarksChanged(nodes)) { return held; }
    // Each mark, where it stands in the text written with underscores.
    const marks = [];
    const open = [];
    let written = '';
    let last = 0;
    held.replace(MD_HELD_MARKS, function (character, offset) {
      written += held.slice(last, offset);
      last = offset + 1;
      const mark = { from: written.length, to: 0, pair: null, inWord: false, beside: false };
      written += mdHeldMark(character, '_');
      mark.to = written.length;
      if (character === MD_ITALIC_OPEN || character === MD_BOLD_OPEN) {
        open.push(mark);
      } else {
        mark.pair = open.pop() || null;
      }
      marks.push(mark);
      return character;
    });
    written += held.slice(last);
    const shown = mdShown(nodes);
    if (mdShownOf(written) === shown) { return written; }

    written.replace(MD_WORD_UNDERSCORES, function (whole, before, run, offset) {
      const from = offset + before.length;
      marks.forEach(function (mark) {
        mark.inWord = mark.inWord || (mark.from < from + run.length && mark.to > from);
      });
      return whole;
    });
    marks.forEach(function (mark) {
      mark.beside = written.charAt(mark.from - 1) === '_' || written.charAt(mark.to) === '_';
      if (!mark.pair) { return; }
      mark.inWord = mark.pair.inWord = mark.inWord || mark.pair.inWord;
      mark.beside = mark.pair.beside = mark.beside || mark.pair.beside;
    });
    function rewritten(which, instead) {
      let index = 0;
      return held.replace(MD_HELD_MARKS, function (character) {
        const mark = marks[index];
        index += 1;
        return mdHeldMark(character, which(mark) ? instead : '_');
      });
    }
    function inWord(mark) { return mark.inWord; }
    // Each node with a mark inside a word, or whose changed marks do not read
    // as it shows, with all its marks asterisks, and the others as they are.
    function byNode() {
      let index = 0;
      return nodes.map(function (node) {
        const own = mdInline(node, singleLine);
        const count = (own.match(MD_HELD_MARKS) || []).length;
        index += count;
        const underscored = own.replace(MD_HELD_MARKS, function (character) { return mdHeldMark(character, '_'); });
        const starred = marks.slice(index - count, index).some(inWord) || (mdMarksChanged([node]) && mdShownOf(underscored) !== mdShown([node]));
        return starred ? mdStarred([node], singleLine) : underscored;
      }).join('');
    }
    const candidates = [
      rewritten(inWord, '*'),
      rewritten(function (mark) { return mark.inWord || mark.beside; }, '*'),
      byNode(),
      rewritten(function () { return true; }, '*'),
      mdStarred(nodes, singleLine)
    ];
    const reads = candidates.map(mdShownOf);
    for (let i = 0; i < candidates.length; i += 1) {
      if (reads[i] === shown) { return candidates[i]; }
    }
    // Something else in the line reads otherwise, such as bold text in code:
    // the first that keeps every character.
    const text = shown.replace(MD_SHOWN_MARKS, '');
    candidates.push(rewritten(inWord, ''));
    reads.push(mdShownOf(candidates[candidates.length - 1]));
    for (let i = 0; i < candidates.length; i += 1) {
      if (reads[i].replace(MD_SHOWN_MARKS, '') === text) { return candidates[i]; }
    }
    return candidates[0];
  }

  // What nodes show, without white space: each character after what it is
  // shown in, bold, italic, code, or a link, and each picture and player.
  // Code holds no marks of its own, so bold or italics put on a part of it
  // count for nothing.
  const MD_SHOWN_MARKS = /\u0001[bi]*\u0002/g;

  function mdShown(nodes) {
    let shown = '';
    (function walk(list, marks, inside) {
      list.forEach(function (node) {
        if (node.nodeType === Node.TEXT_NODE) {
          Array.from((node.nodeValue || '').replace(/[\s\u0000-\u0002]+/g, '')).forEach(function (character) {
            shown += '\u0001' + marks + '\u0002' + inside + character;
          });
          return;
        }
        if (node.nodeType !== Node.ELEMENT_NODE) { return; }
        const tag = node.tagName.toLowerCase();
        if (/^(img|audio|video)$/.test(tag)) {
          shown += '\u0001\u0002<' + tag + ' ' + (node.getAttribute('src') || '') + '>';
          return;
        }
        if (tag === 'script' || tag === 'style') { return; }
        const code = inside.indexOf('<code>') !== -1;
        const bold = marks.indexOf('b') !== -1 || (!code && (tag === 'strong' || tag === 'b'));
        const italic = marks.indexOf('i') !== -1 || (!code && (tag === 'em' || tag === 'i'));
        walk(Array.from(node.childNodes), (bold ? 'b' : '') + (italic ? 'i' : ''), tag === 'a' || tag === 'code' ? inside + '<' + tag + '>' : inside);
      });
    })(nodes, '', '');
    return shown;
  }

  function mdShownOf(markdown) {
    const template = document.createElement('template');
    template.innerHTML = mdRenderInline(markdown.replace(/\u0000/g, '  '));
    return mdShown(Array.from(template.content.childNodes));
  }

  // The Markdown of nodes with every bold and italic mark an asterisk, each
  // where the renderer reads it: italic text around the bold text in it, and
  // bold text in pieces where italic text begins or ends in it, as in
  // "**un*****believ*****able**".
  function mdStarred(nodes, singleLine) {
    const runs = [];
    function add(text, bold, italic) {
      if (text === '') { return; }
      const blank = /^\s*$/.test(text);
      const run = { text: text, bold: bold && !blank, italic: italic && !blank };
      const before = runs[runs.length - 1];
      if (before && before.bold === run.bold && before.italic === run.italic) {
        before.text += text;
      } else {
        runs.push(run);
      }
    }
    (function walk(list, bold, italic) {
      list.forEach(function (node) {
        const tag = node.nodeType === Node.ELEMENT_NODE ? node.tagName.toLowerCase() : '';
        if (tag === '' || /^(br|script|style|code|a|img|audio|video)$/.test(tag)) {
          add(mdInline(node, singleLine), bold, italic);
          return;
        }
        const apart = MD_SPACED_TAGS.indexOf(tag) !== -1 ? ' ' : (mdIsBlockNode(node) ? (singleLine ? ' ' : '\n') : '');
        add(apart, false, false);
        walk(Array.from(node.childNodes), bold || tag === 'strong' || tag === 'b', italic || tag === 'em' || tag === 'i');
        add(apart, false, false);
      });
    })(nodes, false, false);
    let markdown = '';
    let italics = '';
    runs.concat([{ text: '', bold: false, italic: false }]).forEach(function (run) {
      const text = run.bold ? mdWrapMarker(run.text, '**') : run.text;
      if (run.italic) {
        italics += text;
        return;
      }
      markdown += (italics === '' ? '' : mdWrapMarker(italics, '*')) + text;
      italics = '';
    });
    return markdown;
  }

  // A line break typed in the pane comes back as MD_HARD_BREAK and a new
  // line; a line break in the text as a new line alone.
  const MD_HARD_BREAK = '\u0000';

  function mdInline(node, singleLine) {
    if (node.nodeType === Node.TEXT_NODE) {
      const text = (node.nodeValue || '').replace(/\u00A0/g, ' ').replace(/[\u0000\uFDD0-\uFDD3]/g, '');
      return singleLine ? text.replace(/[ \t\n\r\f]+/g, ' ') : text.replace(/[ \t\r\f]+/g, ' ');
    }
    if (node.nodeType !== Node.ELEMENT_NODE) { return ''; }
    const tag = node.tagName.toLowerCase();
    if (tag === 'br') { return singleLine ? ' ' : MD_HARD_BREAK + '\n'; }
    if (tag === 'script' || tag === 'style') { return ''; }
    const unchanged = mdUnchangedSource(node);
    // A line break inside an unchanged element stays a line break.
    if (unchanged !== null) {
      const kept = mdLineBreakSpaces(unchanged, function () { return MD_HARD_BREAK; });
      if (/^(em|i)$/.test(tag) && kept.charAt(0) === '*' && mdInStarredBold(node)) {
        return MD_ITALIC_OPEN + kept.slice(1, -1) + MD_ITALIC_CLOSE;
      }
      if (kept.charAt(0) !== '_' || !/^(strong|b|em|i)$/.test(tag)) { return kept; }
      return tag === 'strong' || tag === 'b' ? MD_BOLD_OPEN + kept.slice(2, -2) + MD_BOLD_CLOSE : MD_ITALIC_OPEN + kept.slice(1, -1) + MD_ITALIC_CLOSE;
    }
    const written = node.getAttribute('data-md') || '';
    if (tag === 'strong' || tag === 'b') {
      const inner = mdInlineChildren(node, singleLine);
      return written.indexOf('__') === 0 ? mdHoldMarks(inner, MD_BOLD_OPEN, MD_BOLD_CLOSE, written) : mdWrapMarker(inner, '**', written);
    }
    if (tag === 'em' || tag === 'i') {
      const inner = mdInlineChildren(node, singleLine);
      return written.charAt(0) === '_' || mdInStarredBold(node) ? mdHoldMarks(inner, MD_ITALIC_OPEN, MD_ITALIC_CLOSE, written) : mdWrapMarker(inner, '*', written);
    }
    if (tag === 'code') {
      const code = mdSpacedText(node).replace(/\u00A0/g, ' ').replace(/`/g, '').replace(/[\r\n]+/g, ' ');
      return code === '' ? '' : '`' + code + '`';
    }
    if (tag === 'a') {
      // An address in a link's text is no link of its own.
      const label = mdTrim(mdMarkedText(Array.from(node.childNodes), true));
      const target = mdTarget(node, 'href', written);
      if (label === '') { return ''; }
      if (written !== '' && written.charAt(0) !== '[' && label === written) { return label; }
      return '[' + label + '](' + target + mdTitle(node, written) + ')';
    }
    if (tag === 'img') {
      const alt = withoutCodeMarks((node.getAttribute('alt') || '').replace(/[\]\r\n]/g, ' '));
      return '![' + alt + '](' + mdTarget(node, 'src', written) + mdTitle(node, written) + ')';
    }
    if (tag === 'audio' || tag === 'video') {
      const fallback = tag === 'audio' ? 'Audio' : 'Video';
      const label = (node.getAttribute('data-media-label') || fallback).replace(/[\[\]\r\n]/g, ' ').trim() || fallback;
      const source = node.querySelector('source');
      if (!node.getAttribute('src') && source) { node = source; }
      return '[' + label + '](' + mdTarget(node, 'src', written) + mdTitle(node, written) + ')';
    }
    if (mdIsBlockNode(node)) {
      const separator = singleLine ? ' ' : '\n';
      return separator + mdInlineChildren(node, singleLine) + separator;
    }
    return mdInlineChildren(node, singleLine);
  }

  // A heading, list item, or table cell is one line.
  function mdInlineLine(nodes) {
    return mdTrim(mdInlineText(nodes, true));
  }

  // nodes of a paragraph, in a list for each paragraph they make in Markdown.
  // Two line breaks after each other show an empty line, and only a new
  // paragraph has one there.
  function mdParagraphs(nodes) {
    if (!nodes.some(function (node) { return node.nodeType === Node.ELEMENT_NODE && (node.tagName === 'BR' || node.querySelector('br')); })) { return [nodes]; }
    const holder = document.createElement('div');
    nodes.forEach(function (node) { holder.appendChild(node.cloneNode(true)); });
    // The first and the last line break of each empty line between texts.
    const between = [];
    let breaks = null;
    paneLeaves(Array.from(holder.childNodes)).forEach(function (leaf) {
      if (leaf.nodeName === 'BR') {
        if (breaks) { breaks.push(leaf); }
        return;
      }
      if (leaf.nodeType === Node.TEXT_NODE && mdNodeIsEmpty(leaf)) { return; }
      if (breaks && breaks.length > 1) { between.push([breaks[0], breaks[breaks.length - 1]]); }
      breaks = [];
    });
    if (!between.length) { return [nodes]; }
    const range = document.createRange();
    return between.concat([null]).map(function (gap, index) {
      range.selectNodeContents(holder);
      if (index > 0) { range.setStartAfter(between[index - 1][1]); }
      if (gap) { range.setEndBefore(gap[0]); }
      return Array.from(range.cloneContents().childNodes);
    });
  }

  // A paragraph keeps its lines where no line after the first can start
  // another block, and is one line otherwise. A line break typed in the pane
  // is written as a hard break, two spaces at the end of the line.
  function mdParagraphLines(nodes) {
    const paragraphs = mdParagraphs(nodes);
    if (paragraphs.length > 1) {
      return paragraphs.map(mdParagraphLines).reduce(function (lines, more) { return lines.concat(lines.length && more.length ? [''] : [], more); }, []);
    }
    const parts = [];
    mdInlineText(nodes, false).split('\n').forEach(function (part) {
      const text = mdTrimSpaces(part.replace(/\u0000/g, ''));
      if (text !== '') { parts.push({ text: text, hard: part.indexOf(MD_HARD_BREAK) !== -1 }); }
    });
    const texts = parts.map(function (part) { return part.text; });
    for (let i = 1; i < texts.length; i += 1) {
      if (mdBreaksParagraph(texts, i, texts[i])) {
        return [texts.join(' ')];
      }
    }
    return parts.map(function (part, i) {
      return part.hard && i < parts.length - 1 ? part.text + '  ' : part.text;
    });
  }

  function mdIsList(node) {
    return node.nodeType === Node.ELEMENT_NODE && /^(ul|ol)$/i.test(node.tagName);
  }

  // What is in a list item, in the order it shows, each part on lines of its
  // own: its text, as the nodes that hold it, then a list or an item, then text
  // again, and so on. Only a list comes after an item's text as it is rendered.
  // When Bullets or Numbers is pressed on an item of a list in a list, the
  // browser leaves that item right in the one above, or its text after a list,
  // or puts all of it in one element, such as a span or bold.
  function mdItemParts(item) {
    const parts = [[]];
    Array.from(item.childNodes).forEach(function (node) {
      if (mdIsList(node) || node.nodeName === 'LI') {
        parts.push(node, []);
      } else if (node.nodeType !== Node.ELEMENT_NODE || !node.querySelector('ul, ol, li')) {
        parts[parts.length - 1].push(node);
      } else {
        mdItemParts(node).forEach(function (part) {
          if (!Array.isArray(part)) { parts.push(part, []); return; }
          const holder = node.cloneNode(false);
          holder.removeAttribute('data-md');
          part.forEach(function (inner) { holder.appendChild(inner.cloneNode(true)); });
          if (part.length) { parts[parts.length - 1].push(holder); }
        });
      }
    });
    return parts;
  }

  function mdListItemText(item) {
    return mdInlineLine(mdItemParts(item)[0]);
  }

  // A list item as it looks, without what comes after its own text.
  function mdItemSignature(item) {
    const copy = item.cloneNode(false);
    mdItemParts(item)[0].forEach(function (node) { copy.appendChild(node.cloneNode(true)); });
    return copy.outerHTML;
  }

  // The text of a code box, read as it shows. The browser can put text in
  // the box beside its code element, as when a paragraph is joined to it:
  // that text is code too, and a picture or a player joined with it is
  // written as its Markdown.
  function mdCodeText(pre) {
    const code = pre.querySelector('code') || pre;
    let text = '';
    function anyTextAfter(node) {
      for (let at = node; at !== pre; at = at.parentNode) {
        for (let next = at.nextSibling; next; next = next.nextSibling) {
          if (!mdNodeIsEmpty(next)) { return true; }
        }
      }
      return false;
    }
    function walk(node) {
      const children = Array.from(node.childNodes);
      children.forEach(function (child, index) {
        if (child.nodeType === Node.TEXT_NODE) {
          text += child.nodeValue || '';
          return;
        }
        if (child.nodeType !== Node.ELEMENT_NODE) { return; }
        const tag = child.tagName.toLowerCase();
        if (tag === 'br') {
          // The line break a browser keeps at the end of an edited block only holds a caret.
          const holdsCaret = index === children.length - 1 && (node === code || node === pre) && !anyTextAfter(child);
          if (!holdsCaret) { text += '\n'; }
          return;
        }
        if (/^(img|audio|video)$/.test(tag)) {
          text += mdInline(child, true);
          return;
        }
        if (/^(div|p|li|tr)$/.test(tag) && text !== '' && text.slice(-1) !== '\n') { text += '\n'; }
        if (/^t[dh]$/.test(tag) && /\S$/.test(text)) { text += ' '; }
        walk(child);
      });
    }
    walk(pre);
    return text.replace(/\u00A0/g, ' ');
  }

  function mdCodeLanguage(pre) {
    const code = pre.querySelector('code');
    const match = code ? (code.getAttribute('class') || '').match(/(?:^|\s)language-([A-Za-z0-9_-]+)/) : null;
    return match ? match[1] : '';
  }

  function mdTableCells(row) {
    return Array.from(row.children).filter(function (cell) {
      return /^t[hd]$/i.test(cell.tagName);
    });
  }

  // A table row as the renderer splits it: with a pipe at each end when the
  // row it replaces had one, when a cell at that end is empty, or when there
  // are fewer than two cells.
  function mdTableRow(cells, written) {
    const style = mdTrim(written || '| |');
    const few = cells.length < 2;
    const lead = few || style.charAt(0) === '|' || cells[0] === '';
    const trail = few || (style.length > 1 && style.slice(-1) === '|') || cells[cells.length - 1] === '';
    return (lead ? '| ' : '') + cells.join(' | ') + (trail ? ' |' : '');
  }

  function mdTableDivider(written, width) {
    const columns = written ? mdSplitRow(written) : [];
    const cells = [];
    for (let i = 0; i < Math.max(width, 2); i += 1) {
      cells.push(/^:?-{3,}:?$/.test(columns[i] || '') ? columns[i] : '---');
    }
    return '| ' + cells.join(' | ') + ' |';
  }

  function mdQuoteText(text) {
    return text === '' ? '>' : '> ' + text;
  }

  // The lines of a quote, from the lines of its inside: a raw line is the
  // line of the level the quote is in that it came from.
  function mdQuoteLines(level, block, lines) {
    return lines.map(function (line) {
      return line.raw ? mdRawLine(level, block.start + line.index) : mdNewLine(mdQuoteText(line.text));
    });
  }

  // Markdown for an element with no Markdown of its own to keep, such as
  // one the owner added, pasted, or changed into another kind of block.
  function mdBlockMarkdown(node) {
    const tag = node.tagName.toLowerCase();
    if (/^h[1-6]$/.test(tag)) {
      const text = mdInlineLine(Array.from(node.childNodes));
      return text === '' ? '' : '#'.repeat(Number(tag.slice(1))) + ' ' + text;
    }
    if (tag === 'p') {
      return mdHoldsBlocks(node) ? mdChildrenMarkdown(node) : mdParagraphLines(Array.from(node.childNodes)).join('\n');
    }
    if (tag === 'hr') {
      return '---';
    }
    if (tag === 'pre') {
      return '```' + mdCodeLanguage(node) + '\n' + mdCodeText(node) + '\n```';
    }
    if (tag === 'ul' || tag === 'ol' || tag === 'li') {
      return mdListLines(null, null, node).map(function (line) { return line.text; }).join('\n');
    }
    if (tag === 'table') {
      const rows = Array.from(node.querySelectorAll('tr')).map(function (row) {
        return mdTableCells(row).map(function (cell) { return mdInlineLine(Array.from(cell.childNodes)); });
      }).filter(function (cells) { return cells.length > 0; });
      if (!rows.length) { return ''; }
      return [mdTableRow(rows[0], '')].concat([mdTableDivider('', rows[0].length)], rows.slice(1).map(function (cells) {
        return mdTableRow(rows[0].map(function (_, index) { return cells[index] || ''; }), '');
      })).join('\n');
    }
    if (tag === 'blockquote') {
      return mdChildrenMarkdown(node).split('\n').filter(function (line, index, lines) {
        return lines.length > 1 || line !== '';
      }).map(mdQuoteText).join('\n');
    }
    if (tag === 'figure') {
      // A figure around a table, a quote, or a list is what it holds; one
      // around media is its first picture, player, or link to one.
      const body = node.cloneNode(true);
      const own = Array.from(body.querySelectorAll('figcaption')).filter(function (figcaption) { return figcaption.closest('figure') === body; });
      own.forEach(function (figcaption) { figcaption.remove(); });
      const media = body.querySelector('p, ul, ol, table, pre, blockquote, figure, h1, h2, h3, h4, h5, h6') ? null : body.querySelector('img, audio, video');
      const held = media ? mdInline(media.closest('a') || media, true) : mdChildrenMarkdown(body);
      const captionValue = own.length ? mdInlineLine(Array.from(own[0].childNodes)).replace(/\*/g, '') : '';
      return [held, captionValue ? '*' + captionValue + '*' : ''].filter(Boolean).join('\n\n');
    }
    return mdChildrenMarkdown(node);
  }

  function mdChildrenMarkdown(container) {
    return mdEntries(container).map(function (entry) {
      return entry.el ? mdBlockMarkdown(entry.el) : mdParagraphLines(entry.nodes).join('\n');
    }).filter(function (value) {
      return value.trim() !== '';
    }).join('\n\n');
  }

  function mdNewLines(entry) {
    const markdown = entry.el ? mdBlockMarkdown(entry.el) : mdParagraphLines(entry.nodes).join('\n');
    return markdown.trim() === '' ? [] : markdown.split('\n').map(mdNewLine);
  }

  function mdMarkedIndex(node, attribute, count, last, claimed) {
    const value = node.getAttribute(attribute);
    if (value === null || !/^\d+$/.test(value)) { return -1; }
    const index = Number(value);
    return index > last && index < count && !claimed[index] ? index : -1;
  }

  // The number an ol element of the pane starts at.
  function mdListStart(list) {
    const start = list.tagName.toLowerCase() === 'ol' ? mdTrim(list.getAttribute('start') || '') : '';
    return /^\d+$/.test(start) ? (start.replace(/^0+/, '') || '0') : '1';
  }

  // The marker of the item after one with marker in the same list: the same
  // bullet, or the next number with as many digits at least.
  function mdNextMarker(marker) {
    const match = marker.match(/^(\d+)([\s\S]*)$/);
    if (!match) { return marker; }
    const digits = match[1].split('');
    let i = digits.length - 1;
    while (i >= 0 && digits[i] === '9') {
      digits[i] = '0';
      i -= 1;
    }
    if (i < 0) { digits.unshift('1'); } else { digits[i] = String(Number(digits[i]) + 1); }
    return digits.join('') + match[2];
  }

  // The lines of a list of the pane (a ul, an ol, or a lone li), written so
  // that each item nests where it does in the pane, as mdParseList reads
  // the lines back. block is the list block the element was rendered from,
  // or null when there is no Markdown to keep.
  //
  // - An item that was not edited keeps its line, and an edited one its
  //   indentation, marker, and number, while that still nests the item
  //   where it is. One that would not is indented as the item before it in
  //   its list, or, first in its list, to the text of the item it is under.
  // - The first item of a numbered list gets the number the list starts at
  //   in the pane, so the list keeps its numbers.
  // - An added item gets the indentation and marker of the item before it
  //   in its list, with the next number, or, first in its list, "- " or the
  //   number the list starts at.
  // - An item with no text is left out, and the lists under it go under the
  //   item before it.
  // - What comes in an item after its own text (mdItemParts()) is written after
  //   it, in that order: another item and more text on the same level, and a
  //   list under the item before it.
  function mdListLines(level, block, list) {
    const lines = [];
    const claimed = {};
    let last = -1;
    // Each item written, with the item last written under it; root stands
    // for the outermost list. open holds the items a later item can nest
    // under, outermost first, as in mdParseList.
    const root = { child: null };
    const open = [];

    function lead(prefix) {
      return prefix.match(/^[ \t\n\x0B\f\r]*/)[0];
    }

    function place(prefix) {
      const item = mdListItem(prefix + 'x');
      let depth = open.length;
      while (depth && open[depth - 1].textColumn > item.indent) { depth -= 1; }
      return { depth: depth, parent: depth ? open[depth - 1] : root, item: item };
    }

    function write(original, unchanged, text, ordered, start, parent) {
      const previous = parent.child;
      const continues = previous !== null && previous.ordered === ordered;
      let prefix = original && original.ordered === ordered ? original.prefix : '';
      if (prefix === '' || place(prefix).parent !== parent) {
        let indent = '';
        if (previous) {
          indent = previous.lead;
        } else if (parent !== root) {
          indent = parent.lead + ' '.repeat(parent.textColumn - mdColumns(parent.lead, 0));
        }
        let marker = ordered ? start + '. ' : '- ';
        if (prefix !== '') {
          marker = prefix.slice(lead(prefix).length);
        } else if (continues) {
          marker = mdNextMarker(previous.marker);
        }
        prefix = indent + marker;
      }
      if (ordered && !continues) {
        const number = prefix.match(/^[ \t\n\x0B\f\r]*(\d+)/)[1];
        if ((number.replace(/^0+/, '') || '0') !== start) {
          prefix = lead(prefix) + start + prefix.slice(lead(prefix).length + number.length);
        }
      }
      const placed = place(prefix);
      const item = { lead: lead(prefix), marker: prefix.slice(lead(prefix).length), ordered: ordered, textColumn: placed.item.textColumn, child: null };
      open.length = placed.depth;
      open.push(item);
      parent.child = item;
      if (unchanged && prefix === original.prefix) {
        lines.push(mdRawLine(level, original.line));
      } else {
        lines.push(mdNewLine(prefix + (unchanged ? mdRtrim(level.content[original.line]).slice(original.prefix.length) : text)));
      }
      return item;
    }

    function walk(nodes, ordered, start, parent) {
      let previous = null;
      function add(text) {
        if (text !== '') { previous = write(null, false, text, ordered, start, parent); }
      }
      nodes.forEach(function visit(child) {
        if (child.nodeType === Node.TEXT_NODE) {
          add(mdTrim(mdInline(child, true)));
          return;
        }
        if (child.nodeType !== Node.ELEMENT_NODE) { return; }
        if (mdIsList(child)) {
          walk(Array.from(child.childNodes), child.tagName.toLowerCase() === 'ol', mdListStart(child), previous || parent);
          return;
        }
        const isItem = child.tagName.toLowerCase() === 'li';
        const index = block && isItem ? mdMarkedIndex(child, 'data-md-item', block.items.length, last, claimed) : -1;
        const original = index === -1 ? null : block.items[index];
        const unchanged = original !== null && mdItemSignature(child) === original.sig;
        const text = unchanged ? original.text : (isItem ? mdListItemText(child) : mdInlineLine([child]));
        if (text !== '') {
          if (original) {
            claimed[index] = true;
            last = index;
          }
          previous = write(original, unchanged, text, ordered, start, parent);
        }
        if (isItem) {
          mdItemParts(child).slice(1).forEach(function (part) {
            if (Array.isArray(part)) { add(mdInlineLine(part)); } else { visit(part); }
          });
        }
      });
    }

    if (list.tagName.toLowerCase() === 'li') {
      walk([list], false, '1', root);
    } else {
      walk(Array.from(list.childNodes), list.tagName.toLowerCase() === 'ol', mdListStart(list), root);
    }
    return lines;
  }

  function mdEditedTableLines(level, block, table) {
    const rows = Array.from(table.querySelectorAll('tr'));
    const headerCount = block.rows[0].cells.length;
    const lines = [];
    const claimed = {};
    let last = -1;
    rows.forEach(function (tr, position) {
      const index = mdMarkedIndex(tr, 'data-md-row', block.rows.length, last, claimed);
      const row = index === -1 ? null : block.rows[index];
      if (row) {
        claimed[index] = true;
        last = index;
      }
      const cells = mdTableCells(tr);
      if (row && tr.outerHTML === row.sig) {
        lines.push(mdRawLine(level, row.line));
      } else {
        const values = cells.map(function (cell) { return mdInlineLine(Array.from(cell.childNodes)); });
        if (row && index > 0 && row.cells.length > headerCount) {
          // Cells past the header's are not shown; keep them as written.
          Array.prototype.push.apply(values, row.cells.slice(headerCount));
        }
        lines.push(mdNewLine(mdTableRow(values, level.content[(row || block.rows[0]).line])));
      }
      if (position === 0) {
        lines.push(cells.length === headerCount
          ? mdRawLine(level, block.start + 1)
          : mdNewLine(mdTableDivider(level.content[block.start + 1], cells.length)));
      }
    });
    return lines;
  }

  // The lines of an edited block: each new line that reads as a line of the
  // block did, in the same order, is that line as written. read gives what a
  // line of the block reads as, from the line and its number.
  //
  // In a paragraph, where read trims each line, a changed line keeps the
  // indentation of the line it replaces, and the spaces of its line break,
  // when the paragraph keeps its number of lines. Typing next to a line break of a paragraph can make the
  // browser turn the break into a space. When the paragraph has fewer lines
  // than it had, a new line that ends or starts with a whole line of it,
  // after or before a space, is split there again where neither part can
  // start another block. A paragraph reads the same split at any space.
  //
  // The pane reads each non-breaking space as a space, so a line compares
  // the same way: code keeps them as typed (mdCodeRanges).
  function mdKeepLines(level, start, end, texts, read, paragraph) {
    const lines = [];
    let next = start;
    function find(test, from) {
      for (let k = next; k < end; k += 1) {
        const line = read(level.content[k], k).replace(/ /g, ' ');
        if (k >= from && line !== '' && test(line)) { return k; }
      }
      return -1;
    }
    function keep(k) {
      lines.push(mdRawLine(level, k));
      next = k + 1;
    }
    function continues(text) {
      return !mdBreaksParagraph([text], 0, text);
    }
    texts.forEach(function (text, index) {
      let k = find(function (line) { return line === text; }, start);
      if (k !== -1) {
        keep(k);
        return;
      }
      if (paragraph && texts.length < end - start) {
        k = find(function (line) {
          const head = text.slice(0, text.length - line.length - 1);
          return text.length > line.length + 1 && text.slice(-(line.length + 1)) === ' ' + line && (lines.length === 0 || continues(head));
        }, start + 1);
        if (k !== -1) {
          lines.push(mdNewLine(text.slice(0, text.length - read(level.content[k], k).length - 1)));
          keep(k);
          return;
        }
        k = find(function (line) { return text.indexOf(line + ' ') === 0 && continues(text.slice(line.length + 1)); }, start);
        if (k !== -1 && k + 1 < end) {
          keep(k);
          text = text.slice(read(level.content[k], k).length + 1);
        }
      }
      let lead = '';
      if (paragraph && texts.length === end - start) {
        lead = level.content[start + index].match(/^[ \t]*/)[0];
        // A line break keeps the spaces it was written with.
        const spaces = mdHardBreakSpaces(level.raw.slice(start, end), index);
        if (spaces && / {2}$/.test(text)) { text = text.slice(0, -2) + spaces; }
      }
      lines.push(mdNewLine(lead + text));
    });
    return lines;
  }

  // An unclosed fence runs to the end of its level, and stays unclosed
  // unless something is added after it (see mdAssemble). In a quote, a code
  // line reads without its trailing white space, as it is shown.
  function mdEditedCodeLines(level, block, pre) {
    const codeEnd = block.closed ? block.end - 1 : block.end;
    return [mdRawLine(level, block.start)]
      .concat(mdKeepLines(level, block.start + 1, codeEnd, mdCodeText(pre).split('\n'), level.quoted ? mdRtrim : mdSame, false))
      .concat(block.closed ? [mdRawLine(level, block.end - 1)] : []);
  }

  // Lines for an element that took the place of a block and differs from
  // it: what was not edited inside it is kept.
  function mdEditedBlockLines(level, block, node) {
    const tag = node.tagName.toLowerCase();
    if (block.kind === 'paragraph' && (tag === 'p' || tag === 'div')) {
      // A line reads trimmed, with two spaces where it ends in a line
      // break, as mdParagraphLines() writes it.
      const written = level.raw.slice(block.start, block.end);
      return mdKeepLines(level, block.start, block.end, mdParagraphLines(Array.from(node.childNodes)), function (line, k) {
        return mdTrim(line) + (mdHardBreakSpaces(written, k - block.start) ? '  ' : '');
      }, true);
    }
    if (block.kind === 'heading' && tag === 'h' + block.level) {
      const text = mdInlineLine(Array.from(node.childNodes));
      return text === '' ? [] : [mdNewLine(block.marker + text)];
    }
    if (block.kind === 'code' && tag === 'pre') {
      return mdEditedCodeLines(level, block, node);
    }
    if ((block.kind === 'ul' || block.kind === 'ol') && tag === block.kind) {
      return mdListLines(level, block, node);
    }
    if (block.kind === 'table' && tag === 'table') {
      return mdEditedTableLines(level, block, node);
    }
    if (block.kind === 'quote' && tag === 'blockquote') {
      return mdQuoteLines(level, block, mdMergeLevel(block.inner, node));
    }
    if (block.kind === 'rule' && tag === 'hr') {
      return mdRawLines(level, block.start, block.end);
    }
    return mdNewLines({ el: node, nodes: [node] });
  }

  // Each element of a container, with the block it stands for. An element
  // stands for the block it was rendered from while it carries that block's
  // number and comes after the elements before it, as typing and pasting
  // leave it; it is unchanged when it is exactly as rendered.
  function mdCollectPieces(level, container) {
    const pieces = [];
    const claimed = {};
    let last = -1;
    mdEntries(container).forEach(function (entry) {
      const index = entry.el ? mdMarkedIndex(entry.el, 'data-md-block', level.blocks.length, last, claimed) : -1;
      const block = index === -1 ? null : level.blocks[index];
      if (block && (block.kind === 'protected' || entry.el.outerHTML === block.sig)) {
        claimed[index] = true;
        last = index;
        pieces.push({ position: index, verbatim: true, block: block, lines: mdRawLines(level, block.start, block.end) });
        return;
      }
      if (mdEntryIsEmpty(entry)) { return; }
      if (block) {
        claimed[index] = true;
        last = index;
      }
      const lines = block ? mdEditedBlockLines(level, block, entry.el) : mdNewLines(entry);
      if (lines.length) {
        pieces.push({ position: block ? index : -1, verbatim: false, block: block, lines: lines });
      }
    });
    return pieces;
  }

  // The lines of a level from its pieces. Between two pieces that stand for
  // neighboring blocks, the lines between those blocks are kept; elsewhere a
  // blank line separates them. With exact false, a new piece is always
  // separated from its neighbors by at least one blank line.
  function mdAssemble(level, pieces, exact) {
    const blocks = level.blocks;
    if (!pieces.length) { return { lines: [], placed: [] }; }
    // A fence left open would take in what comes after it.
    pieces = pieces.map(function (piece, index) {
      if (index === pieces.length - 1 || !piece.block || piece.block.kind !== 'code' || piece.block.closed) { return piece; }
      return { position: piece.position, verbatim: false, block: piece.block, lines: piece.lines.concat([mdNewLine('```')]) };
    });
    let lines = blocks.length ? mdRawLines(level, 0, blocks[0].start) : [];
    const placed = [];
    let previous = null;
    pieces.forEach(function (piece) {
      if (previous) {
        let gap = null;
        if (previous.position !== -1 && piece.position === previous.position + 1) {
          const between = mdRawLines(level, blocks[previous.position].end, blocks[piece.position].start);
          if ((previous.verbatim && piece.verbatim) || between.length || exact) { gap = between; }
        }
        lines = lines.concat(gap || [mdNewLine('')]);
      }
      if (piece.verbatim) { placed.push({ position: piece.position, at: lines.length }); }
      lines = lines.concat(piece.lines);
      previous = piece;
    });
    if (blocks.length) {
      lines = lines.concat(mdRawLines(level, blocks[blocks.length - 1].end, level.raw.length));
    }
    return { lines: lines, placed: placed };
  }

  // True when every block kept as written still reads as the same blocks.
  function mdKeepsBlocks(level, assembled) {
    const parsed = mdParseBlocks(assembled.lines.map(function (line) {
      return mdNormalizeSpacing(line.content.replace(/\r$/, ''));
    }), { level: level.at.level, cells: level.at.cells });
    return assembled.placed.every(function (place) {
      const block = level.blocks[place.position];
      const shift = place.at - block.start;
      const size = block.end - block.start;
      const expected = level.parsed.filter(function (candidate) {
        return candidate.start >= block.start && candidate.end <= block.end;
      }).map(function (candidate) {
        return (candidate.start + shift) + ':' + (candidate.end + shift) + ':' + candidate.kind;
      }).join(',');
      const actual = parsed.filter(function (candidate) {
        return candidate.end > place.at && candidate.start < place.at + size;
      }).map(function (candidate) {
        return candidate.start + ':' + candidate.end + ':' + candidate.kind;
      }).join(',');
      return expected === actual;
    });
  }

  // The lines of a level from a container of the pane: with the spacing
  // the body had between its blocks where the blocks it keeps as written
  // still read the same that way, and with a blank line between each new
  // block and its neighbors where they would not.
  function mdMergeLevel(level, container) {
    const pieces = mdCollectPieces(level, container);
    const assembled = mdAssemble(level, pieces, true);
    return mdKeepsBlocks(level, assembled) ? assembled.lines : mdAssemble(level, pieces, false).lines;
  }

  function mdMergeVisual(documentLevel, visual) {
    return mdMergeLevel(documentLevel, visual).map(function (line) { return line.text; }).join('\n');
  }

  function stripUnsafeEditorNodes(holder) {
    holder.querySelectorAll('script, style, link, meta, iframe, object, embed, form, input, button, textarea, select').forEach(function (node) {
      node.remove();
    });
    holder.querySelectorAll('*').forEach(function (node) {
      const tag = node.tagName.toLowerCase();
      Array.from(node.attributes).forEach(function (attr) {
        const name = attr.name.toLowerCase();
        const keep =
          (tag === 'a' && (name === 'href' || name === 'title')) ||
          (tag === 'img' && (name === 'src' || name === 'alt' || name === 'title')) ||
          ((tag === 'audio' || tag === 'video' || tag === 'source') && (name === 'src' || name === 'controls' || name === 'preload' || name === 'data-media-label')) ||
          ((tag === 'th' || tag === 'td') && (name === 'colspan' || name === 'rowspan')) ||
          (tag === 'ol' && name === 'start') ||
          (tag === 'code' && name === 'class' && /^language-[A-Za-z0-9_-]+$/.test(attr.value));
        if (!keep) {
          node.removeAttribute(attr.name);
        }
      });
    });
  }

  // Markdown for pasted HTML.
  function htmlToMarkdown(html) {
    const template = document.createElement('template');
    template.innerHTML = String(html || '');
    // Google Docs puts all it copies in a bold element that says it is not bold.
    template.content.querySelectorAll('b[style], strong[style]').forEach(function (node) {
      if (/font-weight\s*:\s*(?:normal|400)\b/i.test(node.getAttribute('style'))) { node.replaceWith.apply(node, Array.from(node.childNodes)); }
    });
    stripUnsafeEditorNodes(template.content);
    return mdTrimPasted(mdChildrenMarkdown(template.content));
  }

  // Whether html is pictures alone, none with an address a page can show,
  // such as one that holds the picture itself.
  function holdsOnlyUnusablePictures(html) {
    const template = document.createElement('template');
    template.innerHTML = String(html);
    const pictures = Array.from(template.content.querySelectorAll('img'));
    return pictures.length > 0 && (template.content.textContent || '').trim() === ''
      && pictures.every(function (picture) { return mdCleanUrl(picture.getAttribute('src') || '') === '#'; });
  }

  // html without the pictures that hold themselves or are on the computer
  // they were copied from, as from Word: their whole address would go in the
  // text, where the page does not show it. left counts them.
  function withoutUnusablePictures(html) {
    const template = document.createElement('template');
    template.innerHTML = String(html);
    let left = 0;
    template.content.querySelectorAll('img').forEach(function (picture) {
      if (!/^\s*(?:data|blob|file|cid):/i.test(picture.getAttribute('src') || '')) { return; }
      left++;
      const link = picture.closest('a');
      picture.remove();
      // A link that held only the picture has nothing left to press.
      if (link && !link.textContent.trim() && !link.querySelector('img')) { link.remove(); }
    });
    return { html: left > 0 ? template.innerHTML : String(html), left: left };
  }

  const visualEdits = new WeakMap();
  const visualDocuments = new WeakMap();

  function markVisualEdited(root) {
    visualEdits.set(root, true);
  }

  function clearVisualEdited(root) {
    visualEdits.delete(root);
  }

  // Renders the Visual pane from the Markdown field and remembers which
  // Markdown each element came from.
  function renderVisualPane(root, markdown) {
    const visual = root.querySelector('#visual-editor');
    if (!visual) { return; }
    const documentLevel = mdBuildDocument(markdown);
    visual.innerHTML = mdRenderLevel(documentLevel, true);
    mdCaptureSignatures(documentLevel, visual);
    visualDocuments.set(root, documentLevel);
    startPaneHistory(visual);
    paneCarets.delete(visual);
    clearVisualEdited(root);
  }

  // The Visual pane is written back only after the owner edits in it, and
  // then only what was edited changes.
  function syncVisualToMarkdown(root) {
    const textarea = root.querySelector('#body_markdown');
    const visual = root.querySelector('#visual-editor');
    if (!textarea || !visual || visualEdits.get(root) !== true) { return; }
    if ((root.getAttribute('data-current-mode') || 'visual') !== 'visual') { return; }
    const documentLevel = visualDocuments.get(root);
    textarea.value = documentLevel ? mdMergeVisual(documentLevel, visual) : htmlToMarkdown(visual.innerHTML);
    clearVisualEdited(root);
  }

  function updatePreview(root) {
    const textarea = root.querySelector('#body_markdown');
    const preview = root.querySelector('[data-editor-preview]');
    if (!textarea || !preview) { return; }
    syncVisualToMarkdown(root);
    preview.innerHTML = markdownToHtml(textarea.value);
    scheduleComposerViewportFill(root);
  }

  // The text of Markdown as the Visual pane shows it: rendered as the pane
  // renders it, read as mdSpacedText() reads the pane, without the label of
  // imported HTML. The last answer is kept, for the same Markdown.
  const mdShownTextCache = { markdown: null, text: '' };

  function mdShownText(markdown) {
    if (mdShownTextCache.markdown !== markdown) {
      const template = document.createElement('template');
      template.innerHTML = mdRenderLevel(mdBuildDocument(markdown), false);
      mdShownTextCache.markdown = markdown;
      mdShownTextCache.text = mdSpacedText(template.content, true);
    }
    return mdShownTextCache.text;
  }

  // Markdown longer than this is counted once typing pauses, so rendering
  // it does not slow typing down.
  const MD_COUNT_NOW_LIMIT = 20000;
  const MD_COUNT_DELAY = 250;
  const editorMetricTimers = new WeakMap();

  // The word count reads the words the Visual pane shows, in every mode, so
  // Markdown mode counts what Visual counts: "- a" is one word, and the
  // label on imported HTML is no word. The character count reads the same
  // text, each run of spaces and line breaks as one character: the words
  // and one space between each two.
  function updateEditorMetrics(root) {
    const textarea = root.querySelector('#body_markdown');
    const visual = root.querySelector('#visual-editor');
    const wordsNode = root.querySelector('[data-editor-word-count]');
    const charsNode = root.querySelector('[data-editor-character-count]');
    if (!wordsNode || !charsNode) { return; }
    window.clearTimeout(editorMetricTimers.get(root));
    editorMetricTimers.delete(root);
    let shown = '';
    const current = root.getAttribute('data-current-mode') || 'visual';
    if (current === 'visual' && visual) {
      shown = mdSpacedText(visual, true);
    } else if (textarea) {
      const text = textarea.value || '';
      if (text.length > MD_COUNT_NOW_LIMIT && mdShownTextCache.markdown !== text) {
        editorMetricTimers.set(root, window.setTimeout(function () {
          editorMetricTimers.delete(root);
          mdShownText(textarea.value || '');
          updateEditorMetrics(root);
        }, MD_COUNT_DELAY));
        return;
      }
      shown = mdShownText(text);
    }
    const trimmed = shown.trim();
    const words = trimmed ? trimmed.split(/\s+/).filter(Boolean).length : 0;
    const chars = trimmed.replace(/\s+/g, ' ').length;
    wordsNode.textContent = words + (words === 1 ? ' word' : ' words');
    charsNode.textContent = chars + (chars === 1 ? ' character' : ' characters');
  }


  let composerViewportFillFrame = null;

  function composerViewportMinimum(form) {
    if (window.innerWidth <= 640) { return 260; }
    if (window.innerWidth <= 900) { return 300; }
    if (form && form.classList.contains('is-density-compact')) { return 300; }
    if (form && form.classList.contains('is-density-spacious')) { return 480; }
    return 380;
  }

  function composerViewportMaximum(form) {
    if (window.innerWidth <= 640) { return 680; }
    if (window.innerWidth <= 900) { return 900; }
    if (form && form.classList.contains('is-density-compact')) { return 1100; }
    if (form && form.classList.contains('is-density-spacious')) { return 1800; }
    return 1400;
  }

  // The pane is measured without a height, so for that moment it holds all of
  // its text, or the page is shorter. Both are scrolled back to where they were.
  function composerSurfaceContentHeight(surface) {
    if (!surface) { return 0; }
    const scrolled = [surface.scrollTop, window.scrollX, window.scrollY];
    const previousHeight = surface.style.height;
    const previousMinHeight = surface.style.minHeight;
    const previousMaxHeight = surface.style.maxHeight;
    const previousOverflow = surface.style.overflowY;
    surface.style.height = 'auto';
    surface.style.minHeight = '0px';
    surface.style.maxHeight = 'none';
    surface.style.overflowY = 'hidden';
    const height = Math.ceil(surface.scrollHeight || 0);
    surface.style.height = previousHeight;
    surface.style.minHeight = previousMinHeight;
    surface.style.maxHeight = previousMaxHeight;
    surface.style.overflowY = previousOverflow;
    if (surface.scrollTop !== scrolled[0]) { surface.scrollTop = scrolled[0]; }
    if (window.scrollY !== scrolled[2]) { window.scrollTo(scrolled[1], scrolled[2]); }
    return height;
  }

  // The line the caret is on in a pane, its top and bottom in the window, or
  // null where nothing is typed. A field doesn't say where its caret is, so
  // its text is laid out once more, as the field does, up to the word there.
  function caretLine(surface) {
    if (document.activeElement !== surface) { return null; }
    if (surface.tagName !== 'TEXTAREA') {
      const selection = window.getSelection();
      if (!selectionInside(surface) || !selection.isCollapsed) { return null; }
      const range = selection.getRangeAt(0);
      const rects = range.getClientRects();
      const line = rects.length && rects[rects.length - 1].height
        ? rects[rects.length - 1]
        : paneElement(range.startContainer.childNodes[range.startOffset] || range.startContainer).getBoundingClientRect();
      return { top: line.top, bottom: line.bottom };
    }
    if (surface.selectionStart !== surface.selectionEnd) { return null; }
    const style = window.getComputedStyle(surface);
    const twin = document.createElement('div');
    Array.from(style).forEach(function (name) { twin.style.setProperty(name, style.getPropertyValue(name)); });
    Object.assign(twin.style, {
      position: 'absolute', top: '0', left: '0', visibility: 'hidden', transition: 'none', overflow: 'hidden', scrollbarGutter: 'auto',
      height: 'auto', minHeight: '0', maxHeight: 'none', boxSizing: 'border-box',
      width: (surface.clientWidth + parseFloat(style.borderLeftWidth) + parseFloat(style.borderRightWidth)) + 'px'
    });
    const word = document.createElement('span');
    word.textContent = surface.value.slice(surface.selectionEnd).match(/^\S*/)[0] || '.';
    twin.append(surface.value.slice(0, surface.selectionEnd), word);
    document.body.appendChild(twin);
    const down = word.getClientRects()[0].top - twin.getBoundingClientRect().top;
    const high = word.getClientRects()[0].height;
    twin.remove();
    const top = surface.getBoundingClientRect().top + down - surface.scrollTop;
    return { top: top, bottom: top + high };
  }

  // The part of the window that shows the pane: between the bars that stay over
  // the page, at its top and, on a phone, at its bottom. That one goes and comes
  // with what else is on the screen, so its place is never counted.
  function windowPart(surface) {
    const pane = surface.getBoundingClientRect();
    let above = document.elementFromPoint(pane.left + pane.width / 2, 1);
    while (above && !/^(fixed|sticky)$/.test(window.getComputedStyle(above).position)) { above = above.parentElement; }
    const below = document.querySelector('[data-editor-mobile-action-bar]');
    return {
      top: above && !above.contains(surface) ? above.getBoundingClientRect().bottom : 0,
      bottom: window.innerHeight - (below ? below.offsetHeight : 0)
    };
  }

  // Whether that line can be seen, in the pane and in the window.
  function caretLineShows(surface) {
    const line = caretLine(surface);
    if (!line) { return false; }
    const pane = surface.getBoundingClientRect();
    const part = windowPart(surface);
    return line.top >= Math.max(part.top, pane.top) - 1 && line.bottom <= Math.min(part.bottom, pane.bottom) + 1;
  }

  // Brings that line into the middle, of the pane and of the window, where it
  // can't be seen.
  function showCaretLine(surface) {
    if (caretLineShows(surface)) { return; }
    const line = caretLine(surface);
    if (!line) { return; }
    const pane = surface.getBoundingClientRect();
    const was = surface.scrollTop;
    if (line.top < pane.top || line.bottom > pane.bottom) {
      surface.scrollTop += (line.top + line.bottom - pane.top - pane.bottom) / 2;
    }
    const top = line.top - (surface.scrollTop - was);
    const bottom = line.bottom - (surface.scrollTop - was);
    const part = windowPart(surface);
    if (top < part.top || bottom > part.bottom) {
      window.scrollBy(0, (top + bottom - part.top - part.bottom) / 2);
    }
  }

  // What is known of each editor's pane since it was last given its height: its
  // size and the window's, how far both were scrolled, whether something was
  // typed since, and whether the line being typed on showed. When the size
  // changes, as on a phone that is turned, the text is laid out anew: the line
  // comes back into view then, unless the owner had scrolled away from it.
  const paneViews = new WeakMap();
  const PANE_VIEW_DELAY = 200;

  function paneView(root) {
    if (!paneViews.has(root)) { paneViews.set(root, { surface: null, size: '', scrolled: 0, page: 0, typed: false, shown: false, timer: 0 }); }
    return paneViews.get(root);
  }

  function paneSize(surface) {
    return [surface.clientWidth, surface.clientHeight, window.innerWidth, window.innerHeight].join(' ');
  }

  function keepCaretLine(root, surface) {
    const view = paneView(root);
    const typedInVisual = view.typed && surface.tagName !== 'TEXTAREA';
    const laidOutAnew = view.shown && view.surface === surface && view.size !== paneSize(surface);
    // A field shows what is typed in it by itself. In the Visual pane the
    // editor puts the caret in its place after some changes, as after a redo.
    if (typedInVisual || (laidOutAnew && !view.typed)) { showCaretLine(surface); }
    view.shown = view.typed || (view.shown && view.surface === surface);
    view.typed = false;
    view.surface = surface;
    view.size = paneSize(surface);
    view.scrolled = surface.scrollTop;
    view.page = window.scrollY;
  }

  // A scroll of the owner's, and not one that came with another size or that
  // keepCaretLine() made: whether the line shows is seen once it rests.
  function notePaneScroll(root) {
    const view = paneView(root);
    if (!view.surface || view.size !== paneSize(view.surface) || (view.scrolled === view.surface.scrollTop && view.page === window.scrollY)) { return; }
    view.shown = false;
    window.clearTimeout(view.timer);
    view.timer = window.setTimeout(function () { view.shown = caretLineShows(view.surface); }, PANE_VIEW_DELAY);
  }

  function activeEditorSurfaces(root) {
    if (!root) { return []; }
    return Array.from(root.querySelectorAll('.visual-editor, textarea#body_markdown, .visual-preview'));
  }

  function updateComposerViewportFill(root) {
    if (!root || root.classList.contains('is-focus-mode')) { return; }
    const form = root.closest('form');
    if (!form) { return; }
    const activePanel = root.querySelector('.editor-mode-panel.active') || root.querySelector('[data-editor-panel]:not([hidden])');
    const surface = activePanel ? activePanel.querySelector('.visual-editor, textarea#body_markdown, .visual-preview') : root.querySelector('.visual-editor, textarea#body_markdown, .visual-preview');
    if (!surface) { return; }

    const minimum = composerViewportMinimum(form);
    const maximum = composerViewportMaximum(form);
    const contentHeight = composerSurfaceContentHeight(surface) + 24;
    let desired = Math.max(minimum, contentHeight);

    if (!Number.isFinite(desired)) {
      desired = minimum;
    }

    const isLongform = desired > maximum;
    desired = Math.min(desired, maximum);
    form.classList.toggle('is-longform-editor', isLongform);
    form.style.setProperty('--editor-composer-content-height', Math.max(contentHeight, 0) + 'px');
    form.style.setProperty('--editor-composer-viewport-height', desired + 'px');

    activeEditorSurfaces(root).forEach(function (candidate) {
      candidate.classList.toggle('is-longform-scroll-surface', isLongform && candidate === surface);
    });
    keepCaretLine(root, surface);
  }

  function scheduleComposerViewportFill(root) {
    if (!root || !window.requestAnimationFrame) {
      updateComposerViewportFill(root);
      return;
    }
    if (composerViewportFillFrame) {
      window.cancelAnimationFrame(composerViewportFillFrame);
    }
    composerViewportFillFrame = window.requestAnimationFrame(function () {
      composerViewportFillFrame = null;
      updateComposerViewportFill(root);
    });
  }

  function setMode(root, mode) {
    mode = safeEditorMode(mode, 'visual');
    const textarea = root.querySelector('#body_markdown');
    const visual = root.querySelector('#visual-editor');

    syncVisualToMarkdown(root);

    if (mode === 'visual' && textarea && visual) {
      renderVisualPane(root, textarea.value);
    }

    if (mode === 'preview') {
      updatePreview(root);
    }

    root.querySelectorAll('[data-editor-mode]').forEach(function (button) {
      const active = button.getAttribute('data-editor-mode') === mode;
      button.classList.toggle('active', active);
      button.setAttribute('aria-selected', active ? 'true' : 'false');
      button.setAttribute('tabindex', active ? '0' : '-1');
    });
    root.querySelectorAll('[data-editor-panel]').forEach(function (panel) {
      const active = panel.getAttribute('data-editor-panel') === mode;
      panel.classList.toggle('active', active);
      panel.hidden = !active;
      panel.setAttribute('tabindex', active ? '0' : '-1');
    });

    root.querySelectorAll('[data-editor-toolbar]').forEach(function (toolbar) {
      toolbar.hidden = toolbar.getAttribute('data-editor-toolbar') !== mode;
    });

    root.setAttribute('data-current-mode', mode);
    updateEditorMetrics(root);
    scheduleComposerViewportFill(root);
  }

  function selectionInside(container) {
    const selection = window.getSelection();
    if (!container || !selection || !selection.rangeCount) { return false; }
    const anchor = selection.anchorNode;
    const focus = selection.focusNode;
    return !!anchor && !!focus && container.contains(anchor) && container.contains(focus);
  }

  // The numbers of the children that lead from root to node, and the node
  // that such a path leads to, or the nearest there is.
  function nodePath(root, node) {
    const path = [];
    for (; node && node !== root; node = node.parentNode) {
      path.unshift(Array.prototype.indexOf.call(node.parentNode.childNodes, node));
    }
    return path;
  }

  function nodeAtPath(root, path) {
    return path.reduce(function (node, index) {
      return node.childNodes[Math.min(index, node.childNodes.length - 1)] || node;
    }, root);
  }

  // The selection inside container, or its end when the selection is
  // elsewhere, as a range.
  function rangeInside(container) {
    const selection = window.getSelection();
    if (selectionInside(container)) { return selection.getRangeAt(0); }
    const range = document.createRange();
    range.selectNodeContents(container);
    range.collapse(false);
    return range;
  }

  // The Markdown the pane's elements in container stand for.
  function paneMarkdown(root, container) {
    const documentLevel = visualDocuments.get(root);
    return documentLevel ? mdMergeVisual(documentLevel, container) : htmlToMarkdown(container.innerHTML);
  }

  // The blocks of a pane, and what stands beside them: not the white space
  // between two.
  function paneBlocks(pane) {
    return Array.from(pane.childNodes).filter(function (node) { return !isPaneGap(node); });
  }

  // Leaves blocks of a changed copy of the pane, which stand side by side in
  // it, as the browser keeps what is put in, so that what comes out is what
  // went in: with text of its own in a paragraph, a list the browser made
  // inside a paragraph out of it, without the elements it wrote only for how
  // a text looked, and without the blocks a selection emptied, but for those
  // kept has. Returns the blocks there are then.
  function tidyPaneBlocks(copy, blocks, kept) {
    if (!blocks.length) { return []; }
    const from = document.createTextNode('');
    const to = document.createTextNode('');
    blocks[0].before(from);
    blocks[blocks.length - 1].after(to);
    function each(change) {
      for (let node = from.nextSibling; node !== to;) {
        const next = node.nextSibling;
        change(node);
        node = next;
      }
    }
    const holds = function (node) { return kept.some(function (one) { return node.contains(one); }); };
    // Every element among them, the inner ones first.
    const elements = [];
    each(function (node) {
      if (node.nodeType === Node.ELEMENT_NODE) { elements.push(node); elements.push.apply(elements, Array.from(node.querySelectorAll('*'))); }
    });
    elements.reverse().forEach(function (element) {
      if (element.closest('.editor-protected-block')) { return; }
      if (element.tagName === 'SPAN') { element.replaceWith.apply(element, Array.from(element.childNodes)); return; }
      Array.from(element.childNodes).forEach(function (node) { if (isPaneGap(node) && !holds(node)) { node.remove(); } });
      if (element.tagName !== 'P' || !Array.from(element.childNodes).some(mdIsBlockNode)) { return; }
      // A block of its own for what stands before, between and after them.
      let part = null;
      Array.from(element.childNodes).forEach(function (node) {
        if (mdIsBlockNode(node)) { element.before(node); part = null; return; }
        if (!part) {
          part = element.cloneNode(false);
          element.before(part);
        }
        part.appendChild(node);
      });
      element.remove();
    });
    let paragraph = null;
    each(function (node) {
      if (isPaneGap(node) && !holds(node)) { node.remove(); return; }
      if (mdIsBlockNode(node)) {
        paragraph = null;
        if (node.textContent === '' && mdNodeIsEmpty(node) && !node.querySelector('br') && !holds(node)) { node.remove(); }
        return;
      }
      // White space at the end of the text shows nothing either.
      if (node.nodeType === Node.TEXT_NODE && /^[ \t\r\n\f]*$/.test(node.data) && !holds(node) && (node.nextSibling === to || mdIsBlockNode(node.nextSibling))) { node.remove(); return; }
      if (!paragraph) {
        paragraph = document.createElement('p');
        node.before(paragraph);
      }
      paragraph.appendChild(node);
    });
    const left = [];
    each(function (node) { left.push(node); });
    from.remove();
    to.remove();
    return left;
  }

  // A place in the pane, a node and an offset, as one in a text, or beside a
  // line break or a picture, or in an element that holds nothing: that stays
  // when the elements around it go.
  function innerPlace(place) {
    const next = place[1] > 0 ? 'previousSibling' : 'nextSibling';
    const after = next === 'previousSibling';
    let node = place[0];
    if (node.nodeType === Node.TEXT_NODE) { return place; }
    if (!node.childNodes.length) { return [node, 0]; }
    node = node.childNodes[Math.max(0, place[1] - 1)];
    for (;;) {
      while (isPaneGap(node) && node[next]) { node = node[next]; }
      if (node.nodeType !== Node.ELEMENT_NODE || !node.childNodes.length || node.classList.contains('editor-protected-block')) { break; }
      node = after ? node.lastChild : node.firstChild;
    }
    if (node.nodeType === Node.TEXT_NODE) { return [node, after ? node.length : 0]; }
    if (!/^(BR|HR|IMG|AUDIO|VIDEO)$/.test(node.nodeName) && !(node.classList && node.classList.contains('editor-protected-block'))) { return [node, 0]; }
    return placeBeside(node, after);
  }

  // The place right after a node, or right before it, with the node, so that it
  // is found again where tidyPaneBlocks() put the node in another element.
  function placeBeside(node, after) {
    return [node.parentNode, Array.prototype.indexOf.call(node.parentNode.childNodes, node) + (after ? 1 : 0), node, after];
  }

  function placeAgain(place) {
    return place[2] && place[2].parentNode ? placeBeside(place[2], place[3]) : place;
  }

  // Reads blocks of a copy of the pane, which stand side by side in it, as the
  // browser reads HTML that is put in: a list pasted into italics comes out of
  // them, and its items are in italics. ends are the places that matter, the
  // later one last. Returns the blocks there are then and the places in them,
  // or the same ones, when nothing is read otherwise or something would be
  // lost.
  function readPaneBlocks(root, copy, blocks, ends) {
    const signs = ['\uFDD4', '\uFDD5'];
    const holder = document.createElement('div');
    const written = blocks.map(function (node) { return node.outerHTML; }).join('');
    holder.innerHTML = written;
    if (holder.innerHTML === written || /[\uFDD4\uFDD5]/.test(written) || ends.some(function (end) { return /^(TABLE|THEAD|TBODY|TFOOT|TR|UL|OL)$/.test(end[0].nodeName); })) { return { blocks: blocks, ends: ends }; }
    const same = ends[0][0] === ends[1][0] && ends[0][1] === ends[1][1];
    const marked = document.createElement('div');
    marked.append.apply(marked, blocks.map(function (node) { return node.cloneNode(true); }));
    const places = ends.map(function (end) {
      const block = blocks.findIndex(function (node) { return node.contains(end[0]); });
      return block === -1 ? null : [nodeAtPath(marked.childNodes[block], nodePath(blocks[block], end[0])), end[1]];
    });
    if (places.some(function (place) { return !place; })) { return { blocks: blocks, ends: ends }; }
    [1, 0].forEach(function (index) {
      if (index === 1 && same) { return; }
      const range = document.createRange();
      range.setStart(places[index][0], places[index][1]);
      range.insertNode(document.createTextNode(signs[index]));
    });
    holder.innerHTML = marked.innerHTML;
    const found = signs.map(function (sign, index) {
      if (index === 1 && same) { return null; }
      const walker = document.createTreeWalker(holder, NodeFilter.SHOW_TEXT);
      while (walker.nextNode()) {
        const node = walker.currentNode;
        const at = node.data.indexOf(sign);
        if (at === -1) { continue; }
        node.deleteData(at, 1);
        if (node.length) { return [node, at]; }
        const place = [node.parentNode, Array.prototype.indexOf.call(node.parentNode.childNodes, node)];
        node.remove();
        return place;
      }
      return null;
    });
    if (same) { found[1] = found[0]; }
    if (!found[0] || !found[1]) { return { blocks: blocks, ends: ends }; }
    const read = Array.from(holder.childNodes);
    if (!read.length) { return { blocks: blocks, ends: ends }; }
    const expected = paneMarkdown(root, copy);
    blocks[0].before.apply(blocks[0], read);
    blocks.forEach(function (node) { node.remove(); });
    if (paneMarkdown(root, copy) === expected) { return { blocks: read, ends: found }; }
    read[0].before.apply(read[0], blocks);
    read.forEach(function (node) { node.remove(); });
    return { blocks: blocks, ends: ends };
  }

  // Whether node is a line break after the text of a block, or before another
  // block: it shows nothing, and the browser can leave it out.
  function endsPaneText(node) {
    if (node.nodeName !== 'BR') { return false; }
    function beside(way) {
      for (let at = node; at && !isPaneBlock(at); at = at.parentNode) {
        for (let next = at[way]; next; next = next[way]) {
          if (next.nodeType !== Node.TEXT_NODE || (next.length && !isPaneGap(next))) { return next; }
        }
      }
      return null;
    }
    const next = beside('nextSibling');
    const last = beside('previousSibling');
    return (next === null || isPaneBlock(next)) && last !== null && !isPaneBlock(last);
  }

  // What nodes show, as one text, with a sign where a block begins and one
  // for each line break and picture, and which node each part of it is.
  function paneText(nodes) {
    const parts = [];
    let text = '';
    function add(node, shows) {
      parts.push({ node: node, at: text.length, length: shows.length });
      text += shows;
    }
    nodes.forEach(function walk(node) {
      if (node.nodeType === Node.TEXT_NODE) {
        if (node.length && !isPaneGap(node)) { add(node, node.data.replace(/\s/g, ' ')); }
      } else if (node.nodeType === Node.ELEMENT_NODE) {
        if (/^(BR|HR|IMG|AUDIO|VIDEO)$/.test(node.tagName) || node.classList.contains('editor-protected-block')) { add(node, endsPaneText(node) ? '' : '\uFFFC'); return; }
        // One that holds nothing shows nothing, and the caret can be in it.
        if (isPaneBlock(node)) { add(node, '\n'); } else if (!node.firstChild) { add(node, ''); }
        Array.from(node.childNodes).forEach(walk);
      }
    });
    return { text: text, parts: parts };
  }

  // Where place, as innerPlace() gives it, is in the text shown: how much of
  // it is before, and whether the place goes with what is after it.
  function placeInText(shown, place) {
    const node = place[0];
    const inside = shown.parts.find(function (part) { return part.node === node; });
    if (node.nodeType === Node.TEXT_NODE) { return inside ? { at: inside.at + place[1], after: place[1] === 0 } : null; }
    if (!node.childNodes.length) {
      if (!inside) { return null; }
      return inside.length ? { at: inside.at + 1, after: false } : { at: inside.at, after: /^\n?$/.test(shown.text.charAt(inside.at - 1)) && /[^\n]/.test(shown.text.charAt(inside.at)) };
    }
    const next = shown.parts.find(function (one) { return one.node === node.childNodes[place[1]]; });
    if (next) { return { at: next.at, after: next.length > 0 }; }
    const last = shown.parts.find(function (one) { return one.node === node.childNodes[place[1] - 1]; });
    return last ? { at: last.at + last.length, after: false } : null;
  }

  // The place in the text shown that where names, as a node and an offset.
  function placeFromText(shown, where) {
    const letter = where.after ? where.at : where.at - 1;
    const part = shown.parts.find(function (one) { return one.at <= letter && letter < one.at + one.length; });
    if (!part) { return null; }
    if (part.node.nodeType === Node.TEXT_NODE) { return [part.node, where.at - part.at]; }
    if (isPaneBlock(part.node) && shown.text.charAt(part.at) === '\n') { return [part.node, 0]; }
    return [part.node.parentNode, Array.prototype.indexOf.call(part.node.parentNode.childNodes, part.node) + (where.after ? 0 : 1)];
  }

  // What undo and redo know of each pane since its elements were last put in
  // all at once: the changes editPane() made (made), a step for each undo
  // that a redo can take back, the last one at the end (undone): the change
  // it undid, or null where that was the browser's own; and the elements and
  // texts that were in the pane before (gone). Each change has the two
  // paragraphs it was made between, with the elements that stood after each
  // of them, and the selection before it and the caret after it.
  const paneChanges = new WeakMap();

  // The pane has new elements. The browser still has its steps of the ones
  // before, and an undo can put those back beside the new ones.
  function startPaneHistory(visual) {
    const before = paneChanges.get(visual);
    const gone = before ? before.gone : new WeakSet();
    if (before) { before.seen.forEach(function (node) { gone.add(node); }); }
    paneChanges.set(visual, { made: [], undone: [], seen: new Set(), gone: gone, replaced: null, takenBack: [] });
    seePaneNodes(visual);
  }

  function paneNodes(visual) {
    const walker = document.createTreeWalker(visual, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);
    const nodes = [];
    while (walker.nextNode()) { nodes.push(walker.currentNode); }
    return nodes;
  }

  function seePaneNodes(visual) {
    const changes = paneChanges.get(visual);
    if (changes) { paneNodes(visual).forEach(function (node) { changes.seen.add(node); }); }
  }

  // Selects from one place to another, each a node and an offset, where both
  // are still in the pane.
  function selectInPane(visual, from, to) {
    if (![from, to].every(function (place) { return visual.contains(place[0]); })) { return; }
    const range = document.createRange();
    range.setStart(from[0], Math.min(from[1], rangeLength(from[0])));
    range.setEnd(to[0], Math.min(to[1], rangeLength(to[0])));
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
  }

  function placePaneEdges(visual, change) {
    change.edges.forEach(function (edge) { visual.insertBefore(edge.element, edge.next); });
  }

  // Changes the Visual pane so that the browser's undo takes the change back
  // whole, and keeps what was typed before it. change gets a copy of the
  // pane and the selection in that copy, as a range, and leaves the range
  // where the caret goes, or, when it returns true, around what is selected
  // then. The blocks that differ in the copy then take the place of the
  // pane's in one editing command of the browser's: put in at the caret
  // alone, the browser would join them to the text around it its own way.
  //
  // For the same reason the command replaces what is between two paragraphs
  // made for it, and those with it, so that nothing of the block before or
  // after is taken in. An undo brings them back with the rest, and
  // tidyPaneHistory() takes them out. Where the pane does not come out as
  // the copy, letter for letter, the copy is put in without the browser's
  // command, with an undo of its own (replacePane()): the caret would be in
  // another place than it says.
  function editPane(root, visual, change) {
    const selected = rangeInside(visual);
    const selectedFrom = [selected.startContainer, selected.startOffset];
    const selectedTo = [selected.endContainer, selected.endOffset];
    const copy = visual.cloneNode(true);
    const place = document.createRange();
    place.setStart(nodeAtPath(copy, nodePath(visual, selected.startContainer)), selected.startOffset);
    place.setEnd(nodeAtPath(copy, nodePath(visual, selected.endContainer)), selected.endOffset);
    const selects = change(copy, place) === true;
    let ends = [innerPlace([place.startContainer, place.startOffset])];
    ends.push(selects ? innerPlace([place.endContainer, place.endOffset]) : ends[0]);
    // The letters between them, which stay the same whatever is moved: what is
    // typed next takes the place of all that is selected.
    function lettersBetween() {
      const range = document.createRange();
      range.setStart(ends[0][0], Math.min(ends[0][1], rangeLength(ends[0][0])));
      range.setEnd(ends[1][0], Math.min(ends[1][1], rangeLength(ends[1][0])));
      return range.toString().replace(/\s+/g, '');
    }
    const letters = lettersBetween();

    // The blocks that differ, with all of a text that stands in no block.
    const before = paneBlocks(visual);
    let now = paneBlocks(copy);
    let first = 0;
    while (first < before.length && first < now.length && before[first].isEqualNode(now[first])) { first += 1; }
    let same = 0;
    while (same < before.length - first && same < now.length - first && before[before.length - 1 - same].isEqualNode(now[now.length - 1 - same])) { same += 1; }
    while (first > 0 && !mdIsBlockNode(now[first - 1])) { first -= 1; }
    while (same > 0 && !mdIsBlockNode(now[now.length - same])) { same -= 1; }
    let changed = tidyPaneBlocks(copy, now.slice(first, now.length - same), ends.map(function (end) { return end[0]; }));
    ends = ends.map(placeAgain);
    place.setStart(ends[0][0], Math.min(ends[0][1], rangeLength(ends[0][0])));
    place.setEnd(ends[1][0], Math.min(ends[1][1], rangeLength(ends[1][0])));
    changed.forEach(function (node) { node.normalize(); });
    ends = [innerPlace([place.startContainer, place.startOffset]), innerPlace([place.endContainer, place.endOffset])];
    if (changed.length) {
      const read = readPaneBlocks(root, copy, changed, ends);
      ends = read.ends.map(innerPlace);
      changed = tidyPaneBlocks(copy, read.blocks, ends.map(function (end) { return end[0]; }));
      ends = ends.map(placeAgain).map(innerPlace);
    }
    if (lettersBetween() !== letters) { ends[1] = ends[0]; }
    now = now.slice(0, first).concat(changed, now.slice(now.length - same));
    const expected = paneMarkdown(root, copy);
    const scrolled = [visual.scrollTop, window.scrollX, window.scrollY];
    const html = changed.map(function (node) { return node.outerHTML; }).join('');
    const made = {
      from: selectedFrom,
      to: selectedTo,
      edges: [before[first] || null, before[before.length - same] || null].map(function (next) {
        const element = document.createElement('p');
        return { element: element, text: element.appendChild(document.createTextNode('x')), next: next };
      })
    };
    visual.focus({ preventScroll: true });
    if (!paneChanges.has(visual)) { startPaneHistory(visual); }
    placePaneEdges(visual, made);
    seePaneNodes(visual);
    const selection = window.getSelection();
    const whole = document.createRange();
    whole.setStart(made.edges[0].text, 0);
    whole.setEnd(made.edges[1].text, 1);
    selection.removeAllRanges();
    selection.addRange(whole);
    const done = html === '' ? document.execCommand('delete') : document.execCommand('insertHTML', false, html);

    // Where the caret goes, or the selection: in a block that stayed by the
    // way there from that block, and in one that was put in by the letters
    // before it.
    const shown = paneBlocks(visual);
    const wanted = paneText(changed);
    const got = paneText(shown.slice(first, Math.max(first, shown.length - same)));
    const places = !done || paneChangeIsBack(made) || shown.length < first + same || got.text !== wanted.text ? [null] : ends.map(function (end) {
      const block = now.findIndex(function (node) { return node.contains(end[2] || end[0]); });
      if (block === -1) { return end[0] === copy ? [visual, 0] : null; }
      if (block >= first && block < now.length - same) {
        const where = placeInText(wanted, end);
        return where && placeFromText(got, where);
      }
      const twin = shown[block < first ? block : shown.length - now.length + block];
      return end[0] === copy ? placeBeside(twin, end[3]) : [nodeAtPath(twin, nodePath(now[block], end[0])), end[1]];
    });
    if (places.every(Boolean) && paneMarkdown(root, visual) === expected) {
      const changes = paneChanges.get(visual);
      changes.made.push(made);
      changes.takenBack = [];
      made.caret = places[0];
      made.until = places[1];
    } else {
      if (done) { document.execCommand('undo'); }
      made.edges.forEach(function (edge) { edge.element.remove(); });
      replacePane(visual, Array.from(copy.childNodes), made);
      [made.caret, made.until] = ends.map(function (end) { return end[0] !== copy ? end : end[2] ? placeBeside(end[2], end[3]) : [visual, 0]; });
    }
    selectInPane(visual, made.caret, made.until);
    visual.scrollTop = scrolled[0];
    window.scrollTo(scrolled[1], scrolled[2]);
    const caretNode = made.caret[0];
    if (!selects && caretNode !== visual) { (caretNode.nodeType === Node.TEXT_NODE ? caretNode.parentNode : caretNode).scrollIntoView({ block: 'nearest' }); }
    visual.dispatchEvent(new Event('input', { bubbles: true }));
  }

  // Puts nodes in the pane in place of all it holds, for change. The elements
  // that go are kept for undoReplacedPane(): with them back, the browser's
  // own steps before go on from there.
  function replacePane(visual, nodes, change) {
    const changes = paneChanges.get(visual);
    changes.replaced = { was: [], now: nodes, change: change, before: changes.replaced || null, since: [] };
    changes.takenBack = [];
    changes.replaced.was = swapPane(visual, nodes, 'insertHTML');
    changes.replaced.html = visual.innerHTML;
    changes.replaced.state = paneState(visual);
  }

  // What the pane holds, short: the same for the same.
  function paneState(visual) {
    const html = visual.innerHTML;
    let sum = 0;
    for (let at = 0; at < html.length; at += 1) { sum = (Math.imul(sum, 31) + html.charCodeAt(at)) | 0; }
    return html.length + ':' + sum;
  }

  // Keeps what each of the browser's own steps since the last replacePane()
  // left, in the pane or in another field of the page, as the title (since):
  // while there is one, an undo is the browser's, also where the pane looks as
  // it did right after the replacement, as when a press was taken off again. In
  // the same way the redo of a replacement that was taken back waits for the
  // steps before it that were taken back after it (past).
  function keepPaneStep(visual, event) {
    const changes = paneChanges.get(visual);
    if (!changes) { return; }
    const back = changes.takenBack[changes.takenBack.length - 1];
    if (event.inputType === 'historyUndo') {
      if (back) { back.past += 1; }
    } else if (event.inputType === 'historyRedo') {
      if (back && back.past > 0) { back.past -= 1; }
    } else {
      changes.takenBack = [];
    }
    if (!changes.replaced) { return; }
    const since = changes.replaced.since;
    const field = visual.contains(event.target) ? visual : event.target;
    const state = field === visual ? paneState(visual) : field.value;
    const other = function (step) { return step.field !== field || step.state !== state; };
    if (event.inputType !== 'historyUndo') { since.push({ field: field, state: state }); return; }
    // One undo can take back what was more than one step here, as letters typed
    // one after another.
    const known = field !== visual || changes.replaced.state === state || !since.every(other);
    since.pop();
    while (known && since.length && since[since.length - 1].field === field && other(since[since.length - 1])) { since.pop(); }
  }

  // Puts nodes in the pane, and gives what was there. What goes is gone for
  // tidyPaneHistory(), and what comes is not. In between, the browser gets a
  // step of its own that shows nothing, or takes it back or does it again
  // (command: insertHTML, undo or redo): its menus, and a phone, offer Undo
  // and Redo for its own steps alone. No one else hears of it.
  function swapPane(visual, nodes, command) {
    const gone = paneChanges.get(visual).gone;
    const was = Array.from(visual.childNodes);
    const scrolled = [visual.scrollTop, window.scrollX, window.scrollY];
    const hush = function (event) { event.stopImmediatePropagation(); };
    const nothing = document.createElement('p');
    nothing.textContent = 'x';
    paneNodes(visual).forEach(function (node) { gone.add(node); });
    visual.replaceChildren(nothing);
    selectInPane(visual, [nothing.firstChild, 0], [nothing.firstChild, 1]);
    window.addEventListener('input', hush, true);
    document.execCommand(command, false, 'x');
    window.removeEventListener('input', hush, true);
    paneNodes(visual).concat(nothing).forEach(function (node) { gone.add(node); });
    visual.replaceChildren.apply(visual, nodes);
    paneNodes(visual).forEach(function (node) { gone.delete(node); });
    visual.scrollTop = scrolled[0];
    window.scrollTo(scrolled[1], scrolled[2]);
    return was;
  }

  // Takes back a change replacePane() put in, while the pane is as it left
  // it and the browser has no newer step to undo. Says whether it did.
  function undoReplacedPane(visual) {
    const changes = paneChanges.get(visual);
    const last = changes ? changes.replaced : null;
    if (!last || last.since.length || visual.innerHTML !== last.html) { return false; }
    last.now = swapPane(visual, last.was, 'undo');
    last.back = visual.innerHTML;
    last.past = 0;
    changes.replaced = last.before;
    changes.takenBack.push(last);
    selectInPane(visual, last.change.from, last.change.to);
    tellReplacedPane(visual, changes);
    return true;
  }

  // Puts in again what undoReplacedPane() took back, once the pane is as that
  // left it: the browser would redo what came after it. Says whether it did.
  function redoReplacedPane(visual) {
    const changes = paneChanges.get(visual);
    if (!changes) { return false; }
    const last = changes.takenBack[changes.takenBack.length - 1];
    if (last && !last.past && visual.innerHTML === last.back) {
      changes.takenBack.pop();
      last.was = swapPane(visual, last.now, 'redo');
      last.html = visual.innerHTML;
      last.state = paneState(visual);
      last.before = changes.replaced;
      changes.replaced = last;
      selectInPane(visual, last.change.caret, last.change.until);
      tellReplacedPane(visual, changes);
      return true;
    }
    return false;
  }

  // Says that the pane changed. What the browser can redo stays as it was, and
  // so do the paragraphs its redo needs (undone).
  function tellReplacedPane(visual, changes) {
    const undone = changes.undone;
    visual.dispatchEvent(new Event('input', { bubbles: true }));
    changes.undone = undone;
  }

  // The last offset a range can have in node.
  function rangeLength(node) {
    return node.nodeType === Node.TEXT_NODE ? node.length : node.childNodes.length;
  }

  // Whether the paragraphs a change was made between are in the pane. The
  // browser can keep one for text of the owner's: then its own text is gone.
  function paneChangeIsBack(change) {
    return change.edges.some(function (edge) { return edge.text.isConnected && edge.text.data === 'x'; });
  }

  // An undo of editPane()'s change brings back the paragraphs it was made
  // between, which go again, and selects what the change replaced with them:
  // the selection goes back to what it was before the change. A redo of the
  // change needs the paragraphs where they were, and puts the caret where the
  // change did. What an undo or a redo brings back from before the pane was
  // put in goes again, so past that they do nothing.
  function tidyPaneHistory(visual, event) {
    const changes = paneChanges.get(visual);
    if (!changes) { return; }
    const last = changes.undone[changes.undone.length - 1];
    if (event.type === 'beforeinput') {
      const selected = rangeInside(visual);
      changes.selected = [[selected.startContainer, selected.startOffset], [selected.endContainer, selected.endOffset]];
      if (event.inputType === 'historyRedo' && last && last.edges.every(function (edge) { return edge.next === null || edge.next.parentNode === visual; })) {
        placePaneEdges(visual, last);
      }
      return;
    }
    if (/^history/.test(event.inputType || '')) {
      const old = paneNodes(visual).filter(function (node) { return changes.gone.has(node); });
      old.forEach(function (node) { node.remove(); });
      if (old.length && changes.selected) { selectInPane(visual, changes.selected[0], changes.selected[1]); }
    }
    if (event.inputType === 'historyUndo') {
      const back = changes.made.filter(paneChangeIsBack)[0] || null;
      if (back) {
        back.edges.forEach(function (edge) { edge.element.remove(); });
        selectInPane(visual, back.from, back.to);
      }
      changes.undone.push(back);
    } else if (event.inputType === 'historyRedo') {
      changes.undone.pop();
      if (last) {
        last.edges.forEach(function (edge) { if (paneChangeIsBack({ edges: [edge] })) { edge.element.remove(); } });
        selectInPane(visual, last.caret, last.until);
      }
    } else {
      changes.undone = [];
    }
    seePaneNodes(visual);
  }

  // Bold and italics in the Visual pane. The editor writes them itself, as
  // elements. The browser writes some as a style, which the page's
  // Content-Security-Policy keeps from the text, and can leave a mark on what
  // is selected, or take it from the text beside.
  const PANE_MARKS = { bold: { tag: 'strong', any: 'strong, b' }, italic: { tag: 'em', any: 'em, i' } };
  // Text that shows in bold as it is. Bold is only taken from it.
  const BOLD_AS_IT_IS = 'h1, h2, h3, h4, h5, h6, th';

  function paneElement(node) {
    return node.nodeType === Node.ELEMENT_NODE ? node : node.parentElement;
  }

  function isPaneBlock(node) {
    return mdIsBlockNode(node) || (node.nodeType === Node.ELEMENT_NODE && MD_SPACED_TAGS.indexOf(node.tagName.toLowerCase()) !== -1);
  }

  // Whether node is white space that shows nothing: between two blocks, or
  // alone in one. A space that does not break shows.
  function isPaneGap(node) {
    return node.nodeType === Node.TEXT_NODE && /^[ \t\r\n\f]*$/.test(node.data) && node.parentNode !== null
      && isPaneBlock(node.parentNode) && !node.parentNode.closest('pre')
      && [node.previousSibling, node.nextSibling].every(function (beside) { return beside === null || isPaneBlock(beside); });
  }

  // What a mark can stand on in nodes: their texts, line breaks, pictures and
  // players, and code in a line as one thing. Not the white space between
  // blocks, a code box, or a block that stays as it is.
  function paneLeaves(nodes) {
    const leaves = [];
    nodes.forEach(function walk(node) {
      if (node.nodeType === Node.TEXT_NODE) {
        if (node.length && !isPaneGap(node)) { leaves.push(node); }
      } else if (node.nodeType !== Node.ELEMENT_NODE || node.tagName === 'PRE' || node.classList.contains('editor-protected-block')) {
        return;
      } else if (/^(CODE|BR|IMG|AUDIO|VIDEO)$/.test(node.tagName)) {
        leaves.push(node);
      } else {
        Array.from(node.childNodes).forEach(walk);
      }
    });
    return leaves;
  }

  // What range covers of the pane, a leaf each, with where it is covered from
  // and to. Of code in a line all of the text, or none of it. Only a leaf
  // that range begins or ends in is measured with a range of its own: the
  // browser keeps each of those up to date as the elements around it move.
  function coveredLeaves(pane, range) {
    const covered = [];
    const blocks = Array.from(pane.childNodes).filter(function (node) { return range.intersectsNode(node); });
    paneLeaves(blocks).forEach(function (leaf) {
      if (!range.intersectsNode(leaf)) { return; }
      const part = { startOffset: 0, endOffset: rangeLength(leaf), text: leaf.textContent };
      if (leaf.contains(range.startContainer) || leaf.contains(range.endContainer)) {
        const own = document.createRange();
        own.selectNodeContents(leaf);
        if (leaf.contains(range.startContainer)) { own.setStart(range.startContainer, range.startOffset); }
        if (leaf.contains(range.endContainer)) { own.setEnd(range.endContainer, range.endOffset); }
        part.startOffset = own.startOffset;
        part.endOffset = own.endOffset;
        part.text = own.toString();
      }
      if (leaf.nodeType === Node.TEXT_NODE ? part.text === '' : leaf.tagName === 'CODE' && part.text !== leaf.textContent) { return; }
      covered.push({ node: leaf, from: part.startOffset, to: part.endOffset, shows: /[^\s\u00A0]/.test(part.text) });
    });
    return covered;
  }

  function hasPaneMark(node, mark) {
    return paneElement(node).closest(PANE_MARKS[mark].any) !== null;
  }

  // Whether all the text covered has the mark. asItIs counts what shows in
  // bold without one.
  function allMarked(covered, mark, asItIs) {
    const shown = covered.filter(function (part) { return part.shows; });
    return shown.length > 0 && shown.every(function (part) {
      return hasPaneMark(part.node, mark) || (asItIs && mark === 'bold' && paneElement(part.node).closest(BOLD_AS_IT_IS) !== null);
    });
  }

  // Puts leaves in marks of a kind, as far out as they reach in container:
  // around a link or the other mark that is all among them, and inside one
  // that is not, or that is alone. like is the element they had before, whose
  // way of writing stays.
  function markLeaves(container, leaves, mark, like) {
    const any = PANE_MARKS[mark].any;
    const chosen = new Set(leaves);
    const above = new Set();
    leaves.forEach(function (leaf) {
      for (let at = leaf.parentNode; at && at !== container && !above.has(at); at = at.parentNode) { above.add(at); }
    });
    function whole(node) {
      return chosen.has(node) || (above.has(node) && !isPaneBlock(node) && paneLeaves([node]).every(function (leaf) { return chosen.has(leaf); }));
    }
    function wrap(run) {
      while (run.length && run[0].nodeName === 'BR') { run.shift(); }
      while (run.length && run[run.length - 1].nodeName === 'BR') { run.pop(); }
      if (!run.length || run.every(function (node) { return node.nodeType === Node.ELEMENT_NODE && node.matches(any); })) { return; }
      let element = like ? like.cloneNode(false) : document.createElement(PANE_MARKS[mark].tag);
      run[0].before(element);
      element.append.apply(element, run);
      element.querySelectorAll(any).forEach(function (inner) { inner.replaceWith.apply(inner, Array.from(inner.childNodes)); });
      // One element for those that stand side by side.
      const before = element.previousSibling;
      if (before && before.nodeType === Node.ELEMENT_NODE && before.matches(any)) {
        before.append.apply(before, Array.from(element.childNodes));
        element.remove();
        element = before;
      }
      const after = element.nextSibling;
      if (after && after.nodeType === Node.ELEMENT_NODE && after.matches(any)) {
        element.append.apply(element, Array.from(after.childNodes));
        after.remove();
      }
    }
    (function walk(parent) {
      if (parent !== container && parent.matches(any)) { return; }
      let run = [];
      function end() {
        if (run.length === 1 && run[0].nodeName === 'A') { walk(run[0]); } else { wrap(run); }
        run = [];
      }
      Array.from(parent.childNodes).forEach(function (child) {
        if (whole(child)) { run.push(child); return; }
        end();
        if (above.has(child)) { walk(child); }
      });
      end();
    })(container);
  }

  // Takes a mark from leaves. What else had it from the same element keeps it.
  function unmarkLeaves(pane, leaves, mark) {
    const chosen = new Set(leaves);
    leaves.forEach(function (leaf) {
      for (;;) {
        let around = null;
        for (let at = leaf.parentElement; at && at !== pane; at = at.parentElement) {
          if (at.matches(PANE_MARKS[mark].any)) { around = at; }
        }
        if (!around) { return; }
        const container = around.parentNode;
        const rest = paneLeaves(Array.from(around.childNodes)).filter(function (other) { return !chosen.has(other); });
        around.replaceWith.apply(around, Array.from(around.childNodes));
        markLeaves(container, rest, mark, around);
      }
    });
  }

  // The text of a leaf that is covered from and to, cut out as one of its own.
  function cutLeaf(part) {
    if (part.node.nodeType !== Node.TEXT_NODE) { return part.node; }
    if (part.to < part.node.length) { part.node.splitText(part.to); }
    return part.from > 0 ? part.node.splitText(part.from) : part.node;
  }

  // An address that was typed stays one address where range begins or ends in
  // the middle of it, to put mark on or to take it off there: it becomes a link,
  // with the marks in its text. Where Markdown can't write that, as with "[" or
  // with underscores beside the mark, range takes all of the address. What is
  // typed behind an address is no part of it.
  function keepAddressesWhole(range, mark, off) {
    [range.startContainer, range.endContainer].map(paneElement).forEach(function (element) { element.normalize(); });
    ['start', 'end'].forEach(function (edge) {
      const text = range[edge + 'Container'];
      const offset = range[edge + 'Offset'];
      if (text.nodeType !== Node.TEXT_NODE || hasPaneMark(text, mark) !== off || text.parentElement.closest('a, code, pre, .editor-protected-block')) { return; }
      const address = mdTypedAddresses(text.data).find(function (one) { return one.from < offset && offset < one.to; });
      if (!address) { return; }
      const first = range.comparePoint(text, address.from) < 0;
      const last = range.comparePoint(text, address.to) > 0;
      const from = first ? range.startOffset : address.from;
      const to = last ? range.endOffset : address.to;
      // The link as it would be, in the other marks around it.
      let whole = address.link.cloneNode(false);
      [[address.from, from, off], [from, to, !off], [to, address.to, off]].forEach(function (part) {
        if (part[0] === part[1]) { return; }
        const letters = document.createTextNode(text.data.slice(part[0], part[1]));
        whole.appendChild(part[2] ? document.createElement(PANE_MARKS[mark].tag) : letters);
        if (part[2]) { whole.lastChild.appendChild(letters); }
      });
      Object.keys(PANE_MARKS).forEach(function (other) {
        if (other === mark || !hasPaneMark(text, other)) { return; }
        const around = document.createElement(PANE_MARKS[other].tag);
        around.appendChild(whole);
        whole = around;
      });
      if (!address.labels || mdShownOf(mdInlineText([whole], true)) !== mdShown([whole])) {
        if (first) { range.setStart(text, address.from); }
        if (last) { range.setEnd(text, address.to); }
        return;
      }
      if (address.to < text.length) { text.splitText(address.to); }
      const inside = address.from > 0 ? text.splitText(address.from) : text;
      // A text that moves takes no end of a range with it.
      const ends = [[range.startContainer, range.startOffset], [range.endContainer, range.endOffset]];
      inside.before(address.link);
      address.link.appendChild(inside);
      range.setStart(ends[0][0], ends[0][1]);
      range.setEnd(ends[1][0], ends[1][1]);
    });
  }

  // Makes text of such a link again once nothing in it has a mark.
  function unlinkWholeAddresses(leaves) {
    leaves.forEach(function (leaf) {
      const link = paneElement(leaf).closest('a');
      if (!link || link.querySelector('*')) { return; }
      const address = mdTypedAddresses(link.textContent)[0];
      if (address && address.to - address.from === link.textContent.length && address.link.isEqualNode(link.cloneNode(false))) {
        link.replaceWith.apply(link, Array.from(link.childNodes));
      }
    });
  }

  // The text that the browser goes by at the caret: the one before it on its
  // line, where there is one. And the link that the caret stands right behind,
  // or right before with nothing else before it on its line, or null: what is
  // typed there goes beside the link.
  function besideCaret(visual, range) {
    let block = paneElement(range.startContainer);
    while (block !== visual && !isPaneBlock(block)) { block = block.parentElement; }
    let before = null;
    let after = null;
    paneLeaves(Array.from(block.childNodes)).forEach(function (leaf) {
      if (range.comparePoint(leaf, rangeLength(leaf)) > 0) { after = after || leaf; return; }
      // White space right after a line break doesn't show.
      if (before && before.nodeName === 'BR' && leaf.nodeType === Node.TEXT_NODE && !/[^ \t\r\n]/.test(leaf.data)) { return; }
      before = leaf;
    });
    // In the middle of a text.
    if (after && range.comparePoint(after, 0) < 0) { return { text: after, link: null }; }
    const text = (before && before.nodeName !== 'BR' ? before : after) || range.startContainer;
    const link = paneElement(text).closest('a');
    return { text: text, link: link && !(before && after && link.contains(before) && link.contains(after)) ? link : null };
  }

  // Where the caret of a pane stands since something was taken out there, with
  // what the browser said of each mark then (said), and whether what was taken
  // out had it (had).
  const takenAt = new WeakMap();
  const takenMarks = new WeakMap();

  // Notes the marks of what range holds, before it is taken out.
  function noteMarks(visual, range) {
    const taken = coveredLeaves(visual, range)[0];
    takenMarks.delete(visual);
    if (taken) { takenMarks.set(visual, Object.fromEntries(Object.keys(PANE_MARKS).map(function (mark) { return [mark, hasPaneMark(taken.node, mark)]; }))); }
  }

  // Notes what a deletion takes out, before it, and where the caret stands then.
  function noteTaken(visual, event) {
    if (!/^delete/.test(event.inputType || '') || !selectionInside(visual)) {
      if (event.type === 'input') { takenAt.delete(visual); }
      return;
    }
    if (event.type === 'beforeinput') {
      const target = event.getTargetRanges ? event.getTargetRanges()[0] : null;
      takenMarks.delete(visual);
      if (!target || !visual.contains(target.startContainer) || !visual.contains(target.endContainer)) { return; }
      const range = document.createRange();
      range.setStart(target.startContainer, target.startOffset);
      range.setEnd(target.endContainer, target.endOffset);
      noteMarks(visual, range);
      return;
    }
    const now = rangeInside(visual);
    const marks = takenMarks.get(visual);
    takenMarks.delete(visual);
    if (!now.collapsed || !marks) { takenAt.delete(visual); return; }
    takenAt.set(visual, { at: [now.startContainer, now.startOffset], marks: Object.fromEntries(Object.keys(marks).map(function (mark) {
      return [mark, { said: document.queryCommandState(mark), had: marks[mark] }];
    })) });
  }

  // What was taken out where the caret of a pane stands, or null. Once the
  // caret has gone elsewhere it is forgotten.
  function takenHere(visual, range) {
    const taken = takenAt.get(visual);
    if (taken && taken.at[0] === range.startContainer && taken.at[1] === range.startOffset) { return taken.marks; }
    takenAt.delete(visual);
    return null;
  }

  // Which marks what is typed at the caret gets (wanted), and which it has
  // where it goes (has). The browser knows what was switched on or off since
  // the caret came there. Beside a link it goes by the text in the link, while
  // what is typed goes out of it: there it gets what the place has, or, where
  // something was taken out, what that had. beside says that there is a link,
  // and unlike that the text in it has other marks than the place.
  function caretMarks(visual, range) {
    const { text, link } = besideCaret(visual, range);
    const taken = range.collapsed ? takenHere(visual, range) : null;
    const marks = {};
    Object.keys(PANE_MARKS).forEach(function (mark) {
      const asItIs = mark === 'bold' && paneElement(range.startContainer).closest(BOLD_AS_IT_IS) !== null;
      const has = hasPaneMark(link ? link.parentNode : asItIs ? text : range.startContainer, mark);
      const on = asItIs ? has : document.queryCommandState(mark);
      const inLink = hasPaneMark(text, mark);
      const gets = taken ? taken[mark].had : has;
      marks[mark] = { has: has, wanted: link && !asItIs ? (on === (taken ? taken[mark].said : inLink) ? gets : !gets) : on, beside: link !== null, unlike: link !== null && inLink !== has };
    });
    return marks;
  }

  // Bold or Italic: for what is selected, off where all of it has the mark,
  // and on otherwise; at the caret, for what is typed next.
  function toggleMark(root, visual, mark) {
    const range = rangeInside(visual);
    if (range.collapsed) {
      if (codeAround(range.startContainer, visual) || (mark === 'bold' && paneElement(range.startContainer).closest(BOLD_AS_IT_IS))) { return; }
      document.execCommand(mark, false, null);
      switchedAt.set(visual, [range.startContainer, range.startOffset]);
      return;
    }
    const covered = coveredLeaves(visual, range);
    const off = allMarked(covered, mark, true);
    if (!covered.some(function (part) { return part.shows && (!off || hasPaneMark(part.node, mark)); })) { return; }
    editPane(root, visual, function (pane, place) {
      keepAddressesWhole(place, mark, off);
      const parts = coveredLeaves(pane, place);
      // What else is selected, before and after what gets the mark: a line, a
      // block that stays as it is, or a part of code. It stays selected.
      const ends = [innerPlace([place.startContainer, place.startOffset]), innerPlace([place.endContainer, place.endOffset])];
      const more = [parts[0], parts[parts.length - 1]].map(function (part, index) {
        const beside = place.cloneRange();
        if (index === 0) {
          if (part.node.nodeType === Node.TEXT_NODE) { beside.setEnd(part.node, part.from); } else { beside.setEndBefore(part.node); }
        } else if (part.node.nodeType === Node.TEXT_NODE) {
          beside.setStart(part.node, part.to);
        } else {
          beside.setStartAfter(part.node);
        }
        const rest = beside.cloneContents();
        return /\S/.test(rest.textContent) || rest.querySelector('hr, img, audio, video, .editor-protected-block') !== null;
      });
      const leaves = parts.map(cutLeaf);
      if (off) {
        unmarkLeaves(pane, leaves, mark);
        unlinkWholeAddresses(leaves);
      } else {
        markLeaves(pane, leaves.filter(function (leaf) { return mark !== 'bold' || !paneElement(leaf).closest(BOLD_AS_IT_IS); }), mark);
      }
      place.setStartBefore(leaves[0]);
      place.setEndAfter(leaves[leaves.length - 1]);
      if (leaves[0].nodeType === Node.TEXT_NODE) { place.setStart(leaves[0], 0); }
      if (leaves[leaves.length - 1].nodeType === Node.TEXT_NODE) { place.setEnd(leaves[leaves.length - 1], leaves[leaves.length - 1].length); }
      const [first, last] = ends.map(placeAgain);
      if (more[0] && pane.contains(first[0])) { place.setStart(first[0], first[1]); }
      if (more[1] && pane.contains(last[0])) { place.setEnd(last[0], last[1]); }
      return true;
    });
  }

  // Bullets or Numbers. Where the line begins after a line break that stands in
  // bold or italics, the browser puts the list in there with it, and all of the
  // list would show, and be stored, in them. There the list comes out of them,
  // in one step with the command, so that every letter keeps what it had.
  function toggleList(root, visual, command) {
    const was = mdShown(Array.from(visual.childNodes));
    const marks = 'strong, b, em, i, span';
    document.execCommand(command, false, null);
    if (mdShown(Array.from(visual.childNodes)) === was || !selectionInside(visual)) {
      visual.dispatchEvent(new Event('input', { bubbles: true }));
      return;
    }
    const made = visual.cloneNode(true);
    const selected = rangeInside(visual);
    const ends = [[selected.startContainer, selected.startOffset], [selected.endContainer, selected.endOffset]].map(function (end) {
      return [nodeAtPath(made, nodePath(visual, end[0])), end[1]];
    });
    made.querySelectorAll('ul, ol').forEach(function (list) {
      while (list.parentElement !== made && list.parentElement.matches(marks)) {
        const around = list.parentElement;
        const rest = around.cloneNode(false);
        while (list.nextSibling) { rest.appendChild(list.nextSibling); }
        around.after(list);
        if (rest.firstChild) { list.after(rest); }
        if (!around.firstChild) { around.remove(); }
      }
    });
    if (mdShown(Array.from(made.childNodes)) !== was || ends.some(function (end) { return end[0] === made; })) {
      visual.dispatchEvent(new Event('input', { bubbles: true }));
      return;
    }
    document.execCommand('undo');
    editPane(root, visual, function (pane, place) {
      pane.replaceChildren.apply(pane, Array.from(made.childNodes));
      place.setStart(ends[0][0], ends[0][1]);
      place.setEnd(ends[1][0], ends[1][1]);
      return !place.collapsed;
    });
  }

  // Where Bold or Italic was pressed last at a caret, a node and an offset.
  const switchedAt = new WeakMap();

  function wasSwitchedHere(visual, range) {
    const at = switchedAt.get(visual);
    return !!at && at[0] === range.startContainer && at[1] === range.startOffset;
  }

  // Enter and Shift+Enter take what was switched along to the next line, as
  // the browser does. Called before and after each change of the pane.
  const switchedMarks = new WeakMap();

  function moveSwitch(visual, event) {
    const enter = /^insert(Paragraph|LineBreak)$/.test(event.inputType || '') && selectionInside(visual);
    const range = enter ? rangeInside(visual) : null;
    if (event.type === 'beforeinput') {
      switchedMarks.delete(visual);
      if (range && range.collapsed && wasSwitchedHere(visual, range)) { switchedMarks.set(visual, caretMarks(visual, range)); }
    } else if (range && range.collapsed && switchedMarks.has(visual)) {
      switchedAt.set(visual, [range.startContainer, range.startOffset]);
      // Where the caret came to stand beside a link, the browser's word is for
      // the text in it.
      const now = caretMarks(visual, range);
      Object.keys(now).forEach(function (mark) {
        if (now[mark].wanted !== switchedMarks.get(visual)[mark].wanted) { document.execCommand(mark, false, null); }
      });
    }
  }

  // text at a caret in pane, in the marks that are wanted there, with the caret
  // after it. At the end of a link, of code, or of text with a mark that is not
  // wanted, it goes after that, and at the start before it.
  function insertMarked(pane, place, text, marks) {
    // Whether node shows nothing after the caret, or before it.
    function shows(node, after) {
      const beside = document.createRange();
      beside.selectNodeContents(node);
      beside[after ? 'setStart' : 'setEnd'](place.startContainer, place.startOffset);
      return beside.toString() !== '';
    }
    // The line break that holds the caret at the end of a block goes.
    let block = paneElement(place.startContainer);
    while (block !== pane && !isPaneBlock(block)) { block = block.parentElement; }
    const last = paneLeaves(Array.from(block.childNodes)).pop();
    if (last && last.nodeName === 'BR' && !shows(block, true) && place.comparePoint(last, 0) >= 0) { last.remove(); }
    const left = ['a', 'code'].concat(Object.keys(marks).filter(function (mark) {
      return marks[mark].has && !marks[mark].wanted;
    }).map(function (mark) { return PANE_MARKS[mark].any; })).join(', ');
    let at = paneElement(place.startContainer).closest(left);
    while (at && at !== pane && pane.contains(at)) {
      const around = at.parentElement.closest(left);
      if (!shows(at, true)) {
        place.setStartAfter(at);
      } else if (!shows(at, false)) {
        place.setStartBefore(at);
      }
      place.collapse(true);
      if (!paneLeaves([at]).length) { at.remove(); }
      at = around;
    }
    const leaf = document.createTextNode(text.replace(/^ | $/g, '\u00A0'));
    place.insertNode(leaf);
    ['italic', 'bold'].forEach(function (mark) {
      if (marks[mark].wanted === hasPaneMark(leaf, mark)) { return; }
      (marks[mark].wanted ? markLeaves : unmarkLeaves)(pane, [leaf], mark);
    });
    place.setStart(leaf, leaf.length);
    place.collapse(true);
  }

  // Whether marks leave the browser something it cannot write as elements: a
  // mark that ends, a second one, or one beside a link. One mark in plain text
  // it can. switched says that Bold or Italic was pressed at this caret: beside
  // a link the browser goes by the text in it then, also once it was pressed
  // again. So it does after a deletion or a list button, where that text has
  // other marks than the place beside the link.
  function marksNeedHelp(marks, switched) {
    const kinds = Object.keys(marks);
    const has = kinds.filter(function (mark) { return marks[mark].has; });
    const wanted = kinds.filter(function (mark) { return marks[mark].wanted; });
    return (marks.bold.beside && (switched || kinds.some(function (mark) { return marks[mark].unlike; })))
      || (has.join() !== wanted.join() && (has.length > 0 || wanted.length > 1 || marks.bold.beside));
  }

  // What is typed first after a switch. Typing goes on in what is written
  // here.
  function typeMarked(root, visual, event) {
    if (event.inputType !== 'insertText' || event.isComposing || !event.data || !selectionInside(visual)) { return; }
    const range = rangeInside(visual);
    if (!range.collapsed || codeAround(range.startContainer, visual)) { return; }
    const marks = caretMarks(visual, range);
    const switched = wasSwitchedHere(visual, range);
    // Without a switch, only beside a link, and where text that had both was
    // taken out.
    if (!marksNeedHelp(marks, switched) || (!switched && !marks.bold.beside && (marks.bold.has || marks.italic.has))) { return; }
    event.preventDefault();
    editPane(root, visual, function (pane, place) { insertMarked(pane, place, event.data, marks); });
  }

  // What an input method writes is the browser's to put in, letter by letter.
  // Where a switch before it needs help, or a link beside it, startComposing()
  // keeps the block as it was, and once the text is there, endComposing() puts
  // it in that block, if the browser's has other marks.
  function startComposing(visual) {
    const range = rangeInside(visual);
    if (!range.collapsed || codeAround(range.startContainer, visual)) { return null; }
    const switched = wasSwitchedHere(visual, range);
    const marks = caretMarks(visual, range);
    const block = Array.from(visual.childNodes).find(function (node) { return node.contains(range.startContainer); });
    if (!block || !marksNeedHelp(marks, switched) || (!switched && !marks.bold.beside)) { return null; }
    return { marks: marks, index: nodePath(visual, block)[0], blocks: visual.childNodes.length, was: block.cloneNode(true), path: nodePath(block, range.startContainer), offset: range.startOffset };
  }

  function endComposing(root, visual, began, text) {
    if (!began || !text || visual.childNodes.length !== began.blocks) { return; }
    const holder = document.createElement('div');
    holder.appendChild(began.was);
    const place = document.createRange();
    place.setStart(nodeAtPath(began.was, began.path), began.offset);
    insertMarked(holder, place, text, began.marks);
    const now = visual.childNodes[began.index];
    if (!now || mdShown([now]) === mdShown(Array.from(holder.childNodes))) { return; }
    editPane(root, visual, function (pane, range) {
      const end = [place.startContainer, place.startOffset];
      pane.childNodes[began.index].replaceWith.apply(pane.childNodes[began.index], Array.from(holder.childNodes));
      range.setStart(end[0], end[1]);
      range.collapse(true);
    });
  }

  // The toolbar's Bold and Italic show whether they are on, for what is
  // selected or typed next.
  function showPaneMarks(root, visual) {
    const range = selectionInside(visual) ? rangeInside(visual) : null;
    const covered = range && !range.collapsed ? coveredLeaves(visual, range) : [];
    const marks = range && range.collapsed && !codeAround(range.startContainer, visual) ? caretMarks(visual, range) : {};
    Object.keys(PANE_MARKS).forEach(function (mark) {
      const on = marks[mark] ? marks[mark].wanted : allMarked(covered, mark);
      root.querySelectorAll('[data-command="' + mark + '"]').forEach(function (button) { button.setAttribute('aria-pressed', on ? 'true' : 'false'); });
    });
  }

  // HTML in place of what range holds, with the caret after it. What takes
  // the place of the text of several table cells goes in the first of them.
  function insertHtmlAt(range, html) {
    const from = range.startContainer.nodeType === Node.ELEMENT_NODE ? range.startContainer : range.startContainer.parentNode;
    const cell = from ? from.closest('td, th') : null;
    range.deleteContents();
    if (cell && /^(table|thead|tbody|tfoot|tr)$/i.test(range.startContainer.nodeName)) {
      range.selectNodeContents(cell);
      range.collapse(false);
    }
    const template = document.createElement('template');
    template.innerHTML = html;
    const last = template.content.lastChild;
    range.insertNode(template.content);
    if (last) {
      range.setStartAfter(last);
      range.collapse(true);
    }
  }

  // The code box or the code span node is in, or null.
  function codeAround(node, container) {
    let found = null;
    for (; node && node !== container; node = node.parentNode) {
      if (node.nodeType === Node.ELEMENT_NODE && /^(pre|code)$/i.test(node.tagName)) { found = node; }
    }
    return found;
  }

  // Text as it is, in place of what range holds, in the code box or code
  // span box the range starts in. A code span is on one line.
  function insertCodeText(range, box, text) {
    range.deleteContents();
    if (!box.contains(range.startContainer)) {
      range.selectNodeContents(box.querySelector('code') || box);
      range.collapse(false);
    }
    const node = document.createTextNode(/^pre$/i.test(box.tagName) ? text : text.replace(/\n/g, ' '));
    range.insertNode(node);
    range.setStart(node, node.length);
    range.collapse(true);
  }

  // The heading or the list item node is in, which Markdown has one line for,
  // or null: not in a code box, nor in a quote or a table that a list item holds.
  function inOneLine(pane, node) {
    const block = paneElement(node).closest('h1, h2, h3, h4, h5, h6, li, pre, blockquote, td, th');
    return block !== null && pane.contains(block) && /^(H[1-6]|LI)$/.test(block.tagName) ? block : null;
  }

  // A part of a heading's text that is selected in the pane, as HTML of a
  // line, or '' where the selection is not one. The browser copies it as a
  // heading, which it would be wherever it is pasted. A whole one stays one.
  function partOfHeading(pane, range) {
    const heading = paneElement(range.startContainer).closest('h1, h2, h3, h4, h5, h6');
    if (range.collapsed || !heading || !pane.contains(heading) || !heading.contains(range.endContainer)
      || range.toString().trim() === '' || range.toString().trim() === heading.textContent.trim()) { return ''; }
    let part = range.cloneContents();
    for (let at = paneElement(range.commonAncestorContainer); at !== heading; at = at.parentElement) {
      const around = at.cloneNode(false);
      around.appendChild(part);
      part = around;
    }
    const holder = document.createElement('div');
    holder.appendChild(part);
    return holder.innerHTML;
  }

  // The blocks the Visual pane splits to take pasted blocks: the paragraph
  // or heading the caret is in.
  const PASTE_SPLIT_TAGS = /^(p|h[1-6])$/i;

  // Pasted HTML, in place of what range holds in the pane, container. A lone
  // paragraph goes in at the caret, as text of the paragraph it is pasted
  // into. Other
  // blocks (a list, a code block, a table, a quote, several paragraphs)
  // never go inside a paragraph or heading: it is split at the caret, and
  // the pasted blocks go between its halves. A half with no text is not
  // kept, so pasting at the start or end of a paragraph adds no empty one.
  function insertPastedHtml(range, html, container) {
    const template = document.createElement('template');
    template.innerHTML = html;
    const nodes = Array.from(template.content.childNodes).filter(function (node) {
      return !(node.nodeType === Node.TEXT_NODE && (node.nodeValue || '').trim() === '');
    });
    if (nodes.length === 1 && nodes[0].nodeType === Node.ELEMENT_NODE && nodes[0].tagName.toLowerCase() === 'p') {
      insertHtmlAt(range, nodes[0].innerHTML);
      return;
    }
    if (!nodes.some(mdIsBlockNode)) {
      insertHtmlAt(range, html);
      return;
    }
    let block = range.startContainer.nodeType === Node.ELEMENT_NODE ? range.startContainer : range.startContainer.parentNode;
    while (block && block !== container && !(block.nodeType === Node.ELEMENT_NODE && PASTE_SPLIT_TAGS.test(block.tagName))) {
      block = block.parentNode;
    }
    if (!block || block === container) {
      insertHtmlAt(range, html);
      return;
    }
    range.deleteContents();
    const textOf = function (from, to) {
      const part = document.createRange();
      part.setStart(from[0], from[1]);
      part.setEnd(to[0], to[1]);
      const holder = document.createElement('div');
      holder.appendChild(part.cloneContents());
      return !mdNodeIsEmpty(holder);
    };
    const caretPoint = [range.startContainer, range.startOffset];
    const hasHead = textOf([block, 0], caretPoint);
    const hasTail = textOf(caretPoint, [block, block.childNodes.length]);
    let caretIn = null;
    if (hasHead && hasTail) {
      const tail = document.createRange();
      tail.setStart(caretPoint[0], caretPoint[1]);
      tail.setEnd(block, block.childNodes.length);
      const second = document.createElement(block.tagName.toLowerCase());
      second.appendChild(tail.extractContents());
      block.after.apply(block, nodes.concat([second]));
      caretIn = second;
    } else if (hasTail) {
      block.before.apply(block, nodes);
      caretIn = block;
    } else if (hasHead) {
      block.after.apply(block, nodes);
    } else {
      block.replaceWith.apply(block, nodes);
    }
    if (caretIn) {
      range.selectNodeContents(caretIn);
      range.collapse(true);
    } else {
      const last = nodes[nodes.length - 1];
      if (last.nodeType === Node.ELEMENT_NODE && !/^(hr|img|audio|video)$/i.test(last.tagName)) {
        range.selectNodeContents(last);
        range.collapse(false);
      } else {
        range.setStartAfter(last);
        range.collapse(true);
      }
    }
  }

  // Where the caret was last in each Visual pane, and the Markdown fields
  // the owner has been in: focus that has gone elsewhere since, as to the
  // Add Media window, does not move where media and rules go.
  const paneCarets = new WeakMap();
  const fieldsWithCaret = new WeakSet();

  // Focuses the pane with the caret where it was. Where it has not been in
  // the pane yet, it goes to the end with atEnd, or where the browser puts it.
  function focusPane(visual, atEnd) {
    const inside = selectionInside(visual);
    const caret = inside ? null : paneCarets.get(visual);
    visual.focus();
    if (inside || (!caret && !atEnd)) { return; }
    const range = caret || document.createRange();
    if (!caret) {
      range.selectNodeContents(visual);
      range.collapse(false);
    }
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
  }

  // Text on lines of its own at the caret of the Markdown field, or at its
  // end where the owner has not been in it. alone keeps a blank line before
  // it as well.
  function insertTextIntoTextarea(textarea, text, alone) {
    const range = fieldsWithCaret.has(textarea) || textarea.selectionEnd > 0
      ? selectedRange(textarea)
      : { start: textarea.value.length, end: textarea.value.length };
    const before = textarea.value.slice(0, range.start);
    const after = textarea.value.slice(range.end);
    let prefix = '';
    if (before && !before.endsWith('\n')) {
      prefix = '\n\n';
    } else if (alone && before.trim() !== '' && !/\n[ \t]*\n$/.test(before)) {
      prefix = '\n';
    }
    const suffix = after && !after.startsWith('\n') ? '\n\n' : '';
    textarea.value = before + prefix + text + suffix + after;
    const cursor = (before + prefix + text).length;
    textarea.focus();
    textarea.setSelectionRange(cursor, cursor);
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
  }

  function selectedRange(textarea) {
    return {
      start: typeof textarea.selectionStart === 'number' ? textarea.selectionStart : textarea.value.length,
      end: typeof textarea.selectionEnd === 'number' ? textarea.selectionEnd : textarea.value.length
    };
  }

  function replaceTextareaSelection(textarea, replacement, cursorOffset) {
    const range = selectedRange(textarea);
    const before = textarea.value.slice(0, range.start);
    const after = textarea.value.slice(range.end);
    textarea.value = before + replacement + after;
    const cursor = before.length + (typeof cursorOffset === 'number' ? cursorOffset : replacement.length);
    textarea.focus();
    textarea.setSelectionRange(cursor, cursor);
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
  }

  function wrapTextareaSelection(textarea, before, after, placeholder) {
    const range = selectedRange(textarea);
    const selected = textarea.value.slice(range.start, range.end) || placeholder || '';
    replaceTextareaSelection(textarea, before + selected + after, before.length + selected.length);
  }

  function linePrefixTextareaSelection(textarea, prefix, placeholder) {
    const range = selectedRange(textarea);
    const selected = textarea.value.slice(range.start, range.end) || placeholder || '';
    const lines = selected.split('\n');
    const replacement = lines.map(function (line, index) {
      if (prefix === 'ordered') {
        return (index + 1) + '. ' + line.replace(/^\d+\.\s+/, '');
      }
      return prefix + line.replace(/^([#>\-*+]\s+)/, '');
    }).join('\n');
    replaceTextareaSelection(textarea, replacement, replacement.length);
  }

  function applyMarkdownCommand(root, command, value) {
    const textarea = root.querySelector('#body_markdown');
    if (!textarea) { return; }
    if (command === 'rule') {
      insertTextIntoTextarea(textarea, '---', true);
      return;
    }
    textarea.focus();

    if (command === 'heading') {
      linePrefixTextareaSelection(textarea, value || '## ', 'Heading');
      return;
    }
    if (command === 'bold') {
      wrapTextareaSelection(textarea, '**', '**', 'bold text');
      return;
    }
    if (command === 'italic') {
      wrapTextareaSelection(textarea, '*', '*', 'italic text');
      return;
    }
    if (command === 'link') {
      const range = selectedRange(textarea);
      const selected = textarea.value.slice(range.start, range.end) || 'link text';
      const target = linkButtonTarget(window.prompt('Enter the link URL'));
      if (target) {
        replaceTextareaSelection(textarea, '[' + selected + '](' + target + ')', selected.length + 3);
      }
      return;
    }
    if (command === 'unordered-list') {
      linePrefixTextareaSelection(textarea, '- ', 'List item');
      return;
    }
    if (command === 'ordered-list') {
      linePrefixTextareaSelection(textarea, 'ordered', 'List item');
      return;
    }
    if (command === 'quote') {
      linePrefixTextareaSelection(textarea, '> ', 'Quoted text');
      return;
    }
    if (command === 'code') {
      const range = selectedRange(textarea);
      const selected = textarea.value.slice(range.start, range.end);
      if (selected.indexOf('\n') !== -1) {
        replaceTextareaSelection(textarea, '```\n' + selected + '\n```', selected.length + 4);
      } else {
        wrapTextareaSelection(textarea, '`', '`', 'code');
      }
    }
  }

  function mediaFromButton(button) {
    return {
      url: button.getAttribute('data-media-url') || '',
      path: button.getAttribute('data-media-path') || button.getAttribute('data-media-url') || '',
      alt: button.getAttribute('data-media-alt') || '',
      label: button.getAttribute('data-media-label') || button.getAttribute('data-media-alt') || '',
      mime: button.getAttribute('data-media-mime') || '',
      kind: button.getAttribute('data-media-kind') || '',
      caption: button.getAttribute('data-media-caption') || '',
      markdown: button.getAttribute('data-media-markdown') || ''
    };
  }

  function insertMediaIntoEditor(root, data, overrideLabel, overrideCaption) {
    const textarea = root.querySelector('#body_markdown');
    const visual = root.querySelector('#visual-editor');
    const current = root.getAttribute('data-current-mode') || 'visual';
    const markdown = mediaMarkdown(data, overrideLabel, overrideCaption);

    if (current === 'markdown' && textarea) {
      insertTextIntoTextarea(textarea, markdown);
      updateEditorMetrics(root);
      scheduleComposerViewportFill(root);
      return;
    }

    if (current === 'preview') {
      setMode(root, 'visual');
    }

    if (visual) {
      focusPane(visual, true);
      editPane(root, visual, function (pane, range) {
        // Media goes after a code box, not in its code.
        const box = codeAround(range.startContainer, pane);
        if (box && /^pre$/i.test(box.tagName)) {
          range.setStartAfter(box);
          range.collapse(true);
        }
        insertPastedHtml(range, mediaHtml(data, overrideLabel, overrideCaption), pane);
      });
      updateEditorMetrics(root);
      scheduleComposerViewportFill(root);
      return;
    }

    if (textarea) {
      insertTextIntoTextarea(textarea, markdown);
    }
  }

  function setupEditorPhotoGallery(form, root) {
    if (!form || form._bmsPhotoGalleryController) { return form ? form._bmsPhotoGalleryController : null; }
    const shell = form.querySelector('[data-editor-photo-gallery]');
    if (!shell) { return null; }
    const list = shell.querySelector('[data-editor-photo-gallery-list]');
    const fields = shell.querySelector('[data-editor-photo-gallery-fields]');
    const empty = shell.querySelector('[data-editor-photo-gallery-empty]');
    const countNode = shell.querySelector('[data-editor-photo-gallery-count]');
    const featuredInput = form.querySelector('input[name="featured_media"]');
    const max = Math.max(1, Math.min(4, parseInt(shell.getAttribute('data-gallery-max') || '4', 10) || 4));
    let items = [];
    let managed = false;

    shell.querySelectorAll('[data-gallery-item]').forEach(function (node) {
      const path = node.getAttribute('data-gallery-path') || '';
      const url = node.getAttribute('data-gallery-url') || path;
      if (!path) { return; }
      items.push({ path: path, url: url, alt: node.getAttribute('data-gallery-alt') || 'Stream post photo', mime: 'image/' });
    });
    items = items.slice(0, max);

    // The count line shows message, or else how many photos the gallery has.
    function showPhotoCount(message, isError) {
      shared.setStatus(countNode, message || (items.length + ' of ' + max + ' photos'), isError);
    }

    function render(updateFeatured) {
      if (list) {
        list.innerHTML = '';
        items.forEach(function (item, index) {
          const card = document.createElement('div');
          card.className = 'editor-photo-gallery-item';
          const img = document.createElement('img');
          img.src = item.url || item.path;
          img.alt = '';
          img.loading = 'lazy';
          card.appendChild(img);
          const label = document.createElement('span');
          label.textContent = 'Photo ' + (index + 1);
          card.appendChild(label);
          const actions = document.createElement('div');
          actions.className = 'editor-photo-gallery-actions';
          const left = document.createElement('button');
          left.type = 'button';
          left.textContent = '←';
          left.disabled = index === 0;
          left.setAttribute('aria-label', 'Move photo left');
          left.addEventListener('click', function () {
            if (index <= 0) { return; }
            const moved = items.splice(index, 1)[0];
            items.splice(index - 1, 0, moved);
            changed();
          });
          actions.appendChild(left);
          const right = document.createElement('button');
          right.type = 'button';
          right.textContent = '→';
          right.disabled = index === items.length - 1;
          right.setAttribute('aria-label', 'Move photo right');
          right.addEventListener('click', function () {
            if (index >= items.length - 1) { return; }
            const moved = items.splice(index, 1)[0];
            items.splice(index + 1, 0, moved);
            changed();
          });
          actions.appendChild(right);
          const remove = document.createElement('button');
          remove.type = 'button';
          remove.textContent = 'Remove';
          remove.setAttribute('aria-label', 'Remove photo ' + (index + 1));
          remove.addEventListener('click', function () {
            items.splice(index, 1);
            changed();
          });
          actions.appendChild(remove);
          card.appendChild(actions);
          list.appendChild(card);
        });
      }
      if (fields) {
        fields.innerHTML = '';
        items.forEach(function (item) {
          const input = document.createElement('input');
          input.type = 'hidden';
          input.name = 'media_gallery[]';
          input.value = item.path;
          fields.appendChild(input);
        });
      }
      if (empty) { empty.hidden = items.length > 0; }
      showPhotoCount('', false);
      if (featuredInput && updateFeatured && managed) {
        featuredInput.value = items.length ? items[0].path : '';
      }
    }

    // The form's editor counts a change to the gallery as unsaved.
    function changed() {
      managed = true;
      render(true);
      form.dispatchEvent(new Event('bonumark:gallery-changed'));
    }

    const controller = {
      add: function (data) {
        const mime = String(data && data.mime || '').toLowerCase();
        const path = String(data && (data.path || data.public_path || data.url) || '').trim();
        const url = String(data && data.url || path).trim();
        if (!path || mime.indexOf('image/') !== 0) {
          showPhotoCount('Photo galleries only accept image files.', true);
          return false;
        }
        if (items.some(function (item) { return item.path === path; })) {
          showPhotoCount('That photo is already in this gallery.', true);
          return false;
        }
        if (items.length >= max) {
          showPhotoCount('This gallery already has the maximum of ' + max + ' photos.', true);
          return false;
        }
        items.push({ path: path, url: url, alt: String(data.alt || 'Stream post photo'), mime: mime });
        changed();
        return true;
      },
      count: function () { return items.length; }
    };
    form._bmsPhotoGalleryController = controller;
    render(false);
    return controller;
  }

  function addMediaToPhotoGallery(root, data) {
    const form = root ? root.closest('form') : null;
    const controller = setupEditorPhotoGallery(form, root);
    return controller ? controller.add(data || {}) : false;
  }

  function mediaItemButtonHtml(item) {
    const type = mediaTypeFromMimeOrUrl(item.mime, item.url);
    const label = cleanMediaLabel(item.label || item.alt || item.filename, 'Media');
    const thumb = type === 'image'
      ? '<img src="' + escapeHtml(item.url || '#') + '" alt="' + escapeHtml(item.alt || label) + '" loading="lazy">'
      : '<span class="media-file-badge">' + escapeHtml(item.kind || 'File') + '</span>';
    const dimensions = item.width && item.height ? (item.width + '×' + item.height + ' · ') : '';
    const search = String(item.search || (label + ' ' + (item.alt || '') + ' ' + (item.caption || '') + ' ' + (item.kind || '') + ' ' + (item.mime || ''))).toLowerCase();
    return '<button type="button" class="media-picker-item" data-insert-media aria-label="Insert media"'
      + ' data-media-id="' + escapeHtml(item.id || '') + '"'
      + ' data-media-url="' + escapeHtml(item.url || '') + '"'
      + ' data-media-path="' + escapeHtml(item.public_path || item.path || item.url || '') + '"'
      + ' data-media-alt="' + escapeHtml(item.alt || '') + '"'
      + ' data-media-caption="' + escapeHtml(item.caption || '') + '"'
      + ' data-media-label="' + escapeHtml(label) + '"'
      + ' data-media-mime="' + escapeHtml(item.mime || '') + '"'
      + ' data-media-kind="' + escapeHtml(item.kind || '') + '"'
      + ' data-media-markdown="' + escapeHtml(item.markdown || mediaMarkdown(item)) + '"'
      + ' data-media-search-text="' + escapeHtml(search) + '">'
      + '<span class="media-picker-thumb">' + thumb + '</span>'
      + '<span class="media-picker-item-title">' + escapeHtml(label) + '</span>'
      + '<span class="media-picker-item-meta">' + escapeHtml((item.kind || 'Media') + ' · ' + dimensions + (item.size || '')) + '</span>'
      + '</button>';
  }

  function renderMediaLibrary(picker, items) {
    const grid = picker.querySelector('[data-media-library-grid]');
    if (!grid) { return; }
    if (!items || !items.length) {
      grid.innerHTML = '<div class="empty-state compact-empty-state" data-media-empty-state><h3>No media yet.</h3><p class="meta">Upload a file from this window, then insert it directly into the post.</p></div>';
      return;
    }
    grid.innerHTML = items.map(mediaItemButtonHtml).join('');
  }

  function setMediaTab(picker, tabName) {
    let activeTab = null;
    picker.querySelectorAll('[data-media-tab]').forEach(function (button) {
      const active = button.getAttribute('data-media-tab') === tabName;
      button.classList.toggle('active', active);
      button.setAttribute('aria-selected', active ? 'true' : 'false');
      button.setAttribute('tabindex', active ? '0' : '-1');
      if (active) { activeTab = button; }
    });
    picker.querySelectorAll('[data-media-panel]').forEach(function (panel) {
      const active = panel.getAttribute('data-media-panel') === tabName;
      panel.classList.toggle('active', active);
      panel.hidden = !active;
    });
    return activeTab;
  }

  function closeMediaPicker(picker) {
    if (!picker) {
      return;
    }
    picker.hidden = true;
    picker.setAttribute('aria-hidden', 'true');
    restoreDialogReturnFocus();
  }

  function openMediaPicker(root, trigger) {
    const picker = root.parentElement ? root.parentElement.querySelector('[data-media-picker]') : null;
    if (!picker) {
      return false;
    }
    const mode = trigger && trigger.getAttribute ? (trigger.getAttribute('data-media-picker-mode') || 'body') : 'body';
    picker.setAttribute('data-media-picker-mode', mode);
    const pickerTitle = picker.querySelector('#media-picker-title');
    const pickerDescription = picker.querySelector('#media-picker-description');
    if (pickerTitle) { pickerTitle.textContent = mode === 'gallery' ? 'Add Gallery Photo' : 'Add Media'; }
    if (pickerDescription) { pickerDescription.textContent = mode === 'gallery' ? 'Choose or upload an image for this post gallery. Galleries support up to four photos.' : 'Upload a new file or insert something already in the library without leaving the editor.'; }
    const uploadFileInput = picker.querySelector('[data-media-upload-form] input[type="file"]');
    if (uploadFileInput) {
      if (!uploadFileInput.getAttribute('data-original-accept')) { uploadFileInput.setAttribute('data-original-accept', uploadFileInput.getAttribute('accept') || ''); }
      uploadFileInput.setAttribute('accept', mode === 'gallery' ? 'image/*' : (uploadFileInput.getAttribute('data-original-accept') || ''));
    }
    activeDialogReturnTarget = trigger || document.activeElement;
    picker.hidden = false;
    picker.setAttribute('aria-hidden', 'false');
    // Focus moves to the picker's selected tab, so the owner starts on the
    // tab that is open. Without tabs, it moves to the picker's first
    // control, or to the picker itself when it has none.
    const panel = picker.querySelector('.media-picker-panel');
    const tab = picker.querySelector('[data-media-tab][aria-selected="true"]');
    const target = tab || (panel ? focusableElements(panel)[0] || panel : null);
    if (target) {
      target.focus();
    }
    return true;
  }

  function sideCardStorageKey() {
    return 'bonumark-editor-state:sidebar-cards';
  }

  function cardKeyFrom(card, index) {
    const explicit = card.getAttribute('data-editor-card');
    if (explicit) { return explicit; }
    const heading = card.querySelector('h3');
    const label = (heading ? heading.textContent : card.getAttribute('aria-label') || ('card-' + index)).trim();
    return label.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || ('card-' + index);
  }

  function setCardCollapsed(card, toggle, collapsed) {
    card.classList.toggle('is-collapsed', collapsed);
    if (toggle) {
      toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      toggle.textContent = collapsed ? 'Open' : 'Close';
      toggle.setAttribute('aria-pressed', collapsed ? 'true' : 'false');
    }
  }

  function setupSidebarCardState(form) {
    const sidebar = form ? form.querySelector('.editor-sidebar-column') : null;
    if (!sidebar) { return; }
    const key = sideCardStorageKey();
    const state = readStoredJson(key, {});

    sidebar.querySelectorAll('.side-card').forEach(function (card, index) {
      if (card.classList.contains('publish-card') || card.matches('details')) { return; }
      const heading = card.querySelector('h3');
      if (!heading || heading.querySelector('[data-side-card-toggle]')) { return; }
      const cardKey = cardKeyFrom(card, index);
      card.setAttribute('data-side-card-key', cardKey);
      heading.classList.add('side-card-heading');

      const toggle = document.createElement('button');
      toggle.type = 'button';
      toggle.className = 'side-card-toggle';
      toggle.setAttribute('data-side-card-toggle', '');
      toggle.setAttribute('aria-label', 'Toggle ' + (heading.textContent || cardKey));
      heading.appendChild(toggle);

      const hasStoredState = Object.prototype.hasOwnProperty.call(state, cardKey);
      const defaultCollapsed = card.getAttribute('data-editor-default-collapsed') === '1';
      // A card with a note for the owner opens with the editor, however the
      // card was left on this post or another.
      const hasNote = card.hasAttribute('data-editor-card-note');
      setCardCollapsed(card, toggle, !hasNote && (hasStoredState ? state[cardKey] === true : defaultCollapsed));
      toggle.addEventListener('click', function () {
        const current = readStoredJson(key, {});
        const collapsed = !card.classList.contains('is-collapsed');
        current[cardKey] = collapsed;
        writeStoredJson(key, current);
        setCardCollapsed(card, toggle, collapsed);
        const root = form.querySelector('[data-bonumark-editor]');
        if (root) { scheduleComposerViewportFill(root); }
      });
    });
  }

  function defaultScreenControlState() {
    return {
      cards: {
        'post-url': true,
        'stream-post': true,
        'media': true,
        'location': true,
        'revisions': true,
        'page-url': true,
        'page-settings': true,
      },
      metrics: true,
      previewTools: true,
      stickySidebar: true,
      density: 'comfortable',
      layout: 'standard'
    };
  }

  function normalizeScreenControlState(raw) {
    const defaults = defaultScreenControlState();
    const state = Object.assign({}, defaults, raw || {});
    state.cards = Object.assign({}, defaults.cards, (raw && raw.cards) || {});
    ['metrics', 'previewTools', 'stickySidebar'].forEach(function (key) {
      state[key] = state[key] !== false;
    });
    if (['comfortable', 'compact', 'spacious'].indexOf(state.density) === -1) { state.density = 'comfortable'; }
    if (['standard', 'wide', 'single'].indexOf(state.layout) === -1) { state.layout = 'standard'; }
    return state;
  }

  function readScreenControlState() {
    return normalizeScreenControlState(readStoredJson(screenControlsStateKey(), defaultScreenControlState()));
  }

  function writeScreenControlState(state) {
    writeStoredJson(screenControlsStateKey(), normalizeScreenControlState(state));
  }

  function applyScreenControls(form, root, state) {
    if (!form) { return; }
    const normalized = normalizeScreenControlState(state);
    form.classList.toggle('is-density-compact', normalized.density === 'compact');
    form.classList.toggle('is-density-spacious', normalized.density === 'spacious');
    form.classList.toggle('is-wide-editor', normalized.layout === 'wide');
    form.classList.toggle('is-single-column-editor', normalized.layout === 'single');
    form.classList.toggle('has-sticky-sidebar', normalized.stickySidebar !== false);
    form.classList.toggle('no-sticky-sidebar', normalized.stickySidebar === false);

    if (root) {
      const metrics = root.querySelector('[data-editor-metrics]');
      if (metrics) { metrics.hidden = normalized.metrics === false; }
      root.querySelectorAll('[data-screen-preview-tool]').forEach(function (node) {
        node.hidden = normalized.previewTools === false;
      });
    }

    form.querySelectorAll('[data-editor-card]').forEach(function (card) {
      const key = card.getAttribute('data-editor-card');
      if (key === 'publish') {
        card.hidden = false;
        return;
      }
      card.hidden = normalized.cards[key] === false && !card.hasAttribute('data-editor-card-note');
    });
  }

  function syncScreenControlsPanel(shell, state) {
    if (!shell) { return; }
    const normalized = normalizeScreenControlState(state);
    shell.querySelectorAll('[data-screen-card-toggle]').forEach(function (control) {
      const key = control.getAttribute('data-screen-card-toggle');
      control.checked = normalized.cards[key] !== false;
    });
    shell.querySelectorAll('[data-screen-toggle]').forEach(function (control) {
      const key = control.getAttribute('data-screen-toggle');
      control.checked = normalized[key] !== false;
    });
    const density = shell.querySelector('[data-screen-density]');
    if (density) { density.value = normalized.density; }
    const layout = shell.querySelector('[data-screen-layout]');
    if (layout) { layout.value = normalized.layout; }
  }

  function setupScreenControls(form, root) {
    const shell = document.querySelector('[data-editor-screen-controls-shell]');
    if (!shell || !form) { return; }
    const panel = shell.querySelector('[data-screen-controls]');
    const toggle = shell.querySelector('[data-screen-controls-toggle]');
    const close = shell.querySelector('[data-screen-controls-close]');
    let state = readScreenControlState();

    function saveAndApply(next) {
      state = normalizeScreenControlState(next || state);
      writeScreenControlState(state);
      applyScreenControls(form, root, state);
      syncScreenControlsPanel(shell, state);
      scheduleComposerViewportFill(root);
    }

    function setPanelOpen(open) {
      if (!panel || !toggle) { return; }
      panel.hidden = !open;
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    if (toggle) {
      toggle.addEventListener('click', function () {
        setPanelOpen(panel ? panel.hidden : false);
      });
    }
    if (close) { close.addEventListener('click', function () { setPanelOpen(false); }); }

    shell.querySelectorAll('[data-screen-card-toggle]').forEach(function (control) {
      control.addEventListener('change', function () {
        const next = readScreenControlState();
        next.cards[control.getAttribute('data-screen-card-toggle')] = control.checked;
        saveAndApply(next);
      });
    });

    shell.querySelectorAll('[data-screen-toggle]').forEach(function (control) {
      control.addEventListener('change', function () {
        const next = readScreenControlState();
        next[control.getAttribute('data-screen-toggle')] = control.checked;
        saveAndApply(next);
      });
    });

    const density = shell.querySelector('[data-screen-density]');
    if (density) {
      density.addEventListener('change', function () {
        const next = readScreenControlState();
        next.density = density.value;
        saveAndApply(next);
      });
    }

    const layout = shell.querySelector('[data-screen-layout]');
    if (layout) {
      layout.addEventListener('change', function () {
        const next = readScreenControlState();
        next.layout = layout.value;
        saveAndApply(next);
      });
    }

    const openAll = shell.querySelector('[data-side-cards-open]');
    if (openAll) {
      openAll.addEventListener('click', function () {
        const sidebarState = readStoredJson(sideCardStorageKey(), {});
        form.querySelectorAll('.editor-sidebar-column .side-card').forEach(function (card, index) {
          if (card.classList.contains('publish-card')) { return; }
          if (card.matches('details')) { card.open = true; return; }
          const key = card.getAttribute('data-side-card-key') || cardKeyFrom(card, index);
          sidebarState[key] = false;
          setCardCollapsed(card, card.querySelector('[data-side-card-toggle]'), false);
        });
        writeStoredJson(sideCardStorageKey(), sidebarState);
        scheduleComposerViewportFill(root);
      });
    }

    const collapseAll = shell.querySelector('[data-side-cards-collapse]');
    if (collapseAll) {
      collapseAll.addEventListener('click', function () {
        const sidebarState = readStoredJson(sideCardStorageKey(), {});
        form.querySelectorAll('.editor-sidebar-column .side-card').forEach(function (card, index) {
          if (card.classList.contains('publish-card') || card.hidden) { return; }
          if (card.matches('details')) { card.open = false; return; }
          const key = card.getAttribute('data-side-card-key') || cardKeyFrom(card, index);
          sidebarState[key] = true;
          setCardCollapsed(card, card.querySelector('[data-side-card-toggle]'), true);
        });
        writeStoredJson(sideCardStorageKey(), sidebarState);
        scheduleComposerViewportFill(root);
      });
    }

    const reset = shell.querySelector('[data-screen-controls-reset]');
    if (reset) {
      reset.addEventListener('click', function () {
        try { localStorage.removeItem(screenControlsStateKey()); } catch (error) {}
        saveAndApply(defaultScreenControlState());
      });
    }

    syncScreenControlsPanel(shell, state);
    applyScreenControls(form, root, state);
  }


  function openShortcuts(root, trigger) {
    const panel = root.querySelector('[data-shortcuts-panel]');
    const toggle = root.querySelector('[data-shortcuts-toggle]');
    if (!panel) { return; }
    activeDialogReturnTarget = trigger || document.activeElement;
    panel.hidden = false;
    if (toggle) { toggle.setAttribute('aria-expanded', 'true'); }
    const card = panel.querySelector('.editor-shortcuts-card');
    const first = panel.querySelector('[data-shortcuts-close]') || card;
    if (first && typeof first.focus === 'function') { first.focus(); }
  }

  function closeShortcuts(root) {
    const panel = root.querySelector('[data-shortcuts-panel]');
    const toggle = root.querySelector('[data-shortcuts-toggle]');
    if (!panel) { return; }
    panel.hidden = true;
    if (toggle) { toggle.setAttribute('aria-expanded', 'false'); }
    restoreDialogReturnFocus();
  }

  function isTypingTarget(target) {
    if (!target) { return false; }
    const tag = target.tagName ? target.tagName.toLowerCase() : '';
    return target.isContentEditable || tag === 'textarea' || tag === 'input' || tag === 'select';
  }

  function normalizedFormatBlockValue(value) {
    const v = String(value || '').toLowerCase();
    if (v === 'p' || v === 'paragraph') { return '<p>'; }
    if (v === 'h2') { return '<h2>'; }
    if (v === 'h3') { return '<h3>'; }
    if (v === 'blockquote') { return '<blockquote>'; }
    if (v === 'pre') { return '<pre>'; }
    return value || null;
  }

  function applyCommand(root, command, value) {
    const visual = root.querySelector('#visual-editor');
    if (!visual) {
      return;
    }
    focusPane(visual);

    if (command === 'createLink') {
      const target = linkButtonTarget(window.prompt('Enter the link URL'));
      if (target) {
        createLinkAtSelection(visual, target);
        visual.dispatchEvent(new Event('input', { bubbles: true }));
      }
      return;
    }

    if (command === 'insertMedia' || command === 'insertImage') {
      openMediaPicker(root);
      return;
    }

    if (PANE_MARKS[command]) {
      toggleMark(root, visual, command);
      showPaneMarks(root, visual);
      return;
    }

    if (command === 'insertUnorderedList' || command === 'insertOrderedList') {
      toggleList(root, visual, command);
      return;
    }

    if (command === 'formatBlock') {
      document.execCommand(command, false, normalizedFormatBlockValue(value));
      visual.dispatchEvent(new Event('input', { bubbles: true }));
      return;
    }

    document.execCommand(command, false, value || null);
    visual.dispatchEvent(new Event('input', { bubbles: true }));
  }

  // A note for the owner in the editor's status line.
  function showEditorNote(root, text) {
    const line = root.querySelector('[data-editor-save-state]');
    if (!line) { return; }
    line.textContent = text;
    line.setAttribute('data-save-state', 'warning');
  }

  function attachEditor(root) {
    const textarea = root.querySelector('#body_markdown');
    const visual = root.querySelector('#visual-editor');
    if (!textarea || !visual) {
      return;
    }

    // Typing, toolbar commands, pasting, dropping, and media insertion all
    // fire input on the Visual pane. Re-rendering it from Markdown does not.
    let marksShown = 0;
    function showMarksSoon() {
      window.cancelAnimationFrame(marksShown);
      marksShown = window.requestAnimationFrame(function () { showPaneMarks(root, visual); });
    }
    document.addEventListener('selectionchange', function () {
      if (!selectionInside(visual)) { return; }
      const range = window.getSelection().getRangeAt(0);
      paneCarets.set(visual, range.cloneRange());
      takenHere(visual, range);
      showMarksSoon();
    });
    // A key or a press that leaves the caret where it is, as End at the end of
    // a line, can take back what Bold or Italic switched.
    visual.addEventListener('keyup', showMarksSoon);
    visual.addEventListener('pointerup', showMarksSoon);
    textarea.addEventListener('focus', function () { fieldsWithCaret.add(textarea); });
    // They place the caret anew, also where it stood.
    visual.addEventListener('pointerdown', function () { takenAt.delete(visual); });
    visual.addEventListener('keydown', function (event) {
      if (/^(Arrow|Home|End|Page)/.test(event.key)) { takenAt.delete(visual); }
      if ((!event.ctrlKey && !event.metaKey) || event.altKey) { return; }
      const pressed = (event.shiftKey ? 'shift ' : '') + String(event.key).toLowerCase();
      if ((pressed === 'z' && undoReplacedPane(visual)) || (/^(y|shift z)$/.test(pressed) && redoReplacedPane(visual))) { event.preventDefault(); }
    });
    visual.addEventListener('beforeinput', function (event) {
      // Undo and Redo of the browser's own menus, or of a phone's.
      if ((event.inputType === 'historyUndo' && undoReplacedPane(visual)) || (event.inputType === 'historyRedo' && redoReplacedPane(visual))) {
        event.preventDefault();
        return;
      }
      tidyPaneHistory(visual, event);
      moveSwitch(visual, event);
      noteTaken(visual, event);
      // A heading and a list item are one line each: Shift+Enter ends them, as
      // Enter does.
      if (event.inputType === 'insertLineBreak' && selectionInside(visual) && inOneLine(visual, rangeInside(visual).startContainer)) {
        event.preventDefault();
        document.execCommand('insertParagraph');
        // The browser takes no command inside another one: what was switched
        // comes along now.
        moveSwitch(visual, { type: 'input', inputType: 'insertParagraph' });
        return;
      }
      // Bold and Italic of the browser's own menus, or of a phone's.
      if (event.inputType === 'formatBold' || event.inputType === 'formatItalic') {
        event.preventDefault();
        applyCommand(root, event.inputType === 'formatBold' ? 'bold' : 'italic');
        return;
      }
      typeMarked(root, visual, event);
    });
    let composing = null;
    visual.addEventListener('compositionstart', function () { composing = startComposing(visual); });
    visual.addEventListener('compositionend', function (event) {
      endComposing(root, visual, composing, event.data);
      composing = null;
    });
    visual.addEventListener('input', function (event) {
      tidyPaneHistory(visual, event);
      moveSwitch(visual, event);
      noteTaken(visual, event);
      markVisualEdited(root);
    });
    // The browser keeps one row of steps for all fields of the page.
    document.addEventListener('input', function (event) {
      if (event instanceof InputEvent) { keepPaneStep(visual, event); }
    });

    const form = root.closest('form');
    setupEditorPhotoGallery(form, root);
    const globalStateKey = editorGlobalStateKey();
    const postStateKey = editorPostStateKey(form);
    const globalState = readStoredJson(globalStateKey, {});
    const postState = readStoredJson(postStateKey, {});

    function saveGlobalState(patch) {
      const current = readStoredJson(globalStateKey, {});
      writeStoredJson(globalStateKey, Object.assign({}, current, patch || {}));
    }

    function savePostState(patch) {
      const current = readStoredJson(postStateKey, {});
      writeStoredJson(postStateKey, Object.assign({}, current, patch || {}, { updatedAt: new Date().toISOString() }));
    }

    function setEditorMode(rootNode, mode, persist) {
      setMode(rootNode, mode);
      if (persist !== false) {
        saveGlobalState({ lastMode: mode });
        savePostState({ mode: mode });
      }
    }

    function setFocusMode(active, persist) {
      const button = root.querySelector('[data-editor-focus-toggle]');
      root.classList.toggle('is-focus-mode', active);
      document.body.classList.toggle('editor-focus-active', active);
      if (button) {
        button.textContent = active ? 'Exit Focus' : 'Focus Mode';
        button.setAttribute('aria-pressed', active ? 'true' : 'false');
      }
      if (persist !== false) {
        saveGlobalState({ focusMode: active });
      }
      if (active) {
        const activePanel = root.querySelector('.editor-mode-panel.active .visual-editor, .editor-mode-panel.active textarea');
        if (activePanel) { activePanel.focus(); }
      }
      scheduleComposerViewportFill(root);
    }

    root.querySelectorAll('[data-editor-mode]').forEach(function (button) {
      button.addEventListener('click', function () {
        setEditorMode(root, button.getAttribute('data-editor-mode'), true);
      });
    });

    root.querySelectorAll('[data-command]').forEach(function (button) {
      button.addEventListener('click', function () {
        applyCommand(root, button.getAttribute('data-command'), button.getAttribute('data-value'));
        updateEditorMetrics(root);
      });
    });

    root.querySelectorAll('[data-markdown-command]').forEach(function (button) {
      button.addEventListener('click', function () {
        applyMarkdownCommand(root, button.getAttribute('data-markdown-command'), button.getAttribute('data-value'));
        updateEditorMetrics(root);
      });
    });

    root.querySelectorAll('[data-shortcuts-toggle]').forEach(function (button) {
      button.addEventListener('click', function () { openShortcuts(root, button); });
    });
    root.querySelectorAll('[data-shortcuts-close]').forEach(function (button) {
      button.addEventListener('click', function () { closeShortcuts(root); });
    });
    const shortcutsPanel = root.querySelector('[data-shortcuts-panel]');
    if (shortcutsPanel) {
      shortcutsPanel.addEventListener('keydown', function (event) {
        trapFocus(event, shortcutsPanel, function () { closeShortcuts(root); });
      });
      shortcutsPanel.addEventListener('click', function (event) {
        if (event.target === shortcutsPanel) { closeShortcuts(root); }
      });
    }

    root.querySelectorAll('[data-editor-preview-refresh]').forEach(function (button) {
      button.addEventListener('click', function () {
        updatePreview(root);
        updateEditorMetrics(root);
        scheduleComposerViewportFill(root);
      });
    });

    root.querySelectorAll('[data-editor-focus-toggle]').forEach(function (button) {
      button.addEventListener('click', function () {
        setFocusMode(!root.classList.contains('is-focus-mode'), true);
      });
    });

    const picker = root.parentElement ? root.parentElement.querySelector('[data-media-picker]') : null;
    if (picker) {
      picker.querySelectorAll('[data-close-media-picker]').forEach(function (button) {
        button.addEventListener('click', function () { closeMediaPicker(picker); });
      });
      const mediaTabs = Array.from(picker.querySelectorAll('[data-media-tab]'));
      mediaTabs.forEach(function (button, index) {
        button.addEventListener('click', function () { setMediaTab(picker, button.getAttribute('data-media-tab') || 'library'); });
        button.addEventListener('keydown', function (event) {
          if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') { return; }
          event.preventDefault();
          const direction = event.key === 'ArrowRight' ? 1 : -1;
          const nextIndex = (index + direction + mediaTabs.length) % mediaTabs.length;
          const nextTab = mediaTabs[nextIndex];
          if (nextTab) {
            setMediaTab(picker, nextTab.getAttribute('data-media-tab') || 'library');
            nextTab.focus();
          }
        });
      });
      picker.addEventListener('keydown', function (event) {
        trapFocus(event, picker, function () { closeMediaPicker(picker); });
      });
      // Escape closes the open picker wherever focus is, as on a button
      // outside the editor such as the Media tools card's. The picker and the
      // editor close it first when focus is in them.
      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !event.defaultPrevented && !picker.hidden) {
          event.preventDefault();
          closeMediaPicker(picker);
        }
      });
      const mediaSearch = picker.querySelector('[data-media-search]');
      if (mediaSearch) {
        mediaSearch.addEventListener('input', function () {
          const q = String(mediaSearch.value || '').toLowerCase().trim();
          picker.querySelectorAll('[data-insert-media]').forEach(function (button) {
            const haystack = button.getAttribute('data-media-search-text') || '';
            button.hidden = q !== '' && haystack.indexOf(q) === -1;
          });
        });
      }
      picker.addEventListener('click', function (event) {
        const button = event.target.closest ? event.target.closest('[data-insert-media]') : null;
        if (!button || !picker.contains(button)) { return; }
        const altInput = picker.querySelector('[data-media-alt-input]');
        const override = altInput && altInput.value.trim() ? altInput.value.trim() : '';
        const captionInput = picker.querySelector('[data-media-caption-input]');
        const captionOverride = captionInput && captionInput.value.trim() ? captionInput.value.trim() : '';
        const selectedMedia = mediaFromButton(button);
        const pickerMode = picker.getAttribute('data-media-picker-mode') || 'body';
        const completed = pickerMode === 'gallery'
          ? addMediaToPhotoGallery(root, selectedMedia)
          : (insertMediaIntoEditor(root, selectedMedia, override, captionOverride), true);
        if (completed) {
          if (altInput) { altInput.value = ''; }
          if (captionInput) { captionInput.value = ''; }
          closeMediaPicker(picker);
        }
      });

      const uploadForm = picker.querySelector('[data-media-upload-form]');
      const uploadInsert = picker.querySelector('[data-media-upload-insert]');
      const uploadOnly = picker.querySelector('[data-media-upload-only]');
      const uploadStatus = picker.querySelector('[data-media-upload-status]');
      const libraryStatus = picker.querySelector('[data-media-library-status]');
      const endpoint = picker.getAttribute('data-media-endpoint') || '';
      // One upload at a time: while one is in progress both upload buttons
      // are disabled and another press does nothing. Whether an upload
      // inserts its file is the choice made when it started.
      let uploadInProgress = false;
      function setUploadInProgress(inProgress) {
        uploadInProgress = inProgress;
        [uploadInsert, uploadOnly].forEach(function (button) { if (button) { button.disabled = inProgress; } });
        if (uploadForm) { uploadForm.setAttribute('aria-busy', inProgress ? 'true' : 'false'); }
      }
      function setUploadStatus(message) { if (uploadStatus) { uploadStatus.textContent = message || ''; } }
      function mediaUploadPayload() {
        const payload = new FormData();
        if (!uploadForm) { return payload; }
        uploadForm.querySelectorAll('input, textarea, select').forEach(function (field) {
          if (!field.name || field.disabled) { return; }
          if (field.type === 'file') {
            Array.from(field.files || []).forEach(function (file) { payload.append(field.name, file); });
            return;
          }
          if ((field.type === 'checkbox' || field.type === 'radio') && !field.checked) { return; }
          payload.append(field.name, field.value || '');
        });
        return payload;
      }
      function resetMediaUploadPanel() {
        if (!uploadForm) { return; }
        uploadForm.querySelectorAll('input, textarea, select').forEach(function (field) {
          if (field.type === 'hidden') { return; }
          if (field.type === 'file') { field.value = ''; return; }
          if (field.type === 'checkbox' || field.type === 'radio') { field.checked = false; return; }
          field.value = '';
        });
      }
      function handleUpload(insertAfterUpload) {
        if (uploadInProgress || !uploadForm || !endpoint || !window.fetch) { return; }
        const fileInputForUpload = uploadForm.querySelector('input[type="file"][name="media_file"]');
        if (!fileInputForUpload || !fileInputForUpload.files || !fileInputForUpload.files.length) {
          setUploadStatus('Choose a media file before uploading.');
          if (fileInputForUpload && typeof fileInputForUpload.focus === 'function') { fileInputForUpload.focus(); }
          return;
        }
        const payload = mediaUploadPayload();
        payload.append('action', 'upload');
        if ((picker.getAttribute('data-media-picker-mode') || 'body') === 'gallery') {
          payload.append('image_only', '1');
        }
        setUploadStatus('Uploading media...');
        setUploadInProgress(true);
        fetch(endpoint, { method: 'POST', body: payload, credentials: 'same-origin' })
          .then(function (response) { return response.json().then(function (json) { json.status = response.status; return json; }); })
          .then(function (json) {
            if (!json || !json.ok) {
              setUploadStatus((json && json.message) || 'Upload failed.');
              return;
            }
            renderMediaLibrary(picker, json.items || []);
            if (libraryStatus) { libraryStatus.textContent = 'Library refreshed.'; }
            resetMediaUploadPanel();
            setUploadStatus(json.message || 'Media uploaded.');
            if (insertAfterUpload && json.media) {
              const pickerMode = picker.getAttribute('data-media-picker-mode') || 'body';
              const completed = pickerMode === 'gallery'
                ? addMediaToPhotoGallery(root, json.media)
                : (insertMediaIntoEditor(root, json.media, ''), true);
              if (completed) { closeMediaPicker(picker); }
            } else {
              setMediaTab(picker, 'library');
            }
          })
          .catch(function () { setUploadStatus('Upload failed. Check the file type and try again.'); })
          .finally(function () { setUploadInProgress(false); });
      }
      if (uploadOnly) {
        uploadOnly.addEventListener('click', function () { handleUpload(false); });
      }
      if (uploadInsert) {
        uploadInsert.addEventListener('click', function () { handleUpload(true); });
      }
      if (uploadForm && uploadForm.tagName && uploadForm.tagName.toLowerCase() === 'form') {
        uploadForm.addEventListener('submit', function (event) {
          event.preventDefault();
          handleUpload(true);
        });
      }
      const dropzone = picker.querySelector('[data-media-dropzone]');
      const fileInput = uploadForm ? uploadForm.querySelector('input[type="file"]') : null;
      if (dropzone && fileInput) {
        ['dragenter', 'dragover'].forEach(function (name) {
          dropzone.addEventListener(name, function (event) { event.preventDefault(); dropzone.classList.add('dragging'); });
        });
        ['dragleave', 'drop'].forEach(function (name) {
          dropzone.addEventListener(name, function (event) { event.preventDefault(); dropzone.classList.remove('dragging'); });
        });
        dropzone.addEventListener('drop', function (event) {
          const files = event.dataTransfer && event.dataTransfer.files;
          if (files && files.length) {
            fileInput.files = files;
            setUploadStatus(files[0].name + ' ready to upload.');
          }
        });
      }
    }

    ['copy', 'cut'].forEach(function (name) {
      visual.addEventListener(name, function (event) {
        const html = event.clipboardData && selectionInside(visual) ? partOfHeading(visual, rangeInside(visual)) : '';
        if (html === '') { return; }
        event.preventDefault();
        event.clipboardData.setData('text/html', html);
        event.clipboardData.setData('text/plain', window.getSelection().toString());
        if (name === 'cut') {
          noteMarks(visual, rangeInside(visual));
          document.execCommand('delete');
        }
      });
    });

    // In a code box or a code span, the clipboard's text goes in as it is.
    // Elsewhere the clipboard's HTML, or else its text read as Markdown,
    // goes in as the pane shows it, and a text of one line keeps the space
    // at either end of it.
    visual.addEventListener('paste', function (event) {
      const clipboard = event.clipboardData || window.clipboardData;
      if (!clipboard) { return; }
      const html = clipboard.getData('text/html');
      const text = String(clipboard.getData('text/plain') || '').replace(/\r\n?/g, '\n');
      const noAddress = html !== '' && holdsOnlyUnusablePictures(html);
      const picture = noAddress || Array.from(clipboard.items || []).some(function (item) { return item.kind === 'file' && /^image\//i.test(item.type); });
      const kept = noAddress ? { html: '', left: 0 } : withoutUnusablePictures(html);
      const markdown = kept.html ? htmlToMarkdown(kept.html) : '';
      const box = selectionInside(visual) ? codeAround(rangeInside(visual).startContainer, visual) : null;
      const code = box ? text || markdown : '';
      let cleanHtml = '';
      if (!box) {
        cleanHtml = markdown ? markdownToHtml(markdown) : '';
        if (!cleanHtml && text) { cleanHtml = markdownToHtml(text); }
        if (text.indexOf('\n') === -1 && cleanHtml.indexOf('<p>') === 0 && cleanHtml.lastIndexOf('<p>') === 0 && cleanHtml.slice(-4) === '</p>') {
          cleanHtml = '<p>' + (/^[ \t]/.test(text) ? '&nbsp;' : '') + cleanHtml.slice(3, -4) + (/[ \t]$/.test(text) ? '&nbsp;' : '') + '</p>';
        }
      }
      if (!cleanHtml && !code) {
        // The browser would put the picture itself in the text, where the
        // page does not show it.
        if (picture) {
          event.preventDefault();
          showEditorNote(root, 'That picture was not pasted. Use Add Media to upload it and put it here.');
        }
        return;
      }
      event.preventDefault();
      editPane(root, visual, function (pane, range) {
        if (box) {
          insertCodeText(range, codeAround(range.startContainer, pane), code);
        } else {
          insertPastedHtml(range, cleanHtml, pane);
        }
      });
      updateEditorMetrics(root);
      scheduleComposerViewportFill(root);
      if (kept.left > 0 && !code) {
        showEditorNote(root, (kept.left === 1 ? 'A picture in it was' : kept.left + ' pictures in it were') + ' not pasted. Use Add Media to upload ' + (kept.left === 1 ? 'it and put it' : 'them and put them') + ' here.');
      }
    });

    function handleEditorShortcut(event) {
      const modifier = event.ctrlKey || event.metaKey;
      const key = String(event.key || '').toLowerCase();
      const currentMode = root.getAttribute('data-current-mode') || 'visual';

      if (event.key === 'Escape') {
        const openPicker = root.parentElement ? root.parentElement.querySelector('[data-media-picker]:not([hidden])') : null;
        const openShortcutsPanel = root.querySelector('[data-shortcuts-panel]:not([hidden])');
        if (openPicker) { event.preventDefault(); closeMediaPicker(openPicker); return; }
        if (openShortcutsPanel) { event.preventDefault(); closeShortcuts(root); return; }
        if (root.classList.contains('is-focus-mode')) { event.preventDefault(); setFocusMode(false, true); return; }
      }

      if (!modifier) { return; }
      const targetIsEditor = event.target === visual || event.target === textarea || (visual && visual.contains(event.target));
      const targetIsTypingOutsideEditor = isTypingTarget(event.target) && !targetIsEditor;
      if (key === 's') {
        event.preventDefault();
        const submitButton = form ? form.querySelector('.publish-main-button') : null;
        if (submitButton) { submitButton.click(); }
        return;
      }
      if (targetIsTypingOutsideEditor) { return; }
      if (key === '/' && !event.shiftKey) {
        event.preventDefault();
        openShortcuts(root, event.target);
        return;
      }
      if (event.shiftKey && key === 'p') {
        event.preventDefault();
        setEditorMode(root, 'preview', true);
        updatePreview(root);
        return;
      }
      if (event.shiftKey && key === 'f') {
        event.preventDefault();
        setFocusMode(!root.classList.contains('is-focus-mode'), true);
        return;
      }
      if (event.shiftKey && key === 'm') {
        event.preventDefault();
        openMediaPicker(root, event.target);
        return;
      }
      if (key === 'b') {
        event.preventDefault();
        if (currentMode === 'markdown') { applyMarkdownCommand(root, 'bold'); } else { applyCommand(root, 'bold'); }
        updateEditorMetrics(root);
        return;
      }
      if (key === 'i') {
        event.preventDefault();
        if (currentMode === 'markdown') { applyMarkdownCommand(root, 'italic'); } else { applyCommand(root, 'italic'); }
        updateEditorMetrics(root);
        return;
      }
      if (key === 'k') {
        event.preventDefault();
        if (currentMode === 'markdown') { applyMarkdownCommand(root, 'link'); } else { applyCommand(root, 'createLink'); }
        updateEditorMetrics(root);
      }
    }

    root.addEventListener('keydown', handleEditorShortcut);

    setupSidebarCardState(form);
    setupScreenControls(form, root);

    const preferredMode = safeEditorMode(postState.mode || globalState.lastMode || root.getAttribute('data-default-mode') || 'visual', 'visual');
    const preferredFocus = globalState.focusMode === true;

    if (form) {
      let dirty = false;
      const autosaveEnabled = root.getAttribute('data-autosave-enabled') === '1';
      const titleField = form.querySelector('#stream_title, #page_title');
      const slugField = form.querySelector('#stream_slug, #page_slug');
      const saveState = root.querySelector('[data-editor-save-state]');
      const banner = root.querySelector('[data-autosave-banner]');
      const restoreButton = root.querySelector('[data-autosave-restore]');
      const discardButton = root.querySelector('[data-autosave-discard]');
      const autosaveSessionStorageKey = 'bonumark-editor-session:' + location.pathname;
      const autosaveKeyField = form.querySelector('input[name="autosave_key"]');
      const autosaveSavedAtField = form.querySelector('input[name="autosave_saved_at"]');
      // The copy in the banner, those it can offer after it, and the texts the
      // owner discarded, which this page offers no more.
      let offeredCopy = null;
      let copiesBehind = [];
      const discardedTexts = [];
      // Whether anything was typed here, how often and when last, and the texts
      // this page kept last, on the server and in the browser.
      let typed = false;
      let edits = 0;
      let typedAt = 0;
      const keptHere = { server: null, browser: null };
      // Whether there is something here that the last autosave didn't have. An
      // editor that nobody typed in since sends nothing.
      let toAutosave = false;
      // The copy on the server that this editor may write over: the one that
      // was there as it opened, or that the owner restored or discarded here.
      // One another editor keeps there later stays, and is offered.
      let shownCopy = null;
      // Whether a save of what is here is on its way.
      let submitted = false;
      const autosaveSessionKey = (function () {
        const explicitKey = autosaveKeyField && autosaveKeyField.value ? String(autosaveKeyField.value) : '';
        if (explicitKey.indexOf('bonumark-autosave:') === 0) {
          return explicitKey.replace(/^bonumark-autosave:/, '');
        }
        const recordFile = editorRecordFile(form);
        if (recordFile) {
          return location.pathname + ':file:' + recordFile;
        }
        // Server-first autosave needs a stable key so a new-post recovery can follow the user across browsers.
        // Older builds used a random sessionStorage key, which kept new-post autosaves trapped on one machine.
        return location.pathname + ':new-stream-post';
      }());
      function autosaveKeyValue() {
        const explicitKey = autosaveKeyField && autosaveKeyField.value ? String(autosaveKeyField.value) : '';
        return explicitKey || ('bonumark-autosave:' + autosaveSessionKey);
      }
      // A save sends the key this editor keeps its browser copy under. Once
      // the server has saved the post, the next Admin page deletes that copy
      // (bms_note_saved_editor_copy() and assets/admin.js).
      if (!autosaveKeyField) {
        const keyField = document.createElement('input');
        keyField.type = 'hidden';
        keyField.name = 'autosave_key';
        keyField.value = autosaveKeyValue();
        form.appendChild(keyField);
      }
      // The key an earlier version kept this post's browser copy under: by
      // its file, not its id.
      const autosaveEarlierKey = autosaveKeyValue().replace(/:post:\d+$/, function () { return ':file:' + editorRecordFile(form); });
      // What the keys start with of the copies that editors keep once the
      // post has changed elsewhere since they were opened, one for each
      // editor. Another tab neither writes over them nor deletes them.
      const autosaveOlderKeys = autosaveKeyValue() + ':older:';
      // Where this tab keeps what is here when the page is left (noteLeft()),
      // for this place in its history: Back, or Forward, shows it again.
      const leftKeys = 'bonumark-autosave:' + location.pathname + ':left:';
      // Whether an editor of this version was at this place before: it noted
      // what it left, if anything.
      let wasHere = false;
      const leftKey = leftKeys + (function () {
        const place = Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
        try {
          const state = window.history.state && typeof window.history.state === 'object' ? window.history.state : {};
          if (typeof state.bonumarkEditor === 'string') {
            wasHere = true;
            return state.bonumarkEditor;
          }
          window.history.replaceState(Object.assign({}, state, { bonumarkEditor: place }), '');
        } catch (error) {}
        return place;
      }());
      // The editors the text here went through before this one: the page it
      // came back from with Back or Forward (bringBack()), and those of the
      // copies that were restored here. Until when, in time.
      const wentThrough = {};
      // How far this browser's clock is behind the site's, in milliseconds,
      // from the last answer about its autosave. The copies it keeps are
      // compared with times of the site's.
      let clockBehind = 0;
      function learnClock(data) {
        const now = data ? parseAutosaveTimestamp(data.now) : 0;
        if (now) { clockBehind = now - Date.now(); }
      }
      // When the post was made. A browser copy says it too: once a site was
      // set up anew at the same address, an id can be another post's.
      const postCreated = form.getAttribute('data-editor-post-created') || '';
      const autosaveUrl = root.getAttribute('data-autosave-url') || '';
      // The server keeps an autosave's time in UTC and sends it without a
      // zone ("2026-12-14 15:04:05"); a browser would read that as its own
      // local time. A time without a zone is read as UTC.
      function parseAutosaveTimestamp(value) {
        if (!value) { return 0; }
        let normalized = String(value).trim();
        if (normalized.indexOf('T') === -1) { normalized = normalized.replace(' ', 'T'); }
        if (/T\d{2}:\d{2}(:\d{2}(\.\d+)?)?$/.test(normalized)) { normalized += 'Z'; }
        const parsed = Date.parse(normalized);
        return Number.isNaN(parsed) ? 0 : parsed;
      }
      const savedBaselineTime = parseAutosaveTimestamp(autosaveSavedAtField ? autosaveSavedAtField.value : '');
      // The form of a save that was refused holds what was sent then, and says
      // when that was. What was typed after it, and kept, is newer, and a
      // reload offers it. Until the owner has chosen, or typed (heldBack), this
      // form writes over no kept copy by itself. Its address names the form.
      const refused = form.hasAttribute('data-editor-unsaved');
      // What the post held as this page was made, whatever the browser has put
      // back by now. A refused form doesn't say.
      const storedText = refused ? null : textarea.defaultValue;
      // Whether an editor only cut something off what it opened with, and
      // whether the post, or another editor, has the text of one: of a cut,
      // only the same text is it.
      function isCut(markdown) {
        return storedText !== null && storedText.indexOf(markdown.trim()) !== -1;
      }
      function hasText(holds, markdown, cut) {
        return cut ? holds.trim() === markdown.trim() : holds.indexOf(markdown.trim()) !== -1;
      }
      const refusedAt = parseAutosaveTimestamp(form.getAttribute('data-editor-unsaved'));
      const refusedForm = refused ? new URLSearchParams(window.location.search).get('typed') || '' : '';
      let heldBack = refused;
      // The copy of an editor whose post had changed elsewhere holds a text
      // the post never had, also in the second the post was saved. One that
      // stays is the owner's until they choose, whatever is saved meanwhile.
      function autosaveIsNewerThanSaved(saved) {
        if (!saved || !saved.savedAt || saved.stays) { return true; }
        if (!savedBaselineTime) { return true; }
        return parseAutosaveTimestamp(saved.savedAt) > savedBaselineTime + (saved.older ? -1 : 1000);
      }
      // Whether a copy is newer than the text the editor opened with. One this
      // browser kept says which refused form it was typed in, whatever its
      // clock says.
      function isNewerCopy(saved) {
        if (!refused) { return autosaveIsNewerThanSaved(saved); }
        return !refusedAt || (refusedForm !== '' && saved.refusedForm === refusedForm) || parseAutosaveTimestamp(saved.savedAt) > refusedAt;
      }
      function currentMarkdown() {
        syncVisualToMarkdown(root);
        return textarea.value;
      }
      // What a copy keeps of the title, the slug or the description: '' while
      // the field still holds what the site made for the post and the owner
      // has left it alone. A copy restored later then leaves the post's own,
      // which may have followed its text since.
      function ownValue(name, field) {
        const made = form.querySelector('input[name="stream_as_made[' + name + ']"], input[name="page_as_made[' + name + ']"]');
        const value = field ? field.value : '';
        if (made && !made.disabled && made.value === value) { return ''; }
        // A Page's Slug that follows its title is not the owner's either.
        return name === 'slug' && field && field.getAttribute('data-follows-title') === '1' ? '' : value;
      }
      function snapshot() {
        return {
          title: ownValue('title', titleField),
          slug: ownValue('slug', slugField),
          markdown: currentMarkdown(),
          postCreated: postCreated,
          account: fieldValue('input[name="form_account"]'),
          editor: fieldValue('input[name="autosave_editor"]'),
          refusedForm: refusedForm,
          cut: isCut(currentMarkdown()),
          savedAt: new Date(Date.now() + clockBehind).toISOString()
        };
      }
      function showSaveState(text, state) {
        if (!saveState) { return; }
        saveState.textContent = text;
        saveState.setAttribute('data-save-state', state || 'ready');
      }
      function hideRestoreBanner(disableActions) {
        if (!banner) { return; }
        banner.hidden = true;
        banner.setAttribute('aria-hidden', 'true');
        banner.classList.add('is-dismissed');
        banner.style.display = 'none';
        if (disableActions) {
          if (restoreButton) { restoreButton.disabled = true; restoreButton.onclick = null; }
          if (discardButton) { discardButton.disabled = true; discardButton.onclick = null; }
        }
      }
      // Shows a text in the editor, with the title and the slug it came with.
      function showText(title, slug, markdown) {
        if (titleField && title !== null && titleField.value !== title) { titleField.value = title; titleField.dispatchEvent(new Event('input', { bubbles: true })); }
        if (slugField && slug !== null && slugField.value !== slug) { slugField.value = slug; slugField.dispatchEvent(new Event('input', { bubbles: true })); }
        textarea.value = markdown;
        renderVisualPane(root, markdown);
        updateEditorMetrics(root);
        scheduleComposerViewportFill(root);
        dirty = true;
        typed = true;
        submitted = false;
        edits += 1;
      }
      function applySnapshot(saved, label) {
        if (!saved || !saved.markdown) { return; }
        const aside = typed && String(saved.markdown).indexOf(currentMarkdown().trim()) === -1 && keepAside();
        // The text of another editor that is only in this browser, where this
        // one keeps its own, is offered when the editor opens again.
        copiesBehind.forEach(function (other) {
          if (other.source === 'browser' && other.place.indexOf(autosaveOlderKeys) !== 0 && !sameEditor(saved, other)) { moveCopy(other, other.editor); }
        });
        // A text that is taken up goes with this editor: a save of it forgets
        // it, and so does the next autosave.
        if (saved.place.indexOf(autosaveOlderKeys) === 0) { moveCopy(saved, fieldValue('input[name="autosave_editor"]')); }
        if (saved.place === 'server') { shownCopy = saved; }
        wentThrough[saved.editor] = parseAutosaveTimestamp(saved.savedAt);
        forgetLeft(saved);
        offeredCopy = null;
        copiesBehind = [];
        showText(saved.title || null, saved.slug || null, saved.markdown);
        hideRestoreBanner(false);
        heldBack = false;
        typedAt = parseAutosaveTimestamp(saved.savedAt);
        // What came from the server is there.
        toAutosave = saved.place !== 'server';
        showSaveState(aside ? label + '. What was here is kept in this browser.' : label, 'dirty');
      }
      // Keeps what is here in this browser under a name of its own, as another
      // text takes its place. It is offered when the editor opens again, until
      // the owner restores or discards it. Says whether it could.
      function keepAside() {
        const name = (Date.now().toString(16) + Math.floor((1 + Math.random()) * 0x100000000).toString(16)).slice(-16);
        try {
          localStorage.setItem(autosaveOlderKeys + name, JSON.stringify(Object.assign(snapshot(), { editor: name, source: 'browser', stays: true })));
          return true;
        } catch (error) {
          return false;
        }
      }
      // Moves a copy in this browser to the name of an editor. Says whether it
      // is there.
      function moveCopy(saved, editor) {
        const place = autosaveOlderKeys + editor;
        if (!editor) { return false; }
        if (saved.place === place) { return true; }
        try {
          localStorage.setItem(place, JSON.stringify(Object.assign({}, saved, { editor: editor, place: undefined, beside: undefined, behind: undefined, wentThrough: undefined })));
          localStorage.removeItem(saved.place);
          return true;
        } catch (error) {
          return false;
        }
      }
      // A copy another account keeps under this post's key goes by its editor's
      // name from here on, so this page neither deletes it nor writes over it.
      function leaveOtherAccounts() {
        try {
          const saved = JSON.parse(localStorage.getItem(autosaveKeyValue()));
          if (saved && saved.account && saved.account !== fieldValue('input[name="form_account"]')) { moveCopy(Object.assign(saved, { place: autosaveKeyValue() }), saved.editor); }
        } catch (error) {}
      }
      // Deletes this post's browser copy. Copies of other posts stay.
      function clearBrowserAutosave() {
        leaveOtherAccounts();
        try {
          localStorage.removeItem(autosaveKeyValue());
          localStorage.removeItem(autosaveEarlierKey);
          // Older pre-session builds used the pathname directly. Clear it too so a stale browser copy cannot reappear.
          localStorage.removeItem('bonumark-autosave:' + location.pathname);
        } catch (error) {}
        try {
          if (window.sessionStorage && autosaveSessionStorageKey.indexOf('bonumark-editor-session:') === 0) {
            window.sessionStorage.removeItem(autosaveSessionStorageKey);
          }
        } catch (error) {}
      }
      // Forgets the copy the owner was shown, and no other: where another
      // editor, or another tab, kept a newer one in its place since, that one
      // stays. Resolves to it, or to null. One with the same text goes too.
      function forgetCopy(saved, again) {
        if (saved.place !== 'server') {
          const there = browserCopyUnder(saved.place);
          if (there && there.markdown !== saved.markdown) { return Promise.resolve(there); }
          try { localStorage.removeItem(saved.place); } catch (error) {}
          return Promise.resolve(null);
        }
        if (!autosaveUrl || !window.fetch) { return Promise.resolve(null); }
        const data = serverPayload('delete');
        data.append('copy_time', saved.savedAt);
        data.append('copy_editor', saved.editor);
        return fetch(autosaveUrl, { method: 'POST', body: data, credentials: 'same-origin' })
          .then(function (response) { return response.ok ? response.json() : null; })
          .then(function (data) {
            const there = answeredCopy(data) || null;
            return there && there.markdown === saved.markdown && !again ? forgetCopy(there, true) : there;
          })
          .catch(function () { return null; });
      }
      // An editor's text can be in more than one place: its last copy stands
      // for the ones it kept before.
      function sameEditor(first, second) {
        return first.markdown === second.markdown || (!!first.editor && first.editor === second.editor);
      }
      // Discards the copy the banner offers, wherever that text is kept. The
      // text of another editor, which the owner hasn't seen, is offered next,
      // and so is one that was kept in the place of it since.
      function discardAutosave() {
        if (!offeredCopy) { return; }
        const offered = offeredCopy;
        const next = copiesBehind.filter(function (saved) { return !sameEditor(offered, saved); });
        const gone = copiesBehind.concat(offered).filter(function (saved) { return next.indexOf(saved) === -1; });
        gone.forEach(function (saved) {
          discardedTexts.push(saved.markdown);
          forgetLeft(saved);
          if (saved.place === 'server') { shownCopy = saved; }
        });
        offeredCopy = null;
        copiesBehind = [];
        hideRestoreBanner(true);
        // What was typed here, or came back from a refused save, is not saved,
        // and the server doesn't have it any more where the other was there.
        dirty = typed || refused;
        toAutosave = dirty;
        if (dirty) {
          showSaveState('Autosave discarded. Not saved. Your changes are here.', 'dirty');
        } else {
          showSaveState(autosaveEnabled ? 'Autosave discarded. No unsaved changes.' : 'Autosave discarded.', 'ready');
        }
        offerCopies(next);
        Promise.all(gone.map(function (saved) { return forgetCopy(saved); })).then(function (there) {
          const newer = there.filter(function (saved) { return saved && saved.markdown !== keptHere[saved.source]; });
          newer.forEach(function (saved) { if (saved.place === 'server') { saved.cameLater = true; } });
          if (newer.length) { offerCopies(newer.concat(offeredCopy || [], copiesBehind).sort(newestFirst)); }
        });
      }
      // The copies of editors whose post had changed elsewhere. One older
      // than the last save of the text is of no use any more, nor is one whose
      // text the post holds, but for the form of a refused save, whose text is
      // older still.
      function olderCopies() {
        let keys = [];
        try { keys = Object.keys(localStorage); } catch (error) {}
        return keys.filter(function (key) { return key.indexOf(autosaveOlderKeys) === 0; }).map(function (key) {
          const saved = browserCopyUnder(key);
          if (!saved || refused || (autosaveIsNewerThanSaved(saved) && !hasText(storedText, String(saved.markdown || ''), saved.cut === true))) { return saved; }
          try { localStorage.removeItem(key); } catch (error) {}
          return null;
        }).filter(Boolean);
      }
      // Shows the banner that offers saved. After it comes other, the text of
      // another editor, or nothing.
      function showRestoreBanner(saved, label, other) {
        const source = saved.source;
        const typedOn = refused && saved.editor === fieldValue('input[name="autosave_editor"]');
        const bannerTitle = banner.querySelector('[data-autosave-banner-title]');
        const bannerText = banner.querySelector('[data-autosave-banner-text]');
        if (bannerTitle) {
          bannerTitle.textContent = source === 'browser'
            ? 'Autosave found a local browser backup.'
            : 'Autosave found a newer server copy.';
        }
        if (bannerText) {
          bannerText.textContent = (source === 'browser' ? 'This backup only exists in this browser. ' : 'This server copy follows your account. ')
            + (typedOn ? 'It has what you typed after the save that was refused. ' : saved.older ? 'It was written over an older version than the one saved now. ' : '')
            + (other ? 'You can restore it, or discard it to see another text of this ' + contentKind() + ', kept at ' + keptAt(other) + '.' : refused || typed ? 'You can restore it, or discard it and keep the text shown here.' : (source === 'browser' ? 'You can restore it or discard it.' : 'You can restore it or keep the saved version.'));
        }
        banner.setAttribute('data-autosave-source', source);
        banner.classList.remove('is-dismissed');
        banner.style.display = '';
        banner.removeAttribute('aria-hidden');
        if (restoreButton) { restoreButton.disabled = false; }
        if (discardButton) { discardButton.disabled = false; }
        banner.hidden = false;
        offeredCopy = saved;
        if (restoreButton) {
          restoreButton.onclick = function (event) {
            if (event) { event.preventDefault(); event.stopPropagation(); }
            applySnapshot(saved, label);
          };
        }
        if (discardButton) {
          discardButton.onclick = function (event) {
            if (event) { event.preventDefault(); event.stopPropagation(); }
            // The second press of a double-click is for the same copy.
            if (event && event.detail > 1) { return; }
            discardAutosave();
          };
        }
      }
      root.addEventListener('click', function (event) {
        const discardTrigger = event.target && event.target.closest ? event.target.closest('[data-autosave-discard]') : null;
        if (!discardTrigger || !root.contains(discardTrigger)) { return; }
        event.preventDefault();
        event.stopPropagation();
        discardAutosave();
      });
      function markDirty() {
        dirty = true;
        typed = true;
        edits += 1;
        typedAt = Date.now() + clockBehind;
        toAutosave = true;
        submitted = false;
        heldBack = false;
        updateEditorMetrics(root);
        scheduleComposerViewportFill(root);
        showSaveState('Unsaved changes.', 'dirty');
      }
      function fieldValue(selector) {
        const field = form.querySelector(selector);
        return field ? field.value : '';
      }
      function serverPayload(action) {
        const data = new FormData();
        data.append('csrf_token', shared.csrfToken(form));
        data.append('form_account', fieldValue('input[name="form_account"]'));
        data.append('action', action || 'save');
        data.append('key', autosaveKeyValue());
        data.append('title', ownValue('title', titleField));
        data.append('slug', ownValue('slug', slugField));
        data.append('section', fieldValue('input[name="type"]') === 'published' ? 'published' : 'drafts');
        data.append('post_id', fieldValue('input[name="post_id"]'));
        data.append('date', fieldValue('#stream_date'));
        data.append('content_type', fieldValue('#stream_content_type'));
        data.append('description', ownValue('description', form.querySelector('#stream_description')));
        data.append('category', fieldValue('#stream_category'));
        data.append('tags', fieldValue('#stream_tags'));
        if ((action || 'save') === 'save') {
          data.append('markdown', currentMarkdown());
          // The version this editor was opened on, as a save says it.
          ['content_hash', 'editor_key', 'type', 'editor_behind', 'autosave_editor'].forEach(function (name) { data.append(name, fieldValue('input[name="' + name + '"]')); });
          data.append('copy_time', shownCopy ? shownCopy.savedAt : '');
          data.append('copy_editor', shownCopy ? shownCopy.editor : '');
        }
        return data;
      }
      function contentKind() {
        return fieldValue('input[name="content_kind"]') === 'page' ? 'Page' : 'post';
      }
      function keptAt(saved) {
        return new Date(parseAutosaveTimestamp(saved.savedAt) || Date.now()).toLocaleString();
      }
      // Keeps a copy of the post in this browser, under the key its save
      // sends: the next Admin page deletes it once the server has saved the
      // post (bms_note_saved_editor_copy()). apart keeps it under this
      // editor's own name: with older as the copy of one whose post has changed
      // elsewhere, and with stays as that of one beside which the server keeps
      // another editor's text. Says whether it could.
      function keepBrowserCopy(apart) {
        if (!apart) { leaveOtherAccounts(); }
        try {
          const localSnapshot = Object.assign(snapshot(), { source: 'browser' }, apart || {});
          // One that stays goes by when it was typed: of two, the later is offered first.
          if (localSnapshot.stays && typedAt) { localSnapshot.savedAt = new Date(typedAt).toISOString(); }
          localStorage.setItem(apart ? autosaveOlderKeys + localSnapshot.editor : autosaveKeyValue(), JSON.stringify(localSnapshot));
          keptHere.browser = localSnapshot.markdown;
          return true;
        } catch (error) {
          return false;
        }
      }
      function saveBrowserAutosaveFallback() {
        if (keepBrowserCopy()) {
          showSaveState('Autosave failed. Local backup kept at ' + new Date().toLocaleTimeString() + '.', 'warning');
          return true;
        }
        showSaveState('Autosave failed and this browser could not keep a local backup.', 'warning');
        return false;
      }
      // The form token this page sends. After a remembered device has signed
      // this browser back in, or after a sign-in in another tab, the server
      // refuses the token the page opened with. renewToken() reads this page
      // as it opens now and gives its token to every form here. It resolves
      // to 'signed-out' when the browser is signed out, 'renewed' when the
      // token changed, and '' when it did not or the page could not be read.
      // Where another account is signed in now, this page has no token: it
      // resolves to what to say (shared.ofAnotherAccount()).
      function renewToken() {
        const current = shared.csrfToken(form);
        return shared.adminPageToken(window.location.href, fieldValue('input[name="form_account"]')).then(function (token) {
          if (token === '') { return 'signed-out'; }
          if (token && token.message) { return token; }
          if (token && token !== current) {
            shared.useToken(token);
            return 'renewed';
          }
          return '';
        });
      }
      // What the owner sees when the sign-in has ended: the changes stay in
      // the editor, and in this browser when it could keep a copy.
      function showSignedOut(keptCopy) {
        showSaveState('You are signed out. Your changes are still here' + (keptCopy ? ' and kept in this browser' : '') + '. Sign in again in another tab, then save.', 'warning');
      }
      // Asks the server whether it still accepts this page's form token.
      // Resolves to 'signed-out' when the browser is signed out, to what to say
      // when another account is signed in, and to '' otherwise, with the token
      // renewed when the server refused it.
      function checkSignIn() {
        if (!autosaveUrl || !window.fetch) { return Promise.resolve(''); }
        return fetch(autosaveUrl, { method: 'POST', body: serverPayload('check'), credentials: 'same-origin', cache: 'no-store' })
          .then(function (response) { return response.ok ? response.json() : null; })
          .catch(function () { return null; })
          .then(function (data) {
            if (data && data.ok) { return ''; }
            return renewToken().then(function (state) { return state === 'renewed' ? '' : state; });
          });
      }
      // Resolves to 'saved', 'signed-out', 'failed', 'changed' when the post
      // has changed elsewhere since this editor was opened, or 'newer' when
      // another editor has kept a text of it on the server since: that one
      // stays, and is offered. A save the server refuses is sent once more when
      // the page's token has been renewed, or when that text is none to offer.
      // again says that the server had this text before: there it gives way to
      // another editor's, so this browser keeps it too.
      function saveServerAutosave(renewed, again) {
        if (!autosaveUrl || !window.fetch) { return Promise.resolve('failed'); }
        const sent = serverPayload('save');
        if (again) { sent.append('again', '1'); }
        const sentAt = edits;
        return fetch(autosaveUrl, { method: 'POST', body: sent, credentials: 'same-origin' })
          .then(function (response) { return response.ok ? response.json() : null; })
          .catch(function () { return null; })
          .then(function (data) {
            learnClock(data);
            if (data && data.ok) {
              keptHere.server = sent.get('markdown');
              toAutosave = edits !== sentAt;
              shownCopy = null;
              clearBrowserAutosave();
              try { localStorage.removeItem(autosaveOlderKeys + sent.get('autosave_editor')); } catch (error) {}
              // The newer editor can write over it there.
              const kept = data.older || again ? keepBrowserCopy({ older: data.older === true, stays: again === true }) : false;
              // One another editor kept there meanwhile has been saved since, or
              // discarded.
              if (offeredCopy && offeredCopy.cameLater) {
                const behind = copiesBehind;
                offeredCopy = null;
                copiesBehind = [];
                hideRestoreBanner(true);
                offerCopies(behind);
              }
              showSaveState('Autosaved to server at ' + new Date().toLocaleTimeString() + '.' + (data.older ? ' This ' + contentKind() + ' changed elsewhere since you opened it.' : ''), kept || !data.older ? 'saved' : 'warning');
              return 'saved';
            }
            if (data && data.changed) { return 'changed'; }
            if (data && data.newer) {
              const there = answeredCopy(Object.assign({}, data, { ok: true }));
              if (there && !isKnown(there) && offerLater(there)) { return 'newer'; }
              if (renewed || !there) { return 'failed'; }
              shownCopy = there;
              return saveServerAutosave(true, again);
            }
            if (renewed) { return 'failed'; }
            return renewToken().then(function (state) {
              if (state === 'renewed') { return saveServerAutosave(true, again); }
              return state === '' ? 'failed' : state;
            });
          });
      }
      // A copy that says when its post was made is of that post. An earlier
      // version's doesn't: one older than this post is of another, which had
      // its file's name before. One that says its account is that account's.
      function isThisPostsCopy(saved) {
        if (saved.account && saved.account !== fieldValue('input[name="form_account"]')) { return false; }
        if (!postCreated) { return true; }
        return saved.postCreated ? saved.postCreated === postCreated : !saved.savedAt || parseAutosaveTimestamp(saved.savedAt) >= parseAutosaveTimestamp(postCreated);
      }
      function browserCopyUnder(key) {
        try {
          const savedRaw = localStorage.getItem(key);
          if (savedRaw) {
            const saved = JSON.parse(savedRaw);
            if (saved && typeof saved === 'object' && isThisPostsCopy(saved)) {
              saved.source = 'browser';
              saved.place = key;
              return saved;
            }
          }
        } catch (error) {}
        return null;
      }
      function browserCopy() {
        return browserCopyUnder(autosaveKeyValue()) || browserCopyUnder(autosaveEarlierKey);
      }
      // What the server answers when it is asked for what it keeps of the post.
      // With editor, one that isn't there any more, it says what the post holds
      // (stored).
      function askServer(editor) {
        if (!autosaveUrl || !window.fetch) { return Promise.resolve({ ok: true }); }
        return fetch(autosaveUrl + '?key=' + encodeURIComponent(autosaveKeyValue()) + '&form_account=' + encodeURIComponent(fieldValue('input[name="form_account"]')) + (editor ? '&editor=' + encodeURIComponent(editor) : ''), { credentials: 'same-origin' })
          .then(function (response) { return response.ok ? response.json() : null; })
          .catch(function () { return null; });
      }
      // What the server keeps of the post: null for nothing, and undefined
      // when it could not be asked.
      function serverCopy() {
        return askServer('').then(answeredCopy);
      }
      // The copy an answer of the server holds, as serverCopy() says it.
      function answeredCopy(data) {
        learnClock(data);
        if (!data || !data.ok) { return undefined; }
        if (!data.autosave) { return null; }
        // The slug as the editor sent it: the server names a copy without one
        // itself.
        const sent = data.autosave.fields || {};
        return {
          title: data.autosave.title,
          slug: typeof sent.slug === 'string' ? sent.slug : data.autosave.slug,
          // A form sends a line break as two characters.
          markdown: String(data.autosave.markdown || '').replace(/\r\n?/g, '\n'),
          savedAt: data.autosave.updated_at,
          editor: typeof sent.autosave_editor === 'string' ? sent.autosave_editor : '',
          older: sent.older === true,
          source: 'server',
          place: 'server'
        };
      }
      function newestFirst(first, second) {
        return parseAutosaveTimestamp(second.savedAt) - parseAutosaveTimestamp(first.savedAt);
      }
      // Whether a copy is one to offer: newer than the text the editor opened
      // with, another than it holds, and not discarded.
      function isWorthOffering(saved) {
        return !!saved.markdown && saved.markdown !== currentMarkdown() && discardedTexts.indexOf(saved.markdown) === -1 && isNewerCopy(saved);
      }
      // Offers the first of copies that is, and says whether it did.
      function offerCopies(copies) {
        const offered = banner ? copies.filter(isWorthOffering) : [];
        if (!offered.length) { return false; }
        // A text that is on the server too is not in this browser only.
        const saved = offered.filter(function (copy) { return copy.place === 'server' && copy.markdown === offered[0].markdown; })[0] || offered[0];
        copiesBehind = offered.filter(function (copy) { return copy !== saved; });
        // The server's counts as shown when it is this one, or an earlier one of
        // its editor's. Another editor's that waits behind it doesn't yet.
        offered.forEach(function (copy) { if (copy.place === 'server' && !copy.cameLater && sameEditor(saved, copy)) { shownCopy = copy; } });
        showRestoreBanner(saved, (saved.source === 'browser' ? 'Restored local browser backup from ' : 'Restored server autosave from ') + keptAt(saved),
          copiesBehind.filter(function (other) { return !sameEditor(saved, other); })[0]);
        return true;
      }
      // Offers a copy that another editor has kept on the server since this one
      // was opened, before those that are offered already. This editor writes
      // over it only once the owner has chosen, also when they type on: they
      // may not have seen it. Says whether it is offered.
      function offerLater(there) {
        if (offeredCopy && offeredCopy.markdown === there.markdown) {
          // The offer says now what becomes of what was typed since.
          offerCopies([offeredCopy].concat(copiesBehind));
          return true;
        }
        there.cameLater = true;
        return offerCopies([there].concat(offeredCopy || [], copiesBehind));
      }
      // Keeps what is here in this browser until the owner has chosen, and says
      // why. older says that the post was saved since. Says whether it could.
      function keepHere(why, until, older) {
        const kept = keepBrowserCopy({ stays: true, older: older === true });
        showSaveState(why + ' ' + (kept ? 'Your text is kept in this browser only' + until + '.' : 'This browser could not keep a copy of your text.'), 'warning');
        return kept;
      }
      function keptElsewhere() {
        return 'A text ' + (fieldValue('input[name="post_id"]') ? 'of this ' + contentKind() + ' was kept elsewhere since you opened it.' : 'for a new ' + contentKind() + ' was kept elsewhere since you opened this one.');
      }
      // Whether a copy on the server is no other text here: it was shown, the
      // text here went through it, or a later one of its editor's is offered.
      function isKnown(there) {
        return isEarlierHere(there) || (!!shownCopy && shownCopy.savedAt === there.savedAt && shownCopy.editor === there.editor)
          || (!!offeredCopy && !!there.editor && offeredCopy.editor === there.editor && parseAutosaveTimestamp(offeredCopy.savedAt) > parseAutosaveTimestamp(there.savedAt));
      }
      // Looks at what the server keeps of the post. A later text of another
      // editor is offered, and what was typed here stays in it. An editor that
      // nobody typed in since its last autosave sends nothing while the server
      // has that one, or another editor's, or the post has it by now. Where the
      // post was saved over it, it goes there again, once for each such save
      // (sentAgain), and gives way to any other. Else it stays in this browser
      // until the owner restores or discards it.
      let lookedAt = Date.now();
      let sentAgain = null;
      function lookAtServer() {
        lookedAt = Date.now();
        const own = fieldValue('input[name="autosave_editor"]');
        askServer(own).then(function (data) {
          const there = answeredCopy(data);
          if (there === undefined || (there && there.editor === own)) { return; }
          const offered = !!there && !isKnown(there) && offerLater(there);
          const here = currentMarkdown().trim();
          const cut = isCut(here);
          if (!dirty || toAutosave || here === '' || (there && hasText(there.markdown, here, cut))) { return; }
          const stored = data.stored ? String(data.stored.markdown).replace(/\r\n?/g, '\n') : null;
          const savedSince = stored === null || (storedText !== null && stored.trim() !== storedText.trim()) || parseAutosaveTimestamp(data.stored.saved_at) > savedBaselineTime;
          if (stored !== null && hasText(stored, here, cut)) {
            if (savedSince) { showSaveState('This ' + contentKind() + ' was saved elsewhere since you opened it, with your text in it.', 'saved'); }
            return;
          }
          const version = stored === null ? '' : data.stored.saved_at + '\n' + stored;
          if (!there && savedSince && sentAgain !== version) {
            sentAgain = version;
            autosave(true);
            return;
          }
          if (!keepHere(offered ? keptElsewhere() : 'The server does not have your last autosave any more: it was saved over or discarded elsewhere.', offered ? ', until you restore or discard that one' : '', stored !== null && savedSince)) {
            // Then it goes there again.
            toAutosave = true;
          }
        });
      }
      // When the owner comes back to this page, as from another device.
      function lookForLaterCopy() {
        if (!autosaveEnabled || document.hidden || Date.now() - lookedAt < 5000 || (refused && !typed)) { return; }
        lookAtServer();
      }
      window.addEventListener('focus', lookForLaterCopy);
      document.addEventListener('visibilitychange', lookForLaterCopy);
      // Offers the newest of the server autosave, this browser's copy and those
      // of editors whose post had changed elsewhere. The form of a refused save
      // offers what was typed in it alone, and goes on autosaving by itself
      // only when the server has said that it keeps nothing newer.
      function offerNewestCopy() {
        return serverCopy().then(function (server) {
          const own = fieldValue('input[name="autosave_editor"]');
          const offered = offerCopies([server, browserCopy()].concat(olderCopies()).filter(function (saved) {
            return !!saved && (!refused || saved.editor === own) && !isEarlierHere(saved);
          }).sort(newestFirst));
          if (server && (!refused || server.editor === own)) {
            if (!offered || !isWorthOffering(server) || isEarlierHere(server)) { shownCopy = server; }
            if (server.markdown === currentMarkdown()) { toAutosave = false; }
          }
          if (!offered && server !== undefined && !(server && isWorthOffering(server) && !isEarlierHere(server))) { heldBack = false; }
        });
      }
      function runAutosave() {
        if (!autosaveEnabled || !dirty) { return; }
        if (!toAutosave) {
          lookAtServer();
          return;
        }
        if (heldBack) {
          if (!offeredCopy) { offerNewestCopy(); }
          return;
        }
        autosave(false);
      }
      function autosave(again) {
        showSaveState('Autosaving to server...', 'saving');
        saveServerAutosave(false, again).then(function (result) {
          if (again && result !== 'saved') { sentAgain = null; }
          if (result === 'signed-out') {
            showSignedOut(keepBrowserCopy());
          } else if (result.message) {
            showSaveState(result.message, 'warning');
          } else if (result === 'changed') {
            showSaveState('This ' + contentKind() + ' changed elsewhere since you opened it. '
              + (keepBrowserCopy({ older: true }) ? 'Your text is kept in this browser only.' : 'This browser could not keep a copy of your text.'), 'warning');
          } else if (result === 'newer') {
            keepHere(keptElsewhere(), ', until you restore or discard that one');
          } else if (result !== 'saved') {
            saveBrowserAutosaveFallback();
          }
        });
      }
      textarea.addEventListener('input', markDirty);
      visual.addEventListener('input', markDirty);
      form.addEventListener('bonumark:gallery-changed', markDirty);
      form.querySelectorAll('input:not([data-place-search]), textarea, select').forEach(function (field) {
        field.addEventListener('input', markDirty);
        field.addEventListener('change', markDirty);
      });
      // A save that was refused comes back with what was typed.
      if (refused) {
        dirty = true;
        toAutosave = true;
        showSaveState('Not saved. Your changes are here.', 'dirty');
      } else {
        showSaveState(autosaveEnabled ? 'Autosave ready. No unsaved changes.' : 'No unsaved changes.', 'ready');
      }
      // What is here when the page is left stays with its place in this tab's
      // history: the browser puts back what the fields of a form held, if it
      // does, but not the Visual pane. sent says that a save was on its way.
      function noteLeft() {
        // One that is offered stays until the owner has chosen, behind what
        // was typed since, and one of another account's, for that one, while
        // nothing is written here.
        const waits = offeredCopy && offeredCopy.place === leftKey ? offeredCopy : null;
        if (left && ((waits && !typed) || (!dirty && !submitted && !isThisPostsCopy(left)))) { return; }
        try {
          sessionStorage.removeItem(leftKey);
          if (!dirty && !submitted) { return; }
          const now = Object.assign(snapshot(), {
            source: 'browser',
            savedAt: new Date(typedAt || Date.now() + clockBehind).toISOString(),
            leftAt: Date.now() + clockBehind,
            wentThrough: wentThrough,
            key: autosaveKeyValue(),
            version: fieldValue('input[name="content_hash"]'),
            sent: submitted,
            behind: waits,
            // As the fields have them, also where the site made them.
            beside: [titleField ? titleField.value : null, slugField ? slugField.value : null]
          });
          // The last few are enough. Of an older one the browser's own fields
          // are what is left.
          Object.keys(sessionStorage).filter(function (key) { return key.indexOf(leftKeys) === 0; }).map(function (key) {
            return { key: key, leftAt: (JSON.parse(sessionStorage.getItem(key)) || {}).leftAt || 0 };
          }).sort(function (first, second) { return second.leftAt - first.leftAt; }).slice(4).forEach(function (old) { sessionStorage.setItem(old.key, '{"gone":true}'); });
          sessionStorage.setItem(leftKey, JSON.stringify(now));
        } catch (error) {
          // Then the fields that the browser puts back are all there is.
          try { window.history.replaceState(Object.assign({}, window.history.state, { bonumarkEditor: null }), ''); } catch (ignored) {}
        }
      }
      // Forgets what an editor left in this tab: the owner restored or
      // discarded that text, saved, elsewhere. What was typed after it stays.
      function forgetLeft(saved) {
        try {
          Object.keys(sessionStorage).filter(function (key) { return key.indexOf(leftKeys) === 0; }).forEach(function (key) {
            const was = JSON.parse(sessionStorage.getItem(key)) || {};
            if (saved.editor && was.editor === saved.editor && (was.markdown === saved.markdown || parseAutosaveTimestamp(was.savedAt) <= parseAutosaveTimestamp(saved.savedAt))) { sessionStorage.removeItem(key); }
          });
        } catch (error) {}
      }
      // Whether a copy is an earlier one of the text that is here.
      function isEarlierHere(saved) {
        return Object.prototype.hasOwnProperty.call(wentThrough, saved.editor) && parseAutosaveTimestamp(saved.savedAt) <= wentThrough[saved.editor] + 1000;
      }
      // Shows what was left here, as it was. Nothing is written over a copy
      // that is offered beside it until the owner has chosen, or typed.
      function bringBack(was) {
        Object.assign(wentThrough, was.wentThrough);
        if (was.editor) { wentThrough[was.editor] = was.leftAt; }
        showText(was.beside[0], was.beside[1], was.markdown);
        typedAt = parseAutosaveTimestamp(was.savedAt);
        toAutosave = true;
        heldBack = true;
        // What that editor kept in this browser goes on by this one's name, so
        // that a save forgets it.
        const kept = was.editor ? browserCopyUnder(autosaveOlderKeys + was.editor) : null;
        if (kept && kept.stays && keepBrowserCopy({ stays: true })) {
          try { localStorage.removeItem(kept.place); } catch (error) {}
        }
        showSaveState('Not saved. Your changes are here.', 'dirty');
      }
      const navigation = window.performance && window.performance.getEntriesByType ? window.performance.getEntriesByType('navigation')[0] : null;
      const goneBack = !!navigation && navigation.type === 'back_forward';
      const fields = [titleField, slugField, textarea];
      const fieldValues = function () { return fields.map(function (field) { return field ? field.value : null; }); };
      let shownFields = [];
      let left = null;
      // After Back, or Forward, what was left here is there again, if the post
      // is still the one it was typed over. After a reload it is offered, as an
      // autosave is, and so is a text whose post was saved since. A text that
      // was sent, and may have been saved, is offered by the copy its save kept,
      // or here, where it kept none.
      Promise.resolve().then(function () {
        try { left = JSON.parse(sessionStorage.getItem(leftKey)); } catch (error) {}
        if (left && left.gone) {
          left = null;
          wasHere = false;
        }
        // Another account's, or another post's, is not for this page.
        const ours = !!left && left.key === autosaveKeyValue() && isThisPostsCopy(left);
        const sameVersion = ours && left.version === fieldValue('input[name="content_hash"]');
        const maybeSaved = ours && left.sent && (!sameVersion || !fieldValue('input[name="post_id"]'));
        const isKept = maybeSaved && [browserCopy()].concat(olderCopies()).some(function (saved) { return !!saved && saved.markdown === left.markdown && isWorthOffering(saved); });
        const isHere = ours && left.beside.concat(left.markdown).every(function (was, index) { return was === null || was.trim() === String(fieldValues()[index]).trim(); });
        const behind = ours && goneBack ? left.behind : null;
        if (ours && !isKept && !isHere) {
          if (goneBack && sameVersion && !maybeSaved) {
            bringBack(left);
          } else if (sameVersion || textarea.value.indexOf(left.markdown.trim()) === -1) {
            Object.assign(left, { place: leftKey, older: !sameVersion, stays: !sameVersion });
            // Where autosave is off, no copy is kept: this page alone offers it.
            if (!(autosaveEnabled && moveCopy(left, left.editor)) && goneBack) { offerCopies([left]); }
          }
        }
        if (behind) { offerCopies([Object.assign(behind, { place: leftKey })].concat(offeredCopy || [])); }
        shownFields = fieldValues();
        edits = 0;
        if (autosaveEnabled) {
          offerNewestCopy();
        } else {
          // What another text took the place of here was said to be kept.
          offerCopies([].concat(offeredCopy || [], copiesBehind, olderCopies().filter(function (saved) { return saved.stays; })));
        }
      });
      // The browser puts the fields back once the page has loaded. They keep
      // what the page shows. A text from before an upgrade, when this tab noted
      // none, is shown.
      window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
          lookForLaterCopy();
        } else if (goneBack && edits === 0) {
          const back = fieldValues();
          if (!wasHere && back[2].trim() !== shownFields[2].trim()) {
            bringBack({ beside: back.slice(0, 2), markdown: back[2], savedAt: '' });
          } else {
            fields.forEach(function (field, index) { if (field && field.value !== shownFields[index]) { field.value = shownFields[index]; } });
          }
        }
      });
      window.addEventListener('pagehide', noteLeft);
      document.addEventListener('visibilitychange', function () { if (document.hidden) { noteLeft(); } });
      if (autosaveEnabled) { setInterval(runAutosave, 30000); }
      // The button a save was started with. A browser that does not name it
      // in the submit event gets it from the press itself.
      let pressedButton = null;
      document.querySelectorAll('button[type="submit"]').forEach(function (button) {
        if (button.form !== form) { return; }
        button.addEventListener('click', function () { pressedButton = button; });
      });
      // The action of a save sent without its button, in a hidden field. One
      // left by an earlier save is taken out first.
      function setSubmitIntent(button) {
        form.querySelectorAll('input[data-submit-intent]').forEach(function (field) { field.remove(); });
        if (!button || !button.name) { return; }
        const intent = document.createElement('input');
        intent.type = 'hidden';
        intent.name = button.name;
        intent.value = button.value || '';
        intent.setAttribute('data-submit-intent', '1');
        form.appendChild(intent);
      }
      // A save first asks the server whether the browser is still signed in
      // (checkSignIn()), with a copy of the post kept in this browser: sent
      // after the sign-in has ended, the save would leave this page for the
      // sign-in page and take the changes with it. Signed out, the changes
      // stay here; otherwise the save is sent, with the token renewed when a
      // remembered device has signed the browser back in.
      let signInChecked = false;
      let checkingSignIn = false;
      function sendCheckedSave(submitter) {
        const owned = submitter && submitter.form === form && submitter.type === 'submit' ? submitter : null;
        if (form.requestSubmit) {
          // The submit event runs within requestSubmit(); a form the browser
          // finds invalid sends none, and its next save is checked again.
          signInChecked = true;
          if (owned) { form.requestSubmit(owned); } else { form.requestSubmit(); }
          signInChecked = false;
          return;
        }
        setSubmitIntent(owned);
        noteSubmitted();
        form.submit();
      }
      // The browser copy stays until the server has saved the post: a save the
      // server refuses must not take the only copy with it. The save forgets
      // the server's, and says which one was shown here: another editor's that
      // was kept there since stays, and is offered.
      function noteSubmitted() {
        [['autosave_shown_time', shownCopy ? shownCopy.savedAt : ''], ['autosave_shown_editor', shownCopy ? shownCopy.editor : '']].forEach(function (shown) {
          let field = form.querySelector('input[name="' + shown[0] + '"]');
          if (!field) {
            field = document.createElement('input');
            field.type = 'hidden';
            field.name = shown[0];
            form.appendChild(field);
          }
          field.value = shown[1];
        });
        dirty = false;
        submitted = true;
        showSaveState('Submitting saved changes...', 'saving');
      }
      form.addEventListener('submit', function (event) {
        // Only the button pressed now counts: one whose save was stopped is
        // forgotten.
        const submitter = event.submitter || pressedButton;
        pressedButton = null;
        setSubmitIntent(event.submitter ? null : submitter);
        const isPreviewSubmit = !!(submitter && submitter.hasAttribute && submitter.hasAttribute('data-public-preview-submit'));
        syncVisualToMarkdown(root);
        if (isPreviewSubmit) {
          showSaveState('Opening current-content preview...', 'ready');
          return;
        }
        if (event.defaultPrevented) { return; }
        if (!signInChecked) {
          event.preventDefault();
          if (checkingSignIn) { return; }
          checkingSignIn = true;
          const keptCopy = autosaveEnabled && !heldBack && keepBrowserCopy();
          showSaveState('Saving changes...', 'saving');
          checkSignIn().then(function (state) {
            checkingSignIn = false;
            if (state !== '') {
              if (state.message) { showSaveState(state.message, 'warning'); } else { showSignedOut(keptCopy); }
              return;
            }
            sendCheckedSave(submitter);
          });
          return;
        }
        signInChecked = false;
        noteSubmitted();
      });
      window.addEventListener('beforeunload', function (event) {
        if (!dirty) { return; }
        event.preventDefault();
        event.returnValue = '';
      });
    }

    // The preview and visual panes are refreshed when their tabs are opened.
    [textarea, visual].forEach(function (surface) {
      surface.addEventListener('input', function () {
        paneView(root).typed = true;
        scheduleComposerViewportFill(root);
      });
      surface.addEventListener('scroll', function () { notePaneScroll(root); }, { passive: true });
    });
    window.addEventListener('scroll', function () { notePaneScroll(root); }, { passive: true });

    setEditorMode(root, preferredMode, false);
    setFocusMode(preferredFocus, false);
    updateEditorMetrics(root);
    scheduleComposerViewportFill(root);
    window.addEventListener('resize', function () { scheduleComposerViewportFill(root); });

    if (typeof ResizeObserver !== 'undefined') {
      const workspace = form.querySelector('.editor-workspace');
      const sidebar = form.querySelector('.editor-sidebar-column');
      const resizeObserver = new ResizeObserver(function () { scheduleComposerViewportFill(root); });
      if (workspace) { resizeObserver.observe(workspace); }
      if (sidebar) { resizeObserver.observe(sidebar); }
    }
  }



  function slugifyValue(value) {
    return String(value || '')
      .toLowerCase()
      .replace(/&/g, ' and ')
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '')
      .replace(/-{2,}/g, '-');
  }

  function attachPermalinkPreview() {
    const slugInput = document.querySelector('#stream_slug');
    const titleInput = document.querySelector('#stream_title');
    const preview = document.querySelector('[data-permalink-preview]');
    const finalUrlInput = document.querySelector('[data-final-url-input]');
    const warning = document.querySelector('[data-slug-change-warning]');
    const confirmChange = document.querySelector('[data-confirm-slug-change]');
    if (!slugInput || !preview) {
      return;
    }

    const base = preview.getAttribute('data-permalink-base') || '/stream/';
    const finalBase = finalUrlInput ? (finalUrlInput.getAttribute('data-final-url-base') || base) : base;
    const initialSlug = String(slugInput.value || '').trim();
    const originalSlug = slugifyValue(slugInput.getAttribute('data-original-slug') || initialSlug);
    const isPublished = slugInput.getAttribute('data-is-published') === '1';
    let userEditedSlug = !(/^untitled-\d{8}-\d{6}$/.test(initialSlug) || initialSlug === '' || initialSlug === 'generated-on-save');

    function currentSlug() {
      return slugifyValue(slugInput.value) || 'generated-on-save';
    }

    function updatePreview() {
      const clean = currentSlug();
      preview.textContent = base + clean + '/';
      if (finalUrlInput) {
        finalUrlInput.value = finalBase + clean + '/';
      }
      if (warning && isPublished) {
        const changed = originalSlug !== '' && clean !== originalSlug;
        warning.hidden = !changed;
        if (!changed && confirmChange) {
          confirmChange.checked = false;
        }
      }
    }

    slugInput.addEventListener('input', function () {
      userEditedSlug = true;
      updatePreview();
    });

    if (titleInput) {
      titleInput.addEventListener('input', function () {
        if (!userEditedSlug) {
          const made = slugifyValue(titleInput.value);
          // /stream/page/ and /stream/stream/ show the archive, so the site
          // numbers such a title's address as it saves.
          slugInput.value = made === 'page' || made === 'stream' ? initialSlug : (made || initialSlug || '');
        }
        updatePreview();
      });
    }

    updatePreview();
  }

  function pageSlugNeedsGeneration(value) {
    const clean = slugifyValue(value);
    return clean === '' || clean === 'untitled' || clean === 'generated-on-save' || /^untitled-\d{8}(?:-\d{6})?$/.test(clean);
  }

  function pageGeneratedSearchTitle(title) {
    const baseTitle = String(title || '').trim() || 'Untitled Page';
    const preview = document.querySelector('[data-page-seo-title-preview]');
    const siteName = (preview ? preview.getAttribute('data-site-name') : '').trim();
    const generated = siteName ? (baseTitle + ' | ' + siteName) : baseTitle;
    return generated.length > 65 ? generated.slice(0, 64).trimEnd() + '…' : generated;
  }

  function attachPageMetadataPreview() {
    const titleInput = document.querySelector('#page_title');
    const slugInput = document.querySelector('[data-page-slug-input]');
    const permalinkPreview = document.querySelector('[data-page-permalink-preview]');
    const finalUrlInput = document.querySelector('[data-page-final-url-input]');
    const warning = document.querySelector('[data-page-slug-warning]');
    const confirmChange = document.querySelector('[data-page-confirm-slug-change]');
    const seoInput = document.querySelector('[data-page-seo-title-input]');
    const seoPreview = document.querySelector('[data-page-seo-title-preview]');

    if (!titleInput && !slugInput && !seoPreview) {
      return;
    }

    // The Slug of a draft that was never public follows its title while it is
    // still what the site made of it (bms_page_as_made_inputs()). A new Page
    // has none until it is saved, and shows one made from its title.
    const madeSlugField = document.querySelector('input[name="page_as_made[slug]"]');
    const isNewPage = !!(slugInput && titleInput && slugInput.form && !slugInput.form.querySelector('input[name="post_id"]'));
    const followsTitle = !!(madeSlugField && slugInput && titleInput) || isNewPage;
    // As the page came: going back to it, the browser can have put back what
    // was typed before.
    const initialSlug = slugInput ? String((madeSlugField && !isNewPage ? madeSlugField.value : (followsTitle ? '' : slugInput.value)) || '').trim() : '';
    // An editor that comes back after a refused save shows the title typed
    // there, not the one its Slug was made from.
    const asStored = followsTitle && !isNewPage && !slugInput.form.hasAttribute('data-editor-unsaved');
    const initialTitleSlug = asStored ? slugifyValue(titleInput.defaultValue) : null;
    const originalSlug = slugInput ? slugifyValue(slugInput.getAttribute('data-original-slug') || initialSlug) : '';
    const isPublished = slugInput && slugInput.getAttribute('data-is-published') === '1';
    let userEditedSlug = slugInput ? !followsTitle && !pageSlugNeedsGeneration(initialSlug) : false;

    // What Slug shows for the title as it reads now while it follows it.
    function followingSlug() {
      const made = slugifyValue(titleInput.value);
      return made === initialTitleSlug ? initialSlug : made;
    }

    // What the owner types is theirs, also when it is what the site made.
    function keepTypedSlug() {
      userEditedSlug = true;
      slugInput.removeAttribute('data-follows-title');
      if (madeSlugField) { madeSlugField.disabled = true; }
    }

    if (followsTitle) { slugInput.setAttribute('data-follows-title', '1'); }

    function currentCleanSlug() {
      if (!slugInput) { return ''; }
      return slugifyValue(slugInput.value) || slugifyValue(titleInput ? titleInput.value : '') || 'generated-on-save';
    }

    function updateSlugPreview() {
      if (!slugInput || !permalinkPreview) { return; }
      const base = permalinkPreview.getAttribute('data-page-permalink-base') || '/pages/';
      const clean = currentCleanSlug();
      permalinkPreview.textContent = base + clean + '/';
      if (finalUrlInput) {
        const absoluteBase = finalUrlInput.getAttribute('data-page-final-url-base') || '';
        finalUrlInput.value = absoluteBase + clean + '/';
      }
      if (warning && isPublished) {
        const changed = originalSlug !== '' && clean !== originalSlug;
        warning.hidden = !changed;
        if (!changed && confirmChange) {
          confirmChange.checked = false;
        }
      }
    }

    function updateSeoPreview() {
      if (!seoPreview) { return; }
      const custom = seoInput ? String(seoInput.value || '').trim() : '';
      seoPreview.textContent = custom || pageGeneratedSearchTitle(titleInput ? titleInput.value : '');
    }

    if (slugInput) {
      slugInput.addEventListener('input', function () {
        keepTypedSlug();
        updateSlugPreview();
      });
    }

    if (titleInput) {
      titleInput.addEventListener('input', function () {
        if (slugInput && !userEditedSlug) {
          slugInput.value = followingSlug();
        }
        updateSlugPreview();
        updateSeoPreview();
      });
    }

    if (seoInput) {
      seoInput.addEventListener('input', updateSeoPreview);
    }

    // A Slug the browser put back, or a refused save, is the owner's, unless
    // the title makes it: also without the number the save then gave it, as
    // in about-2.
    function readRestoredFields() {
      const slug = followsTitle ? String(slugInput.value || '').trim() : '';
      const asSent = !!madeSlugField && !isNewPage && !asStored && slug === initialSlug;
      if (followsTitle && !userEditedSlug && !asSent && (slug !== '' || !isNewPage) && slug !== followingSlug() && slug !== slugifyValue(titleInput.value)) {
        keepTypedSlug();
      }
      updateSlugPreview();
      updateSeoPreview();
    }

    readRestoredFields();
    window.addEventListener('pageshow', readRestoredFields);
  }


  function attachMobileEditorActions() {
    const bars = Array.from(document.querySelectorAll('[data-editor-mobile-action-bar]'));
    if (bars.length === 0) { return; }

    // On the page as well: that is what scrolls.
    document.documentElement.classList.add('has-editor-mobile-actions');
    document.body.classList.add('has-editor-mobile-actions');

    bars.forEach(function (bar) {
      if (bar.getAttribute('data-editor-mobile-bound') === '1') { return; }
      bar.setAttribute('data-editor-mobile-bound', '1');

      const publishCard = document.querySelector('.editor-publish-card');
      const protectedControls = Array.from(document.querySelectorAll('.editor-command-bar, .visual-toolbar'));
      const mobileQuery = window.matchMedia('(max-width: 900px)');
      let publishVisible = false;
      let keyboardOpen = false;
      let frame = 0;

      function dockHeight() {
        const rect = bar.getBoundingClientRect();
        return Math.max(68, Math.round(rect.height || 0));
      }

      function controlsEnterDockZone() {
        if (!mobileQuery.matches) { return false; }
        const boundary = window.innerHeight - dockHeight() - 6;
        return protectedControls.some(function (control) {
          if (!control || control.offsetParent === null) { return false; }
          const rect = control.getBoundingClientRect();
          return rect.top < window.innerHeight && rect.bottom > boundary;
        });
      }

      function refreshDock() {
        frame = 0;
        const hidden = !mobileQuery.matches || publishVisible || keyboardOpen || controlsEnterDockZone();
        bar.classList.toggle('is-context-hidden', hidden);
        bar.toggleAttribute('inert', hidden);
      }

      function requestRefresh() {
        if (frame) { return; }
        frame = window.requestAnimationFrame(refreshDock);
      }

      bar.querySelectorAll('[data-editor-jump-publish]').forEach(function (button) {
        if (button.getAttribute('data-editor-jump-bound') === '1') { return; }
        button.setAttribute('data-editor-jump-bound', '1');
        button.addEventListener('click', function () {
          if (!publishCard) { return; }
          bar.classList.add('is-context-hidden');
          publishCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
          window.setTimeout(function () {
            const target = publishCard.querySelector('button, a, summary');
            if (target && typeof target.focus === 'function') { target.focus({ preventScroll: true }); }
          }, 350);
        });
      });

      if (publishCard && 'IntersectionObserver' in window) {
        const publishObserver = new IntersectionObserver(function (entries) {
          const entry = entries[0];
          publishVisible = Boolean(entry && entry.isIntersecting && entry.intersectionRatio >= 0.24);
          requestRefresh();
        }, {
          threshold: [0, 0.24, 0.5],
          rootMargin: '0px 0px -72px 0px'
        });
        publishObserver.observe(publishCard);
      }

      const viewport = window.visualViewport;
      function refreshKeyboardState() {
        if (!viewport || !mobileQuery.matches) {
          keyboardOpen = false;
        } else {
          const lostHeight = Math.max(0, window.innerHeight - viewport.height);
          keyboardOpen = lostHeight > 160 && viewport.height < window.innerHeight * 0.82;
        }
        requestRefresh();
      }

      window.addEventListener('scroll', requestRefresh, { passive: true });
      window.addEventListener('resize', function () {
        refreshKeyboardState();
        requestRefresh();
      }, { passive: true });
      if (viewport) {
        viewport.addEventListener('resize', refreshKeyboardState, { passive: true });
        viewport.addEventListener('scroll', requestRefresh, { passive: true });
      }
      if (typeof mobileQuery.addEventListener === 'function') {
        mobileQuery.addEventListener('change', requestRefresh);
      }

      refreshKeyboardState();
      requestRefresh();
    });
  }

  // The Add Media buttons (assets/admin.js) ask the editor to open its
  // media picker with this event; detail.trigger is the button.
  function attachMediaPickerRequests() {
    document.querySelectorAll('[data-bonumark-editor]').forEach(function (root) {
      root.addEventListener('bonumark:open-media-picker', function (event) {
        openMediaPicker(root, event.detail ? event.detail.trigger : null);
      });
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-bonumark-editor]').forEach(attachEditor);
    attachPermalinkPreview();
    attachPageMetadataPreview();
    attachMediaPickerRequests();
    attachMobileEditorActions();
  });
}());
