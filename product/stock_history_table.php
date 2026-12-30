<?php
// Cria a tabela de histórico de estoque caso ainda não exista.
// Chame sempre FORA de uma transação: CREATE TABLE confirma a transação aberta.
function garantirTabelaHistorico(mysqli $mysqli): void {
    $existe = $mysqli->query("SHOW TABLES LIKE 'estoque_historico'");
    if ($existe->num_rows === 0) {
        $mysqli->query(file_get_contents(__DIR__ . '/../migrations/2026_12_28_add_estoque_historico.sql'));
    }
    // IMEIs incluídos ou removidos na edição do estoque
    if ($mysqli->query("SHOW COLUMNS FROM estoque_historico LIKE 'detalhe'")->num_rows === 0) {
        $mysqli->query("ALTER TABLE estoque_historico ADD COLUMN IF NOT EXISTS detalhe TEXT DEFAULT NULL");
    }
}
