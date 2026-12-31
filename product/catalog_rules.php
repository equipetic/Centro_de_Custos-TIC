<?php
require_once(__DIR__ . '/stock_minimum_rules.php');

function catalogAdmin(): bool {
    return in_array($_SESSION['nivel_acesso'] ?? '', ['ADMIN','SUPERADMIN'], true);
}
function catalogRequireAdmin(): void {
    if (!catalogAdmin()) { http_response_code(403); die('Acesso restrito a administradores.'); }
}
function catalogCsrf(): string {
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}
function catalogCheckCsrf(): void {
    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals(catalogCsrf(), $_POST['csrf_token']))
        throw new DomainException('Sessão do formulário expirada. Abra a tela novamente.');
}
function catalogCode(int $id): string {
    return 'TIC-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
}
function catalogText($v): string {
    if (!is_string($v)) throw new DomainException('Campo inválido.');
    $limpo = preg_replace('/\s+/u', ' ', $v);
    if ($limpo === null) throw new DomainException('Texto inválido.');
    return trim($limpo);
}
function catalogKey(array $p): string {
    $normalizar = static fn($v) => strtr(mb_strtolower(catalogText((string) $v), 'UTF-8'), [
        'á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i',
        'ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c'
    ]);
    return json_encode(array_map($normalizar, [$p['nome'] ?? '', $p['marca'] ?? '', $p['modelo'] ?? '']), JSON_THROW_ON_ERROR);
}
function catalogBarcode($v): ?string {
    $v = catalogText($v);
    if ($v === '') return null;
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/\-]{0,63}$/D', $v))
        throw new DomainException('Código de barras inválido. Use até 64 caracteres: letras, números, ponto, hífen, barra ou sublinhado.');
    return $v;
}
function catalogReady(mysqli $db): bool {
    return ticTabelaExiste($db, 'produto_catalogo_meta') && ticTabelaExiste($db, 'produto_catalogo_historico');
}
function catalogPrepare(mysqli $db, bool $create = false): bool {
    try {
        if (catalogReady($db)) return true;
        if (!$create) return false;
        $sql = file_get_contents(__DIR__ . '/../migrations/2026_12_31_catalogo_produtos.sql');
        if ($sql === false) throw new RuntimeException('Migração não encontrada.');
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) as $cmd) {
            if (trim($cmd) !== '' && !$db->query($cmd)) throw new RuntimeException('Migração indisponível.');
        }
        return catalogReady($db);
    } catch (Throwable $e) {
        error_log('Catálogo TIC: ' . $e->getMessage());
        return false;
    }
}
function catalogMetaJoin(bool $ready): string {
    return $ready ? ' LEFT JOIN produto_catalogo_meta m ON m.id_produto = p.id ' :
        ' LEFT JOIN (SELECT NULL AS id_produto, NULL AS codigo_barras WHERE 1=0) m ON m.id_produto=p.id ';
}
function catalogQuery(mysqli $db, string $sql, string $types = '', array $params = []): array {
    $stmt = $db->prepare($sql);
    if (!$stmt) throw new RuntimeException('Consulta indisponível.');
    try {
        if ($types !== '' && !$stmt->bind_param($types, ...$params)) throw new RuntimeException('Parâmetro inválido.');
        if (!$stmt->execute()) throw new RuntimeException('Consulta indisponível.');
        $result = $stmt->get_result();
        if (!$result) throw new RuntimeException('Resultado indisponível.');
        return $result->fetch_all(MYSQLI_ASSOC);
    } finally { $stmt->close(); }
}
function catalogExec(mysqli $db, string $sql, string $types, array $params): int {
    $stmt = $db->prepare($sql);
    if (!$stmt) throw new RuntimeException('Gravação indisponível.');
    try {
        if (!$stmt->bind_param($types, ...$params) || !$stmt->execute()) throw new RuntimeException('Gravação indisponível.');
        return (int) $stmt->insert_id;
    } finally { $stmt->close(); }
}
// O lock nomeado serializa a verificação de duplicidade em todos os pontos de edição.
// O lock da linha do produto é o mesmo usado pelas movimentações de estoque.
function catalogLock(mysqli $db): void {
    $r = catalogQuery($db, "SELECT GET_LOCK(CONCAT('tic_catalogo_', SHA1(DATABASE())), 15) AS ok");
    if ((int) ($r[0]['ok'] ?? 0) !== 1) throw new DomainException('Outro cadastro está sendo salvo. Tente novamente.');
}
function catalogUnlock(mysqli $db): void {
    try { $db->query("SELECT RELEASE_LOCK(CONCAT('tic_catalogo_', SHA1(DATABASE())))")->free(); } catch (Throwable $e) { error_log('Catálogo TIC: ' . $e->getMessage()); }
}
function catalogProduct(mysqli $db, int $id, bool $ready, bool $lock = false): ?array {
    // Trava somente a linha principal; torna a leitura seguinte consistente com os movimentos.
    if ($lock && !catalogQuery($db, 'SELECT id FROM produtos WHERE id=? FOR UPDATE', 'i', [$id])) return null;
    return catalogQuery($db, 'SELECT p.*, c.nome AS categoria, m.codigo_barras FROM produtos p
        LEFT JOIN categorias_produto c ON c.id=p.id_categoria' . catalogMetaJoin($ready) . ' WHERE p.id=?', 'i', [$id])[0] ?? null;
}
function catalogDuplicate(mysqli $db, array $p, int $ignore): ?array {
    $key = catalogKey($p);
    foreach (catalogQuery($db, 'SELECT id,nome,marca,modelo,ativo FROM produtos WHERE id<>? ORDER BY ativo DESC,id', 'i', [$ignore]) as $existing) {
        if (catalogKey($existing) === $key) return $existing;
    }
    return null;
}
function catalogSnapshot(?array $p): ?array {
    if ($p === null) return null;
    return [
        'nome' => (string) $p['nome'], 'marca' => (string) $p['marca'], 'modelo' => (string) ($p['modelo'] ?? ''),
        'categoria' => (string) ($p['categoria'] ?? ''), 'id_categoria' => (int) ($p['id_categoria'] ?? 0),
        'descricao' => (string) ($p['descricao'] ?? ''), 'estoque_minimo' => $p['estoque_minimo'] === null ? null : (int) $p['estoque_minimo'],
        'controla_serie' => (int) $p['controla_serie'], 'codigo_barras' => (string) ($p['codigo_barras'] ?? ''), 'ativo' => (int) $p['ativo']
    ];
}
function catalogAudit(mysqli $db, ?int $produto, ?int $categoria, string $evento, ?array $antes, ?array $depois): void {
    if ($antes === $depois) return;
    $a = $antes === null ? null : json_encode($antes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    $d = $depois === null ? null : json_encode($depois, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    $uid = (int) ($_SESSION['id'] ?? 0);
    $usuario = mb_substr((string) ($_SESSION['usuario_nome'] ?? 'Usuário'), 0, 255);
    catalogExec($db, 'INSERT INTO produto_catalogo_historico (id_produto,id_categoria,id_usuario,usuario_nome,evento,dados_antes,dados_depois) VALUES (?,?,?,?,?,?,?)',
        'iiissss', [$produto,$categoria,$uid,$usuario,$evento,$a,$d]);
}
function catalogDeactivationIssues(mysqli $db, int $id, bool $lock = false): array {
    $forUpdate=$lock?' FOR UPDATE':'';
    // Verifica cada saldo/lote, não o saldo líquido. Registros negativos ou nulos também bloqueiam.
    $lotes = catalogQuery($db, 'SELECT id_entrada,quantidade FROM entrada_produto WHERE id_produto=?'.$forUpdate, 'i', [$id]);
    $aparelhos = catalogQuery($db, "SELECT id FROM produto_aparelhos WHERE id_produto=? AND situacao='ESTOQUE'".$forUpdate, 'i', [$id]);
    $estoques = catalogQuery($db, 'SELECT e.id_empresa,e.quantidade,emp.id AS empresa_valida FROM estoque e LEFT JOIN empresas emp ON emp.id=e.id_empresa WHERE e.id_produto=?'.$forUpdate, 'i', [$id]);
    $pendencias = [];
    foreach ($lotes as $l) if ($l['quantidade'] === null || (float) $l['quantidade'] !== 0.0) { $pendencias[] = 'Há lotes com saldo ou quantidade inconsistente.'; break; }
    if ($aparelhos) $pendencias[] = 'Há aparelhos identificados em estoque.';
    $empresas = [];
    foreach ($estoques as $e) {
        if ($e['quantidade'] === null || (float) $e['quantidade'] !== 0.0) $pendencias['saldo'] = 'Há saldo de estoque ou quantidade inconsistente.';
        if ($e['empresa_valida'] === null || isset($empresas[(string) $e['id_empresa']])) $pendencias['duplicado'] = 'Há registros de estoque sem empresa ou duplicados.';
        $empresas[(string) $e['id_empresa']] = true;
    }
    return array_values($pendencias);
}
function catalogCsv($v): string {
    $s = (string) $v;
    return preg_match('/^[\s]*[=+\-@]/u', $s) ? "'" . $s : $s;
}
function catalogGet(string $key, string $default = ''): string {
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}
function catalogFlash(): void {
    foreach (['catalog_success'=>'success','catalog_error'=>'danger','mensagem'=>'success'] as $key=>$tipo) {
        if (!isset($_SESSION[$key])) continue;
        $v = $_SESSION[$key]; unset($_SESSION[$key]);
        echo '<div class="alert alert-' . $tipo . '" role="status">' . h(is_array($v) ? implode(' · ', $v) : $v) . '</div>';
    }
}
