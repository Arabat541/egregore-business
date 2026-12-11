@echo off
rem Double-clic : met a jour le site Hostinger (voir deploy\LISEZMOI.md)
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0deploy.ps1" %*
pause
