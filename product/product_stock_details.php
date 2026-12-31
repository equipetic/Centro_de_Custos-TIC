<?php
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/stock_lot_rules.php');
require_once(__DIR__ . '/stock_history_table.php');
require_once(__DIR__ . '/transferencia.php');
require_once(__DIR__ . '/stock_minimum_rules.php');
garantirEstruturaProdutos($mysqli);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$empresa = filter_input(INPUT_GET, 'empresa', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$produto = filter_input(INPUT_GET, 'produto', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$empresa || !$produto) {
    header('Location: product_stock.php'); exit;
}
$daCentral = ($_GET['origem'] ?? '') === 'conciliacao' && in_array($_SESSION['nivel_acesso'] ?? '', ['ADMIN','SUPERADMIN'], true);
$url = 'product_stock_details.php?' . http_build_query(['empresa' => $empresa, 'produto' => $produto] + ($daCentral ? ['origem' => 'conciliacao'] : []));
$urlVoltar = $daCentral ? 'product_stock.php?view=conciliacao' : 'product_stock.php';
$superadmin = ($_SESSION['nivel_acesso'] ?? '') === 'SUPERADMIN';
$podeConciliar = in_array($_SESSION['nivel_acesso'] ?? '', ['ADMIN', 'SUPERADMIN'], true);
$nome = $_SESSION['usuario_nome'] ?? 'Usuário';
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

function detalheH($v): string {
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function detalheMoney($v): string {
    return $v === null ? '—' : 'R$ ' . number_format((float) $v, 2, ',', '.');
}
function detalheQtd($v): string {
    return number_format((int) $v, 0, ',', '.');
}
function detalheData($v): string {
    return $v ? date('d/m/Y', strtotime((string) $v)) : '—';
}

function detalheCadastro(mysqli $db, int $empresa, int $produto, bool $travar = false): ?array {
    $stmt = $db->prepare("SELECT e.nome AS empresa, p.nome, p.marca, p.modelo, p.controla_serie, p.estoque_minimo, p.ativo AS produto_ativo, e.ativo AS empresa_ativa
        FROM empresas e CROSS JOIN produtos p WHERE e.id = ? AND p.id = ?" . ($travar ? " FOR UPDATE" : ""));
    $stmt->bind_param('ii', $empresa, $produto);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
}

// Alteração de parâmetro independente da conciliação: nunca modifica estoque, lotes ou IMEIs.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['minimo_acao'])) {
    if (!$podeConciliar) { http_response_code(403); die('Acesso restrito a administradores e superadministradores.'); }
    try {
        if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']))
            throw new DomainException('Sessão expirada. Reabra a consulta de estoque.');
        $acao = $_POST['minimo_acao'];
        if (!in_array($acao, ['salvar', 'padrao'], true)) throw new DomainException('Ação inválida.');
        $cad = detalheCadastro($mysqli, $empresa, $produto);
        if (!$cad || (int) $cad['produto_ativo'] !== 1 || (int) $cad['empresa_ativa'] !== 1 || count(ticSaldos($mysqli, $empresa, $produto)) !== 1)
            throw new DomainException('Mínimos personalizados exigem um produto e empresa ativos com registro único de estoque.');
        ticGarantirMinimos($mysqli);
        if ($acao === 'padrao') {
            $stmtMin = $mysqli->prepare("DELETE FROM estoque_minimos WHERE id_empresa = ? AND id_produto = ?");
            $stmtMin->bind_param('ii', $empresa, $produto);
        } else {
            $min = ticMinimoInformado($_POST['minimo_empresa'] ?? null);
            $idUsuario = (int) ($_SESSION['id'] ?? 0);
            $stmtMin = $mysqli->prepare("INSERT INTO estoque_minimos (id_empresa, id_produto, quantidade_minima, atualizado_por)
                VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE quantidade_minima = VALUES(quantidade_minima), atualizado_por = VALUES(atualizado_por), atualizado_em = CURRENT_TIMESTAMP");
            $stmtMin->bind_param('iiii', $empresa, $produto, $min, $idUsuario);
        }
        $stmtMin->execute();
        $stmtMin->close();
        $_SESSION['success'] = $acao === 'padrao' ? 'Mínimo padrão do produto restaurado.' : 'Mínimo específico da empresa salvo.';
    } catch (Throwable $e) {
        if ($e instanceof DomainException) $_SESSION['error'] = $e->getMessage();
        else {
            error_log('Mínimo de estoque TIC: ' . $e->getMessage());
            $_SESSION['error'] = 'Não foi possível salvar a configuração do mínimo. Verifique a estrutura do banco.';
        }
    }
    header('Location: ' . $url . '#minimo-empresa'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$podeConciliar) { http_response_code(403); die('Acesso restrito a administradores e superadministradores.'); }
    $emTransacao = false;
    try {
        if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']))
            throw new DomainException('Sessão expirada. Reabra a consulta de estoque.');
        if (($_POST['conferido'] ?? '') !== '1') throw new DomainException('Confirme que realizou a conferência física do estoque.');
        $motivo = is_string($_POST['motivo'] ?? null) ? trim($_POST['motivo']) : '';
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 500) throw new DomainException('Informe uma justificativa de 10 a 500 caracteres.');
        $fisico = ticQuantidade($_POST['fisico'] ?? '');
        garantirTabelaHistorico($mysqli);
        $mysqli->begin_transaction();
        $emTransacao = true;

        $cadastro = detalheCadastro($mysqli, $empresa, $produto, true);
        if (!$cadastro) throw new DomainException('Empresa ou produto não localizado.');
        if ((int) $cadastro['produto_ativo'] !== 1 && $fisico !== 0) throw new DomainException('Produto inativo. Reative-o antes de conciliar um saldo positivo.');
        // Mesma ordem da saída: lotes, aparelhos e estoque. Nunca apaga vínculos.
        $lotes = ticLotes($mysqli, $empresa, $produto, true);
        $saldos = ticSaldos($mysqli, $empresa, $produto, true);
        $controlaSerie = (bool) $cadastro['controla_serie'];
        if (!is_string($_POST['snapshot'] ?? null) || !hash_equals(ticSnapshot($lotes, $saldos, $controlaSerie), $_POST['snapshot']))
            throw new DomainException('O estoque foi alterado desde a consulta. Confira novamente os valores atuais.');

        $novos = ticPlanoConciliacao($lotes, $saldos, $controlaSerie, $_POST['lotes'] ?? null, $fisico);
        $idEstoque = (int) $saldos[0]['id_estoque'];
        $saldoAnterior = (int) $saldos[0]['quantidade'];
        $empresaNome = $cadastro['empresa'];
        $produtoNome = $cadastro['nome'];
        $usuario = (int) $_SESSION['id'];
        $detalhe = 'Conciliação física: ' . $motivo;
        $hist = $mysqli->prepare("INSERT INTO estoque_historico
            (id_usuario, usuario_nome, id_estoque, empresa_nome, produto_nome, id_lote,
             quantidade_anterior, quantidade_nova, valor_anterior, valor_novo, detalhe)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $registrar = function (?int $lote, int $antes, int $depois, ?string $valor) use ($hist, $usuario, $nome, $idEstoque, $empresaNome, $produtoNome, $detalhe) {
            $hist->bind_param('isissiiisss', $usuario, $nome, $idEstoque, $empresaNome, $produtoNome, $lote, $antes, $depois, $valor, $valor, $detalhe);
            $hist->execute();
        };
        $upd = $mysqli->prepare("UPDATE entrada_produto SET quantidade = ? WHERE id_entrada = ?");
        $alterados = 0;
        foreach ($novos as $id => $qtd) {
            $loteAnterior = $lotes[$id];
            if ($qtd === $loteAnterior['quantidade']) continue;
            $upd->bind_param('ii', $qtd, $id);
            $upd->execute();
            $registrar($id, $loteAnterior['quantidade'], $qtd, $loteAnterior['valor_unitario'] === null ? null : (string) $loteAnterior['valor_unitario']);
            $alterados++;
        }
        $upd->close();
        if ($saldoAnterior !== $fisico) {
            $upd = $mysqli->prepare("UPDATE estoque SET quantidade = ? WHERE id_estoque = ?");
            $upd->bind_param('ii', $fisico, $idEstoque);
            $upd->execute();
            $upd->close();
            $registrar(null, $saldoAnterior, $fisico, null);
            $alterados++;
        }
        $hist->close();
        ticConferirPar(ticLotes($mysqli, $empresa, $produto, true), ticSaldos($mysqli, $empresa, $produto, true));
        $mysqli->commit();
        $emTransacao = false;
        $_SESSION['success'] = $alterados ? 'Conciliação realizada. A justificativa foi registrada no histórico.' : 'Estoque já conciliado. Nenhum valor foi modificado.';
    } catch (Throwable $e) {
        if ($emTransacao) $mysqli->rollback();
        if ($e instanceof mysqli_sql_exception) {
            error_log('Conciliação TIC: ' . $e->getMessage());
            $_SESSION['error'] = 'Erro no banco. Nenhuma alteração foi salva.';
        } else {
            $_SESSION['error'] = $e->getMessage();
        }
    }
    header('Location: ' . $url); exit;
}

$cadastro = detalheCadastro($mysqli, $empresa, $produto);
if (!$cadastro) { http_response_code(404); die('Produto ou empresa não localizado.'); }
$lotes = ticLotes($mysqli, $empresa, $produto);
$saldos = ticSaldos($mysqli, $empresa, $produto);
$minimoEmpresa = null;
$minimoDisponivel = false;
try {
    if ($podeConciliar) ticGarantirMinimos($mysqli);
    if (ticTabelaExiste($mysqli, 'estoque_minimos')) {
        $stmtMin = $mysqli->prepare("SELECT quantidade_minima FROM estoque_minimos WHERE id_empresa = ? AND id_produto = ?");
        $stmtMin->bind_param('ii', $empresa, $produto);
        $stmtMin->execute();
        $minimoEmpresa = $stmtMin->get_result()->fetch_assoc()['quantidade_minima'] ?? null;
        $stmtMin->close();
        $minimoDisponivel = true;
    }
} catch (Throwable $e) {
    error_log('Mínimo de estoque TIC: ' . $e->getMessage());
}
$minimoGlobal = ticMinimoEfetivo(null, $cadastro['estoque_minimo']);
$minimoAtual = ticMinimoEfetivo($minimoEmpresa, $cadastro['estoque_minimo']);
$podeConfigurarMinimo = $podeConciliar && $minimoDisponivel && count($saldos) === 1 && (int) $cadastro['produto_ativo'] === 1 && (int) $cadastro['empresa_ativa'] === 1;
$saldo = (int) array_sum(array_column($saldos, 'quantidade'));
$soma = ticSomaLotes($lotes);
$valor = 0;
$pendencias = [];
foreach ($lotes as $lote) {
    if ($lote['quantidade'] > 0 && $lote['valor_unitario'] !== null && (float) $lote['valor_unitario'] >= 0) {
        $valor += $lote['quantidade'] * (float) $lote['valor_unitario'];
    } elseif ($lote['quantidade'] > 0) $pendencias[] = 'Lote #' . $lote['id_entrada'] . ' sem preço válido.';
    if ($lote['quantidade'] < 0 || count($lote['aparelhos']) > $lote['quantidade']) $pendencias[] = 'Lote #' . $lote['id_entrada'] . ' com saldo ou IMEIs inconsistentes.';
}
if (count($saldos) !== 1) $pendencias[] = 'Há estoque ausente ou duplicado; não é possível ajustar automaticamente.';
if (!$lotes) $pendencias[] = 'Nenhum lote cadastrado para esta empresa e produto.';
$permite = $podeConciliar && count($saldos) === 1 && count($lotes) > 0;
$fornecedores = array_column($mysqli->query("SELECT id, nome FROM fornecedores")->fetch_all(MYSQLI_ASSOC), 'nome', 'id');
$ajustes = [];
if ($superadmin && count($saldos) === 1 && $mysqli->query("SHOW TABLES LIKE 'estoque_historico'")->num_rows > 0) {
    $idHistorico = (int) $saldos[0]['id_estoque'];
    $stmtHist = $mysqli->prepare("SELECT * FROM estoque_historico WHERE id_estoque = ? ORDER BY id DESC LIMIT 12");
    $stmtHist->bind_param('i', $idHistorico);
    $stmtHist->execute();
    $ajustes = $stmtHist->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtHist->close();
}

$stmt = $mysqli->prepare("SELECT s.id_saida, s.data_saida, s.quantidade, s.valor_unitario, s.numero_ticket,
        e.nome AS empresa_saida, l.id_empresa AS origem_lote, (" . SQL_SAIDA_TRANSFERENCIA . ") AS transferencia
    FROM saida_produto s LEFT JOIN entrada_produto l ON l.id_entrada = s.id_lote
    LEFT JOIN empresas e ON e.id = s.id_empresa
    WHERE s.id_produto = ? AND (s.id_empresa = ? OR l.id_empresa = ?)
    ORDER BY s.data_saida DESC, s.id_saida DESC LIMIT 30");
$stmt->bind_param('iii', $produto, $empresa, $empresa);
$stmt->execute();
$saidas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Lotes e conciliação — Centro de Custos TIC</title>
<link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
.main{min-width:0}.det{padding:34px 38px 48px;width:100%;max-width:1600px;min-width:0}.det h1{font-size:clamp(23px,3vw,30px);font-weight:650;letter-spacing:-.04em;line-height:1.25}.det h2{font-size:16px;font-weight:650}
.det-head,.det-panel-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.det-head{margin-bottom:18px}.det-panel-head{margin-bottom:12px}
.det-sub{color:var(--ink-3);font-size:12px;margin-top:4px}.det-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:16px}.det-kpi,.det-panel{background:#fff;border:1px solid var(--border);border-radius:var(--radius-lg);padding:16px;min-width:0}.det-kpi strong{display:block;font:500 24px/1.2 var(--font-mono);margin-top:9px;overflow-wrap:anywhere}.det-panel{margin:14px 0}
.det-note{font-size:12px;color:var(--ink-3);line-height:1.5}.det-warning{background:var(--warning-bg);border:1px solid var(--warning-border);border-radius:8px;color:var(--warning);padding:11px 14px;margin:12px 0;font-size:12px}
.det-badge{font-size:11px;font-weight:600;background:var(--success-bg);color:var(--success);padding:4px 8px;border-radius:6px}.det-badge.warn{background:var(--warning-bg);color:var(--warning)}
.det-scroll{overflow-x:auto}.det-table{width:100%;border-collapse:collapse;font-size:12px}.det-table th,.det-table td{text-align:left;padding:11px 9px;border-bottom:1px solid var(--border-subtle);vertical-align:top}.det-table th{background:var(--paper);color:var(--ink-3);white-space:nowrap}.det-table .num{text-align:right;font-family:var(--font-mono)}.det-table input[type=number]{width:104px;padding:7px 8px;border:1px solid var(--border-strong);border-radius:7px;font:inherit}
.det-link{color:var(--accent);font-weight:600}.det-form-grid{display:grid;grid-template-columns:minmax(130px,1fr) minmax(200px,3fr);gap:12px;margin-top:15px}.det-input{display:block;width:100%;border:1px solid var(--border-strong);border-radius:8px;background:#fff;color:var(--ink);padding:9px;font:inherit;font-size:13px}.det label{font-size:12px;font-weight:600}.det-confirm{display:flex;gap:7px;align-items:flex-start;font-size:12px;margin:15px 0}.det-confirm input{margin-top:4px}
.det-empty{padding:20px 8px;text-align:center;color:var(--ink-3);font-size:13px}.det-series{max-width:250px;overflow-wrap:anywhere}.det-series summary{cursor:pointer;color:var(--accent)}.det-series p{margin-top:5px;font-family:var(--font-mono)}
@media(max-width:1100px){.det-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.det{padding:26px 20px}}
@media(max-width:768px){.det{padding:72px 14px 36px}.det-form-grid{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="mobile-bar"><button class="hamburger" type="button" aria-label="Abrir menu" onclick="toggleSidebar()"><i class="fas fa-bars"></i></button><span class="mobile-bar-title">Centro de Custos TIC</span><span></span></div>
<div class="overlay" id="overlay" onclick="toggleSidebar()"></div>
<?php include(__DIR__ . '/../sidebar.php'); ?>
<main class="main">
<?php $ticTopbarTitle = 'Lotes e conciliação'; include(__DIR__ . '/../topbar.php'); ?>
<div class="det">
    <header class="det-head"><div class="tic-heading"><span class="tic-heading-icon"><i class="fas fa-boxes-stacked" aria-hidden="true"></i></span><div><a class="det-link" href="<?= detalheH($urlVoltar) ?>"><i class="fas fa-arrow-left"></i> <?= $daCentral ? 'Central de conciliação' : 'Estoque' ?></a><h1><?= detalheH(rotuloProduto($cadastro)) ?></h1><p class="det-sub"><?= detalheH($cadastro['empresa']) ?> · Lotes e conciliação</p></div></div>
    <span class="det-badge <?= $saldo !== $soma || $pendencias ? 'warn' : '' ?>"><?= $saldo === $soma && !$pendencias ? 'Conciliado' : 'Conferência necessária' ?></span></header>
    <?php foreach (['success','error'] as $tipo): if (isset($_SESSION[$tipo])): ?>
        <div class="alert alert-<?= $tipo === 'error' ? 'danger' : 'success' ?>"><?= detalheH($_SESSION[$tipo]) ?></div>
        <?php unset($_SESSION[$tipo]); endif; endforeach ?>
    <section class="det-grid" aria-label="Saldos">
        <article class="det-kpi">Saldo do estoque<strong><?= detalheQtd($saldo) ?></strong></article>
        <article class="det-kpi">Saldo dos lotes<strong><?= detalheQtd($soma) ?></strong></article>
        <article class="det-kpi">Diferença (lotes − estoque)<strong><?= detalheQtd($soma - $saldo) ?></strong></article>
        <article class="det-kpi">Valor estimado dos lotes<strong><?= detalheH(detalheMoney($valor)) ?></strong><p class="det-note">Sem frete</p></article>
    </section>
    <?php if ($pendencias): ?><div class="det-warning"><strong>Pendências:</strong> <?= detalheH(implode(' | ', $pendencias)) ?></div><?php endif ?>
    <section class="det-panel" id="minimo-empresa">
        <div class="det-panel-head"><div><h2>Estoque mínimo por empresa</h2><p class="det-note">Mínimo padrão do produto: <?= detalheQtd($minimoGlobal) ?> un.</p></div><span class="det-badge"><?= $minimoDisponivel ? detalheH(detalheQtd($minimoAtual) . ' un. · ' . ($minimoEmpresa === null ? 'Padrão' : 'Personalizado')) : 'Configuração por empresa indisponível' ?></span></div>
        <?php if ($podeConfigurarMinimo): ?>
            <form method="post" action="<?= detalheH($url . '#minimo-empresa') ?>">
                <input type="hidden" name="csrf_token" value="<?= detalheH($_SESSION['csrf_token']) ?>">
                <div style="display:flex;align-items:end;gap:10px;flex-wrap:wrap">
                    <div><label for="minimo_empresa">Mínimo da empresa</label><input class="det-input" type="number" id="minimo_empresa" name="minimo_empresa" min="0" max="1000000" step="1" value="<?= (int) $minimoAtual ?>" required></div>
                    <button type="submit" name="minimo_acao" value="salvar" class="btn btn-primary"><i class="fas fa-save" aria-hidden="true"></i> Salvar mínimo</button>
                    <?php if ($minimoEmpresa !== null): ?><button type="submit" name="minimo_acao" value="padrao" class="btn" style="border:1px solid var(--border-strong)" formnovalidate>Restaurar padrão</button><?php endif ?>
                </div>
                <p class="det-note" style="margin-top:10px">Válido apenas para esta empresa. Zero desativa a sugestão de reposição por mínimo; não altera a indicação de saldo zerado. Nenhum saldo ou lote será alterado.</p>
            </form>
        <?php elseif (!$minimoDisponivel && $podeConciliar): ?><p class="det-note">Execute migrations/2026_12_31_estoque_minimos.sql se o usuário do banco não puder criar tabelas.</p>
        <?php elseif ($podeConciliar): ?><p class="det-note">Necessário produto e empresa ativos e um registro único de estoque para configurar o mínimo.</p>
        <?php else: ?><p class="det-note">Somente administradores podem alterar esta configuração.</p><?php endif ?>
    </section>
    <section class="det-panel">
        <div class="det-panel-head"><h2>Lotes e aparelhos</h2><span class="det-note">Saldo remanescente por entrada · primeiro os mais antigos</span></div>
        <?php if ($permite): ?>
        <form method="post" action="<?= detalheH($url) ?>" id="formConciliacao">
            <input type="hidden" name="csrf_token" value="<?= detalheH($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="snapshot" value="<?= detalheH(ticSnapshot($lotes, $saldos, (bool) $cadastro['controla_serie'])) ?>">
        <?php endif ?>
        <?php if ($lotes): ?>
        <div class="det-scroll"><table class="det-table">
            <thead><tr><th scope="col">Lote</th><th scope="col">Entrada</th><th scope="col">Fornecedor</th><th scope="col">Identificação</th><th scope="col" class="num">Saldo</th><th scope="col" class="num">Valor unitário</th><th scope="col">Nota fiscal</th><?php if ($permite): ?><th scope="col">Qtd. física no lote</th><?php endif ?></tr></thead>
            <tbody><?php foreach ($lotes as $id => $lote): ?>
                <tr>
                    <td>#<?= (int) $id ?><?php if (entradaEhTransferencia($lote['observacao'])): ?><br><span class="det-note">Transferência</span><?php endif ?></td>
                    <td><?= detalheH(detalheData($lote['data_entrada'])) ?></td>
                    <td><?= detalheH($fornecedores[$lote['id_fornecedor']] ?? '—') ?></td>
                    <td><?php if ($lote['aparelhos']): ?><details class="det-series"><summary><?= count($lote['aparelhos']) ?> IMEI(s)/série(s)</summary><p><?= detalheH(implode(' · ', $lote['aparelhos'])) ?></p></details><?php else: ?>—<?php endif ?></td>
                    <td class="num"><?= detalheQtd($lote['quantidade']) ?></td>
                    <td class="num"><?= detalheH(detalheMoney($lote['valor_unitario'])) ?></td>
                    <td><?php if ($lote['nf']): ?><a class="det-link" target="_blank" rel="noopener" href="../nota_fiscal.php?arquivo=<?= rawurlencode(basename(str_replace('\\', '/', $lote['nf']))) ?>">Consultar NF</a><?php else: ?>—<?php endif ?></td>
                    <?php if ($permite): ?><td><input type="number" name="lotes[<?= (int) $id ?>]" value="<?= (int) $lote['quantidade'] ?>" min="<?= count($lote['aparelhos']) ?>" step="1" max="<?= ($cadastro['controla_serie'] || $lote['aparelhos']) ? max((int) $lote['quantidade'], count($lote['aparelhos'])) : 2147483647 ?>" aria-label="Quantidade conferida do lote <?= (int) $id ?>" required></td><?php endif ?>
                </tr>
            <?php endforeach ?></tbody>
        </table></div>
        <?php else: ?><p class="det-empty">Nenhum lote registrado. Confira o histórico e as notas antes de ajustar o cadastro.</p><?php endif ?>
        <?php if ($permite): ?>
            <div class="det-panel-head" style="margin-top:20px"><h2>Conciliação de estoque</h2><span class="det-note" id="soma-conferida">Soma dos lotes informados: <?= detalheQtd($soma) ?></span></div>
            <p class="det-note">Confira fisicamente os itens. Se os lotes estiverem corretos, mantenha suas quantidades e informe o saldo físico correspondente. Caso contrário, informe o saldo conferido de cada lote. A soma deverá coincidir com o saldo físico. Preços, notas e IMEIs não são alterados.</p>
            <div class="det-form-grid">
                <div><label for="fisico">Saldo físico total</label><input class="det-input" type="number" name="fisico" id="fisico" min="0" max="2147483647" step="1" required placeholder="Qtd. conferida"></div>
                <div><label for="motivo">Justificativa obrigatória</label><textarea class="det-input" name="motivo" id="motivo" minlength="10" maxlength="500" rows="2" placeholder="Explique a origem da diferença e o resultado da conferência" required></textarea></div>
            </div>
            <label class="det-confirm"><input type="checkbox" name="conferido" value="1" required> Confirmei fisicamente o saldo e revisei os lotes acima. Autorizo o ajuste e o registro no histórico.</label>
            <button class="btn btn-primary" type="submit"><i class="fas fa-check"></i> Confirmar conciliação</button>
        </form>
        <?php elseif (!$podeConciliar): ?><p class="det-note" style="margin-top:12px">Somente administradores e superadministradores podem conciliar o estoque.</p>
        <?php else: ?><p class="det-note" style="margin-top:12px">A conciliação exige um único registro de estoque e pelo menos um lote. Cadastros ausentes ou duplicados precisam de conferência individual.</p><?php endif ?>
    </section>
    <section class="det-panel">
        <div class="det-panel-head"><h2>Movimentações recentes</h2><?php if ($superadmin): ?><a class="det-link" href="product_stock_history.php">Histórico de ajustes</a><?php endif ?></div>
        <?php if ($saidas): ?><div class="det-scroll"><table class="det-table"><thead><tr><th scope="col">Data</th><th scope="col">Tipo</th><th scope="col">Empresa da saída</th><th scope="col">Ticket</th><th scope="col" class="num">Quantidade</th><th scope="col" class="num">Valor unitário</th></tr></thead><tbody>
            <?php foreach ($saidas as $s): ?><tr><td><?= detalheH(detalheData($s['data_saida'])) ?></td><td><?= $s['transferencia'] ? 'Transferência' : 'Saída' ?></td><td><?= detalheH($s['empresa_saida'] ?? '—') ?></td><td><?= detalheH($s['numero_ticket'] ?: '—') ?></td><td class="num"><?= detalheQtd($s['quantidade']) ?></td><td class="num"><?= detalheH(detalheMoney($s['valor_unitario'])) ?></td></tr><?php endforeach ?>
        </tbody></table></div><p class="det-note">Até 30 registros recentes vinculados à empresa ou ao lote de origem. Consulte Rel. Saídas para o histórico completo.</p>
        <?php else: ?><p class="det-empty">Nenhuma saída encontrada.</p><?php endif ?>
    </section>
    <?php if ($superadmin): ?>
    <section class="det-panel">
        <div class="det-panel-head"><h2>Ajustes recentes deste estoque</h2><a class="det-link" href="product_stock_history.php">Histórico completo</a></div>
        <?php if ($ajustes): ?><div class="det-scroll"><table class="det-table"><thead><tr><th scope="col">Data</th><th scope="col">Usuário</th><th scope="col">Registro</th><th scope="col" class="num">Antes</th><th scope="col" class="num">Depois</th><th scope="col">Detalhe</th></tr></thead><tbody>
            <?php foreach ($ajustes as $ajuste): ?><tr><td><?= detalheH($ajuste['data_alteracao']) ?></td><td><?= detalheH($ajuste['usuario_nome']) ?></td><td><?= $ajuste['id_lote'] === null ? 'Saldo total' : 'Lote #' . (int) $ajuste['id_lote'] ?></td><td class="num"><?= detalheQtd($ajuste['quantidade_anterior']) ?></td><td class="num"><?= detalheQtd($ajuste['quantidade_nova']) ?></td><td><?= detalheH($ajuste['detalhe'] ?? '—') ?></td></tr><?php endforeach ?>
        </tbody></table></div><?php else: ?><p class="det-empty">Nenhum ajuste registrado para este estoque.</p><?php endif ?>
    </section>
    <?php endif ?>
</div></main>
<script>
function toggleSidebar(){ document.getElementById('sidebar').classList.toggle('open'); document.getElementById('overlay').classList.toggle('open'); }
const formulario = document.getElementById('formConciliacao');
if (formulario) {
    const total = () => [...formulario.querySelectorAll('input[name^="lotes"]')].reduce((s, e) => s + Number(e.value || 0), 0);
    formulario.addEventListener('input', () => { document.getElementById('soma-conferida').textContent = 'Soma dos lotes informados: ' + total().toLocaleString('pt-BR'); });
    formulario.addEventListener('submit', e => {
        if (total() !== Number(document.getElementById('fisico').value)) { e.preventDefault(); alert('O saldo físico informado deve ser igual à soma dos lotes.'); return; }
        if (!confirm('Confirma os saldos físicos e a justificativa?')) e.preventDefault();
    });
}
</script>
</body>
</html>
