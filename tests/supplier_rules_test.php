<?php
require_once __DIR__.'/../settings/supplier_rules.php';
function supplierAssert($expected,$actual,string $label): void {
    if($expected!==$actual)throw new RuntimeException($label.': '.var_export($actual,true));
}
function supplierReject(callable $f,string $label): void {
    try{$f();}catch(DomainException $e){return;}
    throw new RuntimeException('Deveria rejeitar: '.$label);
}
supplierAssert('04252011000110',supplierCnpj('04.252.011/0001-10'),'CNPJ numérico');
supplierAssert('12ABC34501DE35',supplierCnpj('12.abc.345/01de-35'),'CNPJ alfanumérico');
supplierAssert(null,supplierCnpj(''),'CNPJ opcional');
supplierAssert('12.ABC.345/01DE-35',supplierCnpjDisplay('12ABC34501DE35'),'Formatação alfanumérica');
foreach(['00000000000000','11111111111111','04.252.011/0001-11','12ABC34501DE36','12ABC34501DEAB','<1234567890123',[]] as $v)supplierReject(fn()=>supplierCnpj($v),'CNPJ inválido');
$d=supplierPayload(['nome'=>'  Fornecedor   Teste ','email'=>'teste@example.com','uf'=>'pe']);
supplierAssert('Fornecedor Teste',$d['nome'],'Nome normalizado');
supplierAssert('PE',$d['uf'],'UF normalizada');
supplierAssert(null,$d['cnpj'],'CNPJ não obrigatório');
supplierReject(fn()=>supplierPayload(['nome'=>'  ']),'Nome obrigatório');
supplierReject(fn()=>supplierPayload(['nome'=>'Teste','email'=>'invalido']),'Email inválido');
supplierReject(fn()=>supplierPayload(['nome'=>'Teste','uf'=>'ZZ']),'UF inválida');
supplierAssert(supplierNameKey('José  LTDA'),supplierNameKey('jose ltda'),'Duplicidade de nome');
$f=supplierFilter(['data_inicio'=>'2026-01-01','data_fim'=>'2026-12-31','empresa'=>'3','busca'=>'%_','situacao'=>'inativo']);
$q=supplierPurchaseSpec($f,7,9);
supplierAssert('ssiii',$q['types'],'Tipos de filtros');
supplierAssert(['2026-01-01','2026-12-31',3,7,9],$q['params'],'Parâmetros de filtros');
supplierAssert(true,strpos($q['where'],'NOT REGEXP')!==false,'Exclui transferências');
$dir=supplierDirectorySpec(true,$f);
supplierAssert(true,in_array('%!%!_%',$dir['params'],true),'Busca literal');
supplierReject(fn()=>supplierFilter(['data_inicio'=>'2026-12-31','data_fim'=>'2026-01-01']),'Data invertida');
$row=$d+['ativo'=>1];$hash=supplierHash($row);supplierCheckSnapshot($row,$hash);
$row['ativo']=0;supplierReject(fn()=>supplierCheckSnapshot($row,$hash),'Alteração concorrente');
echo "OK: CNPJ, cadastro, filtros, pesquisa literal e proteção de versão\n";

// Localidades condicionadas ao estado; o legado não é sobrescrito sem ação do usuário.
supplierAssert(185,count(supplierCities()['PE']),'Localidades PE');
supplierAssert(102,count(supplierCities()['AL']),'Municípios AL');
supplierAssert('Recife',supplierCanonicalCity('PE','RECIFE'),'Pré-seleção de cidade');
supplierAssert('Maceió',supplierCanonicalCity('AL','Maceio'),'Nome canônico');
supplierAssert(null,supplierCanonicalCity('AL','Recife'),'Estado incorreto');
$loc=['uf'=>'PE','cidade'=>'RECIFE'];supplierValidateLocation($loc,null);supplierAssert('Recife',$loc['cidade'],'Normalização no servidor');
supplierReject(function(){$d=['uf'=>'AL','cidade'=>'Recife'];supplierValidateLocation($d,null);},'Cidade incompatível');
supplierReject(function(){$d=['uf'=>'SP','cidade'=>'São Paulo'];supplierValidateLocation($d,null);},'Novo estado fora do escopo');
$old=['uf'=>'SP','cidade'=>'São Paulo'];$loc=$old;supplierValidateLocation($loc,$old);supplierAssert($old,$loc,'Legado preservado');
