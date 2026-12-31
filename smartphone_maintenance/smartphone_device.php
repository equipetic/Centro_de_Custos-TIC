<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/smartphone_rules.php');
require_once(__DIR__.'/smartphone_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
try{$imei=phoneImei($_GET['imei']??'');}catch(DomainException $e){http_response_code(422);exit(h($e->getMessage()));}
$ready=phonePrepare($mysqli,true);
$cad=$ready?phoneDevice($mysqli,$imei):null;
$stock=array_values(array_filter(phoneStockRows($mysqli),static fn($s)=>phoneMaybeImei($s['numero_serie'])===$imei));
$orders=$ready?catalogQuery($mysqli,'SELECT o.*,m.valor AS valor_realizado FROM smartphone_ordens o LEFT JOIN manutencao_celular m ON m.id=o.id_manutencao WHERE o.imei=? ORDER BY o.id DESC','s',[$imei]):[];
$open=null;foreach($orders as $o)if(phoneIsOpen($o['status'])){$open=$o;break;}
$services=[];$total=['valor'=>0,'qtd'=>0,'sem_valor'=>0];$hist=[];
if(ticTabelaExiste($mysqli,'manutencao_celular')){
    $expr=phoneLedgerImeiExpr('m.imei');$from=phoneFinancialSource($mysqli,$ready);
    $extra=$ready?'o.id AS id_ordem,o.assistencia,o.ticket':'NULL AS id_ordem,NULL AS assistencia,NULL AS ticket';
    $services=catalogQuery($mysqli,'SELECT m.id,m.descricao_servico,m.responsavel,m.data_servico,m.valor,m.tipo_custo,m.nota_fiscal,'.$extra.$from.' WHERE '.$expr.'=? ORDER BY m.data_servico DESC,m.id DESC LIMIT 100','s',[$imei]);
    $total=catalogQuery($mysqli,'SELECT COALESCE(SUM(m.valor),0) AS valor,COUNT(*) AS qtd,SUM(CASE WHEN m.valor IS NULL THEN 1 ELSE 0 END) AS sem_valor FROM manutencao_celular m WHERE '.$expr.'=?','s',[$imei])[0];
}
if($ready)$hist=catalogQuery($mysqli,'SELECT * FROM smartphone_historico WHERE imei=? ORDER BY id DESC LIMIT 100','s',[$imei]);
$d=['imei'=>$imei,'cadastro'=>$cad,'estoque'=>$stock,'historico'=>(int)$total['qtd'],'ordem'=>$open];
$status=(!$cad&&!$stock&&!$total['qtd']&&!$orders)?'NAO_CONFIRMADO':phoneDeviceStatus($d);
$s=count($stock)===1?$stock[0]:null;$model=($cad['modelo']??'')?:($s['nome']??'Não informado');
phonePageStart('Aparelho '.$imei,'','fa-mobile-screen');
?>
<header class="page-header"><?php catalogHeading($model,'IMEI '.$imei,'fa-mobile-screen'); ?><div class="cat-actions"><a class="btn btn-secondary" href="smartphone_inventory.php"><i class="fas fa-arrow-left"></i> Aparelhos</a><?php if($open): ?><a class="btn btn-primary" href="maintenance_details.php?id=<?= (int)$open['id'] ?>">Acompanhar ordem #<?= (int)$open['id'] ?></a><?php elseif($ready): ?><a class="btn btn-primary" href="maintenance_entry.php?imei=<?= rawurlencode($imei) ?>"><i class="fas fa-plus"></i> Abrir manutenção</a><?php endif ?></div></header>
<?php phoneFlash();if(!$ready)phoneMigrationNotice(); ?>
<div class="cat-metrics"><?php phoneMetric('Situação',phoneDeviceStatusLabel($status),'Estoque e acompanhamento são fontes distintas','fa-mobile-screen');phoneMetric('Serviços realizados',catalogNum($total['qtd']),'Histórico pelo IMEI informado','fa-wrench');phoneMetric('Custo acumulado',catalogMoney($total['valor']),catalogNum($total['sem_valor']??0).' serviço(s) sem valor conhecido','fa-coins');phoneMetric('Garantia até',catalogDate($cad['garantia_ate']??null),empty($cad['garantia_ate'])?'Não informada':($cad['garantia_ate']<date('Y-m-d')?'Prazo informado vencido':'Prazo informado vigente'),'fa-shield-halved'); ?></div>
<?php if($status==='CONFLITO'): ?><div class="alert alert-warning">Há vínculos conflitantes de estoque/uso. Confira os cadastros antes de confirmar a situação.</div><?php endif ?>
<?php if(!$cad&&!$stock): ?><div class="alert alert-info">Este IMEI ainda não tem cadastro complementar nem vínculo identificado no estoque. O histórico, se existente, não confirma a posse atual do aparelho.</div><?php endif ?>
<div class="sm-columns">
<section class="card cat-section"><h2>Cadastro complementar</h2>
<?php if($ready): ?><form method="post" action="maintenance_entry_form.php">
<input type="hidden" name="action" value="save_device"><input type="hidden" name="csrf_token" value="<?= h(catalogCsrf()) ?>"><input type="hidden" name="imei" value="<?= h($imei) ?>"><input type="hidden" name="versao" value="<?= (int)($cad['versao']??0) ?>">
<div class="sm-grid"><?php phoneInput('Modelo','modelo',$cad['modelo']??$s['nome']??'');phoneSelect('Empresa','id_empresa',phoneOptions($mysqli,'empresas'),$cad['id_empresa']??null);phoneSelect('Setor','id_setor',phoneOptions($mysqli,'setores'),$cad['id_setor']??null);phoneInput('Colaborador responsável','responsavel',$cad['responsavel']??'');phoneSelect('Situação de utilização','situacao_uso',PHONE_USAGE,$cad['situacao_uso']??'NAO_CONFIRMADO',true);phoneInput('Garantia até','garantia_ate',$cad['garantia_ate']??'','date');phoneTextarea('Observações','observacao',$cad['observacao']??'');phoneTextarea('Motivo da atualização','justificativa','',true); ?></div>
<p class="cat-muted">Confirme o uso apenas após verificar a posse com o colaborador. O cadastro não altera o saldo, o lote ou o histórico de saídas do estoque.</p><div class="cat-actions sm-actions"><button class="btn btn-primary" type="submit"><i class="fas fa-save"></i> Salvar cadastro</button></div></form><?php else: ?><p class="cat-muted">Cadastro indisponível até a migração.</p><?php endif ?>
</section>
<section class="card cat-section"><h2>Vínculos de estoque</h2>
<?php if(!$stock): ?><p class="cat-muted">Nenhum registro de celular/tablet com este IMEI encontrado no estoque identificado.</p><?php else:foreach($stock as $r): ?>
<div class="sm-stock-card"><strong><?= h(rotuloProduto($r)) ?></strong><p class="cat-muted"><?= h($r['empresa']??'—') ?> · Lote #<?= (int)$r['id_lote'] ?> · <?= h($r['situacao']) ?></p><p>Valor unitário do lote: <strong><?= catalogMoney($r['valor_unitario']) ?></strong></p><?php if($r['ultimo_responsavel']): ?><p class="cat-muted">Última saída registrada: <?= h($r['ultimo_responsavel']) ?> · <?= catalogDate($r['ultima_saida']) ?> · <?= h($r['ultimo_ticket']??'') ?> · <?= h($r['empresa_saida']??'') ?></p><?php endif ?><?php if($r['id_empresa']): ?><a class="cat-link" href="../product/product_stock_details.php?empresa=<?= (int)$r['id_empresa'] ?>&amp;produto=<?= (int)$r['id_produto'] ?>">Consultar lote e estoque</a><?php endif ?></div>
<?php endforeach;endif ?>
<h2 style="margin-top:16px">Referência de custo do aparelho</h2>
<div class="cat-info"><?php phoneFact('Manutenções acumuladas',catalogMoney($total['valor']));phoneFact('Valor registrado no lote vinculado',$s?catalogMoney($s['valor_unitario']):'—'); ?></div>
<p class="cat-muted">Compare os custos de manutenção com uma cotação atual de substituição. O preço do lote é histórico e não representa automaticamente o custo atual de um novo aparelho.</p>
</section></div>
<section class="card cat-section"><h2>Ordens de manutenção</h2><?php if(!$orders): ?><p class="cat-muted">Nenhuma ordem registrada nesta versão.</p><?php else: ?><div class="sm-table"><table class="data-table"><thead><tr><th>Ordem</th><th>Data</th><th>Descrição</th><th>Assistência</th><th>Status</th><th>Orçamento</th><th>Valor efetivo</th></tr></thead><tbody><?php foreach($orders as $o): ?><tr><td><a class="cat-link" href="maintenance_details.php?id=<?= (int)$o['id'] ?>">#<?= (int)$o['id'] ?></a></td><td><?= catalogDate($o['data_abertura']) ?></td><td><?= h($o['descricao']) ?></td><td><?= h($o['assistencia']?:'—') ?></td><td><?php phoneBadge($o['status']); ?></td><td><?= catalogMoney($o['valor_orcamento']) ?></td><td><?= catalogMoney($o['valor_realizado']) ?></td></tr><?php endforeach ?></tbody></table></div><?php endif ?></section>
<section class="card cat-section"><div class="sm-section-head"><div><h2>Serviços realizados por IMEI</h2><p class="cat-muted">Até 100 serviços mais recentes. O custo acumulado considera todos os serviços identificados.</p></div><a class="btn btn-secondary btn-sm" href="maintenance_menu.php?view=servicos&amp;imei=<?= rawurlencode($imei) ?>">Relatório completo</a></div><?php if(!$services): ?><p class="cat-muted">Nenhum serviço encontrado.</p><?php else: ?><div class="sm-table"><table class="data-table"><thead><tr><th>Data / ID</th><th>Descrição</th><th>Responsável</th><th>Assistência</th><th>Tipo de custo</th><th>Valor</th><th>NF</th><th>Ações</th></tr></thead><tbody><?php foreach($services as $r): ?><tr><td><?= catalogDate($r['data_servico']) ?> · #<?= (int)$r['id'] ?></td><td><?= h($r['descricao_servico']) ?></td><td><?= h($r['responsavel']) ?></td><td><?= h($r['assistencia']??'Não informada') ?></td><td><?= h($r['tipo_custo']) ?></td><td><?= catalogMoney($r['valor']) ?></td><td><?php phoneNf($r['nota_fiscal']); ?></td><td><?php if($r['id_ordem']): ?><a class="cat-link" href="maintenance_details.php?id=<?= (int)$r['id_ordem'] ?>">Ordem #<?= (int)$r['id_ordem'] ?></a><?php endif ?><?php if($ready&&catalogAdmin()): ?> <a class="btn btn-secondary btn-sm" href="maintenance_entry.php?id=<?= (int)$r['id'] ?>">Corrigir</a><?php endif ?></td></tr><?php endforeach ?></tbody></table></div><?php endif ?></section>
<section class="card cat-section"><h2>Histórico de alterações</h2><?php phoneHistory($hist); ?></section>
<?php catalogFoot(); ?>
