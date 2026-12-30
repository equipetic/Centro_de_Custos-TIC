<?php
// Garante que existe uma sessão de login válida e que o usuário logado
// é do nível SUPERADMIN. Inclua este arquivo no topo de qualquer página
// que só pode ser acessada por Superadmin.
if (!isset($_SESSION)) {
    session_start();
}

if (!isset($_SESSION['id'])) {
    die("Login not authorized. <p><a href=\"/centro_de_custos/index.php\">Entrar</a></p>");
}

if (($_SESSION['nivel_acesso'] ?? '') !== 'SUPERADMIN') {
    die("Acesso restrito a usuários Superadmin. <p><a href=\"/centro_de_custos/dashboard/painel.php\">Voltar ao início</a></p>");
}
