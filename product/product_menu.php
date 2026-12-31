<?php
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/catalog_rules.php');
require_once(__DIR__ . '/catalog_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
garantirEstruturaProdutos($mysqli);
$ready = catalogPrepare($mysqli, catalogAdmin());
$admin = catalogAdmin();
$busca = mb_substr(catalogGet('busca'), 0, 100);
$categoria = catalogGet('categoria');
if ($categoria !== '-1' && (!ctype_digit($categoria) || (int)$categoria < 1)) $categoria = '';
$marca = mb_substr(catalogGet('marca'),0,50);
$situacao = catalogGet('situacao','ativo');
if (!in_array($situacao,['ativo','inativo','todos'],true)) $situacao='ativo';
$controle = catalogGet('controle');
if (!in_array($controle,['serie','simples'],true)) $controle='';
$limite=(int)catalogGet('limite','20');
if (!in_array($limite,[10,20,50,100],true)) $limite=20;
$ordem=catalogGet('ordem','nome');
$ordens=['nome'=>'p.nome','codigo'=>'p.id','marca'=>'p.marca','categoria'=>'c.nome','situacao'=>'p.ativo','minimo'=>'GREATEST(0,COALESCE(p.estoque_minimo,'.ESTOQUE_MINIMO_PADRAO.'))'];
if (!isset($ordens[$ordem])) $ordem='nome';
$direcao=catalogGet('direcao')==='desc'?'desc':'asc';
$filtros=compact('busca','categoria','marca','situacao','controle','limite','ordem','direcao');
function catalogUrl(array $filtros,array $alteracoes=[]): string {
    return 'product_menu.php?' . http_build_query(array_filter(array_replace($filtros,$alteracoes),static fn($x)=>$x!==''));
}
function catalogSort(string $campo,string $label,array $filtros): string {
    $ativo=$filtros['ordem']===$campo;
    $dir=$ativo && $filtros['direcao']==='asc'?'desc':'asc';
    return '<th scope="col"'.($ativo?' aria-sort="'.($dir==='desc'?'ascending':'descending').'"':'').'><a class="cat-link" href="'.h(catalogUrl($filtros,['ordem'=>$campo,'direcao'=>$dir])).'">'.h($label).' <i class="fas '.($ativo?($dir==='desc'?'fa-sort-up':'fa-sort-down'):'fa-sort').'" aria-hidden="true"></i></a></th>';
}
$base=" FROM produtos p LEFT JOIN categorias_produto c ON c.id=p.id_categoria ".catalogMetaJoin($ready);
$where=[];$types='';$params=[];
if ($categoria==='-1') $where[]='c.id IS NULL';
elseif ($categoria!=='') {$where[]='p.id_categoria=?';$types.='i';$params[]=(int)$categoria;}
if ($marca!=='') {$where[]="TRIM(p.marca)=?";$types.='s';$params[]=$marca;}
if ($controle!=='') {$where[]='p.controla_serie=?';$types.='i';$params[]=$controle==='serie'?1:0;}
if ($busca!=='') {
    $like='%'.$busca.'%';
    $where[]="(p.nome LIKE ? OR p.marca LIKE ? OR p.modelo LIKE ? OR CAST(p.id AS CHAR) LIKE ? OR
      CONCAT('TIC-',IF(CHAR_LENGTH(CAST(p.id AS CHAR))>=6,CAST(p.id AS CHAR),LPAD(p.id,6,'0'))) LIKE ? OR CONVERT(m.codigo_barras USING utf8mb4) LIKE ? OR
      EXISTS (SELECT 1 FROM produto_aparelhos a WHERE a.id_produto=p.id AND a.numero_serie LIKE ?))";
    $types.='sssssss';array_push($params,$like,$like,$like,$like,$like,$like,$like);
}
$whereKpi=$where?' WHERE '.implode(' AND ',$where):'';
if ($situacao!=='todos') {$where[]='p.ativo=?';$types.='i';$params[]=$situacao==='ativo'?1:0;}
$whereSql=$where?' WHERE '.implode(' AND ',$where):'';
$error=false;$rows=[];$categorias=[];$marcas=[];$total=0;$paginas=1;$pagina=1;$kpi=[];
try {
    // Os indicadores seguem busca/categoria/marca/controle, mas não o filtro de situação.
    $kpi=catalogQuery($mysqli,"SELECT COUNT(*) total,COALESCE(SUM(p.ativo=1),0) ativos,
      COALESCE(SUM(p.ativo=0),0) inativos,COALESCE(SUM(p.ativo=1 AND p.controla_serie=1),0) serie".$base.$whereKpi,
      substr($types,0,strlen($types)-($situacao==='todos'?0:1)), $situacao==='todos'?$params:array_slice($params,0,-1))[0];
    $total=(int)catalogQuery($mysqli,'SELECT COUNT(*) total'.$base.$whereSql,$types,$params)[0]['total'];
    $paginas=max(1,(int)ceil($total/$limite));$pagina=max(1,min($paginas,(int)catalogGet('pagina','1')));
    $offset=($pagina-1)*$limite;
    $sql='SELECT p.id,p.nome,p.marca,p.modelo,p.ativo,p.controla_serie,p.estoque_minimo,c.nome AS categoria,m.codigo_barras'.$base.$whereSql.' ORDER BY '.$ordens[$ordem].' '.$direcao.',p.id';
    if (catalogGet('export')==='csv') {
        $rows=catalogQuery($mysqli,$sql,$types,$params);
        header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="cadastro_produtos.csv"');header('X-Content-Type-Options: nosniff');
        $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
        fputcsv($out,['Código interno','Nome','Marca','Modelo','Categoria','Código de barras','Mínimo padrão','Controle','Situação'],';','"','');
        foreach ($rows as $p) fputcsv($out,[catalogCode((int)$p['id']),catalogCsv($p['nome']),catalogCsv($p['marca']),catalogCsv($p['modelo']),catalogCsv($p['categoria']),
          catalogCsv($p['codigo_barras']),max(0,(int)($p['estoque_minimo']??ESTOQUE_MINIMO_PADRAO)),$p['controla_serie']?'IMEI / série':'Quantidade',$p['ativo']?'Ativo':'Inativo'],';','"','');
        fclose($out);exit;
    }
    $rows=catalogQuery($mysqli,$sql.' LIMIT ? OFFSET ?',$types.'ii',array_merge($params,[$limite,$offset]));
    $categorias=catalogQuery($mysqli,'SELECT id,nome FROM categorias_produto ORDER BY nome');
    $marcas=catalogQuery($mysqli,"SELECT DISTINCT TRIM(marca) marca FROM produtos WHERE TRIM(marca)<>'' ORDER BY marca");
} catch (Throwable $e) {
    error_log('Catálogo TIC [lista]: '.$e->getMessage());$error=true;
    if (catalogGet('export')==='csv') {http_response_code(503);die('Dados indisponíveis.');}
}
catalogHead('Cadastro de produtos');
?>
<header class="page-header"><?php catalogHeading('Cadastro de produtos','Organize os materiais e aparelhos da TIC.'); ?>
<div class="page-header-actions cat-actions">
<?php if ($admin): ?><a href="product_categories.php" class="btn btn-secondary"><i class="fas fa-tags"></i> Categorias</a><?php endif ?>
<a href="product_create.php" class="btn btn-primary"><i class="fas fa-plus"></i> Novo produto</a>
</div></header>
<?php catalogFlash(); if (!$ready) catalogMigrationNotice(); if ($error): ?><div class="alert alert-danger">Não foi possível carregar o catálogo. Consulte os logs do servidor.</div><?php endif ?>
<div class="cat-metrics">
<?php foreach ([['Total de produtos','total','fa-boxes-stacked','todos'],['Produtos ativos','ativos','fa-circle-check','ativo'],['Produtos inativos','inativos','fa-box-archive','inativo'],['Controle de IMEI / série','serie','fa-mobile-screen-button','ativo']] as [$label,$key,$icon,$status]): ?>
<a class="cat-metric" style="text-decoration:none" href="<?= h(catalogUrl($filtros,['situacao'=>$status,'controle'=>$key==='serie'?'serie':$controle])) ?>"><div class="cat-metric-top"><span><?= h($label) ?></span><i class="fas <?= h($icon) ?>" aria-hidden="true"></i></div><strong><?= $error?'—':catalogNum($kpi[$key]??0) ?></strong><span class="cat-muted"><?= $key==='serie'?'Produtos ativos identificados':'Conforme busca e demais filtros' ?></span></a>
<?php endforeach ?>
</div>
<form class="card cat-filter" method="get" action="product_menu.php">
<div class="cat-search"><label for="busca">Pesquisar</label><input id="busca" class="form-control" type="search" name="busca" maxlength="100" placeholder="Nome, código, marca, modelo ou IMEI" value="<?= h($busca) ?>"></div>
<div><label for="categoria">Categoria</label><select id="categoria" name="categoria" class="form-control"><option value="">Todas</option><option value="-1" <?= $categoria==='-1'?'selected':'' ?>>Sem categoria</option><?php foreach ($categorias as $cat): ?><option value="<?= (int)$cat['id'] ?>" <?= $categoria===(string)$cat['id']?'selected':'' ?>><?= h($cat['nome']) ?></option><?php endforeach ?></select></div>
<div><label for="marca">Marca</label><select id="marca" name="marca" class="form-control"><option value="">Todas</option><?php foreach ($marcas as $m): ?><option value="<?= h($m['marca']) ?>" <?= $marca===$m['marca']?'selected':'' ?>><?= h($m['marca']) ?></option><?php endforeach ?></select></div>
<div><label for="situacao">Situação</label><select id="situacao" name="situacao" class="form-control"><?php foreach (['ativo'=>'Ativos','inativo'=>'Inativos','todos'=>'Todos'] as $v=>$l): ?><option value="<?= h($v) ?>" <?= $situacao===$v?'selected':'' ?>><?= h($l) ?></option><?php endforeach ?></select></div>
<div><label for="controle">Controle</label><select id="controle" name="controle" class="form-control"><option value="">Todos</option><option value="serie" <?= $controle==='serie'?'selected':'' ?>>IMEI / série</option><option value="simples" <?= $controle==='simples'?'selected':'' ?>>Quantidade</option></select></div>
<div class="cat-actions"><button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i> Filtrar</button><?php if ($busca||$categoria||$marca||$controle||$situacao!=='ativo'): ?><a href="product_menu.php" class="cat-link">Limpar</a><?php endif ?></div>
<input type="hidden" name="limite" value="<?= $limite ?>"><input type="hidden" name="ordem" value="<?= h($ordem) ?>"><input type="hidden" name="direcao" value="<?= h($direcao) ?>">
</form>
<section class="card">
<div class="cat-toolbar"><div><h2>Produtos cadastrados</h2><p class="cat-muted"><?= $error?'Dados indisponíveis':catalogNum($total).' produto(s) encontrado(s)' ?></p></div><?php if (!$error): ?><a class="btn btn-secondary" href="<?= h(catalogUrl($filtros,['export'=>'csv'])) ?>"><i class="fas fa-file-csv"></i> Exportar CSV</a><?php endif ?></div>
<div class="table-wrap" style="border:0"><table class="data-table"><thead><tr>
<?= catalogSort('codigo','Código',$filtros) ?><?= catalogSort('nome','Produto',$filtros) ?><?= catalogSort('marca','Marca',$filtros) ?><?= catalogSort('categoria','Categoria',$filtros) ?><?= catalogSort('minimo','Mín. padrão',$filtros) ?><th scope="col">Controle</th><?= catalogSort('situacao','Situação',$filtros) ?><th scope="col">Ações</th></tr></thead><tbody>
<?php foreach ($rows as $p): ?>
<tr><td class="td-id"><?= h(catalogCode((int)$p['id'])) ?></td><td class="td-name"><a class="cat-link" href="product_details.php?id=<?= (int)$p['id'] ?>"><?= h($p['nome']) ?></a><?php if ($p['modelo']): ?><br><span class="cat-muted"><?= h($p['modelo']) ?></span><?php endif ?><?php if ($p['codigo_barras']!==null): ?><br><span class="cat-muted">Barras: <?= h($p['codigo_barras']) ?></span><?php endif ?></td>
<td><?= h($p['marca']?:'—') ?></td><td><?= h($p['categoria']??'Sem categoria') ?></td><td><?= catalogNum(max(0,(int)($p['estoque_minimo']??ESTOQUE_MINIMO_PADRAO))) ?></td><td><?= $p['controla_serie']?'IMEI / série':'Quantidade' ?></td><td><span class="cat-badge <?= $p['ativo']?'active':'' ?>"><?= $p['ativo']?'Ativo':'Inativo' ?></span></td><td><div class="cat-actions">
<a class="btn btn-sm btn-secondary" title="Detalhes" href="product_details.php?id=<?= (int)$p['id'] ?>"><i class="fas fa-eye"></i> <span>Detalhes</span></a>
<a class="btn btn-sm btn-secondary" href="product_edit.php?id=<?= (int)$p['id'] ?>"><i class="fas fa-pen"></i> Editar</a>
<?php if ($admin): ?><a class="btn btn-sm <?= $p['ativo']?'btn-danger':'btn-primary' ?>" href="product_delete.php?id=<?= (int)$p['id'] ?>"><?= $p['ativo']?'Desativar':'Reativar' ?></a><?php endif ?>
</div></td></tr>
<?php endforeach ?>
<?php if (!$rows): ?><tr><td colspan="8" class="table-empty"><i class="fas fa-box-open"></i><p><?= $error?'Consulta indisponível.':'Nenhum produto encontrado com os filtros atuais.' ?></p></td></tr><?php endif ?>
</tbody></table></div></section>
<?php if (!$error && $total): ?><div class="cat-paging">
<span class="cat-muted">Exibindo <?= catalogNum($offset+1) ?>–<?= catalogNum(min($offset+$limite,$total)) ?> de <?= catalogNum($total) ?></span>
<form method="get"><?php foreach ($filtros as $k=>$v): if ($k==='limite'||$v==='') continue; ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach ?><label for="limite">Por página</label><select class="form-control" name="limite" id="limite" onchange="this.form.submit()"><?php foreach ([10,20,50,100] as $v): ?><option <?= $limite===$v?'selected':'' ?>><?= $v ?></option><?php endforeach ?></select><noscript><button class="btn btn-secondary">Aplicar</button></noscript></form>
<nav class="cat-actions" aria-label="Paginação"><?php if ($pagina>1): ?><a class="btn btn-secondary" href="<?= h(catalogUrl($filtros,['pagina'=>$pagina-1])) ?>">Anterior</a><?php else: ?><button class="btn btn-secondary" disabled>Anterior</button><?php endif ?><span class="cat-muted">Página <?= $pagina ?> de <?= $paginas ?></span><?php if ($pagina<$paginas): ?><a class="btn btn-secondary" href="<?= h(catalogUrl($filtros,['pagina'=>$pagina+1])) ?>">Próxima</a><?php else: ?><button class="btn btn-secondary" disabled>Próxima</button><?php endif ?></nav>
</div><?php endif ?>
<?php catalogFoot(); ?>
