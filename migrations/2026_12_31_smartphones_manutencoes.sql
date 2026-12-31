-- Mantém a tabela financeira já existente. Em instalações novas, cria a estrutura mínima usada pelo sistema.
CREATE TABLE IF NOT EXISTS manutencao_celular (
 id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
 descricao_servico VARCHAR(255) NOT NULL,
 imei VARCHAR(50) NOT NULL,
 data_servico DATE NOT NULL,
 valor DECIMAL(10,2) NOT NULL,
 tipo_custo VARCHAR(60) NOT NULL,
 responsavel VARCHAR(255) NOT NULL,
 observacao TEXT NULL,
 nota_fiscal VARCHAR(255) NULL,
 KEY idx_manut_data (data_servico),
 KEY idx_manut_imei (imei)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
-- Registro complementar; não move aparelhos nem altera os produtos/lotes.
CREATE TABLE IF NOT EXISTS smartphone_cadastro (
 imei CHAR(15) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 modelo VARCHAR(255) NULL,
 id_empresa INT NULL,
 id_setor INT NULL,
 responsavel VARCHAR(255) NULL,
 situacao_uso ENUM('NAO_CONFIRMADO','EM_USO','INATIVO') NOT NULL DEFAULT 'NAO_CONFIRMADO',
 garantia_ate DATE NULL,
 observacao TEXT NULL,
 versao INT NOT NULL DEFAULT 1,
 atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS smartphone_ordens (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 imei CHAR(15) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 imei_aberto CHAR(15) CHARACTER SET ascii COLLATE ascii_bin NULL,
 id_empresa INT NULL,
 responsavel VARCHAR(255) NOT NULL,
 ticket VARCHAR(50) NULL,
 descricao VARCHAR(255) NOT NULL,
 assistencia VARCHAR(255) NULL,
 observacao TEXT NULL,
 data_abertura DATE NOT NULL,
 previsao DATE NULL,
 status VARCHAR(32) NOT NULL,
 valor_orcamento DECIMAL(10,2) NULL,
 data_envio DATE NULL,
 data_recebimento DATE NULL,
 data_finalizacao DATE NULL,
 id_manutencao INT NULL UNIQUE,
 id_usuario INT NOT NULL,
 usuario_nome VARCHAR(255) NOT NULL,
 versao INT NOT NULL DEFAULT 1,
 atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uk_imei_aberto (imei_aberto),
 KEY idx_ordem_imei (imei),
 KEY idx_ordem_status (status,previsao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE IF NOT EXISTS smartphone_historico (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 imei VARCHAR(50) NOT NULL,
 id_ordem BIGINT UNSIGNED NULL,
 id_manutencao INT NULL,
 id_usuario INT NOT NULL,
 usuario_nome VARCHAR(255) NOT NULL,
 evento VARCHAR(60) NOT NULL,
 justificativa TEXT NULL,
 dados_antes LONGTEXT NULL,
 dados_depois LONGTEXT NULL,
 criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_sm_hist_imei (imei,id),
 KEY idx_sm_hist_ordem (id_ordem,id),
 KEY idx_sm_hist_manut (id_manutencao,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
