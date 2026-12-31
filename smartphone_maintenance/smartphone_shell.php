<?php
require_once(__DIR__.'/../product/catalog_shell.php');
function phoneMetric(string $label,string $value,string $note,string $icon): void { ?>
<div class="cat-metric"><div class="cat-metric-top"><?= h($label) ?><i class="fas <?= h($icon) ?>" aria-hidden="true"></i></div><strong><?= h($value) ?></strong><span class="cat-muted"><?= h($note) ?></span></div><?php }
function phoneInput(string $label,string $name,$value='',string $type='text',bool $required=false,int $max=255,string $attrs=''): void { ?>
<div><label class="form-label" for="<?= h($name) ?>"><?= h($label) ?><?= $required?' *':'' ?></label><input class="form-control" id="<?= h($name) ?>" name="<?= h($name) ?>" type="<?= h($type) ?>" value="<?= h($value??'') ?>" maxlength="<?= $max ?>" <?= $required?'required':'' ?> <?= $attrs ?>></div><?php }
function phoneSelect(string $label,string $name,array $options,$selected=null,bool $required=false): void { ?>
<div><label class="form-label" for="<?= h($name) ?>"><?= h($label) ?><?= $required?' *':'' ?></label><select class="form-control" name="<?= h($name) ?>" id="<?= h($name) ?>" <?= $required?'required':'' ?>><?php foreach($options as $v=>$t): ?><option value="<?= h($v) ?>" <?= (string)$selected===(string)$v?'selected':'' ?>><?= h($t) ?></option><?php endforeach ?></select></div><?php }
function phoneTextarea(string $label,string $name,$value='',bool $required=false): void { ?>
<div class="sm-wide"><label class="form-label" for="<?= h($name) ?>"><?= h($label) ?><?= $required?' *':'' ?></label><textarea class="form-control" id="<?= h($name) ?>" name="<?= h($name) ?>" maxlength="4000" rows="3" <?= $required?'required':'' ?>><?= h($value??'') ?></textarea></div><?php }
function phoneOptions(mysqli $db,string $table,string $empty='Não informado'): array {
    if(!in_array($table,['empresas','setores','fornecedores'],true))throw new LogicException('Cadastro inválido.');
    $options=[''=>$empty];foreach(catalogQuery($db,'SELECT id,nome,ativo FROM '.$table.' ORDER BY nome') as $r)$options[$r['id']]=$r['nome'].((int)$r['ativo']?'':' (inativo)');
    return $options;
}
function phoneAssistDatalist(mysqli $db): void { ?>
<datalist id="assistencias"><?php foreach(catalogQuery($db,'SELECT nome FROM fornecedores WHERE ativo=1 ORDER BY nome') as $r): ?><option value="<?= h($r['nome']) ?>"></option><?php endforeach ?></datalist><?php }
function phoneBadge(string $status,bool $device=false): void {
    $good=in_array($status,['FINALIZADA','ESTOQUE','EM_USO'],true);$warn=in_array($status,['CANCELADA','INATIVO','CONFLITO','ATRASADAS','AGUARDANDO_ORCAMENTO'],true);
    ?><span class="cat-badge <?= $good?'active':($warn?'warning':'') ?>"><?= h($device?phoneDeviceStatusLabel($status):phoneStatus($status)) ?></span><?php
}
function phoneNf($value): void {
    $name=basename(str_replace('\\','/',(string)$value));
    if($name!==''&&is_file(__DIR__.'/../uploads/'.$name)): ?><a class="cat-link" href="../nota_fiscal.php?arquivo=<?= rawurlencode($name) ?>" target="_blank" rel="noopener"><i class="fas fa-file-invoice"></i> Consultar NF</a><?php elseif($name!==''): ?><span class="cat-muted">Anexo indisponível</span><?php else: ?>—<?php endif;
}
function phoneFact(string $label,$value): void { ?><div><span class="cat-muted"><?= h($label) ?></span><strong><?= h($value===null||$value===''?'—':$value) ?></strong></div><?php }
function phoneFinanceFields(mysqli $db,?array $ledger=null): void {
    $options=[''=>'Selecione'];foreach(phoneCostTypes($db) as $v)$options[$v]=$v;
    if($ledger&&$ledger['tipo_custo']!==null)$options[$ledger['tipo_custo']]=$ledger['tipo_custo'];
    ?>
    <div class="sm-grid"><?php phoneInput('Data do serviço','data_servico',$ledger['data_servico']??date('Y-m-d'),'date',true,10);phoneInput('Valor efetivo (R$)','valor',isset($ledger['valor'])?number_format((float)$ledger['valor'],2,',','.'):'','text',true,20,'inputmode="decimal" placeholder="0,00"');phoneSelect('Tipo de custo','tipo_custo',$options,$ledger['tipo_custo']??'',true); ?>
    <div class="sm-wide"><label class="form-label" for="nota_fiscal">Nota fiscal (PDF, JPG ou PNG, até 2 MB)</label><input id="nota_fiscal" type="file" name="nota_fiscal" accept=".pdf,.jpg,.jpeg,.png" class="form-control"><?php if($ledger): ?><p class="cat-muted">Anexo atual: <?php phoneNf($ledger['nota_fiscal']); ?></p><?php endif ?><p class="cat-muted">Obrigatória quando houver custo. Serviços sem cobrança exigem justificativa financeira.</p></div>
    <?php phoneTextarea('Observação financeira','observacao_financeira',$ledger['observacao']??''); ?></div>
    <?php
}
function phoneHistory(array $events): void {
    if(!$events){echo '<p class="cat-muted">Nenhum histórico registrado nesta versão.</p>';return;}
    foreach($events as $ev){
        $a=json_decode((string)$ev['dados_antes'],true);$d=json_decode((string)$ev['dados_depois'],true);
        $after=$d['ordem']??$d['servico']??$d;$before=$a['ordem']??$a['servico']??$a;
        $fields=['status'=>'Status','responsavel'=>'Responsável','ticket'=>'Chamado','descricao'=>'Descrição','descricao_servico'=>'Descrição','assistencia'=>'Assistência','previsao'=>'Previsão','valor_orcamento'=>'Orçamento','valor'=>'Valor efetivo','tipo_custo'=>'Tipo de custo','nota_fiscal'=>'Anexo NF','data_servico'=>'Data do serviço','data_abertura'=>'Abertura','id_empresa'=>'Empresa (ID)','id_setor'=>'Setor (ID)','modelo'=>'Modelo','situacao_uso'=>'Situação de uso','garantia_ate'=>'Garantia','observacao'=>'Observação','imei'=>'IMEI'];
        ?><article class="sm-history"><div class="sm-history-top"><strong><?= h(str_replace('_',' ',$ev['evento'])) ?></strong><span class="cat-muted"><?= h($ev['usuario_nome']) ?> · <?= h(date('d/m/Y H:i',strtotime($ev['criado_em']))) ?></span></div><?php if($ev['justificativa']): ?><p class="cat-pre"><?= h($ev['justificativa']) ?></p><?php endif ?>
        <?php if(is_array($after)): ?><details><summary>Dados registrados / alterações</summary><dl><?php foreach($fields as $key=>$label): if(!array_key_exists($key,$after)||($before[$key]??null)===$after[$key])continue; ?><dt><?= h($label) ?></dt><dd><?php if($before!==null&&array_key_exists($key,$before)): ?><?= h($before[$key]??'—') ?> → <?php endif ?><?= h($after[$key]??'—') ?></dd><?php endforeach ?></dl><?php if(is_array($d['servico']??null)&&isset($d['ordem'])): ?><p>Valor efetivo registrado: <strong><?= catalogMoney($d['servico']['valor']??null) ?></strong> · <?= h($d['servico']['tipo_custo']??'') ?></p><?php endif ?></details><?php endif ?></article><?php
    }
}
function phonePageStart(string $title,string $sub,string $icon='fa-mobile-screen'): void {
    catalogHead($title);echo '<link rel="stylesheet" href="/centro_de_custos/assets/smartphones.css?v=1">';
}
function phoneMigrationNotice(): void { ?><div class="alert alert-warning">O acompanhamento está indisponível. Execute <code>migrations/2026_12_31_smartphones_manutencoes.sql</code> caso o usuário do banco não possa criar tabelas. Os serviços históricos não são alterados pela migração.</div><?php }
