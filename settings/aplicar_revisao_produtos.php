<?php
// Aplica, uma única vez, a revisão de produtos aprovada em 30/12/2026
// (migrations/2026_12_30_revisao_produtos.json). Somente SUPERADMIN.
// Faz um backup antes e grava tudo em uma só transação: ou aplica tudo, ou nada.
require_once(__DIR__ . '/../protect/require_superadmin.php');
include(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/../product/produto_funcoes.php');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
garantirEstruturaProdutos($mysqli);
$mysqli->query("CREATE TABLE IF NOT EXISTS migracoes_aplicadas (
    nome VARCHAR(100) NOT NULL PRIMARY KEY,
    aplicada_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    usuario VARCHAR(255) NOT NULL,
    resumo TEXT DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

const NOME_REVISAO = '2026_12_30_revisao_produtos';
const ID_A57 = 266;

$nome = $_SESSION['usuario_nome'] ?? 'Usuário';
$partes = explode(' ', trim($nome));
$iniciais = strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));
$primeiro_nome = $partes[0];

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

$revisao = json_decode(file_get_contents(__DIR__ . '/../migrations/' . NOME_REVISAO . '.json'), true, 16, JSON_THROW_ON_ERROR);

function executar(mysqli $mysqli, string $sql, string $tipos, ...$valores): int {
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param($tipos, ...$valores);
    $stmt->execute();
    return $stmt->affected_rows;
}

function linha(mysqli $mysqli, string $sql, string $tipos, ...$valores): ?array {
    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param($tipos, ...$valores);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

function fazerBackup(): void {
    $php = getenv('BACKUP_PHP') ?: 'C:/xampp/php/php.exe';
    $proc = proc_open([$php, realpath(__DIR__ . '/../backup/backup_banco.php')], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $saida = is_resource($proc) ? stream_get_contents($pipes[1]) : '';
    if (!is_resource($proc) || proc_close($proc) !== 0) {
        throw new Exception('O backup falhou, então nada foi alterado. ' . trim($saida));
    }
}

// Move todo o histórico e o estoque de um produto para outro e desativa o cadastro repetido
function juntarProduto(mysqli $mysqli, int $de, int $para): void {
    foreach (['entrada_produto', 'saida_produto', 'estoque_movimento', 'transferencia_estoque', 'produto_aparelhos'] as $tabela) {
        executar($mysqli, "UPDATE $tabela SET id_produto = ? WHERE id_produto = ?", 'ii', $para, $de);
    }
    $stmt = $mysqli->prepare("SELECT id_estoque, id_empresa, quantidade FROM estoque WHERE id_produto = ? FOR UPDATE");
    $stmt->bind_param('i', $de);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $e) {
        $destino = linha($mysqli, "SELECT id_estoque FROM estoque WHERE id_produto = ? AND id_empresa = ? LIMIT 1 FOR UPDATE", 'ii', $para, $e['id_empresa']);
        if ($destino) {
            executar($mysqli, "UPDATE estoque SET quantidade = quantidade + ? WHERE id_estoque = ?", 'ii', $e['quantidade'], $destino['id_estoque']);
            executar($mysqli, "DELETE FROM estoque WHERE id_estoque = ?", 'i', $e['id_estoque']);
        } else {
            executar($mysqli, "UPDATE estoque SET id_produto = ? WHERE id_estoque = ?", 'ii', $para, $e['id_estoque']);
        }
    }
    executar($mysqli, "UPDATE produtos SET ativo = 0 WHERE id = ?", 'i', $de);
}

// Compara com o que foi aprovado; um cadastro alterado depois não é tocado
$normal = fn($v) => mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $v)));
function conferir(mysqli $mysqli, array $revisao, callable $normal, bool $travar): array {
    $atuais = [];
    $res = $mysqli->query("SELECT * FROM produtos" . ($travar ? ' FOR UPDATE' : ''));
    while ($p = $res->fetch_assoc()) $atuais[(int) $p['id']] = $p;
    $mudados = [];
    foreach ($revisao['produtos'] as $r) {
        $p = $atuais[$r['id']] ?? null;
        if (!$p || $normal($p['nome']) !== $normal($r['nome_atual']) || $normal($p['marca']) !== $normal($r['marca_atual'])) {
            $mudados[$r['id']] = $p ? $p['nome'] : 'não existe mais';
        }
    }
    return [$atuais, $mudados];
}

$aplicada = linha($mysqli, "SELECT * FROM migracoes_aplicadas WHERE nome = ?", 's', $rev = NOME_REVISAO);
$erro = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$aplicada) {
    set_time_limit(300);
    try {
        if (!hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
            throw new Exception('Sessão do formulário expirada. Tente novamente.');
        }
        fazerBackup();

        $mysqli->begin_transaction();
        // Ocupa o nome primeiro: um segundo clique espera aqui e falha, sem aplicar de novo
        executar($mysqli, "INSERT INTO migracoes_aplicadas (nome, usuario) VALUES (?, ?)", 'ss', $rev, $nome);

        [$atuais, $mudados] = conferir($mysqli, $revisao, $normal, true);
        $total = fn() => $mysqli->query("SELECT (SELECT SUM(quantidade) FROM estoque), (SELECT SUM(quantidade) FROM entrada_produto),
                                                (SELECT COUNT(*) FROM saida_produto), (SELECT SUM(quantidade * valor_unitario) FROM saida_produto)")->fetch_row();
        $antes = $total();

        $grupo_a57 = [];
        foreach ($revisao['produtos'] as $r) {
            if ($r['id'] === ID_A57 || $r['juntar_em'] === ID_A57) $grupo_a57[] = $r['id'];
        }
        // Os celulares A57 só fazem sentido juntos
        if (array_intersect($grupo_a57, array_keys($mudados))) {
            foreach ($grupo_a57 as $id) $mudados[$id] ??= $atuais[$id]['nome'] ?? '';
        }

        $categorias = [];
        $feitos = ['Corrigir' => 0, 'Juntar' => 0, 'Desativar' => 0];
        foreach ($revisao['produtos'] as $r) {
            if (isset($mudados[$r['id']])) continue;

            if ($r['juntar_em'] && isset($mudados[$r['juntar_em']])) {
                $mudados[$r['id']] = $r['nome_atual'];
                continue;
            }
            if ($r['juntar_em']) {
                juntarProduto($mysqli, $r['id'], $r['juntar_em']);
                $feitos['Juntar']++;
                continue;
            }
            if ($r['acao'] === 'Desativar') {
                executar($mysqli, "UPDATE produtos SET ativo = 0 WHERE id = ?", 'i', $r['id']);
                $feitos['Desativar']++;
                continue;
            }

            if ($r['categoria'] !== null && !isset($categorias[$r['categoria']])) {
                executar($mysqli, "INSERT INTO categorias_produto (nome) VALUES (?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)", 's', $r['categoria']);
                $categorias[$r['categoria']] = $mysqli->insert_id;
            }
            // Categoria, modelo e descrição já preenchidos no sistema são mantidos
            executar($mysqli, "UPDATE produtos SET nome = ?, marca = ?, id_categoria = COALESCE(id_categoria, ?),
                                      modelo = COALESCE(modelo, ?), descricao = COALESCE(descricao, ?) WHERE id = ?",
                'ssissi', $r['nome'], $r['marca'], $categorias[$r['categoria']], $r['modelo'], $r['descricao'], $r['id']);
            $feitos['Corrigir']++;
        }

        // IMEIs dos A57, no lote e na saída de cada um
        $imeis = 0;
        if (!isset($mudados[ID_A57])) {
            executar($mysqli, "UPDATE produtos SET controla_serie = 1 WHERE id = ?", 'i', $id_a57 = ID_A57);
            foreach ($revisao['imeis'] as $i) {
                $lote = linha($mysqli, "SELECT quantidade FROM entrada_produto WHERE id_entrada = ? AND id_produto = ?", 'ii', $i['lote'], $id_a57);
                if (!$lote) throw new Exception("Lote #{$i['lote']} do IMEI {$i['imei']} não encontrado.");
                registrarAparelhos($mysqli, ID_A57, $i['lote'], [$i['imei']]);

                // Se o aparelho saiu depois da revisão, usa a saída atual do lote
                $saida = $i['saida'];
                if ($saida === null && (int) $lote['quantidade'] === 0) {
                    $saida = linha($mysqli, "SELECT id_saida FROM saida_produto WHERE id_lote = ? ORDER BY id_saida DESC LIMIT 1", 'i', $i['lote'])['id_saida'] ?? null;
                }
                if ($saida !== null) {
                    executar($mysqli, "UPDATE produto_aparelhos SET situacao = 'SAIDA' WHERE numero_serie = ?", 's', $i['imei']);
                    executar($mysqli, "INSERT INTO saida_aparelhos (id_saida, id_aparelho) SELECT s.id_saida, a.id
                                       FROM saida_produto s JOIN produto_aparelhos a ON a.numero_serie = ?
                                       WHERE s.id_saida = ? AND s.id_lote = ?", 'sii', $i['imei'], $saida, $i['lote']) === 1
                        || throw new Exception("Saída do IMEI {$i['imei']} não encontrada.");
                }
                conferirAparelhosDoLote($mysqli, $i['lote']);
                $imeis++;
            }
        }

        // Juntar cadastros não pode mudar quantidades nem valores
        if ($total() !== $antes) throw new Exception('Os totais mudaram durante a revisão.');

        $resumo = "{$feitos['Corrigir']} corrigidos, {$feitos['Juntar']} juntados a outro cadastro, {$feitos['Desativar']} desativados, $imeis IMEIs registrados.";
        if ($mudados) $resumo .= ' Não alterados porque mudaram depois da aprovação: IDs ' . implode(', ', array_keys($mudados)) . '.';
        executar($mysqli, "UPDATE migracoes_aplicadas SET resumo = ? WHERE nome = ?", 'ss', $resumo, $rev);
        $mysqli->commit();

        header('Location: aplicar_revisao_produtos.php');
        exit();
    } catch (Throwable $e) {
        try { $mysqli->rollback(); } catch (Throwable $ignorar) {}
        error_log('aplicar_revisao_produtos: ' . $e->getMessage());
        $erro = 'Nada foi alterado. ' . $e->getMessage();
    }
}

if (!$aplicada) {
    [, $mudados] = conferir($mysqli, $revisao, $normal, false);
    $contagem = ['Corrigir' => 0, 'Juntar' => 0, 'Desativar' => 0];
    foreach ($revisao['produtos'] as $r) {
        $contagem[$r['juntar_em'] ? 'Juntar' : ($r['acao'] === 'Desativar' ? 'Desativar' : 'Corrigir')]++;
    }
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Revisão de Produtos</title>
    <link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body>
    <?php include(__DIR__ . '/../sidebar.php'); ?>

    <div class="main">
        <header class="topbar">
            <nav class="topbar-breadcrumb">
                <a href="/centro_de_custos/dashboard/painel.php">Início</a>
                <span>/</span>
                <span class="current">Revisão de produtos</span>
            </nav>
            <div class="topbar-right">
                <span class="topbar-username"><?= h($primeiro_nome) ?></span>
                <div class="topbar-avatar"><?= h($iniciais) ?></div>
            </div>
        </header>

        <div class="content">
            <div class="page-header">
                <div>
                    <span class="page-eyebrow">Produtos</span>
                    <h1 class="page-title"><strong>Revisão</strong> de Produtos</h1>
                </div>
            </div>

            <?php if ($erro): ?>
                <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <span><?= h($erro) ?></span></div>
            <?php endif; ?>

            <div class="card" style="max-width:720px;">
                <div class="card-body">
                <?php if ($aplicada): ?>
                    <div class="alert alert-success">
                        <i class="fas fa-check-circle"></i>
                        <span>Revisão aplicada em <?= date('d/m/Y H:i', strtotime($aplicada['aplicada_em'])) ?> por <?= h($aplicada['usuario']) ?>.</span>
                    </div>
                    <p><?= h($aplicada['resumo']) ?></p>
                    <div class="form-footer"><a href="../product/product_menu.php" class="btn btn-primary">Ver produtos</a></div>
                <?php else: ?>
                    <p>Aplica a lista aprovada na planilha:</p>
                    <ul style="margin:10px 0 16px 20px;line-height:1.8;">
                        <li><strong><?= $contagem['Corrigir'] ?></strong> cadastros com nome, marca, modelo e categoria corrigidos</li>
                        <li><strong><?= $contagem['Juntar'] ?></strong> cadastros repetidos juntados ao principal, com histórico e estoque</li>
                        <li><strong><?= $contagem['Desativar'] ?></strong> cadastros desativados</li>
                        <li><strong><?= count($revisao['imeis']) ?></strong> IMEIs do Galaxy A57 registrados</li>
                    </ul>
                    <?php if ($mudados): ?>
                        <div class="alert alert-warning">
                            <i class="fas fa-exclamation-triangle"></i>
                            <span>Estes mudaram depois da aprovação e não serão alterados: <?= h(implode('; ', array_map(fn($id, $n) => "#$id $n", array_keys($mudados), $mudados))) ?></span>
                        </div>
                    <?php endif; ?>
                    <p style="font-size:13px;color:var(--ink-3);">Um backup do banco é feito antes. Se algo falhar, nada é alterado. Quantidades e valores não mudam.</p>
                    <form method="POST" action="" onsubmit="this.querySelector('button').disabled = true;">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                        <div class="form-footer">
                            <a href="../product/product_menu.php" class="btn btn-secondary">Cancelar</a>
                            <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Fazer backup e aplicar</button>
                        </div>
                    </form>
                <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
