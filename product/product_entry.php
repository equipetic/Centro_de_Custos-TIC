<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/entry_rules.php');
require_once(__DIR__.'/catalog_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
garantirEstruturaProdutos($mysqli);
$ready=entryPrepare($mysqli,true);
$catalogo= catalogPrepare($mysqli,false);
$empresas=catalogQuery($mysqli,'SELECT id,nome FROM empresas WHERE ativo=1 ORDER BY nome');
$fornecedores=catalogQuery($mysqli,'SELECT id,nome FROM fornecedores WHERE ativo=1 ORDER BY nome');
$produtos=catalogQuery($mysqli,'SELECT p.id,p.nome,p.marca,p.modelo,p.controla_serie,m.codigo_barras FROM produtos p'.catalogMetaJoin($catalogo).' WHERE p.ativo=1 ORDER BY p.nome,p.id');
$produtos=array_map(static fn($p)=>['id'=>(int)$p['id'],'nome'=>rotuloProduto($p),'codigo'=>catalogCode((int)$p['id']),'marca'=>$p['marca'],'modelo'=>$p['modelo'],'serie'=>(int)$p['controla_serie']===1,'barras'=>$p['codigo_barras']],$produtos);
$draft=$_SESSION['entry_draft']??[];unset($_SESSION['entry_draft']);
$token=$draft['entrada_token']??'';
if (!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token)) $token=bin2hex(random_bytes(32));
$reanexar=!empty($_SESSION['entry_reanexar']);unset($_SESSION['entry_reanexar']);
$seed=['produtos'=>$produtos,'itens'=>$draft['itens']??[],'maxItens'=>ENTRY_MAX_ITENS,'maxCentavos'=>ENTRY_MAX_CENTAVOS,'ready'=>$ready];
catalogHead('Entrada de produtos');
?>
<link rel="stylesheet" href="/centro_de_custos/assets/entrada.css">
<header class="page-header"><?php catalogHeading('Entrada de produtos','Registre compras e recebimentos com conferência de itens e lotes.','fa-arrow-down'); ?><div class="cat-actions"><a class="btn btn-secondary" href="product_rel_entry.php"><i class="fas fa-list"></i> Relatório de entradas</a></div></header>
<?php foreach(['success'=>'success','error'=>'danger'] as $k=>$tipo): if(isset($_SESSION[$k])): ?><div role="alert" class="alert alert-<?= $tipo ?>"><?= h($_SESSION[$k]) ?></div><?php unset($_SESSION[$k]);endif;endforeach ?>
<?php if (!$ready): ?><div class="alert alert-warning">Recebimentos indisponíveis. Execute <code>migrations/2026_12_31_entrada_documentos.sql</code> se o banco não permitir criar tabelas.</div><?php endif ?>
<?php if ($reanexar): ?><div class="alert alert-warning">Os dados digitados foram recuperados. Selecione novamente o anexo da nota fiscal antes de conferir.</div><?php endif ?>
<noscript><div class="alert alert-danger">Ative o JavaScript para adicionar itens e conferir a entrada.</div></noscript>
<form id="formEntrada" method="post" action="product_entry_handler.php" enctype="multipart/form-data">
<input type="hidden" name="csrf_token" value="<?= h(catalogCsrf()) ?>">
<input type="hidden" name="entrada_token" value="<?= h($token) ?>">
<input type="hidden" name="review_signature" id="reviewSignature" value="">
<input type="hidden" name="confirmado" id="confirmado" value="0">
<section class="card cat-section entry-section">
    <div class="entry-head"><div><h2>Dados do recebimento</h2><p class="cat-muted">Uma empresa e um fornecedor por nota ou recebimento.</p></div><button class="btn btn-secondary" type="button" id="importXml"><i class="fas fa-file-code"></i> Importar XML</button><input id="xmlFile" type="file" accept=".xml,application/xml,text/xml" hidden></div>
    <div class="entry-grid">
        <div><label class="form-label" for="empresa">Empresa *</label><select name="id_empresa" id="empresa" required class="form-control"><option value="">Selecione a empresa</option><?php foreach($empresas as $e): ?><option value="<?= (int)$e['id'] ?>" <?= (string)($draft['id_empresa']??'')===(string)$e['id']?'selected':'' ?>><?= h($e['nome']) ?></option><?php endforeach ?></select></div>
        <div><label class="form-label" for="fornecedor">Fornecedor *</label><select id="fornecedor" name="id_fornecedor" required class="form-control"><option value="">Selecione o fornecedor</option><?php foreach($fornecedores as $f): ?><option value="<?= (int)$f['id'] ?>" <?= (string)($draft['id_fornecedor']??'')===(string)$f['id']?'selected':'' ?>><?= h($f['nome']) ?></option><?php endforeach ?></select></div>
        <div><label class="form-label" for="dataEntrada">Data de entrada *</label><input type="date" id="dataEntrada" name="data_entrada" class="form-control" value="<?= h(($draft['data_entrada']??'')?:date('Y-m-d')) ?>" required></div>
    </div>
    <div class="entry-grid entry-doc-grid">
        <div><label class="form-label" for="numeroNF">Número da NF</label><input id="numeroNF" type="text" inputmode="numeric" name="numero_nf" maxlength="20" class="form-control" value="<?= h($draft['numero_nf']??'') ?>" placeholder="Ex.: 12345"></div>
        <div><label class="form-label" for="serieNF">Série da NF</label><input id="serieNF" type="text" inputmode="numeric" name="serie_nf" maxlength="10" class="form-control" value="<?= h($draft['serie_nf']??'') ?>" placeholder="Ex.: 1"></div>
        <div><label class="form-label" for="chaveNFe">Chave NF-e / NFC-e (44 dígitos)</label><input id="chaveNFe" type="text" name="chave_nfe" maxlength="64" inputmode="numeric" class="form-control" value="<?= h($draft['chave_nfe']??'') ?>" placeholder="Opcional"></div>
    </div>
    <p class="cat-muted">Use número e série juntos ou a chave de acesso para bloquear uma nota já registrada. Se a compra não tiver identificação, deixe os campos em branco.</p>
    <div id="xmlStatus" class="alert alert-info entry-xml-status" hidden role="status"></div>
</section>
<section class="card cat-section entry-section">
    <div class="entry-head"><div><h2>Itens do recebimento</h2><p class="cat-muted">Cada linha gera um lote. O produto pode ser localizado pelo nome, código TIC ou código de barras.</p></div><button type="button" class="btn btn-primary" id="adicionar"><i class="fas fa-plus"></i> Adicionar item</button></div>
    <div id="itens"></div>
    <template id="itemTemplate">
        <article class="entry-item">
            <div class="entry-item-head"><strong data-role="linha">Item</strong><button type="button" class="btn btn-sm btn-secondary entry-remove"><i class="fas fa-trash" aria-hidden="true"></i> Remover</button></div>
            <div class="entry-xml-item cat-muted" hidden></div>
            <input type="hidden" data-field="xml_nome">
            <div class="entry-item-grid">
                <div class="entry-product"><label class="form-label">Produto *</label><input class="form-control entry-search" type="search" placeholder="Pesquisar produto ou código" maxlength="100" aria-label="Pesquisar produto"><select class="form-control entry-product-select" data-field="id_produto" required aria-label="Selecionar produto"><option value="">Selecione um produto</option></select></div>
                <div><label class="form-label">Quantidade *</label><input type="number" min="1" max="2147483647" step="1" data-field="quantidade" required class="form-control entry-qty"></div>
                <div><label class="form-label">Valor unitário *</label><input type="text" maxlength="20" inputmode="decimal" data-field="valor_unitario" required class="form-control entry-price" placeholder="0,00"></div>
                <div class="entry-item-amount"><span class="form-label">Subtotal</span><strong data-role="subtotal">R$ 0,00</strong><span class="cat-muted" data-role="frete">Frete: —</span></div>
            </div>
            <div class="entry-series" hidden><label class="form-label">IMEI / número de série de cada aparelho *</label><textarea class="form-control" rows="3" data-field="series" disabled placeholder="Um IMEI ou número de série por linha"></textarea><p class="cat-muted" data-role="seriesCount">Informe um por unidade.</p></div>
        </article>
    </template>
</section>
<div class="entry-bottom-grid">
<section class="card cat-section entry-section">
    <h2>Anexo e observações</h2>
    <label class="form-label" for="nf">Nota fiscal / comprovante (PDF ou DOCX, até 2 MB)</label><input id="nf" name="nf" type="file" class="form-control" accept=".pdf,.docx">
    <p class="cat-muted">O mesmo anexo será vinculado a todos os lotes desse recebimento.</p>
    <label class="form-label" for="obs" style="display:block;margin-top:12px">Observações</label><textarea id="obs" name="observacao" class="form-control" rows="3" maxlength="4000" placeholder="Informações adicionais"><?= h($draft['observacao']??'') ?></textarea>
</section>
<section class="card cat-section entry-section entry-totals">
    <h2>Resumo da entrada</h2><div class="entry-total-line"><span>Itens</span><strong id="totalItens">0</strong></div><div class="entry-total-line"><span>Unidades</span><strong id="totalUnidades">0</strong></div>
    <label class="form-label" for="frete">Frete total (R$)</label><input name="frete" id="frete" type="text" inputmode="decimal" maxlength="20" class="form-control" placeholder="0,00" value="<?= h(($draft['frete']??'')?:'0,00') ?>">
    <div class="entry-total-line"><span>Subtotal dos produtos</span><strong id="subtotalGeral">R$ 0,00</strong></div>
    <div class="entry-total-final"><span>Total do recebimento</span><strong id="totalGeral">R$ 0,00</strong></div>
    <p class="cat-muted">Frete dividido proporcionalmente ao subtotal de cada item, com ajuste exato dos centavos.</p>
</section>
</div>
<div id="entryError" class="alert alert-danger" role="alert" hidden></div>
<div class="cat-actions entry-submit"><a class="btn btn-secondary" href="product_entry.php">Limpar formulário</a><button type="button" class="btn btn-primary" id="revisar" <?= !$ready?'disabled':'' ?>><i class="fas fa-check-double"></i> Conferir entrada</button></div>
<dialog id="reviewDialog" class="entry-dialog" aria-labelledby="reviewTitle">
    <div class="entry-dialog-head"><div><h2 id="reviewTitle">Conferência do recebimento</h2><p class="cat-muted" id="reviewContext"></p></div><button class="btn btn-secondary entry-close" type="button"><i class="fas fa-times"></i><span class="entry-sr">Fechar</span></button></div>
    <div class="entry-dialog-body">
        <div id="reviewLines"></div>
        <div class="entry-review-total" id="reviewTotal"></div>
        <div class="alert alert-warning" id="priceWarning" hidden><div id="priceMessages"></div><label class="entry-check"><input type="checkbox" name="confirmar_preco" id="confirmarPreco" value="1" disabled> Conferi os preços com o documento e confirmo os valores sinalizados.</label></div>
        <div class="alert alert-warning" id="duplicateWarning" hidden><p id="duplicateMessage"></p><label class="entry-check"><input type="checkbox" name="confirmar_duplicidade" id="confirmarDuplicidade" value="1" disabled> Conferi que se trata de um recebimento distinto.</label></div>
        <p class="cat-muted">Ao confirmar, todos os itens serão gravados juntos. Se houver erro em qualquer linha, a entrada inteira será cancelada.</p>
    </div>
    <div class="entry-dialog-foot"><button class="btn btn-secondary entry-close" type="button">Voltar e revisar</button><button class="btn btn-primary" id="confirmarEntrada" type="button"><i class="fas fa-check"></i> Confirmar recebimento</button></div>
</dialog>
</form>
<script type="application/json" id="entryData"><?= json_encode($seed,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR) ?></script>
<script src="/centro_de_custos/assets/entrada.js" defer></script>
<?php catalogFoot(); ?>
