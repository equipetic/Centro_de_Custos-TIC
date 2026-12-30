<?php
// Compara o valor digitado na entrada com as últimas compras do produto
require_once(__DIR__ . '/../../protect/require_login_api.php');
require(__DIR__ . '/../../config/config.php');
require_once(__DIR__ . '/../produto_funcoes.php');

$valor = lerMoeda($_GET['valor'] ?? '');
header('Content-Type: application/json');
echo json_encode(['valor' => $valor] + conferirValorCompra($mysqli, (int) ($_GET['id_produto'] ?? 0), $valor));
