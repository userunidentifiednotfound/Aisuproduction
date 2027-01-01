/* =============================================================
   aisu-rte.js — Lightweight rich text editor for AISU
   Used by Content & Publications forms and Email Center compose.
   Supports headings, text size, colours, highlight, alignment,
   lists, links, images (upload or URL) and HTML source editing.
   ============================================================= */
(function () {
  if (window.AisuRTE) return;

  function injectStyle() {
    if (document.getElementById('aisu-rte-css')) return;
    var st = document.createElement('style');
    st.id = 'aisu-rte-css';
    st.textContent =
      '.aisu-rte{border:1px solid #d7dce3;border-radius:8px;background:#fff;overflow:hidden}' +
      '.aisu-rte-toolbar{display:flex;flex-wrap:wrap;gap:4px;align-items:center;padding:6px 8px;background:#f8fafc;border-bottom:1px solid #e2e8f0}' +
      '.aisu-rte-toolbar button{min-width:30px;height:28px;border:1px solid #dbe2ea;background:#fff;border-radius:5px;font-size:13px;color:#1e293b;cursor:pointer;padding:0 7px;line-height:1}' +
      '.aisu-rte-toolbar button:hover{background:#fff7ed;border-color:#ff6f0f;color:#c2410c}' +
      '.aisu-rte-toolbar button.rte-active{background:#ff6f0f;color:#fff;border-color:#ff6f0f}' +
      '.aisu-rte-toolbar select{height:28px;border:1px solid #dbe2ea;border-radius:5px;font-size:12px;padding:0 4px;background:#fff}' +
      '.aisu-rte-toolbar input[type=color]{width:30px;height:28px;padding:0;border:1px solid #dbe2ea;border-radius:5px;background:#fff;cursor:pointer}' +
      '.aisu-rte-sep{width:1px;height:20px;background:#e2e8f0;margin:0 2px}' +
      '.aisu-rte-editor{min-height:170px;max-height:520px;overflow:auto;padding:12px 14px;font-size:14px;line-height:1.6;color:#1e293b;outline:none}' +
      '.aisu-rte-editor:empty:before{content:attr(data-placeholder);color:#94a3b8}' +
      '.aisu-rte-editor img{max-width:100%;height:auto;border-radius:6px}' +
      '.aisu-rte-source{display:none;border:0;border-radius:0;font-family:Consolas,monospace;font-size:12px;min-height:170px}' +
      '.aisu-rte-hint{padding:4px 10px;font-size:11px;color:#64748b;background:#f8fafc;border-top:1px solid #e2e8f0}';
    document.head.appendChild(st);
  }

  function attach(textarea, opts) {
    opts = opts || {};
    if (!textarea) return null;
    if (textarea._aisuRte) return textarea._aisuRte;
    injectStyle();

    var wrap = document.createElement('div'); wrap.className = 'aisu-rte';
    var toolbar = document.createElement('div'); toolbar.className = 'aisu-rte-toolbar';
    var editor = document.createElement('div');
    editor.className = 'aisu-rte-editor';
    editor.contentEditable = 'true';
    editor.setAttribute('data-placeholder', opts.placeholder || 'Write content here...');
    if (opts.minHeight) editor.style.minHeight = opts.minHeight;
    editor.innerHTML = textarea.value || '';
    var source = document.createElement('textarea');
    source.className = 'aisu-rte-source';
    source.rows = 7;
    source.value = textarea.value || '';
    var hint = document.createElement('div');
    hint.className = 'aisu-rte-hint';
    hint.textContent = opts.hint || 'Tip: select text first, then apply size, colour or heading. Use the image button to add photos anywhere.';

    textarea.style.display = 'none';
    wrap.appendChild(toolbar);
    wrap.appendChild(editor);
    wrap.appendChild(source);
    wrap.appendChild(hint);
    textarea.parentNode.insertBefore(wrap, textarea.nextSibling);

    var sourceMode = false;
    var savedRange = null;

    function sync() {
      var val = sourceMode ? source.value : editor.innerHTML;
      if (val === '<br>') val = '';
      textarea.value = val;
    }
    function saveSel() {
      try {
        var sel = window.getSelection();
        if (sel && sel.rangeCount > 0) {
          var r = sel.getRangeAt(0);
          if (editor.contains(r.commonAncestorContainer) || r.commonAncestorContainer === editor) savedRange = r.cloneRange();
        }
      } catch (e) {}
    }
    function restoreSel() {
      try {
        if (savedRange) {
          var sel = window.getSelection();
          sel.removeAllRanges();
          sel.addRange(savedRange);
        }
      } catch (e) {}
    }
    function focusEditor() {
      if (sourceMode) return;
      editor.focus();
      restoreSel();
    }
    function exec(cmd, value) {
      if (sourceMode) return;
      focusEditor();
      try { document.execCommand(cmd, false, value === undefined ? null : value); } catch (e) {}
      saveSel();
      sync();
    }
    function mkBtn(label, title, fn) {
      var b = document.createElement('button');
      b.type = 'button';
      b.title = title;
      b.innerHTML = label;
      b.addEventListener('mousedown', function (e) { e.preventDefault(); });
      b.addEventListener('click', function (e) { e.preventDefault(); fn(b); });
      toolbar.appendChild(b);
      return b;
    }
    function sep() { var s = document.createElement('span'); s.className = 'aisu-rte-sep'; toolbar.appendChild(s); }
    function mkSelect(title, options, onChange) {
      var sel = document.createElement('select');
      sel.title = title;
      sel.addEventListener('mousedown', function () { saveSel(); });
      options.forEach(function (o) {
        var op = document.createElement('option');
        op.value = o[0]; op.textContent = o[1];
        sel.appendChild(op);
      });
      sel.addEventListener('change', function () { onChange(sel.value); sel.selectedIndex = 0; });
      toolbar.appendChild(sel);
      return sel;
    }

    // Inline formatting
    mkBtn('<b>B</b>', 'Bold', function () { exec('bold'); });
    mkBtn('<i>I</i>', 'Italic', function () { exec('italic'); });
    mkBtn('<u>U</u>', 'Underline', function () { exec('underline'); });
    mkBtn('<s>S</s>', 'Strikethrough', function () { exec('strikeThrough'); });
    mkBtn('x<sub>2</sub>', 'Subscript', function () { exec('subscript'); });
    mkBtn('x<sup>2</sup>', 'Superscript', function () { exec('superscript'); });
    mkBtn('<i class="bi bi-arrow-counterclockwise"></i>', 'Undo', function () { exec('undo'); });
    mkBtn('<i class="bi bi-arrow-clockwise"></i>', 'Redo', function () { exec('redo'); });

    // Headings and text size
    mkSelect('Text style', [['', 'Style'], ['h1', 'Heading 1'], ['h2', 'Heading 2'], ['h3', 'Heading 3'], ['p', 'Normal paragraph'], ['blockquote', 'Quote']], function (v) {
      if (v) exec('formatBlock', v);
    });
    mkSelect('Text size', [['', 'Size'], ['2', 'Small'], ['3', 'Normal'], ['4', 'Medium'], ['5', 'Large'], ['6', 'Extra large'], ['7', 'Huge']], function (v) {
      if (v) exec('fontSize', v);
    });

    // Colours
    var colorPick = document.createElement('input');
    colorPick.type = 'color'; colorPick.title = 'Text colour'; colorPick.value = '#ff6f0f';
    colorPick.addEventListener('mousedown', function () { saveSel(); });
    colorPick.addEventListener('input', function () { exec('foreColor', colorPick.value); });
    toolbar.appendChild(colorPick);
    var bgPick = document.createElement('input');
    bgPick.type = 'color'; bgPick.title = 'Highlight colour'; bgPick.value = '#fff3cd';
    bgPick.addEventListener('mousedown', function () { saveSel(); });
    bgPick.addEventListener('input', function () { exec('hiliteColor', bgPick.value); });
    toolbar.appendChild(bgPick);
    sep();

    // Alignment and lists
    mkBtn('&#8676;', 'Align left', function () { exec('justifyLeft'); });
    mkBtn('&#8596;', 'Align center', function () { exec('justifyCenter'); });
    mkBtn('&#8677;', 'Align right', function () { exec('justifyRight'); });
    mkBtn('&#8801;', 'Justify', function () { exec('justifyFull'); });
    mkBtn('&#8226; List', 'Bullet list', function () { exec('insertUnorderedList'); });
    mkBtn('1. List', 'Numbered list', function () { exec('insertOrderedList'); });
    mkBtn('&#8677;&#8677;', 'Increase indent', function () { exec('indent'); });
    mkBtn('&#8676;&#8676;', 'Decrease indent', function () { exec('outdent'); });
    sep();

    // Link
    mkBtn('<i class="bi bi-link-45deg"></i> Link', 'Insert link', function () {
      saveSel();
      var url = window.prompt('Enter link URL (https://...)', 'https://');
      if (!url) return;
      url = url.trim();
      if (/^javascript:/i.test(url)) return;
      focusEditor();
      var sel = window.getSelection();
      if (sel && sel.rangeCount > 0 && !sel.isCollapsed) {
        exec('createLink', url);
      } else {
        exec('insertHTML', '<a href="' + url.replace(/"/g, '&quot;') + '" target="_blank" rel="noopener noreferrer">' + url.replace(/</g, '&lt;') + '</a>');
      }
    });
    mkBtn('Unlink', 'Remove link', function () { exec('unlink'); });

    // Images
    var fileInput = document.createElement('input');
    fileInput.type = 'file'; fileInput.accept = 'image/png,image/jpeg,image/gif,image/webp'; fileInput.style.display = 'none';
    document.body.appendChild(fileInput);
    var fileTargetRange = null;
    mkBtn('<i class="bi bi-image"></i> Upload image', 'Upload an image and insert it', function () {
      saveSel(); fileTargetRange = savedRange;
      fileInput.value = '';
      fileInput.click();
    });
    fileInput.addEventListener('change', function () {
      var f = fileInput.files && fileInput.files[0];
      if (!f) return;
      var fd = new FormData();
      fd.append('image', f);
      var token = localStorage.getItem('aisu_token') || '';
      var url = opts.uploadUrl || '/backend-php/api/admin/content/upload-image';
      hint.textContent = 'Uploading image...';
      fetch(url, { method: 'POST', headers: { 'Authorization': 'Bearer ' + token }, body: fd })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j || !j.success || !j.data || !j.data.url) throw new Error((j && j.message) || 'Upload failed');
          if (sourceMode) {
            source.value += '\n<img src="' + j.data.url + '" style="max-width:100%;height:auto;" alt="">';
            sync();
          } else {
            if (fileTargetRange) { savedRange = fileTargetRange; }
            focusEditor();
            var html = '<img src="' + j.data.url + '" style="max-width:100%;height:auto;" alt="">';
            if (!document.execCommand('insertHTML', false, html)) editor.innerHTML += html;
            saveSel(); sync();
          }
          hint.textContent = 'Image added.';
        })
        .catch(function (err) { hint.textContent = 'Image upload failed: ' + (err.message || 'error'); });
    });
    mkBtn('<i class="bi bi-image"></i> Image URL', 'Insert image from a web link', function () {
      saveSel();
      var url = window.prompt('Enter image URL (https://...)', 'https://');
      if (!url) return;
      url = url.trim();
      if (!/^https?:\/\//i.test(url) && url.charAt(0) !== '/') return;
      var html = '<img src="' + url.replace(/"/g, '&quot;') + '" style="max-width:100%;height:auto;" alt="">';
      if (sourceMode) { source.value += '\n' + html; sync(); }
      else exec('insertHTML', html);
    });
    sep();

    mkBtn('Quote', 'Blockquote', function () { exec('formatBlock', 'blockquote'); });
    mkBtn('HR', 'Horizontal line', function () { exec('insertHorizontalRule'); });
    mkBtn('Clear format', 'Remove formatting from selection', function () { exec('removeFormat'); exec('formatBlock', 'p'); });
    mkBtn('Plain text', 'Convert content to plain text (removes all formatting and images)', function () {
      if (!window.confirm('Convert this content to plain text? This removes colours, images and formatting.')) return;
      var text = (sourceMode ? source.value : editor.innerHTML).replace(/<br\s*\/?>/gi, '\n').replace(/<\/(p|div|li|h[1-4]|tr)>/gi, '\n').replace(/<[^>]*>/g, '');
      var tmp = document.createElement('div'); tmp.innerHTML = text;
      text = tmp.textContent || tmp.innerText || '';
      var esc = text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
      var html = esc.split(/\n/).map(function (line) { return '<p>' + (line || '&nbsp;') + '</p>'; }).join('');
      editor.innerHTML = html;
      source.value = html;
      sync();
    });
    sep();
    var sourceBtn = null;
    if (opts.allowHtml !== false) sourceBtn = mkBtn('HTML', 'Show / hide HTML source', function () {
      sourceMode = !sourceMode;
      if (sourceMode) {
        source.value = editor.innerHTML;
        editor.style.display = 'none';
        source.style.display = 'block';
        sourceBtn.classList.add('rte-active');
      } else {
        editor.innerHTML = source.value;
        source.style.display = 'none';
        editor.style.display = 'block';
        sourceBtn.classList.remove('rte-active');
      }
      sync();
    });
    if (sourceBtn) sourceBtn.type = 'button';

    editor.addEventListener('input', sync);
    editor.addEventListener('keyup', saveSel);
    editor.addEventListener('mouseup', saveSel);
    editor.addEventListener('blur', saveSel);
    source.addEventListener('input', sync);

    var api = {
      el: editor,
      source: source,
      root: wrap,
      sync: sync,
      getValue: function () { return sourceMode ? source.value : editor.innerHTML; },
      setValue: function (html) {
        html = html || '';
        source.value = html;
        editor.innerHTML = html;
        if (sourceMode) source.value = html;
        sync();
      },
      focus: function () { editor.focus(); }
    };
    textarea._aisuRte = api;
    textarea.addEventListener('change', function () { if (textarea.value !== api.getValue()) api.setValue(textarea.value); });
    return api;
  }

  window.AisuRTE = {
    attach: attach,
    setValue: function (textarea, html) {
      if (textarea && textarea._aisuRte) textarea._aisuRte.setValue(html);
      else if (textarea) textarea.value = html || '';
    },
    getValue: function (textarea) {
      if (textarea && textarea._aisuRte) return textarea._aisuRte.getValue();
      return textarea ? textarea.value : '';
    },
    sync: function (textarea) { if (textarea && textarea._aisuRte) textarea._aisuRte.sync(); }
  };
})();
