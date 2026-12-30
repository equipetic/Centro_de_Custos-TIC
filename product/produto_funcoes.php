<?php
// Funções do cadastro de produtos e do controle de aparelhos (IMEI / nº de série).

const ESTOQUE_MINIMO_PADRAO = 3; // usado quando o produto não define o próprio mínimo

// Cria as tabelas e colunas novas no primeiro acesso. Chame fora de transação.
function garantirEstruturaProdutos(mysqli $mysqli): void {
    $pronto = fn() => $mysqli->query("SHOW TABLES LIKE 'saida_aparelhos'")->num_rows > 0;
    if ($pronto()) return;

    $mysqli->query("SELECT GET_LOCK('estrutura_produtos', 30)")->free();
    try {
        if ($pronto()) return;
        $sql = file_get_contents(__DIR__ . '/../migrations/2026_12_30_produtos_e_aparelhos.sql');
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) as $comando) {
            if (trim($comando) !== '') $mysqli->query($comando);
        }
    } finally {
        $mysqli->query("SELECT RELEASE_LOCK('estrutura_produtos')")->free();
    }
}

function h($v): string {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

// "Galaxy A57 128GB (Samsung · SM-A576B)", sem repetir o que o nome já diz
function rotuloProduto(array $p): string {
    $extras = [];
    foreach (['marca', 'modelo'] as $campo) {
        $v = trim((string) ($p[$campo] ?? ''));
        if ($v !== '' && mb_stripos($p['nome'], $v) === false) $extras[] = $v;
    }
    return trim($p['nome']) . ($extras ? ' (' . implode(' · ', $extras) . ')' : '');
}

/* ===== Produtos parecidos ===== */

function palavrasProduto(string $texto): array {
    $texto = strtr(mb_strtolower($texto, 'UTF-8'), [
        'á'=>'a','à'=>'a','â'=>'a','ã'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ü'=>'u','ç'=>'c',
    ]);
    preg_match_all('/[a-z0-9]+/', $texto, $m);
    return array_values(array_unique($m[0]));
}

// Produtos ativos parecidos, do mais para o menos parecido (semelhança de 0 a 1)
function produtosParecidos(mysqli $mysqli, string $nome, string $marca, string $modelo, int $ignorar_id = 0): array {
    $busca = palavrasProduto("$nome $marca $modelo");
    if (!palavrasProduto($nome)) return [];

    $achados = [];
    $res = $mysqli->query("SELECT id, nome, marca, modelo FROM produtos WHERE ativo = 1");
    while ($p = $res->fetch_assoc()) {
        if ((int) $p['id'] === $ignorar_id) continue;
        $outro = palavrasProduto("{$p['nome']} {$p['marca']} {$p['modelo']}");
        if (!$outro) continue;
        $comuns     = count(array_intersect($busca, $outro));
        $semelhanca = 2 * $comuns / (count($busca) + count($outro));
        // Nome curto contido em um nome longo: aparece na sugestão, sem exigir confirmação ao salvar
        if (count($busca) >= 3) $semelhanca = max($semelhanca, 0.79 * $comuns / count($busca));
        if ($semelhanca >= 0.6) {
            $achados[] = ['id' => (int) $p['id'], 'rotulo' => rotuloProduto($p), 'semelhanca' => $semelhanca];
        }
    }
    usort($achados, fn($a, $b) => $b['semelhanca'] <=> $a['semelhanca']);
    return array_slice($achados, 0, 5);
}

/* ===== Aparelhos (IMEI / nº de série) ===== */

// Lê uma lista com um IMEI / nº de série por linha (também aceita vírgula ou ponto e vírgula)
function lerSeries(string $texto): array {
    $series = [];
    foreach (preg_split('/[\r\n,;]+/', $texto) as $linha) {
        $s = strtoupper(trim($linha));
        if ($s === '') continue;
        $so_digitos = preg_replace('/[\s.\-\/]/', '', $s);
        if (preg_match('/^\d{15}$/', $so_digitos)) $s = $so_digitos; // IMEI digitado com separadores
        if (!preg_match('/^[A-Z0-9][A-Z0-9.\-\/_]{3,49}$/', $s)) {
            throw new Exception("IMEI / nº de série inválido: \"$s\". Use um por linha, sem espaços.");
        }
        if (isset($series[$s])) throw new Exception("O IMEI / nº de série $s está repetido na lista.");
        $series[$s] = true;
    }
    return array_map('strval', array_keys($series));
}

// Aparelhos em estoque em um lote: [id => numero_serie]
function aparelhosNoLote(mysqli $mysqli, int $id_lote, bool $travar = false): array {
    $stmt = $mysqli->prepare("SELECT id, numero_serie FROM produto_aparelhos
                              WHERE id_lote = ? AND situacao = 'ESTOQUE' ORDER BY numero_serie" . ($travar ? ' FOR UPDATE' : ''));
    $stmt->bind_param('i', $id_lote);
    $stmt->execute();
    return array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'numero_serie', 'id');
}

// Coloca aparelhos em um lote. Um aparelho que já saiu pode voltar em uma nova entrada.
function registrarAparelhos(mysqli $mysqli, int $id_produto, int $id_lote, array $series): void {
    $busca = $mysqli->prepare("SELECT a.id, a.id_produto, a.situacao, p.nome FROM produto_aparelhos a
                               JOIN produtos p ON p.id = a.id_produto WHERE a.numero_serie = ? FOR UPDATE");
    $novo  = $mysqli->prepare("INSERT INTO produto_aparelhos (id_produto, numero_serie, id_lote) VALUES (?, ?, ?)");
    $volta = $mysqli->prepare("UPDATE produto_aparelhos SET id_lote = ?, situacao = 'ESTOQUE' WHERE id = ?");
    foreach ($series as $serie) {
        $busca->bind_param('s', $serie);
        $busca->execute();
        $a = $busca->get_result()->fetch_assoc();
        if (!$a) {
            $novo->bind_param('isi', $id_produto, $serie, $id_lote);
            $novo->execute();
        } elseif ($a['situacao'] === 'SAIDA' && (int) $a['id_produto'] === $id_produto) {
            $volta->bind_param('ii', $id_lote, $a['id']);
            $volta->execute();
        } else {
            throw new Exception("O IMEI / nº de série $serie já está cadastrado em \"{$a['nome']}\"" .
                ($a['situacao'] === 'ESTOQUE' ? ', em estoque.' : '.'));
        }
    }
}

// Garante que o lote não fique com mais aparelhos identificados do que a quantidade em estoque
function conferirAparelhosDoLote(mysqli $mysqli, int $id_lote): void {
    $stmt = $mysqli->prepare("SELECT quantidade FROM entrada_produto WHERE id_entrada = ?");
    $stmt->bind_param('i', $id_lote);
    $stmt->execute();
    $qtd = (int) ($stmt->get_result()->fetch_assoc()['quantidade'] ?? 0);
    $n = count(aparelhosNoLote($mysqli, $id_lote));
    if ($n > $qtd) {
        throw new Exception("O lote #$id_lote tem $n aparelho(s) identificado(s), mas ficaria com quantidade $qtd. Selecione os IMEIs que estão saindo.");
    }
}

/* ===== Conferência do valor de compra ===== */

const LIMITE_VARIACAO_VALOR = 3;     // avisa se for 3 vezes maior ou menor que o habitual
const VALOR_ALTO_SEM_HISTORICO = 10000; // avisa na primeira compra acima disso

// Lê "1.898,95", "1898,95", "1898.95" e "1.898"
function lerMoeda($valor): float {
    $v = preg_replace('/[^0-9.,]/', '', (string) $valor);
    if (strpos($v, ',') !== false)                       $v = str_replace(',', '.', str_replace('.', '', $v));
    elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $v))     $v = str_replace('.', '', $v);
    return round((float) $v, 2);
}

// Compara com as últimas 5 compras do produto (transferências não contam).
// Retorna ['aviso' => texto ou null, 'compras' => [['data' => ..., 'valor' => ...], ...]]
function conferirValorCompra(mysqli $mysqli, int $id_produto, float $valor): array {
    $stmt = $mysqli->prepare("SELECT data_entrada, valor_unitario FROM entrada_produto
                              WHERE id_produto = ? AND valor_unitario > 0
                                AND (observacao IS NULL OR observacao NOT LIKE 'Transferência - saída #%')
                              ORDER BY id_entrada DESC LIMIT 5");
    $stmt->bind_param('i', $id_produto);
    $stmt->execute();
    $compras = array_map(
        fn($c) => ['data' => $c['data_entrada'] ? date('d/m/Y', strtotime($c['data_entrada'])) : '', 'valor' => (float) $c['valor_unitario']],
        $stmt->get_result()->fetch_all(MYSQLI_ASSOC)
    );

    $moeda = fn(float $v) => 'R$ ' . number_format($v, 2, ',', '.');
    $aviso = null;
    if ($compras) {
        // O valor do meio não se deixa levar por uma compra antiga digitada errada
        $valores = array_column($compras, 'valor');
        sort($valores);
        $habitual = $valores[intdiv(count($valores) - 1, 2)];
        if ($valor > $habitual * LIMITE_VARIACAO_VALOR) {
            $aviso = $moeda($valor) . ' é muito maior que o habitual deste produto (' . $moeda($habitual) . ').';
        } elseif ($valor < $habitual / LIMITE_VARIACAO_VALOR) {
            $aviso = $moeda($valor) . ' é muito menor que o habitual deste produto (' . $moeda($habitual) . ').';
        }
    } elseif ($valor >= VALOR_ALTO_SEM_HISTORICO) {
        $aviso = $moeda($valor) . ' é um valor alto para a primeira compra deste produto.';
    }
    return ['aviso' => $aviso, 'compras' => array_slice($compras, 0, 3)];
}
