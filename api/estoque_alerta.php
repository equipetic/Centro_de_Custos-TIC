<?php
include('../protect/require_login_api.php');
include('../config/config.php');
require_once(__DIR__ . '/../product/produto_funcoes.php');
garantirEstruturaProdutos($mysqli);

$total = $mysqli->query("
SELECT COUNT(*) total
FROM estoque e
JOIN produtos p ON p.id = e.id_produto
WHERE e.quantidade < COALESCE(p.estoque_minimo, " . ESTOQUE_MINIMO_PADRAO . ")
")->fetch_assoc()['total'];

echo json_encode([
"total"=>$total
]);