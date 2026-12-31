<?php
include(__DIR__ . '/../config/config.php');
include(__DIR__ . '/../protect/require_superadmin.php');
require_once(__DIR__ . '/stock_lot_rules.php');
require_once(__DIR__ . '/departure_rules.php');
garantirEstruturaProdutos($mysqli);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$nome = $_SESSION['usuario_nome'] ?? 'Usuário';
$partes = explode(' ', trim($nome));
$iniciais = strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));
$primeiro_nome = $partes[0];

$id_saida = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id_saida) {
    header("Location: product_rel_departure.php");
    exit();
}

function carregarSaida($mysqli, $id_saida) {
    $sql = "SELECT s.*, p.nome AS produto_nome, emp.nome AS empresa_nome,
                   ent.id_empresa AS lote_id_empresa, ent.id_produto AS lote_id_produto,
                   ent.quantidade AS lote_quantidade
            FROM saida_produto s
            JOIN produtos p   ON s.id_produto = p.id
            JOIN empresas emp ON s.id_empresa = emp.id
            LEFT JOIN entrada_produto ent ON ent.id_entrada = s.id_lote
            WHERE s.id_saida = ?";
    $stmt = $mysqli->prepare($sql);
    if ($stmt === false) die("Erro na preparação da consulta: " . $mysqli->error);
    $stmt->bind_param('i', $id_saida);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

// Aparelhos (IMEI / nº de série) desta saída: [id => numero_serie]
function aparelhosDaSaida(mysqli $mysqli, int $id_saida): array {
    $stmt = $mysqli->prepare("SELECT a.id, a.numero_serie FROM saida_aparelhos sa
                              JOIN produto_aparelhos a ON a.id = sa.id_aparelho
                              WHERE sa.id_saida = ? ORDER BY a.numero_serie");
    $stmt->bind_param('i', $id_saida);
    $stmt->execute();
    return array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'numero_serie', 'id');
}

$saida = carregarSaida($mysqli, $id_saida);
if (!$saida) {
    $_SESSION['error'] = 'Registro de saída não encontrado.';
    header("Location: product_rel_departure.php");
    exit();
}

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
function snapshotEdicaoSaida(array $saida, array $aparelhos): string {
    return hash('sha256', serialize([(string) $saida['quantidade'], (int) $saida['id_lote'],
        (int) $saida['id_produto'], (int) $saida['id_empresa'], $aparelhos]));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $_SESSION['error'] = 'Sessão do formulário expirada. Reabra a edição.';
        header("Location: product_departure_edit.php?id=" . $id_saida); exit;
    }
    $id_setor       = filter_input(INPUT_POST, 'id_setor', FILTER_VALIDATE_INT);
    $responsavel    = trim($_POST['responsavel'] ?? '');
    $quantidadeRaw  = $_POST['quantidade'] ?? '';
    $quantidade     = is_string($quantidadeRaw) && preg_match('/^\d+(?:[.,]0+)?$/D', $quantidadeRaw) ? (float) str_replace(',', '.', $quantidadeRaw) : 0;
    $valor_unitario = (float) str_replace(',', '.', preg_replace('/[^0-9,\.]/', '', $_POST['valor_unitario'] ?? ''));
    $tipo_custo     = $_POST['tipo_custo'] ?? '';
    $data_saida     = $_POST['data_saida'] ?? '';
    $numero_ticket  = trim($_POST['numero_ticket'] ?? '');
    $id_cidade      = filter_input(INPUT_POST, 'id_cidade', FILTER_VALIDATE_INT);
    $id_estado      = filter_input(INPUT_POST, 'id_estado', FILTER_VALIDATE_INT);
    $observacao     = trim($_POST['observacao'] ?? '');

    if (
        !$id_setor || $responsavel === '' || $quantidade <= 0 || $quantidade > 2147483647 || empty($tipo_custo) ||
        empty($data_saida) || $numero_ticket === '' || !$id_cidade || !$id_estado
    ) {
        $_SESSION['error'] = 'Preencha todos os campos obrigatórios corretamente.';
        header("Location: product_departure_edit.php?id=" . $id_saida);
        exit();
    }

    if (!DateTime::createFromFormat('Y-m-d', $data_saida)) {
        $_SESSION['error'] = 'Formato de data inválido! Use Y-m-d.';
        header("Location: product_departure_edit.php?id=" . $id_saida);
        exit();
    }

    // Para registros agrupados, o comprovante é imutável e a edição precisa ser auditada.
    $documentoSaida = null;
    if (ticTabelaExiste($mysqli,'saida_documento_itens')) {
        $documentoSaida = catalogQuery($mysqli,'SELECT id_documento FROM saida_documento_itens WHERE id_saida=?','i',[$id_saida])[0]['id_documento'] ?? null;
        if ($documentoSaida && !departureReady($mysqli)) {
            $_SESSION['error'] = 'Histórico indisponível. Execute a migração de documentos de saída antes de editar.';
            header("Location: product_departure_edit.php?id=" . $id_saida); exit;
        }
    }
    $mysqli->begin_transaction();

    try {
        // Trava a linha de saída atual para evitar condições de corrida
        $stmt = $mysqli->prepare("SELECT quantidade, id_lote, id_produto, id_empresa FROM saida_produto WHERE id_saida = ? FOR UPDATE");
        $stmt->bind_param('i', $id_saida);
        $stmt->execute();
        $atual = $stmt->get_result()->fetch_assoc();
        if (!$atual) throw new Exception('Registro de saída não encontrado.');
        $auditAntes = $documentoSaida ? departureEditSnapshot($mysqli,$id_saida) : null;

        // IMEIs desmarcados voltam ao lote de origem
        $vinculados = aparelhosDaSaida($mysqli, $id_saida);
        if (!is_string($_POST['snapshot_saida'] ?? null) || !hash_equals(snapshotEdicaoSaida($atual, $vinculados), $_POST['snapshot_saida']))
            throw new DomainException('A movimentação foi alterada desde a consulta. Revise a saída novamente.');
        $devolver   = [];
        if ($vinculados) {
            $mantidos  = array_intersect(array_keys($vinculados), array_map('intval', (array) ($_POST['aparelhos'] ?? [])));
            $devolver  = array_diff(array_keys($vinculados), $mantidos);
            $sem_serie = (int) $atual['quantidade'] - count($vinculados);

            if ($sem_serie <= 0) $quantidade = (float) count($mantidos);
            if ($quantidade < 1) throw new Exception('A saída precisa ter ao menos um aparelho.');
            if ($quantidade < count($mantidos) || $quantidade - count($mantidos) > $sem_serie) {
                throw new Exception('A quantidade não confere com os IMEIs marcados. Para acrescentar aparelhos, registre uma nova saída.');
            }
        }

        $delta = $quantidade - (float) $atual['quantidade'];

        // Se a quantidade mudou, ajusta o lote de origem e o estoque total na mesma proporção
        if (abs($delta) > 0.0001 || $devolver) {
            if (empty($atual['id_lote']))
                throw new DomainException('Saída antiga sem lote vinculado. Não é possível alterar quantidade ou aparelhos por aqui; revise a movimentação e o estoque.');
            if ((float) $atual['quantidade'] !== (float) (int) $atual['quantidade'])
                throw new DomainException('Quantidade histórica fracionada. Revise a movimentação antes de alterar.');
            $produtoId = (int) $atual['id_produto'];
            $stmt = $mysqli->prepare("SELECT controla_serie, ativo FROM produtos WHERE id = ? FOR UPDATE");
            $stmt->bind_param('i', $produtoId);
            $stmt->execute();
            $produtoAtual = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$produtoAtual) throw new DomainException('Produto inválido.');
            if ((int) $produtoAtual['ativo'] !== 1) throw new DomainException('Produto inativo. Solicite a reativação antes de movimentar o estoque.');
            if ((bool) $produtoAtual['controla_serie'] && $delta > 0)
                throw new DomainException('Para acrescentar aparelhos, registre uma nova saída com identificação.');
            $stmt = $mysqli->prepare("SELECT id_empresa, id_produto FROM entrada_produto WHERE id_entrada = ?");
            $stmt->bind_param('i', $atual['id_lote']);
            $stmt->execute();
            $origem = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$origem || (int) $origem['id_produto'] !== $produtoId)
                throw new DomainException('Lote de origem inválido. Revise seu vínculo.');
            $empresaOrigem = (int) $origem['id_empresa'];
            $empresaSaida = (int) $atual['id_empresa'];
            // As transferências históricas têm registro agregado sem vínculo individual de ajuste.
            // Preserve suas quantidades e trilha de auditoria; metadados ainda podem ser editados.
            $obsTransferencia = "Transferência - saída #$id_saida";
            $stmt = $mysqli->prepare("SELECT id_entrada FROM entrada_produto WHERE id_empresa = ? AND id_produto = ? AND observacao = ?");
            $stmt->bind_param('iis', $empresaSaida, $produtoId, $obsTransferencia);
            $stmt->execute();
            $ehTransferencia = $stmt->get_result()->num_rows > 0;
            $stmt->close();
            if ($empresaOrigem !== $empresaSaida || $ehTransferencia)
                throw new DomainException('A quantidade e os aparelhos de uma transferência não podem ser alterados nesta tela. Solicite revisão da transferência.');
            $lotesOrigem = ticLotes($mysqli, $empresaOrigem, $produtoId, true);
            $saldosOrigem = ticSaldos($mysqli, $empresaOrigem, $produtoId, true);
            ticConferirPar($lotesOrigem, $saldosOrigem);
            if (!isset($lotesOrigem[(int) $atual['id_lote']])) throw new DomainException('Lote de origem não localizado.');
        }

        if (abs($delta) > 0.0001) {
            $idLote = (int) $atual['id_lote'];
            $idEstoque = (int) $saldosOrigem[0]['id_estoque'];
            $novoLote = $lotesOrigem[$idLote]['quantidade'] - (int) $delta;
            $novoEstoque = (int) $saldosOrigem[0]['quantidade'] - (int) $delta;
            if ($novoLote < 0 || $novoEstoque < 0)
                throw new DomainException('Estoque insuficiente para aumentar a quantidade desta saída.');
            if ($novoLote > 2147483647 || $novoEstoque > 2147483647)
                throw new DomainException('Limite de saldo do estoque excedido.');
            $stmt = $mysqli->prepare("UPDATE entrada_produto SET quantidade = ? WHERE id_entrada = ?");
            $stmt->bind_param('ii', $novoLote, $idLote);
            $stmt->execute();
            $stmt->close();
            $stmt = $mysqli->prepare("UPDATE estoque SET quantidade = ? WHERE id_estoque = ?");
            $stmt->bind_param('ii', $novoEstoque, $idEstoque);
            $stmt->execute();
            $stmt->close();
        }

        foreach ($devolver as $id_aparelho) {
            // Só devolve um aparelho cuja última saída ainda é esta (transferências bloqueadas acima).
            $stmt = $mysqli->prepare("UPDATE produto_aparelhos a SET a.id_lote = ?, a.situacao = 'ESTOQUE'
                                      WHERE a.id = ? AND a.situacao = 'SAIDA'
                                        AND NOT EXISTS (SELECT 1 FROM saida_aparelhos x WHERE x.id_aparelho = a.id AND x.id_saida > ?)");
            $stmt->bind_param('iii', $atual['id_lote'], $id_aparelho, $id_saida);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                throw new Exception("O aparelho {$vinculados[$id_aparelho]} já foi movimentado depois desta saída e não pode voltar por aqui.");
            }
            $stmt = $mysqli->prepare("DELETE FROM saida_aparelhos WHERE id_saida = ? AND id_aparelho = ?");
            $stmt->bind_param('ii', $id_saida, $id_aparelho);
            $stmt->execute();
        }
        $stmt = $mysqli->prepare("UPDATE saida_produto SET
                id_setor = ?, responsavel = ?, quantidade = ?, valor_unitario = ?, tipo_custo = ?,
                data_saida = ?, numero_ticket = ?, id_cidade = ?, id_estado = ?, observacao = ?
            WHERE id_saida = ?");
        $stmt->bind_param(
            'isddsssiisi',
            $id_setor, $responsavel, $quantidade, $valor_unitario, $tipo_custo,
            $data_saida, $numero_ticket, $id_cidade, $id_estado, $observacao, $id_saida
        );
        $stmt->execute();

        if (abs($delta) > 0.0001 || $devolver) {
            ticConferirPar(ticLotes($mysqli, $empresaOrigem, $produtoId, true), ticSaldos($mysqli, $empresaOrigem, $produtoId, true));
        }
        if ($documentoSaida) departureAudit($mysqli,(int)$documentoSaida,$id_saida,$auditAntes,departureEditSnapshot($mysqli,$id_saida));
        $mysqli->commit();
        $_SESSION['success'] = 'Saída de produto atualizada com sucesso!';
        header("Location: product_rel_departure.php");
        exit();

    } catch (Throwable $e) {
        $mysqli->rollback();
        $_SESSION['error'] = 'Erro ao atualizar a saída: ' . $e->getMessage();
        header("Location: product_departure_edit.php?id=" . $id_saida);
        exit();
    }
}

$aparelhos     = aparelhosDaSaida($mysqli, $id_saida);
$so_aparelhos  = $aparelhos && count($aparelhos) >= (int) $saida['quantidade'];
$query_setores = $mysqli->query("SELECT id, nome FROM setores");
$query_cidades = $mysqli->query("SELECT id, nome FROM cidades");
$query_estados = $mysqli->query("SELECT id, nome FROM estados");
$tipos_custo   = ['MANUTENCAO' => 'Manutenção', 'INVESTIMENTO' => 'Investimento'];
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Alterar Saída de Produto</title>
    <link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .readonly-box {
            background: var(--paper-2); border: 1px solid var(--border);
            border-radius: var(--radius-sm); padding: 10px 14px;
            color: var(--ink-3); font-size: 13.5px;
        }
    </style>
</head>
<body>
    <?php include(__DIR__ . '/../sidebar.php'); ?>

    <div class="main">
        <header class="topbar">
            <nav class="topbar-breadcrumb">
                <a href="/centro_de_custos/dashboard/painel.php">Início</a>
                <span>/</span>
                <a href="/centro_de_custos/product/product_rel_departure.php">Rel. Saídas</a>
                <span>/</span>
                <span class="current">Alterar</span>
            </nav>
            <div class="topbar-right">
                <span class="topbar-username"><?= htmlspecialchars($primeiro_nome, ENT_QUOTES, 'UTF-8') ?></span>
                <div class="topbar-avatar"><?= htmlspecialchars($iniciais, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </header>

        <div class="content">

            <div class="page-header">
                <div>
                    <span class="page-eyebrow">Produtos</span>
                    <h1 class="page-title"><strong>Alterar</strong> Saída</h1>
                </div>
                <a href="product_rel_departure.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Voltar
                </a>
            </div>

            <?php if (isset($_SESSION['error'])): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i>
                    <?= htmlspecialchars($_SESSION['error'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php unset($_SESSION['error']); ?>
            <?php endif; ?>

            <div class="card" style="max-width: 760px; margin: 0 auto;">
                <div class="card-header">
                    <span class="card-header-title"><i class="fas fa-pen"></i> Dados da Saída #<?= (int)$saida['id_saida'] ?></span>
                </div>
                <div class="card-body">

                    <div class="form-group">
                        <label class="form-label">Empresa / Produto</label>
                        <div class="readonly-box">
                            <?= htmlspecialchars($saida['empresa_nome']) ?> &mdash; <?= htmlspecialchars($saida['produto_nome']) ?>
                            <?php if (!empty($saida['id_lote'])): ?>
                                <br><span style="font-family:var(--font-mono);font-size:12px;">Lote #<?= (int)$saida['id_lote'] ?> &middot; disponível no lote: <?= number_format((float)$saida['lote_quantidade'], 0, ',', '.') ?></span>
                            <?php endif; ?>
                        </div>
                        <span class="form-hint">Empresa e produto não podem ser alterados aqui: para trocar de produto/empresa, registre uma nova saída.</span>
                    </div>

                    <form method="POST" action="">
                        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="snapshot_saida" value="<?= h(snapshotEdicaoSaida($saida, $aparelhos)) ?>">
                        <div class="form-group">
                            <label class="form-label">Setor <span class="form-required">*</span></label>
                            <select class="form-control" name="id_setor" required>
                                <option value="">Selecione o setor</option>
                                <?php while ($setor = $query_setores->fetch_assoc()): ?>
                                    <option value="<?= $setor['id'] ?>" <?= $setor['id'] == $saida['id_setor'] ? 'selected' : '' ?>><?= htmlspecialchars($setor['nome']) ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Responsável <span class="form-required">*</span></label>
                            <input type="text" class="form-control" name="responsavel" required
                                   value="<?= htmlspecialchars($saida['responsavel'], ENT_QUOTES, 'UTF-8') ?>">
                        </div>

                        <?php if ($aparelhos): ?>
                        <div class="form-group">
                            <label class="form-label">IMEI / nº de série</label>
                            <?php foreach ($aparelhos as $id_aparelho => $serie): ?>
                                <label style="display:flex;gap:8px;align-items:center;font-family:var(--font-mono);font-size:13px;margin:4px 0;cursor:pointer;">
                                    <input type="checkbox" class="js-aparelho" name="aparelhos[]" value="<?= (int) $id_aparelho ?>" checked>
                                    <?= h($serie) ?>
                                </label>
                            <?php endforeach; ?>
                            <span class="form-hint">Desmarque o aparelho que deve voltar ao estoque.</span>
                        </div>
                        <?php endif; ?>

                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">Quantidade <span class="form-required">*</span></label>
                                <input type="number" step="1" min="1" class="form-control" name="quantidade" id="quantidade" required
                                       value="<?= htmlspecialchars($saida['quantidade']) ?>" <?= $so_aparelhos ? 'readonly' : '' ?>>
                                <span class="form-hint"><?= $so_aparelhos ? 'Acompanha os IMEIs marcados acima.' : 'Alterar a quantidade exige lote vinculado e saldo consistente; transferências não permitem ajuste nesta tela.' ?></span>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Valor Unitário <span class="form-required">*</span></label>
                                <input type="number" step="0.01" min="0" class="form-control" name="valor_unitario" required
                                       value="<?= htmlspecialchars($saida['valor_unitario']) ?>">
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Tipo de Custo <span class="form-required">*</span></label>
                            <select class="form-control" name="tipo_custo" required>
                                <option value="">Selecione o tipo</option>
                                <?php foreach ($tipos_custo as $valor => $label): ?>
                                    <option value="<?= $valor ?>" <?= $valor === $saida['tipo_custo'] ? 'selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">Data de Saída <span class="form-required">*</span></label>
                                <input type="date" class="form-control" name="data_saida" required
                                       value="<?= htmlspecialchars($saida['data_saida']) ?>">
                            </div>
                            <div class="form-group">
                                <label class="form-label">Número do Ticket <span class="form-required">*</span></label>
                                <input type="text" class="form-control" name="numero_ticket" required
                                       value="<?= htmlspecialchars($saida['numero_ticket'], ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label">Cidade <span class="form-required">*</span></label>
                                <select class="form-control" name="id_cidade" required>
                                    <option value="">Selecione a cidade</option>
                                    <?php while ($cidade = $query_cidades->fetch_assoc()): ?>
                                        <option value="<?= $cidade['id'] ?>" <?= $cidade['id'] == $saida['id_cidade'] ? 'selected' : '' ?>><?= htmlspecialchars($cidade['nome']) ?></option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Estado <span class="form-required">*</span></label>
                                <select class="form-control" name="id_estado" required>
                                    <option value="">Selecione o estado</option>
                                    <?php while ($estado = $query_estados->fetch_assoc()): ?>
                                        <option value="<?= $estado['id'] ?>" <?= $estado['id'] == $saida['id_estado'] ? 'selected' : '' ?>><?= htmlspecialchars($estado['nome']) ?></option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Observações</label>
                            <textarea class="form-control" name="observacao" rows="3"><?= htmlspecialchars($saida['observacao']) ?></textarea>
                        </div>

                        <div class="form-footer">
                            <a href="product_rel_departure.php" class="btn btn-secondary">Cancelar</a>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-check"></i> Salvar Alterações
                            </button>
                        </div>
                    </form>

                </div>
            </div>
        </div>
    </div>
<?php if ($so_aparelhos): ?>
<script>
document.querySelectorAll('.js-aparelho').forEach(c => c.addEventListener('change', () => {
    document.getElementById('quantidade').value = document.querySelectorAll('.js-aparelho:checked').length;
}));
</script>
<?php endif; ?>
</body>
</html>
