-- Extensões do cadastro, sem renumerar produtos ou alterar estoque/lotes.
CREATE TABLE IF NOT EXISTS produto_catalogo_meta (
    id_produto INT NOT NULL PRIMARY KEY,
    codigo_barras VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    UNIQUE KEY uk_catalogo_codigo_barras (codigo_barras),
    CONSTRAINT fk_catalogo_produto FOREIGN KEY (id_produto) REFERENCES produtos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS produto_catalogo_historico (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    id_produto INT NULL,
    id_categoria INT NULL,
    id_usuario INT NOT NULL,
    usuario_nome VARCHAR(255) NOT NULL,
    evento VARCHAR(24) NOT NULL,
    dados_antes LONGTEXT NULL,
    dados_depois LONGTEXT NULL,
    data_alteracao TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_catalogo_hist_produto (id_produto,id),
    KEY idx_catalogo_hist_categoria (id_categoria,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
