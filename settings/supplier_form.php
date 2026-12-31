<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/supplier_rules.php');
require_once(__DIR__.'/supplier_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$editing=($supplierEditing??false)===true;$ready=supplierPrepare($mysqli,catalogAdmin());$id=0;$row=null;$error=null;$data=array_fill_keys(array_merge(['nome'],SUPPLIER_META),'');$snapshot='';
try{
    if($editing){
        $id=ticQuantidade($_GET['id']??'',1);$row=supplierGet($mysqli,$id,$ready);
        if(!$row)throw new DomainException('Fornecedor não encontrado.');
        $data=$row;$snapshot=supplierHash($row);
    }
    if($_SERVER['REQUEST_METHOD']==='POST'){
        catalogCheckCsrf();supplierWritable($mysqli);
        foreach(array_merge(['nome'],SUPPLIER_META) as $k)if(is_string($_POST[$k]??null))$data[$k]=$_POST[$k];
        $snapshot=$editing&&is_string($_POST['snapshot']??null)?$_POST['snapshot']:'';
        $input=supplierPayload($_POST);
        $locked=false;$tx=false;
        try{
            supplierLock($mysqli);$locked=true;
            $mysqli->begin_transaction();$tx=true;
            $old=$editing?supplierGet($mysqli,$id,true,true):null;
            if($editing){if(!$old)throw new DomainException('Fornecedor não encontrado.');supplierCheckSnapshot($old,$snapshot);}
            supplierValidateLocation($input,$old);
            supplierDuplicate($mysqli,$input,$id,$old);
            if($editing)catalogExec($mysqli,'UPDATE fornecedores SET nome=? WHERE id=?','si',[$input['nome'],$id]);
            else {$id=catalogExec($mysqli,'INSERT INTO fornecedores (nome,ativo) VALUES (?,1)','s',[$input['nome']]);if($id<1)throw new RuntimeException('ID indisponível.');}
            supplierSaveMeta($mysqli,$id,$input);
            $new=supplierGet($mysqli,$id,true);
            supplierAudit($mysqli,$id,$editing?'EDICAO':'CRIACAO',supplierSnapshot($old),supplierSnapshot($new));
            $mysqli->commit();$tx=false;
        }catch(Throwable $e){if($tx)$mysqli->rollback();throw $e;}
        finally{if($locked)supplierUnlock($mysqli);}
        $_SESSION['catalog_success']=$editing?'Fornecedor atualizado.':'Fornecedor cadastrado.';
        header('Location: supplier_details.php?id='.$id);exit;
    }
}catch(Throwable $e){$error=$e instanceof DomainException?$e->getMessage():'Não foi possível concluir a operação. Consulte os logs do servidor.';if(!($e instanceof DomainException))error_log('Fornecedores TIC [cadastro]: '.$e->getMessage());}
$title=$editing?'Editar fornecedor':'Novo fornecedor';supplierHead($title);
?>
<header class="page-header"><?php catalogHeading($title,$editing?($row['nome']??''):'Dados cadastrais da empresa fornecedora.','fa-truck'); ?><div class="cat-actions"><a class="btn btn-secondary" href="<?= $editing&&$row?'supplier_details.php?id='.$id:'supplier_menu.php' ?>"><i class="fas fa-arrow-left"></i> Voltar</a></div></header>
<?php catalogFlash();supplierNotice($ready);if($error): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif ?>
<?php if(!$editing||$row): ?>
<form method="post" class="supplier-wrap">
<input type="hidden" name="csrf_token" value="<?= h(catalogCsrf()) ?>"><?php if($editing): ?><input type="hidden" name="snapshot" value="<?= h($snapshot) ?>"><?php endif ?>
<section class="card cat-section"><h2>Identificação</h2><div class="supplier-grid">
<?php supplierInput('nome','Nome do fornecedor',$data['nome'],255,'text',true);supplierInput('cnpj','CNPJ (opcional)',supplierCnpjDisplay($data['cnpj'])==='—'?'':supplierCnpjDisplay($data['cnpj']),32);supplierInput('razao_social','Razão social',$data['razao_social']); ?>
</div><p class="cat-muted">CNPJ é opcional para registros antigos ou fornecedores sem CNPJ informado. Os dígitos são conferidos localmente; não há consulta automática à Receita.</p></section>
<section class="card cat-section"><h2>Contato comercial</h2><div class="supplier-grid">
<?php supplierInput('contato','Pessoa de contato',$data['contato'],120);supplierInput('email','E-mail',$data['email'],254,'email');supplierInput('telefone','Telefone / WhatsApp',$data['telefone'],40,'tel');
$cities=supplierCities();$selectedUf=strtoupper((string)($data['uf']??''));$selectedCity=(string)($data['cidade']??'');
$legacyUf=$row&&($row['uf']??'')!==''&&!isset($cities[$row['uf']])&&$selectedUf===$row['uf'];
$canonical=supplierCanonicalCity($selectedUf,$selectedCity);
$legacyCity=$canonical===null&&$selectedCity!==''&&$row&&($row['uf']??'')===$selectedUf&&($row['cidade']??'')===$selectedCity;
?>
<div><label for="uf" class="form-label">UF</label><select class="form-control" name="uf" id="uf"><option value="">Não informado</option>
<?php foreach(['PE'=>'PE — Pernambuco','AL'=>'AL — Alagoas'] as $uf=>$label): ?><option value="<?= h($uf) ?>" <?= $selectedUf===$uf?'selected':'' ?>><?= h($label) ?></option><?php endforeach ?>
<?php if($legacyUf): ?><option selected value="<?= h($selectedUf) ?>"><?= h($selectedUf) ?> (cadastro anterior)</option><?php endif ?>
</select></div>
<div><label for="cidade" class="form-label">Cidade</label><select class="form-control" name="cidade" id="cidade"><option value=""> <?= isset($cities[$selectedUf])?'Selecione a cidade':'Selecione a UF primeiro' ?> </option>
<?php foreach($cities[$selectedUf]??[] as $city): ?><option value="<?= h($city) ?>" <?= $canonical===$city?'selected':'' ?>><?= h($city) ?></option><?php endforeach ?>
<?php if($legacyCity): ?><option selected value="<?= h($selectedCity) ?>"><?= h($selectedCity) ?> (cadastro anterior)</option><?php endif ?>
</select></div></div>
<script>
(function () {
    const uf = document.getElementById('uf');
    const cidade = document.getElementById('cidade');
    const cidades = <?= json_encode($cities, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
    uf.addEventListener('change', () => {
        const lista = cidades[uf.value] || [];
        cidade.replaceChildren(new Option(lista.length ? 'Selecione a cidade' : 'Selecione a UF primeiro', ''));
        for (const nome of lista) cidade.add(new Option(nome, nome));
        cidade.value = '';
    });
})();
</script>
<div style="margin-top:12px"><label class="form-label" for="observacoes">Observações</label><textarea id="observacoes" maxlength="4000" name="observacoes" class="form-control" rows="4"><?= h($data['observacoes']??'') ?></textarea></div>
</section>
<div class="cat-actions"><button type="submit" class="btn btn-primary" <?= !$ready?'disabled':'' ?>><i class="fas fa-save"></i> Salvar fornecedor</button><a class="btn btn-secondary" href="supplier_menu.php">Cancelar</a></div>
</form><?php endif; catalogFoot(); ?>
