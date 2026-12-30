-- Histórico das edições manuais de estoque (tela product_stock_edit.php).
-- O sistema cria esta tabela sozinho no primeiro uso; este arquivo serve de
-- documentação e para criar a tabela manualmente em uma migração de servidor.
--
-- Os nomes de usuário, empresa e produto são gravados junto com os IDs para
-- que o histórico continue legível mesmo se o cadastro mudar ou for excluído.

CREATE TABLE IF NOT EXISTS `estoque_historico` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `data_alteracao` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `id_usuario` INT NOT NULL,
    `usuario_nome` VARCHAR(255) NOT NULL,
    `id_estoque` INT NOT NULL,
    `empresa_nome` VARCHAR(255) NOT NULL,
    `produto_nome` VARCHAR(255) NOT NULL,
    `id_lote` INT DEFAULT NULL COMMENT 'NULL = alteração no total do estoque',
    `quantidade_anterior` INT DEFAULT NULL,
    `quantidade_nova` INT DEFAULT NULL,
    `valor_anterior` DECIMAL(10,2) DEFAULT NULL,
    `valor_novo` DECIMAL(10,2) DEFAULT NULL,
    KEY `idx_data` (`data_alteracao`),
    KEY `idx_estoque` (`id_estoque`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
