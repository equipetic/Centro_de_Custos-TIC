<?php
include('../protect/require_login_api.php');
include('../config/config.php');
require_once(__DIR__ . '/../product/stock_minimum_rules.php');
garantirEstruturaProdutos($mysqli);

try {
    $joinMinimos = ticJoinMinimos($mysqli, 'x');
    $total = $mysqli->query("
    SELECT COUNT(*) total FROM (
        SELECT id_empresa, id_produto, SUM(COALESCE(quantidade, 0)) AS quantidade
        FROM estoque GROUP BY id_empresa, id_produto
    ) x JOIN produtos p ON p.id = x.id_produto
    JOIN empresas emp ON emp.id = x.id_empresa
    $joinMinimos
    WHERE p.ativo = 1 AND emp.ativo = 1 AND x.quantidade < " . ticSqlMinimo() . "
    ")->fetch_assoc()['total'];
} catch (Throwable $e) {
    error_log('API estoque alerta: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Alertas indisponíveis']);
    exit;
}

echo json_encode([
"total"=>$total
]);