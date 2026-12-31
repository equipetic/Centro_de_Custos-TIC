<?php
require_once(__DIR__.'/../product/entry_rules.php');
require_once(__DIR__.'/../product/report_rules.php');
const SUPPLIER_UFS=['AC','AL','AP','AM','BA','CE','DF','ES','GO','MA','MT','MS','MG','PA','PB','PR','PE','PI','RJ','RN','RS','RO','RR','SC','SP','SE','TO'];
// Escopo dos novos endereços de fornecedores. UFs históricas não são removidas.
function supplierCities(): array {
    static $cities=null;
    if($cities===null)$cities=require __DIR__.'/supplier_cities.php';
    return $cities;
}
function supplierCanonicalCity(?string $uf,?string $cidade): ?string {
    if($cidade===null||$cidade==='')return null;
    $key=supplierNameKey($cidade);
    foreach(supplierCities()[$uf??'']??[] as $name)
        if(supplierNameKey($name)===$key)return $name;
    return null;
}
function supplierValidateLocation(array &$data,?array $old): void {
    $uf=$data['uf'];$cidade=$data['cidade'];
    $same=$old!==null&&($old['uf']??null)===$uf&&($old['cidade']??null)===$cidade;
    if($uf===null&&$cidade===null)return;
    if(!isset(supplierCities()[$uf??''])){
        if($same)return; // mantém cadastro anterior, sem permitir novas localidades fora de PE/AL
        throw new DomainException('Selecione PE ou AL antes de escolher a cidade.');
    }
    if($cidade===null)return;
    $canonical=supplierCanonicalCity($uf,$cidade);
    if($canonical===null){if($same)return;throw new DomainException('Selecione uma cidade pertencente à UF informada.');}
    $data['cidade']=$canonical;
}
const SUPPLIER_META=['cnpj','razao_social','contato','email','telefone','cidade','uf','observacoes'];
function supplierReady(mysqli $db): bool {
    return ticTabelaExiste($db,'fornecedor_meta')&&ticTabelaExiste($db,'fornecedor_historico');
}
function supplierPrepare(mysqli $db,bool $create=false): bool {
    try{
        if(supplierReady($db))return true;if(!$create)return false;
        $sql=file_get_contents(__DIR__.'/../migrations/2026_12_31_fornecedores.sql');
        if($sql===false)throw new RuntimeException('Migração ausente.');
        $sql=preg_replace('/^\s*--.*$/m','',$sql);
        foreach(preg_split('/;\s*(?:\r?\n|$)/',$sql) as $cmd)if(trim($cmd)!==''&&!$db->query($cmd))throw new RuntimeException('Migração indisponível.');
        return supplierReady($db);
    }catch(Throwable $e){error_log('Fornecedores TIC [estrutura]: '.$e->getMessage());return false;}
}
function supplierWritable(mysqli $db): void {
    if(!supplierPrepare($db,catalogAdmin()))throw new DomainException('Estrutura indisponível. Solicite a execução da migração de fornecedores.');
    $rows=catalogQuery($db,"SELECT TABLE_NAME,ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('fornecedores','fornecedor_meta','fornecedor_historico')");
    if(count($rows)!==3)throw new DomainException('Estrutura de fornecedores incompleta.');
    foreach($rows as $r)if(strtoupper((string)$r['ENGINE'])!=='INNODB')throw new DomainException('A tabela '.$r['TABLE_NAME'].' não é transacional. Nenhuma alteração foi realizada.');
}
function supplierCnpj($v): ?string {
    $s=strtoupper(entryString($v,32,'CNPJ'));if($s==='')return null;
    $s=str_replace(['.','/','-',' '],'',$s);
    if(!preg_match('/^[0-9A-Z]{12}[0-9]{2}$/D',$s)||preg_match('/^(\d)\1{13}$/D',$s))throw new DomainException('CNPJ inválido.');
    // Módulo 11, ASCII - 48 (manual de DV da Receita Federal; vale para numérico e alfanumérico).
    $base=substr($s,0,12);
    foreach([12,13] as $len){
        $sum=0;$weight=2;
        for($i=$len-1;$i>=0;$i--){$sum+=(ord($base[$i])-48)*$weight;$weight=$weight===9?2:$weight+1;}
        $rem=$sum%11;$base.=$rem<2?'0':(string)(11-$rem);
    }
    if($base!==$s)throw new DomainException('Dígitos verificadores do CNPJ inválidos.');
    return $s;
}
function supplierCnpjDisplay($v): string {
    $s=(string)$v;return strlen($s)===14?substr($s,0,2).'.'.substr($s,2,3).'.'.substr($s,5,3).'/'.substr($s,8,4).'-'.substr($s,12,2):($s!==''?$s:'—');
}
function supplierPayload(array $p): array {
    $nome=catalogText(entryString($p['nome']??'',255,'Nome'));
    if($nome==='')throw new DomainException('Informe o nome do fornecedor.');
    $data=['nome'=>$nome,'cnpj'=>supplierCnpj($p['cnpj']??'')];
    foreach(['razao_social'=>255,'contato'=>120,'email'=>254,'telefone'=>40,'cidade'=>100,'uf'=>2,'observacoes'=>4000] as $k=>$max){
        $v=entryString($p[$k]??'',$max,$k);$data[$k]=$v===''?null:$v;
    }
    if($data['email']!==null&&!filter_var($data['email'],FILTER_VALIDATE_EMAIL))throw new DomainException('E-mail inválido.');
    if($data['uf']!==null){$data['uf']=strtoupper($data['uf']);if(!in_array($data['uf'],SUPPLIER_UFS,true))throw new DomainException('UF inválida.');}
    return $data;
}
function supplierMetaSelect(bool $ready): string {
    return implode(',',array_map(static fn($k)=>($ready?'m.'.$k:'NULL AS '.$k),SUPPLIER_META));
}
function supplierJoin(bool $ready): string {return $ready?' LEFT JOIN fornecedor_meta m ON m.id_fornecedor=f.id ':'';}
function supplierGet(mysqli $db,int $id,bool $ready,bool $lock=false): ?array {
    if($lock&&!catalogQuery($db,'SELECT id FROM fornecedores WHERE id=? FOR UPDATE','i',[$id]))return null;
    return catalogQuery($db,'SELECT f.id,f.nome,f.ativo,'.supplierMetaSelect($ready).' FROM fornecedores f'.supplierJoin($ready).' WHERE f.id=?','i',[$id])[0]??null;
}
function supplierSnapshot(?array $row): ?array {
    if($row===null)return null;$a=['nome'=>(string)$row['nome'],'ativo'=>(int)$row['ativo']];
    foreach(SUPPLIER_META as $k)$a[$k]=$row[$k]===null?null:(string)$row[$k];return $a;
}
function supplierJson(?array $row): ?string {return $row===null?null:json_encode($row,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);}
function supplierHash(array $row): string {return hash('sha256',supplierJson(supplierSnapshot($row)));}
function supplierCheckSnapshot(array $row,$hash): void {
    if(!is_string($hash)||!hash_equals(supplierHash($row),$hash))throw new DomainException('Cadastro alterado por outra operação. Abra a página novamente.');
}
function supplierNameKey(string $name): string {return catalogKey(['nome'=>$name]);}
function supplierDuplicate(mysqli $db,array $data,int $ignore=0,?array $old=null): void {
    if($data['cnpj']!==null){
        $r=catalogQuery($db,'SELECT f.id,f.nome FROM fornecedor_meta m JOIN fornecedores f ON f.id=m.id_fornecedor WHERE m.cnpj=? AND f.id<>?','si',[$data['cnpj'],$ignore]);
        if($r)throw new DomainException('CNPJ já cadastrado no fornecedor #'.$r[0]['id'].'. Consulte também os inativos.');
    }
    $key=supplierNameKey($data['nome']);
    if($old&&$key===supplierNameKey($old['nome']))return; // não obriga corrigir duplicatas históricas durante atualização de contatos
    foreach(catalogQuery($db,'SELECT id,nome FROM fornecedores WHERE id<>? ORDER BY id','i',[$ignore]) as $r)
        if(supplierNameKey($r['nome'])===$key)throw new DomainException('Nome já cadastrado no fornecedor #'.$r['id'].'. Consulte também os inativos.');
}
function supplierLock(mysqli $db): void {
    $r=catalogQuery($db,"SELECT GET_LOCK(CONCAT('tic_forn_',SHA1(DATABASE())),15) AS ok");
    if((int)($r[0]['ok']??0)!==1)throw new DomainException('Outro cadastro está sendo salvo. Tente novamente.');
}
function supplierUnlock(mysqli $db): void {try{catalogQuery($db,"SELECT RELEASE_LOCK(CONCAT('tic_forn_',SHA1(DATABASE())))");}catch(Throwable $e){error_log('Fornecedores TIC [lock]: '.$e->getMessage());}}
function supplierSaveMeta(mysqli $db,int $id,array $data): void {
    $keys=SUPPLIER_META;$values=[$id];foreach($keys as $k)$values[]=$data[$k];
    if(catalogQuery($db,'SELECT id_fornecedor FROM fornecedor_meta WHERE id_fornecedor=? FOR UPDATE','i',[$id])){
        $sets=implode(',',array_map(static fn($k)=>$k.'=?',$keys));
        catalogExec($db,'UPDATE fornecedor_meta SET '.$sets.',atualizado_em=NOW() WHERE id_fornecedor=?',str_repeat('s',count($keys)).'i',array_merge(array_slice($values,1),[$id]));
    }else catalogExec($db,'INSERT INTO fornecedor_meta (id_fornecedor,'.implode(',',$keys).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')','i'.str_repeat('s',count($keys)),$values);
}
function supplierAudit(mysqli $db,int $id,string $evento,?array $antes,?array $depois,?string $motivo=null): void {
    if($antes===$depois)return;
    catalogExec($db,'INSERT INTO fornecedor_historico (id_fornecedor,id_usuario,usuario_nome,evento,motivo,dados_antes,dados_depois) VALUES (?,?,?,?,?,?,?)','iisssss',
        [$id,(int)($_SESSION['id']??0),mb_substr((string)($_SESSION['usuario_nome']??'Usuário'),0,255),$evento,$motivo,supplierJson($antes),supplierJson($depois)]);
}
function supplierFilter(array $in): array {
    $f=[];foreach(['busca','situacao','data_inicio','data_fim','empresa','produto','pagina','ordem'] as $k)$f[$k]=reportText($in,$k,255);
    $f['data_inicio']=reportDate($f['data_inicio']);$f['data_fim']=reportDate($f['data_fim']);
    if($f['data_inicio']!==''&&$f['data_fim']!==''&&$f['data_inicio']>$f['data_fim'])throw new DomainException('Data inicial posterior à final.');
    foreach(['empresa','produto'] as $k)if($f[$k]!=='')$f[$k]=(string)ticQuantidade($f[$k],1);
    $f['situacao']=in_array($f['situacao'],['ativo','inativo','todos'],true)?$f['situacao']:'ativo';
    $f['ordem']=in_array($f['ordem'],['nome','valor','recentes'],true)?$f['ordem']:'nome';
    $f['pagina']=max(1,min(1000000,(int)$f['pagina']));return $f;
}
function supplierUrl(string $path,array $f,array $over=[]): string {
    return reportUrl($path,$f,$over);
}
function supplierPurchaseSpec(array $f,?int $id=null,?int $product=null): array {
    // Mesmo critério dos relatórios de entradas/dashboard: repasses internos não são compras.
    $where=["COALESCE(e.observacao,'') NOT REGEXP '^Transferência - saída #[0-9]+$'"];$types='';$params=[];
    $add=static function($w,$t,$v)use(&$where,&$types,&$params){$where[]=$w;$types.=$t;$params[]=$v;};
    if($f['data_inicio']!=='')$add('e.data_entrada>=?','s',$f['data_inicio']);
    if($f['data_fim']!=='')$add('e.data_entrada<=?','s',$f['data_fim']);
    if($f['empresa']!=='')$add('e.id_empresa=?','i',(int)$f['empresa']);
    if($id!==null)$add('e.id_fornecedor=?','i',$id);
    if($product!==null)$add('e.id_produto=?','i',$product);
    return ['where'=>' WHERE '.implode(' AND ',$where),'types'=>$types,'params'=>$params];
}
function supplierPurchaseSummarySql(): string {
    return "COUNT(*) AS linhas,COUNT(DISTINCT e.id_produto) AS produtos,COALESCE(SUM(e.valor_total),0) AS valor,COALESCE(SUM(e.valor_total IS NULL),0) AS sem_valor,MAX(e.data_entrada) AS ultima";
}
function supplierDirectorySpec(bool $ready,array $f): array {
    $agg=supplierPurchaseSpec($f);
    $base=' FROM fornecedores f'.supplierJoin($ready).' LEFT JOIN (SELECT e.id_fornecedor,'.supplierPurchaseSummarySql().' FROM entrada_produto e'.$agg['where'].' GROUP BY e.id_fornecedor) a ON a.id_fornecedor=f.id';
    $where=[];$types=$agg['types'];$params=$agg['params'];
    if($f['situacao']!=='todos'){$where[]='f.ativo=?';$types.='i';$params[]=$f['situacao']==='ativo'?1:0;}
    if($f['busca']!==''){
        $like=reportLike($f['busca']);$w=["f.nome LIKE ? ESCAPE '!'"];$types.='s';$params[]=$like;
        if($ready){foreach(['razao_social','contato','email','telefone','cidade'] as $k){$w[]="m.$k LIKE ? ESCAPE '!'";$types.='s';$params[]=$like;}
            $cnpj=strtoupper(str_replace(['.','/','-',' '],'',$f['busca']));
            if(preg_match('/^[A-Z0-9]+$/D',$cnpj)){$w[]="m.cnpj LIKE ? ESCAPE '!'";$types.='s';$params[]=reportLike($cnpj);}}
        $where[]='('.implode(' OR ',$w).')';
    }
    return ['from'=>$base.($where?' WHERE '.implode(' AND ',$where):''),'types'=>$types,'params'=>$params];
}
function supplierDirectoryRows(mysqli $db,bool $ready,array $f,int $limit,int $offset): array {
    $q=supplierDirectorySpec($ready,$f);$order=['nome'=>'f.nome ASC','valor'=>'COALESCE(a.valor,0) DESC,f.nome','recentes'=>'a.ultima DESC,f.nome'][$f['ordem']];
    return catalogQuery($db,'SELECT f.id,f.nome,f.ativo,'.supplierMetaSelect($ready).',COALESCE(a.linhas,0) linhas,COALESCE(a.valor,0) valor,COALESCE(a.sem_valor,0) sem_valor,a.ultima'.$q['from'].' ORDER BY '.$order.',f.id LIMIT ? OFFSET ?',$q['types'].'ii',array_merge($q['params'],[$limit,$offset]));
}
function supplierSummary(mysqli $db,array $f,int $id): array {
    $q=supplierPurchaseSpec($f,$id);
    return catalogQuery($db,'SELECT '.supplierPurchaseSummarySql().' FROM entrada_produto e'.$q['where'],$q['types'],$q['params'])[0];
}
function supplierPriceRows(mysqli $db,array $f,int $product): array {
    $q=supplierPurchaseSpec($f,null,$product);
    // Cada empresa/fornecedor é identificado pelo ID. Histórico de preço é por produto, sem frete.
    $where=$q['where']." AND e.valor_unitario>0 AND e.data_entrada IS NOT NULL AND e.data_entrada>='1000-01-01'";
    $agg=catalogQuery($db,'SELECT f.id,f.nome,f.ativo,COUNT(*) linhas,MIN(e.valor_unitario) menor,MAX(e.valor_unitario) maior,MAX(e.data_entrada) ultima FROM entrada_produto e JOIN fornecedores f ON f.id=e.id_fornecedor'.$where.' GROUP BY f.id,f.nome,f.ativo ORDER BY f.nome,f.id',$q['types'],$q['params']);
    foreach($agg as &$r){
        $last=catalogQuery($db,'SELECT e.id_entrada,e.valor_unitario,e.data_entrada,e.id_empresa,emp.nome empresa,e.nf FROM entrada_produto e LEFT JOIN empresas emp ON emp.id=e.id_empresa'.$where.' AND e.id_fornecedor=? ORDER BY e.data_entrada DESC,e.id_entrada DESC LIMIT 1',$q['types'].'i',array_merge($q['params'],[(int)$r['id']]))[0]??null;
        $r['last']=$last;
    }unset($r);
    usort($agg,static fn($a,$b)=>(float)($a['last']['valor_unitario']??PHP_FLOAT_MAX)<=>(float)($b['last']['valor_unitario']??PHP_FLOAT_MAX)?:strcasecmp($a['nome'],$b['nome']));
    return $agg;
}
