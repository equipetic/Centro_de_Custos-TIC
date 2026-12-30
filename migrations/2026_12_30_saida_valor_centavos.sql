-- O valor das saídas era guardado sem centavos (decimal(10,0)).
-- Aplicado por settings/corrigir_valores_saidas.php, que também recupera os centavos
-- das saídas antigas a partir do valor do lote de origem.
ALTER TABLE `saida_produto` MODIFY `valor_unitario` DECIMAL(10,2) DEFAULT NULL;
