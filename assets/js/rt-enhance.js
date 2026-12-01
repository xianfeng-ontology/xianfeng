/* ============================================================
 * rt-enhance.js v2 · 富文本编辑器增强（智味 2026-08-25 · 超越 wangeditor）
 * 文字：加粗/斜体/下划线/删除线/上标/下标/行内代码/清除格式/字体/字号/颜色/背景
 * 段落：标题/正文/引用/代码块/对齐(左右中两端)/缩进/行高/列表
 * 其他：链接/图片(URL+上传)/视频/表格/分割线/表情/撤销重做/TOC/统计/浮动条/全屏
 * 自研 rtWrap 包裹选区（修复 execCommand 兼容性：justifyLeft/fontSize 等）
 * ============================================================ */
(function (win) {
  if (win.rtEnhanceV2) return;
  win.rtEnhanceV2 = true;
  function rtExec(ed, cmd, val) {
    ed.focus();
    try { document.execCommand(cmd, false, val || null); } catch (e) {}
  }
  /* ---- 选区快照/恢复：点击工具栏/色板会丢失编辑器选区，命令前恢复 ---- */
  var rtSavedRange = null;
  function rtSaveRange(ed) {
    var sel = win.getSelection();
    if (sel && !sel.isCollapsed && ed.contains(sel.anchorNode)) {
      try { rtSavedRange = sel.getRangeAt(0).cloneRange(); } catch (e) {}
    }
    /* 无效/已丢时不覆盖 rtSavedRange——保留上次有效快照（点工具栏/色板失焦后仍可恢复） */
  }
  function rtRestoreRange(ed) {
    if (!rtSavedRange || !ed) return false;
    var sel = win.getSelection();
    if (sel && sel.rangeCount) {
      try {
        sel.removeAllRanges();
        sel.addRange(rtSavedRange.cloneRange());
        ed.focus();
        return true;
      } catch (e) { return false; }
    }
    return false;
  }
  /* 选区包裹（自研，替代 execCommand 兼容性差的命令） */
  function rtWrap(ed, tag, style) {
    rtRestoreRange(ed);
    var sel = win.getSelection();
    if (!sel || sel.isCollapsed || !ed.contains(sel.anchorNode)) { if (ed) ed.focus(); return; }
    var range = sel.getRangeAt(0);
    var el = document.createElement(tag);
    if (style) el.style.cssText = style;
    try { range.surroundContents(el); }
    catch (e) {
      var frag = range.extractContents();
      el.appendChild(frag);
      range.insertNode(el);
    }
    sel.removeAllRanges();
    var r2 = document.createRange();
    r2.selectNodeContents(el);
    sel.addRange(r2);
    ed.dispatchEvent(new Event('input'));
  }
  /* 颜色/背景（span 包裹） */
  function rtColor(ed, color, isBg) {
    rtRestoreRange(ed);
    rtWrap(ed, 'span', (isBg ? 'background-color:' : 'color:') + color);
  }
  /* 对齐（自研，修复 execCommand justifyLeft 失效） */
  function rtAlign(ed, align) {
    rtRestoreRange(ed);
    var sel = win.getSelection();
    if (!sel || sel.isCollapsed || !ed.contains(sel.anchorNode)) { if (ed) ed.focus(); return; }
    var node = sel.anchorNode;
    var block = node && node.nodeType === 1 ? node : node.parentNode;
    while (block && block !== ed && !/^(P|DIV|H[1-6]|BLOCKQUOTE|LI)$/.test(block.tagName)) block = block.parentNode;
    if (!block || block === ed) return;
    block.style.textAlign = align;
    ed.dispatchEvent(new Event('input'));
  }
  /* 字号（自研 px，修复 execCommand fontSize 映射错误） */
  function rtFontSize(ed, px) {
    rtRestoreRange(ed); rtWrap(ed, 'span', 'font-size:' + (String(px).indexOf('px') >= 0 ? px : px + 'px')); }
  /* 缩进（padding-left） */
  function rtIndent(ed, dir) {
    rtRestoreRange(ed);
    var sel = win.getSelection();
    if (!sel || !ed.contains(sel.anchorNode)) return;
    var node = sel.anchorNode;
    var block = node && node.nodeType === 1 ? node : node.parentNode;
    while (block && block !== ed && !/^(P|DIV|H[1-6]|LI)$/.test(block.tagName)) block = block.parentNode;
    if (!block || block === ed) return;
    var cur = parseInt(block.style.paddingLeft || '0', 10) || 0;
    block.style.paddingLeft = Math.max(0, cur + (dir > 0 ? 24 : -24)) + 'px';
    ed.dispatchEvent(new Event('input'));
  }
  /* 行高 */
  function rtLineHeight(ed, lh) {
    rtRestoreRange(ed);
    var sel = win.getSelection();
    if (!sel || !ed.contains(sel.anchorNode)) return;
    var node = sel.anchorNode;
    var block = node && node.nodeType === 1 ? node : node.parentNode;
    while (block && block !== ed && !/^(P|DIV|H[1-6]|LI)$/.test(block.tagName)) block = block.parentNode;
    if (!block || block === ed) return;
    block.style.lineHeight = lh;
    ed.dispatchEvent(new Event('input'));
  }
  /* 行内代码 */
  function rtInlineCode(ed) {
    rtRestoreRange(ed);
    var sel = win.getSelection();
    if (!sel || sel.isCollapsed) return;
    var range = sel.getRangeAt(0);
    var code = document.createElement('code');
    code.className = 'rt-code';
    try { range.surroundContents(code); }
    catch (e) { var f = range.extractContents(); code.appendChild(f); range.insertNode(code); }
    sel.removeAllRanges();
    var r2 = document.createRange(); r2.selectNodeContents(code); sel.addRange(r2);
    ed.dispatchEvent(new Event('input'));
  }
  /* 插入 HTML */
  function rtInsertHtml(ed, html) {
    ed.focus();
    try { document.execCommand('insertHTML', false, html); } catch (e) {}
    ed.dispatchEvent(new Event('input'));
  }
  var EMOJI_SET = ['😀','😄','😊','😍','👍','👏','🎉','🔥','⭐','❤️','✅','⚠️','💡','📌','🚀','🎯','📊','🔬','🧪','🫧'];
  function rtMount(box) {
    if (box.getAttribute('data-rt-en')) return;
    box.setAttribute('data-rt-en', '1');
    var bar = box.querySelector('.rt-bar');
    var ed = box.querySelector('.rt-editor');
    var ta = box.querySelector('textarea');
    if (!bar || !ed) return;
    /* 替换原生字号 select：移除原生 execCommand 绑定，交自研 rtFontSize（修复 fontSize 映射错误） */
    var oldSizeSel = bar.querySelector('select[data-fn=fontsize]');
    if (oldSizeSel) {
      var newSizeSel = oldSizeSel.cloneNode(false);
      newSizeSel.innerHTML = oldSizeSel.innerHTML;
      newSizeSel.title = oldSizeSel.title || '字号';
      oldSizeSel.parentNode.replaceChild(newSizeSel, oldSizeSel);
    }
    /* ---- 工具栏增强 ---- */
    var fontSel = '<select class="rt-font" data-fn="fontname" title="字体"><option value="">字体</option><option value="宋体">宋体</option><option value="黑体">黑体</option><option value="微软雅黑">微软雅黑</option><option value="楷体">楷体</option><option value="仿宋">仿宋</option><option value="等线">等线</option><option value="Consolas,monospace">等宽</option></select>';
    var colorBtn = '<span class="rt-color md-cp-trigger" title="文字颜色（标准色/拾色）" data-fn="foreColor" id="rt-fc-trigger"><b class="rt-c-a">A</b><i class="md-cp-dot"></i></span>';
    var bgBtn = '<span class="rt-color md-cp-trigger" title="背景色（标准色/拾色）" data-fn="hiliteColor" id="rt-bg-trigger"><span class="rt-c-bg">背景</span><i class="md-cp-dot"></i></span>';
    var lineH = '<select class="rt-lh" data-fn="lineheight" title="行高"><option value="">行高</option><option value="1.2">1.2</option><option value="1.5">1.5</option><option value="1.8">1.8</option><option value="2">2.0</option></select>';
    var more = '<span class="rt-sep"></span>'
      + '<span class="rt-b" data-cmd="superscript" title="上标">x²</span><span class="rt-b" data-cmd="subscript" title="下标">x₂</span>'
      + '<span class="rt-b" data-cmd="inlinecode" title="行内代码">&lt;/&gt;</span>'
      + '<span class="rt-sep"></span>'
      + '<span class="rt-b" data-block="blockquote" title="引用块">❝ 引用</span>'
      + '<span class="rt-b" data-cmd="formatBlock" data-block="pre" title="代码块">‹/› 代码</span>'
      + '<span class="rt-b" data-cmd="removeFormat" title="清除格式">🧹 清除</span>'
      + '<span class="rt-sep"></span>'
      + '<span class="rt-b" data-cmd="justifyFull" title="两端对齐">⇔</span>'
      + '<span class="rt-b" data-cmd="indent" title="增加缩进">⤳ 缩进</span>'
      + '<span class="rt-b" data-cmd="outdent" title="减少缩进">↩ 缩回</span>'
      + lineH
      + '<span class="rt-sep"></span>'
      + '<span class="rt-b" data-cmd="undo" title="撤销">↶</span><span class="rt-b" data-cmd="redo" title="重做">↷</span>'
      + '<span class="rt-b" data-fn="emoji" title="表情">😊</span>'
      + '<span class="rt-b" data-fn="video" title="插入视频">🎬 视频</span>'
      + '<span class="rt-b" data-fn="fullscreen" title="全屏">⛶</span>'
      + '<span class="rt-b" data-fn="toc" title="目录">📑</span>'
      + '<span class="rt-stat"></span>';
    bar.insertAdjacentHTML('beforeend', fontSel + colorBtn + bgBtn + more);
    /* ---- 按钮事件 ---- */
    bar.addEventListener('click', function (ev) {
      var t = ev.target.closest ? ev.target.closest('.rt-b, .md-cp-trigger') : null;
      if (!t) return;
      var cmd = t.getAttribute('data-cmd');
      var block = t.getAttribute('data-block');
      var fn = t.getAttribute('data-fn');
      var mine = !!(cmd || block || fn === 'toc' || fn === 'emoji' || fn === 'video' || fn === 'fullscreen' || fn === 'table' || fn === 'image' || fn === 'foreColor' || fn === 'hiliteColor');
      if (mine) { ev.stopPropagation(); ev.preventDefault(); }
      if (fn === 'table') { rtTable(ed); return; }
      if (fn === 'image') { rtImage(ed); return; }
      if (fn === 'foreColor') { rtSaveRange(ed); if (win.mdColorPicker) { mdColorPicker(t, function (c) { rtColor(ed, c, false); }, '#1a1a1a'); } return; }
      if (fn === 'hiliteColor') { rtSaveRange(ed); if (win.mdColorPicker) { mdColorPicker(t, function (c) { rtColor(ed, c, true); }, '#fff3cd'); } return; }
      if (fn === 'toc') { rtToggleToc(box); return; }
      if (fn === 'emoji') { rtEmoji(ed); return; }
      if (fn === 'video') { var u = prompt('视频地址（支持 mp4 / 优酷 / B站 iframe）：', 'https://'); if (u) rtInsertHtml(ed, '<p><video src="' + u + '" controls width="480"></video></p>'); return; }
      if (fn === 'fullscreen') { box.classList.toggle('rt-fullscreen'); return; }
      if (cmd === 'justifyLeft') rtAlign(ed, 'left');
      else if (cmd === 'justifyCenter') rtAlign(ed, 'center');
      else if (cmd === 'justifyRight') rtAlign(ed, 'right');
      else if (cmd === 'justifyFull') rtAlign(ed, 'justify');
      else if (cmd === 'superscript') { rtRestoreRange(ed); rtExec(ed, 'superscript'); }
      else if (cmd === 'subscript') { rtRestoreRange(ed); rtExec(ed, 'subscript'); }
      else if (cmd === 'inlinecode') rtInlineCode(ed);
      else if (cmd === 'indent') rtIndent(ed, 1);
      else if (cmd === 'outdent') rtIndent(ed, -1);
      else if (block) { rtRestoreRange(ed); rtExec(ed, 'formatBlock', '<' + block + '>'); }
      else if (cmd) { rtRestoreRange(ed); rtExec(ed, cmd); }
    });
    /* ---- 下拉/颜色事件 ---- */
    bar.addEventListener('change', function (ev) {
      var t = ev.target;
      if (!t || !t.getAttribute) return;
      var fn = t.getAttribute('data-fn');
      if (fn === 'fontname' || fn === 'fontsize' || fn === 'lineheight') {
        ev.stopPropagation(); ev.preventDefault();
      }
      if (fn === 'fontname') rtExec(ed, 'fontName', t.value);
      else if (fn === 'fontsize') rtFontSize(ed, t.value);
      else if (fn === 'lineheight') rtLineHeight(ed, t.value);
    });
    /* ---- 同步 textarea + 统计 ---- */
    bindTableDbl(ed);
    ed.addEventListener('mouseup', function () { rtSaveRange(ed); });
    ed.addEventListener('keyup', function () { rtSaveRange(ed); });
    function sync() { if (ta) ta.value = ed.innerHTML; }
    ed.addEventListener('input', sync);
    ed.addEventListener('blur', sync);
    sync();
    function updStat() {
      var st = bar.querySelector('.rt-stat');
      if (!st) return;
      var text = (ed.innerText || '');
      var words = text.trim().split(/\s+/).filter(Boolean).length;
      st.textContent = words + ' 词 · ' + text.length + ' 字';
    }
    ed.addEventListener('input', updStat);
    updStat();
    /* ---- TOC ---- */
    function rtToggleToc(bx) {
      var toc = bx.querySelector('.rt-toc');
      if (toc) { toc.remove(); return; }
      var hs = ed.querySelectorAll('h1,h2,h3,h4,h5,h6');
      if (!hs.length) return;
      var t = document.createElement('div');
      t.className = 'rt-toc';
      hs.forEach(function (h, i) {
        var lv = parseInt(h.tagName.slice(1), 10);
        if (!h.id) h.id = 'rt-toc-' + i;
        var a = document.createElement('a');
        a.className = 'rt-toc-lv' + lv;
        a.textContent = h.textContent.trim().slice(0, 24);
        a.href = 'javascript:void(0)';
        a.onclick = function () { h.scrollIntoView({ behavior: 'smooth', block: 'start' }); };
        t.appendChild(a);
      });
      bar.parentElement.appendChild(t);
    }
    /* ---- 替换表格（选中旧表格 → insertHTML 新表格） ---- */
    function rtReplaceTable(ed2, oldTable, newHtml) {
      try {
        var range = document.createRange();
        range.selectNode(oldTable);
        var sel = win.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        document.execCommand('insertHTML', false, newHtml + '<p><br></p>');
      } catch (e) {
        var div = document.createElement('div');
        div.innerHTML = newHtml;
        var nt = div.firstChild;
        if (nt && oldTable.parentNode) oldTable.parentNode.replaceChild(nt, oldTable);
      }
      ed2.dispatchEvent(new Event('input'));
    }
    /* ---- 双击表格 → 弹出表格设计器（老路 2026-08-25） ---- */
    function bindTableDbl(ed2) {
      ed2.addEventListener('dblclick', function (ev) {
        if (!win.openTableDesigner) return;
        var t = ev.target && ev.target.closest ? ev.target.closest('table') : null;
        if (!t || !ed2.contains(t)) return;
        ev.preventDefault();
        ev.stopPropagation();
        var oldHtml = t.outerHTML;
        win.openTableDesigner(function (newHtml) {
          if (t.parentNode) rtReplaceTable(ed2, t, newHtml);
        }, oldHtml);
      });
    }
    /* ---- 表格设计器（复用 md 全功能：拖拽列宽/插行列/合并/对齐/样式/AI） ---- */
    function rtTable(ed2) {
      if (!win.openTableDesigner) { rtInsertHtml(ed2, '<table border="1"><tr><td>内容</td><td>内容</td></tr><tr><td>内容</td><td>内容</td></tr></table><p><br></p>'); return; }
      win.openTableDesigner(function (html) { rtInsertHtml(ed2, html + '<p><br></p>'); });
    }
    /* ---- 图片：上传 / URL 双模式 ---- */
    function rtImage(ed2) {
      var ov = document.createElement('div');
      ov.className = 'mde-overlay';
      ov.innerHTML = '<div class="mde-modal"><h3>🖼 插入图片</h3>'
        + '<div style="margin-bottom:10px"><button type="button" id="rt-img-upload" class="mde-btn-ok">📤 上传图片</button> <span style="font-size:11px;color:#999">或输入 URL：</span></div>'
        + '<input id="rt-img-url" type="text" placeholder="https://… 或 /uploads/…" style="width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid #e0e0dc;border-radius:8px;font-size:13px;margin-bottom:10px">'
        + '<div id="rt-img-msg" style="font-size:11px;color:#b8860b;margin-bottom:8px"></div>'
        + '<div class="mde-modal-foot"><button type="button" id="rt-img-ok" class="mde-btn-ok">插入</button><button type="button" class="mde-tbl-btn" onclick="mdOverlayClose(this)">取消</button></div></div>';
      document.body.appendChild(ov);
      function closeOv() { if (ov.parentNode) ov.parentNode.removeChild(ov); }
      ov.addEventListener('click', function (e2) { if (e2.target === ov) closeOv(); });
      var fileInput = null;
      document.getElementById('rt-img-upload').addEventListener('click', function () {
        if (!fileInput) {
          fileInput = document.createElement('input');
          fileInput.type = 'file';
          fileInput.accept = 'image/*';
          fileInput.style.display = 'none';
          fileInput.onchange = function () {
            var f = fileInput.files && fileInput.files[0];
            if (!f) return;
            var msg = document.getElementById('rt-img-msg');
            msg.textContent = '⏳ 上传中…';
            var fd = new FormData();
            fd.append('file', f);
            fetch('/api/upload/image', { method: 'POST', body: fd })
              .then(function (r3) { return r3.json(); }).then(function (j) {
                if (!j.ok) { msg.textContent = '❌ ' + (j.error || '上传失败'); return; }
                msg.textContent = '✅ 已上传：' + j.url;
                document.getElementById('rt-img-url').value = j.url;
              }).catch(function () { msg.textContent = '❌ 网络错误'; });
          };
          document.body.appendChild(fileInput);
        }
        fileInput.value = '';
        fileInput.click();
      });
      document.getElementById('rt-img-ok').addEventListener('click', function () {
        var u = document.getElementById('rt-img-url').value.trim();
        if (!u) { document.getElementById('rt-img-msg').textContent = '请上传图片或输入 URL'; return; }
        rtInsertHtml(ed2, '<p><img src="' + u + '" style="max-width:100%" alt="图片"></p>');
        closeOv();
      });
    }
    /* ---- 表情面板 ---- */
    function rtEmoji(ed2) {
      var old = box.querySelector('.rt-emoji');
      if (old) { old.remove(); return; }
      var p = document.createElement('div');
      p.className = 'rt-emoji';
      EMOJI_SET.forEach(function (e2) {
        var b = document.createElement('button');
        b.type = 'button';
        b.textContent = e2;
        b.onclick = function () { rtInsertHtml(ed2, e2); p.remove(); };
        p.appendChild(b);
      });
      bar.parentElement.appendChild(p);
    }
    /* ---- 浮动格式条 ---- */
    var floatBar = document.createElement('div');
    floatBar.className = 'rt-float';
    floatBar.innerHTML = '<button type="button" data-fn="bold"><b>B</b></button><button type="button" data-fn="italic"><i>I</i></button><button type="button" data-fn="underline"><u>U</u></button><button type="button" data-fn="strike"><s>S</s></button><button type="button" data-fn="code">&lt;/&gt;</button><button type="button" data-fn="foreColor" title="文字颜色">A色</button><button type="button" data-fn="link" title="链接">🔗</button><button type="button" data-fn="removeFormat" title="清除格式">🧹</button>';
    document.body.appendChild(floatBar);
    function hideFloat() { floatBar.style.display = 'none'; }
    ed.addEventListener('mouseup', function () {
      setTimeout(function () {
        var sel = win.getSelection();
        if (!sel || sel.isCollapsed || !ed.contains(sel.anchorNode)) { hideFloat(); return; }
        var rect = sel.getRangeAt(0).getBoundingClientRect();
        floatBar.style.display = 'flex';
        floatBar.style.left = Math.max(8, rect.left + rect.width / 2 - 130) + 'px';
        floatBar.style.top = Math.max(4, rect.top - 42) + 'px';
      }, 50);
    });
    ed.addEventListener('keyup', function () { setTimeout(function () { var sel = win.getSelection(); if (!sel || sel.isCollapsed) hideFloat(); }, 100); });
    document.addEventListener('mousedown', function (ev) { if (!floatBar.contains(ev.target)) hideFloat(); });
    floatBar.addEventListener('click', function (ev) {
      var b = ev.target.closest ? ev.target.closest('button') : null;
      if (!b) return;
      var fn = b.getAttribute('data-fn');
      if (fn === 'bold') rtWrap(ed, 'b');
      else if (fn === 'italic') rtWrap(ed, 'i');
      else if (fn === 'underline') rtWrap(ed, 'u');
      else if (fn === 'strike') rtWrap(ed, 's');
      else if (fn === 'code') rtInlineCode(ed);
      else if (fn === 'foreColor') { var c = prompt('输入文字颜色（如 #cc0000 或 red）：', '#cc0000'); if (c) rtColor(ed, c, false); }
      else if (fn === 'link') { var u = prompt('链接地址：', 'https://'); if (u) rtExec(ed, 'createLink', u); }
      else if (fn === 'removeFormat') rtExec(ed, 'removeFormat');
      hideFloat();
    });
  }
  function rtAuto() {
    document.querySelectorAll('.rt-box').forEach(rtMount);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', rtAuto);
  else rtAuto();
  if (win.MutationObserver) {
    var mo = new MutationObserver(function () { rtAuto(); });
    mo.observe(document.body, { childList: true, subtree: true });
  }
  win.rtAuto = rtAuto;
})(window);