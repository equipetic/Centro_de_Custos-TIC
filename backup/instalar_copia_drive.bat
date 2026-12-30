@echo off
rem Agenda a copia diaria do backup para o Google Drive (12:30).
rem Execute com dois cliques, SEM "Executar como administrador".
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0instalar_copia_drive.ps1"
echo.
pause
