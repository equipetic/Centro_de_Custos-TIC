<?php
// Produtos parecidos com o que está sendo digitado no cadastro
require_once(__DIR__ . '/../../protect/require_login_api.php');
require(__DIR__ . '/../../config/config.php');
require_once(__DIR__ . '/../produto_funcoes.php');
garantirEstruturaProdutos($mysqli);

header('Content-Type: application/json');
echo json_encode(array_map(
    fn($p) => ['id' => $p['id'], 'rotulo' => $p['rotulo']],
    produtosParecidos(
        $mysqli,
        (string) ($_GET['nome'] ?? ''),
        (string) ($_GET['marca'] ?? ''),
        (string) ($_GET['modelo'] ?? ''),
        (int) ($_GET['id'] ?? 0)
    )
));
