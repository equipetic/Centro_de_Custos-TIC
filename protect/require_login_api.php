<?php
// Exige login nas consultas chamadas por JavaScript (pasta api/).
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['id'])) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Login não autorizado.']);
    exit();
}
