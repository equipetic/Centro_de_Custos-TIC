<?php
// Fragmentos compartilhados pelas telas do catálogo. Requer catalog_rules.php.
function catalogHead(string $titulo): void { ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($titulo) ?> — Centro de Custos TIC</title>
<link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="/centro_de_custos/assets/catalogo.css">
</head><body>
<div class="mobile-bar"><button type="button" class="hamburger" onclick="toggleSidebar()" aria-label="Abrir menu"><i class="fas fa-bars"></i></button><span class="mobile-bar-title">Centro de Custos TIC</span><span></span></div>
<div class="overlay" id="overlay" onclick="toggleSidebar()"></div>
<?php include __DIR__ . '/../sidebar.php'; ?>
<main class="main"><?php $ticTopbarTitle = $titulo; include __DIR__ . '/../topbar.php'; ?>
<div class="content cat-content">
<?php }
function catalogFoot(): void { ?></div></main></body></html><?php }
function catalogHeading(string $titulo, string $sub, string $icone = 'fa-box'): void { ?>
<div class="tic-heading"><span class="tic-heading-icon"><i class="fas <?= h($icone) ?>" aria-hidden="true"></i></span><div><h1 class="page-title"><?= h($titulo) ?></h1><p class="page-subtitle"><?= h($sub) ?></p></div></div>
<?php }
function catalogMigrationNotice(): void { ?>
<div class="alert alert-warning" role="status">Os dados adicionais do catálogo estão indisponíveis. Execute <code>migrations/2026_12_31_catalogo_produtos.sql</code> caso o usuário do banco não possa criar tabelas.</div>
<?php }
function catalogDate($v): string { if (!$v || substr((string)$v,0,10)==='0000-00-00') return '—'; $t=strtotime((string)$v); return $t===false?'—':date('d/m/Y',$t); }
function catalogMoney($v): string { return $v === null ? '—' : 'R$ '.number_format((float)$v,2,',','.'); }
function catalogNum($v): string { return number_format((int)$v,0,',','.'); }
