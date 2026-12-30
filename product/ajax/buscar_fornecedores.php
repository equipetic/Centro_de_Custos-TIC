<?php
require_once(__DIR__ . '/../../protect/require_login_api.php');
require(__DIR__ . '/../../config/config.php');
$search = $_GET['search'] ?? '';
$stmt = $mysqli->prepare("SELECT id, nome FROM fornecedores WHERE ativo=1 AND nome LIKE ? ORDER BY nome LIMIT 20");
$like = "%$search%";
$stmt->bind_param('s', $like);
$stmt->execute();
echo json_encode($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
