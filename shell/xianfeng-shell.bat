@echo off
chcp 65001 >nul
title 鲜锋 · 企业工作台
rem ===== 鲜锋企业工作台（Edge 应用模式壳）=====
rem 独立窗口 + 无浏览器 UI，直接指向 Portal（替代桌面浏览器的专用入口）
set PORTAL_URL=http://127.0.0.1:8080
set EDGE="%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe"
if not exist %EDGE% set EDGE="%ProgramFiles%\Microsoft\Edge\Application\msedge.exe"
if not exist %EDGE% (
  echo [x] 未找到 Microsoft Edge，请安装或改用浏览器打开 %PORTAL_URL%
  pause
  exit /b 1
)
rem 先探测 Portal 是否在线（3 秒超时），不在线给提示
powershell -NoProfile -Command "$c=Test-NetConnection -ComputerName 127.0.0.1 -Port 8080 -WarningAction SilentlyContinue -InformationLevel Quiet; if(-not $c){Write-Host '[!] 企业工作台服务未启动（127.0.0.1:8080），请先启动服务'; Start-Sleep -Seconds 2; exit 1}"
if errorlevel 1 exit /b 1
%EDGE% --app=%PORTAL_URL% --user-data-dir="%USERPROFILE%\.xianfeng-shell" --window-size=1440,900 --window-position=0,0
