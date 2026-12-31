# Homologação — mínimo por empresa e estoque parado

1. Em Gestão de estoque (ADMIN ou SUPERADMIN), clique no valor na coluna Mín. de um produto ativo com registro único de estoque.
2. Guarde o mínimo padrão e configure 5 em uma empresa. Confirme a indicação Personalizado, a reposição e o alerta de estoque. Verifique se outra empresa com o mesmo produto continua com seu mínimo próprio/padrão.
3. Configure 0: a sugestão de reposição deve desaparecer; um saldo zerado continua sendo mostrado como zerado. Restaure o padrão. Nenhum saldo, lote ou IMEI deve ter sido alterado.
4. Valide com usuário comum: pode consultar, mas não alterar o mínimo (POST direto deve ser negado).
5. Na aba Estoque parado, verifique os períodos 30/60/90/180 dias (cumulativos) e Data não confiável. Confira entradas e saídas conhecidas, inclusive uma transferência com lote no destino; itens sem saldo não entram.
6. Confira um registro com divergência ou preço inválido: aparece na lista, mas não entra na estimativa financeira. CSV deve corresponder ao recorte completo, inclusive fora da primeira página.
7. Reabra a central de conciliação e o Dashboard e confira os indicadores.

A tabela de mínimos é criada no primeiro acesso de administrador à Gestão de estoque/detalhes. Caso falte permissão CREATE, execute migrations/2026_12_31_estoque_minimos.sql. O padrão segue funcionando enquanto a tabela não existir. A migração é idempotente.

Teste de regras puras: `php tests/stock_minimum_rules_test.php`.
