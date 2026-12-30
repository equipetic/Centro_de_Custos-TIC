-- Adiciona o nível de acesso SUPERADMIN à tabela de usuários.
-- Rode este script uma única vez (via phpMyAdmin ou pelo cliente mysql)
-- antes de usar a opção "Alterar" do relatório de saída ou a opção
-- "Nível" na lista de usuários, pois ambas dependem do valor SUPERADMIN
-- existir na coluna nivel_acesso.
--
-- Como rodar pelo phpMyAdmin:
--   1. Abra http://localhost/phpmyadmin
--   2. Selecione o banco "centro_de_custos"
--   3. Aba "SQL" > cole o conteúdo abaixo > Executar

ALTER TABLE `usuarios`
    MODIFY `nivel_acesso` ENUM('ADMIN','USUARIO','SUPERADMIN') NOT NULL;

-- (Opcional) Promova o seu próprio usuário a Superadmin para poder usar
-- as novas opções. Troque o e-mail abaixo pelo seu usuário de login:
-- UPDATE `usuarios` SET `nivel_acesso` = 'SUPERADMIN' WHERE `email` = 'seu-email@dtel.com.br';
