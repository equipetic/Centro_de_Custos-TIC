<?php
require_once(__DIR__ . '/catalog_rules.php');
require_once(__DIR__ . '/stock_lot_rules.php');

const ENTRY_MAX_ITENS = 50;
const ENTRY_MAX_CENTAVOS = 9999999999; // DECIMAL(10,2) do lote legado
const ENTRY_MAX_SERIES = 2000;
function entryReady(mysqli $db): bool {
    return ticTabelaExiste($db,'entrada_documentos') && ticTabelaExiste($db,'entrada_documento_itens');
}
function entryPrepare(mysqli $db, bool $create = false): bool {
    try {
        if (entryReady($db)) return true;
        if (!$create) return false;
        $sql=file_get_contents(__DIR__.'/../migrations/2026_12_31_entrada_documentos.sql');
        if ($sql===false) throw new RuntimeException('Migração não encontrada.');
        $sql=preg_replace('/^\s*--.*$/m','',$sql);
        foreach (preg_split('/;\s*(?:\r?\n|$)/',$sql) as $cmd)
            if (trim($cmd)!==''&&!$db->query($cmd)) throw new RuntimeException('Migração indisponível.');
        return entryReady($db);
    } catch (Throwable $e) {error_log('Entrada TIC [estrutura]: '.$e->getMessage());return false;}
}
function entryJoin(bool $ready): string {
    return $ready?' LEFT JOIN entrada_documento_itens di ON di.id_entrada=e.id_entrada LEFT JOIN entrada_documentos doc ON doc.id=di.id_documento ':
      ' LEFT JOIN (SELECT NULL AS id_entrada,NULL AS id_documento,NULL AS quantidade_original WHERE 1=0) di ON di.id_entrada=e.id_entrada LEFT JOIN (SELECT NULL AS id,NULL AS numero_nf,NULL AS serie_nf WHERE 1=0) doc ON doc.id=di.id_documento ';
}
function entryString($v,int $max,string $label): string {
    if (!is_string($v)||mb_strlen($v,'UTF-8')>$max||!mb_check_encoding($v,'UTF-8')) throw new DomainException($label.' inválido(a).');
    return trim($v);
}
// Aceita formatos brasileiros (com milhares) ou decimal com ponto, sem descartar sinais/erros.
function entryCents($v,bool $optional=false): int {
    if (!is_string($v)||strlen($v)>40) throw new DomainException('Valor monetário inválido.');
    $v=trim($v);
    if ($v===''&&$optional) return 0;
    $v=preg_replace('/^R\$\s*/u','',$v);
    if (preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/D',$v)) {
        $v=str_replace('.','',$v);$v=str_replace(',','.',$v);
    } elseif (!preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D',$v)) {
        throw new DomainException('Informe um valor monetário não negativo com até duas casas decimais.');
    }
    $parts=explode('.',$v,2);$inteiro=ltrim($parts[0],'0');$frac=str_pad($parts[1]??'',2,'0');
    if (strlen($inteiro)>8) throw new DomainException('Valor monetário acima do limite.');
    $c=(int)$inteiro*100+(int)$frac;
    if ($c>ENTRY_MAX_CENTAVOS) throw new DomainException('Valor monetário acima do limite.');
    return $c;
}
function entryDecimal(int $c): string {return intdiv($c,100).'.'.str_pad((string)($c%100),2,'0',STR_PAD_LEFT);}
function entryBRL(int $c): string {return 'R$ '.number_format($c/100,2,',','.');}
// Divide a*b por d sem precisar multiplicar números grandes de uma vez.
function entryMulDiv(int $a,int $b,int $d): array {
    $q=0;$r=0;
    foreach (str_split((string)$b) as $digit) {
        $n=$r*10+$a*(int)$digit;
        $q=$q*10+intdiv($n,$d);$r=$n%$d;
    }
    return [$q,$r];
}
// Método do maior resto: o frete de todas as linhas soma exatamente ao informado.
function entryRatear(int $frete,array $subtotais): array {
    $total=array_sum($subtotais);
    if ($total<=0||$frete<0||$total+$frete>ENTRY_MAX_CENTAVOS) throw new DomainException('Total da entrada inválido ou acima do limite.');
    $valores=[];$restos=[];$soma=0;
    foreach ($subtotais as $i=>$v) {
        if ($v<=0) throw new DomainException('Subtotal inválido.');
        [$q,$r]=entryMulDiv($frete,$v,$total);$valores[$i]=$q;$soma+=$q;$restos[]=['i'=>$i,'r'=>$r];
    }
    usort($restos,static fn($a,$b)=>($b['r']<=>$a['r'])?:($a['i']<=>$b['i']));
    for ($i=0;$i<$frete-$soma;$i++) $valores[$restos[$i]['i']]++;
    return $valores;
}
function entryCanonicalDigits(string $v): string {return ltrim($v,'0')?:'0';}
function entryNfeValid(string $chave): bool {
    if (!preg_match('/^[0-9]{44}$/D',$chave)||!in_array(substr($chave,20,2),['55','65'],true)) return false;
    $soma=0;$peso=2;for($i=42;$i>=0;$i--){$soma+=(int)$chave[$i]*$peso;$peso=$peso===9?2:$peso+1;}
    $dv=11-($soma%11);if($dv>=10)$dv=0;
    return $dv===(int)$chave[43];
}
function entryNF(array $post,int $empresa,int $fornecedor): array {
    $numero=entryString($post['numero_nf']??'',20,'Número da NF');
    $serie=entryString($post['serie_nf']??'',10,'Série da NF');
    $chave=entryString($post['chave_nfe']??'',64,'Chave de acesso');
    if ($numero!==''&&!ctype_digit($numero)||$serie!==''&&!ctype_digit($serie)) throw new DomainException('Número e série da NF devem conter apenas dígitos.');
    if ($chave!=='') {
        $chave=preg_replace('/\s+/u','',$chave);
        if (!entryNfeValid($chave)) throw new DomainException('Chave de acesso NF-e/NFC-e inválida (44 dígitos e dígito verificador).');
        $n=entryCanonicalDigits(substr($chave,25,9));$s=entryCanonicalDigits(substr($chave,22,3));
        if (($numero!==''&&entryCanonicalDigits($numero)!==$n)||($serie!==''&&entryCanonicalDigits($serie)!==$s))
            throw new DomainException('Número ou série não conferem com a chave de acesso.');
        $numero=$n;$serie=$s;
    }
    if (($numero==='')!==($serie==='')) throw new DomainException('Preencha número e série da NF juntos (ou deixe ambos em branco).');
    if ($numero!=='') {$numero=entryCanonicalDigits($numero);$serie=entryCanonicalDigits($serie);if($numero==='0') throw new DomainException('Número da NF inválido.');}
    $ref=$numero!==''?hash('sha256',json_encode([$empresa,$fornecedor,$numero,$serie],JSON_THROW_ON_ERROR)):null;
    return ['numero_nf'=>$numero!==''?$numero:null,'serie_nf'=>$serie!==''?$serie:null,'chave_nfe'=>$chave!==''?$chave:null,'referencia_nf'=>$ref];
}
function entryPayload(array $post): array {
    $empresa=ticQuantidade($post['id_empresa']??'',1);$fornecedor=ticQuantidade($post['id_fornecedor']??'',1);
    $data=entryString($post['data_entrada']??'',10,'Data de entrada');
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$data);
    if (!$dt||$dt->format('Y-m-d')!==$data||$data<'1000-01-01') throw new DomainException('Data de entrada inválida.');
    $obs=entryString($post['observacao']??'',4000,'Observação');
    if (preg_match('/^Transferência - saída #/iu',$obs)) throw new DomainException('Use a operação de transferência para movimentações entre empresas.');
    $token=entryString($post['entrada_token']??'',64,'Identificador da entrada');
    if (!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new DomainException('Reabra o formulário de entrada.');
    $frete=entryCents($post['frete']??'',true);
    $itens=$post['itens']??null;
    // Aceita apenas as linhas do formulário novo; nenhum campo de total enviado determina a gravação.
    if (!is_array($itens)||!count($itens)||count($itens)>ENTRY_MAX_ITENS) throw new DomainException('Informe de 1 a '.ENTRY_MAX_ITENS.' itens.');
    $linhas=[];$subtotais=[];$seriesVistas=[];$subtotal=0;
    foreach (array_values($itens) as $i=>$item) {
        if (!is_array($item)) throw new DomainException('Linha inválida.');
        try {
            $id=ticQuantidade($item['id_produto']??'',1);
            $q=ticQuantidade($item['quantidade']??'',1);$preco=entryCents($item['valor_unitario']??'');
            if ($preco<=0||$q>intdiv(ENTRY_MAX_CENTAVOS,$preco)) throw new DomainException('Quantidade ou valor acima do limite.');
            $sub=$q*$preco;$subtotal+=$sub;
            if ($subtotal>ENTRY_MAX_CENTAVOS) throw new DomainException('Total acima do limite.');
            $series=lerSeries(entryString($item['series']??'',120000,'IMEIs / séries'));
            foreach ($series as $serie) {
                if (isset($seriesVistas[$serie])) throw new DomainException('IMEI / série duplicado entre os itens: '.$serie);
                $seriesVistas[$serie]=true;
            }
            if (count($seriesVistas)>ENTRY_MAX_SERIES) throw new DomainException('Limite de '.ENTRY_MAX_SERIES.' aparelhos por entrada.');
            $linhas[]=['id_produto'=>$id,'quantidade'=>$q,'preco'=>$preco,'subtotal'=>$sub,'series'=>$series];
            $subtotais[]=$sub;
        } catch (Throwable $e) {
            if ($e instanceof Error) throw $e;
            throw new DomainException('Item '.($i+1).': '.$e->getMessage());
        }
    }
    $rateio=entryRatear($frete,$subtotais);
    foreach ($linhas as $i=>&$l){$l['frete']=$rateio[$i];$l['total']=$l['subtotal']+$l['frete'];}unset($l);
    $nf=entryNF($post,$empresa,$fornecedor);
    // A ordem visual dos itens não altera a detecção de uma possível repetição.
    $identidades=array_map(static function($l){$s=$l['series'];sort($s,SORT_STRING);return json_encode([$l['id_produto'],$l['quantidade'],$l['preco'],$s],JSON_THROW_ON_ERROR);},$linhas);
    sort($identidades,SORT_STRING);
    $fp=hash('sha256',json_encode([$empresa,$fornecedor,$data,$frete,$identidades],JSON_THROW_ON_ERROR));
    return ['empresa'=>$empresa,'fornecedor'=>$fornecedor,'data'=>$data,'observacao'=>$obs,'token'=>$token,'subtotal'=>$subtotal,'frete'=>$frete,'total'=>$subtotal+$frete,'linhas'=>$linhas,'fingerprint'=>$fp]+$nf;
}
function entrySignature(array $p): string {
    if (empty($_SESSION['entry_review_secret'])) $_SESSION['entry_review_secret']=bin2hex(random_bytes(32));
    return hash_hmac('sha256',json_encode($p,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$_SESSION['entry_review_secret']);
}
function entryProducts(mysqli $db,array $p,bool $lock=false): array {
    $empresa=catalogQuery($db,'SELECT id,nome FROM empresas WHERE id=? AND ativo=1','i',[$p['empresa']])[0]??null;
    // Serializa a validação com a desativação do fornecedor durante a gravação da entrada.
    $fornecedor=catalogQuery($db,'SELECT id,nome FROM fornecedores WHERE id=? AND ativo=1'.($lock?' FOR UPDATE':''),'i',[$p['fornecedor']])[0]??null;
    if (!$empresa||!$fornecedor) throw new DomainException('Selecione uma empresa e fornecedor ativos.');
    $ids=array_values(array_unique(array_column($p['linhas'],'id_produto')));sort($ids,SORT_NUMERIC);
    $produtos=[];
    foreach($ids as $id) {
        $r=catalogQuery($db,'SELECT id,nome,marca,modelo,controla_serie,ativo FROM produtos WHERE id=?'.($lock?' FOR UPDATE':''),'i',[$id])[0]??null;
        if (!$r||(int)$r['ativo']!==1) throw new DomainException('Produto '.catalogCode($id).' não encontrado ou inativo.');
        $produtos[$id]=$r;
    }
    $avisos=[];
    foreach ($p['linhas'] as $i=>$l) {
        $pr=$produtos[$l['id_produto']];$serie=(int)$pr['controla_serie']===1;
        if ($serie&&count($l['series'])!==$l['quantidade']) throw new DomainException('Item '.($i+1).': informe um IMEI/série para cada unidade.');
        if (!$serie&&$l['series']) throw new DomainException('Item '.($i+1).': o produto não controla IMEI/série.');
        $comparacao=conferirValorCompra($db,$l['id_produto'],$l['preco']/100);
        $avisos[$i]=['nome'=>rotuloProduto($pr),'codigo'=>catalogCode($l['id_produto']),'aviso'=>$comparacao['aviso'],'compras'=>$comparacao['compras']];
    }
    return ['produtos'=>$produtos,'avisos'=>$avisos,'empresa_nome'=>$empresa['nome'],'fornecedor_nome'=>$fornecedor['nome']];
}
function entryDuplicate(mysqli $db,array $p,?string $arquivoHash=null): ?string {
    if (catalogQuery($db,'SELECT id FROM entrada_documentos WHERE token=?','s',[$p['token']]))
        throw new DomainException('Esta entrada já foi registrada. Consulte o relatório antes de reenviar.');
    if ($p['chave_nfe']!==null&&($r=catalogQuery($db,'SELECT id FROM entrada_documentos WHERE chave_nfe=?','s',[$p['chave_nfe']])))
        throw new DomainException('Chave NF-e já registrada no recebimento #'.$r[0]['id'].'.');
    if ($p['referencia_nf']!==null&&($r=catalogQuery($db,'SELECT id FROM entrada_documentos WHERE referencia_nf=?','s',[$p['referencia_nf']])))
        throw new DomainException('Número/série da NF já registrado para esta empresa e fornecedor no recebimento #'.$r[0]['id'].'.');
    if ($arquivoHash!==null&&($r=catalogQuery($db,'SELECT id FROM entrada_documentos WHERE arquivo_sha256=? AND id_empresa=? AND id_fornecedor=? ORDER BY id DESC LIMIT 1','sii',[$arquivoHash,$p['empresa'],$p['fornecedor']])))
        return 'O mesmo arquivo de nota já foi utilizado no recebimento #'.$r[0]['id'].'. Confira se esta é uma entrada distinta.';
    if ($p['referencia_nf']===null&&($r=catalogQuery($db,'SELECT id FROM entrada_documentos WHERE fingerprint=? ORDER BY id DESC LIMIT 1','s',[$p['fingerprint']])))
        return 'Há uma entrada igual (empresa, fornecedor, data, valores e itens) no recebimento #'.$r[0]['id'].'. Confirme somente se for uma compra distinta.';
    return null;
}
function entryLock(mysqli $db): void {
    $r=catalogQuery($db,"SELECT GET_LOCK(CONCAT('tic_entrada_',SHA1(DATABASE())),20) ok");
    if ((int)($r[0]['ok']??0)!==1) throw new DomainException('Outro recebimento está sendo salvo. Tente novamente.');
}
function entryUnlock(mysqli $db): void {
    try {$db->query("SELECT RELEASE_LOCK(CONCAT('tic_entrada_',SHA1(DATABASE())))")->free();}catch(Throwable $e){error_log('Entrada TIC: '.$e->getMessage());}
}
function entryDraft(array $post): array {
    $r=[];
    foreach (['id_empresa','id_fornecedor','data_entrada','numero_nf','serie_nf','chave_nfe','frete','observacao','entrada_token'] as $k)
        $r[$k]=is_string($post[$k]??null)?mb_substr($post[$k],0,$k==='observacao'?4000:100,'UTF-8'):'';
    $r['itens']=[];
    foreach (array_slice(is_array($post['itens']??null)?$post['itens']:[],0,ENTRY_MAX_ITENS) as $item) {
        if (!is_array($item)) continue;$l=[];
        foreach (['id_produto','quantidade','valor_unitario','series','xml_nome'] as $k)
            $l[$k]=is_string($item[$k]??null)?mb_substr($item[$k],0,$k==='series'?120000:200,'UTF-8'):'';
        $r['itens'][]=$l;
    }
    return $r;
}

// O anexo é validado na prévia e novamente na gravação. Nunca usamos a extensão enviada pelo navegador.
function entryUpload(?array $f): array {
    if ($f===null||($f['error']??null)===UPLOAD_ERR_NO_FILE) return ['hash'=>null,'ext'=>null,'tmp'=>null];
    if (($f['error']??null)!==UPLOAD_ERR_OK||!is_string($f['tmp_name']??null)||!is_uploaded_file($f['tmp_name']))
        throw new DomainException('Não foi possível receber o anexo.');
    $tmp=$f['tmp_name'];$size=filesize($tmp);
    if ($size===false||$size<1||$size>2*1024*1024) throw new DomainException('A nota fiscal deve ter até 2 MB.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $tipos=['application/pdf'=>'pdf','application/vnd.openxmlformats-officedocument.wordprocessingml.document'=>'docx'];
    if (!isset($tipos[$mime])) throw new DomainException('Arquivo inválido. Anexe PDF ou DOCX.');
    $hash=hash_file('sha256',$tmp);
    if ($hash===false) throw new RuntimeException('Hash do anexo indisponível.');
    return ['hash'=>$hash,'ext'=>$tipos[$mime],'tmp'=>$tmp];
}
function entryCheckPairs(mysqli $db,array $p,bool $lock): array {
    $quantidades=[];
    foreach($p['linhas'] as $l){
        $id=$l['id_produto'];$quantidades[$id]=($quantidades[$id]??0)+$l['quantidade'];
        if ($quantidades[$id]>2147483647) throw new DomainException('Quantidade acumulada acima do limite para '.catalogCode($id).'.');
    }
    ksort($quantidades,SORT_NUMERIC);$pares=[];
    foreach($quantidades as $id=>$q) {
        $lotes=ticLotes($db,$p['empresa'],$id,$lock);$saldos=ticSaldos($db,$p['empresa'],$id,$lock);
        try {ticConferirPar($lotes,$saldos,true);}
        catch (DomainException $e) {throw new DomainException(catalogCode($id).': '.$e->getMessage());}
        $saldo=(int)($saldos[0]['quantidade']??0);
        if ($saldo>2147483647-$q) throw new DomainException('Limite de saldo excedido para '.catalogCode($id).'.');
        $pares[$id]=['saldo'=>$saldo,'qtd'=>$q,'id_estoque'=>$saldos[0]['id_estoque']??null];
    }
    return $pares;
}
function entryConfirmSeries(mysqli $db,array $p): void {
    foreach($p['linhas'] as $l) foreach($l['series'] as $serie) {
        $r=catalogQuery($db,'SELECT id_produto,situacao FROM produto_aparelhos WHERE numero_serie=?','s',[$serie])[0]??null;
        if ($r&&($r['situacao']!=='SAIDA'||(int)$r['id_produto']!==$l['id_produto']))
            throw new DomainException('IMEI / série '.$serie.' já vinculado a outro produto ou em estoque.');
    }
}
