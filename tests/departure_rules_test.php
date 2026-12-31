<?php
require_once(__DIR__.'/../product/departure_rules.php');
function check($ok,string $msg): void {if(!$ok) throw new RuntimeException($msg);}
function expectFailure(callable $fn): void {try {$fn();} catch(DomainException $e){return;} throw new RuntimeException('Era esperada uma exceção.');}
check(departurePrice('1234.56')===123456,'Preço decimal.');
check(departurePrice('0.00')===0,'Preço zero.');
check(departureLineCents(123456,3)===370368,'Subtotal.');
expectFailure(fn()=>departurePrice('-1.00'));
expectFailure(fn()=>departureLineCents(9999999999,2));
$post=['saida_token'=>str_repeat('a',64),'transferencia_estoque'=>'0','id_empresa_origem'=>'1','id_empresa_destino'=>'2',
'id_setor'=>'1','id_cidade'=>'1','id_estado'=>'1','responsavel'=>'Recebedor','entregue_por'=>'Técnico',
'numero_ticket'=>'001234','tipo_custo'=>'MANUTENCAO','data_saida'=>'2026-12-30','observacao'=>'',
'itens_json'=>json_encode([['id_produto'=>3,'quantidade'=>2,'modo'=>'peps','snapshot'=>str_repeat('b',64)],[ 'id_produto'=>1,'quantidade'=>1,'modo'=>'manual','snapshot'=>str_repeat('c',64),'lotes'=>[7=>1],'aparelhos'=>[7=>[4]]]])];
$p=departureParse($post);
check(array_keys($p['itens'])===[1,3],'Ordem de travamento.');
check($p['destino']===null,'Destino ignorado em consumo.');
check($p['ticket']==='001234','Zeros à esquerda.');
$bad=$post;$bad['transferencia_estoque']='1';$bad['id_empresa_destino']='1';expectFailure(fn()=>departureParse($bad));
$bad=$post;$bad['data_saida']='2026-02-31';expectFailure(fn()=>departureParse($bad));
$bad=$post;$arr=json_decode($post['itens_json'],true);$arr[]=$arr[0];$bad['itens_json']=json_encode($arr);expectFailure(fn()=>departureParse($bad));
$plan=['names'=>[],'lines'=>[],'total'=>'0.00','duplicates'=>[],'states'=>[]];
$sig=departureSignature($p,$plan);$p['ticket']='2';check(!hash_equals($sig,departureSignature($p,$plan)),'Assinatura muda ao alterar ticket.');
echo "Testes de saída OK\n";
