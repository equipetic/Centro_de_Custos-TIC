<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/smartphone_rules.php');
require_once(__DIR__.'/smartphone_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$ready=phonePrepare($mysqli,true);$error=null;
try{
    $search=phoneQueryText($_GET,'q');$status=phoneQueryText($_GET,'situacao');
    $page=max(1,min(100000,(int)phoneQueryText($_GET,'pagina')));
    $fleet=phoneFleet($mysqli,$ready);
    $found=[];
    foreach($fleet['devices'] as $d){
        $st=phoneDeviceStatus($d);$s=$d['estoque'][0]??[];$cad=$d['cadastro']??[];
        $hay=implode(' ',[$d['imei'],$cad['modelo']??'', $cad['responsavel']??'', $cad['empresa_nome']??'', $s['nome']??'', $s['modelo']??'', $s['empresa']??'', $s['ultimo_responsavel']??'']);
        if($search!==''&&mb_stripos($hay,$search)===false&&mb_stripos($d['imei'],str_replace([' ','-','.','/'],'',$search))===false)continue;
        if($status!==''&&$status!==$st)continue;
        $d['status']=$st;$found[]=$d;
    }
    $total=count($found);$pages=max(1,(int)ceil($total/25));$page=min($pages,$page);$rows=array_slice($found,($page-1)*25,25);
}catch(Throwable $e){if(!($e instanceof DomainException))error_log('Smartphones TIC [cadastro]: '.$e->getMessage());$error=$e instanceof DomainException?$e->getMessage():'Não foi possível consultar os aparelhos.';}
phonePageStart('Cadastro de smartphones','','fa-mobile-screen');
?>
<header class="page-header"><?php catalogHeading('Cadastro de smartphones','IMEIs identificados no estoque, cadastros complementares e histórico financeiro.','fa-mobile-screen'); ?><div class="cat-actions"><a class="btn btn-secondary" href="maintenance_menu.php"><i class="fas fa-arrow-left"></i> Manutenções</a></div></header>
<?php phoneFlash();if(!$ready)phoneMigrationNotice();if($error): ?><div class="alert alert-danger"><?= h($error) ?></div><?php catalogFoot();exit;endif ?>
<?php if($ready): ?><section class="card cat-section"><h2>Consultar ou cadastrar aparelho por IMEI</h2><form method="get" action="smartphone_device.php" class="sm-search"><?php phoneInput('IMEI','imei','','text',true,25,'inputmode="numeric" placeholder="15 dígitos"'); ?><button class="btn btn-primary" type="submit"><i class="fas fa-search"></i> Consultar / cadastrar</button></form></section><?php endif ?>
<section class="card cat-section">
<div class="sm-section-head"><div><h2>Aparelhos identificados</h2><p class="cat-muted"><?= catalogNum($total) ?> IMEI(s) encontrados</p></div></div>
<form method="get" class="sm-search" style="margin-bottom:16px"><?php phoneInput('Pesquisa','q',$search,'search',false,255,'placeholder="IMEI, modelo, responsável"');$opts=[''=>'Todas'];foreach(['ESTOQUE','EM_USO','MANUTENCAO','SAIDA','NAO_CONFIRMADO','INATIVO','HISTORICO','CONFLITO'] as $x)$opts[$x]=phoneDeviceStatusLabel($x);phoneSelect('Situação','situacao',$opts,$status); ?><button class="btn btn-primary" type="submit"><i class="fas fa-filter"></i> Filtrar</button><a class="btn btn-secondary" href="smartphone_inventory.php">Limpar</a></form>
<?php if(!$rows): ?><p class="sm-empty">Nenhum aparelho encontrado.</p><?php else: ?><div class="sm-table"><table class="data-table"><thead><tr><th>IMEI</th><th>Modelo</th><th>Empresa</th><th>Responsável confirmado</th><th>Situação</th><th>Garantia até</th><th>Serviços realizados</th><th>Ações</th></tr></thead><tbody>
<?php foreach($rows as $d):$s=$d['estoque'][0]??[];$cad=$d['cadastro']??[]; ?><tr><td><a class="cat-link sm-imei" href="smartphone_device.php?imei=<?= rawurlencode($d['imei']) ?>"><?= h($d['imei']) ?></a><?php if($s): ?><div class="cat-muted">Estoque vinculado</div><?php endif ?></td><td><?= h(($cad['modelo']??'')?:($s['nome']??'Não informado')) ?></td><td><?= h(($cad['empresa_nome']??'')?:($s['empresa']??'—')) ?></td><td><?= h(($cad['responsavel']??'')?:'—') ?><?php if(!empty($s['ultimo_responsavel'])): ?><div class="cat-muted">Última saída: <?= h($s['ultimo_responsavel']) ?></div><?php endif ?></td><td><?php phoneBadge($d['status'],true); ?></td><td><?= catalogDate($cad['garantia_ate']??null) ?></td><td><?= catalogNum($d['historico']) ?></td><td><a class="btn btn-secondary btn-sm" href="smartphone_device.php?imei=<?= rawurlencode($d['imei']) ?>">Histórico</a><?php if($d['ordem']): ?> <a class="cat-link" href="maintenance_details.php?id=<?= (int)$d['ordem']['id'] ?>">Ordem #<?= (int)$d['ordem']['id'] ?></a><?php endif ?></td></tr><?php endforeach ?>
</tbody></table></div><?php endif ?>
<nav class="cat-paging"><span class="cat-muted">Página <?= $page ?> de <?= $pages ?></span><div class="cat-actions"><?php if($page>1): ?><a class="btn btn-secondary btn-sm" href="<?= h(phoneUrl('smartphone_inventory.php',['q'=>$search,'situacao'=>$status,'pagina'=>$page-1])) ?>">Anterior</a><?php endif ?><?php if($page<$pages): ?><a class="btn btn-secondary btn-sm" href="<?= h(phoneUrl('smartphone_inventory.php',['q'=>$search,'situacao'=>$status,'pagina'=>$page+1])) ?>">Próxima</a><?php endif ?></div></nav>
</section>
<?php if($fleet['serials']): ?><section class="card cat-section"><h2>Aparelhos do estoque identificados por série</h2><p class="cat-muted"><?= catalogNum(count($fleet['serials'])) ?> registro(s) sem IMEI de 15 dígitos; não são associados automaticamente às manutenções. Exibindo até 100.</p><div class="sm-table"><table class="data-table"><thead><tr><th>Série</th><th>Produto</th><th>Empresa</th><th>Situação do estoque</th><th>Detalhes</th></tr></thead><tbody><?php foreach(array_slice($fleet['serials'],0,100) as $s): ?><tr><td class="sm-imei"><?= h($s['numero_serie']) ?></td><td><?= h($s['nome']) ?></td><td><?= h($s['empresa']) ?></td><td><?= h($s['situacao']) ?></td><td><?php if($s['id_empresa']): ?><a class="cat-link" href="../product/product_stock_details.php?empresa=<?= (int)$s['id_empresa'] ?>&amp;produto=<?= (int)$s['id_produto'] ?>">Estoque</a><?php endif ?></td></tr><?php endforeach ?></tbody></table></div></section><?php endif ?>
<?php catalogFoot(); ?>
