<?php
/* ============================================================
 * 合同模板自动填入（B3 · 表单信息 → 合同 → 打印/到期登记）
 * 用法: /contracts.php
 * ============================================================ */
session_start();
require __DIR__ . '/core/EngineAuth.php';
require __DIR__ . '/core/Database.php';
require __DIR__ . '/core/Config.php';
require __DIR__ . '/core/ModelRouter.php';
require __DIR__ . '/core/Perm.php';
$me = $_SESSION['portal_user'] ?? null;
if (!$me) { header('Location: /login'); exit; }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<link rel="icon" type="image/svg+xml" href="/assets/favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>📄 合同模板</title>
<link rel="stylesheet" href="/assets/contracts.css?v=20260818">
</head>
<body>
<div class="top">
  <a class="back" href="/">← 返回工作台</a>
  <span class="title">📄 合同模板自动填入</span>
  <span class="spacer"></span>
  <button class="sec" onclick="loadExtract()">🔍 反向提取</button>
  <button onclick="printDoc()">🖨 打印合同</button>
</div>

<div class="main">
  <div class="left">
    <h3>① 选择模板</h3>
    <div class="tpl-list" id="tpl-list"></div>
    <h3>② 填入合同信息（缺必填标红）</h3>
    <div id="tpl-fields"></div>
    <div class="extract-box">
      <h3>③ 反向提取（粘贴合同文本 → 自动填表）</h3>
      <textarea id="extract-text" placeholder="粘贴合同正文，AI 自动提取甲方/乙方/金额/期限…"></textarea>
      <button onclick="doExtract()">⚡ 提取条款</button>
      <span id="extract-status" style="font-size:11px;color:var(--brand)"></span>
    </div>
    <div class="note">💡 金额大写自动生成（财务规范）· 缺失必填标红 · 打印即 A4 合同 · 到期日自动登记提醒</div>
  </div>
  <div class="right">
    <div class="doc" id="doc-preview"><div class="empty-tip">选择模板并填写信息 → 合同实时预览</div></div>
  </div>
</div>

<script>
var TPLS = [];
var curTpl = '';
var lastValues = {};
function $(id) { return document.getElementById(id); }
function esc(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

fetch('/api/contract/templates').then(function (r) { return r.json(); }).then(function (j) {
  TPLS = j.templates || [];
  var list = $('tpl-list');
  list.innerHTML = TPLS.map(function (t) {
    return '<button class="tpl-item" data-code="' + esc(t.tpl_code) + '">' + esc(t.tpl_name) + '</button>';
  }).join('');
  list.querySelectorAll('.tpl-item').forEach(function (b) {
    b.addEventListener('click', function () { selectTpl(b.dataset.code); });
  });
  if (TPLS.length) { selectTpl(TPLS[0].tpl_code); }
});

function selectTpl(code) {
  curTpl = code;
  document.querySelectorAll('.tpl-item').forEach(function (b) { b.classList.toggle('on', b.dataset.code === code); });
  var t = TPLS.find(function (x) { return x.tpl_code === code; });
  if (!t) { return; }
  var h = '';
  t.fields.forEach(function (f) {
    var ro = f.readonly ? ' ro' : '';
    var req = f.required ? '<span class="need">*</span>' : '';
    h += '<div class="f-row"><label>' + esc(f.label) + req + '</label>'
      + '<input type="' + (f.type === 'number' ? 'number' : (f.type === 'date' ? 'date' : 'text')) + '"'
      + ' data-key="' + esc(f.key) + '" value="' + esc(lastValues[f.key] || f.default || '') + '"' + ro
      + ' oninput="onField()"></div>';
  });
  $('tpl-fields').innerHTML = h;
  onField();
}

function collect() {
  var v = {};
  document.querySelectorAll('#tpl-fields input').forEach(function (inp) { v[inp.dataset.key] = inp.value; });
  return v;
}

function onField() {
  var v = collect();
  lastValues = v;
  var t = TPLS.find(function (x) { return x.tpl_code === curTpl; });
  if (!t) { return; }
  // 必填缺失标红
  document.querySelectorAll('#tpl-fields input').forEach(function (inp) {
    var f = t.fields.find(function (x) { return x.key === inp.dataset.key; });
    inp.classList.toggle('miss', f && f.required && !inp.value);
  });
  // 金额大写自动填充
  if (v.amount && !v.amount_cn) {
    fetch('/api/contract/render', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ tpl: curTpl, values: v }) })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j.ok && j.amount_cn) {
          var inp = document.querySelector('#tpl-fields input[data-key="amount_cn"]');
          if (inp && !inp.value) { inp.value = j.amount_cn; }
          renderPreview(j);
        }
      });
    return;
  }
  fetch('/api/contract/render', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ tpl: curTpl, values: v }) })
    .then(function (r) { return r.json(); })
    .then(function (j) { renderPreview(j); });
}

function renderPreview(j) {
  if (!j.ok) { return; }
  $('doc-preview').innerHTML = '<div class="doc">' + j.html + '</div>';
}

function doExtract() {
  var txt = $('extract-text').value.trim();
  if (!txt) { $('extract-status').textContent = '请先粘贴合同文本'; return; }
  $('extract-status').textContent = '🤖 提取中…';
  fetch('/api/contract/extract', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ text: txt, tpl: curTpl }) })
    .then(function (r) { return r.json(); })
    .then(function (j) {
      if (j.ok && j.fields) {
        document.querySelectorAll('#tpl-fields input').forEach(function (inp) {
          if (j.fields[inp.dataset.key]) { inp.value = j.fields[inp.dataset.key]; }
        });
        $('extract-status').textContent = '✅ 已提取 ' + Object.keys(j.fields).filter(function (k) { return j.fields[k]; }).length + ' 个字段';
        onField();
      } else { $('extract-status').textContent = '提取失败'; }
    })
    .catch(function () { $('extract-status').textContent = '请求失败'; });
}

function loadExtract() {
  var txt = $('extract-text').value;
  if (!txt) { $('extract-status').textContent = '请先粘贴合同文本到下方输入框'; return; }
  doExtract();
}

function printDoc() { window.print(); }
</script>
</body>
</html>
