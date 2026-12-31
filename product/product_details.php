<?php
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/catalog_rules.php');
require_once(__DIR__ . '/catalog_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
garantirEstruturaProdutos($mysqli);
$admin=catalogAdmin();
$ready=catalogPrepare($mysqli,$admin);
$id=(int)filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$p=$id?catalogProduct($mysqli,$id,$ready):null;
if (!$p) {http_response_code(404);die('Produto não encontrado.');}
$estoques=catalogQuery($mysqli,"SELECT x.id_empresa,e.nome AS empresa,e.id AS empresa_valida,SUM(x.saldo) saldo,SUM(x.lote) lotes,SUM(x.registro) registros
    FROM (
        SELECT id_empresa,COALESCE(quantidade,0) saldo,0 lote,1 registro FROM estoque WHERE id_produto=?
        UNION ALL
        SELECT id_empresa,0,COALESCE(quantidade,0),0 FROM entrada_produto WHERE id_produto=? AND COALESCE(quantidade,0)<>0
    ) x LEFT JOIN empresas e ON e.id=x.id_empresa
    GROUP BY x.id_empresa,e.nome,e.id ORDER BY e.nome,x.id_empresa",'ii',[$id,$id]);
$entradas=catalogQuery($mysqli,"SELECT l.id_entrada,l.data_entrada,l.quantidade,l.valor_unitario,l.observacao,l.nf,e.nome empresa,f.nome fornecedor
    FROM entrada_produto l LEFT JOIN empresas e ON e.id=l.id_empresa LEFT JOIN fornecedores f ON f.id=l.id_fornecedor
    WHERE l.id_produto=? ORDER BY l.data_entrada DESC,l.id_entrada DESC LIMIT 20",'i',[$id]);
$ultimaCompra=catalogQuery($mysqli,"SELECT l.data_entrada,l.valor_unitario,f.nome fornecedor
    FROM entrada_produto l LEFT JOIN fornecedores f ON f.id=l.id_fornecedor
    WHERE l.id_produto=? AND l.data_entrada>='1000-01-01' AND l.valor_unitario IS NOT NULL AND l.valor_unitario>=0
    AND COALESCE(l.observacao,'') NOT REGEXP '^Transferência - saída #[0-9]+$'
    ORDER BY l.data_entrada DESC,l.id_entrada DESC LIMIT 1",'i',[$id])[0]??null;
$saidas=catalogQuery($mysqli,"SELECT s.id_saida,s.data_saida,s.quantidade,s.numero_ticket,s.valor_unitario,
    e.nome empresa,origem.nome origem,st.nome setor
    FROM saida_produto s LEFT JOIN empresas e ON e.id=s.id_empresa LEFT JOIN entrada_produto l ON l.id_entrada=s.id_lote
    LEFT JOIN empresas origem ON origem.id=l.id_empresa LEFT JOIN setores st ON st.id=s.id_setor
    WHERE s.id_produto=? ORDER BY s.data_saida DESC,s.id_saida DESC LIMIT 20",'i',[$id]);
$ap=catalogQuery($mysqli,"SELECT COUNT(*) total,COALESCE(SUM(situacao='ESTOQUE'),0) saldo FROM produto_aparelhos WHERE id_produto=?",'i',[$id])[0];
$hist=[];$hTotal=0;$hPag=1;$hPaginas=1;
if ($admin && $ready) {
    $hTotal=(int)catalogQuery($mysqli,'SELECT COUNT(*) total FROM produto_catalogo_historico WHERE id_produto=?','i',[$id])[0]['total'];
    $hPaginas=max(1,(int)ceil($hTotal/15));$hPag=max(1,min($hPaginas,(int)catalogGet('hist_pagina','1')));
    $hist=catalogQuery($mysqli,'SELECT * FROM produto_catalogo_historico WHERE id_produto=? ORDER BY id DESC LIMIT 15 OFFSET ?','ii',[$id,($hPag-1)*15]);
}
function catalogHistoryValue(string $k,$v): string {
    if ($v===null) return $k==='estoque_minimo'?'Padrão do sistema':'—';
    if ($k==='ativo') return (int)$v===1?'Ativo':'Inativo';
    if ($k==='controla_serie') return (int)$v===1?'Sim':'Não';
    $s=(string)$v;
    if (mb_strlen($s)>1000) return mb_substr($s,0,1000).'… (texto resumido)';
    return $s===''?'—':$s;
}
$labels=['nome'=>'Nome','marca'=>'Marca','modelo'=>'Modelo','categoria'=>'Categoria','descricao'=>'Descrição','estoque_minimo'=>'Mínimo padrão','controla_serie'=>'Controle IMEI / série','codigo_barras'=>'Código de barras','ativo'=>'Situação'];
catalogHead('Ficha do produto');
?>
<header class="page-header"><?php catalogHeading(rotuloProduto($p),catalogCode($id).' · Ficha do produto'); ?><div class="cat-actions"><a href="product_menu.php" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Produtos</a><a href="product_edit.php?id=<?= $id ?>" class="btn btn-primary"><i class="fas fa-pen"></i> Editar</a><?php if ($admin): ?><a href="product_delete.php?id=<?= $id ?>" class="btn btn-secondary"><?= $p['ativo']?'Desativar':'Reativar' ?></a><?php endif ?></div></header>
<?php catalogFlash();if (!$ready) catalogMigrationNotice(); ?>
<div class="cat-metrics">
<div class="cat-metric"><div class="cat-metric-top">Unidades em estoque<i class="fas fa-boxes-stacked"></i></div><strong><?= catalogNum(array_sum(array_column($estoques,'saldo'))) ?></strong><span class="cat-muted">Saldos registrados em todas as empresas</span></div>
<div class="cat-metric"><div class="cat-metric-top">Último preço de compra<i class="fas fa-coins"></i></div><strong><?= catalogMoney($ultimaCompra['valor_unitario']??null) ?></strong><span class="cat-muted"><?= $ultimaCompra?h(catalogDate($ultimaCompra['data_entrada']).' · '.($ultimaCompra['fornecedor']??'Fornecedor não vinculado')):'Sem compra registrada' ?></span></div>
<div class="cat-metric"><div class="cat-metric-top">Mínimo padrão<i class="fas fa-box"></i></div><strong><?= catalogNum(max(0,(int)($p['estoque_minimo']??ESTOQUE_MINIMO_PADRAO))) ?></strong><span class="cat-muted">Pode ser personalizado por empresa</span></div>
<div class="cat-metric"><div class="cat-metric-top">IMEIs / séries em estoque<i class="fas fa-mobile-screen-button"></i></div><strong><?= catalogNum($ap['saldo']) ?></strong><span class="cat-muted"><?= catalogNum($ap['total']) ?> aparelho(s) registrado(s)</span><?php if ($ap['total']||$p['controla_serie']): ?><a class="cat-link" href="product_devices.php?produto=<?= $id ?>">Consultar aparelhos</a><?php endif ?></div>
</div>
<section class="card cat-section"><h2>Informações cadastrais <span class="cat-badge <?= $p['ativo']?'active':'' ?>"><?= $p['ativo']?'Ativo':'Inativo' ?></span></h2>
<div class="cat-info">
<?php foreach (['Código interno'=>catalogCode($id),'Categoria'=>$p['categoria']??'Sem categoria','Marca'=>$p['marca']?:'—','Modelo'=>$p['modelo']?:'—','Código de barras'=>$p['codigo_barras']??'—','Controle'=>$p['controla_serie']?'IMEI / série':'Quantidade'] as $label=>$value): ?><div><span class="cat-muted"><?= h($label) ?></span><strong><?= h($value) ?></strong></div><?php endforeach ?>
</div><p class="cat-muted">Descrição / especificações</p><p class="cat-pre"><?= h($p['descricao']?:'Nenhuma descrição cadastrada.') ?></p>
</section>
<section class="card cat-section"><h2>Estoque por empresa</h2><div class="table-wrap"><table class="data-table"><thead><tr><th>Empresa</th><th>Saldo registrado</th><th>Saldo dos lotes</th><th>Conferência</th><th>Detalhes</th></tr></thead><tbody>
<?php foreach ($estoques as $e): $div=(int)$e['registros']!==1||(int)$e['saldo']!==(int)$e['lotes']||(int)$e['saldo']<0||$e['empresa_valida']===null; ?><tr><td><?= h($e['empresa']??'Empresa não vinculada') ?></td><td><?= catalogNum($e['saldo']) ?></td><td><?= catalogNum($e['lotes']) ?></td><td><span class="cat-badge <?= $div?'warning':'active' ?>"><?= $div?'Conferir saldos':'Saldos iguais' ?></span></td><td><?php if ($e['empresa_valida']!==null): ?><a href="product_stock_details.php?empresa=<?= (int)$e['id_empresa'] ?>&amp;produto=<?= $id ?>" class="btn btn-sm btn-secondary">Lotes e mínimo</a><?php else: ?>—<?php endif ?></td></tr><?php endforeach ?>
<?php if (!$estoques): ?><tr><td colspan="5" class="table-empty">Nenhum registro de estoque.</td></tr><?php endif ?>
</tbody></table></div><p class="cat-muted">A verificação completa de lotes, preços e aparelhos fica na Gestão de estoque.</p></section>
<section class="card cat-section"><div class="cat-toolbar" style="padding:0 0 12px"><div><h2>Entradas e fornecedores recentes</h2><p class="cat-muted">Até 20 lotes, incluindo os já consumidos. Preço unitário sem frete.</p></div><div class="cat-actions"><a class="btn btn-secondary" href="../settings/supplier_prices.php?produto=<?= $id ?>"><i class="fas fa-scale-balanced"></i> Comparar preços</a><a class="btn btn-secondary" href="product_rel_entry.php">Relatório de entradas</a></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Data</th><th>Lote</th><th>Empresa</th><th>Fornecedor</th><th>Tipo</th><th>Saldo do lote</th><th>Preço unit.</th><th>NF</th></tr></thead><tbody>
<?php foreach ($entradas as $e): ?><tr><td><?= h(catalogDate($e['data_entrada'])) ?></td><td>#<?= (int)$e['id_entrada'] ?></td><td><?= h($e['empresa']??'—') ?></td><td><?= h($e['fornecedor']??'—') ?></td><td><?= preg_match('/^Transferência - saída #\d+$/u',(string)$e['observacao'])?'Transferência':'Entrada' ?></td><td><?= catalogNum($e['quantidade']) ?></td><td><?= h(catalogMoney($e['valor_unitario'])) ?></td><td><?php if ($e['nf']): ?><a class="cat-link" target="_blank" rel="noopener" href="../nota_fiscal.php?arquivo=<?= rawurlencode(basename(str_replace('\\','/',$e['nf']))) ?>">Consultar NF</a><?php else: ?>—<?php endif ?></td></tr><?php endforeach ?>
<?php if (!$entradas): ?><tr><td colspan="8" class="table-empty">Nenhuma entrada registrada.</td></tr><?php endif ?>
</tbody></table></div></section>
<section class="card cat-section"><div class="cat-toolbar" style="padding:0 0 12px"><div><h2>Saídas recentes</h2><p class="cat-muted">Até 20 registros, com origem do lote quando disponível.</p></div><a class="btn btn-secondary" href="product_rel_departure.php">Relatório de saídas</a></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Data</th><th>Origem do lote</th><th>Empresa da saída</th><th>Setor</th><th>Ticket</th><th>Quantidade</th><th>Valor unit.</th></tr></thead><tbody>
<?php foreach ($saidas as $s): ?><tr><td><?= h(catalogDate($s['data_saida'])) ?></td><td><?= h($s['origem']??'Sem vínculo') ?></td><td><?= h($s['empresa']??'—') ?></td><td><?= h($s['setor']??'—') ?></td><td><?= h($s['numero_ticket']?:'—') ?></td><td><?= h((float)$s['quantidade']===(float)(int)$s['quantidade']?catalogNum($s['quantidade']):number_format((float)$s['quantidade'],2,',','.')) ?></td><td><?= h(catalogMoney($s['valor_unitario'])) ?></td></tr><?php endforeach ?>
<?php if (!$saidas): ?><tr><td colspan="7" class="table-empty">Nenhuma saída registrada.</td></tr><?php endif ?>
</tbody></table></div></section>
<?php if ($admin): ?><section class="card cat-section" id="historico-cadastro"><h2>Histórico de alterações cadastrais</h2><p class="cat-muted">Registros gerados a partir desta atualização. As movimentações de estoque permanecem nos relatórios próprios.</p>
<?php if (!$hist): ?><p class="cat-muted" style="margin-top:14px"><?= $ready?'Nenhuma alteração cadastrada nesta versão.':'Histórico indisponível.' ?></p><?php endif ?>
<?php foreach ($hist as $r): $antes=json_decode($r['dados_antes']??'{}',true)?:[];$depois=json_decode($r['dados_depois']??'{}',true)?:[]; ?>
<details class="cat-history"><summary><?= h(['CRIADO'=>'Cadastro criado','EDITADO'=>'Cadastro editado','DESATIVADO'=>'Produto desativado','REATIVADO'=>'Produto reativado'][$r['evento']]??$r['evento']) ?> · <?= h($r['usuario_nome']) ?> · <?= h($r['data_alteracao']) ?></summary><dl>
<?php foreach ($labels as $k=>$label): if (array_key_exists($k,$antes)&&($antes[$k]??null)===($depois[$k]??null)) continue; if (!array_key_exists($k,$depois)) continue; ?>
<dt><?= h($label) ?></dt><dd><?php if ($antes): ?><span class="cat-muted">Antes: <?= h(catalogHistoryValue($k,$antes[$k]??null)) ?></span><br><?php endif ?>Depois: <?= h(catalogHistoryValue($k,$depois[$k])) ?></dd>
<?php endforeach ?></dl></details>
<?php endforeach ?>
<?php if ($hPaginas>1): ?><nav class="cat-actions" aria-label="Paginação do histórico"><?php if ($hPag>1): ?><a class="btn btn-sm btn-secondary" href="?id=<?= $id ?>&amp;hist_pagina=<?= $hPag-1 ?>#historico-cadastro">Anterior</a><?php endif ?><span class="cat-muted">Página <?= $hPag ?> de <?= $hPaginas ?></span><?php if ($hPag<$hPaginas): ?><a class="btn btn-sm btn-secondary" href="?id=<?= $id ?>&amp;hist_pagina=<?= $hPag+1 ?>#historico-cadastro">Próxima</a><?php endif ?></nav><?php endif ?>
</section><?php endif ?>
<?php catalogFoot(); ?>
