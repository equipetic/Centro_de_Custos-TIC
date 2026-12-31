<?php
require_once __DIR__ . '/../product/catalog_rules.php';
function catalogAssert($expected,$actual,string $label): void {
    if ($expected!==$actual) throw new RuntimeException($label.' — resultado inesperado');
}
catalogAssert('TIC-000001',catalogCode(1),'Código inicial');
catalogAssert('TIC-1234567',catalogCode(1234567),'ID grande sem truncar');
catalogAssert(catalogKey(['nome'=>'  BATERÍA  Dell ','marca'=>'DELL','modelo'=>null]),catalogKey(['nome'=>'Bateria Dell','marca'=>'Dell','modelo'=>'']),'Normalização de campos');
if (catalogKey(['nome'=>'Bateria','marca'=>'Dell','modelo'=>'A-10'])===catalogKey(['nome'=>'Bateria','marca'=>'Dell','modelo'=>'A10'])) throw new RuntimeException('Modelos distintos precisam continuar distintos');
catalogAssert(null,catalogBarcode(' '),'Código de barras opcional');
catalogAssert('0001234567890',catalogBarcode('0001234567890'),'Zeros à esquerda preservados');
catalogAssert('Ab-123',catalogBarcode('Ab-123'),'Maiúsculas/minúsculas preservadas');
foreach (['*ABC','a b',str_repeat('a',65),[],null] as $invalid) {
    $failed=false;try {catalogBarcode($invalid);} catch (DomainException $e) {$failed=true;}
    catalogAssert(true,$failed,'Código inválido');
}
catalogAssert("'=1+1",catalogCsv('=1+1'),'CSV seguro');
catalogAssert('TIC-000012',catalogCsv('TIC-000012'),'Código CSV');
echo "OK: regras do catálogo\n";
