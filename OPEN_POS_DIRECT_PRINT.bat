@echo off
rem V215 - Restaurant POS with direct print (no print dialog). Restaurant only.
cd /d "%~dp0"
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0tools\open_pos_direct_print.ps1"
exit /b 0

rem build: V215 build 2026-11-29
