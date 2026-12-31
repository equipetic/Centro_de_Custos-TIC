<?php
require_once(__DIR__.'/../product/entry_rules.php');

const PHONE_STATES=['ABERTA'=>'Aberta','ENVIADA'=>'Enviada à assistência','AGUARDANDO_ORCAMENTO'=>'Aguardando orçamento','APROVADA'=>'Orçamento aprovado','EM_REPARO'=>'Em reparo','RECEBIDA'=>'Aparelho recebido','FINALIZADA'=>'Finalizada','CANCELADA'=>'Cancelada'];
const PHONE_USAGE=['NAO_CONFIRMADO'=>'Uso não confirmado','EM_USO'=>'Em utilização confirmada','INATIVO'=>'Inativo'];
function phoneReady(mysqli $db): bool {
    return ticTabelaExiste($db,'smartphone_cadastro')&&ticTabelaExiste($db,'smartphone_ordens')&&ticTabelaExiste($db,'smartphone_historico')&&ticTabelaExiste($db,'manutencao_celular');
}
function phonePrepare(mysqli $db,bool $create=false): bool {
    try{
        if(phoneReady($db))return true;if(!$create)return false;
        $sql=file_get_contents(__DIR__.'/../migrations/2026_12_31_smartphones_manutencoes.sql');
        if($sql===false)throw new RuntimeException('Migração ausente.');
        $sql=preg_replace('/^\s*--.*$/m','',$sql);
        foreach(preg_split('/;\s*(?:\r?\n|$)/',$sql) as $cmd)if(trim($cmd)!==''&&!$db->query($cmd))throw new RuntimeException('Migração indisponível.');
        return phoneReady($db);
    }catch(Throwable $e){error_log('Smartphones TIC [estrutura]: '.$e->getMessage());return false;}
}
function phoneStockReady(mysqli $db): bool {
    return ticTabelaExiste($db,'produto_aparelhos')&&ticTabelaExiste($db,'categorias_produto')&&ticTabelaExiste($db,'saida_aparelhos');
}
function phoneImei($v): string {
    if(!is_string($v)||strlen($v)>80)throw new DomainException('Informe um IMEI com 15 dígitos.');
    $v=str_replace([' ','-','.','/'],'',trim($v));
    if(!preg_match('/^[0-9]{15}$/D',$v))throw new DomainException('IMEI inválido. Informe exatamente 15 dígitos.');
    return $v;
}
function phoneMaybeImei($v): ?string {if(!is_string($v)&&!is_int($v))return null;try{return phoneImei((string)$v);}catch(DomainException $e){return null;}}
function phoneText($v,int $max,string $label,bool $required=false): string {
    $s=entryString($v,$max,$label);
    if($required&&$s==='')throw new DomainException('Informe '.$label.'.');
    return $s;
}
function phoneDate($v,string $label,bool $required=false): ?string {
    $s=phoneText($v,10,$label,$required);if($s==='')return null;
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$s);
    if(!$d||$d->format('Y-m-d')!==$s||$s<'1000-01-01')throw new DomainException($label.' inválida.');
    return $s;
}
function phoneMoney($v,bool $required=false): ?string {
    if(!is_string($v))throw new DomainException('Valor inválido.');
    if(trim($v)===''&&!$required)return null;
    return entryDecimal(entryCents($v,false));
}
function phoneId($v): ?int {if($v===null||$v==='')return null;return ticQuantidade($v,1);}
function phoneActor(): array {return [(int)($_SESSION['id']??0),mb_substr((string)($_SESSION['usuario_nome']??'Usuário'),0,255)];}
function phoneJson($v): ?string {return $v===null?null:json_encode($v,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);}
function phoneAudit(mysqli $db,string $imei,?int $ordem,?int $ledger,string $evento,?array $antes,?array $depois,string $why=''): void {
    [$uid,$user]=phoneActor();
    catalogExec($db,'INSERT INTO smartphone_historico (imei,id_ordem,id_manutencao,id_usuario,usuario_nome,evento,justificativa,dados_antes,dados_depois) VALUES (?,?,?,?,?,?,?,?,?)','siiisssss',[$imei,$ordem,$ledger,$uid,$user,$evento,$why,phoneJson($antes),phoneJson($depois)]);
}
function phoneStatus($s): string {return PHONE_STATES[$s]??(string)$s;}
function phoneIsOpen(string $s): bool {return in_array($s,['ABERTA','ENVIADA','AGUARDANDO_ORCAMENTO','APROVADA','EM_REPARO','RECEBIDA'],true);}
function phoneNext(string $status): array {
    $map=['ABERTA'=>['ENVIADA','CANCELADA'],'ENVIADA'=>['AGUARDANDO_ORCAMENTO','EM_REPARO','RECEBIDA','CANCELADA'],
        'AGUARDANDO_ORCAMENTO'=>['APROVADA','RECEBIDA','CANCELADA'],'APROVADA'=>['EM_REPARO','RECEBIDA','CANCELADA'],
        'EM_REPARO'=>['RECEBIDA','CANCELADA'],'RECEBIDA'=>['FINALIZADA','CANCELADA']];
    return $map[$status]??[];
}
function phoneValidateTransition(string $from,string $to,?string $budget,string $assistance,string $why): void {
    if($from===$to){if(!phoneIsOpen($from))throw new DomainException('Ordem encerrada.');return;}
    if(!in_array($to,phoneNext($from),true))throw new DomainException('Transição de status inválida.');
    if(trim($why)==='')throw new DomainException('Informe a justificativa da mudança de status.');
    if(!in_array($to,['CANCELADA'],true)&&trim($assistance)==='')throw new DomainException('Informe a assistência responsável.');
    if($to==='APROVADA'&&$budget===null)throw new DomainException('Informe o valor do orçamento aprovado, inclusive zero quando aplicável.');
}
function phoneReference(mysqli $db,string $table,?int $id): void {
    if($id===null)return;if(!in_array($table,['empresas','setores'],true))throw new LogicException('Cadastro inválido.');
    if(!catalogQuery($db,'SELECT id FROM '.$table.' WHERE id=?','i',[$id]))throw new DomainException('Cadastro selecionado não existe.');
}
function phoneLedgerColumns(mysqli $db): array {
    $rows=catalogQuery($db,"SELECT COLUMN_NAME,COLUMN_TYPE,DATA_TYPE,CHARACTER_MAXIMUM_LENGTH,NUMERIC_PRECISION,NUMERIC_SCALE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='manutencao_celular'");
    $cols=array_column($rows,null,'COLUMN_NAME');
    foreach(['id','descricao_servico','imei','data_servico','valor','tipo_custo','responsavel','nota_fiscal'] as $k)
        if(!isset($cols[$k]))throw new DomainException('Estrutura de serviços realizados indisponível: '.$k.'.');
    return $cols;
}
function phoneCostTypes(mysqli $db): array {
    $cols=phoneLedgerColumns($db);$type=$cols['tipo_custo'];
    if($type['DATA_TYPE']==='enum'){
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/",(string)$type['COLUMN_TYPE'],$m);
        return array_values(array_filter(array_map('stripcslashes',$m[1]),static fn($x)=>$x!==''));
    }
    $values=array_column(catalogQuery($db,"SELECT DISTINCT tipo_custo FROM manutencao_celular WHERE tipo_custo IS NOT NULL AND tipo_custo<>'' ORDER BY tipo_custo"),'tipo_custo');
    $len=(int)($type['CHARACTER_MAXIMUM_LENGTH']??60);
    foreach(['MANUTENCAO','INVESTIMENTO'] as $v)if(strlen($v)<=$len)$values[]=$v;
    return array_values(array_unique($values));
}
function phoneWritable(mysqli $db): void {
    $rows=catalogQuery($db,"SELECT TABLE_NAME,ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('manutencao_celular','smartphone_cadastro','smartphone_ordens','smartphone_historico')");
    if(count($rows)!==4)throw new DomainException('Estrutura incompleta. Execute a migração.');
    foreach($rows as $r)if(strtoupper((string)$r['ENGINE'])!=='INNODB')throw new DomainException('A tabela '.$r['TABLE_NAME'].' não é transacional (InnoDB). A gravação foi bloqueada para preservar os custos.');
}
function phoneLedgerValue(mysqli $db,array $data,?array $old=null): array {
    $cols=phoneLedgerColumns($db);
    foreach(['descricao_servico','imei','responsavel','tipo_custo','nota_fiscal'] as $k){
        $max=$cols[$k]['CHARACTER_MAXIMUM_LENGTH']??null;
        if($max!==null&&mb_strlen((string)($data[$k]??''),'UTF-8')>(int)$max)throw new DomainException('Campo '.$k.' acima do limite da tabela existente.');
    }
    if(!in_array($data['tipo_custo'],phoneCostTypes($db),true)&&($old===null||$data['tipo_custo']!==$old['tipo_custo']))throw new DomainException('Tipo de custo inválido.');
    $col=$cols['valor'];
    if(in_array($col['DATA_TYPE'],['decimal','numeric'],true)){
        $scale=(int)$col['NUMERIC_SCALE'];$precision=(int)$col['NUMERIC_PRECISION'];
        $parts=explode('.',$data['valor'],2);$whole=ltrim($parts[0],'0');$frac=rtrim($parts[1]??'','0');
        if(strlen($whole)>$precision-$scale||strlen($frac)>$scale)throw new DomainException('O valor não cabe com precisão na tabela de serviços. Confira a estrutura de valor.');
    }elseif(in_array($col['DATA_TYPE'],['int','bigint','smallint','mediumint','tinyint'],true)&&substr($data['valor'],-2)!=='00'){
        throw new DomainException('A coluna de valor não suporta centavos. Regularize a estrutura antes de lançar.');
    }
    if(!isset($cols['observacao']))unset($data['observacao']);
    return $data;
}
function phoneLedgerSelect(mysqli $db,bool $lock=false,?int $id=null): array {
    $cols=phoneLedgerColumns($db);$obs=isset($cols['observacao'])?'observacao':'NULL AS observacao';
    $sel='SELECT id,descricao_servico,imei,data_servico,valor,tipo_custo,responsavel,nota_fiscal,'.$obs.' FROM manutencao_celular';
    if($id===null)return catalogQuery($db,$sel.' ORDER BY data_servico DESC,id DESC');
    return catalogQuery($db,$sel.' WHERE id=?'.($lock?' FOR UPDATE':''),'i',[$id]);
}
function phoneLedgerInsert(mysqli $db,array $data): int {
    $data=phoneLedgerValue($db,$data);
    // Somente chaves fixas determinadas pelo serviço, sem colunas vindas do formulário.
    $keys=array_keys($data);
    $id=catalogExec($db,'INSERT INTO manutencao_celular ('.implode(',',$keys).') VALUES ('.implode(',',array_fill(0,count($keys),'?')).')',str_repeat('s',count($keys)),array_values($data));
    phoneVerifyLedgerAmount($db,$id,$data['valor']);
    return $id;
}
function phoneLedgerUpdate(mysqli $db,int $id,array $data,array $old): void {
    $data=phoneLedgerValue($db,$data,$old);
    $sets=array_map(static fn($k)=>$k.'=?',array_keys($data));
    catalogExec($db,'UPDATE manutencao_celular SET '.implode(',',$sets).' WHERE id=?',str_repeat('s',count($data)).'i',array_merge(array_values($data),[$id]));
    phoneVerifyLedgerAmount($db,$id,$data['valor']);
}
function phoneVerifyLedgerAmount(mysqli $db,int $id,string $expected): void {
    $row=catalogQuery($db,'SELECT valor FROM manutencao_celular WHERE id=?','i',[$id])[0]??null;
    if(!$row||!is_numeric($row['valor'])||number_format((float)$row['valor'],2,'.','')!==$expected)throw new DomainException('A tabela não preservou o valor informado. Nenhuma gravação foi confirmada.');
}
function phoneUpload(array $files,string $key='nota_fiscal'): ?array {
    $f=$files[$key]??null;
    if($f===null||($f['error']??null)===UPLOAD_ERR_NO_FILE)return null;
    if(($f['error']??null)!==UPLOAD_ERR_OK||!is_string($f['tmp_name']??null)||!is_uploaded_file($f['tmp_name']))throw new DomainException('Falha no envio da nota fiscal.');
    $size=filesize($f['tmp_name']);
    if($size===false||$size<=0||$size>2*1024*1024)throw new DomainException('A nota fiscal deve ter até 2 MB.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'][$mime]??null;
    if(!$ext)throw new DomainException('Envie um arquivo PDF, JPG ou PNG válido.');
    $dir=__DIR__.'/../uploads';
    if(!is_dir($dir)&&!@mkdir($dir,0755,true)&&!is_dir($dir))throw new DomainException('Pasta de notas fiscais indisponível.');
    if(!is_writable($dir))throw new DomainException('Pasta de notas fiscais indisponível.');
    $name='nf_sm_'.bin2hex(random_bytes(10)).'.'.$ext;
    $path=$dir.'/'.$name;
    if(!move_uploaded_file($f['tmp_name'],$path))throw new DomainException('Não foi possível armazenar a nota fiscal.');
    return ['path'=>$path,'ref'=>'/uploads/'.$name];
}
function phoneLedgerData(array $post,string $imei,string $desc,string $resp,?string $nf,?string $minDate=null): array {
    $date=phoneDate($post['data_servico']??'','a data do serviço',true);
    if($date>date('Y-m-d')||($minDate!==null&&$date<$minDate))throw new DomainException('Data do serviço fora do período válido.');
    $value=phoneMoney($post['valor']??'',true);
    $obs=phoneText($post['observacao_financeira']??'',4000,'Observação financeira');
    if((float)$value>0&&!$nf)throw new DomainException('Anexe a nota fiscal para registrar um serviço com custo.');
    if((float)$value===0&&$obs==='')throw new DomainException('Justifique o serviço sem custo na observação financeira.');
    return ['descricao_servico'=>$desc,'imei'=>$imei,'data_servico'=>$date,'valor'=>$value,
        'tipo_custo'=>phoneText($post['tipo_custo']??'',60,'o tipo de custo',true),'responsavel'=>$resp,'observacao'=>$obs,'nota_fiscal'=>$nf??''];
}
function phoneLock(mysqli $db,string $imei): void {
    $r=catalogQuery($db,"SELECT GET_LOCK(CONCAT('tic_sm_',SHA1(CONCAT(DATABASE(),':',?))),15) AS ok",'s',[$imei]);
    if((int)($r[0]['ok']??0)!==1)throw new DomainException('Outra operação está em andamento para este IMEI.');
}
function phoneUnlock(mysqli $db,string $imei): void {
    try{catalogQuery($db,"SELECT RELEASE_LOCK(CONCAT('tic_sm_',SHA1(CONCAT(DATABASE(),':',?)))) AS ok",'s',[$imei]);}catch(Throwable $e){error_log('Smartphones TIC [lock]: '.$e->getMessage());}
}
function phoneOrder(mysqli $db,int $id,bool $lock=false): ?array {
    return catalogQuery($db,'SELECT * FROM smartphone_ordens WHERE id=?'.($lock?' FOR UPDATE':''),'i',[$id])[0]??null;
}
function phoneDevice(mysqli $db,string $imei,bool $lock=false): ?array {
    return catalogQuery($db,'SELECT * FROM smartphone_cadastro WHERE imei=?'.($lock?' FOR UPDATE':''),'s',[$imei])[0]??null;
}
function phoneEnsureDevice(mysqli $db,string $imei): void {
    catalogExec($db,'INSERT INTO smartphone_cadastro (imei) VALUES (?) ON DUPLICATE KEY UPDATE imei=VALUES(imei)','s',[$imei]);
}
function phoneStockRows(mysqli $db): array {
    if(!phoneStockReady($db))return [];
    return catalogQuery($db,"SELECT a.id,a.numero_serie,a.situacao,a.id_produto,a.id_lote,p.nome,p.marca,p.modelo,l.id_empresa,emp.nome AS empresa,l.valor_unitario,l.data_entrada,
        s.responsavel AS ultimo_responsavel,s.numero_ticket AS ultimo_ticket,s.data_saida AS ultima_saida,se.nome AS empresa_saida
        FROM produto_aparelhos a JOIN produtos p ON p.id=a.id_produto JOIN categorias_produto c ON c.id=p.id_categoria
        LEFT JOIN entrada_produto l ON l.id_entrada=a.id_lote LEFT JOIN empresas emp ON emp.id=l.id_empresa
        LEFT JOIN saida_produto s ON s.id_saida=(SELECT MAX(sa.id_saida) FROM saida_aparelhos sa WHERE sa.id_aparelho=a.id)
        LEFT JOIN empresas se ON se.id=s.id_empresa
        WHERE LOWER(TRIM(c.nome)) IN ('celular','celulares','smartphone','smartphones','tablet','tablets') ORDER BY a.id");
}
function phoneLedgerImeiExpr(string $col='imei'): string {
    if(!in_array($col,['imei','m.imei'],true))throw new LogicException('Coluna inválida.');
    return "REPLACE(REPLACE(REPLACE(REPLACE(TRIM($col),' ',''),'-',''),'.',''),'/','')";
}
function phoneFleet(mysqli $db,bool $ready): array {
    $fleet=[];$stockSerials=[];
    if($ready)foreach(catalogQuery($db,'SELECT d.*,emp.nome AS empresa_nome,st.nome AS setor_nome FROM smartphone_cadastro d LEFT JOIN empresas emp ON emp.id=d.id_empresa LEFT JOIN setores st ON st.id=d.id_setor') as $d)
        $fleet[$d['imei']]=['imei'=>$d['imei'],'cadastro'=>$d,'estoque'=>[],'historico'=>0,'ordem'=>null];
    foreach(phoneStockRows($db) as $s){
        $imei=phoneMaybeImei($s['numero_serie']);
        if($imei===null){$stockSerials[]=$s;continue;}
        if(!isset($fleet[$imei]))$fleet[$imei]=['imei'=>$imei,'cadastro'=>null,'estoque'=>[],'historico'=>0,'ordem'=>null];
        $fleet[$imei]['estoque'][]=$s;
    }
    $invalid=0;
    if(ticTabelaExiste($db,'manutencao_celular'))foreach(catalogQuery($db,'SELECT imei,COUNT(*) AS qtd FROM manutencao_celular GROUP BY imei') as $l){
        $imei=phoneMaybeImei($l['imei']);if($imei===null){$invalid+=(int)$l['qtd'];continue;}
        if(!isset($fleet[$imei]))$fleet[$imei]=['imei'=>$imei,'cadastro'=>null,'estoque'=>[],'historico'=>0,'ordem'=>null];
        $fleet[$imei]['historico']+=(int)$l['qtd'];
    }
    if($ready)foreach(catalogQuery($db,'SELECT id,imei,status,previsao FROM smartphone_ordens WHERE imei_aberto IS NOT NULL') as $o)
        { $i=$o['imei'];if(!isset($fleet[$i]))$fleet[$i]=['imei'=>$i,'cadastro'=>null,'estoque'=>[],'historico'=>0,'ordem'=>null];$fleet[$i]['ordem']=$o; }
    ksort($fleet,SORT_STRING);
    return ['devices'=>array_values($fleet),'serials'=>$stockSerials,'invalid_legacy'=>$invalid];
}
function phoneDeviceStatus(array $d): string {
    if(count($d['estoque'])>1)return 'CONFLITO';
    if($d['ordem'])return 'MANUTENCAO';
    $s=$d['estoque'][0]??null;$cad=$d['cadastro'];
    if($s&&$s['situacao']==='ESTOQUE')return $cad&&$cad['situacao_uso']!=='NAO_CONFIRMADO'?'CONFLITO':'ESTOQUE';
    if($cad&&$cad['situacao_uso']==='EM_USO')return 'EM_USO';
    if($cad&&$cad['situacao_uso']==='INATIVO')return 'INATIVO';
    if($s&&$s['situacao']==='SAIDA')return 'SAIDA';
    return $cad?'NAO_CONFIRMADO':'HISTORICO';
}
function phoneDeviceStatusLabel(string $s): string {
    return ['CONFLITO'=>'Conferência necessária','MANUTENCAO'=>'Em manutenção','ESTOQUE'=>'Em estoque','EM_USO'=>'Em utilização','INATIVO'=>'Inativo','SAIDA'=>'Saído do estoque','NAO_CONFIRMADO'=>'Uso não confirmado','HISTORICO'=>'Somente histórico'][$s]??$s;
}
function phoneQueryText(array $get,string $key,int $max=255): string {
    return phoneText($get[$key]??'',$max,$key);
}
function phoneLike(string $s): string {return '%'.strtr($s,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';}
function phoneFilters(array $get): array {
    $f=[];foreach(['data_inicio','data_fim','competencia','tipo_custo','responsavel','imei','ticket','assistencia','status','empresa','view','pagina'] as $k)$f[$k]=phoneQueryText($get,$k);
    $f['data_inicio']=phoneDate($f['data_inicio'],'Data inicial');$f['data_fim']=phoneDate($f['data_fim'],'Data final');
    if($f['competencia']!==''){
        if(!preg_match('/^(0[1-9]|1[0-2])[-\/](\d{4})$/D',$f['competencia'],$m)||(int)$m[2]<1000)throw new DomainException('Competência inválida. Use MM-AAAA.');
        $d=new DateTimeImmutable($m[2].'-'.$m[1].'-01');$f['competencia']=$d->format('m-Y');$f['data_inicio']=$d->format('Y-m-01');$f['data_fim']=$d->format('Y-m-t');
    }
    if($f['data_inicio']&&$f['data_fim']&&$f['data_inicio']>$f['data_fim'])throw new DomainException('Data inicial posterior à data final.');
    if($f['status']!==''&&!isset(PHONE_STATES[$f['status']])&&!in_array($f['status'],['ABERTAS','ATRASADAS'],true))throw new DomainException('Situação inválida.');
    $f['empresa']=phoneId($f['empresa']);$f['pagina']=max(1,min(100000,(int)$f['pagina']));
    $f['view']=$f['view']==='servicos'||($f['view']===''&&($f['data_inicio']||$f['data_fim']||$f['tipo_custo']!==''))?'servicos':'ordens';
    return $f;
}
function phoneWhere(array $f,bool $ledger,bool $ready): array {
    $w=[];$types='';$params=[];
    $add=static function($sql,$t,$v)use(&$w,&$types,&$params){$w[]=$sql;$types.=$t;$params[]=$v;};
    $a=$ledger?'m':'o';
    if($f['imei']!=='')$add(($ledger?phoneLedgerImeiExpr('m.imei'):'o.imei')." LIKE ? ESCAPE '!'",'s',phoneLike(str_replace([' ','-','.','/'],'',$f['imei'])));
    if($f['responsavel']!=='')$add("$a.responsavel LIKE ? ESCAPE '!'",'s',phoneLike($f['responsavel']));
    if($ledger){
        if($f['data_inicio'])$add('m.data_servico>=?','s',$f['data_inicio']);
        if($f['data_fim'])$add('m.data_servico<=?','s',$f['data_fim']);
        if($f['tipo_custo']!=='')$add('m.tipo_custo=?','s',$f['tipo_custo']);
        // Empresa, assistência e chamado só conhecidos nos serviços vinculados às ordens.
        if(!$ready&&($f['empresa']||$f['assistencia']!==''||$f['ticket']!==''))$w[]='1=0';
    }
    if(!$ledger||$ready){
        if($f['empresa'])$add('o.id_empresa=?','i',$f['empresa']);
        if($f['assistencia']!=='')$add("o.assistencia LIKE ? ESCAPE '!'",'s',phoneLike($f['assistencia']));
        if($f['ticket']!=='')$add("o.ticket LIKE ? ESCAPE '!'",'s',phoneLike($f['ticket']));
    }
    if(!$ledger){
        if($f['status']==='ABERTAS')$w[]='o.imei_aberto IS NOT NULL';
        elseif($f['status']==='ATRASADAS')$w[]='o.imei_aberto IS NOT NULL AND o.previsao<CURDATE()';
        elseif($f['status']!=='')$add('o.status=?','s',$f['status']);
    }
    return ['where'=>$w?' WHERE '.implode(' AND ',$w):'','types'=>$types,'params'=>$params];
}
function phoneFinancialSource(mysqli $db,bool $ready): string {
    return ' FROM manutencao_celular m'.($ready?' LEFT JOIN smartphone_ordens o ON o.id_manutencao=m.id LEFT JOIN empresas emp ON emp.id=o.id_empresa ':' ');
}
function phoneFinancialRows(mysqli $db,bool $ready,array $f,?int $limit=null,int $offset=0): array {
    $q=phoneWhere($f,true,$ready);
    $extra=$ready?'o.id AS id_ordem,o.assistencia,o.ticket,emp.nome AS empresa':'NULL AS id_ordem,NULL AS assistencia,NULL AS ticket,NULL AS empresa';
    return catalogQuery($db,'SELECT m.id,m.descricao_servico,m.imei,m.data_servico,m.valor,m.tipo_custo,m.responsavel,m.nota_fiscal,'.$extra.phoneFinancialSource($db,$ready).$q['where'].' ORDER BY m.data_servico DESC,m.id DESC'.($limit===null?'':' LIMIT '.(int)$limit.' OFFSET '.(int)$offset),$q['types'],$q['params']);
}
function phoneFinancialSummary(mysqli $db,bool $ready,array $f): array {
    $q=phoneWhere($f,true,$ready);
    return catalogQuery($db,'SELECT COUNT(*) AS registros,COALESCE(SUM(m.valor),0) AS total,SUM(CASE WHEN m.valor IS NULL THEN 1 ELSE 0 END) AS sem_valor'.phoneFinancialSource($db,$ready).$q['where'],$q['types'],$q['params'])[0];
}
function phoneUrl(string $path,array $f,array $over=[]): string {
    $p=array_filter(array_replace($f,$over),static fn($v)=>$v!==null&&$v!=='');
    return $path.($p?'?'.http_build_query($p,'','&',PHP_QUERY_RFC3986):'');
}
function phoneFlash(): void {
    foreach(['success'=>'success','error'=>'danger'] as $k=>$type)if(isset($_SESSION[$k])){echo '<div class="alert alert-'.$type.'" role="status">'.h($_SESSION[$k]).'</div>';unset($_SESSION[$k]);}
}
