<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/supplier_rules.php');
require_once(__DIR__.'/supplier_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
catalogRequireAdmin();
$ready=supplierPrepare($mysqli,true);$row=null;$error=null;$id=0;$reason='';
try{
    $id=ticQuantidade($_GET['id']??'',1);$row=supplierGet($mysqli,$id,$ready);if(!$row)throw new DomainException('Fornecedor não encontrado.');
    if($_SERVER['REQUEST_METHOD']==='POST'){
        catalogCheckCsrf();supplierWritable($mysqli);
        $reason=entryString($_POST['motivo']??'',1000,'Justificativa');
        if($reason===''||($_POST['confirmar']??'')!=='1')throw new DomainException('Informe a justificativa e confirme a alteração.');
        $target=$_POST['ativo']??'';if(!in_array($target,['0','1'],true))throw new DomainException('Situação inválida.');
        $snapshot=$_POST['snapshot']??null;
        $locked=false;$tx=false;
        try{
            supplierLock($mysqli);$locked=true;$mysqli->begin_transaction();$tx=true;
            $old=supplierGet($mysqli,$id,true,true);if(!$old)throw new DomainException('Fornecedor não encontrado.');
            supplierCheckSnapshot($old,$snapshot);
            if((int)$old['ativo']===(int)$target)throw new DomainException('O fornecedor já está nessa situação.');
            catalogExec($mysqli,'UPDATE fornecedores SET ativo=? WHERE id=?','ii',[(int)$target,$id]);
            $new=supplierGet($mysqli,$id,true);
            supplierAudit($mysqli,$id,$target==='1'?'REATIVACAO':'DESATIVACAO',supplierSnapshot($old),supplierSnapshot($new),$reason);
            $mysqli->commit();$tx=false;
        }catch(Throwable $e){if($tx)$mysqli->rollback();throw $e;}finally{if($locked)supplierUnlock($mysqli);}
        $_SESSION['catalog_success']=$target==='1'?'Fornecedor reativado.':'Fornecedor desativado. Histórico preservado.';
        header('Location: supplier_details.php?id='.$id);exit;
    }
}catch(Throwable $e){$error=$e instanceof DomainException?$e->getMessage():'Não foi possível alterar a situação. Consulte os logs.';if(!($e instanceof DomainException))error_log('Fornecedores TIC [situação]: '.$e->getMessage());}
$ativar=$row&&(int)$row['ativo']!==1;$title=$ativar?'Reativar fornecedor':'Desativar fornecedor';
supplierHead($title);
?>
<header class="page-header"><?php catalogHeading($title,$row['nome']??'','fa-truck'); ?><a href="<?= $row?'supplier_details.php?id='.$id:'supplier_menu.php' ?>" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Voltar</a></header>
<?php supplierNotice($ready); if($error): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif ?>
<?php if($row): ?><section class="card cat-section supplier-wrap"><h2>Confirme a alteração</h2>
<div class="alert alert-warning"><?= $ativar?'Este fornecedor voltará às seleções de novas compras.':'Este fornecedor deixará de aparecer nas seleções de novas compras. Todos os lotes, saldos, documentos e histórico continuarão vinculados ao mesmo ID.' ?></div>
<form method="post"><input type="hidden" name="csrf_token" value="<?= h(catalogCsrf()) ?>"><input type="hidden" name="snapshot" value="<?= h(supplierHash($row)) ?>"><input type="hidden" name="ativo" value="<?= $ativar?'1':'0' ?>">
<label class="form-label" for="motivo">Justificativa *</label><textarea id="motivo" class="form-control" name="motivo" rows="3" maxlength="1000" required><?= h($reason) ?></textarea>
<label class="supplier-confirm"><input type="checkbox" name="confirmar" value="1" required> <span>Confirmo a alteração da situação do fornecedor e o registro no histórico.</span></label>
<div class="cat-actions"><button class="btn <?= $ativar?'btn-primary':'btn-danger' ?>" type="submit" <?= !$ready?'disabled':'' ?>><?= $ativar?'Confirmar reativação':'Confirmar desativação' ?></button><a class="btn btn-secondary" href="supplier_details.php?id=<?= $id ?>">Cancelar</a></div>
</form></section><?php endif;catalogFoot(); ?>
