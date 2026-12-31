<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/departure_service.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
$locked=false;$transaction=false;
try {
    if($_SERVER['REQUEST_METHOD']!=='POST') throw new DomainException('Método inválido.');
    catalogCheckCsrf();
    garantirEstruturaProdutos($mysqli);
    if(!departurePrepare($mysqli,true)) throw new DomainException('Execute a migração de documentos de saída.');
    $action=$_POST['action']??'';
    if(!in_array($action,['review','confirm'],true)) throw new DomainException('Atualize o formulário e faça a conferência.');
    $p=departureParse($_POST);
    if($action==='confirm'){
        departureLock($mysqli);$locked=true;
        $existing=departureExisting($mysqli,$p['token']);
        if($existing){
            [$uid]=departureActor();
            if((int)$existing['id_usuario']!==$uid) throw new DomainException('Token já utilizado.');
            echo departureJson(['ok'=>true,'id'=>(int)$existing['id']]);return;
        }
        $mysqli->begin_transaction();$transaction=true;
    } elseif(departureExisting($mysqli,$p['token'])) throw new DomainException('Esta saída já foi registrada. Consulte o relatório.');
    $plan=departurePlan($mysqli,$p,$action==='confirm');
    $signature=departureSignature($p,$plan);
    if($action==='review'){
        $result=$plan;unset($result['states']);
        $result['signature']=$signature;$result['header']=$p;
        unset($result['header']['itens'],$result['header']['token']);
        echo departureJson(['ok'=>true,'review'=>$result]);return;
    }
    if(!is_string($_POST['review_signature']??null)||!hash_equals($signature,$_POST['review_signature'])||($_POST['confirmado']??'')!=='1')
        throw new DomainException('A conferência mudou ou expirou. Confira novamente antes de salvar.');
    $dup=($_POST['confirmar_duplicidade']??'')==='1';
    if($plan['duplicates']&&!$dup) throw new DomainException('Confirme que esta é uma entrega distinta das saídas anteriores.');
    $doc=departureCreateDocument($mysqli,$p,$plan,$dup&&count($plan['duplicates'])>0);
    departureMove($mysqli,$doc,$p,$plan);
    $mysqli->commit();$transaction=false;
    echo departureJson(['ok'=>true,'id'=>$doc]);
} catch(Throwable $e){
    if($transaction) $mysqli->rollback();
    if(!($e instanceof DomainException)) error_log('Saída TIC: '.$e->getMessage());
    http_response_code($e instanceof DomainException?422:500);
    echo departureJson(['ok'=>false,'error'=>$e instanceof DomainException?$e->getMessage():'Não foi possível registrar a saída. Nenhuma movimentação foi salva.']);
} finally {if($locked) departureUnlock($mysqli);}
