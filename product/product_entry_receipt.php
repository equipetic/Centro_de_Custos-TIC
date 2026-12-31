<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/entry_rules.php');
require_once(__DIR__.'/catalog_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$id||!entryPrepare($mysqli,false)) {http_response_code(404);die('Recebimento não encontrado.');}
$d=catalogQuery($mysqli,'SELECT doc.*,e.nome empresa,f.nome fornecedor FROM entrada_documentos doc LEFT JOIN empresas e ON e.id=doc.id_empresa LEFT JOIN fornecedores f ON f.id=doc.id_fornecedor WHERE doc.id=?','i',[$id])[0]??null;
if (!$d) {http_response_code(404);die('Recebimento não encontrado.');}
$itens=catalogQuery($mysqli,'SELECT i.*,p.nome,p.marca,p.modelo,e.id_entrada AS lote_existente,e.quantidade AS saldo_atual,e.valor_unitario AS preco_atual
    FROM entrada_documento_itens i LEFT JOIN produtos p ON p.id=i.id_produto LEFT JOIN entrada_produto e ON e.id_entrada=i.id_entrada
    WHERE i.id_documento=? ORDER BY i.linha','i',[$id]);
$superadmin=($_SESSION['nivel_acesso']??'')==='SUPERADMIN';
$hist=[];
if ($superadmin&&ticTabelaExiste($mysqli,'estoque_historico')) {
    $hist=catalogQuery($mysqli,'SELECT h.id_lote,h.data_alteracao,h.usuario_nome,h.quantidade_anterior,h.quantidade_nova,h.valor_anterior,h.valor_novo
        FROM estoque_historico h JOIN entrada_documento_itens i ON i.id_entrada=h.id_lote WHERE i.id_documento=? ORDER BY h.id DESC LIMIT 50','i',[$id]);
}
catalogHead('Recebimento #'.$id);
?>
<link rel="stylesheet" href="/centro_de_custos/assets/entrada.css">
<header class="page-header"><?php catalogHeading('Recebimento #'.$id,'Comprovante original de entrada · '.catalogDate($d['data_entrada']),'fa-receipt'); ?><div class="cat-actions"><a class="btn btn-secondary" href="product_rel_entry.php"><i class="fas fa-list"></i> Relatório de entradas</a><a class="btn btn-primary" href="product_entry.php"><i class="fas fa-plus"></i> Nova entrada</a></div></header>
<?php if (isset($_SESSION['success'])): ?><div class="alert alert-success" role="status"><?= h($_SESSION['success']) ?></div><?php unset($_SESSION['success']);endif ?>
<div class="cat-metrics">
<?php foreach ([['Total do recebimento',catalogMoney($d['valor_total']),'fa-coins'],['Subtotal dos produtos',catalogMoney($d['valor_itens']),'fa-box'],['Frete total',catalogMoney($d['frete']),'fa-truck'],['Quantidade original',catalogNum(array_sum(array_column($itens,'quantidade_original'))).' un.','fa-boxes-stacked']] as [$label,$v,$icon]): ?><div class="cat-metric"><div class="cat-metric-top"><?= h($label) ?><i class="fas <?= h($icon) ?>" aria-hidden="true"></i></div><strong><?= h($v) ?></strong></div><?php endforeach ?>
</div>
<section class="card cat-section"><h2>Informações do recebimento</h2>
<div class="cat-info"><?php foreach (['Empresa'=>$d['empresa_nome'],'Fornecedor'=>$d['fornecedor_nome'],'Número / série'=>$d['numero_nf']!==null?$d['numero_nf'].' / '.$d['serie_nf']:'Sem identificação fiscal','Data de entrada'=>catalogDate($d['data_entrada']),'Registrado por'=>$d['usuario_nome'],'Registro'=>$d['criado_em']] as $label=>$v): ?><div><span class="cat-muted"><?= h($label) ?></span><strong><?= h($v) ?></strong></div><?php endforeach ?></div>
<?php if ($d['chave_nfe']): ?><p class="cat-muted">Chave de acesso</p><p class="cat-pre"><?= h($d['chave_nfe']) ?></p><?php endif ?>
<?php if ($d['observacao']): ?><p class="cat-muted" style="margin-top:12px">Observações</p><p class="cat-pre"><?= h($d['observacao']) ?></p><?php endif ?>
<?php $nf=basename((string)($d['nf_arquivo']??''));if ($nf!==''&&is_file(__DIR__.'/../uploads/'.$nf)): ?><a class="btn btn-secondary" style="margin-top:12px" target="_blank" rel="noopener" href="../nota_fiscal.php?arquivo=<?= rawurlencode($nf) ?>"><i class="fas fa-file-pdf"></i> Consultar nota fiscal</a><?php elseif ($nf!==''): ?><p class="cat-muted">Anexo indisponível.</p><?php endif ?>
</section>
<section class="card cat-section"><h2>Itens e lotes gerados</h2><p class="cat-muted">Nomes, quantidades e valores originais preservados. O saldo atual acompanha as movimentações e conciliações posteriores.</p>
<div class="table-wrap"><table class="data-table"><thead><tr><th>Produto</th><th>Lote</th><th>Qtd. original</th><th>Saldo atual</th><th>Preço original</th><th>Frete rateado</th><th>Total original</th><th>Estoque</th></tr></thead><tbody>
<?php foreach ($itens as $l): ?>
<tr><td><strong><?= h(catalogCode((int)$l['id_produto'])) ?></strong><br><?= h($l['produto_nome']) ?></td><td>#<?= (int)$l['id_entrada'] ?></td><td><?= catalogNum($l['quantidade_original']) ?></td><td><?= $l['saldo_atual']===null?'—':catalogNum($l['saldo_atual']) ?></td><td><?= h(catalogMoney($l['valor_unitario'])) ?><?php if ($l['preco_atual']!==null&&(float)$l['preco_atual']!==(float)$l['valor_unitario']): ?><br><span class="cat-badge warning">Atual: <?= h(catalogMoney($l['preco_atual'])) ?></span><?php endif ?></td><td><?= h(catalogMoney($l['frete'])) ?></td><td><?= h(catalogMoney($l['valor_total'])) ?></td><td><?php if ($l['nome']!==null&&$d['empresa']!==null): ?><a class="btn btn-sm btn-secondary" href="product_stock_details.php?empresa=<?= (int)$d['id_empresa'] ?>&amp;produto=<?= (int)$l['id_produto'] ?>">Conferir</a><?php endif ?></td></tr>
<?php if ($l['series_originais']||$l['aviso_preco']): ?><tr><td colspan="8"><details><summary class="cat-link">Conferência original do lote #<?= (int)$l['id_entrada'] ?></summary><?php if ($l['series_originais']): $series=json_decode($l['series_originais'],true)?:[]; ?><p class="cat-muted cat-pre">IMEIs / séries: <?= h(implode(', ',$series)) ?></p><?php endif ?><?php if ($l['aviso_preco']): ?><p class="cat-muted"><?= h($l['aviso_preco']) ?> · <?= $l['confirmou_preco']?'Confirmado na entrada':'Sem confirmação registrada' ?></p><?php endif ?></details></td></tr><?php endif ?>
<?php endforeach ?>
</tbody></table></div></section>
<section class="card cat-section"><h2>Histórico do recebimento</h2><div class="cat-history"><strong>Entrada confirmada</strong><p class="cat-muted"><?= h($d['usuario_nome']) ?> · <?= h($d['criado_em']) ?> · <?= count($itens) ?> lote(s) registrados em uma transação.</p><?php if ($d['confirmou_duplicidade']): ?><p class="cat-muted">O operador confirmou que o recebimento com possível duplicidade era distinto.</p><?php endif ?></div>
<p class="cat-muted">O comprovante original não é editável. Correções de saldo ou valor seguem o fluxo de Gestão de estoque, sem sobrescrever este registro.</p>
<?php if ($superadmin): ?><h2 style="margin-top:16px">Ajustes de estoque relacionados aos lotes</h2><?php if (!$hist): ?><p class="cat-muted">Nenhum ajuste relacionado registrado.</p><?php endif ?><?php foreach($hist as $a): ?><div class="cat-history"><strong>Lote #<?= (int)$a['id_lote'] ?> · <?= h($a['usuario_nome']) ?></strong><p class="cat-muted"><?= h($a['data_alteracao']) ?> · Quantidade: <?= h($a['quantidade_anterior']??'—') ?> → <?= h($a['quantidade_nova']??'—') ?> · Valor unitário: <?= h(catalogMoney($a['valor_anterior'])) ?> → <?= h(catalogMoney($a['valor_novo'])) ?></p></div><?php endforeach ?><?php else: ?><p class="cat-muted">A auditoria detalhada de ajustes de estoque permanece restrita ao superadministrador.</p><?php endif ?>
</section>
<?php catalogFoot(); ?>
