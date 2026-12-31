# Homologação — recebimentos TIC

- Faça backup usual. A migração cria duas tabelas novas; não altera entradas/estoques anteriores. Abertura da tela tenta aplicar automaticamente; sem permissão CREATE, executar migrations/2026_12_31_entrada_documentos.sql.
- Use banco de homologação ou um recebimento real a ser lançado; não invente notas de produção.
- Registre 2 produtos com subtotais R$100 e R$200 e frete R$1,00. A prévia deve ratear R$0,33/R$0,67, total R$301,00. Confirme e verifique um documento com dois lotes, estoque de ambos e total do Dashboard.
- Teste um frete de R$0,01 com três subtotais iguais. A soma precisa ser R$0,01, sem centavo faltando.
- Confirme a nota com uma chave válida ou número/série; tente repetir a nota (inclusive nova aba). Bloqueio. Sem referência fiscal, repetição idêntica ou mesmo anexo é sinalizada e exige confirmação explícita de compra distinta; duplo clique/reenvio do mesmo token é bloqueado.
- Teste um produto com preço anormal (regra existente de 3x ou primeira compra muito alta), confira as últimas compras e tente confirmar sem marcar a autorização. Não registre se o valor estiver incorreto.
- Teste produto controlado por série, incluindo dois itens com o mesmo IMEI: rejeição. Teste lote/estoque divergente ou produto inativo: rejeição. Em uma nota com duas linhas, uma falha deve impedir a gravação de ambas.
- Anexe PDF ou DOCX válido (até 2 MB). Verifique o mesmo arquivo nos dois lotes e no comprovante. Arquivos inválidos devem ser recusados.
- Importe XML autorizado com dois itens, confira empresa/fornecedor, unidade comercial, quantidade, código de barras quando houver, total, frete e preços; vincule cada item ao catálogo. A importação é local para preencher os campos e não lança estoque. Valores fracionários ou preço incompatível exigem preenchimento manual. Impostos, descontos e outras despesas não são contabilizados automaticamente. A data de emissão não substitui a data física de entrada. O XML não é arquivado pelo importador; anexe o PDF/DOCX se necessário.
- Confira relatório e CSV: saldo atual do lote separado da quantidade original (somente novos recebimentos). Transferências continuam sem duplicar custo de compra. Comprovante mostra responsável, data, valores, séries e confirmações. Ajustes de estoque posteriores não alteram o snapshot original.
- Teste de regras: php tests/entry_rules_test.php. Homologar transações e migração em MySQL/MariaDB antes do uso regular.
