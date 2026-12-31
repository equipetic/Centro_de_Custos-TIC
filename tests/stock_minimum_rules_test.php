<?php
require_once __DIR__ . '/../product/stock_minimum_rules.php';
function check($expected, $actual, string $label): void {
    if ($expected !== $actual) throw new RuntimeException($label . ': resultado inesperado');
}
check(3, ticMinimoEfetivo(null, null), 'Fallback do sistema');
check(8, ticMinimoEfetivo(null, 8), 'Fallback do produto');
check(5, ticMinimoEfetivo(5, 8), 'Personalizado');
check(0, ticMinimoEfetivo(0, 8), 'Zero personalizado');
check(0, ticMinimoEfetivo(null, -2), 'Mínimo global negativo legado');
check(0, ticMinimoInformado('0'), 'Zero válido');
check(1000000, ticMinimoInformado('1000000'), 'Limite válido');
foreach (['-1', '1.5', '1000001', '', '1e2', [], null] as $invalid) {
    $rejected = false;
    try { ticMinimoInformado($invalid); } catch (DomainException $e) { $rejected = true; }
    check(true, $rejected, 'Entrada inválida');
}
check(null, ticDiasParados(null), 'Data ausente');
check(null, ticDiasParados(-1), 'Data futura');
check(0, ticDiasParados('0'), 'Movimentação de hoje');
check(90, ticDiasParados('90'), 'Limite de 90 dias');
echo "OK: mínimos e dias sem movimento\n";
