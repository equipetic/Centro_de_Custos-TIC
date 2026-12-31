<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/supplier_rules.php');
require_once(__DIR__.'/supplier_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$ready=supplierPrepare($mysqli,catalogAdmin());$error=null;$rows=[];$rank=[];$empresas=[];$kpi=null;$spend=null;$total=0;$pages=1;$page=1;$limit=25;
$f=supplierFilter([]);
try{
    $f=supplierFilter($_GET);
    $empresas=catalogQuery($mysqli,'SELECT id,nome FROM empresas ORDER BY nome,id');
    $kpi=catalogQuery($mysqli,'SELECT COUNT(*) total,COALESCE(SUM(ativo=1),0) ativos,COALESCE(SUM(ativo=0),0) inativos FROM fornecedores')[0];
    $q=supplierPurchaseSpec($f);
    // Os indicadores financeiros incluem fornecedores ativos e inativos do período e empresa.
    $spend=catalogQuery($mysqli,'SELECT '.supplierPurchaseSummarySql().' FROM entrada_produto e JOIN fornecedores f ON f.id=e.id_fornecedor'.$q['where'],$q['types'],$q['params'])[0];
    $rank=catalogQuery($mysqli,'SELECT f.id,f.nome,f.ativo,'.supplierPurchaseSummarySql().' FROM entrada_produto e JOIN fornecedores f ON f.id=e.id_fornecedor'.$q['where'].' GROUP BY f.id,f.nome,f.ativo ORDER BY valor DESC,f.id LIMIT 8',$q['types'],$q['params']);
    $spec=supplierDirectorySpec($ready,$f);
    $total=(int)catalogQuery($mysqli,'SELECT COUNT(*) total'.$spec['from'],$spec['types'],$spec['params'])[0]['total'];
    $pages=max(1,(int)ceil($total/$limit));$page=min($pages,$f['pagina']);
    $rows=supplierDirectoryRows($mysqli,$ready,$f,$limit,($page-1)*$limit);
}catch(Throwable $e){$error=$e instanceof DomainException?$e->getMessage():'Não foi possível carregar os fornecedores. Consulte os logs.';if(!($e instanceof DomainException))error_log('Fornecedores TIC [lista]: '.$e->getMessage());}
supplierHead('Gestão de fornecedores');
?>
<header class="page-header"><?php catalogHeading('Gestão de fornecedores','Cadastros, compras e histórico comercial.','fa-truck'); ?><div class="cat-actions"><a class="btn btn-secondary" href="<?= h(supplierUrl('supplier_prices.php',$f,['busca'=>'','situacao'=>'','ordem'=>'','pagina'=>1])) ?>"><i class="fas fa-scale-balanced"></i> Comparar preços</a><?php if($ready): ?><a class="btn btn-primary" href="supplier_create.php"><i class="fas fa-plus"></i> Novo fornecedor</a><?php endif ?></div></header>
<?php catalogFlash();supplierNotice($ready);if($error): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif ?>
<div class="cat-metrics">
<?php supplierMetric('Total de fornecedores',$kpi?catalogNum($kpi['total']):'—','Todos os cadastros','fa-truck');
supplierMetric('Ativos',$kpi?catalogNum($kpi['ativos']):'—','Disponíveis para compras','fa-circle-check');
supplierMetric('Inativos',$kpi?catalogNum($kpi['inativos']):'—','Histórico preservado','fa-box-archive');
supplierMetric('Valor registrado de compras',$spend?catalogMoney($spend['valor']):'—','Compras vinculadas · período e empresa · inclui frete','fa-coins'); ?>
</div>
<form method="get" class="card supplier-filters">
<div class="supplier-search"><label for="busca" class="form-label">Pesquisar</label><input class="form-control" id="busca" name="busca" value="<?= h($f['busca']) ?>" placeholder="Nome, CNPJ ou contato" maxlength="255"></div>
<div><label for="situacao" class="form-label">Situação</label><select id="situacao" name="situacao" class="form-control"><?php foreach(['ativo'=>'Ativos','inativo'=>'Inativos','todos'=>'Todos'] as $k=>$v): ?><option value="<?= h($k) ?>" <?= $f['situacao']===$k?'selected':'' ?>><?= h($v) ?></option><?php endforeach ?></select></div>
<?php supplierPeriodFields($f,$empresas); ?>
<div><label class="form-label" for="ordem">Ordenar por</label><select class="form-control" id="ordem" name="ordem"><?php foreach(['nome'=>'Nome','valor'=>'Maior gasto','recentes'=>'Última compra'] as $k=>$v): ?><option value="<?= h($k) ?>" <?= $f['ordem']===$k?'selected':'' ?>><?= h($v) ?></option><?php endforeach ?></select></div>
<div class="cat-actions"><button class="btn btn-primary" type="submit"><i class="fas fa-filter"></i> Filtrar</button><a href="supplier_menu.php" class="btn btn-secondary">Limpar</a></div>
</form>
<?php if($spend&&(int)$spend['sem_valor']>0): ?><div class="alert alert-warning">Há <?= catalogNum($spend['sem_valor']) ?> linha(s) de compra sem valor registrado. O total exibido considera apenas valores disponíveis.</div><?php endif ?>
<section class="card cat-section"><div class="cat-toolbar" style="padding:0 0 12px"><div><h2>Maiores gastos por fornecedor</h2><p class="cat-muted">Até 8 fornecedores · período e empresa selecionados · inclusive inativos · transferências internas excluídas.</p></div></div>
<?php if(!$rank): ?><p class="cat-muted">Nenhuma compra vinculada no período.</p><?php else:$max=max(0,...array_map(static fn($r)=>(float)$r['valor'],$rank));foreach($rank as $r): ?><div class="supplier-rank"><div class="supplier-rank-line"><a class="cat-link" href="<?= h(supplierUrl('supplier_details.php',$f,['id'=>$r['id'],'pagina'=>1])) ?>"><?= h($r['nome']) ?></a><strong><?= h(catalogMoney($r['valor'])) ?></strong></div><div class="supplier-rank-track"><span style="width:<?= $max>0?max(0,min(100,(float)$r['valor']/$max*100)):0 ?>%"></span></div></div><?php endforeach;endif ?>
</section>
<section class="card cat-section"><div class="cat-toolbar" style="padding:0 0 12px"><div><h2>Fornecedores cadastrados</h2><span class="cat-muted"><?= catalogNum($total) ?> resultado(s). Valores e última compra no período filtrado; sem transferências.</span></div></div>
<div class="table-wrap"><table class="data-table supplier-table"><thead><tr><th scope="col">Fornecedor</th><th scope="col">CNPJ</th><th scope="col">Contato</th><th scope="col">Última compra</th><th scope="col" class="supplier-currency">Valor registrado</th><th scope="col">Situação</th><th scope="col">Ações</th></tr></thead><tbody>
<?php if(!$rows): ?><tr><td colspan="7" class="table-empty">Nenhum fornecedor encontrado.</td></tr><?php endif ?>
<?php foreach($rows as $r): ?><tr>
<td><a class="cat-link" href="<?= h(supplierUrl('supplier_details.php',$f,['id'=>$r['id'],'pagina'=>1])) ?>"><?= h($r['nome']) ?></a><div class="cat-muted">#<?= (int)$r['id'] ?><?= $r['razao_social']?' · '.h($r['razao_social']):'' ?></div></td>
<td><?= h(supplierCnpjDisplay($r['cnpj'])) ?></td><td><?= h($r['contato']??$r['email']??$r['telefone']??'—') ?></td><td><?= h(catalogDate($r['ultima'])) ?></td>
<td class="supplier-currency"><?= h(catalogMoney($r['valor'])) ?><?php if((int)$r['sem_valor']): ?><div class="cat-muted"><?= (int)$r['sem_valor'] ?> sem valor</div><?php endif ?><div class="cat-muted"><?= catalogNum($r['linhas']) ?> linha(s)</div></td>
<td><?php supplierBadge($r['ativo']); ?></td><td><div class="cat-actions"><a class="btn btn-sm btn-secondary" href="<?= h(supplierUrl('supplier_details.php',$f,['id'=>$r['id'],'pagina'=>1])) ?>"><i class="fas fa-eye"></i> Detalhes</a><?php if($ready): ?><a class="btn btn-sm btn-secondary" href="supplier_edit.php?id=<?= (int)$r['id'] ?>"><i class="fas fa-pen"></i> Editar</a><?php if(catalogAdmin()): ?><a class="btn btn-sm <?= (int)$r['ativo']===1?'btn-danger':'btn-primary' ?>" href="supplier_delete.php?id=<?= (int)$r['id'] ?>"><?= (int)$r['ativo']===1?'Desativar':'Reativar' ?></a><?php endif;endif ?></div></td></tr><?php endforeach ?>
</tbody></table></div><?php supplierPagination('supplier_menu.php',$f,$page,$pages); ?></section>
<?php catalogFoot(); ?>
