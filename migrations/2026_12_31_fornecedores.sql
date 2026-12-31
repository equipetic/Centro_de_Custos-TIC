-- Dados complementares: mantém IDs, nomes, notas, entradas e vínculos originais.
CREATE TABLE IF NOT EXISTS fornecedor_meta (
 id_fornecedor INT NOT NULL PRIMARY KEY,
 cnpj CHAR(14) CHARACTER SET ascii COLLATE ascii_bin NULL,
 razao_social VARCHAR(255) NULL,
 contato VARCHAR(120) NULL,
 email VARCHAR(254) NULL,
 telefone VARCHAR(40) NULL,
 cidade VARCHAR(100) NULL,
 uf CHAR(2) NULL,
 observacoes TEXT NULL,
 atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uk_fornecedor_cnpj (cnpj)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS fornecedor_historico (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 id_fornecedor INT NOT NULL,
 id_usuario INT NOT NULL,
 usuario_nome VARCHAR(255) NOT NULL,
 evento VARCHAR(30) NOT NULL,
 motivo VARCHAR(1000) NULL,
 dados_antes LONGTEXT NULL,
 dados_depois LONGTEXT NULL,
 criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_fornecedor_historico (id_fornecedor,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
