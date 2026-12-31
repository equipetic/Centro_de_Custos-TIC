<?php
// Cabeçalho compartilhado das telas que não possuíam barra superior.
$ticTopNome = trim((string) ($_SESSION['usuario_nome'] ?? 'Usuário'));
$ticTopInicial = function_exists('mb_substr') ? mb_strtoupper(mb_substr($ticTopNome, 0, 1, 'UTF-8'), 'UTF-8') : strtoupper(substr($ticTopNome, 0, 1));
$ticTopH = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<header class="topbar">
    <nav class="topbar-breadcrumb" aria-label="Localização">
        <a href="/centro_de_custos/dashboard/painel.php">Centro de Custos TIC</a>
        <span aria-hidden="true">/</span>
        <span class="current"><?= $ticTopH($ticTopbarTitle ?? '') ?></span>
    </nav>
    <div class="topbar-right">
        <span class="topbar-username"><?= $ticTopH($ticTopNome) ?></span>
        <div class="topbar-avatar" aria-hidden="true"><?= $ticTopH($ticTopInicial) ?></div>
    </div>
</header>
