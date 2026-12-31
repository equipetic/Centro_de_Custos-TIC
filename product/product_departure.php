<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/departure_rules.php');
require_once(__DIR__.'/catalog_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
garantirEstruturaProdutos($mysqli);
$ready=departurePrepare($mysqli,true);
$catalogo=catalogPrepare($mysqli,false);
$empresas=catalogQuery($mysqli,'SELECT id,nome FROM empresas WHERE ativo=1 ORDER BY nome');
$setores=catalogQuery($mysqli,'SELECT id,nome FROM setores WHERE ativo=1 ORDER BY nome');
$cidades=catalogQuery($mysqli,'SELECT id,nome FROM cidades WHERE ativo=1 ORDER BY nome');
$estados=catalogQuery($mysqli,'SELECT id,nome FROM estados WHERE ativo=1 ORDER BY nome');
$produtos=catalogQuery($mysqli,'SELECT p.id,p.nome,p.marca,p.modelo,p.controla_serie,m.codigo_barras FROM produtos p'.catalogMetaJoin($catalogo).' WHERE p.ativo=1 ORDER BY p.nome,p.id');
$produtos=array_map(static fn($p)=>['id'=>(int)$p['id'],'nome'=>rotuloProduto($p),'codigo'=>catalogCode((int)$p['id']),'serie'=>(bool)$p['controla_serie'],'barras'=>$p['codigo_barras']],$produtos);
function departureOptions(array $rows): void {foreach($rows as $r) echo '<option value="'.(int)$r['id'].'">'.h($r['nome']).'</option>';}
catalogHead('Saída de produtos');
?>
<link rel="stylesheet" href="/centro_de_custos/assets/entrada.css">
<link rel="stylesheet" href="/centro_de_custos/assets/saida.css">
<header class="page-header"><?php catalogHeading('Saída de produtos','Registre entregas e transferências de materiais por chamado.','fa-arrow-up'); ?><div class="cat-actions"><a class="btn btn-secondary" href="product_rel_departure.php"><i class="fas fa-list"></i> Relatório de saídas</a></div></header>
<?php if(!$ready): ?><div class="alert alert-warning">Documentos de saída indisponíveis. Execute <code>migrations/2026_12_31_saida_documentos.sql</code> caso o banco não permita criar tabelas.</div><?php endif ?>
<noscript><div class="alert alert-danger">Ative o JavaScript para selecionar itens e conferir a saída.</div></noscript>
<form id="departureForm" method="post" action="product_departure_handler.php">
<input type="hidden" name="csrf_token" value="<?= h(catalogCsrf()) ?>">
<input type="hidden" name="saida_token" value="<?= h(bin2hex(random_bytes(32))) ?>">
<section class="card cat-section entry-section">
    <div class="entry-head"><div><h2>Dados da movimentação</h2><p class="cat-muted">Um chamado, empresa, setor e tipo de custo por comprovante.</p></div></div>
    <div class="entry-grid">
        <div><label class="form-label" for="transfer">Movimentação *</label><select id="transfer" name="transferencia_estoque" required class="form-control"><option value="0">Entrega / consumo</option><option value="1">Transferência entre empresas</option></select></div>
        <div><label class="form-label" for="origin">Empresa de origem *</label><select id="origin" name="id_empresa_origem" required class="form-control"><option value="">Selecione</option><?php departureOptions($empresas) ?></select></div>
        <div id="destBox" hidden><label class="form-label" for="dest">Empresa de destino *</label><select id="dest" name="id_empresa_destino" disabled class="form-control"><option value="">Selecione</option><?php departureOptions($empresas) ?></select></div>
        <div><label class="form-label" for="ticket">Número do chamado *</label><input id="ticket" name="numero_ticket" required maxlength="50" class="form-control" placeholder="Ticket Movidesk"></div>
        <div><label class="form-label" for="date">Data da saída *</label><input id="date" name="data_saida" type="date" required class="form-control" value="<?= h(date('Y-m-d')) ?>"></div>
        <div><label class="form-label" for="type">Tipo de custo *</label><select id="type" name="tipo_custo" required class="form-control"><option value="">Selecione</option><option value="MANUTENCAO">Manutenção</option><option value="INVESTIMENTO">Investimento</option></select></div>
        <div><label class="form-label" for="sector">Setor *</label><select id="sector" name="id_setor" required class="form-control"><option value="">Selecione</option><?php departureOptions($setores) ?></select></div>
        <div><label class="form-label" for="recipient">Responsável pelo recebimento *</label><input id="recipient" name="responsavel" required maxlength="255" class="form-control"></div>
        <div><label class="form-label" for="delivery">Responsável pela entrega *</label><input id="delivery" name="entregue_por" required maxlength="255" class="form-control" value="<?= h($_SESSION['usuario_nome']??'') ?>"></div>
        <div><label class="form-label" for="state">Estado *</label><select id="state" name="id_estado" required class="form-control"><option value="">Selecione</option><?php departureOptions($estados) ?></select></div>
        <div><label class="form-label" for="city">Cidade *</label><select id="city" name="id_cidade" required class="form-control"><option value="">Selecione</option><?php departureOptions($cidades) ?></select></div>
    </div>
    <p class="cat-muted" id="transferHint">Entrega: o custo será registrado na empresa de origem.</p>
</section>
<section class="card cat-section entry-section">
    <div class="entry-head"><div><h2>Produtos da saída</h2><p class="cat-muted">Pesquise por nome, código TIC ou código de barras. Os saldos são consultados por empresa.</p></div><button type="button" class="btn btn-primary" id="addItem"><i class="fas fa-plus"></i> Adicionar produto</button></div>
    <div id="departureItems"></div>
    <template id="departureTemplate">
        <article class="entry-item departure-item">
            <div class="entry-item-head"><strong data-role="line">Produto</strong><button type="button" class="btn btn-secondary btn-sm remove-item"><i class="fas fa-trash"></i> Remover</button></div>
            <div class="departure-grid">
                <div><label class="form-label">Produto *</label><input type="search" class="form-control entry-search product-search" maxlength="100" placeholder="Pesquisar produto ou código" aria-label="Pesquisar produto"><select class="form-control product-select" required aria-label="Produto"><option value="">Selecione</option></select></div>
                <div><label class="form-label">Quantidade *</label><input type="number" class="form-control qty" min="1" max="2147483647" step="1" required disabled aria-label="Quantidade"><p class="cat-muted available">Selecione empresa e produto.</p></div>
                <div><label class="form-label">Seleção de lotes</label><select class="form-control mode" aria-label="Seleção de lotes" disabled><option value="peps">Automática (PEPS)</option><option value="manual">Manual / IMEI</option></select><p class="cat-muted mode-hint">Lotes antigos primeiro.</p></div>
                <div class="entry-item-amount"><span class="form-label">Valor estimado</span><strong class="amount">—</strong><button type="button" class="btn btn-secondary btn-sm refresh-lots"><i class="fas fa-sync"></i> Atualizar lotes</button></div>
            </div>
            <div class="lot-error" role="status" hidden></div>
            <div class="lots-box" hidden><div class="departure-table"><table class="data-table"><thead><tr><th>Lote</th><th>Entrada</th><th>Saldo</th><th>Valor unit.</th><th>Retirar</th></tr></thead><tbody class="lots"></tbody></table></div></div>
        </article>
    </template>
</section>
<div class="entry-bottom-grid">
<section class="card cat-section entry-section"><h2>Observações</h2><label class="form-label" for="obs">Informações adicionais</label><textarea id="obs" name="observacao" maxlength="4000" rows="4" class="form-control"></textarea></section>
<section class="card cat-section entry-section entry-totals"><h2>Resumo da saída</h2><div class="entry-total-line"><span>Produtos</span><strong id="productCount">0</strong></div><div class="entry-total-line"><span>Unidades</span><strong id="unitCount">0</strong></div><div class="entry-total-final"><span id="totalLabel">Custo estimado (sem frete)</span><strong id="totalValue">—</strong></div><p class="cat-muted">Valores calculados pelo preço original de cada lote. Confirme a prévia antes de salvar.</p></section>
</div>
<div class="alert alert-danger" id="departureError" role="alert" hidden></div>
<div class="cat-actions entry-submit"><a class="btn btn-secondary" href="product_departure.php">Limpar formulário</a><button type="button" class="btn btn-primary" id="review" <?= !$ready?'disabled':'' ?>><i class="fas fa-check-double"></i> Conferir saída</button></div>
</form>
<dialog id="departureDialog" class="entry-dialog" aria-labelledby="departureReviewTitle">
    <div class="entry-dialog-head"><div><h2 id="departureReviewTitle">Conferência da saída</h2><p id="reviewContext" class="cat-muted"></p></div><button class="btn btn-secondary close-review" type="button" aria-label="Fechar"><i class="fas fa-times"></i></button></div>
    <div class="entry-dialog-body">
        <div id="reviewHeader" class="departure-review-header"></div>
        <div id="reviewLines"></div><div class="entry-review-total" id="reviewTotal"></div>
        <div id="dupWarning" class="alert alert-warning" hidden><p id="dupText"></p><label class="entry-check"><input id="dupConfirm" type="checkbox"> Conferi que esta é uma entrega distinta, mesmo usando o mesmo chamado.</label></div>
        <label class="entry-check"><input type="checkbox" id="reviewConfirm"> Conferi os produtos, quantidades, lotes e responsáveis. Autorizo a movimentação.</label>
        <p class="cat-muted">Todos os itens são salvos juntos. Qualquer falha cancela a movimentação inteira.</p>
        <div class="alert alert-danger" id="reviewError" role="alert" hidden></div>
    </div>
    <div class="entry-dialog-foot"><button class="btn btn-secondary close-review" type="button">Voltar e revisar</button><button class="btn btn-primary" type="button" id="confirm"><i class="fas fa-check"></i> Confirmar saída</button></div>
</dialog>
<script type="application/json" id="departureData"><?= json_encode(['produtos'=>$produtos,'maxItens'=>DEPARTURE_MAX_ITENS,'ready'=>$ready],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR) ?></script>
<script src="/centro_de_custos/assets/saida.js?v=1" defer></script>
<?php catalogFoot(); ?>
