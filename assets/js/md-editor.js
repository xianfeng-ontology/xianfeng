/* ============================================================
 * md-editor.js v3 · 原生 Markdown 编辑器（智味 2026-08-25）
 * 借鉴 bytemd / markdown.com.cn / mdput.com / mini-markdown-editor · 零 npm 依赖
 * v3 补齐：任务列表 / 代码语法高亮 / KaTeX 公式 / Mermaid 图表 /
 *          下划线 / 高亮== / 上标 / 下标 / 脚注 / emoji 短代码 /
 *          details 折叠 / GitHub 提示块 / 快捷键体系 / 撤销重做 /
 *          localStorage 草稿 / 保存 / 全屏 / emoji 面板 / TOC 目录 /
 *          导出(HTML/MD/打印) / 亮暗主题 / 帮助速查
 * ============================================================ */
(function (win) {
  if (win.mdEditorV3) return;
  win.mdEditorV3 = true;

  function mdEscape(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }

  /* ---------- emoji 短代码表（常用 120 个） ---------- */
  var EMOJI = {
    smile: '😄', smiley: '😃', laughing: '😆', joy: '😂', grin: '😁',
    wink: '😉', blush: '😊', heart_eyes: '😍', kissing: '😘', sunglasses: '😎',
    thinking: '🤔', confused: '😕', neutral_face: '😐', cry: '😢', sob: '😭',
    angry: '😠', rage: '😡', star_struck: '🤩', partying: '🥳', santa: '🎅',
    clown: '🤡', robot: '🤖', alien: '👽', ghost: '👻', skull: '💀',
    heart: '❤️', broken_heart: '💔', fire: '🔥', sparkles: '✨', star: '⭐',
    rainbow: '🌈', sun: '☀️', moon: '🌙', cloud: '☁️', snow: '❄️', zap: '⚡',
    gift: '🎁', rocket: '🚀', airplane: '✈️', car: '🚗', bus: '🚌', train: '🚆',
    check: '✅', x: '❌', warning: '⚠️', info: 'ℹ️', question: '❓', exclamation: '❗',
    thumbsup: '👍', thumbsdown: '👎', ok_hand: '👌', wave: '👋', clap: '👏',
    pray: '🙏', muscle: '💪', point_up: '☝️', fist: '✊', hand: '✋',
    eyes: '👀', ear: '👂', brain: '🧠', tongue: '👅', lips: '👄',
    one: '1️⃣', two: '2️⃣', three: '3️⃣', four: '4️⃣', five: '5️⃣',
    six: '6️⃣', seven: '7️⃣', eight: '8️⃣', nine: '9️⃣', ten: '🔟',
    apple: '🍎', banana: '🍌', grapes: '🍇', watermelon: '🍉', pizza: '🍕',
    burger: '🍔', fries: '🍟', cake: '🎂', coffee: '☕', tea: '🍵',
    beer: '🍺', wine: '🍷', sushi: '🍣', ramen: '🍜', icecream: '🍦',
    candy: '🍬', cookie: '🍪', dog: '🐶', cat: '🐱', mouse: '🐭',
    rabbit: '🐰', fox: '🦊', bear: '🐻', panda: '🐼', tiger: '🐯',
    lion: '🦁', cow: '🐮', pig: '🐷', frog: '🐸', monkey: '🐵',
    chicken: '🐔', penguin: '🐧', bird: '🐦', fish: '🐟', dolphin: '🐬',
    whale: '🐳', bug: '🐛', butterfly: '🦋', turtle: '🐢', octopus: '🐙',
    bee: '🐝', ant: '🐜', flag: '🚩', cn: '🇨🇳', us: '🇺🇸',
    jp: '🇯🇵', gb: '🇬🇧', de: '🇩🇪', fr: '🇫🇷', ru: '🇷🇺',
    kr: '🇰🇷', es: '🇪🇸', it: '🇮🇹', up: '⬆️', down: '⬇️',
    left: '⬅️', right: '➡️', clock: '🕐', calendar: '📅', book: '📖',
    pen: '✏️', bulb: '💡', lock: '🔒', key: '🔑', bell: '🔔',
    email: '✉️', phone: '📞', money: '💰', chart: '📊', magnifier: '🔍'
  };

  /* ---------- 代码语法高亮（自研轻量） ---------- */
  var HL_KW = {
    js: 'var let const function return if else for while do switch case break continue new class extends super this typeof instanceof null undefined true false async await try catch throw finally import export default from yield static get set of in delete void',
    ts: 'var let const function return if else for while do switch case break continue new class extends super this typeof instanceof null undefined true false async await try catch throw finally import export default from interface type enum namespace declare readonly public private protected abstract implements keyof never any unknown',
    php: 'echo print function class public private protected static if else elseif foreach as while do return new this isset empty array true false null require include require_once include_once namespace use extends implements interface global',
    py: 'def class return if elif else for while in not and or is None True False import from as with try except finally raise lambda yield pass break continue global nonlocal del assert async await',
    sql: 'select from where insert into values update set delete create table alter drop index join left right inner outer on group by order having limit offset union all as distinct and or not null primary key foreign references default unique constraint begin commit rollback',
    json: 'true false null',
    html: 'div span p a img ul ol li table tr td th h1 h2 h3 h4 h5 h6 form input button section article header footer nav main aside br hr code pre blockquote title head body meta link script style',
    css: 'color background border margin padding font size weight display position top left right bottom width height flex grid content align justify overflow opacity transition animation transform box-shadow text-align line-height cursor z-index',
    bash: 'if then else fi for do done while case esac function echo export set unset local read exit return',
    sh: 'if then else fi for do done while case esac function echo export set unset local read exit return',
    java: 'public private protected class interface extends implements static final void int long double float boolean char byte short new return if else for while do switch case break continue try catch finally throw throws this super null true false package import',
    c: 'int char float double void long short unsigned signed struct union enum typedef const static extern return if else for while do switch case break continue goto sizeof',
    cpp: 'int char float double void long short unsigned signed struct union enum typedef const static extern return if else for while do switch case break continue goto sizeof class public private protected virtual template typename namespace using',
    go: 'package import func var const type struct interface map chan return if else for range switch case break continue defer go select nil true false',
    rust: 'fn let mut pub struct enum impl trait use mod match if else for while loop return break continue unsafe async await dyn static const true false',
    yaml: 'true false null yes no on off',
    yml: 'true false null yes no on off',
    ini: 'true false null',
    diff: 'diff index --- +++ @@'
  };
  var HL_HASH = { py: 1, python: 1, bash: 1, sh: 1, yaml: 1, yml: 1, ini: 1 };
  function normLang(l) {
    l = String(l || '').toLowerCase().trim();
    var m = { javascript: 'js', typescript: 'ts', python: 'py', shell: 'sh', yaml: 'yml', csharp: 'c', 'c#': 'c', 'c++': 'cpp' };
    return m[l] || l;
  }
  function mdHighlight(code, lang) {
    var L = normLang(lang);
    var kw = (HL_KW[L] || '').split(' ').filter(Boolean);
    var kwMap = {};
    kw.forEach(function (k) { kwMap[k] = 1; });
    var hashC = !!HL_HASH[L];
    var re = /("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|`(?:\\.|[^`\\])*`|\/\/[^\x0a]*|\/\*[\s\S]*?\*\/|#[^\x0a]*|\b\d+(?:\.\d+)?\b|\b[A-Za-z_$][\w$]*\b)/g;
    return code.replace(re, function (m) {
      var c = m.charAt(0);
      if (c === '"' || c === "'" || c === '`') return '<span class="md-hl-s">' + m + '</span>';
      if (c === '/') return '<span class="md-hl-c">' + m + '</span>';
      if (c === '#') { if (hashC) return '<span class="md-hl-c">' + m + '</span>'; return m; }
      if (/^\d/.test(m)) return '<span class="md-hl-n">' + m + '</span>';
      if (kwMap[m]) return '<span class="md-hl-k">' + m + '</span>';
      return m;
    });
  }

  /* ---------- 第三方库懒加载（CDN，失败自动降级） ---------- */
  var KATEX_JS = 'https://cdn.jsdelivr.net/npm/katex@0.16.11/dist/katex.min.js';
  var KATEX_CSS = 'https://cdn.jsdelivr.net/npm/katex@0.16.11/dist/katex.min.css';
  var MERMAID_JS = 'https://cdn.jsdelivr.net/npm/mermaid@10.9.1/dist/mermaid.min.js';
  var libLoading = {};
  function ensureLib(key, urls, check, cb) {
    if (check()) { if (cb) cb(); return; }
    if (libLoading[key]) { libLoading[key].push(cb); return; }
    libLoading[key] = [];
    if (cb) libLoading[key].push(cb);
    (function next() {
      if (!urls.length) { var q = libLoading[key]; delete libLoading[key]; q.forEach(function (f) { try { if (f) f(); } catch (e) {} }); return; }
      var u = urls.shift();
      var el = /\.css(\?|$)/.test(u) ? document.createElement('link') : document.createElement('script');
      if (el.tagName === 'LINK') { el.rel = 'stylesheet'; el.href = u; }
      else { el.src = u; }
      el.onload = el.onerror = function () { next(); };
      document.head.appendChild(el);
    })();
  }
  function ensureKaTeX(cb) { ensureLib('katex', [KATEX_JS, KATEX_CSS], function () { return !!win.katex; }, cb); }
  function ensureMermaid(cb) { ensureLib('mermaid', [MERMAID_JS], function () { return !!win.mermaid; }, cb); }

  /* ---------- 异步增强渲染（KaTeX / Mermaid） ---------- */
  var mermaidSeq = 0;
  function mdEnhance(scope) {
    scope = scope || document;
    var blocks = scope.querySelectorAll('.md-katex-block');
    if (blocks.length) ensureKaTeX(function () {
      if (!win.katex) return;
      blocks.forEach(function (el) {
        if (el.getAttribute('data-done')) return;
        var k = el.getAttribute('data-k');
        if (!k) return;
        try { if (!el.isConnected) return; el.innerHTML = win.katex.renderToString(k, { displayMode: true, throwOnError: false }); el.setAttribute('data-done', '1'); }
        catch (e) { if (el.isConnected) el.classList.add('md-katex-fail'); }
      });
    });
    var inl = scope.querySelectorAll('.md-katex-inline');
    if (inl.length) ensureKaTeX(function () {
      if (!win.katex) return;
      inl.forEach(function (el) {
        if (el.getAttribute('data-done')) return;
        var k = el.getAttribute('data-k');
        if (!k) return;
        try { if (!el.isConnected) return; el.innerHTML = win.katex.renderToString(k, { displayMode: false, throwOnError: false }); el.setAttribute('data-done', '1'); }
        catch (e) { if (el.isConnected) el.classList.add('md-katex-fail'); }
      });
    });
    var mms = scope.querySelectorAll('.md-mermaid');
    if (mms.length) ensureMermaid(function () {
      if (!win.mermaid) { mms.forEach(function (el) { el.classList.add('md-mermaid-fail'); }); return; }
      mms.forEach(function (el) {
        if (el.getAttribute('data-done')) return;
        if (!el.isConnected) return;
        var code = el.getAttribute('data-code');
        if (!code) return;
        try {
          win.mermaid.render('mm-' + (++mermaidSeq), code).then(function (res) {
            if (!res || !res.svg) { if (el.isConnected) el.classList.add('md-mermaid-fail'); return; }
            if (!el.isConnected) return;
            el.innerHTML = '<div class="md-mermaid-svg">' + res.svg + '</div>'
              + '<div class="md-mermaid-acts"><button type="button" class="md-mermaid-act" data-act="zoom">⤢ 放大</button>'
              + '<button type="button" class="md-mermaid-act" data-act="copy">📋 复制</button>'
              + '<button type="button" class="md-mermaid-act" data-act="dl">⬇ 下载</button></div>';
            el.setAttribute('data-done', '1');
            bindMermaidActs(el);
          }).catch(function () { el.classList.add('md-mermaid-fail'); });
        } catch (e) { el.classList.add('md-mermaid-fail'); }
      });
    });
  }

  /* ---------- Mermaid 操作按钮（放大/复制/下载） ---------- */
  function bindMermaidActs(el) {
    el.querySelectorAll('.md-mermaid-act').forEach(function (b2) {
      b2.onclick = function (ev) {
        ev.stopPropagation();
        var act = b2.getAttribute('data-act');
        if (act === 'copy') {
          var code = el.getAttribute('data-code') || '';
          navigator.clipboard.writeText(code).then(function () { b2.textContent = '✅'; setTimeout(function () { b2.textContent = '📋 复制'; }, 1500); });
        } else if (act === 'dl') {
          var svg = el.querySelector('svg');
          if (svg) {
            var xml = new XMLSerializer().serializeToString(svg);
            var blob = new Blob([xml], { type: 'image/svg+xml' });
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = 'mermaid-' + Date.now() + '.svg';
            a.click();
            setTimeout(function () { URL.revokeObjectURL(a.href); }, 3000);
          }
        } else if (act === 'zoom') {
          openModal('<div class="mde-modal mde-modal-lg"><h3>📊 Mermaid 图表</h3><div class="mde-zoom-body">' + el.innerHTML + '</div><div class="mde-modal-foot"><button type="button" class="mde-btn-ok">关闭</button></div></div>', null);
        }
      };
    });
  }

  /* ---------- 标准色板 + 拾色器（2026-08-25 老路：参考 CSS 标准色，可选标准色也可拾色） ---------- */
  var MD_STD_COLORS = [
    ['#000000','黑'],['#FFFFFF','白'],['#808080','灰'],['#C0C0C0','银'],['#696969','暗灰'],['#DCDCDC','亮灰'],
    ['#FF0000','红'],['#DC143C','绯红'],['#B22222','火砖'],['#CD5C5C','印度红'],['#FF6347','番茄'],['#FF7F50','珊瑚'],
    ['#FFA500','橙'],['#FF8C00','深橙'],['#FFD700','金'],['#FFFF00','黄'],['#F0E68C','卡其'],
    ['#008000','绿'],['#00FF00','酸橙'],['#32CD32','亮绿'],['#2E8B57','海绿'],['#228B22','森林绿'],['#006400','深绿'],['#808000','橄榄'],
    ['#00FFFF','青'],['#008080','水鸭'],['#008B8B','暗青'],
    ['#0000FF','蓝'],['#000080','藏青'],['#4169E1','皇家蓝'],['#1E90FF','道奇蓝'],['#4682B4','钢蓝'],['#6495ED','矢车菊'],
    ['#800080','紫'],['#FF00FF','品红'],['#EE82EE','紫罗兰'],['#DA70D6','兰花'],['#8B008B','暗紫'],
    ['#A52A2A','棕'],['#A0522D','赭'],['#8B4513','鞍棕'],['#D2691E','巧克力'],['#CD853F','秘鲁'],['#F4A460','沙棕']
  ];
  function mdColorPicker(anchor, onPick, def) {
    var old = document.querySelector('.md-color-picker');
    if (old) old.remove();
    var panel = document.createElement('div');
    panel.className = 'md-color-picker';
    var grid = '<div class="md-color-picker-grid">';
    MD_STD_COLORS.forEach(function (c) {
      grid += '<button type="button" class="md-cp-cell" style="background:' + c[0] + '" data-c="' + c[0] + '" title="' + c[1] + ' ' + c[0] + '"></button>';
    });
    grid += '</div>';
    panel.innerHTML = '<div class="md-color-picker-title">🎨 标准色 <span style="font-weight:400;color:#999">（点击选择，或下方自定义拾色）</span></div>'
      + grid
      + '<div class="md-color-picker-custom"><span>自定义：</span><input type="color" value="' + (def || '#1a1a1a') + '"><span class="md-cp-current" style="background:' + (def || '#1a1a1a') + '"></span></div>';
    document.body.appendChild(panel);
    var r = anchor.getBoundingClientRect();
    panel.style.position = 'fixed';
    panel.style.left = Math.max(4, Math.min(r.left, win.innerWidth - 280)) + 'px';
    panel.style.top = Math.max(4, r.bottom + 4) + 'px';
    function pick(c) { if (onPick) onPick(c); panel.remove(); }
    panel.querySelectorAll('.md-cp-cell').forEach(function (b) {
      b.addEventListener('click', function () { pick(b.getAttribute('data-c')); });
    });
    var inp = panel.querySelector('input[type=color]');
    inp.addEventListener('input', function () {
      var cur = panel.querySelector('.md-cp-current');
      if (cur) cur.style.background = inp.value;
    });
    inp.addEventListener('change', function () { pick(inp.value); });
    function closePicker(e) { if (!panel.contains(e.target)) { panel.remove(); document.removeEventListener('mousedown', closePicker); } }
    setTimeout(function () { document.addEventListener('mousedown', closePicker); }, 10);
  }

  /* ---------- 弹层关闭辅助 ---------- */
  function mdOverlayClose(btn) {
    var ov = btn ? btn.closest('.mde-overlay') : null;
    if (ov && ov.parentNode) ov.parentNode.removeChild(ov);
  }
  win.mdOverlayClose = mdOverlayClose;
  /* ---------- 弹层（模块级，供编辑器与 mermaid 共用） ---------- */
  function openModal(inner, onOk) {
    var ov = document.createElement('div');
    ov.className = 'mde-overlay';
    ov.innerHTML = inner;
    document.body.appendChild(ov);
    function close() { if (ov.parentNode) ov.parentNode.removeChild(ov); }
    ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
    var ok = ov.querySelector('.mde-btn-ok');
    if (ok) ok.addEventListener('click', function () {
      var vals = {};
      ov.querySelectorAll('input, textarea').forEach(function (i, idx) { vals['i' + idx] = i.value; });
      close();
      if (onOk) onOk(vals);
    });
    var inp = ov.querySelector('input');
    if (inp) setTimeout(function () { inp.focus(); }, 60);
    return ov;
  }

  /* ---------- 表格设计器（B 档 2026-08-25：可视化复杂表格——合并/拆分/对齐/列宽/AI 生成） ---------- */
  function openTableDesigner(onInsert, initSrc) {
    var ov = openModal('<div class="mde-modal mde-modal-lg mde-tbl-modal">'
      + '<h3>📊 表格设计器（合并单元格 / 列宽 / 嵌套 / AI 生成）</h3>'
      + '<div class="mde-tbl-head">'
      + '<label>行 <input type="number" id="td-rows" min="1" max="30" value="4"></label>'
      + '<label>列 <input type="number" id="td-cols" min="1" max="20" value="4"></label>'
      + '<button type="button" id="td-gen" class="mde-tbl-btn">生成</button>'
      + '<label class="mde-tbl-chk"><input type="checkbox" id="td-th" checked> 首行表头</label>'
      + '<span class="mde-tbl-sep"></span>'
      + '<button type="button" id="td-merge" class="mde-tbl-btn">🧩 合并选中</button>'
      + '<button type="button" id="td-split" class="mde-tbl-btn">✂ 拆分</button>'
      + '<span class="mde-tbl-sep"></span>'
      + '<button type="button" id="td-insrow-a" class="mde-tbl-btn" title="在选中行上方插入行">⬆ 插行</button>'
      + '<button type="button" id="td-insrow-b" class="mde-tbl-btn" title="在选中行下方插入行">⬇ 插行</button>'
      + '<button type="button" id="td-inscol-l" class="mde-tbl-btn" title="在选中列左侧插入列">⬅ 插列</button>'
      + '<button type="button" id="td-inscol-r" class="mde-tbl-btn" title="在选中列右侧插入列">➡ 插列</button>'
      + '<span class="mde-tbl-sep"></span>'
      + '<select id="td-align" class="mde-tbl-align"><option value="">对齐</option><option value="left">左对齐</option><option value="center">居中</option><option value="right">右对齐</option></select>'
      + '<span class="mde-tbl-sep"></span>'
      + '<button type="button" id="td-ai" class="mde-tbl-btn">🤖 AI 生成</button>'
      + '</div>'
      + '<div class="mde-tbl-style">'
      + '<span class="mde-tbl-style-tip">样式（应用到选中单元格）：</span>'
      + '<span class="md-cp-trigger" data-fn="color" title="字体颜色（标准色/拾色）" id="td-color-trigger"><b class="rt-c-a">A</b><i class="md-cp-dot" id="td-color-dot" style="background:#1a1a1a"></i></span>'
      + '<span class="md-cp-trigger" data-fn="bg" title="背景色（标准色/拾色）" id="td-bg-trigger"><span class="rt-c-bg">背景</span><i class="md-cp-dot" id="td-bg-dot" style="background:#ffffff"></i></span>'
      + '<select id="td-size" class="mde-tbl-align"><option value="">字号</option><option value="12px">12</option><option value="13px">13</option><option value="14px">14</option><option value="16px">16</option><option value="18px">18</option><option value="20px">20</option><option value="24px">24</option></select>'
      + '<button type="button" id="td-bold" class="mde-tbl-btn mde-fmt-btn" title="加粗"><b>B</b></button>'
      + '<button type="button" id="td-italic" class="mde-tbl-btn mde-fmt-btn" title="斜体"><i>I</i></button>'
      + '<button type="button" id="td-ul" class="mde-tbl-btn mde-fmt-btn" title="下划线"><u>U</u></button>'
      + '<button type="button" id="td-clear" class="mde-tbl-btn" title="清除选中单元格样式">🧹 清除样式</button>'
      + '<span class="mde-tbl-sep"></span>'
      + '<select id="td-border-w" class="mde-tbl-align" title="表格边框粗细"><option value="">边框</option><option value="0px">无</option><option value="1px">1px</option><option value="2px">2px</option><option value="3px">3px</option></select>'
      + '<span class="md-cp-trigger" data-fn="border-c" title="边框颜色（标准色/拾色）" id="td-border-c-trigger"><span style="font-size:12px;color:#555">▨</span><i class="md-cp-dot" id="td-border-c-dot" style="background:#999999"></i></span>'
      + '</div>'
      + '<div class="mde-tbl-tip">操作：<b>双击</b>编辑内容 · <b>拖动框选</b>→合并 · 选中后设<b>样式/对齐</b> · 下方<b>列宽</b>输入框定义每列宽度（如 25% 或 80px）</div>'
      + '<div class="mde-tbl-colw" id="td-colw"></div>'
      + '<div class="mde-tbl-grid"></div>'
      + '<div class="mde-tbl-ai" style="display:none">'
      + '<textarea id="td-ai-input" placeholder="描述表格需求，如：4行5列试验数据表，首行合并为总标题，第2列宽30%，第3列单元格内换行…"></textarea>'
      + '<div class="mde-tbl-ai-acts"><button type="button" id="td-ai-go" class="mde-tbl-btn">✨ 生成表格</button><span id="td-ai-status" class="mde-tbl-status"></span></div>'
      + '<div class="mde-tbl-ai-result"></div>'
      + '</div>'
      + '<div class="mde-tbl-preview"><div class="mde-tbl-preview-title">📋 表格预览（插入后的效果）</div><div class="mde-tbl-preview-body"></div></div>'
      + '<div class="mde-modal-foot"><button type="button" id="td-insert" class="mde-btn-ok">✅ 插入表格</button><button type="button" id="td-cancel" class="mde-tbl-btn">取消</button></div>'
      + '</div>', null);

    var root = ov.querySelector('.mde-tbl-modal');
    /* 取消/关闭先绑定：任何初始化异常下也能关闭 */
    var tdCancelBtn = root.querySelector('#td-cancel');
    if (tdCancelBtn) tdCancelBtn.addEventListener('click', function () { if (ov.parentNode) ov.parentNode.removeChild(ov); });
    var rowsInp = root.querySelector('#td-rows'), colsInp = root.querySelector('#td-cols');
    var genBtn = root.querySelector('#td-gen'), thChk = root.querySelector('#td-th');
    var mergeBtn = root.querySelector('#td-merge'), splitBtn = root.querySelector('#td-split');
    var insRowA = root.querySelector('#td-insrow-a'), insRowB = root.querySelector('#td-insrow-b');
    var insColL = root.querySelector('#td-inscol-l'), insColR = root.querySelector('#td-inscol-r');
    var alignSel = root.querySelector('#td-align');
    var gridEl = root.querySelector('.mde-tbl-grid');
    var colwEl = root.querySelector('#td-colw');
    var colorTrig = root.querySelector('#td-color-trigger'), colorDot = root.querySelector('#td-color-dot');
    var bgTrig = root.querySelector('#td-bg-trigger'), bgDot = root.querySelector('#td-bg-dot');
    var colorInp = root.querySelector('#td-color'), bgInp = root.querySelector('#td-bg');
    var sizeSel = root.querySelector('#td-size');
    var boldBtn = root.querySelector('#td-bold'), italicBtn = root.querySelector('#td-italic'), ulBtn = root.querySelector('#td-ul');
    var clearBtn = root.querySelector('#td-clear');
    var borderWSel = root.querySelector('#td-border-w'), borderCInp = root.querySelector('#td-border-c');
    var prevEl = root.querySelector('.mde-tbl-preview-body');
    var insertBtn = root.querySelector('#td-insert');
    var aiBtn = root.querySelector('#td-ai'), aiPanel = root.querySelector('.mde-tbl-ai');
    var aiInput = root.querySelector('#td-ai-input'), aiGo = root.querySelector('#td-ai-go');
    var aiStatus = root.querySelector('#td-ai-status'), aiResult = root.querySelector('.mde-tbl-ai-result');

    var st = { rows: 4, cols: 4, grid: [], selStart: null, selEnd: null, aiHtml: '', colWidths: [], border: { width: '1px', color: '#ddd' } };
    function emptyStyle() { return { align: '', bg: '', color: '', size: '', bold: false, italic: false, ul: false }; }
    init();

    function init() {
      if (initSrc && initSrc.trim()) { loadTable(initSrc); }
      else { buildGrid(st.rows, st.cols); }
    }
    /* 从 HTML/Markdown 表格加载到 grid（双击预览表格 → 设计器） */
    function loadTable(src) {
      var g = null;
      try { g = parseTableHtml(src); } catch (e2) { g = null; }
      if (!g) { buildGrid(st.rows, st.cols); return; }
      st.rows = g.rows; st.cols = g.cols; st.grid = g.grid;
      st.colWidths = g.colWidths || [];
      st.border = g.border || { width: '1px', color: '#ddd' };
      if (borderWSel) borderWSel.value = st.border.width === '1px' ? '' : st.border.width;
      var bcDot = root.querySelector('#td-border-c-dot');
      if (bcDot) bcDot.style.background = st.border.color;
      st.selStart = null; st.selEnd = null;
      if (g.hasTh && thChk) thChk.checked = true;
      rowsInp.value = st.rows; colsInp.value = st.cols;
      renderGrid();
    }
    function parseStyleAttr(attr) {
      var s = { align: '', bg: '', color: '', size: '', bold: false, italic: false, ul: false };
      if (!attr) return s;
      var m;
      if ((m = attr.match(/text-align\s*:\s*([^;]+)/))) s.align = m[1].trim();
      if ((m = attr.match(/background(?:-color)?\s*:\s*([^;]+)/))) s.bg = m[1].trim();
      if ((m = attr.match(/color\s*:\s*([^;]+)/))) s.color = m[1].trim();
      if ((m = attr.match(/font-size\s*:\s*([^;]+)/))) s.size = m[1].trim();
      if (/font-weight\s*:\s*bold/i.test(attr)) s.bold = true;
      if (/font-style\s*:\s*italic/i.test(attr)) s.italic = true;
      if (/text-decoration\s*:[^;]*underline/i.test(attr)) s.ul = true;
      var bm;
      if ((bm = attr.match(/border(?:-width)?\s*:\s*([^;]+)/))) {
        var bvw = bm[1].match(/(\d+(?:\.\d+)?)px/);
        var bvc = bm[1].match(/(#[0-9a-fA-F]{3,8}|rgb\([^)]+\)|\b(?:red|blue|green|black|gray|grey|silver|white|yellow|orange|purple|brown)\b)/);
        if (bvw) s.borderW = bvw[1] + 'px';
        if (bvc) s.borderC = bvc[1];
      }
      return s;
    }
    function parseTableHtml(src) {
      var t = '';
      var mt = String(src).match(/<table[\s\S]*?<\/table>/i);
      t = mt ? mt[0] : String(src);
      var colWidths = [];
      var cg = t.match(/<colgroup[\s\S]*?<\/colgroup>/i);
      if (cg) {
        var colRe = /<col[^>]*style="([^"]*)"/gi, cm2;
        while ((cm2 = colRe.exec(cg[0])) !== null) {
          var wm = cm2[1].match(/width\s*:\s*([^;]+)/);
          colWidths.push(wm ? wm[1].trim() : '');
        }
      }
      var rows = [];
      var trRe = /<tr[\s\S]*?<\/tr>/gi, mm;
      while ((mm = trRe.exec(t)) !== null) rows.push(mm[0]);
      if (!rows.length) {
        var mdLines = String(src).split('\x0a').filter(function (l) {
          return l.trim() !== '' && l.indexOf('|') >= 0 && !/^\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/.test(l.trim());
        });
        if (!mdLines.length) return null;
        var mg = [], mc = 0;
        mdLines.forEach(function (l2, ri) {
          var cs = l2.replace(/^\|/, '').replace(/\|\s*$/, '').split('|').map(function (x) { return x.trim(); });
          if (cs.length > mc) mc = cs.length;
          mg[ri] = [];
          for (var ci = 0; ci < mc; ci++) mg[ri][ci] = { text: cs[ci] || '', colspan: 1, rowspan: 1, hidden: false, style: emptyStyle() };
        });
        return { rows: mg.length, cols: mc, grid: mg, hasTh: false };
      }
      var parsed = rows.map(function (tr) {
        var cs = [];
        var tdRe = /<t([dh])[^>]*>([\s\S]*?)<\/t\1>/gi, dm;
        while ((dm = tdRe.exec(tr)) !== null) {
          var ot = (dm[0].match(/<t[dh]([^>]*)>/) || [])[1] || '';
          var cp = parseInt((ot.match(/colspan="?(\d+)/) || [])[1] || '1', 10);
          var rp = parseInt((ot.match(/rowspan="?(\d+)/) || [])[1] || '1', 10);
          var txt = (dm[2] || '').replace(/<br\s*\/?>/gi, '\x0a').replace(/<[^>]+>/g, '').replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').trim();
          var stA = (ot.match(/style="([^"]*)"/) || [])[1] || '';
          cs.push({ text: txt, colspan: cp, rowspan: rp, th: dm[1] === 'h', style: parseStyleAttr(stA) });
        }
        return cs;
      });
      if (!parsed.length || !parsed[0].length) return null;
      var maxCols = 0;
      parsed.forEach(function (row) { var cn = 0; row.forEach(function (c) { cn += c.colspan; }); if (cn > maxCols) maxCols = cn; });
      var rows2 = parsed.length, cols2 = maxCols;
      var grid = [];
      for (var r = 0; r < rows2; r++) {
        grid[r] = [];
        for (var c = 0; c < cols2; c++) grid[r][c] = { text: '', colspan: 1, rowspan: 1, hidden: false, style: emptyStyle() };
      }
      var hasTh = false;
      for (var r2 = 0; r2 < rows2; r2++) {
        var cIdx = 0;
        parsed[r2].forEach(function (cell) {
          while (cIdx < cols2 && grid[r2][cIdx].hidden) cIdx++;
          if (cIdx >= cols2) return;
          grid[r2][cIdx].text = cell.text;
          grid[r2][cIdx].colspan = cell.colspan;
          grid[r2][cIdx].rowspan = cell.rowspan;
          grid[r2][cIdx].style = cell.style || emptyStyle();
          if (cell.th && r2 === 0) hasTh = true;
          for (var rr = r2; rr < Math.min(rows2, r2 + cell.rowspan); rr++)
            for (var cc = cIdx; cc < Math.min(cols2, cIdx + cell.colspan); cc++)
              if (!(rr === r2 && cc === cIdx)) grid[rr][cc].hidden = true;
          cIdx += cell.colspan;
        });
      }
      if (!colWidths.length) {
        var w0 = Math.floor(100 / cols2);
        for (var cw2 = 0; cw2 < cols2; cw2++) colWidths[cw2] = w0 + '%';
      }
      var bw2 = '1px', bc2 = '#ddd', foundB = false;
      for (var br3 = 0; br3 < rows2 && !foundB; br3++) {
        for (var bc3 = 0; bc3 < cols2; bc3++) {
          var cs3 = grid[br3][bc3].style;
          if (cs3 && cs3.borderW) { bw2 = cs3.borderW; bc2 = cs3.borderC || '#ddd'; foundB = true; break; }
        }
      }
      return { rows: rows2, cols: cols2, grid: grid, hasTh: hasTh, colWidths: colWidths, border: { width: bw2, color: bc2 } };
    }
    function buildGrid(rows, cols) {
      st.rows = rows; st.cols = cols; st.grid = []; st.selStart = null; st.selEnd = null;
      st.colWidths = [];
      var w = Math.floor(100 / cols);
      for (var c = 0; c < cols; c++) st.colWidths[c] = w + '%';
      for (var r = 0; r < rows; r++) {
        st.grid[r] = [];
        for (var c2 = 0; c2 < cols; c2++) st.grid[r][c2] = { text: '', colspan: 1, rowspan: 1, hidden: false, style: emptyStyle() };
      }
      renderGrid();
    }
    function cellStyleAttr(s) {
      s = s || {};
      var p = [];
      if (s.align) p.push('text-align:' + s.align);
      if (s.bg) p.push('background:' + s.bg);
      if (s.color) p.push('color:' + s.color);
      if (s.size) p.push('font-size:' + s.size);
      if (s.bold) p.push('font-weight:bold');
      if (s.italic) p.push('font-style:italic');
      if (s.ul) p.push('text-decoration:underline');
      return p.length ? ' style="' + p.join(';') + '"' : '';
    }
    function colWidthVal(c) { return st.colWidths[c] || (Math.floor(100 / st.cols) + '%'); }
    function renderGrid() {
      /* 列宽拖拽手柄条（在表格上方，每列右缘可拖） */
      var rw = '<div class="mde-tbl-resizerow">';
      for (var rc = 0; rc < st.cols; rc++) {
        rw += '<div class="mde-tbl-resize-col" data-col="' + rc + '" style="width:' + colWidthVal(rc) + '"><span class="mde-tbl-resize" data-col="' + rc + '" title="拖拽调整列宽"></span></div>';
      }
      rw += '</div>';
      gridEl.innerHTML = rw;
      var html = '<table class="mde-tbl-edit">';
      html += '<colgroup>';
      for (var c = 0; c < st.cols; c++) html += '<col style="width:' + colWidthVal(c) + '">';
      html += '</colgroup>';
      for (var r = 0; r < st.rows; r++) {
        html += '<tr>';
        var c = 0;
        while (c < st.cols) {
          var cell = st.grid[r][c];
          if (cell.hidden) { c++; continue; }
          var a = '';
          if (cell.colspan > 1) a += ' colspan="' + cell.colspan + '"';
          if (cell.rowspan > 1) a += ' rowspan="' + cell.rowspan + '"';
          var cls = (thChk.checked && r === 0) ? ' class="tbl-th"' : '';
          html += '<td' + a + cls + cellStyleAttr(cell.style) + ' data-r="' + r + '" data-c="' + c + '">' + (cell.text ? mdEscape(cell.text) : '&nbsp;') + '</td>';
          c += cell.colspan;
        }
        html += '</tr>';
      }
      html += '</table>';
      gridEl.innerHTML = gridEl.innerHTML + html;
      renderColw();
      bindGrid();
      bindResize();
      renderPreview();
    }
    /* 拖拽调整列宽（islenote 式） */
    function bindResize() {
      gridEl.querySelectorAll('.mde-tbl-resize').forEach(function (h) {
        h.addEventListener('mousedown', function (ev) {
          ev.preventDefault();
          ev.stopPropagation();
          var ci = +h.getAttribute('data-col');
          var cols = gridEl.querySelectorAll('colgroup col');
          var startX = ev.clientX;
          var startW = cols[ci] ? cols[ci].getBoundingClientRect().width : 80;
          function move(e2) {
            var nw = Math.max(40, startW + (e2.clientX - startX));
            st.colWidths[ci] = nw + 'px';
            if (cols[ci]) cols[ci].style.width = nw + 'px';
            var pc = prevEl.querySelectorAll('colgroup col');
            if (pc[ci]) pc[ci].style.width = nw + 'px';
            var inp = colwEl ? colwEl.querySelector('input[data-col="' + ci + '"]') : null;
            if (inp) inp.value = nw + 'px';
            var rc = gridEl.querySelector('.mde-tbl-resize-col[data-col="' + ci + '"]');
            if (rc) rc.style.width = nw + 'px';
          }
          function up() { document.removeEventListener('mousemove', move); document.removeEventListener('mouseup', up); }
          document.addEventListener('mousemove', move);
          document.addEventListener('mouseup', up);
        });
      });
    }
    /* 插入行/列 */
    function insertRow(before) {
      var rg = selRange();
      var at = rg ? (before ? rg.r1 : rg.r2 + 1) : st.rows;
      if (at < 0) at = 0; if (at > st.rows) at = st.rows;
      var nr = [];
      for (var c = 0; c < st.cols; c++) nr[c] = { text: '', colspan: 1, rowspan: 1, hidden: false, style: emptyStyle() };
      st.grid.splice(at, 0, nr);
      st.rows++; rowsInp.value = st.rows;
      st.selStart = { r: at, c: 0 }; st.selEnd = { r: at, c: st.cols - 1 };
      renderGrid();
    }
    function insertCol(before) {
      var rg = selRange();
      var at = rg ? (before ? rg.c1 : rg.c2 + 1) : st.cols;
      if (at < 0) at = 0; if (at > st.cols) at = st.cols;
      st.grid.forEach(function (row) { row.splice(at, 0, { text: '', colspan: 1, rowspan: 1, hidden: false, style: emptyStyle() }); });
      st.colWidths.splice(at, 0, Math.floor(100 / (st.cols + 1)) + '%');
      st.cols++; colsInp.value = st.cols;
      st.selStart = { r: 0, c: at }; st.selEnd = { r: st.rows - 1, c: at };
      renderGrid();
    }
    function renderColw() {
      if (!colwEl) return;
      var h = '<span class="mde-tbl-colw-label">列宽</span>';
      for (var c = 0; c < st.cols; c++) h += '<input data-col="' + c + '" value="' + mdEscape(st.colWidths[c] || '') + '" title="第' + (c + 1) + '列宽度（如 25% 或 80px）">';
      colwEl.innerHTML = h;
      colwEl.querySelectorAll('input').forEach(function (inp) {
        inp.addEventListener('change', function () {
          var ci = +inp.getAttribute('data-col');
          var v = inp.value.trim();
          st.colWidths[ci] = (/^\d+(\.\d+)?(%|px)$/i.test(v)) ? v : (Math.floor(100 / st.cols) + '%');
          renderGrid();
        });
      });
    }
    function bindGrid() {
      gridEl.querySelectorAll('td').forEach(function (td) {
        td.addEventListener('mousedown', function (ev) {
          ev.preventDefault();
          var r = +td.getAttribute('data-r'), c = +td.getAttribute('data-c');
          st.selStart = { r: r, c: c }; st.selEnd = { r: r, c: c };
          highlight();
          function move(e2) {
            var el = document.elementFromPoint(e2.clientX, e2.clientY);
            var t = el && el.closest ? el.closest('.mde-tbl-edit td') : null;
            if (t) { st.selEnd = { r: +t.getAttribute('data-r'), c: +t.getAttribute('data-c') }; highlight(); }
          }
          function up() { document.removeEventListener('mousemove', move); document.removeEventListener('mouseup', up); }
          document.addEventListener('mousemove', move);
          document.addEventListener('mouseup', up);
        });
        td.addEventListener('dblclick', function () {
          var r = +td.getAttribute('data-r'), c = +td.getAttribute('data-c');
          var inp = document.createElement('input');
          inp.className = 'mde-tbl-cellinput';
          inp.value = st.grid[r][c].text;
          td.innerHTML = '';
          td.appendChild(inp);
          inp.focus();
          function save() {
            if (inp._saving) return;   /* Enter→renderGrid→移除input→blur 防重入 */
            inp._saving = true;
            st.grid[r][c].text = inp.value;
            renderGrid();
          }
          inp.addEventListener('blur', save);
          inp.addEventListener('keydown', function (ev2) { if (ev2.key === 'Enter') { save(); } if (ev2.key === 'Escape') { if (inp._saving) return; inp._saving = true; renderGrid(); } });
        });
      });
    }
    function highlight() {
      var rg = selRange();
      if (!rg) return;
      gridEl.querySelectorAll('td').forEach(function (td) {
        var r = +td.getAttribute('data-r'), c = +td.getAttribute('data-c');
        td.classList.toggle('sel', r >= rg.r1 && r <= rg.r2 && c >= rg.c1 && c <= rg.c2);
      });
    }
    function selRange() {
      if (!st.selStart || !st.selEnd) return null;
      return {
        r1: Math.min(st.selStart.r, st.selEnd.r), r2: Math.max(st.selStart.r, st.selEnd.r),
        c1: Math.min(st.selStart.c, st.selEnd.c), c2: Math.max(st.selStart.c, st.selEnd.c)
      };
    }
    function mergeCells() {
      var rg = selRange();
      if (!rg || (rg.r1 === rg.r2 && rg.c1 === rg.c2)) { if (window.toast) toast('请先拖动框选要合并的区域'); return; }
      for (var r = rg.r1; r <= rg.r2; r++)
        for (var c = rg.c1; c <= rg.c2; c++)
          if (st.grid[r][c].hidden) { if (window.toast) toast('所选区域含已合并单元格，无法再次合并'); return; }
      st.grid[rg.r1][rg.c1].colspan = rg.c2 - rg.c1 + 1;
      st.grid[rg.r1][rg.c1].rowspan = rg.r2 - rg.r1 + 1;
      for (var r2 = rg.r1; r2 <= rg.r2; r2++)
        for (var c2 = rg.c1; c2 <= rg.c2; c2++)
          if (!(r2 === rg.r1 && c2 === rg.c1)) st.grid[r2][c2].hidden = true;
      st.selStart = { r: rg.r1, c: rg.c1 }; st.selEnd = { r: rg.r1, c: rg.c1 };
      renderGrid();
    }
    function splitCells() {
      var rg = selRange();
      if (!rg) return;
      var did = false;
      for (var r = rg.r1; r <= rg.r2; r++) {
        for (var c = rg.c1; c <= rg.c2; c++) {
          var cell = st.grid[r][c];
          if (cell.colspan > 1 || cell.rowspan > 1) {
            var cr = cell.rowspan, cc = cell.colspan;
            for (var r2 = r; r2 < r + cr; r2++)
              for (var c2 = c; c2 < c + cc; c2++)
                if (!(r2 === r && c2 === c)) st.grid[r2][c2].hidden = false;
            cell.colspan = 1; cell.rowspan = 1; did = true;
          }
        }
      }
      if (did) renderGrid();
    }
    function renderPreview() { prevEl.innerHTML = generateHtml(); }
    function generateHtml() {
      var html = '<table style="border-collapse:collapse;width:100%">\x0a';
      html += '<colgroup>';
      for (var c = 0; c < st.cols; c++) html += '<col style="width:' + (st.colWidths[c] || Math.floor(100 / st.cols) + '%') + '">';
      html += '</colgroup>';
      for (var r = 0; r < st.rows; r++) {
        html += '<tr>';
        var c = 0;
        while (c < st.cols) {
          var cell = st.grid[r][c];
          if (cell.hidden) { c++; continue; }
          var isTh = thChk.checked && r === 0;
          var tag = isTh ? 'th' : 'td';
          var a = '';
          if (cell.colspan > 1) a += ' colspan="' + cell.colspan + '"';
          if (cell.rowspan > 1) a += ' rowspan="' + cell.rowspan + '"';
          var st2 = 'border:' + (st.border.width || '1px') + ' solid ' + (st.border.color || '#ddd') + ';padding:6px 8px';
          var s = cell.style;
          if (s.align) st2 += ';text-align:' + s.align;
          if (s.bg) st2 += ';background:' + s.bg;
          if (s.color) st2 += ';color:' + s.color;
          if (s.size) st2 += ';font-size:' + s.size;
          if (s.bold) st2 += ';font-weight:bold';
          if (s.italic) st2 += ';font-style:italic';
          if (s.ul) st2 += ';text-decoration:underline';
          html += '<' + tag + a + ' style="' + st2 + '">' + mdEscape(cell.text) + '</' + tag + '>\x0a';
          c += cell.colspan;
        }
        html += '</tr>\x0a';
      }
      html += '</table>';
      return html;
    }
    function result() { return st.aiHtml || generateHtml(); }

    /* 事件绑定 */
    genBtn.addEventListener('click', function () {
      var rr = parseInt(rowsInp.value, 10) || 4, cc = parseInt(colsInp.value, 10) || 4;
      if (rr < 1 || rr > 30) rr = 4; if (cc < 1 || cc > 20) cc = 4;
      buildGrid(rr, cc);
    });
    thChk.addEventListener('change', renderGrid);
    mergeBtn.addEventListener('click', mergeCells);
    splitBtn.addEventListener('click', splitCells);
    insRowA.addEventListener('click', function () { insertRow(true); });
    insRowB.addEventListener('click', function () { insertRow(false); });
    insColL.addEventListener('click', function () { insertCol(true); });
    insColR.addEventListener('click', function () { insertCol(false); });
    function applyToSel(fn) {
      var rg = selRange();
      if (!rg) return;
      for (var r = rg.r1; r <= rg.r2; r++)
        for (var c = rg.c1; c <= rg.c2; c++)
          if (!st.grid[r][c].hidden) fn(st.grid[r][c]);
      renderGrid();
    }
    alignSel.addEventListener('change', function () {
      var v = alignSel.value;
      if (!v) return;
      applyToSel(function (cell) { cell.style.align = v; });
      alignSel.value = '';
    });
    colorTrig.addEventListener('click', function () {
      mdColorPicker(colorTrig, function (c) { applyToSel(function (cell) { cell.style.color = c; }); if (colorDot) colorDot.style.background = c; }, '#1a1a1a');
    });
    bgTrig.addEventListener('click', function () {
      mdColorPicker(bgTrig, function (c) { applyToSel(function (cell) { cell.style.bg = c; }); if (bgDot) bgDot.style.background = c; }, '#ffffff');
    });
    sizeSel.addEventListener('change', function () {
      var v = sizeSel.value;
      if (!v) return;
      applyToSel(function (cell) { cell.style.size = v; });
      sizeSel.value = '';
    });
    boldBtn.addEventListener('click', function () {
      applyToSel(function (cell) { cell.style.bold = !cell.style.bold; });
    });
    italicBtn.addEventListener('click', function () {
      applyToSel(function (cell) { cell.style.italic = !cell.style.italic; });
    });
    ulBtn.addEventListener('click', function () {
      applyToSel(function (cell) { cell.style.ul = !cell.style.ul; });
    });
    clearBtn.addEventListener('click', function () {
      applyToSel(function (cell) { cell.style = emptyStyle(); });
    });
    borderWSel.addEventListener('change', function () {
      var v = borderWSel.value;
      if (!v) return;
      st.border.width = v;
      borderWSel.value = '';
      renderGrid();
    });
    var bcTrig = root.querySelector('#td-border-c-trigger');
    if (bcTrig) bcTrig.addEventListener('click', function () {
      mdColorPicker(bcTrig, function (c) {
        st.border.color = c;
        var dot = root.querySelector('#td-border-c-dot');
        if (dot) dot.style.background = c;
        renderGrid();
      }, st.border.color || '#999999');
    });
    aiBtn.addEventListener('click', function () { aiPanel.style.display = aiPanel.style.display === 'block' ? 'none' : 'block'; });
    aiGo.addEventListener('click', function () {
      var demand = aiInput.value.trim();
      if (!demand) { if (window.toast) toast('请先描述表格需求'); return; }
      aiStatus.textContent = '⏳ AI 生成中…';
      fetch('/api/doc/table-generate', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ demand: demand })
      }).then(function (r2) { return r2.json(); }).then(function (j) {
        if (!j.ok) { aiStatus.textContent = '❌ ' + (j.error || '生成失败'); return; }
        aiStatus.textContent = '✅ 已生成（可修改需求重新生成）';
        st.aiHtml = j.html || '';
        aiResult.innerHTML = '<div class="mde-tbl-ai-prev">' + (j.html || '（空）') + '</div>';
      }).catch(function () { aiStatus.textContent = '❌ 网络错误'; });
    });
    insertBtn.addEventListener('click', function () {
      var html = result();
      if (html) onInsert(html);
      if (ov.parentNode) ov.parentNode.removeChild(ov);
    });
    root.querySelector('#td-cancel').addEventListener('click', function () { if (ov.parentNode) ov.parentNode.removeChild(ov); });
  }

  /* ---------- 行内渲染 ---------- */
  function inline(s) {
    s = mdEscape(s);
    // 1. 白名单 HTML 标签还原（内部系统，有限标签；iframe src 做校验）
    s = s.replace(/&lt;(\/?(?:details|summary|strong|em|b|i|u|s|mark|del|ins|br|hr|kbd|sub|sup|div|span|p|ul|ol|li|table|thead|tbody|tfoot|tr|td|th|caption|colgroup|col|video|audio|iframe)(?:\s[^<]*?)?)\s*&gt;/g, function (_, tag) { return '<' + tag + '>'; });
    s = s.replace(/<iframe([^>]*?)src=["']([^"']+)["']/g, function (_, a, src) {
      return (/^(https?:)?\/\//.test(src) || src.charAt(0) === '/') ? '<iframe' + a + 'src="' + src + '"' : '<iframe' + a + 'src="about:blank"';
    });
    // 2. 行内代码先保护
    var codeSpans = [];
    s = s.replace(/`([^`\x0a]+)`/g, function (_, c) { codeSpans.push('<code>' + c + '</code>'); return '\u0001' + (codeSpans.length - 1) + '\u0002'; });
    // 3. 行内公式 $...$
    s = s.replace(/\$([^$\x0a]+?)\$/g, function (_, f) { return '<span class="md-katex-inline" data-k="' + mdEscape(f.trim()) + '">$' + f + '$</span>'; });
    // 4. emoji 短代码
    s = s.replace(/:([A-Za-z0-9_+-]+):/g, function (_, n) { return EMOJI[n] || (':' + n + ':'); });
    // 5. 图片 / 链接
    s = s.replace(/!\[([^\]]*)\]\(([^\)]+)\)/g, '<img src="$2" alt="$1" loading="lazy">');
    s = s.replace(/\[([^\]]+)\]\(([^\)]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>');
    s = s.replace(/https?:\/\/[^\s<"'）]+/g, '<a href="$&" target="_blank" rel="noopener">$&</a>');
    // 6. 加粗 / 斜体
    s = s.replace(/\*\*(.+?)\*\*/g, '<b>$1</b>');
    s = s.replace(/(^|[^*])\*([^*\x0a]+?)\*/g, '$1<i>$2</i>');
    // 7. 删除线 / 下划线 / 高亮
    s = s.replace(/~~(.+?)~~/g, '<s>$1</s>');
    s = s.replace(/(^|[^\w-])--([^-\x0a]+?)--([^\w-]|$)/g, '$1<u>$2</u>$3');
    s = s.replace(/==([^=\x0a]+?)==/g, '<mark>$1</mark>');
    // 8. 上标 / 下标
    s = s.replace(/\^([^\^\x0a]+?)\^/g, '<sup>$1</sup>');
    s = s.replace(/~([^~\x0a]+?)~/g, '<sub>$1</sub>');
    // 9. 脚注引用
    s = s.replace(/\[\^([^\]]+)\]/g, '<sup class="md-fnref">[$1]</sup>');
    // 10. 还原行内代码
    s = s.replace(/\u0001(\d+)\u0002/g, function (_, i) { return codeSpans[+i] || ''; });
    return s;
  }

  /* ---------- 主渲染器 v3 ---------- */
  function mdRender(src) {
    if (!src) return '';
    var t = String(src).replace(/\r\n?/g, '\x0a');
    var lines = t.split('\x0a');
    var html = '', inCode = false, codeLang = '', inMermaid = false, mermaidBuf = [];
    var inTable = false, tableRows = [], listStack = [], quoteOpen = false, quoteAlert = '';
    var inFormula = false, formulaBuf = [], hCount = 0, footnotes = [], tableStartLine = 0;
    function flushTable() {
      if (tableRows.length) {
        var th = tableRows.shift();
        var h = '<table data-line="' + tableStartLine + '"><thead><tr>' + th.cells.map(function (c) { return '<th data-line="' + th.line + '">' + c + '</th>'; }).join('') + '</tr></thead><tbody>';
        tableRows.forEach(function (r) { h += '<tr>' + r.cells.map(function (c) { return '<td data-line="' + r.line + '">' + c + '</td>'; }).join('') + '</tr>'; });
        html += h + '</tbody></table>';
        tableRows = [];
      }
    }
    function flushLists() { for (var i = 0; i < listStack.length; i++) html += '</li></ul>'; listStack = []; }
    function flushQuote() {
      if (quoteOpen) {
        html += quoteAlert ? '</div>' : '</blockquote>';
        quoteOpen = false; quoteAlert = '';
      }
    }
    for (var i = 0; i < lines.length; i++) {
      var line = lines[i];
      /* --- 代码块 --- */
      if (/^```/.test(line)) {
        if (inCode) { html += '</code></pre></div>'; inCode = false; continue; }
        if (inMermaid) {
          flushTable(); flushLists(); flushQuote();
          html += '<div class="md-mermaid" data-line="' + (i + 1) + '" data-code="' + mdEscape(mermaidBuf.join('\x0a')) + '"></div>';
          inMermaid = false; continue;
        }
        flushTable(); flushLists(); flushQuote();
        codeLang = (line.slice(3).trim() || '').toLowerCase();
        if (codeLang === 'mermaid') { inMermaid = true; mermaidBuf = []; continue; }
        html += '<div class="md-code-block" data-line="' + (i + 1) + '"' + (codeLang ? ' data-lang="' + mdEscape(codeLang) + '"' : '') + '><button type="button" class="md-copy">📋 复制</button><pre><code' + (codeLang ? ' class="lang-' + mdEscape(normLang(codeLang)) + '"' : '') + '>';
        inCode = true;
        continue;
      }
      if (inCode) { html += mdHighlight(mdEscape(line), codeLang) + '\x0a'; continue; }
      if (inMermaid) { if (!/^```/.test(line)) mermaidBuf.push(line); continue; }
      /* --- 表格 --- */
      if (/^\|.*\|\s*$/.test(line)) {
        if (/^\|\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|\s*$/.test(line)) { continue; }
        var cells = line.replace(/^\|/, '').replace(/\|\s*$/, '').split('|').map(function (c) { return inline(c.trim()); });
        if (!inTable) { flushLists(); flushQuote(); inTable = true; tableStartLine = i + 1; }
        tableRows.push({ cells: cells, line: i + 1 });
        continue;
      }
      if (inTable) { flushTable(); inTable = false; }
      /* --- 公式块 --- */
      if (line.indexOf('$$') >= 0) {
        if (!inFormula && /^\$\$/.test(line) && !/\$\$$/.test(line.slice(2))) {
          flushTable(); flushLists(); flushQuote();
          inFormula = true; formulaBuf = [line.slice(2)];
          continue;
        }
        if (!inFormula) {
          var fm = line.match(/^\$\$([\s\S]*?)\$\$$/);
          if (fm) { flushTable(); flushLists(); flushQuote(); html += '<div class="md-katex-block" data-line="' + (i + 1) + '" data-k="' + mdEscape(fm[1].trim()) + '"></div>'; continue; }
        }
        if (inFormula) {
          formulaBuf.push(line.indexOf('$$') === line.length - 2 ? line.slice(0, -2) : line);
          flushTable(); flushLists(); flushQuote();
          html += '<div class="md-katex-block" data-line="' + (i + 1) + '" data-k="' + mdEscape(formulaBuf.join('\x0a').trim()) + '"></div>';
          inFormula = false;
          continue;
        }
      }
      if (inFormula) { formulaBuf.push(line); continue; }
      /* --- 空行 --- */
      if (/^\s*$/.test(line)) { flushTable(); flushLists(); flushQuote(); html += '\x0a'; continue; }
      /* --- 标题 --- */
      var hm = line.match(/^(#{1,6})\s+(.*)$/);
      if (hm) {
        flushTable(); flushLists(); flushQuote();
        var lv = hm[1].length;
        html += '<h' + lv + ' data-line="' + (i + 1) + '" id="md-toc-' + (++hCount) + '">' + inline(hm[2]) + '</h' + lv + '>';
        continue;
      }
      /* --- 分割线 --- */
      if (/^\s*(-{3,}|\*{3,}|_{3,})\s*$/.test(line)) { flushTable(); flushLists(); flushQuote(); html += '<hr data-line="' + (i + 1) + '">'; continue; }
      /* --- 引用 / 提示块 --- */
      if (/^>\s?/.test(line)) {
        var qtxt = line.replace(/^>\s?/, '');
        var am = qtxt.match(/^\[!(NOTE|TIP|IMPORTANT|WARNING|CAUTION)\]\s*$/i);
        if (am) {
          if (quoteOpen) flushQuote();
          quoteAlert = 'md-alert-' + am[1].toLowerCase();
          quoteOpen = true;
          html += '<div class="md-alert ' + quoteAlert + '" data-line="' + (i + 1) + '"><div class="md-alert-title">' + am[1].toUpperCase() + '</div>';
          continue;
        }
        if (!quoteOpen) { flushTable(); flushLists(); html += '<blockquote data-line="' + (i + 1) + '">'; quoteOpen = true; }
        html += '<p data-line="' + (i + 1) + '">' + inline(qtxt) + '</p>';
        continue;
      }
      if (quoteOpen && !/^>\s?/.test(line)) flushQuote();
      /* --- 列表（含任务） --- */
      var lm = line.match(/^\s*([-*+]|\d+\.)\s+(.*)$/);
      if (lm) {
        flushTable();
        if (quoteOpen) flushQuote();
        var content = lm[2];
        var task = content.match(/^\[([ xX])\]\s+(.*)$/);
        if (task) {
          var checked = task[1].toLowerCase() === 'x';
          if (!listStack.length) { html += '<ul class="md-task-list">'; listStack.push('ul'); }
          html += '<li class="md-task' + (checked ? ' done' : '') + '" data-line="' + (i + 1) + '"><input type="checkbox" disabled' + (checked ? ' checked' : '') + '>' + inline(task[2]) + '</li>';
        } else {
          var isOl = /^\d/.test(lm[1]);
          var want = isOl ? 'ol' : 'ul';
          if (!listStack.length) { html += '<' + want + '>'; listStack.push(want); }
          else if (listStack[listStack.length - 1] !== want) { flushLists(); html += '<' + want + '>'; listStack.push(want); }
          html += '<li data-line="' + (i + 1) + '">' + inline(content) + '</li>';
        }
        continue;
      }
      if (listStack.length) flushLists();
      /* --- 脚注定义 --- */
      var fnm = line.match(/^\[\^(.+?)\]:\s*(.*)$/);
      if (fnm) { footnotes.push({ id: fnm[1], text: inline(fnm[2]) }); continue; }
      /* --- 段落（details 折叠不包 p） --- */
      if (/^<details|^<\/details|^<summary|^<table|^<\/table|^<thead|^<tbody|^<tfoot|^<tr|^<\/tr|^<td|^<\/td|^<th|^<\/th|^<caption|^<colgroup|^<\/colgroup|^<col|^<style|^<\/style/i.test(line)) {
        flushTable(); flushLists(); flushQuote();
        if (/^<table/i.test(line)) {
          html += inline(line).replace(/^<table/, '<table data-line="' + (i + 1) + '"') + '\x0a';
        } else if (/^<tr/i.test(line)) {
          html += inline(line).replace(/^<tr/, '<tr data-line="' + (i + 1) + '"') + '\x0a';
        } else {
          html += inline(line) + '\x0a';
        }
        continue;
      }
      html += '<p data-line="' + (i + 1) + '">' + inline(line) + '</p>';
    }
    flushTable(); flushLists(); flushQuote();
    if (inCode) html += '</code></pre></div>';
    if (inMermaid) html += '<div class="md-mermaid" data-code="' + mdEscape(mermaidBuf.join('\x0a')) + '"></div>';
    /* --- 脚注区块 --- */
    var used = {};
    html = html.replace(/<sup class="md-fnref">\[([^\]]+)\]<\/sup>/g, function (_, id) { used[id] = 1; return '<sup class="md-fnref"><a href="#md-fn-' + mdEscape(id) + '">[' + id + ']</a></sup>'; });
    var fns = footnotes.filter(function (f) { return used[f.id]; });
    if (fns.length) {
      html += '<div class="md-footnotes"><hr><ol>';
      fns.forEach(function (f) { html += '<li id="md-fn-' + mdEscape(f.id) + '">' + f.text + '</li>'; });
      html += '</ol></div>';
    }
    return html;
  }

  /* ---------- 编辑器 v3 ---------- */
  function mdEditor(container, opts) {
    opts = opts || {};
    var value = opts.value || '';
    var onChange = opts.onChange || function () {};
    var mode = opts.mode || 'split';
    var renderTimer = null, persistTimer = null;
    var undoStack = [], redoStack = [], lastSnapAt = 0;
    var full = false, tocSeq = 0, tocOpen = false;
    var saveKey = opts.saveKey || ('mde-draft-' + (container.id || ('anon-' + Math.random().toString(36).slice(2, 8))));
    container.classList.add('md-editor');

    container.innerHTML = ''
      + '<div class="mde-bar">'
      + '<select class="mde-head" title="标题（Ctrl+Alt+1-6）"><option value="">标题</option>'
      + '<option value="1">H1</option><option value="2">H2</option><option value="3">H3</option>'
      + '<option value="4">H4</option><option value="5">H5</option><option value="6">H6</option></select>'
      + '<span class="mde-sep"></span>'
      + '<button type="button" data-cmd="bold" title="粗体 Ctrl+B"><b>B</b></button>'
      + '<button type="button" data-cmd="italic" title="斜体 Ctrl+I"><i>I</i></button>'
      + '<button type="button" data-cmd="strike" title="删除线 Ctrl+Shift+X"><s>S</s></button>'
      + '<button type="button" data-cmd="underline" title="下划线 Ctrl+U"><u>U</u></button>'
      + '<button type="button" data-cmd="highlight" title="高亮 ==文字=="><mark>=</mark></button>'
      + '<button type="button" data-cmd="sup" title="上标 ^文字^">x²</button>'
      + '<button type="button" data-cmd="sub" title="下标 ~文字~">x₂</button>'
      + '<span class="mde-sep"></span>'
      + '<button type="button" data-cmd="ul" title="无序列表 Ctrl+Shift+8">• 列表</button>'
      + '<button type="button" data-cmd="ol" title="有序列表 Ctrl+Shift+7">1. 列表</button>'
      + '<button type="button" data-cmd="task" title="任务列表 Ctrl+Shift+L">☑ 任务</button>'
      + '<button type="button" data-cmd="quote" title="引用 Ctrl+Shift+9">&gt; 引用</button>'
      + '<button type="button" data-cmd="code" title="代码块 Ctrl+Alt+C">&lt;/&gt; 代码</button>'
      + '<button type="button" data-cmd="table" title="表格 Ctrl+Alt+T">⊞ 表格</button>'
      + '<span class="mde-sep"></span>'
      + '<button type="button" data-cmd="link" title="链接 Ctrl+K">🔗 链接</button>'
      + '<button type="button" data-cmd="image" title="图片（上传或 URL）">🖼 图片</button>'
      + '<button type="button" data-cmd="formula" title="数学公式（KaTeX）">∑ 公式</button>'
      + '<button type="button" data-cmd="details" title="折叠内容">▸ 折叠</button>'
      + '<button type="button" data-cmd="alert" title="提示块（NOTE/TIP/WARNING…）">💬 提示</button>'
      + '<button type="button" data-cmd="mermaid" title="Mermaid 图表">📊 图表</button>'
      + '<button type="button" data-cmd="emoji" title="表情 😊">😊</button>'
      + '<span class="mde-sep"></span>'
      + '<button type="button" data-cmd="undo" title="撤销 Ctrl+Z">↶</button>'
      + '<button type="button" data-cmd="redo" title="重做 Ctrl+Shift+Z">↷</button>'
      + '<span style="flex:1"></span>'
      + '<button type="button" data-cmd="toc" title="目录">📑</button>'
      + '<button type="button" data-cmd="theme" title="亮/暗主题">🌓</button>'
      + '<button type="button" data-cmd="fullscreen" title="全屏 Ctrl+Alt+F">⛶</button>'
      + '<button type="button" data-cmd="help" title="语法帮助">?</button>'
      + '<button type="button" data-cmd="export" title="导出（HTML/MD/打印）">⤓ 导出</button>'
      + '<button type="button" data-cmd="save" title="保存 Ctrl+S">💾 保存</button>'
      + '</div>'
      + '<div class="mde-sub">'
      + '<select class="mde-size" title="字号"><option value="">字号</option>'
      + '<option value="12">12</option><option value="13">13</option><option value="14">14</option>'
      + '<option value="16">16</option><option value="18">18</option><option value="20">20</option><option value="24">24</option></select>'
      + '<span class="mde-mode">'
      + '<button type="button" data-mode="split" class="on">分屏</button>'
      + '</span>'
      + '<span class="mde-draft-tip"></span>'
      + '</div>'
      + '<div class="mde-body">'
      + '<textarea class="mde-ta" spellcheck="false" placeholder="输入 Markdown…"></textarea>'
      + '<div class="mde-preview md-view"></div>'
      + '</div>'
      + '<div class="mde-status"><span class="mde-status-lines">1 行</span><span class="mde-status-chars">0 字</span><span class="mde-status-keys">⌨ Ctrl+B粗体 Ctrl+K链接 Ctrl+Alt+1-6标题 Ctrl+S保存 Ctrl+Alt+F全屏</span></div>'
      + '<div class="mde-menu mde-menu-alert" style="display:none">'
      + '<button type="button" data-alert="NOTE">💡 NOTE 提示</button>'
      + '<button type="button" data-alert="TIP">✨ TIP 建议</button>'
      + '<button type="button" data-alert="IMPORTANT">❗ IMPORTANT 重要</button>'
      + '<button type="button" data-alert="WARNING">⚠️ WARNING 警告</button>'
      + '<button type="button" data-alert="CAUTION">🚫 CAUTION 谨慎</button>'
      + '</div>'
      + '<div class="mde-menu mde-menu-export" style="display:none">'
      + '<button type="button" data-exp="html">📋 复制 HTML</button>'
      + '<button type="button" data-exp="htmlfile">🌐 导出 HTML 文件</button>'
      + '<button type="button" data-exp="pdf">📄 导出 PDF</button>'
      + '<button type="button" data-exp="print">🖨 打印</button>'
      + '<button type="button" data-exp="md">⬇ 下载 .md</button>'
      + '</div>'
      + '<div class="mde-emoji-panel" style="display:none">'
      + '<input class="mde-emoji-search" placeholder="搜索 emoji…（smile / heart / rocket）">'
      + '<div class="mde-emoji-grid"></div>'
      + '</div>'
      + '<div class="mde-toc-panel" style="display:none"></div>';

    var ta = container.querySelector('.mde-ta');
    var prev = container.querySelector('.mde-preview');
    var body = container.querySelector('.mde-body');
    var stLines = container.querySelector('.mde-status-lines');
    var stChars = container.querySelector('.mde-status-chars');
    var draftTip = container.querySelector('.mde-draft-tip');

    /* 草稿恢复 */
    if (opts.draft !== false) {
      var draft = null;
      try { draft = localStorage.getItem(saveKey); } catch (e) {}
      if (draft && draft.trim() && (!opts.value || draft !== opts.value)) {
        value = draft;
        if (draftTip) draftTip.textContent = '↩ 已恢复本地草稿';
      }
    }
    ta.value = value;
    render();
    persist();

    function render() {
      prev.innerHTML = mdRender(ta.value);
      if (stChars) stChars.textContent = ta.value.length + ' 字';
      if (stLines) stLines.textContent = (ta.value.split('\x0a').length) + ' 行';
      bindCopy();
      if (tocOpen) buildToc();
      mdEnhance(prev);
    }
    function bindCopy() {
      prev.querySelectorAll('.md-copy').forEach(function (b) {
        b.onclick = function () {
          var pre = b.parentElement.querySelector('pre');
          if (!pre) return;
          navigator.clipboard.writeText(pre.textContent).then(function () {
            b.textContent = '✅ 已复制';
            setTimeout(function () { b.textContent = '📋 复制'; }, 1500);
          });
        };
      });
    }
    function renderDebounced() { clearTimeout(renderTimer); renderTimer = setTimeout(render, 200); }

    ta.addEventListener('input', function () { renderDebounced(); onChange(ta.value); persistDebounced(); });
    ta.addEventListener('scroll', function () {
      var p = ta.scrollTop / (ta.scrollHeight - ta.clientHeight || 1);
      prev.scrollTop = p * (prev.scrollHeight - prev.clientHeight);
    });

    /* 🔗 预览点击 → 编辑区定位 + 双击 → 弹工具编辑（2026-08-25 老路：点哪改哪） */
    function lineOffsetOf(lineNum) {
      var idx = 0;
      var s = ta.value;
      for (var i = 1; i < lineNum; i++) {
        var n2 = s.indexOf('\x0a', idx);
        if (n2 < 0) return s.length;
        idx = n2 + 1;
      }
      return idx;
    }
    function selectLines(startLine, endLine) {
      ta.focus();
      var s = lineOffsetOf(startLine);
      var e2 = lineOffsetOf(endLine + 1);
      ta.setSelectionRange(s, e2);
      var lh = parseFloat(getComputedStyle(ta).lineHeight) || 20;
      ta.scrollTop = Math.max(0, Math.max(0, startLine - 2) * lh);
      if (draftTip) {
        draftTip.textContent = '↗ 已选中第 ' + startLine + (startLine === endLine ? '' : '-' + endLine) + ' 行';
        setTimeout(function () { if (draftTip) draftTip.textContent = ''; }, 1600);
      }
    }
    function clickSelect(el, lineNum) {
      var start = lineNum, end = lineNum;
      /* 表格：closest 已定位到 tr/td 行级，精准选中该行 */
      if (el.classList.contains('md-code-block')) {
        var rg2 = blockRange(lineNum, 'code');
        start = rg2.start + 1; end = rg2.end + 1;
      }
      selectLines(start, end);
    }
    function blockRange(lineNum, kind) {
      var lines = ta.value.split('\x0a');
      var start = lineNum - 1;
      var end = start;
      if (kind === 'table') {
        /* 向上找表格起始行：HTML <table 或 Markdown 连续 | 首行 */
        while (start > 0) {
          var prev = lines[start - 1];
          if (/^<table/i.test(prev)) { start--; break; }
          if (/^\|.*\|\s*$/.test(prev) && /^\|.*\|\s*$/.test(lines[start])) { start--; continue; }
          if (/^<tr|^<td|^<th|^<colgroup|^<tbody|^<thead|^<\/tr|^<\/table/i.test(prev)) { start--; continue; }
          break;
        }
        while (end + 1 < lines.length && lines[end + 1].trim() !== '') end++;
      } else if (kind === 'code') {
        if (lines[start] && lines[start].indexOf('```') >= 0) {
          end = start;
          while (end + 1 < lines.length && lines[end + 1].indexOf('```') < 0) end++;
          if (end + 1 < lines.length) end++;
        } else {
          while (end + 1 < lines.length && lines[end + 1].trim() !== '') end++;
        }
      }
      return { start: start, end: end, text: lines.slice(start, end + 1).join('\x0a') };
    }
    function replaceRange(range, newText) {
      var lines = ta.value.split('\x0a');
      var nl = newText.split('\x0a');
      ta.value = lines.slice(0, range.start).concat(nl, lines.slice(range.end + 1)).join('\x0a');
      render(); onChange(ta.value);
    }
    function editBlock(lineNum, kind) {
      var range = blockRange(lineNum, kind);
      if (kind === 'table') {
        openTableDesigner(function (html) { replaceRange(range, html); }, range.text);
        return;
      }
      var title = kind === 'code' ? '✏️ 编辑代码块' : '✏️ 编辑内容';
      openModal('<div class="mde-modal"><h3>' + title + '</h3><textarea class="mde-edit-area">' + mdEscape(range.text) + '</textarea><div class="mde-modal-foot"><button type="button" class="mde-btn-ok">保存</button></div></div>', function (vals) {
        var v = vals.i0 !== undefined ? vals.i0 : '';
        replaceRange(range, v);
      });
    }
    prev.addEventListener('click', function (ev) {
      if (!ev.target || !ev.target.closest) return;
      if (ev.target.closest('.md-copy, .md-mermaid-act')) return;
      var el = ev.target.closest('[data-line]');
      if (!el || el === prev) return;
      var line = parseInt(el.getAttribute('data-line'), 10);
      if (line) clickSelect(el, line);
    });
    prev.addEventListener('dblclick', function (ev) {
      if (!ev.target || !ev.target.closest) return;
      if (ev.target.closest('.md-copy, .md-mermaid-act')) return;
      var el = ev.target.closest('[data-line]');
      if (!el || el === prev) return;
      var line = parseInt(el.getAttribute('data-line'), 10);
      if (!line) return;
      ev.preventDefault();
      if (el.closest('table')) { editBlock(line, 'table'); return; }
      if (el.classList.contains('md-code-block')) { editBlock(line, 'code'); return; }
      editBlock(line, 'text');
    });
    ta.addEventListener('keydown', function (ev) {
      var k = ev.key || '';
      if (k === 'Tab') { ev.preventDefault(); snap(); insertAtCursor('  '); render(); onChange(ta.value); return; }
      if (ev.ctrlKey || ev.metaKey) {
        var lk = k.toLowerCase();
        if (!ev.shiftKey && !ev.altKey) {
          if (lk === 'b') { ev.preventDefault(); snap(); cmds.bold(); return; }
          if (lk === 'i') { ev.preventDefault(); snap(); cmds.italic(); return; }
          if (lk === 'u') { ev.preventDefault(); snap(); cmds.underline(); return; }
          if (lk === 'k') { ev.preventDefault(); snap(); cmds.link(); return; }
          if (lk === 's') { ev.preventDefault(); doSave(); return; }
          if (lk === 'z') { ev.preventDefault(); undo(); return; }
          if (lk === 'y') { ev.preventDefault(); redo(); return; }
          if (lk === '`') { ev.preventDefault(); snap(); cmds.inlinecode(); return; }
        }
        if (ev.shiftKey && !ev.altKey) {
          if (lk === 'z') { ev.preventDefault(); redo(); return; }
          if (lk === 'x') { ev.preventDefault(); snap(); cmds.strike(); return; }
          if (lk === '7') { ev.preventDefault(); snap(); cmds.ol(); return; }
          if (lk === '8') { ev.preventDefault(); snap(); cmds.ul(); return; }
          if (lk === '9') { ev.preventDefault(); snap(); cmds.quote(); return; }
          if (lk === 'l') { ev.preventDefault(); snap(); cmds.task(); return; }
        }
        if (ev.altKey && !ev.shiftKey) {
          if (lk >= '1' && lk <= '6') { ev.preventDefault(); snap(); setHeading(parseInt(lk, 10)); return; }
          if (lk === 'c') { ev.preventDefault(); snap(); cmds.code(); return; }
          if (lk === 't') { ev.preventDefault(); snap(); cmds.table(); return; }
          if (lk === 'f') { ev.preventDefault(); toggleFull(); return; }
        }
      }
      if (k.length === 1 && !ev.ctrlKey && !ev.metaKey && !ev.altKey) {
        var now = Date.now();
        if (now - lastSnapAt > 700) { snap(); lastSnapAt = now; }
      }
    });

    function snap() { undoStack.push(ta.value); if (undoStack.length > (opts.undoLimit || 200)) undoStack.shift(); redoStack = []; }
    function undo() {
      if (!undoStack.length) return;
      redoStack.push(ta.value);
      ta.value = undoStack.pop();
      render(); onChange(ta.value);
    }
    function redo() {
      if (!redoStack.length) return;
      undoStack.push(ta.value);
      ta.value = redoStack.pop();
      render(); onChange(ta.value);
    }

    function persist() { try { localStorage.setItem(saveKey, ta.value); } catch (e) {} }
    function persistDebounced() { clearTimeout(persistTimer); persistTimer = setTimeout(persist, 1200); }
    function doSave() {
      persist();
      if (opts.onSave) { try { opts.onSave(ta.value); } catch (e) {} }
      var btn = container.querySelector('[data-cmd=save]');
      if (btn) {
        btn.textContent = '✅';
        setTimeout(function () { btn.textContent = '💾 保存'; }, 1600);
      }
    }

    function wrap(prefix, suffix, placeholder) {
      snap();
      var s = ta.selectionStart, e = ta.selectionEnd;
      var sel = ta.value.slice(s, e) || placeholder || '';
      var v = ta.value.slice(0, s) + prefix + sel + suffix + ta.value.slice(e);
      ta.value = v; ta.focus();
      ta.selectionStart = s + prefix.length;
      ta.selectionEnd = s + prefix.length + sel.length;
      render(); onChange(v);
    }
    function prefixLine(prefix) {
      snap();
      var s = ta.selectionStart;
      var lineStart = ta.value.lastIndexOf('\x0a', s - 1) + 1;
      var lineEnd = ta.value.indexOf('\x0a', s);
      if (lineEnd < 0) lineEnd = ta.value.length;
      var line = ta.value.slice(lineStart, lineEnd);
      var v = ta.value.slice(0, lineStart) + (line.indexOf(prefix) === 0 ? line.slice(prefix.length) : prefix + line) + ta.value.slice(lineEnd);
      ta.value = v; ta.focus();
      ta.selectionStart = lineStart;
      ta.selectionEnd = lineStart + line.length;
      render(); onChange(v);
    }
    function insertAtCursor(content) {
      snap();
      var s = ta.selectionStart, e = ta.selectionEnd;
      var v = ta.value.slice(0, s) + content + ta.value.slice(e);
      ta.value = v; ta.focus();
      var p = s + content.length;
      ta.selectionStart = p; ta.selectionEnd = p;
      render(); onChange(v);
    }
    function setHeading(n) { prefixLine(new Array(n + 1).join('#') + ' '); }

    var cmds = {
      bold: function () { wrap('**', '**', '加粗文字'); },
      italic: function () { wrap('*', '*', '斜体文字'); },
      strike: function () { wrap('~~', '~~', '删除线文字'); },
      underline: function () { wrap('--', '--', '下划线文字'); },
      highlight: function () { wrap('==', '==', '高亮文字'); },
      sup: function () { wrap('^', '^', '上标'); },
      sub: function () { wrap('~', '~', '下标'); },
      ul: function () { prefixLine('- '); },
      ol: function () { prefixLine('1. '); },
      task: function () { prefixLine('- [ ] '); },
      quote: function () { prefixLine('> '); },
      hr: function () { insertAtCursor('\x0a---\x0a'); },
      code: function () { wrap('```\x0a', '\x0a```', '代码'); },
      table: function () { openTableDesigner(function (html) { insertAtCursor(html + '\x0a'); }); },
      link: function () { wrap('[', '](https://)', '链接文字'); },
      image: function () { imageCmd(); },
      formula: function () { insertAtCursor('\x0a$$\x0aE = mc^2\x0a$$\x0a'); },
      details: function () { insertAtCursor('<details>\x0a<summary>点击展开</summary>\x0a\x0a折叠内容\x0a</details>\x0a'); },
      mermaid: function () { insertAtCursor('\x0a```mermaid\x0agraph TD\x0a    A[开始] --> B[结束]\x0a```\x0a'); },
      emoji: function () { toggleEmoji(); },
      undo: undo,
      redo: redo,
      toc: toggleToc,
      theme: function () { container.classList.toggle('mde-dark'); },
      fullscreen: toggleFull,
      help: showHelp,
      export: toggleExport,
      save: doSave,
      inlinecode: function () { wrap('`', '`', '行内代码'); }
    };
    container.querySelectorAll('.mde-bar [data-cmd]').forEach(function (b) {
      b.addEventListener('click', function () {
        var c = cmds[b.getAttribute('data-cmd')];
        if (c) { closeMenus(); c(); }
      });
    });

    var headSel = container.querySelector('.mde-head');
    if (headSel) headSel.addEventListener('change', function () {
      var v = this.value; if (!v) return;
      setHeading(parseInt(v, 10));
      this.value = '';
    });
    var sizeSel = container.querySelector('.mde-size');
    if (sizeSel) sizeSel.addEventListener('change', function () {
      var v = this.value; if (!v) return;
      ta.style.fontSize = v + 'px'; this.value = '';
    });
    container.querySelectorAll('.mde-mode [data-mode]').forEach(function (b) {
      b.addEventListener('click', function () {
        mode = b.getAttribute('data-mode');
        container.querySelectorAll('.mde-mode [data-mode]').forEach(function (x) { x.classList.toggle('on', x === b); });
        body.classList.toggle('mde-split', mode === 'split');
        body.classList.toggle('mde-tab', mode === 'tab');
      });
    });
    body.classList.add(mode === 'split' ? 'mde-split' : 'mde-tab');
    var modeBtn = container.querySelector('.mde-mode [data-mode="' + mode + '"]');
    if (modeBtn) modeBtn.classList.add('on');

    /* 提示块下拉 */
    var alertBtn = container.querySelector('[data-cmd=alert]');
    var alertMenu = container.querySelector('.mde-menu-alert');
    if (alertBtn && alertMenu) {
      alertBtn.addEventListener('click', function (ev) {
        ev.stopPropagation();
        closeMenus();
        alertMenu.style.display = alertMenu.style.display === 'flex' ? 'none' : 'flex';
      });
      alertMenu.querySelectorAll('[data-alert]').forEach(function (b) {
        b.addEventListener('click', function () {
          var t = b.getAttribute('data-alert');
          var txt = t === 'NOTE' ? '提示内容' : t === 'TIP' ? '建议内容' : t === 'WARNING' ? '警告内容' : t === 'CAUTION' ? '谨慎内容' : '重要内容';
          insertAtCursor('\x0a> [!' + t + ']\x0a> ' + txt + '\x0a');
          alertMenu.style.display = 'none';
        });
      });
    }

    /* 导出：HTML 文件 / PDF / 打印（2026-08-25 老路：落实导出） */
    function collectStyles() {
      var css = '';
      document.querySelectorAll('style').forEach(function (s) { css += s.textContent; });
      document.querySelectorAll('link[rel=stylesheet]').forEach(function (l) {
        if (/md-editor|katex|mermaid/i.test(l.href)) {
          try {
            var xhr = new XMLHttpRequest();
            xhr.open('GET', l.href, false);
            xhr.send();
            if (xhr.status === 200) css += xhr.responseText;
          } catch (e) {}
        }
      });
      return css;
    }
    function exportHtmlFile() {
      var css = collectStyles();
      var doc = '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' + mdEscape(opts.fileName || 'markdown') + '</title><style>' + css + '</style></head><body style="margin:0;background:#f5f6f8"><div class="md-view" style="max-width:920px;margin:0 auto;background:#fff;padding:32px;min-height:100vh;box-sizing:border-box">' + prev.innerHTML + '</div></body></html>';
      var blob = new Blob([doc], { type: 'text/html;charset=utf-8' });
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = (opts.fileName || 'markdown') + '.html';
      a.click();
      setTimeout(function () { URL.revokeObjectURL(a.href); }, 3000);
    }
    function exportPreview(kind) {
      var css = collectStyles();
      openModal('<div class="mde-modal mde-modal-xl mde-print-modal">'
        + '<div class="mde-print-head"><span>📄 导出预览（' + (kind === 'pdf' ? 'PDF' : '打印') + '）</span>'
        + '<div class="mde-print-head-acts"><button type="button" class="mde-btn-ok" onclick="window.print()">🖨 打印 / 另存为 PDF</button>'
        + '<button type="button" class="mde-tbl-btn" onclick="mdOverlayClose(this)">关闭</button></div></div>'
        + '<div class="mde-print-content"><div class="md-view">' + prev.innerHTML + '</div></div>'
        + '<style>' + css + '</style>'
        + '</div>', null);
      if (kind === 'pdf') {
        setTimeout(function () {
          try { if (window.print) window.print(); } catch (e) {}
        }, 600);
      }
    }
    /* 导出菜单 */
    container.querySelectorAll('.mde-menu-export [data-exp]').forEach(function (b) {
      b.addEventListener('click', function () {
        var k = b.getAttribute('data-exp');
        closeMenus();
        if (k === 'html') {
          navigator.clipboard.writeText(prev.innerHTML).then(function () {
            b.textContent = '✅ 已复制 HTML';
            setTimeout(function () { b.textContent = '📋 复制 HTML'; }, 1600);
          });
        } else if (k === 'htmlfile') {
          exportHtmlFile();
          b.textContent = '✅ 已导出 .html';
          setTimeout(function () { b.textContent = '🌐 导出 HTML 文件'; }, 1600);
        } else if (k === 'pdf') {
          exportPreview('pdf');
        } else if (k === 'print') {
          exportPreview('print');
        } else if (k === 'md') {
          var blob = new Blob([ta.value], { type: 'text/markdown;charset=utf-8' });
          var a = document.createElement('a');
          a.href = URL.createObjectURL(blob);
          a.download = (opts.fileName || 'markdown') + '.md';
          a.click();
          setTimeout(function () { URL.revokeObjectURL(a.href); }, 3000);
        }
      });
    });
    function toggleExport() {
      closeMenus();
      var m = container.querySelector('.mde-menu-export');
      if (m) m.style.display = m.style.display === 'flex' ? 'none' : 'flex';
    }

    /* emoji 面板 */
    function buildEmojiPanel() {
      var grid = container.querySelector('.mde-emoji-grid');
      if (!grid || grid.childNodes.length) return;
      Object.keys(EMOJI).forEach(function (n) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'mde-emoji-item';
        b.setAttribute('data-name', n);
        b.title = ':' + n + ':';
        b.textContent = EMOJI[n];
        b.onclick = function () {
          insertAtCursor(EMOJI[n]);
          toggleEmoji(false);
        };
        grid.appendChild(b);
      });
      var search = container.querySelector('.mde-emoji-search');
      if (search) search.addEventListener('input', function () {
        var q = search.value.toLowerCase().trim();
        grid.querySelectorAll('.mde-emoji-item').forEach(function (b) {
          b.style.display = (!q || b.getAttribute('data-name').indexOf(q) >= 0) ? '' : 'none';
        });
      });
    }
    function toggleEmoji(force) {
      var panel = container.querySelector('.mde-emoji-panel');
      if (!panel) return;
      var show = force !== undefined ? force : panel.style.display !== 'flex';
      panel.style.display = show ? 'flex' : 'none';
      if (show) buildEmojiPanel();
    }

    /* TOC 目录 */
    function buildToc() {
      var panel = container.querySelector('.mde-toc-panel');
      if (!panel) return;
      var hs = prev.querySelectorAll('h1,h2,h3,h4,h5,h6');
      if (!hs.length) { panel.innerHTML = '<span class="mde-toc-empty">暂无标题</span>'; return; }
      var out = '';
      hs.forEach(function (h) {
        var lv = parseInt(h.tagName.slice(1), 10);
        var txt = (h.textContent || '').trim().slice(0, 32);
        var id = h.id || ('md-toc-x' + (++tocSeq));
        if (!h.id) h.id = id;
        out += '<a class="mde-toc-lv' + lv + '" data-target="' + id + '">' + mdEscape(txt) + '</a>';
      });
      panel.innerHTML = out;
      panel.querySelectorAll('a').forEach(function (a) {
        a.onclick = function () {
          var el = prev.querySelector('#' + a.getAttribute('data-target'));
          if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
        };
      });
    }
    function toggleToc() {
      tocOpen = !tocOpen;
      var panel = container.querySelector('.mde-toc-panel');
      if (!panel) return;
      panel.style.display = tocOpen ? 'block' : 'none';
      var btn = container.querySelector('[data-cmd=toc]');
      if (btn) btn.classList.toggle('on', tocOpen);
      if (tocOpen) buildToc();
    }

    /* 全屏 / 帮助 / 弹层 / 图片 */
    function toggleFull() {
      full = !full;
      container.classList.toggle('mde-fullscreen', full);
      document.body.classList.toggle('mde-fullscreen-body', full);
      var btn = container.querySelector('[data-cmd=fullscreen]');
      if (btn) btn.classList.toggle('on', full);
      render();
    }
    function closeMenus() {
      container.querySelectorAll('.mde-menu').forEach(function (m) { m.style.display = 'none'; });
      var panel = container.querySelector('.mde-emoji-panel');
      if (panel) panel.style.display = 'none';
    }
    /* Esc 全局：退出全屏 / 关闭菜单（按钮焦点下也生效） */
    document.addEventListener('keydown', function escGlobal(ev) {
      if (ev.key === 'Escape') {
        if (full) { toggleFull(); ev.preventDefault(); }
        closeMenus();
        document.querySelectorAll('.mde-overlay').forEach(function (o) { if (o.parentNode) o.parentNode.removeChild(o); });
      }
    });
    function showHelp() {
      var rows = [
        ['标题', '# H1 · ## H2 · ### H3（Ctrl+Alt+1-6）'],
        ['粗体 / 斜体', '**文字** · *文字*（Ctrl+B / Ctrl+I）'],
        ['删除线 / 下划线', '~~文字~~ · --文字--（Ctrl+Shift+X / Ctrl+U）'],
        ['高亮 / 上标 / 下标', '==文字== · ^上标^ · ~下标~'],
        ['行内代码 / 代码块', '`代码` · ```语言 代码 ```（Ctrl+Alt+C）'],
        ['链接 / 图片', '[文字](url) · ![alt](url)（Ctrl+K）'],
        ['列表 / 任务', '- 项 · 1. 项 · - [ ] 待办（Ctrl+Shift+8 / 7 / L）'],
        ['引用 / 提示块', '> 引用 · > [!NOTE] / [!TIP] / [!WARNING] / [!CAUTION]'],
        ['表格', '| 列1 | 列2 |（Ctrl+Alt+T）'],
        ['公式', '$行内$ · $$块级$$（KaTeX 数学公式）'],
        ['图表', '```mermaid 流程图 / 时序图 / 甘特图…'],
        ['折叠', '<details><summary>标题</summary>内容</details>'],
        ['emoji', ':smile: :heart: :rocket: 或点 😊 打开面板'],
        ['撤销 / 重做', 'Ctrl+Z · Ctrl+Shift+Z / Ctrl+Y'],
        ['保存 / 草稿', 'Ctrl+S 保存 · 输入自动存本地草稿（不丢内容）'],
        ['全屏 / 主题', 'Ctrl+Alt+F 全屏 · 🌓 切换亮暗主题']
      ];
      var hb = '<table class="mde-help-table">';
      rows.forEach(function (r) { hb += '<tr><td>' + r[0] + '</td><td>' + r[1] + '</td></tr>'; });
      hb += '</table>';
      openModal('<div class="mde-modal"><h3>⌨ Markdown 语法速查</h3>' + hb + '<div class="mde-modal-foot"><button type="button" class="mde-btn-ok">关闭</button></div></div>', null);
    }
    function imageCmd() {
      if (opts.onUpload) {
        var fi = container.querySelector('input.mde-file');
        if (!fi) {
          fi = document.createElement('input');
          fi.type = 'file';
          fi.accept = 'image/*';
          fi.className = 'mde-file';
          fi.style.display = 'none';
          fi.onchange = function () {
            var f = fi.files && fi.files[0];
            if (!f) return;
            try {
              opts.onUpload(f, function (params) {
                var url = (params && params.url) || '';
                var alt = (params && params.alt) || '图片';
                if (url) insertAtCursor('![' + alt + '](' + url + ')');
              });
            } catch (e) {}
          };
          container.appendChild(fi);
        }
        fi.value = '';
        fi.click();
      } else {
        openModal('<div class="mde-modal"><h3>🖼 插入图片</h3>'
          + '<label class="mde-field">图片地址<input class="mde-modal-input" type="text" placeholder="https://… 或 /assets/…"></label>'
          + '<label class="mde-field">说明文字<input class="mde-modal-input-alt" type="text" placeholder="alt 描述"></label>'
          + '<div class="mde-modal-foot"><button type="button" class="mde-btn-ok">插入</button></div></div>',
          function (vals) {
            var url = vals.i0 || '';
            var alt = vals.i1 || '图片';
            if (url) insertAtCursor('![' + alt + '](' + url + ')');
          });
      }
    }

    return {
      getValue: function () { return ta.value; },
      setValue: function (v) { ta.value = v; render(); onChange(v); persist(); },
      focus: function () { ta.focus(); },
      render: render,
      save: doSave,
      getPreviewHtml: function () { return prev.innerHTML; },
      clearDraft: function () {
        try { localStorage.removeItem(saveKey); } catch (e) {}
        if (draftTip) draftTip.textContent = '';
      }
    };
  }

  win.mdEditorV3 = true;
  win.openTableDesigner = openTableDesigner;
  win.mdColorPicker = mdColorPicker;
  win.mdEditor = mdEditor;
  win.mdRender = mdRender;
  win.mdEnhance = mdEnhance;
  win.mdHighlight = mdHighlight;
})(window);
