<?php
// Relatórios somente de leitura; tela, impressão e exportações compartilham a mesma consulta.
require_once(__DIR__.'/departure_rules.php');
require_once(__DIR__.'/transferencia.php');
const REPORT_PAGE_SIZES = [10,25,50,100];
function reportText(array $input,string $key,int $max=255): string {
    $v=$input[$key]??'';
    if(!is_string($v)||!mb_check_encoding($v,'UTF-8')||mb_strlen($v,'UTF-8')>$max) throw new DomainException('Filtro inválido: '.$key.'.');
    return trim($v);
}
function reportDate(string $v): string {
    if($v==='') return '';
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$v);
    if(!$d||$d->format('Y-m-d')!==$v||$d->format('Y')==='0000') throw new DomainException('Informe uma data válida.');
    return $v;
}
function reportFilters(array $input,string $kind): array {
    if(!in_array($kind,['entrada','saida'],true)) throw new LogicException('Relatório inválido.');
    $f=[];
    foreach(['data_inicio','data_fim','competencia','empresa','empresa_id','produto','fornecedor','setor','responsavel','tipo_custo','ticket','nf','movimento','grupo','visualizacao','pagina','limite','ordenar'] as $k)
        $f[$k]=reportText($input,$k,255);
    $f['data_inicio']=reportDate($f['data_inicio']);$f['data_fim']=reportDate($f['data_fim']);
    if($f['competencia']!==''){
        $v=$f['competencia'];
        if(preg_match('/^(\d{2})[-\/](\d{4})$/D',$v,$m)) {$month=(int)$m[1];$year=(int)$m[2];}
        elseif(preg_match('/^(\d{4})-(\d{2})$/D',$v,$m)) {$month=(int)$m[2];$year=(int)$m[1];}
        else throw new DomainException('Competência inválida. Use MM-AAAA.');
        if($month<1||$month>12||$year<1000||$year>9999) throw new DomainException('Competência inválida.');
        $d=new DateTimeImmutable(sprintf('%04d-%02d-01',$year,$month));
        $f['competencia']=$d->format('m-Y');$f['data_inicio']=$d->format('Y-m-01');$f['data_fim']=$d->format('Y-m-t');
    }
    if($f['data_inicio']!==''&&$f['data_fim']!==''&&$f['data_inicio']>$f['data_fim']) throw new DomainException('Data inicial posterior à data final.');
    if($f['empresa_id']!==''&&!preg_match('/^[1-9][0-9]{0,9}$/D',$f['empresa_id'])) throw new DomainException('Empresa inválida.');
    if(!in_array($f['tipo_custo'],['','MANUTENCAO','INVESTIMENTO','OUTRO'],true)) throw new DomainException('Tipo de custo inválido.');
    if(!in_array($f['movimento'],['','normal','transferencia'],true)) throw new DomainException('Movimentação inválida.');
    if($f['grupo']!==''&&!preg_match('/^[a-f0-9]{64}$/D',$f['grupo'])) throw new DomainException('Grupo inválido.');
    if($kind==='entrada') foreach(['setor','responsavel','tipo_custo','ticket'] as $k) $f[$k]='';
    else $f['nf']='';
    if($f['empresa_id']!=='') $f['empresa']='';
    $f['visualizacao']=$f['visualizacao']==='detalhes'?'detalhes':'grupos';
    if($f['grupo']!=='') $f['visualizacao']='detalhes';
    $f['ordenar']=in_array($f['ordenar'],['recentes','antigos','valor','nome'],true)?$f['ordenar']:'recentes';
    $f['pagina']=max(1,min(1000000,(int)$f['pagina']));
    $f['limite']=in_array((int)$f['limite'],REPORT_PAGE_SIZES,true)?(int)$f['limite']:25;
    return $f;
}
function reportLike(string $s): string {return '%'.strtr($s,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';}
function reportUrl(string $path,array $f,array $over=[]): string {
    $p=array_replace($f,$over);
    foreach($p as $k=>$v) if($v===''||$v===null||($k==='pagina'&&(int)$v===1)) unset($p[$k]);
    return $path.($p?'?'.http_build_query($p,'','&',PHP_QUERY_RFC3986):'');
}
function reportPeriod(array $f): string {
    if($f['competencia']!=='') return $f['competencia'];
    if($f['data_inicio']!==''&&$f['data_fim']!=='') return date('d/m/Y',strtotime($f['data_inicio'])).' a '.date('d/m/Y',strtotime($f['data_fim']));
    if($f['data_inicio']!=='') return 'A partir de '.date('d/m/Y',strtotime($f['data_inicio']));
    if($f['data_fim']!=='') return 'Até '.date('d/m/Y',strtotime($f['data_fim']));
    return 'Todos os períodos';
}
function reportSource(string $kind,bool $docs,bool $catalog,bool $series): string {
    $product='COALESCE(p.nome,CONCAT(\'Produto #\',COALESCE('.($kind==='entrada'?'e':'s').'.id_produto,0)))';
    $meta=catalogMetaJoin($catalog);
    $productSearch="CONCAT_WS(' ',p.nome,p.marca,p.modelo,m.codigo_barras,CONCAT('TIC-',LPAD(p.id,6,'0')))";
    if($kind==='entrada'){
        $join=entryJoin($docs);
        $key=$docs?'doc.chave_nfe':'NULL';
        // Mesmo critério do dashboard existente. Não recalcula compras a partir do saldo do lote.
        $transfer="(COALESCE(e.observacao,'') REGEXP '^Transferência - saída #[0-9]+$')";
        // Histórico sem documento: agrupamento apenas por anexo, empresa, fornecedor e data.
        // Não assume que o nome do anexo é um número oficial de nota.
        $group="SHA2(CASE WHEN di.id_documento IS NOT NULL THEN CONCAT('E:D:',di.id_documento)
            WHEN COALESCE(TRIM(e.nf),'') REGEXP '[.](pdf|docx|doc|xml|png|jpg|jpeg)$' AND NOT $transfer THEN CONCAT('E:A:',COALESCE(e.id_empresa,0),':',COALESCE(e.id_fornecedor,0),':',COALESCE(e.data_entrada,''),':',TRIM(e.nf))
            ELSE CONCAT('E:L:',e.id_entrada) END,256)";
        return "SELECT e.id_entrada AS id_registro,e.id_entrada AS id_lote,di.id_documento,
            e.id_empresa,e.id_produto,COALESCE(emp.nome,CONCAT('Empresa #',COALESCE(e.id_empresa,0))) AS empresa,
            $product AS produto,$productSearch AS busca_produto,
            COALESCE(f.nome,'—') AS fornecedor,e.data_entrada AS data_mov,e.data_entrada AS data_lote,
            di.quantidade_original AS quantidade_original,e.quantidade AS saldo,e.valor_unitario,e.frete,e.valor_total AS valor_ref,
            CASE WHEN $transfer THEN 0 ELSE e.valor_total END AS custo,
            $transfer AS transferencia,0 AS historica,e.nf AS arquivo,doc.numero_nf,doc.serie_nf,$key AS chave_nfe,
            NULL AS ticket,NULL AS setor,NULL AS responsavel,NULL AS tipo_custo,NULL AS cidade,NULL AS estado,NULL AS series,
            e.observacao,$group AS grupo
            FROM entrada_produto e LEFT JOIN empresas emp ON emp.id=e.id_empresa LEFT JOIN produtos p ON p.id=e.id_produto
            LEFT JOIN fornecedores f ON f.id=e.id_fornecedor $join $meta";
    }
    $join=departureJoin($docs);
    $transfer=SQL_SAIDA_TRANSFERENCIA;
    $seriesExpr=$series?"(SELECT GROUP_CONCAT(a.numero_serie ORDER BY a.numero_serie SEPARATOR ', ') FROM saida_aparelhos sa JOIN produto_aparelhos a ON a.id=sa.id_aparelho WHERE sa.id_saida=s.id_saida)":'NULL';
    $group="SHA2(CASE WHEN NULLIF(TRIM(s.numero_ticket),'') IS NOT NULL THEN CONCAT('S:T:',COALESCE(s.id_empresa,0),':',TRIM(s.numero_ticket)) ELSE CONCAT('S:L:',s.id_saida) END,256)";
    return "SELECT s.id_saida AS id_registro,s.id_lote,si.id_documento,
        s.id_empresa,s.id_produto,COALESCE(emp.nome,CONCAT('Empresa #',COALESCE(s.id_empresa,0))) AS empresa,
        $product AS produto,$productSearch AS busca_produto,
        COALESCE(f.nome,'—') AS fornecedor,s.data_saida AS data_mov,ep.data_entrada AS data_lote,
        s.quantidade AS quantidade_original,NULL AS saldo,s.valor_unitario,NULL AS frete,s.quantidade*s.valor_unitario AS valor_ref,
        CASE WHEN $transfer THEN 0 ELSE s.quantidade*s.valor_unitario END AS custo,
        $transfer AS transferencia,CASE WHEN ep.id_empresa IS NOT NULL AND ep.id_empresa<>s.id_empresa AND NOT ($transfer) THEN 1 ELSE 0 END AS historica,
        ep.nf AS arquivo,NULL AS numero_nf,NULL AS serie_nf,NULL AS chave_nfe,s.numero_ticket AS ticket,COALESCE(st.nome,'—') AS setor,
        s.responsavel,s.tipo_custo,COALESCE(c.nome,'—') AS cidade,COALESCE(es.nome,'—') AS estado,$seriesExpr AS series,s.observacao,$group AS grupo
        FROM saida_produto s LEFT JOIN empresas emp ON emp.id=s.id_empresa LEFT JOIN produtos p ON p.id=s.id_produto
        LEFT JOIN entrada_produto ep ON ep.id_entrada=s.id_lote LEFT JOIN fornecedores f ON f.id=ep.id_fornecedor
        LEFT JOIN setores st ON st.id=s.id_setor LEFT JOIN cidades c ON c.id=s.id_cidade LEFT JOIN estados es ON es.id=s.id_estado $join $meta";
}
function reportQuerySpec(string $kind,array $f,bool $docs,bool $catalog,bool $series): array {
    $source=reportSource($kind,$docs,$catalog,$series);$where=[];$types='';$params=[];
    $add=static function(string $sql,string $type,$value) use (&$where,&$types,&$params){$where[]=$sql;$types.=$type;$params[]=$value;};
    if($f['data_inicio']!=='') $add('r.data_mov>=?','s',$f['data_inicio']);
    if($f['data_fim']!=='') $add('r.data_mov<=?','s',$f['data_fim']);
    if($f['empresa_id']!=='') $add('r.id_empresa=?','i',(int)$f['empresa_id']);
    foreach(['empresa'=>'empresa','produto'=>'busca_produto','fornecedor'=>'fornecedor','setor'=>'setor','responsavel'=>'responsavel','ticket'=>'ticket'] as $key=>$col)
        if($f[$key]!=='') $add("r.$col LIKE ? ESCAPE '!'",'s',reportLike($f[$key]));
    if($f['nf']!=='') $add("CONCAT_WS(' ',r.numero_nf,r.serie_nf,r.chave_nfe,r.arquivo) LIKE ? ESCAPE '!'",'s',reportLike($f['nf']));
    if($f['tipo_custo']==='OUTRO') $where[]="COALESCE(r.tipo_custo,'') NOT IN ('MANUTENCAO','INVESTIMENTO')";
    elseif($f['tipo_custo']!=='') $add('r.tipo_custo=?','s',$f['tipo_custo']);
    if($f['movimento']!=='') $add('r.transferencia=?','i',$f['movimento']==='transferencia'?1:0);
    if($f['grupo']!=='') $add('r.grupo=?','s',$f['grupo']);
    return ['from'=>' FROM ('.$source.') r'.($where?' WHERE '.implode(' AND ',$where):''),'types'=>$types,'params'=>$params,'has_where'=>(bool)$where];
}
function reportContext(mysqli $db,string $kind,array $f): array {
    $docs=$kind==='entrada'?entryPrepare($db,false):departurePrepare($db,false);
    $catalog=catalogPrepare($db,false);
    $series=$kind==='saida'&&ticTabelaExiste($db,'saida_aparelhos')&&ticTabelaExiste($db,'produto_aparelhos');
    if($series)$db->query('SET SESSION group_concat_max_len=100000');
    return ['docs'=>$docs,'catalog'=>$catalog,'series'=>$series,'spec'=>reportQuerySpec($kind,$f,$docs,$catalog,$series)];
}
function reportSelect(mysqli $db,array $spec,string $select,string $suffix=''): array {
    return catalogQuery($db,'SELECT '.$select.$spec['from'].$suffix,$spec['types'],$spec['params']);
}
function reportAggregates(): string {
    return "COUNT(*) AS registros,COUNT(DISTINCT r.id_produto) AS produtos, SUM(CASE WHEN r.transferencia=0 THEN 1 ELSE 0 END) AS registros_custo,
        COALESCE(SUM(r.custo),0) AS custo,COALESCE(SUM(CASE WHEN r.transferencia=1 THEN r.valor_ref ELSE 0 END),0) AS transferido,
        COALESCE(SUM(CASE WHEN r.transferencia=0 THEN r.quantidade_original ELSE 0 END),0) AS unidades,
        COALESCE(SUM(r.saldo),0) AS saldo,COALESCE(SUM(CASE WHEN r.transferencia=1 THEN r.quantidade_original ELSE 0 END),0) AS unidades_transferidas,
        COALESCE(SUM(CASE WHEN r.transferencia=0 AND r.quantidade_original IS NULL THEN 1 ELSE 0 END),0) AS qtd_desconhecida,
        COALESCE(SUM(CASE WHEN r.transferencia=0 AND r.custo IS NULL THEN 1 ELSE 0 END),0) AS custo_desconhecido,
        COALESCE(SUM(CASE WHEN r.transferencia=1 AND r.valor_ref IS NULL THEN 1 ELSE 0 END),0) AS transf_desconhecida,
        COALESCE(SUM(CASE WHEN r.transferencia=0 THEN r.frete ELSE 0 END),0) AS frete,
        COALESCE(SUM(CASE WHEN r.transferencia=0 AND r.tipo_custo='MANUTENCAO' THEN r.custo ELSE 0 END),0) AS manutencao,
        COALESCE(SUM(CASE WHEN r.transferencia=0 AND r.tipo_custo='INVESTIMENTO' THEN r.custo ELSE 0 END),0) AS investimento,
        COALESCE(SUM(CASE WHEN r.transferencia=0 AND COALESCE(r.tipo_custo,'') NOT IN ('MANUTENCAO','INVESTIMENTO') THEN r.custo ELSE 0 END),0) AS outros";
}
function reportSummary(mysqli $db,array $spec): array {
    return reportSelect($db,$spec,reportAggregates().',COUNT(DISTINCT r.grupo) AS grupos,COUNT(DISTINCT r.id_documento) AS documentos')[0];
}
function reportMonthly(mysqli $db,array $spec): array {
    return array_reverse(reportSelect($db,$spec,"DATE_FORMAT(r.data_mov,'%Y-%m') AS mes,".reportAggregates(),
        " GROUP BY DATE_FORMAT(r.data_mov,'%Y-%m') ORDER BY mes DESC LIMIT 12"));
}
function reportRanking(mysqli $db,array $spec,string $kind): array {
    $spec['from'].=($spec['has_where']?' AND ':' WHERE ').'r.transferencia=0';
    return reportSelect($db,$spec,'r.id_produto,MAX(r.produto) AS produto,'.reportAggregates(),
        ' GROUP BY r.id_produto ORDER BY '.($kind==='entrada'?'custo':'unidades').' DESC,r.id_produto LIMIT 8');
}
function reportGroups(mysqli $db,array $spec,int $limit,int $offset,string $order='recentes'): array {
    $select="r.grupo,MIN(r.data_mov) AS primeira,MAX(r.data_mov) AS ultima,MAX(r.id_registro) AS ultimo_id,
        MAX(r.empresa) AS empresa,MAX(r.fornecedor) AS fornecedor,COUNT(DISTINCT r.fornecedor) AS fornecedores,
        MAX(r.ticket) AS ticket,MAX(r.numero_nf) AS numero_nf,MAX(r.serie_nf) AS serie_nf,MAX(r.arquivo) AS arquivo,
        COUNT(DISTINCT r.id_documento) AS documentos,MIN(r.id_documento) AS id_documento,MIN(r.id_registro) AS id_registro,
        SUM(CASE WHEN r.transferencia=1 THEN 1 ELSE 0 END) AS transferencias,".reportAggregates();
    $ordering=['recentes'=>'ultima DESC,ultimo_id DESC','antigos'=>'primeira ASC,ultimo_id ASC','valor'=>'custo DESC,ultimo_id DESC','nome'=>'empresa ASC,ultimo_id DESC'][$order]??'ultima DESC,ultimo_id DESC';
    return reportSelect($db,$spec,$select,' GROUP BY r.grupo ORDER BY '.$ordering.' LIMIT '.(int)$limit.' OFFSET '.(int)$offset);
}
function reportDetails(mysqli $db,array $spec,?int $limit=null,int $offset=0,string $order='recentes'): array {
    $ordering=['recentes'=>'r.data_mov DESC,r.id_registro DESC','antigos'=>'r.data_mov ASC,r.id_registro ASC','valor'=>'r.custo DESC,r.id_registro DESC','nome'=>'r.produto ASC,r.id_registro DESC'][$order]??'r.data_mov DESC,r.id_registro DESC';
    return reportSelect($db,$spec,'r.*',' ORDER BY '.$ordering.($limit===null?'':' LIMIT '.(int)$limit.' OFFSET '.(int)$offset));
}
function reportGroupTitle(string $kind,array $r): string {
    if($kind==='saida') return trim((string)$r['ticket'])!==''?'Chamado '.$r['ticket']:'Saída #'.$r['id_registro'].' · sem chamado';
    if(!empty($r['id_documento'])) return !empty($r['numero_nf'])?'NF '.$r['numero_nf'].(!empty($r['serie_nf'])?' / '.$r['serie_nf']:''):'Recebimento #'.$r['id_documento'];
    if(!empty($r['arquivo'])&&!(int)$r['transferencias']&&preg_match('/[.](pdf|docx|doc|xml|png|jpg|jpeg)$/iD',trim((string)$r['arquivo']))) return 'Anexo legado: '.reportFileName($r['arquivo']);
    return ((int)$r['transferencias']?'Transferência · ':'Entrada histórica · ').'Lote #'.$r['id_registro'];
}
function reportFileName($v): string {return basename(str_replace('\\','/',(string)$v));}
function reportType($v): string {return $v==='MANUTENCAO'?'Manutenção':($v==='INVESTIMENTO'?'Investimento':($v===null||$v===''?'Não classificado':(string)$v));}
function reportMovement(array $r,string $kind): string {return (int)$r['transferencia']?'Transferência interna':($kind==='entrada'?'Compra / entrada':((int)$r['historica']?'Transferência histórica (custo mantido)':'Saída / consumo'));}
