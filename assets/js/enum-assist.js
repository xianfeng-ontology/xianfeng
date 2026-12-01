/* ═══ 智味 · 枚举千人千面 + 📌 助录词条（复刻策元 2026-08-20）
   ➕ 共享枚举申请（管理员确认生效）/ 🔖 我的选项（个人私有立即生效）/ 📌 助录词条（千人千面）
   —— 事件委托 + data- 属性，避免内联引号地狱 —— */
(function(){
  if (window.__ENUM_ASSIST_LOADED__) return; window.__ENUM_ASSIST_LOADED__ = true;

  function escS(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
  function q(s){ return "'" + String(s==null?'':s).replace(/\\/g,'\\\\').replace(/'/g,"\\'") + "'"; }

  /* ➕ 申请添加枚举项 */
  window.enumAsk = function(btn){
    var wrap=btn.closest('.ast-wrap');
    var sel=wrap?wrap.querySelector('select'):null;
    var field=sel?sel.getAttribute('name'):'';
    if(!field){ return; }
    var dlg=document.createElement('div'); dlg.className='se-dlg on';
    dlg.innerHTML='<div class="db"><div class="dt">➕ 申请添加枚举项 <button class="dx" data-dlg-close="1">✕</button></div>'
      +'<div class="d-tip" style="margin-bottom:8px">字段：<b style="color:var(--brand)">'+escS(field)+'</b> ｜ 枚举是通用选项（所有人可见），提交后需管理员确认生效</div>'
      +'<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px">'
      +'<div><label style="font-size:11px;color:var(--sub)">字段值 *</label><input id="ep_value" placeholder="如 kg" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--line);border-radius:8px;font-size:12.5px"></div>'
      +'<div><label style="font-size:11px;color:var(--sub)">名称 *</label><input id="ep_term" placeholder="如 千克" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--line);border-radius:8px;font-size:12.5px"></div>'
      +'<div><label style="font-size:11px;color:var(--sub)">说明</label><input id="ep_desc" placeholder="语义说明" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--line);border-radius:8px;font-size:12.5px"></div>'
      +'<div><label style="font-size:11px;color:var(--sub)">排序号（0=末尾）</label><input id="ep_sort" type="number" value="0" style="width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--line);border-radius:8px;font-size:12.5px"></div>'
      +'</div>'
      +'<div style="display:flex;justify-content:flex-end;gap:8px"><button type="button" class="btn gray" data-dlg-close="1">取消</button>'
      +'<button type="button" class="btn btn-p" data-ep-submit="'+escS(field)+'">提交申请</button></div>'
      +'<div id="ep_msg" style="font-size:12px;color:var(--success);margin-top:8px"></div></div>';
    document.body.appendChild(dlg);
    document.getElementById('ep_term').addEventListener('input',function(){
      var v=document.getElementById('ep_value'); if(!v.value){ v.value=this.value; }
    });
  };
  window.enumSubmit = function(field,btn){
    var dlg=btn.closest('.se-dlg');
    var term=document.getElementById('ep_term').value.trim();
    var value=document.getElementById('ep_value').value.trim()||term;
    var desc=document.getElementById('ep_desc').value.trim();
    var sort=parseInt(document.getElementById('ep_sort').value,10)||0;
    if(!term){ toast('请输入名称'); return; }
    btn.disabled=true; btn.textContent='提交中…';
    fetch('/api/enum-proposal',{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({form_code:FORM_CODE,field:field,proposal:term,value:value,desc:desc,sort:sort,reason:''})})
      .then(function(r){return r.json();}).then(function(d){
        if(d.ok){ document.getElementById('ep_msg').textContent='✅ '+d.tip; btn.remove(); setTimeout(function(){ dlg.remove(); },1600); }
        else { btn.disabled=false; btn.textContent='提交申请'; toast(d.error||'提交失败'); }
      }).catch(function(){ btn.disabled=false; btn.textContent='提交申请'; toast('网络错误'); });
  };

  /* 🔖 我的选项 */
  window.enumMyOpen = function(btn){
    var wrap=btn.closest('.ast-wrap');
    var sel=wrap?wrap.querySelector('select'):null;
    var field=sel?sel.getAttribute('name'):'';
    if(!field){ return; }
    var dlg=document.createElement('div'); dlg.className='se-dlg on';
    dlg.innerHTML='<div class="db"><div class="dt">🔖 我的选项（个人默认 · 立即生效） <button class="dx" data-dlg-close="1">✕</button></div>'
      +'<div class="d-tip" style="margin-bottom:8px">字段：<b style="color:var(--brand)">'+escS(field)+'</b> ｜ 只对你可见，添加即生效；选过的选项自动记频上浮<br>想让<b>所有人</b>可用？用旁边的 ➕ 申请（管理员确认后生效）</div>'
      +'<div id="em_list" style="margin-bottom:10px"><div style="color:var(--sub);font-size:12px">加载中…</div></div>'
      +'<div style="display:flex;gap:8px"><input id="em_val" placeholder="我的选项" style="flex:1;box-sizing:border-box;padding:8px 10px;border:1px solid var(--line);border-radius:8px;font-size:12.5px">'
      +'<button type="button" class="btn btn-p" data-em-add="'+escS(field)+'">＋ 添加</button></div>'
      +'<div id="em_msg" style="font-size:12px;color:var(--success);margin-top:8px"></div></div>';
    document.body.appendChild(dlg);
    document.getElementById('em_val').addEventListener('keydown',function(ev){ if(ev.key==='Enter'){ ev.preventDefault(); enumMyAdd(field,dlg.querySelector('.btn-p')); } });
    document.getElementById('em_val').focus();
    loadMyList(field, dlg);
  };
  function loadMyList(field, dlg){
    var box=dlg.querySelector('#em_list');
    fetch('/api/enum-personal?master_code='+encodeURIComponent(FORM_CODE)+'&field='+encodeURIComponent(field))
      .then(function(r){return r.json();}).then(function(d){
        var es=d.entries||[];
        if(!es.length){ box.innerHTML='<div style="color:var(--sub);font-size:12px;padding:6px 2px">还没有我的选项——添加后下拉顶部立即出现</div>'; return; }
        box.innerHTML=es.map(function(e){
          return '<div style="display:flex;align-items:center;gap:8px;padding:6px 8px;border:1px solid var(--line);border-radius:8px;margin-bottom:5px;font-size:12.5px">'
            +'<button type="button" class="btn" style="flex:1;text-align:left" data-em-pick="'+escS(field)+'" data-em-val="'+escS(e.value)+'">'+escS(e.label||e.value)+' <span style="color:var(--sub);font-size:11px">（用 '+e.use_count+' 次）</span></button>'
            +'<button type="button" class="btn" title="删除" data-em-del="'+escS(field)+'" data-em-id="'+e.id+'">✕</button></div>';
        }).join('');
      }).catch(function(){ box.innerHTML='<div style="color:var(--sub)">加载失败</div>'; });
  }
  window.enumMyPick = function(field,value){
    var sel=document.querySelector('.ast-wrap select[name="'+field+'"]');
    if(!sel){ return; }
    var hit=false;
    for(var i=0;i<sel.options.length;i++){ if(sel.options[i].value===value){ sel.selectedIndex=i; hit=true; break; } }
    if(!hit){ var o=document.createElement('option'); o.value=value; o.textContent=value; sel.appendChild(o); sel.selectedIndex=sel.options.length-1; }
    sel.dispatchEvent(new Event('change',{bubbles:true}));
    toast('✅ 已填入「'+value+'」');
  };
  window.enumMyAdd = function(field,btn){
    var val=document.getElementById('em_val').value.trim();
    if(!val){ toast('请输入选项内容'); return; }
    btn.disabled=true; btn.textContent='添加中…';
    fetch('/api/enum-personal',{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({master_code:FORM_CODE,field:field,value:val,label:val})})
      .then(function(r){return r.json();}).then(function(d){
        btn.disabled=false; btn.textContent='＋ 添加';
        if(d.ok){ document.getElementById('em_val').value=''; document.getElementById('em_msg').textContent='✅ '+d.tip;
          var dlg=btn.closest('.se-dlg'); loadMyList(field, dlg); enumMyPick(field,val); }
        else toast(d.error||'添加失败');
      }).catch(function(){ btn.disabled=false; btn.textContent='＋ 添加'; toast('网络错误'); });
  };
  window.enumMyDel = function(id,field,btn){
    if(!confirm('删除该我的选项？')) return;
    fetch('/api/enum-personal/remove',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
      .then(function(r){return r.json();}).then(function(d){
        if(d.ok){ var dlg=btn.closest('.se-dlg'); loadMyList(field, dlg); }
      }).catch(function(){ toast('网络错误'); });
  };

  /* 📌 助录词条 */
  window.astOpen = function(btn){
    var wrap=btn.closest('.ast-wrap');
    var inp=wrap?wrap.querySelector('input.inp,textarea.inp,input,textarea'):null;
    var field=inp?inp.getAttribute('name'):'';
    if(!field){ return; }
    var dlg=document.createElement('div'); dlg.className='se-dlg on';
    dlg.innerHTML='<div class="db"><div class="dt">📌 助录词条（我的高频输入 · 千人千面） <button class="dx" data-dlg-close="1">✕</button></div>'
      +'<div class="d-tip" style="margin-bottom:8px">字段：<b style="color:var(--brand)">'+escS(field)+'</b> ｜ 点选即填入；保存过的值自动记频上浮</div>'
      +'<div id="as_list" style="margin-bottom:10px"><div style="color:var(--sub);font-size:12px">加载中…</div></div>'
      +'<div style="display:flex;gap:8px"><input id="as_val" placeholder="添加常用词条" style="flex:1;box-sizing:border-box;padding:8px 10px;border:1px solid var(--line);border-radius:8px;font-size:12.5px">'
      +'<button type="button" class="btn btn-p" data-as-add="'+escS(field)+'">＋ 添加</button></div>'
      +'<div id="as_msg" style="font-size:12px;color:var(--success);margin-top:8px"></div></div>';
    document.body.appendChild(dlg);
    document.getElementById('as_val').addEventListener('keydown',function(ev){ if(ev.key==='Enter'){ ev.preventDefault(); astAdd(field,dlg.querySelector('.btn-p')); } });
    document.getElementById('as_val').focus();
    astLoad(field, dlg);
  };
  function astLoad(field, dlg){
    var box=dlg.querySelector('#as_list');
    fetch('/api/assist?form_code='+encodeURIComponent(FORM_CODE)+'&field='+encodeURIComponent(field))
      .then(function(r){return r.json();}).then(function(d){
        var es=d.entries||[];
        if(!es.length){ box.innerHTML='<div style="color:var(--sub);font-size:12px;padding:6px 2px">还没有词条——保存过的输入会自动记下，也可手动添加</div>'; return; }
        box.innerHTML=es.map(function(e){
          return '<div style="display:flex;align-items:center;gap:8px;padding:6px 8px;border:1px solid var(--line);border-radius:8px;margin-bottom:5px;font-size:12.5px">'
            +'<button type="button" class="btn" style="flex:1;text-align:left" data-as-pick="'+escS(field)+'" data-as-val="'+escS(e.term)+'">'+escS(e.term)+' <span style="color:var(--sub);font-size:11px">（用 '+e.use_count+' 次）</span></button>'
            +'<button type="button" class="btn" title="删除" data-as-del="'+escS(field)+'" data-as-id="'+e.id+'">✕</button></div>';
        }).join('');
      }).catch(function(){ box.innerHTML='<div style="color:var(--sub)">加载失败</div>'; });
  }
  window.astPick = function(field,term){
    var inp=document.querySelector('.ast-wrap input[name="'+field+'"], .ast-wrap textarea[name="'+field+'"]');
    if(!inp){ return; }
    inp.value=term;
    inp.dispatchEvent(new Event('input',{bubbles:true}));
    toast('✅ 已填入「'+term+'」');
  };
  window.astAdd = function(field,btn){
    var val=document.getElementById('as_val').value.trim();
    if(!val){ toast('请输入词条内容'); return; }
    btn.disabled=true; btn.textContent='添加中…';
    fetch('/api/assist',{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({form_code:FORM_CODE,field:field,term:val})})
      .then(function(r){return r.json();}).then(function(d){
        btn.disabled=false; btn.textContent='＋ 添加';
        if(d.ok){ document.getElementById('as_val').value=''; document.getElementById('as_msg').textContent='✅ 已添加词条';
          var dlg=btn.closest('.se-dlg'); astLoad(field, dlg); astPick(field,val); }
        else toast(d.error||'添加失败');
      }).catch(function(){ btn.disabled=false; btn.textContent='＋ 添加'; toast('网络错误'); });
  };
  window.astDel = function(id,field,btn){
    if(!confirm('删除该词条？')) return;
    fetch('/api/assist/remove',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:id})})
      .then(function(r){return r.json();}).then(function(d){
        if(d.ok){ var dlg=btn.closest('.se-dlg'); astLoad(field, dlg); }
      }).catch(function(){ toast('网络错误'); });
  };

  /* 🎯 线索操作（智味 2026-08-20）：AI 价值评估草案 + 转预研项目 */
  window.clueEval = function(id){
    var box=document.getElementById("clue-eval-box");
    if(!box){ return; }
    box.style.display='block'; box.innerHTML='<div style="color:var(--sub)">🤖 AI 正在评估线索价值…</div>';
    fetch("/api/clue/evaluate",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({id:id})})
      .then(function(r){return r.json();}).then(function(d){
        if(!d.ok){ box.innerHTML='<div style="color:var(--red-2)">评估失败：'+(d.error||"未知错误")+'</div>'; return; }
        var s=d.score!=null?d.score:"—";
        var color = s>=70 ? "var(--brand)" : (s>=40 ? "#B8860B" : "var(--red-2)");
        box.innerHTML='<div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap">'
          +'<div style="text-align:center"><div style="font-size:26px;font-weight:700;color:'+color+'">'+s+'</div><div style="font-size:11px;color:var(--sub)">战略匹配分</div></div>'
          +'<div style="flex:1;min-width:200px;font-size:12px;line-height:1.8">'
          +'<div style="font-weight:600;color:var(--gray-4)">📋 推荐理由（草案）：</div>'
          +'<div>'+(d.reason||d.recommend||'')+'</div>'
          +(d.level?'<div style="margin-top:4px"><span style="background:#F0FAF5;color:var(--brand);padding:2px 10px;border-radius:12px;font-size:11px">'+d.level+'</span></div>':'')
          +'</div></div>'
          +'<div style="font-size:11px;color:var(--warm-gray);margin-top:6px">🤖 AI 只出草案，人工确认后才生效（核心范式）</div>';
      }).catch(function(){ box.innerHTML='<div style="color:var(--red-2)">网络错误</div>'; });
  };
  window.clueConvert = function(id){
    var pn=prompt("请输入预研项目名称：");
    if(pn===null||!pn.trim()){ return; }
    var pn2=pn.trim();
    if(!confirm("确认将线索 #"+id+" 转化为预研项目「"+pn2+"」？转化后线索标记为已转化，可随时回到本项目查看")) return;
    fetch("/api/clue/convert",{method:"POST",headers:{"Content-Type":"application/json"},
      body:JSON.stringify({id:id,p_name:pn2,p_phase:"预研阶段",p_priority:"medium"})})
      .then(function(r){return r.json();}).then(function(d){
        if(d.ok){ toast("✅ "+d.msg+"（"+d.code+"）"); setTimeout(function(){ location.reload(); },1200); }
        else toast(d.error||"转化失败");
      }).catch(function(){ toast("网络错误"); });
  };

  /* 事件委托（弹窗内按钮） */
  document.addEventListener('click', function(ev){
    var t=ev.target;
    if(!t||!t.closest) return;
    var closeBtn=t.closest('[data-dlg-close]');
    if(closeBtn){ var d=closeBtn.closest('.se-dlg'); if(d) d.remove(); return; }
    var ep=t.closest('[data-ep-submit]');
    if(ep){ ev.preventDefault(); enumSubmit(ep.getAttribute('data-ep-submit'), ep); return; }
    var emAdd=t.closest('[data-em-add]');
    if(emAdd){ ev.preventDefault(); enumMyAdd(emAdd.getAttribute('data-em-add'), emAdd); return; }
    var emPick=t.closest('[data-em-pick]');
    if(emPick){ ev.preventDefault(); enumMyPick(emPick.getAttribute('data-em-pick'), emPick.getAttribute('data-em-val')); return; }
    var emDel=t.closest('[data-em-del]');
    if(emDel){ ev.preventDefault(); enumMyDel(parseInt(emDel.getAttribute('data-em-id'),10), emDel.getAttribute('data-em-del'), emDel); return; }
    var asAdd=t.closest('[data-as-add]');
    if(asAdd){ ev.preventDefault(); astAdd(asAdd.getAttribute('data-as-add'), asAdd); return; }
    var asPick=t.closest('[data-as-pick]');
    if(asPick){ ev.preventDefault(); astPick(asPick.getAttribute('data-as-pick'), asPick.getAttribute('data-as-val')); return; }
    var asDel=t.closest('[data-as-del]');
    if(asDel){ ev.preventDefault(); astDel(parseInt(asDel.getAttribute('data-as-id'),10), asDel.getAttribute('data-as-del'), asDel); return; }
  });

  /* 选中自动记频（高频上浮）——select 字段 */
  document.addEventListener('change',function(ev){
    var el=ev.target;
    if(el&&el.tagName==='SELECT'&&el.name){
      var v=el.value;
      if(v===''||v===null) return;
      if(!el.closest('.ast-wrap')) return;
      fetch('/api/enum-personal/touch',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({master_code:FORM_CODE,field:el.name,value:v})}).catch(function(){});
    }
  });
})();
