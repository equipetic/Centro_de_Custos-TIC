# Chamado por instalar_backup_diario.bat (como administrador). Pode ser executado de novo sem problema.
$ErrorActionPreference = 'Stop'
$destino = 'C:\Backup\centro_de_custos'
$php     = 'C:\xampp\php\php.exe'
$script  = Join-Path $PSScriptRoot 'backup_banco.php'
$tarefa  = 'Backup Centro de Custos'

try {
    if (-not (Test-Path $php)) { throw "PHP nao encontrado em $php" }
    New-Item -ItemType Directory -Force -Path $destino | Out-Null

    # A tarefa roda com a conta restrita LOCAL SERVICE (S-1-5-19), que so precisa gravar nesta pasta
    icacls $destino /grant '*S-1-5-19:(OI)(CI)M' | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Falha ao dar permissao na pasta de backup.' }

    $acao     = New-ScheduledTaskAction -Execute $php -Argument "`"$script`""
    $gatilho  = New-ScheduledTaskTrigger -Daily -At '12:15'
    $conta    = New-ScheduledTaskPrincipal -UserId 'S-1-5-19' -LogonType ServiceAccount
    $opcoes   = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Hours 1)
    Register-ScheduledTask -TaskName $tarefa -Action $acao -Trigger $gatilho -Principal $conta -Settings $opcoes -Force | Out-Null

    Write-Host 'Tarefa agendada. Fazendo o primeiro backup...'
    $antes = Get-Date
    Start-ScheduledTask -TaskName $tarefa
    do { Start-Sleep -Seconds 2 } while ((Get-ScheduledTask -TaskName $tarefa).State -eq 'Running' -and ((Get-Date) - $antes).TotalMinutes -lt 5)

    $novo = Get-ChildItem $destino -Filter '*.sql.gz' | Where-Object { $_.LastWriteTime -ge $antes.AddSeconds(-2) }
    if ($novo) { Write-Host "PRONTO: backup criado em $($novo[-1].FullName)" -ForegroundColor Green }
    else { Write-Host "A tarefa foi agendada, mas o primeiro backup falhou. Veja $destino\backup.log" -ForegroundColor Red }
} catch {
    Write-Host "ERRO: $($_.Exception.Message)" -ForegroundColor Red
}
