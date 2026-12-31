<?php
// Formulário usado por product_create.php e product_edit.php.
require_once(__DIR__ . '/../protect/protect.php');
include(__DIR__ . '/../config/config.php');
require_once(__DIR__ . '/produto_funcoes.php');
garantirEstruturaProdutos($mysqli);

$editar ??= false;

$nome_usuario = $_SESSION['usuario_nome'] ?? 'Usuário';
$partes   = explode(' ', trim($nome_usuario));
$iniciais = strtoupper(substr($partes[0], 0, 1) . (isset($partes[1]) ? substr($partes[1], 0, 1) : ''));
$primeiro_nome = $partes[0];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$id = 0;
$p  = ['nome' => '', 'marca' => '', 'modelo' => '', 'id_categoria' => '', 'descricao' => '', 'estoque_minimo' => '', 'controla_serie' => 0];

if ($editar) {
    $id = (int) filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    $stmt = $mysqli->prepare("SELECT * FROM produtos WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $p = $stmt->get_result()->fetch_assoc();
    if (!$p) {
        header("Location: product_menu.php");
        exit();
    }
}

$erro = '';
$parecidos = [];
$nova_categoria = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $limpar = fn($campo) => trim(preg_replace('/\s+/u', ' ', (string) ($_POST[$campo] ?? '')));

    $p['nome']           = $limpar('nome');
    $p['marca']          = $limpar('marca');
    $p['modelo']         = $limpar('modelo');
    $p['descricao']      = trim((string) ($_POST['descricao'] ?? ''));
    $p['estoque_minimo'] = trim((string) ($_POST['estoque_minimo'] ?? ''));
    $p['controla_serie'] = isset($_POST['controla_serie']) ? 1 : 0;
    $p['id_categoria']   = (string) ($_POST['id_categoria'] ?? '');
    $nova_categoria      = $limpar('nova_categoria');

    try {
        if (!hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
            throw new Exception('Sessão do formulário expirada. Tente novamente.');
        }
        if ($p['nome'] === '')                  throw new Exception('Preencha o nome do produto.');
        if (mb_strlen($p['nome']) > 100)        throw new Exception('O nome deve ter até 100 caracteres. Use a descrição para os detalhes.');
        if (mb_strlen($p['marca']) > 50)        throw new Exception('A marca deve ter até 50 caracteres. Use a descrição para os detalhes.');
        if (mb_strlen($p['modelo']) > 100)      throw new Exception('O modelo deve ter até 100 caracteres.');
        if (strlen($p['descricao']) > 60000)    throw new Exception('A descrição está muito longa.');
        if (!$editar && preg_match('/\bIMEI|\d{15}/i', $p['nome'])) {
            throw new Exception('Não coloque o IMEI no nome. Marque "Controlar IMEI / nº de série" e informe os aparelhos na entrada do produto.');
        }

        $minimo = null;
        if ($p['estoque_minimo'] !== '') {
            $minimo = filter_var($p['estoque_minimo'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
            if ($minimo === false) throw new Exception('Estoque mínimo inválido: use um número inteiro.');
        }

        if ($editar && !$p['controla_serie']) {
            $stmt = $mysqli->prepare("SELECT COUNT(*) FROM produto_aparelhos WHERE id_produto = ? AND situacao = 'ESTOQUE'");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $n = $stmt->get_result()->fetch_row()[0];
            if ($n > 0) throw new Exception("Não é possível desligar o controle de IMEI: há $n aparelho(s) identificado(s) em estoque.");
        }

        // Só avisa: o usuário pode salvar mesmo assim
        if (empty($_POST['confirmar_parecido'])) {
            $parecidos = array_filter(
                produtosParecidos($mysqli, $p['nome'], $p['marca'], $p['modelo'], $id),
                fn($x) => $x['semelhanca'] >= 0.8
            );
        }

        if (!$parecidos) {
            $mysqli->begin_transaction();

            $id_categoria = null;
            if ($p['id_categoria'] === 'nova') {
                if ($nova_categoria === '')              throw new Exception('Digite o nome da nova categoria.');
                if (mb_strlen($nova_categoria) > 60)     throw new Exception('A categoria deve ter até 60 caracteres.');
                $stmt = $mysqli->prepare("INSERT INTO categorias_produto (nome) VALUES (?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
                $stmt->bind_param('s', $nova_categoria);
                $stmt->execute();
                $id_categoria = $mysqli->insert_id;
            } elseif ((int) $p['id_categoria'] > 0) {
                $id_categoria = (int) $p['id_categoria'];
                $stmt = $mysqli->prepare("SELECT 1 FROM categorias_produto WHERE id = ?");
                $stmt->bind_param('i', $id_categoria);
                $stmt->execute();
                if ($stmt->get_result()->num_rows === 0) throw new Exception('Categoria inválida.');
            } else {
                throw new Exception('Escolha uma categoria.');
            }

            $modelo    = $p['modelo']    !== '' ? $p['modelo']    : null;
            $descricao = $p['descricao'] !== '' ? $p['descricao'] : null;

            if ($editar) {
                $stmt = $mysqli->prepare("UPDATE produtos SET nome = ?, marca = ?, modelo = ?, id_categoria = ?, descricao = ?, estoque_minimo = ?, controla_serie = ? WHERE id = ?");
                $stmt->bind_param('sssisiii', $p['nome'], $p['marca'], $modelo, $id_categoria, $descricao, $minimo, $p['controla_serie'], $id);
            } else {
                $stmt = $mysqli->prepare("INSERT INTO produtos (nome, marca, modelo, id_categoria, descricao, estoque_minimo, controla_serie) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param('sssisii', $p['nome'], $p['marca'], $modelo, $id_categoria, $descricao, $minimo, $p['controla_serie']);
            }
            $stmt->execute();
            $mysqli->commit();

            $_SESSION['mensagem'] = $editar ? 'Produto atualizado com sucesso!' : 'Produto cadastrado com sucesso!';
            header("Location: product_menu.php");
            exit();
        }
    } catch (Throwable $e) {
        try { $mysqli->rollback(); } catch (Throwable $ignorar) {}
        if ($e instanceof mysqli_sql_exception || $e instanceof Error) {
            error_log('product_form: ' . $e->getMessage());
            $erro = 'Erro ao salvar o produto. Tente novamente.';
        } else {
            $erro = $e->getMessage();
        }
    }
}

$categorias = $mysqli->query("SELECT id, nome, sugere_serie FROM categorias_produto ORDER BY nome = 'Outros', nome")->fetch_all(MYSQLI_ASSOC);
$marcas     = $mysqli->query("SELECT MIN(TRIM(marca)) FROM produtos WHERE ativo = 1 AND TRIM(marca) <> '' AND CHAR_LENGTH(marca) <= 25 GROUP BY TRIM(marca) ORDER BY 1")->fetch_all();
$titulo     = $editar ? 'Editar' : 'Novo';
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $titulo ?> Produto</title>
    <link rel="stylesheet" href="/centro_de_custos/assets/sistema.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        [hidden] { display: none !important; }
        .opcao-serie {
            display: flex; gap: 10px; align-items: flex-start; cursor: pointer;
            border: 1px solid var(--border); border-radius: var(--radius-sm); padding: 12px 14px;
        }
        .opcao-serie input { width: 16px; height: 16px; margin-top: 2px; accent-color: var(--accent); }
        .opcao-serie strong { display: block; font-size: 13.5px; font-weight: 500; color: var(--ink); }
        .parecidos ul { margin: 6px 0 0 18px; }
        .parecidos a { color: inherit; text-decoration: underline; }
        textarea.form-control { height: auto; resize: vertical; }
    </style>
</head>
<body>
    <?php include(__DIR__ . '/../sidebar.php'); ?>

    <div class="main">
        <header class="topbar">
            <nav class="topbar-breadcrumb">
                <a href="/centro_de_custos/dashboard/painel.php">Início</a>
                <span>/</span>
                <a href="/centro_de_custos/product/product_menu.php">Produtos</a>
                <span>/</span>
                <span class="current"><?= $titulo ?></span>
            </nav>
            <div class="topbar-right">
                <span class="topbar-username"><?= h($primeiro_nome) ?></span>
                <div class="topbar-avatar"><?= h($iniciais) ?></div>
            </div>
        </header>

        <div class="content">
            <div class="page-header">
                <div>
                    <span class="page-eyebrow">Produtos</span>
                    <h1 class="page-title"><strong><?= $titulo ?></strong> Produto</h1>
                </div>
                <a href="product_menu.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i> Voltar
                </a>
            </div>

            <?php if ($erro): ?>
                <div class="alert alert-danger">
                    <i class="fas fa-exclamation-circle"></i>
                    <?= h($erro) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="" id="formProduto" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">

            <div class="card" style="max-width:720px;margin:0 auto;">
                <div class="card-header">
                    <span class="card-header-title"><i class="fas fa-box"></i> Dados do Produto</span>
                </div>
                <div class="card-body">

                    <div class="form-group">
                        <label class="form-label" for="nome">Nome do Produto <span class="form-required">*</span></label>
                        <input type="text" class="form-control" id="nome" name="nome" required maxlength="100" autofocus
                               placeholder="Ex.: Celular Samsung Galaxy A57 128GB" value="<?= h($p['nome']) ?>">
                        <span class="form-hint">O que é o item, sem IMEI e sem nome de pessoa.</span>
                    </div>

                    <div class="alert alert-warning parecidos" id="avisoParecidos" <?= $parecidos ? '' : 'hidden' ?>>
                        <i class="fas fa-exclamation-triangle"></i>
                        <div>
                            <span>Já existem produtos parecidos. Veja se não é um destes:</span>
                            <ul id="listaParecidos">
                                <?php foreach ($parecidos as $x): ?>
                                    <li><a href="product_edit.php?id=<?= $x['id'] ?>" target="_blank"><?= h($x['rotulo']) ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="id_categoria">Categoria <span class="form-required">*</span></label>
                            <select class="form-control" id="id_categoria" name="id_categoria" required>
                                <option value="">Selecione</option>
                                <?php foreach ($categorias as $c): ?>
                                    <option value="<?= (int) $c['id'] ?>" data-serie="<?= (int) $c['sugere_serie'] ?>" <?= (string) $c['id'] === (string) $p['id_categoria'] ? 'selected' : '' ?>><?= h($c['nome']) ?></option>
                                <?php endforeach; ?>
                                <option value="nova" <?= $p['id_categoria'] === 'nova' ? 'selected' : '' ?>>+ Nova categoria...</option>
                            </select>
                        </div>
                        <div class="form-group" id="grupoNovaCategoria" hidden>
                            <label class="form-label" for="nova_categoria">Nome da nova categoria <span class="form-required">*</span></label>
                            <input type="text" class="form-control" id="nova_categoria" name="nova_categoria" maxlength="60" value="<?= h($nova_categoria) ?>">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label class="form-label" for="marca">Marca</label>
                            <input type="text" class="form-control" id="marca" name="marca" maxlength="50" list="marcas"
                                   placeholder="Ex.: Samsung" value="<?= h($p['marca']) ?>">
                            <datalist id="marcas">
                                <?php foreach ($marcas as [$m]): ?><option value="<?= h($m) ?>"></option><?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="modelo">Modelo</label>
                            <input type="text" class="form-control" id="modelo" name="modelo" maxlength="100"
                                   placeholder="Ex.: SM-A576B" value="<?= h($p['modelo']) ?>">
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="descricao">Descrição / especificações</label>
                        <textarea class="form-control" id="descricao" name="descricao" rows="3"
                                  placeholder="Ex.: processador i5 10400, placa-mãe H510, 16GB DDR4, SSD 480GB"><?= h($p['descricao']) ?></textarea>
                    </div>

                    <div class="form-group">
                        <label class="opcao-serie">
                            <input type="checkbox" name="controla_serie" id="controla_serie" value="1" <?= $p['controla_serie'] ? 'checked' : '' ?>>
                            <span>
                                <strong>Controlar IMEI / nº de série</strong>
                                <span class="form-hint">Um só cadastro para vários aparelhos. O IMEI de cada um é informado na entrada e escolhido na saída.</span>
                            </span>
                        </label>
                    </div>

                    <div class="form-group" style="max-width:220px;">
                        <label class="form-label" for="estoque_minimo">Estoque mínimo padrão</label>
                        <input type="number" class="form-control" id="estoque_minimo" name="estoque_minimo" min="0" step="1"
                               placeholder="<?= ESTOQUE_MINIMO_PADRAO ?>" value="<?= h($p['estoque_minimo']) ?>">
                        <span class="form-hint">Vazio usa <?= ESTOQUE_MINIMO_PADRAO ?>. Personalize por empresa nos detalhes da Gestão de estoque.</span>
                    </div>

                    <div class="form-footer">
                        <a href="product_menu.php" class="btn btn-secondary">Cancelar</a>
                        <?php if ($parecidos): ?>
                            <button type="submit" name="confirmar_parecido" value="1" class="btn btn-primary">
                                <i class="fas fa-check"></i> Salvar mesmo assim
                            </button>
                        <?php else: ?>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-check"></i> <?= $editar ? 'Salvar' : 'Cadastrar' ?>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            </form>
        </div>
    </div>

    <script>
    (function () {
        const $ = id => document.getElementById(id);

        // Categoria: mostra o campo "nova" e sugere o controle de IMEI
        function atualizarCategoria() {
            const nova = $('id_categoria').value === 'nova';
            $('grupoNovaCategoria').hidden = !nova;
            $('nova_categoria').required = nova;
        }
        $('id_categoria').addEventListener('change', function () {
            atualizarCategoria();
            if (this.selectedOptions[0].dataset.serie === '1') $('controla_serie').checked = true;
        });
        atualizarCategoria();

        // Produtos parecidos enquanto digita
        let espera, ultima = 0;
        function buscarParecidos() {
            clearTimeout(espera);
            espera = setTimeout(async () => {
                const n = ++ultima;
                let lista = [];
                if ($('nome').value.trim().length >= 3) {
                    const q = new URLSearchParams({ nome: $('nome').value, marca: $('marca').value, modelo: $('modelo').value, id: <?= (int) $id ?> });
                    try {
                        const r = await fetch('ajax/buscar_similares.php?' + q);
                        if (r.ok) lista = await r.json();
                    } catch (e) { return; }
                }
                if (n !== ultima) return;
                $('listaParecidos').replaceChildren(...lista.map(p => {
                    const li = document.createElement('li'), a = document.createElement('a');
                    a.href = 'product_edit.php?id=' + p.id; a.target = '_blank'; a.textContent = p.rotulo;
                    li.append(a);
                    return li;
                }));
                $('avisoParecidos').hidden = lista.length === 0;
            }, 350);
        }
        ['nome', 'marca', 'modelo'].forEach(id => $(id).addEventListener('input', buscarParecidos));
    })();
    </script>
</body>
</html>
