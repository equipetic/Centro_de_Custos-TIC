# Copia os backups do banco para a pasta compartilhada do Google Drive.
# Roda na conta do usuario logado, porque a unidade G: so existe para ele.
# Agendado por instalar_copia_drive.bat.
param(
    [string]$Origem  = 'C:\Backup\centro_de_custos',
    [string]$Base    = 'G:\Drives compartilhados\TIC - Tecnologia da Informação e Comunicação\Backup',
    [int]$EsperaMin  = 30
)
$ErrorActionPreference = 'Stop'
$destino = Join-Path $Base 'Centro de Custos - Backup diario'
$padrao  = 'centro_de_custos_*.sql.gz'
$dias    = 30

function Registrar([string]$msg) {
    $linha = "$(Get-Date -Format 'dd/MM/yyyy HH:mm:ss') $msg"
    Write-Host $linha
    Add-Content -LiteralPath (Join-Path $Origem 'copia_drive.log') -Value $linha -Encoding UTF8
}

try {
    # O Google Drive pode demorar a abrir depois do login
    $limite = (Get-Date).AddMinutes($EsperaMin)
    while (-not (Test-Path -LiteralPath $Base)) {
        if ((Get-Date) -ge $limite) { throw 'Pasta do Google Drive nao encontrada. O Google Drive esta aberto e conectado?' }
        Start-Sleep -Seconds 30
    }
    if (-not (Test-Path -LiteralPath $destino)) { New-Item -ItemType Directory -Path $destino | Out-Null }

    # Copia tudo que ainda falta, inclusive dias em que o Drive estava fora do ar
    $copiados = 0
    foreach ($arq in Get-ChildItem -LiteralPath $Origem -Filter $padrao | Sort-Object Name) {
        $alvo = Join-Path $destino $arq.Name
        if ((Test-Path -LiteralPath $alvo) -and (Get-Item -LiteralPath $alvo).Length -eq $arq.Length) { continue }
        Copy-Item -LiteralPath $arq.FullName -Destination $alvo -Force
        if ((Get-FileHash -LiteralPath $alvo).Hash -ne (Get-FileHash -LiteralPath $arq.FullName).Hash) {
            throw "A copia de $($arq.Name) ficou diferente do original."
        }
        $copiados++
    }

    $novo = Get-ChildItem -LiteralPath $Origem -Filter $padrao | Sort-Object Name | Select-Object -Last 1
    if (-not $novo) { throw 'Nenhum backup encontrado para copiar.' }
    if ($novo.LastWriteTime -lt (Get-Date).AddDays(-2)) { Registrar "ATENCAO o backup mais recente e de $($novo.LastWriteTime.ToString('dd/MM/yyyy'))" }

    # Apaga copias com mais de 30 dias, mas sempre mantem as 7 mais recentes
    Get-ChildItem -LiteralPath $destino -Filter $padrao | Sort-Object Name -Descending | Select-Object -Skip 7 |
        Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-$dias) } |
        ForEach-Object { Remove-Item -LiteralPath $_.FullName; Registrar "Removido por ter mais de $dias dias: $($_.Name)" }

    Registrar "OK $copiados arquivo(s) novo(s) copiado(s) para o Drive"
} catch {
    Registrar "ERRO $($_.Exception.Message)"
    exit 1
}
