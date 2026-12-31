<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/supplier_rules.php');
require_once(__DIR__.'/supplier_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$ready=supplierPrepare($mysqli,catalogAdmin());$id=0;$row=null;$error=null;$stats=null;$purchases=[];$history=[];$empresas=[];$products=[];$page=1;$pages=1;$limit=25;$f=supplierFilter([]);
try{
    $id=ticQuantidade($_GET['id']??'',1);$row=supplierGet($mysqli,$id,$ready);
    if(!$row)throw new DomainException('Fornecedor não encontrado.');
    $f=supplierFilter($_GET);
    $empresas=catalogQuery($mysqli,'SELECT id,nome FROM empresas ORDER BY nome,id');$stats=supplierSummary($mysqli,$f,$id);
    $q=supplierPurchaseSpec($f,$id);$docs=entryReady($mysqli);
    $pages=max(1,(int)ceil($stats['linhas']/$limit));$page=min($pages,$f['pagina']);
    $purchases=catalogQuery($mysqli,'SELECT e.id_entrada,e.id_produto,e.data_entrada,e.quantidade,e.valor_unitario,e.frete,e.valor_total,e.nf,emp.nome empresa,p.nome produto,p.marca,di.id_documento,di.quantidade_original,doc.numero_nf,doc.serie_nf FROM entrada_produto e LEFT JOIN empresas emp ON emp.id=e.id_empresa LEFT JOIN produtos p ON p.id=e.id_produto'.entryJoin($docs).$q['where'].' ORDER BY e.data_entrada DESC,e.id_entrada DESC LIMIT ? OFFSET ?',$q['types'].'ii',array_merge($q['params'],[$limit,($page-1)*$limit]));
    $products=catalogQuery($mysqli,'SELECT e.id_produto,p.nome,p.marca,COUNT(*) linhas,MIN(CASE WHEN e.valor_unitario>0 THEN e.valor_unitario END) menor,MAX(CASE WHEN e.valor_unitario>0 THEN e.valor_unitario END) maior,COALESCE(SUM(e.valor_total),0) valor FROM entrada_produto e JOIN produtos p ON p.id=e.id_produto'.$q['where'].' GROUP BY e.id_produto,p.nome,p.marca ORDER BY valor DESC,e.id_produto LIMIT 15',$q['types'],$q['params']);
    if($ready)$history=catalogQuery($mysqli,'SELECT * FROM fornecedor_historico WHERE id_fornecedor=? ORDER BY id DESC LIMIT 50','i',[$id]);
}catch(Throwable $e){$error=$e instanceof DomainException?$e->getMessage():'Não foi possível carregar todos os dados. Consulte os logs.';if(!($e instanceof DomainException))error_log('Fornecedores TIC [detalhes]: '.$e->getMessage());}
supplierHead($row['nome']??'Fornecedor');
?>
<header class="page-header"><?php catalogHeading($row['nome']??'Fornecedor','Perfil do fornecedor e compras registradas.','fa-truck'); ?><div class="cat-actions"><a href="<?= h(supplierUrl('supplier_menu.php',$f,['pagina'=>1])) ?>" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Fornecedores</a><?php if($row&&$ready): ?><a class="btn btn-secondary" href="supplier_edit.php?id=<?= $id ?>"><i class="fas fa-pen"></i> Editar</a><?php if(catalogAdmin()): ?><a class="btn <?= (int)$row['ativo']===1?'btn-danger':'btn-primary' ?>" href="supplier_delete.php?id=<?= $id ?>"><?= (int)$row['ativo']===1?'Desativar':'Reativar' ?></a><?php endif;endif ?></div></header>
<?php catalogFlash();supplierNotice($ready);if($error): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif ?>
<?php if($row): ?>
<div class="cat-metrics">
<?php supplierMetric('Total registrado',$stats?catalogMoney($stats['valor']):'—','Compras no período · inclui frete','fa-coins');supplierMetric('Linhas de compra',$stats?catalogNum($stats['linhas']):'—','Registros de entrada, não quantidade de NFs','fa-file-invoice');supplierMetric('Produtos distintos',$stats?catalogNum($stats['produtos']):'—','Produtos comprados no período','fa-boxes-stacked');supplierMetric('Última compra',$stats?catalogDate($stats['ultima']):'—','Período e empresa selecionados','fa-calendar-days'); ?>
</div>
<section class="card cat-section"><div class="cat-actions"><h2 style="margin:0">Informações cadastrais</h2><?php supplierBadge($row['ativo']); ?></div>
<div class="cat-info"><?php foreach(['CNPJ'=>supplierCnpjDisplay($row['cnpj']),'Razão social'=>$row['razao_social'],'Contato'=>$row['contato'],'E-mail'=>$row['email'],'Telefone / WhatsApp'=>$row['telefone'],'Cidade / UF'=>implode(' / ',array_filter([$row['cidade'],$row['uf']]))] as $label=>$value): ?><div><span class="cat-muted"><?= h($label) ?></span><strong><?= h($value?:'—') ?></strong></div><?php endforeach ?></div>
<?php if($row['observacoes']): ?><p class="cat-pre"><?= h($row['observacoes']) ?></p><?php endif ?></section>
<form class="card supplier-filters" method="get"><input type="hidden" name="id" value="<?= $id ?>"><?php supplierPeriodFields($f,$empresas); ?><div class="cat-actions"><button class="btn btn-primary" type="submit"><i class="fas fa-filter"></i> Filtrar compras</button><a class="btn btn-secondary" href="supplier_details.php?id=<?= $id ?>">Limpar</a></div></form>
<?php if($stats&&(int)$stats['sem_valor']>0): ?><div class="alert alert-warning"><?= catalogNum($stats['sem_valor']) ?> linha(s) sem valor registrado; o total pode estar incompleto.</div><?php endif ?>
<section class="card cat-section"><div class="cat-toolbar" style="padding:0 0 12px"><div><h2>Histórico de compras e notas fiscais</h2><p class="cat-muted">Transferências internas excluídas. Quantidade original só quando registrada no documento; saldo atual do lote é independente.</p></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Data</th><th>Empresa</th><th>Produto / lote</th><th>Qtd. original</th><th>Saldo atual</th><th class="supplier-currency">Preço unit.</th><th class="supplier-currency">Frete</th><th class="supplier-currency">Valor registrado</th><th>NF / documento</th></tr></thead><tbody>
<?php if(!$purchases): ?><tr><td colspan="9" class="table-empty">Nenhuma compra encontrada.</td></tr><?php endif ?>
<?php foreach($purchases as $p): ?><tr><td><?= h(catalogDate($p['data_entrada'])) ?></td><td><?= h($p['empresa']??'—') ?></td><td><strong><?= h($p['produto']??'Produto não vinculado') ?></strong><div class="cat-muted"><?= h($p['marca']??'') ?> · Lote #<?= (int)$p['id_entrada'] ?></div></td><td><?= $p['quantidade_original']===null?'—':catalogNum($p['quantidade_original']) ?></td><td><?= $p['quantidade']===null?'—':catalogNum($p['quantidade']) ?></td><td class="supplier-currency"><?= h(catalogMoney($p['valor_unitario'])) ?></td><td class="supplier-currency"><?= h(catalogMoney($p['frete'])) ?></td><td class="supplier-currency"><?= h(catalogMoney($p['valor_total'])) ?></td><td><?php if($p['numero_nf']): ?><div>NF <?= h($p['numero_nf']) ?><?= $p['serie_nf']?' · série '.h($p['serie_nf']):'' ?></div><?php endif;supplierNf($p); ?></td></tr><?php endforeach ?>
</tbody></table></div><?php supplierPagination('supplier_details.php',$f,$page,$pages,['id'=>$id]); ?></section>
<section class="card cat-section"><div class="cat-toolbar" style="padding:0 0 12px"><div><h2>Produtos comprados</h2><p class="cat-muted">Até os 15 maiores valores; preços históricos positivos sem frete.</p></div><a class="btn btn-secondary" href="<?= h(supplierUrl('supplier_prices.php',$f,['pagina'=>1])) ?>"><i class="fas fa-scale-balanced"></i> Comparar fornecedores</a></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Produto</th><th>Linhas</th><th>Menor preço unit.</th><th>Maior preço unit.</th><th>Valor registrado</th><th>Comparação</th></tr></thead><tbody>
<?php if(!$products): ?><tr><td colspan="6" class="table-empty">Nenhum produto encontrado.</td></tr><?php endif ?>
<?php foreach($products as $p): ?><tr><td><?= h($p['nome']) ?><div class="cat-muted"><?= h($p['marca']??'') ?></div></td><td><?= catalogNum($p['linhas']) ?></td><td><?= h(catalogMoney($p['menor'])) ?></td><td><?= h(catalogMoney($p['maior'])) ?></td><td><?= h(catalogMoney($p['valor'])) ?></td><td><a class="cat-link" href="<?= h(supplierUrl('supplier_prices.php',$f,['produto'=>$p['id_produto'],'pagina'=>1])) ?>">Comparar preços</a></td></tr><?php endforeach ?>
</tbody></table></div></section>
<section class="card cat-section"><h2>Histórico de alterações cadastrais</h2><p class="cat-muted">Até as 50 alterações mais recentes, registradas a partir desta versão.</p><?php supplierHistory($history); ?></section>
<?php endif;catalogFoot(); ?>
