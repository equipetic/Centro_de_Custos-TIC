<?php
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');

// Iniciais do nome do usuário para o avatar
$nome = $_SESSION['usuario_nome'] ?? 'Usuário';
$partes = explode(' ', trim($nome));
$iniciais = strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));
$primeiro_nome = $partes[0];
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <title>Entrada de Produto</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <!-- Sistema -->
    <link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">

    <!-- Bootstrap -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- Select2 -->
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">

    <!-- FontAwesome -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">

    <style>
        body { background: var(--paper); font-family: var(--font-body); color: var(--ink); }
        .tic-entry { max-width: 1150px; width: 100%; margin: 0 auto; }
        .tic-entry .form-container {
            background: #fff;
            padding: clamp(17px, 3vw, 30px);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-sm);
        }
        .tic-entry .form-label { color: var(--ink-2); font-size: 13px; font-weight: 650; }
        .tic-entry :is(.form-control,.form-select) { border-color: var(--border-strong); border-radius: var(--radius-sm); }
        .tic-entry :is(.form-control,.form-select):focus { border-color: var(--accent); box-shadow: 0 0 0 3px #2563eb22; }
        .tic-entry .btn-primary { background: var(--accent); border-color: var(--accent); }
        .tic-entry .btn-primary:hover { background: var(--accent-h); border-color: var(--accent-h); }
        .tic-entry .select2-container { width: 100% !important; }
        .select2-container .select2-selection--single {
            height: 38px;
        }
        .select2-selection__rendered {
            line-height: 36px !important;
        }
        .select2-selection__arrow {
            height: 36px !important;
        }
    </style>
</head>
<body>
<div class="mobile-bar"><button class="hamburger" type="button" aria-label="Abrir menu lateral" onclick="toggleSidebar()"><i class="fas fa-bars" aria-hidden="true"></i></button><span class="mobile-bar-title">Centro de Custos TIC</span><span></span></div>
<div class="overlay" id="overlay" onclick="toggleSidebar()"></div>
<?php include(__DIR__ . '/../sidebar.php'); ?>
<main class="main">
<?php $ticTopbarTitle = 'Entrada de produtos'; include(__DIR__ . '/../topbar.php'); ?>
<div class="content tic-entry">
    <div class="page-header">
        <div class="tic-heading"><span class="tic-heading-icon"><i class="fas fa-arrow-down" aria-hidden="true"></i></span><div><h1 class="page-title">Entrada de produto</h1></div></div>
    </div>
    <div class="row justify-content-center">
        <div class="col-lg-10">

            <div class="form-container">

                <?php if (!empty($_SESSION['success'])): ?>
                    <div class="alert alert-success"><?= htmlspecialchars($_SESSION['success'], ENT_QUOTES, 'UTF-8'); unset($_SESSION['success']); ?></div>
                <?php endif; ?>

                <?php if (!empty($_SESSION['error'])): ?>
                    <div class="alert alert-danger"><?= htmlspecialchars($_SESSION['error'], ENT_QUOTES, 'UTF-8'); unset($_SESSION['error']); ?></div>
                <?php endif; ?>

                <?php if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); ?>
                <form method="POST" action="product_entry_handler.php" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

                    <!-- Empresa -->
                    <div class="mb-3">
                        <label class="form-label">Empresa</label>
                        <select name="id_empresa" id="empresa" class="form-select" required></select>
                    </div>

                    <!-- Produto -->
                    <div class="mb-3">
                        <label class="form-label">Produto</label>
                        <select name="id_produto" id="produto" class="form-select" required></select>
                    </div>

                    <!-- IMEI / nº de série (só para produtos com esse controle) -->
                    <div class="mb-3" id="grupoSeries" hidden>
                        <label class="form-label" for="series">IMEI / nº de série de cada aparelho</label>
                        <textarea name="series" id="series" class="form-control" rows="5" style="font-family:monospace"
                                  placeholder="Um por linha"><?= htmlspecialchars($_SESSION['entrada_series'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                        <div class="form-text"><span id="contagemSeries">0</span> informado(s). Informe um por aparelho: a quantidade é preenchida sozinha.</div>
                    </div>
                    <?php unset($_SESSION['entrada_series']); ?>

                    <!-- Fornecedor -->
                    <div class="mb-3">
                        <label class="form-label">Fornecedor</label>
                        <select name="id_fornecedor" id="fornecedor" class="form-select" required></select>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Quantidade</label>
                            <input type="number" name="quantidade" id="quantidade" class="form-control" min="1" required>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">Valor Unitário</label>
                            <input type="text" name="valor_unitario" id="valor_unitario" class="form-control" required>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Frete</label>
                            <input type="text" name="frete" id="frete" class="form-control">
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">Valor Total</label>
                            <input type="text" name="valor_total" id="valor_total" class="form-control" readonly>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Data de Entrada</label>
                        <input type="date" name="data_entrada" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Nota Fiscal</label>
                        <input type="file" name="nf" class="form-control" accept=".pdf,.docx">
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Observações</label>
                        <textarea name="observacao" class="form-control" rows="3"></textarea>
                    </div>

                    <div class="d-flex justify-content-between">
                        <a href="/centro_de_custos/dashboard/painel.php" class="btn btn-secondary">
                            <i class="fa fa-arrow-left"></i> Voltar
                        </a>
                        <button type="button" class="btn btn-primary" id="abrirModalEntrada">
                            <i class="fa fa-check"></i> Registrar Entrada
                        </button>
                    </div>

                    <!-- Modal -->
                    <div class="modal fade" id="entradaModal" tabindex="-1">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">Confirmar Entrada</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body">
                                    <p><b>Empresa:</b> <span id="m_empresa"></span></p>
                                    <p><b>Produto:</b> <span id="m_produto"></span></p>
                                    <p><b>Fornecedor:</b> <span id="m_fornecedor"></span></p>
                                    <p><b>Quantidade:</b> <span id="m_quantidade"></span></p>
                                    <p id="m_series_linha" hidden><b>IMEI / série:</b> <span id="m_series"></span></p>
                                    <p><b>Valor Unitário:</b> <span id="m_unitario"></span></p>
                                    <p><b>Valor Total:</b> <span id="m_total"></span></p>
                                    <div class="alert alert-warning mb-0" id="avisoValor" hidden><div>
                                        <b><i class="fa fa-triangle-exclamation"></i> Confira o valor</b>
                                        <div id="avisoValorTexto"></div>
                                        <div id="avisoValorCompras" class="small mt-1"></div>
                                        <div class="form-check mt-2">
                                            <input type="checkbox" class="form-check-input" name="confirmar_valor" value="1" id="confirmar_valor">
                                            <label class="form-check-label" for="confirmar_valor">Conferi com a nota: o valor está certo</label>
                                        </div>
                                    </div></div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
                                    <button type="submit" class="btn btn-success" id="confirmarEntrada">Confirmar</button>
                                </div>
                            </div>
                        </div>
                    </div>

                </form>
            </div>

        </div>
    </div>
</div>
</main>

<!-- JS -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<script>
function initSelect(selector, url, placeholder) {
    $(selector).select2({
        theme: 'bootstrap-5',
        placeholder: placeholder,
        allowClear: true,
        ajax: {
            url: url,
            dataType: 'json',
            delay: 300,
            data: params => ({ search: params.term }),
            processResults: data => ({
                results: data.map(item => ({ id: item.id, text: item.nome, serie: item.controla_serie === 1 }))
            })
        }
    });
}

initSelect('#empresa', 'ajax/buscar_empresas.php', 'Buscar empresa');
initSelect('#produto', 'ajax/buscar_produtos.php', 'Buscar produto');
initSelect('#fornecedor', 'ajax/buscar_fornecedores.php', 'Buscar fornecedor');

// Produtos com controle de IMEI: um IMEI por aparelho, e a quantidade acompanha a lista
let controlaSerie = false;
const listaSeries = () => $('#series').val().split(/[\r\n,;]+/).map(s => s.trim()).filter(Boolean);

function atualizarSeries() {
    if (!controlaSerie) return;
    const n = listaSeries().length;
    $('#contagemSeries').text(n);
    $('#quantidade').val(n || '').trigger('input');
}

function mostrarSeries(controla) {
    controlaSerie = controla;
    $('#grupoSeries').prop('hidden', !controla);
    $('#series').prop('disabled', !controla);
    $('#quantidade').prop('readonly', controla);
    atualizarSeries();
}
mostrarSeries(false);

$('#produto').on('select2:select', e => mostrarSeries(!!e.params.data.serie));
$('#produto').on('select2:clear', () => mostrarSeries(false));
$('#series').on('input', atualizarSeries);

// Aceita "1.898,95", "1898,95", "1898.95" e "1.898" (mesma regra de lerMoeda, em produto_funcoes.php)
const numero = s => {
    s = s.replace(/[^0-9.,]/g, '');
    if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
    else if (/^\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
    return Math.round((parseFloat(s) || 0) * 100) / 100;
};
const reais = v => 'R$ ' + v.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

// Valor muito diferente das últimas compras: exige confirmação antes de gravar
function mostrarAvisoValor(texto, compras) {
    $('#avisoValor').prop('hidden', !texto);
    $('#confirmar_valor').prop('checked', false);
    $('#avisoValorTexto').text(texto || '');
    $('#avisoValorCompras').text(compras.length ? 'Últimas compras: ' + compras.map(c => reais(c.valor) + (c.data ? ' em ' + c.data : '')).join('; ') : '');
    $('#confirmarEntrada').prop('disabled', !!texto);
}
$('#confirmar_valor').on('change', function () { $('#confirmarEntrada').prop('disabled', !this.checked); });

$('#quantidade, #valor_unitario, #frete').on('input', function () {
    const q = parseFloat($('#quantidade').val()) || 0;
    const v = numero($('#valor_unitario').val());
    const f = numero($('#frete').val());
    $('#valor_total').val(((q * v) + f).toFixed(2).replace('.', ','));
});

$('#abrirModalEntrada').on('click', async function () {
    if (!$('#empresa').val() || !$('#produto').val() || !$('#fornecedor').val()) {
        alert('Preencha empresa, produto e fornecedor.');
        return;
    }
    if (!(parseInt($('#quantidade').val(), 10) > 0) || !(numero($('#valor_unitario').val()) > 0)) {
        if (!controlaSerie || numero($('#valor_unitario').val()) <= 0) { alert('Preencha a quantidade e o valor unitário.'); return; }
    }
    if (controlaSerie) {
        const series = listaSeries();
        if (!series.length) { alert('Informe o IMEI / nº de série de cada aparelho.'); return; }
        const repetida = series.find((s, i) => series.indexOf(s) !== i);
        if (repetida) { alert('IMEI / nº de série repetido: ' + repetida); return; }
    }
    $('#m_series_linha').prop('hidden', !controlaSerie);
    $('#m_series').text(controlaSerie ? listaSeries().join(', ') : '');
    $('#m_empresa').text($('#empresa option:selected').text());
    $('#m_produto').text($('#produto option:selected').text());
    $('#m_fornecedor').text($('#fornecedor option:selected').text());
    $('#m_quantidade').text($('#quantidade').val());
    $('#m_unitario').text(reais(numero($('#valor_unitario').val())));
    $('#m_total').text(reais(numero($('#valor_total').val())));

    this.disabled = true;
    try {
        const r = await fetch('ajax/conferir_valor.php?' + new URLSearchParams({ id_produto: $('#produto').val(), valor: $('#valor_unitario').val() }));
        if (!r.ok) throw new Error(r.status);
        const c = await r.json();
        mostrarAvisoValor(c.aviso, c.compras);
    } catch (e) {
        mostrarAvisoValor('Não foi possível comparar com as compras anteriores.', []);
    } finally {
        this.disabled = false;
    }
    new bootstrap.Modal(document.getElementById('entradaModal')).show();
});
</script>

</body>
</html>
