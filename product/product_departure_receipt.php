<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/departure_rules.php');
require_once(__DIR__.'/catalog_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$id=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT);
if(!$id||!departureReady($mysqli)){http_response_code(404);exit('Comprovante indisponível.');}
$doc=catalogQuery($mysqli,'SELECT * FROM saida_documentos WHERE id=?','i',[$id])[0]??null;
if(!$doc){http_response_code(404);exit('Comprovante não encontrado.');}
$header=json_decode($doc['dados_originais'],true,32,JSON_THROW_ON_ERROR);
$items=catalogQuery($mysqli,'SELECT di.id_saida,di.dados_originais,s.id_saida AS atual FROM saida_documento_itens di LEFT JOIN saida_produto s ON s.id_saida=di.id_saida WHERE di.id_documento=? ORDER BY di.id','i',[$id]);
$history=catalogQuery($mysqli,'SELECT * FROM saida_documento_historico WHERE id_documento=? ORDER BY id DESC','i',[$id]);
$n=$header['names'];
function departureFact(string $label,$value): void { ?><div><span class="cat-muted"><?= h($label) ?></span><strong><?= h((string)($value??'—')) ?></strong></div><?php }
function departureAuditValue($value): string {
    if(is_array($value)) return implode(', ',array_map(static fn($x)=>is_array($x)?(string)($x['numero_serie']??''):(string)$x,$value))?:'—';
    return $value===null||$value===''?'—':(string)$value;
}
catalogHead('Comprovante de saída');
?>
<link rel="stylesheet" href="/centro_de_custos/assets/entrada.css">
<link rel="stylesheet" href="/centro_de_custos/assets/saida.css">
<header class="page-header"><?php catalogHeading('Comprovante de saída #'.(int)$id,'Chamado '.$header['ticket'].' · '.catalogDate($header['data']),'fa-file-circle-check'); ?><div class="cat-actions no-print"><a class="btn btn-secondary" href="product_rel_departure.php"><i class="fas fa-list"></i> Relatório de saídas</a><button class="btn btn-secondary" type="button" onclick="window.print()"><i class="fas fa-print"></i> Imprimir / PDF</button><a class="btn btn-primary" href="product_departure.php"><i class="fas fa-plus"></i> Nova saída</a></div></header>
<div class="alert alert-success no-print"><i class="fas fa-check-circle"></i> Documento registrado. O comprovante preserva os dados originais desta movimentação.</div>
<?php if($history||count(array_filter($items,static fn($i)=>$i['atual']===null))): ?><div class="alert alert-warning">Este documento teve registros alterados ou indisponíveis após o lançamento. Os dados abaixo são originais; consulte o histórico e o relatório de saídas para os valores atuais.</div><?php endif ?>
<section class="card cat-section entry-section">
    <h2>Dados da movimentação</h2>
    <div class="departure-receipt-meta">
        <?php departureFact('Movimentação',$header['destino']?'Transferência entre empresas':'Entrega / consumo');departureFact('Data',catalogDate($header['data']));departureFact('Chamado',$header['ticket']);
        departureFact('Empresa de origem',$n['origem']);departureFact('Empresa de destino',$n['destino']??'—');departureFact('Setor',$n['setor']);
        departureFact('Local',$n['cidade'].' / '.$n['estado']);departureFact('Tipo de custo',$header['tipo']==='MANUTENCAO'?'Manutenção':'Investimento');departureFact('Recebido por',$header['responsavel']);
        departureFact('Entregue por',$header['entregue_por']);departureFact('Registrado por',$doc['usuario_nome']);departureFact('Registrado em',date('d/m/Y H:i',strtotime($doc['criado_em'])));?>
    </div>
    <p><strong>Observações:</strong> <?= nl2br(h($header['observacao']?:'—')) ?></p>
    <?php if($doc['duplicidade_confirmada']): ?><p class="cat-muted">Possível duplicidade do chamado revisada e confirmada pelo operador.</p><?php endif ?>
</section>
<section class="card cat-section entry-section">
    <div class="entry-head"><div><h2>Produtos entregues</h2><p class="cat-muted"><?= catalogNum($header['produtos']) ?> produto(s) · <?= catalogNum($header['unidades']) ?> unidade(s) · valores originais sem frete</p></div></div>
    <div class="departure-receipt-table"><table class="data-table"><thead><tr><th>Produto / saída</th><th>Lote de origem</th><?php if($header['destino']): ?><th>Lote no destino</th><?php endif ?><th>Qtd.</th><th>Valor unit.</th><th>Subtotal</th></tr></thead><tbody>
    <?php foreach($items as $i): $l=json_decode($i['dados_originais'],true,32,JSON_THROW_ON_ERROR); ?>
    <tr><td><strong><?= h($l['codigo'].' · '.$l['nome']) ?></strong><div class="cat-muted">Saída #<?= (int)$i['id_saida'] ?> · <?= $l['modo']==='peps'?'PEPS':'Manual' ?></div><?php if($l['series']): ?><div class="departure-serials">IMEI / série: <?= h(implode(', ',array_values($l['series']))) ?></div><?php endif ?></td>
    <td>#<?= (int)$l['lote'] ?><div class="cat-muted"><?= catalogDate($l['data_lote']) ?></div></td><?php if($header['destino']): ?><td>#<?= (int)$l['lote_destino'] ?></td><?php endif ?><td><?= catalogNum($l['quantidade']) ?></td><td><?= catalogMoney($l['valor_unitario']) ?></td><td><?= catalogMoney($l['subtotal']) ?></td></tr>
    <?php endforeach ?>
    </tbody></table></div>
    <div class="entry-total-final"><span><?= $header['destino']?'Valor transferido (não compõe o custo de consumo)':'Custo original da saída' ?></span><strong><?= catalogMoney($header['total']) ?></strong></div>
    <div class="receipt-signatures"><div><?= h($header['entregue_por']) ?> · Entregue por</div><div><?= h($header['responsavel']) ?> · Recebido por</div></div>
</section>
<section class="card cat-section entry-section receipt-history">
    <h2>Histórico do documento</h2><p class="cat-muted">O comprovante original não é alterado. Ajustes posteriores nos registros individuais ficam registrados abaixo.</p>
    <?php if(!$history): ?><p class="cat-muted">Nenhuma alteração posterior registrada.</p><?php endif ?>
    <?php $labels=['id_setor'=>'Setor (ID)','responsavel'=>'Responsável','quantidade'=>'Quantidade','valor_unitario'=>'Valor unitário','tipo_custo'=>'Tipo de custo','data_saida'=>'Data','numero_ticket'=>'Ticket','id_cidade'=>'Cidade (ID)','id_estado'=>'Estado (ID)','observacao'=>'Observação','series'=>'IMEI / série']; ?>
    <?php foreach($history as $hist): $a=json_decode($hist['dados_antes'],true);$d=json_decode($hist['dados_depois'],true); ?>
    <div class="entry-review-line"><strong>Saída #<?= (int)$hist['id_saida'] ?> · <?= h($hist['usuario_nome']) ?> · <?= h(date('d/m/Y H:i',strtotime($hist['criado_em']))) ?></strong>
    <?php foreach($labels as $k=>$label): if(($a[$k]??null)===($d[$k]??null)) continue; ?><div class="departure-serials"><strong><?= h($label) ?>:</strong> <?= h(departureAuditValue($a[$k]??null)) ?> → <?= h(departureAuditValue($d[$k]??null)) ?></div><?php endforeach ?>
    </div><?php endforeach ?>
</section>
<?php catalogFoot(); ?>
