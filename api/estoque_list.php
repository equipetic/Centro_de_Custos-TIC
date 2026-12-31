<?php

header('Content-Type: application/json');

include('../protect/require_login_api.php');
include('../config/config.php');
require_once(__DIR__ . '/../product/stock_minimum_rules.php');
garantirEstruturaProdutos($mysqli);

try {
$joinMinimos = ticJoinMinimos($mysqli, 'e');
$sql = "
SELECT 
e.id_estoque,
emp.nome empresa,
p.nome, p.marca, p.modelo,
" . ticSqlMinimo() . " minimo,
e.quantidade
FROM estoque e
JOIN empresas emp ON emp.id = e.id_empresa
JOIN produtos p ON p.id = e.id_produto
$joinMinimos
";

$result = $mysqli->query($sql);
if (!$result) throw new RuntimeException('Consulta indisponível.');
} catch (Throwable $e) {
    error_log('API estoque lista: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Estoque indisponível']);
    exit;
}

$data = [];

while($row = $result->fetch_assoc()){

$status = $row['quantidade'] < $row['minimo']
? "<span class='badge bg-danger'>Baixo</span>"
: "<span class='badge bg-success'>OK</span>";

$row['status'] = $status;
// A tabela exibe estes campos como HTML
$row['empresa'] = h($row['empresa']);
$row['produto'] = h(rotuloProduto($row));
unset($row['nome'], $row['marca'], $row['modelo'], $row['minimo']);

$data[] = $row;

}

echo json_encode([
"data"=>$data
]);