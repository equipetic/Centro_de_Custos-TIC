<?php
// Corrige, uma única vez, os valores das saídas. Somente SUPERADMIN.
//  1. Passa a guardar centavos e recupera os das saídas antigas pelo lote de origem.
//  2. Opcional: valores digitados sem a vírgula (100 vezes maiores).
//  3. Opcional: saídas antigas sem valor, preenchidas com o valor do lote.
// Faz um backup antes; as alterações de dados são gravadas em uma só transação.
require_once(__DIR__ . '/../protect/require_superadmin.php');
include(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/../product/produto_funcoes.php');
require_once(__DIR__ . '/../product/stock_history_table.php');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli->query("CREATE TABLE IF NOT EXISTS migracoes_aplicadas (
    nome VARCHAR(100) NOT NULL PRIMARY KEY,
    aplicada_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    usuario VARCHAR(255) NOT NULL,
    resumo TEXT DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
garantirTabelaHistorico($mysqli);

const NOME_CORRECAO = '2026_12_30_valores_saidas';

// Lotes digitados sem a vírgula: [id_entrada => valor gravado]. O correto é o valor / 100.
const LOTES_SEM_VIRGULA = [
    408 => '607488.00', 421 => '481238.00', 391 => '462488.00', 297 => '462488.00',
    355 => '428876.00', 415 => '349077.00', 356 => '135359.00', 427 => '118990.00',
];

// Saída cujo valor é o do lote arredondado para real inteiro
const SQL_CENTAVOS  = "FROM saida_produto s JOIN entrada_produto l ON l.id_entrada = s.id_lote AND l.id_produto = s.id_produto
                       WHERE s.valor_unitario = ROUND(l.valor_unitario, 0) AND s.valor_unitario <> l.valor_unitario";
const SQL_SEM_VALOR = "FROM saida_produto s JOIN entrada_produto l ON l.id_entrada = s.id_lote AND l.id_produto = s.id_produto
                       WHERE s.valor_unitario IS NULL AND l.valor_unitario IS NOT NULL";

$nome = $_SESSION['usuario_nome'] ?? 'Usuário';
$partes = explode(' ', trim($nome));
$iniciais = strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));
$primeiro_nome = $partes[0];
$moeda = fn($v) => 'R$ ' . number_format((float) $v, 2, ',', '.');

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

function fazerBackup(): void {
    $php = getenv('BACKUP_PHP') ?: 'C:/xampp/php/php.exe';
    $proc = proc_open([$php, realpath(__DIR__ . '/../backup/backup_banco.php')], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $saida = is_resource($proc) ? stream_get_contents($pipes[1]) : '';
    if (!is_resource($proc) || proc_close($proc) !== 0) {
        throw new Exception('O backup falhou, então nada foi alterado. ' . trim($saida));
    }
}

// Lotes sem vírgula que ainda estão com o valor errado, com as saídas de cada um
function lotesSemVirgula(mysqli $mysqli, bool $travar = false): array {
    $ids = implode(',', array_keys(LOTES_SEM_VIRGULA));
    $res = $mysqli->query("SELECT l.id_entrada, l.id_empresa, l.id_produto, l.quantidade, l.valor_unitario, l.valor_total, l.frete, l.data_entrada,
                                  p.nome, emp.nome AS empresa
                           FROM entrada_produto l JOIN produtos p ON p.id = l.id_produto JOIN empresas emp ON emp.id = l.id_empresa
                           WHERE l.id_entrada IN ($ids) ORDER BY l.valor_unitario DESC" . ($travar ? ' FOR UPDATE' : ''));
    $lotes = [];
    while ($l = $res->fetch_assoc()) {
        if ($l['valor_unitario'] === LOTES_SEM_VIRGULA[$l['id_entrada']]) $lotes[] = $l;
    }
    return $lotes;
}

$stmt = $mysqli->prepare("SELECT * FROM migracoes_aplicadas WHERE nome = ?");
$rev = NOME_CORRECAO;
$stmt->bind_param('s', $rev);
$stmt->execute();
$aplicada = $stmt->get_result()->fetch_assoc();
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$aplicada) {
    set_time_limit(300);
    try {
        if (!hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
            throw new Exception('Sessão do formulário expirada. Tente novamente.');
        }
        fazerBackup();

        // Só amplia a precisão da coluna; nenhum valor muda aqui. O sql_mode vazio evita que
        // saídas antigas com data 0000-00-00 impeçam a alteração.
        $modo = $mysqli->query("SELECT @@SESSION.sql_mode")->fetch_row()[0];
        $mysqli->query("SET SESSION sql_mode = ''");
        $mysqli->query("ALTER TABLE saida_produto MODIFY valor_unitario DECIMAL(10,2) DEFAULT NULL");
        $mysqli->query("SET SESSION sql_mode = '" . $mysqli->real_escape_string($modo) . "'");

        $mysqli->begin_transaction();
        $stmt = $mysqli->prepare("INSERT INTO migracoes_aplicadas (nome, usuario) VALUES (?, ?)");
        $stmt->bind_param('ss', $rev, $nome);
        $stmt->execute();

        $mysqli->query(preg_replace('/^FROM (.*?)WHERE/s', 'UPDATE $1 SET s.valor_unitario = l.valor_unitario WHERE', SQL_CENTAVOS));
        $resumo = [$mysqli->affected_rows . ' saídas com os centavos recuperados'];

        if (!empty($_POST['virgula'])) {
            $lotes = lotesSemVirgula($mysqli, true);
            $n_saidas = 0;
            $id_usuario = (int) $_SESSION['id'];
            foreach ($lotes as $l) {
                $errado = $l['valor_unitario'];
                $certo  = number_format($errado / 100, 2, '.', '');

                // O total da entrada cai a diferença de cada unidade comprada: (total - frete) / valor errado
                $total = $l['valor_total'] === null ? null
                    : number_format(($l['valor_total'] - (float) $l['frete']) / 100 + (float) $l['frete'], 2, '.', '');
                $stmt = $mysqli->prepare("UPDATE entrada_produto SET valor_unitario = ?, valor_total = ? WHERE id_entrada = ?");
                $stmt->bind_param('ssi', $certo, $total, $l['id_entrada']);
                $stmt->execute();

                $stmt = $mysqli->prepare("UPDATE saida_produto SET valor_unitario = ? WHERE id_lote = ? AND valor_unitario = ?");
                $stmt->bind_param('sis', $certo, $l['id_entrada'], $errado);
                $stmt->execute();
                $n_saidas += $stmt->affected_rows;

                $stmt = $mysqli->prepare("INSERT INTO estoque_historico
                    (id_usuario, usuario_nome, id_estoque, empresa_nome, produto_nome, id_lote, quantidade_anterior, quantidade_nova, valor_anterior, valor_novo, detalhe)
                    VALUES (?, ?, COALESCE((SELECT id_estoque FROM estoque WHERE id_empresa = ? AND id_produto = ? LIMIT 1), 0), ?, ?, ?, ?, ?, ?, ?,
                            'Valor digitado sem a vírgula, corrigido na entrada e nas saídas')");
                $stmt->bind_param('isiissiiiss', $id_usuario, $nome, $l['id_empresa'], $l['id_produto'], $l['empresa'], $l['nome'],
                    $l['id_entrada'], $l['quantidade'], $l['quantidade'], $errado, $certo);
                $stmt->execute();
            }
            $resumo[] = count($lotes) . " entradas e $n_saidas saídas com a vírgula corrigida";
        }

        if (!empty($_POST['sem_valor'])) {
            $mysqli->query(preg_replace('/^FROM (.*?)WHERE/s', 'UPDATE $1 SET s.valor_unitario = l.valor_unitario WHERE', SQL_SEM_VALOR));
            $resumo[] = $mysqli->affected_rows . ' saídas sem valor preenchidas pelo lote';
        }

        $resumo = implode('; ', $resumo) . '.';
        $stmt = $mysqli->prepare("UPDATE migracoes_aplicadas SET resumo = ? WHERE nome = ?");
        $stmt->bind_param('ss', $resumo, $rev);
        $stmt->execute();
        $mysqli->commit();

        header('Location: corrigir_valores_saidas.php');
        exit();
    } catch (Throwable $e) {
        try { $mysqli->rollback(); } catch (Throwable $ignorar) {}
        error_log('corrigir_valores_saidas: ' . $e->getMessage());
        $erro = 'Nenhum valor foi alterado. ' . $e->getMessage();
    }
}

if (!$aplicada) {
    $n_centavos = $mysqli->query("SELECT COUNT(*) " . SQL_CENTAVOS)->fetch_row()[0];
    [$n_sem_valor, $soma_sem_valor] = $mysqli->query("SELECT COUNT(*), COALESCE(SUM(s.quantidade * l.valor_unitario), 0) " . SQL_SEM_VALOR)->fetch_row();
    $lotes = lotesSemVirgula($mysqli);
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Corrigir valores das saídas</title>
    <link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .opcao { display: flex; gap: 10px; align-items: flex-start; padding: 14px 0; border-top: 1px solid var(--border); }
        .opcao input { width: 16px; height: 16px; margin-top: 3px; accent-color: var(--accent); flex: none; }
        .opcao strong { font-weight: 500; }
        .opcao p { margin: 4px 0 0; font-size: 13px; color: var(--ink-3); }
        .lotes { width: 100%; border-collapse: collapse; font-size: 12.5px; margin-top: 10px; }
        .lotes td, .lotes th { padding: 6px 8px; border-bottom: 1px solid var(--border-subtle); text-align: left; }
        .lotes .v { text-align: right; white-space: nowrap; font-family: var(--font-mono); }
    </style>
</head>
<body>
    <?php include(__DIR__ . '/../sidebar.php'); ?>

    <div class="main">
        <header class="topbar">
            <nav class="topbar-breadcrumb">
                <a href="/centro_de_custos/dashboard/painel.php">Início</a>
                <span>/</span>
                <span class="current">Corrigir valores</span>
            </nav>
            <div class="topbar-right">
                <span class="topbar-username"><?= h($primeiro_nome) ?></span>
                <div class="topbar-avatar"><?= h($iniciais) ?></div>
            </div>
        </header>

        <div class="content">
            <div class="page-header">
                <div>
                    <span class="page-eyebrow">Saídas</span>
                    <h1 class="page-title"><strong>Corrigir</strong> valores</h1>
                </div>
            </div>

            <?php if ($erro): ?>
                <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <span><?= h($erro) ?></span></div>
            <?php endif; ?>

            <div class="card" style="max-width:820px;">
                <div class="card-body">
                <?php if ($aplicada): ?>
                    <div class="alert alert-success">
                        <i class="fas fa-check-circle"></i>
                        <span>Correção aplicada em <?= date('d/m/Y H:i', strtotime($aplicada['aplicada_em'])) ?> por <?= h($aplicada['usuario']) ?>.</span>
                    </div>
                    <p><?= h($aplicada['resumo']) ?></p>
                    <div class="form-footer"><a href="../product/product_rel_departure.php" class="btn btn-primary">Ver relatório de saídas</a></div>
                <?php else: ?>
                    <form method="POST" action="" onsubmit="this.querySelector('button').disabled = true;">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">

                        <label class="opcao" style="border-top:none;padding-top:0;">
                            <input type="checkbox" checked disabled>
                            <span>
                                <strong>Guardar centavos e recuperar os de <?= (int) $n_centavos ?> saídas</strong>
                                <p>O valor vem do lote de origem de cada saída.</p>
                            </span>
                        </label>

                        <?php if ($lotes): ?>
                        <label class="opcao">
                            <input type="checkbox" name="virgula" value="1">
                            <span style="flex:1;">
                                <strong>Corrigir <?= count($lotes) ?> entradas digitadas sem a vírgula, e as saídas delas</strong>
                                <p>Confira os valores abaixo com as notas antes de marcar.</p>
                                <table class="lotes">
                                    <tr><th>Lote</th><th>Produto</th><th>Entrada</th><th class="v">Está</th><th class="v">Ficará</th></tr>
                                    <?php foreach ($lotes as $l): ?>
                                        <tr>
                                            <td>#<?= (int) $l['id_entrada'] ?></td>
                                            <td><?= h($l['nome']) ?></td>
                                            <td><?= date('d/m/Y', strtotime($l['data_entrada'])) ?></td>
                                            <td class="v"><?= $moeda($l['valor_unitario']) ?></td>
                                            <td class="v"><strong><?= $moeda($l['valor_unitario'] / 100) ?></strong></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </table>
                            </span>
                        </label>
                        <?php endif; ?>

                        <?php if ($n_sem_valor): ?>
                        <label class="opcao">
                            <input type="checkbox" name="sem_valor" value="1">
                            <span>
                                <strong>Preencher <?= (int) $n_sem_valor ?> saídas antigas que estão sem valor</strong>
                                <p>Usa o valor do lote de cada uma. Soma <?= $moeda($soma_sem_valor) ?> aos relatórios dos meses delas.</p>
                            </span>
                        </label>
                        <?php endif; ?>

                        <p style="font-size:13px;color:var(--ink-3);">Um backup do banco é feito antes. Se algo falhar, nenhum valor é alterado.</p>
                        <div class="form-footer">
                            <a href="../product/product_rel_departure.php" class="btn btn-secondary">Cancelar</a>
                            <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Fazer backup e corrigir</button>
                        </div>
                    </form>
                <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
