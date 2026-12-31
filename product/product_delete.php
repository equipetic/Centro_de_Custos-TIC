<?php
// Mantém a URL antiga, mas nunca exclui fisicamente um produto.
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/catalog_rules.php');
require_once(__DIR__ . '/catalog_shell.php');
catalogRequireAdmin();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
garantirEstruturaProdutos($mysqli);
$ready=catalogPrepare($mysqli,true);
$id=(int)filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$p=$id?catalogProduct($mysqli,$id,$ready):null;
if (!$p) {http_response_code(404);die('Produto não encontrado.');}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $locked=false;$tx=false;$saved=false;
    try {
        catalogCheckCsrf();
        if (!$ready) throw new DomainException('Estrutura do catálogo indisponível.');
        $acao=$_POST['acao']??'';
        if (!in_array($acao,['desativar','reativar'],true)) throw new DomainException('Ação inválida.');
        catalogLock($mysqli);$locked=true;
        $mysqli->begin_transaction();$tx=true;
        $antes=catalogProduct($mysqli,$id,true,true);
        if (!$antes||((int)$antes['ativo']===1)!==($acao==='desativar'))
            throw new DomainException('Situação alterada desde a consulta. Verifique novamente.');
        if ($acao==='desativar') {
            $problemas=catalogDeactivationIssues($mysqli,$id,true);
            if ($problemas) throw new DomainException(implode(' ',$problemas).' Regularize o estoque antes da desativação.');
        } else {
            $dup=catalogDuplicate($mysqli,$antes,$id);
            if ($dup && (int)$dup['ativo']===1) throw new DomainException('Já existe um produto ativo igual: '.catalogCode((int)$dup['id']).'. Revise os cadastros antes de reativar.');
        }
        $novo=$acao==='reativar'?1:0;
        catalogExec($mysqli,'UPDATE produtos SET ativo=? WHERE id=?','ii',[$novo,$id]);
        $depois=catalogProduct($mysqli,$id,true);
        if (!$depois) throw new RuntimeException('Cadastro indisponível.');
        catalogAudit($mysqli,$id,$antes['id_categoria']===null?null:(int)$antes['id_categoria'],$novo?'REATIVADO':'DESATIVADO',catalogSnapshot($antes),catalogSnapshot($depois));
        $mysqli->commit();$tx=false;$saved=true;
    } catch (Throwable $e) {
        if ($tx) $mysqli->rollback();
        if ($e instanceof DomainException) $_SESSION['catalog_error']=$e->getMessage();
        else { error_log('Catálogo TIC [situação]: '.$e->getMessage());$_SESSION['catalog_error']='Não foi possível alterar a situação.'; }
    } finally {if ($locked) catalogUnlock($mysqli);}
    if ($saved) {$_SESSION['catalog_success']=$acao==='reativar'?'Produto reativado.':'Produto desativado. Todo o histórico foi preservado.';header('Location: product_details.php?id='.$id);}
    else header('Location: product_delete.php?id='.$id);
    exit;
}
$ativo=(int)$p['ativo']===1;
$problemas=$ativo?catalogDeactivationIssues($mysqli,$id):[];
$dup=$ativo?null:catalogDuplicate($mysqli,$p,$id);
if ($dup && (int)$dup['ativo']===1) $problemas[]='Já existe um produto ativo igual: '.catalogCode((int)$dup['id']).'.';
$titulo=$ativo?'Desativar produto':'Reativar produto';
catalogHead($titulo);
?>
<header class="page-header"><?php catalogHeading($titulo,catalogCode($id).' · '.rotuloProduto($p),'fa-box-archive'); ?><a href="product_details.php?id=<?= $id ?>" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Voltar</a></header>
<?php catalogFlash();if (!$ready) catalogMigrationNotice(); ?>
<section class="card cat-section">
<h2><?= h($titulo) ?></h2>
<p class="cat-muted"><?= $ativo?'A desativação retira o produto das seleções de novas movimentações, sem apagar entradas, saídas, lotes, IMEIs ou histórico.':'O produto voltará a aparecer nas seleções de movimentação. Nenhum saldo ou histórico será alterado.' ?></p>
<?php if ($problemas): ?><div class="alert alert-warning" style="margin:15px 0"><strong>Regularização necessária</strong><ul style="margin:8px 0 0 16px"><?php foreach ($problemas as $msg): ?><li><?= h($msg) ?></li><?php endforeach ?></ul></div><a class="cat-link" href="product_stock.php?busca=<?= rawurlencode($p['nome']) ?>">Consultar estoque</a><?php endif ?>
<form method="post" class="cat-actions" style="margin-top:18px"><input type="hidden" name="csrf_token" value="<?= h(catalogCsrf()) ?>"><input type="hidden" name="acao" value="<?= $ativo?'desativar':'reativar' ?>">
<a class="btn btn-secondary" href="product_details.php?id=<?= $id ?>">Cancelar</a><button class="btn <?= $ativo?'btn-danger':'btn-primary' ?>" type="submit" <?= (!$ready||$problemas)?'disabled':'' ?>>Confirmar <?= $ativo?'desativação':'reativação' ?></button>
</form></section>
<?php catalogFoot(); ?>
