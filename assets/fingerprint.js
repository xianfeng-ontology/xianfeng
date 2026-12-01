/* ============================================================
 * fingerprint.js · 设备指纹采集（S4 风控 · 零依赖）
 * 采集：UA / 语言 / 平台 / 时区 / 屏幕 / 色深 / canvas 渲染特征
 * 写入 #device-fp 隐藏字段，登录时随表单提交（服务端归一化 hash）
 * 注意：指纹不承载"秘密"，只做设备识别与风控标记
 * ============================================================ */
(function () {
  function collect() {
    try {
      var c = document.createElement('canvas');
      c.width = 200; c.height = 40;
      var x = c.getContext('2d');
      x.font = '28px Arial';
      x.fillStyle = '#0F6E56';
      x.fillText('鲜锋工作台', 10, 30);
      x.fillStyle = '#185FA5';
      x.fillRect(120, 10, 40, 15);
      var h = c.toDataURL();
      return [
        navigator.userAgent,
        navigator.language || '',
        navigator.platform || '',
        new Date().getTimezoneOffset(),
        (screen.width || 0) + 'x' + (screen.height || 0),
        screen.colorDepth || 0,
        h
      ].join('|');
    } catch (e) {
      return (navigator.userAgent || '') + '|' + (navigator.language || '');
    }
  }
  function bind() {
    var i = document.getElementById('device-fp');
    if (i) { i.value = collect(); }
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bind);
  } else {
    bind();
  }
})();
