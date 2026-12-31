<?php
require_once(__DIR__ . '/produto_funcoes.php');

// A consulta não cria tabelas. Antes da migração, usa-se apenas o mínimo global.
function ticTabelaExiste(mysqli $db, string $nome): bool {
    $stmt = $db->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    if (!$stmt) throw new RuntimeException('Não foi possível verificar a estrutura.');
    try {
        if (!$stmt->bind_param('s', $nome) || !$stmt->execute()) throw new RuntimeException('Não foi possível verificar a estrutura.');
        return (bool) $stmt->get_result()->fetch_row();
    } finally { $stmt->close(); }
}

function ticGarantirMinimos(mysqli $db): void {
    if (ticTabelaExiste($db, 'estoque_minimos')) return;
    $sql = file_get_contents(__DIR__ . '/../migrations/2026_12_31_estoque_minimos.sql');
    if ($sql === false || !$db->query($sql)) throw new RuntimeException('Não foi possível criar a tabela de mínimos.');
}

// Alias do estoque é fornecido apenas pelo código, nunca pela requisição.
function ticJoinMinimos(mysqli $db, string $alias): string {
    if (!in_array($alias, ['x', 'e'], true)) throw new InvalidArgumentException('Alias inválido.');
    $tabela = ticTabelaExiste($db, 'estoque_minimos') ? 'estoque_minimos' :
        '(SELECT NULL AS id_empresa, NULL AS id_produto, NULL AS quantidade_minima WHERE 1 = 0)';
    return " LEFT JOIN $tabela mn ON mn.id_empresa = $alias.id_empresa AND mn.id_produto = $alias.id_produto ";
}

function ticSqlMinimo(): string {
    return 'GREATEST(0, COALESCE(mn.quantidade_minima, p.estoque_minimo, ' . ESTOQUE_MINIMO_PADRAO . '))';
}

function ticMinimoInformado($valor): int {
    if (!is_string($valor) || !preg_match('/^[0-9]{1,10}$/D', $valor) || (float) $valor > 1000000)
        throw new DomainException('Informe um mínimo inteiro entre 0 e 1.000.000.');
    return (int) $valor;
}

function ticMinimoEfetivo($personalizado, $padrao): int {
    return max(0, (int) ($personalizado ?? $padrao ?? ESTOQUE_MINIMO_PADRAO));
}

function ticDiasParados($dias): ?int {
    return $dias === null || (int) $dias < 0 ? null : (int) $dias;
}
