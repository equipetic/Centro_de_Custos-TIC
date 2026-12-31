<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/supplier_rules.php');
require_once(__DIR__.'/supplier_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$error=null;$f=supplierFilter([]);$rows=[];$empresas=[];$products=[];$selected=null;
try{
    $f=supplierFilter($_GET);$empresas=catalogQuery($mysqli,'SELECT id,nome FROM empresas ORDER BY nome,id');
    $products=catalogQuery($mysqli,'SELECT id,nome,marca FROM produtos ORDER BY nome,marca,id');
    if($f['produto']!==''){
        $id=(int)$f['produto'];foreach($products as $p)if((int)$p['id']===$id){$selected=$p;break;}
        if(!$selected)throw new DomainException('Produto não encontrado.');
        $rows=supplierPriceRows($mysqli,$f,$id);
    }
}catch(Throwable $e){$error=$e instanceof DomainException?$e->getMessage():'Não foi possível consultar os preços. Consulte os logs.';if(!($e instanceof DomainException))error_log('Fornecedores TIC [comparação]: '.$e->getMessage());}
supplierHead('Comparar preços de compra');
?>
<header class="page-header"><?php catalogHeading('Comparar preços de compra','Consulte valores pagos pelo mesmo produto em diferentes fornecedores.','fa-scale-balanced'); ?><a class="btn btn-secondary" href="<?= h(supplierUrl('supplier_menu.php',$f,['produto'=>'','pagina'=>1])) ?>"><i class="fas fa-arrow-left"></i> Fornecedores</a></header>
<?php if($error): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif ?>
<form method="get" class="card supplier-filters">
<div class="supplier-search"><label for="produto" class="form-label">Produto</label><select class="form-control" name="produto" id="produto" required><option value="">Selecione um produto</option><?php foreach($products as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (string)$p['id']===$f['produto']?'selected':'' ?>><?= h($p['nome'].' · '.$p['marca'].' · '.catalogCode((int)$p['id'])) ?></option><?php endforeach ?></select></div>
<?php supplierPeriodFields($f,$empresas); ?><div class="cat-actions"><button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i> Comparar</button><a href="supplier_prices.php" class="btn btn-secondary">Limpar</a></div>
</form>
<div class="alert alert-info">Preços unitários históricos sem frete, apenas compras com preço positivo e data conhecida, excluídas transferências internas. Cada fornecedor é ordenado por seu último preço registrado no período. A data e a empresa podem variar; confirme a cotação atual antes de comprar.</div>
<?php if($selected): ?>
<section class="card cat-section"><div class="cat-toolbar" style="padding:0 0 12px"><div><h2><?= h($selected['nome']) ?></h2><p class="cat-muted"><?= h($selected['marca']) ?> · <?= h(catalogCode((int)$selected['id'])) ?> · <?= catalogNum(count($rows)) ?> fornecedor(es) com preço comparável</p></div></div>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Fornecedor</th><th>Situação</th><th>Último preço no período</th><th>Data / empresa</th><th>Menor preço</th><th>Maior preço</th><th>Linhas comparáveis</th><th>Nota fiscal</th></tr></thead><tbody>
<?php if(!$rows): ?><tr><td colspan="8" class="table-empty">Nenhum preço válido encontrado nos filtros.</td></tr><?php endif ?>
<?php foreach($rows as $r): $last=$r['last']; ?><tr><td><a class="cat-link" href="<?= h(supplierUrl('supplier_details.php',$f,['id'=>$r['id'],'produto'=>'','pagina'=>1])) ?>"><?= h($r['nome']) ?></a></td><td><?php supplierBadge($r['ativo']); ?></td><td><strong><?= h(catalogMoney($last['valor_unitario']??null)) ?></strong></td><td><?= h(catalogDate($last['data_entrada']??null)) ?><div class="cat-muted"><?= h($last['empresa']??'—') ?></div></td><td><?= h(catalogMoney($r['menor'])) ?></td><td><?= h(catalogMoney($r['maior'])) ?></td><td><?= catalogNum($r['linhas']) ?></td><td><?php supplierNf($last??[]); ?></td></tr><?php endforeach ?>
</tbody></table></div></section>
<?php else: ?><section class="card cat-section"><p class="cat-muted">Selecione um produto para visualizar os preços registrados por fornecedor.</p></section><?php endif;catalogFoot(); ?>
