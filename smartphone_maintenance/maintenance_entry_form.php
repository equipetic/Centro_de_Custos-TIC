<?php
require_once(__DIR__.'/../protect/protect.php');
require(__DIR__.'/../config/config.php');
require_once(__DIR__.'/smartphone_rules.php');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$redirect='maintenance_menu.php';$tx=false;$locked=null;$file=null;$committed=false;
try{
    if($_SERVER['REQUEST_METHOD']!=='POST')throw new DomainException('Use o formulário de manutenção.');
    catalogCheckCsrf();
    if(!phonePrepare($mysqli,true))throw new DomainException('Execute a migração de smartphones antes de registrar.');
    phoneWritable($mysqli);
    $action=$_POST['action']??'';
    if(in_array($action,['open','direct'],true)){
        $redirect='maintenance_entry.php'.($action==='direct'?'?concluido=1':'');
        $imei=phoneImei($_POST['imei']??'');$token=$_POST['token']??'';
        if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new DomainException('Atualize a página antes de registrar.');
        $empresa=phoneId($_POST['id_empresa']??'');phoneReference($mysqli,'empresas',$empresa);
        $resp=phoneText($_POST['responsavel']??'',255,'o responsável',true);
        $ticket=phoneText($_POST['ticket']??'',50,'Chamado');
        $desc=phoneText($_POST['descricao']??'',255,'a descrição do serviço',true);
        $assist=phoneText($_POST['assistencia']??'',255,'Assistência');
        $obs=phoneText($_POST['observacao']??'',4000,'Observação');
        $direct=$action==='direct';
        $abertura=phoneDate($_POST[$direct?'data_servico':'data_abertura']??'','a data de abertura',true);
        if($abertura>date('Y-m-d'))throw new DomainException('Data de abertura futura.');
        $previsao=$direct?null:phoneDate($_POST['previsao']??'','Previsão');
        if($previsao&&$previsao<$abertura)throw new DomainException('Previsão anterior à abertura.');
        phoneLock($mysqli,$imei);$locked=$imei;
        [$uid,$user]=phoneActor();
        $existing=catalogQuery($mysqli,'SELECT id,id_usuario,imei FROM smartphone_ordens WHERE token=?','s',[$token])[0]??null;
        if($existing){
            if((int)$existing['id_usuario']!==$uid||$existing['imei']!==$imei)throw new DomainException('Token já utilizado.');
            $redirect='maintenance_details.php?id='.(int)$existing['id'];$_SESSION['success']='Este registro já foi salvo.';
        }else{
            $mysqli->begin_transaction();$tx=true;
            if(catalogQuery($mysqli,'SELECT id FROM smartphone_ordens WHERE imei_aberto=? FOR UPDATE','s',[$imei]))throw new DomainException('Este IMEI já tem uma ordem aberta. Continue o acompanhamento da ordem existente.');
            phoneEnsureDevice($mysqli,$imei);
            $ledger=null;$ledgerData=null;$status=$direct?'FINALIZADA':'ABERTA';
            if($direct){
                $file=phoneUpload($_FILES);
                $ledgerData=phoneLedgerData($_POST,$imei,$desc,$resp,$file['ref']??null);
                $ledger=phoneLedgerInsert($mysqli,$ledgerData);
            }
            $id=catalogExec($mysqli,'INSERT INTO smartphone_ordens (token,imei,imei_aberto,id_empresa,responsavel,ticket,descricao,assistencia,observacao,data_abertura,previsao,status,data_finalizacao,id_manutencao,id_usuario,usuario_nome) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                'sssisssssssssiis',[$token,$imei,$direct?null:$imei,$empresa,$resp,$ticket,$desc,$assist,$obs,$abertura,$previsao,$status,$direct?date('Y-m-d'):null,$ledger,$uid,$user]);
            $new=phoneOrder($mysqli,$id);
            phoneAudit($mysqli,$imei,$id,$ledger,$direct?'REGISTRO_DIRETO':'ABERTURA',null,['ordem'=>$new,'servico'=>$ledgerData],$obs);
            $mysqli->commit();$tx=false;$committed=true;
            $_SESSION['success']=$direct?'Serviço realizado registrado sem duplicar custos.':'Ordem de manutenção aberta.';
            $redirect='maintenance_details.php?id='.$id;
        }
    }elseif($action==='update_order'){
        $id=ticQuantidade($_POST['id']??'',1);$redirect='maintenance_details.php?id='.$id;
        $mysqli->begin_transaction();$tx=true;
        $old=phoneOrder($mysqli,$id,true);
        if(!$old)throw new DomainException('Ordem não encontrada.');
        if($old['status']==='FINALIZADA'&&($_POST['status']??'')==='FINALIZADA'&&$old['id_manutencao'])throw new DomainException('Ordem já finalizada. O serviço não foi lançado novamente.');
        if((int)$old['versao']!==ticQuantidade($_POST['versao']??'',1))throw new DomainException('A ordem foi alterada. Reabra a página antes de salvar.');
        $to=phoneText($_POST['status']??'',32,'Status',true);
        if(!isset(PHONE_STATES[$to]))throw new DomainException('Status inválido.');
        $empresa=phoneId($_POST['id_empresa']??'');phoneReference($mysqli,'empresas',$empresa);
        $resp=phoneText($_POST['responsavel']??'',255,'o responsável',true);
        $ticket=phoneText($_POST['ticket']??'',50,'Chamado');
        $desc=phoneText($_POST['descricao']??'',255,'a descrição do serviço',true);
        $assist=phoneText($_POST['assistencia']??'',255,'Assistência');
        $obs=phoneText($_POST['observacao']??'',4000,'Observação');
        $why=phoneText($_POST['justificativa']??'',4000,'Justificativa',true);
        $budget=phoneMoney($_POST['valor_orcamento']??'');
        $previsao=phoneDate($_POST['previsao']??'','Previsão');
        if($previsao&&$previsao<$old['data_abertura'])throw new DomainException('Previsão anterior à abertura.');
        phoneValidateTransition($old['status'],$to,$budget,$assist,$why);
        if(!in_array($to,['ABERTA','CANCELADA'],true)&&$assist==='')throw new DomainException('Informe a assistência.');
        if($to==='APROVADA'&&$budget===null)throw new DomainException('Informe o orçamento.');
        $envio=$old['data_envio'];$recebimento=$old['data_recebimento'];$fim=$old['data_finalizacao'];$ledger=$old['id_manutencao'];$ledgerData=null;
        if($to==='ENVIADA'&&$old['status']!=='ENVIADA')$envio=date('Y-m-d');
        if($to==='RECEBIDA'&&$old['status']!=='RECEBIDA')$recebimento=date('Y-m-d');
        if($to==='FINALIZADA'){
            if(($_POST['confirm_finance']??'')!=='1')throw new DomainException('Confirme a conferência financeira antes de finalizar.');
            if($ledger!==null)throw new DomainException('Esta ordem já tem um serviço financeiro vinculado.');
            $file=phoneUpload($_FILES);
            $ledgerData=phoneLedgerData($_POST,$old['imei'],$desc,$resp,$file['ref']??null,$old['data_abertura']);
            $ledger=phoneLedgerInsert($mysqli,$ledgerData);$fim=date('Y-m-d');
        }
        if($to==='CANCELADA')$fim=date('Y-m-d');
        $active=phoneIsOpen($to)?$old['imei']:null;
        catalogExec($mysqli,'UPDATE smartphone_ordens SET imei_aberto=?,id_empresa=?,responsavel=?,ticket=?,descricao=?,assistencia=?,observacao=?,previsao=?,status=?,valor_orcamento=?,data_envio=?,data_recebimento=?,data_finalizacao=?,id_manutencao=?,versao=versao+1,atualizado_em=NOW() WHERE id=?',
            'si'.str_repeat('s',11).'ii',[$active,$empresa,$resp,$ticket,$desc,$assist,$obs,$previsao,$to,$budget,$envio,$recebimento,$fim,$ledger,$id]);
        $new=phoneOrder($mysqli,$id);
        phoneAudit($mysqli,$old['imei'],$id,$ledger===null?null:(int)$ledger,$to===$old['status']?'ATUALIZACAO':'STATUS_'.$to,$old,['ordem'=>$new,'servico'=>$ledgerData],$why);
        $mysqli->commit();$tx=false;$committed=true;
        $_SESSION['success']=$to==='FINALIZADA'?'Manutenção finalizada e serviço financeiro registrado uma única vez.':'Acompanhamento atualizado.';
    }elseif($action==='save_device'){
        $imei=phoneImei($_POST['imei']??'');$redirect='smartphone_device.php?imei='.rawurlencode($imei);
        $empresa=phoneId($_POST['id_empresa']??'');$setor=phoneId($_POST['id_setor']??'');
        phoneReference($mysqli,'empresas',$empresa);phoneReference($mysqli,'setores',$setor);
        $modelo=phoneText($_POST['modelo']??'',255,'Modelo');$resp=phoneText($_POST['responsavel']??'',255,'Responsável');
        $status=$_POST['situacao_uso']??'';
        if(!is_string($status)||!isset(PHONE_USAGE[$status]))throw new DomainException('Situação inválida.');
        if($status==='EM_USO'&&(!$empresa||$resp===''))throw new DomainException('Identifique a empresa e o colaborador para confirmar o uso.');
        $garantia=phoneDate($_POST['garantia_ate']??'','Garantia');
        $obs=phoneText($_POST['observacao']??'',4000,'Observação');$why=phoneText($_POST['justificativa']??'',4000,'Justificativa',true);
        $version=ticQuantidade($_POST['versao']??'',0);
        phoneLock($mysqli,$imei);$locked=$imei;
        $mysqli->begin_transaction();$tx=true;
        $old=phoneDevice($mysqli,$imei,true);
        if(($old?(int)$old['versao']:0)!==$version)throw new DomainException('Cadastro alterado. Atualize a página.');
        if($status!=='NAO_CONFIRMADO')foreach(phoneStockRows($mysqli) as $s)
            if(phoneMaybeImei($s['numero_serie'])===$imei&&$s['situacao']==='ESTOQUE')throw new DomainException('O IMEI está registrado em estoque. Movimente-o no módulo de estoque antes de informar utilização ou inativação.');
        if(!$old)phoneEnsureDevice($mysqli,$imei);
        catalogExec($mysqli,'UPDATE smartphone_cadastro SET modelo=?,id_empresa=?,id_setor=?,responsavel=?,situacao_uso=?,garantia_ate=?,observacao=?,versao=versao+1,atualizado_em=NOW() WHERE imei=?','siisssss',[$modelo,$empresa,$setor,$resp,$status,$garantia,$obs,$imei]);
        $new=phoneDevice($mysqli,$imei);phoneAudit($mysqli,$imei,null,null,'CADASTRO_APARELHO',$old,$new,$why);
        $mysqli->commit();$tx=false;$committed=true;$_SESSION['success']='Cadastro complementar atualizado.';
    }elseif($action==='edit_ledger'){
        if(!catalogAdmin())throw new DomainException('Correções de serviços realizados são restritas a administradores.');
        $id=ticQuantidade($_POST['id']??'',1);$redirect='maintenance_entry.php?id='.$id;
        $mysqli->begin_transaction();$tx=true;
        $old=phoneLedgerSelect($mysqli,true,$id)[0]??null;
        if(!$old)throw new DomainException('Serviço não encontrado.');
        $snapshot=$_POST['snapshot']??'';
        if(!is_string($snapshot)||!hash_equals(hash('sha256',phoneJson($old)),$snapshot))throw new DomainException('Serviço alterado. Atualize a página.');
        $ordem=catalogQuery($mysqli,'SELECT id,imei,data_abertura FROM smartphone_ordens WHERE id_manutencao=?','i',[$id])[0]??null;
        $raw=phoneText($_POST['imei']??'',50,'IMEI',true);
        $imei=$raw===(string)$old['imei']?$raw:phoneImei($raw);
        if($ordem&&$imei!==$ordem['imei'])throw new DomainException('O IMEI da ordem finalizada não pode ser trocado.');
        $resp=phoneText($_POST['responsavel']??'',255,'o responsável',true);$desc=phoneText($_POST['descricao']??'',255,'a descrição',true);
        $why=phoneText($_POST['justificativa']??'',4000,'Justificativa',true);
        $file=phoneUpload($_FILES);
        $data=phoneLedgerData($_POST,$imei,$desc,$resp,$file['ref']??$old['nota_fiscal'],$ordem['data_abertura']??null);
        phoneLedgerUpdate($mysqli,$id,$data,$old);
        $new=phoneLedgerSelect($mysqli,false,$id)[0];
        phoneAudit($mysqli,$imei,$ordem?(int)$ordem['id']:null,$id,'CORRECAO_SERVICO',$old,['servico'=>$new,'dados_informados'=>$data],$why);
        $mysqli->commit();$tx=false;$committed=true;$_SESSION['success']='Serviço corrigido com registro no histórico.';$redirect=$ordem?'maintenance_details.php?id='.(int)$ordem['id']:'maintenance_menu.php?view=servicos';
    }else throw new DomainException('Formulário desatualizado. Reabra a tela antes de registrar.');
}catch(Throwable $e){
    if($tx)$mysqli->rollback();
    if($file&&!$committed)@unlink($file['path']);
    if(!($e instanceof DomainException))error_log('Smartphones TIC: '.$e->getMessage());
    $_SESSION['error']=$e instanceof DomainException?$e->getMessage():'Não foi possível salvar. Nenhuma alteração foi confirmada.';
}finally{if($locked!==null)phoneUnlock($mysqli,$locked);}
header('Location: '.$redirect);exit;
