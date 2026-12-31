<?php
require_once(__DIR__.'/../protect/protect.php');
// Não exclui serviços financeiros por GET. Preserva histórico e custos.
$_SESSION['error']='Exclusão de serviços desabilitada para preservar o histórico. Corrija o registro com justificativa ou cancele uma ordem aberta.';
header('Location: maintenance_menu.php?view=servicos');exit;
