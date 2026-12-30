-- Cadastro de produtos com categoria, modelo, descrição, estoque mínimo e
-- controle de aparelhos por IMEI / número de série.
-- O sistema aplica este arquivo sozinho no primeiro acesso (product/produto_funcoes.php).
-- Pode ser executado mais de uma vez sem problema (MariaDB).

CREATE TABLE IF NOT EXISTS `categorias_produto` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `nome` VARCHAR(60) NOT NULL,
    `sugere_serie` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = marca o controle de IMEI ao escolher a categoria',
    UNIQUE KEY `uk_nome` (`nome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `categorias_produto` (`nome`, `sugere_serie`) VALUES
    ('Celular', 1), ('Tablet', 1), ('Notebook', 0), ('Computador', 0), ('Monitor', 0),
    ('TV e projetor', 0), ('Impressora', 0), ('Teclado, mouse e áudio', 0),
    ('Peças de computador', 0), ('Peças de notebook', 0), ('Armazenamento e memória', 0),
    ('Cabos e adaptadores', 0), ('Energia', 0), ('Rede e telefonia', 0),
    ('Suportes e acessórios', 0), ('Outros', 0);

ALTER TABLE `produtos`
    ADD COLUMN IF NOT EXISTS `id_categoria` INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `modelo` VARCHAR(100) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `descricao` TEXT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `estoque_minimo` INT DEFAULT NULL COMMENT 'Por empresa. NULL = padrão do sistema',
    ADD COLUMN IF NOT EXISTS `controla_serie` TINYINT(1) NOT NULL DEFAULT 0;

-- Um registro por aparelho. id_lote é o lote (entrada) em que ele está ou de onde saiu.
CREATE TABLE IF NOT EXISTS `produto_aparelhos` (
    `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `id_produto` INT NOT NULL,
    `numero_serie` VARCHAR(50) NOT NULL,
    `id_lote` INT NOT NULL,
    `situacao` ENUM('ESTOQUE','SAIDA') NOT NULL DEFAULT 'ESTOQUE',
    `criado_em` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_serie` (`numero_serie`),
    KEY `idx_lote` (`id_lote`, `situacao`),
    CONSTRAINT `fk_aparelho_produto` FOREIGN KEY (`id_produto`) REFERENCES `produtos` (`id`),
    CONSTRAINT `fk_aparelho_lote` FOREIGN KEY (`id_lote`) REFERENCES `entrada_produto` (`id_entrada`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Aparelhos de cada saída (inclusive transferências). Deve ser a última tabela criada:
-- a existência dela indica que a atualização terminou.
CREATE TABLE IF NOT EXISTS `saida_aparelhos` (
    `id_saida` INT NOT NULL,
    `id_aparelho` INT NOT NULL,
    PRIMARY KEY (`id_saida`, `id_aparelho`),
    KEY `idx_aparelho` (`id_aparelho`),
    CONSTRAINT `fk_sa_saida` FOREIGN KEY (`id_saida`) REFERENCES `saida_produto` (`id_saida`),
    CONSTRAINT `fk_sa_aparelho` FOREIGN KEY (`id_aparelho`) REFERENCES `produto_aparelhos` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
