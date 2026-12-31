<?php
require_once(__DIR__ . '/../protect/protect.php');
include(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/stock_lot_rules.php');
garantirEstruturaProdutos($mysqli);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $_SESSION['error'] = 'Sessão expirada. Abra novamente o formulário de saída.';
        header('Location: product_departure.php'); exit;
    }
    // Dados do formulário
    $id_empresa_origem   = $_POST['id_empresa_origem'] ?? '';
    // O campo destino pode vir preenchido mesmo com "Não" marcado; só vale se houver transferência
    $transferencia       = ($_POST['transferencia_estoque'] ?? '') === '1';
    $id_empresa_destino  = $transferencia ? ($_POST['id_empresa_destino'] ?? null) : null;
    $id_produto          = $_POST['id_produto'] ?? '';
    $id_setor            = $_POST['id_setor'] ?? '';
    $responsavel         = $_POST['responsavel'] ?? '';
    $quantidade          = $_POST['quantidade'] ?? '';
    $tipo_custo          = $_POST['tipo_custo'] ?? '';
    $data_saida          = $_POST['data_saida'] ?? '';
    $numero_ticket       = $_POST['numero_ticket'] ?? '';
    $id_cidade           = $_POST['id_cidade'] ?? '';
    $id_estado           = $_POST['id_estado'] ?? '';
    $observacao          = $_POST['observacao'] ?? '';
    $lotesSelecionados   = $_POST['lotes'] ?? [];
    $aparelhosPorLote    = is_array($_POST['aparelhos'] ?? null) ? $_POST['aparelhos'] : [];
    $id_empresa_saida    = $id_empresa_destino ?: $id_empresa_origem;

    // Validação de campos obrigatórios
    if (
        empty($id_empresa_origem) || empty($id_produto) || empty($id_setor) || empty($responsavel) ||
        empty($quantidade) || empty($data_saida) || empty($numero_ticket) ||
        empty($id_cidade) || empty($id_estado)
    ) {
        $_SESSION['error'] = 'Todos os campos obrigatórios devem ser preenchidos!';
        header("Location: product_departure.php");
        exit();
    }

    if ($transferencia && (empty($id_empresa_destino) || $id_empresa_destino == $id_empresa_origem)) {
        $_SESSION['error'] = 'Para transferir, selecione uma empresa de destino diferente da origem.';
        header("Location: product_departure.php");
        exit();
    }

    $emTransacao = false;
    try {
        $id_empresa_origem = ticQuantidade($id_empresa_origem, 1);
        $id_produto = ticQuantidade($id_produto, 1);
        $id_setor = ticQuantidade($id_setor, 1);
        $id_cidade = ticQuantidade($id_cidade, 1);
        $id_estado = ticQuantidade($id_estado, 1);
        $quantidade = ticQuantidade($quantidade, 1);
        $id_empresa_destino = $transferencia ? ticQuantidade($id_empresa_destino, 1) : null;
        if ($id_empresa_destino === $id_empresa_origem) throw new DomainException('Empresas de origem e destino devem ser diferentes.');
        $id_empresa_saida = $id_empresa_destino ?: $id_empresa_origem;
        if (!in_array($_POST['transferencia_estoque'] ?? null, ['0','1'], true)) throw new DomainException('Selecione se haverá transferência.');
        if (!in_array($tipo_custo, ['MANUTENCAO', 'INVESTIMENTO'], true)) throw new DomainException('Tipo de custo inválido.');
        foreach ([$responsavel, $numero_ticket, $data_saida, $observacao] as $campo)
            if (!is_string($campo)) throw new DomainException('Dados do formulário inválidos.');
        $modo = $_POST['modo_lote'] ?? 'manual';
        if (!in_array($modo, ['peps', 'manual'], true)) throw new DomainException('Modo de seleção inválido.');
        $mysqli->begin_transaction();
        $emTransacao = true;
        // Valida empresa de origem
        $stmt = $mysqli->prepare("SELECT id FROM empresas WHERE id = ?");
        $stmt->bind_param('i', $id_empresa_origem);
        $stmt->execute();
        $stmt->store_result();
        if ($stmt->num_rows === 0) throw new Exception('Empresa de origem inválida!');
        $stmt->close();

        // Valida empresa de destino, se fornecida
        if ($id_empresa_destino) {
            $stmt = $mysqli->prepare("SELECT id FROM empresas WHERE id = ?");
            $stmt->bind_param('i', $id_empresa_destino);
            $stmt->execute();
            $stmt->store_result();
            if ($stmt->num_rows === 0) throw new Exception('Empresa de destino inválida!');
            $stmt->close();
        }

        // Valida a data e trava os pares antes de consultar o saldo para a saída.
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $data_saida);
        if (!$dt || $dt->format('Y-m-d') !== $data_saida) throw new DomainException('Data de saída inválida.');
        $stmt = $mysqli->prepare("SELECT controla_serie, ativo FROM produtos WHERE id = ? FOR UPDATE");
        $stmt->bind_param('i', $id_produto);
        $stmt->execute();
        $produtoAtual = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$produtoAtual) throw new DomainException('Produto inválido.');
        if ((int) $produtoAtual['ativo'] !== 1) throw new DomainException('Produto inativo. Solicite a reativação antes de movimentar o estoque.');
        $pares = [$id_empresa_origem];
        if ($id_empresa_destino) $pares[] = $id_empresa_destino;
        sort($pares, SORT_NUMERIC);
        $lotesPorEmpresa = $saldosPorEmpresa = [];
        foreach ($pares as $idEmpresa) $lotesPorEmpresa[$idEmpresa] = ticLotes($mysqli, $idEmpresa, $id_produto, true);
        foreach ($pares as $idEmpresa) $saldosPorEmpresa[$idEmpresa] = ticSaldos($mysqli, $idEmpresa, $id_produto, true);
        foreach ($pares as $idEmpresa) ticConferirPar($lotesPorEmpresa[$idEmpresa], $saldosPorEmpresa[$idEmpresa], $idEmpresa !== $id_empresa_origem);
        $origemLotes = $lotesPorEmpresa[$id_empresa_origem];
        if (!is_string($_POST['lote_snapshot'] ?? null) ||
            !hash_equals(ticSnapshot($origemLotes, $saldosPorEmpresa[$id_empresa_origem], (bool) $produtoAtual['controla_serie']), $_POST['lote_snapshot']))
            throw new DomainException('Os saldos, preços ou IMEIs mudaram desde a consulta. Confira os lotes novamente.');
        if ($quantidade > (int) $saldosPorEmpresa[$id_empresa_origem][0]['quantidade']) throw new DomainException('Estoque insuficiente.');
        if ($id_empresa_destino && (int) ($saldosPorEmpresa[$id_empresa_destino][0]['quantidade'] ?? 0) > 2147483647 - $quantidade)
            throw new DomainException('Limite de saldo na empresa de destino excedido.');
        if ($modo === 'peps') {
            if (ticExigeManual($origemLotes, (bool) $produtoAtual['controla_serie']) || $aparelhosPorLote)
                throw new DomainException('Este produto exige seleção manual dos lotes e dos aparelhos.');
            $plano = ticAlocarPeps($origemLotes, $quantidade);
            // Confere a prévia apresentada ao operador. Se houve movimentação, peça nova conferência.
            $previa = ticSelecaoManual($origemLotes, $lotesSelecionados, [], $quantidade);
            if ($plano !== $previa) throw new DomainException('Os lotes disponíveis mudaram. Confira novamente a saída.');
            $lotesSelecionados = $plano;
        } else {
            $lotesSelecionados = ticSelecaoManual($origemLotes, $lotesSelecionados, $aparelhosPorLote, $quantidade);
        }
        $totalRetirar = 0;

        foreach ($lotesSelecionados as $id_lote => $qtd_retirada) {
            $qtd_retirada = (int) $qtd_retirada;
            $aparelhos = array_values(array_unique(array_map('intval', (array) ($aparelhosPorLote[$id_lote] ?? []))));
            if ($qtd_retirada <= 0) {
                if ($aparelhos) throw new Exception("Há IMEIs marcados no lote ID $id_lote, mas a quantidade está zerada.");
                continue;
            }

            // Consulta o lote
            $stmt = $mysqli->prepare("SELECT quantidade, valor_unitario, id_fornecedor, nf 
                                      FROM entrada_produto 
                                      WHERE id_entrada = ? AND id_empresa = ? AND id_produto = ? FOR UPDATE");
            $stmt->bind_param('iii', $id_lote, $id_empresa_origem, $id_produto);
            $stmt->execute();
            $stmt->store_result();
            if ($stmt->num_rows === 0) throw new Exception("Lote ID $id_lote inválido!");
            $stmt->bind_result($qtd_disponivel, $preco_unitario, $id_fornecedor_lote, $nf_lote);
            $stmt->fetch();
            $stmt->close();

            if ($qtd_disponivel < $qtd_retirada) {
                throw new Exception("Quantidade solicitada maior que disponível no lote ID $id_lote!");
            }

            // Aparelhos (IMEI / nº de série) marcados: precisam estar em estoque neste lote
            if (array_diff($aparelhos, array_keys(aparelhosNoLote($mysqli, (int) $id_lote, true)))) {
                throw new Exception("Um dos aparelhos marcados não está mais em estoque no lote ID $id_lote. Selecione novamente.");
            }
            if (count($aparelhos) > $qtd_retirada) {
                throw new Exception("Há mais IMEIs marcados do que a quantidade a retirar no lote ID $id_lote.");
            }

            // Atualiza o lote
            $nova_qtd_lote = $qtd_disponivel - $qtd_retirada;
            $stmt_update = $mysqli->prepare("UPDATE entrada_produto SET quantidade = ? WHERE id_entrada = ?");
            $stmt_update->bind_param('di', $nova_qtd_lote, $id_lote);
            $stmt_update->execute();
            $stmt_update->close();

            // Registra movimentação
            $stmt_mov = $mysqli->prepare("INSERT INTO estoque_movimento 
                (id_produto, tipo, id_origem, quantidade, data_movimento) 
                VALUES (?, 'saida', ?, ?, CURDATE())");
            $stmt_mov->bind_param('iid', $id_produto, $id_empresa_origem, $qtd_retirada);
            $stmt_mov->execute();
            $stmt_mov->close();

            // Registra saída de produto por lote
            $stmt_saida = $mysqli->prepare("INSERT INTO saida_produto 
                (id_empresa, id_produto, id_setor, responsavel, quantidade, valor_unitario, tipo_custo, id_lote, data_saida, numero_ticket, id_cidade, id_estado, observacao) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt_saida->bind_param(
                'iiisddsissiis',
                $id_empresa_saida,   // i
                $id_produto,         // i
                $id_setor,           // i
                $responsavel,        // s
                $qtd_retirada,       // d (double)
                $preco_unitario,     // d (double)
                $tipo_custo,         // s (string, não i)
                $id_lote,            // i
                $data_saida,         // s
                $numero_ticket,      // s
                $id_cidade,          // i
                $id_estado,          // i
                $observacao          // s
            );

            $stmt_saida->execute();
            $id_saida_nova = $mysqli->insert_id;
            $stmt_saida->close();

            $id_lote_destino = null;

            // Transferência: cria no destino um lote equivalente, para o produto poder sair de lá depois.
            // A observação identifica o lote e é usada em product_departure_edit.php.
            if ($id_empresa_destino) {
                $obs_lote   = "Transferência - saída #$id_saida_nova";
                $total_lote = round($qtd_retirada * (float) $preco_unitario, 2);
                $stmt_lote = $mysqli->prepare("INSERT INTO entrada_produto
                    (id_empresa, id_produto, id_fornecedor, quantidade, valor_unitario, frete, valor_total, data_entrada, nf, observacao)
                    VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?)");
                $stmt_lote->bind_param(
                    'iiidsdsss',
                    $id_empresa_destino, $id_produto, $id_fornecedor_lote, $qtd_retirada,
                    $preco_unitario, $total_lote, $data_saida, $nf_lote, $obs_lote
                );
                $stmt_lote->execute();
                $id_lote_destino = $mysqli->insert_id;
                $stmt_lote->close();
            }

            // Transferido continua em estoque, no lote do destino; os demais ficam como saída
            foreach ($aparelhos as $id_aparelho) {
                $stmt_ap = $mysqli->prepare("INSERT INTO saida_aparelhos (id_saida, id_aparelho) VALUES (?, ?)");
                $stmt_ap->bind_param('ii', $id_saida_nova, $id_aparelho);
                $stmt_ap->execute();

                if ($id_lote_destino) {
                    $stmt_ap = $mysqli->prepare("UPDATE produto_aparelhos SET id_lote = ? WHERE id = ?");
                    $stmt_ap->bind_param('ii', $id_lote_destino, $id_aparelho);
                } else {
                    $stmt_ap = $mysqli->prepare("UPDATE produto_aparelhos SET situacao = 'SAIDA' WHERE id = ?");
                    $stmt_ap->bind_param('i', $id_aparelho);
                }
                $stmt_ap->execute();
            }
            conferirAparelhosDoLote($mysqli, (int) $id_lote);

            $totalRetirar += $qtd_retirada;
        }

        if ($totalRetirar <= 0) {
            throw new Exception("Quantidade total inválida (zero)!");
        }

        // Atualiza o estoque total
        $stmt = $mysqli->prepare("SELECT quantidade FROM estoque WHERE id_empresa = ? AND id_produto = ? FOR UPDATE");
        $stmt->bind_param('ii', $id_empresa_origem, $id_produto);
        $stmt->execute();
        $stmt->store_result();
        if ($stmt->num_rows > 0) {
            $stmt->bind_result($quantidade_origem);
            $stmt->fetch();
            $nova_quantidade_origem = $quantidade_origem - $totalRetirar;
            if ($nova_quantidade_origem < 0) {
                throw new Exception("Estoque insuficiente para a empresa selecionada!");
            }
            $id_estoque_origem = (int) $saldosPorEmpresa[$id_empresa_origem][0]['id_estoque'];
            $stmt_update = $mysqli->prepare("UPDATE estoque SET quantidade = ? WHERE id_estoque = ?");
            $stmt_update->bind_param('ii', $nova_quantidade_origem, $id_estoque_origem);
            $stmt_update->execute();
            $stmt_update->close();
        } else {
            throw new Exception("Registro de estoque não encontrado para o produto e empresa selecionados!");
        }
        $stmt->close();

        // Registra transferência (se aplicável)
        if ($id_empresa_destino) {
            // Soma no estoque da empresa de destino
            $stmt_dest = $mysqli->prepare("SELECT id_estoque FROM estoque WHERE id_empresa = ? AND id_produto = ? LIMIT 1 FOR UPDATE");
            $stmt_dest->bind_param('ii', $id_empresa_destino, $id_produto);
            $stmt_dest->execute();
            $estoque_dest = $stmt_dest->get_result()->fetch_assoc();
            $stmt_dest->close();

            if ($estoque_dest) {
                $stmt_dest = $mysqli->prepare("UPDATE estoque SET quantidade = COALESCE(quantidade, 0) + ? WHERE id_estoque = ?");
                $stmt_dest->bind_param('di', $totalRetirar, $estoque_dest['id_estoque']);
            } else {
                $stmt_dest = $mysqli->prepare("INSERT INTO estoque (id_empresa, id_produto, quantidade) VALUES (?, ?, ?)");
                $stmt_dest->bind_param('iid', $id_empresa_destino, $id_produto, $totalRetirar);
            }
            $stmt_dest->execute();
            $stmt_dest->close();

            $stmt_transfer = $mysqli->prepare("INSERT INTO transferencia_estoque 
                (id_produto, id_empresa_origem, id_empresa_destino, quantidade, data_transferencia, observacao) 
                VALUES (?, ?, ?, ?, NOW(), ?)");
            $stmt_transfer->bind_param('iiiis', $id_produto, $id_empresa_origem, $id_empresa_destino, $totalRetirar, $observacao);
            $stmt_transfer->execute();
            $stmt_transfer->close();
        }

        // Verificação final dos pares: qualquer inconsistência desfaz a saída e a transferência.
        foreach ($pares as $idEmpresa) {
            ticConferirPar(ticLotes($mysqli, $idEmpresa, $id_produto, true), ticSaldos($mysqli, $idEmpresa, $id_produto, true));
        }
        $mysqli->commit();
        $emTransacao = false;
        $_SESSION['success'] = 'Saída de produto registrada com sucesso!';
    } catch (Throwable $e) {
        if ($emTransacao) $mysqli->rollback();
        if ($e instanceof mysqli_sql_exception) {
            error_log('Saída TIC: ' . $e->getMessage());
            $_SESSION['error'] = 'Erro no banco de dados. Nenhuma movimentação foi salva.';
        } else {
            $_SESSION['error'] = 'Erro ao registrar a saída de produto: ' . $e->getMessage();
        }
    }

    header("Location: product_departure.php");
    exit();
}

$mysqli->close();
?>
