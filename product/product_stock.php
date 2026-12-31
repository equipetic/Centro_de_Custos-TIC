<?php
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/produto_funcoes.php');
require_once(__DIR__ . '/stock_minimum_rules.php');
// Mantém a inicialização de estrutura já utilizada pelo módulo.
garantirEstruturaProdutos($mysqli);

$nome = $_SESSION['usuario_nome'] ?? 'Usuário';
$is_superadmin = ($_SESSION['nivel_acesso'] ?? '') === 'SUPERADMIN';
$podeConciliar = in_array($_SESSION['nivel_acesso'] ?? '', ['ADMIN', 'SUPERADMIN'], true);

function stockH($v): string {
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function stockNumber($v): string {
    return $v === null ? '—' : number_format((float) $v, 0, ',', '.');
}
function stockMoney($v): string {
    return $v === null ? '—' : 'R$ ' . number_format((float) $v, 2, ',', '.');
}
function stockGet(string $name): string {
    $v = $_GET[$name] ?? '';
    return is_string($v) ? trim($v) : '';
}
function stockQuery(mysqli $db, string $sql, string $types, array $params, array &$errors, string $label): ?array {
    $stmt = null;
    try {
        $stmt = $db->prepare($sql);
        if (!$stmt) throw new RuntimeException('Falha na preparação.');
        if ($types !== '' && !$stmt->bind_param($types, ...$params)) throw new RuntimeException('Falha nos parâmetros.');
        if (!$stmt->execute()) throw new RuntimeException('Falha na consulta.');
        $result = $stmt->get_result();
        if (!$result) throw new RuntimeException('Resultado indisponível.');
        return $result->fetch_all(MYSQLI_ASSOC);
    } catch (Throwable $e) {
        $errors[$label] = true;
        error_log('Estoque TIC [' . $label . ']: ' . $e->getMessage());
        return null;
    } finally {
        if ($stmt instanceof mysqli_stmt) $stmt->close();
    }
}
function stockUrl(array $filtros, array $overrides = []): string {
    $params = array_filter(array_replace($filtros, $overrides), static fn($v) => $v !== '' && $v !== null);
    return 'product_stock.php' . ($params ? '?' . http_build_query($params) : '');
}
function stockSortHeader(string $key, string $label, array $filtros, string $ordem, string $direcao, bool $numeric = false): string {
    $active = $ordem === $key;
    $next = $active && $direcao === 'asc' ? 'desc' : 'asc';
    $url = stockUrl($filtros, ['ordem' => $key, 'direcao' => $next, 'pagina' => '']);
    return '<th scope="col"' . ($numeric ? ' class="num"' : '') .
           ($active ? ' aria-sort="' . ($direcao === 'asc' ? 'ascending' : 'descending') . '"' : '') .
           '><a class="st-sort" href="' . stockH($url) . '#tabela-estoque">' . stockH($label) .
           ' <i class="fas ' . ($active ? ($direcao === 'asc' ? 'fa-sort-up' : 'fa-sort-down') : 'fa-sort') .
           '" aria-hidden="true"></i></a></th>';
}
function stockCsvText($v): string {
    $v = (string) $v;
    // Impede que texto de cadastro seja interpretado como fórmula pelo Excel.
    return preg_match('/^[\s]*[=+\-@]/u', $v) ? "'" . $v : $v;
}

$errors = [];
$minimosProntos = false;
if ($podeConciliar) {
    try { ticGarantirMinimos($mysqli); }
    catch (Throwable $e) { error_log('Estoque TIC [migração mínimos]: ' . $e->getMessage()); $errors['migracao_minimos'] = true; }
}
try {
    $joinMinimos = ticJoinMinimos($mysqli, 'x');
    $minimosProntos = ticTabelaExiste($mysqli, 'estoque_minimos');
} catch (Throwable $e) {
    error_log('Estoque TIC [mínimos]: ' . $e->getMessage());
    $errors['minimos'] = true;
    // Se a estrutura está indisponível, não exibir mínimos potencialmente incorretos.
    $joinMinimos = ' LEFT JOIN estoque_minimos mn ON mn.id_empresa = x.id_empresa AND mn.id_produto = x.id_produto ';
}
$empresas = stockQuery($mysqli, 'SELECT id, nome, ativo FROM empresas ORDER BY nome, id', '', [], $errors, 'empresas');
$categorias = stockQuery($mysqli, 'SELECT id, nome FROM categorias_produto ORDER BY nome, id', '', [], $errors, 'categorias');
$marcas = stockQuery($mysqli, "SELECT DISTINCT TRIM(marca) AS marca FROM produtos WHERE marca IS NOT NULL AND TRIM(marca) <> '' ORDER BY marca", '', [], $errors, 'marcas');

$empresa = stockGet('empresa');
$empresa = ctype_digit($empresa) && (int) $empresa > 0 ? (string) (int) $empresa : '';
$categoria = stockGet('categoria');
$categoria = $categoria === '-1' || (ctype_digit($categoria) && (int) $categoria > 0) ? $categoria : '';
$marca = mb_substr(stockGet('marca'), 0, 100);
$busca = mb_substr(stockGet('busca'), 0, 100);
$status = stockGet('status');
if (!in_array($status, ['normal', 'baixo', 'zerado', 'divergente', 'inativo'], true)) $status = '';
$view = in_array(stockGet('view'), ['reposicao', 'conciliacao', 'parado'], true) ? stockGet('view') : 'estoque';
$central = $view === 'conciliacao';
$parado = $view === 'parado';
$diasFiltro = stockGet('dias');
if (!in_array($diasFiltro, ['30', '60', '90', '180', 'desconhecido'], true)) $diasFiltro = '90';
if ($central && !$podeConciliar) { http_response_code(403); die('Acesso restrito a administradores e superadministradores.'); }
if ($central) $status = 'divergente';
$ordem = stockGet('ordem');
$ordens = ['empresa', 'nome_exibicao', 'categoria', 'quantidade', 'minimo', 'qtd_lotes', 'valor_lotes', 'situacao', 'repor', 'diferenca', 'dias_parados', 'ultimo_movimento', 'valor_parado'];
if (!in_array($ordem, $ordens, true) || ($ordem === 'repor' && $view !== 'reposicao') ||
    ($view === 'reposicao' && in_array($ordem, ['qtd_lotes', 'valor_lotes', 'situacao'], true)) || ($ordem === 'diferenca' && !$central) || (!$parado && in_array($ordem, ['dias_parados', 'ultimo_movimento', 'valor_parado'], true)) || ($parado && in_array($ordem, ['qtd_lotes', 'valor_lotes'], true))) {
    $ordem = $parado ? 'dias_parados' : ($view === 'reposicao' ? 'repor' : 'empresa');
    $direcao = ($parado || $view === 'reposicao') ? 'desc' : 'asc';
} else {
    $direcao = stockGet('direcao') === 'desc' ? 'desc' : 'asc';
}
$porPagina = (int) stockGet('limite');
if (!in_array($porPagina, [10, 20, 50, 100], true)) $porPagina = 20;
$filtros = ['empresa' => $empresa, 'categoria' => $categoria, 'marca' => $marca, 'busca' => $busca, 'status' => $status,
            'view' => $view !== 'estoque' ? $view : '', 'ordem' => $ordem, 'direcao' => $direcao, 'limite' => $porPagina, 'dias' => $parado ? $diasFiltro : ''];

$where = [];
$types = '';
$params = [];
if ($empresa !== '') {
    $where[] = 'x.id_empresa = ?'; $types .= 'i'; $params[] = (int) $empresa;
}
if ($categoria === '-1') $where[] = 'c.id IS NULL';
elseif ($categoria !== '') {
    $where[] = 'p.id_categoria = ?'; $types .= 'i'; $params[] = (int) $categoria;
}
if ($marca !== '') {
    $where[] = "TRIM(COALESCE(p.marca, '')) = ?"; $types .= 's'; $params[] = $marca;
}
if ($busca !== '') {
    $where[] = "(p.nome LIKE ? OR p.marca LIKE ? OR p.modelo LIKE ?)";
    $types .= 'sss';
    $like = '%' . $busca . '%';
    array_push($params, $like, $like, $like);
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

// Um único registro por produto/empresa, sem multiplicar os valores ao juntar lotes.
// Inclui lotes com saldo sem registro correspondente em estoque para sinalizar divergências.
// A estimativa é quantidade remanescente x preço do lote, sem frete, como no dashboard.
$rows = stockQuery($mysqli, "
    SELECT x.id_empresa, x.id_produto, x.id_estoque, x.registros_estoque,
           x.quantidade, x.qtd_lotes, x.valor_lotes, x.sem_preco, x.lote_negativo,
           emp.nome AS empresa, emp.ativo AS empresa_ativa,
           p.id AS produto_valido, p.nome, p.marca, p.modelo, p.ativo,
           c.nome AS categoria, " . ticSqlMinimo() . " AS minimo, mn.quantidade_minima AS minimo_empresa,
           COALESCE(ap.total, 0) AS aparelhos
    FROM (
        SELECT id_empresa, id_produto, MIN(id_estoque) AS id_estoque,
               COUNT(id_estoque) AS registros_estoque,
               SUM(qtd_estoque) AS quantidade, SUM(qtd_lote) AS qtd_lotes,
               SUM(valor) AS valor_lotes, SUM(sem_preco) AS sem_preco, SUM(lote_negativo) AS lote_negativo
        FROM (
            SELECT id_empresa, id_produto, id_estoque, COALESCE(quantidade, 0) AS qtd_estoque,
                   0 AS qtd_lote, 0 AS valor, 0 AS sem_preco, 0 AS lote_negativo
            FROM estoque
            UNION ALL
            SELECT id_empresa, id_produto, NULL, 0, COALESCE(quantidade, 0),
                   CASE WHEN quantidade > 0 AND valor_unitario >= 0 THEN quantidade * valor_unitario ELSE 0 END,
                   CASE WHEN quantidade > 0 AND (valor_unitario IS NULL OR valor_unitario < 0) THEN quantidade ELSE 0 END,
                   CASE WHEN quantidade < 0 THEN 1 ELSE 0 END
            FROM entrada_produto WHERE COALESCE(quantidade, 0) <> 0
        ) AS saldos
        GROUP BY id_empresa, id_produto
    ) x
    LEFT JOIN empresas emp ON emp.id = x.id_empresa
    LEFT JOIN produtos p ON p.id = x.id_produto
    $joinMinimos
    LEFT JOIN categorias_produto c ON c.id = p.id_categoria
    LEFT JOIN (
        SELECT l.id_empresa, l.id_produto, COUNT(*) AS total
        FROM produto_aparelhos a JOIN entrada_produto l ON l.id_entrada = a.id_lote
        WHERE a.situacao = 'ESTOQUE'
        GROUP BY l.id_empresa, l.id_produto
    ) ap ON ap.id_empresa <=> x.id_empresa AND ap.id_produto <=> x.id_produto
    $whereSql
    ORDER BY COALESCE(emp.nome, ''), COALESCE(p.nome, ''), x.id_empresa, x.id_produto",
    $types, $params, $errors, 'estoque');

// Inclui entradas já consumidas e atribui a saída à empresa de origem do lote.
// Nas saídas antigas sem lote, a empresa da saída é a referência disponível.
$movimentos = $central ? [] : stockQuery($mysqli, "
    SELECT id_empresa, id_produto, MAX(data_movimento) AS ultimo_movimento,
           DATEDIFF(CURDATE(), MAX(data_movimento)) AS dias_parados
    FROM (
        SELECT id_empresa, id_produto, DATE(data_entrada) AS data_movimento
        FROM entrada_produto WHERE data_entrada >= '1000-01-01'
        UNION ALL
        SELECT COALESCE(l.id_empresa, s.id_empresa), s.id_produto, DATE(s.data_saida)
        FROM saida_produto s LEFT JOIN entrada_produto l ON l.id_entrada = s.id_lote AND l.id_produto = s.id_produto
        WHERE s.data_saida >= '1000-01-01' AND s.quantidade > 0
    ) mov
    GROUP BY id_empresa, id_produto", '', [], $errors, 'movimentos');
$movPorPar = [];
foreach ($movimentos ?? [] as $m) $movPorPar[$m['id_empresa'] . ':' . $m['id_produto']] = $m;
$filtrados = [];
$reposicao = [];
$parados = [];
$faixasParado = [30 => 0, 60 => 0, 90 => 0, 180 => 0];
$desconhecidos = 0;
$totalParadoUn = 0;
$totalParadoValor = 0.0;
$totalParadoPendente = 0;
$totais = ['valor' => 0.0, 'unidades' => 0, 'baixo' => 0, 'zerado' => 0, 'aparelhos' => 0, 'divergencias' => 0, 'sem_preco' => 0, 'repor' => 0, 'repor_pendente' => 0];
$distribuicao = [];
foreach ($rows ?? [] as $r) {
    $qtd = (int) $r['quantidade'];
    $qtdLotes = (int) $r['qtd_lotes'];
    $minimo = max(0, (int) $r['minimo']);
    $ativo = (int) $r['ativo'] === 1 && (int) $r['empresa_ativa'] === 1;
    $problemas = [];
    if ($r['empresa'] === null || $r['produto_valido'] === null) $problemas[] = 'Cadastro não vinculado';
    if ((int) $r['registros_estoque'] === 0) $problemas[] = 'Sem registro de estoque';
    if ((int) $r['registros_estoque'] > 1) $problemas[] = 'Registros de estoque duplicados';
    if ($qtd !== $qtdLotes) $problemas[] = 'Saldo do estoque difere dos lotes';
    if ($qtd < 0 || (int) $r['lote_negativo'] > 0) $problemas[] = 'Saldo negativo';
    if ((int) $r['aparelhos'] > $qtdLotes) $problemas[] = 'IMEIs/séries acima do saldo dos lotes';
    $divergente = count($problemas) > 0;
    $situacao = $qtd < 0 ? 'negativo' : (!$ativo ? 'inativo' : ($qtd === 0 ? 'zerado' : ($qtd < $minimo ? 'baixo' : 'normal')));
    $r['quantidade'] = $qtd;
    $r['minimo'] = $minimo;
    $r['nome_exibicao'] = $r['produto_valido'] === null ? 'Produto não vinculado' : rotuloProduto($r);
    $r['empresa'] = $r['empresa'] ?? 'Empresa não vinculada';
    $r['categoria'] = $r['categoria'] ?? 'Sem categoria';
    $r['situacao'] = $situacao;
    $r['problemas'] = $problemas;
    $r['divergente'] = $divergente;
    $r['diferenca'] = $qtdLotes - $qtd;
    $r['repor'] = $ativo && !$divergente ? max(0, $minimo - $qtd) : 0;
    // Filtro de divergências é independente da situação normal/baixo/zerado.
    if ($status !== '' && ($status === 'divergente' ? !$divergente : $situacao !== $status)) continue;

    $filtrados[] = $r;
    $totais['valor'] += (float) $r['valor_lotes'];
    $totais['unidades'] += $qtd;
    $totais['baixo'] += (int) ($situacao === 'baixo');
    $totais['zerado'] += (int) ($situacao === 'zerado');
    $totais['aparelhos'] += (int) $r['aparelhos'];
    $totais['divergencias'] += (int) $divergente;
    $totais['sem_preco'] += (int) $r['sem_preco'];
    $totais['repor'] += $r['repor'];
    if ($ativo && $divergente && $qtd < $minimo) $totais['repor_pendente']++;
    $distribuicao[$r['categoria']] = ($distribuicao[$r['categoria']] ?? 0) + $qtd;
    if ($r['repor'] > 0) $reposicao[] = $r;
    if (!$central && $movimentos !== null && $ativo && $qtd > 0) {
        $m = $movPorPar[$r['id_empresa'] . ':' . $r['id_produto']] ?? null;
        $r['ultimo_movimento'] = $m['ultimo_movimento'] ?? null;
        $r['dias_parados'] = ticDiasParados($m['dias_parados'] ?? null);
        $r['valor_parado'] = !$divergente && (int) $r['sem_preco'] === 0 ? (float) $r['valor_lotes'] : null;
        if ($r['dias_parados'] === null) $desconhecidos++;
        else foreach ($faixasParado as $dias => $n) if ($r['dias_parados'] >= $dias) $faixasParado[$dias]++;
        $selecionado = $diasFiltro === 'desconhecido' ? $r['dias_parados'] === null :
            ($r['dias_parados'] !== null && $r['dias_parados'] >= (int) $diasFiltro);
        if ($selecionado) {
            $parados[] = $r;
            $totalParadoUn += $qtd;
            if ($r['valor_parado'] === null) $totalParadoPendente++;
            else $totalParadoValor += $r['valor_parado'];
        }
    }
}
arsort($distribuicao, SORT_NUMERIC);
$distribuicao = array_slice($distribuicao, 0, 6, true);
$maxDistribuicao = $distribuicao ? max(0, max($distribuicao)) : 0;

$labels = ['normal' => ['Normal', 'green'], 'baixo' => ['Baixo', 'amber'], 'zerado' => ['Zerado', 'red'], 'negativo' => ['Negativo', 'red'], 'inativo' => ['Inativo', 'gray']];
$dadosTabela = $parado ? $parados : ($view === 'reposicao' ? $reposicao : $filtrados);
usort($dadosTabela, static function ($a, $b) use ($ordem, $direcao) {
    $numeric = in_array($ordem, ['quantidade', 'minimo', 'qtd_lotes', 'valor_lotes', 'repor', 'diferenca', 'dias_parados', 'valor_parado'], true);
    if (in_array($ordem, ['dias_parados', 'ultimo_movimento', 'valor_parado'], true) && (($a[$ordem] === null) !== ($b[$ordem] === null))) return $a[$ordem] === null ? 1 : -1;
    $cmp = $numeric ? ((float) $a[$ordem] <=> (float) $b[$ordem]) : strnatcasecmp((string) $a[$ordem], (string) $b[$ordem]);
    if ($cmp !== 0) return $direcao === 'desc' ? -$cmp : $cmp;
    return strnatcasecmp($a['empresa'] . '|' . $a['nome_exibicao'], $b['empresa'] . '|' . $b['nome_exibicao'])
           ?: ((int) $a['id_produto'] <=> (int) $b['id_produto']);
});

// Exportação da seleção completa, não apenas da página exibida.
if (stockGet('export') === 'csv') {
    if ($rows === null || ($parado && $movimentos === null)) {
        http_response_code(503);
        die('Não foi possível carregar os dados do estoque. Tente novamente.');
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . ($central ? 'divergencias_estoque.csv' : ($parado ? 'estoque_parado.csv' : ($view === 'reposicao' ? 'reposicao_estoque.csv' : 'inventario_estoque.csv'))) . '"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    if ($central) {
        fputcsv($out, ['Empresa', 'Produto', 'Categoria', 'Saldo estoque', 'Saldo lotes', 'Diferença (lotes - estoque)', 'Valor estimado dos lotes (sem frete)', 'Divergências'], ';', '"', '');
        foreach ($dadosTabela as $r) fputcsv($out, [
            stockCsvText($r['empresa']), stockCsvText($r['nome_exibicao']), stockCsvText($r['categoria']),
            $r['quantidade'], $r['qtd_lotes'], $r['diferenca'], number_format((float) $r['valor_lotes'], 2, ',', ''),
            stockCsvText(implode(' | ', $r['problemas']))
        ], ';', '"', '');
    } elseif ($parado) {
        fputcsv($out, ['Empresa', 'Produto', 'Categoria', 'Quantidade', 'Última movimentação', 'Dias sem movimentação', 'Valor estimado válido (sem frete)', 'Conferência'], ';', '"', '');
        foreach ($dadosTabela as $r) fputcsv($out, [
            stockCsvText($r['empresa']), stockCsvText($r['nome_exibicao']), stockCsvText($r['categoria']), $r['quantidade'],
            $r['dias_parados'] === null ? '' : $r['ultimo_movimento'], $r['dias_parados'] ?? '', $r['valor_parado'] === null ? '' : number_format($r['valor_parado'], 2, ',', ''),
            stockCsvText($r['valor_parado'] === null ? 'Valor não calculado: saldo ou preço inconsistente' : 'Sem divergência identificada')
        ], ';', '"', '');
    } elseif ($view === 'reposicao') {
        fputcsv($out, ['Empresa', 'Produto', 'Categoria', 'Marca', 'Quantidade', 'Estoque mínimo', 'Reposição mínima'], ';', '"', '');
        foreach ($dadosTabela as $r) fputcsv($out, [
            stockCsvText($r['empresa']), stockCsvText($r['nome_exibicao']), stockCsvText($r['categoria']), stockCsvText($r['marca']),
            $r['quantidade'], $r['minimo'], $r['repor']
        ], ';', '"', '');
    } else {
        fputcsv($out, ['ID Estoque', 'Empresa', 'Produto', 'Categoria', 'Marca', 'Quantidade', 'Estoque mínimo', 'Saldo dos lotes', 'Valor estimado dos lotes (sem frete)', 'Aparelhos identificados', 'Status', 'Divergências', 'Unidades em lotes sem preço válido'], ';', '"', '');
        foreach ($dadosTabela as $r) fputcsv($out, [
            (int) $r['registros_estoque'] === 1 ? (int) $r['id_estoque'] : '', stockCsvText($r['empresa']), stockCsvText($r['nome_exibicao']),
            stockCsvText($r['categoria']), stockCsvText($r['marca']), $r['quantidade'], $r['minimo'], $r['qtd_lotes'],
            number_format((float) $r['valor_lotes'], 2, ',', ''), $r['aparelhos'], $labels[$r['situacao']][0],
            stockCsvText(implode(' | ', $r['problemas'])), $r['sem_preco']
        ], ';', '"', '');
    }
    fclose($out);
    exit;
}

$paginas = max(1, (int) ceil(count($dadosTabela) / $porPagina));
$pagina = max(1, min($paginas, filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT) ?: 1));
$paginaRows = array_slice($dadosTabela, ($pagina - 1) * $porPagina, $porPagina);
$cards = [
    ['Valor dos lotes em estoque', stockMoney($rows === null ? null : $totais['valor']), 'Estimativa sem frete', 'fa-coins', 'blue'],
    ['Unidades em estoque', stockNumber($rows === null ? null : $totais['unidades']), stockNumber($rows === null ? null : count($filtrados)) . ' combinações produto/empresa', 'fa-boxes-stacked', 'blue'],
    ['Estoque baixo', stockNumber($rows === null ? null : $totais['baixo']), 'Saldo positivo abaixo do mínimo', 'fa-triangle-exclamation', 'amber'],
    ['Produtos zerados', stockNumber($rows === null ? null : $totais['zerado']), 'Produtos/empresas ativos sem saldo', 'fa-box-open', 'red'],
    ['Aparelhos identificados', stockNumber($rows === null ? null : $totais['aparelhos']), 'Em estoque por IMEI ou série', 'fa-mobile-screen-button', 'green'],
    ['Divergências de estoque', stockNumber($rows === null ? null : $totais['divergencias']), 'Registros que precisam de conferência', 'fa-circle-exclamation', 'red'],
];
if ($central) {
    $unidadesDiferentes = array_sum(array_map(static fn($r) => abs($r['diferenca']), $filtrados));
    $semDiferenca = count(array_filter($filtrados, static fn($r) => $r['diferenca'] === 0));
    $cards = [
        ['Divergências pendentes', stockNumber($rows === null ? null : count($filtrados)), 'Combinações produto/empresa', 'fa-circle-exclamation', 'red'],
        ['Diferença total em unidades', stockNumber($rows === null ? null : $unidadesDiferentes), 'Soma das diferenças absolutas', 'fa-boxes-stacked', 'amber'],
        ['Outras inconsistências', stockNumber($rows === null ? null : $semDiferenca), 'Pendências mesmo com saldos iguais', 'fa-clipboard-check', 'blue'],
    ];
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $central ? 'Conciliação de estoque' : 'Gestão de estoque' ?> — Centro de Custos TIC</title>
    <link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .main { min-width:0; }
        .st { padding:34px 38px 48px; width:100%; max-width:1800px; min-width:0; }
        .st h1 { font-size:clamp(25px,3vw,33px); line-height:1.2; font-weight:650; letter-spacing:-.04em; }
        .st h2 { font-size:16px; font-weight:650; letter-spacing:-.02em; }
        .st-sub { color:var(--ink-3); font-size:13px; margin-top:5px; }
        .st-header,.st-panel-head { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px; }
        .st-header { margin-bottom:22px; }
        .st-panel-head { margin-bottom:12px; }
        .st-panel,.st-kpi { min-width:0; border:1px solid var(--border); border-radius:var(--radius-lg); background:#fff; box-shadow:0 2px 8px rgba(15,14,13,.025); }
        .st-panel { padding:18px; }
        .st-filter { display:grid; grid-template-columns:repeat(5,minmax(110px,1fr)) auto; align-items:end; gap:10px; margin-bottom:20px; }
        .st-field { min-width:0; }
        .st-field label { display:block; font-weight:600; font-size:11px; margin-bottom:5px; color:var(--ink-2); }
        .st-field select,.st-field input { display:block; height:39px; width:100%; min-width:0; border:1px solid var(--border-strong); border-radius:8px; padding:7px 10px; font:inherit; font-size:12px; background:#fff; color:var(--ink); }
        .st-actions { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
        .st-action { display:inline-flex; align-items:center; justify-content:center; gap:7px; min-height:36px; border-radius:8px; padding:7px 12px; border:1px solid var(--border-strong); background:#fff; font:inherit; font-size:12px; font-weight:600; cursor:pointer; text-decoration:none; color:var(--ink-2); white-space:nowrap; }
        .st-action.primary { background:var(--accent); color:#fff; border-color:var(--accent); }
        .st-action.primary:hover { background:var(--accent-h); }
        .st-action:hover:not(.primary) { border-color:var(--accent-border); color:var(--accent); }
        .st-action:disabled { opacity:.45; cursor:not-allowed; }
        .st-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; margin-bottom:16px; }
        .st-kpi { padding:16px 17px; display:flex; flex-direction:column; gap:7px; }
        .st-kpi-top { display:flex; align-items:center; justify-content:space-between; gap:10px; }
        .st-kpi-label { font-size:12px; color:var(--ink-2); font-weight:600; }
        .st-icon { width:33px; height:33px; flex:0 0 33px; display:grid; place-items:center; border-radius:9px; font-size:14px; background:var(--accent-soft); color:var(--accent); }
        .st-icon.green { background:var(--success-bg); color:var(--success); }
        .st-icon.amber { background:var(--warning-bg); color:var(--warning); }
        .st-icon.red { background:var(--danger-bg); color:var(--danger); }
        .st-value { font:500 clamp(20px,2vw,27px)/1.2 var(--font-mono); letter-spacing:-.045em; overflow-wrap:anywhere; }
        .st-note { color:var(--ink-3); font-size:11px; line-height:1.45; }
        .st-notice { padding:11px 13px; border-radius:9px; background:var(--warning-bg); border:1px solid var(--warning-border); color:var(--warning); font-size:12px; display:flex; align-items:flex-start; gap:8px; margin-bottom:15px; }
        .st-notice i { margin-top:3px; }
        .st-insights { display:grid; grid-template-columns:minmax(0,1.45fr) minmax(0,1fr); gap:12px; margin-bottom:18px; }
        .st-bars { display:grid; gap:11px; }
        .st-bar-label { display:flex; justify-content:space-between; align-items:baseline; gap:12px; font-size:12px; }
        .st-bar-label strong { font:500 12px var(--font-mono); flex-shrink:0; }
        .st-track { height:8px; margin-top:4px; border-radius:5px; background:var(--paper-2); overflow:hidden; }
        .st-track > span { display:block; height:100%; border-radius:5px; background:var(--accent); }
        .st-replenish { display:flex; flex-direction:column; gap:12px; }
        .st-replenish-total { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
        .st-replenish-total > div { padding:13px; background:var(--paper); border:1px solid var(--border); border-radius:10px; }
        .st-replenish-total strong { display:block; color:var(--ink); font:500 24px/1.2 var(--font-mono); margin-bottom:4px; }
        .st-aging { margin-bottom:16px; } .st-aging-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(115px,1fr)); gap:9px; margin:12px 0; } .st-aging-card { display:flex; flex-direction:column; gap:6px; border:1px solid var(--border); background:var(--paper); padding:12px; border-radius:10px; color:var(--ink); font-size:12px; text-decoration:none; } .st-aging-card strong { font:500 23px/1.2 var(--font-mono); } .st-aging-card:hover,.st-aging-card.selected { border-color:var(--accent); background:var(--accent-soft); color:var(--accent); } .st-aging-values { margin-top:14px; }
        .st-tabs { display:flex; gap:5px; flex-wrap:wrap; margin-bottom:14px; padding-bottom:10px; border-bottom:1px solid var(--border); }
        .st-tab { padding:8px 13px; border-radius:8px; font-size:12px; font-weight:600; color:var(--ink-3); }
        .st-tab.active { color:var(--accent); background:var(--accent-soft); }
        .st-table-scroll { width:100%; overflow-x:auto; }
        .st-table { width:100%; border-collapse:collapse; font-size:12px; text-align:left; }
        .st-table th { text-align:left; padding:10px 9px; border-bottom:1px solid var(--border); background:var(--paper); color:var(--ink-3); font-weight:600; white-space:nowrap; }
        .st-table td { padding:12px 9px; border-bottom:1px solid var(--border-subtle); vertical-align:middle; }
        .st-table tbody tr:last-child td { border-bottom:0; }
        .st-table tbody tr:hover { background:#f9fafc; }
        .st-sort { display:inline-flex; gap:5px; align-items:center; color:inherit; }
        .st-sort:hover { color:var(--accent); }
        .st-sort i { font-size:10px; }
        .st-table td.num,.st-table th.num { text-align:right; font-family:var(--font-mono); white-space:nowrap; }
        .st-product { font-weight:550; min-width:155px; }
        .st-status { display:inline-flex; align-items:center; font-size:10px; font-weight:600; padding:3px 7px; border-radius:5px; white-space:nowrap; }
        .st-status.green { background:var(--success-bg); color:var(--success); }
        .st-status.amber { background:var(--warning-bg); color:var(--warning); }
        .st-status.red { background:var(--danger-bg); color:var(--danger); }
        .st-status.gray { background:var(--paper-2); color:var(--ink-3); }
        .st-problem { display:block; color:var(--warning); font-size:10.5px; margin-top:4px; max-width:200px; line-height:1.35; }
        .st-link { color:var(--accent); font-size:12px; font-weight:600; }
        .st-empty { text-align:center; padding:28px 8px; color:var(--ink-3); font-size:13px; }
        .st-pagination { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:9px; border-top:1px solid var(--border); padding-top:12px; margin-top:9px; }
        .st-pagination nav { display:flex; align-items:center; gap:9px; }
        .st-page-size { display:flex; align-items:center; gap:6px; font-size:11px; color:var(--ink-3); }
        .st-page-size select { border:1px solid var(--border-strong); border-radius:6px; padding:5px; font:inherit; color:var(--ink); background:#fff; }
        .st :is(a,input,select,button):focus-visible { outline:2px solid var(--accent); outline-offset:3px; }
        @media(min-width:1251px) { .st-filter.central { grid-template-columns:repeat(4,minmax(110px,1fr)) auto; } }
        @media(max-width:1250px) { .st-filter { grid-template-columns:repeat(3,minmax(0,1fr)); } }
        @media(max-width:1000px) { .st { padding:25px 22px 40px; } .st-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } .st-insights { grid-template-columns:1fr; } }
        @media(max-width:768px) { .st { padding:72px 15px 32px; } .st-filter { grid-template-columns:repeat(2,minmax(0,1fr)); } }
        @media(max-width:440px) { .st-grid { gap:8px; } .st-kpi { padding:11px; } .st-kpi-label { font-size:11px; } .st-value { font-size:18px; } .st-panel { padding:12px; } .st-insights { gap:10px; } }
    </style>
</head>
<body>
<div class="mobile-bar">
    <button type="button" class="hamburger" aria-label="Abrir menu" aria-controls="sidebar" aria-expanded="false" onclick="toggleSidebar()"><i class="fas fa-bars" aria-hidden="true"></i></button>
    <span class="mobile-bar-title">Centro de Custos TIC</span><span></span>
</div>
<div class="overlay" id="overlay" onclick="toggleSidebar()"></div>
<?php include(__DIR__ . '/../sidebar.php'); ?>
<main class="main">
<?php $ticTopbarTitle = $central ? 'Conciliação de estoque' : 'Gestão de estoque'; include(__DIR__ . '/../topbar.php'); ?>
<div class="st">
    <header class="st-header">
        <div class="tic-heading"><span class="tic-heading-icon"><i class="fas <?= $central ? 'fa-scale-balanced' : 'fa-boxes-stacked' ?>" aria-hidden="true"></i></span><div><h1><?= $central ? 'Conciliação de estoque' : 'Gestão de estoque' ?></h1><p class="st-sub"><?= $central ? 'Confira divergências por produto e empresa. Nenhum saldo é alterado sem conferência física.' : 'Posição atual dos produtos, lotes e necessidades de reposição.' ?></p></div></div>
        <div class="tic-heading-actions">
        <?php if ($central): ?><a class="st-action" href="<?= stockH(stockUrl($filtros, ['view' => '', 'status' => '', 'ordem' => '', 'direcao' => ''])) ?>"><i class="fas fa-arrow-left" aria-hidden="true"></i> Gestão de estoque</a><?php elseif ($podeConciliar): ?><a class="st-action" href="<?= stockH(stockUrl($filtros, ['view' => 'conciliacao', 'status' => '', 'ordem' => '', 'direcao' => ''])) ?>"><i class="fas fa-scale-balanced" aria-hidden="true"></i> Central de conciliação</a><?php endif ?>
        <?php if ($is_superadmin): ?>
            <a class="st-action" href="product_stock_history.php"><i class="fas fa-history" aria-hidden="true"></i> Histórico de alterações</a>
        <?php endif ?>
        </div>
    </header>

    <?php foreach (['success' => 'check-circle', 'error' => 'exclamation-circle'] as $tipo => $icone): ?>
        <?php if (isset($_SESSION[$tipo])): ?>
            <div class="alert alert-<?= $tipo === 'error' ? 'danger' : 'success' ?>"><i class="fas fa-<?= $icone ?>" aria-hidden="true"></i> <?= stockH($_SESSION[$tipo]) ?></div>
            <?php unset($_SESSION[$tipo]); ?>
        <?php endif ?>
    <?php endforeach ?>
    <?php if (isset($errors['migracao_minimos']) && !$minimosProntos): ?><div class="st-notice" role="status"><i class="fas fa-circle-info" aria-hidden="true"></i><span>Mínimos personalizados indisponíveis. Solicite a execução de migrations/2026_12_31_estoque_minimos.sql; os mínimos padrão continuam válidos enquanto a tabela não existir.</span></div><?php endif ?>
    <?php if ($errors): ?>
        <div class="st-notice" role="status"><i class="fas fa-circle-info" aria-hidden="true"></i><span>Alguns dados não puderam ser carregados. Indicadores indisponíveis aparecem como —. Consulte os logs do servidor.</span></div>
    <?php endif ?>

    <form class="st-panel st-filter<?= $central ? ' central' : '' ?>" method="get" action="product_stock.php">
        <?php if ($view !== 'estoque'): ?><input type="hidden" name="view" value="<?= stockH($view) ?>"><?php endif ?>
        <?php if ($parado): ?><input type="hidden" name="dias" value="<?= stockH($diasFiltro) ?>"><?php endif ?>
        <input type="hidden" name="limite" value="<?= $porPagina ?>">
        <input type="hidden" name="ordem" value="<?= stockH($ordem) ?>">
        <input type="hidden" name="direcao" value="<?= stockH($direcao) ?>">
        <div class="st-field">
            <label for="empresa">Empresa</label>
            <select id="empresa" name="empresa">
                <option value="">Todas as empresas</option>
                <?php foreach ($empresas ?? [] as $e): ?>
                    <option value="<?= (int) $e['id'] ?>" <?= (string) $e['id'] === $empresa ? 'selected' : '' ?>><?= stockH($e['nome'] . ((int) $e['ativo'] !== 1 ? ' (inativa)' : '')) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="st-field">
            <label for="categoria">Categoria</label>
            <select id="categoria" name="categoria">
                <option value="">Todas as categorias</option>
                <?php foreach ($categorias ?? [] as $c): ?>
                    <option value="<?= (int) $c['id'] ?>" <?= (string) $c['id'] === $categoria ? 'selected' : '' ?>><?= stockH($c['nome']) ?></option>
                <?php endforeach ?>
                <option value="-1" <?= $categoria === '-1' ? 'selected' : '' ?>>Sem categoria</option>
            </select>
        </div>
        <div class="st-field">
            <label for="marca">Marca</label>
            <select id="marca" name="marca">
                <option value="">Todas as marcas</option>
                <?php foreach ($marcas ?? [] as $m): ?>
                    <option value="<?= stockH($m['marca']) ?>" <?= $m['marca'] === $marca ? 'selected' : '' ?>><?= stockH($m['marca']) ?></option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="st-field">
            <label for="busca">Pesquisar produto</label>
            <input type="search" name="busca" id="busca" value="<?= stockH($busca) ?>" placeholder="Nome, marca ou modelo" maxlength="100">
        </div>
        <?php if (!$central): ?><div class="st-field">
            <label for="status">Situação</label>
            <select id="status" name="status">
                <?php foreach (['' => 'Todas', 'normal' => 'Normal', 'baixo' => 'Estoque baixo', 'zerado' => 'Zerado', 'divergente' => 'Com divergências', 'inativo' => 'Inativo'] as $s => $label): ?>
                    <option value="<?= stockH($s) ?>" <?= $status === $s ? 'selected' : '' ?>><?= stockH($label) ?></option>
                <?php endforeach ?>
            </select>
        </div><?php endif ?>
        <div class="st-actions">
            <button type="submit" class="st-action primary"><i class="fas fa-filter" aria-hidden="true"></i> Filtrar</button>
            <?php if ($empresa || $categoria || $marca || $busca || (!$central && $status)): ?><a class="st-link" href="<?= stockH(stockUrl([], ['view' => $filtros['view'], 'dias' => $filtros['dias']])) ?>">Limpar</a><?php endif ?>
        </div>
    </form>

    <section aria-label="Indicadores do estoque" class="st-grid<?= $central ? ' st-grid-central' : '' ?>">
        <?php foreach ($cards as [$titulo, $valor, $observacao, $icone, $cor]): ?>
            <article class="st-kpi">
                <div class="st-kpi-top"><span class="st-kpi-label"><?= stockH($titulo) ?></span><span class="st-icon <?= stockH($cor) ?>"><i class="fas <?= stockH($icone) ?>" aria-hidden="true"></i></span></div>
                <div class="st-value"><?= stockH($valor) ?></div><p class="st-note"><?= stockH($observacao) ?></p>
            </article>
        <?php endforeach ?>
    </section>

    <?php if (!$central): ?>
    <?php if ($rows !== null && ($totais['divergencias'] > 0 || $totais['sem_preco'] > 0)): ?>
        <div class="st-notice"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i><span>Conferência necessária: <?= stockNumber($totais['divergencias']) ?> combinações com divergências e <?= stockNumber($totais['sem_preco']) ?> unidades em lotes sem preço válido. O valor dos lotes pode estar incompleto e não representa o valor contábil do estoque.</span></div>
    <?php endif ?>

    <?php if (!$parado): ?>
    <div class="st-insights">
        <section class="st-panel" aria-labelledby="distribuicao-titulo">
            <div class="st-panel-head"><h2 id="distribuicao-titulo">Distribuição do estoque por categoria</h2><span class="st-note">Até 6 maiores saldos</span></div>
            <?php if ($distribuicao): ?>
                <div class="st-bars">
                    <?php foreach ($distribuicao as $cat => $q): ?>
                        <div><div class="st-bar-label"><span><?= stockH($cat) ?></span><strong><?= stockNumber($q) ?> un.</strong></div>
                            <div class="st-track" aria-hidden="true"><span style="width:<?= $maxDistribuicao > 0 ? number_format(max(0, min(100, 100 * $q / $maxDistribuicao)), 2, '.', '') : '0' ?>%"></span></div>
                        </div>
                    <?php endforeach ?>
                </div>
            <?php else: ?><p class="st-empty"><?= $rows === null ? 'Dados indisponíveis.' : 'Nenhum produto encontrado.' ?></p><?php endif ?>
        </section>
        <section class="st-panel st-replenish" aria-labelledby="reposicao-titulo">
            <div class="st-panel-head"><h2 id="reposicao-titulo">Necessidade de reposição</h2><span class="st-note">Até o estoque mínimo</span></div>
            <div class="st-replenish-total">
                <div><strong><?= stockH(stockNumber($rows === null ? null : count($reposicao))) ?></strong><span class="st-note">Produtos/empresa</span></div>
                <div><strong><?= stockH(stockNumber($rows === null ? null : $totais['repor'])) ?></strong><span class="st-note">Unidades a repor</span></div>
            </div>
            <p class="st-note">Sugestões para produtos e empresas ativos com saldos consistentes. O mínimo personalizado tem prioridade sobre o padrão do produto.</p>
            <?php if ($totais['repor_pendente'] > 0): ?><div class="st-notice"><i class="fas fa-circle-info" aria-hidden="true"></i><span><?= stockNumber($totais['repor_pendente']) ?> produto(s)/empresa abaixo do mínimo precisam de conferência antes da reposição.</span></div><?php endif ?>
            <div class="st-actions">
                <a class="st-action primary" href="<?= stockH(stockUrl($filtros, ['view' => 'reposicao', 'status' => '', 'ordem' => 'repor', 'direcao' => 'desc'])) ?>#tabela-estoque">Ver lista de reposição <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
            </div>
        </section>
    </div>
    <?php endif ?>
    <section class="st-panel st-aging" aria-labelledby="parado-titulo">
        <div class="st-panel-head"><div><h2 id="parado-titulo">Estoque sem movimentação</h2><p class="st-note">Produtos/empresas ativos com saldo positivo. Faixas cumulativas.</p></div><a class="st-action primary" href="<?= stockH(stockUrl($filtros, ['view' => 'parado', 'dias' => '90', 'ordem' => 'dias_parados', 'direcao' => 'desc'])) ?>#tabela-estoque">Analisar estoque parado <i class="fas fa-arrow-right" aria-hidden="true"></i></a></div>
        <div class="st-aging-grid">
            <?php foreach ($faixasParado as $dias => $total): ?><a class="st-aging-card<?= $parado && $diasFiltro === (string) $dias ? ' selected' : '' ?>" href="<?= stockH(stockUrl($filtros, ['view' => 'parado', 'dias' => $dias, 'ordem' => 'dias_parados', 'direcao' => 'desc'])) ?>#tabela-estoque"><span><?= $dias ?> dias ou mais</span><strong><?= stockNumber($rows === null || $movimentos === null ? null : $total) ?></strong></a><?php endforeach ?>
            <a class="st-aging-card<?= $parado && $diasFiltro === 'desconhecido' ? ' selected' : '' ?>" href="<?= stockH(stockUrl($filtros, ['view' => 'parado', 'dias' => 'desconhecido', 'ordem' => 'empresa', 'direcao' => 'asc'])) ?>#tabela-estoque"><span>Data não confiável</span><strong><?= stockNumber($rows === null || $movimentos === null ? null : $desconhecidos) ?></strong></a>
        </div>
        <p class="st-note">Base: última entrada ou saída registrada, incluindo transferências com vínculos disponíveis. Ajustes de inventário não reiniciam a contagem. Saídas antigas sem lote usam a empresa registrada; histórico incompleto pode afetar a análise.</p>
        </section>

    <?php else: ?>
        <div class="st-notice"><i class="fas fa-circle-info" aria-hidden="true"></i><span>A diferença é o saldo dos lotes menos o saldo do estoque. Confira cada registro individualmente; cadastros ausentes, duplicados ou identificações inconsistentes podem exigir revisão adicional.</span></div>
    <?php endif ?>
    <section class="st-panel" id="tabela-estoque" aria-labelledby="tabela-titulo">
        <div class="st-panel-head">
            <div><h2 id="tabela-titulo"><?= $central ? 'Divergências para conferência' : ($parado ? 'Estoque parado · ' . ($diasFiltro === 'desconhecido' ? 'data não confiável' : $diasFiltro . ' dias ou mais') : ($view === 'reposicao' ? 'Lista de reposição' : 'Estoque por produto e empresa')) ?></h2>
                <p class="st-note"><?= $rows === null || ($parado && $movimentos === null) ? 'Dados indisponíveis' : stockNumber(count($dadosTabela)) . ' combinações encontradas' ?></p></div>
            <?php if ($rows !== null && (!$parado || $movimentos !== null)): ?>
                <a class="st-action" href="<?= stockH(stockUrl($filtros, ['export' => 'csv'])) ?>"><i class="fas fa-file-csv" aria-hidden="true"></i> Exportar CSV</a>
            <?php endif ?>
        </div>
        <?php if (!$central): ?><nav class="st-tabs" aria-label="Visualização do estoque">
            <a class="st-tab <?= $view === 'estoque' ? 'active' : '' ?>" <?= $view === 'estoque' ? 'aria-current="page"' : '' ?> href="<?= stockH(stockUrl($filtros, ['view' => ''])) ?>#tabela-estoque">Estoque</a>
            <a class="st-tab <?= $view === 'reposicao' ? 'active' : '' ?>" <?= $view === 'reposicao' ? 'aria-current="page"' : '' ?> href="<?= stockH(stockUrl($filtros, ['view' => 'reposicao', 'ordem' => $view === 'reposicao' ? $ordem : 'repor', 'direcao' => $view === 'reposicao' ? $direcao : 'desc'])) ?>#tabela-estoque">Reposição (<?= stockNumber($rows === null ? null : count($reposicao)) ?>)</a>
            <a class="st-tab <?= $parado ? 'active' : '' ?>" <?= $parado ? 'aria-current="page"' : '' ?> href="<?= stockH(stockUrl($filtros, ['view' => 'parado', 'dias' => $diasFiltro, 'ordem' => 'dias_parados', 'direcao' => 'desc'])) ?>#tabela-estoque">Estoque parado</a>
        </nav><?php endif ?>
        <?php if ($parado && $rows !== null && $movimentos !== null): ?><div class="st-replenish-total st-aging-values" style="margin-bottom:14px"><div><strong><?= stockNumber($totalParadoUn) ?></strong><span class="st-note">Unidades no recorte</span></div><div><strong><?= stockH(stockMoney($totalParadoValor)) ?></strong><span class="st-note">Valor dos lotes consistentes, sem frete<?= $totalParadoPendente ? ' · ' . stockNumber($totalParadoPendente) . ' combinações excluídas do valor' : '' ?></span></div></div><?php endif ?>
        <?php if ($paginaRows): ?>
            <div class="st-table-scroll">
                <table class="st-table">
                    <thead><tr>
                        <?= stockSortHeader('empresa', 'Empresa', $filtros, $ordem, $direcao) ?>
                        <?= stockSortHeader('nome_exibicao', 'Produto', $filtros, $ordem, $direcao) ?>
                        <?= stockSortHeader('categoria', 'Categoria', $filtros, $ordem, $direcao) ?>
                        <?= stockSortHeader('quantidade', $central ? 'Saldo estoque' : 'Qtd.', $filtros, $ordem, $direcao, true) ?>
                        <?php if (!$central && !$parado): ?><?= stockSortHeader('minimo', 'Mín.', $filtros, $ordem, $direcao, true) ?><?php endif ?>
                        <?php if ($parado): ?>
                            <?= stockSortHeader('ultimo_movimento', 'Última movimentação', $filtros, $ordem, $direcao) ?>
                            <?= stockSortHeader('dias_parados', 'Dias parados', $filtros, $ordem, $direcao, true) ?>
                            <?= stockSortHeader('valor_parado', 'Valor estimado', $filtros, $ordem, $direcao, true) ?>
                            <th scope="col">Conferência</th>
                        <?php elseif ($view === 'reposicao'): ?>
                            <?= stockSortHeader('repor', 'Repor', $filtros, $ordem, $direcao, true) ?>
                        <?php else: ?>
                            <?= stockSortHeader('qtd_lotes', 'Saldo dos lotes', $filtros, $ordem, $direcao, true) ?>
                            <?php if ($central): ?><?= stockSortHeader('diferenca', 'Diferença', $filtros, $ordem, $direcao, true) ?><?php endif ?>
                            <?= stockSortHeader('valor_lotes', 'Valor dos lotes', $filtros, $ordem, $direcao, true) ?>
                            <?= stockSortHeader('situacao', 'Situação', $filtros, $ordem, $direcao) ?>
                            <?php if ($podeConciliar): ?><th scope="col">Ações</th><?php endif ?>
                        <?php endif ?>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($paginaRows as $r): ?>
                        <tr>
                            <td><?= stockH($r['empresa']) ?></td>
                            <td class="st-product"><?php if ($r['produto_valido'] !== null && $r['empresa_ativa'] !== null): ?>
                                    <a class="st-link" href="product_stock_details.php?empresa=<?= (int) $r['id_empresa'] ?>&amp;produto=<?= (int) $r['id_produto'] ?><?= $central ? '&amp;origem=conciliacao' : '' ?>" title="Consultar os lotes e conciliar estoque"><?= stockH($r['nome_exibicao']) ?></a>
                                <?php else: ?><?= stockH($r['nome_exibicao']) ?><?php endif ?>
                                <?php if ((int) $r['registros_estoque'] === 1): ?><br><span class="st-note">Estoque #<?= (int) $r['id_estoque'] ?></span><?php endif ?>
                                <?php if ((int) $r['aparelhos'] > 0): ?><br><span class="st-note"><?= stockNumber($r['aparelhos']) ?> aparelho(s) identificado(s)</span><?php endif ?>
                            </td>
                            <td><?= stockH($r['categoria']) ?></td>
                            <td class="num"><?= stockNumber($r['quantidade']) ?></td>
                            <?php if (!$central && !$parado): ?><td class="num"><?php if ($podeConciliar && (int) $r['registros_estoque'] === 1 && $r['produto_valido'] !== null && (int) $r['ativo'] === 1 && (int) $r['empresa_ativa'] === 1): ?><a class="st-link" href="product_stock_details.php?empresa=<?= (int) $r['id_empresa'] ?>&amp;produto=<?= (int) $r['id_produto'] ?>#minimo-empresa" title="Configurar mínimo desta empresa"><?= stockNumber($r['minimo']) ?> <i class="fas fa-pen" aria-hidden="true"></i></a><?php else: ?><?= stockNumber($r['minimo']) ?><?php endif ?><?php if ($r['minimo_empresa'] !== null): ?><br><span class="st-note">Personalizado</span><?php endif ?></td><?php endif ?>
                            <?php if ($parado): ?>
                                <td><?= $r['dias_parados'] !== null && $r['ultimo_movimento'] ? stockH(date('d/m/Y', strtotime($r['ultimo_movimento']))) : '—' ?></td>
                                <td class="num"><?= stockNumber($r['dias_parados']) ?></td>
                                <td class="num"><?= stockH(stockMoney($r['valor_parado'])) ?></td>
                                <td><?php if ($r['valor_parado'] === null): ?><span class="st-status amber">Conferir saldo/preço</span><?php else: ?><span class="st-status green">Sem divergência</span><?php endif ?></td>
                            <?php elseif ($view === 'reposicao'): ?>
                                <td class="num"><strong><?= stockNumber($r['repor']) ?></strong></td>
                            <?php else: ?>
                                <td class="num"><?= stockNumber($r['qtd_lotes']) ?></td>
                                <?php if ($central): ?><td class="num"><strong><?= $r['diferenca'] > 0 ? '+' : '' ?><?= stockNumber($r['diferenca']) ?></strong></td><?php endif ?>
                                <td class="num"><?= stockH(stockMoney($r['valor_lotes'])) ?><?php if ((int) $r['sem_preco'] > 0): ?><br><span class="st-note">Parcial</span><?php endif ?></td>
                                <td>
                                    <span class="st-status <?= stockH($labels[$r['situacao']][1]) ?>"><?= stockH($labels[$r['situacao']][0]) ?></span>
                                    <?php if ($r['divergente']): ?><span class="st-problem" title="<?= stockH(implode(' | ', $r['problemas'])) ?>"><?= stockH(implode(' · ', $r['problemas'])) ?></span>
                                        <?php if (!$podeConciliar && $r['produto_valido'] !== null && $r['empresa_ativa'] !== null): ?><a class="st-link" href="product_stock_details.php?empresa=<?= (int) $r['id_empresa'] ?>&amp;produto=<?= (int) $r['id_produto'] ?>">Conferir lotes <i class="fas fa-arrow-right" aria-hidden="true"></i></a><?php endif ?>
                                    <?php endif ?>
                                </td>
                                <?php if ($podeConciliar): ?>
                                    <td><?php if ((int) $r['registros_estoque'] === 1 && $r['produto_valido'] !== null && $r['empresa_ativa'] !== null): ?>
                                        <?php if ($r['divergente']): ?>
                                            <a class="st-action" href="product_stock_details.php?empresa=<?= (int) $r['id_empresa'] ?>&amp;produto=<?= (int) $r['id_produto'] ?><?= $central ? '&amp;origem=conciliacao' : '' ?>"><i class="fas fa-check-double" aria-hidden="true"></i> Conciliar</a>
                                        <?php elseif ($is_superadmin): ?>
                                            <a class="st-action" href="product_stock_edit.php?id=<?= (int) $r['id_estoque'] ?>"><i class="fas fa-pen" aria-hidden="true"></i> Editar</a>
                                        <?php else: ?>
                                            <a class="st-action" href="product_stock_details.php?empresa=<?= (int) $r['id_empresa'] ?>&amp;produto=<?= (int) $r['id_produto'] ?>"><i class="fas fa-eye" aria-hidden="true"></i> Conferir</a>
                                        <?php endif ?>
                                    <?php elseif ($central && $r['produto_valido'] !== null && $r['empresa_ativa'] !== null): ?><a class="st-action" href="product_stock_details.php?empresa=<?= (int) $r['id_empresa'] ?>&amp;produto=<?= (int) $r['id_produto'] ?>&amp;origem=conciliacao">Conferir registro</a><?php else: ?><span class="st-note">Conferir cadastro</span><?php endif ?></td>
                                <?php endif ?>
                            <?php endif ?>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            <div class="st-pagination">
                <span class="st-note">Exibindo <?= stockNumber(($pagina - 1) * $porPagina + 1) ?>–<?= stockNumber(min($pagina * $porPagina, count($dadosTabela))) ?> de <?= stockNumber(count($dadosTabela)) ?></span>
                <form class="st-page-size" action="product_stock.php#tabela-estoque" method="get">
                    <?php foreach ($filtros as $key => $val): if ($key === 'limite' || $val === '') continue; ?>
                        <input type="hidden" name="<?= stockH($key) ?>" value="<?= stockH($val) ?>">
                    <?php endforeach ?>
                    <label for="limite">Por página</label>
                    <select name="limite" id="limite" onchange="this.form.submit()">
                        <?php foreach ([10, 20, 50, 100] as $limite): ?><option value="<?= $limite ?>" <?= $porPagina === $limite ? 'selected' : '' ?>><?= $limite ?></option><?php endforeach ?>
                    </select>
                    <noscript><button type="submit" class="st-action">Aplicar</button></noscript>
                </form>
                <nav aria-label="Paginação">
                    <?php if ($pagina > 1): ?><a class="st-action" href="<?= stockH(stockUrl($filtros, ['pagina' => $pagina - 1])) ?>#tabela-estoque">Anterior</a><?php else: ?><button class="st-action" disabled>Anterior</button><?php endif ?>
                    <span class="st-note">Página <?= $pagina ?> de <?= $paginas ?></span>
                    <?php if ($pagina < $paginas): ?><a class="st-action" href="<?= stockH(stockUrl($filtros, ['pagina' => $pagina + 1])) ?>#tabela-estoque">Próxima</a><?php else: ?><button class="st-action" disabled>Próxima</button><?php endif ?>
                </nav>
            </div>
        <?php else: ?>
            <div class="st-empty"><?= $rows === null || ($parado && $movimentos === null) ? 'Não foi possível consultar os dados.' : ($parado ? 'Nenhum item neste recorte de estoque parado.' : ($central ? 'Nenhuma divergência encontrada com os filtros atuais.' : ($view === 'reposicao' ? 'Nenhuma reposição sugerida com os filtros atuais.' : 'Nenhum produto encontrado com os filtros atuais.'))) ?></div>
        <?php endif ?>
    </section>
</div>
</main>
<script>
function toggleSidebar() {
    const aberto = document.getElementById('sidebar').classList.toggle('open');
    document.getElementById('overlay').classList.toggle('open', aberto);
    document.querySelector('.hamburger').setAttribute('aria-expanded', String(aberto));
}
document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && document.getElementById('sidebar').classList.contains('open')) toggleSidebar();
});
</script>
</body>
</html>
