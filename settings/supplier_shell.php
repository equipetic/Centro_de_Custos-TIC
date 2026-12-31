<?php
require_once(__DIR__.'/../product/catalog_shell.php');
function supplierHead(string $title): void {catalogHead($title);echo '<link rel="stylesheet" href="/centro_de_custos/assets/fornecedores.css?v=1">';}
function supplierNotice(bool $ready): void {if(!$ready){?><div class="alert alert-warning" role="status">Os dados complementares estão indisponíveis. Solicite ao administrador a execução de <code>migrations/2026_12_31_fornecedores.sql</code>. A consulta ao cadastro antigo e às compras continua disponível; as gravações estão bloqueadas.</div><?php }}
function supplierBadge($active): void { ?><span class="cat-badge <?= (int)$active===1?'active':'warning' ?>"><?= (int)$active===1?'Ativo':'Inativo' ?></span><?php }
function supplierMetric(string $title,string $value,string $desc,string $icon): void { ?><div class="cat-metric"><div class="cat-metric-top"><?= h($title) ?><i class="fas <?= h($icon) ?>" aria-hidden="true"></i></div><strong><?= h($value) ?></strong><span class="cat-muted"><?= h($desc) ?></span></div><?php }
function supplierPeriodFields(array $f,array $empresas): void { ?>
<div><label for="data_inicio" class="form-label">De</label><input type="date" name="data_inicio" id="data_inicio" class="form-control" value="<?= h($f['data_inicio']) ?>"></div>
<div><label for="data_fim" class="form-label">Até</label><input type="date" name="data_fim" id="data_fim" class="form-control" value="<?= h($f['data_fim']) ?>"></div>
<div><label for="empresa" class="form-label">Empresa das compras</label><select class="form-control" name="empresa" id="empresa"><option value="">Todas</option><?php foreach($empresas as $e): ?><option value="<?= (int)$e['id'] ?>" <?= (string)$e['id']===$f['empresa']?'selected':'' ?>><?= h($e['nome']) ?></option><?php endforeach ?></select></div>
<?php }
function supplierInput(string $name,string $label,$value,int $max=255,string $type='text',bool $required=false): void { ?>
<div><label for="<?= h($name) ?>" class="form-label"><?= h($label) ?><?= $required?' *':'' ?></label><input class="form-control" id="<?= h($name) ?>" name="<?= h($name) ?>" type="<?= h($type) ?>" maxlength="<?= $max ?>" value="<?= h($value??'') ?>"<?= $required?' required':'' ?>></div>
<?php }
function supplierNf(array $row): void {
    if(!empty($row['id_documento'])){ ?><a class="cat-link" href="../product/product_entry_receipt.php?id=<?= (int)$row['id_documento'] ?>">Recebimento #<?= (int)$row['id_documento'] ?></a><?php }
    elseif(!empty($row['nf'])){ ?><a class="cat-link" target="_blank" rel="noopener" href="../nota_fiscal.php?arquivo=<?= rawurlencode(basename(str_replace('\\','/',(string)$row['nf']))) ?>">Consultar NF</a><?php }
    else echo '—';
}
function supplierPagination(string $path,array $f,int $pagina,int $paginas,array $extra=[]): void {
    if($paginas<=1)return;
    ?><div class="cat-paging"><span class="cat-muted">Página <?= $pagina ?> de <?= $paginas ?></span><div class="pagination">
    <?php if($pagina>1): ?><a class="page-btn" href="<?= h(supplierUrl($path,$f,$extra+['pagina'=>$pagina-1])) ?>">Anterior</a><?php endif ?>
    <?php if($pagina<$paginas): ?><a class="page-btn" href="<?= h(supplierUrl($path,$f,$extra+['pagina'=>$pagina+1])) ?>">Próxima</a><?php endif ?>
    </div></div><?php
}
function supplierHistory(array $rows): void {
    $labels=['nome'=>'Nome','ativo'=>'Situação','cnpj'=>'CNPJ','razao_social'=>'Razão social','contato'=>'Contato','email'=>'E-mail','telefone'=>'Telefone','cidade'=>'Cidade','uf'=>'UF','observacoes'=>'Observações'];
    if(!$rows){echo '<p class="cat-muted">Nenhum registro de alteração nesta versão.</p>';return;}
    foreach($rows as $r){
        $before=json_decode((string)$r['dados_antes'],true);$after=json_decode((string)$r['dados_depois'],true);
        ?><article class="cat-history"><details><summary><?= h(['CRIACAO'=>'Criação','EDICAO'=>'Edição','DESATIVACAO'=>'Desativação','REATIVACAO'=>'Reativação'][$r['evento']]??$r['evento']) ?> · <?= h($r['usuario_nome']) ?> · <?= h(catalogDate($r['criado_em'])) ?> <?= h(substr($r['criado_em'],11,5)) ?></summary>
        <?php if($r['motivo']): ?><p class="cat-pre"><?= h($r['motivo']) ?></p><?php endif ?>
        <dl><?php foreach($labels as $k=>$label): if(!is_array($after)||!array_key_exists($k,$after)||($before[$k]??null)===$after[$k])continue;
            $fmt=static fn($v)=>$k==='ativo'?($v===null?'—':((int)$v===1?'Ativo':'Inativo')):($v??'—'); ?>
            <dt><?= h($label) ?></dt><dd><?php if(is_array($before)): ?><?= h($fmt($before[$k]??null)) ?> → <?php endif ?><?= h($fmt($after[$k])) ?></dd>
        <?php endforeach ?></dl></details></article><?php
    }
}
