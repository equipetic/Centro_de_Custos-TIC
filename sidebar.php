<?php
$nome     ??= $_SESSION['usuario_nome'] ?? 'Usuário';
$partes     = explode(' ', trim($nome));
$iniciais ??= strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));

// Marca uma única opção pela rota e pelo contexto, sem alterar autorizações.
$ticRota = basename($_SERVER['SCRIPT_NAME'] ?? '');
$ticNivelAcesso = $_SESSION['nivel_acesso'] ?? '';
$ticPodeConciliar = in_array($ticNivelAcesso, ['ADMIN', 'SUPERADMIN'], true);
$ticAtivo = $ticRota;
if (in_array($ticRota, ['product_create.php', 'product_edit.php', 'product_form.php', 'product_details.php', 'product_delete.php', 'product_categories.php'], true)) $ticAtivo = 'product_menu.php';
if (in_array($ticRota, ['product_stock_edit.php', 'product_stock_history.php', 'product_stock_details.php'], true)) $ticAtivo = 'product_stock.php';
if ($ticPodeConciliar && (($ticRota === 'product_stock.php' && ($_GET['view'] ?? '') === 'conciliacao') ||
    ($ticRota === 'product_stock_details.php' && ($_GET['origem'] ?? '') === 'conciliacao'))) $ticAtivo = 'conciliacao';
if ($ticRota === 'product_entry_receipt.php') $ticAtivo = 'product_entry.php';
if (in_array($ticRota, ['product_departure_edit.php', 'product_departure_receipt.php'], true)) $ticAtivo = 'product_rel_departure.php';
if ($ticRota === 'maintenance_details.php') $ticAtivo = 'maintenance_menu.php';
if ($ticRota === 'smartphone_device.php') $ticAtivo = 'smartphone_inventory.php';
if (in_array($ticRota, ['supplier_details.php','supplier_prices.php','supplier_form.php'], true)) $ticAtivo = 'supplier_menu.php';
// Serviços realizados é uma visão de relatório da mesma página de manutenções.
// O dashboard antigo também envia datas sem indicar view.
if ($ticRota === 'maintenance_menu.php') {
    $ticQuery = static function (string $key): string {
        $value = $_GET[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    };
    $ticView = $ticQuery('view');
    if ($ticView === 'servicos' || ($ticView === '' && ($ticQuery('data_inicio') !== '' || $ticQuery('data_fim') !== '' || $ticQuery('competencia') !== '' || $ticQuery('tipo_custo') !== ''))) {
        $ticAtivo = 'maintenance_report';
    }
}
// Editar um serviço realizado pertence ao relatório, não à abertura de ordem.
if ($ticRota === 'maintenance_entry.php' && isset($_GET['id']) && is_scalar($_GET['id']) && (int)$_GET['id'] > 0) $ticAtivo = 'maintenance_report';
if (preg_match('/^(enterprise|state|city|sector|supplier|user)_(create|edit|delete|level_edit|reset)\.php$/D', $ticRota, $ticMatch)) $ticAtivo = $ticMatch[1] . '_menu.php';
$ticEscape = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$ticLink = static function (array $item) use ($ticAtivo, $ticEscape): void {
    [$chave, $url, $rotulo, $icone] = $item;
    $ativo = $chave === $ticAtivo;
    ?>
    <a href="<?= $ticEscape('/centro_de_custos/' . $url) ?>"<?= $ativo ? ' class="active" aria-current="page"' : '' ?>>
      <i class="fas <?= $ticEscape($icone) ?>" aria-hidden="true"></i><span><?= $ticEscape($rotulo) ?></span>
    </a>
    <?php
};
$ticGrupo = static function (string $id, string $rotulo, string $icone, array $itens) use ($ticLink, $ticAtivo, $ticEscape): void {
    $aberto = in_array($ticAtivo, array_column($itens, 0), true);
    ?>
    <button class="dropdown-btn<?= $aberto ? ' open' : '' ?>" type="button" aria-controls="<?= $ticEscape($id) ?>" aria-expanded="<?= $aberto ? 'true' : 'false' ?>">
      <i class="fas <?= $ticEscape($icone) ?>" aria-hidden="true"></i><span><?= $ticEscape($rotulo) ?></span>
      <i class="fas fa-caret-down" aria-hidden="true"></i>
    </button>
    <div id="<?= $ticEscape($id) ?>" class="dropdown-container<?= $aberto ? ' is-open' : '' ?>">
      <?php foreach ($itens as $item) $ticLink($item); ?>
    </div>
    <?php
};
$ticEstoque = [
    ['product_stock.php', 'product/product_stock.php', 'Posição de estoque', 'fa-boxes-stacked'],
    ['product_entry.php', 'product/product_entry.php', 'Entrada de produtos', 'fa-arrow-down'],
    ['product_departure.php', 'product/product_departure.php', 'Saída de produtos', 'fa-arrow-up'],
];
if ($ticPodeConciliar) $ticEstoque[] = ['conciliacao', 'product/product_stock.php?view=conciliacao', 'Conciliação de estoque', 'fa-scale-balanced'];
// Consulta geral do estoque (inclui qualquer produto identificado por série ou IMEI).
$ticEstoque[] = ['product_devices.php', 'product/product_devices.php', 'Itens serializados', 'fa-barcode'];
?>
<nav class="sidebar" id="sidebar" aria-label="Menu principal">
  <div class="sidebar-logo">
    <a href="/centro_de_custos/dashboard/painel.php" class="sidebar-logo-link">
      <img class="sidebar-brand-image" src="/centro_de_custos/assets/logo-tic.png" alt="Centro de Custos TIC" width="204" height="68">
    </a>
  </div>
  <div class="sidebar-section">
    <?php $ticLink(['painel.php', 'dashboard/painel.php', 'Dashboard', 'fa-th-large']); ?>
  </div>
  <div class="sidebar-section">
    <?php $ticGrupo('tic-menu-estoque', 'Estoque', 'fa-boxes-stacked', $ticEstoque); ?>
  </div>
  <div class="sidebar-section">
    <?php $ticGrupo('tic-menu-manutencao', 'Smartphones', 'fa-mobile-screen-button', [
        ['smartphone_inventory.php', 'smartphone_maintenance/smartphone_inventory.php', 'Aparelhos / IMEI', 'fa-mobile-screen'],
        ['maintenance_menu.php', 'smartphone_maintenance/maintenance_menu.php?view=ordens', 'Manutenções', 'fa-wrench'],
        ['maintenance_entry.php', 'smartphone_maintenance/maintenance_entry.php', 'Abrir manutenção', 'fa-plus'],
    ]); ?>
  </div>
  <div class="sidebar-section">
    <?php $ticGrupo('tic-menu-relatorios', 'Relatórios', 'fa-chart-column', [
        ['product_rel_entry.php', 'product/product_rel_entry.php', 'Entradas', 'fa-file-lines'],
        ['product_rel_departure.php', 'product/product_rel_departure.php', 'Saídas', 'fa-file-lines'],
        ['maintenance_report', 'smartphone_maintenance/maintenance_menu.php?view=servicos', 'Custos de manutenção', 'fa-file-invoice-dollar'],
    ]); ?>
  </div>
  <div class="sidebar-section">
    <?php $ticGrupo('tic-menu-cadastros', 'Cadastros', 'fa-folder-open', [
        ['product_menu.php', 'product/product_menu.php', 'Produtos', 'fa-box'],
        ['supplier_menu.php', 'settings/supplier_menu.php', 'Fornecedores', 'fa-truck'],
        ['enterprise_menu.php', 'settings/enterprise_menu.php', 'Empresas', 'fa-building'],
        ['sector_menu.php', 'settings/sector_menu.php', 'Setores', 'fa-sitemap'],
        ['state_menu.php', 'settings/state_menu.php', 'Estados', 'fa-map'],
        ['city_menu.php', 'settings/city_menu.php', 'Cidades', 'fa-location-dot'],
    ]); ?>
  </div>
  <?php if ($ticNivelAcesso === 'SUPERADMIN'): ?>
  <div class="sidebar-section">
    <?php $ticGrupo('tic-menu-configuracoes', 'Configurações', 'fa-cogs', [
        ['user_menu.php', 'settings/user_menu.php', 'Usuários e permissões', 'fa-users-gear'],
    ]); ?>
  </div>
  <?php endif; ?>
  <div class="sidebar-footer">
    <div class="sidebar-footer-avatar"><?= $ticEscape($iniciais) ?></div>
    <div class="sidebar-footer-info">
      <div class="sidebar-footer-name"><?= $ticEscape($nome) ?></div>
      <div class="sidebar-footer-role"><?= $ticEscape(['SUPERADMIN' => 'Superadministrador', 'ADMIN' => 'Administrador', 'USUARIO' => 'Usuário'][$ticNivelAcesso] ?? 'Perfil não identificado') ?></div>
    </div>
    <a href="/centro_de_custos/dashboard/logout.php" class="sidebar-footer-exit" aria-label="Sair" title="Sair">
      <i class="fas fa-sign-out-alt" aria-hidden="true"></i>
    </a>
  </div>
</nav>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const sidebar = document.getElementById('sidebar');
    if (!sidebar) return;
    // A página atual vem expandida do PHP; abrir outro grupo fecha os demais.
    const groups = Array.from(sidebar.querySelectorAll('.dropdown-btn'));
    const setGroup = (btn, open) => {
        const content = document.getElementById(btn.getAttribute('aria-controls'));
        if (!content) return;
        content.classList.toggle('is-open', open);
        btn.classList.toggle('open', open);
        btn.setAttribute('aria-expanded', String(open));
    };
    groups.forEach(btn => {
        btn.addEventListener('click', function () {
            const content = document.getElementById(btn.getAttribute('aria-controls'));
            if (!content) return;
            const open = !content.classList.contains('is-open');
            groups.forEach(other => setGroup(other, other === btn && open));
        });
    });
    if (typeof window.toggleSidebar !== 'function') {
        window.toggleSidebar = function () {
            const open = sidebar.classList.toggle('open');
            document.getElementById('overlay')?.classList.toggle('open', open);
            document.querySelector('.mobile-bar .hamburger')?.setAttribute('aria-expanded', String(open));
        };
    }
    const breadcrumb = document.querySelector('.topbar-breadcrumb');
    if (breadcrumb) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'tic-menu-toggle';
        btn.setAttribute('aria-controls', 'sidebar');
        btn.innerHTML = '<i class="fas fa-bars" aria-hidden="true"></i>';
        const sync = function () {
            const collapsed = document.body.classList.contains('tic-menu-collapsed');
            btn.setAttribute('aria-expanded', String(!collapsed));
            btn.setAttribute('aria-label', collapsed ? 'Expandir menu lateral' : 'Recolher menu lateral');
            btn.title = collapsed ? 'Expandir menu' : 'Recolher menu';
        };
        try { document.body.classList.toggle('tic-menu-collapsed', localStorage.getItem('tic-menu-collapsed') === '1'); } catch (e) {}
        btn.addEventListener('click', () => {
            const collapsed = document.body.classList.toggle('tic-menu-collapsed');
            try { localStorage.setItem('tic-menu-collapsed', collapsed ? '1' : '0'); } catch (e) {}
            sync();
        });
        breadcrumb.prepend(btn);
        sync();
    }
    const mobile = document.querySelector('.mobile-bar .hamburger');
    if (mobile) {
        mobile.setAttribute('type', 'button');
        mobile.setAttribute('aria-controls', 'sidebar');
        mobile.setAttribute('aria-expanded', String(sidebar.classList.contains('open')));
        if (!mobile.hasAttribute('aria-label')) mobile.setAttribute('aria-label', 'Abrir menu lateral');
        mobile.addEventListener('click', () => mobile.setAttribute('aria-expanded', String(sidebar.classList.contains('open'))));
    }
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && sidebar.classList.contains('open')) window.toggleSidebar();
    });
});
</script>
