<?php
include(__DIR__ . '/../config/config.php');
include(__DIR__ . '/../protect/require_superadmin.php');
require_once(__DIR__ . '/produto_funcoes.php');
garantirEstruturaProdutos($mysqli);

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $id_setor       = filter_input(INPUT_POST, 'id_setor', FILTER_VALIDATE_INT);
    $responsavel    = trim($_POST['responsavel'] ?? '');
    $quantidade     = (float) str_replace(',', '.', $_POST['quantidade'] ?? '');
    $valor_unitario = (float) str_replace(',', '.', preg_replace('/[^0-9,\.]/', '', $_POST['valor_unitario'] ?? ''));
    $tipo_custo     = $_POST['tipo_custo'] ?? '';
    $data_saida     = $_POST['data_saida'] ?? '';
    $numero_ticket  = trim($_POST['numero_ticket'] ?? '');
    $id_cidade      = filter_input(INPUT_POST, 'id_cidade', FILTER_VALIDATE_INT);
    $id_estado      = filter_input(INPUT_POST, 'id_estado', FILTER_VALIDATE_INT);
    $observacao     = trim($_POST['observacao'] ?? '');

    if (
        !$id_setor || $responsavel === '' || $quantidade <= 0 || empty($tipo_custo) ||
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

    $mysqli->begin_transaction();

    try {
        // Trava a linha de saída atual para evitar condições de corrida
        $stmt = $mysqli->prepare("SELECT quantidade, id_lote, id_produto, id_empresa FROM saida_produto WHERE id_saida = ? FOR UPDATE");
        $stmt->bind_param('i', $id_saida);
        $stmt->execute();
        $atual = $stmt->get_result()->fetch_assoc();
        if (!$atual) throw new Exception('Registro de saída não encontrado.');

        // IMEIs desmarcados voltam ao lote de origem
        $vinculados = aparelhosDaSaida($mysqli, $id_saida);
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
        if (abs($delta) > 0.0001) {

            if (!empty($atual['id_lote'])) {
                $stmt = $mysqli->prepare("SELECT quantidade, id_empresa, id_produto FROM entrada_produto WHERE id_entrada = ? FOR UPDATE");
                $stmt->bind_param('i', $atual['id_lote']);
                $stmt->execute();
                $lote = $stmt->get_result()->fetch_assoc();
                if (!$lote) throw new Exception('Lote de origem vinculado a esta saída não foi encontrado.');

                $novo_qtd_lote = $lote['quantidade'] - $delta;
                if ($novo_qtd_lote < 0) throw new Exception('Quantidade solicitada é maior do que o disponível no lote de origem.');

                $stmt = $mysqli->prepare("UPDATE entrada_produto SET quantidade = ? WHERE id_entrada = ?");
                $stmt->bind_param('di', $novo_qtd_lote, $atual['id_lote']);
                $stmt->execute();

                $id_empresa_estoque = $lote['id_empresa'];
                $id_produto_estoque = $lote['id_produto'];
            } else {
                // Registro antigo sem lote vinculado: ajusta o estoque direto pela empresa/produto da própria saída
                $id_empresa_estoque = $atual['id_empresa'];
                $id_produto_estoque = $atual['id_produto'];
            }

            // Saída que foi transferência: ajusta também o lote e o estoque criados no destino.
            // Transferências antigas não têm esse lote, pois o destino não recebia estoque.
            $obs_lote = "Transferência - saída #$id_saida";
            $stmt = $mysqli->prepare("SELECT id_entrada, quantidade FROM entrada_produto
                                      WHERE id_empresa = ? AND id_produto = ? AND observacao = ? FOR UPDATE");
            $stmt->bind_param('iis', $atual['id_empresa'], $atual['id_produto'], $obs_lote);
            $stmt->execute();
            $lote_destino = $stmt->get_result()->fetch_assoc();

            if ($lote_destino) {
                $novo_lote_destino = $lote_destino['quantidade'] + $delta;
                if ($novo_lote_destino < 0) throw new Exception('Parte desta transferência já saiu do estoque da empresa de destino.');

                $stmt = $mysqli->prepare("UPDATE entrada_produto
                                          SET quantidade = ?, valor_total = valor_total + ? * valor_unitario
                                          WHERE id_entrada = ?");
                $stmt->bind_param('ddi', $novo_lote_destino, $delta, $lote_destino['id_entrada']);
                $stmt->execute();

                $stmt = $mysqli->prepare("UPDATE estoque SET quantidade = quantidade + ? WHERE id_empresa = ? AND id_produto = ?");
                $stmt->bind_param('dii', $delta, $atual['id_empresa'], $atual['id_produto']);
                $stmt->execute();
            }

            $stmt = $mysqli->prepare("SELECT quantidade FROM estoque WHERE id_empresa = ? AND id_produto = ? FOR UPDATE");
            $stmt->bind_param('ii', $id_empresa_estoque, $id_produto_estoque);
            $stmt->execute();
            $estoque = $stmt->get_result()->fetch_assoc();
            if (!$estoque) throw new Exception('Registro de estoque não encontrado para o produto e empresa do lote.');

            $novo_estoque = $estoque['quantidade'] - $delta;
            if ($novo_estoque < 0) throw new Exception('Estoque insuficiente para aumentar a quantidade desta saída.');

            $stmt = $mysqli->prepare("UPDATE estoque SET quantidade = ? WHERE id_empresa = ? AND id_produto = ?");
            $stmt->bind_param('dii', $novo_estoque, $id_empresa_estoque, $id_produto_estoque);
            $stmt->execute();
        }

        foreach ($devolver as $id_aparelho) {
            // Só volta se ainda estiver onde esta saída o deixou: fora do estoque (saída comum, a mais
            // recente dele) ou no lote criado no destino (transferência)
            $id_lote_destino = (int) ($lote_destino['id_entrada'] ?? 0);
            $stmt = $mysqli->prepare("UPDATE produto_aparelhos a SET a.id_lote = ?, a.situacao = 'ESTOQUE'
                                      WHERE a.id = ? AND (
                                          (? > 0 AND a.situacao = 'ESTOQUE' AND a.id_lote = ?) OR
                                          (? = 0 AND a.situacao = 'SAIDA' AND
                                           NOT EXISTS (SELECT 1 FROM saida_aparelhos x WHERE x.id_aparelho = a.id AND x.id_saida > ?)))");
            $stmt->bind_param('iiiiii', $atual['id_lote'], $id_aparelho, $id_lote_destino, $id_lote_destino, $id_lote_destino, $id_saida);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                throw new Exception("O aparelho {$vinculados[$id_aparelho]} já foi movimentado depois desta saída e não pode voltar por aqui.");
            }
            $stmt = $mysqli->prepare("DELETE FROM saida_aparelhos WHERE id_saida = ? AND id_aparelho = ?");
            $stmt->bind_param('ii', $id_saida, $id_aparelho);
            $stmt->execute();
        }
        if (abs($delta) > 0.0001) {
            if (!empty($atual['id_lote'])) conferirAparelhosDoLote($mysqli, (int) $atual['id_lote']);
            if (!empty($lote_destino))     conferirAparelhosDoLote($mysqli, (int) $lote_destino['id_entrada']);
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

        $mysqli->commit();
        $_SESSION['success'] = 'Saída de produto atualizada com sucesso!';
        header("Location: product_rel_departure.php");
        exit();

    } catch (Exception $e) {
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
                                <span class="form-hint"><?= $so_aparelhos ? 'Acompanha os IMEIs marcados acima.' : 'Alterar a quantidade ajusta automaticamente o lote e o estoque.' ?></span>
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
