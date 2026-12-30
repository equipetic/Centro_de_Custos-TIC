<?php
require_once(__DIR__ . '/../protect/protect.php');
include(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/stock_lot_rules.php');
garantirEstruturaProdutos($mysqli);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $id_produto = ticQuantidade($_POST['id_produto'] ?? '', 1);
    $id_empresa = ticQuantidade($_POST['id_empresa_origem'] ?? '', 1);
    $stmt = $mysqli->prepare("SELECT controla_serie FROM produtos WHERE id = ?");
    $stmt->bind_param('i', $id_produto);
    $stmt->execute();
    $produto = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$produto) throw new DomainException('Produto não localizado.');
    $todosLotes = ticLotes($mysqli, $id_empresa, $id_produto);
    $saldos = ticSaldos($mysqli, $id_empresa, $id_produto);
    if (!$todosLotes && !$saldos) throw new DomainException('Nenhum lote disponível para esse produto nesta empresa.');
    ticConferirPar($todosLotes, $saldos);
    $lotes = array_filter($todosLotes, static fn($lote) => $lote['quantidade'] > 0);
    if (!$lotes) throw new DomainException('Nenhum lote com saldo disponível para esse produto nesta empresa.');
    $exigeManual = ticExigeManual($todosLotes, (bool) $produto['controla_serie']);
    $snapshot = ticSnapshot($todosLotes, $saldos, (bool) $produto['controla_serie']);
    echo "<input type='hidden' name='lote_snapshot' value='" . h($snapshot) . "'>";
} catch (Throwable $e) {
    if ($e instanceof mysqli_sql_exception) {
        error_log('Consulta de lotes TIC: ' . $e->getMessage());
        echo "<p class='form-hint'>Não foi possível consultar os lotes. Tente novamente.</p>";
    } else {
        echo "<p class='form-hint'>" . h($e->getMessage()) . "</p>";
        if (isset($id_produto, $id_empresa))
            echo "<a class='btn btn-secondary btn-sm' href='product_stock_details.php?empresa=" . (int) $id_empresa . "&amp;produto=" . (int) $id_produto . "'>Conferir estoque</a>";
    }
    exit;
}
$flag = $exigeManual ? '1' : '0';
echo "<table class='table table-sm table-bordered' data-lotes='1' data-manual='$flag'>
    <thead>
        <tr>
            <th>Lote (ID)</th>
            <th>Data Entrada</th>
            <th>Qtd Disponível</th>
            <th>Preço Unitário</th>
            <th>Qtd a Retirar</th>
        </tr>
    </thead>
    <tbody>";

foreach ($lotes as $lote) {
    $aparelhos = $lote['aparelhos'];
    $sem_serie = max(0, (int) $lote['quantidade'] - count($aparelhos));
    // Com todos os aparelhos identificados, a quantidade vem da seleção dos IMEIs
    $travada   = $aparelhos && $sem_serie <= 0 ? ' readonly' : '';
    $preco = $lote['valor_unitario'] !== null && (float) $lote['valor_unitario'] >= 0 ? h($lote['valor_unitario']) : '';
    $serieTravada = $travada ? '1' : '0';
    echo "<tr>
        <td>{$lote['id_entrada']}</td>
        <td>" . ($lote['data_entrada'] ? date('d/m/Y', strtotime($lote['data_entrada'])) : 'Sem data') . "</td>
        <td>{$lote['quantidade']}</td>
        <td>" . ($preco === '' ? 'Sem preço válido' : 'R$ ' . number_format((float) $lote['valor_unitario'], 2, ',', '.')) . "</td>
        <td>
            <input type='number' class='form-control form-control-sm' name='lotes[{$lote['id_entrada']}]' min='0' max='{$lote['quantidade']}' value='0' data-sem-serie='$sem_serie' data-serie-travada='$serieTravada' data-preco='$preco'$travada>
        </td>
    </tr>";

    if ($aparelhos) {
        echo "<tr class='linha-aparelhos'><td colspan='5'><div class='aparelhos-titulo'>Marque os aparelhos que vão sair"
            . ($sem_serie > 0 ? " (há mais $sem_serie sem IMEI registrado neste lote)" : '') . ":</div><div class='aparelhos-lista'>";
        foreach ($aparelhos as $id_aparelho => $serie) {
            echo "<label><input type='checkbox' name='aparelhos[{$lote['id_entrada']}][]' value='$id_aparelho' data-lote='{$lote['id_entrada']}'> " . h($serie) . "</label>";
        }
        echo "</div></td></tr>";
    }
}

echo "</tbody></table>";
?>
