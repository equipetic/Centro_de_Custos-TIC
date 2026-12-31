<?php
require_once(__DIR__.'/../product/report_export_rules.php');
function reportAssert($ok,string $msg): void {if(!$ok)throw new RuntimeException($msg);}
function reportReject(callable $fn): void {try{$fn();}catch(DomainException $e){return;}throw new RuntimeException('Filtro deveria ser rejeitado.');}
$f=reportFilters(['competencia'=>'02-2024','empresa_id'=>'2','produto'=>'Mouse 100%','limite'=>'25'],'entrada');
reportAssert($f['data_inicio']==='2024-02-01'&&$f['data_fim']==='2024-02-29','Competência bissexta.');
reportAssert($f['competencia']==='02-2024','Formato mês-ano.');
reportAssert(reportLike('100%_!')==='%100!%!_!!%','Escape LIKE.');
$spec=reportQuerySpec('entrada',$f,false,false,false);
reportAssert($spec['types']==='ssis'&&count($spec['params'])===4,'Parâmetros.');
reportAssert(substr_count($spec['from'],'?')===4,'Número de marcadores.');
reportAssert(strpos($spec['from'],'di.quantidade_original')!==false,'Quantidade histórica não é saldo.');
reportAssert(strpos($spec['from'],'ELSE e.valor_total END AS custo')!==false,'Custo original.');
reportReject(fn()=>reportFilters(['competencia'=>'13-2026'],'entrada'));
reportReject(fn()=>reportFilters(['data_inicio'=>'2026-12-01','data_fim'=>'2026-11-01'],'saida'));
reportReject(fn()=>reportFilters(['empresa'=>['a']],'saida'));
$g=reportFilters(['grupo'=>str_repeat('a',64),'visualizacao'=>'grupos','ordenar'=>'valor','ticket'=>'001234'],'saida');
reportAssert($g['visualizacao']==='detalhes'&&$g['ticket']==='001234','Detalhamento e ticket.');
$spec=reportQuerySpec('saida',$g,true,true,true);
reportAssert(strpos($spec['from'],'s.quantidade*s.valor_unitario')!==false,'Custo conciliado com dashboard.');
reportAssert(strpos($spec['from'],SQL_SAIDA_TRANSFERENCIA)!==false,'Critério de transferência.');
reportAssert(reportExportCsvCell('=1+1','text')==="'=1+1",'CSV seguro.');
reportAssert(reportExportCsvCell(null,'money')==='','Valor ausente em branco.');
reportAssert(reportExportCsvCell('1234.50','money')==='1.234,50','Valor BR.');
reportAssert(reportExcelCol(27)==='AA','Coluna Excel.');
reportAssert(strpos(reportExcelCell('A2','001234','text'),'001234')!==false,'Excel preserva zeros.');
reportAssert(strpos(reportExcelCell('A2','=1+1','text'),'<f>')===false,'Texto não executa fórmula.');
reportAssert(strpos(reportExcelCell('B2','12.34','money'),'<v>12.34</v>')!==false,'Célula numérica.');
if(class_exists('ZipArchive')){
    $file=reportBuildXlsx('entrada',reportExportColumns('entrada'),[]);
    $zip=new ZipArchive();reportAssert($zip->open($file)===true,'Excel abre.');
    reportAssert($zip->locateName('xl/worksheets/sheet1.xml')!==false,'Planilha presente.');
    $zip->close();unlink($file);
}
echo "Regras de relatórios OK\n";
