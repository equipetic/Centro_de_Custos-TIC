<?php
// Edição de estoque (quantidade disponível e valor unitário). Somente SUPERADMIN.
//
// A quantidade disponível e o valor ficam nos lotes (entrada_produto); a tabela
// estoque guarda apenas o total por empresa/produto. Por isso a edição é feita
// lote a lote e o total do estoque é recalculado na mesma transação.
// Cada alteração é registrada em estoque_historico; se o registro falhar, nada é salvo.
include(__DIR__ . '/../protect/require_superadmin.php');
include(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/stock_history_table.php');
require_once(__DIR__ . '/stock_lot_rules.php');
garantirEstruturaProdutos($mysqli);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const VALOR_MAXIMO = 99999999.99; // limite da coluna decimal(10,2)
const QTD_MAXIMA   = 2147483647;  // limite da coluna int(11)

$nome = $_SESSION['usuario_nome'] ?? 'Usuário';
$partes = explode(' ', trim($nome));
$iniciais = strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));
$primeiro_nome = $partes[0];

$id_estoque = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id_estoque) {
    header("Location: product_stock.php");
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function carregarLotes(mysqli $mysqli, int $id_empresa, int $id_produto, bool $travar = false): array {
    $stmt = $mysqli->prepare("SELECT id_entrada, quantidade, valor_unitario, data_entrada
                              FROM entrada_produto
                              WHERE id_empresa = ? AND id_produto = ?
                              ORDER BY (quantidade > 0) DESC, data_entrada ASC, id_entrada ASC"
                              . ($travar ? " FOR UPDATE" : ""));
    $stmt->bind_param('ii', $id_empresa, $id_produto);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function lerQuantidade($valor): int {
    $qtd = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => QTD_MAXIMA]]);
    if ($qtd === false) throw new Exception('Quantidade inválida: informe um número inteiro igual ou maior que zero.');
    return $qtd;
}

function lerValor($valor): string {
    $v = filter_var(str_replace(',', '.', trim((string) $valor)), FILTER_VALIDATE_FLOAT);
    if ($v === false || $v < 0 || $v > VALOR_MAXIMO) throw new Exception('Valor unitário inválido.');
    return number_format($v, 2, '.', '');
}

$stmt = $mysqli->prepare("SELECT e.id_estoque, e.id_empresa, e.id_produto, e.quantidade,
                                 emp.nome AS empresa_nome, p.nome AS produto_nome, p.controla_serie
                          FROM estoque e
                          JOIN empresas emp ON emp.id = e.id_empresa
                          JOIN produtos p   ON p.id = e.id_produto
                          WHERE e.id_estoque = ?");
$stmt->bind_param('i', $id_estoque);
$stmt->execute();
$estoque = $stmt->get_result()->fetch_assoc();

if (!$estoque) {
    $_SESSION['error'] = 'Registro de estoque não encontrado.';
    header("Location: product_stock.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $em_transacao = false;

    try {
        if (!hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
            throw new Exception('Sessão do formulário expirada. Tente novamente.');
        }

        garantirTabelaHistorico($mysqli);

        $mysqli->begin_transaction();
        $em_transacao = true;

        $msg_conflito = 'O estoque foi movimentado enquanto você editava. Confira os valores atuais e tente novamente.';

        $empresaId = (int) $estoque['id_empresa'];
        $produtoId = (int) $estoque['id_produto'];
        $stmt = $mysqli->prepare("SELECT controla_serie, ativo FROM produtos WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $produtoId);
        $stmt->execute();
        $produtoAtual = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$produtoAtual || (bool) $produtoAtual['controla_serie'] !== (bool) $estoque['controla_serie']) throw new DomainException($msg_conflito);
        // Mesma ordem de travamento das movimentações: produto, lotes, aparelhos e estoque.
        $lotesAntes = ticLotes($mysqli, $empresaId, $produtoId, true);
        $saldosAntes = ticSaldos($mysqli, $empresaId, $produtoId, true);
        if (count($saldosAntes) !== 1 || (int) $saldosAntes[0]['id_estoque'] !== $id_estoque)
            throw new DomainException('Estoque ausente ou duplicado. Revise o cadastro antes de editar.');
        $parConsistente = true;
        try { ticConferirPar($lotesAntes, $saldosAntes); }
        catch (DomainException $e) { $parConsistente = false; }
        $mudou_qtd = $alterouSeries = false;
        $lotes = carregarLotes($mysqli, $empresaId, $produtoId, true);

        $stmt = $mysqli->prepare("SELECT quantidade FROM estoque WHERE id_estoque = ? FOR UPDATE");
        $stmt->bind_param('i', $id_estoque);
        $stmt->execute();
        $atual = $stmt->get_result()->fetch_assoc();
        if (!$atual || (string) (int) $atual['quantidade'] !== ($_POST['estoque_original'] ?? '')) {
            throw new Exception($msg_conflito);
        }

        $hist = $mysqli->prepare("INSERT INTO estoque_historico
            (id_usuario, usuario_nome, id_estoque, empresa_nome, produto_nome, id_lote,
             quantidade_anterior, quantidade_nova, valor_anterior, valor_novo, detalhe)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $registrar = function (?int $id_lote, int $qtd_ant, int $qtd_nova, ?string $valor_ant, ?string $valor_novo, ?string $detalhe = null)
            use ($hist, $nome, $id_estoque, $estoque) {
            $id_usuario = (int) $_SESSION['id'];
            $hist->bind_param(
                'isissiiisss',
                $id_usuario, $nome, $id_estoque, $estoque['empresa_nome'], $estoque['produto_nome'],
                $id_lote, $qtd_ant, $qtd_nova, $valor_ant, $valor_novo, $detalhe
            );
            $hist->execute();
        };

        if ($lotes) {
            $enviados = is_array($_POST['lotes'] ?? null) ? $_POST['lotes'] : [];
            $total = 0;
            $pendentes = [];
            $mudou_qtd = false;

            $upd = $mysqli->prepare("UPDATE entrada_produto SET quantidade = ?, valor_unitario = ? WHERE id_entrada = ?");

            foreach ($lotes as $lote) {
                $id_lote = (int) $lote['id_entrada'];
                $form    = $enviados[$id_lote] ?? null;

                // Lote ausente no formulário ou alterado depois que a página foi aberta
                if (
                    !is_array($form) ||
                    (string) $lote['quantidade'] !== ($form['qtd_original'] ?? '') ||
                    (string) $lote['valor_unitario'] !== ($form['valor_original'] ?? '')
                ) {
                    throw new Exception($msg_conflito);
                }

                $qtd    = lerQuantidade($form['quantidade'] ?? '');
                $valor  = lerValor($form['valor_unitario'] ?? '');
                $total += $qtd;
                $mudou_qtd = $mudou_qtd || $qtd !== (int) $lote['quantidade'];

                // IMEIs / nº de série em estoque neste lote
                $detalhe = null;
                if ($estoque['controla_serie']) {
                    $atuais = aparelhosNoLote($mysqli, $id_lote, true);
                    if (implode(',', $atuais) !== ($form['series_original'] ?? '')) throw new Exception($msg_conflito);

                    $novas    = lerSeries((string) ($form['series'] ?? ''));
                    $incluir  = array_values(array_diff($novas, $atuais));
                    $remover  = array_diff($atuais, $novas);
                    $alterouSeries = $alterouSeries || (bool) ($incluir || $remover);
                    foreach (array_keys($remover) as $id_aparelho) {
                        $historico = $mysqli->prepare("SELECT id_saida FROM saida_aparelhos WHERE id_aparelho = ? FOR UPDATE");
                        $historico->bind_param('i', $id_aparelho);
                        $historico->execute();
                        $possuiHistorico = $historico->get_result()->num_rows > 0;
                        $historico->close();
                        if ($possuiHistorico) throw new DomainException('Não é possível remover um aparelho com histórico de saídas por edição direta.');
                        $del = $mysqli->prepare("DELETE FROM produto_aparelhos WHERE id = ?");
                        $del->bind_param('i', $id_aparelho);
                        $del->execute();
                        $del->close();
                    }
                    $pendentes[$id_lote] = $incluir;
                    $detalhe = implode(' | ', array_filter([
                        $incluir ? 'IMEI incluído: ' . implode(', ', $incluir) : '',
                        $remover ? 'IMEI removido: ' . implode(', ', $remover) : '',
                    ])) ?: null;
                }

                if ($detalhe !== null || $qtd !== (int) $lote['quantidade'] || $valor !== (string) $lote['valor_unitario']) {
                    $upd->bind_param('isi', $qtd, $valor, $id_lote);
                    $upd->execute();
                    $registrar($id_lote, (int) $lote['quantidade'], $qtd, $lote['valor_unitario'], $valor, $detalhe);
                }
            }

            // Só inclui depois de remover em todos os lotes, para permitir mover um IMEI entre eles
            foreach ($pendentes as $id_lote => $incluir) {
                registrarAparelhos($mysqli, (int) $estoque['id_produto'], $id_lote, $incluir);
            }
            foreach (array_keys($pendentes) as $id_lote) conferirAparelhosDoLote($mysqli, $id_lote);

            // Itens antigos podem ter total diferente da soma dos lotes. Mudar só valor ou IMEI não mexe no total
            if (!$mudou_qtd) $total = (int) $atual['quantidade'];

            if ($total > QTD_MAXIMA) throw new Exception('Quantidade total acima do limite permitido.');
        } else {
            // Sem lote não é possível mudar o saldo por edição direta.
            $total = lerQuantidade($_POST['quantidade'] ?? '');
            if ($total !== (int) $atual['quantidade'])
                throw new DomainException('Não é possível alterar estoque sem lote vinculado. Revise o histórico e o cadastro.');
        }

        if ((int) $produtoAtual['ativo'] !== 1 && ($mudou_qtd || $alterouSeries || $total !== (int) $atual['quantidade']) && $total !== 0)
            throw new DomainException('Produto inativo. Reative-o antes de registrar saldo ou aparelhos em estoque.');
        if (!$parConsistente && $mudou_qtd)
            throw new DomainException('Estoque divergente. Utilize a central de conciliação para alterar quantidades após conferência física.');
        // Linha do total (lote NULL): registra a alteração do saldo.
        if ($total !== (int) $atual['quantidade']) {
            $registrar(null, (int) $atual['quantidade'], $total, null, null);
        }

        $stmt = $mysqli->prepare("UPDATE estoque SET quantidade = ? WHERE id_estoque = ?");
        $stmt->bind_param('ii', $total, $id_estoque);
        $stmt->execute();

        if ($parConsistente || $mudou_qtd || $alterouSeries)
            ticConferirPar(ticLotes($mysqli, $empresaId, $produtoId, true), ticSaldos($mysqli, $empresaId, $produtoId, true));
        $mysqli->commit();

        $_SESSION['success'] = 'Estoque de "' . $estoque['produto_nome'] . '" atualizado com sucesso!';
        header("Location: product_stock.php");
        exit();

    } catch (Throwable $e) {
        if ($em_transacao) $mysqli->rollback();
        if ($e instanceof mysqli_sql_exception) {
            error_log('product_stock_edit: ' . $e->getMessage());
            $_SESSION['error'] = 'Erro no banco de dados. Nenhuma alteração foi salva.';
        } else {
            $_SESSION['error'] = $e->getMessage();
        }
        header("Location: product_stock_edit.php?id=" . $id_estoque);
        exit();
    }
}

$lotes = carregarLotes($mysqli, (int) $estoque['id_empresa'], (int) $estoque['id_produto']);
$soma_lotes = array_sum(array_column($lotes, 'quantidade'));
$divergente = $lotes && $soma_lotes != $estoque['quantidade'];
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Editar Estoque</title>
    <link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .readonly-box {
            background: var(--paper-2); border: 1px solid var(--border);
            border-radius: var(--radius-sm); padding: 10px 14px;
            color: var(--ink-3); font-size: 13.5px;
        }
        .lotes-wrap { overflow-x: auto; margin-bottom: 16px; }
        .lotes { width: 100%; border-collapse: collapse; font-size: 13.5px; }
        .lotes th {
            text-align: left; padding: 9px 12px; font-family: var(--font-mono);
            font-size: 10.5px; font-weight: 500; letter-spacing: .1em; text-transform: uppercase;
            color: var(--ink-4); background: var(--paper-2);
            border-bottom: 1px solid var(--border-strong); white-space: nowrap;
        }
        .lotes td { padding: 9px 12px; border-bottom: 1px solid var(--border-subtle); color: var(--ink-2); white-space: nowrap; }
        .lotes .form-control { min-width: 110px; }
        .lotes tfoot td { font-weight: 600; color: var(--ink); border-bottom: none; }
    </style>
</head>
<body>
    <?php include(__DIR__ . '/../sidebar.php'); ?>

    <div class="main">
        <header class="topbar">
            <nav class="topbar-breadcrumb">
                <a href="/centro_de_custos/dashboard/painel.php">Início</a>
                <span>/</span>
                <a href="/centro_de_custos/product/product_stock.php">Estoque</a>
                <span>/</span>
                <span class="current">Editar</span>
            </nav>
            <div class="topbar-right">
                <span class="topbar-username"><?= $h($primeiro_nome) ?></span>
                <div class="topbar-avatar"><?= $h($iniciais) ?></div>
            </div>
        </header>

        <div class="content">

            <div class="page-header">
                <div>
                    <span class="page-eyebrow">Produtos</span>
                    <h1 class="page-title"><strong>Editar</strong> Estoque</h1>
                </div>
                <a href="product_stock.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Voltar
                </a>
            </div>

            <?php if (isset($_SESSION['error'])): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i>
                    <?= $h($_SESSION['error']) ?>
                </div>
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>

            <?php if ($divergente): ?>
                <div class="alert alert-warning">
                    <i class="fas fa-exclamation-triangle"></i>
                    <span>O total em estoque (<?= (int) $estoque['quantidade'] ?>) está diferente da soma dos lotes
                    (<?= (int) $soma_lotes ?>). O total só muda se você alterar alguma
                    quantidade: nesse caso, passa a ser a soma dos lotes. Confira a contagem física e ajuste todos os lotes.</span>
                </div>
            <?php endif; ?>

            <div class="card" style="max-width: 760px; margin: 0 auto;">
                <div class="card-header">
                    <span class="card-header-title"><i class="fas fa-pen"></i> Estoque #<?= (int) $estoque['id_estoque'] ?></span>
                </div>
                <div class="card-body">

                    <div class="form-group">
                        <label class="form-label">Empresa / Produto</label>
                        <div class="readonly-box">
                            <?= $h($estoque['empresa_nome']) ?> &mdash; <?= $h($estoque['produto_nome']) ?>
                        </div>
                    </div>

                    <form method="POST" action="">
                        <input type="hidden" name="csrf_token" value="<?= $h($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="estoque_original" value="<?= (int) $estoque['quantidade'] ?>">

                        <?php if ($lotes): ?>
                            <div class="lotes-wrap">
                                <table class="lotes">
                                    <thead>
                                        <tr>
                                            <th>Lote</th>
                                            <th>Data Entrada</th>
                                            <th>Qtd Disponível</th>
                                            <th>Valor Unitário (R$)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($lotes as $lote): $campo = 'lotes[' . (int) $lote['id_entrada'] . ']'; ?>
                                        <tr>
                                            <td>#<?= (int) $lote['id_entrada'] ?></td>
                                            <td><?= $lote['data_entrada'] ? date('d/m/Y', strtotime($lote['data_entrada'])) : '—' ?></td>
                                            <td>
                                                <input type="hidden" name="<?= $campo ?>[qtd_original]" value="<?= $h($lote['quantidade']) ?>">
                                                <input type="number" step="1" min="0" class="form-control js-qtd" required
                                                       aria-label="Quantidade do lote <?= (int) $lote['id_entrada'] ?>"
                                                       name="<?= $campo ?>[quantidade]" value="<?= $h($lote['quantidade']) ?>">
                                            </td>
                                            <td>
                                                <input type="hidden" name="<?= $campo ?>[valor_original]" value="<?= $h($lote['valor_unitario']) ?>">
                                                <input type="number" step="0.01" min="0" max="<?= VALOR_MAXIMO ?>" class="form-control" required
                                                       aria-label="Valor unitário do lote <?= (int) $lote['id_entrada'] ?>"
                                                       name="<?= $campo ?>[valor_unitario]" value="<?= $h($lote['valor_unitario']) ?>">
                                            </td>
                                        </tr>
                                        <?php if ($estoque['controla_serie']): $series_lote = aparelhosNoLote($mysqli, (int) $lote['id_entrada']); ?>
                                        <tr>
                                            <td colspan="4" style="padding-top:0;">
                                                <input type="hidden" name="<?= $campo ?>[series_original]" value="<?= $h(implode(',', $series_lote)) ?>">
                                                <label class="form-hint" for="series<?= (int) $lote['id_entrada'] ?>">IMEI / nº de série em estoque no lote #<?= (int) $lote['id_entrada'] ?>, um por linha (<?= count($series_lote) ?> de <?= (int) $lote['quantidade'] ?> identificados)</label>
                                                <textarea class="form-control" style="font-family:var(--font-mono);font-size:12px;min-height:60px;" rows="<?= min(6, max(2, count($series_lote))) ?>"
                                                          id="series<?= (int) $lote['id_entrada'] ?>" name="<?= $campo ?>[series]"><?= $h(implode("\n", $series_lote)) ?></textarea>
                                            </td>
                                        </tr>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <td colspan="2">Novo total em estoque</td>
                                            <td colspan="2" id="totalEstoque"><?= (int) $estoque['quantidade'] ?></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                            <span class="form-hint">O novo valor vale para as próximas saídas. Saídas já registradas e o valor total da nota de entrada não mudam.</span>
                        <?php else: ?>
                            <div class="form-group">
                                <label class="form-label" for="quantidade">Quantidade <span class="form-required">*</span></label>
                                <input type="number" step="1" min="0" class="form-control" id="quantidade" name="quantidade" required
                                       value="<?= (int) $estoque['quantidade'] ?>">
                                <span class="form-hint">Este item não tem lote de entrada, por isso não há valor unitário para editar. Para definir um valor, registre uma entrada.</span>
                            </div>
                        <?php endif; ?>

                        <div class="form-footer">
                            <a href="product_stock.php" class="btn btn-secondary">Cancelar</a>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-check"></i> Salvar Alterações
                            </button>
                        </div>
                    </form>

                </div>
            </div>
        </div>
    </div>

    <script>
    const camposQtd = document.querySelectorAll('.js-qtd');
    camposQtd.forEach(c => c.addEventListener('input', () => {
        let total = 0, mudou = false;
        camposQtd.forEach(i => {
            total += parseInt(i.value, 10) || 0;
            mudou = mudou || i.value !== i.defaultValue;
        });
        document.getElementById('totalEstoque').textContent = mudou ? total : <?= (int) $estoque['quantidade'] ?>;
    }));
    </script>
</body>
</html>
