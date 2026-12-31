<?php
require_once(__DIR__.'/departure_rules.php');
// Mantém o lançamento por lote, a transferência, os vínculos de série e a conferência do handler original.
// O chamador já abriu a transação e travou todos os produtos/pares em ordem estável.
function departureMove(mysqli $mysqli,int $doc,array $p,array $plan): void {
    $id_empresa_origem=$p['origem'];$id_empresa_destino=$p['destino'];$id_empresa_saida=$id_empresa_destino?:$id_empresa_origem;
    $id_setor=$p['setor'];$responsavel=$p['responsavel'];$tipo_custo=$p['tipo'];$data_saida=$p['data'];$numero_ticket=$p['ticket'];
    $id_cidade=$p['cidade'];$id_estado=$p['estado'];$observacao=$p['observacao'];
    foreach($p['itens'] as $id_produto=>$item){
        $state=$plan['states'][$id_produto];$pares=$state['pares'];$saldosPorEmpresa=$state['saldos'];
        $lotesSelecionados=$state['selected'];$aparelhosPorLote=$item['series'];$linesByLot=[];
        foreach($plan['lines'] as $line) if($line['produto']===$id_produto) $linesByLot[$line['lote']]=$line;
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
                'iiisississiis',
                $id_empresa_saida,   // i
                $id_produto,         // i
                $id_setor,           // i
                $responsavel,        // s
                $qtd_retirada,       // i
                $preco_unitario,     // s (decimal exato)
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
                $total_lote = $linesByLot[(int)$id_lote]['subtotal'];
                $stmt_lote = $mysqli->prepare("INSERT INTO entrada_produto
                    (id_empresa, id_produto, id_fornecedor, quantidade, valor_unitario, frete, valor_total, data_entrada, nf, observacao)
                    VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?)");
                $stmt_lote->bind_param(
                    'iiiisssss',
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

            departureRecordLine($mysqli, $doc, $id_saida_nova, $linesByLot[(int)$id_lote], $id_lote_destino);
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

    }
}
