<?php
require_once(__DIR__ . '/../../protect/require_login_api.php');
require(__DIR__ . '/../../config/config.php');
require_once(__DIR__ . '/../produto_funcoes.php');
garantirEstruturaProdutos($mysqli);

$like = '%' . ($_GET['search'] ?? '') . '%';
$stmt = $mysqli->prepare("SELECT id, nome, marca, modelo, controla_serie FROM produtos
                          WHERE ativo = 1 AND (nome LIKE ? OR marca LIKE ? OR modelo LIKE ?)
                          ORDER BY nome LIMIT 20");
$stmt->bind_param('sss', $like, $like, $like);
$stmt->execute();
echo json_encode(array_map(
    fn($p) => ['id' => $p['id'], 'nome' => rotuloProduto($p), 'controla_serie' => (int) $p['controla_serie']],
    $stmt->get_result()->fetch_all(MYSQLI_ASSOC)
));
