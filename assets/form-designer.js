
var state = { form: { code:'', name:'', entity:'', submit_label:'', domain:'', tab_code:'', flow_id:0 }, layout: { html:'', css:'', script:'', controls:{}, rules:[], subs:[] }, all:{}, vars:[], flows:[], sel:'' };
var CATS = ['基础','输入','选择','展示','数据','容器'];
function esc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }
function cid(){ return 'c_' + Math.random().toString(36).slice(2,8); }

/* ═══ 画布渲染（所见即所得） ═══ */
function widthStyle(w){
  var m = { '1/1':'100%', '1/2':'calc(50% - 5px)', '1/3':'calc(33.33% - 7px)', '2/3':'calc(66.66% - 7px)', '1/4':'calc(25% - 8px)', '3/4':'calc(75% - 8px)' };
  return m[w] || m['1/1'];
}
function renderCtl(c){
  var v = esc(c.default || '');
  switch(c.type){
    case 'textarea': return '<textarea class="inp" rows="'+(c.rows||3)+'" placeholder="'+esc(c.placeholder||'')+'"></textarea>';
    case 'select':
      var o = '<select class="sel"><option value="">— 请选择 —</option>';
      (c.options||[]).forEach(function(x){ o += '<option>'+esc(x.label||x)+'</option>'; });
      if(c.dict_key) o += '<option disabled>📚 '+esc(c.dict_key)+'</option>';
      return o + '</select>';
    case 'bool': return '<select class="sel"><option>否</option><option>是</option></select>';
    case 'number': return '<input class="inp" type="number" placeholder="'+esc(c.placeholder||'')+'">';
    case 'date': return '<input class="inp" type="date">';
    case 'datetime': return '<input class="inp" type="datetime-local">';
    case 'time': return '<input class="inp" type="time">';
    case 'password': return '<input class="inp" type="password" placeholder="'+esc(c.placeholder||'')+'">';
    case 'email': return '<input class="inp" type="email" placeholder="'+esc(c.placeholder||'')+'">';
    case 'tel': return '<input class="inp" type="tel" placeholder="'+esc(c.placeholder||'')+'">';
    case 'url': return '<input class="inp" type="url" placeholder="'+esc(c.placeholder||'')+'">';
    case 'rating':
      var s=''; for(var i=1;i<=(c.max||5);i++) s+='<span style="color:#EF9F27;font-size:16px">★</span>';
      return '<div style="font-size:0">'+s+'</div>';
    case 'slider': return '<input class="inp" type="range" min="'+(c.min||0)+'" max="'+(c.max||100)+'">';
    case 'label': return '<div style="font-size:13px;color:var(--gray-4);padding:6px 0">'+esc(c.text||'')+'</div>';
    case 'divider': return '<hr style="border:none;border-top:1px solid var(--cream-2);margin:6px 0">';
    case 'note': return '<div style="font-size:11px;color:var(--gray-3);background:#F5F3EE;padding:6px 9px;border-radius:6px">'+esc(c.text||'')+'</div>';
    case 'file': return '<input class="inp" type="file">';
    case 'image': return '<input class="inp" type="file" accept="image/*">';
    case 'cascade': return '<select class="sel"><option>— 级联选择 —</option></select>';
    case 'subtable':
      var th=''; (c.columns||[]).forEach(function(x){ th+='<th style="border:1px solid var(--cream-2);padding:5px;font-weight:400">'+esc(x.label||'')+'</th>'; });
      return '<table style="width:100%;border-collapse:collapse;font-size:11px;color:var(--gray-3)"><tr>'+th+'</tr></table><div style="font-size:10px;color:var(--gray-3);margin-top:4px">明细子表（'+((c.columns||[]).length)+' 列）</div>';
    case 'password': return '<input class="inp" type="password" placeholder="••••••" style="width:100%">';
    case 'color': return '<input type="color" value="'+(c.value||'var(--success)')+'" style="width:44px;height:28px;border:1px solid #E0E0DC;border-radius:6px;padding:2px">';
    case 'time': return '<input class="inp" type="time" style="width:100%">';
    case 'autocomplete': return '<input class="inp" type="text" placeholder="输入联想…" style="width:100%"><div style="font-size:10px;color:var(--gray-3);margin-top:3px">自动完成（'+(c.options||[]).length+' 提示项）</div>';
    case 'multi_select': return '<div style="display:flex;flex-wrap:wrap;gap:8px">☑ 选项A　☑ 选项B</div>';
    case 'segment': return '<div style="display:inline-flex;border:1px solid #D5E8BC;border-radius:7px;overflow:hidden;font-size:11px;color:#3B6D11"><span style="padding:5px 14px;background:#EAF3DE">选项A</span><span style="padding:5px 14px">选项B</span></div>';
    case 'tree': return '<select class="sel" style="width:100%"><option>— 树形选择 —</option></select>';
    case 'group': return '<div style="border:1px dashed #C9C6BC;border-radius:8px;padding:8px 10px;font-size:11px;color:var(--gray-3)">🗂 分组容器（'+esc(c.label||'分组')+'）· 拖入子控件组合</div>';
    case 'card': return '<div style="border:1px solid #E8E8E5;border-radius:9px;overflow:hidden"><div style="padding:6px 12px;background:#F8F8F6;border-bottom:1px solid #E8E8E5;font-size:11px;color:var(--gray-4)">'+esc(c.title||'卡片标题')+'</div><div style="padding:10px;font-size:10px;color:var(--warm-gray)">卡片内容区（拖入子控件）</div></div>';
    case 'collapse': return '<div style="border:1px solid #E8E8E5;border-radius:9px;padding:7px 12px;font-size:11px;color:var(--gray-4)">▾ '+esc(c.title||'折叠标题')+'</div>';
    case 'tabs': return '<div style="border:1px solid #E8E8E5;border-radius:9px;overflow:hidden"><div style="display:flex;background:#F8F8F6;border-bottom:1px solid #E8E8E5">'+(c.tabs||['页签一','页签二']).map(function(t,i){return '<span style="padding:5px 12px;font-size:10px;'+(i===0?'background:var(--white);color:var(--brand2);font-weight:500':'color:var(--gray-3)')+'">'+esc(t)+'</span>';}).join('')+'</div></div>';
    case 'steps': return '<div style="display:flex;gap:6px;align-items:center;font-size:10px;color:var(--gray-3)">'+(c.steps||['第一步','第二步','第三步']).map(function(s,i){return '<span><i style="display:inline-block;width:14px;height:14px;border-radius:50%;background:'+(i===0?'var(--success);color:var(--white)':'var(--cream)')+';text-align:center;line-height:14px;font-style:normal;margin-right:3px">'+(i+1)+'</i>'+esc(s)+'</span>';}).join('')+'</div>';
    case 'progress': return '<div style="display:flex;align-items:center;gap:8px"><div style="flex:1;height:8px;background:var(--cream);border-radius:4px;overflow:hidden"><div style="width:'+(c.percent||60)+'%;height:100%;background:var(--success)"></div></div><span style="font-size:11px;color:var(--gray-4)">'+(c.percent||60)+'%</span></div>';
    case 'icon': return '<span style="font-size:22px">'+esc(c.icon_name||'⭐')+'</span>';
    case 'col': return '<div style="border:1px dashed #B9D2EE;border-radius:8px;padding:16px;font-size:11px;color:var(--gray-3);text-align:center">📐 列容器（拖入子控件）</div>';
    case 'table_grid': return '<table style="width:100%;border-collapse:collapse;font-size:10px;color:var(--warm-gray)"><tr><td style="border:1px dashed #C9C6BC;padding:10px;text-align:center">栏一</td><td style="border:1px dashed #C9C6BC;padding:10px;text-align:center">栏二</td></tr><tr><td style="border:1px dashed #C9C6BC;padding:10px;text-align:center">栏三</td><td style="border:1px dashed #C9C6BC;padding:10px;text-align:center">栏四</td></tr></table>';
    case 'split_lr': return '<div style="display:flex;gap:8px;font-size:10px;color:var(--warm-gray)"><div style="flex:1;border:1px dashed #D3D1C7;border-radius:6px;padding:14px;text-align:center">左栏</div><div style="flex:1;border:1px dashed #D3D1C7;border-radius:6px;padding:14px;text-align:center">右栏</div></div>';
    case 'split_tb': return '<div style="display:flex;flex-direction:column;gap:8px;font-size:10px;color:var(--warm-gray)"><div style="border:1px dashed #D3D1C7;border-radius:6px;padding:10px;text-align:center">上栏</div><div style="border:1px dashed #D3D1C7;border-radius:6px;padding:10px;text-align:center">下栏</div></div>';
    case 'print_area': return '<div style="border:1.5px solid var(--success);border-radius:8px;padding:14px;font-size:11px;color:#3B6D11;text-align:center;background:#F2F9F2">🖨 打印容器（打印区域内内容）</div>';
    case 'user_pick': return '<div style="display:flex;gap:6px;align-items:center"><input class="inp" type="text" placeholder="选择用户…" style="flex:1"><span style="padding:5px 10px;border:1px solid #E0E0DC;border-radius:7px;font-size:11px;background:#F5F3EE">👤 选人</span></div>';
    case 'hidden_data': return '<div style="font-size:11px;color:var(--warm-gray);font-style:italic;padding:4px">🕶 隐藏数据域（值随表单提交）</div>';
    case 'barcode': return '<div style="text-align:center"><div style="height:36px;border:1px solid var(--cream);border-radius:4px;background:repeating-linear-gradient(90deg,#2C2C2A 0 2px,transparent 2px 5px,#2C2C2A 5px 6px,transparent 6px 9px)"></div><div style="font-size:10px;letter-spacing:2px;color:var(--gray-3);font-family:monospace;margin-top:2px">'+(c.text||'CODE39')+'</div></div>';
    case 'signature': return '<div style="border:1.5px dashed #B9D2EE;border-radius:8px;padding:22px;text-align:center;font-size:11px;color:var(--gray-3)">✍️ 手写签字板（运行时可书写）</div>';
    case 'dialog': return '<div style="display:flex;align-items:center;gap:8px"><span style="padding:5px 14px;border:1px solid #D8D6CE;border-radius:8px;font-size:11px;background:var(--white)">💬 '+(c.btn_text||'打开弹窗')+'</span><span style="font-size:10px;color:var(--warm-gray)">点击弹出</span></div>';
    case 'drawer': return '<div style="display:flex;align-items:center;gap:8px"><span style="padding:5px 14px;border:1px solid #D8D6CE;border-radius:8px;font-size:11px;background:var(--white)">🗄 '+(c.btn_text||'打开抽屉')+'</span><span style="font-size:10px;color:var(--warm-gray)">右侧滑出</span></div>';
    case 'radio': return '<div style="font-size:11px;color:var(--gray-4)">🔘 选项A　🔘 选项B</div>';
    case 'select_multi': return '<div style="font-size:11px;color:var(--gray-3)">☑️ 下拉多选（Ctrl/Shift）· '+((c.options||[]).length)+' 项</div>';
    case 'mark': return '<span style="display:inline-block;padding:3px 12px;border-radius:20px;font-size:11px;background:#E6F1FB;color:var(--brand2)">'+(c.mark_text||'标记')+'</span>';
    case 'link': return '<span style="color:var(--brand2);font-size:12px">🔗 '+(c.link_text||'链接')+'</span>';
    case 'icon_input': return '<div style="display:flex;border:1px solid #E0E0DC;border-radius:8px;overflow:hidden;max-width:260px"><span style="padding:6px 10px;background:#F5F3EE;font-size:12px">'+(c.icon||'🔍')+'</span><span style="padding:6px 10px;color:var(--warm-gray);font-size:11px">输入…</span></div>';
    case 'excel_import': return '<div style="display:flex;align-items:center;gap:8px"><span style="padding:5px 14px;background:#F0F6F0;border:1px solid #BBD8C4;border-radius:8px;font-size:11px;color:#3B6D11">📥 Excel 导入</span><span style="font-size:10px;color:var(--warm-gray)">CSV → 子表</span></div>';
    case 'row_container': return '<div style="display:flex;flex-wrap:wrap;gap:8px;border:1.5px dashed #B5D4F4;border-radius:8px;padding:14px;font-size:11px;color:#8AA9CE;text-align:center">📏 行容器（拖入控件并排一行）</div>';
    default: return '<input class="inp" type="text" placeholder="'+esc(c.placeholder||'')+'">';
  }
}
/* 📄 文档模式辅助：实体字段选项 + 插入 {{字段}} + 预览刷新 */
function docFieldOptions(){
  if(!state.form.entity) return '';
  var opts = '';
  try {
    var m = /^f_/.test(state.form.entity) ? 0 : 0;
    state.fields = state.fields || [];
    (state.fields || []).forEach(function(f){
      if(f && f.field) opts += '<option value="' + esc(f.field) + '">' + esc((f.label || f.field)) + '（' + esc(f.field) + '）</option>';
    });
  } catch(e){}
  return opts;
}
/* 富文本命令（doc 模式 contenteditable） */
function docCmd(cmd, val){
  var ed = document.getElementById('doc-editor');
  if(!ed) return;
  ed.focus();
  document.execCommand(cmd, false, val || null);
  state.layout.html = ed.innerHTML;
}
function docInsField(){
  var sel2 = document.getElementById('doc-field-pick');
  var f = sel2 ? sel2.value : '';
  var ed = document.getElementById('doc-editor');
  if(!f || !ed) return;
  ed.focus();
  document.execCommand('insertText', false, '{{' + f + '}}');
  state.layout.html = ed.innerHTML;
}
function docRefresh(){
  var prev = document.getElementById('doc-prev');
  var ed = document.getElementById('doc-editor');
  if(prev && ed) prev.innerHTML = ed.innerHTML || '<p>（空）</p>';
}
function renderCanvas(){
  var sel = state.sel;
  var html = state.layout.html || '';
  /* 📄 文档模式：A4 画布 + 富文本编辑（{{字段}} 填空域） */
  if((state.form.design_mode || 'entry') === 'doc'){
    var el2 = document.getElementById('canvas');
    el2.classList.remove('f-paper');
    el2.innerHTML = '<div style="max-width:920px;margin:0 auto;padding:10px 0">'
      + '<div class="doc-paper" id="doc-prev">' + (html || '<p>（在这里编写合同/文档内容）</p>') + '</div>'
      + '<div class="doc-edit-box"><div class="doc-tools">'
      + '<b style="font-size:12px">📄 富文本编辑</b><span style="flex:1"></span>'
      + '<button onclick="docCmd(\'bold\')" title="加粗"><b>B</b></button>'
      + '<button onclick="docCmd(\'italic\')" title="斜体"><i>I</i></button>'
      + '<button onclick="docCmd(\'underline\')" title="下划线"><u>U</u></button>'
      + '<button onclick="docCmd(\'formatBlock\',\'H2\')" title="标题">H</button>'
      + '<button onclick="docCmd(\'justifyLeft\')" title="左对齐">⬅</button>'
      + '<button onclick="docCmd(\'justifyCenter\')" title="居中">⬌</button>'
      + '<button onclick="docCmd(\'justifyRight\')" title="右对齐">➡</button>'
      + '<select onchange="docCmd(\'fontSize\',this.value);this.value=\'3\'"><option value="2">小</option><option value="3" selected>中</option><option value="5">大</option></select>'
      + '<select id="doc-field-pick"><option value="">＋ 插入 {{字段}}…</option>' + docFieldOptions() + '</select>'
      + '<button onclick="docInsField()" style="background:var(--brand2);color:var(--white);border:none">插入字段</button>'
      + '<button onclick="docRefresh()">↻ 预览刷新</button>'
      + '</div>'
      + '<div id="doc-editor" contenteditable="true" spellcheck="false" style="min-height:260px;padding:12px;font-size:12.5px;line-height:1.8;outline:none;background:var(--white)">' + (html || '<p>在这里编写合同/文档内容…</p>') + '</div>'
      + '<div class="doc-fld-tip">💡 富文本编辑；用 <b>{{字段名}}</b> 占位——运行时自动回填真实值；打印=像素级 A4。</div>'
      + '</div></div>';
    var ed = document.getElementById('doc-editor');
    ed.oninput = function(){ state.layout.html = ed.innerHTML; };
    return;
  }
  var html = state.layout.html || '';
  html = html.replace(/<span\b[^>]*data-ctl="([^"]+)"[^>]*><\/span>/g, function(m, cid2){
    var c = state.layout.controls[cid2]; if(!c) return '';
    return '<div class="fd-ctl'+(sel===cid2?' fd-sel':'')+'" data-cid="'+cid2+'" onclick="selCtl(\''+cid2+'\')" draggable="true" ondragstart="fdDragStart(event,\''+cid2+'\')" ondragover="fdDragOver(event)" ondrop="fdDrop(event,\''+cid2+'\')" style="flex:0 0 '+widthStyle(c.width||'1/1')+'">'
      + renderCtl(c)
      + '<span class="fd-tag">' + esc(c.label || cid2) + '</span>'
      + '<span class="fd-dup" title="复制" onclick="event.stopPropagation();dupCtl(\''+cid2+'\')">⧉</span>'
      + '<span class="fd-del" onclick="event.stopPropagation();delCtl(\''+cid2+'\')">✕</span>'
      + '</div>';
  });
  var el = document.getElementById('canvas');
  el.classList.toggle('f-paper', !!((state.form.print_config || {}).paper_controls));
  el.innerHTML = html || '<div class="fd-empty">从左侧点击控件添加到表单 · 支持拖入（后续）</div>';
  /* 🗂 P2-9 行容器可视化：行可选中（点击行空白处）→ 属性面板行设置 */
  el.querySelectorAll('.f-row').forEach(function(row, ri){
    row.setAttribute('data-ri', ri);
    row.classList.add('fd-row');
    row.classList.toggle('fd-row-sel', state.selRow === row);
  });
  selRowFromCanvas();
  canvasDragHandlers();
  selTdInit();
  renderLib();
}
/* 🗂 P2-9 行选中/设置 */
function selRowFromCanvas(){
  var el = document.getElementById('canvas');
  el.onclick = function(ev){
    var ctl = ev.target.closest('.fd-ctl');
    var row = ev.target.closest('.f-row');
    if(ctl){ return; } // 控件选中走 selCtl
    if(row){
      if(state.selRow !== row){ state.selRow = row; renderCanvas(); renderProp(); }
    } else {
      if(state.selRow){ state.selRow = null; renderCanvas(); renderProp(); }
    }
  };
}
function rowProp(k, v){
  var row = state.selRow; if(!row) return;
  var st = row.style;
  if(k === 'gap'){ st.gap = v === '' ? '' : v + 'px'; }
  else if(k === 'justify'){ st.justifyContent = v; }
  // 同步回 html（按 data-ri 定位该行替换 style）
  var ri = parseInt(row.getAttribute('data-ri'),10);
  var re = /(<div class="f-row"[^>]*style=")([^"]*)(")/g;
  var i = 0;
  state.layout.html = state.layout.html.replace(re, function(m, p1, p2, p3){
    if(i++ === ri){ return p1 + (row.getAttribute('style')||'') + p3; }
    return m;
  });
}
function renderLib(){
  var el = document.getElementById('lib');
  /* 🎨 模式组件白名单：按 design_mode 过滤组件库（录入禁子表/单据才显示套打件） */
  var dm = state.form.design_mode || 'entry';
  var h = '<h3 class="lib-title">🖱 点击添加控件' + ({entry:'（📝 录入）',overlay:'（🖨 单据）',doc:'（📄 文档）'}[dm] || '') + '</h3>';
  /* 🖨 单据模式：原生控件分组清单（老路原生规范：文本/日期/选择/其他/单据专用） */
  if(dm === 'overlay'){
    var NATIVE_GROUPS = [
      { g:'✏️ 文本录入', items:[['text','单行文本'],['textarea','多行文本'],['password','密码'],['email','邮箱'],['tel','电话'],['url','链接'],['search','搜索'],['number','数字']] },
      { g:'📅 日期时间', items:[['date','日期'],['time','时间'],['datetime','日期时间'],['month','月份'],['week','周']] },
      { g:'🔽 选择', items:[['select','下拉选择'],['select_multi','多选下拉'],['radio','单选框'],['bool','复选框'],['tree','树形选择'],['cascade','级联']] },
      { g:'🎨 其他', items:[['color','颜色'],['slider','滑块'],['rating','评分'],['file','附件'],['image','图片'],['label','标签'],['note','说明'],['divider','分隔线']] },
      { g:'🧮 单据专用', items:[['subtable','明细子表'],['excel_import','Excel导入'],['qrcode','二维码'],['barcode','条形码'],['signature','签字'],['print_area','打印区域']] }
    ];
    NATIVE_GROUPS.forEach(function(g){
      var items = g.items.filter(function(p){ return state.all[p[0]]; });
      if(!items.length) return;
      h += '<div class="lib-cat"><div class="lib-cat-h" onclick="toggleLibCat(this)"><span>'+g.g+'</span><span class="lc-cnt">'+items.length+'</span><b class="lc-arrow">▾</b></div><div class="lib-grid">';
      items.forEach(function(p){
        var d = state.all[p[0]];
        h += '<div class="item" title="'+esc(d.label)+' · 原生 &lt;input type='+p[0]+'&gt;" draggable="true" ondragstart="libDragStart(event,\''+p[0]+'\')" onclick="addCtl(\''+p[0]+'\')"><span class="ic">'+d.icon+'</span><span class="it-lb">'+esc(p[1])+'</span></div>';
      });
      h += '</div></div>';
    });
    el.innerHTML = h;
    return;
  }
  CATS.forEach(function(cat){
    var items = Object.keys(state.all).filter(function(t){
      var d = state.all[t];
      if(d.cat !== cat) return false;
      if(d.modes && d.modes.indexOf(dm) < 0) return false; // 模式互斥
      return true;
    });
    if(!items.length) return;
    var ic = ({'基础':'✏️','输入':'⌨️','选择':'🔽','展示':'🎨','数据':'📦','容器':'🗂'}[cat]||'🧩');
    h += '<div class="lib-cat"><div class="lib-cat-h" onclick="toggleLibCat(this)"><span>'+ic+' '+cat+'</span><span class="lc-cnt">'+items.length+'</span><b class="lc-arrow">▾</b></div><div class="lib-grid">';
    items.forEach(function(t){
      var d = state.all[t];
      h += '<div class="item" title="'+esc(d.label)+'" draggable="true" ondragstart="libDragStart(event,\''+t+'\')" onclick="addCtl(\''+t+'\')"><span class="ic">'+d.icon+'</span><span class="it-lb">'+esc(d.label)+'</span></div>';
    });
    h += '</div></div>';
  });
  el.innerHTML = h;
}
function toggleLibCat(hd){
  var grid = hd.nextElementSibling;
  if(!grid) return;
  var closed = grid.style.display === 'none';
  grid.style.display = closed ? '' : 'none';
  var ar = hd.querySelector('.lc-arrow'); if(ar) ar.textContent = closed ? '▾' : '▸';
  hd.classList.toggle('closed', !closed);
}

/* ═══ 控件操作 ═══ */
/* 容器型控件（内部可拖入子控件 · 渲染展开结构+放置槽） */
var CTN_TYPES = ['col','table_grid','split_lr','split_tb','card','collapse','tabs','dialog','drawer','group','print_area','row_container'];
function containerStruct(type, cid2){
  var slot = function(n){ return '<span class="fd-slot" data-slot="'+n+'">＋ 拖入子控件</span>'; };
  var tag = '<span class="fd-tag">'+esc(state.all[type] ? state.all[type].label : type)+'</span>';
  var body = '';
  switch(type){
    case 'col': body = '<div class="f-col" style="display:block;padding:6px">'+slot(cid2)+'</div>'; break;
    case 'table_grid': body = '<table class="f-tgrid"><tr><td class="f-tcell">'+slot(cid2+'_0')+'</td><td class="f-tcell">'+slot(cid2+'_1')+'</td></tr><tr><td class="f-tcell">'+slot(cid2+'_2')+'</td><td class="f-tcell">'+slot(cid2+'_3')+'</td></tr></table>'; break;
    case 'split_lr': body = '<div class="f-split-lr"><div class="f-split-pane">'+slot(cid2+'_0')+'</div><div class="f-split-pane">'+slot(cid2+'_1')+'</div></div>'; break;
    case 'split_tb': body = '<div class="f-split-tb"><div class="f-split-pane">'+slot(cid2+'_0')+'</div><div class="f-split-pane">'+slot(cid2+'_1')+'</div></div>'; break;
    case 'card': body = '<div class="f-card"><div class="fc-head">'+(esc((state.layout.controls[cid2]||{}).title||'卡片标题'))+'</div><div class="fc-body">'+slot(cid2)+'</div></div>'; break;
    case 'collapse': body = '<div class="f-collapse"><summary>'+(esc((state.layout.controls[cid2]||{}).title||'折叠标题'))+'</summary><div class="fc-body">'+slot(cid2)+'</div></div>'; break;
    case 'tabs': body = '<div class="f-tabs"><div class="ft-head"><span class="ft-tab on">页签一</span><span class="ft-tab">页签二</span></div><div class="ft-body">'+slot(cid2)+'</div></div>'; break;
    case 'dialog': body = '<div class="f-dialog"><button type="button" class="btn">💬 '+(esc((state.layout.controls[cid2]||{}).btn_text||'打开弹窗'))+'</button><div class="fd-modal"><div class="fdm-box"><div class="fdm-head"><span>弹窗</span></div><div class="fdm-body">'+slot(cid2)+'</div></div></div></div>'; break;
    case 'drawer': body = '<div class="f-drawer"><button type="button" class="btn">🗄 打开抽屉</button><div class="fdw-panel"><div class="fdm-head"><span>抽屉</span></div><div class="fdm-body">'+slot(cid2)+'</div></div></div>'; break;
    case 'group': body = '<fieldset class="f-group" style="min-height:44px"><legend>'+(esc((state.layout.controls[cid2]||{}).label||'分组'))+'</legend>'+slot(cid2)+'</fieldset>'; break;
    case 'print_area': body = '<div class="f-print-area" style="min-height:50px">🖨 打印区域'+slot(cid2)+'</div>'; break;
    case 'row_container': body = '<div class="f-row" style="display:flex;flex-wrap:wrap;gap:10px;min-height:44px">'+slot(cid2)+'</div>'; break;
  }
  return '<div class="fd-ctl fd-ctl-ctn" data-cid="'+cid2+'" onclick="selCtl(\''+cid2+'\')" style="width:100%">'
    + body + tag + '<span class="fd-del" onclick="event.stopPropagation();delCtl(\''+cid2+'\')">✕</span></div><!-- /fctn:'+cid2+' -->';
}
function addCtl(type){
  var d = state.all[type];
  var cid2 = cid();
  state.layout.controls[cid2] = Object.assign({}, d.default, { type: type });
  // 📌 表格单元格插入：先选中 td（state.selTd）→ 锚点插到该单元格末尾（Word 单据模板场景）
  if(state.selTd){
    var ti = parseInt(state.selTd.getAttribute('data-ti'), 10);
    if(!isNaN(ti)){
      var pos = findTdInsert(state.layout.html, ti);
      if(pos !== null){
        var anchor = '<span data-ctl="' + cid2 + '"></span>';
        if (CTN_TYPES.indexOf(type) >= 0) { anchor = containerStruct(type, cid2); }
        state.layout.html = state.layout.html.slice(0, pos) + anchor + state.layout.html.slice(pos);
        state.sel = cid2;
        renderCanvas(); renderProp();
        return;
      }
    }
  }
  // 插入画布：追加到第一个分区内（或创建分区）；容器型渲染展开结构（含放置槽）
  var html = state.layout.html || '';
  var anchor = '<span data-ctl="' + cid2 + '"></span>';
  if (CTN_TYPES.indexOf(type) >= 0) { anchor = containerStruct(type, cid2); }
  if (/<fieldset[\s\S]*?<\/fieldset>/.test(html)) {
    html = html.replace(/<\/fieldset>/, '<div class="f-row" style="display:flex;flex-wrap:wrap;gap:10px">' + anchor + '</div></fieldset>');
  } else {
    html = '<div class="form-sections"><fieldset class="f-section"><legend>基本信息</legend><div class="f-row" style="display:flex;flex-wrap:wrap;gap:10px">' + anchor + '</div></fieldset></div>';
  }
  state.layout.html = html;
  state.sel = cid2;
  renderCanvas();
  selCtl(cid2);
}
/* 📌 表格单元格定位：第 n 个 <td>…</td> 的闭合前位置（内容末尾） */
function findTdInsert(html, n){
  var re = /<td\b[^>]*>([\s\S]*?)<\/td>/g;
  var i = 0, m;
  while((m = re.exec(html)) !== null){
    if(i === n){ return m.index + m[0].length - '</td>'.length; }
    i++;
  }
  return null;
}
/* 📌 表格单元格选中（点击 td → 高亮 + 记录 → 组件库点击/拖拽插入该格） */
function selTdInit(){
  var el = document.getElementById('canvas');
  if(!el) return;
  el.addEventListener('click', function(ev){
    var td = ev.target.closest('td');
    if(td){
      // 点击的是单元格内控件/容器/放置槽 → 不抢选中（保持控件属性面板）
      if(ev.target.closest('.fd-ctl') || ev.target.closest('.fd-slot')) return;
      ev.stopPropagation();
      // 编号（无则按顺序）
      if(td.getAttribute('data-ti') === null){
        var all = td.closest('table') ? td.closest('table').querySelectorAll('td') : [];
        all.forEach(function(t, i){ t.setAttribute('data-ti', i); });
      }
      document.querySelectorAll('td.td-sel').forEach(function(x){ x.classList.remove('td-sel'); });
      td.classList.add('td-sel');
      state.selTd = td;
      state.selRow = null;
      renderProp();
      return;
    }
    // 点击非 td → 清除 td 选中
    if(state.selTd){ state.selTd = null; document.querySelectorAll('td.td-sel').forEach(function(x){ x.classList.remove('td-sel'); }); renderProp(); }
  });
  /* ✍️ 双击单元格 → 插入隐形文本控件直接写字（线下表格填写体验） */
  el.addEventListener('dblclick', function(ev){
    var td = ev.target.closest('td');
    if(!td) return;
    ev.preventDefault(); ev.stopPropagation();
    if(td.getAttribute('data-ti') === null){
      var all2 = td.closest('table') ? td.closest('table').querySelectorAll('td') : [];
      all2.forEach(function(t, i){ t.setAttribute('data-ti', i); });
    }
    document.querySelectorAll('td.td-sel').forEach(function(x){ x.classList.remove('td-sel'); });
    td.classList.add('td-sel');
    state.selTd = td;
    addCtl('text');
    // 聚焦新控件直接打字
    var cv = document.getElementById('canvas');
    var inp = cv.querySelector('.fd-ctl[data-cid="'+state.sel+'"] input, .fd-ctl[data-cid="'+state.sel+'"] textarea');
    if(inp) setTimeout(function(){ inp.focus(); }, 30);
  });
}
/* 📐 单元格列宽/行高调整（选中 td → 属性面板） */
function setCellSize(k, v){ return setTdSize(k, v); }
/* rgb()/rgba() → #hex（单元格格式化回显用） */
function hexOf(c){
  var m = String(c).match(/\d+/g);
  if(!m) return '#000000';
  var h = function(n){ n = Math.max(0, Math.min(255, parseInt(n, 10) || 0)); return ('0' + n.toString(16)).slice(-2); };
  return '#' + h(m[0]) + h(m[1]) + h(m[2]);
}
/* 🎨 单元格格式化（字体/字号/对齐/颜色/背景/边框/行距 → td style + html 同步持久化） */
var CELL_STYLE_MAP = { ff:'font-family', fs:'font-size', ta:'text-align', va:'vertical-align', fc:'color', bg:'background-color', bw:'border-width', bc:'border-color', lh:'line-height' };
function setCellStyle(prop, val){
  var td = state.selTd; if(!td) return;
  var cssProp = CELL_STYLE_MAP[prop];
  if(!cssProp) return;
  if(cssProp === 'background-color' || cssProp === 'color' || cssProp === 'border-color'){ td.style[cssProp] = val; }
  else if(cssProp === 'border-width'){ td.style.borderWidth = val + 'pt'; }
  else { td.style[cssProp] = val; }
  // html 同步：第 N 个 td 的 style 段替换/追加（KEEP_STYLE 白名单保留这些属性 → 打印/保存不丢）
  var ti = parseInt(td.getAttribute('data-ti'), 10);
  var re = /<td\b[^>]*>/g, i = 0;
  state.layout.html = state.layout.html.replace(re, function(tdm){
    if(i++ !== ti) return tdm;
    var sm = tdm.match(/style='([^']*)'|style="([^"]*)"/);
    var cssVal = cssProp === 'border-width' ? val + 'pt' : val;
    if(sm){
      var cur = sm[1] || sm[2];
      var kept = cur.split(';').filter(function(s){ return s.trim() && s.trim().toLowerCase().indexOf(cssProp.toLowerCase() + ':') !== 0; }).join(';');
      return tdm.replace(sm[0], "style='" + kept + (kept ? ';' : '') + cssProp + ':' + cssVal + ";'");
    }
    return tdm.replace(/\/?>/, " style='" + cssProp + ':' + cssVal + ";'>");
  });
  renderCanvas();
}
/* 📐 单元格列宽/行高调整（同列 td / 当前行 tr → html 同步持久化） */
function setTdSize(k, v){
  var td = state.selTd; if(!td) return;
  var html = state.layout.html;
  if(k === 'width'){
    var col = Array.prototype.indexOf.call(td.parentElement.children, td);
    state.layout.html = html.replace(/<tr\b[^>]*>([\s\S]*?)<\/tr>/g, function(trm, inner){
      var count = 0;
      var newInner = inner.replace(/<td\b[^>]*>/g, function(tdm){
        var isCol = (count === col); count++;
        if(!isCol) return tdm;
        // 1) width 属性（width=92 → width=V）
        tdm = tdm.replace(/width=\d+/i, 'width=' + v);
        // 2) style 内 width 段
        if(/style='[^']*'/.test(tdm)){
          return tdm.replace(/(style=')([^']*)(')/, function(a, p1, p2, p3){ return p1 + p2.replace(/width:[^;]*;?/, '') + 'width:' + v + 'px;' + p3; });
        }
        return tdm.replace(/\/?>/, ' style=\'width:' + v + 'px\'>');
      });
      return trm.replace(inner, newInner);
    });
  } else if(k === 'height'){
    var rows = td.closest('table').querySelectorAll('tr');
    var ri = Array.prototype.indexOf.call(rows, td.parentElement);
    var i = 0;
    state.layout.html = html.replace(/<tr\b[^>]*>/g, function(trm){
      if(i++ !== ri) return trm;
      if(/style='[^']*'/.test(trm)){
        return trm.replace(/(style=')([^']*)(')/, function(a, p1, p2, p3){ return p1 + p2.replace(/height:[^;]*;?/, '') + 'height:' + v + 'px;' + p3; });
      }
      return trm.replace(/\/?>/, ' style=\'height:' + v + 'px\'>');
    });
  }
  renderCanvas();
}
function delCtl(cid2){
  var removed = false;
  // 容器型：删除展开结构（data-cid 到闭合注释 <!-- /fctn:cid -->）
  var reCtn = new RegExp('<div class="fd-ctl fd-ctl-ctn"[^>]*data-cid="'+cid2+'"[\\s\\S]*?<!-- /fctn:'+cid2+' -->');
  var m = state.layout.html.match(reCtn);
  if(m){ state.layout.html = state.layout.html.replace(m[0], ''); removed = true; }
  else {
    state.layout.html = state.layout.html.replace(new RegExp('<span\\b[^>]*data-ctl="'+cid2+'"[^>]*></span>'), '');
    removed = true;
  }
  // 容器内子控件一并清理
  if(m){
    Object.keys(state.layout.controls).forEach(function(k){
      if(k !== cid2 && m[0].indexOf('data-ctl="' + k + '"') >= 0) delete state.layout.controls[k];
    });
  }
  if(state.sel === cid2) state.sel = '';
  renderCanvas(); renderProp();
}
/* 🖥 P0-3 屏宽模拟（PC/平板/手机）+ 🖨 纸张预览（A4 纸感） */
var paperOn = false;
function canvasW(w){
  document.getElementById('canvas').style.maxWidth = w + 'px';
  var bar = document.querySelector('.fd-cw-bar'); if(bar) bar.style.maxWidth = w + 'px';
  document.querySelectorAll('.fd-cw-btn[data-w]').forEach(function(b){ b.classList.toggle('on', parseInt(b.dataset.w,10)===w); });
}
function paperMode(){
  paperOn = !paperOn;
  var cv = document.getElementById('canvas');
  cv.classList.toggle('paper-mode', paperOn);
  var wrap = document.querySelector('.fd-canvas-wrap'); if(wrap) wrap.classList.toggle('paper-mode', paperOn);
  var btn = document.getElementById('btn-paper');
  if(paperOn){
    canvasW(794); // A4 宽 @96dpi（210mm）
    if(btn) btn.classList.add('on');
    document.querySelectorAll('.fd-cw-btn[data-w]').forEach(function(b){ b.disabled = true; b.style.opacity = .45; });
  } else {
    canvasW(860);
    if(btn) btn.classList.remove('on');
    document.querySelectorAll('.fd-cw-btn[data-w]').forEach(function(b){ b.disabled = false; b.style.opacity = 1; });
  }
}
/* 🖨 打印预览：打开表单打印态（?print=1 自动调起浏览器打印对话框） */
function printPreview(){
  var code = state.form.code || (document.getElementById('t-code') ? document.getElementById('t-code').value.trim() : '');
  if(!code){ toast('请先点击「💾 保存」生成表单代号，再打印预览'); return; }
  window.open('/form.php?f=' + encodeURIComponent(code) + '&print=1', '_blank');
}
/* 🔀 P0-3 画布内拖拽排序（HTML5 dnd · 移动锚点位置） */
function fdDragStart(ev, cid){ ev.dataTransfer.setData('text/plain', cid); ev.currentTarget.classList.add('dragging'); }
function fdDragOver(ev){ ev.preventDefault(); }
function fdDrop(ev, targetCid){
  var src = ev.dataTransfer.getData('text/plain');
  // 左侧控件库拖入（ctl: 前缀）：不处理，冒泡给画布委托 drop
  if(src.indexOf('ctl:') === 0){ return; }
  ev.preventDefault(); ev.stopPropagation();
  document.querySelectorAll('.fd-ctl').forEach(function(c){ c.classList.remove('dragging'); });
  if(!src || src===targetCid) return;
  var re = function(c){ return new RegExp('<span\\b[^>]*data-ctl="'+c+'"[^>]*></span>'); };
  var a = state.layout.html.match(re(src)), b = state.layout.html.match(re(targetCid));
  if(!a || !b) return;
  // src 锚点移到 target 锚点之前
  state.layout.html = state.layout.html.replace(re(src), '').replace(re(targetCid), a[0] + b[0]);
  renderCanvas();
}
/* ⧉ P0-3 复制控件（定义克隆 + 锚点插到原锚点后） */
function dupCtl(cid2){
  var src = state.layout.controls[cid2]; if(!src) return;
  var nid = cid();
  state.layout.controls[nid] = JSON.parse(JSON.stringify(src));
  var re = new RegExp('(<span\\b[^>]*data-ctl="'+cid2+'"[^>]*></span>)');
  state.layout.html = state.layout.html.replace(re, '$1<span data-ctl="'+nid+'"></span>');
  state.sel = nid;
  renderCanvas(); renderProp();
}
/* 🖱 左侧控件库 → 画布拖拽（落点：容器槽/行内/控件前后/空白=最后） */
function libDragStart(ev, type){
  ev.dataTransfer.setData('text/plain', 'ctl:' + type);
  ev.dataTransfer.effectAllowed = 'copy';
}
function newCtlDef(type){
  var nid = cid();
  state.layout.controls[nid] = Object.assign({}, state.all[type].default, { type: type });
  return nid;
}
function canvasDrop(ev, type){
  ev.preventDefault(); ev.stopPropagation();
  document.querySelectorAll('.fd-drop-ov').forEach(function(x){ x.classList.remove('fd-drop-ov'); });
  var target = ev.target.closest('.fd-slot') || ev.target.closest('.fd-ctl-ctn') || ev.target.closest('.f-row') || ev.target.closest('.fd-ctl') || ev.target.closest('td');
  if(!target){ addCtl(type); return; }
  if(target.tagName === 'TD'){ // 📌 拖到表格单元格 → 插入该格
    if(target.getAttribute('data-ti') === null){
      var allTd = target.closest('table') ? target.closest('table').querySelectorAll('td') : [];
      allTd.forEach(function(t, i){ t.setAttribute('data-ti', i); });
    }
    state.selTd = target;
    addCtl(type);
    return;
  }
  if(target.classList.contains('fd-slot')){ dropToSlot(target, type); return; }
  if(target.classList.contains('fd-ctl-ctn')){
    var slot = target.querySelector('.fd-slot');
    if(slot){ dropToSlot(slot, type); return; }
  }
  if(target.classList.contains('f-row')){
    var ctls = target.querySelectorAll('.fd-ctl');
    var last = ctls[ctls.length - 1];
    if(last){ insertBeforeCtl(last.getAttribute('data-cid'), type); }
    else { insertIntoRow(parseInt(target.getAttribute('data-ri'),10)||0, type); }
    return;
  }
  var cid = target.getAttribute('data-cid');
  if(cid){ insertBeforeCtl(cid, type); return; }
  addCtl(type);
}
function dropToSlot(slot, type){
  var nid = newCtlDef(type);
  var sn = slot.getAttribute('data-slot');
  state.layout.html = state.layout.html.replace('<span class="fd-slot" data-slot="'+sn+'"></span>',
    '<span data-ctl="'+nid+'"></span><span class="fd-slot" data-slot="'+sn+'"></span>');
  state.sel = nid; renderCanvas(); renderProp();
}
function insertBeforeCtl(cid2, type){
  var nid = newCtlDef(type);
  var re = new RegExp('(<span\\b[^>]*data-ctl="'+cid2+'"[^>]*></span>)');
  if(!re.test(state.layout.html)){ addCtl(type); return; }
  state.layout.html = state.layout.html.replace(re, '<span data-ctl="'+nid+'"></span>$1');
  state.sel = nid; renderCanvas(); renderProp();
}
function insertIntoRow(ri, type){
  var nid = newCtlDef(type);
  var re = /(<div class="f-row"[^>]*>)/g; var i = 0;
  var hit = false;
  state.layout.html = state.layout.html.replace(re, function(m){ if(i++ === ri){ hit = true; return m + '<span data-ctl="'+nid+'"></span>'; } return m; });
  if(!hit){ state.layout.html = (state.layout.html||'') + '<div class="f-row" style="display:flex;flex-wrap:wrap;gap:10px"><span data-ctl="'+nid+'"></span></div>'; }
  state.sel = nid; renderCanvas(); renderProp();
}
function canvasDragHandlers(){
  var el = document.getElementById('canvas');
  if(!el || el.getAttribute('data-dnd')) return;
  el.setAttribute('data-dnd', '1');
  el.addEventListener('dragover', function(ev){
    // ⚠️ dragover 阶段 getData 受浏览器保护读不到（Chrome），只能用 types 判断
    if(!ev.dataTransfer || !ev.dataTransfer.types || ev.dataTransfer.types.indexOf('text/plain') < 0) return;
    ev.preventDefault(); ev.dataTransfer.dropEffect = 'copy';
    // 高亮落点
    document.querySelectorAll('.fd-drop-ov').forEach(function(x){ x.classList.remove('fd-drop-ov'); });
    var t = ev.target.closest('.fd-slot') || ev.target.closest('.fd-ctl-ctn') || ev.target.closest('.f-row') || ev.target.closest('.fd-ctl');
    if(t){ t.classList.add('fd-drop-ov'); }
    else { el.classList.add('fd-drop-ov'); }
  });
  el.addEventListener('dragleave', function(ev){
    if(!el.contains(ev.relatedTarget)){ el.classList.remove('fd-drop-ov'); document.querySelectorAll('.fd-drop-ov').forEach(function(x){ x.classList.remove('fd-drop-ov'); }); }
  });
  el.addEventListener('drop', function(ev){
    var dt = ev.dataTransfer.getData('text/plain');
    if(dt.indexOf('ctl:') !== 0) return;
    canvasDrop(ev, dt.slice(4));
  });
}
function selCtl(cid2){
  state.sel = cid2;
  renderCanvas();
  renderProp();
}

/* ═══ 属性面板 ═══ */
function renderProp(){
  var el = document.getElementById('prop');
  /* 📐 单元格模式：选中表格 td 时显示容器属性 + 控件绑定（老路单元格处理规范） */
  if(state.selTd){
    var td = state.selTd;
    var col = Array.prototype.indexOf.call(td.parentElement.children, td);
    var cw = parseInt(td.style.width, 10);
    var rh = parseInt(td.parentElement.style.height, 10);
    var cs = getComputedStyle(td);
    var ctlInTd = td.querySelector('.fd-ctl');
    var ctlInfo = '';
    if(ctlInTd){
      var cidT = ctlInTd.getAttribute('data-cid');
      var ct = state.layout.controls[cidT];
      ctlInfo = '<div style="margin:8px 0 4px;padding:8px;background:#F3F9F3;border:1px solid #BBD8C4;border-radius:8px;font-size:11px;color:#3B6D11">'
        + '🧩 已绑定控件：' + (ct ? (ct.label || ct.type) + '（字段 ' + (ct.name || '未命名') + '）' : '')
        + ' · <a href="javascript:void(0)" onclick="selCtl(\'' + cidT + '\');event.stopPropagation()" style="color:var(--brand2)">编辑控件</a>'
        + '<div style="font-size:10px;color:var(--sub);margin-top:2px">控件样式优先于单元格样式（规则3）</div></div>';
    } else {
      ctlInfo = '<div style="margin:8px 0 4px;font-size:11px;color:var(--sub)">＋ 点左侧控件库 / 双击 在此单元格插入控件</div>';
    }
    var sel2 = function(cur, opts, fn){
      return '<select onchange="setCellStyle(\'' + fn + '\',this.value)" style="width:100%;padding:4px;border:1px solid var(--line-2);border-radius:6px;font-size:11px;margin-top:2px">'
        + opts.map(function(o){ return '<option value="' + o[0] + '"' + (cur === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('') + '</select>';
    };
    el.innerHTML = '<h4>📐 单元格（第 ' + (col + 1) + ' 列）</h4>'
      + '<div style="font-weight:500;font-size:12px;margin:6px 0 2px">📏 尺寸</div>'
      + row('列宽 px', '<input type="number" min="20" value="' + (isNaN(cw) ? '' : cw) + '" oninput="setCellSize(\'width\',parseInt(this.value)||40)">')
      + row('行高 px', '<input type="number" min="16" value="' + (isNaN(rh) ? '' : rh) + '" oninput="setCellSize(\'height\',parseInt(this.value)||28)">')
      + '<div style="font-weight:500;font-size:12px;margin:8px 0 2px">🎨 格式化（容器默认样式）</div>'
      + row('字体', sel2(cs.fontFamily.replace(/"/g, '').split(',')[0].trim(), [['宋体','宋体'],['黑体','黑体'],['等线','等线'],['微软雅黑','微软雅黑'],['仿宋','仿宋'],['楷体','楷体']], 'ff'))
      + row('字号', sel2(String(parseInt(cs.fontSize, 10)), [['','默认'],['9','9px'],['10.5','10.5px'],['12','12px'],['14','14px'],['16','16px']], 'fs'))
      + row('水平对齐', sel2(cs.textAlign, [['left','左对齐'],['center','居中'],['right','右对齐']], 'ta'))
      + row('垂直对齐', sel2(cs.verticalAlign, [['top','顶部'],['middle','居中'],['bottom','底部']], 'va'))
      + row('字体颜色', '<input type="color" value="' + hexOf(cs.color) + '" onchange="setCellStyle(\'fc\',this.value)">')
      + row('背景填充', '<input type="color" value="' + hexOf(cs.backgroundColor) + '" onchange="setCellStyle(\'bg\',this.value)">')
      + row('边框粗细', sel2(String(parseFloat(cs.borderTopWidth) || 0), [['0','无边框'],['0.5','细(0.5pt)'],['1','标准(1pt)'],['1.5','粗(1.5pt)'],['2','特粗(2pt)']], 'bw'))
      + row('边框颜色', '<input type="color" value="' + hexOf(cs.borderTopColor) + '" onchange="setCellStyle(\'bc\',this.value)">')
      + row('行间距', '<input type="number" min="1" step="0.5" value="' + parseFloat(cs.lineHeight) + '" oninput="setCellStyle(\'lh\',this.value)">')
      + ctlInfo
      + '<div style="font-size:11px;color:var(--sub);padding:4px 0 0;line-height:1.6">💡 双击写字 · 点左侧控件插入该格 · 点表格外取消选中</div>';
    return;
  }
  /* 🗂 P2-9 行容器模式：选中行时显示行设置 */
  if(state.selRow){
    var gap = state.selRow.style.gap || '';
    var jc = state.selRow.style.justifyContent || '';
    el.innerHTML = '<h4>🗂 行容器设置</h4>'
      + row('控件间距 px', '<input type="number" min="0" step="2" value="'+(parseInt(gap,10)||'')+'" oninput="rowProp(\'gap\',parseInt(this.value)||0)" placeholder="默认 10">')
      + row('水平对齐', '<select onchange="rowProp(\'justify\',this.value)"><option value="">默认</option><option value="center"'+(jc==='center'?' selected':'')+'>居中</option><option value="space-between"'+(jc==='space-between'?' selected':'')+'>两端对齐</option><option value="flex-end"'+(jc==='flex-end'?' selected':'')+'>右对齐</option></select>')
      + '<div style="font-size:11px;color:var(--sub);padding:4px;line-height:1.7">💡 行=并排容器：拖动控件换位、改控件「宽度」调并排比例。<br>点击控件编辑控件属性；点行外空白取消选中。</div>';
    return;
  }
  var c = state.layout.controls[state.sel];
  if(!c){ // 表单级
    el.innerHTML = '<h4>📋 表单设置</h4>'
      + row('表单名称', '<input id="pf-name" value="'+esc(state.form.name)+'" oninput="state.form.name=this.value">')
      + row('实体（数据表）', '<input id="pf-entity" value="'+esc(state.form.entity)+'" oninput="state.form.entity=this.value">')
      + row('提交按钮', '<input id="pf-submit" value="'+esc(state.form.submit_label||'保存')+'" oninput="state.form.submit_label=this.value">')
      + row('流程绑定', '<select onchange="state.form.flow_id=parseInt(this.value)||0"><option value="0">不启用（直接存草稿）</option>'+state.flows.map(function(f){ return '<option value="'+f.id+'"'+(state.form.flow_id==f.id?' selected':'')+'>'+esc(f.name)+'</option>'; }).join('')+'</select>')
      + '<div style="height:8px"></div><h4>🎨 一键美化（预设主题）</h4>'
      + '<div style="display:flex;gap:6px;margin-bottom:8px"><button class="fd-btn" style="flex:1;background:#E1F5EE;color:var(--brand)" onclick="applyTheme(\'green\')">🍃 清爽绿</button><button class="fd-btn" style="flex:1;background:#E7EFF8;color:var(--brand2)" onclick="applyTheme(\'blue\')">🌊 商务蓝</button><button class="fd-btn" style="flex:1;background:#FCF1E7;color:#993C1D" onclick="applyTheme(\'warm\')">🟠 暖橙</button></div>'
      + '<div style="height:8px"></div><h4>✨ AI 自动控件类型</h4>'
      + '<button class="fd-btn" style="width:100%;margin-bottom:8px" onclick="inferAllTypes()">按标签推断控件类型（日期→date / 金额→number…）</button>'
      + '<div style="height:8px"></div><h4>🔗 条件规则</h4><div id="rules-list"></div>'
      + '<button class="fd-btn" style="width:100%;margin-bottom:8px" onclick="addRule()">＋ 添加规则</button>'
      + '<div style="height:8px"></div><h4>💻 JS 脚本</h4><textarea id="pf-script" rows="5" spellcheck="false" style="font-family:Consolas,monospace;font-size:11px" onchange="state.layout.script=this.value">'+esc(state.layout.script||'')+'</textarea>'
      + '<div style="height:8px"></div><h4>🖨 打印版式</h4>'
      + '<button class="fd-btn" style="width:100%;margin-bottom:8px" onclick="openPrintModal()">🖨 打印设置（纸张/边距/页眉页脚/单张）</button>'
      + '<div style="font-size:11px;color:var(--sub);line-height:1.7;margin-top:6px">💡 点击画布中的控件编辑其属性。<br>脚本可用 Form API：get/set/onChange/show/hide/required/readonly/values/onSubmit + 生命周期 onMount（页面挂载后）/onResize（窗口变化）+ 公式 F.round()/F.tax()/F.sum() 等。<br>示例：<br><code style="font-size:10px">Form.onMount=function(){ Form.set(\'f_date\', new Date().toISOString().slice(0,10)); };<br>Form.onSubmit=function(){ if(!Form.get(\'f_title\')){ toast(\'标题必填\'); return false; } };</code></div>';
    renderRules();
    return;
  }
  var opts = '';
  Object.keys(state.all).forEach(function(t){ opts += '<option value="'+t+'"'+(t===c.type?' selected':'')+'>'+state.all[t].label+'</option>'; });
  var h = '<h4>🔧 控件属性（'+state.all[c.type].icon+' '+state.all[c.type].label+'）</h4>'
    + row('控件类型', '<select onchange="setCtl(\'type\',this.value)">'+opts+'</select>')
    + row('显示名', '<input value="'+esc(c.label||'')+'" oninput="setCtl(\'label\',this.value)">')
    + row('宽度', '<select onchange="setCtl(\'width\',this.value)"><option value="1/1"'+(c.width==='1/1'||!c.width?' selected':'')+'>整行</option><option value="1/2"'+(c.width==='1/2'?' selected':'')+'>1/2</option><option value="1/3"'+(c.width==='1/3'?' selected':'')+'>1/3</option><option value="2/3"'+(c.width==='2/3'?' selected':'')+'>2/3</option><option value="1/4"'+(c.width==='1/4'?' selected':'')+'>1/4</option><option value="3/4"'+(c.width==='3/4'?' selected':'')+'>3/4</option></select>');
  if(c.type !== 'divider' && c.type !== 'note' && c.type !== 'label'){
    h += row('占位符', '<input value="'+esc(c.placeholder||'')+'" oninput="setCtl(\'placeholder\',this.value)">');
    if(c.type === 'text') h += '<div class="p-row p-check"><input type="checkbox" id="pf-smart"'+(c.smart?' checked':'')+' onchange="setCtl(\'smart\',this.checked?1:0)"><label>🔍 智能检索（历史联想输入）</label></div>';
    h += '<div class="p-row p-check"><input type="checkbox" id="pf-req"'+(c.required?' checked':'')+' onchange="setCtl(\'required\',this.checked?1:0)"><label>必填</label></div>'
      + '<div class="p-row p-check"><input type="checkbox" id="pf-ro"'+(c.readonly?' checked':'')+' onchange="setCtl(\'readonly\',this.checked?1:0)"><label>只读</label></div>'
      /* 📦 实体字段属性（发布转正时固化到 field_meta） */
      + '<div style="height:8px"></div><h4>📦 实体字段</h4>'
      + row('字段名（绑定）', '<input value="'+esc(c.name||'')+'" oninput="setCtl(\'name\',this.value)" placeholder="如 f_title">')
      + row('字段描述', '<input value="'+esc(c.fd_desc||'')+'" oninput="setCtl(\'fd_desc\',this.value)" placeholder="如 客户名称（必填）">')
      + row('字段长度', '<input type="number" min="0" value="'+(c.f_len||'')+'" placeholder="0=不限" oninput="setCtl(\'f_len\',parseInt(this.value)||0)">')
      + '<div class="p-row p-check"><input type="checkbox" id="pf-uniq"'+(c.is_unique?' checked':'')+' onchange="setCtl(\'is_unique\',this.checked?1:0)"><label>🔒 唯一约束（重复值禁止）</label></div>'
      + '<div class="p-row p-check"><input type="checkbox" id="pf-code"'+(c.is_code?' checked':'')+' onchange="setCtl(\'is_code\',this.checked?1:0)"><label>📇 编码字段（单据号等）</label></div>';
  }
  /* 🎨 P0-1 可视化样式区（一源四渲全生效 · 设计即所得） */
  h += '<div style="height:8px"></div><h4>🎨 样式</h4>'
    + row('字体', '<select onchange="setCtl(\'font_family\',this.value)"><option value="">默认</option><option value="宋体,SimSun"'+((c.font_family||'').indexOf('宋体')>=0?' selected':'')+'>宋体</option><option value="黑体,SimHei"'+((c.font_family||'').indexOf('黑体')>=0?' selected':'')+'>黑体</option><option value="微软雅黑,Microsoft YaHei"'+((c.font_family||'').indexOf('微软雅黑')>=0?' selected':'')+'>微软雅黑</option><option value="楷体,KaiTi"'+((c.font_family||'').indexOf('楷体')>=0?' selected':'')+'>楷体</option><option value="仿宋,FangSong"'+((c.font_family||'').indexOf('仿宋')>=0?' selected':'')+'>仿宋</option><option value="等线,DengXian"'+((c.font_family||'').indexOf('等线')>=0?' selected':'')+'>等线</option></select>')
    + row('字号 px', '<input type="number" min="10" max="72" value="'+(c.font_size||'')+'" placeholder="默认" oninput="setCtl(\'font_size\',parseInt(this.value)||0)" style="width:70%">')
    + row('文字颜色', '<span style="display:flex;gap:4px;align-items:center"><input type="color" value="'+(c.color||'#2C2C2A')+'" onchange="setCtl(\'color\',this.value)" style="width:38px;height:26px;border:1px solid var(--line-2);border-radius:5px;padding:1px"><button type="button" onclick="setCtl(\'color\',\'\')" style="padding:3px 8px;border:1px solid var(--line-2);border-radius:5px;background:none;cursor:pointer;font-size:11px">默认</button></span>')
    + row('对齐', '<select onchange="setCtl(\'align\',this.value)"><option value="">默认</option><option value="left"'+(c.align==='left'?' selected':'')+'>左对齐</option><option value="center"'+(c.align==='center'?' selected':'')+'>居中</option><option value="right"'+(c.align==='right'?' selected':'')+'>右对齐</option></select>')
    + row('内边距 px', '<input type="number" min="0" step="2" value="'+(c.padding||'')+'" placeholder="0" oninput="setCtl(\'padding\',parseInt(this.value)||0)" style="width:70%">')
    + row('圆角 px', '<input type="number" min="0" step="2" value="'+(c.radius||'')+'" placeholder="0" oninput="setCtl(\'radius\',parseInt(this.value)||0)" style="width:70%">')
    + row('背景色', '<span style="display:flex;gap:4px;align-items:center"><input type="color" value="'+(c.bg||'var(--white)')+'" onchange="setCtl(\'bg\',this.value)" style="width:38px;height:26px;border:1px solid var(--line-2);border-radius:5px;padding:1px"><button type="button" onclick="setCtl(\'bg\',\'\')" style="padding:3px 8px;border:1px solid var(--line-2);border-radius:5px;background:none;cursor:pointer;font-size:11px">透明</button></span>')
    + row('边框', '<select onchange="setCtl(\'border\',this.value)"><option value="">无</option><option value="1px solid #E0E0DC"'+(c.border==='1px solid #E0E0DC'?' selected':'')+'>细实线</option><option value="1px dashed #C9C6BC"'+(c.border==='1px dashed #C9C6BC'?' selected':'')+'>虚线</option><option value="1.5px solid var(--success)"'+(c.border==='1.5px solid var(--success)'?' selected':'')+'>绿色强调</option><option value="1px solid var(--brand2)"'+(c.border==='1px solid var(--brand2)'?' selected':'')+'>蓝色强调</option></select>')
    + row('显示态', '<select onchange="setCtl(\'hidden_mode\',this.value)"><option value="">显示</option><option value="runtime"'+(c.hidden_mode==='runtime'?' selected':'')+'>运行时隐藏</option><option value="placeholder"'+(c.hidden_mode==='placeholder'?' selected':'')+'>隐藏（占位）</option></select>')
    + row('旋转 °', '<input type="number" min="-180" max="180" step="15" value="'+(c.rotate||0)+'" oninput="setCtl(\'rotate\',parseInt(this.value)||0)" style="width:70%">');
  /* 🎯 套打坐标（预印纸：只打数据不打线，字段钉在纸的精确 mm 位置） */
  if((state.form.design_mode||'entry') === 'overlay'){
    h += '<div style="height:8px"></div><h4>🎯 套打坐标（mm）</h4>'
      + row('X mm（距纸左边）', '<input type="number" min="0" step="0.5" value="'+(c.x_mm||'')+'" placeholder="不定位" oninput="setCtl(\'x_mm\',parseFloat(this.value)||0)">')
      + row('Y mm（距纸顶边）', '<input type="number" min="0" step="0.5" value="'+(c.y_mm||'')+'" placeholder="不定位" oninput="setCtl(\'y_mm\',parseFloat(this.value)||0)">')
      + '<div style="font-size:10.5px;color:var(--sub);line-height:1.6">打印时该字段值精确定位打印在 (X,Y) 处；表格线/边框不打印（预印纸自带）。打印设置里开启「套打坐标模式」生效。</div>';
  }
  if(c.type === 'select') h += row('选项（每行 值:标签）', '<textarea rows="4" onchange="setOpts(this.value)">'+esc((c.options||[]).map(function(x){return (x.value||x.label||'')+':'+(x.label||x.value||'');}).join('\n'))+'</textarea>') + row('字典键（可选）', '<input value="'+esc(c.dict_key||'')+'" oninput="setCtl(\'dict_key\',this.value)">') + row('数据源（form:代号:字段 引用其他表单历史值）', '<input value="'+esc(c.data_source||'')+'" placeholder="form:po-form:supplier" oninput="setCtl(\'data_source\',this.value)">');
/* 🔀 DM-S6 · 数据源统一入口（含旧 5 套迁移映射）· 颜如栅 2026-09-14 · 承老路「A) 旧 5 套 → 统一口径」
     ══════════════════════════════════════════════════════════════════════════════════
     ★★ 老路口径：枚举/树来源 = ① 本体节点 ② 数组/表字段 ③ JSON；**本体侧支持三级下钻**：节点→字段→值
     ★★ 迁移映射（自动识别旧数据 ⇒ 用户零手工迁移）：
          sync='cat:…'   ⇒ onto ｜ dict_key ⇒ dict ｜ data_source ⇒ field ｜ options[] ⇒ opts ｜ options_html ⇒ html
     ★★ 写法约束（本轮血的教训）：**不用嵌套对象字面量取值**、**字符串内不混引号** ⇒ 避免 JS 词法坑导致全页停摆。 */
  (function(){
    var __isSel = (c.type === 'select' || c.type === 'select_multi' || c.type === 'radio'
                   || c.type === 'cascade' || c.type === 'autocomplete' || c.type === 'tree' || c.type === 'onto_tree');
    if(!__isSel){ return; }
    var inferred = '';
    if(String(c.ds_type || '') !== ''){ inferred = String(c.ds_type); }
    else if(String(c.sync || '').indexOf('cat:') === 0){ inferred = 'onto'; }
    else if(String(c.dict_key || c.dict || '') !== ''){ inferred = 'dict'; }
    else if(String(c.data_source || '') !== ''){ inferred = 'field'; }
    else if((c.options || []).length){ inferred = 'opts'; }
    else if(String(c.options_html || '') !== ''){ inferred = 'html'; }
    var __lb = inferred;
    if(inferred === 'onto'){ __lb = '① 本体节点'; }
    else if(inferred === 'dict'){ __lb = '⑤ 字典'; }
    else if(inferred === 'field'){ __lb = '⑥ 字段引用'; }
    else if(inferred === 'opts'){ __lb = '④ 手填选项'; }
    else if(inferred === 'html'){ __lb = '⑦ 预生成 HTML'; }
    var legacyNote = '';
    if(String(c.ds_type || '') === '' && inferred !== ''){
      legacyNote = '<div style="font-size:10.5px;color:#8A6116;background:#FAEEDA;padding:4px 7px;border-radius:6px;margin-top:3px">旧数据·自动识别为「' + __lb + '」——选一次来源类型即完成归一</div>';
    }
    h += '<div style="font-weight:600;font-size:12px;margin:12px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">🔀 数据源（统一入口）</div>';
    h += row('🔀 来源类型', '<select onchange="setDsType(this.value)">'
      + '<option value=""' + (inferred === '' ? ' selected' : '') + '>— 未指定 —</option>'
      + '<option value="onto"' + (inferred === 'onto' ? ' selected' : '') + '>① 本体节点（分类树 / 节点下字段）</option>'
      + '<option value="arr"' + (inferred === 'arr' ? ' selected' : '') + '>② 表字段（表.字段）</option>'
      + '<option value="json"' + (inferred === 'json' ? ' selected' : '') + '>③ JSON</option>'
      + '<option value="opts"' + (inferred === 'opts' ? ' selected' : '') + '>④ 手填选项</option>'
      + '<option value="dict"' + (inferred === 'dict' ? ' selected' : '') + '>⑤ 字典（dict_meta）</option>'
      + '<option value="field"' + (inferred === 'field' ? ' selected' : '') + '>⑥ 字段引用</option>'
      + '<option value="api"' + (inferred === 'api' ? ' selected' : '') + '>⑧ API（集成中心契约）</option>'
      + '</select>' + legacyNote);
    /* 🌐 S2 2026-10-08 · API（集成中心）类型：点选契约+端点+引擎 ⇒ 产 api:<cid>.<epi>@<engine>（禁手填 URL）
       数据流：/api/form-designer/contract-apis（登录可读·只读无敏感字段）⇒ 预取进 state.contractApis ⇒ 纯点选 */
    if(inferred === 'api'){
      var apis = (state.contractApis || []);
      if(!apis.length){
        h += '<div style="font-size:10.5px;color:#8A6116;background:#FAEEDA;padding:4px 7px;border-radius:6px;margin-top:3px">⏳ 正在加载集成中心接口清单…（或接口库为空：请先在集成中心配置契约）</div>';
      } else {
        var curDs = String(c.data_source || '');
        var mApi = curDs.match(/^api:(\d+)\.(\d+)@(\w*)$/);
        var curCid = mApi ? parseInt(mApi[1], 10) : 0;
        var curEpi = mApi ? parseInt(mApi[2], 10) : -1;
        var curEng = mApi ? mApi[3] : '';
        /* 契约下拉（去重 by contract_id） */
        var seen = {}; var cOpts = '<option value="0">— 选择契约 —</option>';
        for(var ci = 0; ci < apis.length; ci++){
          var it = apis[ci];
          if(seen[it.contract_id]) continue;
          seen[it.contract_id] = true;
          cOpts += '<option value="' + it.contract_id + '"' + (curCid === it.contract_id ? ' selected' : '') + '>#' + it.contract_id + ' ' + esc(it.contract_name || '') + '</option>';
        }
        h += row('🏢 契约（系统）', '<select onchange="fdApiPickContract(this.value)">'
          + cOpts + '</select>');
        if(curCid > 0){
          var eOpts = '<option value="-1">— 选择端点 —</option>';
          var eCount = 0;
          for(var ei = 0; ei < apis.length; ei++){
            var ep2 = apis[ei];
            if(ep2.contract_id !== curCid) continue;
            eCount++;
            eOpts += '<option value="' + ep2.ep_index + '"' + (curEpi === ep2.ep_index ? ' selected' : '') + '>' + esc((ep2.method || 'GET') + ' ' + (ep2.path || '') + (ep2.entity ? ' · ' + ep2.entity : '')) + '</option>';
          }
          h += row('🔌 接口端点', '<select onchange="fdApiPickEndpoint(this.value)">'
            + eOpts + '</select>');
          if(curEpi >= 0){
            fdEngineLoadOnce();
            var engOpts = '<option value="">— 选择引擎 —</option>';
            var engs = (state.engineList || []);
            for(var gi = 0; gi < engs.length; gi++){
              var eg = engs[gi];
              if(eg.reserved) continue;
              engOpts += '<option value="' + esc(eg.key) + '"' + (curEng === eg.key ? ' selected' : '') + '>' + esc(eg.name || eg.key) + '</option>';
            }
            h += row('🛶 数据引擎', '<select onchange="fdApiPickEngine(this.value)">'
              + engOpts + '</select>');
            h += '<div style="font-size:10.5px;color:var(--sub);margin-top:3px">当前绑定：<code>' + esc(curDs) + '</code>（运行期经服务端契约代理取数·SSRF 白名单·留痕）</div>';
            /* 📥 F 线 2026-10-09 · 带参取数回填（老路拍板：自由配参数取数回填表单·一切皆配置）
               落控件 fetch_fill JSON：{trigger:'button|blur', api:'api:<cid>.<epi>@<engine>',
                 params:{<契约参数名>:'{{<表单字段名>}}'}, field_map:{<返回JSON路径>:'<表单字段名>'}, subtable:{rows_path:'返回JSON路径', map:{子表列:返回路径}}} */
            h += '<div style="font-weight:600;font-size:12px;margin:10px 0 4px;color:var(--brand);border-top:1px dashed var(--line);padding-top:8px">📥 带参取数回填（可选）</div>';
            var ff = {};
            try { ff = JSON.parse(c.fetch_fill || '{}') || {}; } catch (e) { ff = {}; }
            h += row('触发方式', '<select onchange="fdFfSet(\'trigger\',this.value)">'
              + '<option value=""' + (!ff.trigger ? ' selected' : '') + '>— 不启用 —</option>'
              + '<option value="blur"' + (ff.trigger === 'blur' ? ' selected' : '') + '>本字段失焦自动取数</option>'
              + '<option value="button"' + (ff.trigger === 'button' ? ' selected' : '') + '>旁挂「🔍 取单」按钮</option>'
              + '</select>');
            if (ff.trigger) {
              if (!ff.api) { fdFfSet('api', curDs); ff.api = curDs; }
              h += '<div style="font-size:10.5px;color:var(--sub);margin:2px 0">取数接口=上方选中的契约端点 <code>' + esc(ff.api || '') + '</code></div>';
              h += row('参数绑定（每行 参数名={{字段名}}）', '<textarea rows="3" onchange="fdFfSet(\'params\',this.value)" placeholder="po_no={{采购订单号}}&#10;domain=rd">' + esc(fdFfKvText(ff.params)) + '</textarea>');
              h += row('回填映射（每行 返回JSON路径=字段名）', '<textarea rows="3" onchange="fdFfSet(\'field_map\',this.value)" placeholder="supplier_name=供应商&#10;order_date=订单日期">' + esc(fdFfKvText(ff.field_map)) + '</textarea>');
              h += row('子表回填（每行 列名=返回路径）', '<textarea rows="3" onchange="fdFfSet(\'subtable\',this.value)" placeholder="rows_path=items&#10;物料=material&#10;数量=quantity">' + esc(fdFfSubText(ff.subtable)) + '</textarea>');
              h += '<div style="font-size:10.5px;color:var(--sub)">回填值旁自动标注来源（契约+时间·来源不可猜）；回填后人可改再保存。</div>';
            }
          } else {
            h += '<div style="font-size:10.5px;color:var(--sub);margin-top:3px">先选接口端点（' + eCount + ' 个可选·仅 GET 只读接口会放行）</div>';
          }
        } else {
          h += '<div style="font-size:10.5px;color:var(--sub);margin-top:3px">先选契约（接口清单来自集成中心 · ' + apis.length + ' 个端点）</div>';
        }
      }
    } else if(inferred === 'onto'){
      h += row('① 本体节点', '<input value="' + esc(c.ds_node || '') + '" oninput="setCtl(\'ds_node\',this.value)" placeholder="节点编码，如 EXT_CUS_03">');
      h += row('② 节点下字段', '<input value="' + esc(c.ds_field || '') + '" oninput="setCtl(\'ds_field\',this.value)" placeholder="字段编码，如 typical_demand_products">');
      h += row('🧬 本体 domain', '<input value="' + esc(c.ds_ref || '') + '" oninput="setCtl(\'ds_ref\',this.value)" placeholder="留空=不限">');
      h += '<div style="font-size:10.5px;color:var(--sub);margin-top:3px">③ 值类型自动识别 array / json / enum / table（取 cat_field.json_config）</div>';
    } else if(inferred === 'arr'){
      h += row('📋 表.字段', '<input value="' + esc(c.ds_ref || '') + '" oninput="setCtl(\'ds_ref\',this.value)" placeholder="如 cat_category.category_type">');
    } else if(inferred === 'json'){
      h += row('📦 JSON', '<textarea rows="3" onchange="setCtl(\'ds_ref\',this.value)">' + esc(c.ds_ref || '') + '</textarea>');
    } else if(inferred === 'dict'){
      h += row('📚 字典键', '<input value="' + esc(c.dict_key || c.dict || '') + '" oninput="setCtl(\'dict_key\',this.value)">');
    } else if(inferred === 'field'){
      h += row('🔗 字段引用', '<input value="' + esc(c.data_source || '') + '" oninput="setCtl(\'data_source\',this.value)">');
    } else if(inferred === 'opts'){
      h += row('✍ 选项（每行 值:标签）', '<textarea rows="4" onchange="setOpts(this.value)">' + esc((c.options || []).map(function(x){ return (x.value || x.label || '') + ':' + (x.label || x.value || ''); }).join('\n')) + '</textarea>');
    }
  })();
  
  /* P0-2 新控件类型特定配置 */
  if(c.type === 'multi_select' || c.type === 'segment' || c.type === 'autocomplete') h += row('选项（每行 值:标签）', '<textarea rows="4" onchange="setOpts(this.value)">'+esc((c.options||[]).map(function(x){return (x.value||x.label||'')+':'+(x.label||x.value||'');}).join('\n'))+'</textarea>');
  if(c.type === 'tree') h += row('树形选项（#开头=分组名）', '<textarea rows="5" onchange="setTreeOpts(this.value)">'+esc(treeToText(c.options||[]))+'</textarea>');
  if(c.type === 'steps') h += row('步骤（每行一步）', '<textarea rows="4" onchange="setCtl(\'steps\',this.value.split(\'\\n\').filter(Boolean))">'+esc((c.steps||[]).join('\n'))+'</textarea>');
  if(c.type === 'progress') h += row('百分比', '<input type="number" min="0" max="100" value="'+(c.percent||60)+'" oninput="setCtl(\'percent\',parseInt(this.value)||0)">');
  if(c.type === 'icon') h += row('图标（emoji）', '<input value="'+esc(c.icon_name||'⭐')+'" oninput="setCtl(\'icon_name\',this.value)">');
  if(c.type === 'tabs') h += row('页签名（每行一个）', '<textarea rows="3" onchange="setCtl(\'tabs\',this.value.split(\'\\n\').filter(Boolean))">'+esc((c.tabs||['页签一','页签二']).join('\n'))+'</textarea>');
  if(c.type === 'card' || c.type === 'collapse') h += row('容器标题', '<input value="'+esc(c.title||'')+'" oninput="setCtl(\'title\',this.value)">');
  if(c.type === 'color') h += row('默认颜色', '<input type="color" value="'+(c.value||'var(--success)')+'" onchange="setCtl(\'value\',this.value)">');
  if(c.type === 'barcode' || c.type === 'qrcode') h += row('码内容', '<input value="'+esc(c.text||'{{doc.code}}')+'" oninput="setCtl(\'text\',this.value)"><div style="font-size:10px;color:var(--sub)">支持 {{doc.code}} {{doc.id}} {{date}}</div>');
  if(c.type === 'radio' || c.type === 'select_multi') h += row('选项（每行 值:标签）', '<textarea rows="4" onchange="setOpts(this.value)">'+esc((c.options||[]).map(function(x){return (x.value||x.label||'')+':'+(x.label||x.value||'');}).join('\n'))+'</textarea>');
  if(c.type === 'mark') h += row('标记文本', '<input value="'+esc(c.mark_text||'')+'" oninput="setCtl(\'mark_text\',this.value)">') + row('类型', '<select onchange="setCtl(\'mark_type\',this.value)"><option value="info"'+(c.mark_type==='info'?' selected':'')+'>信息(蓝)</option><option value="success"'+(c.mark_type==='success'?' selected':'')+'>成功(绿)</option><option value="warn"'+(c.mark_type==='warn'?' selected':'')+'>警告(黄)</option><option value="danger"'+(c.mark_type==='danger'?' selected':'')+'>危险(红)</option></select>');
  if(c.type === 'link') h += row('链接地址', '<input value="'+esc(c.href||'')+'" oninput="setCtl(\'href\',this.value)">') + row('链接文本', '<input value="'+esc(c.link_text||'')+'" oninput="setCtl(\'link_text\',this.value)">');
  if(c.type === 'icon_input') h += row('图标（emoji）', '<input value="'+esc(c.icon||'🔍')+'" oninput="setCtl(\'icon\',this.value)">');
  if(c.type === 'dialog' || c.type === 'drawer') h += row('按钮文本', '<input value="'+esc(c.btn_text||'')+'" oninput="setCtl(\'btn_text\',this.value)">') + row('标题', '<input value="'+esc(c.title||'')+'" oninput="setCtl(\'title\',this.value)">');
  if(c.type === 'number') h += row('最小/最大/步长', '<input value="'+esc(c.min||'')+'" placeholder="min" style="width:32%;display:inline-block" oninput="setCtl(\'min\',this.value)"><input value="'+esc(c.max||'')+'" placeholder="max" style="width:32%;display:inline-block" oninput="setCtl(\'max\',this.value)"><input value="'+esc(c.step||'')+'" placeholder="step" style="width:32%;display:inline-block" oninput="setCtl(\'step\',this.value)">');
  if(c.type === 'textarea') h += row('行数', '<input type="number" value="'+(c.rows||3)+'" oninput="setCtl(\'rows\',parseInt(this.value)||3)">');
  if(c.type === 'rating') h += row('最大星级', '<input type="number" value="'+(c.max||5)+'" oninput="setCtl(\'max\',parseInt(this.value)||5)">');
  if(c.type === 'slider') h += row('最小/最大', '<input value="'+(c.min||0)+'" style="width:48%;display:inline-block" oninput="setCtl(\'min\',parseInt(this.value)||0)"><input value="'+(c.max||100)+'" style="width:48%;display:inline-block" oninput="setCtl(\'max\',parseInt(this.value)||100)">');
  if(c.type === 'note' || c.type === 'label') h += row('内容', '<textarea rows="3" onchange="setCtl(\'text\',this.value)">'+esc(c.text||'')+'</textarea>');
  if(c.type === 'subtable') h += row('列定义（'+((c.columns||[]).length)+' 列）', '<button class="fd-btn" style="width:100%" onclick="openSubCols()">🗂 编辑列（名称/标签/类型/宽度/必填/计算式/合计）</button>')
    + row('🗄 独立表名（空=内嵌存）', '<input type="text" value="'+esc(c.table||'')+'" oninput="setCtl(\'table\',this.value)" placeholder="如 po_items（主子表模式，自动建表存行）">')
    + row('🧮 汇总位置', '<select onchange="setCtl(\'sum_pos\',this.value)"><option value="bottom"'+(c.sum_pos==='bottom'||!c.sum_pos?' selected':'')+'>底部</option><option value="top"'+(c.sum_pos==='top'?' selected':'')+'>表头顶部</option><option value="page"'+(c.sum_pos==='page'?' selected':'')+'>每页小计（打印分页）</option></select>')
    + row('📐 最大高度（px，0=不限）', '<input type="number" min="0" step="20" value="'+(c.max_height||360)+'" oninput="setCtl(\'max_height\',parseInt(this.value)||0)" title="行数多时表格超高自动滚动，不再拉长页面">')
    + row('📄 每页行数（0=不分页）', '<input type="number" min="0" step="5" value="'+(c.page_size||0)+'" oninput="setCtl(\'page_size\',parseInt(this.value)||0)" title="超过每页行数自动分页显示；打印时始终全量多页渲染、行不截断">')
    + row('📏 行高（px，0=自动）', '<input type="number" min="0" step="4" value="'+(c.row_height||0)+'" oninput="setCtl(\'row_height\',parseInt(this.value)||0)" title="单元格固定高度（行高），一源四渲全生效">')
    + row('🚦 最大行数（0=不限）', '<input type="number" min="0" step="50" value="'+(c.max_rows||500)+'" oninput="setCtl(\'max_rows\',parseInt(this.value)||0)" title="行数上限，超限拦截防卡顿">')
    + '<div style="font-size:11px;color:var(--gray-3);background:#F5F3EE;padding:6px 9px;border-radius:6px;margin-bottom:6px">🖨 打印：行多自动多页渲染、行不截断、表头每页重复；「每页小计」按每页行数分块打印，页尾出小计、末页出总计。</div>';
  if(c.type === 'reference') h += row('引用类型', '<select onchange="setCtl(\'ref_type\',this.value)"><option value="form"'+(c.ref_type==='form'?' selected':'')+'>表单单据</option><option value="kb"'+(c.ref_type==='kb'?' selected':'')+'>知识库</option><option value="report"'+(c.ref_type==='report'?' selected':'')+'>报表</option></select>')
    + row('引用来源（表单代号/库）', '<input value="'+esc(c.ref_source||'')+'" placeholder="如 po-form / kb / report" oninput="setCtl(\'ref_source\',this.value)">')
    + '<div class="p-row p-check"><input type="checkbox" id="pf-multi"'+(c.multi?' checked':'')+' onchange="setCtl(\'multi\',this.checked?1:0)"><label>允许多个引用</label></div>';
  h += '<div style="height:10px"></div><button class="fd-del-btn" onclick="delCtl(state.sel)">🗑 删除控件</button>';
  el.innerHTML = h;
}
function row(label, inner){ return '<div class="p-row"><label>'+label+'</label>'+inner+'</div>'; }

/* ═══ 条件规则编辑器 ═══ */
function ctlOpts(sel){
  var o = '<option value="">—</option>';
  Object.keys(state.layout.controls).forEach(function(k){
    var c = state.layout.controls[k]; var n = c.name || k;
    o += '<option value="'+n+'"'+(n===sel?' selected':'')+'>'+esc(c.label||n)+'</option>';
  });
  return o;
}
function opOpts(sel){
  var ops = [['eq','等于'],['neq','不等于'],['gt','大于'],['lt','小于'],['contains','包含'],['empty','为空'],['not_empty','非空']];
  return ops.map(function(x){ return '<option value="'+x[0]+'"'+(x[0]===sel?' selected':'')+'>'+x[1]+'</option>'; }).join('');
}
function actOpts(sel){
  var acts = [['show','显示'],['hide','隐藏'],['required','必填'],['readonly','只读'],['disabled','禁用'],['set_value','赋值为'],['clear_value','清空']];
  return acts.map(function(x){ return '<option value="'+x[0]+'"'+(x[0]===sel?' selected':'')+'>'+x[1]+'</option>'; }).join('');
}
function renderRules(){
  var box = document.getElementById('rules-list'); if(!box) return;
  box.innerHTML = '';
  (state.layout.rules||[]).forEach(function(r, i){
    box.innerHTML += '<div class="p-row" style="border:1px solid var(--line);border-radius:8px;padding:8px;margin-bottom:6px;font-size:11px">'
      + '<div style="margin-bottom:5px">当 <select onchange="updRule('+i+',\'wf\',this.value)">'+ctlOpts(r.when.field)+'</select>'
      + ' <select onchange="updRule('+i+',\'op\',this.value)">'+opOpts(r.when.op)+'</select>'
      + ' <input value="'+esc(r.when.value||'')+'" style="width:60px;display:inline-block" onchange="updRule('+i+',\'wv\',this.value)"></div>'
      + '<div>→ <select onchange="updRule('+i+',\'ta\',this.value)">'+actOpts(r.then.action)+'</select>'
      + ' <select onchange="updRule('+i+',\'tg\',this.value)">'+ctlOpts(r.then.target)+'</select>'
      + (r.then.action==='set_value' ? ' <input value="'+esc(r.then.value||'')+'" placeholder="赋值" style="width:70px;display:inline-block" onchange="updRule('+i+',\'tv\',this.value)">' : '')
      + ' <b onclick="delRule('+i+')" style="color:var(--red-2);cursor:pointer">✕</b></div></div>';
  });
  if(!(state.layout.rules||[]).length) box.innerHTML = '<div style="font-size:11px;color:var(--sub);padding:4px">暂无规则（如：当「走审批」= 是 → 显示「审批人」）</div>';
}
function addRule(){
  var names = Object.keys(state.layout.controls);
  if(!names.length){ toast('请先添加控件'); return; }
  var a = names[0], b = names[names.length>1?1:0];
  state.layout.rules.push({ when:{ field:state.layout.controls[a].name||a, op:'eq', value:'' }, then:{ action:'show', target:state.layout.controls[b].name||b } });
  renderRules();
}
function updRule(i, k, v){
  if(!state.layout.rules[i]) return;
  if(k==='wf') state.layout.rules[i].when.field = v;
  else if(k==='op') state.layout.rules[i].when.op = v;
  else if(k==='wv') state.layout.rules[i].when.value = v;
  else if(k==='ta') state.layout.rules[i].then.action = v;
  else if(k==='tg') state.layout.rules[i].then.target = v;
  else if(k==='tv') state.layout.rules[i].then.value = v;
  renderRules();
}
function delRule(i){ state.layout.rules.splice(i,1); renderRules(); }

/* ═══ F8：主题美化 + AI 类型推断 ═══ */
var FD_THEMES = {
  green: '.form-sections .field-label{color:var(--brand);font-weight:600}.f-section{border-color:#B9E3D5!important}.f-section legend{color:var(--brand)}.f-ctl-cell .inp:focus,.f-ctl-cell .sel:focus{border-color:var(--brand)!important;outline:none}',
  blue: '.form-sections .field-label{color:var(--brand2);font-weight:600}.f-section{border-color:#B9D2EE!important}.f-section legend{color:var(--brand2)}.f-ctl-cell .inp:focus,.f-ctl-cell .sel:focus{border-color:var(--brand2)!important;outline:none}',
  warm: '.form-sections .field-label{color:#993C1D;font-weight:600}.f-section{border-color:#F0C9A8!important}.f-section legend{color:#993C1D}.f-ctl-cell .inp:focus,.f-ctl-cell .sel:focus{border-color:#993C1D!important;outline:none}'
};
function applyTheme(t){ state.layout.css = FD_THEMES[t] || ''; document.getElementById('t-stat').textContent = '🎨 主题已应用（保存后生效）'; }
function inferAllTypes(){
  var changed = 0;
  Object.keys(state.layout.controls).forEach(function(k){
    var c = state.layout.controls[k];
    var t = inferTypeJS(c.label || k);
    if(t && t !== c.type && state.all[t]){ c.type = t; changed++; }
  });
  renderCanvas(); renderProp();
  document.getElementById('t-stat').textContent = '✨ 已推断 ' + changed + ' 个控件类型（' + Object.keys(state.layout.controls).length + ' 个控件）';
}
function inferTypeJS(label){
  var l = String(label||'');
  var rules = [
    [/(日期时间)/,'datetime'],[/(日期|时间)/,'date'],
    [/(金额|单价|总价|价格|成本|数量|重量|体积|百分比|比例|得分|分数)/,'number'],
    [/(是否|有无|启用|停用|完成|通过|同意|激活|冻结)/,'bool'],
    [/(说明|备注|描述|内容|意见|批复|正文|详情|原因|总结|简介|介绍)/,'textarea'],
    [/(附件|文件|文档|合同|图纸)/,'file'],
    [/(图片|照片|图|头像)/,'image'],
    [/(评分|星级|评价)/,'rating'],
    [/(类别|类型|状态|部门|性别|等级|阶段|方式|渠道|来源)/,'select']
  ];
  for(var i=0;i<rules.length;i++){ if(rules[i][0].test(l)) return rules[i][1]; }
  return '';
}
function setCtl(k, v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c[k] = v;
  renderCanvas();
}
/* 🌐 S2 · API 数据源三级点选 setter（契约→端点→引擎 ⇒ 产 api:<cid>.<epi>@<engine>）
   口径：产出物 = data_source 字符串（B.10.6 数据非代码）；禁手填 URL */
function fdApiLoadOnce(){
  if(state.contractApis) return; /* 已加载/已尝试 */
  fetch('/api/form-designer/contract-apis').then(function(r){ return r.json(); }).then(function(j){
    if(j && j.ok === false){ console.warn('[fd-api] 接口清单加载失败：', j.error || j); state.contractApis = []; renderProp(); return; }
    state.contractApis = (j && j.rows) || [];
    renderProp();
  }).catch(function(e){ console.warn('[fd-api] 接口清单请求异常：', e); state.contractApis = []; renderProp(); });
}
function fdEngineLoadOnce(){
  if(state.engineList) return;
  fetch('/api/form-designer/engine-list').then(function(r){ return r.json(); }).then(function(j){
    if(j && j.ok === false){ console.warn('[fd-api] 引擎清单加载失败：', j.error || j); state.engineList = []; renderProp(); return; }
    state.engineList = (j && j.rows) || [];
    renderProp();
  }).catch(function(e){ console.warn('[fd-api] 引擎清单请求异常：', e); state.engineList = []; renderProp(); });
}
function fdApiPickContract(v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  /* 换契约 = 清空端点选择（引擎也重选），data_source 置回 api:cid.未选@未选 由后续两步补全 */
  c.ds_type = 'api';
  c.data_source = 'api:' + String(parseInt(v, 10) || 0) + '.0@';
  renderCanvas(); renderProp();
}
function fdApiPickEndpoint(v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var m = String(c.data_source || '').match(/^api:(\d+)\.(-?\d+)@(.*)$/);
  var cid = m ? m[1] : '0';
  c.ds_type = 'api';
  c.data_source = 'api:' + cid + '.' + String(parseInt(v, 10) || 0) + '@';
  renderCanvas(); renderProp();
}
function fdApiPickEngine(v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var m = String(c.data_source || '').match(/^api:(\d+)\.(-?\d+)@/);
  if(!m){ return; }
  c.ds_type = 'api';
  c.data_source = 'api:' + m[1] + '.' + m[2] + '@' + String(v || '');
  /* 📥 F 线：fetch_fill.api 跟随主绑定（若已启用带参回填） */
  try { var ff = JSON.parse(c.fetch_fill || '{}') || {}; if (ff.trigger) { ff.api = c.data_source; c.fetch_fill = JSON.stringify(ff); } } catch (e) {}
  renderCanvas(); renderProp();
}
/* 📥 F 线 · 带参回填配置 setter（fetch_fill JSON 增改；产出物=控件配置数据·B.10.6） */
function fdFfSet(k, v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var ff = {};
  try { ff = JSON.parse(c.fetch_fill || '{}') || {}; } catch (e) { ff = {}; }
  if (k === 'trigger') {
    ff.trigger = String(v || '');
    if (ff.trigger && !ff.api) { ff.api = String(c.data_source || ''); }
    if (!ff.trigger) { ff = {}; }  /* 关闭=整块清空（不留半配状态） */
  } else if (k === 'params' || k === 'field_map') {
    var obj = {};
    String(v || '').split('\n').forEach(function(line){
      var i = line.indexOf('='); if (i <= 0) return;
      var key = line.slice(0, i).trim(), val = line.slice(i + 1).trim();
      if (key) obj[key] = val;
    });
    ff[k] = obj;
  } else if (k === 'subtable') {
    var st = {}, first = true;
    String(v || '').split('\n').forEach(function(line){
      var i = line.indexOf('='); if (i <= 0) return;
      var key = line.slice(0, i).trim(), val = line.slice(i + 1).trim();
      if (!key) return;
      if (first && key === 'rows_path') { st.rows_path = val; first = false; return; }
      first = false;
      st[key] = val;
    });
    ff.subtable = st;
  }
  c.fetch_fill = Object.keys(ff).length ? JSON.stringify(ff) : '';
  renderCanvas(); renderProp();
}
/* fetch_fill 对象 ↔ 文本行（设计器展示用） */
function fdFfKvText(obj){
  obj = obj || {};
  return Object.keys(obj).map(function(k){ return k + '=' + obj[k]; }).join('\n');
}
function fdFfSubText(st){
  st = st || {};
  var lines = [];
  if (st.rows_path) lines.push('rows_path=' + st.rows_path);
  Object.keys(st).forEach(function(k){ if (k !== 'rows_path') lines.push(k + '=' + st[k]); });
  return lines.join('\n');
}

/* 🔀 DM-S6 数据源统一入口 setter（颜如栅 2026-09-14）
   ★ ① 写 `ds_type`（标记已归一）② onto 类型时自动生成 `sync='cat:domain:'`（复用既有 cat: 通径 ⇒ 运行期零改动）
   ★ 兼容：切到别类**不清除旧键**（options/dict_key/data_source 保留 ⇒ 可回退、数据不丢） */
function setDsType(v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.ds_type = String(v || '');
  if(c.ds_type === 'onto'){ c.sync = 'cat:' + String(c.ds_ref || '') + ':'; }
  /* 🌐 S2 2026-10-08：切到 API 类型时预取契约接口清单（一次/会话·失败可见化 #1276） */
  if(c.ds_type === 'api'){ fdApiLoadOnce(); }
  renderCanvas(); renderProp();
}
/* 🌐 S2 · API 数据源三级点选 setter（契约→端点→引擎 ⇒ 产 api:<cid>.<epi>@<engine>）
   口径：产出物 = data_source 字符串（B.10.6 数据非代码）；禁手填 URL */

function setOpts(txt){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.options = txt.split('\n').filter(function(l){return l.trim();}).map(function(l){
    var i = l.indexOf(':'); var val = i>=0?l.slice(0,i).trim():l.trim(); var lab = i>=0?l.slice(i+1).trim():l.trim();
    return { value: val, label: lab };
  });
  renderCanvas();
}
function setTreeOpts(txt){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var grp = null; c.options = [];
  txt.split('\n').forEach(function(l){
    l = l.trim(); if(!l) return;
    if(l.charAt(0)==='#'){ grp = { label: l.slice(1).trim(), children: [] }; c.options.push(grp); return; }
    var i = l.indexOf(':'); var v=(i>=0?l.slice(0,i):l).trim(), lb=(i>=0?l.slice(i+1):l).trim();
    var it = { value: v, label: lb };
    if(grp) grp.children.push(it); else c.options.push(it);
  });
  renderCanvas();
}
function treeToText(opts){
  var lines = [];
  opts.forEach(function(o){
    if(o.children && o.children.length){ lines.push('#'+o.label); o.children.forEach(function(ch){ lines.push((ch.value||'')+':'+(ch.label||'')); }); }
    else lines.push((o.value||'')+':'+(o.label||''));
  });
  return lines.join('\n');
}
function setSubCols(txt){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.columns = txt.split('\n').filter(function(l){return l.trim();}).map(function(l){
    var i = l.indexOf(':'); return { name: (i>=0?l.slice(0,i):l).trim(), label: (i>=0?l.slice(i+1):l).trim() };
  });
  renderCanvas();
}
/* 🗂 S3 子表列编辑器弹窗（名称/标签/类型/宽度/必填/计算式/合计） */
function openSubCols(){
  var c = state.layout.controls[state.sel]; if(!c) return;
  var mk='<div id="sc-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:121"><div style="background:var(--white);border-radius:14px;padding:18px;width:900px;max-height:88vh;overflow:auto">';
  mk+='<div style="display:flex;align-items:center;gap:10px;margin-bottom:12px"><h3 style="margin:0;font-size:15px">🗂 子表列定义</h3><span style="font-size:11px;color:var(--sub)">列名=数据字段键 · 类型选「自动计算」需填计算式（如 qty*price）</span><span style="flex:1"></span>';
  mk+='<button onclick="document.getElementById(\'sc-modal\').remove()" style="padding:6px 14px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer;font-size:12px">完成</button></div>';
  mk+='<table style="width:100%;border-collapse:collapse"><thead><tr>';
  ['列名','标签','类型','宽度px','必填','计算式','合计',''].forEach(function(t){ mk+='<th style="text-align:left;padding:6px;font-size:11px;color:var(--sub)">'+t+'</th>'; });
  mk+='</tr></thead><tbody id="sc-body">';
  (c.columns||[]).forEach(function(x,ci){ mk+=subColRowEdit(ci,x); });
  mk+='</tbody></table>';
  mk+='<button onclick="addSubColEdit()" style="margin-top:8px;padding:5px 14px;border:1px dashed #85B7EB;color:var(--brand2);border-radius:6px;background:none;cursor:pointer;font-size:12px">＋ 添加列</button>';
  mk+='<div style="margin-top:10px;padding:8px 10px;background:#FAEEDA;border-radius:8px;font-size:11px;color:#8A6116">💡 计算列自动算（只读）；勾选「合计」在汇总位显示（底部/顶部/每页小计按上面的「汇总位置」）。</div>';
  mk+='</div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
}
function subColRowEdit(ci,x){
  var t='<tr style="border-bottom:1px solid var(--line)">';
  t+='<td style="padding:4px"><input value="'+esc(x.name||'')+'" onchange="scSet('+ci+',\'name\',this.value)" style="width:80px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
  t+='<td style="padding:4px"><input value="'+esc(x.label||'')+'" onchange="scSet('+ci+',\'label\',this.value)" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
  t+='<td style="padding:4px"><select onchange="scSet('+ci+',\'type\',this.value)" style="padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px">'+['text','number','date','calc'].map(function(tp){return '<option value="'+tp+'"'+(x.type===tp||(!x.type&&tp==='text')?' selected':'')+'>'+({text:'文本',number:'数字',date:'日期',calc:'自动计算'}[tp])+'</option>';}).join('')+'</select></td>';
  t+='<td style="padding:4px"><input type="number" min="0" step="10" value="'+(x.width||0)+'" onchange="scSet('+ci+',\'width\',parseInt(this.value)||0)" style="width:64px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
  t+='<td style="padding:4px;text-align:center"><input type="checkbox" '+(x.required?'checked':'')+' onchange="scSet('+ci+',\'required\',this.checked?1:0)" style="cursor:pointer"></td>';
  t+='<td style="padding:4px"><input value="'+esc(x.expr||'')+'" onchange="scSet('+ci+',\'expr\',this.value)" placeholder="如 qty*price" style="width:110px;padding:5px;border:1px solid var(--line-2);border-radius:6px;font-size:12px"></td>';
  t+='<td style="padding:4px;text-align:center"><input type="checkbox" '+(x.sum?'checked':'')+' onchange="scSet('+ci+',\'sum\',this.checked?1:0)" style="cursor:pointer"></td>';
  t+='<td style="padding:4px"><button onclick="rmSubColEdit('+ci+')" style="padding:3px 10px;border:1px solid #F09595;color:var(--red-2);border-radius:6px;background:none;cursor:pointer;font-size:11px">删</button></td>';
  return t+'</tr>';
}
function scSet(ci,k,v){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.columns[ci] = c.columns[ci] || {};
  c.columns[ci][k] = v;
  renderCanvas();
}
function addSubColEdit(){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.columns.push({name:'f'+(c.columns.length+1), label:'新列', type:'text', width:140});
  var mk=''; c.columns.forEach(function(x,ci){ mk+=subColRowEdit(ci,x); });
  document.getElementById('sc-body').innerHTML = mk;
  renderCanvas();
}
function rmSubColEdit(ci){
  var c = state.layout.controls[state.sel]; if(!c) return;
  c.columns.splice(ci,1);
  var mk=''; c.columns.forEach(function(x,ci2){ mk+=subColRowEdit(ci2,x); });
  document.getElementById('sc-body').innerHTML = mk;
  renderCanvas();
}

/* ═══ 模式切换（拖拽 / 模板 / 源码） ═══ */
function switchMode(m){
  document.querySelectorAll('.fd-m-btn').forEach(function(b){ b.classList.toggle('on', b.getAttribute('data-m')===m); });
  var canvas = document.getElementById('canvas'), sp = document.getElementById('source-panel'), tp = document.getElementById('template-panel');
  canvas.style.display = m==='design' ? '' : 'none';
  sp.classList.toggle('hidden', m!=='source');
  tp.classList.toggle('hidden', m!=='template');
  if(m==='source') document.getElementById('source-ta').value = state.layout.html || '';
  if(m==='template') document.getElementById('template-ta').value = '';
}
/** 锚点同步：html 锚点缺失的控件自动补默认（text），多余控件清理 */
function syncAnchors(){
  var anchors = [];
  (state.layout.html||'').replace(/data-ctl="([^"]+)"/g, function(_, c){ anchors.push(c); });
  var next = {};
  anchors.forEach(function(c){
    if(state.layout.controls[c]) next[c] = state.layout.controls[c];
    else next[c] = Object.assign({}, state.all.text.default, { type:'text', label:c });
  });
  state.layout.controls = next;
}
/** 源码 → 应用 */
function applySource(){
  state.layout.html = document.getElementById('source-ta').value;
  syncAnchors();
  switchMode('design');
  renderCanvas(); renderProp();
  document.getElementById('t-stat').textContent = '✅ 源码已应用：' + Object.keys(state.layout.controls).length + ' 控件';
}
/** 清洗 Word HTML（mso 垃圾标签 + 条件注释 + 冗余命名空间 + 单引号兼容） */
/** 清洗 Word HTML（参考 Dean Allen ms-word-html-cleaner 的系统化思路 + 纸面保真白名单）
 *  原则：表格结构/宽度/高度/边框/字体/对齐 全保留（线下单据原样），mso 垃圾全清 */
function cleanHtml(h){
  // ① body 提取（去 head/style/script 等 Word 文档壳）
  var bm = h.match(/<body[^>]*>([\s\S]*?)<\/body>/i);
  if(bm){ h = bm[1]; }
  // ② style/script 定义块删除（Word 的 MsoNormal 等样式定义无用，行内样式已保留）
  h = h.replace(/<style[^>]*>[\s\S]*?<\/style>/gi, '')
       .replace(/<script[^>]*>[\s\S]*?<\/script>/gi, '')
       .replace(/<head[^>]*>[\s\S]*?<\/head>/gi, '');
  // ③ 条件注释 + o:/v:/w:/m: 命名空间标签
  h = h.replace(/<!--\[if[^]*?<!\[endif\]-->/g, '')
       .replace(/<[ovwm]:[^>]*>[\s\S]*?<\/[ovwm]:[^>]*>/gi, '')
       .replace(/<\/?[ovwm]:[^>]*>/gi, '');
  // ④ 属性级 mso/class 清理（双引号 + 单引号 + 无引号）
  h = h.replace(/\s(mso-[a-z-]+|class="Mso[a-zA-Z]*")="[^"]*"/gi, '')
       .replace(/\s(mso-[a-z-]+|class='Mso[a-zA-Z]*')='[^']*'/gi, '')
       .replace(/\sclass=Mso\w*/gi, '')
       .replace(/\sclass=(?:Mso[a-zA-Z]+|GramE)/gi, '');
  // ⑤ style 内 mso 段删除（Word 专有）
  h = h.replace(/mso-[^;"']*;?/gi, '');
  // ⑥ style 值白名单清洗：只保留纸面样式（宽高/边框/间距/字体/对齐），其余删除
  var KEEP_STYLE = /^(width|height|border|margin|padding|text-align|font-size|font-family|font-weight|vertical-align|line-height|background|word-break|white-space)(-[a-z]+)?$/i;
  h = h.replace(/(style=["'])([^"']*)(["'])/gi, function(a, p1, p2, p3){
    var kept = p2.split(';').map(function(seg){
      var k = (seg.split(':')[0] || '').trim().toLowerCase();
      return k && KEEP_STYLE.test(k) ? seg.trim() : '';
    }).filter(Boolean).join(';');
    return kept ? p1 + kept + p3 : '';
  });
  // ⑦ Word 单元格窄边距 → 统一 2px（纸面排版紧凑）
  h = h.replace(/padding:0cm 5\.4pt 0cm 5\.4pt/gi, 'padding:2px 4px');
  // ⑧ 空标签清理（空 p/span/div）
  h = h.replace(/<span[^>]*>\s*<\/span>/gi, '')
       .replace(/<p[^>]*>\s*<\/p>/gi, '')
       .replace(/<div[^>]*>\s*<\/div>/gi, '')
       .replace(/<o:p>\s*<\/o:p>/gi, '');
  // ⑨ span 标签全删（Word span 均为 GramE/语言/mso 标记垃圾；字号等关键样式在 p/td 层级已由白名单保留）
  h = h.replace(/<\/?span[^>]*>/gi, '');
  // ⑩ 表格锁定布局：table-layout:fixed 让列宽严格按 td width 渲染
  h = h.replace(/<table\b([^>]*?)>/gi, function(m, attrs){
    if(/table-layout\s*:/i.test(attrs)) return m;
    if(/(style=['"])([^'"]*)(['"])/i.test(attrs)){
      return m.replace(/(style=['"])([^'"]*)(['"])/i, function(a, p1, p2, p3){
        var sep = p2 && !/;\s*$/.test(p2) ? ';' : '';
        return p1 + p2 + sep + 'table-layout:fixed;' + p3;
      });
    }
    return m.replace(/>\s*$/, ' style="table-layout:fixed">');
  });
  // ⑪ 空白归一
  return h.replace(/\s{2,}/g, ' ');
}
/** 模板 → 导入为画布 */
function importTemplate(){
  var h = document.getElementById('template-ta').value;
  if(!h.trim()){ toast('请粘贴 HTML 模板'); return; }
  state.layout.html = cleanHtml(h);
  syncAnchors();
  switchMode('design');
  renderCanvas(); renderProp();
  document.getElementById('t-stat').textContent = '📥 模板已导入：' + Object.keys(state.layout.controls).length + ' 控件锚点（可拖拽补充）';
}

/* ═══ 🖨 打印设置（S1：纸张/边距/页眉页脚/单张打印） ═══ */
function openPrintModal(){
  var c = state.form.print_config || (state.form.print_config = {});
  var mk='<div id="pm-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;z-index:120"><div style="background:var(--white);border-radius:14px;padding:20px;width:560px;max-height:88vh;overflow:auto">';
  mk+='<div style="display:flex;align-items:center;margin-bottom:14px"><h3 style="margin:0;font-size:15px">🖨 打印版式设置</h3><span style="flex:1"></span><button onclick="document.getElementById(\'pm-modal\').remove()" style="padding:4px 10px;border:none;background:none;cursor:pointer;font-size:16px;color:#999">×</button></div>';
  mk+='<div style="display:flex;gap:10px;margin-bottom:10px"><div style="flex:1"><label style="font-size:11px;color:var(--sub)">纸张</label><select id="pm-paper" onchange="pmPaper(this.value)" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px">'
    + [['a4','A4（210×297mm）'],['a5','A5（148×210mm）'],['voucher','凭证纸（240×140mm）'],['triplex','三联打印纸（241×279mm）'],['custom','自定义']]
    .map(function(p){ return '<option value="'+p[0]+'"'+(c.paper===p[0]?' selected':'')+'>'+p[1]+'</option>'; }).join('')+'</select></div>';
  mk+='<div><label style="font-size:11px;color:var(--sub)">方向</label><select id="pm-orient" style="width:110px;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px">'
    + '<option value="portrait"'+(c.orientation!=='landscape'?' selected':'')+'>纵向</option><option value="landscape"'+(c.orientation==='landscape'?' selected':'')+'>横向</option></select></div></div>';
  mk+='<div id="pm-custom" style="display:'+(c.paper==='custom'?'flex':'none')+';gap:10px;margin-bottom:10px">'
    + '<div><label style="font-size:11px;color:var(--sub)">宽 mm</label><input type="number" id="pm-pw" value="'+(c.paper_w||210)+'" style="width:90px;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>'
    + '<div><label style="font-size:11px;color:var(--sub)">高 mm</label><input type="number" id="pm-ph" value="'+(c.paper_h||297)+'" style="width:90px;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div></div>';
  mk+='<div style="display:flex;gap:8px;margin-bottom:10px">'
    + '<div style="flex:1"><label style="font-size:11px;color:var(--sub)">上边距 mm</label><input type="number" id="pm-mt" value="'+(c.margin_top!=null?c.margin_top:12)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>'
    + '<div style="flex:1"><label style="font-size:11px;color:var(--sub)">下边距 mm</label><input type="number" id="pm-mb" value="'+(c.margin_bottom!=null?c.margin_bottom:12)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>'
    + '<div style="flex:1"><label style="font-size:11px;color:var(--sub)">左边距 mm</label><input type="number" id="pm-ml" value="'+(c.margin_left!=null?c.margin_left:10)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>'
    + '<div style="flex:1"><label style="font-size:11px;color:var(--sub)">右边距 mm</label><input type="number" id="pm-mr" value="'+(c.margin_right!=null?c.margin_right:10)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div></div>'
    + '<div style="display:flex;gap:10px;margin-bottom:8px;background:#FDF8EE;border:1px solid #F0E4C8;border-radius:8px;padding:8px 10px">'
    + '<div style="flex:1"><label style="font-size:11px;color:#8A6116">🎯 套打偏移 X mm（可负）</label><input type="number" step="0.5" id="pm-ox" value="'+(c.offset_x!=null?c.offset_x:0)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>'
    + '<div style="flex:1"><label style="font-size:11px;color:#8A6116">🎯 套打偏移 Y mm（可负）</label><input type="number" step="0.5" id="pm-oy" value="'+(c.offset_y!=null?c.offset_y:0)+'" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div></div>'
    + '<div style="font-size:10.5px;color:var(--warm-gray);margin:-2px 0 10px">针式打印机预印纸对位：打印内容整体平移（正=右下，负=左上）</div>';
  mk+='<div style="margin-bottom:10px"><label style="font-size:11px;color:var(--sub)">页眉（每页顶部 · 可用 {{公司名}} {{表单名}} {{单据号}} {{日期}} {{用户}}）</label><input id="pm-hd" value="'+esc(c.header||'')+'" placeholder="如 鲜锋食品有限公司 · {{表单名}} · {{单据号}}" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>';
  mk+='<div style="margin-bottom:10px"><label style="font-size:11px;color:var(--sub)">页脚（每页底部 · 可用 {{日期}} {{页码}}）</label><input id="pm-ft" value="'+esc(c.footer||'')+'" placeholder="如 制单：{{用户}} · 第 {{页码}} 页" style="width:100%;padding:6px;border:1px solid var(--line-2);border-radius:6px;font-size:12px;margin-top:3px"></div>';
  mk+='<div style="padding:8px 10px;background:#FAEEDA;border-radius:8px;font-size:11px;color:#8A6116;margin-bottom:12px">💡 页眉/页脚打印时每页固定重复；子表明细行多自动分页、行不截断、表头每页重复。</div>';
  mk+='<div class="p-row p-check" style="margin-bottom:12px"><input type="checkbox" id="pm-op"'+(c.one_page?' checked':'')+'><label style="font-size:12px">单张打印（内容一页一张，不跨页）</label></div>';
  mk+='<div class="p-row p-check" style="margin-bottom:4px"><input type="checkbox" id="pm-pc"'+(c.paper_controls?' checked':'')+' onchange="paperCtlMode(this.checked)"><label style="font-size:12px">🧾 纸张控件模式（原生隐形控件：无边框白底浅灰字、无标签——线下表格搬上屏幕）</label></div>';
  mk+='<div style="font-size:10.5px;color:var(--warm-gray);margin-bottom:12px">开启后：控件不输入时与表格融为一体，双击/点击即填写，所见即所得</div>';
  mk+='<div class="p-row p-check" style="margin-bottom:12px"><input type="checkbox" id="pm-oc"'+(c.overlay_coord?' checked':'')+'><label style="font-size:12px">🎯 套打坐标模式（预印纸：只打数据不打线，字段按控件「套打坐标」mm 精确定位打印）</label></div>';
  mk+='<div style="display:flex;justify-content:flex-end;gap:8px"><button onclick="document.getElementById(\'pm-modal\').remove()" style="padding:7px 18px;border:1px solid var(--line-2);border-radius:8px;background:none;cursor:pointer">取消</button><button onclick="savePrintModal()" style="padding:7px 18px;background:var(--success);color:var(--white);border:none;border-radius:8px;cursor:pointer">💾 保存版式</button></div>';
  mk+='</div></div>';
  document.body.insertAdjacentHTML('beforeend',mk);
}
function pmPaper(v){
  var el=document.getElementById('pm-custom');
  if(el) el.style.display = (v==='custom')?'flex':'none';
}
function paperCtlMode(on){
  var cv = document.getElementById('canvas');
  if(cv) cv.classList.toggle('f-paper', !!on);
}
function savePrintModal(){
  var c = state.form.print_config = {};
  c.paper = document.getElementById('pm-paper').value;
  c.paper_w = parseInt(document.getElementById('pm-pw').value,10)||210;
  c.paper_h = parseInt(document.getElementById('pm-ph').value,10)||297;
  c.orientation = document.getElementById('pm-orient').value;
  c.margin_top = parseInt(document.getElementById('pm-mt').value,10)||0;
  c.margin_bottom = parseInt(document.getElementById('pm-mb').value,10)||0;
  c.margin_left = parseInt(document.getElementById('pm-ml').value,10)||0;
  c.margin_right = parseInt(document.getElementById('pm-mr').value,10)||0;
  c.offset_x = parseFloat(document.getElementById('pm-ox').value)||0;
  c.offset_y = parseFloat(document.getElementById('pm-oy').value)||0;
  c.header = document.getElementById('pm-hd').value.trim();
  c.footer = document.getElementById('pm-ft').value.trim();
  c.one_page = document.getElementById('pm-op').checked?1:0;
  c.paper_controls = document.getElementById('pm-pc').checked?1:0;
  c.overlay_coord = document.getElementById('pm-oc').checked?1:0;
  document.getElementById('pm-modal').remove();
  document.getElementById('t-stat').textContent = '🖨 打印版式已设置（'+({a4:'A4',a5:'A5',voucher:'凭证纸',triplex:'三联纸',custom:'自定义'}[c.paper]||c.paper)+'）';
}
/* ═══ 保存 / 加载 ═══ */
function previewForm(){
  // form.php 参数是 ?f=（不是 ?code=）；未保存的新表单无代号 → 先提示保存
  var code = state.form.code || document.getElementById('t-code').value.trim();
  if(!code){ toast('请先点击「💾 保存」生成表单代号，再预览'); return; }
  window.open('/form.php?f='+encodeURIComponent(code), '_blank');
}
function saveForm(){
  var body = { code: state.form.code || document.getElementById('t-code').value.trim(),
    name: state.form.name || document.getElementById('t-name').value.trim(),
    entity: state.form.entity || document.getElementById('t-entity').value.trim(),
    layout: state.layout,
    design_mode: state.form.design_mode || 'entry',
    print_config: state.form.print_config || {} };
  if(!body.code || !body.name){ toast('代号与名称必填'); return; }
  fetch('/api/form-designer/save', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(body) })
    .then(function(r){ return r.json(); }).then(function(j){
      if(j.ok){
        document.getElementById('t-stat').textContent = '✅ 已保存：' + j.controls + ' 控件 / ' + j.anchors + ' 锚点';
        state.form.code = body.code;
        setTimeout(function(){ document.getElementById('t-stat').textContent = ''; }, 3000);
      } else { toast(j.error || '保存失败'); }
    }).catch(function(){ toast('请求失败'); });
}
/* 🚀 发布转正：固化为业务实体（entity_meta + field_meta 完整 + 子表实体 + 字典关联） */
function publishForm(){
  var code = state.form.code || (document.getElementById('t-code') ? document.getElementById('t-code').value.trim() : '');
  var name = state.form.name || (document.getElementById('t-name') ? document.getElementById('t-name').value.trim() : '');
  var entity = state.form.entity || (document.getElementById('t-entity') ? document.getElementById('t-entity').value.trim() : '');
  if(!code || !name || !entity){ toast('请先填写代号/名称/实体，并保存一次'); return; }
  var desc = prompt('实体用途描述（如：采购订单主表，含供应商与明细）', '');
  var body = { code: code, name: name, entity: entity, layout: state.layout,
    design_mode: state.form.design_mode || 'entry', print_config: state.form.print_config || {}, desc: desc || '' };
  fetch('/api/form-designer/publish', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(body) })
    .then(function(r){ return r.json(); }).then(function(j){
      if(j.ok){
        document.getElementById('t-stat').textContent = '🚀 已发布转正：实体 ' + j.entity + '（' + j.fields + ' 字段 / ' + j.subs + ' 子表）';
        var b = document.getElementById('btn-pub'); if(b){ b.textContent = '✅ 已发布'; b.disabled = true; b.style.opacity = .6; }
      } else { toast(j.error || '发布失败'); }
    }).catch(function(){ toast('请求失败'); });
}
function loadForm(code){
  fetch('/api/form-designer/load?code=' + encodeURIComponent(code))
    .then(function(r){ return r.json(); }).then(function(j){
      if(!j.ok){ toast(j.error || '加载失败'); return; }
      state.form = j.form; state.layout = j.layout; state.all = j.controls_all; state.vars = j.vars || []; state.flows = j.flows || [];
      document.getElementById('t-code').value = state.form.code;
      document.getElementById('t-name').value = state.form.name;
      document.getElementById('t-entity').value = state.form.entity;
      var dmSel = document.getElementById('t-dm'); if(dmSel) dmSel.value = state.form.design_mode || 'entry';
      renderCanvas(); renderProp();
      document.getElementById('t-stat').textContent = '已加载：' + Object.keys(state.layout.controls).length + ' 控件';
    }).catch(function(){ toast('请求失败'); });
}
/* 🎨 模式切换预览（只影响组件面板/预览，不转换底层结构） */
function switchDm(m){
  state.form.design_mode = m;
  renderLib();
  renderProp();
  document.getElementById('t-stat').textContent = ({entry:'📝 录入模式（响应式多终端）',overlay:'🖨 单据套打模式（子表+套打打印）',doc:'📄 文档合同模式（A4 分页）'}[m] || m);
  setTimeout(function(){ var s=document.getElementById('t-stat'); if(s) s.textContent=''; }, 2500);
}
function newForm(){
  state.form = { code:'', name:'', entity:'', submit_label:'保存', design_mode:'entry' };
  state.layout = { html:'', css:'', script:'', controls:{}, rules:[], subs:[] };
  fetch('/api/form-designer/load?code=rn-form').then(function(r){return r.json();}).then(function(j){
    state.all = j.controls_all; state.vars = j.vars || [];
    document.getElementById('t-code').value = '';
    renderCanvas(); renderProp();
  });
}
/* 初始化 */
(function(){
  var code = (window.__FD_BOOT && window.__FD_BOOT.code) || '';
  if(code){ loadForm(code); }
  else if (window.__FD_BOOT && window.__FD_BOOT.isNew) { newForm(); }
  else {
    fetch('/api/form-designer/load?code=rn-form').then(function(r){return r.json();}).then(function(j){
      state.all = j.controls_all; state.vars = j.vars || [];
      renderLib();
      document.getElementById('prop').innerHTML = '<h4>📋 选择表单</h4><div style="font-size:12px;color:var(--gray-3);line-height:1.8">在地址栏加 ?code=表单代号 编辑，或 ?new=1 新建。<br>可从「表单建模」打开。</div>';
    });
  }
})();
