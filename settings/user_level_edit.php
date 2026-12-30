<?php
session_start();
include(__DIR__ . '/../config/config.php');
include(__DIR__ . '/../protect/require_superadmin.php');

$nome_usuario = $_SESSION['usuario_nome'] ?? 'Usuário';
$partes   = explode(' ', trim($nome_usuario));
$iniciais = strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));
$primeiro_nome = $partes[0];

$niveis_labels = ['ADMIN' => 'Admin', 'USUARIO' => 'Usuário', 'SUPERADMIN' => 'Superadmin'];
$niveis_validos = array_keys($niveis_labels);

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    header("Location: user_menu.php");
    exit();
}

$erro = '';

$stmt = $mysqli->prepare("SELECT id, nome, email, nivel_acesso FROM usuarios WHERE id = ?");
$stmt->bind_param('i', $id);
$stmt->execute();
$usuario = $stmt->get_result()->fetch_assoc();

if (!$usuario) {
    header("Location: user_menu.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $novo_nivel = trim($_POST['nivel_acesso'] ?? '');

    if (!in_array($novo_nivel, $niveis_validos, true)) {
        $erro = 'Selecione um nível de acesso válido.';
    } else {
        $stmt_up = $mysqli->prepare("UPDATE usuarios SET nivel_acesso = ? WHERE id = ?");
        $stmt_up->bind_param('si', $novo_nivel, $id);
        if ($stmt_up->execute()) {
            $_SESSION['mensagem'] = 'Nível de acesso atualizado com sucesso!';
            header("Location: user_menu.php");
            exit();
        } else {
            $erro = 'Erro ao atualizar o nível de acesso: ' . $mysqli->error;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Alterar Nível de Acesso</title>
    <link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body>
    <?php include(__DIR__ . '/../sidebar.php'); ?>

    <div class="main">
        <header class="topbar">
            <nav class="topbar-breadcrumb">
                <a href="/centro_de_custos/dashboard/painel.php">Início</a>
                <span>/</span>
                <a href="/centro_de_custos/settings/user_menu.php">Usuários</a>
                <span>/</span>
                <span class="current">Nível de Acesso</span>
            </nav>
            <div class="topbar-right">
                <span class="topbar-username"><?= htmlspecialchars($primeiro_nome, ENT_QUOTES, 'UTF-8') ?></span>
                <div class="topbar-avatar"><?= htmlspecialchars($iniciais, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </header>

        <div class="content">
            <div class="page-header">
                <div>
                    <span class="page-eyebrow">Configurações</span>
                    <h1 class="page-title"><strong>Alterar</strong> Nível de Acesso</h1>
                </div>
                <a href="user_menu.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Voltar
                </a>
            </div>

            <?php if ($erro): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i>
                    <?= htmlspecialchars($erro, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if ((int)$usuario['id'] === (int)($_SESSION['id'] ?? 0) && $usuario['nivel_acesso'] === 'SUPERADMIN'): ?>
                <div class="alert alert-warning">
                    <i class="fas fa-exclamation-triangle"></i>
                    Você está alterando o próprio nível de acesso. Se remover o nível Superadmin de si mesmo, poderá perder o acesso a esta função.
                </div>
            <?php endif; ?>

            <div class="card" style="max-width:560px;margin:0 auto;">
                <div class="card-header">
                    <span class="card-header-title"><i class="fas fa-user-shield"></i> Nível de Acesso do Usuário</span>
                </div>
                <div class="card-body">
                    <div class="form-group">
                        <label class="form-label">Usuário</label>
                        <div style="padding:10px 14px;background:var(--paper-2);border:1px solid var(--border);border-radius:var(--radius-sm);color:var(--ink-3);font-size:13.5px;">
                            <?= htmlspecialchars($usuario['nome'], ENT_QUOTES, 'UTF-8') ?> &mdash; <?= htmlspecialchars($usuario['email'], ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    </div>
                    <form method="POST" action="">
                        <div class="form-group">
                            <label class="form-label">Nível de Acesso <span class="form-required">*</span></label>
                            <select class="form-control" name="nivel_acesso" required>
                                <?php foreach ($niveis_labels as $valor => $label): ?>
                                    <option value="<?= $valor ?>" <?= $valor === $usuario['nivel_acesso'] ? 'selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                            <span class="form-hint">Somente usuários Superadmin podem alterar a saída de produtos e o nível de acesso de outros usuários.</span>
                        </div>
                        <div class="form-footer">
                            <a href="user_menu.php" class="btn btn-secondary">Cancelar</a>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-check"></i> Salvar
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
