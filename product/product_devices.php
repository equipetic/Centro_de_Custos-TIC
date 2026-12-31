<?php
// Consulta de aparelhos por IMEI / nº de série: onde está e para quem saiu.
require_once(__DIR__ . '/../protect/protect.php');
include(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/produto_funcoes.php');
garantirEstruturaProdutos($mysqli);

$nome = $_SESSION['usuario_nome'] ?? 'Usuário';
$partes = explode(' ', trim($nome));
$iniciais = strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));
$primeiro_nome = $partes[0];

const LIMITE_APARELHOS = 300;

$busca    = trim((string) ($_GET['busca'] ?? ''));
$situacao = in_array($_GET['situacao'] ?? '', ['ESTOQUE', 'SAIDA'], true) ? $_GET['situacao'] : '';
$produto  = (int) ($_GET['produto'] ?? 0);

// A saída mais recente mostra com quem está o aparelho que já saiu
$sql = "SELECT a.numero_serie, a.situacao, p.nome, p.marca, p.modelo,
               emp_lote.nome AS empresa_lote, l.id_entrada, l.data_entrada,
               s.responsavel, s.data_saida, s.numero_ticket, emp_saida.nome AS empresa_saida, st.nome AS setor
        FROM produto_aparelhos a
        JOIN produtos p             ON p.id = a.id_produto
        JOIN entrada_produto l      ON l.id_entrada = a.id_lote
        LEFT JOIN empresas emp_lote ON emp_lote.id = l.id_empresa
        LEFT JOIN saida_produto s   ON a.situacao = 'SAIDA'
             AND s.id_saida = (SELECT MAX(sa.id_saida) FROM saida_aparelhos sa WHERE sa.id_aparelho = a.id)
        LEFT JOIN empresas emp_saida ON emp_saida.id = s.id_empresa
        LEFT JOIN setores st        ON st.id = s.id_setor
        WHERE (? = 0 OR a.id_produto = ?)
          AND (? = '' OR a.situacao = ?)
          AND (a.numero_serie LIKE ? OR p.nome LIKE ? OR s.responsavel LIKE ?)
        ORDER BY a.id DESC
        LIMIT " . (LIMITE_APARELHOS + 1);
$like = "%$busca%";
$stmt = $mysqli->prepare($sql);
$stmt->bind_param('iisssss', $produto, $produto, $situacao, $situacao, $like, $like, $like);
$stmt->execute();
$aparelhos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$tem_mais  = count($aparelhos) > LIMITE_APARELHOS;
$aparelhos = array_slice($aparelhos, 0, LIMITE_APARELHOS);
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Itens serializados</title>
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
                <a href="/centro_de_custos/product/product_stock.php">Estoque</a>
                <span>/</span>
                <span class="current">Itens serializados</span>
            </nav>
            <div class="topbar-right">
                <span class="topbar-username"><?= h($primeiro_nome) ?></span>
                <div class="topbar-avatar"><?= h($iniciais) ?></div>
            </div>
        </header>

        <div class="content">
            <div class="page-header">
                <div>
                    <span class="page-eyebrow">Estoque</span>
                    <h1 class="page-title"><strong>Itens serializados</strong></h1>
                    <p>Consulta de equipamentos por IMEI ou número de série.</p>
                </div>
            </div>

            <form method="GET" action="" style="margin-bottom:20px;">
                <?php if ($produto): ?><input type="hidden" name="produto" value="<?= $produto ?>"><?php endif; ?>
                <div class="search-bar">
                    <div class="search-input-wrap">
                        <i class="fas fa-search"></i>
                        <input type="text" name="busca" class="search-input" placeholder="IMEI, série, produto ou responsável..." value="<?= h($busca) ?>">
                    </div>
                    <select name="situacao" class="form-control" style="width:auto;" aria-label="Situação" onchange="this.form.submit()">
                        <option value="">Todos</option>
                        <option value="ESTOQUE" <?= $situacao === 'ESTOQUE' ? 'selected' : '' ?>>Em estoque</option>
                        <option value="SAIDA" <?= $situacao === 'SAIDA' ? 'selected' : '' ?>>Já saíram</option>
                    </select>
                    <button type="submit" class="btn btn-primary">Buscar</button>
                    <?php if ($busca !== '' || $situacao !== '' || $produto): ?><a href="?" class="btn btn-secondary">Limpar</a><?php endif; ?>
                </div>
            </form>

            <?php if ($tem_mais): ?>
                <p style="font-size:12px;color:var(--ink-4);margin-bottom:10px;">Mostrando os <?= LIMITE_APARELHOS ?> mais recentes. Use a busca para encontrar os demais.</p>
            <?php endif; ?>

            <div class="card">
                <div class="table-wrap" style="border:none;border-radius:0;">
                    <table class="data-table">
                        <thead>
                            <tr><th>IMEI / Série</th><th>Produto</th><th>Situação</th><th>Onde está</th><th>Data</th><th>Ticket</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($aparelhos as $a): $saiu = $a['situacao'] === 'SAIDA'; $data = $saiu ? $a['data_saida'] : $a['data_entrada']; ?>
                                <tr>
                                    <td style="font-family:var(--font-mono);font-size:12.5px;"><?= h($a['numero_serie']) ?></td>
                                    <td class="td-name"><?= h(rotuloProduto($a)) ?></td>
                                    <td><span class="badge <?= $saiu ? 'badge-neutral' : 'badge-success' ?>"><?= $saiu ? 'Saiu' : 'Em estoque' ?></span></td>
                                    <td><?= $saiu ? h(implode(' · ', array_filter([$a['responsavel'], $a['setor'], $a['empresa_saida']]))) : h($a['empresa_lote'] . ' · lote #' . $a['id_entrada']) ?></td>
                                    <td><?= $data ? date('d/m/Y', strtotime($data)) : '—' ?></td>
                                    <td><?= $saiu ? h($a['numero_ticket']) : '—' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$aparelhos): ?>
                                <tr><td colspan="6" class="table-empty">
                                    <i class="fas fa-mobile-alt"></i>
                                    <p>Nenhum aparelho encontrado. Eles aparecem aqui quando a entrada é feita com IMEI / nº de série.</p>
                                </td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
