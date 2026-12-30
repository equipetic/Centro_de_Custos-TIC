# Chamado por instalar_copia_drive.bat. Nao precisa de administrador e pode ser executado de novo.
$ErrorActionPreference = 'Stop'
$script = Join-Path $PSScriptRoot 'copiar_para_drive.ps1'
$tarefa = 'Copia Backup Centro de Custos para o Drive'
try {
    $usuario = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
    $acao    = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$script`""
    $gatilho = New-ScheduledTaskTrigger -Daily -At '12:30'
    $conta   = New-ScheduledTaskPrincipal -UserId $usuario -LogonType Interactive -RunLevel Limited
    $opcoes  = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Hours 2)
    Register-ScheduledTask -TaskName $tarefa -Action $acao -Trigger $gatilho -Principal $conta -Settings $opcoes -Force | Out-Null
    Write-Host "Copia diaria agendada para 12:30, na conta $usuario. Copiando agora..."

    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $script -EsperaMin 0
    if ($LASTEXITCODE -eq 0) { Write-Host 'PRONTO: copia no Drive funcionando.' -ForegroundColor Green }
    else { Write-Host 'A tarefa foi agendada, mas a primeira copia falhou. Veja a mensagem acima.' -ForegroundColor Red }

    if (Get-ScheduledTask -TaskName 'Backup Centro de Custos' -ErrorAction SilentlyContinue) {
        Write-Host 'Backup diario das 12:15: agendado.' -ForegroundColor Green
    } else {
        Write-Host 'Nao encontrei a tarefa do backup das 12:15. Se ela nao aparecer no Agendador, execute instalar_backup_diario.bat.' -ForegroundColor Yellow
    }
} catch {
    Write-Host "ERRO: $($_.Exception.Message)" -ForegroundColor Red
}
