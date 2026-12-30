@echo off
rem Cria a pasta de backup e agenda o backup diario do banco (12:15).
rem Se o computador estiver desligado no horario, roda assim que ele ligar.
net session >nul 2>&1
if errorlevel 1 (
    echo Pedindo permissao de administrador...
    powershell -NoProfile -Command "Start-Process -FilePath '%~f0' -Verb RunAs"
    exit /b
)
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0instalar_backup_diario.ps1"
echo.
pause
