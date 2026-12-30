<?php
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/../product/transferencia.php');
require_once(__DIR__ . '/../product/produto_funcoes.php');

// Painel somente de leitura: não altera o estoque e não executa migrações.
function dashH($valor): string {
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

function dashQuery(mysqli $db, string $sql, string $types, array $params, string $indicador, array &$erros): ?array {
    $stmt = null;
    try {
        $stmt = $db->prepare($sql);
        if (!$stmt) throw new RuntimeException('Não foi possível preparar a consulta.');
        if ($types !== '' && !$stmt->bind_param($types, ...$params)) {
            throw new RuntimeException('Não foi possível vincular os parâmetros.');
        }
        if (!$stmt->execute()) throw new RuntimeException('Não foi possível executar a consulta.');
        $resultado = $stmt->get_result();
        if (!$resultado) throw new RuntimeException('Resultado não disponível.');
        return $resultado->fetch_all(MYSQLI_ASSOC);
    } catch (Throwable $e) {
        $erros[$indicador] = true;
        error_log('Dashboard TIC [' . $indicador . ']: ' . $e->getMessage());
        return null;
    } finally {
        if ($stmt instanceof mysqli_stmt) $stmt->close();
    }
}

function dashMoney($valor): string {
    return $valor === null ? '—' : 'R$ ' . number_format((float) $valor, 2, ',', '.');
}

function dashNumber($valor): string {
    return $valor === null ? '—' : number_format((float) $valor, 0, ',', '.');
}

function dashWidth($valor, $maximo): string {
    if ($valor === null || $maximo <= 0) return '0';
    return number_format(max(0, min(100, 100 * (float) $valor / $maximo)), 2, '.', '');
}

function dashDate($data): string {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $data);
    return $d && $d->format('Y-m-d') === $data ? $d->format('d/m/Y') : '—';
}

// Período: mês de competência das entradas, saídas e manutenções.
// As informações de estoque são sempre da posição atual.
$tz = new DateTimeZone('America/Sao_Paulo');
$hoje = new DateTimeImmutable('now', $tz);
$mesAtual = $hoje->format('Y-m');
$mes = is_string($_GET['mes'] ?? null) ? trim($_GET['mes']) : $mesAtual;
// Aceita MM-AAAA na interface e mantém compatibilidade com URLs no formato AAAA-MM.
if (preg_match('/^(0[1-9]|1[0-2])-([0-9]{4})$/D', $mes, $partesMes)) {
    $mes = $partesMes[2] . '-' . $partesMes[1];
}
if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $mes) || $mes < '1900-01' || $mes > $mesAtual) {
    $mes = $mesAtual;
}
$inicio = new DateTimeImmutable($mes . '-01', $tz);
$fim = $inicio->modify('+1 month');
$inicioHistorico = $inicio->modify('-5 months');
$mesesPt = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
$rotuloMes = $mesesPt[(int) $inicio->format('n') - 1] . '/' . $inicio->format('Y');
$nome = $_SESSION['usuario_nome'] ?? 'Usuário';
$primeiroNome = explode(' ', trim($nome))[0];

$erros = [];
$empresas = dashQuery($mysqli, 'SELECT id, nome FROM empresas ORDER BY nome', '', [], 'empresas', $erros);
$empresa = filter_input(INPUT_GET, 'empresa', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$empresaNome = 'Todas as empresas';
if ($empresa > 0) {
    $empresaValida = false;
    foreach ($empresas ?? [] as $e) {
        if ((int) $e['id'] === $empresa) {
            $empresaNome = $e['nome'];
            $empresaValida = true;
            break;
        }
    }
    if (!$empresaValida) $empresa = 0;
}

// Todos os filtros usam parâmetros; os fragmentos SQL são fixos.
$tipoEmpresa = $empresa > 0 ? 'i' : '';
$paramEmpresa = $empresa > 0 ? [$empresa] : [];
$filtroEntrada = $empresa > 0 ? ' AND e.id_empresa = ?' : '';
$filtroSaida = $empresa > 0 ? ' AND s.id_empresa = ?' : '';
$filtroEstoque = $empresa > 0 ? ' WHERE id_empresa = ?' : '';
$histParams = array_merge([$inicioHistorico->format('Y-m-d'), $fim->format('Y-m-d')], $paramEmpresa);
$mesParams = array_merge([$inicio->format('Y-m-d'), $fim->format('Y-m-d')], $paramEmpresa);

// O valor original da compra é valor_total, não saldo do lote x preço.
// Mantém a regra de exclusão das transferências adotada nos relatórios atuais.
$compras = dashQuery($mysqli, "
    SELECT DATE_FORMAT(e.data_entrada, '%Y-%m') AS mes,
           COALESCE(SUM(e.valor_total), 0) AS valor, COUNT(*) AS registros,
           SUM(CASE WHEN e.valor_total IS NULL THEN 1 ELSE 0 END) AS sem_valor
    FROM entrada_produto e
    WHERE e.data_entrada >= ? AND e.data_entrada < ?
      AND NOT (COALESCE(e.observacao, '') REGEXP '^Transferência - saída #[0-9]+$')
      $filtroEntrada
    GROUP BY DATE_FORMAT(e.data_entrada, '%Y-%m')
    ORDER BY mes", 'ss' . $tipoEmpresa, $histParams, 'compras', $erros);

$saidas = dashQuery($mysqli, "
    SELECT DATE_FORMAT(s.data_saida, '%Y-%m') AS mes,
           COALESCE(SUM(s.quantidade * s.valor_unitario), 0) AS valor,
           COALESCE(SUM(CASE WHEN s.tipo_custo = 'MANUTENCAO' THEN s.quantidade * s.valor_unitario ELSE 0 END), 0) AS manutencao,
           COALESCE(SUM(CASE WHEN s.tipo_custo = 'INVESTIMENTO' THEN s.quantidade * s.valor_unitario ELSE 0 END), 0) AS investimento,
           COUNT(*) AS registros, SUM(CASE WHEN s.valor_unitario IS NULL THEN 1 ELSE 0 END) AS sem_valor
    FROM saida_produto s
    WHERE s.data_saida >= ? AND s.data_saida < ?
      AND NOT (" . SQL_SAIDA_TRANSFERENCIA . ")
      $filtroSaida
    GROUP BY DATE_FORMAT(s.data_saida, '%Y-%m')
    ORDER BY mes", 'ss' . $tipoEmpresa, $histParams, 'saidas', $erros);

$comprasMes = $compras === null ? null : array_column($compras, null, 'mes');
$saidasMes = $saidas === null ? null : array_column($saidas, null, 'mes');
$compraAtual = $comprasMes === null ? null : ($comprasMes[$mes] ?? ['valor' => 0, 'registros' => 0, 'sem_valor' => 0]);
$saidaAtual = $saidasMes === null ? null : ($saidasMes[$mes] ?? ['valor' => 0, 'manutencao' => 0, 'investimento' => 0, 'registros' => 0, 'sem_valor' => 0]);

$historico = [];
$maiorHistorico = 0;
for ($i = 0; $i < 6; $i++) {
    $d = $inicioHistorico->modify("+$i months");
    $chave = $d->format('Y-m');
    $valorCompra = $comprasMes === null ? null : ($comprasMes[$chave]['valor'] ?? 0);
    $valorSaida = $saidasMes === null ? null : ($saidasMes[$chave]['valor'] ?? 0);
    $maiorHistorico = max($maiorHistorico, (float) ($valorCompra ?? 0), (float) ($valorSaida ?? 0));
    $historico[] = ['mes' => $mesesPt[(int) $d->format('n') - 1] . '/' . $d->format('y'), 'compras' => $valorCompra, 'saidas' => $valorSaida];
}

// Valor dos lotes remanescentes: estimativa sem frete; não confundir com valor contábil.
// Compara estoque e lotes por empresa/produto, inclusive quando só um lado existe.
$posicao = dashQuery($mysqli, "
    SELECT COALESCE(SUM(pares.estoque_qtd), 0) AS itens,
           COALESCE(SUM(pares.valor_lote), 0) AS valor_lotes,
           COALESCE(SUM(pares.lote_sem_preco), 0) AS unidades_sem_preco,
           COALESCE(SUM(CASE WHEN pares.estoque_qtd <> pares.lote_qtd THEN 1 ELSE 0 END), 0) AS divergencias
    FROM (
        SELECT id_empresa, id_produto, SUM(qtd_estoque) AS estoque_qtd,
               SUM(qtd_lote) AS lote_qtd, SUM(valor) AS valor_lote,
               SUM(sem_preco) AS lote_sem_preco
        FROM (
            SELECT id_empresa, id_produto, COALESCE(quantidade, 0) AS qtd_estoque,
                   0 AS qtd_lote, 0 AS valor, 0 AS sem_preco
            FROM estoque $filtroEstoque
            UNION ALL
            SELECT id_empresa, id_produto, 0, COALESCE(quantidade, 0),
                   CASE WHEN quantidade > 0 AND valor_unitario >= 0 THEN quantidade * valor_unitario ELSE 0 END,
                   CASE WHEN quantidade > 0 AND (valor_unitario IS NULL OR valor_unitario < 0) THEN quantidade ELSE 0 END
            FROM entrada_produto $filtroEstoque
        ) AS saldos
        GROUP BY id_empresa, id_produto
    ) AS pares", $tipoEmpresa . $tipoEmpresa, array_merge($paramEmpresa, $paramEmpresa), 'posicao_estoque', $erros);
$estoque = $posicao[0] ?? null;

// Apenas produtos ativos e combinações empresa/produto já cadastradas no estoque.
$alertas = dashQuery($mysqli, "
    SELECT COALESCE(SUM(CASE WHEN x.quantidade < COALESCE(p.estoque_minimo, " . ESTOQUE_MINIMO_PADRAO . ") THEN 1 ELSE 0 END), 0) AS baixo,
           COALESCE(SUM(CASE WHEN x.quantidade <= 0 THEN 1 ELSE 0 END), 0) AS zerado
    FROM (
        SELECT id_empresa, id_produto, SUM(COALESCE(quantidade, 0)) AS quantidade
        FROM estoque $filtroEstoque GROUP BY id_empresa, id_produto
    ) x JOIN produtos p ON p.id = x.id_produto WHERE p.ativo = 1",
    $tipoEmpresa, $paramEmpresa, 'alertas_estoque', $erros);
$alerta = $alertas[0] ?? null;

$aparelhos = dashQuery($mysqli, "
    SELECT COUNT(*) AS total
    FROM produto_aparelhos a JOIN entrada_produto e ON e.id_entrada = a.id_lote
    WHERE a.situacao = 'ESTOQUE' $filtroEntrada",
    $tipoEmpresa, $paramEmpresa, 'aparelhos', $erros);

// A tabela de manutenção atual não tem vínculo com empresa.
// Não ratear nem somar automaticamente este valor ao custo das saídas.
$manutencoes = dashQuery($mysqli, "
    SELECT COUNT(*) AS registros, COALESCE(SUM(valor), 0) AS valor
    FROM manutencao_celular WHERE data_servico >= ? AND data_servico < ?",
    'ss', [$inicio->format('Y-m-d'), $fim->format('Y-m-d')], 'manutencoes', $erros);
$manutencao = $manutencoes[0] ?? null;

$setores = dashQuery($mysqli, "
    SELECT COALESCE(setr.nome, 'Sem setor') AS nome,
           COALESCE(SUM(s.quantidade * s.valor_unitario), 0) AS valor
    FROM saida_produto s LEFT JOIN setores setr ON setr.id = s.id_setor
    WHERE s.data_saida >= ? AND s.data_saida < ?
      AND NOT (" . SQL_SAIDA_TRANSFERENCIA . ") $filtroSaida
    GROUP BY s.id_setor, setr.nome
    ORDER BY valor DESC, nome ASC LIMIT 6",
    'ss' . $tipoEmpresa, $mesParams, 'setores', $erros);
$maiorSetor = 0;
foreach ($setores ?? [] as $setor) $maiorSetor = max($maiorSetor, (float) $setor['valor']);

$ultimasSaidas = dashQuery($mysqli, "
    SELECT s.data_saida, s.numero_ticket, s.quantidade, s.valor_unitario,
           p.nome AS produto, emp.nome AS empresa, setr.nome AS setor
    FROM saida_produto s LEFT JOIN produtos p ON p.id = s.id_produto
    LEFT JOIN empresas emp ON emp.id = s.id_empresa
    LEFT JOIN setores setr ON setr.id = s.id_setor
    WHERE s.data_saida >= ? AND s.data_saida < ?
      AND NOT (" . SQL_SAIDA_TRANSFERENCIA . ") $filtroSaida
    ORDER BY s.data_saida DESC, s.id_saida DESC LIMIT 6",
    'ss' . $tipoEmpresa, $mesParams, 'ultimas_saidas', $erros);

$datasRelatorio = ['data_inicio' => $inicio->format('Y-m-d'), 'data_fim' => $fim->modify('-1 day')->format('Y-m-d')];
$linkEntradas = '../product/product_rel_entry.php?' . http_build_query($datasRelatorio);
$linkSaidas = '../product/product_rel_departure.php?' . http_build_query($datasRelatorio + ($empresa > 0 ? ['empresa' => $empresaNome] : []));
$linkManutencao = '../smartphone_maintenance/maintenance_menu.php?' . http_build_query($datasRelatorio);

$cardsMes = [
    ['name' => 'Compras do mês', 'value' => dashMoney($compraAtual['valor'] ?? null), 'note' => $compraAtual === null ? 'Dados indisponíveis' : dashNumber($compraAtual['registros']) . ' entrada(s) de compra • inclui frete', 'icon' => 'fa-cart-shopping', 'color' => 'blue', 'link' => $linkEntradas],
    ['name' => 'Custo das saídas', 'value' => dashMoney($saidaAtual['valor'] ?? null), 'note' => $saidaAtual === null ? 'Dados indisponíveis' : dashNumber($saidaAtual['registros']) . ' registro(s) de saída • sem transferências internas*', 'icon' => 'fa-arrow-up-right-from-square', 'color' => 'green', 'link' => $linkSaidas],
    ['name' => 'Manutenções / smartphones', 'value' => dashMoney($manutencao['valor'] ?? null), 'note' => $manutencao === null ? 'Dados indisponíveis' : dashNumber($manutencao['registros']) . ' serviço(s) • valor global, sem filtro de empresa', 'icon' => 'fa-screwdriver-wrench', 'color' => 'amber', 'link' => $linkManutencao],
];
$cardsEstoque = [
    ['name' => 'Valor dos lotes em estoque', 'value' => dashMoney($estoque['valor_lotes'] ?? null), 'note' => $estoque === null ? 'Dados indisponíveis' : 'Estimativa dos lotes com preço, sem frete', 'icon' => 'fa-coins', 'color' => 'blue', 'link' => '../product/product_stock.php'],
    ['name' => 'Unidades em estoque', 'value' => dashNumber($estoque['itens'] ?? null), 'note' => 'Saldo atual de todos os produtos', 'icon' => 'fa-boxes-stacked', 'color' => 'green', 'link' => '../product/product_stock.php'],
    ['name' => 'Abaixo do estoque mínimo', 'value' => dashNumber($alerta['baixo'] ?? null), 'note' => $alerta === null ? 'Dados indisponíveis' : dashNumber($alerta['zerado']) . ' combinação(ões) produto/empresa zerada(s)', 'icon' => 'fa-triangle-exclamation', 'color' => 'amber', 'link' => '../product/product_stock.php'],
    ['name' => 'Aparelhos em estoque', 'value' => dashNumber($aparelhos[0]['total'] ?? null), 'note' => 'Identificados por IMEI ou nº de série', 'icon' => 'fa-mobile-screen-button', 'color' => 'blue', 'link' => '../product/product_devices.php?situacao=ESTOQUE'],
];

$atalhos = [
    ['Produtos', 'fa-box', '../product/product_menu.php'],
    ['Estoque', 'fa-boxes-stacked', '../product/product_stock.php'],
    ['Nova entrada', 'fa-arrow-down', '../product/product_entry.php'],
    ['Nova saída', 'fa-arrow-up', '../product/product_departure.php'],
    ['Aparelhos / IMEI', 'fa-mobile-screen-button', '../product/product_devices.php'],
    ['Manutenções', 'fa-screwdriver-wrench', '../smartphone_maintenance/maintenance_menu.php'],
    ['Fornecedores', 'fa-truck', '../settings/supplier_menu.php'],
    ['Empresas', 'fa-building', '../settings/enterprise_menu.php'],
    ['Configurações', 'fa-gear', '../settings/state_menu.php'],
];
if (($_SESSION['nivel_acesso'] ?? '') === 'SUPERADMIN') {
    $atalhos[] = ['Usuários', 'fa-users', '../settings/user_menu.php'];
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard — Centro de Custos TIC</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
    <style>
        .main { min-width:0; }
        .dash { min-width:0; padding:34px 38px 48px; max-width:1800px; width:100%; }
        .dash-head { display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:20px; margin-bottom:26px; }
        .dash h1 { font-size:clamp(25px,3vw,33px); line-height:1.2; letter-spacing:-.04em; font-weight:650; }
        .dash-sub { color:var(--ink-3); font-size:13px; margin-top:5px; }
        .dash-filter { display:flex; align-items:flex-end; gap:9px; flex-wrap:wrap; }
        .dash-filter label { display:block; font-size:11px; font-weight:600; color:var(--ink-2); margin-bottom:4px; }
        .dash-filter input,.dash-filter select { height:39px; background:#fff; color:var(--ink); border:1px solid var(--border-strong); border-radius:8px; padding:7px 10px; font:inherit; font-size:13px; max-width:235px; }
        .dash-filter button { height:39px; border:1px solid var(--accent); border-radius:8px; padding:0 13px; background:var(--accent); color:#fff; font:inherit; font-size:13px; font-weight:600; cursor:pointer; }
        .dash-filter button:hover { background:var(--accent-h); }
        .dash-reset { font-size:12px; color:var(--accent); padding:8px 0; }
        .dash-section { margin-top:27px; }
        .dash-section-head { display:flex; align-items:baseline; justify-content:space-between; gap:7px; flex-wrap:wrap; margin-bottom:12px; }
        .dash-section h2 { font-size:17px; font-weight:650; letter-spacing:-.025em; }
        .dash-context { font-size:12px; color:var(--ink-3); }
        .dash-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; }
        .dash-grid-stock { grid-template-columns:repeat(4,minmax(0,1fr)); }
        .dash-kpi,.dash-panel { background:#fff; border:1px solid var(--border); border-radius:var(--radius-lg); box-shadow:0 2px 8px rgba(15,14,13,.025); min-width:0; }
        .dash-kpi { padding:16px 17px; display:flex; flex-direction:column; gap:7px; transition:border-color .15s,box-shadow .15s; }
        .dash-kpi:hover { border-color:var(--accent-border); box-shadow:var(--shadow-sm); }
        .dash-kpi-top { display:flex; align-items:center; justify-content:space-between; gap:8px; min-height:32px; }
        .dash-kpi-label { font-size:12px; color:var(--ink-2); font-weight:600; }
        .dash-icon { display:grid; place-items:center; width:33px; height:33px; flex:0 0 33px; border-radius:9px; font-size:14px; color:var(--accent); background:var(--accent-soft); }
        .dash-icon.green { background:var(--success-bg); color:var(--success); }
        .dash-icon.amber { background:var(--warning-bg); color:var(--warning); }
        .dash-value { font-family:var(--font-mono); font-size:clamp(19px,1.8vw,27px); letter-spacing:-.055em; line-height:1.2; font-weight:500; overflow-wrap:anywhere; }
        .dash-note { font-size:11px; color:var(--ink-3); line-height:1.45; }
        .dash-note a,.dash-link { color:var(--accent); font-size:12px; font-weight:600; }
        .dash-kpi-link { margin-top:auto; align-self:flex-start; color:var(--accent); font-size:11px; font-weight:600; }
        .dash-columns { display:grid; grid-template-columns:minmax(0,1.5fr) minmax(0,1fr); gap:14px; margin-top:20px; }
        .dash-panel { padding:19px; }
        .dash-panel h2 { font-size:16px; font-weight:650; letter-spacing:-.02em; }
        .dash-panel-head { display:flex; align-items:baseline; justify-content:space-between; gap:10px; flex-wrap:wrap; margin-bottom:12px; }
        .dash-legend { display:flex; gap:14px; font-size:11px; color:var(--ink-3); flex-wrap:wrap; margin:10px 0; }
        .dash-legend span { display:inline-flex; align-items:center; gap:5px; }
        .dash-dot { height:9px; width:9px; border-radius:3px; display:inline-block; background:var(--accent); }
        .dash-dot.out { background:#19805a; }
        .dash-history-row { display:grid; grid-template-columns:45px minmax(0,1fr); align-items:center; gap:9px; padding:7px 0; border-top:1px solid var(--border-subtle); }
        .dash-month { font-family:var(--font-mono); font-size:11px; color:var(--ink-3); }
        .dash-bars { display:grid; gap:4px; }
        .dash-barline { display:grid; grid-template-columns:minmax(0,1fr) minmax(75px,auto); align-items:center; gap:7px; }
        .dash-track { height:9px; border-radius:4px; background:var(--paper-2); overflow:hidden; }
        .dash-fill { height:100%; background:var(--accent); border-radius:4px; }
        .dash-fill.out { background:#19805a; }
        .dash-barvalue { font-family:var(--font-mono); font-size:10.5px; text-align:right; white-space:nowrap; }
        .dash-breakdown { display:grid; gap:9px; padding-top:4px; }
        .dash-break-row { display:flex; align-items:center; justify-content:space-between; gap:8px; padding:8px 0; border-bottom:1px solid var(--border-subtle); font-size:12px; }
        .dash-break-row strong { font:500 13px var(--font-mono); white-space:nowrap; }
        .dash-break-row span { color:var(--ink-2); }
        .dash-sector { display:grid; gap:11px; margin-top:8px; }
        .dash-sector-row { display:grid; gap:5px; }
        .dash-sector-label { display:flex; align-items:baseline; justify-content:space-between; gap:12px; font-size:12px; }
        .dash-sector-label strong { font:500 12px var(--font-mono); white-space:nowrap; }
        .dash-sector .dash-track { height:6px; }
        .dash-alert { background:var(--warning-bg); border:1px solid var(--warning-border); color:var(--warning); padding:10px 13px; border-radius:9px; font-size:12px; display:flex; gap:9px; align-items:flex-start; margin-top:12px; }
        .dash-alert i { margin-top:3px; }
        .dash-table-wrap { width:100%; overflow-x:auto; }
        .dash-table { width:100%; border-collapse:collapse; text-align:left; white-space:nowrap; font-size:12px; }
        .dash-table th { padding:10px 8px; color:var(--ink-3); font-weight:600; border-bottom:1px solid var(--border); }
        .dash-table td { padding:11px 8px; border-bottom:1px solid var(--border-subtle); }
        .dash-table tr:last-child td { border-bottom:0; }
        .dash-table .numeric { text-align:right; font-family:var(--font-mono); }
        .dash-empty { font-size:13px; text-align:center; padding:24px 8px; color:var(--ink-3); }
        .dash-shortcuts { display:grid; grid-template-columns:repeat(5,minmax(0,1fr)); gap:10px; }
        .dash-shortcut { display:flex; align-items:center; gap:9px; padding:13px; background:#fff; border:1px solid var(--border); border-radius:10px; font-size:12px; font-weight:550; min-width:0; }
        .dash-shortcut:hover { border-color:var(--accent-border); color:var(--accent); }
        .dash-shortcut i:first-child { color:var(--accent); width:16px; text-align:center; flex:none; }
        .dash-shortcut .fa-chevron-right { margin-left:auto; font-size:10px; color:var(--ink-4); }
        .dash-footnote { margin-top:10px; color:var(--ink-3); font-size:11px; }
        .dash :is(a,button,input,select):focus-visible { outline:2px solid var(--accent); outline-offset:3px; }
        .sidebar a[href="/centro_de_custos/dashboard/painel.php"] { color:#fff; background:rgba(255,255,255,.10); }
        .sidebar .sidebar-logo a[href="/centro_de_custos/dashboard/painel.php"] { background:transparent; }
        @media(max-width:1300px) { .dash-grid-stock { grid-template-columns:repeat(2,minmax(0,1fr)); } .dash-shortcuts { grid-template-columns:repeat(3,minmax(0,1fr)); } }
        @media(max-width:1050px) { .dash { padding:25px 22px 40px; } .dash-columns { grid-template-columns:1fr; } .dash-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
        @media(max-width:768px) { .dash { padding:72px 15px 32px; } .dash-head { align-items:flex-start; } .dash-filter { width:100%; } .dash-filter select { max-width:180px; } .dash-shortcuts { grid-template-columns:repeat(2,minmax(0,1fr)); } }
        @media(max-width:440px) { .dash-grid { grid-template-columns:1fr; } .dash-grid-stock { grid-template-columns:repeat(2,minmax(0,1fr)); } .dash-grid-stock .dash-kpi { padding:12px; } .dash-value { font-size:19px; } .dash-panel { padding:13px; } }
    </style>
</head>
<body>
<div class="mobile-bar">
    <button class="hamburger" type="button" aria-label="Abrir menu" aria-controls="sidebar" aria-expanded="false" onclick="toggleSidebar()"><i class="fas fa-bars" aria-hidden="true"></i></button>
    <span class="mobile-bar-title">Centro de Custos TIC</span><span></span>
</div>
<div class="overlay" id="overlay" onclick="toggleSidebar()"></div>
<?php include(__DIR__ . '/../sidebar.php'); ?>
<main class="main">
<div class="dash">
    <header class="dash-head">
        <div>
            <h1>Dashboard de custos</h1>
            <p class="dash-sub">Olá, <?= dashH($primeiroNome) ?>. Acompanhe compras, saídas e estoque da TIC.</p>
        </div>
        <form class="dash-filter" method="get" action="painel.php">
            <div>
                <label for="empresa">Empresa</label>
                <select id="empresa" name="empresa" <?= $empresas === null ? 'disabled' : '' ?>>
                    <option value="0">Todas as empresas</option>
                    <?php foreach ($empresas ?? [] as $e): ?>
                        <option value="<?= (int) $e['id'] ?>" <?= (int) $e['id'] === $empresa ? 'selected' : '' ?>><?= dashH($e['nome']) ?></option>
                    <?php endforeach ?>
                </select>
            </div>
            <div>
                <label for="mes">Competência</label>
                <input type="text" id="mes" name="mes" value="<?= dashH($inicio->format('m-Y')) ?>" placeholder="MM-AAAA" inputmode="numeric" maxlength="7" pattern="(0[1-9]|1[0-2])-[0-9]{4}" title="Informe a competência no formato MM-AAAA (ex.: 12-2026)" autocomplete="off" required>
            </div>
            <button type="submit"><i class="fas fa-filter" aria-hidden="true"></i> Filtrar</button>
            <?php if ($empresa || $mes !== $mesAtual): ?><a class="dash-reset" href="painel.php">Limpar</a><?php endif ?>
        </form>
    </header>

    <?php if ($erros): ?>
        <div class="dash-alert" role="status"><i class="fas fa-circle-info" aria-hidden="true"></i><span>Alguns indicadores não puderam ser carregados. O painel continua disponível; os dados indisponíveis são sinalizados com —. Consulte os logs do servidor.</span></div>
    <?php endif ?>

    <section class="dash-section" aria-labelledby="mensal-titulo">
        <div class="dash-section-head">
            <h2 id="mensal-titulo">Movimentação do mês</h2>
            <span class="dash-context"><?= dashH($empresaNome) ?> · <?= dashH($rotuloMes) ?></span>
        </div>
        <div class="dash-grid">
            <?php foreach ($cardsMes as $card): ?>
            <article class="dash-kpi">
                <div class="dash-kpi-top"><div class="dash-kpi-label"><?= dashH($card['name']) ?></div><div class="dash-icon <?= dashH($card['color']) ?>"><i class="fas <?= dashH($card['icon']) ?>" aria-hidden="true"></i></div></div>
                <div class="dash-value"><?= dashH($card['value']) ?></div>
                <p class="dash-note"><?= dashH($card['note']) ?></p>
                <a class="dash-kpi-link" href="<?= dashH($card['link']) ?>"><?= $empresa > 0 && $card['link'] === $linkEntradas ? 'Relatório geral de entradas' : 'Ver relatório' ?> <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
            </article>
            <?php endforeach ?>
        </div>
        <p class="dash-footnote">* Transferências com lote gerado no destino não compõem os custos; transferências antigas seguem o critério dos relatórios. Compras, saídas e manutenções são indicadores distintos, não parcelas de um total.</p>
        <?php if (!empty($compraAtual['sem_valor']) || !empty($saidaAtual['sem_valor'])): ?>
            <div class="dash-alert"><i class="fas fa-circle-info" aria-hidden="true"></i><span>Há entradas ou saídas sem valor informado no período. Os totais consideram somente valores disponíveis.</span></div>
        <?php endif ?>
    </section>

    <section class="dash-section" aria-labelledby="estoque-titulo">
        <div class="dash-section-head">
            <h2 id="estoque-titulo">Posição atual do estoque</h2>
            <span class="dash-context"><?= dashH($empresaNome) ?> · <?= $hoje->format('d/m/Y') ?> · não depende da competência</span>
        </div>
        <div class="dash-grid dash-grid-stock">
            <?php foreach ($cardsEstoque as $card): ?>
            <article class="dash-kpi">
                <div class="dash-kpi-top"><div class="dash-kpi-label"><?= dashH($card['name']) ?></div><div class="dash-icon <?= dashH($card['color']) ?>"><i class="fas <?= dashH($card['icon']) ?>" aria-hidden="true"></i></div></div>
                <div class="dash-value"><?= dashH($card['value']) ?></div>
                <p class="dash-note"><?= dashH($card['note']) ?></p>
                <a class="dash-kpi-link" href="<?= dashH($card['link']) ?>">Consultar <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
            </article>
            <?php endforeach ?>
        </div>
        <?php if ($estoque && ((int) $estoque['divergencias'] > 0 || (int) $estoque['unidades_sem_preco'] > 0)): ?>
            <div class="dash-alert"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i><span>A estimativa pode estar incompleta: <?= dashNumber($estoque['divergencias']) ?> combinação(ões) produto/empresa com saldo divergente dos lotes e <?= dashNumber($estoque['unidades_sem_preco']) ?> unidade(s) em lotes sem preço válido. Confira antes de usar o valor para decisões financeiras.</span></div>
        <?php endif ?>
    </section>

    <div class="dash-columns">
        <section class="dash-panel" aria-labelledby="historico-titulo">
            <div class="dash-panel-head">
                <h2 id="historico-titulo">Evolução dos custos</h2>
                <span class="dash-context">Últimos 6 meses até <?= dashH($rotuloMes) ?></span>
            </div>
            <div class="dash-legend"><span><i class="dash-dot" aria-hidden="true"></i> Compras</span><span><i class="dash-dot out" aria-hidden="true"></i> Saídas</span></div>
            <?php foreach ($historico as $linha): ?>
                <div class="dash-history-row">
                    <span class="dash-month"><?= dashH($linha['mes']) ?></span>
                    <div class="dash-bars">
                        <?php foreach (['compras' => 'Compras', 'saidas' => 'Saídas'] as $chave => $rotulo): ?>
                        <div class="dash-barline" aria-label="<?= dashH($rotulo . ': ' . dashMoney($linha[$chave])) ?>">
                            <div class="dash-track" aria-hidden="true"><div class="dash-fill <?= $chave === 'saidas' ? 'out' : '' ?>" style="width:<?= dashWidth($linha[$chave], $maiorHistorico) ?>%"></div></div>
                            <span class="dash-barvalue"><?= dashH(dashMoney($linha[$chave])) ?></span>
                        </div>
                        <?php endforeach ?>
                    </div>
                </div>
            <?php endforeach ?>
        </section>
        <section class="dash-panel" aria-labelledby="tipo-titulo">
            <div class="dash-panel-head">
                <h2 id="tipo-titulo">Saídas por tipo de custo</h2>
                <span class="dash-context"><?= dashH($rotuloMes) ?></span>
            </div>
            <div class="dash-breakdown">
                <div class="dash-break-row"><span>Manutenção</span><strong><?= dashH(dashMoney($saidaAtual['manutencao'] ?? null)) ?></strong></div>
                <div class="dash-break-row"><span>Investimento</span><strong><?= dashH(dashMoney($saidaAtual['investimento'] ?? null)) ?></strong></div>
                <div class="dash-break-row"><span>Outros / sem classificação</span><strong><?= dashH(dashMoney($saidaAtual === null ? null : (float) $saidaAtual['valor'] - (float) $saidaAtual['manutencao'] - (float) $saidaAtual['investimento'])) ?></strong></div>
                <div class="dash-break-row"><span>Total de saídas</span><strong><?= dashH(dashMoney($saidaAtual['valor'] ?? null)) ?></strong></div>
            </div>
            <p class="dash-footnote">Classificação operacional já utilizada pelo sistema. Não equivale à classificação contábil definitiva.</p>
        </section>
    </div>

    <div class="dash-columns">
        <section class="dash-panel" aria-labelledby="recentes-titulo">
            <div class="dash-panel-head"><h2 id="recentes-titulo">Últimas saídas do mês</h2><a class="dash-link" href="<?= dashH($linkSaidas) ?>">Ver relatório</a></div>
            <?php if ($ultimasSaidas): ?>
                <div class="dash-table-wrap">
                    <table class="dash-table">
                        <thead><tr><th scope="col">Data</th><th scope="col">Produto</th><th scope="col">Empresa / setor</th><th scope="col">Ticket</th><th scope="col" class="numeric">Valor</th></tr></thead>
                        <tbody>
                        <?php foreach ($ultimasSaidas as $s): ?>
                            <tr>
                                <td><?= dashH(dashDate($s['data_saida'])) ?></td>
                                <td><?= dashH($s['produto'] ?? '—') ?><br><span class="dash-note"><?= dashNumber($s['quantidade']) ?> un.</span></td>
                                <td><?= dashH($s['empresa'] ?? '—') ?><br><span class="dash-note"><?= dashH($s['setor'] ?? '—') ?></span></td>
                                <td><?= dashH($s['numero_ticket'] ?: '—') ?></td>
                                <td class="numeric"><?= dashH(dashMoney($s['valor_unitario'] === null ? null : (float) $s['quantidade'] * (float) $s['valor_unitario'])) ?></td>
                            </tr>
                        <?php endforeach ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="dash-empty"><?= $ultimasSaidas === null ? 'Não foi possível carregar as saídas.' : 'Nenhuma saída no período selecionado.' ?></div>
            <?php endif ?>
        </section>
        <section class="dash-panel" aria-labelledby="setores-titulo">
            <div class="dash-panel-head"><h2 id="setores-titulo">Custos de saídas por setor</h2><span class="dash-context">6 maiores</span></div>
            <?php if ($setores): ?>
                <div class="dash-sector">
                    <?php foreach ($setores as $s): ?>
                        <div class="dash-sector-row">
                            <div class="dash-sector-label"><span><?= dashH($s['nome']) ?></span><strong><?= dashH(dashMoney($s['valor'])) ?></strong></div>
                            <div class="dash-track" aria-hidden="true"><div class="dash-fill" style="width:<?= dashWidth($s['valor'], $maiorSetor) ?>%"></div></div>
                        </div>
                    <?php endforeach ?>
                </div>
            <?php else: ?>
                <div class="dash-empty"><?= $setores === null ? 'Não foi possível carregar os setores.' : 'Sem saídas no período selecionado.' ?></div>
            <?php endif ?>
        </section>
    </div>

    <section class="dash-section" aria-labelledby="atalhos-titulo">
        <div class="dash-section-head"><h2 id="atalhos-titulo">Acesso rápido</h2></div>
        <div class="dash-shortcuts">
            <?php foreach ($atalhos as [$titulo, $icone, $href]): ?>
                <a class="dash-shortcut" href="<?= dashH($href) ?>"><i class="fas <?= dashH($icone) ?>" aria-hidden="true"></i><span><?= dashH($titulo) ?></span><i class="fas fa-chevron-right" aria-hidden="true"></i></a>
            <?php endforeach ?>
        </div>
    </section>
</div>
</main>
<script>
const campoCompetencia = document.getElementById('mes');
campoCompetencia.addEventListener('input', () => {
    const digitos = campoCompetencia.value.replace(/\D/g, '').slice(0, 6);
    const formatado = digitos.length > 2 ? digitos.slice(0, 2) + '-' + digitos.slice(2) : digitos;
    if (campoCompetencia.value !== formatado) campoCompetencia.value = formatado;
});
function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    const aberto = sidebar.classList.toggle('open');
    document.getElementById('overlay').classList.toggle('open', aberto);
    document.querySelector('.hamburger').setAttribute('aria-expanded', String(aberto));
}
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && document.getElementById('sidebar').classList.contains('open')) toggleSidebar();
});
</script>
</body>
</html>
