<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/smartphone_rules.php');
require_once(__DIR__.'/smartphone_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if(!$id||!phonePrepare($mysqli,false)){http_response_code(404);exit('Ordem indisponível.');}
$o=phoneOrder($mysqli,(int)$id);
if(!$o){http_response_code(404);exit('Ordem não encontrada.');}
$ledger=$o['id_manutencao']?phoneLedgerSelect($mysqli,false,(int)$o['id_manutencao'])[0]??null:null;
$history=catalogQuery($mysqli,'SELECT * FROM smartphone_historico WHERE id_ordem=? ORDER BY id DESC LIMIT 100','i',[$id]);
$open=phoneIsOpen($o['status']);$late=$open&&$o['previsao']&&$o['previsao']<date('Y-m-d');
$empresas=phoneOptions($mysqli,'empresas');
phonePageStart('Ordem #'.$id,'','fa-screwdriver-wrench');
?>
<header class="page-header"><?php catalogHeading('Ordem de manutenção #'.$id,'IMEI '.$o['imei'].' · '.$o['descricao'],'fa-screwdriver-wrench'); ?><div class="cat-actions"><a class="btn btn-secondary" href="maintenance_menu.php"><i class="fas fa-arrow-left"></i> Manutenções</a><a class="btn btn-secondary" href="smartphone_device.php?imei=<?= rawurlencode($o['imei']) ?>"><i class="fas fa-mobile-screen"></i> Aparelho</a><?php if($ledger&&catalogAdmin()): ?><a class="btn btn-secondary" href="maintenance_entry.php?id=<?= (int)$ledger['id'] ?>">Corrigir serviço</a><?php endif ?></div></header>
<?php phoneFlash();if($late): ?><div class="alert alert-warning">Prazo de retorno vencido em <?= catalogDate($o['previsao']) ?>.</div><?php endif ?>
<div class="cat-metrics sm-metrics"><?php phoneMetric('Status',phoneStatus($o['status']),$late?'Previsão vencida':'Abertura em '.catalogDate($o['data_abertura']),'fa-wrench');phoneMetric('Orçamento',catalogMoney($o['valor_orcamento']),'Estimativa, não contabilizada','fa-file-invoice-dollar');phoneMetric('Valor efetivo',$ledger?catalogMoney($ledger['valor']):'—',$ledger?'Serviço #'.$ledger['id']:'Nenhum custo lançado','fa-coins');phoneMetric('Previsão de retorno',catalogDate($o['previsao']),$o['data_recebimento']?'Recebido em '.catalogDate($o['data_recebimento']):'Data informada pela assistência','fa-calendar'); ?></div>
<section class="card cat-section">
    <div class="sm-section-head"><h2>Etapas da manutenção</h2><?php phoneBadge($o['status']); ?></div>
    <?php $steps=['ABERTA','ENVIADA','AGUARDANDO_ORCAMENTO','APROVADA','EM_REPARO','RECEBIDA','FINALIZADA'];$seen=[];foreach($history as $hrow){$d=json_decode((string)$hrow['dados_depois'],true);if(isset($d['ordem']['status']))$seen[$d['ordem']['status']]=true;} ?>
    <div class="sm-progress"><?php foreach($steps as $step): ?><div class="sm-step <?= $step===$o['status']?'current':(isset($seen[$step])?'done':'') ?>"><span class="sm-step-dot"><i class="fas <?= isset($seen[$step])?'fa-check':'fa-circle' ?>"></i></span><span><?= h(phoneStatus($step)) ?></span></div><?php endforeach ?></div>
    <p class="cat-muted">Somente etapas efetivamente registradas são marcadas. Reparos em garantia ou devoluções sem reparo podem dispensar orçamento.</p>
    <div class="cat-info"><?php phoneFact('Empresa',$empresas[$o['id_empresa']]??'—');phoneFact('Responsável',$o['responsavel']);phoneFact('Chamado',$o['ticket']);phoneFact('Assistência',$o['assistencia']);phoneFact('Enviado em',catalogDate($o['data_envio']));phoneFact('Recebido em',catalogDate($o['data_recebimento']));phoneFact('Encerrado em',catalogDate($o['data_finalizacao']));phoneFact('Aberto por',$o['usuario_nome']); ?></div>
    <?php if($o['observacao']): ?><p class="cat-pre"><?= h($o['observacao']) ?></p><?php endif ?>
    <?php if($ledger): ?><div class="sm-actual"><strong>Serviço realizado #<?= (int)$ledger['id'] ?></strong><span><?= catalogDate($ledger['data_servico']) ?> · <?= h($ledger['tipo_custo']) ?> · <?= catalogMoney($ledger['valor']) ?></span><?php phoneNf($ledger['nota_fiscal']); ?></div><?php elseif($o['status']==='FINALIZADA'): ?><div class="alert alert-warning">Serviço vinculado não localizado. Confira o histórico financeiro.</div><?php endif ?>
</section>
<?php if($open): ?>
<form method="post" action="maintenance_entry_form.php" enctype="multipart/form-data">
<input type="hidden" name="csrf_token" value="<?= h(catalogCsrf()) ?>"><input type="hidden" name="action" value="update_order"><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="versao" value="<?= (int)$o['versao'] ?>">
<section class="card cat-section"><h2>Atualizar acompanhamento</h2>
<div class="sm-grid"><?php phoneSelect('Próximo status','status',[$o['status']=>phoneStatus($o['status']).' (manter)']+array_intersect_key(PHONE_STATES,array_flip(phoneNext($o['status']))),$o['status'],true);phoneSelect('Empresa','id_empresa',$empresas,$o['id_empresa']);phoneInput('Responsável','responsavel',$o['responsavel'],'text',true);phoneInput('Chamado','ticket',$o['ticket'],'text',false,50);phoneInput('Descrição','descricao',$o['descricao'],'text',true);phoneInput('Assistência','assistencia',$o['assistencia'],'text',false,255,'list="assistencias"');phoneInput('Previsão de retorno','previsao',$o['previsao'],'date',false,10);phoneInput('Valor do orçamento (R$)','valor_orcamento',$o['valor_orcamento']===null?'':number_format((float)$o['valor_orcamento'],2,',','.'),'text',false,20,'inputmode="decimal"');phoneTextarea('Observações','observacao',$o['observacao']);phoneTextarea('Justificativa / atualização de atendimento','justificativa','',true); ?></div>
<?php phoneAssistDatalist($mysqli); ?>
</section>
<?php if(in_array('FINALIZADA',phoneNext($o['status']),true)): ?><section class="card cat-section" id="financeBox" hidden><h2>Finalização financeira</h2><p class="cat-muted">Informe o custo efetivamente realizado, não o orçamento. Ao finalizar, o serviço será registrado uma única vez.</p><fieldset id="financeFields" disabled><?php phoneFinanceFields($mysqli); ?></fieldset><label class="sm-confirm"><input type="checkbox" id="confirmFinance" name="confirm_finance" value="1" disabled> Conferi os dados e autorizo o lançamento financeiro.</label></section><script>document.addEventListener('DOMContentLoaded',()=>{const status=document.getElementById('status'),box=document.getElementById('financeBox'),fields=document.getElementById('financeFields'),ck=document.getElementById('confirmFinance');function sync(){const on=status.value==='FINALIZADA';box.hidden=!on;fields.disabled=!on;ck.disabled=!on;ck.required=on;if(!on)ck.checked=false;}status.addEventListener('change',sync);sync();});</script><?php endif ?>
<div class="cat-actions sm-actions"><button class="btn btn-primary" type="submit"><i class="fas fa-check"></i> Salvar atualização</button></div>
</form>
<?php endif ?>
<section class="card cat-section"><h2>Histórico de acompanhamento</h2><?php phoneHistory($history); ?></section>
<?php catalogFoot(); ?>
