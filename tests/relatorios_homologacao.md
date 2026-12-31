# Homologação dos relatórios de entradas e saídas
Atualização somente de leitura: nenhuma migração nova nem alteração de estoque.

1. Rodar `php tests/report_rules_test.php`. Para Excel nativo, habilitar a extensão PHP ZIP se ela não estiver disponível; CSV continua funcionando.
2. Comparar o valor do relatório com o card correspondente da dashboard: empresa e competência iguais, movimentação compras/saídas com custo. Entradas usam valor_total original (inclui frete); saídas usam quantidade × valor_unitario registrado. Valores ausentes não são preenchidos com preço atual.
3. Confirmar que os lotes criados por transferências e saídas que geraram lote no destino não entram no custo. Transferências históricas sem lote no destino mantêm o critério de custo legado. Valor transferido é referência, não custo adicional.
4. Filtrar por empresa, datas (inclusive somente início/fim), competência MM-AAAA, produto/nome/código/barras, fornecedor e NF. Em saídas, testar ticket com zeros iniciais, setor, responsável e classificação de custo. Usar os filtros em conjunto.
5. Agrupar entradas por recebimento/NF e saídas por empresa/chamado. Entradas históricas sem documento agrupam somente anexo de extensão conhecida + empresa + fornecedor + data, sem atribuir uma identidade fiscal inexistente. Registros sem anexo ou chamado ficam separados. Abrir Itens e comprovante.
6. Comparar somas dos grupos com a visão detalhada e indicadores para os mesmos filtros. Quando filtrar parte de um documento, só os itens encontrados compõem seus totais; comprovante original permanece integral.
7. Confirmar quantidade original em recebimentos novos e ausência dela em compras históricas, mesmo quando o saldo é positivo. Valores desconhecidos devem ficar explícitos.
8. Exportar CSV e Excel: o arquivo contém todos os detalhes filtrados (independente da página ou visualização), colunas de custo e transferência separadas e ID do comprovante. Confirmar ticket/IMEI com zeros à esquerda no Excel nativo. Abrir PDF pela impressão, conferir que contém todos os grupos ou detalhes dos filtros, não só a página.
9. Ordenar, paginar, limpar filtros, abrir nota fiscal e editar saída usando SUPERADMIN. Operadores normais não recebem a ação de editar.
10. CSV não usa fórmulas para IDs. Excel salva texto literal e mantém números monetários como células numéricas. Textos maiores que o limite de célula de Excel são sinalizados como truncados; CSV mantém o texto completo. Impressão acima de 5.000 linhas solicita refinamento; exportação mantém a seleção integral (respeita limite de linhas do Excel).
