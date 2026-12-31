<?php
// Teste de navegação sem banco de dados: php tests/sidebar_navigation_test.php
function navTest(string $route,array $query,string $role,string $active,?string $opened): void {
    $_SESSION=['usuario_nome'=>'Teste','nivel_acesso'=>$role];
    $_SERVER['SCRIPT_NAME']='/centro_de_custos/'.$route;
    $_GET=$query;
    ob_start();
    include __DIR__.'/../sidebar.php';
    $html=ob_get_clean();
    if(substr_count($html,'aria-current="page"')!==1)throw new RuntimeException('Seleção não exclusiva: '.$route);
    if(!preg_match('~<a href="([^"]+)" class="active" aria-current="page"~',$html,$m)||html_entity_decode($m[1])!=='/centro_de_custos/'.$active)throw new RuntimeException('Seleção incorreta: '.$route);
    if(substr_count($html,'class="dropdown-container is-open"')!==($opened===null?0:1))throw new RuntimeException('Grupo aberto incorreto: '.$route);
    if($opened!==null&&strpos($html,'id="'.$opened.'" class="dropdown-container is-open"')===false)throw new RuntimeException('Grupo esperado: '.$opened);
    if((strpos($html,'Conciliação de estoque')!==false)!==in_array($role,['ADMIN','SUPERADMIN'],true))throw new RuntimeException('Visibilidade de conciliação');
    if((strpos($html,'Usuários e permissões')!==false)!==($role==='SUPERADMIN'))throw new RuntimeException('Visibilidade de usuários');
    if(substr_count($html,'>Aparelhos / IMEI<')!==1)throw new RuntimeException('Atalho duplicado');
}
navTest('dashboard/painel.php',[],'ADMIN','dashboard/painel.php',null);
navTest('product/product_stock.php',[],'ADMIN','product/product_stock.php','tic-menu-estoque');
navTest('product/product_stock_details.php',['origem'=>'conciliacao'],'ADMIN','product/product_stock.php?view=conciliacao','tic-menu-estoque');
navTest('product/product_stock.php',['view'=>'conciliacao'],'USUARIO','product/product_stock.php','tic-menu-estoque');
navTest('product/product_devices.php',[],'USUARIO','product/product_devices.php','tic-menu-estoque');
navTest('product/product_categories.php',[],'ADMIN','product/product_menu.php','tic-menu-cadastros');
navTest('product/product_departure_receipt.php',[],'ADMIN','product/product_rel_departure.php','tic-menu-relatorios');
navTest('smartphone_maintenance/maintenance_menu.php',['view'=>'ordens','data_inicio'=>'2026-12-01'],'ADMIN','smartphone_maintenance/maintenance_menu.php?view=ordens','tic-menu-manutencao');
navTest('smartphone_maintenance/maintenance_menu.php',['data_inicio'=>'2026-12-01'],'ADMIN','smartphone_maintenance/maintenance_menu.php?view=servicos','tic-menu-relatorios');
navTest('smartphone_maintenance/maintenance_menu.php',['view'=>'servicos'],'ADMIN','smartphone_maintenance/maintenance_menu.php?view=servicos','tic-menu-relatorios');
navTest('smartphone_maintenance/maintenance_entry.php',['id'=>'12'],'ADMIN','smartphone_maintenance/maintenance_menu.php?view=servicos','tic-menu-relatorios');
navTest('smartphone_maintenance/maintenance_entry.php',[],'ADMIN','smartphone_maintenance/maintenance_entry.php','tic-menu-manutencao');
navTest('smartphone_maintenance/smartphone_device.php',[],'ADMIN','smartphone_maintenance/smartphone_inventory.php','tic-menu-manutencao');
navTest('settings/city_edit.php',[],'USUARIO','settings/city_menu.php','tic-menu-cadastros');
navTest('settings/user_level_edit.php',[],'SUPERADMIN','settings/user_menu.php','tic-menu-configuracoes');
echo "OK: navegação, contexto e visibilidade dos perfis\n";
