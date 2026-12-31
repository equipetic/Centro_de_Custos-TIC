<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/smartphone_rules.php');
require_once(__DIR__.'/smartphone_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$ready=phonePrepare($mysqli,true);
$error=null;$print=($_GET['imprimir']??'')==='1';
try{
    $f=phoneFilters($_GET);
    $finance=ticTabelaExiste($mysqli,'manutencao_celular');
    if($finance)phoneLedgerColumns($mysqli);
    $fleet=phoneFleet($mysqli,$ready);
    $counts=['cadastro'=>0,'historico'=>0,'estoque'=>0,'em_uso'=>0,'conflito'=>0,'saida'=>0];
    foreach($fleet['devices'] as $d){
        if($d['cadastro']||$d['estoque']||$d['ordem'])$counts['cadastro']++;else $counts['historico']++;
        foreach($d['estoque'] as $s)if($s['situacao']==='ESTOQUE')$counts['estoque']++;
        $status=phoneDeviceStatus($d);if($status==='EM_USO')$counts['em_uso']++;if($status==='CONFLITO')$counts['conflito']++;if($status==='SAIDA')$counts['saida']++;
    }
    foreach($fleet['serials'] as $s)if($s['situacao']==='ESTOQUE')$counts['estoque']++;
    $orderStats=$ready?catalogQuery($mysqli,"SELECT COUNT(*) AS abertas,COALESCE(SUM(CASE WHEN previsao<CURDATE() THEN 1 ELSE 0 END),0) AS atrasadas,COALESCE(SUM(CASE WHEN previsao IS NULL THEN 1 ELSE 0 END),0) AS sem_prazo FROM smartphone_ordens WHERE imei_aberto IS NOT NULL")[0]:['abertas'=>0,'atrasadas'=>0,'sem_prazo'=>0];
    $month=phoneFilters(['view'=>'servicos','data_inicio'=>date('Y-m-01'),'data_fim'=>date('Y-m-t')]);
    $monthly=$finance?phoneFinancialSummary($mysqli,$ready,$month):null;
    $isFinancial=$f['view']==='servicos';
    $total=0;$rows=[];$stats=null;$byType=[];$rank=[];$byStatus=[];
    if($isFinancial&&$finance){
        $stats=phoneFinancialSummary($mysqli,$ready,$f);$total=(int)$stats['registros'];
        $q=phoneWhere($f,true,$ready);
        $byType=catalogQuery($mysqli,'SELECT m.tipo_custo AS nome,COALESCE(SUM(m.valor),0) AS valor,COUNT(*) AS qtd'.phoneFinancialSource($mysqli,$ready).$q['where'].' GROUP BY m.tipo_custo ORDER BY valor DESC',$q['types'],$q['params']);
        if($ready)$rank=catalogQuery($mysqli,"SELECT COALESCE(NULLIF(o.assistencia,''),'Não identificada / legado') AS nome,COALESCE(SUM(m.valor),0) AS valor,COUNT(*) AS qtd".phoneFinancialSource($mysqli,$ready).$q['where']." GROUP BY COALESCE(NULLIF(o.assistencia,''),'Não identificada / legado') ORDER BY valor DESC LIMIT 8",$q['types'],$q['params']);
    }elseif(!$isFinancial&&$ready){
        $q=phoneWhere($f,false,$ready);
        $byStatus=catalogQuery($mysqli,'SELECT o.status,COUNT(*) AS qtd FROM smartphone_ordens o'.$q['where'].' GROUP BY o.status',$q['types'],$q['params']);
        $total=(int)array_sum(array_column($byStatus,'qtd'));
    }
    if($print&&$total>5000)throw new DomainException('A seleção excede 5.000 linhas. Reduza os filtros antes de imprimir.');
    $pages=max(1,(int)ceil($total/25));$f['pagina']=min($pages,$f['pagina']);
    $offset=$print?0:($f['pagina']-1)*25;$limit=$print?max(1,$total):25;
    if($isFinancial&&$finance)$rows=phoneFinancialRows($mysqli,$ready,$f,$limit,$offset);
    elseif(!$isFinancial&&$ready){
        $q=phoneWhere($f,false,$ready);
        $rows=catalogQuery($mysqli,'SELECT o.*,emp.nome AS empresa,d.modelo,m.valor AS valor_realizado FROM smartphone_ordens o LEFT JOIN empresas emp ON emp.id=o.id_empresa LEFT JOIN smartphone_cadastro d ON d.imei=o.imei LEFT JOIN manutencao_celular m ON m.id=o.id_manutencao'.$q['where'].' ORDER BY o.imei_aberto IS NULL,o.id DESC LIMIT '.$limit.' OFFSET '.$offset,$q['types'],$q['params']);
    }
    $companies=phoneOptions($mysqli,'empresas','Todas as empresas');
    $types=[''=>'Todos'];if($finance)foreach(phoneCostTypes($mysqli) as $type)$types[$type]=$type;
}catch(Throwable $e){
    if(!($e instanceof DomainException))error_log('Smartphones TIC [painel]: '.$e->getMessage());
    $error=$e instanceof DomainException?$e->getMessage():'Não foi possível consultar os smartphones. Verifique a estrutura do banco.';
}
phonePageStart('Smartphones e manutenções','','fa-mobile-screen');
?>
<header class="page-header"><?php catalogHeading('Smartphones e manutenções','Acompanhe aparelhos, assistências, prazos e custos realizados.','fa-mobile-screen'); ?><div class="cat-actions no-print"><a class="btn btn-secondary" href="smartphone_inventory.php"><i class="fas fa-mobile-screen"></i> Aparelhos</a><?php if($ready): ?><a class="btn btn-secondary" href="maintenance_entry.php?concluido=1"><i class="fas fa-receipt"></i> Registrar serviço</a><a class="btn btn-primary" href="maintenance_entry.php"><i class="fas fa-plus"></i> Abrir manutenção</a><?php endif ?></div></header>
<?php phoneFlash();if(!$ready)phoneMigrationNotice();if($error): ?><div class="alert alert-danger"><?= h($error) ?></div><a class="btn btn-secondary" href="maintenance_menu.php">Voltar</a><?php catalogFoot();exit;endif ?>
<?php if($print): ?><button type="button" class="btn btn-primary no-print" onclick="window.print()">Imprimir / salvar PDF</button><?php endif ?>
<div class="cat-metrics sm-metrics">
<?php phoneMetric('IMEIs acompanhados',catalogNum($counts['cadastro']),catalogNum($counts['historico']).' IMEI(s) apenas no histórico financeiro','fa-mobile-screen');
phoneMetric('Em estoque identificados',phoneStockReady($mysqli)?catalogNum($counts['estoque']):'—','IMEI / série de celulares e tablets cadastrados no estoque','fa-boxes-stacked');
phoneMetric('Em utilização confirmada',catalogNum($counts['em_uso']),catalogNum($counts['saida']).' saída(s) sem confirmação de uso','fa-users');
phoneMetric('Manutenções em andamento',$ready?catalogNum($orderStats['abertas']):'—','Ordens atuais, sem custo lançado','fa-wrench');
phoneMetric('Retornos atrasados',$ready?catalogNum($orderStats['atrasadas']):'—',catalogNum($orderStats['sem_prazo']).' ordem(ns) aberta(s) sem previsão','fa-clock');
phoneMetric('Serviços realizados · '.date('m/Y'),$monthly?catalogMoney($monthly['total']):'—',$monthly?catalogNum($monthly['registros']).' serviço(s) no mês · todas as empresas':'Serviços indisponíveis','fa-coins'); ?>
</div>
<?php if($counts['conflito']||$fleet['invalid_legacy']): ?><div class="alert alert-warning"><?= catalogNum($counts['conflito']) ?> IMEI(s) com vínculo de estoque/uso a conferir. <?= catalogNum($fleet['invalid_legacy']) ?> serviço(s) histórico(s) sem IMEI de 15 dígitos reconhecível; permanecem no relatório financeiro sem associação automática.</div><?php endif ?>
<p class="cat-muted">Posição atual dos aparelhos identificados. O estoque e as ordens são independentes: abrir manutenção não movimenta lote nem confirma que um aparelho saiu para um colaborador. Aparelhos sem IMEI/série registrada não são contados automaticamente.</p>
<nav class="sm-tabs no-print" aria-label="Visualização"><a class="<?= !$isFinancial?'active':'' ?>" href="maintenance_menu.php?view=ordens">Ordens de manutenção</a><a class="<?= $isFinancial?'active':'' ?>" href="maintenance_menu.php?view=servicos">Serviços realizados</a><a href="smartphone_inventory.php">Cadastro e histórico por IMEI</a></nav>
<form method="get" class="card cat-section sm-filters no-print">
<input type="hidden" name="view" value="<?= h($f['view']) ?>">
<div class="sm-grid">
<?php phoneInput('IMEI','imei',$f['imei'],'search',false,50);phoneInput('Responsável','responsavel',$f['responsavel'],'search');phoneSelect('Empresa','empresa',$companies,$f['empresa']);phoneInput('Chamado','ticket',$f['ticket'],'search',false,50);phoneInput('Assistência','assistencia',$f['assistencia'],'search',false,255,'list="assistencias"'); ?>
<?php if($isFinancial):phoneInput('Competência (MM-AAAA)','competencia',$f['competencia'],'text',false,7,'placeholder="12-2026"');phoneInput('Data inicial','data_inicio',$f['data_inicio'],'date');phoneInput('Data final','data_fim',$f['data_fim'],'date');phoneSelect('Tipo de custo','tipo_custo',$types,$f['tipo_custo']);else:phoneSelect('Status','status',[''=>'Todos','ABERTAS'=>'Ordens abertas','ATRASADAS'=>'Retornos atrasados']+PHONE_STATES,$f['status']);endif ?>
<div class="cat-actions"><button class="btn btn-primary" type="submit"><i class="fas fa-filter"></i> Filtrar</button><a class="btn btn-secondary" href="maintenance_menu.php?view=<?= h($f['view']) ?>">Limpar</a></div>
</div><?php phoneAssistDatalist($mysqli); ?>
<?php if($isFinancial): ?><p class="cat-muted" style="margin-top:9px">Competência prevalece sobre datas. Empresa, chamado e assistência estão disponíveis apenas para serviços vinculados a ordens novas; os registros antigos continuam nos totais gerais sem esses filtros.</p><?php endif ?>
</form>
<?php if($isFinancial&&$stats): ?>
<div class="cat-metrics"><?php phoneMetric('Custo dos filtros',catalogMoney($stats['total']),'Soma de serviços efetivamente registrados','fa-coins');phoneMetric('Serviços encontrados',catalogNum($stats['registros']),catalogNum($stats['sem_valor']??0).' serviço(s) sem valor conhecido','fa-list'); ?></div>
<div class="sm-columns">
<section class="card cat-section"><h2>Custos por tipo</h2><?php if(!$byType): ?><p class="cat-muted">Sem registros.</p><?php else:$max=max(0,...array_map(static fn($a)=>abs((float)$a['valor']),$byType));foreach($byType as $r): ?><div class="sm-ranking"><span><?= h($r['nome']??'Sem classificação') ?> · <?= catalogNum($r['qtd']) ?> serviço(s)</span><strong><?= catalogMoney($r['valor']) ?></strong></div><div class="sm-bar"><i style="width:<?= $max?abs((float)$r['valor'])/$max*100:0 ?>%"></i></div><?php endforeach;endif ?></section>
<section class="card cat-section"><h2>Ranking de gastos por assistência</h2><?php if(!$rank): ?><p class="cat-muted">Nenhuma assistência identificada nos filtros.</p><?php else:$max=max(0,...array_map(static fn($a)=>abs((float)$a['valor']),$rank));foreach($rank as $r): ?><div class="sm-ranking"><span><?= h($r['nome']) ?> · <?= catalogNum($r['qtd']) ?> serviço(s)</span><strong><?= catalogMoney($r['valor']) ?></strong></div><div class="sm-bar"><i style="width:<?= $max?abs((float)$r['valor'])/$max*100:0 ?>%"></i></div><?php endforeach;endif ?></section>
</div>
<?php elseif(!$isFinancial&&$byStatus): ?><section class="card cat-section"><h2>Ordens por situação</h2><div class="cat-info"><?php foreach($byStatus as $r): ?><div><?php phoneBadge($r['status']); ?><strong><?= catalogNum($r['qtd']) ?></strong></div><?php endforeach ?></div></section><?php endif ?>
<section class="card cat-section"><div class="sm-section-head"><div><h2><?= $isFinancial?'Serviços realizados':'Ordens de manutenção' ?></h2><p class="cat-muted"><?= catalogNum($total) ?> registro(s)</p></div><div class="cat-actions no-print"><?php if($isFinancial&&$finance): ?><a class="btn btn-secondary" href="<?= h(phoneUrl('maintenance_export.php',$f)) ?>"><i class="fas fa-file-csv"></i> Exportar CSV</a><?php endif ?><a class="btn btn-secondary" href="<?= h(phoneUrl('maintenance_menu.php',$f,['imprimir'=>'1','pagina'=>1])) ?>" target="_blank" rel="noopener"><i class="fas fa-print"></i> Imprimir / PDF</a></div></div>
<?php if(!$rows): ?><p class="sm-empty">Nenhum registro encontrado.</p><?php elseif(!$isFinancial): ?>
<div class="sm-table"><table class="data-table"><thead><tr><th>Ordem / abertura</th><th>IMEI / responsável</th><th>Serviço / chamado</th><th>Empresa / assistência</th><th>Status</th><th>Previsão</th><th>Orçamento</th><th>Valor realizado</th><th class="no-print">Ações</th></tr></thead><tbody>
<?php foreach($rows as $r): ?><tr><td><strong>#<?= (int)$r['id'] ?></strong><div class="cat-muted"><?= catalogDate($r['data_abertura']) ?></div></td><td><a class="cat-link sm-imei" href="smartphone_device.php?imei=<?= rawurlencode($r['imei']) ?>"><?= h($r['imei']) ?></a><div><?= h($r['responsavel']) ?></div><div class="cat-muted"><?= h($r['modelo']??'') ?></div></td><td><?= h($r['descricao']) ?><div class="cat-muted"><?= h($r['ticket']?:'Sem chamado') ?></div></td><td><?= h($r['empresa']??'—') ?><div class="cat-muted"><?= h($r['assistencia']?:'—') ?></div></td><td><?php phoneBadge($r['status']); ?></td><td><?= catalogDate($r['previsao']) ?><?php if(phoneIsOpen($r['status'])&&$r['previsao']&&$r['previsao']<date('Y-m-d')): ?><div class="sm-warning">Atrasada</div><?php endif ?></td><td><?= catalogMoney($r['valor_orcamento']) ?></td><td><?= catalogMoney($r['valor_realizado']) ?></td><td class="no-print"><a class="btn btn-secondary btn-sm" href="maintenance_details.php?id=<?= (int)$r['id'] ?>">Acompanhar</a></td></tr><?php endforeach ?>
</tbody></table></div>
<?php else: ?>
<div class="sm-table"><table class="data-table"><thead><tr><th>Data / ID</th><th>Serviço</th><th>IMEI / responsável</th><th>Empresa / assistência</th><th>Chamado</th><th>Tipo de custo</th><th>Valor</th><th>NF</th><th class="no-print">Ações</th></tr></thead><tbody>
<?php foreach($rows as $r): $imei=phoneMaybeImei($r['imei']); ?><tr><td><?= catalogDate($r['data_servico']) ?><div class="cat-muted">#<?= (int)$r['id'] ?></div></td><td><?= h($r['descricao_servico']) ?></td><td><?php if($imei): ?><a class="cat-link sm-imei" href="smartphone_device.php?imei=<?= rawurlencode($imei) ?>"><?= h($r['imei']) ?></a><?php else: ?><span class="sm-imei"><?= h($r['imei']) ?></span><?php endif ?><div><?= h($r['responsavel']) ?></div></td><td><?= h($r['empresa']??'Não informada') ?><div class="cat-muted"><?= h($r['assistencia']??'Legado / não informada') ?></div></td><td><?= h($r['ticket']??'—') ?></td><td><?= h($r['tipo_custo']) ?></td><td><strong><?= catalogMoney($r['valor']) ?></strong></td><td><?php phoneNf($r['nota_fiscal']); ?></td><td class="no-print"><div class="cat-actions"><?php if($r['id_ordem']): ?><a class="btn btn-secondary btn-sm" href="maintenance_details.php?id=<?= (int)$r['id_ordem'] ?>">Ordem #<?= (int)$r['id_ordem'] ?></a><?php endif ?><?php if($ready&&catalogAdmin()): ?><a class="btn btn-secondary btn-sm" href="maintenance_entry.php?id=<?= (int)$r['id'] ?>">Corrigir</a><?php endif ?></div></td></tr><?php endforeach ?>
</tbody></table></div>
<?php endif ?>
<?php if(!$print&&$total): ?><nav class="cat-paging no-print"><span class="cat-muted">Página <?= $f['pagina'] ?> de <?= $pages ?></span><div class="cat-actions"><?php if($f['pagina']>1): ?><a class="btn btn-secondary btn-sm" href="<?= h(phoneUrl('maintenance_menu.php',$f,['pagina'=>$f['pagina']-1])) ?>">Anterior</a><?php endif ?><?php if($f['pagina']<$pages): ?><a class="btn btn-secondary btn-sm" href="<?= h(phoneUrl('maintenance_menu.php',$f,['pagina'=>$f['pagina']+1])) ?>">Próxima</a><?php endif ?></div></nav><?php endif ?>
</section>
<?php catalogFoot(); ?>
