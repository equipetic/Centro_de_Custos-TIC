<?php
require_once __DIR__.'/../product/entry_rules.php';
function entryAssert($expected,$actual,string $label): void {
    if ($expected!==$actual) throw new RuntimeException($label.': '.var_export($actual,true));
}
entryAssert(189895,entryCents('1.898,95'),'Moeda BR');
entryAssert(189895,entryCents('1898.95'),'Decimal');
entryAssert(189800,entryCents('1.898'),'Milhares');
entryAssert(0,entryCents('',true),'Frete vazio');
entryAssert(9999999999,entryCents('99999999,99'),'Limite DECIMAL');
foreach (['-12,00','1e5','1,234','1.234,567','abc','100000000,00',[],null] as $v) {
    $fail=false;try {entryCents($v);}catch(DomainException $e){$fail=true;}
    entryAssert(true,$fail,'Valor rejeitado');
}
entryAssert([33,67],entryRatear(100,[100,200]),'Proporção');
entryAssert([1,0,0],entryRatear(1,[1,1,1]),'Desempate estável');
entryAssert([0,0],entryRatear(0,[10,100]),'Frete zero');
entryAssert([33,33,34],entryRatear(100,[100,100,101]),'Maior resto');
[$q,$r]=entryMulDiv(4999999999,2999999999,5000000000);
entryAssert(2999999998,$q,'Sem overflow');
entryAssert(2000000001,$r,'Resto sem overflow');
$base='35'.'2612'.'12345678000123'.'55'.'001'.'000000123'.'1'.'12345678';
$sum=0;$w=2;for($i=strlen($base)-1;$i>=0;$i--){$sum+=(int)$base[$i]*$w;$w=$w===9?2:$w+1;}
$dv=11-$sum%11;if($dv>=10)$dv=0;$key=$base.$dv;
entryAssert(true,entryNfeValid($key),'Chave válida de teste');
entryAssert(false,entryNfeValid($base.(($dv+1)%10)),'DV incorreto');
$payload=['id_empresa'=>'1','id_fornecedor'=>'2','data_entrada'=>'2026-12-31','entrada_token'=>str_repeat('a',64),'frete'=>'0,01','chave_nfe'=>$key,
    'itens'=>[['id_produto'=>'3','quantidade'=>'1','valor_unitario'=>'1,00','series'=>''],['id_produto'=>'4','quantidade'=>'2','valor_unitario'=>'1,00','series'=>'']]];
$p=entryPayload($payload);
entryAssert('123',$p['numero_nf'],'Número extraído');
entryAssert('1',$p['serie_nf'],'Série extraída');
entryAssert(301,$p['total'],'Total recalculado');
entryAssert(0,$p['linhas'][0]['frete'],'Rateio linha 1');
entryAssert(1,$p['linhas'][1]['frete'],'Rateio linha 2');
$payload['itens'][0]['series']='ABC123';$payload['itens'][1]['series']='abc123';
$fail=false;try{entryPayload($payload);}catch(DomainException $e){$fail=true;}
entryAssert(true,$fail,'Série duplicada entre linhas');
echo "OK: valores, frete e identificação da entrada\n";
