<?php
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/catalog_rules.php');
require_once(__DIR__ . '/catalog_shell.php');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
garantirEstruturaProdutos($mysqli);
$editar ??= false;
$ready=catalogPrepare($mysqli,true);
$admin=catalogAdmin();
$csrf=catalogCsrf();
$id=0;
$p=['nome'=>'','marca'=>'','modelo'=>'','id_categoria'=>'','descricao'=>'','estoque_minimo'=>'','controla_serie'=>0,'codigo_barras'=>'','ativo'=>1];
if ($editar) {
    $id=(int)filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $p=$id?catalogProduct($mysqli,$id,$ready):null;
    if (!$p) {http_response_code(404);die('Produto não encontrado.');}
}
$snapshot=$editar?hash('sha256',json_encode(catalogSnapshot($p),JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)):'';
$erro='';$parecidos=[];$nova_categoria='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $locked=false;$tx=false;$saved=false;
    try {
        catalogCheckCsrf();
        if (!$ready) throw new DomainException('A estrutura do catálogo está indisponível. Solicite a execução da migração.');
        foreach (['nome','marca','modelo'] as $k) $p[$k]=catalogText($_POST[$k]??'');
        foreach (['descricao','estoque_minimo','id_categoria','codigo_barras'] as $k) {
            $value=$_POST[$k]??'';
            if (!is_string($value)) throw new DomainException('Campo inválido.');
            $p[$k]=trim($value);
        }
        $p['controla_serie']=($_POST['controla_serie']??'')==='1'?1:0;
        $nova_categoria=catalogText($_POST['nova_categoria']??'');
        if ($editar) $snapshot=is_string($_POST['snapshot']??null)?$_POST['snapshot']:'';
        if ($p['nome']===''||mb_strlen($p['nome'])>100) throw new DomainException('Informe um nome de produto de até 100 caracteres.');
        if (mb_strlen($p['marca'])>50||mb_strlen($p['modelo'])>100) throw new DomainException('Marca: até 50 caracteres. Modelo: até 100 caracteres.');
        if (strlen($p['descricao'])>60000) throw new DomainException('A descrição está muito longa.');
        if (!$editar && preg_match('/\bIMEI|\d{15}/i',$p['nome'])) throw new DomainException('Não coloque o IMEI no nome. Informe os aparelhos na entrada do produto.');
        $minimo=$p['estoque_minimo']===''?null:ticMinimoInformado($p['estoque_minimo']);
        $barcode=catalogBarcode($p['codigo_barras']);
        catalogLock($mysqli);$locked=true;
        $mysqli->begin_transaction();$tx=true;
        $antes=$editar?catalogProduct($mysqli,$id,true,true):null;
        if ($editar && (!$antes || !hash_equals(hash('sha256',json_encode(catalogSnapshot($antes),JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)),$snapshot)))
            throw new DomainException('O cadastro mudou desde a consulta. Reabra a edição antes de salvar.');
        // Não impede manutenção de duplicatas legadas se a identidade do produto não foi alterada.
        if (!$antes || catalogKey($antes)!==catalogKey($p)) {
            $igual=catalogDuplicate($mysqli,$p,$id);
            if ($igual) throw new DomainException('Já existe um cadastro igual: '.catalogCode((int)$igual['id']).' ('.($igual['ativo']?'ativo':'inativo').'). Localize-o na lista e utilize o cadastro existente.');
        }
        if ($barcode!==null && catalogQuery($mysqli,'SELECT id_produto FROM produto_catalogo_meta WHERE codigo_barras=? AND id_produto<>?','si',[$barcode,$id]))
            throw new DomainException('Esse código de barras já está vinculado a outro produto, inclusive inativo.');
        if ($editar && !$p['controla_serie'] && catalogQuery($mysqli,"SELECT id FROM produto_aparelhos WHERE id_produto=? AND situacao='ESTOQUE' LIMIT 1 FOR UPDATE",'i',[$id]))
            throw new DomainException('Não é possível desligar o controle: há aparelhos identificados em estoque.');
        if (($_POST['confirmar_parecido']??'')!=='1' && (!$antes || catalogKey($antes)!==catalogKey($p))) {
            $parecidos=array_filter(produtosParecidos($mysqli,$p['nome'],$p['marca'],$p['modelo'],$id),fn($x)=>$x['semelhanca']>=0.8);
        }
        if ($parecidos) {
            $mysqli->rollback();$tx=false;
        } else {
            if ($p['id_categoria']==='nova') {
                if (!$admin) throw new DomainException('Somente administradores podem criar categorias.');
                if ($nova_categoria===''||mb_strlen($nova_categoria)>60) throw new DomainException('Informe uma categoria de até 60 caracteres.');
                $categoria=catalogQuery($mysqli,'SELECT id,nome,sugere_serie FROM categorias_produto WHERE nome=?','s',[$nova_categoria])[0]??null;
                if (!$categoria) {
                    $catId=catalogExec($mysqli,'INSERT INTO categorias_produto(nome) VALUES (?)','s',[$nova_categoria]);
                    $categoria=['id'=>$catId,'nome'=>$nova_categoria,'sugere_serie'=>0];
                    catalogAudit($mysqli,null,$catId,'CATEGORIA_CRIADA',null,$categoria);
                }
                $idCategoria=(int)$categoria['id'];
            } else {
                if (!ctype_digit($p['id_categoria'])||(int)$p['id_categoria']<1) throw new DomainException('Escolha uma categoria.');
                $idCategoria=(int)$p['id_categoria'];
                if (!catalogQuery($mysqli,'SELECT id FROM categorias_produto WHERE id=?','i',[$idCategoria])) throw new DomainException('Categoria inválida.');
            }
            $modelo=$p['modelo']!==''?$p['modelo']:null;
            $descricao=$p['descricao']!==''?$p['descricao']:null;
            if ($editar) {
                catalogExec($mysqli,'UPDATE produtos SET nome=?,marca=?,modelo=?,id_categoria=?,descricao=?,estoque_minimo=?,controla_serie=? WHERE id=?',
                    'sssisiii',[$p['nome'],$p['marca'],$modelo,$idCategoria,$descricao,$minimo,$p['controla_serie'],$id]);
            } else {
                $id=catalogExec($mysqli,'INSERT INTO produtos(nome,marca,modelo,id_categoria,descricao,estoque_minimo,controla_serie,ativo) VALUES (?,?,?,?,?,?,?,1)',
                    'sssisii',[$p['nome'],$p['marca'],$modelo,$idCategoria,$descricao,$minimo,$p['controla_serie']]);
            }
            if ($id<1) throw new RuntimeException('Identificador do produto indisponível.');
            if (catalogQuery($mysqli,'SELECT id_produto FROM produto_catalogo_meta WHERE id_produto=? FOR UPDATE','i',[$id])) {
                catalogExec($mysqli,'UPDATE produto_catalogo_meta SET codigo_barras=? WHERE id_produto=?','si',[$barcode,$id]);
            } else {
                catalogExec($mysqli,'INSERT INTO produto_catalogo_meta(id_produto,codigo_barras) VALUES (?,?)','is',[$id,$barcode]);
            }
            $depois=catalogProduct($mysqli,$id,true);
            if (!$depois) throw new RuntimeException('Produto não localizado após gravação.');
            catalogAudit($mysqli,$id,$idCategoria,$editar?'EDITADO':'CRIADO',catalogSnapshot($antes),catalogSnapshot($depois));
            $mysqli->commit();$tx=false;$saved=true;
        }
    } catch (Throwable $e) {
        if ($tx) {$mysqli->rollback();$tx=false;}
        if ($e instanceof DomainException) $erro=$e->getMessage();
        else {error_log('Catálogo TIC [form]: '.$e->getMessage());$erro='Erro ao salvar. Nenhuma alteração foi confirmada.';}
    } finally {if ($locked) catalogUnlock($mysqli);}
    if ($saved) {
        $_SESSION['catalog_success']=$editar?'Produto atualizado com sucesso!':'Produto cadastrado com sucesso!';
        header('Location: product_details.php?id='.$id);exit;
    }
    if (!$editar) $id=0;
}
$categorias=catalogQuery($mysqli,"SELECT id,nome,sugere_serie FROM categorias_produto ORDER BY nome='Outros',nome");
$marcas=catalogQuery($mysqli,"SELECT DISTINCT TRIM(marca) marca FROM produtos WHERE TRIM(marca)<>'' ORDER BY marca");
$titulo=$editar?'Editar produto':'Novo produto';
catalogHead($titulo);
?>
    <style>
        [hidden] { display: none !important; }
        .opcao-serie {
            display: flex; gap: 10px; align-items: flex-start; cursor: pointer;
            border: 1px solid var(--border); border-radius: var(--radius-sm); padding: 12px 14px;
        }
        .opcao-serie input { width: 16px; height: 16px; margin-top: 2px; accent-color: var(--accent); }
        .opcao-serie strong { display: block; font-size: 13.5px; font-weight: 500; color: var(--ink); }
        .parecidos ul { margin: 6px 0 0 18px; }
        .parecidos a { color: inherit; text-decoration: underline; }
        textarea.form-control { height: auto; resize: vertical; }
    </style>
            <header class="page-header"><?php catalogHeading($titulo, $editar ? catalogCode($id) . ' · Informações cadastrais' : 'Cadastre um item do catálogo.'); ?>
                <div class="cat-actions"><a href="<?= $editar?'product_details.php?id='.$id:'product_menu.php' ?>" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Voltar</a></div>
            </header>
            <?php if (!$ready) catalogMigrationNotice(); ?>
            <?php if ($erro): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i>
                    <?= h($erro) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="" id="formProduto" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <?php if ($editar): ?><input type="hidden" name="snapshot" value="<?= h($snapshot) ?>"><?php endif ?>

            <div class="card cat-form">
                <div class="card-header">
                    <span class="card-header-title"><i class="fas fa-box"></i> Dados do Produto</span>
                </div>
                <div class="card-body">
                    <div class="cat-info"><div><span class="cat-muted">Código interno</span><strong><?= $editar?h(catalogCode($id)):'Gerado automaticamente ao salvar' ?></strong></div><div><span class="cat-muted">Situação</span><strong><?= $p['ativo']?'Ativo':'Inativo' ?></strong></div></div>
                    <h2 class="cat-form-section">Identificação</h2>

                    <div class="form-group">
                        <label class="form-label" for="nome">Nome do Produto <span class="form-required">*</span></label>
                        <input type="text" class="form-control" id="nome" name="nome" required maxlength="100" autofocus
                               placeholder="Ex.: Celular Samsung Galaxy A57 128GB" value="<?= h($p['nome']) ?>">
                        <span class="form-hint">O que é o item, sem IMEI e sem nome de pessoa.</span>
                    </div>

                    <div class="alert alert-warning parecidos" id="avisoParecidos" <?= $parecidos ? '' : 'hidden' ?>>
                        <i class="fas fa-exclamation-triangle"></i>
                        <div>
                            <span>Já existem produtos parecidos. Veja se não é um destes:</span>
                            <ul id="listaParecidos">
                                <?php foreach ($parecidos as $x): ?>
                                    <li><a href="product_details.php?id=<?= (int)$x['id'] ?>" target="_blank" rel="noopener"><?= h($x['rotulo']) ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="id_categoria">Categoria <span class="form-required">*</span></label>
                            <select class="form-control" id="id_categoria" name="id_categoria" required>
                                <option value="">Selecione</option>
                                <?php foreach ($categorias as $c): ?>
                                    <option value="<?= (int) $c['id'] ?>" data-serie="<?= (int) $c['sugere_serie'] ?>" <?= (string) $c['id'] === (string) $p['id_categoria'] ? 'selected' : '' ?>><?= h($c['nome']) ?></option>
                                <?php endforeach; ?>
                                <?php if ($admin): ?><option value="nova" <?= $p['id_categoria'] === 'nova' ? 'selected' : '' ?>>+ Nova categoria...</option><?php endif ?>
                            </select>
                        </div>
                        <div class="form-group" id="grupoNovaCategoria" hidden>
                            <label class="form-label" for="nova_categoria">Nome da nova categoria <span class="form-required">*</span></label>
                            <input type="text" class="form-control" id="nova_categoria" name="nova_categoria" maxlength="60" value="<?= h($nova_categoria) ?>">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="marca">Marca</label>
                            <input type="text" class="form-control" id="marca" name="marca" maxlength="50" list="marcas"
                                   placeholder="Ex.: Samsung" value="<?= h($p['marca']) ?>">
                            <datalist id="marcas">
                                <?php foreach ($marcas as $m): ?><option value="<?= h($m['marca']) ?>"></option><?php endforeach ?>
                            </datalist>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="modelo">Modelo</label>
                            <input type="text" class="form-control" id="modelo" name="modelo" maxlength="100"
                                   placeholder="Ex.: SM-A576B" value="<?= h($p['modelo']) ?>">
                        </div>
                    </div>

                    <div class="form-group"><label class="form-label" for="codigo_barras">Código de barras (opcional)</label><input type="text" class="form-control" id="codigo_barras" name="codigo_barras" maxlength="64" value="<?= h($p['codigo_barras']??'') ?>" placeholder="Código da embalagem, se houver"><span class="form-hint">Único por produto. A leitura por scanner fica para uma etapa posterior.</span></div>
                    <div class="form-group">
                        <label class="form-label" for="descricao">Descrição / especificações</label>
                        <textarea class="form-control" id="descricao" name="descricao" rows="3"
                                  placeholder="Ex.: processador i5 10400, placa-mãe H510, 16GB DDR4, SSD 480GB"><?= h($p['descricao']) ?></textarea>
                    </div>

                    <h2 class="cat-form-section">Controle de estoque</h2>
                    <div class="form-group">
                        <label class="opcao-serie">
                            <input type="checkbox" name="controla_serie" id="controla_serie" value="1" <?= $p['controla_serie'] ? 'checked' : '' ?>>
                            <span>
                                <strong>Controlar IMEI / nº de série</strong>
                                <span class="form-hint">Um só cadastro para vários aparelhos. O IMEI de cada um é informado na entrada e escolhido na saída.</span>
                            </span>
                        </label>
                    </div>

                    <div class="form-group" style="max-width:220px;">
                        <label class="form-label" for="estoque_minimo">Estoque mínimo padrão</label>
                        <input type="number" class="form-control" id="estoque_minimo" name="estoque_minimo" min="0" max="1000000" step="1"
                               placeholder="<?= ESTOQUE_MINIMO_PADRAO ?>" value="<?= h($p['estoque_minimo']) ?>">
                        <span class="form-hint">Vazio usa <?= ESTOQUE_MINIMO_PADRAO ?>. Personalize por empresa nos detalhes da Gestão de estoque.</span>
                    </div>

                    <div class="form-footer">
                        <a href="product_menu.php" class="btn btn-secondary">Cancelar</a>
                        <?php if ($parecidos): ?>
                            <button type="submit" name="confirmar_parecido" value="1" class="btn btn-primary" <?= !$ready?'disabled':'' ?>>
                                <i class="fas fa-check"></i> Salvar mesmo assim
                            </button>
                        <?php else: ?>
                            <button type="submit" class="btn btn-primary" <?= !$ready?'disabled':'' ?>>
                                <i class="fas fa-check"></i> <?= $editar ? 'Salvar' : 'Cadastrar' ?>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            </form>

    <script>
    (function () {
        const $ = id => document.getElementById(id);

        // Categoria: mostra o campo "nova" e sugere o controle de IMEI
        function atualizarCategoria() {
            const nova = $('id_categoria').value === 'nova';
            $('grupoNovaCategoria').hidden = !nova;
            $('nova_categoria').required = nova;
        }
        $('id_categoria').addEventListener('change', function () {
            atualizarCategoria();
            if (this.selectedOptions[0].dataset.serie === '1') $('controla_serie').checked = true;
        });
        atualizarCategoria();

        // Produtos parecidos enquanto digita
        let espera, ultima = 0;
        function buscarParecidos() {
            clearTimeout(espera);
            const n = ++ultima;
            espera = setTimeout(async () => {
                let lista = [];
                if ($('nome').value.trim().length >= 3) {
                    const q = new URLSearchParams({ nome: $('nome').value, marca: $('marca').value, modelo: $('modelo').value, id: <?= (int) $id ?> });
                    try {
                        const r = await fetch('ajax/buscar_similares.php?' + q);
                        if (r.ok) lista = await r.json();
                    } catch (e) { return; }
                }
                if (n !== ultima) return;
                $('listaParecidos').replaceChildren(...lista.map(p => {
                    const li = document.createElement('li'), a = document.createElement('a');
                    a.href = 'product_details.php?id=' + p.id; a.target = '_blank'; a.rel = 'noopener'; a.textContent = p.rotulo;
                    li.append(a);
                    return li;
                }));
                $('avisoParecidos').hidden = lista.length === 0;
            }, 350);
        }
        ['nome', 'marca', 'modelo'].forEach(id => $(id).addEventListener('input', buscarParecidos));
    })();
    </script>

<?php catalogFoot(); ?>
