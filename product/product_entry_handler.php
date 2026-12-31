<?php
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/stock_lot_rules.php');
garantirEstruturaProdutos($mysqli);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: product_entry.php");
    exit;
}

if (!is_string($_POST['csrf_token'] ?? null) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
    $_SESSION['error'] = 'Sessão do formulário expirada. Reabra a entrada de produtos.';
    header("Location: product_entry.php"); exit;
}

/* ==========================
   FUNÇÕES AUXILIARES
========================== */
function moedaParaFloat($valor): float {
    return lerMoeda($valor);
}

/* ==========================
   DADOS DO FORMULÁRIO
========================== */
try {
    $id_empresa = ticQuantidade($_POST['id_empresa'] ?? '', 1);
    $id_produto = ticQuantidade($_POST['id_produto'] ?? '', 1);
    $id_fornecedor = ticQuantidade($_POST['id_fornecedor'] ?? '', 1);
    $quantidade = ticQuantidade($_POST['quantidade'] ?? '', 1);
} catch (DomainException $e) {
    $_SESSION['error'] = $e->getMessage();
    header("Location: product_entry.php"); exit;
}
$valor_unitario = moedaParaFloat($_POST['valor_unitario'] ?? '');
$frete          = moedaParaFloat($_POST['frete'] ?? '0');
$valor_total    = moedaParaFloat($_POST['valor_total'] ?? '');
$data_entrada   = $_POST['data_entrada'] ?? '';
$observacao     = trim($_POST['observacao'] ?? '');

/* ==========================
   VALIDAÇÕES
========================== */
if (
    !$id_empresa || !$id_produto || !$id_fornecedor ||
    $quantidade <= 0 || $valor_unitario <= 0 || empty($data_entrada)
) {
    $_SESSION['error'] = 'Preencha todos os campos obrigatórios corretamente.';
    header("Location: product_entry.php");
    exit;
}

$valor_calculado = ($quantidade * $valor_unitario) + $frete;
if (abs($valor_calculado - $valor_total) > 0.01) {
    $_SESSION['error'] = 'Valor total inconsistente.';
    header("Location: product_entry.php");
    exit;
}

/* ==========================
   VALOR MUITO DIFERENTE DO HABITUAL
========================== */
if (empty($_POST['confirmar_valor'])) {
    $conferencia = conferirValorCompra($mysqli, $id_produto, $valor_unitario);
    if ($conferencia['aviso'] !== null) {
        $_SESSION['error'] = 'Entrada não registrada. ' . $conferencia['aviso'] . ' Confira a nota e, se estiver certo, confirme o valor na tela de confirmação.';
        $_SESSION['entrada_series'] = (string) ($_POST['series'] ?? '');
        header("Location: product_entry.php");
        exit;
    }
}

/* ==========================
   IMEI / Nº DE SÉRIE
========================== */
$series = [];
try {
    $stmt = $mysqli->prepare("SELECT controla_serie FROM produtos WHERE id = ?");
    $stmt->bind_param('i', $id_produto);
    $stmt->execute();
    if (!empty($stmt->get_result()->fetch_assoc()['controla_serie'])) {
        $series = lerSeries((string) ($_POST['series'] ?? ''));
        if (count($series) !== $quantidade) {
            throw new Exception('Informe um IMEI / nº de série para cada aparelho: ' . count($series) . " informado(s) para quantidade $quantidade.");
        }
    }
} catch (Exception $e) {
    $_SESSION['error'] = $e->getMessage();
    $_SESSION['entrada_series'] = (string) ($_POST['series'] ?? '');
    header("Location: product_entry.php");
    exit;
}

/* ==========================
   UPLOAD NF
========================== */
$caminho_nf = null;
$uploadDir = __DIR__ . '/../uploads';

if (!empty($_FILES['nf']['name'])) {

    $permitidos = ['application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
    $mime = mime_content_type($_FILES['nf']['tmp_name']);

    if (!in_array($mime, $permitidos)) {
        $_SESSION['error'] = 'Arquivo inválido. Apenas PDF ou DOCX.';
        header("Location: product_entry.php");
        exit;
    }

    if ($_FILES['nf']['size'] > (2 * 1024 * 1024)) {
        $_SESSION['error'] = 'Arquivo maior que 2MB.';
        header("Location: product_entry.php");
        exit;
    }

    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $ext = pathinfo($_FILES['nf']['name'], PATHINFO_EXTENSION);
    $nomeArquivo = uniqid('nf_', true) . '.' . $ext;
    $caminho_nf = $uploadDir . '/' . $nomeArquivo;

    if (!move_uploaded_file($_FILES['nf']['tmp_name'], $caminho_nf)) {
        $_SESSION['error'] = 'Não foi possível salvar a nota fiscal.';
        header("Location: product_entry.php"); exit;
    }
}

/* ==========================
   TRANSAÇÃO
========================== */
$emTransacao = false;
try {
    $mysqli->begin_transaction();
    $emTransacao = true;

    // Serializa as movimentações do mesmo produto, inclusive a primeira entrada.
    $stmt = $mysqli->prepare("SELECT controla_serie, ativo FROM produtos WHERE id = ? FOR UPDATE");
    $stmt->bind_param('i', $id_produto);
    $stmt->execute();
    $produtoAtual = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$produtoAtual) throw new DomainException('Produto inválido.');
    if ((int) $produtoAtual['ativo'] !== 1) throw new DomainException('Produto inativo. Solicite a reativação antes de movimentar o estoque.');
    $stmt = $mysqli->prepare("SELECT id FROM empresas WHERE id = ?");
    $stmt->bind_param('i', $id_empresa);
    $stmt->execute();
    $empresaValida = $stmt->get_result()->num_rows === 1;
    $stmt->close();
    $stmt = $mysqli->prepare("SELECT id FROM fornecedores WHERE id = ?");
    $stmt->bind_param('i', $id_fornecedor);
    $stmt->execute();
    $fornecedorValido = $stmt->get_result()->num_rows === 1;
    $stmt->close();
    if (!$empresaValida || !$fornecedorValido) throw new DomainException('Empresa ou fornecedor inválido.');
    if ((bool) $produtoAtual['controla_serie'] && count($series) !== $quantidade)
        throw new DomainException('O controle por série mudou. Confira os aparelhos antes de registrar a entrada.');
    if (!(bool) $produtoAtual['controla_serie'] && $series)
        throw new DomainException('O controle por série mudou. Reabra o formulário.');
    $dt = is_string($data_entrada) ? DateTimeImmutable::createFromFormat('!Y-m-d', $data_entrada) : false;
    if (!$dt || $dt->format('Y-m-d') !== $data_entrada) throw new DomainException('Data de entrada inválida.');
    // Antes de criar o lote, exige um par consistente ou uma primeira entrada.
    $lotesAntes = ticLotes($mysqli, $id_empresa, $id_produto, true);
    $saldosAntes = ticSaldos($mysqli, $id_empresa, $id_produto, true);
    ticConferirPar($lotesAntes, $saldosAntes, true);
    $saldoAnterior = (int) ($saldosAntes[0]['quantidade'] ?? 0);
    if ($saldoAnterior > 2147483647 - $quantidade) throw new DomainException('Limite de saldo do estoque excedido.');

    /* Entrada Produto */
    $stmt = $mysqli->prepare("
        INSERT INTO entrada_produto
        (id_empresa, id_produto, id_fornecedor, quantidade, valor_unitario, frete, valor_total, data_entrada, nf, observacao)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt->bind_param(
        'iiiidddsss',
        $id_empresa,
        $id_produto,
        $id_fornecedor,
        $quantidade,
        $valor_unitario,
        $frete,
        $valor_total,
        $data_entrada,
        $caminho_nf,
        $observacao
    );
    $stmt->execute();
    registrarAparelhos($mysqli, $id_produto, $mysqli->insert_id, $series);

    /* Estoque: atualiza exclusivamente o registro validado. */
    if ($saldosAntes) {
        $nova_qtd = $saldoAnterior + $quantidade;
        $idEstoque = (int) $saldosAntes[0]['id_estoque'];
        $stmt = $mysqli->prepare("UPDATE estoque SET quantidade = ? WHERE id_estoque = ?");
        $stmt->bind_param('ii', $nova_qtd, $idEstoque);
    } else {
        $stmt = $mysqli->prepare("INSERT INTO estoque (id_empresa, id_produto, quantidade) VALUES (?, ?, ?)");
        $stmt->bind_param('iii', $id_empresa, $id_produto, $quantidade);
    }

    $stmt->execute();
    $stmt->close();
    ticConferirPar(ticLotes($mysqli, $id_empresa, $id_produto, true), ticSaldos($mysqli, $id_empresa, $id_produto, true));
    $mysqli->commit();
    $emTransacao = false;

    $_SESSION['success'] = 'Entrada registrada e estoque atualizado com sucesso!';
    header("Location: product_entry.php");
    exit;

} catch (Throwable $e) {
    if ($emTransacao) $mysqli->rollback();
    if ($caminho_nf !== null && is_file($caminho_nf)) unlink($caminho_nf);
    if ($e instanceof mysqli_sql_exception) {
        error_log('Entrada TIC: ' . $e->getMessage());
        $_SESSION['error'] = 'Erro no banco de dados. Nenhuma entrada foi salva.';
    } else {
        $_SESSION['error'] = 'Erro ao registrar entrada: ' . $e->getMessage();
    }
    if ($series) $_SESSION['entrada_series'] = implode("\n", $series);
    header("Location: product_entry.php");
    exit;
}
