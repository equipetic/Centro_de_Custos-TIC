<?php
require_once __DIR__.'/../smartphone_maintenance/smartphone_rules.php';
function smAssert($expected,$actual,string $label): void {
    if($expected!==$actual)throw new RuntimeException($label.': '.var_export($actual,true));
}
function smReject(callable $f,string $label): void {
    try{$f();}catch(DomainException $e){return;}
    throw new RuntimeException('Deveria rejeitar: '.$label);
}
smAssert('012345678901234',phoneImei('01-234 5678901234'),'Normalização preserva zero');
foreach(['123','0123456789012345','abcdefghijklmno',[],null] as $x)smReject(fn()=>phoneImei($x),'IMEI inválido');
smAssert('1250.90',phoneMoney('1.250,90'),'Valor BR');
smAssert('0.00',phoneMoney('0',true),'Garantia sem custo');
smAssert(null,phoneMoney(''),'Orçamento ainda não informado');
smReject(fn()=>phoneMoney('-1'),'Valor negativo');
smReject(fn()=>phoneDate('2026-02-30','Data'),'Data impossível');
smAssert('2028-02-29',phoneDate('2028-02-29','Data'),'Data válida');
phoneValidateTransition('ABERTA','ENVIADA',null,'Assistência','Envio');
phoneValidateTransition('ENVIADA','RECEBIDA',null,'Assistência','Garantia');
phoneValidateTransition('AGUARDANDO_ORCAMENTO','APROVADA','0.00','Assistência','Garantia');
phoneValidateTransition('RECEBIDA','FINALIZADA',null,'Assistência','Conferência');
smReject(fn()=>phoneValidateTransition('ABERTA','FINALIZADA',null,'Assistência','Atalho'),'Atalho');
smReject(fn()=>phoneValidateTransition('AGUARDANDO_ORCAMENTO','APROVADA',null,'Assistência','Aprovação'),'Sem orçamento');
smReject(fn()=>phoneValidateTransition('ABERTA','ENVIADA',null,'','Envio'),'Sem assistência');
smReject(fn()=>phoneValidateTransition('ABERTA','CANCELADA',null,'',''),'Sem motivo');
smReject(fn()=>phoneValidateTransition('FINALIZADA','FINALIZADA',null,'Assistência','Replay'),'Repetição');
$d=['estoque'=>[],'ordem'=>null,'cadastro'=>null,'historico'=>1];
smAssert('HISTORICO',phoneDeviceStatus($d),'Histórico não confirma uso');
$d['estoque']=[['situacao'=>'SAIDA']];
smAssert('SAIDA',phoneDeviceStatus($d),'Saída não é confirmação de uso');
$d['cadastro']=['situacao_uso'=>'EM_USO'];
smAssert('EM_USO',phoneDeviceStatus($d),'Uso confirmado');
$d['estoque']=[['situacao'=>'ESTOQUE']];
smAssert('CONFLITO',phoneDeviceStatus($d),'Conflito com estoque');
$d['ordem']=['id'=>1];
smAssert('MANUTENCAO',phoneDeviceStatus($d),'Ordem aberta');
$post=['data_servico'=>date('Y-m-d'),'valor'=>'0','tipo_custo'=>'MANUTENCAO','observacao_financeira'=>'Garantia'];
smAssert('0.00',phoneLedgerData($post,'012345678901234','Teste','Técnico',null)['valor'],'Garantia');
$post['valor']='10,00';
smReject(fn()=>phoneLedgerData($post,'012345678901234','Teste','Técnico',null),'Custo sem NF');
$post['valor']='0';$post['observacao_financeira']='';
smReject(fn()=>phoneLedgerData($post,'012345678901234','Teste','Técnico',null),'Zero sem justificativa');
echo "OK: regras de smartphones e manutenção\n";
