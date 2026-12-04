(function () {
  'use strict';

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

  function editorPostStateKey(form) {
    const file = form && form.querySelector('input[name="file"]') ? form.querySelector('input[name="file"]').value : '';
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

  function cleanMediaLabel(label, fallback) {
    const base = typeof fallback === 'undefined' ? 'Media' : fallback;
    const value = String(label || base || '').replace(/[\r\n\[\]]/g, ' ').replace(/\s+/g, ' ').trim();
    return value || base || '';
  }

  function markdownSafeLabel(label, fallback) {
    return cleanMediaLabel(label, fallback).replace(/\\/g, '\\\\').replace(/\[/g, '\\[').replace(/\]/g, '\\]');
  }

  function markdownSafeInlineText(value) {
    return String(value || '').replace(/\r\n?/g, '\n').replace(/[\[\]`*_#>]/g, '').replace(/\s+/g, ' ').trim();
  }

  function mediaMarkdown(data, overrideLabel, overrideCaption) {
    const url = cleanUrl(data.url || '#');
    const type = mediaTypeFromMimeOrUrl(data.mime, url);
    const label = markdownSafeLabel(overrideLabel || data.alt || data.label, 'Media');
    const caption = markdownSafeInlineText(overrideCaption || data.caption || '');
    let output = '';
    if (type === 'image') { output = '![' + label + '](' + url + ')'; }
    else if (type === 'audio') { output = '[Audio: ' + label + '](' + url + ')'; }
    else if (type === 'video') { output = '[Video: ' + label + '](' + url + ')'; }
    else { output = '[' + label + '](' + url + ')'; }
    return caption ? output + '\n\n*' + caption + '*' : output;
  }

  function mediaHtml(data, overrideLabel, overrideCaption) {
    const url = cleanUrl(data.url || '#');
    const type = mediaTypeFromMimeOrUrl(data.mime, url);
    const label = cleanMediaLabel(overrideLabel || data.alt || data.label, 'Media');
    const caption = cleanMediaLabel(overrideCaption || data.caption || '', '');
    let html = '';
    if (type === 'image') { html = '<img src="' + escapeHtml(url) + '" alt="' + escapeHtml(label) + '">'; }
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
  //   indentation, a heading its marker, and a code block its fences and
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
  const MD_UL_ITEM = new RegExp('^(' + MD_SPACE + '*[-*+]' + MD_SPACE + '+)([^\\n]+)$');
  const MD_UL_START = new RegExp('^' + MD_SPACE + '*[-*+]' + MD_SPACE);
  const MD_OL_ITEM = new RegExp('^(' + MD_SPACE + '*\\d+\\.' + MD_SPACE + '+)([^\\n]+)$');
  const MD_OL_START = new RegExp('^' + MD_SPACE + '*\\d+\\.' + MD_SPACE);
  const MD_TABLE_DIVIDER = new RegExp('^' + MD_SPACE + '*\\|?' + MD_SPACE + '*:?-{3,}:?' + MD_SPACE + '*(\\|' + MD_SPACE + '*:?-{3,}:?' + MD_SPACE + '*)+\\|?' + MD_SPACE + '*$');
  const MD_BLOCK_TAGS = ['address', 'article', 'aside', 'blockquote', 'details', 'div', 'dl', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul'];
  const MD_TOKEN = /[\uE000-\uF8FF]/;
  const MD_TOKEN_LIMIT = 0x18FF;

  // PHP's trim() and rtrim(), which leave other whitespace in place.
  function mdTrim(value) {
    return String(value).replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');
  }

  function mdRtrim(value) {
    return String(value).replace(/[ \t\n\r\0\x0B]+$/, '');
  }

  function mdAttr(name, value) {
    return ' ' + name + '="' + escapeHtml(value) + '"';
  }

  // bms_markdown_normalize_public_spacing()
  function mdNormalizeSpacing(text) {
    return String(text).replace(/\u00A0|&nbsp;|&#160;|&#xA0;|&#xa0;/g, ' ');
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

  // bms_is_table_start()
  function mdIsTableStart(lines, i) {
    return i + 1 < lines.length && lines[i].indexOf('|') !== -1 && MD_TABLE_DIVIDER.test(lines[i + 1]);
  }

  // bms_split_table_row()
  function mdSplitRow(line) {
    return mdTrim(line).replace(/^\|+|\|+$/g, '').split('|').map(mdTrim);
  }

  function mdBreaksParagraph(lines, i, next) {
    return MD_HEADING_START.test(next) || mdTrim(next).indexOf('```') === 0 || next.charAt(0) === '>' ||
      MD_UL_START.test(next) || MD_OL_START.test(next) || mdIsTableStart(lines, i);
  }

  // The blocks of bms_markdown_to_html(), as line ranges: start is the first
  // line of a block, end the line after its last.
  function mdParseBlocks(lines) {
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
        i += 2;
        while (i < count && mdTrim(lines[i]) !== '' && lines[i].indexOf('|') !== -1) {
          i += 1;
        }
        blocks.push({ kind: 'table', start: start, end: i });
        continue;
      }
      let run = null;
      if (MD_QUOTE.test(line)) {
        run = { kind: 'quote', pattern: MD_QUOTE };
      } else if (MD_UL_ITEM.test(line)) {
        run = { kind: 'ul', pattern: MD_UL_ITEM };
      } else if (MD_OL_ITEM.test(line)) {
        run = { kind: 'ol', pattern: MD_OL_ITEM };
      }
      if (run) {
        while (i < count && run.pattern.test(mdRtrim(lines[i]))) {
          i += 1;
        }
        blocks.push({ kind: run.kind, start: start, end: i });
        continue;
      }
      i += 1;
      while (i < count) {
        const next = mdRtrim(lines[i]);
        if (mdTrim(next) === '' || mdBreaksParagraph(lines, i, next)) {
          break;
        }
        i += 1;
      }
      blocks.push({ kind: 'paragraph', start: start, end: i });
    }
    return blocks;
  }

  // One level of a body: the whole body, or the inside of a quote. raw holds
  // each line as written in the body; content the same line at this level,
  // with its spacing normalized and, in a quote, its > marker removed.
  function mdBuildLevel(raw, content) {
    const level = { raw: raw, content: content, blocks: mdParseBlocks(content) };
    level.parsed = level.blocks.slice();
    level.blocks.forEach(function (block) {
      const line = mdRtrim(content[block.start]);
      if (block.kind === 'paragraph') {
        // The renderer joins the lines of a paragraph with a space. They are
        // kept apart here, where a line break shows as a space too, so an
        // edited paragraph keeps the lines it was written in.
        block.text = content.slice(block.start, block.end).map(mdTrim).join('\n');
      } else if (block.kind === 'heading') {
        const heading = line.match(MD_HEADING);
        block.level = heading[1].length;
        block.text = mdTrim(heading[2]);
        block.marker = line.slice(0, line.length - heading[2].length);
      } else if (block.kind === 'code') {
        block.code = content.slice(block.start + 1, block.closed ? block.end - 1 : block.end).join('\n');
      } else if (block.kind === 'ul' || block.kind === 'ol') {
        const pattern = block.kind === 'ul' ? MD_UL_ITEM : MD_OL_ITEM;
        block.items = [];
        for (let i = block.start; i < block.end; i += 1) {
          const item = mdRtrim(content[i]).match(pattern);
          block.items.push({ line: i, prefix: item[1], text: mdTrim(item[2]) });
        }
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
          inner.push(mdRtrim(content[i]).match(MD_QUOTE)[1]);
        }
        block.inner = mdBuildLevel(raw.slice(block.start, block.end), inner);
      }
    });
    return level;
  }

  // The body the Visual pane edits. A block the renderer would rewrite as an
  // imported HTML image is protected, with every block one image spans.
  function mdBuildDocument(markdown) {
    const raw = String(markdown || '').split('\n');
    const level = mdBuildLevel(raw, raw.map(function (line) {
      return mdNormalizeSpacing(line.replace(/\r$/, ''));
    }));
    const text = raw.join('\n');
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

  // bms_clean_url(): where a link or an image may point.
  function mdCleanUrl(url) {
    const value = mdTrim(String(url).replace(/\\/g, '/'));
    if (value === '' || value.indexOf('\0') !== -1 || /[\r\n]/.test(value)) { return '#'; }
    if (value.charAt(0) === '#') { return /^#[A-Za-z0-9_\-:.]+$/.test(value) ? value : '#'; }
    if (value.slice(0, 2) === '//') { return '#'; }
    const scheme = value.match(/^([A-Za-z][A-Za-z0-9+.\-]*):/);
    if (scheme && !/^[A-Za-z][A-Za-z0-9+.\-]*:\d*(\/|$)/.test(value)) {
      return ['http', 'https', 'mailto'].indexOf(scheme[1].toLowerCase()) !== -1 ? value : '#';
    }
    let decoded = value;
    try { decoded = decodeURIComponent(value); } catch (error) { decoded = value; }
    const path = decoded.split(/[?#]/)[0];
    if (/^\.\.?\//.test(path) || /(^|\/)\.\.(\/|$)/.test(path)) { return '#'; }
    if (value.charAt(0) === '/' || /^[A-Za-z0-9][A-Za-z0-9._~\/?#=&%+\-]*$/.test(value)) { return value; }
    return '#';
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

  // bms_markdown_attribute_value()
  function mdAttributeValue(attributes, name) {
    const match = attributes.match(new RegExp('\\b' + name + MD_SPACE + '*=' + MD_SPACE + '*("([^"]*)"|\'([^\']*)\'|([^ \\t\\n\\x0B\\f\\r>]+))', 'i'));
    if (!match) { return ''; }
    return mdDecodeEntities(match[2] !== undefined ? match[2] : (match[3] !== undefined ? match[3] : match[4]));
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
      const candidate = mdTrim(parts[i].replace(/[ \t\n\x0B\f\r]+\d+[wx]$/i, ''));
      if (candidate !== '') { return candidate; }
    }
    return '';
  }

  // bms_inline_markdown(), with each element it makes carrying the Markdown
  // it came from in data-md. Code spans, raw images, images, links, and bare
  // links become placeholder characters from the private use area while the
  // later rules run, as the renderer's placeholders do.
  function mdRenderInline(text) {
    const tokens = [];
    function token(source, html) {
      if (tokens.length >= MD_TOKEN_LIMIT) { throw new Error('Too many inline elements.'); }
      tokens.push({ source: source, html: html });
      return String.fromCharCode(0xE000 + tokens.length - 1);
    }
    function source(value) {
      return value.replace(/[\uE000-\uF8FF]/g, function (character) {
        return tokens[character.charCodeAt(0) - 0xE000].source;
      });
    }
    function html(value) {
      let output = '';
      let last = 0;
      value.replace(/[\uE000-\uF8FF]/g, function (character, offset) {
        output += escapeHtml(value.slice(last, offset)) + tokens[character.charCodeAt(0) - 0xE000].html;
        last = offset + 1;
        return character;
      });
      return output + escapeHtml(value.slice(last));
    }
    function element(tag, written, inner, attributes) {
      return '<' + tag + (attributes || '') + mdAttr('data-md', written) + '>' + inner + '</' + tag + '>';
    }
    function image(src, alt, title, written) {
      return '<img' + mdAttr('src', src) + mdAttr('alt', alt) + (title ? mdAttr('title', title) : '') + mdAttr('data-md', written) + '>';
    }
    function emphasis(value, from) {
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
      let value = String(text).replace(/[\uE000-\uF8FF]/g, function (character) {
        return token(character, character);
      });
      value = value.replace(/`([^`]+)`/g, function (whole, inner) {
        return token(source(whole), element('code', source(whole), escapeHtml(source(inner))));
      });
      value = value.replace(/<img\b([^>]*)>/gi, function (whole, attributes) {
        if (MD_TOKEN.test(attributes)) { return whole; }
        const src = mdImageSourceFromAttributes(attributes);
        const clean = src === '' ? '#' : mdCleanUrl(src);
        if (clean === '#') { return whole; }
        const alt = mdAttributeValue(attributes, 'alt');
        return token(whole, image(clean, alt !== '' ? alt : 'Imported image', mdAttributeValue(attributes, 'title'), whole));
      });
      value = value.replace(/!\[([^\]]*)\]\(([^\r\n)]+?)(?:[ \t\n\x0B\f\r]+"([^"]*)")?\)/g, function (whole, alt, src, title) {
        if (MD_TOKEN.test(whole)) { return whole; }
        const clean = mdCleanUrl(src);
        if (clean === '#') { return whole; }
        return token(whole, image(clean, alt, title || '', whole));
      });
      value = value.replace(/\[([^\]]+)\]\(([^ \t\n\x0B\f\r)]+)(?:[ \t\n\x0B\f\r]+"([^"]*)")?\)/g, function (whole, label, href, title) {
        if (MD_TOKEN.test(href) || (title !== undefined && MD_TOKEN.test(title))) { return whole; }
        const clean = mdCleanUrl(href);
        const written = source(whole);
        const type = mdMediaType(clean);
        if (type === 'audio' || type === 'video') {
          return token(written, element(type, written, '', ' controls preload="metadata"' + mdAttr('src', clean) + mdAttr('data-media-label', source(label))));
        }
        return token(written, element('a', written, html(emphasis(label, 0)), mdAttr('href', clean) + (title !== undefined ? mdAttr('title', title) : '')));
      });
      value = value.replace(/\bhttps?:\/\/[^ \t\n\x0B\f\r<\uE000-\uF8FF]+/gi, function (whole) {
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
        if (clean === '#') { return whole; }
        return token(url, element('a', url, escapeHtml(url), mdAttr('href', clean))) + trailing;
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
      return '<' + block.kind + attr + '>' + block.items.map(function (item, itemIndex) {
        return '<li' + (mapped ? mdAttr('data-md-item', String(itemIndex)) : '') + '>' + mdRenderInline(item.text) + '</li>';
      }).join('') + '</' + block.kind + '>';
    }
    if (block.kind === 'protected') {
      return '<div class="editor-protected-block" contenteditable="false"' + attr + '>' +
        '<span class="editor-protected-label">Imported HTML. Edit it in Markdown mode.</span>' +
        mdRenderMarkdown(level.content.slice(block.start, block.end).join('\n')) + '</div>';
    }
    return '<p' + attr + '>' + mdRenderInline(block.text) + '</p>';
  }

  function mdRenderLevel(level, mapped) {
    return level.blocks.map(function (block, index) {
      return mdRenderBlock(level, block, index, mapped);
    }).join('\n');
  }

  // The HTML for the Preview pane and for pasted Markdown.
  function mdRenderMarkdown(markdown) {
    const lines = mdNormalizeImportedImages(mdNormalizeSpacing(String(markdown || '').replace(/\r\n?/g, '\n'))).split('\n');
    return mdRenderLevel(mdBuildLevel(lines, lines), false);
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
        Array.from(node.children).forEach(function (item) {
          const itemIndex = item.getAttribute('data-md-item');
          if (itemIndex !== null && block.items[Number(itemIndex)]) { block.items[Number(itemIndex)].sig = item.outerHTML; }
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

  // The children of a container: each block element on its own, and each run
  // of text and inline elements between them as one paragraph.
  function mdEntries(container) {
    const entries = [];
    let run = null;
    Array.from(container.childNodes).forEach(function (child) {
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

  function mdWrapMarker(content, marker) {
    const lead = content.match(/^\s*/)[0];
    const core = content.slice(lead.length).replace(/\s+$/, '');
    if (core === '') { return content; }
    return lead + marker + core + marker + content.slice(lead.length + core.length);
  }

  function mdLinkParts(written) {
    const value = written || '';
    let match = value.match(/^!\[([^\]]*)\]\(([^\r\n)]+?)(?:[ \t\n\x0B\f\r]+"([^"]*)")?\)$/);
    if (match) { return { target: match[2], title: match[3] }; }
    match = value.match(/^\[([^\]]+)\]\(([^ \t\n\x0B\f\r)]+)(?:[ \t\n\x0B\f\r]+"([^"]*)")?\)$/);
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
    if (parts && parts.target && mdCleanUrl(parts.target) === current) {
      return parts.target;
    }
    return (current || '#').replace(/ /g, '%20').replace(/\)/g, '%29');
  }

  function mdTitle(node, written) {
    if (!node.hasAttribute('title')) { return ''; }
    const title = node.getAttribute('title').replace(/"/g, '');
    const parts = mdLinkParts(written);
    if (title === '' && !(parts && parts.title === '')) { return ''; }
    return ' "' + title + '"';
  }

  function mdInlineChildren(node, singleLine) {
    return Array.from(node.childNodes).map(function (child) {
      return mdInline(child, singleLine);
    }).join('');
  }

  // A line break typed in the pane comes back as MD_HARD_BREAK and a new
  // line; a line break in the text as a new line alone.
  const MD_HARD_BREAK = '\u0000';

  function mdInline(node, singleLine) {
    if (node.nodeType === Node.TEXT_NODE) {
      const text = (node.nodeValue || '').replace(/\u00A0/g, ' ').replace(/\u0000/g, '');
      return singleLine ? text.replace(/[ \t\n\r\f]+/g, ' ') : text.replace(/[ \t\r\f]+/g, ' ');
    }
    if (node.nodeType !== Node.ELEMENT_NODE) { return ''; }
    const tag = node.tagName.toLowerCase();
    if (tag === 'br') { return singleLine ? ' ' : MD_HARD_BREAK + '\n'; }
    if (tag === 'script' || tag === 'style') { return ''; }
    const unchanged = mdUnchangedSource(node);
    if (unchanged !== null) { return unchanged; }
    const written = node.getAttribute('data-md') || '';
    if (tag === 'strong' || tag === 'b') {
      return mdWrapMarker(mdInlineChildren(node, singleLine), written.indexOf('__') === 0 ? '__' : '**');
    }
    if (tag === 'em' || tag === 'i') {
      return mdWrapMarker(mdInlineChildren(node, singleLine), written.charAt(0) === '_' ? '_' : '*');
    }
    if (tag === 'code') {
      const code = (node.textContent || '').replace(/\u00A0/g, ' ').replace(/`/g, '').replace(/[\r\n]+/g, ' ');
      return code === '' ? '' : '`' + code + '`';
    }
    if (tag === 'a') {
      const label = mdTrim(mdInlineChildren(node, true));
      const target = mdTarget(node, 'href', written);
      if (label === '') { return ''; }
      if (written !== '' && written.charAt(0) !== '[' && label === written) { return label; }
      return '[' + label + '](' + target + mdTitle(node, written) + ')';
    }
    if (tag === 'img') {
      const alt = (node.getAttribute('alt') || '').replace(/[\]\r\n]/g, ' ');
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
    return mdTrim(nodes.map(function (node) { return mdInline(node, true); }).join(''));
  }

  // A paragraph keeps its lines where no line after the first can start
  // another block, and is one line otherwise. A line break typed in the pane
  // is written as a hard break, two spaces at the end of the line.
  function mdParagraphLines(nodes) {
    const parts = [];
    nodes.map(function (node) { return mdInline(node, false); }).join('').split('\n').forEach(function (part) {
      const text = part.replace(/\u0000/g, '').replace(/^ +| +$/g, '');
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

  function mdListItemText(item) {
    return mdInlineLine(Array.from(item.childNodes).filter(function (child) {
      return !(child.nodeType === Node.ELEMENT_NODE && /^(ul|ol)$/i.test(child.tagName));
    }));
  }

  function mdCodeText(pre) {
    const code = pre.querySelector('code') || pre;
    let text = '';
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
          if (node !== code || index !== children.length - 1) { text += '\n'; }
          return;
        }
        if ((tag === 'div' || tag === 'p') && text !== '' && text.slice(-1) !== '\n') { text += '\n'; }
        walk(child);
      });
    }
    walk(code);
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

  function mdListLines(list, indent) {
    const ordered = list.tagName.toLowerCase() === 'ol';
    let number = ordered ? (parseInt(list.getAttribute('start') || '1', 10) || 1) : 0;
    let childIndent = indent + '  ';
    const lines = [];
    Array.from(list.children).forEach(function (child) {
      const tag = child.tagName.toLowerCase();
      if (tag === 'ul' || tag === 'ol') {
        Array.prototype.push.apply(lines, mdListLines(child, childIndent));
        return;
      }
      const text = tag === 'li' ? mdListItemText(child) : mdInlineLine([child]);
      if (text !== '') {
        const marker = ordered ? number + '. ' : '- ';
        number += 1;
        lines.push(indent + marker + text);
        childIndent = indent + ' '.repeat(marker.length);
      }
      if (tag === 'li') {
        child.querySelectorAll(':scope > ul, :scope > ol').forEach(function (nested) {
          Array.prototype.push.apply(lines, mdListLines(nested, childIndent));
        });
      }
    });
    return lines;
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
      return mdParagraphLines(Array.from(node.childNodes)).join('\n');
    }
    if (tag === 'hr') {
      return '---';
    }
    if (tag === 'pre') {
      return '```' + mdCodeLanguage(node) + '\n' + mdCodeText(node) + '\n```';
    }
    if (tag === 'ul' || tag === 'ol') {
      return mdListLines(node, '').join('\n');
    }
    if (tag === 'li') {
      const text = mdListItemText(node);
      return text === '' ? '' : '- ' + text;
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
      const media = node.querySelector('img, audio, video, a');
      const caption = node.querySelector('figcaption');
      const mediaValue = media ? mdInline(media, true) : mdChildrenMarkdown(node);
      const captionValue = caption ? mdInlineLine(Array.from(caption.childNodes)) : '';
      return captionValue ? mediaValue + '\n\n*' + captionValue + '*' : mediaValue;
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

  // The next item after an item the owner added to a list.
  function mdNextListPrefix(previous, ordered) {
    if (!previous) { return ordered ? '1. ' : '- '; }
    if (!ordered) { return previous; }
    const match = previous.match(/^(\D*)(\d+)(\.[\s\S]*)$/);
    if (!match) { return '1. '; }
    const digits = match[2].split('');
    let i = digits.length - 1;
    while (i >= 0 && digits[i] === '9') {
      digits[i] = '0';
      i -= 1;
    }
    if (i < 0) { digits.unshift('1'); } else { digits[i] = String(Number(digits[i]) + 1); }
    return match[1] + digits.join('') + match[3];
  }

  function mdMarkedIndex(node, attribute, count, last, claimed) {
    const value = node.getAttribute(attribute);
    if (value === null || !/^\d+$/.test(value)) { return -1; }
    const index = Number(value);
    return index > last && index < count && !claimed[index] ? index : -1;
  }

  function mdEditedListLines(level, block, list) {
    const ordered = block.kind === 'ol';
    const lines = [];
    const claimed = {};
    let last = -1;
    let previous = '';
    Array.from(list.childNodes).forEach(function (child) {
      if (child.nodeType === Node.TEXT_NODE) {
        const text = mdTrim(mdInline(child, true));
        if (text !== '') {
          previous = mdNextListPrefix(previous, ordered);
          lines.push(mdNewLine(previous + text));
        }
        return;
      }
      if (child.nodeType !== Node.ELEMENT_NODE) { return; }
      const tag = child.tagName.toLowerCase();
      if (tag === 'ul' || tag === 'ol') {
        mdListLines(child, previous.replace(/\S[\s\S]*$/, '') + '  ').forEach(function (text) { lines.push(mdNewLine(text)); });
        return;
      }
      const index = tag === 'li' ? mdMarkedIndex(child, 'data-md-item', block.items.length, last, claimed) : -1;
      const item = index === -1 ? null : block.items[index];
      if (item) {
        claimed[index] = true;
        last = index;
        if (child.outerHTML === item.sig) {
          lines.push(mdRawLine(level, item.line));
          previous = item.prefix;
          return;
        }
      }
      const text = tag === 'li' ? mdListItemText(child) : mdInlineLine([child]);
      const prefix = item ? item.prefix : mdNextListPrefix(previous, ordered);
      if (text !== '') {
        lines.push(mdNewLine(prefix + text));
        previous = prefix;
      }
      if (tag === 'li') {
        child.querySelectorAll(':scope > ul, :scope > ol').forEach(function (nested) {
          mdListLines(nested, prefix.replace(/\S[\s\S]*$/, '') + ' '.repeat(prefix.replace(/^\s*/, '').length)).forEach(function (line) {
            lines.push(mdNewLine(line));
          });
        });
      }
    });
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
  // line of the block reads as.
  //
  // In a paragraph, where read trims each line, a changed line keeps the
  // indentation of the line it replaces when the paragraph keeps its number
  // of lines. Typing next to a line break of a paragraph can make the
  // browser turn the break into a space. When the paragraph has fewer lines
  // than it had, a new line that ends or starts with a whole line of it,
  // after or before a space, is split there again where neither part can
  // start another block. A paragraph reads the same split at any space.
  function mdKeepLines(level, start, end, texts, read, paragraph) {
    const lines = [];
    let next = start;
    function find(test, from) {
      for (let k = next; k < end; k += 1) {
        const line = read(level.content[k]);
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
          lines.push(mdNewLine(text.slice(0, text.length - read(level.content[k]).length - 1)));
          keep(k);
          return;
        }
        k = find(function (line) { return text.indexOf(line + ' ') === 0 && continues(text.slice(line.length + 1)); }, start);
        if (k !== -1 && k + 1 < end) {
          keep(k);
          text = text.slice(read(level.content[k]).length + 1);
        }
      }
      const lead = paragraph && texts.length === end - start ? level.content[start + index].match(/^[ \t]*/)[0] : '';
      lines.push(mdNewLine(lead + text));
    });
    return lines;
  }

  function mdSame(line) {
    return line;
  }

  // An unclosed fence runs to the end of its level, and stays unclosed
  // unless something is added after it (see mdAssemble).
  function mdEditedCodeLines(level, block, pre) {
    const codeEnd = block.closed ? block.end - 1 : block.end;
    return [mdRawLine(level, block.start)]
      .concat(mdKeepLines(level, block.start + 1, codeEnd, mdCodeText(pre).split('\n'), mdSame, false))
      .concat(block.closed ? [mdRawLine(level, block.end - 1)] : []);
  }

  // Lines for an element that took the place of a block and differs from
  // it: what was not edited inside it is kept.
  function mdEditedBlockLines(level, block, node) {
    const tag = node.tagName.toLowerCase();
    if (block.kind === 'paragraph' && (tag === 'p' || tag === 'div')) {
      return mdKeepLines(level, block.start, block.end, mdParagraphLines(Array.from(node.childNodes)), mdTrim, true);
    }
    if (block.kind === 'heading' && tag === 'h' + block.level) {
      const text = mdInlineLine(Array.from(node.childNodes));
      return text === '' ? [] : [mdNewLine(block.marker + text)];
    }
    if (block.kind === 'code' && tag === 'pre') {
      return mdEditedCodeLines(level, block, node);
    }
    if ((block.kind === 'ul' || block.kind === 'ol') && tag === block.kind) {
      return mdEditedListLines(level, block, node);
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
    }));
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
    stripUnsafeEditorNodes(template.content);
    return mdChildrenMarkdown(template.content).replace(/^\n+|\s+$/g, '');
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

  function updateEditorMetrics(root) {
    const textarea = root.querySelector('#body_markdown');
    const visual = root.querySelector('#visual-editor');
    const wordsNode = root.querySelector('[data-editor-word-count]');
    const charsNode = root.querySelector('[data-editor-character-count]');
    if (!wordsNode || !charsNode) { return; }
    let text = '';
    const current = root.getAttribute('data-current-mode') || 'visual';
    if (current === 'visual' && visual) {
      text = visual.textContent || '';
    } else if (textarea) {
      text = textarea.value || '';
    }
    const trimmed = text.trim();
    const words = trimmed ? trimmed.split(/\s+/).filter(Boolean).length : 0;
    const chars = text.replace(/\s+$/g, '').length;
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

  function composerDesktopColumnsActive(form) {
    if (!form || window.innerWidth <= 1080 || form.classList.contains('is-single-column-editor')) { return false; }
    const workspace = form.querySelector('.editor-workspace');
    const primary = form.querySelector('.editor-primary-column');
    const sidebar = form.querySelector('.editor-sidebar-column');
    if (!workspace || !primary || !sidebar || sidebar.hidden) { return false; }
    const primaryRect = primary.getBoundingClientRect();
    const sidebarRect = sidebar.getBoundingClientRect();
    return sidebarRect.left > primaryRect.left && sidebarRect.top < primaryRect.bottom + 100;
  }

  function visibleSidebarBottom(form) {
    const sidebar = form ? form.querySelector('.editor-sidebar-column') : null;
    if (!sidebar) { return null; }
    let bottom = null;
    sidebar.querySelectorAll('.side-card:not([hidden])').forEach(function (card) {
      const rect = card.getBoundingClientRect();
      if (!rect.width && !rect.height) { return; }
      const cardBottom = rect.top + card.offsetHeight;
      bottom = bottom === null ? cardBottom : Math.max(bottom, cardBottom);
    });
    if (bottom === null) {
      const rect = sidebar.getBoundingClientRect();
      bottom = rect.top + sidebar.offsetHeight;
    }
    return bottom;
  }

  function sidebarNaturalDocumentBottom(form) {
    const workspace = form ? form.querySelector('.editor-workspace') : null;
    const sidebar = form ? form.querySelector('.editor-sidebar-column') : null;
    if (!workspace || !sidebar || sidebar.hidden) { return null; }
    const workspaceTop = workspace.getBoundingClientRect().top + window.scrollY;
    return workspaceTop + sidebar.offsetTop + sidebar.offsetHeight;
  }

  function composerSurfaceContentHeight(surface) {
    if (!surface) { return 0; }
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
    return height;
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

  function moveCaretToEnd(container) {
    if (!container) { return; }
    container.focus();
    const selection = window.getSelection();
    const range = document.createRange();
    range.selectNodeContents(container);
    range.collapse(false);
    selection.removeAllRanges();
    selection.addRange(range);
  }

  function insertHtmlAtSelection(html, container) {
    if (container && !selectionInside(container)) {
      moveCaretToEnd(container);
    }
    const selection = window.getSelection();
    if (!selection || !selection.rangeCount) {
      document.execCommand('insertHTML', false, html);
      return;
    }
    const range = selection.getRangeAt(0);
    range.deleteContents();
    const holder = document.createElement('div');
    holder.innerHTML = html;
    const fragment = document.createDocumentFragment();
    let node;
    let lastNode = null;
    while ((node = holder.firstChild)) {
      lastNode = fragment.appendChild(node);
    }
    range.insertNode(fragment);
    if (lastNode) {
      range.setStartAfter(lastNode);
      range.collapse(true);
      selection.removeAllRanges();
      selection.addRange(range);
    }
  }


  function insertTextIntoTextarea(textarea, text) {
    const start = textarea.selectionStart || textarea.value.length;
    const end = textarea.selectionEnd || textarea.value.length;
    const before = textarea.value.slice(0, start);
    const after = textarea.value.slice(end);
    const prefix = before && !before.endsWith('\n') ? '\n\n' : '';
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
      const url = window.prompt('Enter the link URL');
      if (url) {
        replaceTextareaSelection(textarea, '[' + selected + '](' + cleanUrl(url) + ')', selected.length + 3);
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
      return;
    }
    if (command === 'rule') {
      insertTextIntoTextarea(textarea, '---');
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
      visual.focus();
      insertHtmlAtSelection(mediaHtml(data, overrideLabel, overrideCaption), visual);
      visual.dispatchEvent(new Event('input', { bubbles: true }));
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

    function setStatus(message, isError) {
      if (!countNode) { return; }
      countNode.textContent = message || (items.length + ' of ' + max + ' photos');
      countNode.classList.toggle('is-error', !!isError);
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
            managed = true;
            render(true);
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
            managed = true;
            render(true);
          });
          actions.appendChild(right);
          const remove = document.createElement('button');
          remove.type = 'button';
          remove.textContent = 'Remove';
          remove.setAttribute('aria-label', 'Remove photo ' + (index + 1));
          remove.addEventListener('click', function () {
            items.splice(index, 1);
            managed = true;
            render(true);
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
      setStatus('', false);
      if (featuredInput && updateFeatured && managed) {
        featuredInput.value = items.length ? items[0].path : '';
      }
    }

    const controller = {
      add: function (data) {
        const mime = String(data && data.mime || '').toLowerCase();
        const path = String(data && (data.path || data.public_path || data.url) || '').trim();
        const url = String(data && data.url || path).trim();
        if (!path || mime.indexOf('image/') !== 0) {
          setStatus('Photo galleries only accept image files.', true);
          return false;
        }
        if (items.some(function (item) { return item.path === path; })) {
          setStatus('That photo is already in this gallery.', true);
          return false;
        }
        if (items.length >= max) {
          setStatus('This gallery already has the maximum of ' + max + ' photos.', true);
          return false;
        }
        items.push({ path: path, url: url, alt: String(data.alt || 'Stream post photo'), mime: mime });
        managed = true;
        render(true);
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
    const panel = picker.querySelector('.media-picker-panel');
    const first = picker.querySelector('[data-media-tab][aria-selected="true"], input[type="file"], [data-insert-media], [data-close-media-picker]');
    if (first) {
      first.focus();
    } else if (panel) {
      panel.focus();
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
      setCardCollapsed(card, toggle, hasStoredState ? state[cardKey] === true : defaultCollapsed);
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
      card.hidden = normalized.cards[key] === false;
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
    visual.focus();

    if (command === 'createLink') {
      const url = window.prompt('Enter the link URL');
      if (url) {
        document.execCommand(command, false, cleanUrl(url));
        visual.dispatchEvent(new Event('input', { bubbles: true }));
      }
      return;
    }

    if (command === 'insertMedia' || command === 'insertImage') {
      openMediaPicker(root);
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

  function attachEditor(root) {
    const textarea = root.querySelector('#body_markdown');
    const visual = root.querySelector('#visual-editor');
    if (!textarea || !visual) {
      return;
    }

    // Typing, toolbar commands, pasting, dropping, and media insertion all
    // fire input on the Visual pane. Re-rendering it from Markdown does not.
    visual.addEventListener('input', function () {
      markVisualEdited(root);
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
      let uploadShouldInsert = true;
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
      function handleUpload() {
        if (!uploadForm || !endpoint || !window.fetch) { return; }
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
            if (uploadShouldInsert && json.media) {
              const pickerMode = picker.getAttribute('data-media-picker-mode') || 'body';
              const completed = pickerMode === 'gallery'
                ? addMediaToPhotoGallery(root, json.media)
                : (insertMediaIntoEditor(root, json.media, ''), true);
              if (completed) { closeMediaPicker(picker); }
            } else {
              setMediaTab(picker, 'library');
            }
          })
          .catch(function () { setUploadStatus('Upload failed. Check the file type and try again.'); });
      }
      if (uploadOnly) {
        uploadOnly.addEventListener('click', function () {
          uploadShouldInsert = false;
          handleUpload();
        });
      }
      if (uploadInsert) {
        uploadInsert.addEventListener('click', function () {
          uploadShouldInsert = true;
          handleUpload();
        });
      }
      if (uploadForm && uploadForm.tagName && uploadForm.tagName.toLowerCase() === 'form') {
        uploadForm.addEventListener('submit', function (event) {
          event.preventDefault();
          uploadShouldInsert = true;
          handleUpload();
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

    visual.addEventListener('paste', function (event) {
      const clipboard = event.clipboardData || window.clipboardData;
      if (!clipboard) { return; }
      const html = clipboard.getData('text/html');
      const text = clipboard.getData('text/plain');
      let cleanHtml = '';
      if (html) {
        const markdown = htmlToMarkdown(html);
        cleanHtml = markdown ? markdownToHtml(markdown) : '';
      }
      if (!cleanHtml && text) {
        cleanHtml = markdownToHtml(String(text).replace(/\r\n?/g, '\n'));
      }
      if (!cleanHtml) { return; }
      event.preventDefault();
      insertHtmlAtSelection(cleanHtml, visual);
      visual.dispatchEvent(new Event('input', { bubbles: true }));
      updateEditorMetrics(root);
      scheduleComposerViewportFill(root);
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
      const titleField = form.querySelector('#stream_title');
      const slugField = form.querySelector('#stream_slug');
      const saveState = root.querySelector('[data-editor-save-state]');
      const banner = root.querySelector('[data-autosave-banner]');
      const restoreButton = root.querySelector('[data-autosave-restore]');
      const discardButton = root.querySelector('[data-autosave-discard]');
      const autosaveSessionStorageKey = 'bonumark-editor-session:' + location.pathname;
      const autosaveKeyField = form.querySelector('input[name="autosave_key"]');
      const autosaveSavedAtField = form.querySelector('input[name="autosave_saved_at"]');
      let autosaveDismissed = false;
      const autosaveSessionKey = (function () {
        const explicitKey = autosaveKeyField && autosaveKeyField.value ? String(autosaveKeyField.value) : '';
        if (explicitKey.indexOf('bonumark-autosave:') === 0) {
          return explicitKey.replace(/^bonumark-autosave:/, '');
        }
        const fileField = form.querySelector('input[name="file"]');
        if (fileField && fileField.value) {
          return location.pathname + ':file:' + fileField.value;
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
      const autosaveUrl = root.getAttribute('data-autosave-url') || '';
      function parseAutosaveTimestamp(value) {
        if (!value) { return 0; }
        const normalized = String(value).indexOf('T') === -1 ? String(value).replace(' ', 'T') : String(value);
        const parsed = Date.parse(normalized);
        return Number.isNaN(parsed) ? 0 : parsed;
      }
      const savedBaselineTime = parseAutosaveTimestamp(autosaveSavedAtField ? autosaveSavedAtField.value : '');
      function autosaveIsNewerThanSaved(saved) {
        if (!saved || !saved.savedAt) { return true; }
        if (!savedBaselineTime) { return true; }
        return parseAutosaveTimestamp(saved.savedAt) > (savedBaselineTime + 1000);
      }
      function currentMarkdown() {
        syncVisualToMarkdown(root);
        return textarea.value;
      }
      function snapshot() {
        return {
          title: titleField ? titleField.value : '',
          slug: slugField ? slugField.value : '',
          markdown: currentMarkdown(),
          savedAt: new Date().toISOString()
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
      function applySnapshot(saved, label) {
        if (autosaveDismissed || !saved || !saved.markdown) { return; }
        if (titleField && saved.title) { titleField.value = saved.title; }
        if (slugField && saved.slug) { slugField.value = saved.slug; slugField.dispatchEvent(new Event('input', { bubbles: true })); }
        textarea.value = saved.markdown;
        renderVisualPane(root, saved.markdown);
        scheduleComposerViewportFill(root);
        hideRestoreBanner(false);
        dirty = true;
        showSaveState(label || 'Restored autosave.', 'dirty');
      }
      // Deletes this post's browser copy. Copies of other posts stay.
      function clearBrowserAutosave() {
        try {
          localStorage.removeItem(autosaveKeyValue());
          // Older pre-session builds used the pathname directly. Clear it too so a stale browser copy cannot reappear.
          localStorage.removeItem('bonumark-autosave:' + location.pathname);
        } catch (error) {}
        try {
          if (window.sessionStorage && autosaveSessionStorageKey.indexOf('bonumark-editor-session:') === 0) {
            window.sessionStorage.removeItem(autosaveSessionStorageKey);
          }
        } catch (error) {}
      }
      function deleteServerAutosaveForKey(key) {
        if (!autosaveUrl || !window.fetch || !key) { return Promise.resolve(false); }
        const data = serverPayload('delete');
        data.set('key', key);
        return fetch(autosaveUrl, { method: 'POST', body: data, credentials: 'same-origin' })
          .then(function (response) { return response.ok; })
          .catch(function () { return false; });
      }
      function deleteServerAutosave() {
        const keys = [autosaveKeyValue(), 'bonumark-autosave:' + location.pathname].filter(function (key, index, list) {
          return key && list.indexOf(key) === index;
        });
        return Promise.all(keys.map(deleteServerAutosaveForKey)).then(function (results) {
          return results.some(Boolean);
        });
      }
      function discardAutosave() {
        autosaveDismissed = true;
        clearBrowserAutosave();
        hideRestoreBanner(true);
        dirty = false;
        showSaveState(autosaveEnabled ? 'Autosave discarded. No unsaved changes.' : 'Autosave discarded.', 'ready');
        deleteServerAutosave();
      }
      function showRestoreBanner(saved, label, source) {
        if (autosaveDismissed || !saved || !saved.markdown || saved.markdown === currentMarkdown() || !banner) { return; }
        if (!autosaveIsNewerThanSaved(saved)) { return; }
        const bannerTitle = banner.querySelector('[data-autosave-banner-title]');
        const bannerText = banner.querySelector('[data-autosave-banner-text]');
        const sourceType = source || saved.source || 'server';
        if (bannerTitle) {
          bannerTitle.textContent = sourceType === 'browser'
            ? 'Autosave found a local browser backup.'
            : 'Autosave found a newer server copy.';
        }
        if (bannerText) {
          bannerText.textContent = sourceType === 'browser'
            ? 'This backup only exists in this browser. You can restore it or discard it.'
            : 'This server copy follows your account. You can restore it or keep the saved version.';
        }
        banner.setAttribute('data-autosave-source', sourceType);
        banner.classList.remove('is-dismissed');
        banner.style.display = '';
        banner.removeAttribute('aria-hidden');
        if (restoreButton) { restoreButton.disabled = false; }
        if (discardButton) { discardButton.disabled = false; }
        banner.hidden = false;
        if (restoreButton) {
          restoreButton.onclick = function (event) {
            if (event) { event.preventDefault(); event.stopPropagation(); }
            applySnapshot(saved, label);
          };
        }
        if (discardButton) {
          discardButton.onclick = function (event) {
            if (event) { event.preventDefault(); event.stopPropagation(); }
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
        updateEditorMetrics(root);
        scheduleComposerViewportFill(root);
        showSaveState('Unsaved changes.', 'dirty');
      }
      function csrfToken() {
        const token = form.querySelector('input[name="csrf_token"]');
        return token ? token.value : '';
      }
      function fieldValue(selector) {
        const field = form.querySelector(selector);
        return field ? field.value : '';
      }
      function serverPayload(action) {
        const data = new FormData();
        data.append('csrf_token', csrfToken());
        data.append('action', action || 'save');
        data.append('key', autosaveKeyValue());
        data.append('title', fieldValue('#stream_title'));
        data.append('slug', fieldValue('#stream_slug'));
        data.append('section', fieldValue('input[name="type"]') === 'published' ? 'published' : 'drafts');
        data.append('filename', fieldValue('input[name="file"]'));
        data.append('date', fieldValue('#stream_date'));
        data.append('content_type', fieldValue('#stream_content_type'));
        data.append('description', fieldValue('#stream_description'));
        data.append('category', fieldValue('#stream_category'));
        data.append('tags', fieldValue('#stream_tags'));
        if ((action || 'save') === 'save') {
          data.append('markdown', currentMarkdown());
        }
        return data;
      }
      function saveBrowserAutosaveFallback() {
        try {
          const localSnapshot = snapshot();
          localSnapshot.source = 'browser';
          localStorage.setItem(autosaveKeyValue(), JSON.stringify(localSnapshot));
          showSaveState('Autosave failed. Local backup kept at ' + new Date().toLocaleTimeString() + '.', 'warning');
          return true;
        } catch (error) {
          showSaveState('Autosave failed and this browser could not keep a local backup.', 'warning');
          return false;
        }
      }
      function saveServerAutosave() {
        if (!autosaveUrl || !window.fetch) { return Promise.resolve(false); }
        return fetch(autosaveUrl, { method: 'POST', body: serverPayload('save'), credentials: 'same-origin' })
          .then(function (response) { return response.ok ? response.json() : null; })
          .then(function (data) {
            if (data && data.ok) {
              clearBrowserAutosave();
              showSaveState('Autosaved to server at ' + new Date().toLocaleTimeString() + '.', 'saved');
              return true;
            }
            return false;
          })
          .catch(function () { return false; });
      }
      function loadBrowserAutosave() {
        try {
          const savedRaw = localStorage.getItem(autosaveKeyValue());
          if (savedRaw) {
            const saved = JSON.parse(savedRaw);
            saved.source = 'browser';
            showRestoreBanner(saved, 'Restored local browser backup from ' + new Date(saved.savedAt || Date.now()).toLocaleString(), 'browser');
            return true;
          }
        } catch (error) {}
        return false;
      }
      function loadServerAutosave() {
        if (!autosaveUrl || !window.fetch) { return Promise.resolve(false); }
        return fetch(autosaveUrl + '?key=' + encodeURIComponent(autosaveKeyValue()), { credentials: 'same-origin' })
          .then(function (response) { return response.ok ? response.json() : null; })
          .then(function (data) {
            if (autosaveDismissed) { return true; }
            if (data && data.ok && data.autosave) {
              showRestoreBanner({
                title: data.autosave.title,
                slug: data.autosave.slug,
                markdown: data.autosave.markdown,
                savedAt: data.autosave.updated_at,
                source: 'server'
              }, 'Restored server autosave from ' + new Date(data.autosave.updated_at || Date.now()).toLocaleString(), 'server');
              return true;
            }
            return false;
          })
          .catch(function () { return false; });
      }
      function runAutosave() {
        if (!autosaveEnabled || !dirty) { return; }
        showSaveState('Autosaving to server...', 'saving');
        saveServerAutosave().then(function (savedOnServer) {
          if (!savedOnServer) { saveBrowserAutosaveFallback(); }
        });
      }
      textarea.addEventListener('input', markDirty);
      visual.addEventListener('input', markDirty);
      form.querySelectorAll('input, textarea, select').forEach(function (field) {
        field.addEventListener('input', markDirty);
        field.addEventListener('change', markDirty);
      });
      showSaveState(autosaveEnabled ? 'Autosave ready. No unsaved changes.' : 'No unsaved changes.', 'ready');
      if (autosaveEnabled) {
        loadServerAutosave().then(function (foundServerAutosave) {
          if (!foundServerAutosave && !autosaveDismissed) {
            loadBrowserAutosave();
          }
        });
        setInterval(runAutosave, 30000);
      }
      function editorSubmitButtons() {
        const buttons = Array.prototype.slice.call(form.querySelectorAll('button[type="submit"][name="stream_submit_action"]'));
        if (form.id) {
          document.querySelectorAll('button[type="submit"][form="' + form.id + '"][name="stream_submit_action"]').forEach(function (button) {
            if (buttons.indexOf(button) === -1) { buttons.push(button); }
          });
        }
        return buttons;
      }
      editorSubmitButtons().forEach(function (button) {
        button.addEventListener('click', function (event) {
          form.setAttribute('data-last-stream-submit-action', button.value || '');
          const ownsButton = button.form === form || (form.id && button.getAttribute('form') === form.id);
          if (!ownsButton) {
            event.preventDefault();
            const existing = form.querySelector('input[type="hidden"][name="stream_submit_action"][data-submit-intent]');
            const intent = existing || document.createElement('input');
            intent.type = 'hidden';
            intent.name = 'stream_submit_action';
            intent.value = button.value || '';
            intent.setAttribute('data-submit-intent', '1');
            if (!existing) { form.appendChild(intent); }
            if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
          }
        });
      });
      form.addEventListener('submit', function (event) {
        const submitter = event.submitter || document.activeElement;
        const fallbackAction = form.getAttribute('data-last-stream-submit-action') || '';
        if (fallbackAction && (!submitter || submitter.name !== 'stream_submit_action')) {
          const existing = form.querySelector('input[type="hidden"][name="stream_submit_action"][data-submit-intent]');
          const intent = existing || document.createElement('input');
          intent.type = 'hidden';
          intent.name = 'stream_submit_action';
          intent.value = fallbackAction;
          intent.setAttribute('data-submit-intent', '1');
          if (!existing) { form.appendChild(intent); }
        }
        const isPreviewSubmit = !!(submitter && submitter.hasAttribute && submitter.hasAttribute('data-public-preview-submit'));
        syncVisualToMarkdown(root);
        if (isPreviewSubmit) {
          showSaveState('Opening current-content preview...', 'ready');
          return;
        }
        showSaveState('Saving changes...', 'saving');
        // The browser copy stays until the server has saved the post: a save
        // the server refuses must not take the only copy with it.
        dirty = false;
        showSaveState('Submitting saved changes...', 'saving');
      });
      window.addEventListener('beforeunload', function (event) {
        if (!dirty) { return; }
        event.preventDefault();
        event.returnValue = '';
      });
    }

    textarea.addEventListener('input', function () {
      if ((root.getAttribute('data-current-mode') || 'visual') === 'markdown') {
        // The preview and visual panes are refreshed when their tabs are opened.
      }
      scheduleComposerViewportFill(root);
    });

    visual.addEventListener('input', function () {
      scheduleComposerViewportFill(root);
    });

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
          slugInput.value = slugifyValue(titleInput.value) || initialSlug || '';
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

    const initialSlug = slugInput ? String(slugInput.value || '').trim() : '';
    const originalSlug = slugInput ? slugifyValue(slugInput.getAttribute('data-original-slug') || initialSlug) : '';
    const isPublished = slugInput && slugInput.getAttribute('data-is-published') === '1';
    let userEditedSlug = slugInput ? !pageSlugNeedsGeneration(initialSlug) : false;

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
        userEditedSlug = true;
        updateSlugPreview();
      });
    }

    if (titleInput) {
      titleInput.addEventListener('input', function () {
        if (slugInput && !userEditedSlug) {
          slugInput.value = slugifyValue(titleInput.value);
        }
        updateSlugPreview();
        updateSeoPreview();
      });
    }

    if (seoInput) {
      seoInput.addEventListener('input', updateSeoPreview);
    }

    updateSlugPreview();
    updateSeoPreview();
  }


  function attachCopyButtons() {
    document.querySelectorAll('[data-copy-target]').forEach(function (button) {
      button.addEventListener('click', function () {
        const target = document.getElementById(button.getAttribute('data-copy-target'));
        if (!target) {
          return;
        }
        const value = typeof target.value === 'string' ? target.value : target.textContent;
        if (target.select) {
          target.focus();
          target.select();
        }
        const original = button.textContent;
        function copied() {
          button.textContent = 'Copied';
          setTimeout(function () { button.textContent = original; }, 1400);
        }
        try {
          if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(value).then(copied).catch(function () {
              document.execCommand('copy');
              copied();
            });
          } else {
            document.execCommand('copy');
            copied();
          }
        } catch (error) {
          try { document.execCommand('copy'); copied(); } catch (innerError) {}
        }
      });
    });
  }


  function attachMobileEditorActions() {
    const bars = Array.from(document.querySelectorAll('[data-editor-mobile-action-bar]'));
    if (bars.length === 0) { return; }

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

  function attachSelectAll() {
    document.querySelectorAll('[data-select-all]').forEach(function (control) {
      control.addEventListener('change', function () {
        const table = control.closest('table');
        if (!table) {
          return;
        }
        table.querySelectorAll('tbody input[type="checkbox"]').forEach(function (box) {
          box.checked = control.checked;
        });
      });
    });
  }

  function attachOpenMediaButtons() {
    document.querySelectorAll('[data-open-media-picker]').forEach(function (button) {
      if (button.getAttribute('data-media-open-bound') === '1') { return; }
      button.setAttribute('data-media-open-bound', '1');
      button.addEventListener('click', function () {
        const form = button.closest('form');
        const root = form ? form.querySelector('[data-bonumark-editor]') : document.querySelector('[data-bonumark-editor]');
        if (root) { openMediaPicker(root, button); }
      });
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-bonumark-editor]').forEach(attachEditor);
    attachPermalinkPreview();
    attachPageMetadataPreview();
    attachSelectAll();
    attachCopyButtons();
    attachOpenMediaButtons();
    attachMobileEditorActions();
  });
}());


/* Bonumark Local Places editor integration */
(function () {
  function setupLocalPlaces(root) {
    var scope = root || document;
    var pickers = scope.querySelectorAll('[data-local-places]');

    pickers.forEach(function (picker) {
      if (picker.dataset.localPlacesInitialized === '1') {
        return;
      }
      picker.dataset.localPlacesInitialized = '1';

      var form = picker.closest('form');
      if (!form) {
        return;
      }
      var toggle = form.querySelector('[data-local-places-toggle]');
      var placeId = picker.querySelector('[data-place-id]');
      var modeInput = picker.querySelector('[data-place-display-mode]');
      var select = picker.querySelector('[data-place-select]');
      var pickerBody = picker.querySelector('[data-place-picker-body]');
      var selected = picker.querySelector('[data-place-selected]');
      var selectedPrimary = picker.querySelector('[data-place-selected-primary]');
      var selectedSecondary = picker.querySelector('[data-place-selected-secondary]');
      var change = picker.querySelector('[data-place-change]');
      var remove = picker.querySelector('[data-place-remove]');
      var nearbyButton = picker.querySelector('[data-place-nearby]');
      var nearbyResults = picker.querySelector('[data-place-nearby-results]');
      var status = picker.querySelector('[data-place-status]');
      var createOpen = picker.querySelector('[data-place-create-open]');
      var createModal = picker.querySelector('[data-place-create-modal]');
      var createCloseButtons = picker.querySelectorAll('[data-place-create-close]');
      var saveButton = picker.querySelector('[data-place-save]');
      var createStatus = picker.querySelector('[data-place-create-status]');
      var newName = picker.querySelector('[data-place-new-name]');
      var newPublicLabel = picker.querySelector('[data-place-new-public-label]');
      var newLatitude = picker.querySelector('[data-place-new-latitude]');
      var newLongitude = picker.querySelector('[data-place-new-longitude]');
      var nearbyEndpoint = picker.getAttribute('data-nearby-endpoint') || '';
      var saveEndpoint = picker.getAttribute('data-save-endpoint') || '';
      var lastFocused = null;

      function csrfToken() {
        var token = form.querySelector('input[name="csrf_token"]');
        return token ? token.value || '' : '';
      }

      function setStatus(message, isError) {
        if (!status) {
          return;
        }
        status.textContent = message || '';
        status.classList.toggle('is-error', !!isError);
      }

      function setCreateStatus(message, isError) {
        if (!createStatus) {
          return;
        }
        createStatus.textContent = message || '';
        createStatus.classList.toggle('is-error', !!isError);
      }

      function locationLine(place) {
        var parts = [];
        if (place.locality) parts.push(place.locality);
        if (place.region && parts.indexOf(place.region) === -1) parts.push(place.region);
        if (!parts.length && place.country) parts.push(place.country);
        return parts.join(', ');
      }

      function labelsFor(place, mode) {
        mode = mode || place.default_display_mode || 'exact';
        var primary = '';
        var secondary = '';
        if (mode === 'city') {
          primary = place.locality || place.region || place.country || place.name || '';
          secondary = place.locality && place.region ? place.region : ((place.country || '') !== primary ? (place.country || '') : '');
        } else if (mode === 'area') {
          primary = place.area_label || place.locality || place.name || '';
          var parts = [];
          if (place.locality && place.locality !== primary) parts.push(place.locality);
          if (place.region && parts.indexOf(place.region) === -1) parts.push(place.region);
          secondary = parts.join(', ');
          if (!secondary && place.country && place.country !== primary) secondary = place.country;
        } else {
          primary = place.name || '';
          secondary = locationLine(place);
        }
        return { primary: primary, secondary: secondary, mode: mode };
      }

      function optionToPlace(option) {
        if (!option || !option.value) {
          return null;
        }
        return {
          id: parseInt(option.value, 10) || 0,
          name: option.getAttribute('data-place-name') || '',
          area_label: option.getAttribute('data-place-area') || '',
          locality: option.getAttribute('data-place-locality') || '',
          region: option.getAttribute('data-place-region') || '',
          country: option.getAttribute('data-place-country') || '',
          default_display_mode: option.getAttribute('data-place-mode') || 'exact'
        };
      }

      function ensureOption(place) {
        if (!select || !place || !place.id) {
          return null;
        }
        var option = select.querySelector('option[value="' + String(place.id) + '"]');
        if (!option) {
          option = document.createElement('option');
          option.value = String(place.id);
          select.appendChild(option);
        }
        option.setAttribute('data-place-name', place.name || '');
        option.setAttribute('data-place-area', place.area_label || '');
        option.setAttribute('data-place-locality', place.locality || '');
        option.setAttribute('data-place-region', place.region || '');
        option.setAttribute('data-place-country', place.country || '');
        option.setAttribute('data-place-mode', place.default_display_mode || 'exact');
        var labels = labelsFor(place, place.default_display_mode || 'exact');
        option.textContent = labels.primary + (labels.secondary ? ' · ' + labels.secondary : '');
        return option;
      }

      function closeCreateModal() {
        if (!createModal || createModal.hidden) {
          return;
        }
        createModal.hidden = true;
        document.body.classList.remove('local-places-modal-open');
        if (lastFocused && typeof lastFocused.focus === 'function') {
          lastFocused.focus();
        }
      }

      function openCreateModal() {
        if (!createModal) {
          return;
        }
        lastFocused = document.activeElement;
        createModal.hidden = false;
        setCreateStatus('', false);
        document.body.classList.add('local-places-modal-open');
        window.setTimeout(function () {
          if (newName) newName.focus();
        }, 0);
      }

      function setSelected(place, mode) {
        if (!place || !place.id) {
          clearSelected();
          return;
        }
        mode = mode || place.default_display_mode || 'exact';
        if (placeId) placeId.value = String(place.id);
        if (modeInput) modeInput.value = mode;
        var labels = labelsFor(place, mode);
        if (selectedPrimary) selectedPrimary.textContent = labels.primary;
        if (selectedSecondary) selectedSecondary.textContent = labels.secondary;
        if (selected) selected.classList.add('is-selected');
        if (change) change.hidden = false;
        if (remove) remove.hidden = false;
        if (pickerBody) pickerBody.hidden = true;
        var option = ensureOption(place);
        if (select && option) select.value = String(place.id);
        if (toggle) {
          toggle.classList.add('is-active');
          toggle.setAttribute('aria-label', 'Change location');
          toggle.setAttribute('title', 'Change location');
        }
        closeCreateModal();
      }

      function clearSelected() {
        if (placeId) placeId.value = '';
        if (modeInput) modeInput.value = 'exact';
        if (select) select.value = '';
        if (selectedPrimary) selectedPrimary.textContent = '';
        if (selectedSecondary) selectedSecondary.textContent = '';
        if (selected) selected.classList.remove('is-selected');
        if (change) change.hidden = true;
        if (remove) remove.hidden = true;
        if (pickerBody) pickerBody.hidden = false;
        if (toggle) {
          toggle.classList.remove('is-active');
          toggle.setAttribute('aria-label', 'Add location');
          toggle.setAttribute('title', 'Add location');
        }
      }

      function requestPosition(callback, forCreate) {
        var notify = forCreate ? setCreateStatus : setStatus;
        if (!navigator.geolocation) {
          notify('This browser does not provide location access. You can still choose a saved place.', true);
          return;
        }
        notify('Finding your current location…', false);
        navigator.geolocation.getCurrentPosition(function (position) {
          var latitude = Number(position.coords.latitude);
          var longitude = Number(position.coords.longitude);
          var accuracy = Number(position.coords.accuracy || 0);
          if (newLatitude) newLatitude.value = latitude.toFixed(7);
          if (newLongitude) newLongitude.value = longitude.toFixed(7);
          callback(latitude, longitude, accuracy);
        }, function () {
          notify('Location permission was denied or the device could not provide a location.', true);
        }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 60000 });
      }

      function renderNearby(places) {
        if (!nearbyResults) {
          return;
        }
        nearbyResults.innerHTML = '';
        if (!places || !places.length) {
          nearbyResults.hidden = true;
          setStatus('No saved places were found nearby. Add a new place if needed.', false);
          return;
        }
        var heading = document.createElement('strong');
        heading.textContent = 'Nearby saved places';
        nearbyResults.appendChild(heading);
        places.forEach(function (place) {
          var button = document.createElement('button');
          button.type = 'button';
          button.className = 'local-places-nearby-result';
          var distance = typeof place.distance_meters === 'number' ? ' · ' + place.distance_meters + ' m' : '';
          button.textContent = (place.name || 'Saved place') + (locationLine(place) ? ' · ' + locationLine(place) : '') + distance;
          button.addEventListener('click', function () {
            setSelected(place, place.default_display_mode || 'exact');
            setStatus('Location attached to this post.', false);
          });
          nearbyResults.appendChild(button);
        });
        nearbyResults.hidden = false;
        setStatus('Choose a nearby saved place.', false);
      }

      function findNearby() {
        if (!nearbyEndpoint || !window.fetch) {
          setStatus('Nearby search is unavailable in this browser. You can still choose a saved place.', true);
          return;
        }
        if (nearbyButton) nearbyButton.disabled = true;
        requestPosition(function (latitude, longitude, accuracy) {
          var body = new URLSearchParams();
          body.set('csrf_token', csrfToken());
          body.set('latitude', String(latitude));
          body.set('longitude', String(longitude));
          body.set('accuracy', String(accuracy));
          window.fetch(nearbyEndpoint, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest' },
            body: body.toString()
          }).then(function (response) {
            return response.json().then(function (json) {
              if (!response.ok || !json || json.ok !== true) {
                throw new Error(json && json.message ? json.message : 'Nearby places could not be loaded.');
              }
              return json.places || [];
            });
          }).then(renderNearby).catch(function (error) {
            setStatus(error && error.message ? error.message : 'Nearby places could not be loaded.', true);
          }).finally(function () {
            if (nearbyButton) nearbyButton.disabled = false;
          });
        });
      }

      function saveCurrentPlace() {
        if (!saveEndpoint || !window.fetch) {
          setStatus('Saving places is unavailable in this browser.', true);
          return;
        }
        var saveWithCoordinates = function (latitude, longitude) {
          var name = newName ? newName.value.trim() : '';
          var publicLabel = newPublicLabel ? newPublicLabel.value.trim() : '';
          if (!name) {
            setCreateStatus('Enter a place name before saving.', true);
            if (newName) newName.focus();
            return;
          }
          if (saveButton) saveButton.disabled = true;
          setCreateStatus('Saving this place locally…', false);
          var body = new URLSearchParams();
          body.set('csrf_token', csrfToken());
          body.set('name', name);
          body.set('category', 'other');
          body.set('area_label', '');
          body.set('locality', publicLabel);
          body.set('region', '');
          body.set('country', '');
          body.set('default_display_mode', 'exact');
          body.set('latitude', String(latitude));
          body.set('longitude', String(longitude));
          window.fetch(saveEndpoint, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest' },
            body: body.toString()
          }).then(function (response) {
            return response.json().then(function (json) {
              if (!response.ok || !json || json.ok !== true) {
                throw new Error(json && json.message ? json.message : 'The place could not be saved.');
              }
              return json.place;
            });
          }).then(function (place) {
            setSelected(place, place.default_display_mode || 'exact');
            setStatus('Place saved locally and attached to this post.', false);
            if (newName) newName.value = '';
            if (newPublicLabel) newPublicLabel.value = '';
          }).catch(function (error) {
            setCreateStatus(error && error.message ? error.message : 'The place could not be saved.', true);
          }).finally(function () {
            if (saveButton) saveButton.disabled = false;
          });
        };

        var latitude = newLatitude && newLatitude.value ? parseFloat(newLatitude.value) : NaN;
        var longitude = newLongitude && newLongitude.value ? parseFloat(newLongitude.value) : NaN;
        if (!isNaN(latitude) && !isNaN(longitude)) {
          saveWithCoordinates(latitude, longitude);
          return;
        }
        requestPosition(function (lat, lng) {
          saveWithCoordinates(lat, lng);
        }, true);
      }

      if (toggle) {
        toggle.addEventListener('click', function (event) {
          event.preventDefault();
          picker.hidden = !picker.hidden;
          toggle.setAttribute('aria-expanded', picker.hidden ? 'false' : 'true');
          if (!picker.hidden && !placeId.value && select) select.focus();
        });
      }
      if (select) {
        select.addEventListener('change', function () {
          var place = optionToPlace(select.options[select.selectedIndex]);
          if (!place) {
            clearSelected();
            return;
          }
          setSelected(place, place.default_display_mode || 'exact');
          setStatus('Location attached to this post.', false);
        });
      }
      if (change) {
        change.addEventListener('click', function () {
          if (pickerBody) pickerBody.hidden = false;
          if (select) select.focus();
        });
      }
      if (remove) {
        remove.addEventListener('click', function () {
          clearSelected();
          setStatus('Location removed from this post.', false);
        });
      }
      if (nearbyButton) nearbyButton.addEventListener('click', findNearby);
      if (createOpen) createOpen.addEventListener('click', openCreateModal);
      createCloseButtons.forEach(function (button) {
        button.addEventListener('click', closeCreateModal);
      });
      if (saveButton) saveButton.addEventListener('click', saveCurrentPlace);
      if (createModal) {
        createModal.addEventListener('keydown', function (event) {
          if (event.key === 'Enter' && event.target && event.target.tagName === 'INPUT') {
            event.preventDefault();
            saveCurrentPlace();
          }
        });
      }
      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && createModal && !createModal.hidden) {
          closeCreateModal();
        }
      });
    });
  }

  function initLocalPlacesEditor() { setupLocalPlaces(document); }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initLocalPlacesEditor);
  } else {
    initLocalPlacesEditor();
  }
}());
