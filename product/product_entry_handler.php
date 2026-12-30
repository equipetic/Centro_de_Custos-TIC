<?php
require_once(__DIR__ . '/../protect/protect.php');
require(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/produto_funcoes.php');
garantirEstruturaProdutos($mysqli);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: product_entry.php");
    exit;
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
$id_empresa     = (int) ($_POST['id_empresa'] ?? 0);
$id_produto     = (int) ($_POST['id_produto'] ?? 0);
$id_fornecedor  = (int) ($_POST['id_fornecedor'] ?? 0);
$quantidade     = (int) ($_POST['quantidade'] ?? 0);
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

    move_uploaded_file($_FILES['nf']['tmp_name'], $caminho_nf);
}

/* ==========================
   TRANSAÇÃO
========================== */
try {
    $mysqli->begin_transaction();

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

    /* Estoque */
    $stmt = $mysqli->prepare("
        SELECT id_estoque, quantidade
        FROM estoque
        WHERE id_empresa = ? AND id_produto = ?
        FOR UPDATE
    ");
    $stmt->bind_param('ii', $id_empresa, $id_produto);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($row = $res->fetch_assoc()) {
        $nova_qtd = $row['quantidade'] + $quantidade;
        $stmt = $mysqli->prepare("UPDATE estoque SET quantidade = ? WHERE id_estoque = ?");
        $stmt->bind_param('ii', $nova_qtd, $row['id_estoque']);
    } else {
        $stmt = $mysqli->prepare("INSERT INTO estoque (id_empresa, id_produto, quantidade) VALUES (?, ?, ?)");
        $stmt->bind_param('iii', $id_empresa, $id_produto, $quantidade);
    }

    $stmt->execute();
    $mysqli->commit();

    $_SESSION['success'] = 'Entrada registrada e estoque atualizado com sucesso!';
    header("Location: product_entry.php");
    exit;

} catch (Throwable $e) {
    $mysqli->rollback();
    $_SESSION['error'] = 'Erro ao registrar entrada: ' . $e->getMessage();
    if ($series) $_SESSION['entrada_series'] = implode("\n", $series);
    header("Location: product_entry.php");
    exit;
}
