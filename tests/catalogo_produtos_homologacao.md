# Homologação — cadastro de produtos

- **Antes de instalar:** backup normal do banco. A migração cria duas tabelas novas e não renumera nem altera saldos/lotes.
- Login ADMIN/SUPERADMIN: abrir Produtos. A migração é automática; se o banco não permitir CREATE TABLE, executar `migrations/2026_12_31_catalogo_produtos.sql`.
- Conferir KPIs, busca por nome, código TIC, ID, marca, modelo, IMEI e código de barras; combinar filtros, ordenar, paginar, exportar o recorte completo em CSV. Importar a coluna de código de barras como texto no Excel para preservar zeros.
- Criar produto de teste com categoria, nome, marca, modelo e código de barras opcional. Conferir código TIC baseado no ID e histórico da criação.
- Testar outro cadastro com mesma identidade (nome, marca, modelo; ignora acentos, caixa e espaços excedentes), inclusive com produto inativo: bloqueado. Produto apenas semelhante mantém alerta com confirmação. Edição sem mudar a identidade de uma duplicata antiga é permitida para manutenção; não há fusão automática.
- Testar código de barras duplicado, inclusive de produto inativo. Deve bloquear.
- Editar mínimo padrão, categoria e descrição; verificar ficha e histórico antes/depois. Duas abas de edição: a segunda gravação stale deve ser recusada.
- Categoria: criar, editar nome, alternar sugestão de controle. O ID e os vínculos não mudam; não há exclusão.
- Produto sem saldo, lotes não zerados, aparelhos em estoque nem registros inconsistentes: desativar e reativar; conferir filtro Inativos e histórico. Produto com saldo positivo/negativo, lote não zerado, aparelho em estoque, estoque duplicado ou sem empresa: desativação bloqueada.
- Confirmar entrada/saída/transferência com produto inativo via formulário antigo ou POST direto: recusadas. Para mudar quantidades em saída histórica ou conciliar saldo positivo, reativar primeiro. A desativação e os movimentos compartilham o lock na linha do produto.
- Perfil USUARIO mantém cadastrar/editar e consultar, mas não pode desativar/reativar, gerenciar categorias nem ver histórico cadastral. O servidor também rejeita POST direto sem permissão/CSRF.
- Conferir fichas com lotes consumidos, fornecedor, saldo por empresa, último preço de compra (quando disponível, sem transferências modernas identificadas) e saídas recentes. A consulta não altera estoque.
- Testes de regras: `php tests/catalog_rules_test.php`. A homologação MySQL/MariaDB é necessária em uma cópia do banco antes da operação normal.
