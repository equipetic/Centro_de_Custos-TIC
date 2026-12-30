<?php
// Identificação das transferências entre empresas, usada nos relatórios.
//
// Ao transferir, product_departure_handler.php grava uma saída e cria no destino um
// lote com a observação "Transferência - saída #<id_saida>". O custo dessa saída não
// entra nos totais: ele conta quando o produto sair do estoque da empresa de destino.
//
// Transferências antigas não têm lote no destino. O custo delas continua contando na
// própria saída, pois não haverá outra depois.

// Condição SQL: a saída "s" é uma transferência que gerou estoque no destino
const SQL_SAIDA_TRANSFERENCIA = "EXISTS (
    SELECT 1 FROM entrada_produto lt
    WHERE lt.id_empresa = s.id_empresa
      AND lt.id_produto = s.id_produto
      AND lt.observacao = CONCAT('Transferência - saída #', s.id_saida))";

// A entrada (lote) foi criada por uma transferência, e não por uma compra
function entradaEhTransferencia(?string $observacao): bool {
    return preg_match('/^Transferência - saída #\d+$/u', (string) $observacao) === 1;
}
