<?php
// Redefine a senha de um usuário para a senha padrão. Somente SUPERADMIN.
require_once(__DIR__ . '/../protect/require_superadmin.php');
include(__DIR__ . '/../config/config.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: user_menu.php');
    exit();
}

if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
    die('Requisição inválida. <a href="user_menu.php">Voltar</a>');
}

$id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    die('ID de usuário inválido. <a href="user_menu.php">Voltar</a>');
}

$novaSenha = password_hash('1q2w3e4r5t', PASSWORD_DEFAULT); // Senha padrão

// precisa_trocar_senha = 1: o usuário é levado a criar uma senha nova no próximo login
$stmt = $mysqli->prepare("UPDATE usuarios SET senha = ?, precisa_trocar_senha = 1 WHERE id = ?");
$stmt->bind_param('si', $novaSenha, $id);

if ($stmt->execute()) {
    echo "<script>alert('Senha resetada com sucesso!'); window.location.href = 'user_menu.php';</script>";
} else {
    error_log('user_reset: ' . $mysqli->error);
    echo "Erro ao resetar senha.";
}
