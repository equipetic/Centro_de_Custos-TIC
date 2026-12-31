<?php
if(!isset($reportKind)||!in_array($reportKind,['entrada','saida'],true)){http_response_code(404);exit;}
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/report_rules.php');
require_once(__DIR__.'/catalog_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$isEntry=$reportKind==='entrada';
$title=$isEntry?'Relatório de entradas':'Relatório de saídas';
$page=$isEntry?'product_rel_entry.php':'product_rel_departure.php';
$export=$isEntry?'export_entry.php':'export_departure.php';
$print=(($_GET['imprimir']??'')==='1');
$error=null;$reading=false;
try{
    $f=reportFilters($_GET,$reportKind);
    $ctx=reportContext($mysqli,$reportKind,$f);
    $spec=$ctx['spec'];
    $mysqli->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $mysqli->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');$reading=true;
    $summary=reportSummary($mysqli,$spec);
    $grouped=$f['visualizacao']==='grupos';
    $count=(int)$summary[$grouped?'grupos':'registros'];
    $pages=max(1,(int)ceil($count/$f['limite']));
    $f['pagina']=min($pages,$f['pagina']);
    $offset=$print?0:($f['pagina']-1)*$f['limite'];
    // A impressão inclui toda a seleção, não somente a página exibida.
    if($print&&$count>5000) throw new DomainException('A seleção excede 5.000 linhas para impressão. Reduza o período ou use a exportação completa.');
    $limit=$print?max(1,$count):$f['limite'];
    $rows=$grouped?reportGroups($mysqli,$spec,$limit,$offset,$f['ordenar']):reportDetails($mysqli,$spec,$limit,$offset,$f['ordenar']);
    $monthly=reportMonthly($mysqli,$spec);
    $ranking=reportRanking($mysqli,$spec,$reportKind);
    $empresas=$print?[]:catalogQuery($mysqli,'SELECT id,nome FROM empresas ORDER BY nome,id');
    $fornecedores=$print?[]:catalogQuery($mysqli,'SELECT nome FROM fornecedores ORDER BY nome');
    $setores=$print||$isEntry?[]:catalogQuery($mysqli,'SELECT nome FROM setores ORDER BY nome');
    $mysqli->commit();$reading=false;
} catch(Throwable $e){
    if($reading)$mysqli->rollback();
    if(!($e instanceof DomainException)) error_log('Relatório TIC: '.$e->getMessage());
    $error=$e instanceof DomainException?$e->getMessage():'Não foi possível consultar os dados. Verifique o banco e tente novamente.';
}
function reportMetric(string $label,string $value,string $sub,string $icon): void { ?>
<div class="cat-metric"><div class="cat-metric-top"><?= h($label) ?><i class="fas <?= h($icon) ?>" aria-hidden="true"></i></div><strong><?= h($value) ?></strong><span class="cat-muted"><?= h($sub) ?></span></div><?php }
function reportField(string $label,string $name,array $f,string $type='text',string $ph='',string $list=''): void { ?>
<div><label class="form-label" for="<?= h($name) ?>"><?= h($label) ?></label><input class="form-control" id="<?= h($name) ?>" name="<?= h($name) ?>" type="<?= h($type) ?>" value="<?= h($f[$name]) ?>" maxlength="255" <?= $ph!==''?'placeholder="'.h($ph).'"':'' ?> <?= $list!==''?'list="'.h($list).'"':'' ?>></div><?php }
function reportOption(string $value,string $label,$selected): void { ?><option value="<?= h($value) ?>" <?= (string)$selected===$value?'selected':'' ?>><?= h($label) ?></option><?php }
function reportKnown($n,$unknown): string {return (int)$unknown>0?catalogNum($n).' (parcial)':catalogNum($n);}
function reportMonth($v): string {return preg_match('/^\d{4}-\d{2}$/D',(string)$v)?substr($v,5,2).'/'.substr($v,0,4):'Sem data';}
function reportDocLink(string $kind,$id): void {if($id): ?><a class="cat-link" href="<?= $kind==='entrada'?'product_entry_receipt.php':'product_departure_receipt.php' ?>?id=<?= (int)$id ?>" title="Consultar comprovante original"><i class="fas fa-file-alt"></i> #<?= (int)$id ?></a><?php else: ?>—<?php endif;}
function reportNfLink($attachment): void {
    $nf=reportFileName($attachment);
    if($nf!==''&&is_file(__DIR__.'/../uploads/'.$nf)): ?><a class="cat-link" href="../nota_fiscal.php?arquivo=<?= rawurlencode($nf) ?>" target="_blank" rel="noopener">Consultar NF</a><?php elseif($nf!==''): ?><span class="cat-muted" title="<?= h($nf) ?>">Anexo indisponível</span><?php else: ?>—<?php endif;
}
catalogHead($title);
?>
<link rel="stylesheet" href="/centro_de_custos/assets/relatorios.css?v=1">
<header class="page-header"><?php catalogHeading($title,$isEntry?'Compras, recebimentos e transferências de estoque.':'Consumo, investimento e transferências por chamado.',$isEntry?'fa-arrow-down':'fa-arrow-up'); ?>
<div class="cat-actions no-print">
<?php if(!$error&&!$print): ?><a class="btn btn-secondary" href="<?= h(reportUrl($export,$f,['formato'=>'csv'])) ?>"><i class="fas fa-file-csv"></i> CSV</a>
<?php if(class_exists('ZipArchive')): ?><a class="btn btn-secondary" href="<?= h(reportUrl($export,$f,['formato'=>'xlsx'])) ?>"><i class="fas fa-file-excel"></i> Excel</a><?php endif ?>
<a class="btn btn-secondary" target="_blank" rel="noopener" href="<?= h(reportUrl($page,$f,['imprimir'=>'1','pagina'=>1])) ?>"><i class="fas fa-print"></i> Imprimir / PDF</a>
<a class="btn btn-primary" href="<?= $isEntry?'product_entry.php':'product_departure.php' ?>"><i class="fas fa-plus"></i> <?= $isEntry?'Nova entrada':'Nova saída' ?></a>
<?php elseif($print&&!$error): ?><button class="btn btn-primary" type="button" onclick="window.print()"><i class="fas fa-print"></i> Imprimir / salvar PDF</button><?php endif ?>
</div></header>
<?php if($error): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><a class="btn btn-secondary" href="<?= h($page) ?>">Voltar ao relatório</a><?php catalogFoot();exit;endif ?>
<?php if(!$print): ?>
<form class="card cat-section report-filters no-print" method="get" action="<?= h($page) ?>">
    <input type="hidden" name="visualizacao" value="<?= h($f['visualizacao']) ?>">
    <?php if($f['grupo']!==''): ?><input type="hidden" name="grupo" value="<?= h($f['grupo']) ?>"><?php endif ?>
    <div class="report-filter-grid">
    <div><label class="form-label" for="empresa_id">Empresa</label><select id="empresa_id" class="form-control" name="empresa_id"><?php reportOption('','Todas as empresas',$f['empresa_id']);foreach($empresas as $e)reportOption((string)$e['id'],$e['nome'],$f['empresa_id']);if($f['empresa_id']!==''&&!in_array((int)$f['empresa_id'],array_map('intval',array_column($empresas,'id')),true))reportOption($f['empresa_id'],'Empresa #'.$f['empresa_id'].' (não cadastrada)',$f['empresa_id']); ?></select></div>
    <?php if($f['empresa']!=='')reportField('Empresa (texto)','empresa',$f); ?>
    <?php reportField('Competência (MM-AAAA)','competencia',$f,'text','Ex.: 12-2026');reportField('Data inicial','data_inicio',$f,'date');reportField('Data final','data_fim',$f,'date'); ?>
    <?php reportField('Produto / código TIC','produto',$f,'search','Nome, código ou barras');reportField('Fornecedor','fornecedor',$f,'search','Todos','reportSuppliers'); ?>
    <?php if($isEntry): reportField('Nota fiscal / chave / anexo','nf',$f,'search','Pesquisar NF');else: reportField('Chamado','ticket',$f,'search','Número do ticket');reportField('Setor','setor',$f,'search','Todos','reportSectors');reportField('Responsável','responsavel',$f,'search','Nome'); ?>
    <div><label class="form-label" for="tipo_custo">Tipo de custo</label><select class="form-control" id="tipo_custo" name="tipo_custo"><?php foreach([''=>'Todos','MANUTENCAO'=>'Manutenção','INVESTIMENTO'=>'Investimento','OUTRO'=>'Outros / não classificados'] as $v=>$l)reportOption($v,$l,$f['tipo_custo']); ?></select></div>
    <?php endif ?>
    <div><label class="form-label" for="movimento">Movimentação</label><select class="form-control" id="movimento" name="movimento"><?php foreach([''=>'Todas','normal'=>$isEntry?'Compras / entradas':'Saídas com custo','transferencia'=>'Transferências internas'] as $v=>$l)reportOption($v,$l,$f['movimento']); ?></select></div>
    <div><label class="form-label" for="ordenar">Ordenar por</label><select id="ordenar" name="ordenar" class="form-control"><?php foreach(['recentes'=>'Mais recentes','antigos'=>'Mais antigos','valor'=>'Maior custo','nome'=>$grouped?'Empresa (A–Z)':'Produto (A–Z)'] as $v=>$l)reportOption($v,$l,$f['ordenar']); ?></select></div>
    <div><label class="form-label" for="limite">Por página</label><select class="form-control" id="limite" name="limite"><?php foreach(REPORT_PAGE_SIZES as $n)reportOption((string)$n,(string)$n,$f['limite']); ?></select></div>
    <div class="cat-actions report-filter-actions"><button class="btn btn-primary" type="submit"><i class="fas fa-filter"></i> Filtrar</button><a class="btn btn-secondary" href="<?= h($page) ?>">Limpar</a></div>
    </div>
    <datalist id="reportSuppliers"><?php foreach($fornecedores as $r): ?><option value="<?= h($r['nome']) ?>"></option><?php endforeach ?></datalist>
    <?php if(!$isEntry): ?><datalist id="reportSectors"><?php foreach($setores as $r): ?><option value="<?= h($r['nome']) ?>"></option><?php endforeach ?></datalist><?php endif ?>
    <p class="cat-muted">A competência prevalece sobre as datas. CSV e Excel exportam todos os registros detalhados dos filtros aplicados, não apenas a página.</p>
</form>
<?php endif ?>
<div class="report-period">
    <strong><?= h(reportPeriod($f)) ?></strong><span class="cat-muted"><?= catalogNum($summary['registros']) ?> registro(s) · <?= catalogNum($summary['produtos']) ?> produto(s) · <?= catalogNum($summary['documentos']) ?> comprovante(s)</span>
    <?php if($f['grupo']!==''): ?><a class="btn btn-secondary btn-sm no-print" href="<?= h(reportUrl($page,$f,['grupo'=>'','visualizacao'=>'grupos','pagina'=>1])) ?>"><i class="fas fa-arrow-left"></i> Voltar aos grupos</a><?php endif ?>
</div>
<?php if($print): ?><div class="report-print-filters"><strong>Filtros aplicados:</strong> <?php
$labels=['empresa'=>'Empresa','empresa_id'=>'Empresa (ID)','produto'=>'Produto','fornecedor'=>'Fornecedor','setor'=>'Setor','responsavel'=>'Responsável','tipo_custo'=>'Tipo de custo','ticket'=>'Chamado','nf'=>'NF','movimento'=>'Movimentação'];
$active=[];foreach($labels as $k=>$label)if($f[$k]!=='')$active[]=$label.': '.($k==='tipo_custo'?reportType($f[$k]):($k==='movimento'?($f[$k]==='normal'?'Com custo':'Transferência interna'):$f[$k]));
echo h($active?implode(' · ',$active):'Sem filtros adicionais');if($f['grupo']!=='')echo ' · Grupo selecionado';
?></div><?php endif ?>
<div class="cat-metrics report-metrics">
<?php reportMetric($isEntry?'Valor das compras':'Custo das saídas',catalogMoney($summary['custo']),$isEntry?'Inclui frete · sem transferências internas':'Preço da saída registrado · sem transferências internas','fa-coins');
reportMetric($isEntry?'Unidades originais conhecidas':'Unidades de consumo',((int)$summary['qtd_desconhecida']>0&&(int)$summary['qtd_desconhecida']===(int)$summary['registros_custo']?'—':catalogNum($summary['unidades']).' un.'),$isEntry?catalogNum($summary['qtd_desconhecida']).' lote(s) sem quantidade original':'Exclui transferências internas','fa-boxes-stacked');
reportMetric('Valor transferido',catalogMoney($summary['transferido']),'Valor de referência, não compõe o custo','fa-right-left');
reportMetric($isEntry?'Frete das compras':'Custo de manutenção',catalogMoney($isEntry?$summary['frete']:$summary['manutencao']),$isEntry?'Fretes registrados (já incluídos no total)':'Investimento: '.catalogMoney($summary['investimento']),'fa-'.($isEntry?'truck':'screwdriver-wrench')); ?>
</div>
<?php if(!$ctx['docs']): ?><div class="alert alert-info">Os comprovantes agrupados estão indisponíveis nesta base; os registros legados continuam sendo exibidos.</div><?php endif ?>
<?php if(!$isEntry&&!$ctx['series']): ?><div class="alert alert-warning">Os dados de IMEI / série estão indisponíveis nesta base.</div><?php endif ?>
<?php if((int)$summary['qtd_desconhecida']||(int)$summary['custo_desconhecido']||(int)$summary['transf_desconhecida']): ?><div class="alert alert-warning" role="status"><strong>Dados históricos incompletos.</strong> <?= (int)$summary['qtd_desconhecida']?catalogNum($summary['qtd_desconhecida']).' lote(s) sem quantidade original. ':'' ?><?= (int)$summary['custo_desconhecido']?catalogNum($summary['custo_desconhecido']).' registro(s) sem valor de custo. ':'' ?><?= (int)$summary['transf_desconhecida']?catalogNum($summary['transf_desconhecida']).' transferência(s) sem valor de referência. ':'' ?>Os totais somam apenas valores conhecidos; não estimamos quantidades ou preços ausentes.</div><?php endif ?>
<?php if(!$isEntry): ?><div class="report-cost-split"><span>Manutenção <strong><?= catalogMoney($summary['manutencao']) ?></strong></span><span>Investimento <strong><?= catalogMoney($summary['investimento']) ?></strong></span><span>Outros / não classificados <strong><?= catalogMoney($summary['outros']) ?></strong></span></div><?php endif ?>
<div class="report-analysis">
<section class="card cat-section report-chart"><div class="report-section-head"><h2><?= $isEntry?'Compras por competência':'Custo por competência' ?></h2><span class="cat-muted">Até 12 competências mais recentes com registros</span></div>
<?php if(!$monthly): ?><p class="report-empty">Nenhum registro no período.</p><?php else:
$max=0;foreach($monthly as $m)$max=max($max,abs((float)$m['custo']),abs((float)$m['transferido'])); ?>
<div class="report-chart-legend"><span><i class="report-dot blue"></i> <?= $isEntry?'Compras':'Consumo' ?></span><span><i class="report-dot grey"></i> Transferências (referência)</span></div>
<?php foreach($monthly as $m): ?>
<div class="report-chart-row"><strong><?= h(reportMonth($m['mes'])) ?></strong><div class="report-chart-bars"><div class="report-bar-line"><div class="report-track"><div class="report-bar blue" style="width:<?= $max?min(100,abs((float)$m['custo'])/$max*100):0 ?>%"></div></div><span><?= catalogMoney($m['custo']) ?></span></div><div class="report-bar-line"><div class="report-track"><div class="report-bar grey" style="width:<?= $max?min(100,abs((float)$m['transferido'])/$max*100):0 ?>%"></div></div><span><?= catalogMoney($m['transferido']) ?></span></div></div></div>
<?php endforeach ?>
<?php if(!$isEntry): ?><details class="report-month-detail"><summary>Detalhar manutenção e investimento por mês</summary><div class="report-table-wrap"><table class="data-table"><thead><tr><th>Competência</th><th>Manutenção</th><th>Investimento</th><th>Outros</th></tr></thead><tbody><?php foreach($monthly as $m): ?><tr><td><?= h(reportMonth($m['mes'])) ?></td><td><?= catalogMoney($m['manutencao']) ?></td><td><?= catalogMoney($m['investimento']) ?></td><td><?= catalogMoney($m['outros']) ?></td></tr><?php endforeach ?></tbody></table></div></details><?php endif ?>
<?php endif ?></section>
<section class="card cat-section"><div class="report-section-head"><h2><?= $isEntry?'Produtos com maior valor de compra':'Produtos mais consumidos' ?></h2><span class="cat-muted">Até 8 produtos · sem transferências internas</span></div>
<?php if(!$ranking): ?><p class="report-empty">Nenhum registro com os filtros aplicados.</p><?php else: $max=0;foreach($ranking as $rank)$max=max($max,abs((float)$rank[$isEntry?'custo':'unidades']));foreach($ranking as $rank):$v=$rank[$isEntry?'custo':'unidades']; ?>
<div class="report-ranking"><div><span><?= h($rank['produto']) ?></span><strong><?= $isEntry?catalogMoney($v):catalogNum($v).' un.' ?></strong></div><div class="report-track"><div class="report-bar blue" style="width:<?= $max?min(100,abs((float)$v)/$max*100):0 ?>%"></div></div></div>
<?php endforeach;endif ?></section>
</div>
<section class="card cat-section report-list">
<div class="report-section-head"><div><h2><?= $grouped?($isEntry?'Entradas por NF / recebimento':'Saídas por chamado'):'Registros detalhados' ?></h2><span class="cat-muted"><?= catalogNum($count) ?> <?= $grouped?'grupo(s)':'registro(s)' ?> · <?= $print?'Seleção completa':'Página '.catalogNum($f['pagina']).' de '.catalogNum($pages) ?></span></div>
<div class="report-tabs no-print"><a class="<?= $grouped?'active':'' ?>" href="<?= h(reportUrl($page,$f,['visualizacao'=>'grupos','grupo'=>'','pagina'=>1])) ?>">Agrupado</a><a class="<?= !$grouped?'active':'' ?>" href="<?= h(reportUrl($page,$f,['visualizacao'=>'detalhes','pagina'=>1])) ?>">Detalhado</a></div></div>
<p class="cat-muted report-list-note"><?= $isEntry?'Recebimentos novos são agrupados pelo documento original. Entradas legadas com o mesmo anexo, empresa, fornecedor e data são agrupadas apenas para consulta. Quantidade original ausente não é substituída pelo saldo.':'Chamados são agrupados por empresa da saída; entregas distintas no mesmo chamado conservam seus comprovantes. Transferências antigas sem lote equivalente no destino mantêm o critério histórico de custo.' ?> Os totais dos grupos consideram somente os itens dos filtros atuais.</p>
<?php if(!$rows): ?><p class="report-empty">Nenhum registro encontrado.</p><?php elseif($grouped): ?>
<div class="report-table-wrap"><table class="data-table report-table"><thead><tr><th><?= $isEntry?'Nota / recebimento':'Chamado' ?></th><th>Empresa</th><th><?= $isEntry?'Fornecedor':'Período' ?></th><?php if($isEntry): ?><th>Data</th><?php endif ?><th>Produtos / registros</th><th class="num"><?= $isEntry?'Qtd. original conhecida':'Unidades de consumo' ?></th><?php if($isEntry): ?><th class="num">Saldo lote</th><?php endif ?><th class="num"><?= $isEntry?'Compras':'Custo' ?></th><th class="num">Valor transferido</th><th class="no-print">Ações</th></tr></thead><tbody>
<?php foreach($rows as $r): ?>
<tr><td><strong><?= h(reportGroupTitle($reportKind,$r)) ?></strong><div class="cat-muted"><?= (int)$r['documentos']?catalogNum($r['documentos']).' comprovante(s)':'Sem comprovante agrupado' ?><?= (int)$r['transferencias']?' · '.catalogNum($r['transferencias']).' transferência(s)':'' ?></div></td>
<td><?= h($r['empresa']) ?></td>
<?php if($isEntry): ?><td><?= h($r['fornecedor']) ?></td><?php endif ?>
<td><?= catalogDate($r['primeira']) ?><?= $r['primeira']!==$r['ultima']?' a '.catalogDate($r['ultima']):'' ?></td>
<td><?= catalogNum($r['produtos']) ?> / <?= catalogNum($r['registros']) ?></td>
<td class="num"><?= $isEntry&&!(int)$r['unidades']&&(int)$r['qtd_desconhecida']?'—':h(reportKnown($r['unidades'],$r['qtd_desconhecida'])) ?></td>
<?php if($isEntry): ?><td class="num"><?= catalogNum($r['saldo']) ?></td><?php endif ?>
<td class="num"><strong><?= catalogMoney($r['custo']) ?></strong><?= (int)$r['custo_desconhecido']?'<div class="cat-muted">Parcial</div>':'' ?></td>
<td class="num"><?= catalogMoney($r['transferido']) ?></td>
<td class="no-print"><div class="cat-actions"><a class="btn btn-secondary btn-sm" href="<?= h(reportUrl($page,$f,['grupo'=>$r['grupo'],'visualizacao'=>'detalhes','pagina'=>1])) ?>">Itens</a><?php if((int)$r['documentos']===1): reportDocLink($reportKind,$r['id_documento']);endif ?></div></td></tr>
<?php endforeach ?></tbody></table></div>
<?php else: ?>
<div class="report-table-wrap"><table class="data-table report-table report-detail-table"><thead><tr><th>Data</th><th>Empresa</th><th>Produto / lote</th><?php if($isEntry): ?><th>Fornecedor</th><th class="num">Qtd. original</th><th class="num">Saldo</th><?php else: ?><th>Setor / responsável</th><th>Chamado / tipo</th><th class="num">Qtd.</th><?php endif ?><th class="num">Valor unit.</th><?php if($isEntry): ?><th class="num">Frete</th><?php endif ?><th class="num"><?= $isEntry?'Custo da compra':'Custo da saída' ?></th><th>Movimentação</th><th><?= $isEntry?'NF / comprovante':'Comprovante / ação' ?></th><th>Observações</th></tr></thead><tbody>
<?php foreach($rows as $r): ?>
<tr><td class="num"><?= catalogDate($r['data_mov']) ?></td><td><?= h($r['empresa']) ?></td><td><strong><?= h($r['produto']) ?></strong><div class="cat-muted"><?= $r['id_produto']?h(catalogCode((int)$r['id_produto'])).' · ':'' ?><?= $r['id_lote']?'Lote #'.(int)$r['id_lote']:'Sem lote' ?> · <?= $isEntry?'Entrada':'Saída' ?> #<?= (int)$r['id_registro'] ?></div><?php if($r['series']): ?><div class="report-series"><?= h($r['series']) ?></div><?php endif ?></td>
<?php if($isEntry): ?><td><?= h($r['fornecedor']) ?></td><td class="num"><?= $r['quantidade_original']===null?'—':catalogNum($r['quantidade_original']) ?></td><td class="num"><?= $r['saldo']===null?'—':catalogNum($r['saldo']) ?></td>
<?php else: ?><td><?= h($r['setor']) ?><div class="cat-muted"><?= h($r['responsavel']) ?></div><div class="cat-muted"><?= h($r['cidade'].' / '.$r['estado']) ?></div></td><td><?= h($r['ticket']??'—') ?><div class="cat-muted"><?= h(reportType($r['tipo_custo'])) ?></div></td><td class="num"><?= $r['quantidade_original']===null?'—':catalogNum($r['quantidade_original']) ?></td><?php endif ?>
<td class="num"><?= catalogMoney($r['valor_unitario']) ?></td><?php if($isEntry): ?><td class="num"><?= catalogMoney($r['frete']) ?></td><?php endif ?>
<td class="num"><strong><?= catalogMoney($r['custo']) ?></strong><?php if((int)$r['transferencia']): ?><div class="cat-muted">Ref. <?= catalogMoney($r['valor_ref']) ?></div><?php endif ?></td>
<td><span class="cat-badge <?= (int)$r['transferencia']?'warning':'active' ?>"><?= h(reportMovement($r,$reportKind)) ?></span></td>
<td><?php if($isEntry&&$r['numero_nf']!==null): ?><div>NF <?= h($r['numero_nf']) ?><?= $r['serie_nf']!==null?' / '.h($r['serie_nf']):'' ?></div><?php endif ?><div><?php reportDocLink($reportKind,$r['id_documento']); ?></div>
<?php if($isEntry): ?><div><?php reportNfLink($r['arquivo']); ?></div><?php elseif(($_SESSION['nivel_acesso']??'')==='SUPERADMIN'): ?><a class="btn btn-secondary btn-sm no-print" href="product_departure_edit.php?id=<?= (int)$r['id_registro'] ?>">Alterar</a><?php endif ?></td>
<td class="report-observation"><?= nl2br(h($r['observacao']?:'—')) ?></td></tr>
<?php endforeach ?></tbody></table></div>
<?php endif ?>
<?php if(!$print&&$count): ?><nav class="cat-paging no-print" aria-label="Paginação"><span class="cat-muted">Mostrando <?= catalogNum($offset+1) ?>–<?= catalogNum(min($offset+count($rows),$count)) ?> de <?= catalogNum($count) ?></span><div class="cat-actions">
<?php if($f['pagina']>1): ?><a class="btn btn-secondary btn-sm" href="<?= h(reportUrl($page,$f,['pagina'=>1])) ?>">Primeira</a><a class="btn btn-secondary btn-sm" href="<?= h(reportUrl($page,$f,['pagina'=>$f['pagina']-1])) ?>">Anterior</a><?php endif ?>
<?php for($i=max(1,$f['pagina']-2);$i<=min($pages,$f['pagina']+2);$i++): ?><a class="btn <?= $i===$f['pagina']?'btn-primary':'btn-secondary' ?> btn-sm" href="<?= h(reportUrl($page,$f,['pagina'=>$i])) ?>" <?= $i===$f['pagina']?'aria-current="page"':'' ?>><?= $i ?></a><?php endfor ?>
<?php if($f['pagina']<$pages): ?><a class="btn btn-secondary btn-sm" href="<?= h(reportUrl($page,$f,['pagina'=>$f['pagina']+1])) ?>">Próxima</a><a class="btn btn-secondary btn-sm" href="<?= h(reportUrl($page,$f,['pagina'=>$pages])) ?>">Última</a><?php endif ?>
</div></nav><?php endif ?>
</section>
<p class="cat-muted report-footer">Relatório gerado em <?= h(date('d/m/Y H:i')) ?>. Compras e consumo são indicadores distintos; não devem ser somados como se fossem um único custo.</p>
<?php catalogFoot(); ?>
