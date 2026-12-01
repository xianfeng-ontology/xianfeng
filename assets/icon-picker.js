/* 图标选择器组件（2026-08-10 · 统一图标库选择器）
   用法：
     <button onclick="pickIcon(function(emoji){ ... })">选图标</button>
   或直接：openIconPicker(callback[, 当前值])
   依赖：assets/icons.js（ICON_LIB）· assets/toast.js（可选） */
var _ipMask = null, _ipPanel = null, _ipCb = null;

function openIconPicker(cb, current) {
  _ipCb = cb || function () {};
  if (!_ipMask) { buildIconPicker(); }
  _ipMask.classList.remove('hidden');
  renderIconPicker(current || '');
}

function buildIconPicker() {
  var css = document.createElement('style');
  css.textContent = '.ip-mask{position:fixed;inset:0;background:rgba(20,25,20,.35);z-index:9990;display:flex;align-items:center;justify-content:center}.ip-mask.hidden{display:none!important}.ip-panel{background:#fff;border-radius:16px;width:640px;max-width:92vw;max-height:82vh;display:flex;flex-direction:column;box-shadow:0 20px 60px rgba(0,0,0,.18);overflow:hidden}.ip-head{display:flex;align-items:center;gap:10px;padding:14px 18px;border-bottom:1px solid #eee;font-size:15px;font-weight:600}.ip-head input{flex:1;padding:8px 12px;border:1px solid #e5e5e5;border-radius:8px;font-size:13px;outline:none}.ip-cats{display:flex;gap:6px;padding:10px 14px;overflow-x:auto;border-bottom:1px solid #f0f0ee}.ip-cat{flex-shrink:0;padding:5px 12px;border-radius:14px;font-size:12px;background:#f5f4f0;color:#555;cursor:pointer;border:1px solid transparent}.ip-cat.on{background:var(--brand,#0f6e56);color:#fff}.ip-grid{padding:14px 18px;overflow-y:auto;display:grid;grid-template-columns:repeat(auto-fill,minmax(52px,1fr));gap:8px}.ip-cell{width:52px;height:52px;display:flex;align-items:center;justify-content:center;font-size:26px;border:1px solid #eee;border-radius:10px;cursor:pointer;transition:all .12s}.ip-cell:hover{border-color:var(--brand,#0f6e56);background:#eef7f2;transform:scale(1.06)}.ip-foot{padding:10px 16px;border-top:1px solid #f0f0ee;display:flex;align-items:center;gap:10px;font-size:12px;color:#888}.ip-foot input{flex:1;padding:6px 10px;border:1px solid #e5e5e5;border-radius:8px;font-size:13px;outline:none}.ip-ok{padding:7px 18px;border:none;border-radius:8px;background:var(--brand,#0f6e56);color:#fff;cursor:pointer;font-size:13px}';
  document.head.appendChild(css);

  _ipMask = document.createElement('div');
  _ipMask.className = 'ip-mask hidden';
  _ipMask.innerHTML =
    '<div class="ip-panel">' +
    '<div class="ip-head">🎨 选择图标<span style="flex:1"></span><input id="ip-search" placeholder="搜索分类…" style="max-width:180px"><button onclick="closeIconPicker()" style="border:none;background:none;font-size:20px;cursor:pointer;color:#888">×</button></div>' +
    '<div class="ip-cats" id="ip-cats"></div>' +
    '<div class="ip-grid" id="ip-grid"></div>' +
    '<div class="ip-foot"><span>自定义</span><input id="ip-custom" placeholder="输入任意 emoji 或字符"><button class="ip-ok" onclick="ipConfirm()">✓ 确定</button></div>' +
    '</div>';
  document.body.appendChild(_ipMask);
  _ipMask.addEventListener('click', function (e) { if (e.target === _ipMask) { closeIconPicker(); } });
  document.getElementById('ip-search').addEventListener('input', function () { renderIconPicker(document.getElementById('ip-custom').value); });
}

function renderIconPicker(current) {
  var kw = (document.getElementById('ip-search').value || '').trim().toLowerCase();
  var catsBox = document.getElementById('ip-cats'), grid = document.getElementById('ip-grid');
  catsBox.innerHTML = '';
  grid.innerHTML = '';
  var curCat = catsBox.dataset.cat || '';
  // 分类 tab
  var lib = ICON_LIB.filter(function (c) { return !kw || c.cat.toLowerCase().indexOf(kw) >= 0; });
  lib.forEach(function (c) {
    var b = document.createElement('div');
    b.className = 'ip-cat' + (c.cat === curCat ? ' on' : '');
    b.textContent = c.cat;
    b.onclick = function () {
      catsBox.querySelectorAll('.ip-cat').forEach(function (x) { x.classList.remove('on'); });
      b.classList.add('on');
      catsBox.dataset.cat = c.cat;
      renderIconPicker(current);
    };
    catsBox.appendChild(b);
  });
  var list = curCat ? (lib.find(function (c) { return c.cat === curCat; }) || {}).items : [];
  if (!curCat && lib.length) { list = lib[0].items; }
  if (!curCat && lib.length) { catsBox.dataset.cat = lib[0].cat; catsBox.querySelectorAll('.ip-cat')[0] && catsBox.querySelectorAll('.ip-cat')[0].classList.add('on'); }
  (list || []).forEach(function (ic) {
    var d = document.createElement('div');
    d.className = 'ip-cell' + (ic === current ? ' ip-cur' : '');
    d.textContent = ic;
    d.title = ic;
    d.onclick = function () { _ipCb(ic); closeIconPicker(); };
    grid.appendChild(d);
  });
  if (!(list || []).length) { grid.innerHTML = '<div style="grid-column:1/-1;color:#aaa;padding:30px;text-align:center">无匹配图标</div>'; }
}

function ipConfirm() {
  var v = document.getElementById('ip-custom').value.trim();
  /* 确定永远有关闭动作：有自定义内容 → 回填；空 → 等同取消关闭（不再无响应） */
  if (v) { _ipCb(v); }
  closeIconPicker();
}

function closeIconPicker() {
  if (_ipMask) { _ipMask.classList.add('hidden'); }
}

/* 自动绑定：给页面所有图标输入框（am_icon/onto_icon/pub_icon/w-icon/icon 等）加「🎨 选图标」按钮 */
function bindIconPickers() {
  var sels = ['input[id="w-icon"]', 'input[id="am_icon"]', 'input[id="onto_icon"]', 'input[id="pub_icon"]', 'input[id="icon"]', 'input[placeholder="📦"]', 'input[value="🤖"]'];
  var seen = [];
  sels.forEach(function (sel) {
    document.querySelectorAll(sel).forEach(function (inp) {
      if (seen.indexOf(inp) >= 0) { return; }
      seen.push(inp);
      if (inp.nextElementSibling && inp.nextElementSibling.classList && inp.nextElementSibling.classList.contains('ip-btn')) { return; }
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ip-btn';
      btn.textContent = '🎨';
      btn.title = '从图标库选择';
      btn.style.cssText = 'padding:6px 10px;border:1px solid #e5e5e5;border-radius:8px;background:#f7f6f2;cursor:pointer;flex-shrink:0';
      btn.onclick = function () {
        var self = inp;
        openIconPicker(function (ic) { self.value = ic; }, self.value);
      };
      inp.parentNode.insertBefore(btn, inp.nextSibling);
      // 输入框宽度收紧，给按钮让位
      inp.style.flex = '0 0 56px';
    });
  });
}
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', bindIconPickers);
} else {
  bindIconPickers();
}
