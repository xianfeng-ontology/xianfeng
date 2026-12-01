# -*- coding: utf-8 -*-
"""探测 index.php 顶层代码块边界（只读，不修改任何文件）"""
import re

SRC = r'D:\wnmp\WWW\xianfeng\index.php'
lines = open(SRC, encoding='utf-8', errors='replace').read().split('\n')

# 顶层块起点特征：行首无缩进的 PHP 控制结构
pat = re.compile(
    r'^(if \(\$path ===|if \(\$method === \'GET\' && \$path|if \(\$method === \'POST\' && \$path|'
    r'if \(str_starts_with\(\$path|if \(in_array\(\$path|if \(strpos\(\$path|'
    r'if \(\$method === \'GET\'\) && \$path|if \(\$method === \'POST\'\) && \$path|'
    r'^if \(\$path|^if \(str_|^if \(in_array)'
)

blocks = []
for i, ln in enumerate(lines, start=1):
    if pat.match(ln):
        blocks.append((i, ln.strip()[:80]))

print(f'总行数: {len(lines)}')
print(f'顶层路由块数: {len(blocks)}\n')
for b in blocks:
    print(f'{b[0]:>5}  {b[1]}')
