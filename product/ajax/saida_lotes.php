<?php
require_once(__DIR__.'/../../protect/protect.php');
require(__DIR__.'/../../config/config.php');
require_once(__DIR__.'/../departure_rules.php');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
try {
    catalogCheckCsrf();
    garantirEstruturaProdutos($mysqli);
    $empresa=ticQuantidade($_POST['empresa']??'',1);$product=ticQuantidade($_POST['produto']??'',1);
    departureName($mysqli,'empresas',$empresa);
    $p=catalogQuery($mysqli,'SELECT controla_serie,ativo FROM produtos WHERE id=?','i',[$product])[0]??null;
    if(!$p||(int)$p['ativo']!==1) throw new DomainException('Produto inválido ou inativo.');
    $lotes=ticLotes($mysqli,$empresa,$product);$saldos=ticSaldos($mysqli,$empresa,$product);
    if(!$lotes&&!$saldos) throw new DomainException('Não há estoque deste produto na empresa.');
    ticConferirPar($lotes,$saldos);
    $saldo=(int)$saldos[0]['quantidade'];
    if(!$saldo) throw new DomainException('Produto sem saldo disponível na empresa.');
    $snapshot=ticSnapshot($lotes,$saldos,(bool)$p['controla_serie']);
    $manual=ticExigeManual($lotes,(bool)$p['controla_serie']);
    $available=[];
    foreach($lotes as $l) if($l['quantidade']>0){
        $price=null;try {$price=departurePrice($l['valor_unitario']);}catch(DomainException $e){}
        $available[]=['id'=>(int)$l['id_entrada'],'data'=>$l['data_entrada'],'saldo'=>$l['quantidade'],'preco'=>$price,'series'=>(object)$l['aparelhos']];
    }
    echo departureJson(['ok'=>true,'saldo'=>$saldo,'manual'=>$manual,'snapshot'=>$snapshot,'lotes'=>$available]);
} catch(Throwable $e){
    if(!($e instanceof DomainException)) error_log('Saída TIC [lotes]: '.$e->getMessage());
    http_response_code($e instanceof DomainException?422:500);
    echo departureJson(['ok'=>false,'error'=>$e instanceof DomainException?$e->getMessage():'Não foi possível consultar os lotes.']);
}
