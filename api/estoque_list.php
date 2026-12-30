<?php

header('Content-Type: application/json');

include('../protect/require_login_api.php');
include('../config/config.php');
require_once(__DIR__ . '/../product/produto_funcoes.php');
garantirEstruturaProdutos($mysqli);

$sql = "
SELECT 
e.id_estoque,
emp.nome empresa,
p.nome, p.marca, p.modelo,
COALESCE(p.estoque_minimo, " . ESTOQUE_MINIMO_PADRAO . ") minimo,
e.quantidade
FROM estoque e
JOIN empresas emp ON emp.id = e.id_empresa
JOIN produtos p ON p.id = e.id_produto
";

$result = $mysqli->query($sql);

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