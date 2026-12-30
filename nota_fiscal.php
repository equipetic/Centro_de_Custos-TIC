<?php
// Entrega os arquivos da pasta uploads/ somente para usuários logados.
// O acesso direto à pasta é bloqueado pelo .htaccess.
require_once(__DIR__ . '/protect/protect.php');

$tipos = [
    'pdf'  => 'application/pdf',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
];

$arquivo = basename(str_replace('\\', '/', (string) ($_GET['arquivo'] ?? '')));
$ext     = strtolower(pathinfo($arquivo, PATHINFO_EXTENSION));
$caminho = __DIR__ . '/uploads/' . $arquivo;

if (!isset($tipos[$ext]) || !preg_match('/^[\w. ()-]+$/u', $arquivo) || !is_file($caminho)) {
    http_response_code(404);
    die('Arquivo não encontrado.');
}

header('Content-Type: ' . $tipos[$ext]);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . ($ext === 'docx' ? 'attachment' : 'inline') . '; filename="' . $arquivo . '"');
header('Content-Length: ' . filesize($caminho));
readfile($caminho);
