<?php
// Funções compartilhadas pela saída PEPS e pela conciliação de estoque.
require_once(__DIR__ . '/produto_funcoes.php');

function ticQuantidade($valor, int $minimo = 0): int {
    if (!is_string($valor) && !is_int($valor)) throw new DomainException('Quantidade inválida.');
    $qtd = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimo, 'max_range' => 2147483647]]);
    if ($qtd === false) throw new DomainException('Informe uma quantidade inteira válida.');
    return $qtd;
}

function ticLotes(mysqli $db, int $empresa, int $produto, bool $travar = false): array {
    $stmt = $db->prepare("SELECT id_entrada, quantidade, valor_unitario, data_entrada, id_fornecedor, nf, observacao
        FROM entrada_produto WHERE id_empresa = ? AND id_produto = ?
        ORDER BY data_entrada IS NULL, data_entrada ASC, id_entrada ASC" . ($travar ? ' FOR UPDATE' : ''));
    $stmt->bind_param('ii', $empresa, $produto);
    $stmt->execute();
    $resultado = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $lotes = [];
    foreach ($resultado as $lote) {
        $id = (int) $lote['id_entrada'];
        $lote['quantidade'] = (int) $lote['quantidade'];
        $lote['aparelhos'] = aparelhosNoLote($db, $id, $travar);
        $lotes[$id] = $lote;
    }
    return $lotes;
}

function ticSaldos(mysqli $db, int $empresa, int $produto, bool $travar = false): array {
    $stmt = $db->prepare("SELECT id_estoque, quantidade FROM estoque WHERE id_empresa = ? AND id_produto = ? ORDER BY id_estoque"
        . ($travar ? ' FOR UPDATE' : ''));
    $stmt->bind_param('ii', $empresa, $produto);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function ticSomaLotes(array $lotes): int {
    return (int) array_sum(array_column($lotes, 'quantidade'));
}

function ticExigeManual(array $lotes, bool $controlaSerie): bool {
    if ($controlaSerie) return true;
    foreach ($lotes as $lote) if (!empty($lote['aparelhos'])) return true;
    return false;
}

// Rejeita movimentações automáticas/manuais que propagariam saldos inconsistentes.
function ticConferirPar(array $lotes, array $saldos, bool $aceitaVazio = false): void {
    $soma = ticSomaLotes($lotes);
    foreach ($lotes as $lote) {
        if ($lote['quantidade'] < 0 || count($lote['aparelhos']) > $lote['quantidade'])
            throw new DomainException('Há saldo de lote ou IMEI inconsistente. Faça a conferência do estoque.');
    }
    if ($aceitaVazio && !$saldos && $soma === 0) return;
    if (count($saldos) !== 1 || (int) $saldos[0]['quantidade'] < 0 || (int) $saldos[0]['quantidade'] !== $soma)
        throw new DomainException('Estoque e lotes divergentes. Solicite a conciliação antes de movimentar este produto.');
}

// Os lotes vêm em ordem de data de entrada, com ID como desempate.
// Datas desconhecidas ficam por último; IMEIs são obrigatoriamente escolhidos pelo operador.
function ticAlocarPeps(array $lotes, int $solicitado): array {
    if ($solicitado <= 0) throw new DomainException('Informe a quantidade de saída.');
    $restante = $solicitado;
    $selecao = [];
    foreach ($lotes as $id => $lote) {
        if ($restante === 0) break;
        if (!empty($lote['aparelhos'])) throw new DomainException('Selecione manualmente os aparelhos identificados.');
        $retirar = min($restante, max(0, (int) $lote['quantidade']));
        if (!$retirar) continue;
        if ($lote['valor_unitario'] === null || (float) $lote['valor_unitario'] < 0)
            throw new DomainException('O lote selecionado não possui preço válido. Confira o valor antes da saída.');
        $selecao[(int) $id] = $retirar;
        $restante -= $retirar;
    }
    if ($restante !== 0) throw new DomainException('Quantidade solicitada maior que o saldo disponível.');
    return $selecao;
}

function ticSelecaoManual(array $lotes, $enviados, $series, int $solicitado): array {
    if (!is_array($enviados) || !is_array($series)) throw new DomainException('Seleção de lotes inválida.');
    $selecao = [];
    foreach ($enviados as $id => $qtd) {
        $id = ticQuantidade($id, 1);
        $qtd = $qtd === '' ? 0 : ticQuantidade($qtd);
        if (!isset($lotes[$id])) throw new DomainException('Lote inválido ou não pertence à empresa/produto.');
        if ($qtd > (int) $lotes[$id]['quantidade']) throw new DomainException('Quantidade indisponível no lote.');
        if ($qtd > 0) {
            if ($lotes[$id]['valor_unitario'] === null || (float) $lotes[$id]['valor_unitario'] < 0)
                throw new DomainException('O lote selecionado não possui preço válido.');
            $selecao[$id] = $qtd;
        }
    }
    foreach ($series as $id => $ids) {
        $id = ticQuantidade($id, 1);
        if (!isset($lotes[$id]) || !is_array($ids)) throw new DomainException('Seleção de série inválida.');
        $validos = [];
        foreach ($ids as $ap) $validos[] = ticQuantidade($ap, 1);
        if (count(array_unique($validos)) !== count($validos) || array_diff($validos, array_keys($lotes[$id]['aparelhos'])))
            throw new DomainException('IMEI duplicado, indisponível ou de outro lote.');
        if (count($validos) > ($selecao[$id] ?? 0)) throw new DomainException('Marque somente os aparelhos que irão sair.');
    }
    foreach ($selecao as $id => $qtd) {
        $n = count($series[$id] ?? []);
        if ((int) $lotes[$id]['quantidade'] - $qtd < count($lotes[$id]['aparelhos']) - $n)
            throw new DomainException('Marque os IMEIs dos aparelhos identificados que irão sair.');
    }
    if (array_sum($selecao) !== $solicitado) throw new DomainException('A quantidade total não confere com os lotes selecionados.');
    return $selecao;
}

function ticSnapshot(array $lotes, array $saldos, bool $controlaSerie): string {
    return hash('sha256', serialize([$lotes, $saldos, $controlaSerie]));
}

// Recebe quantidades físicas por lote; não cria lotes nem altera preço ou série.
function ticPlanoConciliacao(array $lotes, array $saldos, bool $controlaSerie, $enviados, int $fisico): array {
    if (count($saldos) !== 1 || !$lotes || !is_array($enviados) || count($enviados) !== count($lotes))
        throw new DomainException('Conciliação indisponível: revise cadastros, lotes ausentes ou duplicados.');
    $novos = [];
    foreach ($lotes as $id => $lote) {
        if (!array_key_exists($id, $enviados)) throw new DomainException('Confira todos os lotes.');
        $qtd = ticQuantidade($enviados[$id]);
        if ($qtd < count($lote['aparelhos'])) throw new DomainException('A quantidade não pode ser inferior aos IMEIs/séries do lote #' . $id . '.');
        if (($controlaSerie || $lote['aparelhos']) && $qtd > $lote['quantidade'])
            throw new DomainException('Não é possível aumentar um lote controlado por série sem registrar os aparelhos.');
        if ($qtd > 0 && ($lote['valor_unitario'] === null || (float) $lote['valor_unitario'] < 0))
            throw new DomainException('O lote #' . $id . ' precisa de preço válido antes da conciliação.');
        $novos[$id] = $qtd;
    }
    if (array_sum($novos) !== $fisico) throw new DomainException('A soma dos lotes conferidos precisa ser igual ao estoque físico informado.');
    return $novos;
}
