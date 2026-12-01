/* 提取 app.js 的 webpack 模块并在 Node vm 中执行，调用原版 es() 加密
   用法：node extract_es.js '{"rootName":"$$ROOT","passWord":"..."}'
   输出：加密后的 data 串（POST /api/unit/login/ 的 body.data） */
const fs = require('fs');
const vm = require('vm');

const src = fs.readFileSync(__dirname + '/app_dlg.js', 'utf8');

// webpack 模块表：匹配 "0xe6fe:function(e,f,g){" 提取到配对的 }
function extractModule(src, id) {
  const key = id + ':function';
  const at = src.indexOf(key);
  if (at < 0) return null;
  // 定位 function 关键字开始（去掉 id 前缀，避免 label 语法）
  const start = src.indexOf('function', at);
  if (start < 0) return null;
  let i = src.indexOf('{', start);
  if (i < 0) return null;
  let depth = 0;
  for (; i < src.length; i++) {
    const ch = src[i];
    if (ch === '{') depth++;
    else if (ch === '}') { depth--; if (depth === 0) { return src.slice(start, i + 1); } }
  }
  return null;
}

const mods = {};
const ids = ['0xe6fe', '0xd063']; // fq(security) + md5 依赖
for (const id of ids) {
  const body = extractModule(src, id);
  if (!body) { console.error('未找到模块', id); process.exit(1); }
  mods[id] = body;
}

// 最小 webpack require：只提供 md5 模块，其余抛错
const stubRequire = function (id) {
  const hex = typeof id === 'number' ? '0x' + id.toString(16) : id;
  if (hex === '0xd063') return { Z: md5Z };
  throw new Error('require ' + hex);
};
const md5Factory = new Function('module', 'exports', 'require', 'return (' + mods['0xd063'] + ');');
const md5Module = { exports: {} };
md5Factory()(md5Module, md5Module.exports, stubRequire);
const md5Z = md5Module.exports && md5Module.exports.Z ? md5Module.exports.Z : md5Module.exports;

const sandbox = {
  btoa: (s) => Buffer.from(s, 'binary').toString('base64'),
  atob: (s) => Buffer.from(s, 'base64').toString('binary'),
  module: { exports: {} },
  exports: {},
  console,
};
sandbox.require = function (id) {
  if (id === 0xd063 || id === '0xd063') return { Z: md5Z };
  throw new Error('require ' + id);
};
vm.createContext(sandbox);
// 在 vm 中执行 fq 模块（0xe6fe）拿到模块导出
const fqFactory = new Function('module', 'exports', 'require', 'return (' + mods['0xe6fe'] + ');');
const fqModule = { exports: {} };
fqFactory()(fqModule, fqModule.exports, stubRequire);
const fqZ = fqModule.exports && fqModule.exports.Z ? fqModule.exports.Z : fqModule.exports;

if (!fqZ || typeof fqZ.es !== 'function') { console.error('es 方法不可用', Object.keys(fqZ || {})); process.exit(1); }

// 调用 es()
const input = process.argv[2] || '{"rootName":"$$ROOT"}';
try {
  const out = fqZ.es(input);
  console.log(out);
} catch (e) {
  console.error('es 调用失败:', e.message);
  process.exit(1);
}
