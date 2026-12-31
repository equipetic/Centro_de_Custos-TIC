<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/smartphone_rules.php');
require_once(__DIR__.'/smartphone_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$ready=phonePrepare($mysqli,true);
$edit=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0;
$direct=!$edit&&($_GET['concluido']??'')==='1';
if($edit&&!catalogAdmin()){http_response_code(403);exit('Acesso restrito a administradores.');}
$ledger=null;$linked=null;$prefill=null;$imei='';
if($ready&&$edit){
    $ledger=phoneLedgerSelect($mysqli,false,$edit)[0]??null;
    if(!$ledger){http_response_code(404);exit('Serviço não encontrado.');}
    $linked=catalogQuery($mysqli,'SELECT id,imei FROM smartphone_ordens WHERE id_manutencao=?','i',[$edit])[0]??null;
    $imei=(string)$ledger['imei'];
}elseif($ready&&isset($_GET['imei'])){
    $imei=phoneMaybeImei($_GET['imei'])??'';
    if($imei!=='')$prefill=phoneDevice($mysqli,$imei);
}
$title=$edit?'Corrigir serviço realizado':($direct?'Registrar serviço realizado':'Abrir manutenção');
phonePageStart($title,'','fa-screwdriver-wrench');
?>
<header class="page-header"><?php catalogHeading($title,$edit?'Registre a correção e preserve o histórico original.':($direct?'Para serviços já concluídos, sem refazer as etapas de acompanhamento.':'Registre o aparelho e acompanhe o reparo até a finalização.'),'fa-screwdriver-wrench'); ?><div class="cat-actions"><a class="btn btn-secondary" href="maintenance_menu.php"><i class="fas fa-arrow-left"></i> Manutenções</a></div></header>
<?php phoneFlash();if(!$ready):phoneMigrationNotice();catalogFoot();exit;endif ?>
<form action="maintenance_entry_form.php" method="post" enctype="multipart/form-data" class="sm-form">
<input type="hidden" name="csrf_token" value="<?= h(catalogCsrf()) ?>">
<input type="hidden" name="action" value="<?= $edit?'edit_ledger':($direct?'direct':'open') ?>">
<?php if($edit): ?><input type="hidden" name="id" value="<?= $edit ?>"><input type="hidden" name="snapshot" value="<?= h(hash('sha256',phoneJson($ledger))) ?>"><?php else: ?><input type="hidden" name="token" value="<?= h(bin2hex(random_bytes(32))) ?>"><?php endif ?>
<section class="card cat-section"><div class="sm-section-head"><h2>Identificação do serviço</h2><?php if(!$edit): ?><a class="cat-link" href="maintenance_entry.php<?= $direct?($imei?'?imei='.rawurlencode($imei):''):'?concluido=1'.($imei?'&imei='.rawurlencode($imei):'') ?>"><?= $direct?'Abrir ordem em vez de registrar custo':'Serviço já realizado?' ?></a><?php endif ?></div>
<div class="sm-grid">
<?php phoneInput('IMEI','imei',$imei,'text',true,$edit?50:25,$linked?'readonly':'inputmode="numeric" placeholder="15 dígitos"');phoneInput('Responsável pelo aparelho','responsavel',$ledger['responsavel']??$prefill['responsavel']??'','text',true);phoneInput('Descrição do serviço','descricao',$ledger['descricao_servico']??'','text',true); ?>
<?php if(!$edit): ?>
<?php phoneSelect('Empresa','id_empresa',phoneOptions($mysqli,'empresas'),$prefill['id_empresa']??null);phoneInput('Chamado Movidesk','ticket','','text',false,50);phoneInput('Assistência técnica','assistencia','','text',false,255,'list="assistencias" placeholder="Nome da assistência"'); ?>
<?php if(!$direct):phoneInput('Data de abertura','data_abertura',date('Y-m-d'),'date',true,10);phoneInput('Previsão de retorno','previsao','','date',false,10);endif ?>
<?php phoneTextarea('Observações da ordem','observacao'); ?>
<?php endif ?>
</div>
<?php if(!$edit):phoneAssistDatalist($mysqli);endif ?>
</section>
<?php if($direct||$edit): ?><section class="card cat-section"><h2>Serviço e custo efetivo</h2><?php phoneFinanceFields($mysqli,$ledger);if($edit)phoneTextarea('Motivo da correção','justificativa','',true); ?></section><?php else: ?><div class="alert alert-info">A abertura, o orçamento e o reparo não alteram os custos nem o estoque. O lançamento financeiro ocorre somente após o recebimento e a finalização.</div><?php endif ?>
<div class="cat-actions sm-actions"><a class="btn btn-secondary" href="maintenance_menu.php">Cancelar</a><button class="btn btn-primary" type="submit"><i class="fas fa-check"></i> <?= $edit?'Salvar correção':($direct?'Registrar serviço':'Abrir ordem') ?></button></div>
</form>
<?php catalogFoot(); ?>
