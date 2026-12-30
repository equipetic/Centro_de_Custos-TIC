<?php
// Executar no terminal: php tests/stock_lot_rules_test.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once(__DIR__ . '/../product/stock_lot_rules.php');

function checkTest(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('FALHOU: ' . $message);
    echo 'OK: ' . $message . PHP_EOL;
}
function rejectTest(callable $test, string $message): void {
    try { $test(); }
    catch (DomainException $e) { echo 'OK: ' . $message . PHP_EOL; return; }
    throw new RuntimeException('FALHOU (deveria rejeitar): ' . $message);
}
function loteTest(int $qtd, ?string $preco, array $serie = []): array {
    return ['quantidade' => $qtd, 'valor_unitario' => $preco, 'aparelhos' => $serie];
}

$lotes = [11 => loteTest(3, '10.00'), 12 => loteTest(4, '12.00'), 15 => loteTest(2, '13.00')];
$estoque = [['id_estoque' => 1, 'quantidade' => 9]];
checkTest(ticAlocarPeps($lotes, 6) === [11 => 3, 12 => 3], 'PEPS utiliza lotes mais antigos e divide a quantidade.');
checkTest(ticAlocarPeps($lotes, 9) === [11 => 3, 12 => 4, 15 => 2], 'PEPS utiliza o saldo inteiro quando solicitado.');
rejectTest(fn() => ticAlocarPeps($lotes, 10), 'PEPS rejeita saldo insuficiente.');
rejectTest(fn() => ticQuantidade('1.5', 1), 'Quantidade fracionada rejeitada.');
rejectTest(fn() => ticQuantidade('-1'), 'Quantidade negativa rejeitada.');
rejectTest(fn() => ticConferirPar($lotes, [['id_estoque' => 1, 'quantidade' => 1]]), 'Divergência impede movimentação.');
rejectTest(fn() => ticConferirPar($lotes, array_merge($estoque, $estoque)), 'Duplicidade impede movimentação.');
rejectTest(fn() => ticAlocarPeps([3 => loteTest(2, null)], 1), 'Lote sem preço impede a saída.');
ticConferirPar($lotes, $estoque);
ticConferirPar([], [], true);
checkTest(true, 'Origem consistente e destino vazio válidos.');
checkTest(ticSelecaoManual($lotes, [11 => '0', 12 => '2', 15 => '1'], [], 3) === [12 => 2, 15 => 1], 'Seleção manual preservada.');
rejectTest(fn() => ticSelecaoManual($lotes, [11 => '1'], [], 2), 'Total manual deve conferir.');
$aparelhos = [18 => loteTest(2, '100.00', [8 => 'SERIE008', 9 => 'SERIE009'])];
checkTest(ticExigeManual($aparelhos, false) && ticExigeManual([], true), 'Produtos serializados exigem seleção manual.');
rejectTest(fn() => ticSelecaoManual($aparelhos, [18 => 1], [], 1), 'Não permite retirar aparelho identificado sem marcar série.');
rejectTest(fn() => ticSelecaoManual($aparelhos, [18 => 1], [18 => [99]], 1), 'Rejeita série de outro lote.');
checkTest(ticSelecaoManual($aparelhos, [18 => 1], [18 => [8]], 1) === [18 => 1], 'Aceita identificação válida de aparelho.');
checkTest(ticPlanoConciliacao($lotes, $estoque, false, [11 => '1', 12 => '2', 15 => '0'], 3) === [11 => 1, 12 => 2, 15 => 0], 'Conciliação respeita contagem declarada.');
rejectTest(fn() => ticPlanoConciliacao($lotes, $estoque, false, [11 => 1, 12 => 2, 15 => 0], 4), 'Conciliação rejeita soma diferente da contagem física.');
rejectTest(fn() => ticPlanoConciliacao($lotes, [], false, [11 => 1, 12 => 2, 15 => 0], 3), 'Conciliação exige registro único de estoque.');
rejectTest(fn() => ticPlanoConciliacao($aparelhos, $estoque, true, [18 => 1], 1), 'Conciliação não pode excluir série pelo ajuste de quantidade.');
rejectTest(fn() => ticPlanoConciliacao($aparelhos, $estoque, true, [18 => 3], 3), 'Conciliação não pode aumentar série sem cadastro.');
$modificado = $lotes; $modificado[11]['valor_unitario'] = '50.00';
checkTest(ticSnapshot($lotes, $estoque, false) !== ticSnapshot($modificado, $estoque, false), 'Mudança de preço invalida a prévia.');

// Casos de proteção antes e depois de entradas e saídas, inclusive registros legados.
ticConferirPar([4 => loteTest(0, '5.00')], [], true);
checkTest(true, 'Primeira entrada permitida quando só existem lotes históricos zerados.');
rejectTest(fn() => ticConferirPar([4 => loteTest(1, '5.00')], [], true), 'Entrada bloqueada quando há lote com saldo mas falta o estoque.');
rejectTest(fn() => ticConferirPar([4 => loteTest(-1, '5.00'), 5 => loteTest(3, '5.00')], [['id_estoque' => 1, 'quantidade' => 2]]), 'Lote negativo bloqueia movimentação mesmo se o total bater.');
rejectTest(fn() => ticConferirPar([4 => loteTest(0, '5.00', [1 => 'SERIE0001'])], [['id_estoque' => 1, 'quantidade' => 0]], true), 'Lote com aparelho sem saldo bloqueia movimentação.');
ticConferirPar([4 => loteTest(3, '5.00'), 5 => loteTest(2, '6.00')], [['id_estoque' => 1, 'quantidade' => 5]]);
checkTest(true, 'Entrada consistente mantém saldo igual à soma de seus lotes.');
rejectTest(fn() => ticConferirPar([4 => loteTest(3, '5.00'), 5 => loteTest(2, '6.00')], [['id_estoque' => 1, 'quantidade' => 4]]), 'Conferência final detecta escrita parcial do saldo.');
echo 'Todos os testes concluídos.' . PHP_EOL;
