<?php
// Histórico das edições manuais de estoque. Somente SUPERADMIN.
include(__DIR__ . '/../protect/require_superadmin.php');
include(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/stock_history_table.php');

$nome = $_SESSION['usuario_nome'] ?? 'Usuário';
$partes = explode(' ', trim($nome));
$iniciais = strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));
$primeiro_nome = $partes[0];

garantirTabelaHistorico($mysqli);
$historico = $mysqli->query("SELECT * FROM estoque_historico ORDER BY id DESC");

$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$moeda = fn($v) => $v === null ? '—' : 'R$ ' . number_format((float) $v, 2, ',', '.');
$mudanca = fn($antes, $depois) => $antes === $depois
    ? '<span style="color:var(--ink-4)">' . $antes . '</span>'
    : $antes . ' &rarr; <strong>' . $depois . '</strong>';
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Histórico de Estoque</title>
    <link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        /* ── DataTables theme ─────────────────────────────────── */
        table.dataTable { width: 100% !important; border-collapse: collapse; font-size: 13.5px; }

        table.dataTable thead th,
        table.dataTable thead td {
            padding: 11px 18px;
            font-family: var(--font-mono); font-size: 10.5px; font-weight: 500;
            letter-spacing: .1em; text-transform: uppercase;
            color: var(--ink-4); background: var(--paper-2);
            border-bottom: 1px solid var(--border-strong);
            white-space: nowrap;
        }

        table.dataTable tbody td {
            padding: 12px 18px;
            border-bottom: 1px solid var(--border-subtle);
            color: var(--ink-2); vertical-align: middle;
        }

        table.dataTable tbody tr:hover > td { background: var(--paper-2); }
        table.dataTable tbody tr:last-child td { border-bottom: none; }

        .dataTables_wrapper .dataTables_length,
        .dataTables_wrapper .dataTables_filter {
            font-family: var(--font-body); font-size: 13px;
            color: var(--ink-3); margin-bottom: 14px;
        }

        .dataTables_wrapper .dataTables_filter input {
            padding: 7px 11px; border: 1px solid var(--border-strong);
            border-radius: var(--radius-sm); color: var(--ink);
            font-family: var(--font-body); font-size: 13px;
            outline: none; background: var(--paper); margin-left: 6px;
        }
        .dataTables_wrapper .dataTables_filter input:focus {
            border-color: var(--accent); box-shadow: 0 0 0 3px rgba(50,104,228,.12);
        }

        .dataTables_wrapper .dataTables_length select {
            padding: 6px 10px; border: 1px solid var(--border-strong);
            border-radius: var(--radius-sm); background: var(--paper);
            color: var(--ink); font-family: var(--font-body); font-size: 13px;
            outline: none; margin: 0 4px;
        }

        .dataTables_wrapper .dataTables_info {
            font-size: 12.5px; color: var(--ink-4); padding-top: 10px;
        }

        .dataTables_wrapper .dataTables_paginate { padding-top: 10px; text-align: right; }

        .dataTables_wrapper .dataTables_paginate .paginate_button {
            display: inline-flex; align-items: center; justify-content: center;
            min-width: 32px; height: 32px; padding: 0 8px;
            border-radius: var(--radius-sm); font-family: var(--font-mono); font-size: 12.5px;
            background: var(--paper); border: 1px solid var(--border) !important;
            color: var(--ink-3) !important; cursor: pointer; transition: all .13s; margin: 0 2px;
        }
        .dataTables_wrapper .dataTables_paginate .paginate_button:hover {
            background: var(--paper-2) !important; color: var(--ink) !important;
            border-color: var(--border-strong) !important;
        }
        .dataTables_wrapper .dataTables_paginate .paginate_button.current,
        .dataTables_wrapper .dataTables_paginate .paginate_button.current:hover {
            background: var(--accent) !important; border-color: var(--accent) !important;
            color: #fff !important; font-weight: 500;
        }
        .dataTables_wrapper .dataTables_paginate .paginate_button.disabled,
        .dataTables_wrapper .dataTables_paginate .paginate_button.disabled:hover {
            opacity: .3; pointer-events: none;
        }
    </style>
</head>
<body>
    <?php include(__DIR__ . '/../sidebar.php'); ?>

    <div class="main">
        <header class="topbar">
            <nav class="topbar-breadcrumb">
                <a href="/centro_de_custos/dashboard/painel.php">Início</a>
                <span>/</span>
                <a href="/centro_de_custos/product/product_stock.php">Estoque</a>
                <span>/</span>
                <span class="current">Histórico</span>
            </nav>
            <div class="topbar-right">
                <span class="topbar-username"><?= $h($primeiro_nome) ?></span>
                <div class="topbar-avatar"><?= $h($iniciais) ?></div>
            </div>
        </header>

        <div class="content">

            <div class="page-header">
                <div>
                    <span class="page-eyebrow">Produtos</span>
                    <h1 class="page-title"><strong>Histórico</strong> de Estoque</h1>
                </div>
                <a href="product_stock.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Voltar
                </a>
            </div>

            <div class="card">
                <div class="card-header">
                    <span class="card-header-title"><i class="fas fa-history"></i> Alterações manuais</span>
                </div>
                <div class="card-body" style="overflow-x:auto;">
                    <table id="tabelaHistorico" class="dataTable" style="width:100%">
                        <thead>
                            <tr>
                                <th>Data</th>
                                <th>Usuário</th>
                                <th>Empresa</th>
                                <th>Produto</th>
                                <th>Lote</th>
                                <th>Quantidade</th>
                                <th>Valor Unit.</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php while ($r = $historico->fetch_assoc()): ?>
                            <tr>
                                <td data-order="<?= (int) $r['id'] ?>" style="white-space:nowrap"><?= date('d/m/Y H:i', strtotime($r['data_alteracao'])) ?></td>
                                <td><?= $h($r['usuario_nome']) ?></td>
                                <td><?= $h($r['empresa_nome']) ?></td>
                                <td><?= $h($r['produto_nome']) ?><?php if (!empty($r['detalhe'])): ?><br><span style="font-size:12px;color:var(--ink-4)"><?= $h($r['detalhe']) ?></span><?php endif; ?></td>
                                <td style="white-space:nowrap"><?= $r['id_lote'] === null ? 'Total do estoque' : '#' . (int) $r['id_lote'] ?></td>
                                <td style="white-space:nowrap"><?= $mudanca((int) $r['quantidade_anterior'], (int) $r['quantidade_nova']) ?></td>
                                <td style="white-space:nowrap"><?= $r['id_lote'] === null ? '—' : $mudanca($moeda($r['valor_anterior']), $moeda($r['valor_novo'])) ?></td>
                            </tr>
                        <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script>
    $(document).ready(function () {
        $('#tabelaHistorico').DataTable({
            order: [[0, 'desc']],
            pageLength: 25,
            language: { url: 'https://cdn.datatables.net/plug-ins/1.13.6/i18n/pt-BR.json' }
        });
    });
    </script>
</body>
</html>
