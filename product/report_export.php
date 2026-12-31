<?php
if(!isset($reportKind)||!in_array($reportKind,['entrada','saida'],true)){http_response_code(404);exit;}
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/report_export_rules.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
try{
    $f=reportFilters($_GET,$reportKind);
    $ctx=reportContext($mysqli,$reportKind,$f);
    $format=$_GET['formato']??'csv';if(!in_array($format,['csv','xlsx'],true))throw new DomainException('Formato inválido.');
    $name=$reportKind==='entrada'?'relatorio_entradas':'relatorio_saidas';
    $cols=reportExportColumns($reportKind);
    $records=reportExportRecords($mysqli,$ctx['spec'],$f['ordenar']);
    if($format==='xlsx'){
        $file=reportBuildXlsx($reportKind,$cols,$records);
        try{
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="'.$name.'.xlsx"');header('Cache-Control: no-store');
            header('Content-Length: '.filesize($file));readfile($file);
        }finally{@unlink($file);}exit;
    }
    // Gera antes dos cabeçalhos: falha na consulta não entrega um CSV parcial como se estivesse completo.
    $fp=tmpfile();if(!$fp)throw new RuntimeException('Não foi possível criar o CSV.');
    try{
        reportWrite($fp,"\xEF\xBB\xBF");fputcsv($fp,array_column($cols,0),';','"','');
        foreach($records as $r){
            $row=reportExportRow($reportKind,$r);
            foreach($cols as $i=>$col)$row[$i]=reportExportCsvCell($row[$i],$col[1]);
            if(fputcsv($fp,$row,';','"','')===false)throw new RuntimeException('Falha ao gravar o CSV.');
        }
        rewind($fp);header('Content-Type: text/csv; charset=UTF-8');header('Cache-Control: no-store');
        header('Content-Disposition: attachment; filename="'.$name.'.csv"');fpassthru($fp);
    }finally{fclose($fp);}
}catch(Throwable $e){
    if(!($e instanceof DomainException))error_log('Exportação TIC: '.$e->getMessage());
    http_response_code($e instanceof DomainException?422:500);
    header('Content-Type: text/plain; charset=UTF-8');echo $e instanceof DomainException?$e->getMessage():'Não foi possível exportar o relatório. Tente novamente.';
}
