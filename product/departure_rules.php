<?php
require_once(__DIR__.'/entry_rules.php');

const DEPARTURE_MAX_ITENS = 50;
function departureReady(mysqli $db): bool {
    return ticTabelaExiste($db,'saida_documentos') && ticTabelaExiste($db,'saida_documento_itens') && ticTabelaExiste($db,'saida_documento_historico');
}
function departurePrepare(mysqli $db,bool $create=false): bool {
    try {
        if (departureReady($db)) return true;
        if (!$create) return false;
        $sql=file_get_contents(__DIR__.'/../migrations/2026_12_31_saida_documentos.sql');
        if ($sql===false) throw new RuntimeException('Migração ausente.');
        $sql=preg_replace('/^\s*--.*$/m','',$sql);
        foreach(preg_split('/;\s*(?:\r?\n|$)/',$sql) as $cmd)
            if(trim($cmd)!==''&&!$db->query($cmd)) throw new RuntimeException('Migração indisponível.');
        return departureReady($db);
    } catch(Throwable $e){error_log('Saída TIC [estrutura]: '.$e->getMessage());return false;}
}
function departureJson($v): string {return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);}
function departureJoin(bool $ready): string {
    return $ready?' LEFT JOIN saida_documento_itens si ON si.id_saida=s.id_saida ':
        ' LEFT JOIN (SELECT NULL AS id_saida,NULL AS id_documento WHERE 1=0) si ON si.id_saida=s.id_saida ';
}
function departureActor(): array {
    return [(int)($_SESSION['id']??0),mb_substr((string)($_SESSION['usuario_nome']??'Usuário'),0,255)];
}
function departureRequired($v,int $max,string $label): string {
    $v=entryString($v,$max,$label);
    if($v==='') throw new DomainException('Informe '.$label.'.');
    return $v;
}
function departureParse(array $post): array {
    $token=$post['saida_token']??'';
    if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new DomainException('Formulário inválido. Atualize a página.');
    $transfer=$post['transferencia_estoque']??'';
    if(!in_array($transfer,['0','1'],true)) throw new DomainException('Selecione o tipo de movimentação.');
    $origem=ticQuantidade($post['id_empresa_origem']??'',1);
    $destino=$transfer==='1'?ticQuantidade($post['id_empresa_destino']??'',1):null;
    if($destino===$origem) throw new DomainException('A empresa de destino deve ser diferente da origem.');
    $data=departureRequired($post['data_saida']??'',10,'a data da saída');
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$data);
    if(!$dt||$dt->format('Y-m-d')!==$data) throw new DomainException('Data de saída inválida.');
    $tipo=$post['tipo_custo']??'';
    if(!in_array($tipo,['MANUTENCAO','INVESTIMENTO'],true)) throw new DomainException('Tipo de custo inválido.');
    $raw=$post['itens_json']??null;
    if(!is_string($raw)||strlen($raw)>500000) throw new DomainException('Lista de itens inválida.');
    try {$itens=json_decode($raw,true,32,JSON_THROW_ON_ERROR);} catch(JsonException $e){throw new DomainException('Lista de itens inválida.');}
    if(!is_array($itens)||!count($itens)||count($itens)>DEPARTURE_MAX_ITENS) throw new DomainException('Informe de 1 a '.DEPARTURE_MAX_ITENS.' produtos.');
    $produtos=[];$seriesTotal=0;
    foreach($itens as $i){
        if(!is_array($i)) throw new DomainException('Item inválido.');
        $id=ticQuantidade($i['id_produto']??'',1);
        if(isset($produtos[$id])) throw new DomainException('Produto repetido. Reúna a quantidade em uma única linha.');
        $modo=$i['modo']??null;$snap=$i['snapshot']??null;
        if(!in_array($modo,['peps','manual'],true)||!is_string($snap)||!preg_match('/^[a-f0-9]{64}$/D',$snap)) throw new DomainException('Consulte os lotes de todos os produtos.');
        $lotes=$i['lotes']??[];$series=$i['aparelhos']??[];
        if(!is_array($lotes)||!is_array($series)) throw new DomainException('Seleção de lotes inválida.');
        foreach($series as $ids){
            if(!is_array($ids)) throw new DomainException('Seleção de aparelhos inválida.');
            $seriesTotal+=count($ids);
        }
        if($seriesTotal>ENTRY_MAX_SERIES) throw new DomainException('Limite de aparelhos por saída excedido.');
        $produtos[$id]=['id'=>$id,'quantidade'=>ticQuantidade($i['quantidade']??'',1),'modo'=>$modo,'snapshot'=>$snap,'lotes'=>$lotes,'series'=>$series];
    }
    ksort($produtos,SORT_NUMERIC);
    return ['token'=>$token,'origem'=>$origem,'destino'=>$destino,'setor'=>ticQuantidade($post['id_setor']??'',1),
        'cidade'=>ticQuantidade($post['id_cidade']??'',1),'estado'=>ticQuantidade($post['id_estado']??'',1),
        'responsavel'=>departureRequired($post['responsavel']??'',255,'o responsável pelo recebimento'),
        'entregue_por'=>departureRequired($post['entregue_por']??'',255,'o responsável pela entrega'),
        'ticket'=>departureRequired($post['numero_ticket']??'',50,'o número do chamado'),
        'tipo'=>$tipo,'data'=>$data,'observacao'=>entryString($post['observacao']??'',4000,'Observação'),'itens'=>$produtos];
}
// Valores do banco vêm em decimal com ponto, não em formato de digitação brasileiro.
function departurePrice($v): int {
    if($v===null||!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,2})?$/D',(string)$v)) throw new DomainException('Lote sem preço válido.');
    $p=explode('.',(string)$v,2);
    return (int)$p[0]*100+(int)str_pad($p[1]??'',2,'0');
}
function departureLineCents(int $price,int $qty): int {
    if($price<0||$qty<=0||($price>0&&$qty>intdiv(ENTRY_MAX_CENTAVOS,$price))) throw new DomainException('Valor do lote acima do limite permitido.');
    return $price*$qty;
}
function departureName(mysqli $db,string $table,int $id): string {
    if(!in_array($table,['empresas','setores','cidades','estados'],true)) throw new LogicException('Cadastro inválido.');
    $r=catalogQuery($db,'SELECT nome FROM '.$table.' WHERE id=? AND ativo=1','i',[$id]);
    if(!$r) throw new DomainException('Cadastro inexistente ou inativo: '.$table.'.');
    return $r[0]['nome'];
}
function departureExisting(mysqli $db,string $token): ?array {
    return catalogQuery($db,'SELECT id,id_usuario FROM saida_documentos WHERE token=?','s',[$token])[0]??null;
}
function departureDuplicates(mysqli $db,array $p): array {
    $ids=array_keys($p['itens']);$marks=implode(',',array_fill(0,count($ids),'?'));
    // Um ticket pode ter entregas legítimas distintas. O aviso só considera produtos sobrepostos na empresa de saída.
    return catalogQuery($db,'SELECT s.id_saida,s.id_produto,s.quantidade,s.data_saida FROM saida_produto s WHERE s.numero_ticket=? AND s.id_empresa=? AND s.id_produto IN ('.$marks.') ORDER BY s.id_saida DESC LIMIT 100',
        'si'.str_repeat('i',count($ids)),array_merge([$p['ticket'],$p['destino']??$p['origem']],$ids));
}
function departurePlan(mysqli $db,array $p,bool $lock=false): array {
    $names=['origem'=>departureName($db,'empresas',$p['origem']),'destino'=>$p['destino']?departureName($db,'empresas',$p['destino']):null,
        'setor'=>departureName($db,'setores',$p['setor']),'cidade'=>departureName($db,'cidades',$p['cidade']),'estado'=>departureName($db,'estados',$p['estado'])];
    $products=[];
    foreach($p['itens'] as $id=>$item){
        $prod=catalogQuery($db,'SELECT id,nome,marca,modelo,controla_serie,ativo FROM produtos WHERE id=?'.($lock?' FOR UPDATE':''),'i',[$id])[0]??null;
        if(!$prod||(int)$prod['ativo']!==1) throw new DomainException('Produto #'.$id.' inexistente ou inativo.');
        $products[$id]=$prod;
    }
    $pares=[$p['origem']];if($p['destino']) $pares[]=$p['destino'];sort($pares,SORT_NUMERIC);
    $lines=[];$total=0;$unidades=0;$states=[];
    foreach($p['itens'] as $id=>$item){
        $prod=$products[$id];$lotes=$saldos=[];
        try {
            foreach($pares as $e) $lotes[$e]=ticLotes($db,$e,$id,$lock);
            foreach($pares as $e) $saldos[$e]=ticSaldos($db,$e,$id,$lock);
            foreach($pares as $e) ticConferirPar($lotes[$e],$saldos[$e],$e!==$p['origem']);
            $origin=$lotes[$p['origem']];$stock=$saldos[$p['origem']];
            $serial=(bool)$prod['controla_serie'];
            if(!hash_equals(ticSnapshot($origin,$stock,$serial),$item['snapshot'])) throw new DomainException('Saldos, preços ou IMEIs mudaram. Atualize os lotes.');
            if($item['quantidade']>(int)$stock[0]['quantidade']) throw new DomainException('Estoque insuficiente.');
            if($p['destino']&&(int)($saldos[$p['destino']][0]['quantidade']??0)>2147483647-$item['quantidade']) throw new DomainException('Limite de saldo no destino excedido.');
            if($item['modo']==='peps'){
                if(ticExigeManual($origin,$serial)||$item['series']||$item['lotes']) throw new DomainException('Este produto exige seleção manual ou contém seleção incompatível.');
                $selected=ticAlocarPeps($origin,$item['quantidade']);
            } else $selected=ticSelecaoManual($origin,$item['lotes'],$item['series'],$item['quantidade']);
            foreach($selected as $lot=>$qty){
                $l=$origin[$lot];$price=departurePrice($l['valor_unitario']);
                $cost=departureLineCents($price,$qty);
                if($total>ENTRY_MAX_CENTAVOS-$cost) throw new DomainException('Valor total da saída acima do limite.');
                $total+=$cost;$unidades+=$qty;
                $devices=[];foreach($item['series'][$lot]??[] as $ap) $devices[(int)$ap]=$l['aparelhos'][(int)$ap];
                $lines[]=['produto'=>$id,'nome'=>rotuloProduto($prod),'codigo'=>catalogCode($id),'lote'=>(int)$lot,'data_lote'=>$l['data_entrada'],'quantidade'=>$qty,
                    'valor_unitario'=>entryDecimal($price),'subtotal'=>entryDecimal($cost),'series'=>$devices,'modo'=>$item['modo']];
            }
            $states[$id]=['saldos'=>$saldos,'selected'=>$selected,'pares'=>$pares];
        } catch(DomainException $e){throw new DomainException(rotuloProduto($prod).': '.$e->getMessage());}
    }
    return ['names'=>$names,'lines'=>$lines,'total'=>entryDecimal($total),'unidades'=>$unidades,'duplicates'=>departureDuplicates($db,$p),'states'=>$states];
}
function departureSignature(array $p,array $plan): string {
    // A conferência não pode ser reutilizada após alteração do formulário, dos valores, dos lotes ou dos avisos.
    if(empty($_SESSION['departure_review_key'])) $_SESSION['departure_review_key']=bin2hex(random_bytes(32));
    unset($plan['states']);
    return hash_hmac('sha256',departureJson([$p,$plan]),$_SESSION['departure_review_key']);
}
function departureLock(mysqli $db): void {
    $r=catalogQuery($db,"SELECT GET_LOCK(CONCAT('tic_saida_',SHA1(DATABASE())),15) AS ok");
    if((int)($r[0]['ok']??0)!==1) throw new DomainException('Outra saída está sendo registrada. Tente novamente.');
}
function departureUnlock(mysqli $db): void {
    try {$db->query("SELECT RELEASE_LOCK(CONCAT('tic_saida_',SHA1(DATABASE())))")->free();}catch(Throwable $e){error_log('Saída TIC [lock]: '.$e->getMessage());}
}
function departureCreateDocument(mysqli $db,array $p,array $plan,bool $dup): int {
    [$uid,$usuario]=departureActor();
    $header=$p;unset($header['itens'],$header['token']);
    $header['names']=$plan['names'];$header['total']=$plan['total'];$header['unidades']=$plan['unidades'];$header['produtos']=count($p['itens']);
    return catalogExec($db,'INSERT INTO saida_documentos (token,id_usuario,usuario_nome,numero_ticket,id_empresa_origem,id_empresa_destino,dados_originais,duplicidade_confirmada) VALUES (?,?,?,?,?,?,?,?)',
        'sissiisi',[$p['token'],$uid,$usuario,$p['ticket'],$p['origem'],$p['destino'],departureJson($header),$dup?1:0]);
}
function departureRecordLine(mysqli $db,int $doc,int $saida,array $line,?int $dest): void {
    $line['id_saida']=$saida;$line['lote_destino']=$dest;
    catalogExec($db,'INSERT INTO saida_documento_itens (id_documento,id_saida,dados_originais) VALUES (?,?,?)','iis',[$doc,$saida,departureJson($line)]);
}
function departureEditSnapshot(mysqli $db,int $id): array {
    $row=catalogQuery($db,'SELECT id_saida,id_empresa,id_produto,id_setor,responsavel,quantidade,valor_unitario,tipo_custo,id_lote,data_saida,numero_ticket,id_cidade,id_estado,observacao FROM saida_produto WHERE id_saida=?','i',[$id])[0]??[];
    $row['series']=catalogQuery($db,'SELECT a.id,a.numero_serie FROM saida_aparelhos sa JOIN produto_aparelhos a ON a.id=sa.id_aparelho WHERE sa.id_saida=? ORDER BY a.id','i',[$id]);
    return $row;
}
function departureAudit(mysqli $db,int $doc,int $id,array $antes,array $depois): void {
    if($antes===$depois) return;
    [$uid,$usuario]=departureActor();
    catalogExec($db,'INSERT INTO saida_documento_historico (id_documento,id_saida,id_usuario,usuario_nome,dados_antes,dados_depois) VALUES (?,?,?,?,?,?)',
        'iiisss',[$doc,$id,$uid,$usuario,departureJson($antes),departureJson($depois)]);
}
