<?php
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/catalog_rules.php');
require_once(__DIR__ . '/catalog_shell.php');
catalogRequireAdmin();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
garantirEstruturaProdutos($mysqli);
$ready=catalogPrepare($mysqli,true);
$id=(int)filter_input(INPUT_GET,'editar',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$atual=$id?catalogQuery($mysqli,'SELECT id,nome,sugere_serie FROM categorias_produto WHERE id=?','i',[$id])[0]??null:null;
if ($id && !$atual) {http_response_code(404);die('Categoria não encontrada.');}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $locked=false;$tx=false;
    try {
        catalogCheckCsrf();
        if (!$ready) throw new DomainException('Estrutura do catálogo indisponível.');
        $nome=catalogText($_POST['nome']??'');
        $serie=($_POST['sugere_serie']??'')==='1'?1:0;
        if ($nome===''||mb_strlen($nome)>60) throw new DomainException('Informe o nome da categoria (até 60 caracteres).');
        catalogLock($mysqli);$locked=true;
        $mysqli->begin_transaction();$tx=true;
        $antes=$id?catalogQuery($mysqli,'SELECT id,nome,sugere_serie FROM categorias_produto WHERE id=? FOR UPDATE','i',[$id])[0]??null:null;
        if ($id&&(!$antes||!is_string($_POST['original']??null)||!hash_equals(hash('sha256',json_encode($antes)),$_POST['original']))) throw new DomainException('Categoria alterada. Reabra a edição.');
        if (catalogQuery($mysqli,'SELECT id FROM categorias_produto WHERE nome=? AND id<>?','si',[$nome,$id])) throw new DomainException('Já existe uma categoria com esse nome.');
        if ($id) catalogExec($mysqli,'UPDATE categorias_produto SET nome=?,sugere_serie=? WHERE id=?','sii',[$nome,$serie,$id]);
        else $id=catalogExec($mysqli,'INSERT INTO categorias_produto(nome,sugere_serie) VALUES (?,?)','si',[$nome,$serie]);
        $depois=catalogQuery($mysqli,'SELECT id,nome,sugere_serie FROM categorias_produto WHERE id=?','i',[$id])[0];
        catalogAudit($mysqli,null,$id,$antes?'CATEGORIA_EDITADA':'CATEGORIA_CRIADA',$antes,$depois);
        $mysqli->commit();$tx=false;
        $_SESSION['catalog_success']=$antes?'Categoria atualizada.':'Categoria cadastrada.';
    } catch (Throwable $e) {
        if ($tx) $mysqli->rollback();
        if ($e instanceof DomainException) $_SESSION['catalog_error']=$e->getMessage();
        else {error_log('Catálogo TIC [categoria]: '.$e->getMessage());$_SESSION['catalog_error']='Não foi possível salvar a categoria.';}
    } finally {if ($locked) catalogUnlock($mysqli);}
    header('Location: product_categories.php');exit;
}
$rows=catalogQuery($mysqli,'SELECT c.id,c.nome,c.sugere_serie,COUNT(p.id) total,COALESCE(SUM(p.ativo=1),0) ativos FROM categorias_produto c LEFT JOIN produtos p ON p.id_categoria=c.id GROUP BY c.id,c.nome,c.sugere_serie ORDER BY c.nome');
$hist=$ready?catalogQuery($mysqli,'SELECT id_categoria,evento,usuario_nome,data_alteracao,dados_antes,dados_depois FROM produto_catalogo_historico WHERE id_produto IS NULL AND id_categoria IS NOT NULL ORDER BY id DESC LIMIT 20'):[];
catalogHead('Categorias de produtos');
?>
<header class="page-header"><?php catalogHeading('Categorias de produtos','Organize o catálogo sem alterar os vínculos dos produtos.','fa-tags'); ?><a href="product_menu.php" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Produtos</a></header>
<?php catalogFlash();if (!$ready) catalogMigrationNotice(); ?>
<section class="card cat-section"><h2><?= $atual?'Editar categoria':'Nova categoria' ?></h2>
<form method="post" action="product_categories.php<?= $id?'?editar='.$id:'' ?>"><input type="hidden" name="csrf_token" value="<?= h(catalogCsrf()) ?>"><?php if ($atual): ?><input type="hidden" name="original" value="<?= h(hash('sha256',json_encode($atual))) ?>"><?php endif ?>
<div class="cat-actions" style="align-items:end"><div style="flex:1;min-width:180px"><label class="form-label" for="nome">Nome da categoria</label><input id="nome" name="nome" class="form-control" maxlength="60" required value="<?= h($atual['nome']??'') ?>"></div>
<label style="display:flex;align-items:center;gap:8px;padding:8px 0"><input type="checkbox" name="sugere_serie" value="1" <?= !empty($atual['sugere_serie'])?'checked':'' ?>> Sugerir controle IMEI / série</label><button class="btn btn-primary" <?= !$ready?'disabled':'' ?>><i class="fas fa-save"></i> Salvar</button><?php if ($atual): ?><a class="btn btn-secondary" href="product_categories.php">Cancelar</a><?php endif ?></div>
<p class="cat-muted" style="margin-top:9px">A sugestão vale para novos cadastros. Renomear mantém os IDs e vínculos; não excluímos categorias para proteger o histórico.</p></form></section>
<section class="card cat-section"><h2>Categorias cadastradas (<?= count($rows) ?>)</h2><div class="table-wrap"><table class="data-table"><thead><tr><th>Categoria</th><th>Produtos</th><th>Ativos</th><th>Sugere IMEI / série</th><th>Ações</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td class="td-name"><?= h($r['nome']) ?></td><td><?= catalogNum($r['total']) ?></td><td><?= catalogNum($r['ativos']) ?></td><td><?= $r['sugere_serie']?'Sim':'Não' ?></td><td><div class="cat-actions"><a class="btn btn-sm btn-secondary" href="product_menu.php?categoria=<?= (int)$r['id'] ?>&amp;situacao=todos">Produtos</a><a class="btn btn-sm btn-secondary" href="?editar=<?= (int)$r['id'] ?>"><i class="fas fa-pen"></i> Editar</a></div></td></tr><?php endforeach ?>
</tbody></table></div></section>
<section class="card cat-section"><h2>Alterações recentes nas categorias</h2><?php if (!$hist): ?><p class="cat-muted">Nenhuma alteração registrada nesta versão.</p><?php endif ?>
<?php foreach ($hist as $r): $a=json_decode($r['dados_antes']??'{}',true);$d=json_decode($r['dados_depois']??'{}',true); ?><div class="cat-history"><strong><?= h($r['evento']==='CATEGORIA_CRIADA'?'Criação':'Edição') ?> · <?= h($d['nome']??'Categoria') ?></strong><p class="cat-muted"><?= h($r['data_alteracao']) ?> · <?= h($r['usuario_nome']) ?><?= $a?' · Nome anterior: '.h($a['nome']??''):'' ?></p></div><?php endforeach ?>
</section><?php catalogFoot(); ?>
