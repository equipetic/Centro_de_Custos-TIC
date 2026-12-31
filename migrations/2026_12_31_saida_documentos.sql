-- Documentos agrupados de saída. Nenhum registro legado é regravado.
CREATE TABLE IF NOT EXISTS saida_documentos (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 token CHAR(64) NOT NULL UNIQUE,
 id_usuario INT NOT NULL,
 usuario_nome VARCHAR(255) NOT NULL,
 numero_ticket VARCHAR(50) NOT NULL,
 id_empresa_origem INT NOT NULL,
 id_empresa_destino INT NULL,
 dados_originais LONGTEXT NOT NULL,
 duplicidade_confirmada TINYINT(1) NOT NULL DEFAULT 0,
 criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_saida_doc_ticket (numero_ticket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS saida_documento_itens (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 id_documento BIGINT UNSIGNED NOT NULL,
 id_saida INT NOT NULL UNIQUE,
 dados_originais LONGTEXT NOT NULL,
 KEY idx_saida_doc_item (id_documento),
 CONSTRAINT fk_saida_doc_item FOREIGN KEY (id_documento) REFERENCES saida_documentos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS saida_documento_historico (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 id_documento BIGINT UNSIGNED NOT NULL,
 id_saida INT NOT NULL,
 id_usuario INT NOT NULL,
 usuario_nome VARCHAR(255) NOT NULL,
 dados_antes LONGTEXT NOT NULL,
 dados_depois LONGTEXT NOT NULL,
 criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_saida_doc_hist (id_documento,id),
 CONSTRAINT fk_saida_doc_hist FOREIGN KEY (id_documento) REFERENCES saida_documentos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
