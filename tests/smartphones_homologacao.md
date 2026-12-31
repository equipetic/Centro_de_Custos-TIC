# Homologação — Smartphones e manutenções
1. Faça backup e atualize a aplicação. Abra Smartphones > Manutenções; confira se a migração criou apenas as tabelas novas. Se não houver privilégio de CREATE, execute a migração 2026_12_31_smartphones_manutencoes.sql com o administrador do banco.
2. Compare os registros e totais do relatório anterior com a aba Serviços realizados (mesma competência); os históricos não devem mudar.
3. Em banco de homologação, abra uma ordem com IMEI de teste (15 dígitos). Duplique a requisição e confira que a ordem não se repete; outra ordem aberta para o mesmo IMEI deve ser bloqueada.
4. Envie à assistência, registre orçamento, aprove, informe reparo e recebimento. Confirme que não há lançamento de custo nem alteração de saldo/lote. Confira prazo, filtros e histórico.
5. Tente finalizar com custo positivo sem nota fiscal; deve bloquear. Finalize com valor real, NF e confirmação. Confira uma única linha de serviço e o mesmo valor no dashboard geral. Reenvie o formulário: não pode duplicar.
6. Abra outra ordem, avance por garantia sem orçamento quando aplicável, receba e finalize com zero e justificativa. Teste cancelamento sem custo. Teste registro direto de serviço concluído.
7. Verifique cadastro complementar: saída de estoque não confirma utilização; tentativa de confirmar uso/inativação de IMEI em estoque deve ser bloqueada. Nome do produto e origem de lote não podem ser alterados por este módulo. Confira histórico e custo acumulado.
8. Corrija um serviço como administrador com justificativa; confira log, valor e vínculo. Usuário comum não pode corrigir nem excluir. Teste exportação CSV com filtros.
9. Com PHP 8 e extensões mysqli, mbstring e fileinfo, execute `php tests/smartphone_rules_test.php` e `php -l` nos arquivos PHP. Confirme as quatro tabelas InnoDB e permissões de gravação à pasta uploads.
