<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/smartphone_rules.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
try{
    $f=phoneFilters($_GET);$ready=phonePrepare($mysqli,false);
    phoneLedgerColumns($mysqli);
    $rows=phoneFinancialRows($mysqli,$ready,$f);
    $fp=tmpfile();if(!$fp)throw new RuntimeException('CSV indisponível.');
    try{
        fwrite($fp,"\xEF\xBB\xBF");
        fputcsv($fp,['ID serviço','Ordem','Data','IMEI','Descrição','Responsável','Empresa','Assistência','Ticket','Tipo de custo','Valor realizado','Anexo NF'],';','"','');
        foreach($rows as $r)if(fputcsv($fp,[$r['id'],$r['id_ordem']??'',catalogCsv($r['data_servico']),catalogCsv($r['imei']),catalogCsv($r['descricao_servico']),catalogCsv($r['responsavel']),catalogCsv($r['empresa']),catalogCsv($r['assistencia']),catalogCsv($r['ticket']),catalogCsv($r['tipo_custo']),$r['valor']===null?'':number_format((float)$r['valor'],2,',','.'),catalogCsv(basename(str_replace('\\','/',(string)$r['nota_fiscal'])))],';','"','')===false)throw new RuntimeException('Falha ao gravar CSV.');
        rewind($fp);header('Cache-Control: no-store');header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="servicos_smartphones.csv"');fpassthru($fp);
    }finally{fclose($fp);}
}catch(Throwable $e){if(!($e instanceof DomainException))error_log('Smartphones TIC [CSV]: '.$e->getMessage());http_response_code(422);header('Content-Type: text/plain; charset=UTF-8');echo $e instanceof DomainException?$e->getMessage():'Exportação indisponível.';}
