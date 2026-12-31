<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/entry_rules.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
if ($_SERVER['REQUEST_METHOD']!=='POST') {header('Location: product_entry.php');exit;}
try {catalogCheckCsrf();} catch(Throwable $e) {$_SESSION['error']='Sessão do formulário expirada.';header('Location: product_entry.php');exit;}
$locked=false;$tx=false;$salvo=false;$commitTentado=false;$caminho=null;$recebimento=0;
try {
    garantirEstruturaProdutos($mysqli);
    if (!entryPrepare($mysqli,true)) throw new DomainException('Estrutura de recebimentos indisponível. Execute a migração 2026_12_31_entrada_documentos.sql.');
    $p=entryPayload($_POST);
    $upload=entryUpload($_FILES['nf']??null);
    if (($_POST['confirmado']??'')!=='1'||!is_string($_POST['review_signature']??null)||
        !hash_equals(entrySignature($p+['arquivo_hash'=>$upload['hash']]),$_POST['review_signature']))
        throw new DomainException('Confira os itens novamente antes de registrar a entrada.');
    $confirmouPreco=($_POST['confirmar_preco']??'')==='1';
    $confirmouDup=($_POST['confirmar_duplicidade']??'')==='1';
    entryLock($mysqli);$locked=true;
    $mysqli->begin_transaction();$tx=true;
    // A trava por documento e as chaves únicas impedem reenvios e notas repetidas, inclusive entre sessões.
    $duplicidade=entryDuplicate($mysqli,$p,$upload['hash']);
    if ($duplicidade!==null&&!$confirmouDup) throw new DomainException($duplicidade.' Reabra a conferência.');
    // Trava todos os produtos por ID crescente, antes de consultar lotes ou saldos.
    $ver=entryProducts($mysqli,$p,true);
    $pares=entryCheckPairs($mysqli,$p,true);
    entryConfirmSeries($mysqli,$p);
    foreach ($ver['avisos'] as $i=>$v) if ($v['aviso']!==null&&!$confirmouPreco)
        throw new DomainException('Item '.($i+1).': '.$v['aviso'].' Reabra a conferência e confirme o preço.');
    $arquivo=null;
    if ($upload['hash']!==null) $arquivo='nf_'.bin2hex(random_bytes(16)).'.'.$upload['ext'];
    $uid=(int)$_SESSION['id'];$usuario=mb_substr((string)($_SESSION['usuario_nome']??'Usuário'),0,255);
    $recebimento=catalogExec($mysqli,'INSERT INTO entrada_documentos(token,id_empresa,id_fornecedor,empresa_nome,fornecedor_nome,numero_nf,serie_nf,chave_nfe,referencia_nf,fingerprint,arquivo_sha256,data_entrada,valor_itens,frete,valor_total,nf_arquivo,observacao,id_usuario,usuario_nome,confirmou_duplicidade)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        'siissssssssssssssisi',[$p['token'],$p['empresa'],$p['fornecedor'],$ver['empresa_nome'],$ver['fornecedor_nome'],$p['numero_nf'],$p['serie_nf'],$p['chave_nfe'],$p['referencia_nf'],$p['fingerprint'],$upload['hash'],$p['data'],entryDecimal($p['subtotal']),entryDecimal($p['frete']),entryDecimal($p['total']),$arquivo,$p['observacao']?:null,$uid,$usuario,$duplicidade!==null?1:0]);
    if ($recebimento<1) throw new RuntimeException('ID do recebimento indisponível.');
    foreach ($p['linhas'] as $i=>$l) {
        // Cada linha vira um lote. Os relatórios continuam lendo os valores das entradas como antes.
        $idLote=catalogExec($mysqli,'INSERT INTO entrada_produto(id_empresa,id_produto,id_fornecedor,quantidade,valor_unitario,frete,valor_total,data_entrada,nf,observacao)
            VALUES (?,?,?,?,?,?,?,?,?,?)','iiiissssss',[$p['empresa'],$l['id_produto'],$p['fornecedor'],$l['quantidade'],entryDecimal($l['preco']),entryDecimal($l['frete']),entryDecimal($l['total']),$p['data'],$arquivo,$p['observacao']?:null]);
        if ($idLote<1) throw new RuntimeException('ID do lote indisponível.');
        registrarAparelhos($mysqli,$l['id_produto'],$idLote,$l['series']);
        $aviso=$ver['avisos'][$i]['aviso'];
        catalogExec($mysqli,'INSERT INTO entrada_documento_itens(id_entrada,id_documento,linha,id_produto,produto_nome,quantidade_original,valor_unitario,frete,valor_total,series_originais,aviso_preco,confirmou_preco)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)','iiiisisssssi',[$idLote,$recebimento,$i+1,$l['id_produto'],mb_substr($ver['avisos'][$i]['nome'],0,255),$l['quantidade'],entryDecimal($l['preco']),entryDecimal($l['frete']),entryDecimal($l['total']),$l['series']?json_encode($l['series'],JSON_THROW_ON_ERROR):null,$aviso,$aviso!==null?1:0]);
    }
    foreach ($pares as $id=>$par) {
        if ($par['id_estoque']!==null) catalogExec($mysqli,'UPDATE estoque SET quantidade=? WHERE id_estoque=?','ii',[$par['saldo']+$par['qtd'],(int)$par['id_estoque']]);
        else catalogExec($mysqli,'INSERT INTO estoque(id_empresa,id_produto,quantidade) VALUES (?,?,?)','iii',[$p['empresa'],$id,$par['qtd']]);
        ticConferirPar(ticLotes($mysqli,$p['empresa'],$id,true),ticSaldos($mysqli,$p['empresa'],$id,true));
    }
    if ($arquivo!==null) {
        $dir=__DIR__.'/../uploads';
        if (!is_dir($dir)&&!mkdir($dir,0755,true)&&!is_dir($dir)) throw new RuntimeException('Pasta de anexos indisponível.');
        $caminho=$dir.'/'.$arquivo;
        if (!move_uploaded_file($upload['tmp'],$caminho)) throw new DomainException('Não foi possível salvar a nota fiscal.');
    }
    $commitTentado=true;$mysqli->commit();$tx=false;$salvo=true;
} catch(Throwable $e) {
    if ($tx) {try {$mysqli->rollback();}catch(Throwable $rollback){error_log('Entrada TIC [rollback]: '.$rollback->getMessage());}$tx=false;}
    if (!$commitTentado&&$caminho!==null&&is_file($caminho)) @unlink($caminho);
    if ($e instanceof DomainException) $_SESSION['error']=$e->getMessage();
    else {error_log('Entrada TIC [gravação]: '.$e->getMessage());$_SESSION['error']='Não foi possível concluir a entrada. Consulte o relatório antes de reenviar.';}
    $_SESSION['entry_draft']=entryDraft($_POST);
    if (isset($_FILES['nf'])&&($_FILES['nf']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE) $_SESSION['entry_reanexar']=true;
} finally {if ($locked) entryUnlock($mysqli);}
if ($salvo) {
    unset($_SESSION['entry_draft'],$_SESSION['entry_reanexar']);
    $_SESSION['success']='Entrada registrada. Todos os lotes e saldos foram atualizados.';
    header('Location: product_entry_receipt.php?id='.$recebimento);
} else header('Location: product_entry.php');
exit;
