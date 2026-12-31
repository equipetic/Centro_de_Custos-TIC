<?php
require_once(__DIR__.'/../../protect/require_login_api.php');
require(__DIR__.'/../../config/config.php');
require_once(__DIR__.'/../entry_rules.php');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
if ($_SERVER['REQUEST_METHOD']!=='POST') {http_response_code(405);echo json_encode(['error'=>'Método inválido.']);exit;}
try {
    catalogCheckCsrf();
    if (!entryPrepare($mysqli,false)) throw new DomainException('Estrutura de recebimentos indisponível. Execute a migração.');
    $p=entryPayload($_POST);
    $upload=entryUpload($_FILES['nf']??null);
    $ver=entryProducts($mysqli,$p);
    entryCheckPairs($mysqli,$p,false);
    entryConfirmSeries($mysqli,$p);
    $duplicidade=entryDuplicate($mysqli,$p,$upload['hash']);
    echo json_encode(['signature'=>entrySignature($p+['arquivo_hash'=>$upload['hash']]),
        'linhas'=>array_map(static function($l,$v){return $l+$v;},$p['linhas'],$ver['avisos']),
        'subtotal'=>$p['subtotal'],'frete'=>$p['frete'],'total'=>$p['total'],
        'numero_nf'=>$p['numero_nf'],'serie_nf'=>$p['serie_nf'],'duplicidade'=>$duplicidade],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    if ($e instanceof DomainException) {$msg=$e->getMessage();http_response_code(422);}
    else {error_log('Entrada TIC [prévia]: '.$e->getMessage());$msg='Não foi possível conferir os dados. Tente novamente.';http_response_code(503);}
    echo json_encode(['error'=>$msg],JSON_INVALID_UTF8_SUBSTITUTE);
}
