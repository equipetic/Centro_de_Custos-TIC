<?php
// Backup diário do banco de dados. Executado pelo Agendador de Tarefas do Windows
// (tarefa "Backup Centro de Custos"), instalada por instalar_backup_diario.bat.
//
// Uso manual: C:\xampp\php\php.exe backup_banco.php
// Os dados de conexão vêm de config/config.php.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

date_default_timezone_set('America/Sao_Paulo');

$destino   = getenv('BACKUP_DESTINO') ?: 'C:/Backup/centro_de_custos';
$mysqldump = getenv('BACKUP_MYSQLDUMP') ?: 'C:/xampp/mysql/bin/mysqldump.exe';
const DIAS_GUARDADOS = 30;

function registrar(string $msg): void {
    global $destino;
    $linha = date('d/m/Y H:i:s') . ' ' . $msg . PHP_EOL;
    echo $linha;
    @file_put_contents("$destino/backup.log", $linha, FILE_APPEND);
}

$nome    = 'centro_de_custos_' . date('Y-m-d_His');
$sql     = "$destino/$nome.sql.tmp";
$gz      = "$destino/$nome.sql.gz";
$cnf     = "$destino/$nome.cnf.tmp";
$erros   = "$destino/$nome.err.tmp";

// Remove os temporários mesmo se algo falhar (o .cnf contém a senha do banco)
register_shutdown_function(function () use ($sql, $gz, $cnf, $erros) {
    foreach ([$sql, "$gz.tmp", $cnf, $erros] as $f) if (is_file($f)) unlink($f);
});

try {
    if (!is_dir($destino) && !mkdir($destino, 0700, true)) {
        throw new Exception("Não foi possível criar a pasta $destino.");
    }

    require(__DIR__ . '/../config/config.php'); // $host, $usuario, $senha, $database

    $q = fn($v) => '"' . addcslashes((string) $v, "\\\"") . '"';
    file_put_contents($cnf, "[client]\nhost={$q($host)}\nuser={$q($usuario)}\npassword={$q($senha)}\n");

    $proc = proc_open(
        [$mysqldump, "--defaults-extra-file=$cnf", '--single-transaction', '--routines', '--triggers',
         '--default-character-set=utf8mb4', "--result-file=$sql", $database],
        [2 => ['file', $erros, 'w']],
        $pipes
    );
    $codigo = is_resource($proc) ? proc_close($proc) : -1;
    if ($codigo !== 0) {
        throw new Exception("mysqldump falhou (código $codigo): " . trim((string) @file_get_contents($erros)));
    }

    // O mysqldump só escreve esta linha quando termina por completo
    $fp = fopen($sql, 'rb');
    fseek($fp, -min(300, filesize($sql)), SEEK_END);
    $final = stream_get_contents($fp);
    if (strpos($final, 'Dump completed') === false) throw new Exception('O backup ficou incompleto.');

    rewind($fp);
    $out = gzopen("$gz.tmp", 'wb6');
    while (!feof($fp)) {
        $bloco = fread($fp, 1 << 20);
        if (gzwrite($out, $bloco) !== strlen($bloco)) throw new Exception('Falha ao gravar o arquivo compactado (disco cheio?).');
    }
    fclose($fp);
    gzclose($out);
    if (!rename("$gz.tmp", $gz)) throw new Exception('Falha ao finalizar o arquivo de backup.');

    registrar('OK ' . basename($gz) . ' (' . number_format(filesize($gz) / 1024, 0, ',', '.') . ' KB) - servidor ' . gethostbyname(gethostname()));

    // Só apaga backups antigos depois de um backup novo com sucesso
    foreach (glob("$destino/centro_de_custos_*.sql.gz") as $antigo) {
        if (filemtime($antigo) < time() - DIAS_GUARDADOS * 86400) {
            unlink($antigo);
            registrar('Removido por ter mais de ' . DIAS_GUARDADOS . ' dias: ' . basename($antigo));
        }
    }
} catch (Throwable $e) {
    registrar('ERRO ' . $e->getMessage());
    exit(1);
}
