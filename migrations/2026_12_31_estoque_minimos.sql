-- Mínimo específico por empresa/produto. Sem alterações nas quantidades ou nos lotes.
CREATE TABLE IF NOT EXISTS estoque_minimos (
    id_empresa INT NOT NULL,
    id_produto INT NOT NULL,
    quantidade_minima INT UNSIGNED NOT NULL,
    atualizado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    atualizado_por INT NULL,
    PRIMARY KEY (id_empresa, id_produto),
    KEY idx_minimo_produto (id_produto),
    CONSTRAINT fk_minimo_empresa FOREIGN KEY (id_empresa) REFERENCES empresas(id) ON DELETE CASCADE,
    CONSTRAINT fk_minimo_produto FOREIGN KEY (id_produto) REFERENCES produtos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
